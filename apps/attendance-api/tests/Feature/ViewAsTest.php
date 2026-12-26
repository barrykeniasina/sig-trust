<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\WorkforceTables;

/** Ministry 1 has division 2 with unit 3; ministry 9 is another one. */
class ViewAsTest extends TestCase
{
    use WorkforceTables;

    private const URL = '/attendance/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => str_repeat('a', 32), 'attendance.timezone' => 'Pacific/Guadalcanal']);
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, kind TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, display_name TEXT, department_id INTEGER, employment_status TEXT, supervisor_id TEXT)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, role TEXT, employee_id TEXT, department_id INTEGER, active INTEGER, auth_source TEXT)');
        DB::statement('CREATE TABLE sites(id INTEGER PRIMARY KEY, name TEXT, active INTEGER, deleted_at TEXT)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE directory_group_approvals(tenant TEXT, group_id TEXT, unit_id INTEGER)');
        DB::statement('CREATE TABLE approval_tasks(id INTEGER PRIMARY KEY, status TEXT, assigned_to TEXT)');
        DB::statement('CREATE TABLE approval_parties(id INTEGER PRIMARY KEY, active INTEGER)');
        DB::statement('CREATE TABLE approval_party_members(party_id INTEGER, employee_id TEXT, starts_on TEXT, ends_on TEXT)');
        $this->permissions();
        $this->role('hr', 'organisation', ['self_service' => 'CR', 'my_leave' => 'CR', 'reports' => 'R', 'people' => 'CRUD']);
        $this->role('officer', 'own', ['self_service' => 'CR']);
        DB::table('departments')->insert([['id' => 1, 'name' => 'Finance', 'kind' => 'ministry', 'parent_id' => null, 'active' => 1],
            ['id' => 2, 'name' => 'ICT', 'kind' => 'division', 'parent_id' => 1, 'active' => 1], ['id' => 3, 'name' => 'IS Team', 'kind' => 'unit', 'parent_id' => 2, 'active' => 1],
            ['id' => 9, 'name' => 'Health', 'kind' => 'ministry', 'parent_id' => null, 'active' => 1]]);
        foreach (['F' => 1, 'I' => 2, 'S' => 3, 'H' => 9] as $id => $unit) {
            DB::table('employees')->insert(['employee_id' => $id, 'display_name' => $id, 'department_id' => $unit, 'employment_status' => 'active']);
        }
        DB::table('users')->insert([['id' => 1, 'username' => 'admin', 'display_name' => 'Admin', 'role' => 'super_admin', 'employee_id' => 'F', 'department_id' => null, 'active' => 1],
            ['id' => 2, 'username' => 'hr', 'display_name' => 'HR', 'role' => 'hr', 'employee_id' => 'I', 'department_id' => 2, 'active' => 1]]);
    }

    private function sees(): array
    {
        return array_column($this->getJson(self::URL.'/reference')->assertOk()->json('employees'), 'employee_id');
    }

    public function test_the_administrator_sees_what_the_role_sees_and_changes_nothing(): void
    {
        $this->actingAs(User::find(1));
        $this->assertSame(['F', 'H', 'I', 'S'], $this->sees());
        $this->assertSame(['hr'], array_column($this->getJson(self::URL.'/view-as')->assertOk()->json('roles'), 'code'));

        foreach ([[1, ['F', 'I', 'S'], 'Finance'], [2, ['I', 'S'], 'Finance › ICT'], [3, ['S'], 'Finance › ICT › IS Team'], [9, ['H'], 'Health']] as [$unit, $people, $path]) {
            $this->postJson(self::URL.'/view-as', ['role' => 'hr', 'unit_id' => $unit])->assertNoContent();
            $this->assertSame($people, $this->sees());
            $me = $this->getJson(self::URL.'/me')->assertOk()->assertJsonPath('user.role', 'hr')->assertJsonPath('user.viewing', $path)
                ->assertJsonPath('user.employee_id', null)->json('user.permissions');
            $this->assertSame(['people', 'reports'], collect($me)->keys()->sort()->values()->all()); // no pages of their own
        }
        // Pages of the Administrator are closed, and nothing can be changed.
        $this->getJson(self::URL.'/modules')->assertForbidden();
        $this->postJson(self::URL.'/people', [])->assertForbidden()->assertJsonPath('error', 'VIEW_ONLY');
        $this->putJson(self::URL.'/modules', [])->assertForbidden()->assertJsonPath('error', 'VIEW_ONLY');
        $this->assertDatabaseHas('users', ['id' => 1, 'role' => 'super_admin', 'department_id' => null, 'employee_id' => 'F']);

        $this->deleteJson(self::URL.'/view-as')->assertNoContent();
        $this->getJson(self::URL.'/me')->assertJsonPath('user.role', 'super_admin')->assertJsonPath('user.viewing', null);
        $this->assertSame(['F', 'H', 'I', 'S'], $this->sees());
        $this->assertSame(4, DB::table('audit_events')->where(['action' => 'view_as.started', 'actor' => 'user:admin'])->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'view_as.ended']);
    }

    public function test_only_the_administrator_and_only_organisation_roles(): void
    {
        $this->actingAs(User::find(2));
        $this->getJson(self::URL.'/view-as')->assertForbidden();
        $this->postJson(self::URL.'/view-as', ['role' => 'hr', 'unit_id' => 1])->assertForbidden();
        // A choice in the session of someone else, or of an account that lost the role, is dropped.
        $this->withSession(['view_as' => ['role' => 'hr', 'unit_id' => 9, 'user_id' => 2]]);
        $this->assertSame(['I', 'S'], $this->sees());

        $this->actingAs(User::find(1));
        foreach ([['role' => 'super_admin', 'unit_id' => 1], ['role' => 'officer', 'unit_id' => 1], ['role' => 'hr', 'unit_id' => 77]] as $bad) {
            $this->postJson(self::URL.'/view-as', $bad)->assertUnprocessable();
        }
        $this->withSession(['view_as' => ['role' => 'hr', 'unit_id' => 9, 'user_id' => 2]]);
        $this->getJson(self::URL.'/me')->assertJsonPath('user.role', 'super_admin');
    }

    public function test_a_view_is_never_saved(): void
    {
        $this->expectException(\LogicException::class);
        User::find(1)->viewingAs('hr', 2)->update(['display_name' => 'x']);
    }
}
