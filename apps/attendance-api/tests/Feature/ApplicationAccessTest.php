<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Identity\ApplicationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\DirectoryTestCase;

/**
 * Ministries 1 and 2. A (ministry 1) is linked and has a login (8); D (ministry 1) has a disabled login (9);
 * C is in ministry 2; the admin (7) has no Entra identity and no ministry.
 */
class ApplicationAccessTest extends DirectoryTestCase
{
    private const API = '/attendance/api/v1/application-access';

    private const GROUP = 'cccccccc-0000-4000-8000-000000000001';

    private const GROUP2 = 'cccccccc-0000-4000-8000-000000000002';

    private const THIRD = 'aaaaaaaa-0000-4000-8000-000000000003';

    protected function setUp(): void
    {
        parent::setUp();
        config(['reporting.tenant_id' => null, 'attendance.entra.tenant_id' => self::OTHER]);
        DB::statement('ALTER TABLE users ADD COLUMN password TEXT');
        DB::statement('CREATE TABLE IF NOT EXISTS sessions(id TEXT PRIMARY KEY, user_id INTEGER, ip_address TEXT, user_agent TEXT, payload TEXT, last_activity INTEGER)');
        DB::statement('CREATE TABLE settings(key TEXT PRIMARY KEY, value TEXT, updated_by TEXT, updated_at TEXT)');
        (require database_path('migrations/2026_12_26_000110_application_access.php'))->up();
        (require database_path('migrations/2026_12_26_000120_access_group_per_ministry.php'))->up();
        $this->role('officer', 'own', []);
        (require database_path('migrations/2026_12_25_000080_workflows.php'))->up();
        $this->role('hr', 'organisation', ['people' => 'CRU']);
        DB::table('users')->where('id', 7)->update(['auth_source' => 'local']);
        DB::table('users')->where('id', 8)->update(['auth_source' => 'local', 'password' => Hash::make('right-password')]);
        $this->link(self::OID, 'A');
    }

    private function link(string $oid, string $employee): void
    {
        DB::table('directory_links')->insert(['tenant_id' => self::OTHER, 'object_id' => $oid, 'employee_id' => $employee,
            'approval_reference' => 'HR-1', 'created_by' => 7, 'created_at' => now()]);
    }

    private function user(string $id, bool $enabled = true): array
    {
        return ['@odata.type' => '#microsoft.graph.user', 'id' => $id, 'displayName' => 'P '.substr($id, -1), 'mail' => null, 'accountEnabled' => $enabled];
    }

    /** What Entra answers next: the group, then its members. */
    private function entra(array $members, array $group = [], array $page = []): void
    {
        $this->responses->push($group + ['id' => self::GROUP, 'displayName' => 'GrpSIGWorkforce', 'securityEnabled' => true, 'onPremisesSyncEnabled' => true])
            ->push($page + ['value' => $members]);
    }

    private function data(array $change = []): array
    {
        return $change + ['unit_id' => 1, 'group_id' => self::GROUP, 'mode' => 'monitor', 'interval_minutes' => 15, 'max_age_hours' => 24,
            'reference' => 'ICTS-1'];
    }

    private function setUpGroup(array $members, array $change = []): string
    {
        $this->entra($members, ['id' => $change['group_id'] ?? self::GROUP]);

        return self::API.'/'.$this->postJson(self::API, $this->data($change))->assertCreated()->json('id');
    }

    private function decision(int $user): string
    {
        app(ApplicationAccess::class)->observe(User::findOrFail($user), 'password');

        return implode(' ', (array) DB::table('access_checks')->orderByDesc('id')->first(['outcome', 'reason']));
    }

