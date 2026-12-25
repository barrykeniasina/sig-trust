<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\Organisation\EmployeeDirectory;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmployeeDirectoryTest extends TestCase
{
    private const URL = '/attendance/api/v1/org/employee-directory';

    public function test_only_designated_administrator_can_read_directory(): void
    {
        config(['reporting.demo' => true, 'app.key' => str_repeat('a', 32)]);
        Http::preventStrayRequests();
        DB::shouldReceive('table')->with('audit_events')->twice()->andReturnSelf();
        DB::shouldReceive('insert')->twice()->andReturnTrue();
        app(ReportingSnapshot::class)->refresh('test');
        $user = new User(['role' => 'super_admin', 'active' => true, 'auth_source' => 'local', 'username' => 'test']);
        $user->id = 7;
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($user)->getJson(self::URL)->assertOk()->assertJsonCount(16, 'members')->assertJsonMissingPath('chart');
        $this->postJson(self::URL)->assertStatus(405);
        config(['reporting.demo' => false, 'reporting.enabled' => true, 'reporting.reviewers' => ['7']]);
        $this->getJson(self::URL)->assertForbidden();
        config(['reporting.admins' => ['7']]);
        $user->role = 'hr';
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_only_existing_same_tenant_object_links_are_compared(): void
    {
        config(['attendance.entra.tenant_id' => 'tenant-a']);
        $person = ['displayName' => 'Same name', 'jobTitle' => 'Analyst', 'reports' => [], 'issues' => []];
        $chart = ['tenant' => 'tenant-a', 'connected' => [
            'a' => ['manager' => 'b'] + $person, 'b' => $person,
        ], 'unresolved' => ['c' => $person], 'directory' => [
            'c' => ['mail' => 'same@example.test', 'employeeId' => 'A'],
            'd' => ['disabled' => true, 'displayName' => 'Former member'],
        ]];
        $employees = [
            'a' => new Employee(['employee_id' => 'A', 'supervisor_id' => 'X', 'supervisor_source' => 'manual',
                'display_name' => 'Same name', 'email' => 'same@example.test']),
            'b' => new Employee(['employee_id' => 'B']),
        ];
        $accounts = ['a' => new User(['active' => true, 'employee_id' => 'Y'])];
        $service = new EmployeeDirectory;
        $rows = $service->compare($chart, $employees, $accounts);
        $this->assertCount(4, $rows);
        $this->assertSame('active', $rows[0]['account']);
        $this->assertSame('A', $rows[0]['employeeNumber']);
        $this->assertSame(['account_conflict', 'supervisor_conflict'], $rows[0]['flags']);
        $this->assertSame('manual', $rows[0]['supervisorSource']);
        $this->assertNull($rows[1]['account']);
        $this->assertNull($rows[2]['employeeNumber']);
        $this->assertTrue($rows[3]['disabled']);
        $this->assertSame('X', $employees['a']->supervisor_id);
        $chart['tenant'] = 'tenant-b';
        $other = $service->compare($chart, $employees, $accounts);
        $this->assertNull($other[0]['employeeNumber']);
        $this->assertNull($other[0]['account']);
        $this->assertSame(['tenant_unverified'], $other[0]['flags']);
    }
}
