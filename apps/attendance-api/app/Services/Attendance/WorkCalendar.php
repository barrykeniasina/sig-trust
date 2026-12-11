<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Services\Organisation\OrgStructure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is expected at work, when. A person's schedule on a date is, in order: their own
 * schedule assignment, the schedule of their unit (or the nearest parent unit), or the
 * default schedule. A day is a working day if the schedule includes the weekday and it is
 * not a public holiday for them (national, or for the province of their unit).
 */
class WorkCalendar
{
    /** @var Collection<int, Shift> */
    private Collection $schedules;

    private ?Shift $default;

    /** @var Collection<string, Collection> assignments by employee */
    private Collection $assignments;

    /** @var array<string, array<string, string>> date => province ('' = national) => name */
    private array $holidays = [];

    /** @param list<string> $employeeIds */
    public function __construct(private readonly OrgStructure $org, array $employeeIds, string $fromDate, string $toDate)
    {
        $this->schedules = Shift::all()->keyBy('id');
        $this->default = $this->schedules->first(fn (Shift $s) => $s->is_default);
        $this->assignments = $employeeIds ? DB::table('shift_assignments')->whereNull('deleted_at')
            ->whereInList('employee_id', $employeeIds)
            ->where('effective_from', '<=', $toDate)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $fromDate))
            ->orderByDesc('effective_from')
            ->get()
            ->groupBy(fn ($a) => (string) $a->employee_id) : collect();
        PublicHoliday::whereBetween('holiday_date', [$fromDate, $toDate])->get()
            ->each(function (PublicHoliday $h) {
                $this->holidays[$h->holiday_date->toDateString()][$h->province ?? ''] = $h->name;
            });
    }

    public static function for(array $employeeIds, string $fromDate, string $toDate): self
    {
        return new self(app(OrgStructure::class), $employeeIds, $fromDate, $toDate);
    }

    public function scheduleFor(Employee $employee, string $date): ?Shift
    {
        $own = ($this->assignments->get((string) $employee->employee_id) ?? collect())
            ->first(fn ($a) => substr((string) $a->effective_from, 0, 10) <= $date
                && (! $a->effective_to || substr((string) $a->effective_to, 0, 10) >= $date));
        $id = $own?->shift_id ?? $this->org->scheduleIdOf($employee->department_id);

        return ($id ? $this->schedules->get($id) : null) ?? $this->default;
    }

    /** Name of the public holiday that applies to the employee on the date, if any. */
    public function holidayFor(Employee $employee, string $date): ?string
    {
        $day = $this->holidays[$date] ?? null;
        if (! $day) {
            return null;
        }
        $province = $this->org->provinceOf($employee->department_id);

        return $day[''] ?? ($province ? ($day[$province] ?? null) : null);
    }

    public function isWorkDay(Employee $employee, string $date): bool
    {
        $schedule = $this->scheduleFor($employee, $date);
        $weekday = Carbon::parse($date)->dayOfWeekIso;
        $works = $schedule ? $schedule->worksOn($weekday) : $weekday <= 5;

        return $works && ! $this->holidayFor($employee, $date);
    }

    /**
     * The work day a clock-in belongs to. On overnight schedules, a clock-in early in the
     * morning belongs to the shift that started the evening before.
     */
    public function workDateOf(Employee $employee, Carbon $local): string
    {
        $previous = $local->copy()->subDay()->toDateString();
        $schedule = $this->scheduleFor($employee, $previous);
        if ($schedule && $schedule->isOvernight() && $local->format('H:i:s') < $schedule->overnightCutoff()) {
            return $previous;
        }

        return $local->toDateString();
    }
}
