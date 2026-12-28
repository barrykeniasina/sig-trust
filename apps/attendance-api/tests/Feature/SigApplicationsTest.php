<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DirectoryTestCase;

class SigApplicationsTest extends DirectoryTestCase
{
    private const ADMIN = '/attendance/api/v1/sig-applications';
    private const MINE = '/attendance/api/v1/me/applications';
    private const APP = ['name' => 'Support', 'owner' => 'ICT', 'category' => 'Services',
        'featured' => true, 'icon' => 'support', 'display_order' => 1, 'url' => 'https://example.org/help',
        'status' => 'published', 'group_ids' => [self::OTHER]];

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_28_000200_sig_applications.php'))->up();
        (require database_path('migrations/2026_12_28_000201_application_logo_and_groups.php'))->up();
        config(['attendance.entra.tenant_id' => self::OTHER, 'attendance.entra.client_id' => self::OID,
            'attendance.entra.client_secret' => 'fake']);
        $this->role('officer', 'own', []);
        DB::table('users')->where('id', 8)->update(['entra_object_id' => self::OID]);
    }

    public function test_application_routes_require_active_session(): void
    {
        $this->actingAs(User::find(9));
        $this->getJson(self::MINE)->assertUnauthorized();
        $this->getJson(self::ADMIN)->assertUnauthorized();
        $this->getJson(self::ADMIN.'/groups?q=Grp')->assertUnauthorized();
        $this->postJson(self::ADMIN, self::APP)->assertUnauthorized();
        $this->putJson(self::ADMIN.'/1', self::APP)->assertUnauthorized();
    }

    public function test_admin_validation_and_officer_boundaries(): void
    {
        foreach (['http://example.org','https://a:b@example.org','https://example.org/?user=test','javascript:alert(1)'] as $url) {
            $this->postJson(self::ADMIN, ['url' => $url] + self::APP)->assertJsonValidationErrors('url');
        }
        $this->postJson(self::ADMIN, ['group_ids' => []] + self::APP)->assertUnprocessable();
        $this->postJson(self::ADMIN, ['status' => 'draft', 'group_ids' => []] + self::APP)->assertNoContent();
        $this->getJson(self::ADMIN)->assertJsonCount(1);
        $this->actingAs(User::find(8));
        $this->getJson(self::ADMIN)->assertForbidden();
        $this->getJson(self::ADMIN.'/groups?q=Grp')->assertForbidden();
        $this->postJson(self::ADMIN, self::APP)->assertForbidden();
        $this->getJson(self::MINE)->assertForbidden();
        $this->withSession(['sig_apps_oid' => self::OTHER])->getJson(self::MINE)->assertForbidden();
        $this->withSession(['sig_apps_oid' => self::OID])->getJson(self::MINE)->assertExactJson([]);
    }

    public function test_both_groups_required_and_logo_only_returned_to_eligible_users(): void
    {
        $app = ['group_match' => 'all', 'group_ids' => [self::OID, self::OTHER]] + self::APP;
        $this->postJson(self::ADMIN, ['logo' => 'data:image/png;base64,ZmFrZQ=='] + $app)->assertJsonValidationErrors('logo');
        foreach ($app['group_ids'] as $group) {
            $this->responses->push(['id' => $group, 'displayName' => 'Group']);
        }
        ob_start();
        imagepng(imagecreatetruecolor(400, 200));
        $logo = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $this->postJson(self::ADMIN, ['logo' => $logo] + $app)->assertNoContent();
        $this->actingAs(User::find(8))->withSession(['sig_apps_oid' => self::OID]);
        foreach ([[], [self::OID], [self::OTHER], [self::OID, self::OTHER]] as $ids) {
            $this->responses->push(['id' => self::OID, 'accountEnabled' => true])
                ->push(['value' => array_map(fn ($id) => ['@odata.type' => '#microsoft.graph.group', 'id' => $id], $ids)]);
            $result = $this->getJson(self::MINE)->assertOk();
            if (count($ids) < 2) {
                $result->assertExactJson([]);
            } else {
                $size = getimagesizefromstring(base64_decode(explode(',', $result->json('0.logo'))[1]));
                $this->assertSame([256, 128], [$size[0], $size[1]]);
            }
            $this->travel(16)->minutes();
        }
        $this->actingAs(User::find(7));
        $this->putJson(self::ADMIN.'/1', ['revision' => 1, 'status' => 'draft', 'logo' => null] + $app)->assertNoContent();
        $this->getJson(self::ADMIN)->assertJsonPath('0.logo', null)->assertJsonPath('0.group_match', 'all');
    }

    public function test_local_launcher_requires_confirmed_link_and_local_environment(): void
    {
        $this->responses->push(['id' => self::OTHER, 'displayName' => 'Group']);
        $this->postJson(self::ADMIN, self::APP)->assertNoContent();
        DB::table('users')->where('id', 8)->update(['auth_source' => 'local', 'entra_object_id' => null]);
        $this->actingAs(User::find(8));
        config(['reporting.local_launcher' => true, 'attendance.entra.tenant_id' => null,
            'reporting.client_id' => self::OID, 'reporting.client_secret' => 'test']);
        DB::table('directory_links')->insert(['tenant_id' => self::OTHER, 'object_id' => self::OID,
            'employee_id' => 'A', 'approval_reference' => 'test', 'created_by' => 7, 'created_at' => now()]);
        $this->getJson(self::MINE)->assertForbidden();
        app()->instance('env', 'local');
        $this->responses->push(['access_token' => 'fake'])->push(['id' => self::OID, 'accountEnabled' => true])
            ->push(['value' => [['@odata.type' => '#microsoft.graph.group', 'id' => self::OTHER]]]);
        $this->getJson(self::MINE)->assertOk()->assertJsonPath('0.name', 'Support');
        config(['reporting.local_launcher' => false]);
        $this->getJson(self::MINE)->assertForbidden();
        config(['reporting.local_launcher' => true]);
        DB::table('directory_links')->delete();
        $this->getJson(self::MINE)->assertForbidden();
    }

    public function test_direct_membership_maintenance_and_expiry(): void
    {
        foreach ([['Support','published',self::OTHER],['Payroll','maintenance',self::OTHER],
            ['Hidden','published',self::OID],['Draft','draft',self::OTHER]] as [$name,$status,$group]) {
            $this->responses->push(['id' => $group, 'displayName' => 'Group']);
            $this->postJson(self::ADMIN, ['name' => $name, 'status' => $status, 'group_ids' => [$group],
                'url' => 'https://example.org/'.$name] + self::APP)->assertNoContent();
        }
        $this->actingAs(User::find(8))->withSession(['sig_apps_oid' => self::OID]);
        $this->responses->push(['id' => self::OID, 'accountEnabled' => true])
            ->push(['value' => [['@odata.type' => '#microsoft.graph.group', 'id' => self::OTHER]]]);
        $this->getJson(self::MINE)->assertOk()->assertJsonCount(2)->assertJsonPath('0.name','Payroll')
            ->assertJsonPath('0.url',null)->assertJsonPath('1.url','https://example.org/Support')
            ->assertJsonMissingPath('1.access_groups');
        $this->getJson(self::MINE)->assertJsonCount(2);
        $this->travel(16)->minutes();
        $this->responses->push([],503);
        $this->getJson(self::MINE)->assertStatus(503);
        $this->responses->push(['id' => self::OID, 'accountEnabled' => false]);
        $this->getJson(self::MINE)->assertExactJson([]);
        $this->actingAs(User::find(7));
        $withdraw = ['revision' => 1, 'status' => 'disabled'] + self::APP;
        $this->putJson(self::ADMIN.'/1', $withdraw)->assertNoContent();
        $this->putJson(self::ADMIN.'/1', $withdraw)->assertStatus(409);
    }
}
