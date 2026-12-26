<?php

namespace App\Services\Leave;

use App\Models\Employee;
use App\Models\LeaveEntitlement;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestVersion;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\User;
use App\Services\Attendance\WorkCalendar;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Leave balances and the approval workflow.
 *
 * Days are working days in the person's own schedule (days off and public holidays do
 * not count), whole days only. Leave counts against the year it starts in.
 * Balance = entitlement + carried over + adjustments - taken - waiting for approval.
 *
 * Approval: the person's supervisor (a supervisor account whose scope includes them),
 * then HR if the leave type needs it. With no supervisor account, the request goes
 * straight to HR. Nobody decides their own request, and the HR decision must come from
 * someone other than the person who gave the supervisor decision.
 */
class LeaveService
{
    public function __construct(public readonly LeaveWorkflow $workflow) {}

    /** Furthest back a request may start (sick leave is often requested on return). */
    public const MAX_DAYS_BACK = 60;

    public function workingDays(Employee $employee, string $from, string $to): int
    {
        $calendar = WorkCalendar::for([(string) $employee->employee_id], $from, $to);
        $days = 0;
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $days += $calendar->isWorkDay($employee, $day->toDateString()) ? 1 : 0;
        }

        return $days;
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, array<int, array{entitled: float, carried_over: float, adjusted: float, taken: float, pending: float, available: float, note: ?string}>>
     *         by employee, then leave type id (only types with a balance)
     */
    public function balances(array $employeeIds, int $year): array
    {
        $types = LeaveType::where('tracks_balance', true)->get();
        if (! $employeeIds || $types->isEmpty()) {
            return [];
        }
        $rows = LeaveEntitlement::whereInList('employee_id', $employeeIds)->where('year', $year)->get()
            ->keyBy(fn ($e) => $e->employee_id.'|'.$e->leave_type_id);
        $taken = LeaveRecord::current()->whereInList('employee_id', $employeeIds)->whereYear('start_date', $year)
            ->whereIn('leave_type_id', $types->pluck('id'))
            ->select('employee_id', 'leave_type_id', DB::raw('sum(days) as days'))->groupBy('employee_id', 'leave_type_id')->get()
            ->mapWithKeys(fn ($r) => [$r->employee_id.'|'.$r->leave_type_id => (float) $r->days]);
        $pending = LeaveRequest::whereIn('status', LeaveRequest::PENDING)->whereInList('employee_id', $employeeIds)->whereYear('start_date', $year)
            ->whereIn('leave_type_id', $types->pluck('id'))
            ->select('employee_id', 'leave_type_id', DB::raw('sum(days) as days'))->groupBy('employee_id', 'leave_type_id')->get()
            ->mapWithKeys(fn ($r) => [$r->employee_id.'|'.$r->leave_type_id => (float) $r->days]);

        $out = [];
        foreach ($employeeIds as $id) {
            foreach ($types as $type) {
                $key = $id.'|'.$type->id;
                $row = $rows->get($key);
                $entitled = $row ? (float) $row->entitled_days : (float) $type->default_days;
                $carried = (float) ($row->carried_over_days ?? 0);
                $adjusted = (float) ($row->adjusted_days ?? 0);
                $t = $taken[$key] ?? 0.0;
                $p = $pending[$key] ?? 0.0;
                $out[$id][$type->id] = [
                    'entitled' => $entitled, 'carried_over' => $carried, 'adjusted' => $adjusted,
                    'taken' => $t, 'pending' => $p, 'available' => round($entitled + $carried + $adjusted - $t - $p, 1),
                    'note' => $row?->note,
                ];
            }
        }

        return $out;
    }

    public function available(Employee $employee, LeaveType $type, int $year): ?float
    {
        if (! $type->tracks_balance) {
            return null;
        }

        return $this->balances([(string) $employee->employee_id], $year)[(string) $employee->employee_id][$type->id]['available'] ?? 0.0;
    }

