<?php

namespace App\Console\Commands;

use App\Services\Attendance\ComputerSignInSync;
use App\Services\Identity\EntraException;
use Illuminate\Console\Command;

class ComputerSignInSyncCommand extends Command
{
    protected $signature = 'attendance:signin-sync {--days= : Read everyone\'s sign-ins of the last N days again (1-30; Entra ID keeps 30)}';

    protected $description = 'Read Windows sign-ins on the office network from the Entra ID sign-in log (secondary clock-in and clock-out)';

    public function handle(ComputerSignInSync $sync): int
    {
        if (! ComputerSignInSync::enabled()) {
            $this->warn('Computer sign-ins are off (set ENTRA_TENANT_ID, ENTRA_CLIENT_ID, ENTRA_CLIENT_SECRET and ENTRA_SIGNIN_NETWORKS); skipped');

            return self::SUCCESS;
        }
        $since = null;
        if ($this->option('days') !== null) {
            $days = $this->option('days');
            if (! ctype_digit((string) $days) || (int) $days < 1 || (int) $days > 30) {
                $this->error('--days must be a whole number from 1 to 30 (Entra ID keeps sign-ins for 30 days)');

                return self::INVALID;
            }
            $since = now()->utc()->subDays((int) $days);
        }
        try {
            $c = $sync->run('system:signin-sync', $since);
        } catch (EntraException $e) {
            $this->error("Computer sign-ins: $e->reason ({$e->getMessage()}). The app needs the AuditLog.Read.All application permission and Entra ID P1.");

            return self::FAILURE;
        }
        $this->info(sprintf('Computer sign-ins%s: %d read, %d stored, %d stored before, %d outside the office networks, %d not linked to an employee',
            $since ? ' of the last '.$this->option('days').' day(s)' : '',
            $c['read'], $c['stored'], $c['known'], $c['outside_network'], $c['not_employee']));
        if ($c['read_back'] > 0) {
            $this->info(sprintf('%d newly linked person(s): sign-ins of the last %d days read for them', $c['read_back'],
                max((int) config('attendance.entra.signin_lookback_days'), (int) ($this->option('days') ?? 0))));
        }

        return self::SUCCESS;
    }
}
