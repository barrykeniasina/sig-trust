<?php
// Modules self-test: the Directory module switch, the permissions and the organisation limits on
// the real database. Run inside the attendance-api container:
// docker exec -i <api> php < scripts/attendance/modules-selftest.php. Everything is rolled back
// and Microsoft is not called.

use App\Http\Controllers\Api\ModuleController;
use App\Http\Controllers\Api\ReportingController;
use App\Models\User;
use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\UnitModules;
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
/** @return array{0: int, 1: array} status and answer of a controller action */
function call(string $controller, string $action, ?User $user, string $method = 'GET', array $body = []): array
{
    $request = Request::create('/', $method, $body);
    app()->instance('request', $request); // this sets Laravel's own user resolver, so ours comes after
    $request->setUserResolver(fn () => $user);
    try {
        $response = app()->call([app($controller), $action], ['request' => $request]);

        return [$response->getStatusCode(), json_decode($response->getContent() ?: '[]', true) ?? []];
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return [$e->getStatusCode(), []];
    } catch (Illuminate\Validation\ValidationException) {
        return [422, []];
    }
}

DB::beginTransaction();
try {
    config(['reporting.enabled' => true, 'reporting.demo' => false]);
    // Without a tenant (a server not connected to Microsoft) the pages answer 503. Nothing is sent to this one.
    if (! config('reporting.tenant_id') && ! config('attendance.entra.tenant_id')) {
        config(['reporting.tenant_id' => '00000000-0000-4000-8000-000000000001']);
    }
    $root = DB::table('departments')->insertGetId(['name' => 'Selftest ministry', 'kind' => 'ministry', 'active' => 1]);
    $child = DB::table('departments')->insertGetId(['name' => 'Selftest division', 'kind' => 'division', 'parent_id' => $root, 'active' => 1]);
    $role = DB::table('roles')->insertGetId(['code' => 'selftest_dir', 'name' => 'Selftest directory', 'scope' => 'organisation', 'built_in' => 0]);
    foreach (['reporting_lines' => [0, 1], 'directory' => [1, 1]] as $module => [$create, $read]) {
        DB::table('role_permissions')->insert(['role_id' => $role, 'module' => $module, 'can_create' => $create, 'can_read' => $read, 'can_update' => 1, 'can_delete' => 0]);
    }
    $make = fn ($name, $role, $unit) => User::create(['username' => $name, 'display_name' => $name, 'password' => bin2hex(random_bytes(12)),
        'role' => $role, 'department_id' => $unit, 'active' => true, 'auth_source' => 'local'])->fresh();
    $admin = $make('selftest.admin', 'super_admin', null);
    $hr = $make('selftest.hr', 'selftest_dir', $child);
    $officer = $make('selftest.officer', 'officer', $child);
    $units = fn () => app(UnitModules::class)->units('directory');
    $set = fn ($unit, $on, $user) => call(ModuleController::class, 'update', $user, 'PUT', ['unit_id' => $unit, 'module' => 'directory', 'enabled' => $on, 'reference' => 'SELFTEST-1'])[0];

    check('the Administrator role has both permissions', $admin->may('directory', 'create') && $admin->may('reporting_lines', 'update'));
    check('a new ministry starts switched off', ! in_array($root, $units(), true));
    check('permission alone gives no access while the module is off', ReportingAccess::forUser($hr) === null && ! ReportingAccess::directory($hr));
    check('only the Administrator changes modules', $set($root, true, $hr) === 403 && $set($root, true, $officer) === 403);
    check('the Administrator switches the ministry on', $set($root, true, $admin) === 204);
    check('the setting covers the division below', ! array_diff([$root, $child], $units()));
    check('HR of the division now has access, to that division only', ReportingAccess::forUser($hr) === 'refresh' && ReportingAccess::units($hr) === [(int) $child]);
    check('an officer in the division has none', ReportingAccess::forUser($officer) === null);
    check('choosing Entra groups stays central', ! ReportingAccess::central($hr, 'reporting_lines') && ReportingAccess::central($admin, 'reporting_lines'));
    [$status, $chart] = call(ReportingController::class, 'show', $hr);
    check("HR's chart holds nobody from other ministries", $status === 200 && empty($chart['chart']['connected']) && empty($chart['chart']['unresolved']), 'HTTP '.$status);
    [$status, $directory] = call(ReportingController::class, 'directory', $hr);
    check("HR's directory holds nobody from other ministries", $status === 200 && $directory['members'] === [], 'HTTP '.$status);
    check('a division can be switched off on its own', $set($child, false, $admin) === 204 && in_array($root, $units(), true) && ! in_array($child, $units(), true));
    check('its HR loses access at once', ReportingAccess::forUser($hr) === null && call(ReportingController::class, 'directory', $hr)[0] === 403);
    check('removing the setting follows the ministry again', $set($child, null, $admin) === 204 && in_array($child, $units(), true));
    [$status, $page] = call(ModuleController::class, 'index', $admin);
    check('the Modules page lists the setting', $status === 200 && collect($page['settings'])->contains(fn ($s) => $s['unit_id'] === (int) $root && $s['enabled'] === true));
    check('changes are in the audit trail', DB::table('audit_events')->where('action', 'module.changed')->where('object_ref', 'unit:'.$child)->count() === 2);
} finally {
    DB::rollBack();
}
echo $failures ? "$failures checks failed\n" : "All module checks passed\n";
exit($failures ? 1 : 0);