    /**
     * Supervisor accounts that may decide for this person (not their own account): roles
     * with team scope that may give the supervisor decision.
     */
    public function supervisorsFor(Employee $employee): Collection
    {
        $roles = Role::where('scope', 'team')->get()->filter(fn (Role $r) => in_array('update', $r->load('permissions')->grants()['leave_approval'] ?? [], true));

        return User::whereIn('role', $roles->pluck('code')->all() ?: [''])->where('active', true)->get()
            ->filter(fn (User $u) => (string) $u->employee_id !== (string) $employee->employee_id
                && in_array((string) $employee->employee_id, array_map('strval', $u->visibleEmployeeIds() ?? []), true))
            ->values();
    }

    /**
     * Checks shared by requests and HR entries: dates, working days, overlaps, balance.
     *
     * @return array{days: int}|array{error: string, status: int, detail?: mixed}
     */
    public function check(Employee $employee, LeaveType $type, string $from, string $to, ?int $ignoreRequest = null): array
    {
        if (! $employee->isActive()) {
            return ['error' => 'EMPLOYEE_INACTIVE', 'status' => 409];
        }
        if (! $type->active) {
            return ['error' => 'LEAVE_TYPE_INACTIVE', 'status' => 422];
        }
        $days = $this->workingDays($employee, $from, $to);
        if ($days === 0) {
            return ['error' => 'NO_WORKING_DAYS', 'status' => 422];
        }
        $overlap = LeaveRecord::current()->where('employee_id', $employee->employee_id)
            ->where('start_date', '<=', $to)->where('end_date', '>=', $from)->exists()
            || LeaveRequest::whereIn('status', LeaveRequest::PENDING)->where('employee_id', $employee->employee_id)
                ->when($ignoreRequest, fn ($q) => $q->where('id', '<>', $ignoreRequest))
                ->where('start_date', '<=', $to)->where('end_date', '>=', $from)->exists();
        if ($overlap) {
            return ['error' => 'LEAVE_OVERLAP', 'status' => 409];
        }
        if ($type->tracks_balance) {
            $available = $this->available($employee, $type, (int) substr($from, 0, 4));
            // A pending request being approved or corrected is already counted as pending, in its own year.
            if ($ignoreRequest) {
                $available += (float) LeaveRequest::whereKey($ignoreRequest)->whereYear('start_date', substr($from, 0, 4))->first()?->days;
            }
            if ($days > $available) {
                return ['error' => 'INSUFFICIENT_BALANCE', 'status' => 409, 'detail' => ['days' => $days, 'available' => $available]];
            }
        }

        return ['days' => $days];
    }

    /**
     * $linked runs in the same transaction once the request exists (an Outlook notice link).
     * The employee row is locked so repeated clicks or two sessions cannot both pass the overlap check.
     */
    public function submit(User $actor, Employee $employee, LeaveType $type, string $from, string $to, ?string $reason, ?callable $linked = null): LeaveRequest|array
    {
        $supervisors = $this->supervisorsFor($employee);
        $status = $supervisors->isEmpty() ? 'pending_hr' : 'pending_supervisor';
        $request = DB::transaction(function () use ($actor, $employee, $type, $from, $to, $reason, $status, $linked) {
            $employee = Employee::whereKey($employee->employee_id)->lockForUpdate()->firstOrFail();
            $check = $this->check($employee, $type, $from, $to);
            if (isset($check['error'])) {
                return $check;
            }
            $request = LeaveRequest::create([
                'employee_id' => $employee->employee_id, 'leave_type_id' => $type->id, 'start_date' => $from, 'end_date' => $to,
                'days' => $check['days'], 'reason' => $reason, 'status' => $status, 'requested_by' => $actor->id,
            ]);
            $this->workflow->start($request, $employee, $actor);
            Audit::record(Audit::actorFor($actor), 'leave.requested', 'leave-request:'.$request->id,
                ['employee' => $employee->employee_id, 'type' => $type->code, 'days' => $check['days'], 'status' => $request->status]);
            if ($linked) {
                $linked($request);
            }

            return $request;
        });
        if (is_array($request)) {
            return $request;
        }
        $this->workflow->check($request, $employee, $actor, $supervisors->pluck('display_name')->all());
        $this->notifyDeciders($request, $actor);

        return $request;
    }