    public function test_only_the_administrator(): void
    {
        $one = $this->setUpGroup([]);
        $hr = DB::table('users')->insertGetId(['role' => 'hr', 'active' => true, 'username' => 'hr', 'department_id' => 1]);
        foreach ([8, $hr] as $id) {
            $this->actingAs(User::findOrFail($id));
            $this->getJson(self::API)->assertForbidden();
            $this->getJson($one)->assertForbidden();
            $this->postJson(self::API, $this->data(['unit_id' => 2]))->assertForbidden();
            $this->putJson($one, $this->data(['revision' => 1]))->assertForbidden();
            $this->deleteJson($one, ['reference' => 'ICTS-1'])->assertForbidden();
            $this->putJson(self::API.'/emergency', ['user_id' => null, 'reference' => 'ICTS-1'])->assertForbidden();
            $this->postJson(self::API.'/test', ['group_id' => self::GROUP])->assertForbidden();
            $this->postJson($one.'/sync')->assertForbidden();
        }
        $this->assertDatabaseCount('application_access', 1);
    }

    public function test_settings_are_checked_in_entra_and_enforcing_is_not_available(): void
    {
        $this->postJson(self::API, $this->data(['mode' => 'enforced']))->assertUnprocessable();
        $this->entra([], ['securityEnabled' => false]);
        $this->postJson(self::API, $this->data())->assertUnprocessable()->assertJsonPath('error', 'NOT_SECURITY_GROUP');
        $this->responses->push([], 404);
        $this->postJson(self::API.'/test', ['group_id' => self::GROUP])->assertUnprocessable()->assertJsonPath('error', 'GROUP_NOT_FOUND');
        $this->entra([$this->user(self::OID), ['@odata.type' => '#microsoft.graph.group', 'id' => self::THIRD]]);
        $this->postJson(self::API.'/test', ['group_id' => self::GROUP])->assertOk()->assertJson(['name' => 'GrpSIGWorkforce', 'members' => 1, 'nested' => 1]);
        $this->assertDatabaseCount('application_access', 0);
        $one = $this->setUpGroup([$this->user(self::OID)]);
        $this->putJson($one, $this->data(['revision' => 1, 'mode' => 'off']))->assertNoContent(); // same group: Entra not asked again
        $this->putJson($one, $this->data(['revision' => 1]))->assertConflict(); // an older copy of the page
        $this->putJson($one, $this->data(['revision' => 2, 'mode' => 'enforced']))->assertUnprocessable();
        $this->assertDatabaseHas('application_access', ['mode' => 'off', 'unit_id' => 1]);
        $this->assertStringNotContainsString('P 1', DB::table('application_access')->value('snapshot'));
    }

    public function test_one_group_for_each_ministry(): void
    {
        DB::table('departments')->insert(['id' => 3, 'name' => 'Division', 'parent_id' => 1, 'active' => 1]);
        $this->postJson(self::API, $this->data(['unit_id' => 3]))->assertUnprocessable()->assertJsonPath('error', 'NOT_A_MINISTRY');
        $this->postJson(self::API, array_diff_key($this->data(), ['unit_id' => 1]))->assertUnprocessable(); // whole of government only on purpose
        $one = $this->setUpGroup([$this->user(self::OID)]);
        $this->postJson(self::API, $this->data(['group_id' => self::GROUP2]))->assertConflict()->assertJsonPath('error', 'MINISTRY_HAS_GROUP');
        $this->postJson(self::API, $this->data(['unit_id' => 2]))->assertConflict()->assertJsonPath('error', 'GROUP_IN_USE');
        $two = $this->setUpGroup([$this->user(self::THIRD)], ['unit_id' => 2, 'group_id' => self::GROUP2, 'mode' => 'off']);
        $this->putJson($two, $this->data(['revision' => 1]))->assertConflict()->assertJsonPath('error', 'GROUP_IN_USE');
        $this->setUpGroup([], ['unit_id' => null, 'group_id' => self::THIRD]);
        $this->postJson(self::API, $this->data(['unit_id' => null, 'group_id' => self::OID]))->assertConflict();
        $this->getJson(self::API)->assertOk()->assertJsonCount(3, 'groups')->assertJsonPath('groups.0.ministry', null)
            ->assertJsonPath('groups.1.members', 1)->assertJsonPath('ministries', []);
        $this->deleteJson($two)->assertUnprocessable();
        $this->deleteJson($two, ['reference' => 'ICTS-2'])->assertNoContent();
        $this->getJson($two)->assertNotFound();
        $this->getJson(self::API)->assertJsonPath('ministries.0.id', 2);
        $this->getJson($one)->assertOk();
        $this->assertSame(1, DB::table('audit_events')->where('action', 'access.group_removed')->count());
    }

