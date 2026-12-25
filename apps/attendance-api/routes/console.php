<?php

// Commands live in app/Console/Commands (auto-discovered).

use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('workforce:refresh', function (ReportingSnapshot $snapshot) {
    $state = $snapshot->refresh('system:scheduler', true);
    if ($state && $state['failure']) {
        $this->error($state['failure']);

        return 1;
    }
})->purpose('Refresh the ICTS reporting snapshot when due');

if (ReportingAccess::enabled()) {
    Schedule::command('workforce:refresh')->everyMinute();
}