    /**
     * The officer corrects a returned request and sends it again from the first step. Call inside a
     * transaction, with $leave locked. The earlier answers are kept as a version.
     */
    public function correct(User $actor, LeaveRequest $leave, string $from, string $to, string $reason, ?array $form): array
    {
        $employee = Employee::whereKey($leave->employee_id)->lockForUpdate()->firstOrFail();
        $check = $this->check($employee, $leave->type, $from, $to, $leave->id);
        if (isset($check['error'])) {
            return $check;
        }
        $old = ['start_date' => $leave->start_date->toDateString(), 'end_date' => $leave->end_date->toDateString(), 'days' => $leave->days];
        $new = ['start_date' => $from, 'end_date' => $to, 'days' => $check['days']];
        $before = $leave->annual_form ?? [];
        LeaveRequestVersion::create($old + ['leave_request_id' => $leave->id, 'round' => (int) $this->workflow->route($leave)?->round,
            'reason' => $leave->reason, 'annual_form' => $leave->annual_form, 'replaced_by' => $actor->id, 'replaced_at' => now()]);
        $leave->fill($new);
        if ($form !== null) {
            $leave->annual_form = $form;
        }
        // Refuses unless the request was returned to this officer; the caller's transaction then undoes the above.
        $this->workflow->resubmit($leave, $actor, $reason);
        Audit::record(Audit::actorFor($actor), 'leave.corrected', 'leave-request:'.$leave->id, ['old' => $old, 'new' => $new,
            // Field names only: the form can hold family details.
            'form' => $form === null ? [] : array_keys(self::changes($before, $form))]);

        return ['days' => $check['days']];
    }

    /** @return array<string, array{0: mixed, 1: mixed}> fields that differ, blank and missing being the same */
    public static function changes(array $before, array $after): array
    {
        $out = [];
        foreach (array_keys($before + $after) as $key) {
            [$a, $b] = [($before[$key] ?? null) ?: null, ($after[$key] ?? null) ?: null];
            if ((string) $a !== (string) $b) {
                $out[$key] = [$before[$key] ?? null, $after[$key] ?? null];
            }
        }

        return $out;
    }

    /** Which decision this user may give now: 'supervisor', 'hr', or null. */
    public function decisionFor(User $user, LeaveRequest $request): ?string
    {
        if ($this->workflow->route($request)) {
            return null;
        }
        if ((string) $user->employee_id === (string) $request->employee_id && $user->employee_id !== null) {
            return null;
        }
        if ($request->status === 'pending_supervisor') {
            // Supervisors for people in their scope; HR roles (organisation scope) may stand in for
            // an absent supervisor, and another person then gives the HR decision.
            $scope = $user->visibleEmployeeIds();
            $inScope = $scope === null || in_array((string) $request->employee_id, array_map('strval', $scope), true);

            return $user->may('leave_approval', 'update') && $inScope ? 'supervisor' : null;
        }
        if ($request->status === 'pending_hr' && $user->may('leave_admin', 'update') && $request->supervisor_decided_by !== $user->id
            && $user->coversEmployee((string) $request->employee_id)) {
            return 'hr';
        }

        return null;
    }

    private function finish(LeaveRequest $request, User $user): array
    {
        $request->setRelation('employee', Employee::whereKey($request->employee_id)->lockForUpdate()->firstOrFail());
        // Recheck: balance, overlaps and the schedule may have changed since the request.
        $check = $this->check($request->employee, $request->type, $request->start_date->toDateString(), $request->end_date->toDateString(), $request->id);
        if (isset($check['error'])) {
            return $check;
        }
        $request->days = $check['days'];
        $request->status = 'approved';
        $request->save();
        LeaveRecord::create([
            'employee_id' => $request->employee_id, 'start_date' => $request->start_date->toDateString(),
            'end_date' => $request->end_date->toDateString(), 'category' => $request->type->code,
            'leave_type_id' => $request->leave_type_id, 'days' => $request->days, 'leave_request_id' => $request->id,
            'approval_reference' => 'Leave request #'.$request->id, 'created_by' => $user->id,
        ]);

        return ['status' => 'approved'];
    }

