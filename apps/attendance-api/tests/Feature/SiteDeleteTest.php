<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\WorkforceTables;

class SiteDeleteTest extends TestCase
{
    use WorkforceTables;

    private const URL = '/attendance/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => str_repeat('a', 32), 'attendance.web_clock.site_id' => null]);
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE directory_group_approvals(tenant TEXT, group_id TEXT, unit_id INTEGER)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, role TEXT, employee_id TEXT, department_id INTEGER, active INTEGER, deleted_at TEXT, deleted_by INTEGER)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE sites(id INTEGER PRIMARY KEY, name TEXT UNIQUE, time_zone TEXT, active INTEGER)');
        DB::statement('CREATE TABLE terminals(id TEXT PRIMARY KEY, site_id INTEGER, name TEXT, token_hash TEXT, status TEXT, last_seen_at TEXT, created_at TEXT, updated_at TEXT)');
        $this->permissions();
        $admin = DB::table('roles')->where('code', 'super_admin')->value('id');
        DB::table('role_permissions')->insert(['role_id' => $admin, 'module' => 'devices', 'can_create' => 1, 'can_read' => 1, 'can_update' => 1, 'can_delete' => 0]);
        $this->role('technician', 'all', ['devices' => 'CRU']);
        (require database_path('migrations/2026_12_26_000150_site_delete.php'))->up();
        DB::table('users')->insert([['id' => 1, 'username' => 'admin', 'role' => 'super_admin', 'active' => 1], ['id' => 2, 'username' => 'tech', 'role' => 'technician', 'active' => 1]]);
        DB::table('sites')->insert([['id' => 1, 'name' => 'Head office', 'time_zone' => 'Pacific/Guadalcanal', 'active' => 1],
            ['id' => 2, 'name' => 'Mistake', 'time_zone' => 'Pacific/Guadalcanal', 'active' => 1]]);
        DB::table('terminals')->insert(['id' => '01a25647-5c3b-77b6-92e2-9471744fd60a', 'site_id' => 2, 'name' => 'K', 'token_hash' => hash('sha256', str_repeat('t', 40)), 'status' => 'active']);
    }

    public function test_a_site_is_deleted_only_when_unused_and_can_be_restored(): void
    {
        $url = self::URL.'/sites/2';
        $kiosk = self::URL.'/terminals/01a25647-5c3b-77b6-92e2-9471744fd60a';
        $this->actingAs(User::findOrFail(2))->deleteJson($url)->assertForbidden();
        $this->actingAs(User::findOrFail(1))->deleteJson($url)->assertConflict()->assertJsonPath('error', 'SITE_HAS_KIOSKS');
        $this->postJson($kiosk.'/disable')->assertOk();
        config(['attendance.web_clock.site_id' => 2]);
        $this->deleteJson($url)->assertConflict()->assertJsonPath('error', 'SITE_NEEDED');
        config(['attendance.web_clock.site_id' => null]);
        $this->deleteJson($url)->assertNoContent();
        $this->deleteJson($url)->assertNotFound();
        $this->deleteJson(self::URL.'/sites/1')->assertConflict()->assertJsonPath('error', 'SITE_NEEDED'); // the last one

        $this->getJson(self::URL.'/sites')->assertOk()->assertJsonCount(1, 'sites');
        $this->getJson(self::URL.'/terminals')->assertOk()->assertJsonPath('terminals.0.site', 'Mistake'); // history keeps the name
        $this->postJson($kiosk.'/enable')->assertConflict()->assertJsonPath('error', 'SITE_DELETED');
        $this->postJson(self::URL.'/terminals', ['name' => 'New', 'site_id' => 2])->assertUnprocessable();
        $this->postJson(self::URL.'/sites', ['name' => 'Mistake', 'time_zone' => 'Pacific/Guadalcanal'])->assertUnprocessable();

        $this->postJson(self::URL.'/deleted/site/2/restore')->assertOk();
        $this->getJson(self::URL.'/sites')->assertJsonCount(2, 'sites');
        $this->postJson($kiosk.'/enable')->assertOk();
        foreach (['site.deleted', 'site.restored'] as $action) {
            $this->assertDatabaseHas('audit_events', ['action' => $action, 'object_ref' => 'site:2']);
        }
    }
}
