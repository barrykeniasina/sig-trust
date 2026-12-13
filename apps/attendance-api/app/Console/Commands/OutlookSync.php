<?php

namespace App\Console\Commands;

use App\Models\LeaveRecord;
use App\Services\Microsoft\OutlookCalendar;
use Illuminate\Console\Command;

/**
 * Puts approved leave into Outlook calendars, and takes cancelled leave out: everything not
 * done yet or failed (for example while Microsoft 365 was unreachable), and leave approved
 * before the calendar was switched on. Leave that ended more than 30 days ago is left alone.
 */
class OutlookSync extends Command
{
    protected $signature = 'attendance:outlook-sync {--employee= : Only this employee number} {--dry-run : List, change nothing}';

    protected $description = 'Add approved leave to Outlook calendars and remove cancelled leave';

    public function handle(): int
    {
        if (! OutlookCalendar::enabled()) {
            $this->error('Outlook calendar is off: set ATTENDANCE_CALENDAR_DRIVER=graph and the Microsoft app settings.');

            return self::FAILURE;
        }
        $since = now(config('attendance.timezone'))->subDays(30)->toDateString();
        $records = LeaveRecord::where('end_date', '>=', $since)
            ->when($this->option('employee'), fn ($q, $id) => $q->where('employee_id', $id))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('cancelled_at')->where(fn ($q) => $q->whereNull('outlook_status')->orWhereIn('outlook_status', ['failed', 'skipped'])))
                ->orWhere(fn ($q) => $q->whereNotNull('cancelled_at')->whereNotNull('outlook_event_id')->where('outlook_status', '!=', 'removed')))
            ->orderBy('id')->pluck('id');
        $counts = [];
        foreach ($records as $id) {
            $status = $this->option('dry-run') ? 'would sync' : app(OutlookCalendar::class)->sync((int) $id);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        $this->info($records->count().' leave records: '.json_encode($counts ?: (object) []));

        return self::SUCCESS;
    }
}
