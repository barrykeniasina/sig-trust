<?php

namespace App\Services\Leave;

use App\Models\ActingSupervisor;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Workflow\Approvals;
use App\Services\Workflow\StepResolver;
use App\Services\Workflow\WorkflowException;
use App\Services\Workflow\Workflows;
use Illuminate\Support\Facades\DB;

/** Connects leave to its saved workflow. Never resolve an existing request from today's route. */
final class LeaveWorkflow
{
    public function __construct(private Approvals $engine, private Workflows $workflows, private StepResolver $resolver) {}

    /** 'off', 'check' or 'on' (ATTENDANCE_LEAVE_WORKFLOW). */
    public static function mode(): string
    {
        $mode = strtolower(trim((string) config('attendance.leave_workflow')));

        return in_array($mode, ['check', 'on'], true) ? $mode : 'off';
    }

    public function start(LeaveRequest $leave, Employee $employee, User $actor): bool
    {
        if (self::mode() !== 'on' || $leave->type->code !== 'annual' || ! $employee->department_id) {
            return false;
        }
        $id = $this->engine->start('leave', [
            'subject_id' => $leave->id, 'unit_id' => $employee->department_id, 'applicant_id' => $leave->employee_id,
            'leave_type_id' => $leave->leave_type_id, 'title' => mb_substr('Annual leave for '.$employee->display_name, 0, 200), 'link' => '/leave',
        ], $actor);
        if (! $id) {
            return false;
        }
        $this->syncPending($leave, $this->engine->request($id));

        return true;
    }

