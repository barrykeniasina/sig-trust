<?php

namespace App\Console\Commands;

use App\Services\Attendance\WebClock;
use Illuminate\Console\Command;

/**
 * Clears web clock-in photos after ATTENDANCE_WEB_CLOCK_PHOTO_DAYS (decided: 90), unless the
 * clock-in still waits in Card reviews. The face result and the review decision stay.
 * Run with the reminders (./uat.sh reminders).
 */
class WebClockPhotos extends Command
{
    protected $signature = 'attendance:web-clock-photos';

    protected $description = 'Clear web clock-in photos older than the keeping period';

    public function handle(): int
    {
        $cleared = WebClock::clearOldPhotos();
        if ($cleared > 0) {
            $this->info("Web clock-in photos: $cleared cleared (older than ".config('attendance.web_clock.photo_days').' days)');
        }

        return self::SUCCESS;
    }
}
