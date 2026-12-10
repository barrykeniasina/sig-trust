<?php

namespace App\Services\Attendance;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\Shift;
use Illuminate\Support\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Daily attendance summaries (ATT-03, ATT-04, ATT-09). Pairs IN/OUT events into
 * worked time and flags anomalies for review. A day without events is reported as
 * "no record", never as absence: missing punches do not imply absence or misconduct.
 * Overnight shifts and public holidays are not modelled yet.
 */
class DailySummaryService
{
    public const MAX_DAYS = 62;

    /** Event IDs of card clock-ins still waiting for a photo check (set by summarise()). */
    private array $awaitingReview = [];

    /** Card clock-ins a reviewer confirmed (same person), by event id. */
    private array $accepted = [];

    /**
     * Card clock-ins a reviewer rejected ("Not them"), by "employee|local date". They no
     * longer count, but the day must show that someone clocked in with this person's card.
     */
    private array $rejected = [];

    /**
     * @param  list<string>|null  $employeeIds  null = all employees
     * @return list<array<string, mixed>>
     */
    public function summarise(?array $employeeIds, Carbon $fromLocal, Carbon $toLocal, ?int $departmentId = null, ?int $siteId = null): array
    {
        $tz = config('attendance.timezone');
        $from = $fromLocal->copy()->setTimezone($tz)->startOfDay();
        $to = $toLocal->copy()->setTimezone($tz)->startOfDay();

        $employees = Employee::with('department')
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds ?: ['']))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderBy('display_name')
            ->get()
            ->keyBy('employee_id');
        if ($employees->isEmpty()) {
            return [];
        }
        // Array keys turn numeric employee numbers ("123456") into integers; SQL Server would then
        // convert the whole nvarchar column to int and fail on "SIG-TEST-001". Keep them strings.
        $ids = array_map('strval', $employees->keys()->all());

        $events = AttendanceEvent::effective()
            ->whereIn('employee_id', $ids)
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->where('occurred_at', '>=', $from->copy()->utc())
            ->where('occurred_at', '<', $to->copy()->addDay()->utc())
            ->orderBy('occurred_at')
            ->get()
            ->groupBy(fn ($e) => $e->employee_id.'|'.$e->occurred_at->copy()->setTimezone($tz)->toDateString());

        // Card clock-ins whose photo check is still open: the day needs review.
        // (By date range, not by event ID: SQL Server allows at most 2100 parameters.)
        $this->awaitingReview = DB::table('card_clock_ins')->where('review', 'needs_review')
            ->where('occurred_at', '>=', $from->copy()->utc())
            ->where('occurred_at', '<', $to->copy()->addDay()->utc())
            ->pluck('event_id')->filter()->flip()->all();
        $this->accepted = DB::table('card_clock_ins')->where('review', 'accepted')
            ->where('occurred_at', '>=', $from->copy()->utc())
            ->where('occurred_at', '<', $to->copy()->addDay()->utc())
            ->pluck('event_id')->filter()->flip()->all();
        $this->rejected = [];
        DB::table('card_clock_ins')->where('outcome', 'recorded')->where('review', 'rejected')
            ->where('occurred_at', '>=', $from->copy()->utc())
            ->where('occurred_at', '<', $to->copy()->addDay()->utc())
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

        $leave = LeaveRecord::whereIn('employee_id', $ids)
            ->where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $from->toDateString())
            ->get()
            ->groupBy('employee_id');

        $defaultShift = Shift::where('is_default', true)->first();
        $assignments = DB::table('shift_assignments')
            ->join('shifts', 'shifts.id', '=', 'shift_assignments.shift_id')
            ->whereIn('employee_id', $ids)
            ->select('shift_assignments.*', 'shifts.start_local', 'shifts.end_local', 'shifts.grace_minutes', 'shifts.name')
            ->get()
            ->groupBy('employee_id');

        $rows = [];
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            foreach ($employees as $employeeId => $employee) {
                $employeeId = (string) $employeeId;
                $dayEvents = $events->get($employeeId.'|'.$date, collect());
                $leaveToday = ($leave->get($employeeId) ?? collect())
                    ->first(fn ($l) => $l->start_date->toDateString() <= $date && $l->end_date->toDateString() >= $date);
                $weekend = $day->isWeekend();
                if ($dayEvents->isEmpty() && $weekend && ! $leaveToday && ! isset($this->rejected[$employeeId.'|'.$date])) {
                    continue; // no expectation on weekends; holidays are not modelled yet
                }
                $shift = $this->shiftFor($assignments->get($employeeId), $date) ?? $defaultShift;
                $rows[] = $this->summariseDay($employee, $date, $dayEvents->all(), $shift, $leaveToday, $tz);
            }
        }

        return $rows;
    }

    private function shiftFor($assignments, string $date): ?object
    {
        return ($assignments ?? collect())->first(fn ($a) => $a->effective_from <= $date && (! $a->effective_to || $a->effective_to >= $date));
    }

    private function summariseDay(Employee $employee, string $date, array $events, $shift, ?LeaveRecord $leave, string $tz): array
    {
        $flags = [];
        $worked = 0;
        $open = null;
        $firstIn = null;
        $lastOut = null;
        foreach ($events as $event) {
            $at = $event->occurred_at->copy()->setTimezone($tz);
            if ($event->event_type === 'IN') {
                $firstIn ??= $at;
                if ($open) {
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
        if ($open) {
            $flags['missing_out'] = true;
        }

        if ($shift && $events) {
            $grace = (int) $shift->grace_minutes;
            $start = Carbon::parse($date.' '.substr((string) $shift->start_local, 0, 8), $tz)->addMinutes($grace);
            $end = Carbon::parse($date.' '.substr((string) $shift->end_local, 0, 8), $tz)->subMinutes($grace);
            if ($firstIn && $firstIn->greaterThan($start)) {
                $flags['late'] = true;
            }
            if ($lastOut && ! $open && $lastOut->lessThan($end)) {
                $flags['early_departure'] = true;
            }
        }

        $rejected = $this->rejected[$employee->employee_id.'|'.$date] ?? [];
        if ($rejected) {
            $flags['photo_rejected'] = true;
        }
        $manual = collect($events)->contains(fn ($e) => ! in_array($e->source, ['credential', 'card'], true));
        if (collect($events)->contains(fn ($e) => isset($this->awaitingReview[$e->id]))) {
            $flags['photo_check'] = true;
        }
        if ($manual) {
            $flags['manual_or_corrected'] = true;
        }

        $status = match (true) {
            (bool) $rejected => 'exception',
            (bool) $events => $flags && array_diff(array_keys($flags), ['manual_or_corrected']) ? 'exception' : 'recorded',
            (bool) $leave => 'leave',
            default => 'no_record',
        };

        return [
            'date' => $date,
            'employee_id' => $employee->employee_id,
            'display_name' => $employee->display_name,
            'department' => $employee->department?->name,
            'status' => $status,
            'first_in' => $firstIn?->format('H:i'),
            'last_out' => $lastOut?->format('H:i'),
            'worked_minutes' => $worked,
            'shift' => $shift?->name,
            'leave' => $leave?->category,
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
        ];
    }
}
