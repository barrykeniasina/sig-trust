<?php
// Entra ID groups attached to units: self-test, run inside the attendance-api container
// (docker exec -i <api> php < scripts/attendance/entra-groups-selftest.php). Microsoft Graph is
// faked; database changes are rolled back.

use App\Http\Controllers\Api\EntraGroupController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EntraUnitGroup;
use App\Models\User;
use App\Services\Identity\EntraDirectorySync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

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
function call(User $user, string $method, array $input, string $action, ...$args): array
{
    $request = Request::create('/x', $method, $input);
    app()->instance('request', $request); // first: binding the request resets its user resolver
    $request->setUserResolver(fn () => $user);
    try {
        $controller = app(EntraGroupController::class);
        $response = $action === 'sync' ? $controller->sync($request, $args[0], app(EntraDirectorySync::class)) : $controller->$action($request, ...$args);
    } catch (ValidationException $e) {
        return [422, ['errors' => $e->errors()]];
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return [$e->getStatusCode(), []];
    }
    if ($response instanceof Illuminate\Http\JsonResponse || $response instanceof Illuminate\Http\Response) {
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
    }

    return [200, $response];
}

// Object IDs
$G1 = '2d1d2a8e-34fb-4ec0-810a-d2bf2b0302a6'; // all staff of the ministry: adds members
$G2 = '00000000-0000-0000-0000-0000000000b2'; // one unit: links only, keeps members within
$A = '0000000a-0000-0000-0000-00000000000a'; // no number, no record: added (E-...)
$B = '0000000b-0000-0000-0000-00000000000b'; // email of a record HR entered: linked
$C = '0000000c-0000-0000-0000-00000000000c'; // disabled, no record: skipped
$D = '0000000d-0000-0000-0000-00000000000d'; // employee number in Entra: added with it
$X = '0000000e-0000-0000-0000-00000000000e'; // signs in before any sync
$user = fn ($id, $name, $extra = []) => $extra + ['id' => $id, 'displayName' => $name, 'accountEnabled' => true,
    'userPrincipalName' => strtolower(str_replace(' ', '.', $name)).'@mof.gov.sb', 'jobTitle' => 'Officer'];
$members = [
    $G1 => [$user($A, 'Alice Group'), $user($B, 'Bob Manual', ['mail' => 'bob.manual@mof.gov.sb']), $user($C, 'Carl Disabled', ['accountEnabled' => false]),
        $user($D, 'Dina Number', ['employeeId' => 'SIG-GRP-D04'])],
    $G2 => [$user($B, 'Bob Manual', ['mail' => 'bob.manual@mof.gov.sb'])],
];
$managerOf = [$A => $D];
$calls = [];
Http::fake(function ($request) use (&$members, &$managerOf, &$calls, $G1, $G2, $X, $user) {
    $url = urldecode($request->url());
    $calls[] = $request->method().' '.$url;
    if (preg_match('#/groups/([0-9a-f-]{36})/transitiveMembers/microsoft\.graph\.user#', $url, $m)) {
        return Http::response(['value' => $members[$m[1]] ?? []]);
    }
    if (preg_match('#/groups/([0-9a-f-]{36})(\?|$)#', $url, $m)) {
        return in_array($m[1], [$G1, $G2], true)
            ? Http::response(['id' => $m[1], 'displayName' => $m[1] === $G1 ? 'MoFT-AllStaff' : 'Treasury staff'])
            : Http::response(['error' => ['code' => 'Request_ResourceNotFound']], 404);
    }
    if (str_ends_with($url, '/$batch')) {
        $out = [];
        foreach ($request->data()['requests'] as $r) {
            preg_match('#/users/([0-9a-f-]{36})/manager#', $r['url'], $m);
            $out[] = isset($managerOf[$m[1]]) ? ['id' => $r['id'], 'status' => 200, 'body' => ['id' => $managerOf[$m[1]]]]
                : ['id' => $r['id'], 'status' => 404, 'body' => []];
        }

        return Http::response(['responses' => $out]);
    }
    if (preg_match('#/users/([0-9a-f-]{36})/checkMemberGroups#', $url, $m)) {
        return Http::response(['value' => $m[1] === $X ? [$G1] : []]);
    }
    if (preg_match('#/users/([0-9a-f-]{36})$#', $url, $m) || str_contains($url, '/users/'.$X.'?')) {
        return Http::response($user($X, 'Xavier Signin'));
    }

    return Http::response(['error' => ['code' => 'unexpected '.$url]], 500);
});

