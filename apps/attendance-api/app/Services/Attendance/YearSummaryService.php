<?php

namespace App\Services\Attendance;

use App\Models\AbsenceReason;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The one-page attendance summary for a Director or Permanent Secretary: one calendar year
 * (to yesterday, for the current year) for the people the user may see, optionally one unit
 * and the units below it. Built from the same daily summaries as the reports, month by month.
 *
 * Definitions (also printed on the page):
 * - days due: working days in each person's schedule, not public holidays, from the day the
 *   person was added to the system (earlier days count only if something was recorded);
 * - attended: days due with at least one clock-in;
 * - attendance rate: attended / (days due - leave and duty days);
 * - explained absence: no clock-in, covered by an accepted absence reason;
 * - unexplained absence: no clock-in, no leave, no accepted reason. It includes forgotten
 *   clock-ins, so it is a prompt to follow up, not proof of absence.
 */
class YearSummaryService
{
    public function __construct(private readonly DailySummaryService $summaries) {}

    public function build(User $user, int $year, ?int $departmentId): array
    {
        $tz = config('attendance.timezone');
        $today = Carbon::now($tz)->startOfDay();
        if ($year > (int) $today->year || $year < 2020) {
            throw ValidationException::withMessages(['year' => 'Choose a year from 2020 to '.$today->year.'.']);
        }
        $start = Carbon::create($year, 1, 1, 0, 0, 0, $tz);
        $end = Carbon::create($year, 12, 31, 0, 0, 0, $tz);
        if ($end->gte($today)) {
            $end = $today->copy()->subDay(); // today is not over yet
        }

        $scope = $user->visibleEmployeeIds();
        // Day each person was added (local date); null: before this was recorded, count all year.
        $addedOn = Employee::query()->when($scope !== null, fn ($q) => $q->whereInList('employee_id', $scope))
            ->whereNotNull('created_at')->get(['employee_id', 'created_at'])
            ->mapWithKeys(fn ($e) => [(string) $e->employee_id => $e->created_at->copy()->setTimezone($tz)->toDateString()])->all();
        $months = [];
        $people = [];
        $units = [];
        $explainedBy = array_fill_keys(array_keys(AbsenceReason::REASONS), 0);
        $t = ['due' => 0, 'attended' => 0, 'leave' => 0, 'explained' => 0, 'unexplained' => 0, 'pending_reason' => 0,
            'late' => 0, 'late_explained' => 0, 'early_departure' => 0, 'missing_out' => 0, 'worked_minutes' => 0, 'expected_minutes' => 0, 'worked_days_off' => 0];

        for ($m = 1; $m <= 12; $m++) {
            $from = Carbon::create($year, $m, 1, 0, 0, 0, $tz);
            $to = $from->copy()->endOfMonth()->startOfDay();
            $label = $from->format('M');
            $months[$m] = ['month' => $label, 'due' => 0, 'attended' => 0, 'leave' => 0, 'unexplained' => 0, 'rate' => null, 'future' => $from->gt($end)];
            if ($from->gt($end)) {
                continue;
            }
            if ($to->gt($end)) {
                $to = $end->copy();
            }
            foreach ($this->summaries->summarise($scope, $from, $to, $departmentId) as $row) {
                $t['worked_minutes'] += $row['worked_minutes'];
                if (array_intersect(['holiday', 'off_day'], $row['flags'])) {
                    $t['worked_days_off']++; // worked on a public holiday or a day off: not a day due

                    continue;
                }
                $id = (string) $row['employee_id'];
                if ($row['status'] === 'no_record' && isset($addedOn[$id]) && $row['date'] < $addedOn[$id]) {
                    continue; // not yet in the system
                }
                $unit = $row['department'] ?? 'No unit';
                $people[$id] ??= ['employee_id' => $id, 'name' => $row['display_name'], 'unit' => $unit, 'due' => 0, 'attended' => 0, 'leave' => 0, 'unexplained' => 0];
                $units[$unit] ??= ['unit' => $unit, 'staff' => [], 'due' => 0, 'attended' => 0, 'leave' => 0, 'unexplained' => 0];
                $units[$unit]['staff'][$id] = true;
                $key = match ($row['status']) {
                    'recorded', 'exception' => 'attended',
                    'leave' => 'leave',
                    'explained' => 'explained',
                    default => 'unexplained',
                };
                $t['due']++;
                $t[$key]++;
                $months[$m]['due']++;
                $people[$id]['due']++;
                $units[$unit]['due']++;
                if (isset($months[$m][$key])) {
                    $months[$m][$key]++;
                    $people[$id][$key]++;
                    $units[$unit][$key]++;
                }
                if ($key === 'explained') {
                    $explainedBy[$row['absence']['reason']] = ($explainedBy[$row['absence']['reason']] ?? 0) + 1;
                }
                if ($key === 'unexplained' && ($row['absence']['status'] ?? null) === 'pending') {
                    $t['pending_reason']++;
                }
                if ($key !== 'leave') {
                    $t['expected_minutes'] += $row['scheduled_minutes'] ?? 0;
                }
                foreach (['late', 'early_departure', 'missing_out'] as $flag) {
                    if (in_array($flag, $row['flags'], true)) {
                        $t[$flag]++;
                    }
                }
                if (in_array('late_explained', $row['flags'], true)) {
                    $t['late']++; // all late arrivals, of which these have an accepted reason
                    $t['late_explained']++;
                }
            }
        }

        foreach ($months as &$month) {
            $month['rate'] = self::rate($month['attended'], $month['due'] - $month['leave']);
        }
        unset($month);
        $withRate = fn (array $r) => $r + ['rate' => self::rate($r['attended'], $r['due'] - $r['leave'])];
        $topPeople = collect($people)->filter(fn ($p) => $p['unexplained'] > 0)
            ->sortBy([['unexplained', 'desc'], ['name', 'asc']])->take(10)->map($withRate)->values();
        $unitRows = collect($units)->map(fn ($u) => $withRate(['staff' => count($u['staff'])] + $u))->values();

        return [
            'year' => $year,
            'from' => $start->toDateString(),
            'to' => $end->gte($start) ? $end->toDateString() : null,
            'organisation' => $this->organisationName($user, $departmentId),
            'prepared_by' => $user->display_name,
            'generated_at' => Carbon::now($tz)->format('Y-m-d H:i'),
            'staff' => count($people),
            'totals' => $t + [
                'attendance_rate' => self::rate($t['attended'], $t['due'] - $t['leave']),
                'accounted_rate' => self::rate($t['attended'] + $t['leave'] + $t['explained'], $t['due']),
                'unexplained_rate' => self::rate($t['unexplained'], $t['due']),
                'worked_hours' => round($t['worked_minutes'] / 60, 2),
                'expected_hours' => round($t['expected_minutes'] / 60, 2),
                'hours_rate' => self::rate($t['worked_minutes'], $t['expected_minutes']),
                'average_hours_per_day' => $t['attended'] ? round($t['worked_minutes'] / 60 / $t['attended'], 2) : null,
            ],
            'explained_by_reason' => collect($explainedBy)->filter()->map(fn ($days, $code) => [
                'reason' => $code, 'label' => AbsenceReason::REASONS[$code] ?? $code, 'days' => $days,
            ])->sortByDesc('days')->values(),
            'months' => array_values($months),
            // Units with the most unexplained absent days first (at most 8 on the page).
            'units' => $unitRows->sortBy([['unexplained', 'desc'], ['unit', 'asc']])->take(8)->values(),
            'unit_count' => $unitRows->count(),
            'people' => $topPeople,
        ];
    }

    /** Percentage with 2 decimal places, or null when there is nothing to divide by. */
    public static function rate(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 2) : null;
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
