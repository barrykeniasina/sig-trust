<?php

namespace App\Services\Identity;

use App\Models\Department;
use App\Models\Employee;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Employees from Microsoft Entra ID. Precedence between sources: the HR registry
 * file wins (Entra only links its object ID), then Entra, then self-registration
 * (an Entra match takes over a self-registered record). A full sync marks Entra
 * employees that left the directory or sync group as "removed"; never deleted.
 */
class EntraDirectorySync
{
    public function __construct(private EntraClient $entra) {}

    /** @return array{seen: int, created: int, updated: int, linked: int, unchanged: int, removed: int, skipped: int} */
    public function syncAll(string $actor): array
    {
        $counts = ['seen' => 0, 'created' => 0, 'updated' => 0, 'linked' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => 0];
        $seen = [];
        // Read the whole directory first: a Graph failure part-way must not mark anyone removed.
        $users = iterator_to_array($this->entra->users(), false);
        DB::transaction(function () use ($users, &$counts, &$seen) {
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
        });
        Audit::record($actor, 'entra.synced', null, $counts);

        return $counts;
    }

    /** Create or update one employee from a Graph user (also used on first sign-in). */
    public function upsert(array $user): ?Employee
    {
        return DB::transaction(fn () => $this->apply($user) === 'skipped'
            ? null
            : Employee::where('entra_object_id', $user['id'])->first());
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
