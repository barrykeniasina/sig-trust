<?php
// Workflows self-test: publishing, offices, routing and decisions on the real database. Run inside
// the attendance-api container: docker exec -i <api> php < scripts/attendance/workflows-selftest.php.
// Everything is rolled back; no email is sent and Microsoft is not called.

use App\Http\Controllers\Api\ModuleController;
use App\Http\Controllers\Api\WorkflowController;
use App\Models\User;
use App\Services\Workflow\Approvals;
use App\Services\Workflow\WorkflowException;
use App\Services\Workflow\Workflows;
use App\Support\Audit;
use Illuminate\Database\QueryException;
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
function call(string $action, User $user, array $body = [], array $params = [], string $method = 'POST'): array
{
    $request = Request::create('/', $method, $body);
    app()->instance('request', $request); // this sets Laravel's own user resolver, so ours comes after
    $request->setUserResolver(fn () => $user);
    try {
        $response = app()->call([app(WorkflowController::class), $action], ['request' => $request] + $params);

        return [$response->getStatusCode(), json_decode($response->getContent() ?: '[]', true) ?? []];
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return [$e->getStatusCode(), []];
    } catch (Illuminate\Validation\ValidationException $e) {
        return [422, $e->errors()];
    }
}
function refused(string $reason, callable $do): bool
{
    try {
        $do();
    } catch (WorkflowException $e) {
        return $e->reason === $reason;
    }

    return false;
}

