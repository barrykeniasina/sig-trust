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
            active INTEGER, deleted_at TEXT, entra_object_id TEXT)');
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
            'reporting.admins' => ['7'], 'reporting.legacy_icts_groups' => [self::OTHER], 'reporting.director' => null,
            'attendance.entra.tenant_id' => self::OTHER, 'attendance.entra.graph_url' => 'https://graph.example/v1.0']);
        (require database_path('migrations/2026_12_25_000050_reporting_groups.php'))->up();
        (require database_path('migrations/2026_12_25_000060_directory_group_approvals.php'))->up();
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
            ->assertJsonPath('units.1.ancestors.0', 1);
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
        $this->getJson('/attendance/api/v1/org/reporting-lines')->assertOk()
            ->assertJsonPath('chart.connected.'.self::OTHER.'.reports.0', self::OID)
            ->assertJsonPath('chart.connected.'.self::OID.'.corrected', true)
            ->assertJsonMissingPath('chart.directory');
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

    public function test_linked_group_scope_is_separate_deduplicated_and_invalidated(): void
    {
        config(['reporting.tenant_id' => null, 'attendance.entra.tenant_id' => self::OTHER]);
        $groups = '/attendance/api/v1/org/reporting-groups';
        $chart = '/attendance/api/v1/org/reporting-lines';
        $a = self::OTHER;
        $b = 'cccccccc-0000-4000-8000-000000000002';
        $links = [['id' => $a, 'displayName' => 'Ministry'], ['id' => $b, 'displayName' => 'Unit']];
        $member = ['id' => self::OID, 'displayName' => 'Officer', 'accountEnabled' => true];
        $boss = ['id' => self::OTHER, 'displayName' => 'Supervisor', 'accountEnabled' => true];
        $this->responses->push(['value' => $links])->push($links[0])->push($links[1])
            ->push(['value' => [$member, $boss]])->push(['value' => [$member]])
            ->push(['responses' => [['id' => '0', 'status' => 404], ['id' => '1', 'status' => 404]]]);
        $this->actingAs(User::findOrFail(8))->getJson($groups)->assertForbidden();
        $this->postJson($groups, ['unit_id' => 1, 'group_id' => $a])->assertForbidden();
        $this->actingAs(User::findOrFail(7))->deleteJson($groups.'/1')->assertNoContent();
        $this->getJson($chart.'?linked=1')->assertNotFound();
        $this->getJson($chart.'?scope=organisation')->assertJsonPath('unconfigured', true)->assertJsonPath('chart', null);
        $this->getJson(self::URL)->assertJsonPath('unconfigured', true)->assertJsonCount(0, 'members');
        $this->postJson($chart.'/refresh?scope=organisation')->assertJsonPath('unconfigured', true);
        Http::assertSentCount(2);
        DB::table('departments')->where('id', 2)->update(['parent_id' => 1]);
        $this->getJson($groups.'?search=Mi')->assertOk()->assertJsonCount(2);
        foreach ([$a, $b] as $i => $group) {
            $this->postJson($groups, ['unit_id' => $i + 1, 'group_id' => $group])->assertCreated();
        }
        $this->getJson($chart.'?scope=organisation')->assertJsonPath('linked', true)->assertJsonPath('chart', null);
        $result = $this->postJson($chart.'/refresh?linked=1')->assertOk()->assertJsonCount(2, 'chart.unresolved')
            ->assertJsonPath('chart.unresolved.'.self::OID.'.groups', [2, 3])
            ->assertJsonPath('chart.unresolved.'.self::OID.'.unitId', 2)
            ->assertJsonMissingPath('chart.directory');
        $this->assertDatabaseCount('reporting_groups', 2);
        $links = app(\App\Services\Organisation\ReportingGroups::class)->enabled();
        $state = app(ReportingSnapshot::class)->linked($links)->current();
        $this->assertEmpty($state['chart']['directory'][self::OID]['mail']);
        DB::table('departments')->where('id', 2)->update(['parent_id' => null]);
        $conflict = app(\App\Services\Organisation\DirectoryReview::class)->preview($state);
        $this->assertNull($conflict['chart']['unresolved'][self::OID]['unitId']);
        $this->assertSame('ambiguous', $conflict['chart']['unresolved'][self::OID]['issues']['groups']);
        DB::table('departments')->where('id', 2)->update(['parent_id' => 1]);
        $this->postJson(self::URL.'/reviews?linked=1', ['object_id' => self::OID, 'manager_id' => self::OTHER,
            'decision' => 'manager', 'unit_id' => null, 'revision' => str_repeat('a', 64),
            'confirmed' => true, 'approval_reference' => 'HR-22'])->assertUnprocessable();
        $this->getJson($chart.'?scope=organisation')->assertJsonCount(2, 'chart.unresolved')
            ->assertJsonCount(2, 'groups')->assertJsonMissingPath('revision');
        $this->assertCount(1, app(\App\Services\Organisation\ReportingGroups::class)->directoryLinks());
        $this->getJson($chart)->assertJsonMissingPath('groups');
        config(['reporting.reviewers' => ['8']]);
        $this->actingAs(User::findOrFail(8))->getJson($chart.'?linked=1')->assertForbidden();
        $this->actingAs(User::findOrFail(7))->deleteJson($groups.'/2')->assertNoContent();
        $this->getJson($chart.'?linked=1')->assertJsonPath('chart', null);
        $this->assertDatabaseCount('directory_links', 0);
    }
}
