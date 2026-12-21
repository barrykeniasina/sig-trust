<?php

namespace App\Services\Attendance;

use App\Models\AbsenceReason;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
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
 * - late: first clock-in after the start plus the grace minutes; "unexplained late" has no
 *   accepted reason; minutes late are counted from the start of the schedule;
 * - hours: paired clock-in and clock-out time against the scheduled time;
 * - no clock-out: days ending with "Missing OUT" or the official clock-out;
 * - recorded by: the way each attended day was recorded (kiosk card, wallet, computer sign-in,
 *   web, or manual entry and correction).
 *
 * Bands (Good / Watch / Concern, config attendance.performance) prompt a conversation; they
 * are not a decision. Per-person figures only for users with "performance" read permission.
 */
class PeriodSummaryService
{
    public const METHODS = ['card' => 'Kiosk card', 'wallet' => 'Wallet', 'computer' => 'Computer sign-in', 'web' => 'Web', 'manual' => 'Manual or correction'];

    /** Fewer days than this: no band (not enough to judge). */
    public const MIN_DAYS = 5;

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
        $current = $this->collect($user, $start, $last, $departmentId, true);
        $before = $this->collect($user, $prevStart, self::earlier($prevEnd, $yesterday), $departmentId, false);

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
    private function collect(User $user, Carbon $start, Carbon $end, ?int $departmentId, bool $detail): array
    {
        $tz = config('attendance.timezone');
        $out = ['totals' => self::bucket(), 'months' => [], 'units' => [], 'people' => [],
            'explained' => array_fill_keys(array_keys(AbsenceReason::REASONS), 0)];
        $scope = $user->visibleEmployeeIds();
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
                if (array_intersect(['holiday', 'off_day'], $row['flags'])) {
                    $out['totals']['worked_days_off']++; // worked on a public holiday or a day off: not a day due

                    continue;
                }
                $id = (string) $row['employee_id'];
                if ($row['status'] === 'no_record' && isset($addedOn[$id]) && $row['date'] < $addedOn[$id]) {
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

    /** What one daily summary row adds. */
    private function day(array $row): array
    {
        $key = match ($row['status']) {
            'recorded', 'exception' => 'attended',
            'leave' => 'leave',
            'explained' => 'explained',
            default => 'unexplained',
        };
        $flags = $row['flags'];
        $late = in_array('late', $flags, true) || in_array('late_explained', $flags, true);
        $lateMinutes = 0;
        if ($late && $row['first_in'] && ($shift = $this->shifts[$row['shift'] ?? ''] ?? null)) {
            $lateMinutes = max(0, self::minutes($row['first_in']) - self::minutes($shift->start()));
        }

        return [
            'key' => $key,
            'pending_reason' => $key === 'unexplained' && ($row['absence']['status'] ?? null) === 'pending',
            'late' => $key === 'attended' && $late,
            'late_unexplained' => $key === 'attended' && in_array('late', $flags, true),
            'late_minutes' => $key === 'attended' ? $lateMinutes : 0,
            'early' => in_array('early_departure', $flags, true),
            'no_clock_out' => $key === 'attended' && (in_array('missing_out', $flags, true) || in_array('official_clock_out', $flags, true)),
            'official_out' => in_array('official_clock_out', $flags, true),
            'method' => $key === 'attended' ? self::method($row) : null,
            'worked' => (int) $row['worked_minutes'],
            'expected' => $key === 'leave' ? 0 : (int) ($row['scheduled_minutes'] ?? 0),
            'in' => $key === 'attended' && $row['first_in'] ? self::minutes($row['first_in']) : null,
            'out' => $key === 'attended' && $row['last_out'] ? self::minutes($row['last_out']) : null,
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
            'late' => 0, 'late_unexplained' => 0, 'late_minutes' => 0, 'early_departure' => 0, 'no_clock_out' => 0, 'official_clock_out' => 0,
            'worked_minutes' => 0, 'expected_minutes' => 0, 'worked_days_off' => 0,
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
        $b['official_clock_out'] += (int) $d['official_out'];
        $b['worked_minutes'] += $d['worked'];
        $b['expected_minutes'] += $d['expected'];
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
            'no_clock_out_rate' => self::rate($b['no_clock_out'], $b['attended']),
            'worked_hours' => round($b['worked_minutes'] / 60, 2),
            'expected_hours' => round($b['expected_minutes'] / 60, 2),
            'average_hours_per_day' => $b['attended'] ? round($b['worked_minutes'] / 60 / $b['attended'], 2) : null,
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
            'hours' => $enoughAttended && $b['expected_minutes'] > 0 ? $higherIsBetter($b['hours_rate'], $c['hours_rate']) : null,
            'no_clock_out' => $enoughAttended ? $lowerIsBetter($b['no_clock_out_rate'], $c['no_clock_out_rate']) : null,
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
