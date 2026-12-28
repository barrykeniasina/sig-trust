<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Microsoft\CalendarPilot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\DirectoryTestCase;

class CalendarRosterTest extends DirectoryTestCase
{
    private const PATH = '/attendance/api/v1/settings/calendar';

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE TABLE settings(key TEXT PRIMARY KEY, value TEXT, updated_by TEXT, updated_at TEXT)');
        DB::table('role_permissions')->insert(['role_id'=>DB::table('roles')->where('code','super_admin')->value('id'),
            'module'=>'users','can_read'=>1,'can_update'=>1]);
        $this->role('officer','own',[]);
        $this->actingAs(User::find(7));
        config(['attendance.entra.tenant_id'=>self::OTHER, 'attendance.mail.tenant_id'=>self::OTHER,
            'attendance.mail.client_id'=>'test', 'attendance.mail.client_secret'=>'fake']);
    }

    public function test_automatic_eligibility_without_access_groups_and_admin_status(): void
    {
        $before = count(Http::recorded());
        DB::table('directory_links')->insert(['tenant_id'=>self::OTHER,'object_id'=>self::OID,
            'employee_id'=>'A','approval_reference'=>'test','created_by'=>7,'created_at'=>now()]);
        DB::table('employees')->where('employee_id','C')->update(['entra_object_id'=>self::OTHER]);
        $pilot = app(CalendarPilot::class);
        $this->assertFalse($pilot->enabled());
        $this->assertEqualsCanonicalizing(['A','C'], $pilot->ids());
        $result = $this->getJson(self::PATH)->assertOk()->assertJsonCount(4,'staff');
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->assertStringNotContainsString(self::OID,$result->getContent());
        $this->assertSame('No Microsoft link',collect($result['staff'])->firstWhere('employee_id','E')['reason']);
        $this->putJson(self::PATH,['enabled'=>true,'minutes'=>15])->assertOk();
        $pilot = app(CalendarPilot::class);
        $this->assertNotNull($pilot->reportSource('A',now()));
        DB::table('directory_links')->delete();
        $this->assertFalse($pilot->sync('A',true));
        $this->assertNull(app(CalendarPilot::class)->view('A',now()));
        DB::table('employees')->where('employee_id','C')->update(['employment_status'=>'inactive']);
        $this->assertNull(app(CalendarPilot::class)->reportSource('C',now()));
        $this->postJson(self::PATH.'/sync',['employee_id'=>'C'])->assertUnprocessable();
        $this->actingAs(User::find(8))->getJson(self::PATH)->assertForbidden();
        Http::assertSentCount($before);
    }

    public function test_conflicting_disabled_and_held_identities_are_excluded(): void
    {
        DB::table('users')->where('id',8)->update(['entra_object_id'=>self::OID]);
        $ids = fn () => app(CalendarPilot::class)->ids();
        $this->assertSame(['A'],$ids());
        DB::table('users')->where('id',8)->update(['active'=>false]);
        DB::table('employees')->where('employee_id','A')->update(['entra_object_id'=>self::OID]);
        $this->assertSame([],$ids());
        DB::table('users')->where('id',8)->update(['active'=>true,'entra_object_id'=>self::OTHER]);
        $this->assertSame([],$ids());
        DB::table('users')->where('id',8)->update(['entra_object_id'=>self::OID]);
        DB::table('employees')->where('employee_id','C')->update(['entra_object_id'=>strtoupper(self::OID)]);
        $this->assertSame([],$ids());
        DB::table('employees')->where('employee_id','C')->update(['entra_object_id'=>self::OTHER,'status_hold'=>'disabled']);
        $this->assertSame(['A'],$ids());
        config(['attendance.mail.tenant_id'=>'other']);
        $this->assertSame([],$ids());
    }
}
