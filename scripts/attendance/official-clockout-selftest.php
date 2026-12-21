<?php
// Official clock-out (a work schedule setting): self-test, run inside the attendance-api container
// (docker exec -i <api> php < scripts/attendance/official-clockout-selftest.php). Changes are rolled back.

use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Services\Attendance\DailySummaryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

DB::beginTransaction();
try {
    $tz = config('attendance.timezone');
    $shift = Shift::create(['name' => 'Official clock-out test', 'start_local' => '08:00:00', 'end_local' => '16:30:00', 'grace_minutes' => 10,
        'break_minutes' => 0, 'work_days' => '1,2,3,4,5', 'is_default' => false, 'active' => true, 'auto_clock_out' => true]);
    $unit = Department::create(['name' => 'Official clock-out unit', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    Employee::create(['employee_id' => 'SIG-OCO-01', 'hr_reference' => 'SIG-OCO-01', 'display_name' => 'Olive Clockout', 'source' => 'manual',
        'employment_status' => 'active', 'department_id' => $unit->id]);
    check('schedule shows the setting', $shift->fresh()->toPublic()['auto_clock_out'] === true);

    // A recent weekday (Tuesday to Thursday, to stay clear of public holidays on Mondays and Fridays).
    $day = Carbon::now($tz)->startOfDay()->subDays(7);
    while (! in_array($day->dayOfWeekIso, [2, 3, 4], true)) {
        $day->subDay();
    }
    $date = $day->toDateString();
    $site = DB::table('sites')->value('id');
    $by = DB::table('users')->value('id');
    $events = [];
    $clock = function (string $type, string $time) use ($date, $tz, $site, $by, &$events) {
        $events[] = AttendanceEvent::create(['employee_id' => 'SIG-OCO-01', 'site_id' => $site, 'event_type' => $type,
            'occurred_at' => Carbon::parse("$date $time", $tz)->utc(), 'source' => 'manual', 'created_by' => $by, 'note' => 'self-test', 'recorded_at' => now()]);
    };
    $reset = function () use (&$events) {
        foreach ($events as $e) {
            DB::table('attendance_events')->where('id', $e->id)->delete();
        }
        $events = [];
        DB::table('computer_sign_ins')->where('employee_id', 'SIG-OCO-01')->delete();
    };
    $row = fn () => collect(app(DailySummaryService::class)->summarise(['SIG-OCO-01'], Carbon::parse($date, $tz), Carbon::parse($date, $tz)))->first();
    $flags = fn ($r) => implode(',', $r['flags']);

    // 1. Clocked in, never clocked out
    $clock('IN', '07:55');
    $r = $row();
    check('no clock-out: official end recorded as OUT', $r['last_out'] === '16:30' && $r['official_clock_out'] === '16:30', $r['last_out'].' / '.$r['official_clock_out']);
    check('flagged "official clock-out", not "missing OUT"', in_array('official_clock_out', $r['flags'], true) && ! in_array('missing_out', $r['flags'], true), $flags($r));
    check('worked time up to the official end', (int) $r['worked_minutes'] === 515, (string) $r['worked_minutes']);
    check('counts as recorded (no exception from it)', $r['status'] === 'recorded', $r['status'].' '.$flags($r));

    // 2. Setting off: as before
    $shift->forceFill(['auto_clock_out' => false])->save();
    $r = $row();
    check('setting off: "missing OUT" as before', in_array('missing_out', $r['flags'], true) && $r['last_out'] === null && $r['status'] === 'exception', $flags($r));
    $shift->forceFill(['auto_clock_out' => true])->save();

    // 3. Their own clock-out wins
    $clock('OUT', '17:05');
    $r = $row();
    check('own clock-out used', $r['last_out'] === '17:05' && $r['official_clock_out'] === null && ! in_array('official_clock_out', $r['flags'], true), $r['last_out'].' '.$flags($r));
    $reset();

    // 4. Back after the official hours: clocks in again and out
    $clock('IN', '07:55');
    $clock('IN', '17:10');
    $clock('OUT', '17:40');
    $r = $row();
    check('back after hours: their later clock-out ends the day', $r['last_out'] === '17:40', (string) $r['last_out']);
    check('first session closed at the official end, no "repeated IN"', ! in_array('repeated_in', $r['flags'], true)
        && in_array('official_clock_out', $r['flags'], true) && $r['official_clock_out'] === '16:30', $flags($r));
    check('worked: 07:55-16:30 plus 17:10-17:40', (int) $r['worked_minutes'] === 515 + 30, (string) $r['worked_minutes']);
    $reset();

    // 5. A second clock-in during the hours is still "repeated IN"
    $clock('IN', '07:55');
    $clock('IN', '09:00');
    $r = $row();
    check('second clock-in within the hours: repeated IN as before', in_array('repeated_in', $r['flags'], true) && $r['last_out'] === '16:30', $flags($r));
    $reset();

    // 6. Clocked in after the official end, no clock-out: nothing to close at the official end
    $clock('IN', '18:00');
    $r = $row();
    check('clock-in after the official end: missing OUT', in_array('missing_out', $r['flags'], true) && $r['official_clock_out'] === null, $flags($r));
    $reset();

    // 7. Computer sign-ins (no kiosk record)
    $signIn = fn (string $id, string $time) => DB::table('computer_sign_ins')->insert(['graph_id' => $id, 'employee_id' => 'SIG-OCO-01',
        'occurred_at' => Carbon::parse("$date $time", $tz)->utc()->format('Y-m-d H:i:s.v'), 'app' => 'Windows Sign In', 'device' => null,
        'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
    $signIn('oco-1', '07:50');
    $r = $row();
    check('one Windows sign-in: official end is the OUT', $r['first_in'] === '07:50' && $r['last_out'] === '16:30'
        && in_array('computer_sign_in', $r['flags'], true) && in_array('official_clock_out', $r['flags'], true), $r['first_in'].'-'.$r['last_out'].' '.$flags($r));
    $signIn('oco-2', '12:15');
    $r = $row();
    check('last sign-in before the end: official end is the OUT', $r['last_out'] === '16:30', (string) $r['last_out']);
    $signIn('oco-3', '18:05');
    $r = $row();
    check('signed in again after the end: that sign-in is the OUT', $r['last_out'] === '18:05' && ! in_array('official_clock_out', $r['flags'], true), $r['last_out'].' '.$flags($r));
    $reset();

    // 8. Today, before the official end: not applied yet
    $now = Carbon::now($tz);
    if ($now->format('H:i') < '22:00' && $now->format('H:i') > '00:30') {
        $endSoon = $now->copy()->addMinutes(90)->format('H:i');
        $shift->forceFill(['start_local' => '00:00:00', 'end_local' => $endSoon.':00', 'work_days' => '1,2,3,4,5,6,7'])->save();
        $today = $now->toDateString();
        $e = AttendanceEvent::create(['employee_id' => 'SIG-OCO-01', 'site_id' => $site, 'event_type' => 'IN', 'occurred_at' => $now->copy()->subMinutes(5)->utc(),
            'source' => 'manual', 'created_by' => $by, 'note' => 'self-test', 'recorded_at' => now()]);
        $r = collect(app(DailySummaryService::class)->summarise(['SIG-OCO-01'], Carbon::parse($today, $tz), Carbon::parse($today, $tz)))->first();
        check('today, hours not over: not clocked out yet', $r['official_clock_out'] === null && $r['last_out'] === null, json_encode([$r['last_out'], $r['flags']]));
    }
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All official clock-out checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
