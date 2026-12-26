<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\DB;
use Tests\DirectoryTestCase;

class SupervisorConfirmationTest extends DirectoryTestCase
{
    private const API = '/attendance/api/v1/directory-changes/supervisors';
    private const THIRD = 'aaaaaaaa-0000-4000-8000-000000000003';

    protected function setUp(): void
    {
        parent::setUp();
        config(['reporting.tenant_id' => null, 'attendance.entra.tenant_id' => self::OTHER]);
        DB::statement('CREATE TABLE leave_types(id INTEGER PRIMARY KEY, name TEXT, active INTEGER)');
        (require database_path('migrations/2026_12_25_000080_workflows.php'))->up();
        (require database_path('migrations/2026_12_26_000160_workflow_starts_after.php'))->up();
        foreach ([self::OID => 'A', self::OTHER => 'E', self::THIRD => 'D'] as $oid => $employee) {
            DB::table('directory_links')->insert(['tenant_id' => self::OTHER, 'object_id' => $oid, 'employee_id' => $employee,
                'approval_reference' => 'HR-123', 'created_by' => 7, 'created_at' => now()]);
        }
        DB::table('users')->where('id', 9)->update(['active' => true, 'display_name' => 'Manager D']);
        $this->refreshDirectory();
    }

    private function refreshDirectory(?string $manager = self::THIRD): void
    {
        $this->responses->push(['value' => [
            ['id' => self::OID, 'displayName' => 'First', 'accountEnabled' => true],
            ['id' => self::OTHER, 'displayName' => 'Second', 'accountEnabled' => true],
            ['id' => self::THIRD, 'displayName' => 'Manager D', 'accountEnabled' => true],
        ]]);
        $this->graphManagers([$manager, self::THIRD, null]);
        $this->assertNull(app(ReportingSnapshot::class)->refresh('test')['failure']);
    }

    private function graphManagers(array $managers): void
    {
        $this->responses->push(['responses' => array_map(fn ($id, $i) => ['id' => (string) $i,
            'status' => $id ? 200 : 404, 'body' => ['id' => $id]], $managers, array_keys($managers))]);
    }

    private function selection(int $count = 1): array
    {
        $rows = $this->getJson(self::API)->assertOk()->assertJsonMissingPath('rows.0.employee')->json('rows');

        return ['reference' => 'HR-123', 'confirmed' => true, 'rows' => array_map(
            fn ($row) => ['id' => $row['id'], 'revision' => $row['revision']], array_slice($rows, 0, $count))];
    }

    public function test_bulk_confirmation_and_workflow_try_it(): void
    {
        $this->moduleOn(1, 'workflow');
        $route = $this->postJson('/attendance/api/v1/workflows', ['type' => 'leave', 'unit_id' => 1])->assertCreated()->json('id');
        $try = "/attendance/api/v1/workflows/$route/try";
        $this->postJson($try, ['employee_id' => 'A'])->assertOk()->assertJsonPath('steps.0.needs_review', true);
        $data = $this->selection(2);
        $this->graphManagers([self::THIRD, self::THIRD]);
        $this->postJson(self::API, $data)->assertNoContent();
        $this->assertSame(2, DB::table('employees')->where(['supervisor_id' => 'D', 'supervisor_source' => 'manual'])->count());
        $this->assertSame(2, DB::table('audit_events')->where('action', 'directory.supervisor_confirmed')->count());
        $this->postJson($try, ['employee_id' => 'A'])->assertOk()->assertJsonPath('steps.0.people.0', 'Manager D');
        $this->refreshDirectory(self::OTHER);
        $this->assertDatabaseHas('employees', ['employee_id' => 'A', 'supervisor_id' => 'D']);
        $this->getJson(self::API)->assertJsonPath('rows.0.current', 'Employee D')->assertJsonPath('rows.0.manager', 'Second');
    }

    public function test_replacement_requires_individual_confirmation_and_old_value(): void
    {
        $before = $this->selection();
        DB::table('employees')->where('employee_id', 'A')->update(['supervisor_id' => 'E']);
        $this->postJson(self::API, $before)->assertUnprocessable();
        $this->postJson(self::API, $this->selection(2))->assertUnprocessable();
        $this->graphManagers([self::THIRD]);
        $this->postJson(self::API, $this->selection())->assertNoContent();
        $audit = json_decode(DB::table('audit_events')->where('action', 'directory.supervisor_confirmed')->value('metadata'), true);
        $this->assertSame(['E', 'D', 'HR-123'], [$audit['old'], $audit['new'], $audit['reference']]);
        $this->assertNotEmpty($audit['refresh']);
    }

