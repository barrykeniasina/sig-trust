<?php

namespace App\Console\Commands;

use App\Services\Microsoft\CalendarPilot;
use Illuminate\Console\Command;

final class CalendarRead extends Command
{
    protected $signature = 'attendance:calendar-read';
    protected $description = 'Refresh due Outlook calendars without writing to Microsoft 365';

    public function handle(CalendarPilot $pilot): int
    {
        if (! $pilot->enabled()) {
            $this->info('Calendar reads disabled or unconfigured.');

            return self::SUCCESS;
        }
        $start = microtime(true);
        $failed = 0;
        $ids = $pilot->ids();
        foreach ($ids as $id) {
            if (! $pilot->sync($id)) {
                $failed++;
            }
        }
        $this->info(sprintf('Checked %d eligible staff in %.1f seconds.', count($ids), microtime(true) - $start));
        $this->info("Calendar read complete. Failed or locked mailboxes: $failed");

        $warnings = count(array_filter($pilot->status()['staff'], fn ($row) => $row['reply_error'] !== null));
        $this->info("Automatic reply schedules unavailable: $warnings");

        return $failed || $warnings ? self::FAILURE : self::SUCCESS;
    }
}
