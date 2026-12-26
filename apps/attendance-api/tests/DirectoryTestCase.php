<?php

namespace Tests;

use App\Models\User;
use App\Services\Organisation\ReportingSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

abstract class DirectoryTestCase extends TestCase
{
    use WorkforceTables { moduleOn as protected; role as protected; }

    protected \Illuminate\Http\Client\ResponseSequence $responses;
    protected const URL = '/attendance/api/v1/org/employee-directory';
    protected const OID = 'aaaaaaaa-0000-4000-8000-000000000001';
    protected const OTHER = 'aaaaaaaa-0000-4000-8000-000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, display_name TEXT, department_id INTEGER,
            employment_status TEXT, email TEXT, status_hold TEXT, entra_object_id TEXT, position_title TEXT,
            supervisor_id TEXT, supervisor_source TEXT, hr_reference TEXT UNIQUE, source TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, role TEXT, employee_id TEXT,
            active INTEGER, deleted_at TEXT, entra_object_id TEXT, department_id INTEGER, display_name TEXT, email TEXT, auth_source TEXT)');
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
}
