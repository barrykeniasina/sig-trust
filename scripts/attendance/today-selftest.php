<?php
// Run in the attendance-api container. Synthetic data is rolled back.
use App\Http\Controllers\Api\AttendanceController;
use App\Models\AttendanceEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRecord;
use App\Models\Role;
use App\Models\Shift;
use App\Models\User;
use App\Services\Attendance\TodaySummary;
use App\Services\Organisation\OrgStructure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function check(string $name, bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException("FAIL $name");
    }
    echo "PASS $name\n";
}

DB::beginTransaction();
try {
    $tz = config('attendance.timezone');
    $now = Carbon::parse('2026-06-17 10:00', $tz);
    Carbon::setTestNow($now);
    $date = $now->toDateString();
    $by = DB::table('users')->value('id');
    $site = DB::table('sites')->value('id');
    $makeShift = fn ($name, $start, $end) => Shift::create(['name' => "Today $name", 'start_local' => $start,
        'end_local' => $end, 'grace_minutes' => 10, 'work_days' => '1,2,3,4,5', 'break_minutes' => 0,
        'is_default' => false, 'active' => true, 'auto_clock_out' => false]);
    $shift = $makeShift('day', '08:00:00', '16:30:00');
    $night = $makeShift('night', '20:00:00', '06:00:00');
    $unit = Department::create(['name' => 'Today test', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    $child = Department::create(['name' => 'Today night', 'kind' => 'division', 'parent_id' => $unit->id, 'active' => true, 'shift_id' => $night->id]);
    $other = Department::create(['name' => 'Today outside', 'kind' => 'ministry', 'active' => true, 'shift_id' => $shift->id]);
    app(OrgStructure::class)->forget();
    foreach (range(1, 11) as $i) {
        $id = "SIG-TODAY-$i";
        Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => "Test $i",
            'source' => 'manual', 'employment_status' => 'active',
            'department_id' => match ($i) { 10 => $child->id, 11 => $other->id, default => $unit->id }]);
        if ($i <= 5) {
            AttendanceEvent::create(['employee_id' => $id, 'site_id' => $site, 'event_type' => 'IN',
                'occurred_at' => $now->copy()->setTime(8, $i === 5 ? 15 : 0)->utc(), 'source' => 'manual',
                'created_by' => $by, 'note' => 'self-test', 'recorded_at' => now()]);
        } elseif ($i <= 7) {
            LeaveRecord::withoutEvents(fn () => LeaveRecord::create(['employee_id' => $id, 'start_date' => $date,
                'end_date' => $date, 'category' => $i === 6 ? 'annual_leave' : 'official_duty',
                'approval_reference' => 'self-test', 'created_by' => $by, 'days' => 1]));
        }
    }
    $user = new User;
    $user->department_id = $unit->id;
    $user->setRelation('roleRecord', new Role(['scope' => 'team']));
    $load = function (array $filters = []) use ($user) {
        $request = Request::create('/reports/today', 'GET', $filters);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);

        return collect(app(AttendanceController::class)->today($request)['days']);
    };
    $days = $load();
    check('ten distinct scoped officers', $days->pluck('employee_id')->unique()->count() === 10 && $days->count() === 10);
    check('five attended of seven due', $days->where('due', true)->count() === 7 && $days->where('due', true)->where('category', 'present')->count() === 5);
    foreach (['missing' => 2, 'duty' => 1, 'leave' => 1, 'later' => 1] as $key => $count) {
        check($key, $days->where('category', $key)->count() === $count);
    }
    check('one late, no premature missing OUT', $days->pluck('flags')->flatten()->filter(fn ($f) => $f === 'late')->count() === 1
        && ! $days->pluck('flags')->flatten()->contains('missing_out'));
    check('outside scope empty', $load(['department_id' => $other->id])->isEmpty());
    check('site requires event', $load(['site_id' => $site])->count() === 5);
    $row = $days->firstWhere('category', 'present');
    $row['flags'] = ['missing_out'];
    check('overnight end tomorrow', ! TodaySummary::classify($row, $night, null, $now->copy()->setTime(23, 0))['review']);
    $row['work_day'] = false;
    check('holiday activity separate', TodaySummary::classify($row, $shift, null, $now)['category'] === 'unscheduled');
    $row = $days->firstWhere('category', 'missing');
    $row['flags'] = ['photo_rejected'];
    $result = TodaySummary::classify($row, $shift, null, $now);
    check('rejected photo alone requires review', $result['review'] && $result['category'] === 'missing');
    AttendanceEvent::create(['employee_id' => $row['employee_id'], 'site_id' => $site, 'event_type' => 'IN',
        'occurred_at' => $now->copy()->utc(), 'source' => 'manual', 'created_by' => $by,
        'note' => 'self-test', 'recorded_at' => now()]);
    $updated = $load();
    check('refresh moves one officer once', $updated->count() === 10 && $updated->where('category', 'present')->count() === 6
        && $updated->where('category', 'missing')->count() === 1);
    $user->department_id = null;
    check('empty team stays empty', $load()->isEmpty());
    $user->setRelation('roleRecord', new Role(['scope' => 'own']));
    try {
        $load();
        check('own scope denied', false);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        check('own scope denied', $e->getStatusCode() === 403);
    }
} finally {
    Carbon::setTestNow();
    DB::rollBack();
}
