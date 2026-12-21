<?php
// Summary report (PeriodSummaryService, bands, PDF, permission): self-test, run inside the
// attendance-api container (docker exec -i <api> php < scripts/attendance/period-summary-selftest.php).
// Changes are rolled back.

use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Services\Attendance\PeriodSummaryService;
use App\Services\Attendance\SummaryPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

// Periods and the period before.
$c = fn ($d) => Carbon::parse($d, 'Pacific/Guadalcanal');
[$k, $l] = PeriodSummaryService::describe($c('2026-03-01'), $c('2026-03-31'));
check('a whole month is a month', $k === 'month' && $l === 'March 2026', "$k $l");
[$k, $l] = PeriodSummaryService::describe($c('2026-04-01'), $c('2026-06-30'));
check('April to June is Q2', $k === 'quarter' && $l === 'Q2 2026', "$k $l");
[$k, $l] = PeriodSummaryService::describe($c('2026-01-01'), $c('2026-12-31'));
check('January to December is the year', $k === 'year' && $l === '2026', "$k $l");
[$k] = PeriodSummaryService::describe($c('2026-02-01'), $c('2026-04-30'));
check('February to April is a custom range', $k === 'custom', $k);
[$a, $b] = PeriodSummaryService::previous('month', $c('2026-03-01'), $c('2026-03-31'));
check('month before March is February', $a->toDateString() === '2026-02-01' && $b->toDateString() === '2026-02-28', $a->toDateString().' '.$b->toDateString());
[$a, $b] = PeriodSummaryService::previous('quarter', $c('2026-01-01'), $c('2026-03-31'));
check('quarter before Q1 is Q4 of the year before', $a->toDateString() === '2025-10-01' && $b->toDateString() === '2025-12-31', $a->toDateString().' '.$b->toDateString());
[$a, $b] = PeriodSummaryService::previous('custom', $c('2026-03-11'), $c('2026-03-20'));
check('recorded by: wallet, computer sign-in, correction', PeriodSummaryService::method(['events' => [['type' => 'IN', 'source' => 'credential']]]) === 'wallet'
    && PeriodSummaryService::method(['computer' => ['used' => true], 'events' => []]) === 'computer'
    && PeriodSummaryService::method(['events' => [['type' => 'OUT', 'source' => 'card'], ['type' => 'IN', 'source' => 'correction']]]) === 'manual');
check('custom range: as many days just before', $a->toDateString() === '2026-03-01' && $b->toDateString() === '2026-03-10', $a->toDateString().' '.$b->toDateString());

check('Administrator, HR, ministry administrator and supervisor have "Attendance performance"',
    DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->where('module', 'performance')->where('can_read', true)
        ->whereIn('roles.code', ['super_admin', 'admin', 'hr', 'supervisor'])->count() === 4);
check('an officer does not', ! DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->where('module', 'performance')
    ->where('roles.code', 'officer')->where('can_read', true)->exists());

