<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Services\Identity\EntraClient;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Windows sign-ins from the Entra ID sign-in log: a secondary clock-in and clock-out on days
 * without a kiosk record (DailySummaryService). Kept: successful sign-ins to the configured
 * applications ("Windows Sign In"), from the office networks, by people linked to an employee.
 * Everything else is dropped before it is stored. The kiosk stays the primary record.
 */
class ComputerSignInSync
{
    /** Sign-ins appear in Entra ID late (minutes, sometimes more): read this far back again. */
    public const OVERLAP_HOURS = 3;

    public function __construct(private EntraClient $entra) {}

    public static function enabled(): bool
    {
        return EntraClient::enabled() && config('attendance.entra.signin_networks') !== []
            && config('attendance.entra.signin_app_ids') !== [];
    }

    /** @return array<string, int> read, stored, known (already stored), outside_network, not_employee */
    public function run(string $actor, ?Carbon $since = null): array
    {
        $counts = ['read' => 0, 'stored' => 0, 'known' => 0, 'outside_network' => 0, 'not_employee' => 0];
        $since ??= $this->since();
        $employees = Employee::whereNotNull('entra_object_id')->pluck('employee_id', 'entra_object_id')
            ->mapWithKeys(fn ($id, $oid) => [strtolower($oid) => (string) $id])->all();
        $networks = config('attendance.entra.signin_networks');

        $keep = [];
        foreach ($this->entra->signIns($since, config('attendance.entra.signin_app_ids')) as $signIn) {
            $counts['read']++;
            $employeeId = $employees[strtolower((string) ($signIn['userId'] ?? ''))] ?? null;
            if ($employeeId === null) {
                $counts['not_employee']++;

                continue;
            }
            if (! self::inNetworks((string) ($signIn['ipAddress'] ?? ''), $networks)) {
                $counts['outside_network']++;

                continue;
            }
            if (! is_string($signIn['id'] ?? null) || ! is_string($signIn['createdDateTime'] ?? null)) {
                continue;
            }
            $keep[$signIn['id']] = [
                'graph_id' => mb_substr($signIn['id'], 0, 64),
                'employee_id' => $employeeId,
                'occurred_at' => Carbon::parse($signIn['createdDateTime'])->utc()->format('Y-m-d H:i:s.v'),
                'app' => mb_substr((string) ($signIn['appDisplayName'] ?? 'Windows Sign In'), 0, 100),
                'device' => filled($signIn['deviceDetail']['displayName'] ?? null) ? mb_substr($signIn['deviceDetail']['displayName'], 0, 150) : null,
            ];
        }

        DB::transaction(function () use ($keep, &$counts) {
            $now = now()->utc()->format('Y-m-d H:i:s.v');
            // SQL Server allows at most 2100 parameters in one statement.
            foreach (array_chunk($keep, 500, true) as $chunk) {
                $known = DB::table('computer_sign_ins')->whereIn('graph_id', array_keys($chunk))->pluck('graph_id')->flip();
                $rows = [];
                foreach ($chunk as $id => $row) {
                    if (isset($known[$id])) {
                        $counts['known']++;
                    } else {
                        $rows[] = $row + ['recorded_at' => $now];
                    }
                }
                foreach (array_chunk($rows, 300) as $insert) { // 6 columns x 300 rows < 2100
                    DB::table('computer_sign_ins')->insert($insert);
                }
                $counts['stored'] += count($rows);
            }
        });
        Audit::record($actor, 'computer_signins.synced', null, $counts + ['since' => $since->utc()->toIso8601String()]);

        return $counts;
    }

    /** From the last stored sign-in (less the overlap), at most the look-back period. */
    private function since(): Carbon
    {
        $limit = now()->utc()->subDays(max(1, (int) config('attendance.entra.signin_lookback_days')));
        $last = DB::table('computer_sign_ins')->max('occurred_at');
        $from = $last ? Carbon::parse($last, 'UTC')->subHours(self::OVERLAP_HOURS) : $limit;

        return $from->lessThan($limit) ? $limit : $from;
    }

    /** True if the address is in one of the networks (IPv4 or IPv6 CIDR, or one address). */
    public static function inNetworks(string $ip, array $networks): bool
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        foreach ($networks as $network) {
            [$base, $bits] = array_pad(explode('/', $network, 2), 2, null);
            $base = @inet_pton(trim($base));
            if ($base === false || strlen($base) !== strlen($address)) {
                continue;
            }
            $bits = $bits === null ? strlen($base) * 8 : max(0, min(strlen($base) * 8, (int) $bits));
            $bytes = intdiv($bits, 8);
            if (substr($address, 0, $bytes) !== substr($base, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($address[$bytes]) ^ ord($base[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }
}
