<?php

// Commands live in app/Console/Commands (auto-discovered).

use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('workforce:refresh', function (ReportingSnapshot $snapshot) {
    $state = $snapshot->refresh('system:scheduler', true);
    $linked = null;
    if (! ReportingAccess::demo() && (config('reporting.tenant_id') || config('attendance.entra.tenant_id'))) {
        $links = app(\App\Services\Organisation\ReportingGroups::class)->enabled();
        if ($links) {
            $linked = $snapshot->linked($links)->refresh('system:scheduler', true);
        }
    }
    if (($state['failure'] ?? null) || ($linked['failure'] ?? null)) {
        $this->error($state['failure'] ?? $linked['failure']);

        return 1;
    }
})->purpose('Refresh the directory and linked reporting snapshots when due');

Artisan::command('attendance:approvals', function (\App\Services\Workflow\Approvals $approvals) {
    $this->line(json_encode($approvals->sweep()));
})->purpose('Remind people of late approval steps, and queue steps nobody can take');
Schedule::command('attendance:approvals')->hourly();

Artisan::command('access:sync', function (\App\Services\Identity\ApplicationAccess $access) {
    $failed = $access->syncDue();
    if ($failed) {
        $this->error(json_encode($failed));

        return 1;
    }
})->purpose('Read the application access groups that are due (monitor only: nobody is blocked)');
Schedule::command('access:sync')->everyMinute()->withoutOverlapping(10);

if (ReportingAccess::enabled()) {
    Schedule::command('workforce:refresh')->everyMinute();
}

Artisan::command('workforce:notice-mail', function (\App\Services\Notifications\NoticeMail $mail) {
    $mail->deliver();
})->purpose('Deliver due announcements and circulars');
Schedule::command('workforce:notice-mail')->everyMinute()->withoutOverlapping(15);

// UAT invokes the same command inside its existing signins job.
if (app()->environment('local')) {
    Schedule::command('attendance:calendar-read')->everyFifteenMinutes()->withoutOverlapping(60)->runInBackground();
}
