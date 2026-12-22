<?php

namespace App\Services\Attendance;

use App\Models\AbsenceReason;
use App\Models\CorrectionRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\Organisation\OrgStructure;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The Summary report: attendance of the people a user may see, for a month, a quarter, a year
 * or any range (to yesterday: today is not over), optionally one unit and the units below it,
 * compared with the period before. Built from the daily summaries, month by month.
 *
 * Measures, per organisation, unit and person (definitions also printed on the PDF):
 * - days due: working days in the person's schedule, not public holidays, from the day the
 *   person was added to the system (earlier days count only if something was recorded);
 * - attendance rate: days with a clock-in / (days due - leave and duty days);
 * - unexplained absence: no clock-in, no leave, no accepted reason (it includes forgotten
 *   clock-ins: a prompt to follow up, not proof of absence);
 *   A day whose only clock-in was rejected at the photo check counts the same way, until it is
 *   corrected or explained;
 * - late: first clock-in after the start plus the grace minutes; "unexplained late" has no
 *   accepted reason; minutes late are counted from the start of the schedule;
 * - hours: paired clock-in and clock-out time against the scheduled time. Attended days without a
 *   known leaving time are left out (hours_left_out): "Missing OUT", and computer sign-ins
 *   without an official clock-out (the last sign-in is not the time the person left);
 * - unaccounted hours: the scheduled time of unexplained absent days, plus the time short of the
 *   schedule on attended days with a known leaving time (late arrival or early departure; not on
 *   days with an accepted late reason). In days: divided by the average scheduled day;
 * - no clock-out: days ending with "Missing OUT" or the official clock-out, of the attended days
 *   that could have one (computer sign-ins cannot). Watch at most: it is a habit to correct, and
 *   never puts anyone in Concern;
 * - recorded by: the way each attended day was recorded (kiosk card, wallet, computer sign-in,
 *   web, or manual entry and correction).
 *
 * Bands (Good / Watch / Concern, config attendance.performance) prompt a conversation; they
 * are not a decision. Per-person figures only for users with "performance" read permission.
 */
class PeriodSummaryService
{
    public const METHODS = ['card' => 'Kiosk card', 'wallet' => 'Wallet', 'computer' => 'Computer sign-in', 'web' => 'Web', 'manual' => 'Manual or correction'];

    /** Fewer days than this: no band (not enough to judge: one late day in 5 would be 20%). */
    public const MIN_DAYS = 10;

    /** @var array<string, Shift> by name */
    private array $shifts = [];

    public function __construct(private readonly DailySummaryService $summaries) {}

