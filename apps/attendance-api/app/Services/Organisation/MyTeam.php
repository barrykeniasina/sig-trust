<?php

namespace App\Services\Organisation;

use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\User;
use App\Services\Attendance\DailySummaryService;
use App\Services\Attendance\WorkCalendar;
use App\Support\Listing;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A supervisor's own team: today's attendance and who is away when. Read only.
 * Someone away is "leave" or "duty" and nothing more: the kind of leave can say that a person is
 * ill, so it is left out, like reasons and documents. Only approved leave counts.
 */
final class MyTeam
{
    /** How far ahead "coming up" looks, in days. */
    public const AHEAD = 60;

    private const UPCOMING = 30;

    private const APPROVED = ['leave', 'duty', 'remote'];

    private const PER_PAGE = 40;

    public function __construct(private readonly OrgStructure $org, private readonly DailySummaryService $days) {}

    /** Supervisor roles only. Standing in for a supervisor does not open the page (decided 27 December 2026). */
    public static function allowed(User $user): bool
    {
        return $user->scope() === 'team' && $user->may('reports');
    }

    /** Return only broad attendance categories. No reasons, evidence or clocking details. */
    public function today(User $user, Carbon $now): array
    {
        $rows = $this->days->summarise($user->ownVisibleEmployeeIds() ?? [], $now, $now, liveAt: $now, includeDaysOff: true);

        $status = [];
        foreach ($rows as $row) {
            $status[(string) $row['employee_id']] = $row['category'] === 'duty' && $row['leave'] === 'remote'
                ? 'remote' : $row['category'];
        }

        return ['date' => $now->toDateString(), 'as_of' => $now->format('H:i'), 'total' => count($status),
            'categories' => array_count_values($status), 'status' => (object) $status];
    }

    /** @param array{unit?: ?int, search?: ?string, away?: bool, page?: int} $filters */
    public function calendar(User $user, Carbon $month, array $filters): array
    {
        $now = Carbon::now(config('attendance.timezone'));
        $today = $now->copy()->startOfDay();
        $from = $month->copy()->startOfMonth()->toDateString();
        $to = $month->copy()->endOfMonth()->toDateString();
        $team = Employee::with('department')->notDeleted()->where('employment_status', 'active')
            ->whereInList('employee_id', $user->ownVisibleEmployeeIds() ?? [])->orderBy('display_name')->orderBy('employee_id')->get();
        $units = $team->pluck('department_id')->filter()->unique()->map(fn ($id) => (int) $id);
        $people = $team;
        if ($unit = $filters['unit'] ?? null) {
            $people = $people->whereIn('department_id', $this->org->subtreeIds($unit));
        }
        $people = Listing::search($people->toBase()->map(fn (Employee $e) => ['employee' => $e, 'name' => (string) $e->display_name, 'id' => (string) $e->employee_id]),
            $filters['search'] ?? null, ['name', 'id'])->keyBy('id');

        $ahead = $today->copy()->addDays(self::AHEAD)->toDateString();
        $first = min($from, $today->toDateString());
        // Include adjacent approved records when estimating the first day back.
        $last = max($to, $today->copy()->addYear()->toDateString());
        $ids = $people->pluck('id')->all();
        $away = $ids ? LeaveRecord::current()->with('type')->whereInList('employee_id', $ids)
            ->where('start_date', '<=', $last)->where('end_date', '>=', $first)->orderBy('start_date')->orderBy('id')->get()->toBase() : collect();
        $work = new WorkCalendar($this->org, $ids, $first, $last);
        $dates = collect(CarbonPeriod::create($from, $to))->map(fn ($d) => $d->toDateString())->values();

        $records = $away->groupBy(fn (LeaveRecord $r) => (string) $r->employee_id);
        $rows = $people->map(fn ($p) => ['employee_id' => $p['id'], 'name' => $p['name'], 'unit' => $p['employee']->department?->name,
            'days' => $dates->map(fn ($date) => self::mark($work, $p['employee'], $date, $records->get($p['id'])))->all()])->values();
        // Of everyone chosen, not only of this page.
        $count = $dates->keys()->map(fn ($i) => $rows->filter(fn ($r) => in_array($r['days'][$i], self::APPROVED, true))->count());
        if ($filters['away'] ?? false) {
            $rows = $rows->filter(fn ($r) => array_intersect($r['days'], self::APPROVED) !== [])->values();
        }
        $list = Listing::page($rows, (int) ($filters['page'] ?? 1), self::PER_PAGE);
        $coming = $away->filter(fn (LeaveRecord $r) => $r->end_date->toDateString() >= $today->toDateString() && $r->start_date->toDateString() <= $ahead)
            ->sortBy(fn (LeaveRecord $r) => $r->start_date->toDateString())->values();

        $outlook = app(TeamAvailability::class)->outlook($user, $list['rows'], $month, $now);

        return [
            'outlook_enabled' => $outlook !== null, 'outlook' => (object) ($outlook ?? []),
            'month' => $month->format('Y-m'), 'today' => $today->toDateString(), 'ahead' => self::AHEAD,
            'dates' => $dates->all(), 'away' => $count->all(),
            'people' => $list['rows'], 'total' => $list['total'], 'page' => $list['page'], 'pages' => $list['pages'], 'team' => $team->count(),
            'units' => $this->units($units),
            'coming' => $coming->take(self::UPCOMING)->map(fn (LeaveRecord $r) => ['name' => $people[(string) $r->employee_id]['name'],
                'unit' => $people[(string) $r->employee_id]['employee']->department?->name, 'kind' => self::kind($r),
                'from' => $r->start_date->toDateString(), 'to' => $r->end_date->toDateString(),
                'return' => self::back($work, $people[(string) $r->employee_id]['employee'], $r, $records->get($r->employee_id), $last)])->all(),
            'coming_total' => $coming->count(),
        ];
    }

    private static function back(WorkCalendar $work, Employee $employee, LeaveRecord $record, Collection $records, string $last): ?string
    {
        $day = $record->end_date->copy();
        for ($i = 0; $i < 30; $i++) {
            $date = $day->addDay()->toDateString();
            if ($date > $last) {
                break;
            }
            if (self::mark($work, $employee, $date, $records) === '') {
                return $date;
            }
        }

        return null;
    }

    /** A blank day has no approved absence. It implies nothing about attendance. */
    private static function mark(WorkCalendar $work, Employee $e, string $date, ?Collection $records): string
    {
        if (! $work->isWorkDay($e, $date)) {
            return $work->holidayFor($e, $date) ? 'holiday' : 'off';
        }
        $record = $records?->first(fn (LeaveRecord $r) => $r->start_date->toDateString() <= $date && $r->end_date->toDateString() >= $date);

        return $record ? self::kind($record) : '';
    }

    /** The same rule as TodaySummary. */
    private static function kind(LeaveRecord $r): string
    {
        if ($r->category === 'remote') {
            return 'remote';
        }

        return ($r->type?->kind ?? (in_array($r->category, ['official_duty', 'remote'], true) ? 'duty' : 'leave')) === 'duty' ? 'duty' : 'leave';
    }

    /** The units the team works in, for the filter: each includes the units below it. */
    private function units(Collection $ids): array
    {
        return $ids->map(fn ($id) => ['id' => $id, 'name' => $this->org->path($id)])->filter(fn ($u) => $u['name'] !== null)->sortBy('name')->values()->all();
    }
}
