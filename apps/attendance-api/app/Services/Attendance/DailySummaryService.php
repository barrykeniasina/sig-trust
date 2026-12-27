<?php

namespace App\Services\Attendance;

use App\Models\AbsenceReason;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\Shift;
use App\Services\Organisation\OrgStructure;
use Illuminate\Support\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Daily attendance summaries (ATT-03, ATT-04, ATT-09). Pairs IN/OUT events into
 * worked time and flags anomalies for review. A day without events is reported as
 * "no record", never as absence: missing punches do not imply absence or misconduct. A day
 * without events that an accepted absence reason covers is an "explained" absence; a late
 * arrival with an accepted lateness reason is flagged "late_explained" and needs no review.
 * Each person's working days, hours and public holidays come from the WorkCalendar; days
 * off appear only when something was recorded. Overnight schedules count the morning
 * clock-out towards the evening the shift started.
 *
 * Windows sign-ins on the office network (ComputerSignInSync) are secondary: on a working day
 * with no kiosk or manual record and no leave, the first sign-in counts as the clock-in and the
 * last one as the clock-out, flagged "computer_sign_in". Entra ID records sign-ins, not
 * sign-outs, so the last sign-in is only the last time the person was seen. A kiosk record
 * always wins; the sign-ins are then shown as evidence only.
 */
class DailySummaryService
{
    public const MAX_DAYS = 366; // a whole year, leap years included

    public function __construct(private readonly OrgStructure $org) {}

    /** Event IDs of card clock-ins still waiting for a photo check (set by summarise()). */
    private array $awaitingReview = [];

    /** Card clock-ins a reviewer confirmed (same person), by event id. */
    private array $accepted = [];

    /**
     * Card clock-ins a reviewer rejected ("Not them"), by "employee|local date". They no
     * longer count, but the day must show that someone clocked in with this person's card.
     */
    private array $rejected = [];

    /** Web clock-ins (1.1.25): network type (onsite, remote, unknown) by event id. */
    private array $webNetwork = [];

