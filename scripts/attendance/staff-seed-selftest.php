<?php
// Add employee needs a work email; the SIG ICT Services staff list (SigIctsStaffSeeder): self-test,
// run inside the attendance-api container (docker exec -i <api> php < scripts/attendance/staff-seed-selftest.php).
// Database changes are rolled back.

use App\Http\Controllers\Api\PeopleController;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\SigIctsStaffSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! class_exists(SigIctsStaffSeeder::class)) {
    require '/var/www/html/database/seeders/SigIctsStaffSeeder.php'; // a development image built before it
}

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
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return [$e->getStatusCode(), []];
    }

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
}

DB::beginTransaction();
try {
    $icts = Department::where('name', SigIctsStaffSeeder::UNIT)->first()
        ?? Department::create(['name' => SigIctsStaffSeeder::UNIT, 'kind' => 'division', 'active' => true]);
    $other = Department::create(['name' => 'Seed Test Unit', 'kind' => 'ministry', 'active' => true]);
    app(App\Services\Organisation\OrgStructure::class)->forget();
    $emails = array_map(fn ($s) => strtolower($s[1]), SigIctsStaffSeeder::STAFF);
    $before = Employee::whereIn(DB::raw('LOWER(email)'), $emails)->count();

    // Someone on the list is already a staff record elsewhere, with the email in other letters.
    $taken = Employee::whereRaw('LOWER(email) = ?', ['fkabolo@sig.gov.sb'])->exists();
    if (! $taken) {
        Employee::create(['employee_id' => 'SIG-SEED-X', 'hr_reference' => 'SIG-SEED-X', 'display_name' => 'Faynold Kabolo',
            'email' => 'FKabolo@SIG.gov.sb', 'department_id' => $other->id, 'employment_status' => 'active', 'source' => 'manual']);
        $before++;
    }

    // Some may be there already, as on a server where the list was used.
    $numbered = fn () => Employee::where('employee_id', 'like', 'ICTS-%')->whereIn(DB::raw('LOWER(email)'), $emails)->count();
    $had = $numbered();
    $icts->update(['active' => false]);
    $audits = fn () => DB::table('audit_events')->where('action', 'employee.created')->where('actor', 'system:seed')->count();
    $auditsBefore = $audits();
    $r = (new SigIctsStaffSeeder)->run();
    check('unit missing or inactive: nothing added', $r['unit_missing'] && $numbered() === $had);
    $icts->update(['active' => true]);

    $r = (new SigIctsStaffSeeder)->run();
    $count = count(SigIctsStaffSeeder::STAFF);
    check("$count people on the list", $count === 34);
    check('added everyone not there yet', count($r['added']) === $count - $before && count($r['already']) === $before, count($r['added']).' + '.count($r['already']));
    $seeded = Employee::where('department_id', $icts->id)->whereIn(DB::raw('LOWER(email)'), $emails)->get();
    check('placed in '.SigIctsStaffSeeder::UNIT, $seeded->count() >= $count - $before);
    $judith = Employee::find('ICTS-JULUFAALU');
    check('number from the email name, name kept as written', $judith?->display_name === "Judith Ulufa'alu" && $judith?->hr_reference === 'ICTS-JULUFAALU');
    check('dotted email name kept', Employee::find('ICTS-NOBERT.PITU')?->email === 'nobert.pitu@sig.gov.sb');
    check('email stored in lower case', $seeded->every(fn ($e) => $e->email === strtolower($e->email)));
    check('HR-entered (email matching and HR edits apply), active', $seeded->every(fn ($e) => $e->source === 'manual' && $e->employment_status === 'active'));
    check('existing record left where it was, not duplicated', Employee::whereRaw('LOWER(email) = ?', ['fkabolo@sig.gov.sb'])->count() === 1
        && collect($r['already'])->contains(fn ($l) => str_starts_with($l, 'Faynold Kabolo: already')));
    check('audited', $audits() - $auditsBefore === count($r['added']));
    $again = (new SigIctsStaffSeeder)->run();
    check('run again: nothing added', $again['added'] === [] && count($again['already']) === $count);

    // Add employee on the People page: the work email is required.
    $hr = User::create(['username' => 'seed-hr', 'display_name' => 'HR', 'role' => 'hr', 'department_id' => $other->id, 'active' => true, 'password' => null]);
    $people = app(PeopleController::class);
    $form = ['employee_id' => 'SIG-SEED-NEW', 'display_name' => 'New Person', 'department_id' => $other->id];
    [$status, $body] = call($hr, $people, 'store', $form);
    check('Add employee without email refused', $status === 422 && isset($body['errors']['email']), "$status ".json_encode($body));
    [$status, $body] = call($hr, $people, 'store', $form + ['email' => '']);
    check('empty email refused', $status === 422 && isset($body['errors']['email']), (string) $status);
    [$status, $body] = call($hr, $people, 'store', $form + ['email' => 'not-an-email']);
    check('invalid email refused', $status === 422 && isset($body['errors']['email']), (string) $status);
    [$status, $body] = call($hr, $people, 'store', $form + ['email' => 'JKuve@sig.gov.sb']);
    check('email of another employee refused', $status === 422 && isset($body['errors']['email']), (string) $status);
    [$status, $body] = call($hr, $people, 'store', $form + ['email' => 'New.Person@SIG.gov.sb']);
    check('with email: added, email in lower case', $status === 201 && Employee::find('SIG-SEED-NEW')?->email === 'new.person@sig.gov.sb', "$status ".json_encode($body));
} finally {
    DB::rollBack();
}

echo $failures === 0 ? "All staff list checks passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
