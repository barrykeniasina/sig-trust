<?php
// Application access self-test on the real database: settings, comparison, monitoring and a failed
// read. Run inside the attendance-api container:
// docker exec -i <api> php < scripts/attendance/application-access-selftest.php
// Entra's answers are made up and everything is rolled back.

use App\Models\User;
use App\Services\Identity\ApplicationAccess;
use App\Services\Identity\EntraException;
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

$tenant = 'dddddddd-0000-4000-8000-000000000001';
$group = 'dddddddd-0000-4000-8000-000000000002';
$oid = fn (int $n) => sprintf('dddddddd-0000-4000-8000-0000000001%02d', $n);
config(['reporting.tenant_id' => $tenant, 'reporting.client_id' => $tenant, 'reporting.client_secret' => 'selftest']);
$people = [1, 2];
$status = 200;
Http::fake(function ($request) use (&$people, &$status, $group, $oid) {
    if (str_contains($request->url(), '/oauth2/')) {
        return Http::response(['access_token' => 'selftest']);
    }
    if (! str_contains($request->url(), '/members')) {
        return Http::response(['id' => preg_match('#/groups/([0-9a-f-]{36})#', $request->url(), $m) ? $m[1] : $group, 'displayName' => 'Selftest group', 'securityEnabled' => true, 'onPremisesSyncEnabled' => true]);
    }

    return Http::response(['value' => array_map(fn ($n) => ['@odata.type' => '#microsoft.graph.user', 'id' => $oid($n),
        'displayName' => 'Selftest '.$n, 'mail' => null, 'accountEnabled' => true], $people)], $status);
});

DB::beginTransaction();
try {
    DB::table('application_access')->delete();
    $unit = DB::table('departments')->insertGetId(['name' => 'Selftest ministry', 'kind' => 'ministry', 'active' => 1]);
    $two = DB::table('departments')->insertGetId(['name' => 'Selftest second ministry', 'kind' => 'ministry', 'active' => 1]);
    $user = fn (string $name, string $role, ?string $employee) => User::create(['username' => 'selftest.'.$name, 'display_name' => 'Selftest '.$name,
        'password' => bin2hex(random_bytes(12)), 'role' => $role, 'employee_id' => $employee, 'active' => true, 'auth_source' => 'local'])->fresh();
    $admin = $user('admin', 'super_admin', null);
    foreach ([1, 3] as $n) {
        DB::table('employees')->insert(['employee_id' => 'ST-'.$n, 'display_name' => 'Selftest '.$n, 'department_id' => $unit, 'employment_status' => 'active',
            'hr_reference' => 'ST-'.$n, 'updated_at' => now()]);
        DB::table('directory_links')->insert(['tenant_id' => $tenant, 'object_id' => $oid($n), 'employee_id' => 'ST-'.$n, 'approval_reference' => 'SELFTEST',
            'created_by' => $admin->id, 'created_at' => now()]);
    }
    $member = $user('member', 'officer', 'ST-1');
    $other = $user('other', 'officer', 'ST-3');
    $access = app(ApplicationAccess::class);
    $data = ['group_id' => $group, 'mode' => 'monitor', 'interval_minutes' => 15, 'max_age_hours' => 24, 'reference' => 'SELFTEST-1'];
    $id = $access->add($data + ['unit_id' => (int) $unit], $admin);
    $access->setEmergency($admin->id, 'SELFTEST-1', $admin);
    $now = fn () => $access->group($id);
    $row = $now();
    check('the settings are saved with the name from Entra', $row->group_name === 'Selftest group' && (int) $row->revision === 1);
    check('names are not stored in the clear', ! str_contains($row->snapshot, 'Selftest'));
    try {
        $access->save($id, $data + ['revision' => 9], $admin);
        check('an older copy of the page is refused', false);
    } catch (EntraException $e) {
        check('an older copy of the page is refused', $e->reason === 'CHANGED_MEANWHILE');
    }
    try {
        $access->add($data + ['unit_id' => null], $admin);
        check('a group serves one ministry only', false);
    } catch (EntraException $e) {
        check('a group serves one ministry only', $e->reason === 'GROUP_IN_USE');
    }
    foreach (['one group per ministry' => ['unit_id' => $unit, 'group_id' => $oid(90)], 'one whole-of-government group' => ['unit_id' => null, 'group_id' => $oid(91)]] as $name => $copy) {
        $values = $copy + array_diff_key((array) $row, ['id' => 1]);
        try {
            DB::table('application_access')->insert($values);
            DB::table('application_access')->insert(['group_id' => $oid(92)] + $values);
            check('the database itself allows '.$name, false);
        } catch (Illuminate\Database\UniqueConstraintViolationException) {
            check('the database itself allows '.$name, true);
        }
    }
    DB::table('application_access')->where('id', '<>', $id)->delete();
    $c = $access->compare($row);
    check('the comparison finds who is ready and who is not', count($c['members']) === 2 && $c['members'][0]['login'] === 'selftest.member'
        && $c['members'][1]['issues'] === ['no_employee'], json_encode(array_column($c['members'], 'issues')));
    check('it lists the account outside the group', collect($c['outside'])->contains(fn ($o) => $o['username'] === 'selftest.other' && $o['reason'] === 'NOT_MEMBER'));
    $seen = function (User $u) use ($access) {
        $access->observe($u, 'password');

        return DB::table('access_checks')->where('user_id', $u->id)->orderByDesc('id')->value('reason');
    };
    check('sign-ins are recorded with the right reason', [$seen($member), $seen($other), $seen($admin)] === ['MEMBER', 'NOT_MEMBER', 'EMERGENCY']);
    $status = 503;
    check('a failed read removes nobody', $access->sync($id, 'selftest') === 'GRAPH_UNAVAILABLE' && count($access->compare($now())['members']) === 2);
    $status = 200;
    $people = [];
    check('an emptied group removes nobody', $access->sync($id, 'selftest') === 'GROUP_EMPTY' && count($access->compare($now())['members']) === 2);
    $people = [2];
    check('a complete read shows the removal', $access->sync($id, 'selftest') === null && $seen($member) === 'REMOVED');
    DB::table('access_checks')->insert(['user_id' => $member->id, 'username' => 'selftest.old', 'method' => 'password', 'outcome' => 'allowed', 'reason' => 'MEMBER',
        'created_at' => now()->subDays(91)->format('Y-m-d H:i:s.v')]);
    DB::table('application_access')->where('id', '<>', $id)->update(['mode' => 'off']);
    $access->syncDue();
    check('records older than 90 days are deleted', DB::table('access_checks')->where('username', 'selftest.old')->doesntExist());
    $access->add(['unit_id' => (int) $two, 'group_id' => $oid(80)] + $data, $admin);
    DB::table('employees')->where('employee_id', 'ST-1')->update(['department_id' => $two]);
    $people = [1, 2];
    $access->sync($id, 'selftest');
    check('after a move, the old ministry\'s group is not enough', $seen($member) === 'OTHER_MINISTRY');
    check('no employee or account was changed', User::find($member->id)->active && DB::table('employees')->where('employee_id', 'ST-1')->value('employment_status') === 'active');
} finally {
    DB::rollBack();
}
echo $failures ? "$failures checks failed\n" : "All application access checks passed\n";
exit($failures ? 1 : 0);
