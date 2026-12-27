<?php
// The Administrator edits, disables, removes from HR, deletes and restores HR officer accounts
// (Organisation page, Deleted items): self-test, run inside the attendance-api container
// (docker exec -i <api> php < scripts/attendance/hr-accounts-selftest.php). Database changes are rolled back.

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\DeletedController;
use App\Http\Controllers\Api\OrganisationController;
use App\Models\Department;
use App\Models\User;
use Illuminate\Http\Request;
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

/** Calls a controller action as $user; returns [status, body]. */
function call(User $user, object $controller, string $action, array $input, ...$args): array
{
    $request = Request::create('/x', 'POST', $input);
    app()->instance('request', $request); // first: binding the request resets its user resolver
    $request->setUserResolver(fn () => $user);
    try {
        $response = $controller->$action($request, ...$args);
    } catch (Illuminate\Validation\ValidationException $e) {
        return [422, ['errors' => $e->errors()]];
    } catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
        $response = $e->getResponse();
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return [$e->getStatusCode(), []];
    } catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
        return [404, []];
    }
    if ($response instanceof Symfony\Component\HttpFoundation\Response) {
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
    }

    return [200, json_decode(json_encode($response), true)];
}

$admin = app(AdminController::class);
$org = app(OrganisationController::class);
$deleted = app(DeletedController::class);