    public function test_a_person_needs_the_group_of_their_own_ministry(): void
    {
        $this->link(self::THIRD, 'C');
        DB::table('users')->insert(['id' => 10, 'role' => 'officer', 'active' => true, 'username' => 'c', 'employee_id' => 'C', 'auth_source' => 'local']);
        $one = $this->setUpGroup([$this->user(self::OID), $this->user(self::THIRD)]);
        // C's ministry has not started: nothing is judged or recorded, although C is in the other ministry's group.
        app(ApplicationAccess::class)->observe(User::findOrFail(10), 'password');
        $this->assertDatabaseCount('access_checks', 0);
        $c = $this->getJson($one)->assertOk()->json();
        $this->assertSame([[], ['other_ministry', 'no_supervisor']], [array_diff($c['members'][0]['issues'], ['no_supervisor']), $c['members'][1]['issues']]);
        $two = $this->setUpGroup([], ['unit_id' => 2, 'group_id' => self::GROUP2]);
        $this->assertSame('denied OTHER_MINISTRY', $this->decision(10));
        $this->assertSame('allowed MEMBER', $this->decision(8));
        $this->assertSame(['c'], array_column(array_filter($this->getJson($two)->json('outside'), fn ($o) => ! $o['central']), 'username'));
        // Sign-ins are listed with their own ministry.
        $this->assertSame(['c'], array_column($this->getJson($two)->json('checks'), 'username'));
        $this->assertSame(['local'], array_column($this->getJson($one)->json('checks'), 'username'));
        // The whole-of-government group is enough for any ministry.
        $this->setUpGroup([$this->user(self::THIRD)], ['unit_id' => null, 'group_id' => self::THIRD]);
        $this->assertSame('allowed CENTRAL_MEMBER', $this->decision(10));
        // Moving ministry changes which group counts.
        DB::table('application_access')->whereNull('unit_id')->delete();
        DB::table('employees')->where('employee_id', 'C')->update(['department_id' => 1]);
        $this->assertSame('allowed MEMBER', $this->decision(10));
        DB::table('employees')->where('employee_id', 'C')->update(['department_id' => null]);
        $this->assertSame('pending NO_MINISTRY', $this->decision(10));
    }

    public function test_one_ministrys_fault_does_not_touch_another(): void
    {
        $this->link(self::THIRD, 'C');
        DB::table('users')->insert(['id' => 10, 'role' => 'officer', 'active' => true, 'username' => 'c', 'employee_id' => 'C', 'auth_source' => 'local']);
        $this->setUpGroup([$this->user(self::OID)], ['max_age_hours' => 1]);
        $this->setUpGroup([$this->user(self::THIRD)], ['unit_id' => 2, 'group_id' => self::GROUP2, 'max_age_hours' => 1]);
        $this->travel(2)->hours();
        $this->entra([$this->user(self::THIRD)], ['id' => self::GROUP2]); // read in order of name: Other, then SIG ICT
        $this->responses->push([], 503);
        $this->assertSame(['GRAPH_UNAVAILABLE'], array_values(app(ApplicationAccess::class)->syncDue()));
        $this->assertSame('unverified LIST_TOO_OLD', $this->decision(8));
        $this->assertSame('allowed MEMBER', $this->decision(10));
    }

