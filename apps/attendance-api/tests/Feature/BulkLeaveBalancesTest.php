<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\WorkforceTables;

class BulkLeaveBalancesTest extends TestCase
{
    use WorkforceTables;

    private const URL = '/attendance/api/v1/leave/balances/bulk';
    private const DATA = ['employee_ids' => ['A', 'B'], 'days' => ['annual' => 20.5, 'sick' => 10],
        'year' => 2027, 'note' => 'Annual review'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => str_repeat('a', 32)]);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE directory_group_approvals(tenant TEXT, group_id TEXT, unit_id INTEGER)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, role TEXT, employee_id TEXT, department_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, department_id INTEGER, employment_status TEXT, status_hold TEXT)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE leave_types(id INTEGER PRIMARY KEY, code TEXT, active INTEGER, tracks_balance INTEGER)');
        DB::statement('CREATE TABLE leave_entitlements(id INTEGER PRIMARY KEY, employee_id TEXT, leave_type_id INTEGER, year INTEGER,
            entitled_days REAL, adjusted_days REAL, carried_over_days REAL, note TEXT, updated_by INTEGER, updated_at TEXT,
            UNIQUE(employee_id,leave_type_id,year))');
        DB::statement("INSERT INTO departments VALUES (1,'ICTS',NULL,1),(2,'Elsewhere',NULL,1)");
        DB::statement("INSERT INTO leave_types VALUES (1,'annual',1,1),(2,'sick',1,1)");
        DB::statement("INSERT INTO employees VALUES ('A',1,'active',NULL),('B',1,'active',NULL),('C',2,'active',NULL),
            ('D',1,'inactive',NULL),('E',1,'active','deleted'),('H',1,'active',NULL)");
        DB::statement("INSERT INTO users VALUES (1,'hr','hr','H',1,1),(2,'reader','reader','B',1,1)");
        $this->permissions();
        $this->role('hr', 'organisation', ['leave_admin' => 'RU']);
        $this->role('reader', 'organisation', ['leave_admin' => 'R']);
        $this->actingAs(User::findOrFail(1));
    }

    public function test_sets_both_then_only_one_preserving_adjustment_carry_and_year(): void
    {
        DB::table('leave_entitlements')->insert(['employee_id' => 'A', 'year' => 2027, 'leave_type_id' => 1,
            'entitled_days' => 5, 'adjusted_days' => -1, 'carried_over_days' => 3]);
        $this->putJson(self::URL, self::DATA)->assertOk()->assertJson(['officers' => 2, 'balances' => 4]);
        $this->assertDatabaseHas('leave_entitlements', ['employee_id' => 'A', 'year' => 2027, 'leave_type_id' => 1,
            'entitled_days' => 20.5, 'adjusted_days' => -1, 'carried_over_days' => 3, 'updated_by' => 1]);
        $this->putJson(self::URL, ['days' => ['sick' => 0]] + self::DATA)->assertOk();
        $this->assertDatabaseHas('leave_entitlements', ['employee_id' => 'B', 'leave_type_id' => 2, 'entitled_days' => 0]);
        $this->assertDatabaseHas('leave_entitlements', ['employee_id' => 'B', 'leave_type_id' => 1, 'entitled_days' => 20.5]);
        $this->assertDatabaseCount('leave_entitlements', 4);
        $this->assertDatabaseCount('audit_events', 6);
    }

    public function test_rejects_entire_selection_for_invalid_scope_or_input(): void
    {
        foreach (['C', 'D', 'E', 'A', 'missing'] as $id) {
            $this->putJson(self::URL, ['employee_ids' => ['A', $id]] + self::DATA)->assertUnprocessable();
        }
        foreach ([[], ['sick' => -1], ['annual' => 1.2], ['annual' => 366], ['other' => 5]] as $days) {
            $this->putJson(self::URL, ['days' => $days] + self::DATA)->assertUnprocessable();
        }
        $this->putJson(self::URL, ['employee_ids' => ['A', 'H']] + self::DATA)->assertForbidden();
        DB::table('leave_types')->where('id', 2)->update(['active' => 0]);
        $this->putJson(self::URL, self::DATA)->assertUnprocessable();
        $this->actingAs(User::findOrFail(2))->putJson(self::URL, self::DATA)->assertForbidden();
        $this->assertDatabaseCount('leave_entitlements', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }
}