    public function decide(User $user, LeaveRequest $request, string $decision, ?string $note, ?int $taskId): array
    {
        $result = DB::transaction(function () use ($user, $request, $decision, $note, $taskId) {
            $request = LeaveRequest::with(['employee', 'type'])->lockForUpdate()->findOrFail($request->id);

            if (! $request->isPending()) {
                return ['error' => 'ALREADY_DECIDED', 'status' => 409];
            }
            if ($route = $this->workflow->route($request)) {
                $this->workflow->decide($request, $route, $user, $taskId, $decision, $note, fn () => $this->finish($request, $user));
                Audit::record(Audit::actorFor($user), 'leave.workflow_decision', 'leave-request:'.$request->id,
                    ['task' => $taskId, 'decision' => $decision, 'status' => $request->status]);

                return ['status' => $request->status, 'workflow' => true, 'returned' => $decision === 'return'];
            }
            if ($taskId !== null || ! in_array($decision, ['approve', 'reject'], true)) {
                return ['error' => 'INVALID', 'status' => 422];
            }
            $approve = $decision === 'approve';
            $step = $this->decisionFor($user, $request);
            if (! $step) {
                return ['error' => (string) $user->employee_id === (string) $request->employee_id ? 'SELF_ENTRY_NOT_ALLOWED'
                    : ($request->supervisor_decided_by === $user->id ? 'SAME_DECIDER' : 'FORBIDDEN'), 'status' => 403];
            }
            $now = now()->format('Y-m-d H:i:s.v');
            if ($step === 'supervisor') {
                $request->fill(['supervisor_decided_by' => $user->id, 'supervisor_decided_at' => $now, 'supervisor_note' => $note]);
            } else {
                $request->fill(['hr_decided_by' => $user->id, 'hr_decided_at' => $now, 'hr_note' => $note]);
            }
            $final = $approve && ($step === 'hr' || ! $request->type->hr_approval);
            if ($final) {
                $result = $this->finish($request, $user);
                if (isset($result['error'])) {
                    return $result;
                }
            } else {
                $request->status = $approve ? 'pending_hr' : 'rejected';
                $request->save();
            }
            Audit::record(Audit::actorFor($user), $approve ? 'leave.approved' : 'leave.rejected', 'leave-request:'.$request->id,
                ['step' => $step, 'status' => $request->status, 'employee' => $request->employee_id,
                    // A stand-in decides on behalf of the supervisor who is away.
                    'acting_for' => $user->actingForEmployee((string) $request->employee_id)?->username]);

            return ['status' => $request->status];
        });
        if (! isset($result['error'])) {
            $fresh = LeaveRequest::with(['employee', 'type'])->find($request->id);
            $this->notifyDeciders($fresh, $user);
            $outcome = match ($fresh->status) {
                'approved' => 'approved',
                'rejected' => 'not approved',
                default => ! empty($result['workflow'])
                    ? ($result['returned'] ? 'returned for changes' : 'advanced to the next step')
                    : 'approved by '.$user->display_name.', now waiting for HR',
            };
            app(Notifier::class)->safely(fn (Notifier $n) => $n->send(
                $n->accountsOf((string) $fresh->employee_id, [$user->id])->pluck('id')->push((int) $fresh->requested_by)->reject(fn ($id) => $id === (int) $user->id),
                'leave.'.$fresh->status, 'Leave request '.$outcome, $this->leaveText($fresh).($note ? ' — '.$note : ''), '/my-leave?request='.$fresh->id));
        }

        return $result;
    }

    /** Tells whoever gives the next decision (supervisor or HR) that a request waits for them. */
    private function notifyDeciders(LeaveRequest $request, User $actor): void
    {
        $step = ['pending_supervisor' => 'supervisor', 'pending_hr' => 'hr'][$request->status] ?? null;
        if (! $step || $this->workflow->route($request)) {
            return;
        }
        app(Notifier::class)->safely(function (Notifier $n) use ($request, $actor, $step) {
            $request->loadMissing(['employee', 'type']);
            [$module, $action] = $step === 'supervisor' ? ['leave_approval', 'update'] : ['leave_admin', 'update'];
            $n->send($n->approvers($module, $action, (string) $request->employee_id, [$actor->id], fn (User $u) => $this->decisionFor($u, $request) === $step),
                'leave.pending_'.$step, 'Leave request from '.($request->employee?->display_name ?? $request->employee_id).' to '.($step === 'hr' ? 'decide (HR)' : 'decide'),
                $this->leaveText($request), '/leave?request='.$request->id);
        });
    }

