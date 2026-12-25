<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DirectoryLinksTest extends TestCase
{
    use \Tests\WorkforceTables;

    private \Illuminate\Http\Client\ResponseSequence $responses;
    private const URL = '/attendance/api/v1/org/employee-directory';
    private const OID = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const OTHER = 'aaaaaaaa-0000-4000-8000-000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, display_name TEXT, department_id INTEGER,
            employment_status TEXT, email TEXT, status_hold TEXT, entra_object_id TEXT, position_title TEXT,
            supervisor_id TEXT, supervisor_source TEXT)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, role TEXT, employee_id TEXT,
            active INTEGER, deleted_at TEXT, entra_object_id TEXT, department_id INTEGER, display_name TEXT, auth_source TEXT)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        (require database_path('migrations/2026_12_25_000030_create_directory_links.php'))->up();
        (require database_path("migrations/2026_12_25_000040_directory_reviews.php"))->up();
        DB::table('departments')->insert(['id' => 1, 'name' => 'SIG ICT Services Division (SIG-ICTS)', 'active' => 1]);
        DB::table('departments')->insert(['id' => 2, 'name' => 'Other', 'active' => 1]);
        foreach (['A', 'B', 'C', 'D', 'E'] as $key) {
            DB::table('employees')->insert(['employee_id' => $key, 'display_name' => 'Employee '.$key,
                'department_id' => $key === 'C' ? 2 : 1, 'employment_status' => 'active',
                'email' => strtolower($key).'@example.test', 'status_hold' => $key === 'B' ? 'deleted' : null]);
        }
        DB::table('users')->insert(['id' => 7, 'role' => 'super_admin', 'active' => true, 'username' => 'admin']);
        DB::table('users')->insert(['id' => 8, 'role' => 'officer', 'active' => true, 'username' => 'local', 'employee_id' => 'A']);
        DB::table('users')->insert(['id' => 9, 'role' => 'officer', 'active' => false, 'username' => 'held', 'employee_id' => 'D']);
        $this->actingAs(User::findOrFail(7));
        config(['app.key' => str_repeat('a', 32), 'reporting.enabled' => true, 'reporting.demo' => false,
            'reporting.legacy_icts_groups' => [self::OTHER], 'reporting.director' => null,
            'attendance.entra.tenant_id' => self::OTHER, 'attendance.entra.graph_url' => 'https://graph.example/v1.0']);
        (require database_path('migrations/2026_12_25_000050_reporting_groups.php'))->up();
        (require database_path('migrations/2026_12_25_000060_directory_group_approvals.php'))->up();
        $this->permissions();
        DB::table('reporting_groups')->insert(['id' => 1, 'tenant' => self::OTHER, 'group_id' => self::OTHER,
            'name' => 'Approved', 'unit_id' => 1, 'created_by' => 7, 'created_at' => now()]);
        config(['reporting.legacy_icts_groups' => []]);
        Http::preventStrayRequests();
        Cache::put('entra:app-token', 'fake');
        $this->responses = Http::fakeSequence()->push(['value' => [
            ['id' => self::OID, 'displayName' => 'Test', 'companyName' => ' Example  Agency ', 'mail' => 'A@example.test', 'accountEnabled' => true],
            ['id' => self::OTHER, 'displayName' => 'Other', 'companyName' => 'example agency', 'accountEnabled' => true],
        ]])->push(['responses' => [['id' => '0', 'status' => 404], ['id' => '1', 'status' => 404]]]);
        $this->assertNull(app(ReportingSnapshot::class)->refresh('test')['failure']);
        config(['attendance.entra.tenant_id' => null, 'reporting.tenant_id' => self::OTHER]);
    }

    private function review(): array
    {
        $response = $this->postJson(self::URL.'/matches', ['object_id' => self::OID])
            ->assertOk()->assertJsonCount(2, 'options')->assertJsonPath('options.0.employee', 'A')
            ->assertJsonPath('options.0.hints.0', 'Work email');
        $this->assertDatabaseCount('directory_links', 0);

        return ['object_id' => self::OID, 'employee_id' => 'A', 'user_id' => 8,
            'revision' => $response->json('options.0.revision'), 'approval_reference' => 'HR-123', 'confirmed' => true];
    }

    public function test_review_link_and_reversal_do_not_modify_login_or_employment(): void
    {
        $before = [DB::table('employees')->get(), DB::table('users')->get()];
        $data = $this->review();
        $this->postJson(self::URL.'/links', $data)->assertNoContent();
        $this->postJson(self::URL.'/links', $data)->assertUnprocessable();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('members.0.employeeNumber', 'A')
            ->assertJsonPath('members.0.account', 'active')->assertJsonPath('members.0.linkId', 1);
        $this->assertDatabaseHas('audit_events', ['action' => 'directory.linked']);
        $this->deleteJson(self::URL.'/links/1', $data)->assertNoContent();
        $this->assertDatabaseCount('directory_links', 0);
        $this->assertDatabaseHas('audit_events', ['action' => 'directory.unlinked']);
        $this->assertEquals($before, [DB::table('employees')->get(), DB::table('users')->get()]);
    }

    public function test_rejects_tampering_stale_scope_and_held_staff(): void
    {
        $data = $this->review();
        foreach (['confirmed' => false, 'user_id' => 7, 'employee_id' => 'C',
            'approval_reference' => '', 'object_id' => self::OTHER] as $field => $value) {
            $this->postJson(self::URL.'/links', [$field => $value] + $data)->assertUnprocessable();
        }
        DB::table('employees')->where('employee_id', 'A')->update(['status_hold' => 'disabled']);
        $this->postJson(self::URL.'/links', $data)->assertUnprocessable();
        $this->travel(34)->minutes();
        $this->postJson(self::URL.'/matches', ['object_id' => self::OID])->assertUnprocessable();
        $this->assertDatabaseCount('directory_links', 0);
    }

    public function test_officer_cannot_review_link_or_unlink(): void
    {
        $this->actingAs(User::findOrFail(8));
        $this->postJson(self::URL.'/matches')->assertForbidden();
        $this->postJson(self::URL.'/links')->assertForbidden();
        $this->deleteJson(self::URL.'/links/1')->assertForbidden();
    }

    public function test_review_rules_and_manager_changes_are_scoped_and_reversible(): void
    {
        $url = self::URL.'/reviews';
        $directory = $this->getJson(self::URL)->assertOk()->assertJsonMissingPath('members.0.company')->assertJsonMissingPath('members.0.department')
            ->assertJsonPath('units.0.ancestors.0', 1);
        $data = ['object_id' => self::OID, 'decision' => 'company', 'unit_id' => 1, 'manager_id' => null,
            'revision' => $directory->json('revision'), 'approval_reference' => 'HR-123', 'confirmed' => true];
        $this->actingAs(User::findOrFail(8))->postJson($url, $data)->assertForbidden();
        $this->actingAs(User::findOrFail(7))->postJson($url, $data)->assertUnprocessable();
        $data['revision'] = $this->getJson(self::URL)->assertJsonPath('members.0.unitId', 1)
            ->assertJsonPath('members.1.unitId', 1)->json('revision');
        $data['decision'] = 'placement';
        $data['unit_id'] = 99;
        $this->postJson($url, $data)->assertUnprocessable();
        $data['unit_id'] = 2;
        $this->postJson($url, $data)->assertUnprocessable(); // the module is off there
        $this->moduleOn(2);
        $this->postJson($url, $data)->assertNoContent();
        $this->postJson($url, $data)->assertUnprocessable();
        $data['revision'] = $this->getJson(self::URL)->assertJsonPath('members.0.unitId', 2)
            ->assertJsonPath('members.1.unitId', 1)->json('revision');
        $data['decision'] = 'manager';
        $data['unit_id'] = null;
        $data['manager_id'] = self::OID;
        $this->postJson($url, $data)->assertUnprocessable();
        $data['manager_id'] = self::OTHER;
        $this->postJson($url, $data)->assertNoContent();
        $data['revision'] = $this->getJson(self::URL)->assertJsonPath('members.0.manager', null)->json('revision');
        $data['object_id'] = self::OTHER;
        $data['manager_id'] = self::OID;
        $this->postJson($url, $data)->assertUnprocessable();
        $data['object_id'] = self::OID;
        $data['manager_id'] = null;
        $this->postJson($url, $data)->assertNoContent();
        $this->assertDatabaseCount('directory_reviews', 1);
        $this->assertDatabaseHas('audit_events', ['action' => 'directory.manager']);
        $this->assertDatabaseCount('directory_links', 0);
        $data['revision'] = $this->getJson(self::URL)->assertJsonPath('members.0.managerOverride', false)->json('revision');
        $data['decision'] = 'placement';
        $this->travel(35)->minutes();
        $this->postJson($url, $data)->assertUnprocessable();
    }

    private function group(int $id, string $oid, int $unit): void
    {
        DB::table('reporting_groups')->insert(['id' => $id, 'tenant' => self::OTHER, 'group_id' => $oid,
            'name' => 'Group '.$id, 'unit_id' => $unit, 'created_by' => 7, 'created_at' => now()]);
    }

    public function test_linking_needs_the_module_and_every_group_is_deduplicated(): void
    {
        config(['reporting.tenant_id' => null, 'attendance.entra.tenant_id' => self::OTHER]);
        DB::table('departments')->where('id', 2)->update(['parent_id' => 1]);
        DB::table('departments')->insert(['id' => 3, 'name' => 'Not switched on', 'active' => 1]);
        $groups = '/attendance/api/v1/org/reporting-groups';
        $chart = '/attendance/api/v1/org/reporting-lines';
        $a = self::OTHER;
        $b = 'cccccccc-0000-4000-8000-000000000002';
        $links = [['id' => $a, 'displayName' => 'Ministry'], ['id' => $b, 'displayName' => 'Unit']];
        $member = ['id' => self::OID, 'displayName' => 'Officer', 'accountEnabled' => true];
        $boss = ['id' => self::OTHER, 'displayName' => 'Supervisor', 'accountEnabled' => true];
        $none = ['responses' => [['id' => '0', 'status' => 404], ['id' => '1', 'status' => 404]]];
        $this->responses->push(['value' => $links])->push($links[0])->push($links[1])
            ->push(['value' => [$member, $boss]])->push(['value' => [$member]])->push($none);
        $this->actingAs(User::findOrFail(8))->getJson($groups)->assertForbidden();
        $this->postJson($groups, ['unit_id' => 1, 'group_id' => $a])->assertForbidden();
        $this->actingAs(User::findOrFail(7))->deleteJson($groups.'/1')->assertNoContent();
        $this->assertDatabaseCount('directory_group_approvals', 0);
        $this->getJson($chart)->assertJsonPath('unconfigured', true)->assertJsonPath('chart', null);
        $this->getJson(self::URL)->assertJsonPath('unconfigured', true)->assertJsonCount(0, 'members');
        $this->postJson($chart.'/refresh')->assertJsonPath('unconfigured', true);
        Http::assertSentCount(2);
        $this->getJson($groups.'?search=Mi')->assertOk()->assertJsonCount(2);
        $this->postJson($groups, ['unit_id' => 1, 'group_id' => $a])->assertCreated();
        $this->postJson($groups, ['unit_id' => 3, 'group_id' => $b])->assertJsonValidationErrors('group_id');
        $this->postJson($groups, ['unit_id' => 2, 'group_id' => $b])->assertCreated();
        $this->postJson($chart.'/refresh')->assertOk()->assertJsonCount(2, 'chart.unresolved')
            ->assertJsonPath('chart.unresolved.'.self::OID.'.groups', [2, 3])
            ->assertJsonPath('chart.unresolved.'.self::OID.'.unitId', 2)
            ->assertJsonCount(2, 'groups')->assertJsonMissingPath('chart.directory');
        $enabled = app(\App\Services\Organisation\ReportingGroups::class)->enabled();
        $state = app(ReportingSnapshot::class)->linked($enabled)->current();
        $this->assertEmpty($state['chart']['directory'][self::OID]['mail']);
        DB::table('departments')->where('id', 2)->update(['parent_id' => null]);
        $conflict = app(\App\Services\Organisation\DirectoryReview::class)->preview($state);
        $this->assertNull($conflict['chart']['unresolved'][self::OID]['unitId']);
        $this->assertSame('ambiguous', $conflict['chart']['unresolved'][self::OID]['issues']['groups']);

        // Approval opens the directory, and only for an approved group.
        $this->assertSame([], app(\App\Services\Organisation\ReportingGroups::class)->directoryLinks());
        $this->putJson($groups.'/2/directory', ['approved' => true])->assertUnprocessable();
        $this->putJson($groups.'/2/directory', ['approved' => true, 'reference' => 'HR-9'])->assertNoContent();
        $this->assertCount(1, app(\App\Services\Organisation\ReportingGroups::class)->directoryLinks());
        $this->assertDatabaseHas('audit_events', ['action' => 'directory.group_approved']);
        $this->putJson($groups.'/2/directory', ['approved' => false, 'reference' => 'HR-9'])->assertNoContent();
        $this->assertSame([], app(\App\Services\Organisation\ReportingGroups::class)->directoryLinks());
    }

    /** Unit 1 and unit 2 are separate ministries, each with its own group; the manager sits in unit 2. */
    public function test_a_ministry_sees_and_changes_only_its_own_staff(): void
    {
        $url = '/attendance/api/v1/org/reporting-lines';
        $b = 'cccccccc-0000-4000-8000-000000000002';
        $boss = 'dddddddd-0000-4000-8000-000000000003';
        $gone = 'eeeeeeee-0000-4000-8000-000000000004';
        $this->moduleOn(2);
        $this->group(2, $b, 2);
        DB::table('directory_group_approvals')->insert(['tenant' => self::OTHER, 'group_id' => $b, 'unit_id' => 2]);
        $this->role('hr', 'organisation', ['reporting_lines' => 'RU', 'directory' => 'CRU']);
        foreach ([1 => 20, 2 => 21] as $unit => $id) {
            DB::table('users')->insert(['id' => $id, 'role' => 'hr', 'active' => true, 'username' => 'hr'.$unit, 'department_id' => $unit]);
        }
        $first = ['value' => [['id' => self::OID, 'displayName' => 'Officer', 'mail' => 'a@example.test', 'accountEnabled' => true]]];
        $second = ['value' => [['id' => $boss, 'displayName' => 'Secret Manager', 'mail' => 'boss@example.test', 'accountEnabled' => true],
            ['id' => $gone, 'displayName' => 'Secret Former', 'accountEnabled' => false]]];
        $managers = ['responses' => [['id' => '0', 'status' => 200, 'body' => ['id' => $boss]], ['id' => '1', 'status' => 404]]];
        config(['reporting.tenant_id' => null, 'attendance.entra.tenant_id' => self::OTHER]);
        foreach ([1, 2] as $_) { // the chart, then the directory
            $this->responses->push($first)->push($second)->push($managers);
        }
        $all = $this->postJson($url.'/refresh')->assertOk()->assertJsonCount(2, 'chart.connected')->json('chart');
        $this->assertSame([self::OID], $all['connected'][$boss]['reports']);
        $this->getJson(self::URL)->assertJsonCount(3, 'members');

        $this->actingAs(User::findOrFail(20));
        foreach ([$url, self::URL] as $path) {
            $text = $this->getJson($path)->assertOk()->getContent();
            foreach (['Secret', $boss, $gone, $b, 'Other'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $text, $path);
            }
        }
        $this->getJson($url)->assertJsonPath('chart.connected.'.self::OID.'.issues.manager', 'outside_view')
            ->assertJsonPath('chart.roots', [self::OID])->assertJsonCount(1, 'groups');
        $revision = $this->getJson(self::URL)->assertJsonCount(1, 'members')->assertJsonPath('members.0.managerIssue', 'outside_view')->json('revision');
        $this->postJson(self::URL.'/matches', ['object_id' => $boss])->assertUnprocessable();
        $review = ['object_id' => $boss, 'decision' => 'placement', 'unit_id' => 1, 'manager_id' => null,
            'revision' => $revision, 'approval_reference' => 'HR-1', 'confirmed' => true];
        $this->postJson(self::URL.'/reviews', $review)->assertUnprocessable();
        $this->postJson(self::URL.'/reviews', ['object_id' => self::OID, 'unit_id' => 2] + $review)->assertUnprocessable();
        $this->postJson(self::URL.'/reviews', ['object_id' => self::OID, 'decision' => 'manager', 'unit_id' => null, 'manager_id' => $boss] + $review)->assertUnprocessable();
        $this->assertDatabaseCount('directory_reviews', 0);
        // Choosing which Entra groups are read stays central.
        $groups = '/attendance/api/v1/org/reporting-groups';
        $this->getJson($groups)->assertForbidden();
        $this->postJson($groups, ['unit_id' => 1, 'group_id' => $b])->assertForbidden();
        $this->putJson($groups.'/1/directory', ['approved' => false, 'reference' => 'HR-9'])->assertForbidden();

        // The other ministry matches only its own employees, and cannot remove the first one's links.
        DB::table('directory_links')->insert(['id' => 5, 'tenant_id' => self::OTHER, 'object_id' => self::OID, 'employee_id' => 'A',
            'created_by' => 7, 'approval_reference' => 'HR-1', 'created_at' => now()]);
        $this->actingAs(User::findOrFail(21));
        $this->postJson(self::URL.'/matches', ['object_id' => $boss])->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.employee', 'C');
        $this->deleteJson(self::URL.'/links/5', ['approval_reference' => 'HR-1', 'confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('directory_links', 1);

        // Switching the module off closes that ministry at once and leaves the other working.
        DB::table('unit_modules')->where('unit_id', 2)->update(['enabled' => false]);
        $this->getJson($url)->assertForbidden();
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_permissions_replace_the_user_id_list(): void
    {
        $url = '/attendance/api/v1/org/reporting-lines';
        config(['reporting.tenant_id' => null, 'attendance.entra.tenant_id' => self::OTHER]);
        $this->role('viewer', 'organisation', ['reporting_lines' => 'R']);
        DB::table('users')->insert(['id' => 30, 'role' => 'viewer', 'active' => true, 'username' => 'viewer', 'department_id' => 1]);
        $this->actingAs(User::findOrFail(30))->getJson($url)->assertOk();
        $this->postJson($url.'/refresh')->assertForbidden();
        $this->getJson(self::URL)->assertForbidden();
        $this->role('reader', 'organisation', ['directory' => 'R']);
        DB::table('users')->insert(['id' => 31, 'role' => 'reader', 'active' => true, 'username' => 'reader', 'department_id' => 1]);
        $this->actingAs(User::findOrFail(31))->getJson(self::URL)->assertOk()->assertJsonCount(2, 'members');
        $this->getJson($url)->assertForbidden();
        $this->postJson(self::URL.'/matches', ['object_id' => self::OID])->assertForbidden();
        $this->postJson(self::URL.'/reviews')->assertForbidden();
        $this->deleteJson(self::URL.'/links/1')->assertForbidden();
    }

    public function test_modules_are_set_per_unit_by_the_administrator_only(): void
    {
        $url = '/attendance/api/v1/modules';
        DB::table('departments')->insert(['id' => 3, 'name' => 'Below one', 'parent_id' => 1, 'active' => 1]);
        $modules = fn () => app(\App\Services\Organisation\UnitModules::class)->units('directory');
        $this->assertSame([1, 3], $modules());
        $data = ['unit_id' => 3, 'module' => 'directory', 'enabled' => false, 'reference' => 'CAB-1'];
        $this->actingAs(User::findOrFail(8))->getJson($url)->assertForbidden();
        $this->putJson($url, $data)->assertForbidden();
        $this->actingAs(User::findOrFail(7))->putJson($url, $data)->assertNoContent();
        $this->assertSame([1], $modules());
        $this->putJson($url, ['unit_id' => 2, 'enabled' => true] + $data)->assertNoContent();
        $this->assertSame([1, 2], $modules());
        $this->putJson($url, ['enabled' => null] + $data)->assertNoContent();
        $this->assertSame([1, 2, 3], $modules());
        $this->putJson($url, ['module' => 'payroll'] + $data)->assertUnprocessable();
        $this->putJson($url, ['reference' => ''] + $data)->assertUnprocessable();
        $this->putJson($url, ['unit_id' => 99] + $data)->assertUnprocessable();
        DB::table('departments')->where('id', 1)->update(['active' => 0]);
        $this->assertSame([2], $modules()); // an inactive parent closes everything below it
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'settings')->assertJsonPath('modules.0.units_on', 1);
        $this->assertSame(3, DB::table('audit_events')->where('action', 'module.changed')->count());
    }
}
