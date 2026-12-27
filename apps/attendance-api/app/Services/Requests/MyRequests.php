<?php

namespace App\Services\Requests;

use App\Models\AbsenceReason;
use App\Models\CorrectionRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One officer's own leave, corrections and absence or lateness reasons in one list.
 * Read only: each request is still sent, corrected, decided and cancelled on its own page.
 */
final class MyRequests
{
    public const SOURCES = ['leave', 'correction', 'absence'];

    /** The five statuses shown to officers. */
    public const STATUSES = ['pending', 'returned', 'approved', 'rejected', 'cancelled'];

    private const REVIEWER = 'Supervisor or HR';

    private const CORRECTIONS = ['add' => 'Add a missing clock-in or clock-out', 'void' => 'Remove a clock-in or clock-out',
        'replace' => 'Change a clock-in or clock-out'];

    /** @return list<string> the kinds of request this account may follow: its own only, so it needs a staff record */
    public static function sources(User $user): array
    {
        if ($user->employee_id === null) {
            return [];
        }

        return array_values(array_filter(self::SOURCES, fn ($s) => $user->may($s === 'leave' ? 'my_leave' : 'self_service', 'read')));
    }

    /** @return Collection<int, array<string, mixed>> newest first */
    public function all(User $user): Collection
    {
        return collect(self::sources($user))
            ->flatMap(fn ($source) => $this->load($user, $source)->map(fn ($item) => $item['row']))
            ->sortBy([['at', 'desc'], ['id', 'desc']])->values();
    }

    /** One of the officer's own requests with its timeline, or null. */
    public function find(User $user, string $source, int $id): ?array
    {
        if (! in_array($source, self::sources($user), true) || ! ($item = $this->load($user, $source, $id)->first())) {
            return null;
        }
        $detail = match ($source) {
            'leave' => $this->leaveDetail($item['model'], $item['tasks'], $item['row']),
            'correction' => $this->correctionDetail($item['model']),
            'absence' => $this->absenceDetail($item['model']),
        };

        return $item['row'] + $detail;
    }

    /** @return Collection<int, array{model: mixed, tasks: Collection, row: array<string, mixed>}> */
    private function load(User $user, string $source, ?int $id = null): Collection
    {
        $own = fn (Builder $q) => $q->where('employee_id', (string) $user->employee_id)->when($id, fn ($q) => $q->whereKey($id));
        if ($source === 'correction') {
            return $own(CorrectionRequest::with($id ? ['decider', 'requester', 'originalEvent'] : ['decider']))->get()->map(fn ($r) => $this->reviewed($r, $source, 'AC', 'Attendance correction'));
        }
        if ($source === 'absence') {
            return $own(AbsenceReason::with($id ? ['decider', 'submitter', 'documents'] : ['decider']))->get()
                ->map(fn ($r) => $this->reviewed($r, $source, 'AR', $r->kind === 'late' ? 'Lateness reason' : 'Absence reason'));
        }
        // The form answers stay on My Leave: they are not even read here.
        $rows = $own(LeaveRequest::with(['type', 'requester', 'supervisorDecider', 'hrDecider', 'currentRecord']))
            ->get(['id', 'employee_id', 'leave_type_id', 'start_date', 'end_date', 'days', 'reason', 'status', 'requested_by', 'created_at',
                'supervisor_decided_by', 'supervisor_decided_at', 'supervisor_note', 'hr_decided_by', 'hr_decided_at', 'hr_note',
                'cancelled_by', 'cancelled_at', 'cancel_note']);
        $tasks = $this->tasks($user, $id);

        return $rows->map(fn ($r) => ['model' => $r, 'tasks' => $tasks->get($r->id, collect()), 'row' => $this->leaveRow($r, $tasks->get($r->id, collect()))]);
    }