DB::beginTransaction();
try {
    config(['attendance.mail.driver' => 'off']);
    $today = now(config('attendance.timezone'))->toDateString();
    $unit = DB::table('departments')->insertGetId(['name' => 'Selftest ministry', 'kind' => 'ministry', 'active' => 1]);
    $below = DB::table('departments')->insertGetId(['name' => 'Selftest division', 'kind' => 'division', 'parent_id' => $unit, 'active' => 1]);
    $make = function (string $name, string $role, ?string $boss = null, bool $staff = true) use ($below) {
        $id = strtoupper('ST-'.$name);
        if ($staff) {
            DB::table('employees')->insert(['employee_id' => $id, 'display_name' => 'Selftest '.$name, 'department_id' => $below,
                'employment_status' => 'active', 'supervisor_id' => $boss, 'hr_reference' => $id, 'updated_at' => now()]);
        }

        return User::create(['username' => 'selftest.'.$name, 'display_name' => 'Selftest '.$name, 'password' => bin2hex(random_bytes(12)),
            'role' => $role, 'employee_id' => $staff ? $id : null, 'department_id' => $staff ? $below : null, 'active' => true, 'auth_source' => 'local'])->fresh();
    };
    $admin = $make('admin', 'super_admin', null, false);
    $director = $make('director', 'officer');
    $manager = $make('manager', 'officer', 'ST-DIRECTOR');
    $officer = $make('officer', 'officer', 'ST-MANAGER');
    $one = $make('one', 'officer', 'ST-DIRECTOR');
    $two = $make('two', 'officer', 'ST-DIRECTOR');

    check('the Administrator role has the permission', $admin->may('workflows', 'create') && $admin->may('workflows', 'update'));
    // The live setting may be on, and roles made on screen may have the permission. Neither is under test here.
    DB::table('settings')->where('key', 'workflow.second_person')->delete();
    check('no other default role has it', DB::table('role_permissions as p')->join('roles as r', 'r.id', '=', 'p.role_id')->where('p.module', 'workflows')->where('r.code', '<>', 'super_admin')->whereIn('r.code', array_keys(\App\Support\Modules::DEFAULT_ROLES))->doesntExist());
    check('no draft while the module is off', call('draft', $admin, ['type' => 'leave', 'unit_id' => $unit])[0] === 422);
    $request = Request::create('/', 'PUT', ['unit_id' => $unit, 'module' => 'workflow', 'enabled' => true, 'reference' => 'SELFTEST-1']);
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $admin);
    check('the module is switched on', app(ModuleController::class)->update($request)->getStatusCode() === 204);

    $party = fn (string $kind, string $name) => call('storeParty', $admin, ['unit_id' => $unit, 'kind' => $kind, 'name' => $name]);
    [$s1, $office] = $party('office', 'Selftest Director');
    [$s2, $team] = $party('team', 'Selftest Corporate Services');
    check('an office and a team are recorded', $s1 === 201 && $s2 === 201, "HTTP $s1, $s2");
    [$status, $draft] = call('draft', $admin, ['type' => 'leave', 'unit_id' => $unit]);
    check('a draft is created', $status === 201, "HTTP $status");
    $id = (int) $draft['id'];
    $step = fn ($name, $who, $action, $party = null) => ['name' => $name, 'who' => $who, 'action' => $action, 'party_id' => $party, 'leave_type_id' => null, 'remind_days' => 2];
    $steps = [$step('Manager', 'direct_manager', 'recommend'), $step('Director', 'office', 'approve', $office['id']), $step('Records', 'team', 'complete', $team['id'])];
    check('its steps are saved', call('save', $admin, ['revision' => 1, 'steps' => $steps], ['id' => $id], 'PUT')[0] === 204);
    $publish = fn () => call('publish', $admin, ['revision' => 2, 'reference' => 'SELFTEST-2'], ['id' => $id])[0];
    check('it cannot be published while the office is empty', $publish() === 422);
    foreach ([[$office, 'DIRECTOR'], [$team, 'ONE'], [$team, 'TWO']] as [$p, $who]) {
        $status = call('addMember', $admin, ['employee_id' => 'ST-'.$who, 'starts_on' => $today, 'reference' => 'SELFTEST-3'], ['id' => (int) $p['id']])[0];
        check("$who is recorded", $status === 204, "HTTP $status");
    }
    check('it is published by the Administrator who drafted it', ($status = $publish()) === 204, "HTTP $status");
    check('a published version cannot be edited', call('save', $admin, ['revision' => 2, 'steps' => $steps], ['id' => $id], 'PUT')[0] === 409);
    check('the division below uses it', (int) app(Workflows::class)->for('leave', (int) $below)?->id === $id);
    check('a new version can be drafted beside it', call('draft', $admin, ['type' => 'leave', 'unit_id' => $unit])[0] === 201);
    check('a second draft is refused', call('draft', $admin, ['type' => 'leave', 'unit_id' => $unit])[0] === 409);
    try {
        DB::table('approval_routes')->insert(array_diff_key((array) DB::table('approval_routes')->find($id), ['id' => 1]));
        $dup = false;
    } catch (QueryException) {
        $dup = true;
    }
    check('the database itself allows one published version per unit', $dup);
    [$status, $try] = call('try', $admin, ['employee_id' => 'ST-OFFICER'], ['id' => $id]);
    check('Try it names the right people', $status === 200 && ($try['steps'][0]['people'] ?? null) === ['Selftest manager'] && ($try['steps'][2]['count'] ?? 0) === 2, "HTTP $status");
    [$status, $page] = call('index', $admin, [], [], 'GET');
    check('the page lists it', $status === 200 && collect($page['workflows'])->contains(fn ($w) => $w['id'] === $id && $w['status'] === 'published' && count($w['steps']) === 3), "HTTP $status");
    if (getenv('WORKFLOWS_JSON')) {
        file_put_contents(getenv('WORKFLOWS_JSON'), json_encode(['page' => $page, 'try' => $try]));
    }

    $a = app(Approvals::class);
    $start = fn (User $u, int $subject) => $a->start('leave', ['subject_id' => $subject, 'unit_id' => (int) $below, 'applicant_id' => $u->employee_id,
        'leave_type_id' => null, 'title' => 'Selftest leave', 'link' => '/leave'], $u);
    $open = fn (int $r) => (int) $a->tasks($a->request($r))->firstWhere('status', 'open')->id;
    $r = $start($officer, 900001);
    check('the Director cannot take the manager\'s step', refused('FORBIDDEN', fn () => $a->decide($director, $open($r), 'approve', null)));
    check('nobody decides their own request', refused('SELF', fn () => $a->decide($officer, $open($r), 'approve', null)));
    check('the Administrator cannot decide for others', refused('FORBIDDEN', fn () => $a->decide($admin, $open($r), 'approve', null)));
    $a->decide($manager, $open($r), 'approve', null);
    $a->decide($director, $open($r), 'approve', null);
    $last = $open($r);
    check('one team member finishes it', $a->decide($one, $last, 'approve', null) === 'approved');
    check('the second is told it is done', refused('ALREADY_DECIDED', fn () => $a->decide($two, $last, 'approve', null)));
    $r2 = $start($one, 900002);
    $a->decide($director, $open($r2), 'approve', null);
    check('a team member cannot complete their own', refused('SELF', fn () => $a->decide($one, $open($r2), 'approve', null)));
    $r3 = $start($director, 900003);
    check('a request with nobody to decide goes to review', (bool) $a->tasks($a->request($r3))->firstWhere('status', 'open')->needs_review);
    check('time decides nothing', is_array($a->sweep()) && $a->request($r2)->status === 'in_progress');
    // Check mode: the leave request keeps its present approval, and the page shows who the workflow would have asked.
    config(['attendance.leave_workflow' => 'check']);
    $leave = \App\Models\LeaveRequest::create(['employee_id' => 'ST-OFFICER', 'leave_type_id' => DB::table('leave_types')->where('code', 'annual')->value('id'),
        'start_date' => $today, 'end_date' => $today, 'days' => 1, 'status' => 'pending_supervisor', 'requested_by' => $officer->id]);
    $service = app(\App\Services\Leave\LeaveWorkflow::class);
    $person = \App\Models\Employee::find('ST-OFFICER');
    check('check mode does not start the workflow', ! $service->start($leave, $person, $officer) && ! $service->route($leave));
    $service->check($leave, $person, $officer, ['Selftest manager']);
    [$status, $page] = call('index', $admin, [], [], 'GET');
    $row = collect($page['checks'] ?? [])->firstWhere('id', $leave->id);
    check('check mode shows who it would have asked', $status === 200 && $page['leave_mode'] === 'check' && $row && ! $row['unresolved']
        && $row['asked'] === ['Selftest manager'] && array_column($row['steps'], 'count') === [1, 1, 2], "HTTP $status");
    check('decisions are in the audit trail', DB::table('audit_events')->where('action', 'approval.approve')->whereIn('object_ref', ["approval:$r", "approval:$r2"])
        ->whereIn('actor', array_map(Audit::actorFor(...), [$manager, $director, $one]))->count() === 4);
} finally {
    DB::rollBack();
}
echo $failures ? "$failures checks failed\n" : "All workflow checks passed\n";
exit($failures ? 1 : 0);