    public function test_live_change_rolls_back_the_whole_batch_and_stale_refresh_fails(): void
    {
        $data = $this->selection(2);
        $this->graphManagers([self::THIRD, self::OID]);
        $this->postJson(self::API, $data)->assertUnprocessable();
        $this->assertFalse(DB::table('employees')->whereNotNull('supervisor_id')->exists());
        $this->assertDatabaseMissing('audit_events', ['action' => 'directory.supervisor_confirmed']);
        $this->refreshDirectory(self::OTHER);
        $this->postJson(self::API, $data)->assertUnprocessable();
        $data = $this->selection();
        $this->travel(34)->minutes();
        $this->postJson(self::API, $data)->assertUnprocessable();
    }

    public function test_scope_permissions_and_self_confirmation(): void
    {
        $data = $this->selection();
        $this->actingAs(User::find(8))->getJson(self::API)->assertForbidden();
        $this->postJson(self::API, $data)->assertForbidden();
        $this->role('hr', 'organisation', ['directory_changes' => 'U']);
        DB::table('users')->where('id', 8)->update(['role' => 'hr', 'department_id' => 1]);
        $this->actingAs(User::find(8))->getJson(self::URL)->assertForbidden();
        $this->getJson(self::API)->assertOk()->assertJsonPath('rows.0.reason', 'You cannot confirm your own supervisor.');
        $this->postJson(self::API, $data)->assertUnprocessable();
        DB::table('employees')->where('employee_id', 'D')->update(['department_id' => 2]);
        $this->getJson(self::API)->assertJsonMissing(['name' => 'Manager D'])->assertJsonPath('rows.1.manager', null);
        DB::table('unit_modules')->update(['enabled' => false]);
        $this->getJson(self::API)->assertForbidden();
    }

    public function test_open_change_blocks_confirmation_and_bad_input_is_rejected(): void
    {
        $data = $this->selection();
        $this->postJson(self::API, ['confirmed' => false] + $data)->assertUnprocessable();
        $this->postJson(self::API, ['reference' => ''] + $data)->assertUnprocessable();
        $this->postJson(self::API, ['rows' => [$data['rows'][0] + ['manager_id' => 'E']]] + $data)->assertUnprocessable();
        $this->moduleOn(1, 'workflow');
        $route = $this->postJson('/attendance/api/v1/workflows', ['type' => 'manager_change', 'unit_id' => 1])->assertCreated()->json('id');
        DB::table('approval_requests')->insert(['route_id' => $route, 'request_type' => 'manager_change',
            'unit_id' => 1, 'subject_id' => 1, 'applicant_id' => 'A', 'status' => 'returned',
            'title' => 'Test', 'link' => '/', 'requested_by' => 7, 'created_at' => now()]);
        $this->getJson(self::API)->assertJsonMissing(['id' => self::OID]);
        $this->postJson(self::API, $data)->assertUnprocessable();
        $this->assertDatabaseHas('employees', ['employee_id' => 'A', 'supervisor_id' => null]);
    }

    public function test_failed_lookup_and_failed_refresh_do_not_allow_writes(): void
    {
        $data = $this->selection();
        $this->responses->push([], 503)->push([], 503);
        $this->postJson(self::API, $data)->assertUnprocessable();
        app(ReportingSnapshot::class)->refresh('test');
        $this->getJson(self::API)->assertJsonCount(0, 'rows');
        $this->postJson(self::API, $data)->assertUnprocessable();
        $this->assertDatabaseHas('employees', ['employee_id' => 'A', 'supervisor_id' => null]);
    }

    public function test_unmatched_inactive_and_circular_records_are_blocked(): void
    {
        $data = $this->selection();
        DB::table('employees')->where('employee_id', 'D')->update(['supervisor_id' => 'A']);
        $this->getJson(self::API)->assertJsonPath('rows.0.reason', 'Circular reporting line.');
        $this->postJson(self::API, $data)->assertUnprocessable();
        DB::table('employees')->where('employee_id', 'D')->update(['supervisor_id' => null, 'employment_status' => 'inactive']);
        $this->postJson(self::API, $data)->assertUnprocessable();
        DB::table('directory_links')->where('employee_id', 'D')->delete();
        $this->getJson(self::API)->assertJsonPath('rows.0.reason', 'Match the manager to an employee record.');
        $this->postJson(self::API, $data)->assertUnprocessable();
        DB::table('directory_links')->where('employee_id', 'A')->delete();
        $this->getJson(self::API)->assertJsonPath('rows.0.reason', 'Match the person to an employee record.');
    }
}