    public function test_comparison(): void
    {
        $this->link(self::THIRD, 'D');
        DB::table('employees')->where('employee_id', 'A')->update(['supervisor_id' => 'E']);
        $c = $this->getJson($this->setUpGroup([$this->user(self::OID), $this->user(self::OTHER, false), $this->user(self::THIRD)]))->assertOk()->json();
        $this->assertSame([[], ['disabled', 'no_employee'], ['no_login', 'no_supervisor']], array_column($c['members'], 'issues'));
        $this->assertSame('local', $c['members'][0]['login']);
        $this->assertSame('Employee E', $c['members'][0]['supervisor']);
        $this->assertSame([['admin', true, true, 'NO_ENTRA_IDENTITY']], array_map(fn ($o) => [$o['username'], $o['privileged'], $o['central'], $o['reason']], $c['outside']));
    }

    public function test_each_decision(): void
    {
        $one = $this->setUpGroup([$this->user(self::OID)]);
        $emergency = fn (?int $id) => $this->putJson(self::API.'/emergency', ['user_id' => $id, 'reference' => 'ICTS-1']);
        $this->assertSame('allowed MEMBER', $this->decision(8));
        $this->assertSame('denied NO_ENTRA_IDENTITY', $this->decision(7));
        $emergency(8)->assertUnprocessable(); // not an Administrator
        $emergency(7)->assertNoContent();
        $this->assertSame('allowed EMERGENCY', $this->decision(7));
        DB::table('users')->where('id', 7)->update(['role' => 'officer']); // no longer an Administrator
        $this->assertSame('denied NO_ENTRA_IDENTITY', $this->decision(7));
        DB::table('users')->where('id', 7)->update(['role' => 'super_admin', 'entra_object_id' => self::OID]);
        $emergency(null)->assertNoContent();
        $this->assertSame('pending NOT_LINKED', $this->decision(7));
        DB::table('users')->where('id', 7)->update(['entra_object_id' => self::OTHER]);
        $this->assertSame('denied NOT_MEMBER', $this->decision(7));
        DB::table('users')->where('id', 8)->update(['entra_object_id' => self::OTHER]);
        $this->assertSame('denied IDENTITY_CONFLICT', $this->decision(8));
        DB::table('users')->where('id', 8)->update(['entra_object_id' => null]);
        DB::table('employees')->where('employee_id', 'A')->update(['status_hold' => 'disabled']);
        $this->assertSame('denied EMPLOYEE_INACTIVE', $this->decision(8));
        DB::table('employees')->where('employee_id', 'A')->update(['status_hold' => null]);
        $this->entra([$this->user(self::OID, false)]);
        $this->postJson($one.'/sync')->assertNoContent();
        $this->assertSame('denied DISABLED_IN_ENTRA', $this->decision(8));
        $this->entra([$this->user(self::THIRD)]);
        $this->postJson($one.'/sync')->assertNoContent();
        $this->assertSame('denied REMOVED', $this->decision(8));
        $this->travel(25)->hours();
        $this->assertSame('unverified LIST_TOO_OLD', $this->decision(8));
    }