    private function leaveText(LeaveRequest $request): string
    {
        $days = rtrim(rtrim(number_format((float) $request->days, 1), '0'), '.');

        return ($request->type?->name ?? 'Leave').' · '.Notifier::dates($request->start_date->toDateString(), $request->end_date->toDateString())
            .' · '.$days.' day'.($days === '1' ? '' : 's');
    }

    /**
     * Officers cancel their own pending requests. HR cancels any pending or approved request;
     * the leave record is then marked cancelled (kept), which gives the days back.
     */
    public function cancel(User $user, LeaveRequest $request, ?string $note): array
    {
        return DB::transaction(function () use ($user, $request, $note) {
            $request = LeaveRequest::lockForUpdate()->findOrFail($request->id);
            $own = $user->employee_id !== null && (string) $user->employee_id === (string) $request->employee_id;
            if (! $request->isPending() && $request->status !== 'approved') {
                return ['error' => 'ALREADY_DECIDED', 'status' => 409];
            }
            $allowed = ($own && $request->isPending()) || ($user->may('leave_admin', 'delete') && ! $own);
            if (! $allowed) {
                // Approved leave is cancelled by HR (another HR officer for HR's own leave).
                return ['error' => $own ? 'CANCEL_BY_HR' : 'FORBIDDEN', 'status' => 403];
            }
            $now = now()->format('Y-m-d H:i:s.v');
            $this->workflow->cancel($request, $user);
            if ($request->status === 'approved') {
                $ids = LeaveRecord::current()->where('leave_request_id', $request->id)->pluck('id')->all();
                LeaveRecord::current()->where('leave_request_id', $request->id)->update(['cancelled_by' => $user->id, 'cancelled_at' => $now]);
                \App\Services\Microsoft\OutlookCalendar::soon($ids); // take it out of Outlook
            }
            $request->fill(['status' => 'cancelled', 'cancelled_by' => $user->id, 'cancelled_at' => $now, 'cancel_note' => $note])->save();
            Audit::record(Audit::actorFor($user), 'leave.cancelled', 'leave-request:'.$request->id, ['employee' => $request->employee_id]);
            if (! $own) {
                app(Notifier::class)->safely(fn (Notifier $n) => $n->send($n->accountsOf((string) $request->employee_id, [$user->id]),
                    'leave.cancelled', 'Leave cancelled by '.$user->display_name, $this->leaveText($request->load('type')).($note ? ' — '.$note : ''), '/my-leave?request='.$request->id));
            }

            return ['status' => 'cancelled'];
        });
    }

    /**
     * Year end: each person's unused days of $year - 1, up to the type's carry-over limit,
     * become carried-over days in $year. Running it again recalculates.
     */
    public function carryOver(User $actor, int $year): int
    {
        $types = LeaveType::where('tracks_balance', true)->whereNotNull('max_carry_over')->get();
        // Within the actor's scope (HR: their organisation).
        $ids = Employee::where('employment_status', 'active')
            ->tap(fn ($q) => $actor->limitToVisible($q))
            ->pluck('employee_id')->map(fn ($id) => (string) $id)->all();
        $previous = $this->balances($ids, $year - 1);
        $count = 0;
        DB::transaction(function () use ($types, $ids, $previous, $year, $actor, &$count) {
            foreach ($ids as $id) {
                foreach ($types as $type) {
                    $left = $previous[$id][$type->id] ?? null;
                    // Unused days only: pending requests of last year are not counted as used.
                    $unused = $left ? $left['available'] + $left['pending'] : 0;
                    $carry = round(max(0, min($unused, (float) $type->max_carry_over)), 1);
                    $row = LeaveEntitlement::firstOrNew(['employee_id' => $id, 'leave_type_id' => $type->id, 'year' => $year]);
                    if (! $row->exists) {
                        $row->entitled_days = $type->default_days;
                    }
                    if (! $row->exists && $carry == 0) {
                        continue;
                    }
                    $row->carried_over_days = $carry;
                    $row->updated_by = $actor->id;
                    $row->save();
                    $count++;
                }
            }
        });
        Audit::record(Audit::actorFor($actor), 'leave.carried_over', 'year:'.$year, ['balances' => $count]);

        return $count;
    }

    public static function today(): string
    {
        return Carbon::now(config('attendance.timezone'))->toDateString();
    }
}
