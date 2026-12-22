<?php
// One person's attendance snapshot (PeriodSummaryService::person, PersonPdf, access): self-test, run
// inside the attendance-api container (docker exec -i <api> php < scripts/attendance/person-snapshot-selftest.php).
// Changes are rolled back.

use App\Http\Controllers\Api\AttendanceController;
use App\Http\Middleware\EmployeeInScope;
use App\Models\AbsenceReason;
use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\Attendance\PeriodSummaryService;
use App\Services\Attendance\PersonPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

// Which days count as what, for a clock-in rejected at the photo check.
$rejected = ['status' => 'exception', 'events' => [], 'computer' => null, 'leave' => null, 'absence' => null];
check('rejected clock-in only: unexplained', PeriodSummaryService::dayKey($rejected) === 'unexplained');
check('rejected, with an accepted reason: explained', PeriodSummaryService::dayKey(['absence' => ['status' => 'accepted']] + $rejected) === 'explained');
check('rejected, with a reason still waiting: unexplained', PeriodSummaryService::dayKey(['absence' => ['status' => 'pending']] + $rejected) === 'unexplained');
check('rejected, on leave: leave', PeriodSummaryService::dayKey(['leave' => 'annual'] + $rejected) === 'leave');
check('rejected, with another good clock-in: attended', PeriodSummaryService::dayKey(['events' => [['type' => 'IN']]] + $rejected) === 'attended');
check('rejected, with a computer sign-in: attended', PeriodSummaryService::dayKey(['computer' => ['used' => true]] + $rejected) === 'attended');

