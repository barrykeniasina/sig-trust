<?php

namespace App\Console\Commands;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Services\Attendance\WebClock;
use App\Services\Attendance\WorkCalendar;
use App\Services\Notifications\Notifier;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reminds people who clocked in, and have not clocked out, to clock out: from
 * ATTENDANCE_CLOCKOUT_REMINDER_MINUTES before their schedule ends until two hours after it.
 * Once per person and work day; the bell, and email when it is on. Run every 5 minutes
 * (./uat.sh reminders).
 */
class ClockOutReminders extends Command
{
    protected $signature = 'attendance:clockout-reminders';

    protected $description = 'Remind people still clocked in to clock out before their schedule ends';

    /** No reminder this long after the end: the job was not running then. */
    private const LATE_HOURS = 2;

    public function handle(Notifier $notifier): int
    {
        $minutes = (int) config('attendance.web_clock.reminder_minutes');
        if ($minutes <= 0) {
            $this->line('Clock-out reminders are off (ATTENDANCE_CLOCKOUT_REMINDER_MINUTES is 0)');

            return self::SUCCESS;
        }
        $tz = config('attendance.timezone');
        $now = Carbon::now($tz);
        $counts = ['clocked_in' => 0, 'reminded' => 0, 'not_yet' => 0, 'reminded_before' => 0, 'no_account' => 0];

        // Each person's latest clock-in or clock-out of the last day: still clocked in if it is an IN.
        $latest = AttendanceEvent::effective()->where('occurred_at', '>=', $now->copy()->utc()->subHours(24))
            ->orderBy('occurred_at')->get(['id', 'employee_id', 'event_type', 'occurred_at'])
            ->keyBy(fn ($e) => (string) $e->employee_id)->filter(fn ($e) => $e->event_type === 'IN');
        if ($latest->isEmpty()) {
            $this->info('Clock-out reminders: nobody is clocked in');

            return self::SUCCESS;
        }
        $employees = Employee::whereInList('employee_id', $latest->keys()->all())->notDeleted()->get()->keyBy(fn ($e) => (string) $e->employee_id);
        $calendar = WorkCalendar::for($employees->keys()->all(), $now->copy()->subDay()->toDateString(), $now->toDateString());
        $done = DB::table('clock_out_reminders')->where('work_date', '>=', $now->copy()->subDays(2)->toDateString())
            ->get(['employee_id', 'work_date'])->map(fn ($r) => $r->employee_id.'|'.substr((string) $r->work_date, 0, 10))->flip();
        $via = WebClock::enabled() ? 'at the kiosk or on My attendance in SIG Workforce' : 'at the kiosk';

        foreach ($latest as $employeeId => $in) {
            $employee = $employees->get($employeeId);
            if (! $employee || $employee->isHeld() || ! $employee->isActive()) {
                continue;
            }
            $counts['clocked_in']++;
            $date = $calendar->workDateOf($employee, $in->occurred_at->copy()->setTimezone($tz));
            $schedule = $calendar->scheduleFor($employee, $date);
            if (! $schedule || ! $calendar->isWorkDay($employee, $date)) {
                continue;
            }
            $end = $schedule->officialEnd($date, $tz);
            // Clocked in after the end (overtime), not yet time, or too late to be useful.
            if ($in->occurred_at->greaterThanOrEqualTo($end) || $now->lessThan($end->copy()->subMinutes($minutes))
                || $now->greaterThan($end->copy()->addHours(self::LATE_HOURS))) {
                $counts['not_yet']++;

                continue;
            }
            if (isset($done[$employeeId.'|'.$date])) {
                $counts['reminded_before']++;

                continue;
            }
            try {
                DB::table('clock_out_reminders')->insert(['employee_id' => $employeeId, 'work_date' => $date,
                    'sent_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.v')]);
            } catch (UniqueConstraintViolationException) {
                $counts['reminded_before']++; // another run got there first

                continue;
            }
            $accounts = $notifier->accountsOf($employeeId);
            if ($accounts->isEmpty()) {
                $counts['no_account']++;

                continue;
            }
            $notifier->send($accounts, 'clock_out_reminder', 'Remember to clock out',
                'Your work day ends at '.$end->format('H:i').'. Clock out '.$via.' before you leave.', '/me', 'clock-out:'.$date);
            $counts['reminded']++;
        }
        $this->info(sprintf('Clock-out reminders: %d clocked in, %d reminded, %d not yet due, %d reminded before, %d without an account',
            $counts['clocked_in'], $counts['reminded'], $counts['not_yet'], $counts['reminded_before'], $counts['no_account']));

        return self::SUCCESS;
    }
}
