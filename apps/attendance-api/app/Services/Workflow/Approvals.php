<?php

namespace App\Services\Workflow;

use App\Models\User;
use App\Services\Notifications\Notifier;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Runs one request through its workflow. The version and the people named are fixed when the
 * request starts; whether they still hold that authority is checked again at each decision.
 *
 * The request itself (a leave request, a manager change) belongs to its own service. That service
 * passes $finish to decide(): it runs in the same transaction once the last step is done, so its
 * own checks (leave balance, Entra) can still stop the approval by throwing.
 */
final class Approvals
{
    public function __construct(private Workflows $workflows, private StepResolver $resolver, private Notifier $notifier) {}

    /**
     * @param  array{subject_id: int, unit_id: int, applicant_id: ?string, title: string, link: string, new_manager_id?: ?string, leave_type_id?: ?int}  $data
     * @return int|null approval request ID; null when no published workflow covers the unit
     */
    public function start(string $type, array $data, User $requester): ?int
    {
        $route = $this->workflows->for($type, $data['unit_id']);
        if (! $route) {
            return null;
        }
        // A leave type outside the route's scope must not create a request with no tasks.
        if ($type === 'leave' && ! $this->workflows->steps((int) $route->id)->contains(
            fn ($step) => $step->leave_type_id === null || (int) $step->leave_type_id === (int) ($data['leave_type_id'] ?? 0)
        )) {
            return null;
        }
        [$id, $task] = DB::transaction(function () use ($type, $data, $requester, $route) {
            $id = DB::table('approval_requests')->insertGetId(['route_id' => $route->id, 'request_type' => $type, 'status' => 'in_progress',
                'requested_by' => $requester->id, 'created_at' => Workflows::now()] + $data);
            Audit::record(Audit::actorFor($requester), 'approval.started', 'approval:'.$id, ['type' => $type, 'subject' => $data['subject_id'], 'workflow' => (int) $route->id]);

            return [$id, $this->plan($this->request($id))];
        });
        $this->tell($task);

        return $id;
    }

    /** A task's own action wins over its step's (see StepResolver::plan). */
    private static function columns(): array
    {
        return ['t.*', 's.name', 's.who', 's.party_id', 's.remind_days', DB::raw('COALESCE(t.action, s.action) as action')];
    }

    public function request(int $id, bool $lock = false): object
    {
        return DB::table('approval_requests')->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first()
            ?? throw new WorkflowException('NOT_FOUND', 'This request no longer exists.', 404);
    }

    /** @return Collection<int, object> this round's steps with their names */
    public function tasks(object $request): Collection
    {
        return DB::table('approval_tasks as t')->join('approval_route_steps as s', 's.id', '=', 't.step_id')
            ->where('t.request_id', $request->id)->where('t.round', $request->round)->orderBy('t.position')
            ->get(self::columns());
    }

    private function plan(object $request): ?object
    {
        foreach ($this->resolver->plan($this->workflows->steps((int) $request->route_id), $request) as $row) {
            DB::table('approval_tasks')->insert(['request_id' => $request->id, 'round' => $request->round, 'step_id' => $row['step']->id,
                'position' => $row['step']->position, 'status' => $row['status'], 'assigned_to' => $row['assigned_to'],
                'reason' => $row['reason'],
                'action' => $row['action'] === $row['step']->action ? null : $row['action']]);
        }

        return $this->open($request);
    }

    /** Opens the next waiting step. Null: none left. */
    private function open(object $request): ?object
    {
        $next = $this->tasks($request)->firstWhere('status', 'waiting');
        if (! $next) {
            return null;
        }
        DB::table('approval_tasks')->where('id', $next->id)->update(['status' => 'open', 'opened_at' => Workflows::now(),
            'due_on' => self::workday((int) $next->remind_days), 'needs_review' => ! $this->valid($next, $request)]);

        return $this->task((int) $next->id);
    }

    public function task(int $id): object
    {
        return DB::table('approval_tasks as t')->join('approval_route_steps as s', 's.id', '=', 't.step_id')->where('t.id', $id)
            ->first(self::columns())
            ?? throw new WorkflowException('NOT_FOUND', 'This step no longer exists.', 404);
    }

    /** Can someone still take this step? */
    private function valid(object $task, object $request): bool
    {
        if ($task->assigned_to === null) {
            return ! in_array($task->who, StepResolver::SINGLE, true) && $this->eligible($task, $request)->isNotEmpty();
        }

        return ($task->reassigned || $this->resolver->stillHolds($task, (string) $task->assigned_to))
            && $this->eligible($task, $request)->isNotEmpty();
    }

    /** @return Collection<int, User> */
    private function eligible(object $task, object $request): Collection
    {
        $before = $task->action === 'complete' ? $this->deciders($request) : [];

        return $this->resolver->users($task, $request, $task->assigned_to === null ? null : (string) $task->assigned_to)
            ->reject(fn (User $u) => in_array((int) $u->id, $before, true))->values();
    }