DB::beginTransaction();
try {
    $tz = config('attendance.timezone');
    $admin = User::all()->first(fn ($u) => $u->scope() === 'all' && $u->may('performance', 'read'));
    check('an Administrator account to run the report as', $admin !== null);
    $shift = Shift::create(['name' => 'Summary test schedule', 'start_local' => '08:00:00', 'end_local' => '16:00:00', 'grace_minutes' => 10,
        'break_minutes' => 0, 'work_days' => '1,2,3,4,5', 'is_default' => false, 'active' => true, 'auto_clock_out' => false]);
    $unit = Department::create(['name' => 'Summary test unit', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(App\Services\Organisation\OrgStructure::class)->forget();

    // Ten weekdays ending at least a week ago, with no public holidays (removed here, rolled back).
    $end = Carbon::now($tz)->startOfDay()->subDays(7);
    while ($end->isWeekend()) {
        $end->subDay();
    }
    $days = [];
    for ($d = $end->copy(); count($days) < 10; $d->subDay()) {
        if (! $d->isWeekend()) {
            array_unshift($days, $d->toDateString());
        }
    }
    $from = $days[0];
    $to = $end->toDateString();
    DB::table('public_holidays')->whereBetween('holiday_date', [$from, $to])->delete();
    $long = Carbon::parse($from, $tz)->subDays(60);
    foreach (['SIG-PSR-A' => 'Alice Steady', 'SIG-PSR-B' => 'Ben Absent', 'SIG-PSR-C' => 'Cara New'] as $id => $name) {
        Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => $name, 'source' => 'manual',
            'employment_status' => 'active', 'department_id' => $unit->id]);
    }
    DB::table('employees')->whereIn('employee_id', ['SIG-PSR-A', 'SIG-PSR-B'])->update(['created_at' => $long->copy()->utc()]);
    DB::table('employees')->where('employee_id', 'SIG-PSR-C')->update(['created_at' => Carbon::parse($days[7], $tz)->utc()]);
    $site = DB::table('sites')->value('id');
    $by = DB::table('users')->value('id');
    $clock = fn (string $who, string $date, string $type, string $time, string $source) => AttendanceEvent::create(['employee_id' => $who, 'site_id' => $site,
        'event_type' => $type, 'occurred_at' => Carbon::parse("$date $time", $tz)->utc(), 'source' => $source, 'created_by' => $by, 'note' => 'self-test', 'recorded_at' => now()]);
    foreach ($days as $i => $date) {
        // Alice: every day, on time, by kiosk card.
        $clock('SIG-PSR-A', $date, 'IN', '07:55', 'card');
        $clock('SIG-PSR-A', $date, 'OUT', '16:05', 'card');
        // Ben: the first five days, 30 minutes late, by kiosk card, no clock-out; then nothing.
        if ($i < 5) {
            $clock('SIG-PSR-B', $date, 'IN', '08:30', 'card');
        }
        // Cara: added on day 8, there every day since.
        if ($i >= 7) {
            $clock('SIG-PSR-C', $date, 'IN', '08:00', 'manual');
            $clock('SIG-PSR-C', $date, 'OUT', '16:00', 'manual');
        }
    }

    $service = app(PeriodSummaryService::class);
    $s = $service->build($admin, $from, $to, null, $unit->id, true);
    $people = collect($s['people'])->keyBy('employee_id');
    $A = $people['SIG-PSR-A'] ?? null;
    $B = $people['SIG-PSR-B'] ?? null;
    $C = $people['SIG-PSR-C'] ?? null;
    check('three staff in the unit', $s['staff'] === 3 && $A && $B && $C, (string) $s['staff']);
    check('custom period, compared with the ten days before', $s['kind'] === 'custom' && $s['previous']['from'] < $from, $s['kind'].' '.$s['previous']['from']);
    check('Alice: 10 days due, all attended, 100%', $A['due'] === 10 && $A['attended'] === 10 && (float) $A['attendance_rate'] === 100.0, json_encode([$A['due'], $A['attended'], $A['attendance_rate']]));
    check('Alice: usual 07:55 to 16:05', $A['usual_in'] === '07:55' && $A['usual_out'] === '16:05', $A['usual_in'].' '.$A['usual_out']);
    check('Alice: recorded by kiosk card', $A['methods']['card'] === 10 && array_sum($A['methods']) === 10, json_encode($A['methods']));
    check('Alice: Good on every measure', $A['band'] === 'good' && count(array_filter($A['bands'], fn ($b) => $b !== 'good')) === 0, json_encode($A['bands']));
    check('Ben: 5 attended, 5 unexplained, 50%', $B['attended'] === 5 && $B['unexplained'] === 5 && (float) $B['attendance_rate'] === 50.0, json_encode([$B['attended'], $B['unexplained'], $B['attendance_rate']]));
    check('Ben: late every day he came, 30 minutes on average', $B['late_unexplained'] === 5 && $B['average_late_minutes'] === 30, $B['late_unexplained'].' '.$B['average_late_minutes']);
    check('Ben: no clock-out on all 5 days', $B['no_clock_out'] === 5 && (float) $B['no_clock_out_rate'] === 100.0, (string) $B['no_clock_out']);
    check('Ben: recorded by kiosk card', $B['methods']['card'] === 5, json_encode($B['methods']));
    check('Ben: Concern, with plain reasons', $B['band'] === 'concern' && $B['bands']['attendance_rate'] === 'concern' && $B['bands']['unexplained'] === 'concern'
        && in_array('5 unexplained absent days', $B['concerns'], true), json_encode([$B['bands'], $B['concerns']]));
    check('Cara: only the 3 days since she was added count', $C['due'] === 3 && $C['unexplained'] === 0, $C['due'].' '.$C['unexplained']);
    check('Cara: not enough days for a band', $C['band'] === null, (string) $C['band']);
    check('Cara: recorded by manual entry', $C['methods']['manual'] === 3, json_encode($C['methods']));
    check('band counts: 1 good, 1 concern, 1 not enough', $s['band_counts'] === ['good' => 1, 'watch' => 0, 'concern' => 1, 'not_enough' => 1], json_encode($s['band_counts']));
    check('watch list: Ben only', collect($s['watch'])->pluck('employee_id')->all() === ['SIG-PSR-B'], json_encode(collect($s['watch'])->pluck('employee_id')));
    check('Concern first in the people list', $s['people'][0]['employee_id'] === 'SIG-PSR-B', $s['people'][0]['employee_id']);
    check('unaccounted: Ben 40 h (5 days); Alice and Cara none', (float) $B['unaccounted_hours'] === 40.0 && (float) $B['unaccounted_days'] === 5.0
        && (float) $A['unaccounted_hours'] === 0.0 && (float) $C['unaccounted_hours'] === 0.0, json_encode([$A['unaccounted_hours'], $B['unaccounted_hours'], $B['unaccounted_days'], $C['unaccounted_hours']]));
    check('unaccounted totals: 40 h, 5 days of 8 hours', (float) $s['totals']['unaccounted_hours'] === 40.0 && (float) $s['totals']['unaccounted_days'] === 5.0,
        json_encode([$s['totals']['unaccounted_hours'], $s['totals']['unaccounted_days']]));
    check('totals: 23 due, 18 attended, 5 unexplained', $s['totals']['due'] === 23 && $s['totals']['attended'] === 18 && $s['totals']['unexplained'] === 5, json_encode([$s['totals']['due'], $s['totals']['attended'], $s['totals']['unexplained']]));
    $methods = collect($s['methods'])->keyBy('method');
    check('method mix: 15 card, 3 manual', $methods['card']['days'] === 15 && $methods['wallet']['days'] === 0 && $methods['manual']['days'] === 3, json_encode($methods->pluck('days', 'method')));
    check('one unit row with 3 staff', count($s['units']) === 1 && $s['units'][0]['staff'] === 3, json_encode(collect($s['units'])->pluck('staff', 'unit')));
    check('previous period: nothing recorded, so 0% and unexplained days', $s['previous']['totals']['attendance_rate'] === 0.0 && $s['previous']['totals']['unexplained'] >= 2, json_encode($s['previous']['totals']));

    check('Ben: 5 attended days are too few to judge lateness, hours or clock-outs', $B['bands']['late'] === null && $B['bands']['hours'] === null
        && $B['bands']['no_clock_out'] === null && $B['hours_left_out'] === 5, json_encode([$B['bands'], $B['hours_left_out']]));

    // Eve comes every day on time and never clocks out: judged after 10 days, not after 9.
    $eves = Department::create(['name' => 'Summary test no clock-out', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    Employee::create(['employee_id' => 'SIG-PSR-E', 'hr_reference' => 'SIG-PSR-E', 'display_name' => 'Eve Open', 'source' => 'manual',
        'employment_status' => 'active', 'department_id' => $eves->id]);
    DB::table('employees')->where('employee_id', 'SIG-PSR-E')->update(['created_at' => $long->copy()->utc()]);
    foreach ($days as $date) {
        $clock('SIG-PSR-E', $date, 'IN', '07:55', 'card');
    }
    $eve = fn (string $start) => collect(app(PeriodSummaryService::class)->build($admin, $start, $to, null, $eves->id, true)['people'])->firstWhere('employee_id', 'SIG-PSR-E');
    $E = $eve($from);
    check('Eve, 10 days: missing clock-outs are Watch at most, never Concern', $E['bands']['no_clock_out'] === 'watch' && $E['band'] === 'watch' && $E['bands']['hours'] === null
        && $E['bands']['attendance_rate'] === 'good', json_encode($E['bands']));
    $E = $eve($days[1]);
    check('Eve, 9 days: no bands yet', $E['due'] === 9 && $E['band'] === null, json_encode([$E['due'], $E['bands']]));

    // Dan only signs in to a computer, once a day, on time: that must not count against him.
    $pc = Department::create(['name' => 'Summary test computers', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    Employee::create(['employee_id' => 'SIG-PSR-D', 'hr_reference' => 'SIG-PSR-D', 'display_name' => 'Dan Desktop', 'source' => 'manual',
        'employment_status' => 'active', 'department_id' => $pc->id]);
    DB::table('employees')->where('employee_id', 'SIG-PSR-D')->update(['created_at' => $long->copy()->utc()]);
    foreach ($days as $date) {
        DB::table('computer_sign_ins')->insert(['graph_id' => "psr-$date", 'employee_id' => 'SIG-PSR-D', 'app' => 'Windows Sign In', 'device' => null,
            'occurred_at' => Carbon::parse("$date 07:50", $tz)->utc()->format('Y-m-d H:i:s.v'), 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
    }
    $dan = fn () => collect(app(PeriodSummaryService::class)->build($admin, $from, $to, null, $pc->id, true)['people'])->firstWhere('employee_id', 'SIG-PSR-D');
    $D = $dan();
    check('Dan: computer sign-ins only: Good, hours and clock-out not judged', $D['band'] === 'good' && $D['methods']['computer'] === 10
        && $D['bands']['hours'] === null && $D['bands']['no_clock_out'] === null && $D['hours_left_out'] === 10, json_encode([$D['band'], $D['bands'], $D['hours_left_out']]));
    $shift->forceFill(['auto_clock_out' => true])->save();
    $D = $dan();
    check('Dan with an official clock-out: hours Good, still no clock-out measure', $D['band'] === 'good' && $D['bands']['hours'] === 'good'
        && $D['bands']['no_clock_out'] === null && $D['hours_left_out'] === 0, json_encode([$D['band'], $D['bands'], $D['hours_rate']]));
    $shift->forceFill(['auto_clock_out' => false])->save();

    // The CSV as downloaded: per person with the permission, per unit without it.
    $csv = function (User $as) use ($from, $to, $unit) {
        $request = Illuminate\Http\Request::create('/reports/summary.csv', 'GET', ['from' => $from, 'to' => $to, 'department_id' => $unit->id]);
        app()->instance('request', $request); // this resets the request's user
        $request->setUserResolver(fn () => $as);
        $response = app(App\Http\Controllers\Api\AttendanceController::class)->summaryCsv($request, app(PeriodSummaryService::class));
        ob_start();
        $response->sendContent();
        $text = ob_get_clean();
        $lines = array_map(fn ($l) => str_getcsv($l, escape: ''), explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $text))));

        return [$text, $lines, (string) $response->headers->get('Content-Disposition')];
    };
    DB::table('employees')->where('employee_id', 'SIG-PSR-A')->update(['display_name' => '=Alice, "A" Steady']);
    [$text, $lines, $name] = $csv($admin);
    $widths = array_unique(array_map('count', $lines));
    $rows = collect(array_slice($lines, 1))->map(fn ($l) => array_combine($lines[0], $l))->keyBy('Employee number');
    check('CSV: UTF-8 mark for Excel and a .csv file name', str_starts_with($text, "\xEF\xBB\xBF") && str_contains($name, '.csv'), $name);
    check('CSV: heading and 3 people, all rows the same width', count($lines) === 4 && count($widths) === 1, json_encode($widths));
    check('CSV: values under the right headings', $rows['SIG-PSR-A']['Attendance rate %'] === '100.00' && $rows['SIG-PSR-A']['Usual first IN'] === '07:55'
        && $rows['SIG-PSR-A']['Kiosk card days'] === '10' && $rows['SIG-PSR-B']['Overall band'] === 'Concern' && $rows['SIG-PSR-B']['Unexplained absence'] === '5'
        && $rows['SIG-PSR-B']['Days left out of hours (no leaving time)'] === '5' && str_contains($rows['SIG-PSR-B']['Concerns'], '5 unexplained absent days'), json_encode($rows));
    check('CSV: a name cannot run as an Excel formula', $rows['SIG-PSR-A']['Name'] === "'=Alice, \"A\" Steady", $rows['SIG-PSR-A']['Name']);
    DB::table('role_permissions')->where('module', 'performance')->delete();
    $noPermission = User::findOrFail($admin->id);
    [$text, $lines] = $csv($noPermission);
    check('CSV without the permission: units only, no names', ! $noPermission->may('performance', 'read') && $lines[0][0] === 'Unit' && count($lines) === 2
        && ! str_contains($text, 'Ben Absent') && ! str_contains($text, 'SIG-PSR'), $text);

    $plain = $service->build($admin, $from, $to, null, $unit->id, false);
    check('without the performance permission: no per-person figures', $plain['people'] === [] && ! isset($plain['watch']) && ! isset($plain['band_counts']) && count($plain['units']) === 1);

    $html = SummaryPdf::html($s);
    check('PDF says "Summary report", not Director / Permanent Secretary', str_contains($html, 'Summary report') && ! str_contains($html, 'Director') && ! str_contains($html, 'Permanent Secretary'));
    check('PDF lists the watch list', str_contains($html, 'Ben Absent') && str_contains($html, 'Watch list'));
    check('PDF without the permission has no names', ! str_contains(SummaryPdf::html($plain), 'Ben Absent'));
    $pdf = SummaryPdf::render($s);
    check('PDF renders', str_starts_with($pdf, '%PDF-'), substr($pdf, 0, 8));

    $year = (int) Carbon::now($tz)->year;
    $y = $service->build($admin, null, null, $year, $unit->id, true);
    check('year still works', $y['kind'] === 'year' && $y['year'] === $year && $y['from'] === "$year-01-01", $y['kind'].' '.$y['from']);
    $refused = function (callable $f) {
        try {
            $f();

            return false;
        } catch (ValidationException) {
            return true;
        }
    };
    check('refused: last day before the first', $refused(fn () => $service->build($admin, $to, $from, null, null, false)));
    check('refused: more than a year', $refused(fn () => $service->build($admin, '2024-01-01', '2025-06-30', null, null, false)));
    check('refused: before 2020', $refused(fn () => $service->build($admin, '2019-12-01', '2019-12-31', null, null, false)));
    check('refused: a year in the future', $refused(fn () => $service->build($admin, null, null, $year + 1, null, false)));
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All summary report checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
