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

    private const PER_PAGE = 40;

    public function __construct(private readonly OrgStructure $org, private readonly DailySummaryService $days) {}

    /** Supervisor roles only. Standing in for a supervisor does not open the page (decided 27 December 2026). */
    public static function allowed(User $user): bool
    {
        return $user->scope() === 'team' && $user->may('reports');
    }

    /** @return array{total: int, categories: array<string, int>} the own team, without people covered as a stand-in */
    public function today(User $user, Carbon $now): array
    {
        $rows = $this->days->summarise($user->ownVisibleEmployeeIds() ?? [], $now, $now, liveAt: $now, includeDaysOff: true);

        return ['total' => count($rows), 'categories' => array_count_values(array_column($rows, 'category'))];
    }

    /** @param array{unit?: ?int, search?: ?string, away?: bool, page?: int} $filters */
    public function calendar(User $user, Carbon $month, array $filters): array
    {
        $today = Carbon::now(config('attendance.timezone'))->startOfDay();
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
        $last = max($to, $ahead);
        $ids = $people->pluck('id')->all();
        $away = $ids ? LeaveRecord::current()->with('type')->whereInList('employee_id', $ids)
            ->where('start_date', '<=', $last)->where('end_date', '>=', $first)->orderBy('start_date')->orderBy('id')->get()->toBase() : collect();
        $work = new WorkCalendar($this->org, $ids, $from, $to);
        $dates = collect(CarbonPeriod::create($from, $to))->map(fn ($d) => $d->toDateString())->values();

        $records = $away->groupBy(fn (LeaveRecord $r) => (string) $r->employee_id);
        $rows = $people->map(fn ($p) => ['employee_id' => $p['id'], 'name' => $p['name'], 'unit' => $p['employee']->department?->name,
            'days' => $dates->map(fn ($date) => self::mark($work, $p['employee'], $date, $records->get($p['id'])))->all()])->values();
        // Of everyone chosen, not only of this page.
        $count = $dates->keys()->map(fn ($i) => $rows->filter(fn ($r) => in_array($r['days'][$i], ['leave', 'duty'], true))->count());
        if ($filters['away'] ?? false) {
            $rows = $rows->filter(fn ($r) => array_intersect($r['days'], ['leave', 'duty']) !== [])->values();
        }
        $list = Listing::page($rows, (int) ($filters['page'] ?? 1), self::PER_PAGE);
        $coming = $away->filter(fn (LeaveRecord $r) => $r->end_date->toDateString() >= $today->toDateString() && $r->start_date->toDateString() <= $ahead)
            ->sortBy(fn (LeaveRecord $r) => $r->start_date->toDateString())->values();

        return [
            'month' => $month->format('Y-m'), 'today' => $today->toDateString(), 'ahead' => self::AHEAD,
            'dates' => $dates->all(), 'away' => $count->all(),
            'people' => $list['rows'], 'total' => $list['total'], 'page' => $list['page'], 'pages' => $list['pages'], 'team' => $team->count(),
            'units' => $this->units($units),
            'coming' => $coming->take(self::UPCOMING)->map(fn (LeaveRecord $r) => ['name' => $people[(string) $r->employee_id]['name'],
                'unit' => $people[(string) $r->employee_id]['employee']->department?->name, 'kind' => self::kind($r),
                'from' => $r->start_date->toDateString(), 'to' => $r->end_date->toDateString()])->all(),
            'coming_total' => $coming->count(),
        ];
    }

    /** '' (at work), leave, duty, holiday or off. Weekends and holidays inside a leave are not leave days. */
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
        return ($r->type?->kind ?? (in_array($r->category, ['official_duty', 'remote'], true) ? 'duty' : 'leave')) === 'duty' ? 'duty' : 'leave';
    }

    /** The units the team works in, for the filter: each includes the units below it. */
    private function units(Collection $ids): array
    {
        return $ids->map(fn ($id) => ['id' => $id, 'name' => $this->org->path($id)])->filter(fn ($u) => $u['name'] !== null)->sortBy('name')->values()->all();
    }
}