DB::beginTransaction();
try {
    $sync = app(EntraDirectorySync::class);
    check('no group attached: directory mode', ! EntraDirectorySync::groupMode());

    $ministry = Department::create(['name' => 'Group Test Ministry', 'kind' => 'ministry', 'active' => true]);
    $treasury = Department::create(['name' => 'Group Test Treasury', 'kind' => 'division', 'parent_id' => $ministry->id, 'active' => true]);
    $other = Department::create(['name' => 'Group Test Other Ministry', 'kind' => 'ministry', 'active' => true]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    Employee::create(['employee_id' => 'SIG-GRP-B02', 'hr_reference' => 'SIG-GRP-B02', 'display_name' => 'Bob Manual', 'email' => 'bob.manual@mof.gov.sb',
        'source' => 'manual', 'employment_status' => 'active']);
    $admin = User::create(['username' => 'grp-admin', 'display_name' => 'Admin', 'role' => 'super_admin', 'active' => true, 'password' => null]);
    $hr = User::create(['username' => 'grp-hr', 'display_name' => 'HR Treasury', 'role' => 'hr', 'department_id' => $treasury->id, 'active' => true, 'password' => null]);
    $hrOther = User::create(['username' => 'grp-hr2', 'display_name' => 'HR Other', 'role' => 'hr', 'department_id' => $other->id, 'active' => true, 'password' => null]);
    check('roles: admin sees all, HR their units', $admin->scope() === 'all' && $hr->scope() === 'organisation', $admin->scope().'/'.$hr->scope());

    // Attaching groups
    [$st, $body] = call($hr, 'POST', ['unit_id' => $ministry->id, 'group_id' => $G1], 'store');
    check('HR of a division cannot attach to the ministry above', $st === 403, "$st");
    [$st, $body] = call($admin, 'POST', ['unit_id' => $ministry->id, 'group_id' => 'not-a-guid'], 'store');
    check('Object ID must be a GUID', $st === 422, "$st");
    [$st, $body] = call($admin, 'POST', ['unit_id' => $ministry->id, 'group_id' => '00000000-0000-0000-0000-0000000000ff'], 'store');
    check('unknown group refused', $st === 422 && str_contains(json_encode($body), 'No group'), "$st ".json_encode($body));
    [$st, $g1] = call($admin, 'POST', ['unit_id' => $ministry->id, 'group_id' => strtoupper($G1), 'add_members' => true, 'placement' => 'unplaced'], 'store');
    check('admin attaches MoFT-AllStaff to the ministry (name from Graph)', $st === 201 && $g1['display_name'] === 'MoFT-AllStaff' && $g1['group_id'] === $G1, "$st ".json_encode($g1));
    [$st, $g2] = call($hr, 'POST', ['unit_id' => $treasury->id, 'group_id' => $G2, 'placement' => 'within', 'add_members' => false], 'store');
    check('HR attaches a group to their own division', $st === 201 && $g2['placement'] === 'within' && $g2['add_members'] === false, "$st ".json_encode($g2));
    [$st] = call($admin, 'POST', ['unit_id' => $treasury->id, 'group_id' => $G1], 'store');
    check('a group is attached to one unit only', $st === 422);
    [$st, $list] = call($hr, 'GET', [], 'index');
    check('HR lists only their units\' groups', $st === 200 && count($list['groups']) === 1 && $list['groups'][0]['id'] === $g2['id'], json_encode($list));
    [$st] = call($hrOther, 'POST', [], 'sync', $g2['id']);
    check('HR of another ministry cannot sync it', $st === 404, "$st");
    check('group mode on', EntraDirectorySync::groupMode());

    // Sync everything (the scheduled sync)
    $r = $sync->syncGroups('system:selftest');
    $byGroup = collect($r['groups'])->keyBy('group');
    check('deepest unit first', $r['groups'][0]['group'] === 'Treasury staff', json_encode(array_column($r['groups'], 'group')));
    $c1 = $byGroup['MoFT-AllStaff']['counts'];
    check('MoFT-AllStaff: 4 read, 2 added, 1 skipped (disabled)', $c1['seen'] === 4 && $c1['added'] === 2 && $c1['skipped'] === 1, json_encode($c1));
    $alice = Employee::where('entra_object_id', $A)->first();
    check('member without number added as E-…', $alice && $alice->employee_id === 'E-0000000A00' && $alice->source === 'entra', (string) $alice?->employee_id);
    check('added member placed in the ministry', $alice?->department_id === $ministry->id && $alice->entra_unit_group_id === $g1['id']);
    check('added member: HR may move them within the organisation', $alice && ! $alice->unitFromSource());
    $dina = Employee::find('SIG-GRP-D04');
    check('member with an Entra number added with it', $dina && $dina->entra_object_id === $D && $dina->department_id === $ministry->id);
    $bob = Employee::find('SIG-GRP-B02');
    check('HR record linked by email', $bob->entra_object_id === $B && $bob->source === 'manual');
    check('in both groups: placed in the lower unit', $bob->department_id === $treasury->id, (string) $bob->department_id);
    check('disabled account not added', ! Employee::where('entra_object_id', $C)->exists());
    check('supervisor from Entra manager', $alice?->fresh()->supervisor_id === 'SIG-GRP-D04' && $alice->fresh()->supervisor_source === 'entra');
    check('last sync recorded on the group', EntraUnitGroup::find($g1['id'])->last_counts['added'] === 2);

    // HR syncs only their units' groups
    $calls = [];
    $r = $sync->syncGroups('user:grp-hr', $hr->unitIds());
    check('HR sync reads only their group', count($r['groups']) === 1 && $r['groups'][0]['group'] === 'Treasury staff'
        && ! collect($calls)->contains(fn ($c) => str_contains($c, $G1)), json_encode(array_column($r['groups'], 'group')));

    // "within": someone moved elsewhere comes back under the division; "unplaced" leaves placed people alone
    $bob->forceFill(['department_id' => $other->id])->save();
    $dina->forceFill(['department_id' => $treasury->id])->save(); // HR moved her lower: stays
    $sync->syncGroups('system:selftest');
    check('"keep within": moved back under the division', Employee::find('SIG-GRP-B02')->department_id === $treasury->id);
    check('"place unplaced": a person HR placed lower stays there', Employee::find('SIG-GRP-D04')->department_id === $treasury->id);

    // Leaving the group
    $members[$G1] = array_values(array_filter($members[$G1], fn ($u) => $u['id'] !== $A));
    $r = $sync->syncGroups('system:selftest');
    check('left the group: marked removed', Employee::find('E-0000000A00')->employment_status === 'removed'
        && collect($r['groups'])->firstWhere('group', 'MoFT-AllStaff')['counts']['removed'] === 1);
    $members[$G1][] = $user($A, 'Alice Group');
    $sync->syncGroups('system:selftest');
    check('back in the group: active again', Employee::find('E-0000000A00')->employment_status === 'active');

    // The directory-wide sync does not remove group members
    $directoryMembers = $members;
    $members = [$G1 => [], $G2 => []];
    config(['attendance.entra.sync_group_id' => null]);
    Http::fake(['*/users?*' => Http::response(['value' => []]), '*' => Http::response(['responses' => []])]);
    try {
        $sync->syncAll('system:selftest');
    } catch (Throwable $e) {
        // only the removal rule matters here
    }
    check('directory sync leaves group members alone', Employee::find('E-0000000A00')->employment_status === 'active');
    $members = $directoryMembers;

    // Pause, settings, detach
    [$st, $g] = call($hr, 'PUT', ['active' => false], 'update', $g2['id']);
    check('HR pauses their group', $st === 200 && $g['active'] === false);
    [$st] = call($hr, 'POST', [], 'sync', $g2['id']);
    check('paused group is not synced', $st === 409);
    [$st, $g] = call($admin, 'PUT', ['placement' => 'never', 'follow_managers' => false], 'update', $g1['id']);
    check('settings changed', $st === 200 && $g['placement'] === 'never' && $g['follow_managers'] === false);
    [$st] = call($admin, 'DELETE', [], 'destroy', $g1['id']);
    check('detach: nobody removed or moved', $st === 204 && Employee::find('E-0000000A00')->employment_status === 'active'
        && Employee::find('E-0000000A00')->department_id === $ministry->id && Employee::find('E-0000000A00')->entra_unit_group_id === null);
    check('audited', DB::table('audit_events')->whereIn('action', ['entra.group_attached', 'entra.group_synced', 'entra.group_detached', 'entra.added_from_group'])
        ->distinct()->count('action') === 4);

    // First Microsoft sign-in of a member before any sync
    EntraUnitGroup::create(['department_id' => $ministry->id, 'group_id' => $G1, 'display_name' => 'MoFT-AllStaff', 'add_members' => true,
        'placement' => 'unplaced', 'follow_managers' => false, 'active' => true, 'created_by' => 'test']);
    $x = $sync->addFromGroupsOnSignIn($user($X, 'Xavier Signin'));
    check('member signing in first is added', $x && $x->employee_id === 'E-0000000E00' && $x->department_id === $ministry->id);
    check('non-member signing in is not added', $sync->addFromGroupsOnSignIn($user('0000000f-0000-0000-0000-00000000000f', 'Not Member')) === null);
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All Entra group checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
