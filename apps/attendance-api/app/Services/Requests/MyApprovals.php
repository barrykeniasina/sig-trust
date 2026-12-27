<?php

namespace App\Services\Requests;

use App\Models\AbsenceReason;
use App\Models\CardClockIn;
use App\Models\CorrectionRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Leave\LeaveService;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What one reviewer can decide now: leave steps, corrections and absence or lateness reasons.
 * Read only. Each decision is made on its own page, which checks the authority again.
 * Reasons, notes, form answers and documents stay there too.
 */
final class MyApprovals
{
    public function __construct(private readonly LeaveService $leave) {}

    /** @return list<string> the kinds this account may be asked to decide */
    public static function sources(User $user): array
    {
        $reviews = fn (string $module) => $user->may($module) && $user->may($module, 'update');

        return array_values(array_filter(MyRequests::SOURCES, fn ($source) => match ($source) {
            'leave' => $user->may('leave_approval', 'update') || $user->may('leave_admin', 'update')
                || ($user->employee_id !== null && $user->takesApprovals()) || $user->actingFor()->isNotEmpty(),
            'correction' => $reviews('attendance_review'),
            'absence' => $reviews('absence'),
        }));
    }

    /** @return Collection<int, array<string, mixed>> overdue first, then the longest waiting */
    public function all(User $user): Collection
    {
        return collect(self::sources($user))->flatMap(fn ($source) => $this->of($user, $source))
            ->sortBy([['late', 'desc'], ['at', 'asc'], ['reference', 'asc']])->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function of(User $user, string $source): Collection
    {
        return match ($source) {
            'leave' => $this->steps($user)->concat($this->present($user)),
            'correction' => $this->reviews($user, $source, CorrectionRequest::class, 'requested_by', 'AC'),
            'absence' => $this->reviews($user, $source, AbsenceReason::class, 'submitted_by', 'AR'),
        };
    }

    /** Clock-in photos this account may check. They are decided together on the corrections page. */
    public function photos(User $user): ?int
    {
        return $user->may('attendance_review') && $user->may('attendance_review', 'update')
            ? CardClockIn::where('outcome', 'recorded')->where('review', 'needs_review')->tap(fn ($q) => $user->limitToVisible($q))
                ->when($user->employee_id, fn ($q, $id) => $q->where('employee_id', '<>', $id))
                ->where(fn ($q) => $q->whereNull('rejected_by')->orWhere('rejected_by', '<>', Audit::actorFor($user)))->count()
            : null;
    }

    private function leaves()
    {
        return LeaveRequest::with(['type', 'employee.department'])->whereIn('status', LeaveRequest::PENDING)
            ->select(['id', 'employee_id', 'leave_type_id', 'start_date', 'end_date', 'status', 'created_at', 'supervisor_decided_by']);
    }

    /** Workflow steps, in any ministry: a step opens this one request and nothing else. */
    private function steps(User $user): Collection
    {
        $open = $this->leave->workflow->open($user);
        if (! $open) {
            return collect();
        }
        $names = User::whereIn('id', array_filter(array_column($open, 'for')) ?: [0])->pluck('display_name', 'id');

        return $this->leaves()->whereInList('id', array_keys($open))->get()->toBase()->map(function (LeaveRequest $r) use ($open, $names) {
            ['task' => $task, 'for' => $for] = $open[$r->id];

            return $this->leaveRow($r, $task->name, $task->opened_at, $names[$for] ?? null) + ['late' => (bool) $task->late,
                'due' => $task->due_on ? substr((string) $task->due_on, 0, 10) : null,
                'action' => ['recommend' => 'Recommend', 'complete' => 'Check and complete'][$task->action] ?? 'Approve'];
        });
    }

    /** Requests on no workflow: the supervisor decides, then HR. */
    private function present(User $user): Collection
    {
        if (! $user->may('leave_approval')) {
            return collect(); // their queue is not open to this account either
        }

        return $this->leaves()->tap(fn ($q) => $user->limitToVisible($q))
            ->whereNotExists(fn ($q) => $q->from('approval_requests')->where('request_type', 'leave')->whereColumn('subject_id', 'leave_requests.id'))
            ->get()->toBase()->map(function (LeaveRequest $r) use ($user) {
                $step = $this->leave->decisionFor($user, $r);

                return $step === null ? null : $this->leaveRow($r, $step === 'hr' ? 'HR' : 'Supervisor', $r->created_at,
                    $step === 'supervisor' ? $user->actingForEmployee((string) $r->employee_id)?->display_name : null)
                    + ['late' => false, 'due' => null, 'action' => 'Approve'];
            })->filter()->values();
    }

    private function leaveRow(LeaveRequest $r, string $stage, $since, ?string $for): array
    {
        return $this->row($r, 'leave', $r->type->code === 'annual' ? 'AL' : 'LV', $r->type->name,
            MyRequests::dates($r->start_date, $r->end_date), $stage, $since, $for);
    }

    /** The same rule as the canDecide of each page: in scope, never one's own, never one they sent in. */
    private function reviews(User $user, string $source, string $model, string $sender, string $prefix): Collection
    {
        return $model::with('employee.department')->where('status', 'pending')->tap(fn ($q) => $user->limitToVisible($q))
            ->when($user->employee_id, fn ($q, $id) => $q->where('employee_id', '<>', $id))->where($sender, '<>', $user->id)
            ->get()->toBase()->map(fn ($r) => $this->row($r, $source, $prefix,
                $source === 'correction' ? 'Attendance correction' : ($r->kind === 'late' ? 'Lateness reason' : 'Absence reason'),
                $source === 'correction' ? MyRequests::CORRECTIONS[$r->kind] ?? $r->kind : MyRequests::dates($r->start_date, $r->end_date),
                'Review', $r->created_at, $user->actingForEmployee((string) $r->employee_id)?->display_name)
                + ['late' => false, 'due' => null, 'action' => 'Review']);
    }

    private function row($r, string $source, string $prefix, string $title, string $detail, string $stage, $since, ?string $for): array
    {
        $since = Carbon::parse($since ?? $r->created_at);

        return ['source' => $source, 'id' => (int) $r->id, 'reference' => $prefix.'-'.$r->id, 'title' => $title, 'detail' => $detail,
            'officer' => $r->employee?->display_name ?? $r->employee_id, 'unit' => $r->employee?->department?->name,
            'stage' => $stage, 'at' => $since->timestamp, 'since' => MyRequests::when($since), 'acting_for' => $for];
    }
}
