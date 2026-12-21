<?php

namespace App\Console\Commands;

use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraDirectorySync;
use Illuminate\Console\Command;

/** Synchronise employees from Microsoft Entra ID (schedule it, e.g. hourly via cron). */
class EntraSync extends Command
{
    protected $signature = 'sig:entra-sync';

    protected $description = 'Synchronise employees from Microsoft Entra ID (Microsoft Graph)';

    public function handle(EntraDirectorySync $sync): int
    {
        if (! EntraClient::enabled()) {
            $this->warn('Entra ID is not configured (ENTRA_TENANT_ID, ENTRA_CLIENT_ID, ENTRA_CLIENT_SECRET); skipped');

            return self::SUCCESS;
        }
        if (EntraDirectorySync::groupMode()) {
            // Groups attached to units on the Organisation page: only those are read.
            $result = $sync->syncGroups('system:entra-sync');
            foreach ($result['groups'] as $g) {
                $this->info("Entra ID group {$g['group']}: ".collect($g['counts'])->map(fn ($n, $k) => "$n $k")->implode(', '));
            }
            $counts = $result['totals'];
        } else {
            $counts = $sync->syncAll('system:entra-sync');
        }
        $this->info('Entra ID: '.collect($counts)->map(fn ($n, $k) => "$n $k")->implode(', '));

        return self::SUCCESS;
    }
}
