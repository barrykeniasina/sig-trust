<?php
// Corporate Services officer self-test: the role, the seed and what the login may do. Run inside the
// attendance-api container: docker exec -i <api> php < scripts/attendance/corporate-services-selftest.php.
// Everything is rolled back; Microsoft is not called.

use App\Http\Controllers\Api\PeopleController;
use App\Models\Employee;
use App\Models\User;
use App\Services\Organisation\OrgStructure;
use App\Support\Modules;
use Database\Seeders\CorporateServicesSeeder as Seed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Http::preventStrayRequests();

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL')." $name".($ok || $detail === '' ? '' : " ($detail)")."\n";
    $failures += $ok ? 0 : 1;
}

DB::beginTransaction();
try {
    $mail = Seed::STAFF[0][1];
    // The person may be there already: start from nobody.
    DB::table('users')->whereRaw('LOWER(username) = ?', [$mail])->update(['username' => 'selftest.former', 'employee_id' => null, 'entra_object_id' => null]);
    DB::table('employees')->whereRaw('LOWER(email) = ?', [$mail])->update(['email' => 'selftest.former@example.invalid']);
    $taken = Employee::whereKey('MOFT-FWATE')->exists();

    $role = DB::table('roles')->where('code', Seed::ROLE)->first();
    check('the role exists, within the organisation', $role && $role->scope === 'organisation');
    $grants = DB::table('role_permissions')->where('role_id', $role->id)->get();
    check('beyond their own attendance and leave it only reads', $grants->whereNotIn('module', ['self_service', 'my_leave'])
        ->every(fn ($g) => ! $g->can_create && ! $g->can_update && ! $g->can_delete));
    check('no absence documents, payroll, accounts or workflows', $grants->filter(fn ($g) => $g->can_read)->pluck('module')
        ->intersect(['absence', 'payroll_check', 'users', 'roles', 'workflows', 'audit', 'attendance_review'])->isEmpty());

    if (! $taken) {
        $count = fn () => [DB::table('employees')->count(), DB::table('users')->count(), DB::table('audit_events')->count()];
        $before = $count();
        $preview = (new Seed)->run(true);
        check('the preview lists a record and a login, and saves nothing', count($preview['added']) === 2 && $count() === $before, json_encode($preview));
        $done = (new Seed)->run(false);
        check('it applies what the preview said', $done['added'] === $preview['added']);
        check('run again: nothing changes', (new Seed)->run(false)['added'] === []);
        $user = User::where('username', $mail)->first();
        check('a Microsoft login without a password, linked to the staff record', $user && $user->auth_source === 'entra' && $user->password === null
            && $user->active && $user->employee_id === 'MOFT-FWATE');
    } else {
        $user = User::create(['username' => $mail, 'display_name' => 'Selftest', 'role' => Seed::ROLE, 'active' => true, 'auth_source' => 'entra',
            'department_id' => DB::table('departments')->where('name', Seed::MINISTRY)->value('id')])->fresh();
    }

    // Sees the ministry, not the others.
    $ministry = (int) $user->department_id;
    $division = DB::table('departments')->where('parent_id', $ministry)->value('id');
    $other = DB::table('departments')->insertGetId(['name' => 'Selftest other ministry', 'kind' => 'ministry', 'active' => 1]);
    app(OrgStructure::class)->forget();
    foreach (['ST-IN' => $division, 'ST-OUT' => $other] as $id => $unit) {
        DB::table('employees')->insert(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => 'Selftest '.$id, 'department_id' => $unit,
            'employment_status' => 'active', 'source' => 'manual', 'updated_at' => now()]);
    }
    $user = $user->fresh();
    $request = Request::create('/', 'GET');
    $request->setUserResolver(fn () => $user);
    $rows = collect(json_decode(json_encode(app(PeopleController::class)->employees($request)), true)['employees'])->keyBy('employee_id');
    check('sees staff of the divisions, with their unit for the filters', (int) ($rows['ST-IN']['department_id'] ?? 0) === (int) $division);
    check('does not see another ministry', ! $rows->has('ST-OUT'));
    check('may read reports and leave, not decide or change them', $user->may('reports') && $user->may('performance') && $user->may('leave_admin')
        && ! $user->may('leave_admin', 'update') && ! $user->may('leave_approval') && ! $user->may('people', 'update') && ! $user->may('organisation', 'update'));
    check('is given only by the Administrator', in_array($role->scope, Modules::CENTRALLY_ASSIGNED_SCOPES, true));
} finally {
    DB::rollBack();
}
echo $failures ? "$failures checks failed\n" : "All Corporate Services checks passed\n";
exit($failures ? 1 : 0);