    public function test_a_failed_or_partial_read_removes_nobody(): void
    {
        $one = $this->setUpGroup([$this->user(self::OID), $this->user(self::OTHER)]);
        $next = 'https://graph.example/v1.0/groups/'.self::GROUP.'/members?page=2';
        foreach ([
            'GRAPH_UNAVAILABLE' => function () use ($next) {
                $this->entra([$this->user(self::OID)], [], ['@odata.nextLink' => $next]);
                $this->responses->push([], 503);
            },
            'GRAPH_INCOMPLETE' => fn () => $this->entra([['accountEnabled' => null] + $this->user(self::OID)]),
            'GROUP_EMPTY' => fn () => $this->entra([]),
            'ACCESS_REFUSED' => fn () => $this->responses->push([], 403),
        ] as $reason => $answer) {
            $answer();
            $this->postJson($one.'/sync')->assertUnprocessable()->assertJsonPath('error', $reason);
            $c = $this->getJson($one)->assertOk()->json();
            $this->assertCount(2, $c['members'], $reason);
            $this->assertSame([], $c['removed']);
            $this->assertNotNull($c['group']['failure']);
        }
        $this->entra([$this->user(self::OID)], [], ['@odata.nextLink' => 'https://elsewhere.example/members?x']);
        $this->postJson($one.'/sync')->assertUnprocessable()->assertJsonPath('error', 'GRAPH_INCOMPLETE');
        $this->entra([$this->user(self::OID)], [], ['@odata.nextLink' => $next]);
        $this->responses->push(['value' => [$this->user(self::THIRD)]]);
        $this->postJson($one.'/sync')->assertNoContent();
        $c = $this->getJson($one)->json();
        $this->assertCount(2, $c['members']);
        $this->assertSame(['P 2'], array_column($c['removed'], 'name'));
        $this->assertNull($c['group']['failure']);
    }

    public function test_the_schedule_follows_the_interval_and_the_mode(): void
    {
        $access = app(ApplicationAccess::class);
        $this->assertSame([], $access->syncDue()); // not set up
        $id = (int) basename($this->setUpGroup([$this->user(self::OID)]));
        $sent = count(Http::recorded());
        $access->syncDue();
        $this->assertCount($sent, Http::recorded()); // not due
        $this->travel(16)->minutes();
        $this->entra([$this->user(self::OID)]);
        $this->assertSame([], $access->syncDue());
        $this->assertCount($sent + 2, Http::recorded());
        $this->assertSame(0, DB::table('audit_events')->where('action', 'access.synced')->count()); // nothing changed
        DB::table('application_access')->update(['mode' => 'off']);
        $this->travel(1)->days();
        $access->syncDue();
        $this->assertCount($sent + 2, Http::recorded());
        config(['attendance.entra.tenant_id' => self::THIRD]);
        $this->assertSame('TENANT_CHANGED', $access->sync($id, 'user:admin'));
    }

    public function test_monitoring_never_blocks_a_sign_in(): void
    {
        auth()->logout();
        $login = fn () => $this->postJson('/attendance/api/v1/login', ['username' => 'local', 'password' => 'right-password']);
        $login()->assertOk(); // not set up: nothing recorded
        $this->assertDatabaseCount('access_checks', 0);
        $this->actingAs(User::findOrFail(7));
        $this->setUpGroup([$this->user(self::OTHER)]);
        $login()->assertOk();
        $this->assertDatabaseHas('access_checks', ['username' => 'local', 'method' => 'password', 'outcome' => 'denied', 'reason' => 'NOT_MEMBER', 'unit_id' => 1]);
        DB::table('application_access')->update(['snapshot' => 'damaged']);
        $login()->assertOk();
        DB::statement('DROP TABLE application_access');
        $login()->assertOk();
    }

    public function test_the_existing_group_moves_to_its_ministry(): void
    {
        $move = require database_path('migrations/2026_12_26_000120_access_group_per_ministry.php');
        $this->setUpGroup([$this->user(self::OID)]);
        $this->putJson(self::API.'/emergency', ['user_id' => 7, 'reference' => 'ICTS-1'])->assertNoContent();
        $move->down();
        $this->assertDatabaseHas('application_access', ['emergency_user_id' => 7]);
        DB::table('departments')->insert(['id' => 3, 'name' => 'Division', 'parent_id' => 2, 'active' => 1]);
        DB::table('reporting_groups')->update(['unit_id' => 3]);
        $move->up();
        $this->assertDatabaseHas('application_access', ['unit_id' => 2, 'group_id' => self::GROUP]);
        $this->assertSame(7, app(ApplicationAccess::class)->emergency());
    }
}