    /**
     * @param  string|null  $from  Y-m-d; with $to, or $year for a calendar year
     */
    public function build(User $user, ?string $from, ?string $to, ?int $year, ?int $departmentId, bool $perPerson): array
    {
        $tz = config('attendance.timezone');
        $yesterday = Carbon::now($tz)->startOfDay()->subDay();
        [$start, $end] = $this->requested($from, $to, $year, $tz);
        [$kind, $label] = self::describe($start, $end);
        [$prevStart, $prevEnd] = self::previous($kind, $start, $end);
        $this->shifts = Shift::all()->keyBy('name')->all();

        $last = self::earlier($end, $yesterday);
        $scope = $user->visibleEmployeeIds();
        $current = $this->collect($scope, $start, $last, $departmentId, true);
        $before = $this->collect($scope, $prevStart, self::earlier($prevEnd, $yesterday), $departmentId, false);

        $people = collect($current['people'])->map(fn ($p) => $this->finish($p))->values();
        $units = collect($current['units'])->map(fn ($u) => $this->finish($u))
            ->sortBy([['severity', 'desc'], ['unexplained', 'desc'], ['unit', 'asc']])->values();
        $totals = $this->finish($current['totals']);
        $previous = $this->finish($before['totals']);

        $result = [
            'kind' => $kind,
            'label' => $label,
            'year' => $kind === 'year' ? (int) $start->year : null,
            'from' => $start->toDateString(),
            'to' => $last->gte($start) ? $last->toDateString() : null,
            'requested_to' => $end->toDateString(),
            'previous' => ['label' => self::describe($prevStart, $prevEnd)[1], 'from' => $prevStart->toDateString(), 'to' => $prevEnd->toDateString(),
                'totals' => array_intersect_key($previous, array_flip(['due', 'attendance_rate', 'unexplained', 'unexplained_rate', 'late_rate', 'late_unexplained_rate', 'hours_rate', 'no_clock_out_rate']))],
            'organisation' => $this->organisationName($user, $departmentId),
            'prepared_by' => $user->display_name,
            'generated_at' => Carbon::now($tz)->format('Y-m-d H:i'),
            'staff' => count($current['people']),
            'totals' => $totals,
            'explained_by_reason' => collect($current['explained'])->filter()->map(fn ($days, $code) => [
                'reason' => $code, 'label' => AbsenceReason::REASONS[$code] ?? $code, 'days' => $days,
            ])->sortByDesc('days')->values(),
            'months' => collect($current['months'])->map(fn ($m) => ['month' => $m['label'], 'key' => $m['key'], 'future' => $m['future']]
                + array_intersect_key($this->finish($m), array_flip(['due', 'attended', 'unexplained', 'attendance_rate', 'late_rate', 'hours_rate'])))
                ->map(fn ($m) => $m + ['rate' => $m['attendance_rate']])->values(),
            'methods' => self::methodRows($totals),
            'units' => $units,
            'unit_count' => $units->count(),
            'per_person' => $perPerson,
            'bands' => config('attendance.performance'),
        ];
        if ($perPerson) {
            $result['band_counts'] = ['good' => 0, 'watch' => 0, 'concern' => 0, 'not_enough' => 0];
            foreach ($people as $p) {
                $result['band_counts'][$p['band'] ?? 'not_enough']++;
            }
            $result['watch'] = $people->filter(fn ($p) => $p['band'] === 'concern')
                ->sortBy([['concern_count', 'desc'], ['unexplained', 'desc'], ['name', 'asc']])->values();
            $result['people'] = $people->sortBy([['severity', 'desc'], ['unexplained', 'desc'], ['name', 'asc']])->values();
        } else {
            $result['people'] = [];
        }

        return $result;
    }

    /**
     * One person's snapshot for the same periods, with the same measures and bands as their row in
     * the Summary report, a day-by-day calendar and the last 12 months. The caller checks access.
     */
    public function person(Employee $employee, string $preparedBy, ?string $from, ?string $to, ?int $year): array
    {
        $tz = config('attendance.timezone');
        $yesterday = Carbon::now($tz)->startOfDay()->subDay();
        [$start, $end] = $this->requested($from, $to, $year, $tz);
        [$kind, $label] = self::describe($start, $end);
        [$prevStart, $prevEnd] = self::previous($kind, $start, $end);
        $this->shifts = Shift::all()->keyBy('name')->all();
        $id = (string) $employee->employee_id;
        $last = self::earlier($end, $yesterday);
        $added = $employee->created_at?->copy()->setTimezone($tz)->toDateString();

        $current = $this->collect([$id], $start, $last, null, true, true);
        $before = $this->collect([$id], $prevStart, self::earlier($prevEnd, $yesterday), null, false);
        $trendStart = $last->copy()->startOfMonth()->subMonthsNoOverflow(11);
        $trend = $this->collect([$id], $trendStart, $last, null, true);

        // Leave by type: the days that counted as leave, named after the record covering them.
        $records = LeaveRecord::current()->with('type')->where('employee_id', $id)
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get();
        $leave = [];
        foreach ($current['rows'] as $date => $row) {
            if (! $row['work_day'] || self::dayKey($row) !== 'leave') {
                continue;
            }
            $record = $records->first(fn ($r) => $r->start_date->toDateString() <= $date && $r->end_date->toDateString() >= $date);
            $name = $record?->type?->name ?? ucfirst(str_replace('_', ' ', (string) $row['leave']));
            $leave[$name] = ($leave[$name] ?? 0) + 1;
        }
        arsort($leave);
        $totals = $this->finish($current['totals']);

        return [
            'employee' => ['employee_id' => $id, 'name' => $employee->display_name, 'unit' => $employee->department?->name, 'added_on' => $added],
            'kind' => $kind,
            'label' => $label,
            'from' => $start->toDateString(),
            'to' => $last->gte($start) ? $last->toDateString() : null,
            'requested_to' => $end->toDateString(),
            'previous' => ['label' => self::describe($prevStart, $prevEnd)[1], 'totals' => $this->finish($before['totals'])],
            'prepared_by' => $preparedBy,
            'generated_at' => Carbon::now($tz)->format('Y-m-d H:i'),
            'totals' => $totals,
            'methods' => self::methodRows($totals),
            'calendar' => $this->calendar($employee, $start, $end, $last, $added, $current['rows']),
            'months' => collect($trend['months'])->map(fn ($m) => ['key' => $m['key'], 'month' => $m['label']]
                + array_intersect_key($this->finish($m), array_flip(['due', 'attended', 'unexplained', 'attendance_rate', 'late_rate'])))
                ->filter(fn ($m) => $m['due'] > 0 || $added === null || $m['key'] >= substr($added, 0, 7))->values(),
            'leave_by_type' => collect($leave)->map(fn ($days, $name) => ['label' => $name, 'days' => $days])->values(),
            'explained_by_reason' => collect($current['explained'])->filter()->map(fn ($days, $code) => [
                'reason' => $code, 'label' => AbsenceReason::REASONS[$code] ?? $code, 'days' => $days,
            ])->sortByDesc('days')->values(),
            'waiting' => [
                'reasons' => AbsenceReason::where('employee_id', $id)->where('status', 'pending')->count(),
                'leave' => LeaveRequest::where('employee_id', $id)->whereIn('status', LeaveRequest::PENDING)->count(),
                'corrections' => CorrectionRequest::where('employee_id', $id)->where('status', 'pending')->count(),
            ],
            'bands' => config('attendance.performance'),
        ];
    }