    /** Every workflow step of the officer's own leave, by leave request, in order. */
    private function tasks(User $user, ?int $id): Collection
    {
        return DB::table('approval_requests as r')
            ->join('leave_requests as l', 'l.id', '=', 'r.subject_id')
            ->join('approval_tasks as t', 't.request_id', '=', 'r.id')
            ->join('approval_route_steps as s', 's.id', '=', 't.step_id')
            ->leftJoin('approval_parties as p', 'p.id', '=', 's.party_id')
            ->leftJoin('employees as e', 'e.employee_id', '=', 't.assigned_to')
            ->leftJoin('users as u', 'u.id', '=', 't.decided_by')
            ->where('r.request_type', 'leave')->where('l.employee_id', (string) $user->employee_id)
            ->when($id, fn ($q) => $q->where('l.id', $id))
            ->orderBy('t.round')->orderBy('t.position')
            ->get(['r.subject_id', 'r.status as request_status', 'r.round as request_round', 't.round', 't.status', 't.needs_review',
                't.decision', 't.decided_at', 't.note', 's.name', 's.who', DB::raw('COALESCE(t.action, s.action) as action'),
                'p.name as party', 'e.display_name as assigned', 'u.display_name as actor'])
            ->groupBy(fn ($t) => (int) $t->subject_id);
    }

    private static function holder(object $task): string
    {
        if ($task->needs_review) {
            return 'Being reassigned by an administrator';
        }

        return $task->assigned ?? $task->party ?? ($task->who === 'hr' ? 'HR' : 'Your supervisor');
    }

    private function leaveRow(LeaveRequest $r, Collection $tasks): array
    {
        $round = $tasks->where('round', $tasks->first()?->request_round);
        $open = $round->firstWhere('status', 'open');
        $last = $round->whereNotNull('decision')->last();
        $status = $r->isPending() ? ($tasks->first()?->request_status === 'returned' ? 'returned' : 'pending') : $r->status;
        [$stage, $with] = match (true) {
            $status === 'returned' => ['Returned for changes', 'You'],
            $status === 'cancelled' => [null, null],
            $status === 'pending' && $open !== null => [$open->name, self::holder($open)],
            $status === 'pending' => $r->status === 'pending_hr' ? ['HR', 'HR'] : ['Supervisor', 'Your supervisor'],
            $last !== null => [$last->name, $last->actor],
            default => $r->hr_decided_by ? ['HR', $r->hrDecider?->display_name] : ['Supervisor', $r->supervisorDecider?->display_name],
        };
        $annual = $r->type->code === 'annual';

        return $this->row($r, 'leave', $annual ? 'AL' : 'LV', $r->type->name, $status, $stage, $with) + [
            // The same rule as LeaveController::certificate.
            'certificate' => $annual && $status === 'approved' && $r->currentRecord?->category === 'annual',
        ];
    }

    /** Corrections and reasons take one decision by any authorised reviewer. */
    private function reviewed(CorrectionRequest|AbsenceReason $r, string $source, string $prefix, string $title): array
    {
        $status = ['accepted' => 'approved', 'withdrawn' => 'cancelled'][$r->status] ?? $r->status;
        [$stage, $with] = match ($status) {
            'pending' => ['Review', self::REVIEWER],
            'cancelled' => [null, null],
            default => ['Review', $r->decider?->display_name],
        };

        return ['model' => $r, 'tasks' => collect(), 'row' => $this->row($r, $source, $prefix, $title, $status, $stage, $with) + ['certificate' => false]];
    }

    private function row($r, string $source, string $prefix, string $title, string $status, ?string $stage, ?string $with): array
    {
        return ['source' => $source, 'id' => (int) $r->id, 'reference' => $prefix.'-'.$r->id, 'title' => $title,
            'at' => Carbon::parse($r->created_at)->timestamp, 'submitted' => self::when($r->created_at),
            'status' => $status, 'stage' => $stage, 'with' => $with];
    }

    private static function when($at): ?string
    {
        return $at ? Carbon::parse($at)->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i') : null;
    }

    private static function dates($from, $to): string
    {
        return $from->isSameDay($to) ? $from->format('j M Y') : $from->format('j M Y').' to '.$to->format('j M Y');
    }

    /** One line of the timeline. State: done, current or next. */
    private static function event(string $title, ?string $by, $at, ?string $note = null, string $state = 'done'): array
    {
        return ['title' => $title, 'by' => $by, 'at' => self::when($at), 'note' => $note, 'state' => $state];
    }

