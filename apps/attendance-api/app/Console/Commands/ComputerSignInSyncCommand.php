<?php

namespace App\Console\Commands;

use App\Services\Attendance\ComputerSignInSync;
use App\Services\Identity\EntraException;
use Illuminate\Console\Command;

class ComputerSignInSyncCommand extends Command
{
    protected $signature = 'attendance:signin-sync';

    protected $description = 'Read Windows sign-ins on the office network from the Entra ID sign-in log (secondary clock-in and clock-out)';

    public function handle(ComputerSignInSync $sync): int
    {
        if (! ComputerSignInSync::enabled()) {
            $this->warn('Computer sign-ins are off (set ENTRA_TENANT_ID, ENTRA_CLIENT_ID, ENTRA_CLIENT_SECRET and ENTRA_SIGNIN_NETWORKS); skipped');

            return self::SUCCESS;
        }
        try {
            $c = $sync->run('system:signin-sync');
        } catch (EntraException $e) {
            $this->error("Computer sign-ins: $e->reason ({$e->getMessage()}). The app needs the AuditLog.Read.All application permission and Entra ID P1.");

            return self::FAILURE;
        }
        $this->info(sprintf('Computer sign-ins: %d read, %d stored, %d stored before, %d outside the office networks, %d not linked to an employee',
            $c['read'], $c['stored'], $c['known'], $c['outside_network'], $c['not_employee']));

        return self::SUCCESS;
    }
}
