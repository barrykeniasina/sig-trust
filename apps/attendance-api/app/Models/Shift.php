<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A work schedule: daily hours on the given working days, with a grace period for lateness
 * and an unpaid break. An end time before the start time is an overnight schedule: the day
 * starts in the evening and ends the next morning.
 */
class Shift extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'start_local', 'end_local', 'grace_minutes', 'is_default', 'work_days', 'break_minutes', 'active', 'auto_clock_out'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'active' => 'boolean', 'auto_clock_out' => 'boolean', 'grace_minutes' => 'integer', 'break_minutes' => 'integer'];
    }

    /** "08:00:00.0000000" (SQL Server time) to "08:00". */
    public function start(): string
    {
        return substr((string) $this->start_local, 0, 5);
    }

    public function end(): string
    {
        return substr((string) $this->end_local, 0, 5);
    }

    /** @return list<int> ISO weekdays, Monday = 1 */
    public function workDays(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $this->work_days))));
    }

    public function worksOn(int $isoWeekday): bool
    {
        return in_array($isoWeekday, $this->workDays(), true);
    }

    /** End of the official hours of the day that starts on $date (the next morning for overnight). */
    public function officialEnd(string $date, string $tz): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse($date.' '.$this->end(), $tz)->addDays($this->isOvernight() ? 1 : 0);
    }

    public function isOvernight(): bool
    {
        return $this->end() <= $this->start();
    }

    /** Scheduled working time in minutes, without the unpaid break. */
    public function scheduledMinutes(): int
    {
        $span = self::minutes($this->end()) - self::minutes($this->start());
        if ($span <= 0) {
            $span += 24 * 60;
        }

        return max(0, $span - (int) $this->break_minutes);
    }

    /**
     * Overnight schedules: clock-ins before this local time belong to the previous day's
     * shift. It is the middle of the time off between the end and the next start.
     */
    public function overnightCutoff(): string
    {
        $end = self::minutes($this->end());
        $cut = $end + intdiv(self::minutes($this->start()) - $end, 2);

        return sprintf('%02d:%02d:00', intdiv($cut, 60), $cut % 60);
    }

    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'start' => $this->start(),
            'end' => $this->end(),
            'work_days' => $this->workDays(),
            'break_minutes' => (int) $this->break_minutes,
            'grace_minutes' => (int) $this->grace_minutes,
            'scheduled_minutes' => $this->scheduledMinutes(),
            'overnight' => $this->isOvernight(),
            'is_default' => (bool) $this->is_default,
            'active' => (bool) $this->active,
            // No clock-out by the end of the official hours: the end time is recorded as the clock-out.
            'auto_clock_out' => (bool) $this->auto_clock_out,
        ];
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }
}