    /**
     * @param  list<string>|null  $employeeIds  null = all employees
     * @return list<array<string, mixed>>
     */
    public function summarise(?array $employeeIds, Carbon $fromLocal, Carbon $toLocal, ?int $departmentId = null, ?int $siteId = null, ?Carbon $liveAt = null, bool $includeDaysOff = false): array
    {
        $tz = config('attendance.timezone');
        $from = $fromLocal->copy()->setTimezone($tz)->startOfDay();
        $to = $toLocal->copy()->setTimezone($tz)->startOfDay();

        $employees = Employee::with('department')->notDeleted()
            ->when($liveAt, fn ($q) => $q->where('employment_status', 'active')) // deleted by HR: not in reports
            ->when($employeeIds !== null, fn ($q) => $q->whereInList('employee_id', $employeeIds))
            // A unit includes the units below it.
            ->when($departmentId, fn ($q) => $q->whereIn('department_id', $this->org->subtreeIds($departmentId)))
            ->orderBy('display_name')
            ->get()
            ->keyBy('employee_id');
        if ($employees->isEmpty()) {
            return [];
        }
        // Array keys turn numeric employee numbers ("123456") into integers; SQL Server would then
        // convert the whole nvarchar column to int and fail on "SIG-TEST-001". Keep them strings.
        $ids = array_map('strval', $employees->keys()->all());

        // One day either side: overnight shifts start the evening before or end the next morning.
        $calendar = new WorkCalendar($this->org, $ids, $from->copy()->subDay()->toDateString(), $to->copy()->addDay()->toDateString());
        $events = AttendanceEvent::effective()
            ->whereInList('employee_id', $ids)
            ->when($siteId && ! $liveAt, fn ($q) => $q->where('site_id', $siteId))
            ->where('occurred_at', '>=', $from->copy()->subDay()->utc())
            ->where('occurred_at', '<', $to->copy()->addDays(2)->utc())
            ->orderBy('occurred_at')
            ->get()
            ->groupBy(fn ($e) => $e->employee_id.'|'.$calendar->workDateOf($employees[(string) $e->employee_id], $e->occurred_at->copy()->setTimezone($tz)));

        // Card clock-ins whose photo check is still open: the day needs review.
        // (By date range, not by event ID: SQL Server allows at most 2100 parameters.)
        $this->awaitingReview = DB::table('card_clock_ins')->where('review', 'needs_review')
            ->where('occurred_at', '>=', $from->copy()->subDay()->utc())
            ->where('occurred_at', '<', $to->copy()->addDays(2)->utc())
            ->pluck('event_id')->filter()->flip()->all();
        $this->accepted = DB::table('card_clock_ins')->where('review', 'accepted')
            ->where('occurred_at', '>=', $from->copy()->subDay()->utc())
            ->where('occurred_at', '<', $to->copy()->addDays(2)->utc())
            ->pluck('event_id')->filter()->flip()->all();
        // Web clock-ins (1.1.25): where each came from, by event.
        $this->webNetwork = DB::table('card_clock_ins')->where('channel', 'web')->where('outcome', 'recorded')
            ->where('occurred_at', '>=', $from->copy()->subDay()->utc())
            ->where('occurred_at', '<', $to->copy()->addDays(2)->utc())
            ->pluck('network_type', 'event_id')->all();
        $this->rejected = [];
        DB::table('card_clock_ins')->where('outcome', 'recorded')->where('review', 'rejected')
            ->where('occurred_at', '>=', $from->copy()->subDay()->utc())
            ->where('occurred_at', '<', $to->copy()->addDays(2)->utc())
            ->orderBy('occurred_at')
            ->get(['id', 'employee_id', 'event_type', 'occurred_at', 'reviewed_by', 'review_note'])
            ->each(function ($r) use ($tz) {
                $at = Carbon::parse($r->occurred_at, 'UTC')->setTimezone($tz);
                $this->rejected[$r->employee_id.'|'.$at->toDateString()][] = [
                    'id' => strtolower($r->id),
                    'type' => $r->event_type,
                    'time' => $at->format('H:i'),
                    'reviewed_by' => $r->reviewed_by,
                    'note' => $r->review_note,
                ];
            });

        // Windows sign-ins on the office network, by "employee|work date" (secondary record).
        $computer = [];
        foreach (DB::table('computer_sign_ins')->whereInList('employee_id', $ids)
            ->where('occurred_at', '>=', $from->copy()->subDay()->utc())
            ->where('occurred_at', '<', $to->copy()->addDays(2)->utc())
            ->orderBy('occurred_at')
            ->get(['employee_id', 'occurred_at']) as $r) {
            $at = Carbon::parse($r->occurred_at, 'UTC')->setTimezone($tz);
            $computer[$r->employee_id.'|'.$calendar->workDateOf($employees[(string) $r->employee_id], $at)][] = $at;
        }

        $leave = LeaveRecord::current()->when($liveAt, fn ($q) => $q->with('type'))->whereInList('employee_id', $ids)
            ->where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $from->toDateString())
            ->get()
            ->groupBy('employee_id');
        // Absence and lateness reasons still open (pending or accepted) for the range.
        $absences = AbsenceReason::whereIn('status', AbsenceReason::OPEN)->whereInList('employee_id', $ids)
            ->where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $from->toDateString())
            ->get()
            ->groupBy('employee_id');

        $rows = [];
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            foreach ($employees as $employeeId => $employee) {
                $employeeId = (string) $employeeId;
                $dayEvents = $events->get($employeeId.'|'.$date, collect());
                // Sites belong to events, not staff. Select matching officers but keep their full day.
                if ($liveAt && $siteId && ! $dayEvents->contains('site_id', $siteId)) {
                    continue;
                }
                $leaveToday = ($leave->get($employeeId) ?? collect())
                    ->first(fn ($l) => $l->start_date->toDateString() <= $date && $l->end_date->toDateString() >= $date);
                $reasons = ($absences->get($employeeId) ?? collect())
                    ->filter(fn ($a) => $a->start_date->toDateString() <= $date && $a->end_date->toDateString() >= $date);
                $absence = $reasons->first(fn ($a) => $a->kind !== 'late');
                $lateReason = $reasons->first(fn ($a) => $a->kind === 'late');
                $holiday = $calendar->holidayFor($employee, $date);
                $workDay = $calendar->isWorkDay($employee, $date);
                // Home includes scheduled days off in its headcount. Reports omit empty days off.
                if (! $includeDaysOff && ! $workDay && $dayEvents->isEmpty() && ! isset($this->rejected[$employeeId.'|'.$date])) {
                    continue; // day off or public holiday: nothing expected, nothing recorded
                }
                $shift = $calendar->scheduleFor($employee, $date);
                $row = $this->summariseDay($employee, $date, $dayEvents->all(), $shift, $workDay ? $leaveToday : null, $tz, $workDay, $holiday, $workDay ? $absence : null, $lateReason, $computer[$employeeId.'|'.$date] ?? []);
                if ($liveAt) {
                    $row['department_id'] = $employee->department_id;
                    $kind = $workDay ? $leaveToday?->type?->kind : null;
                    $row = TodaySummary::classify($row, $shift, $kind, $liveAt);
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function summariseDay(Employee $employee, string $date, array $events, ?Shift $shift, ?LeaveRecord $leave, string $tz, bool $workDay, ?string $holiday, ?AbsenceReason $absence = null, ?AbsenceReason $lateReason = null, array $signIns = []): array
    {
        $flags = [];
        $worked = 0;
        $open = null;
        // Official clock-out (a schedule setting, HR and administrators): someone clocked in and did
        // not clock out by the end of the official hours: the end time is their clock-out. If they
        // clock in again after it and clock out, that later clock-out ends the day.
        $officialEnd = $shift?->auto_clock_out ? $shift->officialEnd($date, $tz) : null;
        $officialEnd = $officialEnd?->isPast() ? $officialEnd : null; // not before the hours are over
        $officialOut = null;
        $firstIn = null;
        $lastOut = null;
        foreach ($events as $event) {
            $at = $event->occurred_at->copy()->setTimezone($tz);
            if ($event->event_type === 'IN') {
                $firstIn ??= $at;
                if ($open && $officialEnd && $open->lessThan($officialEnd) && $at->greaterThanOrEqualTo($officialEnd)) {
                    // Back after the official hours without having clocked out: the first session
                    // ends at the official end, the new one starts now.
                    $worked += $open->diffInMinutes($officialEnd);
                    $officialOut = $officialEnd;
                    $flags['official_clock_out'] = true;
                    $open = $at;
                } elseif ($open) {
                    $flags['repeated_in'] = true; // keep the earlier IN
                } else {
                    $open = $at;
                }
            } else {
                $lastOut = $at;
                if ($open) {
                    $worked += $open->diffInMinutes($at);
                    $open = null;
                } else {
                    $flags['missing_in'] = true;
                }
            }
        }
        if ($open && $officialEnd && $open->lessThan($officialEnd)) {
            $worked += $open->diffInMinutes($officialEnd);
            $lastOut = $officialOut = $officialEnd;
            $open = null;
            $flags['official_clock_out'] = true;
        }
        if ($open) {
            $flags['missing_out'] = true;
        }

        // Secondary record: Windows sign-ins on the office network, only when there is no kiosk or
        // manual record, no leave, and it is a working day. First sign-in = in, last = out.
        $secondary = ! $events && $workDay && ! $leave && $signIns !== [];
        if ($secondary) {
            $firstIn = $signIns[0];
            $last = end($signIns);
            $lastOut = $last->greaterThan($firstIn) ? $last : null;
            // Entra ID records no sign-outs: with an official clock-out, the end of the official
            // hours is the clock-out, unless the person signed in again after it.
            if ($officialEnd && $firstIn->lessThan($officialEnd) && (! $lastOut || $lastOut->lessThan($officialEnd))) {
                $lastOut = $officialOut = $officialEnd;
                $flags['official_clock_out'] = true;
            }
            $worked = $lastOut ? (int) $firstIn->diffInMinutes($lastOut) : 0;
            $flags['computer_sign_in'] = true;
        }

        if ($shift && ($events || $secondary) && $workDay) {
            $grace = (int) $shift->grace_minutes;
            $start = Carbon::parse($date.' '.$shift->start(), $tz)->addMinutes($grace);
            $end = Carbon::parse($date.' '.$shift->end(), $tz)->addDays($shift->isOvernight() ? 1 : 0)->subMinutes($grace);
            if ($firstIn && $firstIn->greaterThan($start)) {
                $flags['late'] = true;
            }
            // Not from sign-ins: the last sign-in is not the time the person left.
            if ($lastOut && ! $open && ! $secondary && $lastOut->lessThan($end)) {
                $flags['early_departure'] = true;
            }
        }

        if (isset($flags['late']) && $lateReason?->status === 'accepted') {
            unset($flags['late']);
            $flags['late_explained'] = true; // late, with an accepted reason: no review needed
        }
        $lateReason = isset($flags['late']) || isset($flags['late_explained']) ? $lateReason : null;

        $rejected = $this->rejected[$employee->employee_id.'|'.$date] ?? [];
        if ($rejected) {
            $flags['photo_rejected'] = true;
        }
        $manual = collect($events)->contains(fn ($e) => ! in_array($e->source, ['credential', 'card', 'web'], true));
        foreach ($events as $e) {
            if ($e->source === 'web') {
                $flags['web_clock'] = true; // the officer's own clock-in or clock-out on the web, with photos
                $network = $this->webNetwork[$e->id] ?? null;
                if ($network === 'remote') {
                    $flags['web_remote'] = true; // over the VPN: allowed, shown as Remote
                } elseif ($network === 'unknown') {
                    $flags['web_network_unknown'] = true;
                }
            }
        }
        if (collect($events)->contains(fn ($e) => isset($this->awaitingReview[$e->id]))) {
            $flags['photo_check'] = true;
        }
        if ($manual) {
            $flags['manual_or_corrected'] = true;
        }
        if ($events && ! $workDay) {
            // Worked on a public holiday or a day off: shown, not an exception.
            $flags[$holiday ? 'holiday' : 'off_day'] = true;
        }

        $status = match (true) {
            (bool) $rejected => 'exception',
            $events || $secondary => $flags && array_diff(array_keys($flags), ['manual_or_corrected', 'holiday', 'off_day', 'late_explained', 'computer_sign_in', 'official_clock_out', 'web_clock', 'web_remote', 'web_network_unknown']) ? 'exception' : 'recorded',
            (bool) $leave => 'leave',
            $absence?->status === 'accepted' => 'explained',
            default => 'no_record',
        };
        // The reason matters only on a day with no clock-in and no leave.
        // (a clock-in rejected at the photo check is not one: a reason can still explain the day).
        $absence = in_array($status, ['explained', 'no_record'], true) || ($rejected && ! $events && ! $secondary && ! $leave) ? $absence : null;

        return [
            'date' => $date,
            'employee_id' => $employee->employee_id,
            'display_name' => $employee->display_name,
            'department' => $employee->department?->name,
            'status' => $status,
            'work_day' => $workDay,
            'first_in' => $firstIn?->format('H:i'),
            'last_out' => $lastOut?->format('H:i'),
            'worked_minutes' => $worked,
            'shift' => $shift?->name,
            // Expected working time (without the unpaid break); 0 on days off and holidays.
            'scheduled_minutes' => $workDay && $shift ? $shift->scheduledMinutes() : 0,
            'holiday' => $holiday,
            'leave' => $leave?->category,
            // Absence reason covering this day (no clock-in, no leave): pending or accepted.
            'absence' => $absence ? ['id' => $absence->id, 'reason' => $absence->reason,
                'label' => AbsenceReason::labelFor('absence', $absence->reason), 'status' => $absence->status] : null,
            // Lateness reason for a late arrival this day: pending or accepted.
            'late_reason' => $lateReason ? ['id' => $lateReason->id, 'reason' => $lateReason->reason,
                'label' => AbsenceReason::labelFor('late', $lateReason->reason), 'status' => $lateReason->status] : null,
            'flags' => array_keys($flags),
            'events' => array_map(fn ($e) => [
                'id' => $e->id,
                'type' => $e->event_type,
                'time' => $e->occurred_at->copy()->setTimezone($tz)->format('H:i'),
                'source' => $e->source,
                // Photo check of a card clock-in: pending (waiting for a reviewer), passed, or
                // null (not a card clock-in, or none was needed).
                'photo_check' => isset($this->awaitingReview[$e->id]) ? 'pending' : (isset($this->accepted[$e->id]) ? 'passed' : null),
            ], $events),
            // Not counted: shown so the day records the attempt and who rejected it.
            'rejected_events' => $rejected,
            // Clock-out recorded at the end of the official hours (nobody clocked out): HH:MM or null.
            'official_clock_out' => $officialOut?->format('H:i'),
            // Windows sign-ins on the office network this day; used = they made the record
            // (no kiosk record), otherwise shown as evidence only.
            'computer' => $signIns === [] ? null : [
                'first' => $signIns[0]->format('H:i'),
                'last' => end($signIns)->format('H:i'),
                'count' => count($signIns),
                'used' => $secondary,
            ],
        ];
    }
}