DB::beginTransaction();
try {
    $tz = config('attendance.timezone');
    $admin = User::all()->first(fn ($u) => $u->scope() === 'all' && $u->may('performance', 'read'));
    $shift = Shift::create(['name' => 'Snapshot test schedule', 'start_local' => '08:00:00', 'end_local' => '16:00:00', 'grace_minutes' => 10,
        'break_minutes' => 0, 'work_days' => '1,2,3,4,5', 'is_default' => false, 'active' => true, 'auto_clock_out' => false]);
    $unit = Department::create(['name' => 'Snapshot test unit', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(App\Services\Organisation\OrgStructure::class)->forget();

    // Two whole weeks, Monday to Sunday, that are over.
    $from = Carbon::now($tz)->startOfDay()->startOfWeek()->subWeeks(3);
    $to = $from->copy()->addDays(13);
    $on = fn (int $i) => $from->copy()->addDays($i)->toDateString();
    DB::table('public_holidays')->whereBetween('holiday_date', [$on(-14), $on(13)])->delete();
    $by = DB::table('users')->value('id');
    DB::table('public_holidays')->insert(['holiday_date' => $on(11), 'name' => 'Snapshot test holiday', 'created_by' => $by, 'created_at' => now()->format('Y-m-d H:i:s.v')]);
    foreach (['SIG-SNP-1' => 'Sam Snapshot', 'SIG-SNP-2' => 'Other Person'] as $id => $name) {
        Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => $name, 'source' => 'manual', 'employment_status' => 'active', 'department_id' => $unit->id]);
    }
    DB::table('employees')->whereIn('employee_id', ['SIG-SNP-1', 'SIG-SNP-2'])->update(['created_at' => $from->copy()->subDays(40)->utc()]);
    $site = DB::table('sites')->value('id');
    $clock = fn (string $date, string $type, string $time, string $source = 'manual') => AttendanceEvent::create(['employee_id' => 'SIG-SNP-1', 'site_id' => $site,
        'event_type' => $type, 'occurred_at' => Carbon::parse("$date $time", $tz)->utc(), 'source' => $source, 'created_by' => $by, 'note' => 'self-test', 'recorded_at' => now()]);
    $full = function (int $i, string $in = '07:55') use ($clock, $on) {
        $clock($on($i), 'IN', $in, 'card');
        $clock($on($i), 'OUT', '16:05', 'card');
    };
    // Week 1: present, late, leave, explained, unexplained; works on Saturday.
    $full(0);
    $full(1, '08:40');
    LeaveRecord::withoutEvents(fn () => LeaveRecord::create(['employee_id' => 'SIG-SNP-1', 'start_date' => $on(2), 'end_date' => $on(2), 'category' => 'annual_leave',
        'approval_reference' => 'self-test', 'created_by' => $by, 'days' => 1]));
    AbsenceReason::create(['employee_id' => 'SIG-SNP-1', 'kind' => 'absence', 'start_date' => $on(3), 'end_date' => $on(3), 'reason' => 'medical_appointment',
        'note' => 'PRIVATE medical note', 'status' => 'accepted', 'submitted_by' => $by]);
    $full(5);
    // Week 2: three days present, one with no clock-out; Friday is a public holiday; Thursday waiting for a reason.
    $full(7);
    $full(8);
    $clock($on(9), 'IN', '07:50', 'card');
    AbsenceReason::create(['employee_id' => 'SIG-SNP-1', 'kind' => 'absence', 'start_date' => $on(10), 'end_date' => $on(10), 'reason' => 'family',
        'note' => null, 'status' => 'pending', 'submitted_by' => $by]);

    $service = app(PeriodSummaryService::class);
    $sam = Employee::with('department')->findOrFail('SIG-SNP-1');
    $s = $service->person($sam, 'Tester', $on(0), $on(13), null);
    $codes = implode('', array_map(fn ($d) => $d['code'] === '' ? '.' : $d['code'], $s['calendar']));
    check('calendar: every day has the right letter', $codes === 'PLVEAW.PPPAH..', $codes);
    check('holiday name in the calendar', $s['calendar'][11]['holiday'] === 'Snapshot test holiday');
    check('leave counted by type', collect($s['leave_by_type'])->sum('days') === 1, json_encode($s['leave_by_type']));
    check('explained absence by category', collect($s['explained_by_reason'])->pluck('days', 'reason')->all() === ['medical_appointment' => 1], json_encode($s['explained_by_reason']));
    check('one reason waiting', $s['waiting']['reasons'] === 1, json_encode($s['waiting']));
    check('usual clock-out from real clock-outs only', $s['totals']['usual_out'] === '16:05', (string) $s['totals']['usual_out']);
    check('last 12 months start when the person was added', count($s['months']) >= 1 && count($s['months']) <= 4 && $s['months']->last()['key'] === $to->format('Y-m'), json_encode($s['months']->pluck('key')));

    // The same figures as the person's row in the Summary report.
    $row = collect($service->build($admin, $on(0), $on(13), null, $unit->id, true)['people'])->firstWhere('employee_id', 'SIG-SNP-1');
    $differ = [];
    foreach (['due', 'attended', 'leave', 'explained', 'unexplained', 'late', 'late_unexplained', 'attendance_rate', 'hours_rate', 'no_clock_out', 'no_clock_out_rate', 'usual_in', 'usual_out', 'methods', 'bands', 'band', 'concerns'] as $key) {
        if ($row[$key] !== $s['totals'][$key]) {
            $differ[] = $key;
        }
    }
    check('same figures and bands as the Summary report', $differ === [], implode(', ', $differ));
    check('counts: 9 due, 5 attended, 1 leave, 1 explained, 2 unexplained', [$row['due'], $row['attended'], $row['leave'], $row['explained'], $row['unexplained']] === [9, 5, 1, 1, 2],
        json_encode([$row['due'], $row['attended'], $row['leave'], $row['explained'], $row['unexplained']]));

    $year = $service->person($sam, 'Tester', null, null, (int) $to->year);
    check('a whole year has every day', count($year['calendar']) === $to->daysInYear && $year['kind'] === 'year', (string) count($year['calendar']));

    // 1.1.19: C for a day made by computer sign-ins only (the kiosk wins on a day with both), R for leave
    // asked for and waiting, V for approved leave on days still to come.
    $signIn = fn (string $date, string $time, string $key) => DB::table('computer_sign_ins')->insert(['graph_id' => 'snapshot-'.$key,
        'employee_id' => 'SIG-SNP-1', 'occurred_at' => Carbon::parse("$date $time", $tz)->utc()->format('Y-m-d H:i:s.v'), 'app' => 'Windows sign-in',
        'recorded_at' => now()->format('Y-m-d H:i:s.v')]);
    $signIn($on(4), '07:58', 'a');
    $signIn($on(4), '16:01', 'b');
    $signIn($on(0), '07:40', 'c'); // the same day as a kiosk record
    $annualType = DB::table('leave_types')->orderBy('id')->value('id');
    LeaveRequest::create(['employee_id' => 'SIG-SNP-1', 'leave_type_id' => $annualType, 'start_date' => $on(10), 'end_date' => $on(10),
        'days' => 1, 'status' => 'pending_supervisor', 'requested_by' => $by]);
    $monday = Carbon::now($tz)->startOfDay()->startOfWeek()->addWeek();
    LeaveRecord::withoutEvents(fn () => LeaveRecord::create(['employee_id' => 'SIG-SNP-1', 'start_date' => $monday->toDateString(),
        'end_date' => $monday->copy()->addDays(6)->toDateString(), 'category' => 'annual_leave', 'approval_reference' => 'self-test-future', 'created_by' => $by, 'days' => 5]));
    LeaveRequest::create(['employee_id' => 'SIG-SNP-1', 'leave_type_id' => $annualType, 'start_date' => $monday->copy()->addWeek()->toDateString(),
        'end_date' => $monday->copy()->addWeek()->addDay()->toDateString(), 'days' => 2, 'status' => 'pending_hr', 'requested_by' => $by]);
    $ahead = collect($service->person($sam, 'Tester', $on(0), $monday->copy()->addDays(13)->toDateString(), null)['calendar'])->pluck('code', 'date');
    check('kiosk wins over computer sign-ins: P', $ahead[$on(0)] === 'P', (string) $ahead[$on(0)]);
    check('computer sign-ins only: C', $ahead[$on(4)] === 'C', (string) $ahead[$on(4)]);
    check('leave asked for on an absent day: R', $ahead[$on(10)] === 'R', (string) $ahead[$on(10)]);
    $future = fn (int $d) => $ahead[$monday->copy()->addDays($d)->toDateString()];
    // A public holiday in the week still shows H (New Year's Day falls in the next week at the end of December).
    $holidays = DB::table('public_holidays')->pluck('holiday_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    $expect = fn (int $d, string $code) => in_array($monday->copy()->addDays($d)->toDateString(), $holidays, true) ? 'H' : ($d % 7 >= 5 ? '' : $code);
    $want = fn (array $days, string $code) => implode('', array_map(fn ($d) => $expect($d, $code) === '' ? '.' : $expect($d, $code), $days));
    $got = fn (array $days) => implode('', array_map(fn ($d) => $future($d) === '' ? '.' : $future($d), $days));
    check('approved leave still to come: V on working days only', $got(range(0, 6)) === $want(range(0, 6), 'V'), $got(range(0, 6)).' want '.$want(range(0, 6), 'V'));
    check('leave asked for, still to come: R', $got([7, 8]) === $want([7, 8], 'R') && $future(9) !== 'R', $got([7, 8, 9]));
    DB::table('computer_sign_ins')->where('graph_id', 'like', 'snapshot-%')->delete();
    LeaveRequest::where('employee_id', 'SIG-SNP-1')->delete();
    LeaveRecord::where('approval_reference', 'self-test-future')->delete();

    // PDF
    $html = PersonPdf::html($s);
    check('PDF: name, bands, calendar and "not a decision"', str_contains($html, 'Sam Snapshot') && str_contains($html, 'not a decision') && str_contains($html, 'unexplained absence'));
    check('PDF and data have no notes on the reason', ! str_contains($html, 'PRIVATE') && ! str_contains(json_encode($s), 'PRIVATE'));
    check('PDF renders', str_starts_with(PersonPdf::render($s), '%PDF-'));

    // Access
    [$officer, $supervisor] = array_map(function ($role) {
        $u = new User;
        $u->forceFill(['username' => 'snap-'.Str::random(6), 'display_name' => "Snapshot $role", 'password' => Str::random(30), 'role' => $role,
            'employee_id' => $role === 'officer' ? 'SIG-SNP-1' : null, 'active' => true])->save();

        return $u;
    }, ['officer', 'supervisor']);
    $officer = User::findOrFail($officer->id);
    $supervisor = User::findOrFail($supervisor->id);
    check('an officer has no permission for other people', ! $officer->may('performance', 'read') && $officer->may('self_service', 'read'));
    $reaches = function (User $as, string $id) {
        $request = Request::create("/people/$id/performance");
        $request->setUserResolver(fn () => $as);
        $route = new Illuminate\Routing\Route('GET', 'people/{employeeId}/performance', fn () => null);
        $request->setRouteResolver(fn () => $route->bind($request));

        return (new EmployeeInScope)->handle($request, fn () => response('ok'))->getStatusCode();
    };
    check('a supervisor cannot open someone outside their team (404)', $supervisor->may('performance', 'read') && $reaches($supervisor, 'SIG-SNP-1') === 404, (string) $reaches($supervisor, 'SIG-SNP-1'));
    check('the Administrator can', $reaches($admin, 'SIG-SNP-1') === 200);

    $as = function (User $u) use ($on) {
        $request = Request::create('/me/performance', 'GET', ['from' => $on(0), 'to' => $on(13), 'employee_id' => 'SIG-SNP-2']);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $u);

        return $request;
    };
    $controller = app(AttendanceController::class);
    $mine = $controller->myPerformance($as($officer), $service);
    check('My summary is always the signed-in person', $mine['employee']['employee_id'] === 'SIG-SNP-1' && $mine['totals']['bands'] === $s['totals']['bands'], $mine['employee']['employee_id']);
    $response = $controller->personPdf($as($admin), $service, 'SIG-SNP-1');
    check('PDF download with a file name', $response->headers->get('Content-Type') === 'application/pdf' && str_contains($response->headers->get('Content-Disposition'), 'attendance-SIG-SNP-1'), (string) $response->headers->get('Content-Disposition'));
    $table = collect(['audit_log', 'audit_events', 'audit_logs'])->first(fn ($t) => Illuminate\Support\Facades\Schema::hasTable($t));
    check('opening another person is in the audit log', $table !== null && DB::table($table)->where('action', 'person.performance_exported')->exists(), (string) $table);
    if (getenv('SNAPSHOT_JSON')) {
        fwrite(STDERR, 'JSON:'.json_encode($s)."\n".'PDF:'.base64_encode(PersonPdf::render($s))."\n");
    }
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All snapshot checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
