<?php

namespace App\Services\Identity;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Employees from Microsoft Entra ID. Precedence between sources: the HR registry
 * file wins (Entra only links its object ID), then Entra, then self-registration
 * (an Entra match takes over a self-registered record). A full sync marks Entra
 * employees that left the directory or sync group as "removed"; never deleted.
 *
 * Supervisors: each person's manager in Entra ID becomes their supervisor, unless HR chose
 * the supervisor in the app (supervisor_source 'manual'). Officer accounts of people who
 * now have reports become supervisor accounts (attendance.entra.managers_supervise).
 */
class EntraDirectorySync
{
    public function __construct(private EntraClient $entra) {}

    public const SUPERVISOR_COUNTS = ['supervisors_set' => 0, 'supervisors_cleared' => 0, 'supervisors_kept' => 0,
        'managers_unknown' => 0, 'supervisor_loops' => 0, 'supervisor_roles_given' => 0];

    /** @return array<string, int> seen, created, updated, linked, unchanged, removed, skipped and the SUPERVISOR_COUNTS */
    public function syncAll(string $actor): array
    {
        $counts = ['seen' => 0, 'created' => 0, 'updated' => 0, 'linked' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => 0]
            + self::SUPERVISOR_COUNTS;
        $seen = [];
        // Read the whole directory (and every manager) first: a Graph failure part-way must not
        // mark anyone removed or clear anyone's supervisor.
        $users = iterator_to_array($this->entra->users(), false);
        $managers = $this->entra->managers(array_values(array_filter(array_map(
            fn ($u) => is_string($u['id'] ?? null) && $this->entra->employeeIdOf($u) !== null ? $u['id'] : null, $users))));
        DB::transaction(function () use ($users, $managers, &$counts, &$seen) {
            foreach ($users as $user) {
                $counts['seen']++;
                $outcome = $this->apply($user);
                $counts[$outcome]++;
                if ($outcome !== 'skipped') {
                    $seen[] = $user['id'];
                }
            }
            $counts['removed'] = Employee::where('source', 'entra')
                ->where('employment_status', '!=', 'removed')
                ->where(fn ($q) => $q->whereNull('entra_object_id')->orWhereNotIn('entra_object_id', $seen ?: ['']))
                ->update(['employment_status' => 'removed', 'updated_at' => now()->format('Y-m-d H:i:s.v')]);
            $this->applyManagers($managers, $counts);
        });
        Audit::record($actor, 'entra.synced', null, $counts);

        return $counts;
    }

    /** Create or update one employee from a Graph user (also used on first sign-in). */
    public function upsert(array $user): ?Employee
    {
        try {
            $managers = is_string($user['id'] ?? null) ? $this->entra->managers([$user['id']]) : [];
        } catch (EntraException) {
            $managers = []; // the next full sync sets the supervisor
        }

        return DB::transaction(function () use ($user, $managers) {
            if ($this->apply($user) === 'skipped') {
                return null;
            }
            $counts = self::SUPERVISOR_COUNTS;
            $this->applyManagers($managers, $counts);

            return Employee::where('entra_object_id', $user['id'])->first();
        });
    }

    /** Sets the person's supervisor from their Entra manager now (when Entra ID is set up and reachable). */
    public function followManager(Employee $employee): void
    {
        if (! EntraClient::enabled() || $employee->entra_object_id === null) {
            return;
        }
        try {
            $managers = $this->entra->managers([$employee->entra_object_id]);
        } catch (EntraException) {
            return;
        }
        DB::transaction(function () use ($managers) {
            $counts = self::SUPERVISOR_COUNTS;
            $this->applyManagers($managers, $counts);
        });
    }

    /**
     * Sets supervisors from Entra managers. A manager who is not an employee here (outside the
     * sync group, or without an employee number) leaves the person without a supervisor.
     *
     * @param  array<string, ?string>  $managers  user object ID => manager object ID
     * @param  array<string, int>  $counts
     */
    private function applyManagers(array $managers, array &$counts): void
    {
        if (! $managers) {
            return;
        }
        $byObject = Employee::whereNotNull('entra_object_id')->get()->keyBy(fn ($e) => strtolower($e->entra_object_id));
        // employee => supervisor, to refuse a chain that would come back round (Entra data errors).
        $above = Employee::whereNotNull('supervisor_id')->get(['employee_id', 'supervisor_id'])
            ->mapWithKeys(fn ($e) => ['#'.$e->employee_id => (string) $e->supervisor_id])->all();
        foreach ($managers as $objectId => $managerObjectId) {
            $employee = $byObject->get(strtolower($objectId));
            if (! $employee) {
                continue;
            }
            if ($employee->supervisor_source === 'manual') {
                $counts['supervisors_kept']++;

                continue;
            }
            $supervisor = null;
            if ($managerObjectId !== null) {
                $supervisor = $byObject->get(strtolower($managerObjectId))?->employee_id;
                if ($supervisor === null) {
                    $counts['managers_unknown']++;
                }
            }
            $id = (string) $employee->employee_id;
            $supervisor = $supervisor === null || (string) $supervisor === $id ? null : (string) $supervisor;
            if ($supervisor !== null && $this->reachesUp($above, $supervisor, $id)) {
                $counts['supervisor_loops']++;
                Audit::record('system:entra-sync', 'entra.conflict', 'employee:'.$id, ['reason' => 'manager chain loops', 'manager' => $supervisor]);

                continue;
            }
            if ((string) $employee->supervisor_id === (string) $supervisor && $employee->supervisor_source === 'entra') {
                continue;
            }
            if ($employee->supervisor_id === null && $supervisor === null && $employee->supervisor_source === null) {
                continue;
            }
            $employee->fill(['supervisor_id' => $supervisor, 'supervisor_source' => 'entra'])->save();
            if ($supervisor === null) {
                unset($above['#'.$id]);
                $counts['supervisors_cleared']++;
            } else {
                $above['#'.$id] = $supervisor;
                $counts['supervisors_set']++;
            }
        }
        if (config('attendance.entra.managers_supervise')) {
            $counts['supervisor_roles_given'] += $this->giveSupervisorRoles();
        }
    }

