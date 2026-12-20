<?php
// Computer sign-in self-test (secondary clock-in from the Entra ID sign-in log), run inside the
// attendance-api container: docker exec -i <api> php < scripts/attendance/signin-selftest.php
// Microsoft Graph is faked; database changes are rolled back.

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Services\Attendance\ComputerSignInSync;
use App\Services\Attendance\DailySummaryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config([
    'cache.default' => 'array',
    'attendance.entra.tenant_id' => '11111111-2222-3333-4444-555555555555',
    'attendance.entra.client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
    'attendance.entra.client_secret' => 'test-secret',
    'attendance.entra.signin_networks' => ['203.0.113.0/28', '2001:db8:10::/48'],
    'attendance.entra.signin_app_ids' => ['38aa3b87-a06d-4817-b275-7a316988d93b'],
]);
app('cache')->setDefaultDriver('array');
app('cache')->put('entra:app-token', 'fake-token', 600);

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

// Network matching
$n = config('attendance.entra.signin_networks');
check('IPv4 inside the office network', ComputerSignInSync::inNetworks('203.0.113.14', $n));
check('IPv4 outside the office network', ! ComputerSignInSync::inNetworks('203.0.113.16', $n));
check('IPv6 inside', ComputerSignInSync::inNetworks('2001:db8:10:5::1', $n));
check('IPv6 outside', ! ComputerSignInSync::inNetworks('2001:db8:11::1', $n));
check('single address without /bits', ComputerSignInSync::inNetworks('198.51.100.7', ['198.51.100.7']));
check('not an address', ! ComputerSignInSync::inNetworks('', $n) && ! ComputerSignInSync::inNetworks('abc', $n));

