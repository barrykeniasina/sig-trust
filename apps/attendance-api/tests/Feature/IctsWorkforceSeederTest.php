<?php

namespace Tests\Feature;

use App\Services\Workflow\Workflows;
use Database\Seeders\IctsWorkforceSeeder as Setup;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\WorkforceTables;

class IctsWorkforceSeederTest extends TestCase
{
    use WorkforceTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => str_repeat('a', 32), 'attendance.timezone' => 'Pacific/Guadalcanal', 'reporting.tenant_id' => '11111111-1111-4111-8111-111111111111']);
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT UNIQUE, kind TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, display_name TEXT, email TEXT, department_id INTEGER, source TEXT, entra_unit_group_id INTEGER,
            employment_status TEXT, status_hold TEXT, supervisor_id TEXT, supervisor_source TEXT, updated_at TEXT, created_at TEXT)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, role TEXT, employee_id TEXT, department_id INTEGER, active INTEGER, deleted_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE sessions(id TEXT, user_id INTEGER)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE settings(key TEXT PRIMARY KEY, value TEXT, updated_by TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE leave_types(id INTEGER PRIMARY KEY, code TEXT, name TEXT, active INTEGER)');
        DB::statement('CREATE TABLE directory_group_approvals(tenant TEXT, group_id TEXT, unit_id INTEGER)');
        DB::statement('CREATE TABLE application_access(id INTEGER PRIMARY KEY, tenant_id TEXT, group_id TEXT, group_name TEXT, unit_id INTEGER, mode TEXT, interval_minutes INTEGER,
            max_age_hours INTEGER, revision INTEGER, reference TEXT, changed_by INTEGER, changed_at TEXT)');
        $this->permissions();
        $this->role('officer', 'own', ['self_service' => 'CR', 'my_leave' => 'CR']);
        $this->role('advisor', 'own', ['self_service' => 'CR']);
        foreach (['2026_12_25_000050_reporting_groups', '2026_12_25_000080_workflows', '2026_12_26_000160_workflow_starts_after'] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }
        DB::table('leave_types')->insert(['id' => 1, 'code' => 'annual', 'name' => 'Annual leave', 'active' => 1]);
        DB::table('departments')->insert([['id' => 1, 'name' => Setup::MINISTRY, 'kind' => 'ministry', 'parent_id' => null, 'active' => 1],
            ['id' => 2, 'name' => Setup::ICTS, 'kind' => 'division', 'parent_id' => 1, 'active' => 1],
            ['id' => 3, 'name' => 'Information Systems', 'kind' => 'unit', 'parent_id' => 2, 'active' => 1],
            ['id' => 4, 'name' => 'Customs', 'kind' => 'division', 'parent_id' => 1, 'active' => 1]]);
        DB::table('users')->insert(['id' => 1, 'username' => 'admin', 'role' => 'super_admin', 'active' => 1]);
        // Numbers unlike the local ones: people are found by email.
        foreach (Setup::STAFF as $i => [$name, $mail]) {
            DB::table('employees')->insert(['employee_id' => 'U'.$i, 'display_name' => $name, 'email' => strtoupper($mail).'@sig.gov.sb', 'department_id' => 2,
                'source' => 'manual', 'employment_status' => 'active']);
        }
    }

    private function id(string $mail): string
    {
        return (string) DB::table('employees')->whereRaw('LOWER(email) = ?', [$mail.'@sig.gov.sb'])->value('employee_id');
    }

    private function counts(): array
    {
        return array_map(fn ($t) => DB::table($t)->count(), ['departments', 'unit_modules', 'reporting_groups', 'directory_group_approvals', 'application_access',
            'roles', 'approval_parties', 'approval_party_members', 'approval_routes', 'approval_route_steps', 'employees', 'users', 'audit_events']);
    }

    public function test_preview_saves_nothing_then_it_applies_once(): void
    {
        DB::table('users')->insert([['id' => 2, 'username' => 'dair', 'role' => 'officer', 'employee_id' => $this->id('dair'), 'active' => 1],
            ['id' => 3, 'username' => 'lewis.herbertson@rsipf.gov.sb', 'role' => 'hr', 'employee_id' => null, 'active' => 1]]);
        $before = $this->counts();
        $preview = (new Setup)->run(true);
        $this->assertTrue($preview['preview']);
        $this->assertSame($before, $this->counts());
        $this->assertDatabaseHas('departments', ['id' => 3, 'name' => 'Information Systems']);

        $done = (new Setup)->run(false);
        $this->assertSame($preview['added'], $done['added']);
        $this->assertDatabaseHas('departments', ['id' => 3, 'name' => 'IS Team', 'parent_id' => 2]);
        $this->assertSame(count(Setup::STAFF), DB::table('employees')->count()); // nobody invented
        $team = DB::table('departments')->where('name', 'Infrastructure Team')->value('id');
        $this->assertDatabaseHas('employees', ['employee_id' => $this->id('fleketo'), 'department_id' => $team, 'supervisor_id' => $this->id('ctuzakana')]);
        $this->assertDatabaseHas('employees', ['employee_id' => $this->id('serehiru'), 'department_id' => 2, 'supervisor_id' => null]);
        $this->assertSame([1, 2], DB::table('reporting_groups')->orderBy('unit_id')->pluck('unit_id')->map(fn ($v) => (int) $v)->all());
        $this->assertDatabaseHas('application_access', ['group_name' => 'GrpSIGWorkforce', 'unit_id' => 1, 'mode' => 'monitor']);
        $this->assertDatabaseHas('users', ['id' => 2, 'role' => 'advisor']);
        $this->assertDatabaseHas('users', ['id' => 3, 'role' => 'hr']); // chosen on screen: reported, not changed
        $this->assertDatabaseHas('users', ['id' => 1, 'username' => 'admin']);
        $this->assertDatabaseHas('approval_routes', ['unit_id' => 2, 'status' => 'draft']); // a person publishes
        $this->assertSame(['recommend', 'approve', 'complete'], DB::table('approval_route_steps')->orderBy('position')->pluck('action')->all());
        $this->assertSame(0, DB::table('audit_events')->where('actor', 'user:admin')->count());

        $after = $this->counts();
        $this->assertSame([], (new Setup)->run(false)['added']);
        $this->assertSame($after, $this->counts());
    }

    public function test_choices_made_on_screen_are_kept_and_missing_staff_are_reported(): void
    {
        DB::table('employees')->where('employee_id', $this->id('mgalo'))->update(['department_id' => 4]);
        DB::table('employees')->where('employee_id', $this->id('abale'))->update(['supervisor_id' => $this->id('serehiru')]);
        DB::table('employees')->where('employee_id', $this->id('chivae'))->delete();
        DB::table('unit_modules')->insert(['unit_id' => 1, 'module' => 'directory', 'enabled' => false, 'reference' => 'NO', 'changed_at' => now()]);
        DB::table('application_access')->insert(['unit_id' => 1, 'group_id' => 'other', 'mode' => 'off']);
        $result = (new Setup)->run(false);
        $text = implode("\n", $result['left']);
        foreach (['Mark Apai Galo is placed in another unit', 'Alex Bale has a different supervisor', 'Module directory is switched off', 'Application access', 'Cornell Hivae'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertDatabaseHas('employees', ['display_name' => 'Mark Apai Galo', 'department_id' => 4]);
        $this->assertDatabaseHas('employees', ['display_name' => 'Alex Bale', 'supervisor_id' => $this->id('serehiru')]);
        $this->assertDatabaseHas('unit_modules', ['unit_id' => 1, 'enabled' => false]);
        $this->assertDatabaseHas('application_access', ['group_id' => 'other']);
        // A membership ended later is not opened again.
        $row = DB::table('approval_party_members')->where('employee_id', $this->id('ctuitupu'))->value('id');
        DB::table('approval_party_members')->where('id', $row)->update(['ends_on' => '2020-01-01']);
        (new Setup)->run(false);
        $this->assertSame(1, DB::table('approval_party_members')->where('employee_id', $this->id('ctuitupu'))->count());
    }

    public function test_without_the_organisation_nothing_happens(): void
    {
        DB::table('departments')->where('id', 2)->update(['parent_id' => 4]);
        $before = $this->counts();
        $this->assertNotNull((new Setup)->run(false)['error']);
        $this->assertSame($before, $this->counts());
        $this->assertFalse(app(Workflows::class)->secondPerson());
    }
}
