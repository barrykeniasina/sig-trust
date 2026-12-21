<?php
// HR disables, enables, deletes and restores staff records (People page, Deleted items): self-test,
// run inside the attendance-api container (docker exec -i <api> php < scripts/attendance/staff-hold-selftest.php).
// Microsoft Graph is faked; database changes are rolled back; the registry file is put back.

use App\Http\Controllers\Api\DeletedController;
use App\Http\Controllers\Api\PeopleController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EntraUnitGroup;
use App\Models\User;
use App\Services\Attendance\DailySummaryService;
use App\Services\Identity\EntraDirectorySync;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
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
    'attendance.entra.sync_group_id' => null,
    'attendance.entra.employee_id_attribute' => 'employeeId',
    'attendance.entra.managers_supervise' => false,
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

/** Calls a controller action as $user; returns [status, body]. */
function call(User $user, object $controller, string $action, array $input, ...$args): array
{
    $request = Request::create('/x', 'POST', $input);
    app()->instance('request', $request); // first: binding the request resets its user resolver
    $request->setUserResolver(fn () => $user);
    try {
        $response = $controller->$action($request, ...$args);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return [$e->getStatusCode(), []];
    } catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
        return [404, []];
    }
    if ($response instanceof Symfony\Component\HttpFoundation\Response) {
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
    }

    return [200, $response];
}

$people = app(PeopleController::class);
$deleted = app(DeletedController::class);
$oid = '000000aa-0000-0000-0000-0000000000aa';
$group = '000000bb-0000-0000-0000-0000000000bb';
$directory = [];
Http::fake(function ($request) use (&$directory, $group) {
    $url = urldecode($request->url());
    if (str_contains($url, "/groups/$group/transitiveMembers") || preg_match('#/v1\.0/users\?#', $url)) {
        return Http::response(['value' => $directory]);
    }
    if (str_ends_with($url, '/$batch')) {
        return Http::response(['responses' => array_map(fn ($r) => ['id' => $r['id'], 'status' => 404, 'body' => []], $request->data()['requests'])]);
    }

    return Http::response(['error' => ['code' => 'unexpected '.$url]], 500);
});

$registryFile = tempnam(sys_get_temp_dir(), 'hold-registry'); // a separate file: the real one is not touched