    /** True if walking up from $from through supervisors reaches $target. */
    private function reachesUp(array $above, string $from, string $target): bool
    {
        $visited = [];
        for ($at = $from; $at !== null && ! isset($visited[$at]); $at = $above['#'.$at] ?? null) {
            if ($at === $target) {
                return true;
            }
            $visited[$at] = true;
        }

        return false;
    }

    /** Officer accounts of people with Entra reports become supervisor accounts (they approve leave). */
    private function giveSupervisorRoles(): int
    {
        $managers = Employee::where('supervisor_source', 'entra')->whereNotNull('supervisor_id')
            ->distinct()->pluck('supervisor_id')->map(fn ($id) => (string) $id)->all();
        if (! $managers) {
            return 0;
        }
        $managers = Employee::where('employment_status', 'active')->whereInList('employee_id', $managers)
            ->pluck('employee_id')->map(fn ($id) => (string) $id)->all();
        if (! $managers) {
            return 0;
        }
        $given = 0;
        User::where('role', 'officer')->where('active', true)->whereInList('employee_id', $managers)->get()
            ->each(function (User $user) use (&$given) {
                $user->forceFill(['role' => 'supervisor'])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                Audit::record('system:entra-sync', 'user.role_changed', 'user:'.$user->username,
                    ['from' => 'officer', 'to' => 'supervisor', 'reason' => 'has reports in Entra ID']);
                $given++;
            });

        return $given;
    }

    /** @return 'created'|'updated'|'linked'|'unchanged'|'skipped' */
    private function apply(array $user): string
    {
        $objectId = $user['id'] ?? null;
        $employeeId = $this->entra->employeeIdOf($user);
        if (! is_string($objectId) || $employeeId === null) {
            return 'skipped';
        }
        $byObject = Employee::where('entra_object_id', $objectId)->lockForUpdate()->first();
        $byNumber = Employee::lockForUpdate()->find($employeeId);
        if ($byObject && $byObject->employee_id !== $employeeId) {
            // The employee number changed in Entra: needs a person to check (history is keyed by it).
            Audit::record('system:entra-sync', 'entra.conflict', 'employee:'.$byObject->employee_id, ['entra_employee_id' => $employeeId]);

            return 'skipped';
        }
        if ($byNumber && $byNumber->entra_object_id && $byNumber->entra_object_id !== $objectId) {
            Audit::record('system:entra-sync', 'entra.conflict', 'employee:'.$employeeId, ['reason' => 'linked to another Entra account']);

            return 'skipped';
        }
        $employee = $byNumber ?? new Employee(['employee_id' => $employeeId, 'hr_reference' => $employeeId]);
        $email = $user['mail'] ?? $user['userPrincipalName'] ?? null;

        // HR-maintained records (registry file, or entered by HR) keep their data; Entra only links.
        if ($employee->exists && in_array($employee->source, ['registry', 'manual'], true)) {
            $employee->fill(['entra_object_id' => $objectId, 'email' => $employee->email ?? $email]);
            $dirty = $employee->isDirty();
            $employee->save();

            return $dirty ? 'linked' : 'unchanged';
        }

        $department = filled($user['department'] ?? null)
            ? Department::firstOrCreate(['name' => mb_substr(trim($user['department']), 0, 200)])
            : null;
        $isNew = ! $employee->exists;
        $employee->fill([
            'source' => 'entra',
            'entra_object_id' => $objectId,
            'display_name' => mb_substr($user['displayName'] ?? $employeeId, 0, 200),
            'email' => $email ? mb_substr($email, 0, 254) : null,
            'department_id' => $department?->id ?? $employee->department_id,
            'organisation' => filled($user['companyName'] ?? null) ? mb_substr($user['companyName'], 0, 200) : $employee->organisation,
            'position_title' => filled($user['jobTitle'] ?? null) ? mb_substr(trim($user['jobTitle']), 0, 200) : $employee->position_title,
            'employment_status' => ($user['accountEnabled'] ?? true) ? 'active' : 'inactive',
        ]);
        if (! $isNew && ! $employee->isDirty()) {
            return 'unchanged';
        }
        $employee->save();

        return $isNew ? 'created' : 'updated';
    }
}