    /** @return list<int> accounts that already decided a step in this round, and those they acted for */
    private function deciders(object $request): array
    {
        return $this->tasks($request)->flatMap(fn ($t) => [$t->decided_by, $t->acting_for])->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * May this user decide the step now? Null if not; otherwise the account they act for (0: themselves).
     */
    public function authority(User $user, object $task, object $request): ?int
    {
        if (! $user->active || $request->status !== 'in_progress' || $task->status !== 'open' || ! $this->valid($task, $request)
            || StepResolver::locked($user, $task, $request) !== null) {
            return null;
        }
        if ($this->eligible($task, $request)->contains(fn (User $u) => (int) $u->id === (int) $user->id)) {
            return 0;
        }
        if ($task->assigned_to === null || ($task->action === 'complete' && in_array((int) $user->id, $this->deciders($request), true))) {
            return null;
        }

        return $this->resolver->standIns((string) $task->assigned_to)[(int) $user->id] ?? null;
    }

    /** @return list<string> */
    public static function decisions(object $task): array
    {
        return match ($task->action) {
            'approve' => ['approve', 'return', 'reject'],
            'recommend' => $task->who === 'new_manager' ? ['approve', 'reject'] : ['approve', 'return'],
            default => ['approve', 'return'],
        };
    }

    /**
     * @param  callable(object): void|null  $finish  runs when the last step is approved
     * @return string the request's status after the decision
     */
    public function decide(User $user, int $taskId, string $decision, ?string $note = null, ?callable $finish = null): string
    {
        [$request, $next] = DB::transaction(function () use ($user, $taskId, $decision, $note, $finish) {
            // The request row is the lock: two team members deciding at once make one decision.
            $request = $this->request((int) $this->task($taskId)->request_id, true);
            $task = $this->task($taskId);
            if ($request->status !== 'in_progress' || $task->status !== 'open' || (int) $task->round !== (int) $request->round) {
                throw new WorkflowException('ALREADY_DECIDED', 'This step was already decided.', 409);
            }
            $for = $this->authority($user, $task, $request);
            if ($for === null) {
                throw new WorkflowException(StepResolver::locked($user, $task, $request) ?? 'FORBIDDEN', 'You cannot decide this step.', 403);
            }
            if (! in_array($decision, self::decisions($task), true)) {
                throw new WorkflowException('INVALID', 'This decision does not apply to this step.');
            }
            if ($decision !== 'approve' && ! filled($note)) {
                throw new WorkflowException('NOTE_REQUIRED', 'Say why, so the person knows what to do.');
            }
            DB::table('approval_tasks')->where('id', $taskId)->update(['status' => 'done', 'decision' => $decision, 'decided_by' => $user->id,
                'acting_for' => $for ?: null, 'decided_at' => Workflows::now(), 'note' => $note]);
            Audit::record(Audit::actorFor($user), 'approval.'.$decision, 'approval:'.$request->id,
                ['step' => $task->name, 'position' => (int) $task->position, 'round' => (int) $request->round, 'acting_for' => $for ?: null]);
            $next = $decision === 'approve' ? $this->open($request) : null;
            if (! $next) {
                $status = ['approve' => 'approved', 'reject' => 'rejected', 'return' => 'returned'][$decision];
                if ($status === 'approved' && ! $this->tasks($request)->contains(fn ($t) => $t->action === 'approve' && $t->decision === 'approve')) {
                    throw new WorkflowException('NO_APPROVAL', 'No step approved this request.', 409);
                }
                $this->close($request, $status);
                if ($status === 'approved' && $finish) {
                    $finish($this->request((int) $request->id));
                }
            }

            return [$this->request((int) $request->id), $next];
        });
        $this->tell($next);

        return $request->status;
    }

    private function close(object $request, string $status): void
    {
        DB::table('approval_tasks')->where('request_id', $request->id)->whereIn('status', ['open', 'waiting'])->update(['status' => 'cancelled']);
        DB::table('approval_requests')->where('id', $request->id)->update(['status' => $status, 'finished_at' => $status === 'returned' ? null : Workflows::now()]);
    }

    /** After a return: the same workflow version, from the first step. */
    public function resubmit(int $id, User $actor): void
    {
        $task = DB::transaction(function () use ($id, $actor) {
            $request = $this->request($id, true);
            if ($request->status !== 'returned') {
                throw new WorkflowException('NOT_RETURNED', 'Only a returned request can be sent again.', 409);
            }
            DB::table('approval_requests')->where('id', $id)->update(['status' => 'in_progress', 'round' => (int) $request->round + 1]);
            Audit::record(Audit::actorFor($actor), 'approval.resubmitted', 'approval:'.$id, ['round' => (int) $request->round + 1]);

            return $this->plan($this->request($id));
        });
        $this->tell($task);
    }

    /** The calling service decides who may cancel. */
    public function cancel(int $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor) {
            $request = $this->request($id, true);
            if (! in_array($request->status, ['in_progress', 'returned'], true)) {
                throw new WorkflowException('ALREADY_DECIDED', 'This request is already finished.', 409);
            }
            $this->close($request, 'cancelled');
            Audit::record(Audit::actorFor($actor), 'approval.cancelled', 'approval:'.$id);
        });
    }

    /** Gives an open step to someone else. Whoever reassigns cannot take it themselves. */
    public function reassign(User $actor, int $taskId, string $employee, string $reason): void
    {
        $task = DB::transaction(function () use ($actor, $taskId, $employee, $reason) {
            $request = $this->request((int) $this->task($taskId)->request_id, true);
            $task = $this->task($taskId);
            if (! $actor->may('workflows', 'update') || ! $actor->coversUnit((int) $request->unit_id)) {
                throw new WorkflowException('FORBIDDEN', 'You cannot reassign this step.', 403);
            }
            if ($request->status !== 'in_progress' || $task->status !== 'open') {
                throw new WorkflowException('ALREADY_DECIDED', 'This step was already decided.', 409);
            }
            $new = clone $task;
            $new->assigned_to = $employee;
            $new->reassigned = true;
            if ((string) $actor->employee_id === $employee || $this->eligible($new, $request)->isEmpty()) {
                throw new WorkflowException('NOT_ELIGIBLE', 'This person cannot take the step: they need an active login, and cannot be you, the applicant, the requester or (for a last check) someone who already decided.');
            }
            DB::table('approval_tasks')->where('id', $taskId)->update(['assigned_to' => $employee, 'reassigned' => true, 'needs_review' => false,
                'late' => false, 'reminded_on' => null, 'due_on' => self::workday((int) $task->remind_days), 'reason' => mb_substr($reason, 0, 200)]);
            Audit::record(Audit::actorFor($actor), 'approval.reassigned', 'approval:'.$request->id,
                ['step' => $task->name, 'from' => $task->assigned_to, 'to' => $employee, 'reason' => $reason]);

            return $this->task($taskId);
        });
        $this->tell($task);
    }

    /**
     * Hourly: steps whose person can no longer take them go to the review queue; steps past their
     * date get one reminder, then show as late. Time never decides anything.
     *
     * @return array{review: int, reminded: int, late: int}
     */
    public function sweep(): array
    {
        $counts = ['review' => 0, 'reminded' => 0, 'late' => 0];
        $today = Carbon::now(config('attendance.timezone'));
        foreach (DB::table('approval_tasks')->where('status', 'open')->orderBy('id')->pluck('id') as $id) {
            $task = $this->task((int) $id);
            $request = $this->request((int) $task->request_id);
            $change = [];
            $valid = $this->valid($task, $request);
            if ($valid === (bool) $task->needs_review) {
                $change['needs_review'] = ! $valid;
                $counts['review'] += $valid ? 0 : 1;
            }
            if ($valid && $today->isWeekday() && ! $task->late && $task->due_on && substr($task->due_on, 0, 10) < $today->toDateString()) {
                $change += $task->reminded_on ? ['late' => true]
                    : ['reminded_on' => $today->toDateString(), 'due_on' => self::workday((int) $task->remind_days)];
                $counts[$task->reminded_on ? 'late' : 'reminded']++;
            }
            // Still open: someone may have decided it since it was read.
            if ($change && DB::table('approval_tasks')->where('id', $id)->where('status', 'open')->update($change)) {
                $this->tell($this->task((int) $id), true);
            }
        }

        return $counts;
    }

    private function tell(?object $task, bool $again = false): void
    {
        if (! $task) {
            return;
        }
        $this->notifier->safely(function (Notifier $n) use ($task, $again) {
            $request = $this->request((int) $task->request_id);
            $group = 'approval-task:'.$task->id;
            if ($task->needs_review || $task->late) {
                $n->send($this->resolver->holders('workflows', 'update', (int) $request->unit_id), 'approval.review', ($task->needs_review ? 'Nobody can take a step: ' : 'A step is late: ').$request->title,
                    $task->name, '/workflows', $group.':review');
            }
            if (! $task->needs_review) {
                $users = $this->eligible($task, $request)->pluck('id')->all();
                if ($task->assigned_to !== null) {
                    $users = array_merge($users, array_keys($this->resolver->standIns((string) $task->assigned_to)));
                }
                $n->send($users, 'approval.waiting', ($again ? 'Reminder: ' : '').$request->title, $task->name,
                    $request->request_type === 'leave' ? '/leave?request='.$request->subject_id : $request->link, $group);
            }
        });
    }

    /** The date $days weekdays from today (public holidays are not left out). */
    private static function workday(int $days): string
    {
        return Carbon::now(config('attendance.timezone'))->addWeekdays($days)->toDateString();
    }
}