DB::beginTransaction();
try {
    $unit = Department::create(['name' => 'Hold Test Unit', 'kind' => 'ministry', 'active' => true]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    $hr = User::create(['username' => 'hold-hr', 'display_name' => 'HR', 'role' => 'hr', 'department_id' => $unit->id, 'active' => true, 'password' => null,
        'employee_id' => null]);
    $admin = User::create(['username' => 'hold-admin', 'display_name' => 'Admin', 'role' => 'super_admin', 'active' => true, 'password' => null]);
    Employee::create(['employee_id' => 'SIG-HOLD-01', 'hr_reference' => 'SIG-HOLD-01', 'display_name' => 'Hana Hold', 'email' => 'hana.hold@mof.gov.sb',
        'source' => 'entra', 'entra_object_id' => $oid, 'employment_status' => 'active', 'department_id' => $unit->id]);
    $account = User::create(['username' => 'hana.hold', 'display_name' => 'Hana Hold', 'role' => 'officer', 'employee_id' => 'SIG-HOLD-01',
        'active' => true, 'auth_source' => 'entra', 'password' => null]);
    $otherAccount = User::create(['username' => 'hana.old', 'display_name' => 'Hana (old)', 'role' => 'officer', 'employee_id' => 'SIG-HOLD-01',
        'active' => false, 'auth_source' => 'local', 'password' => null]);
    DB::table('sessions')->insert(['id' => 'hold-test-session', 'user_id' => $account->id, 'payload' => '', 'last_activity' => time()]);
    $directory = [['id' => $oid, 'displayName' => 'Hana Hold', 'userPrincipalName' => 'hana.hold@mof.gov.sb', 'accountEnabled' => true,
        'employeeId' => 'SIG-HOLD-01']];

    // Disable
    $self = User::create(['username' => 'hold-self', 'display_name' => 'Self', 'role' => 'hr', 'department_id' => $unit->id, 'active' => true,
        'password' => null, 'employee_id' => 'SIG-HOLD-01']);
    [$st, $b] = call($self, $people, 'hold', [], 'SIG-HOLD-01', 'disable');
    check('own record cannot be disabled', $st === 409 && $b['error'] === 'CANNOT_CHANGE_OWN_RECORD', "$st");
    $self->delete();
    [$st, $b] = call($hr, $people, 'hold', [], 'SIG-HOLD-01', 'delete');
    check('delete needs disabling first', $st === 409 && $b['error'] === 'DISABLE_FIRST', "$st ".json_encode($b));
    [$st, $b] = call($hr, $people, 'hold', ['reason' => 'Left the ministry'], 'SIG-HOLD-01', 'disable');
    $e = Employee::find('SIG-HOLD-01');
    check('HR disables: inactive, held, reason kept', $st === 200 && $e->employment_status === 'inactive' && $e->status_hold === 'disabled'
        && $e->status_hold_reason === 'Left the ministry' && $e->status_hold_by === 'user:hold-hr', "$st ".json_encode($b));
    check('linked account disabled and signed out', ! $account->fresh()->active && ! DB::table('sessions')->where('id', 'hold-test-session')->exists()
        && $b['accounts_disabled'] === 1);
    [$st] = call($hr, $people, 'hold', [], 'SIG-HOLD-01', 'disable');
    check('disabling twice refused', $st === 409);

    // The syncs do not undo it
    app(EntraDirectorySync::class)->syncAll('system:selftest');
    check('Entra sync keeps it disabled (account enabled in Entra)', Employee::find('SIG-HOLD-01')->employment_status === 'inactive');
    $link = EntraUnitGroup::create(['department_id' => $unit->id, 'group_id' => $group, 'display_name' => 'Hold group', 'add_members' => true,
        'placement' => 'within', 'follow_managers' => false, 'active' => true, 'created_by' => 'test']);
    app(EntraDirectorySync::class)->syncGroups('system:selftest');
    check('group sync keeps it disabled', Employee::find('SIG-HOLD-01')->employment_status === 'inactive');
    $directory = [];
    app(EntraDirectorySync::class)->syncGroups('system:selftest');
    app(EntraDirectorySync::class)->syncAll('system:selftest');
    check('left Entra and the group: still disabled, not "removed"', Employee::find('SIG-HOLD-01')->employment_status === 'inactive');
    $link->delete();
    file_put_contents($registryFile, "id,fullName,department,employmentStatus,organisation,division,positionTitle\nSIG-HOLD-01,Hana Hold,,active,,,\n");
    Artisan::call('sig:registry-sync', ['--file' => $registryFile]);
    check('registry file saying "active" keeps it disabled', Employee::find('SIG-HOLD-01')->employment_status === 'inactive'
        && Employee::find('SIG-HOLD-01')->status_hold === 'disabled', Artisan::output());
    [$st, $b] = call($admin, app(App\Http\Controllers\Api\AdminController::class), 'setUserActive', ['active' => true], $account->id);
    check('admin cannot re-enable the account of a disabled record', $st === 409 && $b['error'] === 'EMPLOYEE_DISABLED', "$st ".json_encode($b));

    // Enable
    [$st, $b] = call($hr, $people, 'hold', [], 'SIG-HOLD-01', 'enable');
    $e = Employee::find('SIG-HOLD-01');
    check('enable: status back, hold cleared', $st === 200 && $e->employment_status === 'active' && $e->status_hold === null, "$st ".json_encode($b));
    check('enable: the account it disabled is back, the old one stays off', $account->fresh()->active && ! $otherAccount->fresh()->active);

    // Delete and restore
    call($hr, $people, 'hold', [], 'SIG-HOLD-01', 'disable');
    [$st, $b] = call($hr, $people, 'hold', ['reason' => 'Duplicate record'], 'SIG-HOLD-01', 'delete');
    $e = Employee::find('SIG-HOLD-01');
    check('delete: hidden, history kept', $st === 200 && $e->status_hold === 'deleted' && $e->employment_status === 'deleted', "$st ".json_encode($b));
    [$st, $list] = call($hr, $people, 'employees', []);
    check('deleted record not on the People page', ! collect($list['employees'])->contains('employee_id', 'SIG-HOLD-01'));
    $tz = config('attendance.timezone');
    $rows = app(DailySummaryService::class)->summarise(['SIG-HOLD-01'], Carbon::now($tz)->subDays(5), Carbon::now($tz));
    check('deleted record not in reports', $rows === []);
    $directory = [['id' => $oid, 'displayName' => 'Hana Hold', 'userPrincipalName' => 'hana.hold@mof.gov.sb', 'accountEnabled' => true]];
    $link = EntraUnitGroup::create(['department_id' => $unit->id, 'group_id' => $group, 'display_name' => 'Hold group', 'add_members' => true,
        'placement' => 'within', 'follow_managers' => false, 'active' => true, 'created_by' => 'test']);
    $r = app(EntraDirectorySync::class)->syncGroups('system:selftest');
    check('group that adds members does not bring it back', $r['totals']['skipped'] === 1 && $r['totals']['added'] === 0
        && Employee::where('entra_object_id', $oid)->count() === 1, json_encode($r['totals']));
    $link->delete();
    [$st, $list] = call($hr, $deleted, 'index', []);
    $item = collect($list['items'] ?? [])->firstWhere('id', 'SIG-HOLD-01');
    check('listed under Deleted items with who and why', $item && $item['type'] === 'employee' && $item['deleted_by_name'] === 'hold-hr'
        && str_contains($item['detail'], 'Duplicate record'), json_encode($item));
    [$st] = call($hr, $deleted, 'restore', [], 'employee', 'SIG-HOLD-01');
    $e = Employee::find('SIG-HOLD-01');
    check('restore: back as disabled', $st === 200 && $e->status_hold === 'disabled' && $e->employment_status === 'inactive', "$st");
    check('audited', DB::table('audit_events')->whereIn('action', ['employee.disabled', 'employee.enabled', 'employee.deleted', 'employee.restored'])
        ->where('object_ref', 'employee:SIG-HOLD-01')->distinct()->count('action') === 4);
} finally {
    DB::rollBack();
    @unlink($registryFile);
}

echo $failures === 0 ? "All staff record checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