    /**
     * Every day of the period with one letter: P present (kiosk, wallet, web or manual record),
     * C present by computer sign-in only (secondary: a kiosk record always wins), L late without a
     * reason, A unexplained absence, E explained absence, V leave or duty (approved, also on days
     * still to come), R leave requested and waiting for a decision, H public holiday, W worked on a
     * day off or holiday; empty: not due (day off, before the person was added, today or later).
     */
    private function calendar(Employee $employee, Carbon $start, Carbon $end, Carbon $last, ?string $added, array $rows): array
    {
        $id = (string) $employee->employee_id;
        $work = new WorkCalendar(app(OrgStructure::class), [$id], $start->toDateString(), $end->toDateString());
        $covers = fn ($items) => fn (string $date) => $items->contains(fn ($l) => $l->start_date->toDateString() <= $date && $l->end_date->toDateString() >= $date);
        $approved = $covers(LeaveRecord::current()->where('employee_id', $id)
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get());
        $requested = $covers(LeaveRequest::where('employee_id', $id)->whereIn('status', LeaveRequest::PENDING)
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get());
        $days = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $date = $d->toDateString();
            $row = $rows[$date] ?? null;
            $holiday = $work->holidayFor($employee, $date);
            $code = match (true) {
                $row !== null && ! $row['work_day'] => $row['events'] ? 'W' : ($holiday ? 'H' : ''),
                $row !== null => match (self::dayKey($row)) {
                    'attended' => in_array('late', $row['flags'], true) ? 'L' : (self::method($row) === 'computer' ? 'C' : 'P'),
                    'leave' => 'V',
                    'explained' => 'E',
                    default => $added !== null && $date < $added ? '' : ($requested($date) ? 'R' : 'A'),
                },
                $holiday !== null => 'H',
                // Today and later: leave already approved or asked for, on working days.
                $work->isWorkDay($employee, $date) && $approved($date) => 'V',
                $work->isWorkDay($employee, $date) && $requested($date) => 'R',
                default => '',
            };
            $days[] = ['date' => $date, 'code' => $code, 'holiday' => $holiday, 'after' => $d->gt($last), 'row' => $code === '' ? null : $row];
        }