DB::beginTransaction();
try {
    $ministry = Department::create(['name' => 'HR Test Ministry', 'kind' => 'ministry', 'active' => true]);
    $division = Department::create(['name' => 'HR Test Division', 'kind' => 'division', 'parent_id' => $ministry->id, 'active' => true]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    $make = fn (string $username, string $role, ?int $unit, string $source = 'local') => User::create(['username' => $username, 'display_name' => ucfirst($username),
        'role' => $role, 'department_id' => $unit, 'active' => true, 'password' => null, 'auth_source' => $source,
        'email' => $source === 'entra' ? $username : null]);
    $boss = $make('hrtest-boss', 'super_admin', null);
    $hr = $make('hr.one@sig.gov.sb', 'hr', $ministry->id, 'entra');
    $ministryAdmin = $make('hrtest-madmin', 'admin', $ministry->id);
    $hrOf = function (int $unitId) use ($boss, $org) {
        [, $body] = call($boss, $org, 'index', []);

        return collect($body['units'])->firstWhere('id', $unitId)['hr'] ?? [];
    };

    check('Administrator may delete accounts; HR and ministry administrators may not',
        $boss->fresh()->may('users', 'delete') && ! $hr->fresh()->may('users', 'delete') && ! $ministryAdmin->fresh()->may('users', 'delete'));
    $listed = collect($hrOf($ministry->id))->firstWhere('id', $hr->id);
    check('Organisation page lists the HR officer with position code and sign-in', $listed && $listed['role_code'] === 'hr'
        && $listed['auth_source'] === 'entra', json_encode($listed));

    // Accounts list: the unit of the staff record, and only the reader's own ministry.
    $elsewhere = Department::create(['name' => 'HR Test Other Ministry', 'kind' => 'ministry', 'active' => true]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    foreach (['HRTEST-IN' => $division->id, 'HRTEST-OUT' => $elsewhere->id] as $number => $unitId) {
        App\Models\Employee::create(['employee_id' => $number, 'hr_reference' => $number, 'display_name' => $number, 'department_id' => $unitId, 'employment_status' => 'active', 'source' => 'manual']);
        $make(strtolower($number), 'officer', null)->update(['employee_id' => $number]);
    }
    $list = fn (User $u) => collect(call($u->fresh(), $admin, 'users', [])[1]['users'])->keyBy('username');
    check('Administrator sees accounts of every ministry with the staff unit', $list($boss)->get('hrtest-in')['staff_unit_id'] === $division->id
        && $list($boss)->get('hrtest-out')['staff_unit'] === 'HR Test Other Ministry');
    $own = $list($ministryAdmin);
    check('Ministry administrator sees only their own ministry', $own->has('hrtest-in') && ! $own->has('hrtest-out') && ! $own->has('hrtest-boss'));

    // Edit: name, position, unit, Microsoft username.
    DB::table('sessions')->insert(['id' => 'hrtest-session', 'user_id' => $hr->id, 'payload' => '', 'last_activity' => time()]);
    [$status, $body] = call($boss, $admin, 'updateUser', ['display_name' => 'Hana One', 'role' => 'admin', 'department_id' => $division->id,
        'username' => 'Hana.One@SIG.gov.sb'], $hr->id);
    $hr->refresh();
    check('edit: name, position, unit and username saved', $status === 200 && $hr->display_name === 'Hana One' && $hr->role === 'admin'
        && $hr->department_id === $division->id && $hr->username === 'hana.one@sig.gov.sb' && $hr->email === 'hana.one@sig.gov.sb', "$status ".json_encode($body));
    check('edit: signed out (new permissions from the next sign-in)', ! DB::table('sessions')->where('user_id', $hr->id)->exists());
    check('edit: shown under the new unit', collect($hrOf($division->id))->contains('id', $hr->id) && ! collect($hrOf($ministry->id))->contains('id', $hr->id));
    [$status] = call($boss, $admin, 'updateUser', ['display_name' => 'Hana One', 'role' => 'admin', 'department_id' => $division->id, 'username' => 'not an email'], $hr->id);
    check('edit: Microsoft username must be an email', $status === 422);
    [$status] = call($boss, $admin, 'updateUser', ['display_name' => 'Hana One', 'role' => 'admin', 'department_id' => $division->id, 'username' => 'hrtest-madmin'], $hr->id);
    check('edit: username of another account refused', $status === 422);
    [$status, $body] = call($ministryAdmin, $admin, 'updateUser', ['display_name' => 'X', 'role' => 'hr', 'department_id' => $ministry->id], $hr->id);
    check('ministry administrator cannot edit HR accounts', $status === 403 && ($body['error'] ?? '') === 'SUPER_ADMIN_ONLY', "$status ".json_encode($body));

    // Disable and enable.
    [$status] = call($boss, $admin, 'setUserActive', ['active' => false], $hr->id);
    $off = collect($hrOf($division->id))->firstWhere('id', $hr->id);
    check('disable', $status === 200 && ! $hr->fresh()->active && $off && $off['active'] === false);
    [$status] = call($boss, $admin, 'setUserActive', ['active' => true], $hr->id);
    check('enable', $status === 200 && $hr->fresh()->active);

    // Remove from HR: the account stays, as an officer.
    $hr2 = $make('hrtest-two', 'hr', $ministry->id);
    [$status, $body] = call($boss, $admin, 'updateUser', ['display_name' => 'Hrtest-two', 'role' => 'officer', 'department_id' => $ministry->id, 'employee_id' => null], $hr2->id);
    check('remove from HR: account kept as an officer', $status === 200 && $hr2->fresh()->role === 'officer' && $hr2->fresh()->active, "$status ".json_encode($body));
    check('remove from HR: no longer listed as HR', ! collect($hrOf($ministry->id))->contains('id', $hr2->id));

    // Delete.
    [$status, $body] = call($ministryAdmin, $admin, 'destroyUser', [], $hr->id);
    check('ministry administrator cannot delete an HR account', $status === 403 || $status === 404, "$status ".json_encode($body));
    [$status, $body] = call($boss, $admin, 'destroyUser', [], $boss->id);
    check('cannot delete own account', $status === 409 && ($body['error'] ?? '') === 'CANNOT_CHANGE_OWN_ACCOUNT', "$status ".json_encode($body));
    DB::table('sessions')->insert(['id' => 'hrtest-session2', 'user_id' => $hr->id, 'payload' => '', 'last_activity' => time()]);
    [$status, $body] = call($boss, $admin, 'destroyUser', [], $hr->id);
    $hr->refresh();
    check('delete: marked deleted and disabled, not removed', $status === 200 && $hr->deleted_at !== null && ! $hr->active
        && (int) $hr->deleted_by === $boss->id, "$status ".json_encode($body));
    check('delete: signed out', ! DB::table('sessions')->where('user_id', $hr->id)->exists());
    check('delete: audited', DB::table('audit_events')->where('action', 'user.deleted')->where('object_ref', 'user:'.$hr->username)->exists());
    check('delete: gone from the Organisation page', ! collect($hrOf($division->id))->contains('id', $hr->id));
    [, $body] = call($boss, $admin, 'users', []);
    check('delete: gone from Kiosks & accounts', ! collect($body['users'])->contains('id', $hr->id));
    [$status] = call($boss, $admin, 'setUserActive', ['active' => true], $hr->id);
    check('delete: cannot be enabled or edited until restored', $status === 404, (string) $status);
    [$status, $body] = call($boss, $admin, 'storeUser', ['sign_in' => 'entra', 'username' => 'HANA.ONE@sig.gov.sb', 'display_name' => 'Again', 'role' => 'hr',
        'department_id' => $ministry->id]);
    check('new account with a deleted username: told to restore it', $status === 422
        && str_contains($body['errors']['username'][0] ?? '', 'Deleted items'), "$status ".json_encode($body));

    // Deleted items: listed and restored (disabled).
    [, $body] = call($boss, $deleted, 'index', []);
    $item = collect($body['items'])->first(fn ($i) => $i['type'] === 'account' && $i['id'] === $hr->id);
    check('Deleted items lists the account, with who deleted it', $item && $item['type_label'] === 'User account'
        && $item['deleted_by_name'] === $boss->display_name, json_encode($item));
    [, $body] = call($hr2, $deleted, 'index', []);
    check('an officer sees no deleted accounts', ! collect($body['items'] ?? [])->contains('type', 'account'));
    [$status] = call($boss, $deleted, 'restore', [], 'account', (string) $hr->id);
    $hr->refresh();
    check('restore: back, still disabled', $status === 200 && $hr->deleted_at === null && ! $hr->active, (string) $status);
    check('restore: audited', DB::table('audit_events')->where('action', 'user.restored')->where('object_ref', 'user:'.$hr->username)->exists());
    [$status] = call($boss, $admin, 'setUserActive', ['active' => true], $hr->id);
    check('restore: can be enabled again', $status === 200 && $hr->fresh()->active);

    // The last Administrator account cannot be deleted.
    $others = User::where('role', 'super_admin')->where('id', '!=', $boss->id)->whereNull('deleted_at')->where('active', true)->pluck('id');
    User::whereIn('id', $others)->update(['active' => false]);
    $custom = App\Models\Role::create(['code' => 'hrtest_full', 'name' => 'HR Test Full', 'scope' => 'all', 'built_in' => false]);
    DB::table('role_permissions')->insert(['role_id' => $custom->id, 'module' => 'users', 'can_create' => true, 'can_read' => true, 'can_update' => true, 'can_delete' => true]);
    $deputy = $make('hrtest-deputy', 'hrtest_full', null);
    [$status, $body] = call($deputy, $admin, 'destroyUser', [], $boss->id);
    check('the last Administrator account cannot be deleted', $status === 409 && ($body['error'] ?? '') === 'LAST_ADMINISTRATOR', "$status ".json_encode($body));
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All HR account checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
