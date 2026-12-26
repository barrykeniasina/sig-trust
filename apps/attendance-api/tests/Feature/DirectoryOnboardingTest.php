<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DirectoryTestCase;

class DirectoryOnboardingTest extends DirectoryTestCase
{
    private const CREATE = self::URL.'/onboard';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('role_permissions')->insert(['role_id' => 1, 'module' => 'people', 'can_create' => 1, 'can_read' => 1]);
    }

    private function review(): array
    {
        DB::table('employees')->where('employee_id', 'A')->update(['email' => null]);
        $review = $this->postJson(self::URL.'/matches', ['object_id' => self::OID])
            ->assertOk()->assertJsonPath('onboarding.email', 'a@example.test')->assertJsonPath('onboarding.unitId', 1);

        return ['object_id' => self::OID, 'employee_id' => '0012', 'revision' => $review->json('onboarding.revision'),
            'approval_reference' => 'HR-123', 'confirmed' => true];
    }

    public function test_creates_a_reviewed_employee_and_link_only_once(): void
    {
        $before = DB::table('users')->get();
        $data = $this->review();
        $this->assertDatabaseCount('employees', 5);
        $this->postJson(self::CREATE, $data + ['user_id' => 8, 'department_id' => 2, 'email' => 'wrong@example.test'])->assertNoContent();
        $this->postJson(self::CREATE, $data)->assertUnprocessable();
        $this->assertDatabaseCount('employees', 6);
        $this->assertDatabaseHas('employees', ['employee_id' => '0012', 'hr_reference' => '0012', 'department_id' => 1,
            'display_name' => 'Test', 'email' => 'a@example.test', 'employment_status' => 'active', 'source' => 'manual',
            'supervisor_id' => null, 'entra_object_id' => null]);
        $this->assertDatabaseHas('directory_links', ['employee_id' => '0012', 'object_id' => self::OID, 'user_id' => null,
            'created_by' => 7, 'approval_reference' => 'HR-123']);
        $this->assertDatabaseHas('audit_events', ['action' => 'employee.created']);
        $this->assertDatabaseHas('audit_events', ['action' => 'directory.linked']);
        $this->assertEquals($before, DB::table('users')->get());
        $this->getJson(self::URL)->assertOk()->assertJsonPath('members.0.employeeNumber', '0012');
    }

    public function test_rejects_missing_email_existing_employee_and_changes_since_review(): void
    {
        foreach ([self::OID, self::OTHER] as $oid) {
            $this->postJson(self::URL.'/matches', ['object_id' => $oid])->assertOk()
                ->assertJsonStructure(['onboarding' => ['reason']])->assertJsonMissingPath('onboarding.revision');
        }
        $data = $this->review();
        DB::table('employees')->where('employee_id', 'B')->update(['hr_reference' => 'reserved']);
        foreach ([['confirmed' => false], ['approval_reference' => ''], ['revision' => str_repeat('0', 64)],
            ['employee_id' => 'B'], ['employee_id' => 'RESERVED'], ['employee_id' => ''], ['employee_id' => 'x/y']] as $change) {
            $this->postJson(self::CREATE, $change + $data)->assertUnprocessable();
        }
        DB::table('employees')->where('employee_id', 'C')->update(['email' => 'A@example.test']);
        $this->postJson(self::CREATE, $data)->assertUnprocessable();
        DB::table('employees')->where('employee_id', 'C')->update(['email' => null]);
        $this->travel(34)->minutes();
        $this->postJson(self::CREATE, $data)->assertUnprocessable();
        $this->assertDatabaseCount('employees', 5);
        $this->assertDatabaseCount('directory_links', 0);
    }

    public function test_requires_both_permissions_and_approved_placement(): void
    {
        $data = $this->review();
        $this->role('officer', 'all', ['directory' => 'CR']);
        $this->actingAs(User::findOrFail(8));
        $this->postJson(self::URL.'/matches', ['object_id' => self::OID])->assertOk()->assertJsonPath('onboarding', null);
        $this->postJson(self::CREATE, $data)->assertForbidden();
        $this->actingAs(User::findOrFail(7));
        DB::table('reporting_groups')->delete();
        $this->postJson(self::CREATE, $data)->assertUnprocessable();
        $this->assertDatabaseCount('employees', 5);
    }

    public function test_link_failure_rolls_back_creation_and_audit(): void
    {
        $data = $this->review();
        DB::statement("CREATE TRIGGER fail_link BEFORE INSERT ON directory_links BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: directory_links.employee_id'); END");
        $this->postJson(self::CREATE, $data)->assertUnprocessable();
        $this->assertDatabaseCount('employees', 5);
        $this->assertDatabaseMissing('audit_events', ['action' => 'employee.created']);
    }
}