        return $days;
    }

    /** @return array{0: Carbon, 1: Carbon} the requested first and last day */
    private function requested(?string $from, ?string $to, ?int $year, string $tz): array
    {
        $today = Carbon::now($tz)->startOfDay();
        if ($from === null && $to === null) {
            $year ??= (int) $today->year;
            if ($year > $today->year || $year < 2020) {
                throw ValidationException::withMessages(['year' => 'Choose a year from 2020 to '.$today->year.'.']);
            }
            $from = "$year-01-01";
            $to = "$year-12-31";
        }
        if ($from === null || $to === null) {
            throw ValidationException::withMessages(['from' => 'Give both the first and the last day.']);
        }
        $start = Carbon::parse($from, $tz)->startOfDay();
        $end = Carbon::parse($to, $tz)->startOfDay();
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['to' => 'The last day is before the first day.']);
        }
        if ($start->year < 2020 || $start->gt($today)) {
            throw ValidationException::withMessages(['from' => 'Choose a first day from 2020 to today.']);
        }
        if ($start->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['to' => 'Choose at most one year.']);
        }

        return [$start, $end];
    }

    /** @return array{0: string, 1: string} kind (month, quarter, year, custom) and a label */
    public static function describe(Carbon $start, Carbon $end): array
    {
        $wholeMonths = $start->day === 1 && $end->isSameDay($end->copy()->endOfMonth());
        $months = ($end->year - $start->year) * 12 + $end->month - $start->month + 1;
        if ($wholeMonths && $months === 1) {
            return ['month', $start->format('F Y')];
        }
        if ($wholeMonths && $months === 3 && $start->month % 3 === 1) {
            return ['quarter', 'Q'.intdiv($start->month + 2, 3).' '.$start->year];
        }
        if ($wholeMonths && $months === 12 && $start->month === 1) {
            return ['year', (string) $start->year];
        }

        return ['custom', $start->format('j M Y').' to '.$end->format('j M Y')];
    }

    /** @return array{0: Carbon, 1: Carbon} the period before: previous month, quarter, year, or as many days */
    public static function previous(string $kind, Carbon $start, Carbon $end): array
    {
        return match ($kind) {
            'month' => [$start->copy()->subMonthNoOverflow()->startOfMonth(), $start->copy()->subDay()],
            'quarter' => [$start->copy()->subMonthsNoOverflow(3)->startOfMonth(), $start->copy()->subDay()],
            'year' => [$start->copy()->subYear()->startOfYear(), $start->copy()->subDay()],
            default => [$start->copy()->subDays($start->diffInDays($end) + 1), $start->copy()->subDay()],
        };
    }

    /** Adds up the daily summaries of the period into organisation, month, unit and person buckets. */
    private function collect(?array $scope, Carbon $start, Carbon $end, ?int $departmentId, bool $detail, bool $keepRows = false): array
    {
        $tz = config('attendance.timezone');
        $out = ['totals' => self::bucket(), 'months' => [], 'units' => [], 'people' => [],
            'explained' => array_fill_keys(array_keys(AbsenceReason::REASONS), 0), 'rows' => []];
        $addedOn = Employee::query()->when($scope !== null, fn ($q) => $q->whereInList('employee_id', $scope))
            ->whereNotNull('created_at')->get(['employee_id', 'created_at'])
            ->mapWithKeys(fn ($e) => [(string) $e->employee_id => $e->created_at->copy()->setTimezone($tz)->toDateString()])->all();

        $through = $end->gte($start) ? $end->copy() : $start->copy();
        for ($month = $start->copy()->startOfMonth(); $month->lte($through); $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $from = $month->lt($start) ? $start->copy() : $month->copy();
            $to = self::earlier($month->copy()->endOfMonth()->startOfDay(), $end);
            if ($detail) {
                $out['months'][$key] = self::bucket() + ['key' => $key, 'label' => $month->format('M y'), 'future' => $from->gt($end)];
            }
            if ($from->gt($end)) {
                continue;
            }
            foreach ($this->summaries->summarise($scope, $from, $to, $departmentId) as $row) {
                if ($keepRows) {
                    $out['rows'][$row['date']] = $row;
                }
                if (! $row['work_day']) {
                    // Worked on a public holiday or a day off: not a day due (nor is a rejected clock-in).
                    $out['totals']['worked_days_off'] += (int) ($row['events'] !== []);

                    continue;
                }
                $id = (string) $row['employee_id'];
                if (self::dayKey($row) === 'unexplained' && isset($addedOn[$id]) && $row['date'] < $addedOn[$id]) {
                    continue; // not yet in the system
                }
                $day = $this->day($row);
                self::add($out['totals'], $day);
                if (! $detail) {
                    continue;
                }
                if ($day['key'] === 'explained' && ($reason = $row['absence']['reason'] ?? null)) {
                    $out['explained'][$reason] = ($out['explained'][$reason] ?? 0) + 1;
                }
                self::add($out['months'][$key], $day);
                $unit = $row['department'] ?? 'No unit';
                $out['units'][$unit] ??= self::bucket() + ['unit' => $unit, 'staff_ids' => []];
                $out['units'][$unit]['staff_ids'][$id] = true;
                self::add($out['units'][$unit], $day);
                $out['people'][$id] ??= self::bucket() + ['employee_id' => $id, 'name' => $row['display_name'], 'unit' => $unit];
                self::add($out['people'][$id], $day);
            }
        }

        return $out;
    }

    /** attended, leave, explained or unexplained. */
    public static function dayKey(array $row): string
    {
        $status = $row['status'];
        if ($status === 'exception' && ! $row['events'] && ! ($row['computer']['used'] ?? false)) {
            // Only a clock-in rejected at the photo check: nobody is shown to have been there.
            $status = $row['leave'] ? 'leave' : (($row['absence']['status'] ?? null) === 'accepted' ? 'explained' : 'no_record');
        }

        return match ($status) {
            'recorded', 'exception' => 'attended',
            'leave' => 'leave',
            'explained' => 'explained',
            default => 'unexplained',
        };
    }

    /** What one daily summary row adds. */
    private function day(array $row): array
    {
        $key = self::dayKey($row);
        $flags = $row['flags'];
        $late = in_array('late', $flags, true) || in_array('late_explained', $flags, true);
        $lateMinutes = 0;
        if ($late && $row['first_in'] && ($shift = $this->shifts[$row['shift'] ?? ''] ?? null)) {
            $lateMinutes = max(0, self::minutes($row['first_in']) - self::minutes($shift->start()));
        }

        // Windows records no sign-out: such a day can have no clock-out of its own.
        $computer = $key === 'attended' && self::method($row) === 'computer';
        $noLeavingTime = $key === 'attended' && (in_array('missing_out', $flags, true)
            || ($computer && ! in_array('official_clock_out', $flags, true)));

        return [
            'key' => $key,
            'pending_reason' => $key === 'unexplained' && ($row['absence']['status'] ?? null) === 'pending',
            'late' => $key === 'attended' && $late,
            'late_unexplained' => $key === 'attended' && in_array('late', $flags, true),
            'late_minutes' => $key === 'attended' ? $lateMinutes : 0,
            'early' => in_array('early_departure', $flags, true),
            'can_clock_out' => $key === 'attended' && ! $computer,
            'no_clock_out' => $key === 'attended' && ! $computer && (in_array('missing_out', $flags, true) || in_array('official_clock_out', $flags, true)),
            'official_out' => in_array('official_clock_out', $flags, true),
            'method' => $key === 'attended' ? self::method($row) : null,
            'hours_left_out' => $noLeavingTime,
            'worked' => $noLeavingTime ? 0 : (int) $row['worked_minutes'],
            'scheduled' => (int) ($row['scheduled_minutes'] ?? 0),
            'unaccounted' => match (true) {
                $key === 'unexplained' => (int) ($row['scheduled_minutes'] ?? 0),
                $key === 'attended' && ! $noLeavingTime && ! in_array('late_explained', $flags, true)
                    => max(0, (int) ($row['scheduled_minutes'] ?? 0) - (int) $row['worked_minutes']),
                default => 0,
            },
            'expected' => $key === 'leave' || $noLeavingTime ? 0 : (int) ($row['scheduled_minutes'] ?? 0),
            'in' => $key === 'attended' && $row['first_in'] ? self::minutes($row['first_in']) : null,
            // Real clock-outs only: not a last sign-in, nor the official end.
            'out' => $key === 'attended' && ! $computer && ! in_array('official_clock_out', $flags, true) && $row['last_out'] ? self::minutes($row['last_out']) : null,
        ];
    }

    /** How an attended day was recorded: the source of its first clock-in. */
    public static function method(array $row): string
    {
        if (($row['computer']['used'] ?? false) === true) {
            return 'computer';
        }
        $events = $row['events'] ?? [];
        $first = collect($events)->firstWhere('type', 'IN') ?? ($events[0] ?? null);

        return match ($first['source'] ?? null) {
            'card' => 'card',
            'credential' => 'wallet',
            'web' => 'web',
            default => 'manual',
        };
    }

    private static function bucket(): array
    {
        return ['due' => 0, 'attended' => 0, 'leave' => 0, 'explained' => 0, 'unexplained' => 0, 'pending_reason' => 0,
            'late' => 0, 'late_unexplained' => 0, 'late_minutes' => 0, 'early_departure' => 0, 'no_clock_out' => 0, 'clock_out_days' => 0, 'official_clock_out' => 0,
            'worked_minutes' => 0, 'expected_minutes' => 0, 'hours_left_out' => 0, 'worked_days_off' => 0,
            'unaccounted_minutes' => 0, 'scheduled_minutes' => 0,
            'methods' => array_fill_keys(array_keys(self::METHODS), 0), 'in_sum' => 0, 'in_days' => 0, 'out_sum' => 0, 'out_days' => 0];
    }

    private static function add(array &$b, array $d): void
    {
        $b['due']++;
        $b[$d['key']]++;
        $b['pending_reason'] += (int) $d['pending_reason'];
        $b['late'] += (int) $d['late'];
        $b['late_unexplained'] += (int) $d['late_unexplained'];
        $b['late_minutes'] += $d['late_minutes'];
        $b['early_departure'] += (int) $d['early'];
        $b['no_clock_out'] += (int) $d['no_clock_out'];
        $b['clock_out_days'] += (int) $d['can_clock_out'];
        $b['hours_left_out'] += (int) $d['hours_left_out'];
        $b['official_clock_out'] += (int) $d['official_out'];
        $b['worked_minutes'] += $d['worked'];
        $b['expected_minutes'] += $d['expected'];
        $b['unaccounted_minutes'] += $d['unaccounted'];
        $b['scheduled_minutes'] += $d['scheduled'];
        if ($d['method']) {
            $b['methods'][$d['method']]++;
        }
        if ($d['in'] !== null) {
            $b['in_sum'] += $d['in'];
            $b['in_days']++;
        }
        if ($d['out'] !== null) {
            $b['out_sum'] += $d['out'];
            $b['out_days']++;
        }
    }

    /** Rates, usual times and bands of a bucket. */
    private function finish(array $b): array
    {
        $rates = [
            'attendance_rate' => self::rate($b['attended'], $b['due'] - $b['leave']),
            'accounted_rate' => self::rate($b['attended'] + $b['leave'] + $b['explained'], $b['due']),
            'unexplained_rate' => self::rate($b['unexplained'], $b['due']),
            'late_explained' => $b['late'] - $b['late_unexplained'],
            'late_rate' => self::rate($b['late'], $b['attended']),
            'late_unexplained_rate' => self::rate($b['late_unexplained'], $b['attended']),
            'average_late_minutes' => $b['late'] ? (int) round($b['late_minutes'] / $b['late']) : null,
            'hours_rate' => self::rate($b['worked_minutes'], $b['expected_minutes']),
            'no_clock_out_rate' => self::rate($b['no_clock_out'], $b['clock_out_days']),
            'worked_hours' => round($b['worked_minutes'] / 60, 2),
            'expected_hours' => round($b['expected_minutes'] / 60, 2),
            'unaccounted_hours' => round($b['unaccounted_minutes'] / 60, 2),
            // In working days of the average scheduled length (8 hours if nothing is scheduled).
            'unaccounted_days' => round($b['unaccounted_minutes'] / ($b['due'] && $b['scheduled_minutes'] ? $b['scheduled_minutes'] / $b['due'] : 480), 1),
            'average_hours_per_day' => $b['attended'] > $b['hours_left_out'] ? round($b['worked_minutes'] / 60 / ($b['attended'] - $b['hours_left_out']), 2) : null,
            'usual_in' => $b['in_days'] ? self::clock((int) round($b['in_sum'] / $b['in_days'])) : null,
            'usual_out' => $b['out_days'] ? self::clock((int) round($b['out_sum'] / $b['out_days'])) : null,
        ];
        if (isset($b['staff_ids'])) {
            $b['staff'] = count($b['staff_ids']);
            unset($b['staff_ids']);
        }
        unset($b['in_sum'], $b['in_days'], $b['out_sum'], $b['out_days']);
        $b += $rates;
        $b['bands'] = $this->bands($b);
        $b['band'] = self::worst($b['bands']);
        $b['concerns'] = $this->reasons($b, 'concern');
        $b['watches'] = $this->reasons($b, 'watch');
        $b['severity'] = self::severity($b['band']);
        $b['concern_count'] = count($b['concerns']);

        return $b;
    }

    /**
     * Good, watch or concern per measure (null: not enough days to judge). Unexplained absence is
     * judged in days per quarter (63 working days), scaled to the days due.
     *
     * @return array<string, ?string>
     */
    private function bands(array $b): array
    {
        $c = config('attendance.performance');
        $higherIsBetter = fn (?float $v, array $t) => $v === null ? null : ($v >= $t['good'] ? 'good' : ($v >= $t['watch'] ? 'watch' : 'concern'));
        $lowerIsBetter = fn (?float $v, array $t) => $v === null ? null : ($v <= $t['good'] ? 'good' : ($v <= $t['watch'] ? 'watch' : 'concern'));
        $enoughDue = $b['due'] - $b['leave'] >= self::MIN_DAYS;
        $enoughAttended = $b['attended'] >= self::MIN_DAYS;
        $perQuarter = $b['due'] > 0 ? $b['unexplained'] * 63 / $b['due'] : null;

        return [
            'attendance_rate' => $enoughDue ? $higherIsBetter($b['attendance_rate'], $c['attendance_rate']) : null,
            'unexplained' => $enoughDue ? $lowerIsBetter($perQuarter === null ? null : round($perQuarter, 2), $c['unexplained_per_quarter']) : null,
            'late' => $enoughAttended ? $lowerIsBetter($b['late_unexplained_rate'], $c['late_rate']) : null,
            'hours' => $b['attended'] - $b['hours_left_out'] >= self::MIN_DAYS && $b['expected_minutes'] > 0 ? $higherIsBetter($b['hours_rate'], $c['hours_rate']) : null,
            'no_clock_out' => $b['clock_out_days'] >= self::MIN_DAYS ? ($b['no_clock_out_rate'] <= $c['no_clock_out_rate']['good'] ? 'good' : 'watch') : null,
        ];
    }

    /** Plain reasons for the measures in this band, for the watch list. */
    private function reasons(array $b, string $band): array
    {
        $pct = fn (?float $v) => $v === null ? '—' : rtrim(rtrim(number_format($v, 1), '0'), '.').'%';
        $text = [
            'attendance_rate' => 'attendance '.$pct($b['attendance_rate']),
            'unexplained' => $b['unexplained'].' unexplained absent day'.($b['unexplained'] === 1 ? '' : 's'),
            'late' => 'late without a reason on '.$pct($b['late_unexplained_rate']).' of days',
            'hours' => 'hours '.$pct($b['hours_rate']).' of expected',
            'no_clock_out' => 'no clock-out on '.$pct($b['no_clock_out_rate']).' of days',
        ];

        return array_values(array_map(fn ($k) => $text[$k], array_keys(array_filter($b['bands'], fn ($v) => $v === $band))));
    }

    private static function worst(array $bands): ?string
    {
        $known = array_filter($bands);

        return $known ? array_reduce($known, fn ($w, $b) => self::severity($b) > self::severity($w) ? $b : $w, 'good') : null;
    }

    public static function severity(?string $band): int
    {
        return ['good' => 1, 'watch' => 2, 'concern' => 3][$band] ?? 0;
    }

    private static function methodRows(array $totals): array
    {
        $all = array_sum($totals['methods']);

        return collect(self::METHODS)->map(fn ($label, $code) => ['method' => $code, 'label' => $label,
            'days' => $totals['methods'][$code], 'share' => self::rate($totals['methods'][$code], $all)])->values()->all();
    }

    /** Percentage with 2 decimal places, or null when there is nothing to divide by. */
    public static function rate(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 2) : null;
    }

    /** The earlier of two days, as a new instance. */
    private static function earlier(Carbon $a, Carbon $b): Carbon
    {
        return ($a->lt($b) ? $a : $b)->copy();
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    private function organisationName(User $user, ?int $departmentId): string
    {
        if ($departmentId) {
            return Department::whereKey($departmentId)->value('name') ?? 'Unit '.$departmentId;
        }

        return match ($user->scope()) {
            'all' => 'All ministries',
            'organisation' => $user->department?->name ?? 'Organisation',
            'team' => ($user->department?->name ? $user->department->name.' (team)' : 'Team'),
            default => $user->display_name,
        };
    }
}
