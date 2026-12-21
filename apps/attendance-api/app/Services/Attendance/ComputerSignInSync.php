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

    /** More people than this linked since the last read: read everyone's look-back period once. */
    public const READ_BACK_ONE_BY_ONE = 20;

    /**
     * Reads from $since, or from the last stored sign-in (less the overlap). People linked to
     * Entra ID since their sign-ins were last read have the whole look-back period read for them.
     *
     * @return array<string, int> read, stored, known (already stored), outside_network, not_employee, read_back (people)
     */
    public function run(string $actor, ?Carbon $since = null): array
    {
        $counts = ['read' => 0, 'stored' => 0, 'known' => 0, 'outside_network' => 0, 'not_employee' => 0, 'read_back' => 0];
        $linked = Employee::whereNotNull('entra_object_id')->get(['employee_id', 'entra_object_id', 'signins_read_for']);
        $employees = $linked->mapWithKeys(fn ($e) => [strtolower($e->entra_object_id) => (string) $e->employee_id])->all();
        $new = $linked->filter(fn ($e) => strtolower((string) $e->signins_read_for) !== strtolower($e->entra_object_id))
            ->map(fn ($e) => strtolower($e->entra_object_id))->values()->all();
        $limit = $this->limit();
        $since ??= $this->since();
        if (count($new) > self::READ_BACK_ONE_BY_ONE && $since->greaterThan($limit)) {
            $since = $limit->copy(); // one read of the whole period instead of one per person
        }
        $appIds = config('attendance.entra.signin_app_ids');

        $keep = [];
        $this->collect($this->entra->signIns($since, $appIds), $employees, $counts, $keep);
        if ($since->greaterThan($limit)) {
            foreach ($new as $oid) {
                $this->collect($this->entra->signIns($limit, $appIds, $oid), $employees, $counts, $keep);
            }
        }
        $counts['read_back'] = count($new);

        DB::transaction(function () use ($keep, $linked, &$counts) {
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
            // Read for these accounts now: from here on, the usual read from the last sign-in.
            $read = $linked->filter(fn ($e) => strtolower((string) $e->signins_read_for) !== strtolower($e->entra_object_id));
            foreach ($read->pluck('employee_id')->chunk(1000) as $ids) {
                DB::table('employees')->whereIn('employee_id', $ids->all())->whereNotNull('entra_object_id')
                    ->update(['signins_read_for' => DB::raw('entra_object_id')]);
            }
        });
        Audit::record($actor, 'computer_signins.synced', null, $counts + ['since' => $since->utc()->toIso8601String()]);

        return $counts;
    }

    /** Keeps sign-ins from the office networks by people linked to an employee, by Graph id. */
    private function collect(iterable $signIns, array $employees, array &$counts, array &$keep): void
    {
        $networks = config('attendance.entra.signin_networks');
        foreach ($signIns as $signIn) {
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
    }

    /** The start of the look-back period (ENTRA_SIGNIN_LOOKBACK_DAYS). */
    public function limit(): Carbon
    {
        return now()->utc()->subDays(max(1, (int) config('attendance.entra.signin_lookback_days')));
    }

    /** From the last stored sign-in (less the overlap), at most the look-back period. */
    private function since(): Carbon
    {
        $limit = $this->limit();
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