DB::beginTransaction();
try {
    $tz = config('attendance.timezone');
    $oid = '00000000-0000-0000-0000-0000000051a1';
    $id = 'SIG-TEST-001';
    Employee::whereKey($id)->update(['entra_object_id' => $oid]);
    DB::table('computer_sign_ins')->delete();

    // A recent working day with nothing recorded for the test officer.
    $summaries = app(DailySummaryService::class);
    $today = Carbon::now($tz)->startOfDay();
    $day = collect($summaries->summarise([$id], $today->copy()->subDays(40), $today->copy()->subDay()))
        ->first(fn ($r) => $r['status'] === 'no_record' && $r['scheduled_minutes'] > 0);
    check('found a working day with no record', $day !== null);
    $date = $day['date'];
    $at = fn (string $time) => Carbon::parse("$date $time", $tz)->utc();

    $page2 = config('attendance.entra.graph_url').'/auditLogs/signIns?page=2';
    $requests = [];
    $deny = false;
    Http::fake(function ($request) use (&$requests, &$deny, $page2, $oid, $at) {
        if ($deny) {
            return Http::response(['error' => ['code' => 'Authorization_RequestDenied']], 403);
        }
        $requests[] = $request->url();
        $base = ['appId' => '38aa3b87-a06d-4817-b275-7a316988d93b', 'appDisplayName' => 'Windows Sign In'];
        if ($request->url() === $page2) {
            return Http::response(['value' => [
                $base + ['id' => 'si-3', 'createdDateTime' => $at('16:40')->toIso8601ZuluString(), 'userId' => $oid, 'ipAddress' => '2001:db8:10::9', 'deviceDetail' => ['displayName' => 'MOF-PC-12']],
                $base + ['id' => 'si-4', 'createdDateTime' => $at('12:00')->toIso8601ZuluString(), 'userId' => $oid, 'ipAddress' => '8.8.8.8'],
                $base + ['id' => 'si-5', 'createdDateTime' => $at('09:00')->toIso8601ZuluString(), 'userId' => '00000000-0000-0000-0000-00000000ffff', 'ipAddress' => '203.0.113.2'],
            ]]);
        }

        return Http::response(['value' => [
            $base + ['id' => 'si-1', 'createdDateTime' => $at('06:30')->toIso8601ZuluString(), 'userId' => strtoupper($oid), 'ipAddress' => '203.0.113.5', 'deviceDetail' => ['displayName' => 'MOF-PC-12']],
            $base + ['id' => 'si-2', 'createdDateTime' => $at('13:05')->toIso8601ZuluString(), 'userId' => $oid, 'ipAddress' => '203.0.113.5'],
        ], '@odata.nextLink' => $page2]);
    });

    $c = app(ComputerSignInSync::class)->run('system:selftest', Carbon::parse("$date 00:00", $tz));
    check('sync counts: 5 read, 3 stored, 1 outside, 1 not an employee',
        $c['read'] === 5 && $c['stored'] === 3 && $c['outside_network'] === 1 && $c['not_employee'] === 1, json_encode($c));
    check('Graph filter: successful Windows sign-ins since the date',
        str_contains(urldecode($requests[0]), 'status/errorCode eq 0') && str_contains(urldecode($requests[0]), "appId eq '38aa3b87"), urldecode($requests[0]));
    check('next page followed', count($requests) === 2);
    check('no IP address stored', ! in_array('ip_address', DB::getSchemaBuilder()->getColumnListing('computer_sign_ins'), true));
    $again = app(ComputerSignInSync::class)->run('system:selftest', Carbon::parse("$date 00:00", $tz));
    check('read twice, stored once', $again['stored'] === 0 && $again['known'] === 3 && DB::table('computer_sign_ins')->count() === 3, json_encode($again));
    check('audited', DB::table('audit_events')->where('action', 'computer_signins.synced')->exists());

    $row = fn () => collect($summaries->summarise([$id], Carbon::parse($date, $tz), Carbon::parse($date, $tz)))->first();
    $r = $row();
    check('no kiosk record: counts as present (recorded)', $r['status'] === 'recorded', $r['status'].' '.implode(',', $r['flags']));
    check('flagged as from computer sign-in', in_array('computer_sign_in', $r['flags'], true));
    check('first sign-in is IN, last is OUT', $r['first_in'] === '06:30' && $r['last_out'] === '16:40', $r['first_in'].'-'.$r['last_out']);
    check('worked time between them', (int) $r['worked_minutes'] === 610, (string) $r['worked_minutes']);
    check('no early-departure flag from sign-ins', ! in_array('early_departure', $r['flags'], true));
    check('evidence shown, used', $r['computer'] === ['first' => '06:30', 'last' => '16:40', 'count' => 3, 'used' => true], json_encode($r['computer']));

    // A late first sign-in is still late (an exception), as for the kiosk.
    DB::table('computer_sign_ins')->where('graph_id', 'si-1')->delete();
    $r = $row();
    check('late first sign-in flagged late', in_array('late', $r['flags'], true) && $r['status'] === 'exception', $r['status'].' '.implode(',', $r['flags']));

    // A kiosk record wins: the sign-ins are evidence only.
    $site = DB::table('sites')->value('id');
    AttendanceEvent::create(['employee_id' => $id, 'site_id' => $site, 'event_type' => 'IN', 'occurred_at' => $at('07:55'),
        'source' => 'manual', 'created_by' => DB::table('users')->value('id'), 'note' => 'self-test', 'recorded_at' => now()]);
    $r = $row();
    check('kiosk/manual record is primary', $r['first_in'] === '07:55' && ! in_array('computer_sign_in', $r['flags'], true), $r['first_in'].' '.implode(',', $r['flags']));
    check('sign-ins shown as evidence only', ($r['computer']['used'] ?? null) === false);

    $deny = true;
    try {
        app(ComputerSignInSync::class)->run('system:selftest', Carbon::parse("$date 00:00", $tz));
        check('Graph refusal stops the sync', false);
    } catch (App\Services\Identity\EntraException $e) {
        check('Graph refusal stops the sync', $e->reason === 'GRAPH_UNAVAILABLE');
    }
    config(['attendance.entra.signin_networks' => []]);
    check('off without office networks', ! ComputerSignInSync::enabled());
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All computer sign-in checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
