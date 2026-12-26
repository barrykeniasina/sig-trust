<?php

namespace App\Services\Workflow;

use App\Models\ActingSupervisor;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds who a workflow step goes to. Only recorded supervisors, office holders, team members and
 * HR permissions count: never job titles or Entra groups.
 *
 * A request is described by: request_type, unit_id, applicant_id, new_manager_id, leave_type_id
 * (each may be null) and requested_by (user ID).
 */
final class StepResolver
{
    /** Steps that name one person, not a group. */
    public const SINGLE = ['direct_manager', 'new_manager', 'office'];

    /** @return list<string> the people named by the step today, before any lock is applied */
    private function named(object $step, object $request): array
    {
        $id = match ($step->who) {
            'direct_manager' => $request->applicant_id ? Employee::find($request->applicant_id)?->supervisor_id : null,
            'new_manager' => $request->new_manager_id,
            default => null,
        };

        return in_array($step->who, ['office', 'team'], true) ? $this->members((int) $step->party_id) : ($id === null ? [] : [(string) $id]);
    }

    /** @return list<string> employees in the office or team on the day (none if it is closed) */
    public function members(int $party, ?string $day = null): array
    {
        $day ??= ActingSupervisor::today();

        return DB::table('approval_party_members as m')->join('approval_parties as p', 'p.id', '=', 'm.party_id')
            ->where('p.id', $party)->where('p.active', true)->where('m.starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('m.ends_on')->orWhere('m.ends_on', '>=', $day))
            ->pluck('m.employee_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** Active accounts of active staff. @param list<string> $employees @return Collection<int, User> */
    public function accounts(array $employees): Collection
    {
        if (! $employees) {
            return collect();
        }
        $working = Employee::whereIn('employee_id', $employees)->where('employment_status', 'active')->whereNull('status_hold')->pluck('employee_id')->all();

        return User::where('active', true)->whereIn('employee_id', $working ?: [''])->orderBy('id')->get();
    }

    /** @return Collection<int, User> HR officers who cover the unit for this request type */
    private function hr(object $request): Collection
    {
        return $this->holders(...[...Workflows::TYPES[$request->request_type]['hr'], (int) $request->unit_id]);
    }

    /** @return Collection<int, User> active accounts with the permission that cover the unit */
    public function holders(string $module, string $action, int $unit): Collection
    {
        $roles = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->whereNull('roles.deleted_at')
            ->where('role_permissions.module', $module)->where('role_permissions.can_'.$action, true)->pluck('roles.code')->all();

        return User::where('active', true)->whereIn('role', $roles ?: [''])->orderBy('id')->get()
            ->filter(fn (User $u) => $u->may($module, $action) && $u->coversUnit($unit))->values();
    }

    /**
     * Everyone who may take the step, after the locks: never the person the request is about, and
     * never the requester for an approval.
     *
     * @return Collection<int, User>
     */
    public function users(object $step, object $request, ?string $assigned = null): Collection
    {
        $users = $assigned !== null ? $this->accounts([$assigned])
            : ($step->who === 'hr' ? $this->hr($request) : $this->accounts($this->named($step, $request)));

        return $users->reject(fn (User $u) => self::locked($u, $step, $request) !== null)->values();
    }

    /** Why this user may never take this step, or null. */
    public static function locked(User $user, object $step, object $request): ?string
    {
        if ($request->applicant_id !== null && (string) $user->employee_id === (string) $request->applicant_id) {
            return 'SELF';
        }

        return $step->action === 'approve' && (int) $user->id === (int) $request->requested_by ? 'REQUESTER' : null;
    }

    /** Is the person given an office step still in that office? Other single steps keep their person. */
    public function stillHolds(object $step, string $employee): bool
    {
        return $step->who !== 'office' || in_array($employee, $this->members((int) $step->party_id), true);
    }

    /** Stand-ins recorded for the assigned person today. @return array<int, int> stand-in account => account they act for */
    public function standIns(string $employee): array
    {
        $out = [];
        foreach ($this->accounts([$employee]) as $user) {
            foreach (ActingSupervisor::inForce()->where('supervisor_user_id', $user->id)->pluck('acting_user_id') as $acting) {
                $out[(int) $acting] = (int) $user->id;
            }
        }

        return $out;
    }

    /**
     * Who each step would go to. When one person holds several steps in a row, a single approval
     * covers them: the earlier steps are skipped. A last check is always made by someone else.
     *
     * Members of a step's "starts after" party skip it and all before it. If no approval is left for
     * them, the last step approves, so their request still has one ('action' on the row).
     *
     * @param  iterable<object>  $steps
     * @return list<array{step: object, action: string, status: string, assigned_to: ?string, users: Collection, reason: ?string, needs_review: bool}>
     */
    public function plan(iterable $steps, object $request): array
    {
        $plan = [];
        foreach ($steps as $step) {
            if ($step->leave_type_id !== null && (int) $step->leave_type_id !== (int) $request->leave_type_id) {
                continue;
            }
            $users = $this->users($step, $request);
            $single = in_array($step->who, self::SINGLE, true);
            $plan[] = ['step' => $step, 'action' => $step->action, 'status' => 'waiting', 'users' => $users, 'needs_review' => $users->isEmpty(),
                'assigned_to' => $single && $users->isNotEmpty() ? (string) $users->first()->employee_id : null,
                'reason' => $users->isEmpty() ? 'Nobody can take this step.' : null];
        }
        $from = -1;
        foreach ($plan as $i => $row) {
            if ($row['step']->skip_party_id && $request->applicant_id !== null
                && in_array((string) $request->applicant_id, $this->members((int) $row['step']->skip_party_id), true)) {
                $from = $i;
            }
        }
        // Never past the last step, whatever a leave type filter left.
        $from = min($from, count($plan) - 2);
        for ($i = 0; $i <= $from; $i++) {
            $plan[$i] = ['status' => 'skipped', 'assigned_to' => null, 'needs_review' => false,
                'reason' => 'Their request starts after "'.$plan[$from]['step']->name.'".'] + $plan[$i];
        }
        if ($from >= 0 && ! collect($plan)->slice($from + 1)->contains(fn ($row) => $row['action'] === 'approve')) {
            $last = array_key_last($plan);
            $step = clone $plan[$last]['step'];
            $step->action = 'approve';
            $users = $this->users($step, $request);
            $plan[$last] = ['action' => 'approve', 'users' => $users, 'needs_review' => $users->isEmpty(),
                'reason' => $users->isEmpty() ? 'Nobody can take this step.' : 'Approves, because no other approval step applies.'] + $plan[$last];
        }
        foreach ($plan as $i => $row) {
            foreach (array_slice($plan, $i + 1) as $later) {
                if ($row['assigned_to'] !== null && $later['assigned_to'] === $row['assigned_to'] && $later['step']->action === 'approve') {
                    $plan[$i]['status'] = 'skipped';
                    $plan[$i]['reason'] = 'Same person as "'.$later['step']->name.'".';
                    break;
                }
            }
        }

        return $plan;
    }
}