    private function leaveDetail(LeaveRequest $r, Collection $tasks, array $row): array
    {
        $days = $r->days == 1 ? '1 working day' : (float) $r->days.' working days';
        $events = [self::event('Submitted', $r->requester?->display_name, $r->created_at)];
        if ($tasks->isNotEmpty()) {
            $versions = $r->versions()->get(['id', 'leave_request_id', 'round', 'replaced_at', 'replaced_by'])->keyBy('round');
            foreach ($tasks->groupBy('round') as $round => $steps) {
                foreach ($steps->whereNotNull('decision') as $t) {
                    $did = match ($t->decision) {
                        'approve' => ['recommend' => 'recommended', 'complete' => 'completed'][$t->action] ?? 'approved',
                        'return' => 'returned for changes',
                        default => 'rejected',
                    };
                    $events[] = self::event($t->name.': '.$did, $t->actor, $t->decided_at, $t->note);
                }
                if ($v = $versions->get($round)) {
                    $events[] = self::event('Corrected and sent again', self::name($v->replaced_by), $v->replaced_at);
                }
            }
        } else {
            foreach ([['Supervisor', $r->supervisor_decided_by, $r->supervisorDecider, $r->supervisor_decided_at, $r->supervisor_note],
                ['HR', $r->hr_decided_by, $r->hrDecider, $r->hr_decided_at, $r->hr_note]] as [$who, $id, $user, $at, $note]) {
                if ($id) {
                    $rejected = $r->status === 'rejected' && ($who === 'HR' || ! $r->hr_decided_by);
                    $events[] = self::event($who.': '.($rejected ? 'rejected' : 'approved'), $user?->display_name, $at, $note);
                }
            }
        }
        if ($row['status'] === 'cancelled') {
            $events[] = self::event('Cancelled', self::name($r->cancelled_by), $r->cancelled_at, $r->cancel_note);
        } elseif ($row['status'] === 'returned') {
            $events[] = self::event('Correct the request and send it again', 'You', null, null, 'current');
        } elseif ($row['status'] === 'pending') {
            $events[] = self::event('Now: '.$row['stage'], $row['with'], null, null, 'current');
            foreach ($tasks->where('round', $tasks->first()?->request_round)->where('status', 'waiting') as $t) {
                $events[] = self::event('Next: '.$t->name, self::holder($t), null, null, 'next');
            }
        }

        return ['facts' => self::facts(['Dates' => self::dates($r->start_date, $r->end_date), 'Length' => $days, 'Reason' => $r->reason]),
            'timeline' => $events, 'documents' => []];
    }

    private function correctionDetail(CorrectionRequest $r): array
    {
        $clock = fn ($type, $at) => $at ? ($type === 'IN' ? 'Clock-in' : 'Clock-out').', '.self::when($at) : null;

        return ['facts' => self::facts(['Change' => self::CORRECTIONS[$r->kind] ?? $r->kind,
            'Recorded' => $clock($r->originalEvent?->event_type, $r->originalEvent?->occurred_at),
            'Requested' => $clock($r->proposed_event_type, $r->proposed_occurred_at), 'Reason' => $r->reason]),
            'timeline' => $this->reviewTimeline($r, $r->requester?->display_name), 'documents' => []];
    }

    private function absenceDetail(AbsenceReason $r): array
    {
        return ['facts' => self::facts([$r->kind === 'late' ? 'Day' : 'Dates' => self::dates($r->start_date, $r->end_date),
            'Reason' => AbsenceReason::labelFor($r->kind, $r->reason), 'Note' => $r->note]),
            'timeline' => $this->reviewTimeline($r, $r->submitter?->display_name),
            'documents' => $r->documents->map(fn ($d) => ['id' => $d->id, 'name' => $d->original_name])->values()->all()];
    }

    private function reviewTimeline(CorrectionRequest|AbsenceReason $r, ?string $by): array
    {
        $events = [self::event('Submitted', $by, $r->created_at)];
        $events[] = $r->status === 'pending' ? self::event('Now: Review', self::REVIEWER, null, null, 'current')
            : self::event(['approved' => 'Approved', 'accepted' => 'Approved', 'withdrawn' => 'Withdrawn'][$r->status] ?? 'Rejected',
                $r->decider?->display_name, $r->decided_at, $r->decision_note);

        return $events;
    }

    private static function name(?int $user): ?string
    {
        return $user ? DB::table('users')->where('id', $user)->value('display_name') : null;
    }

    /** @return list<array{label: string, value: string}> without the empty ones */
    private static function facts(array $facts): array
    {
        $facts = array_filter($facts, fn ($v) => filled($v));

        return array_map(fn ($label, $value) => compact('label', 'value'), array_keys($facts), $facts);
    }
}
