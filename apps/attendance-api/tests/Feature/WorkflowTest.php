<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Workflow\Approvals;
use App\Services\Workflow\WorkflowException;
use App\Services\Workflow\Workflows;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Officer O reports to manager M, who reports to Director D. H and H2 are HR; C1 and C2 are in Corporate Services. */
class WorkflowTest extends TestCase
{
    use \Tests\WorkforceTables;

    private const URL = '/attendance/api/v1';

    private const PEOPLE = ['O' => 'M', 'M' => 'D', 'D' => null, 'H' => 'D', 'H2' => 'D', 'C1' => 'D', 'C2' => 'D', 'X' => null];

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => str_repeat('a', 32), 'attendance.timezone' => 'Pacific/Guadalcanal', 'attendance.mail.driver' => 'off']);
        $this->travelTo('2026-12-28 09:00:00'); // a Monday
        DB::statement('CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, active INTEGER)');
        DB::statement('CREATE TABLE employees(employee_id TEXT PRIMARY KEY, display_name TEXT, department_id INTEGER, position_title TEXT,
            employment_status TEXT, status_hold TEXT, supervisor_id TEXT)');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, role TEXT, employee_id TEXT, email TEXT,
            department_id INTEGER, active INTEGER, auth_source TEXT)');
        DB::statement('CREATE TABLE audit_events(actor TEXT, action TEXT, object_ref TEXT, metadata TEXT, correlation_id TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE settings(key TEXT PRIMARY KEY, value TEXT, updated_by TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE leave_types(id INTEGER PRIMARY KEY, name TEXT, active INTEGER)');
        DB::statement('CREATE TABLE directory_group_approvals(tenant TEXT, group_id TEXT, unit_id INTEGER)');
        DB::statement('CREATE TABLE notifications(id INTEGER PRIMARY KEY, user_id INTEGER, kind TEXT, title TEXT, body TEXT, link TEXT,
            group_key TEXT, count INTEGER DEFAULT 1, read_at TEXT, created_at TEXT, emailed_at TEXT)');
        DB::table('leave_types')->insert([['id' => 1, 'name' => 'Annual', 'active' => 1], ['id' => 2, 'name' => 'Sick', 'active' => 1]]);
        DB::table('departments')->insert([['id' => 1, 'name' => 'Ministry', 'parent_id' => null, 'active' => 1],
            ['id' => 2, 'name' => 'ICT', 'parent_id' => 1, 'active' => 1], ['id' => 9, 'name' => 'Elsewhere', 'parent_id' => null, 'active' => 1]]);
        $this->permissions();
        $this->role('hr', 'organisation', ['leave_admin' => 'RU']);
        $this->role('officer', 'own', []);
        (require database_path('migrations/2026_12_25_000080_workflows.php'))->up();
        foreach (self::PEOPLE as $id => $boss) {
            DB::table('employees')->insert(['employee_id' => $id, 'display_name' => 'Person '.$id, 'department_id' => $id === 'X' ? 9 : 2,
                'employment_status' => 'active', 'supervisor_id' => $boss]);
            $this->u[$id] = $this->account($id, $id[0] === 'H' ? 'hr' : 'officer', $id === 'X' ? 9 : 2);
        }
        $this->u['admin'] = $this->account('admin', 'super_admin', null, false);
        $this->moduleOn(2, 'workflow');
    }

    private function account(string $name, string $role, ?int $unit, bool $employee = true): User
    {
        $id = DB::table('users')->insertGetId(['username' => strtolower($name), 'display_name' => 'Person '.$name, 'role' => $role,
            'employee_id' => $employee ? $name : null, 'department_id' => $unit, 'active' => 1]);

        return User::findOrFail($id);
    }

    private function party(string $kind, string $name, array $members): int
    {
        $this->actingAs($this->u['admin']);
        $id = $this->postJson(self::URL.'/approval-parties', ['unit_id' => 2, 'kind' => $kind, 'name' => $name])->assertCreated()->json('id');
        foreach ($members as $m) {
            $this->postJson(self::URL."/approval-parties/$id/members", ['employee_id' => $m, 'starts_on' => '2026-12-28', 'reference' => 'HR-1'])->assertNoContent();
        }

        return $id;
    }

    /** @param list<array{0: string, 1: string, 2: string, 3?: ?int}> $steps */
    private function publish(string $type, array $steps, int $unit = 2): int
    {
        $this->actingAs($this->u['admin']);
        $id = $this->postJson(self::URL.'/workflows', ['type' => $type, 'unit_id' => $unit])->assertCreated()->json('id');
        $this->putJson(self::URL."/workflows/$id", ['revision' => 1, 'steps' => $this->steps($steps)])->assertNoContent();
        $this->postJson(self::URL."/workflows/$id/publish", ['revision' => 2, 'reference' => 'HR-2'])->assertNoContent();

        return $id;
    }

    private function steps(array $steps): array
    {
        return array_map(fn ($s) => ['name' => $s[0], 'who' => $s[1], 'action' => $s[2], 'party_id' => $s[3] ?? null,
            'leave_type_id' => $s[4] ?? null, 'remind_days' => 2], $steps);
    }

    /** The ICTS leave workflow of the plan: manager, Director, Corporate Services. */
    private function icts(): array
    {
        $director = $this->party('office', 'ICTS Director', ['D']);
        $team = $this->party('team', 'Corporate Services', ['C1', 'C2']);
        $this->publish('leave', [['Manager', 'direct_manager', 'recommend'], ['Director', 'office', 'approve', $director], ['Records', 'team', 'complete', $team]]);

        return [$director, $team];
    }

    private function start(string $who, int $subject = 1, array $more = [], ?User $by = null, string $type = 'leave'): ?int
    {
        return app(Approvals::class)->start($type, $more + ['subject_id' => $subject, 'unit_id' => 2, 'applicant_id' => $who,
            'leave_type_id' => 1, 'title' => 'Leave for '.$who, 'link' => '/leave'], $by ?? $this->u[$who]);
    }

    private function open(int $id): object
    {
        $a = app(Approvals::class);

        return $a->tasks($a->request($id))->firstWhere('status', 'open');
    }

    private function decide(string $who, int $id, string $decision = 'approve', ?string $note = 'because', ?callable $finish = null): string
    {
        return app(Approvals::class)->decide(User::findOrFail($this->u[$who]->id), (int) $this->open($id)->id, $decision, $note, $finish);
    }

    private function refused(string $reason, callable $do): void
    {
        try {
            $do();
        } catch (WorkflowException $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail("Expected $reason");
    }

    public function test_only_the_administrator_and_only_where_the_module_is_on(): void
    {
        $data = ['type' => 'leave', 'unit_id' => 2];
        $this->getJson(self::URL.'/workflows')->assertUnauthorized();
        foreach (['O', 'H'] as $who) {
            $this->actingAs($this->u[$who])->getJson(self::URL.'/workflows')->assertForbidden();
            $this->postJson(self::URL.'/workflows', $data)->assertForbidden();
            $this->postJson(self::URL.'/workflows/1/publish', ['revision' => 1, 'reference' => 'HR-1'])->assertForbidden();
            $this->putJson(self::URL.'/workflows/second-person', ['on' => true])->assertForbidden();
            $this->postJson(self::URL.'/approval-parties', ['unit_id' => 2, 'kind' => 'team', 'name' => 'T'])->assertForbidden();
        }
        $this->actingAs($this->u['admin'])->postJson(self::URL.'/workflows', ['unit_id' => 9] + $data)->assertUnprocessable()->assertJsonPath('error', 'MODULE_OFF');
        $id = $this->postJson(self::URL.'/workflows', $data)->assertCreated()->json('id');
        $this->postJson(self::URL.'/workflows', $data)->assertConflict();
        $this->getJson(self::URL.'/workflows')->assertOk()->assertJsonPath('workflows.0.status', 'draft')->assertJsonCount(2, 'workflows.0.steps')
            ->assertJsonPath('units.0.id', 2)->assertJsonPath('second_person', false);
        $this->assertNull(app(Workflows::class)->for('leave', 2), 'a draft is never used');
        $this->deleteJson(self::URL."/workflows/$id")->assertNoContent();
        $this->assertDatabaseCount('approval_route_steps', 0);
    }

    public function test_a_delegated_role_stays_inside_its_unit(): void
    {
        $this->role('wf', 'organisation', ['workflows' => 'CRU']);
        $this->moduleOn(9, 'workflow');
        $party = $this->party('team', 'ICT team', ['C1']);
        $id = $this->publish('leave', [['Manager', 'direct_manager', 'approve']]);
        $other = $this->account('W', 'wf', 9, false);
        $this->actingAs($other)->getJson(self::URL.'/workflows')->assertOk()->assertJsonCount(0, 'workflows')->assertJsonCount(0, 'parties')->assertJsonCount(1, 'units');
        $this->postJson(self::URL.'/workflows', ['type' => 'leave', 'unit_id' => 2])->assertForbidden();
        $this->postJson(self::URL."/workflows/$id/retire", ['reference' => 'HR-1'])->assertForbidden();
        $this->postJson(self::URL."/workflows/$id/try", ['employee_id' => 'O'])->assertForbidden();
        $this->postJson(self::URL."/approval-parties/$party/members", ['employee_id' => 'X', 'starts_on' => '2026-12-28', 'reference' => 'HR-1'])->assertForbidden();
        $this->putJson(self::URL.'/workflows/second-person', ['on' => true])->assertForbidden();
        $this->getJson(self::URL.'/workflows/people?search=Person')->assertOk()->assertJsonCount(1)->assertJsonPath('0.employee_id', 'X');
    }

    public function test_locks_on_what_can_be_published(): void
    {
        $empty = $this->party('office', 'Empty office', []);
        $id = $this->postJson(self::URL.'/workflows', ['type' => 'leave', 'unit_id' => 2])->json('id');
        $save = fn (array $steps, int $rev = 1) => $this->putJson(self::URL."/workflows/$id", ['revision' => $rev, 'steps' => $this->steps($steps)]);
        $save([])->assertUnprocessable();
        foreach ([
            [['A', 'direct_manager', 'recommend'], ['B', 'hr', 'complete']], // nobody approves
            [['A', 'direct_manager', 'approve', null, 1], ['B', 'hr', 'complete']], // approves one leave type only
            [['A', 'direct_manager', 'approve'], ['B', 'hr', 'recommend']], // ends on advice
            [['A', 'hr', 'complete'], ['B', 'hr', 'approve']],
            [['A', 'new_manager', 'approve']], // not for leave
            [['A', 'office', 'approve']], [['A', 'team', 'approve', $empty]], [['A', 'office', 'approve', 99]],
        ] as $steps) {
            $save($steps)->assertStatus(($steps[0][3] ?? 0) === 99 ? 404 : 422);
        }
        $save([['A', 'office', 'approve', $empty]])->assertNoContent();
        $save([['A', 'hr', 'approve']])->assertConflict(); // an older copy of the draft
        $this->postJson(self::URL."/workflows/$id/publish", ['revision' => 1, 'reference' => 'HR-2'])->assertConflict();
        $this->postJson(self::URL."/workflows/$id/publish", ['revision' => 2, 'reference' => 'HR-2'])->assertUnprocessable()->assertJsonPath('error', 'EMPTY_PARTY');
        $this->postJson(self::URL."/approval-parties/$empty/members", ['employee_id' => 'D', 'starts_on' => '2026-12-29', 'reference' => 'HR-1'])->assertNoContent();
        $this->postJson(self::URL."/workflows/$id/publish", ['revision' => 2, 'reference' => 'HR-2'])->assertUnprocessable(); // starts tomorrow
        $this->travel(1)->days();
        $this->postJson(self::URL."/workflows/$id/publish", ['revision' => 2, 'reference' => 'HR-2'])->assertNoContent();
        $save([['A', 'hr', 'approve']], 2)->assertConflict(); // published: never edited
        $this->deleteJson(self::URL."/workflows/$id")->assertConflict();
        $this->putJson(self::URL."/approval-parties/$empty", ['name' => 'Empty office', 'active' => false])->assertConflict(); // in use
    }

    public function test_second_person_rule_when_switched_on(): void
    {
        $this->actingAs($this->u['admin'])->putJson(self::URL.'/workflows/second-person', ['on' => true])->assertNoContent();
        $id = $this->postJson(self::URL.'/workflows', ['type' => 'leave', 'unit_id' => 2])->json('id');
        $publish = fn (int $rev) => $this->postJson(self::URL."/workflows/$id/publish", ['revision' => $rev, 'reference' => 'HR-2']);
        $publish(1)->assertForbidden()->assertJsonPath('error', 'SAME_PERSON');
        $second = $this->account('second', 'super_admin', null, false);
        // Changing the draft makes the second person its drafter.
        $this->actingAs($second)->putJson(self::URL."/workflows/$id", ['revision' => 1, 'steps' => $this->steps([['A', 'hr', 'approve']])])->assertNoContent();
        $publish(2)->assertForbidden();
        $this->actingAs($this->u['admin']);
        $publish(2)->assertNoContent();
        $this->assertDatabaseHas('audit_events', ['action' => 'settings.workflow_second_person']);
    }

    public function test_offices_have_one_holder_and_teams_many(): void
    {
        $office = $this->party('office', 'Director', ['D']);
        $add = fn (int $id, string $who, string $from, ?string $to = null) => $this->postJson(self::URL."/approval-parties/$id/members",
            ['employee_id' => $who, 'starts_on' => $from, 'ends_on' => $to, 'reference' => 'HR-1']);
        $add($office, 'M', '2027-01-10')->assertConflict();
        $add($office, 'M', '2026-12-01')->assertUnprocessable(); // no back-dating
        $member = DB::table('approval_party_members')->value('id');
        $end = fn (string $day) => $this->postJson(self::URL."/approval-party-members/$member/end", ['last_day' => $day, 'reference' => 'HR-1']);
        $end('2026-12-01')->assertUnprocessable();
        $end('2027-01-09')->assertNoContent();
        $end('2027-02-01')->assertUnprocessable();
        $add($office, 'M', '2027-01-10')->assertNoContent();
        $team = $this->party('team', 'Team', ['C1', 'C2']);
        $add($team, 'C1', '2027-01-10')->assertConflict();
        $this->postJson(self::URL.'/approval-parties', ['unit_id' => 2, 'kind' => 'team', 'name' => 'Team'])->assertUnprocessable();
    }

    public function test_an_officers_request_goes_step_by_step_to_the_named_people(): void
    {
        $this->icts();
        $id = $this->start('O');
        $this->assertSame('M', $this->open($id)->assigned_to);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->u['M']->id, 'kind' => 'approval.waiting']);
        foreach (['D' => 'FORBIDDEN', 'O' => 'SELF', 'H' => 'FORBIDDEN', 'admin' => 'FORBIDDEN'] as $who => $reason) {
            $this->refused($reason, fn () => $this->decide($who, $id)); // the Director cannot take the manager's step
        }
        $this->refused('INVALID', fn () => $this->decide('M', $id, 'reject')); // a manager here only recommends or returns
        $this->assertSame('in_progress', $this->decide('M', $id));
        $this->refused('NOTE_REQUIRED', fn () => $this->decide('D', $id, 'reject', ''));
        $this->assertSame('in_progress', $this->decide('D', $id));
        $task = (int) $this->open($id)->id;
        $finished = 0;
        $finish = function (object $r) use (&$finished) {
            $finished++;
            $this->assertSame('approved', $r->status);
        };
        $this->assertSame('approved', $this->decide('C1', $id, 'approve', null, $finish));
        $this->refused('ALREADY_DECIDED', fn () => app(Approvals::class)->decide($this->u['C2'], $task, 'approve', null, $finish));
        $this->assertSame(1, $finished);
        $this->assertSame(3, DB::table('audit_events')->where('action', 'approval.approve')->count());
    }

    public function test_one_decision_covers_steps_held_by_the_same_person(): void
    {
        $this->icts();
        $id = $this->start('M'); // reports to the Director
        $this->assertSame('Director', $this->open($id)->name);
        $this->assertSame(['skipped', 'open', 'waiting'], app(Approvals::class)->tasks(app(Approvals::class)->request($id))->pluck('status')->all());
        $this->decide('D', $id);
        $this->assertSame('approved', $this->decide('C2', $id));
    }

    public function test_the_director_and_a_team_member_never_decide_their_own(): void
    {
        $this->icts();
        $director = $this->start('D');
        $this->assertTrue((bool) $this->open($director)->needs_review); // no manager recorded
        $this->assertDatabaseHas('notifications', ['user_id' => $this->u['admin']->id, 'kind' => 'approval.review']);
        $member = $this->start('C1', 2);
        $this->decide('D', $member);
        $this->refused('SELF', fn () => $this->decide('C1', $member));
        $this->assertSame('approved', $this->decide('C2', $member));
    }

    public function test_a_failed_final_check_undoes_the_decision(): void
    {
        $this->publish('leave', [['Manager', 'direct_manager', 'approve']]);
        $id = $this->start('O');
        $this->refused('BALANCE', fn () => $this->decide('M', $id, 'approve', null, fn () => throw new WorkflowException('BALANCE', 'Not enough days.')));
        $this->assertSame('open', $this->open($id)->status);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'approval.approve')->count());
    }

    public function test_requester_cannot_approve_and_last_check_needs_someone_new(): void
    {
        $team = $this->party('team', 'Both', ['H', 'H2']);
        $this->publish('leave', [['Approve', 'team', 'approve', $team], ['Check', 'hr', 'complete']]);
        $id = $this->start('O', 1, [], $this->u['H']);
        $this->refused('REQUESTER', fn () => $this->decide('H', $id));
        $this->decide('H2', $id);
        $this->refused('FORBIDDEN', fn () => $this->decide('H2', $id)); // already approved it
        $this->assertSame('approved', $this->decide('H', $id));
    }

    public function test_return_resubmit_cancel_and_old_version(): void
    {
        $this->icts();
        $a = app(Approvals::class);
        $id = $this->start('O');
        $this->assertSame('returned', $this->decide('M', $id, 'return', 'Change the dates'));
        $old = (int) $a->request($id)->route_id;
        $this->publish('leave', [['HR only', 'hr', 'approve']]); // a new version meanwhile
        $a->resubmit($id, $this->u['O']);
        $this->assertSame($old, (int) $a->request($id)->route_id);
        $this->assertSame('M', $this->open($id)->assigned_to);
        $this->assertDatabaseCount('approval_tasks', 6); // the first round is kept
        $this->refused('NOT_RETURNED', fn () => $a->resubmit($id, $this->u['O']));
        $new = $this->start('O', 2);
        $this->assertSame('hr', $this->open($new)->who);
        $a->cancel($id, $this->u['O']);
        $this->refused('ALREADY_DECIDED', fn () => $a->cancel($id, $this->u['O']));
        $this->assertSame(0, DB::table('approval_tasks')->where('request_id', $id)->whereIn('status', ['open', 'waiting'])->count());
        $this->assertSame('rejected', $this->decide('H', $new, 'reject'));
    }

    public function test_lost_office_goes_to_review_and_is_reassigned_with_care(): void
    {
        [$office] = $this->icts();
        $a = app(Approvals::class);
        $id = $this->start('M');
        DB::table('approval_party_members')->where('party_id', $office)->update(['ends_on' => '2026-12-28']);
        $this->travel(1)->days();
        $this->refused('FORBIDDEN', fn () => $this->decide('D', $id));
        $this->assertSame(['review' => 1, 'reminded' => 0, 'late' => 0], $a->sweep());
        $this->assertSame(0, $a->sweep()['review']);
        $task = (int) $this->open($id)->id;
        $this->refused('FORBIDDEN', fn () => $a->reassign($this->u['H'], $task, 'H2', 'x'));
        $this->refused('NOT_ELIGIBLE', fn () => $a->reassign($this->u['admin'], $task, 'M', 'the applicant'));
        DB::table('users')->where('id', $this->u['X']->id)->update(['active' => 0]);
        $this->refused('NOT_ELIGIBLE', fn () => $a->reassign($this->u['admin'], $task, 'X', 'no login'));
        $a->reassign($this->u['admin'], $task, 'H', 'Acting Director');
        $this->refused('FORBIDDEN', fn () => $this->decide('D', $id));
        $this->assertSame('in_progress', $this->decide('H', $id));
        $this->assertDatabaseHas('audit_events', ['action' => 'approval.reassigned']);
    }

    public function test_stand_ins_decide_for_the_person_and_are_recorded(): void
    {
        $this->icts();
        $id = $this->start('O');
        $stand = fn (string $who) => DB::table('acting_supervisors')->insert(['supervisor_user_id' => $this->u['M']->id,
            'acting_user_id' => $this->u[$who]->id, 'starts_on' => '2026-12-28', 'ends_on' => '2026-12-28']);
        $this->refused('FORBIDDEN', fn () => $this->decide('X', $id));
        $stand('O');
        $this->refused('SELF', fn () => $this->decide('O', $id));
        $stand('X');
        $this->travel(1)->days();
        $this->refused('FORBIDDEN', fn () => $this->decide('X', $id)); // the period is over
        $this->travel(-1)->days();
        $this->decide('X', $id);
        $this->assertDatabaseHas('approval_tasks', ['decided_by' => $this->u['X']->id, 'acting_for' => $this->u['M']->id]);
    }

    public function test_time_reminds_but_never_decides(): void
    {
        $this->publish('leave', [['Manager', 'direct_manager', 'approve']]);
        $id = $this->start('O'); // due Wednesday
        $a = app(Approvals::class);
        $none = ['review' => 0, 'reminded' => 0, 'late' => 0];
        $this->assertSame($none, $a->sweep());
        $this->travelTo('2026-12-31 09:00:00');
        $this->assertEquals(['reminded' => 1] + $none, $a->sweep());
        $this->assertSame($none, $a->sweep());
        $this->travelTo('2027-01-09 09:00:00'); // a Saturday
        $this->assertSame($none, $a->sweep());
        $this->travelTo('2027-01-11 09:00:00');
        $this->assertSame(1, $a->sweep()['late']);
        $this->travelTo('2027-06-01 09:00:00');
        $this->assertSame($none, $a->sweep());
        $this->assertSame('in_progress', $a->request($id)->status);
        $this->assertSame('approved', $this->decide('M', $id)); // late, but still theirs
    }

    public function test_leave_type_steps_inheritance_and_the_module_switch(): void
    {
        $this->publish('leave', [['Sick note', 'hr', 'recommend', null, 2], ['Manager', 'direct_manager', 'approve']]);
        $this->assertSame('Manager', $this->open($this->start('O'))->name);
        $this->assertSame('Sick note', $this->open($this->start('O', 2, ['leave_type_id' => 2]))->name);
        DB::table('departments')->insert(['id' => 3, 'name' => 'Below ICT', 'parent_id' => 2, 'active' => 1]);
        $this->assertNotNull(app()->make(Workflows::class)->for('leave', 3));
        $this->assertNull(app(Workflows::class)->for('leave', 1)); // not upwards
        $this->assertNull(app(Workflows::class)->for('manager_change', 2));
        DB::table('unit_modules')->where('module', 'workflow')->update(['enabled' => 0]);
        $this->assertNull($this->start('O', 3)); // new requests keep the present steps
        $this->assertSame('in_progress', $this->decide('H', 2)); // open ones can still be finished
    }

    public function test_manager_change_needs_the_new_manager_then_hr(): void
    {
        $role = DB::table('roles')->where('code', 'hr')->value('id');
        DB::table('role_permissions')->insert(['role_id' => $role, 'module' => 'directory_changes', 'can_update' => 1]);
        $this->publish('manager_change', [['Accept', 'new_manager', 'recommend'], ['HR', 'hr', 'approve']]);
        $id = $this->start('O', 1, ['new_manager_id' => 'C1', 'leave_type_id' => null], User::findOrFail($this->u['H']->id), 'manager_change');
        $this->decide('C1', $id);
        $this->refused('REQUESTER', fn () => $this->decide('H', $id));
        $this->assertSame('approved', $this->decide('H2', $id));
        $declined = $this->start('O', 2, ['new_manager_id' => 'C1', 'leave_type_id' => null], $this->u['H'], 'manager_change');
        $this->assertSame('rejected', $this->decide('C1', $declined, 'reject'));
        // A new manager with no login: nobody can accept, so it waits for review.
        DB::table('users')->where('id', $this->u['C2']->id)->update(['active' => 0]);
        $this->assertTrue((bool) $this->open($this->start('O', 3, ['new_manager_id' => 'C2', 'leave_type_id' => null], $this->u['H'], 'manager_change'))->needs_review);
    }

    public function test_try_it_shows_the_people_and_saves_nothing(): void
    {
        $this->icts();
        $route = DB::table('approval_routes')->value('id');
        $try = fn (string $who) => $this->postJson(self::URL."/workflows/$route/try", ['employee_id' => $who, 'leave_type_id' => 1])->assertOk();
        $try('O')->assertJsonPath('covered', true)->assertJsonPath('steps.0.people.0', 'Person M')->assertJsonPath('steps.2.count', 2);
        $try('M')->assertJsonPath('steps.0.skipped', true);
        $try('D')->assertJsonPath('steps.1.needs_review', true);
        $try('X')->assertJsonPath('covered', false);
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('notifications', 0);
    }
}