    /**
     * Check mode: keep who the published workflow would have asked, next to who was really asked.
     * Nobody is told, and a failure here never stops the request.
     *
     * @param  list<string>  $asked  names the present approval asked first; empty: HR
     */
    public function check(LeaveRequest $leave, Employee $employee, User $actor, array $asked): void
    {
        if (self::mode() !== 'check' || $leave->type->code !== 'annual' || ! $employee->department_id) {
            return;
        }
        try {
            $route = $this->workflows->for('leave', (int) $employee->department_id);
            $plan = $route ? $this->resolver->plan($this->workflows->steps((int) $route->id), (object) ['request_type' => 'leave',
                'unit_id' => (int) $employee->department_id, 'applicant_id' => $leave->employee_id, 'new_manager_id' => null,
                'leave_type_id' => $leave->leave_type_id, 'requested_by' => $actor->id]) : [];
            if (! $plan) {
                return;
            }
            DB::table('leave_workflow_checks')->insert(['leave_request_id' => $leave->id, 'route_id' => $route->id,
                'unit_id' => $employee->department_id, 'created_at' => Workflows::now(),
                'unresolved' => collect($plan)->contains(fn ($row) => $row['needs_review']),
                'plan' => json_encode(['asked' => $asked, 'steps' => array_map(fn ($row) => [
                    'name' => $row['step']->name, 'action' => $row['action'], 'skipped' => $row['status'] === 'skipped',
                    'needs_review' => $row['needs_review'], 'reason' => $row['reason'],
                    'people' => $row['users']->take(10)->pluck('display_name')->values()->all(), 'count' => $row['users']->count(),
                ], $plan)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function route(LeaveRequest $leave): ?object
    {
        return DB::table('approval_requests')->where('request_type', 'leave')->where('subject_id', $leave->id)->first();
    }

    private function current(object $route): object
    {
        return $this->engine->tasks($route)->firstWhere('status', 'open')
            ?? throw new WorkflowException('NO_OPEN_STEP', 'No step is open.', 409);
    }

    private function syncPending(LeaveRequest $leave, object $route): void
    {
        $task = $this->current($route);
        $leave->status = $task->action === 'complete' || $task->who === 'hr' ? 'pending_hr' : 'pending_supervisor';
        $leave->save();
    }

    /** Officers with only an assigned task see just that request, including across units. */
    public function assigned(User $user): array
    {
        return array_keys($this->open($user));
    }

    /**
     * The steps this user can decide now. Cheap checks first: most open steps belong to others.
     *
     * @return array<int, array{task: object, for: int}> by leave request; for: the account they act for (0: themselves)
     */
    public function open(User $user): array
    {
        $out = [];
        $teams = [];
        [$module, $action] = Workflows::TYPES['leave']['hr'];
        $standsIn = ActingSupervisor::inForce()->where('acting_user_id', $user->id)->exists();
        $steps = DB::table('approval_requests as r')->join('approval_tasks as t', fn ($j) => $j->on('t.request_id', '=', 'r.id')->on('t.round', '=', 'r.round'))
            ->join('approval_route_steps as s', 's.id', '=', 't.step_id')
            ->where('r.request_type', 'leave')->where('r.status', 'in_progress')->where('t.status', 'open')
            ->get(['r.id', 'r.unit_id', 't.assigned_to', 's.who', 's.party_id']);
        foreach ($steps as $step) {
            $possible = match (true) {
                $step->assigned_to !== null => $standsIn || (string) $step->assigned_to === (string) $user->employee_id,
                $step->who === 'hr' => $user->may($module, $action) && $user->coversUnit((int) $step->unit_id),
                default => $user->employee_id !== null && $step->party_id !== null
                    && in_array((string) $user->employee_id, $teams[$step->party_id] ??= $this->resolver->members((int) $step->party_id), true),
            };
            if (! $possible) {
                continue;
            }
            $route = $this->engine->request((int) $step->id);
            $task = $this->engine->tasks($route)->firstWhere('status', 'open');
            // The engine decides, here as when the decision is made.
            if ($task && ($for = $this->engine->authority($user, $task, $route)) !== null) {
                $out[(int) $route->subject_id] = ['task' => $task, 'for' => $for];
            }
        }

        return $out;
    }

    public function details(LeaveRequest $leave, User $user): ?array
    {
        $route = $this->route($leave);
        if (! $route) {
            return null;
        }
        $task = $route->status === 'in_progress' ? $this->current($route) : null;
        $may = $task && $this->engine->authority($user, $task, $route) !== null;
        $history = DB::table('approval_tasks as t')->join('approval_route_steps as s', 's.id', '=', 't.step_id')
            ->join('users as u', 'u.id', '=', 't.decided_by')->where('t.request_id', $route->id)
            ->orderBy('t.round')->orderBy('t.position')->get(['s.name', DB::raw('COALESCE(t.action, s.action) as action'), 'u.display_name as actor', 't.decision', 't.note', 't.round']);

        return ['name' => $route->status === 'returned' ? 'Returned for changes' : $task?->name,
            'returned' => $route->status === 'returned', 'history' => $history,
            'task_id' => $may ? (int) $task->id : null, 'action' => $task?->action,
            'decisions' => $may ? Approvals::decisions($task) : []];
    }

    /** Caller holds the leave row lock. A stale click must never decide the next task. */
    public function decide(LeaveRequest $leave, object $route, User $user, ?int $taskId, string $decision, ?string $note, callable $finish): void
    {
        $task = $this->current($route);
        if ((int) $task->id !== $taskId) {
            throw new WorkflowException('ALREADY_DECIDED', 'Reload the current step.', 409);
        }
        $status = $this->engine->decide($user, $taskId, $decision, $note, function () use ($finish) {
            $result = $finish();
            if (isset($result['error'])) {
                throw new WorkflowException($result['error'], 'Leave checks failed.', $result['status']);
            }
        });
        if ($decision !== 'return' && $task->action !== 'recommend') {
            $prefix = $task->action === 'complete' || $task->who === 'hr' ? 'hr' : 'supervisor';
            $leave->fill([$prefix.'_decided_by' => $user->id, $prefix.'_decided_at' => now(), $prefix.'_note' => $note]);
        }
        if ($status === 'in_progress') {
            $this->syncPending($leave, $route);
        } else {
            $leave->status = $status === 'returned' ? 'pending_supervisor' : $status;
            $leave->save();
        }
    }

    public function resubmit(LeaveRequest $leave, User $user, ?string $reason): void
    {
        $route = $this->route($leave);
        if (! $route || $route->status !== 'returned' || (int) $leave->requested_by !== (int) $user->id
            || $user->employee_id !== $leave->employee_id || ! $leave->isPending()) {
            throw new WorkflowException('NOT_RETURNED', 'Cannot resubmit this request.', 409);
        }
        $leave->fill(['reason' => $reason, 'supervisor_decided_by' => null, 'supervisor_decided_at' => null,
            'supervisor_note' => null, 'hr_decided_by' => null, 'hr_decided_at' => null, 'hr_note' => null]);
        $this->engine->resubmit((int) $route->id, $user);
        $this->syncPending($leave, $this->engine->request((int) $route->id));
    }

    public function cancel(LeaveRequest $leave, User $user): void
    {
        if ($leave->isPending() && ($route = $this->route($leave))) {
            $this->engine->cancel((int) $route->id, $user);
        }
    }
}
