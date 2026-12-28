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
        (require database_path('migrations/2026_12_26_000100_notification_delivery.php'))->up();
        $this->permissions();
        $this->role('hr', 'organisation', ['leave_admin' => 'RU']);
        $this->role('officer', 'own', []);
        (require database_path('migrations/2026_12_25_000080_workflows.php'))->up();
        (require database_path('migrations/2026_12_26_000160_workflow_starts_after.php'))->up();
        (require database_path('migrations/2026_12_27_000170_leave_workflow_checks.php'))->up();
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

    private function party(string $kind, string $name, array $members, int $unit = 2): int
    {
        $this->actingAs($this->u['admin']);
        $id = $this->postJson(self::URL.'/approval-parties', ['unit_id' => $unit, 'kind' => $kind, 'name' => $name])->assertCreated()->json('id');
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
            'leave_type_id' => $s[4] ?? null, 'skip_party_id' => $s[5] ?? null, 'remind_days' => 2], $steps);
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
        // An office can be prepared where the module is still off.
        $this->postJson(self::URL.'/approval-parties', ['unit_id' => 9, 'kind' => 'office', 'name' => 'Early office'])->assertCreated();
        $id = $this->postJson(self::URL.'/workflows', $data)->assertCreated()->json('id');
        $this->postJson(self::URL.'/workflows', $data)->assertConflict();
        $this->getJson(self::URL.'/workflows')->assertOk()->assertJsonPath('workflows.0.status', 'draft')->assertJsonCount(2, 'workflows.0.steps')
            ->assertJsonPath('units.0.id', 2)->assertJsonPath('second_person', false);
        $this->assertNull(app(Workflows::class)->for('leave', 2), 'a draft is never used');
        $this->deleteJson(self::URL."/workflows/$id")->assertNoContent();
        $this->assertDatabaseCount('approval_route_steps', 0);
    }

    public function test_the_page_says_whose_workflow_each_unit_uses(): void
    {
        $this->publish('leave', [['Manager', 'direct_manager', 'approve']]);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $places = collect($this->getJson(self::URL.'/workflows')->assertOk()->json('places'));
        $this->assertGreaterThan(1, $places->count());
        foreach (['leave', 'manager_change'] as $type) {
            foreach ($places as $p) {
                $route = app(Workflows::class)->for($type, $p['id']); // the page and the engine must agree
                $this->assertSame($route ? (int) $route->unit_id : null, $p['uses'][$type]['unit_id'] ?? null, $p['name']);
            }
        }
        $this->assertSame(2, $places->firstWhere('id', 2)['uses']['leave']['unit_id']);
    }

    public function test_a_delegated_role_stays_inside_its_unit(): void
    {
        $this->role('wf', 'organisation', ['workflows' => 'CRU']);
        $this->moduleOn(9, 'workflow');
        $party = $this->party('team', 'ICT team', ['C1']);
        $id = $this->publish('leave', [['Manager', 'direct_manager', 'approve']]);
        $other = $this->account('W', 'wf', 9, false);
        $this->actingAs($other)->getJson(self::URL.'/workflows')->assertOk()->assertJsonCount(0, 'workflows')->assertJsonCount(0, 'parties')->assertJsonCount(1, 'units')
            ->assertJsonCount(1, 'places')->assertJsonPath('places.0.id', 9)->assertJsonPath('places.0.uses.leave', null);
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

    public function test_icts_leave_draft_with_two_approvals_and_hr_completion(): void
    {
        $director = $this->party('office', 'Director', ['D']);
        $this->publish('leave', [
            ['Manager approves', 'direct_manager', 'approve'],
            ['Director Approval', 'office', 'approve', $director],
            ['HR checks and completes', 'hr', 'complete'],
        ]);
        $leave = $this->start('O');
        $this->assertSame('M', $this->open($leave)->assigned_to);
        $this->refused('FORBIDDEN', fn () => $this->decide('D', $leave));
        $this->assertSame('in_progress', $this->decide('M', $leave));
        $this->assertSame('D', $this->open($leave)->assigned_to);
        $this->assertSame('in_progress', $this->decide('D', $leave));
        $this->refused('FORBIDDEN', fn () => $this->decide('C1', $leave));
        $this->assertSame('approved', $this->decide('H', $leave));
        $this->assertDatabaseCount('approval_requests', 1);
    }

    /** Phase 5B is not a configurable request type yet. Seed its proposed route only in the isolated test database. */
    private function passageFixture(): void
    {
        DB::table('departments')->insert([['id' => 3, 'name' => 'Finance', 'parent_id' => 1, 'active' => 1],
            ['id' => 4, 'name' => 'Payroll', 'parent_id' => 1, 'active' => 1]]);
        $route = DB::table('approval_routes')->insertGetId([
            'request_type' => 'holiday_passage', 'unit_id' => 2, 'status' => 'published', 'version' => 1,
            'drafted_by' => $this->u['admin']->id, 'drafted_at' => Workflows::now(),
        ]);
        foreach ([[3, 'Finance', 'F', 'approve'], [4, 'Payroll', 'P', 'complete']] as [$unit, $name, $employee, $action]) {
            DB::table('employees')->insert(['employee_id' => $employee, 'display_name' => $name.' officer',
                'department_id' => $unit, 'employment_status' => 'active']);
            $this->u[$employee] = $this->account($employee, 'officer', $unit);
            $party = $this->party('team', $name, [$employee], $unit);
            DB::table('approval_route_steps')->insert(['route_id' => $route, 'position' => $unit - 2,
                'name' => $name, 'who' => 'team', 'party_id' => $party, 'action' => $action]);
        }
    }

    public function test_annual_leave_finishes_before_separate_cross_unit_passage_processing(): void
    {
        $this->passageFixture();
        $this->icts();
        $engine = app(Approvals::class);
        $leave = $this->start('O');
        $this->assertSame('M', $this->open($leave)->assigned_to);
        $this->assertSame('in_progress', $this->decide('M', $leave));
        $this->assertSame('D', $this->open($leave)->assigned_to);
        $this->assertSame('in_progress', $this->decide('D', $leave));
        $this->refused('FORBIDDEN', fn () => $this->decide('F', $leave));
        $this->assertSame('approved', $this->decide('C1', $leave));
        $final = $engine->request($leave);
        $this->assertNotNull($final->finished_at);
        $this->assertDatabaseMissing('approval_requests', ['request_type' => 'holiday_passage']);

        // Simulate a separate eligibility decision for this completed leave only.
        $passage = $this->start('O', $leave, ['leave_type_id' => null, 'title' => 'Holiday Passage',
            'link' => '/test-passage'], type: 'holiday_passage');
        $this->assertSame('Finance', $this->open($passage)->name);
        $this->refused('FORBIDDEN', fn () => $this->decide('P', $passage));
        $this->refused('FORBIDDEN', fn () => $this->decide('C1', $passage));
        $this->assertSame('returned', $this->decide('F', $passage, 'return', 'Missing evidence'));
        $this->assertEquals($final, $engine->request($leave));
        $engine->resubmit($passage, $this->u['O']);
        $this->assertSame('in_progress', $this->decide('F', $passage));
        $task = $this->open($passage);
        $this->assertSame('Payroll', $task->name);
        $this->refused('FORBIDDEN', fn () => $this->decide('F', $passage));
        $this->assertSame('approved', $this->decide('P', $passage, 'approve', 'TEST-PAY-001'));
        $this->refused('ALREADY_DECIDED', fn () => $engine->decide($this->u['P'], $task->id, 'approve'));
        $this->assertEquals($final, $engine->request($leave));
        $this->assertDatabaseCount('approval_requests', 2);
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

    private function leaveTables(): void
    {
        DB::statement('CREATE TABLE shifts(id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE shift_assignments(employee_id TEXT, deleted_at TEXT, effective_from TEXT, effective_to TEXT)');
        DB::statement('CREATE TABLE public_holidays(holiday_date TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE leave_entitlements(employee_id TEXT, leave_type_id INTEGER, year INTEGER)');
        DB::statement('CREATE TABLE leave_and_duty(id INTEGER PRIMARY KEY, employee_id TEXT, start_date TEXT, end_date TEXT,
            category TEXT, approval_reference TEXT, created_by INTEGER, leave_type_id INTEGER, days INTEGER, leave_request_id INTEGER UNIQUE,
            cancelled_at TEXT, cancelled_by INTEGER, created_at TEXT)');
        DB::statement('CREATE TABLE leave_requests(id INTEGER PRIMARY KEY, annual_form TEXT, employee_id TEXT, leave_type_id INTEGER, start_date TEXT,
            end_date TEXT, days INTEGER, reason TEXT, status TEXT, requested_by INTEGER, created_at TEXT,
            supervisor_decided_by INTEGER, supervisor_decided_at TEXT, supervisor_note TEXT, hr_decided_by INTEGER, hr_decided_at TEXT,
            hr_note TEXT, cancelled_by INTEGER, cancelled_at TEXT, cancel_note TEXT)');
        (require database_path('migrations/2026_12_26_000130_leave_request_versions.php'))->up();
        foreach (['code TEXT', 'tracks_balance INTEGER', 'default_days INTEGER', 'hr_approval INTEGER'] as $field) {
            DB::statement("ALTER TABLE leave_types ADD COLUMN $field");
        }
        DB::table('leave_types')->where('id', 1)->update(['code' => 'annual', 'tracks_balance' => 1, 'default_days' => 5, 'hr_approval' => 1]);
        DB::table('leave_types')->where('id', 2)->update(['code' => 'sick']);
        DB::table('role_permissions')->insert(['role_id' => DB::table('roles')->where('code', 'officer')->value('id'),
            'module' => 'self_service', 'can_read' => 1, 'can_create' => 1]);
        DB::table('role_permissions')->insert(['role_id' => DB::table('roles')->where('code', 'officer')->value('id'),
            'module' => 'my_leave', 'can_read' => 1, 'can_create' => 1]);
        config(['attendance.calendar.driver' => 'off']);
    }

    private function publishAnnual(): void
    {
        $director = $this->party('office', 'Director', ['D']);
        $team = $this->party('team', 'ICT Corporate Services', ['C1', 'C2']);
        $this->publish('leave', [['Manager', 'direct_manager', 'approve'], ['Director', 'office', 'approve', $director],
            ['Review', 'team', 'recommend', $team, 1], ['HR', 'hr', 'complete']]);
    }

    private function submitLeave(string $who = 'O', int $type = 1, string $date = '2026-12-29'): int
    {
        return $this->actingAs($this->u[$who])->postJson(self::URL.'/me/leave-requests',
            ['leave_type_id' => $type, 'start_date' => $date, 'end_date' => $date])->assertCreated()->json('id');
    }

    private function inbox(string $who): array
    {
        return $this->actingAs($this->u[$who])->getJson(self::URL.'/leave-requests/assigned')->assertOk()->json('requests');
    }

    public function test_annual_only_team_draft_saves_publishes_and_requires_an_approval(): void
    {
        $this->leaveTables();
        $steps = [
            ['Management', 'team', 'recommend', $this->party('team', 'ICTS Management Team', ['M']), 1],
            ['Director', 'team', 'approve', $this->party('team', 'ICTS Director Team', ['D']), 1],
            ['Corporate', 'team', 'complete', $this->party('team', 'ICTS Corporate Team', ['C1']), 1],
        ];
        $id = $this->postJson(self::URL.'/workflows', ['type' => 'leave', 'unit_id' => 2])->assertCreated()->json('id');
        $url = self::URL."/workflows/$id";
        $save = fn ($rows) => $this->putJson($url, ['revision' => 1, 'steps' => $this->steps($rows)]);
        $invalid = $steps;
        $invalid[1][2] = 'recommend';
        $save($invalid)->assertUnprocessable();
        $invalid = $steps;
        $invalid[0][4] = 2;
        $save($invalid)->assertUnprocessable();
        $save($steps)->assertNoContent();
        $this->postJson($url.'/try', ['employee_id' => 'O', 'leave_type_id' => 1])->assertOk()->assertJsonCount(3, 'steps');
        $this->postJson($url.'/publish', ['revision' => 2, 'reference' => 'TEST-ONLY'])->assertNoContent();
        $this->assertNull($this->start('O', 50, ['leave_type_id' => 2]));
        $this->assertDatabaseCount('approval_requests', 0);
        $leave = $this->submitLeave();
        foreach (['M', 'D', 'C1'] as $who) {
            $task = $this->inbox($who)[0]['workflow']['task_id'];
            $this->postJson(self::URL."/leave-requests/$leave/decision", ['task_id' => $task, 'decision' => 'approve'])->assertOk();
        }
        $this->assertDatabaseHas('leave_requests', ['id' => $leave, 'status' => 'approved']);
        $this->assertDatabaseCount('leave_and_duty', 1);
    }

    public function test_annual_leave_http_decisions_are_scoped_and_post_once_after_balance_recheck(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        $leave = $this->submitLeave();
        $url = self::URL."/leave-requests/$leave/decision";
        $this->assertSame([], $this->inbox('C1'));
        $this->assertSame([], $this->inbox('H'));
        $this->postJson($url, ['decision' => 'approve'])->assertConflict();
        $task = $this->inbox('M')[0]['workflow']['task_id'];
        $this->actingAs($this->u['D'])->postJson($url, ['task_id' => $task, 'decision' => 'approve'])->assertForbidden();
        foreach (['M', 'D', 'C1'] as $who) {
            $id = $this->inbox($who)[0]['workflow']['task_id'];
            $this->postJson($url, ['task_id' => $id, 'decision' => 'approve'])->assertOk();
            $this->postJson($url, ['task_id' => $id, 'decision' => 'approve'])->assertConflict();
        }
        $this->assertDatabaseCount('leave_and_duty', 0);
        $this->assertDatabaseHas('leave_requests', ['status' => 'pending_hr', 'supervisor_decided_by' => $this->u['D']->id]);
        $payload = ['task_id' => $this->inbox('H')[0]['workflow']['task_id'], 'decision' => 'approve'];
        DB::table('leave_types')->where('id', 1)->update(['default_days' => 0]);
        $this->postJson($url, $payload)->assertConflict()->assertJsonPath('error', 'INSUFFICIENT_BALANCE');
        $this->assertDatabaseCount('leave_and_duty', 0);
        DB::table('leave_types')->where('id', 1)->update(['default_days' => 5]);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseCount('leave_and_duty', 1);
        $this->assertDatabaseHas('leave_requests', ['status' => 'approved', 'hr_decided_by' => $this->u['H']->id]);
        $this->actingAs($this->u['O'])->getJson(self::URL.'/me/leave?year=2026')->assertOk()
            ->assertJsonPath('balances.0.available', 4)->assertJsonCount(4, 'requests.0.workflow.history');
    }

    public function test_leave_setting_off_and_check_keep_the_present_approval(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        $page = fn () => $this->actingAs($this->u['admin'])->getJson(self::URL.'/workflows')->assertOk();
        foreach (['off', 'yes please'] as $value) {
            config(['attendance.leave_workflow' => $value]);
            $leave = $this->submitLeave('O', 1, $value === 'off' ? '2026-12-29' : '2026-12-30');
            $this->assertDatabaseHas('leave_requests', ['id' => $leave, 'status' => 'pending_hr']);
            $page()->assertJsonPath('leave_mode', 'off')->assertJsonPath('types.0.live', false)->assertJsonPath('checks', []);
        }
        $this->assertDatabaseCount('leave_workflow_checks', 0);

        config(['attendance.leave_workflow' => 'check']);
        $leave = $this->submitLeave('O', 1, '2026-12-31');
        $this->submitLeave('O', 2, '2027-01-04'); // not annual leave
        $this->submitLeave('X'); // no workflow there
        DB::table('employees')->where('employee_id', 'C1')->update(['supervisor_id' => null]);
        $gap = $this->submitLeave('C1');
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('approval_tasks', 0);
        $this->assertDatabaseCount('leave_workflow_checks', 2);
        $this->assertDatabaseHas('leave_requests', ['id' => $leave, 'status' => 'pending_hr']);
        $checks = collect($page()->assertJsonPath('leave_mode', 'check')->json('checks'))->keyBy('id');
        $this->assertSame([['Person M'], ['Person D'], ['Person C1', 'Person C2'], ['Person H', 'Person H2']], array_column($checks[$leave]['steps'], 'people'));
        $this->assertFalse($checks[$leave]['unresolved']);
        $this->assertSame([], $checks[$leave]['asked']);
        $this->assertTrue($checks[$gap]['unresolved']);

        // The present approval still decides, and the page then shows who did.
        $this->actingAs($this->u['H'])->postJson(self::URL."/leave-requests/$leave/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame('Person H', collect($page()->json('checks'))->firstWhere('id', $leave)['hr']);

        // A failure while checking never stops the request.
        DB::statement('DROP TABLE leave_workflow_checks');
        \Illuminate\Support\Facades\Exceptions::fake();
        $this->submitLeave('C2');
        \Illuminate\Support\Facades\Exceptions::assertReportedCount(1);
    }

    public function test_requests_on_a_workflow_finish_after_it_is_switched_off(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        $leave = $this->submitLeave();
        config(['attendance.leave_workflow' => 'off']);
        foreach (['M', 'D', 'C1', 'H'] as $who) {
            $id = $this->inbox($who)[0]['workflow']['task_id'];
            $this->postJson(self::URL."/leave-requests/$leave/decision", ['task_id' => $id, 'decision' => 'approve'])->assertOk();
        }
        $this->assertDatabaseHas('leave_requests', ['id' => $leave, 'status' => 'approved']);
    }

    /** X belongs to unit 9, another ministry where the Workflow module is off. */
    public function test_annual_leave_can_need_a_team_in_another_ministry(): void
    {
        $this->leaveTables();
        $public = $this->party('team', 'Public Service Leave Team', ['X'], 9);
        $this->publish('leave', [
            ['Management', 'team', 'recommend', $this->party('team', 'ICTS Management Team', ['M']), 1],
            ['Director', 'team', 'approve', $this->party('team', 'ICTS Director Team', ['D']), 1],
            ['Public Service', 'team', 'approve', $public, 1],
            ['Corporate', 'team', 'complete', $this->party('team', 'ICTS Corporate Team', ['C1']), 1],
        ]);
        $leave = $this->submitLeave();
        $other = $this->submitLeave('O', 1, '2026-12-30');
        $decide = fn (string $who, string $decision = 'approve') => $this->actingAs($this->u[$who])->postJson(self::URL."/leave-requests/$leave/decision",
            ['task_id' => $this->open(DB::table('approval_requests')->where('subject_id', $leave)->value('id'))->id, 'decision' => $decision, 'note' => 'because']);

        // Before their turn they see nothing and cannot decide.
        $this->assertSame([], $this->inbox('X'));
        $decide('X')->assertForbidden();
        $decide('M')->assertOk();
        $decide('D')->assertOk();
        $this->assertDatabaseCount('leave_and_duty', 0);

        // At their turn they see this request only, and nothing else of the ministry's.
        $this->assertSame([$leave], array_column($this->inbox('X'), 'id'));
        $this->assertDatabaseHas('notifications', ['user_id' => $this->u['X']->id, 'kind' => 'approval.waiting', 'link' => '/leave?request='.$leave]);
        $this->getJson(self::URL.'/leave-requests')->assertForbidden();
        $this->getJson(self::URL.'/leave/balances?year=2026')->assertForbidden();
        $this->getJson(self::URL.'/workflows')->assertForbidden();
        $decide('C1')->assertForbidden(); // the ministry cannot pass over them

        // Sent back: every step is taken again, theirs included.
        $decide('X', 'return')->assertOk();
        $this->assertSame([], $this->inbox('X'));
        $this->actingAs($this->u['O'])->postJson(self::URL."/me/leave-requests/$leave/resubmit", ['reason' => 'Corrected'])->assertSuccessful();
        foreach (['M', 'D', 'X'] as $who) {
            $decide($who)->assertOk();
        }
        $this->assertSame([], $this->inbox('X')); // no history for them once decided
        $this->assertDatabaseCount('leave_and_duty', 0);
        $decide('C1')->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseCount('leave_and_duty', 1);
        $this->assertDatabaseHas('leave_requests', ['id' => $other, 'status' => 'pending_supervisor']);
    }

    public function test_an_hr_step_does_not_reach_hr_in_another_ministry(): void
    {
        $away = $this->account('H9', 'hr', 9, false);
        $this->publish('leave', [['Manager', 'direct_manager', 'approve'], ['HR', 'hr', 'complete']]);
        $id = $this->start('O');
        $this->decide('M', $id);
        $a = app(Approvals::class);
        $this->assertNull($a->authority($away, $this->open($id), $a->request($id)));
        $this->assertSame('approved', $this->decide('H', $id));
    }

    public function test_workflow_mail_preview_and_access(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        config(['attendance.mail.driver' => 'preview', 'attendance.mail.portal_url' => 'https://localhost:9443/attendance']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $id = $this->submitLeave();
        $url = self::URL.'/email-delivery';
        $this->getJson($url)->assertForbidden();
        $row = DB::table('notifications')->where('kind', 'approval.waiting')->first();
        $this->assertSame('preview', $row->mail_status);
        $this->assertNull($row->emailed_at);
        $this->assertStringNotContainsString('Person O', $row->mail_preview);
        $this->getJson("$url/$row->id")->assertForbidden();
        $this->actingAs($this->u['admin'])->getJson($url.'?status=preview')->assertOk()
            ->assertJsonPath('messages.0.recipient', 'Person M');
        $html = $this->getJson("$url/$row->id")->assertOk()->assertHeader('Content-Security-Policy')->getContent();
        foreach (['data:image/png', 'Person O', '29 Dec 2026', '1 working day', 'Manager', 'Open request', "/attendance/leave?request=$id"] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $task = $this->inbox('M')[0]['workflow']['task_id'];
        $this->postJson(self::URL."/leave-requests/$id/decision", [
            'task_id' => $task, 'decision' => 'approve', 'note' => 'Private note',
        ])->assertOk();
        $outcome = DB::table('notifications')->where('user_id', $this->u['O']->id)->first();
        $this->assertSame("/my-leave?request=$id", $outcome->link);
        $this->assertStringContainsString('Director', decrypt($outcome->mail_preview));
        $this->assertStringNotContainsString('Private note', decrypt($outcome->mail_preview));
        $this->actingAs($this->u['X'])->getJson(self::URL."/me/leave?request=$id")->assertJsonCount(0, 'requests');
    }

    public function test_mail_redirect_and_graph_outcomes(): void
    {
        $http = \Illuminate\Support\Facades\Http::class;
        $http::fake(['*/sendMail' => $http::sequence()->push('', 202)->push('', 403),
            '*/token' => $http::response(['access_token' => 'test'])]);
        config(['attendance.mail.driver' => 'graph', 'attendance.mail.sender' => 'sender@example.org',
            'attendance.mail.test_to' => 'test@example.org', 'attendance.mail.tenant_id' => 't',
            'attendance.mail.client_id' => 'c', 'attendance.mail.client_secret' => 's']);
        $notifier = app(\App\Services\Notifications\Notifier::class);
        $notifier->send([$this->u['M'], $this->u['D']], 'test', 'Example', '<untrusted>');
        $this->assertDatabaseHas('notifications', ['mail_status' => 'sent', 'mail_to' => 'test@example.org']);
        $this->assertDatabaseHas('notifications', ['mail_status' => 'failed', 'emailed_at' => null]);
        $http::assertSent(fn ($r) => isset($r['message']) && $r['message']['toRecipients'] === [['emailAddress' => ['address' => 'test@example.org']]]
            && $r['message']['attachments'][0]['isInline'] && str_contains($r['message']['body']['content'], '&lt;untrusted&gt;'));
        config(['attendance.mail.test_to' => 'invalid']);
        $notifier->send([$this->u['H']], 'test', 'Blocked');
        $http::assertSentCount(3);
        $this->assertDatabaseHas('notifications', ['title' => 'Blocked', 'mail_status' => 'failed']);
    }

    /** Staff take every step, deputies and heads start at the Director, the Director at the last team. */
    public function test_deputies_and_the_director_start_later_in_the_same_workflow(): void
    {
        $this->leaveTables();
        $office = $this->party('office', 'Director', ['D']);
        $heads = $this->party('team', 'Deputies and Heads', ['M', 'C1']);
        $last = $this->party('team', 'Corporate Team', ['C1', 'C2']);
        $steps = [
            ['Management', 'team', 'recommend', $this->party('team', 'Management Team', ['M']), 1, $heads],
            ['Director', 'team', 'approve', $this->party('team', 'Director Team', ['D', 'H']), 1, $office],
            ['Corporate', 'team', 'complete', $last, 1],
        ];
        $id = $this->postJson(self::URL.'/workflows', ['type' => 'leave', 'unit_id' => 2])->assertCreated()->json('id');
        $url = self::URL."/workflows/$id";
        $wrong = $steps;
        $wrong[2][5] = $heads;
        $this->putJson($url, ['revision' => 1, 'steps' => $this->steps($wrong)])->assertUnprocessable(); // nothing after the last step
        $this->putJson($url, ['revision' => 1, 'steps' => $this->steps($steps)])->assertNoContent();
        $try = fn (string $who) => collect($this->actingAs($this->u['admin'])->postJson($url.'/try', ['employee_id' => $who, 'leave_type_id' => 1])->assertOk()->json('steps'));
        $this->assertSame([false, false, false], $try('O')->pluck('skipped')->all());
        $this->assertSame([true, false, false], $try('M')->pluck('skipped')->all());
        $this->assertSame(['recommend', 'approve', 'complete'], $try('M')->pluck('action')->all());
        $this->assertSame([true, true, false], $try('D')->pluck('skipped')->all());
        $this->assertSame('approve', $try('D')[2]['action']);
        $this->postJson($url.'/publish', ['revision' => 2, 'reference' => 'TEST-ONLY'])->assertNoContent();
        $party = self::URL.'/approval-parties/'.$heads;
        $this->putJson($party, ['name' => 'Deputies and Heads', 'active' => false])->assertConflict(); // in use

        $act = function (string $who, int $leave, string $decision = 'approve') {
            $row = collect($this->inbox($who))->firstWhere('id', $leave);
            $this->assertNotNull($row, "$who cannot see $leave");

            return $this->postJson(self::URL."/leave-requests/$leave/decision", ['task_id' => $row['workflow']['task_id'], 'decision' => $decision, 'note' => 'because'])->assertOk();
        };
        $unseen = function (array $people, int $leave) {
            foreach ($people as $who) {
                $this->assertNull(collect($this->inbox($who))->firstWhere('id', $leave), "$who should not see $leave");
            }
        };
        $done = fn (int $leave) => $this->assertDatabaseHas('leave_requests', ['id' => $leave, 'status' => 'approved']);

        $officer = $this->submitLeave('O');
        $unseen(['D', 'H', 'C1', 'C2'], $officer);
        foreach (['M', 'D', 'C1'] as $who) {
            $act($who, $officer);
        }
        $done($officer);

        $deputy = $this->submitLeave('M');
        $unseen(['M', 'C1', 'C2'], $deputy);
        $act('D', $deputy, 'return');
        $this->actingAs($this->u['M'])->postJson(self::URL."/me/leave-requests/$deputy/resubmit", ['reason' => 'corrected']);
        $unseen(['M', 'C1'], $deputy); // sent again: still from the Director
        $act('H', $deputy);
        $act('C1', $deputy);
        $done($deputy);

        $head = $this->submitLeave('C1'); // also in the last team: a colleague completes
        $unseen(['M', 'C1', 'C2'], $head);
        $act('D', $head);
        $unseen(['C1'], $head);
        $act('C2', $head);
        $done($head);

        $director = $this->submitLeave('D');
        $unseen(['D', 'H', 'M'], $director);
        $row = collect($this->inbox('C2'))->firstWhere('id', $director)['workflow'];
        $this->assertSame('approve', $row['action']);
        $this->assertSame(['approve', 'return', 'reject'], $row['decisions']);
        $act('C2', $director);
        $done($director);
        $this->assertDatabaseHas('leave_requests', ['id' => $director, 'supervisor_decided_by' => $this->u['C2']->id]);
        $request = DB::table('approval_requests')->where('subject_id', $director)->value('id');
        $this->assertSame(1, DB::table('approval_tasks')->where('request_id', $request)->where('action', 'approve')->where('decision', 'approve')->count());
        $this->assertDatabaseCount('leave_and_duty', 4);
    }

    public function test_annual_form_and_certificate_are_private_and_require_final_active_approval(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        $url = self::URL.'/me/leave-requests';
        $payload = ['leave_type_id' => 1, 'start_date' => '2026-12-29', 'end_date' => '2026-12-29',
            'annual_form' => ['appointment' => 'Override', 'division' => 'Override', 'out_name' => 'Private spouse', 'applied' => 'ten', 'travel_time' => 'two',
                'resume_date' => '2026-12-29', 'out_date' => '2026-12-29', 'back_date' => '2026-12-28']];
        $this->actingAs($this->u['O'])->postJson($url, $payload)
            ->assertJsonValidationErrors(['annual_form.resume_date', 'annual_form.back_date']);
        $payload['annual_form']['resume_date'] = '2026-12-30';
        $payload['annual_form']['back_date'] = '2026-12-29';
        $this->postJson($url, ['leave_type_id' => 2] + $payload)->assertUnprocessable();
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('days', 1)->json('id');
        $this->assertStringNotContainsString('Private spouse', DB::table('leave_requests')->value('annual_form'));
        $pdf = "$url/$id/certificate.pdf";
        $this->getJson($pdf)->assertNotFound();
        foreach (['M', 'D', 'C1', 'H'] as $who) {
            $row = $this->inbox($who)[0];
            $this->assertArrayNotHasKey('appointment', $row['annual_form']);
            $this->assertArrayNotHasKey('division', $row['annual_form']);
            $this->assertSame('Private spouse', $row['annual_form']['out_name']);
            $this->assertFalse($row['certificate']);
            $this->postJson(self::URL."/leave-requests/$id/decision",
                ['decision' => 'approve', 'task_id' => $row['workflow']['task_id']])->assertOk();
        }
        $this->actingAs($this->u['X'])->getJson($pdf)->assertNotFound();
        $this->actingAs($this->u['O'])->getJson(self::URL.'/me/leave?year=2026')->assertOk()
            ->assertJsonPath('requests.0.certificate', true)->assertJsonPath('requests.0.annual_form.applied', 'ten');
        $bytes = $this->get($pdf)->assertOk()->assertDownload("annual-leave-$id.pdf")->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(2, preg_match_all('~/Type\s*/Page\b~', $bytes));
        DB::table('leave_and_duty')->where('leave_request_id', $id)->update(['cancelled_at' => now()]);
        $this->getJson($pdf)->assertNotFound();
    }

    public function test_annual_return_resubmit_backup_reviewer_and_cancellation(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        $id = $this->submitLeave('C1');
        $url = self::URL."/leave-requests/$id";
        $task = $this->inbox('D')[0]['workflow']['task_id'];
        $this->postJson($url.'/decision', ['decision' => 'approve', 'task_id' => $task])->assertOk();
        $this->assertSame([], $this->inbox('C1'));
        $task = $this->inbox('C2')[0]['workflow']['task_id'];
        $this->postJson($url.'/decision', ['decision' => 'return', 'task_id' => $task, 'note' => 'Clarify'])->assertOk();
        $this->actingAs($this->u['C1'])->postJson(self::URL."/me/leave-requests/$id/resubmit", ['reason' => 'Updated'])->assertNoContent();
        $this->assertSame('Director', $this->inbox('D')[0]['workflow']['name']);
        $this->actingAs($this->u['C1'])->postJson($url.'/cancel')->assertOk();
        $this->assertSame([], $this->inbox('D'));
        $this->assertDatabaseHas('approval_requests', ['status' => 'cancelled', 'round' => 2]);
        $this->assertDatabaseCount('leave_and_duty', 0);
    }

    public function test_a_returned_request_is_fully_corrected_and_keeps_the_old_answers(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        $form = ['applied' => '1', 'destination' => 'Tulagi', 'out_name' => 'Private spouse', 'resume_date' => '2026-12-30'];
        $id = $this->actingAs($this->u['O'])->postJson(self::URL.'/me/leave-requests',
            ['leave_type_id' => 1, 'start_date' => '2026-12-29', 'end_date' => '2026-12-29', 'reason' => 'First', 'annual_form' => $form])->assertCreated()->json('id');
        $other = $this->submitLeave('O', 1, '2026-12-28');
        $url = self::URL."/me/leave-requests/$id/resubmit";
        $body = ['reason' => 'Dates corrected', 'start_date' => '2026-12-30', 'end_date' => '2026-12-31',
            'annual_form' => ['applied' => '2', 'destination' => 'Auki', 'resume_date' => '2027-01-04'] + $form];
        $this->postJson($url, $body)->assertConflict()->assertJsonPath('error', 'NOT_RETURNED');
        $this->assertDatabaseCount('leave_request_versions', 0); // a refusal keeps nothing
        $decide = function (string $who, string $decision) use ($id) {
            $task = collect($this->inbox($who))->firstWhere('id', $id)['workflow']['task_id'];
            $this->postJson(self::URL."/leave-requests/$id/decision", ['decision' => $decision, 'task_id' => $task, 'note' => 'n'])->assertOk();
        };
        $decide('M', 'return');

        $this->actingAs($this->u['X'])->postJson($url, $body)->assertNotFound();
        $this->actingAs($this->u['O']);
        $refuse = fn (array $with, int $status, ?string $error = null) => tap($this->postJson($url, $with + $body)->assertStatus($status),
            fn ($r) => $error && $r->assertJsonPath('error', $error));
        $refuse(['start_date' => '2026-12-28', 'end_date' => '2026-12-29'], 409, 'LEAVE_OVERLAP'); // the other request
        $refuse(['end_date' => '2027-01-04'], 422); // two years
        $refuse(['end_date' => '2026-12-29'], 422); // ends before it starts
        $refuse(['start_date' => '2026-01-05', 'end_date' => '2026-01-06'], 422); // too far back
        $refuse(['annual_form' => ['resume_date' => '2026-12-31']], 422); // back at work during the leave
        $refuse(['start_date' => '2027-01-04', 'end_date' => '2027-01-11', 'annual_form' => ['resume_date' => '2027-01-12']], 409, 'INSUFFICIENT_BALANCE'); // old days are not lent to another year
        $this->postJson($url, array_diff_key($body, ['annual_form' => 1]))->assertUnprocessable();
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'days' => 1, 'reason' => 'First']);
        $this->assertDatabaseCount('leave_request_versions', 0);

        $this->postJson($url, $body)->assertNoContent();
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'days' => 2, 'reason' => 'Dates corrected', 'status' => 'pending_supervisor']);
        $this->assertStringNotContainsString('Private spouse', DB::table('leave_request_versions')->value('annual_form'));
        $this->assertStringNotContainsString('Auki', DB::table('audit_events')->where('action', 'leave.corrected')->value('metadata'));
        $this->postJson($url, $body)->assertConflict();

        // The next approver sees what changed; a second correction is kept separately.
        $changes = collect(collect($this->inbox('M'))->firstWhere('id', $id)['corrections'][0]['changes'])->keyBy('field');
        $this->assertSame(['2026-12-29', '2026-12-30'], [$changes['start_date']['from'], $changes['start_date']['to']]);
        $this->assertSame(['Tulagi', 'Auki'], [$changes['destination']['from'], $changes['destination']['to']]);
        $this->assertFalse($changes->has('out_name'));
        $decide('M', 'approve');
        $decide('D', 'return');
        $this->actingAs($this->u['O'])->postJson($url, ['reason' => 'Only the reason'])->assertNoContent();
        $list = $this->getJson(self::URL.'/me/leave?year=2026')->assertOk()->json('requests');
        $this->assertSame([['reason']], array_map(fn ($c) => array_column($c['changes'], 'field'), array_slice(collect($list)->firstWhere('id', $id)['corrections'], 1)));
        // Someone who can list the leave but not read the form never sees form answers.
        DB::table('role_permissions')->insert(['role_id' => DB::table('roles')->where('code', 'hr')->value('id'), 'module' => 'leave_approval', 'can_read' => 1]);
        $all = $this->actingAs(User::findOrFail($this->u['H2']->id))->getJson(self::URL.'/leave-requests')->assertOk();
        $this->assertCount(2, collect($all->json('requests'))->firstWhere('id', $id)['corrections']);
        $this->assertStringNotContainsString('Auki', $all->content());
        foreach (['M', 'D', 'C1', 'H'] as $who) {
            $decide($who, 'approve');
        }
        $this->assertDatabaseHas('leave_and_duty', ['leave_request_id' => $id, 'days' => 2]);
        $this->assertDatabaseHas('leave_requests', ['id' => $other, 'status' => 'pending_supervisor']);
    }

    public function test_home_summarises_personal_leave_and_current_tasks_without_form_data(): void
    {
        $this->requestTables();
        $this->publishAnnual();
        $id = $this->submitLeave();
        $url = self::URL.'/home';
        $this->getJson($url)->assertOk()->assertJsonPath('requests.0.reference', 'AL-'.$id)
            ->assertJsonPath('balances.0.available', 4)->assertJsonMissingPath('requests.0.annual_form')
            ->assertJsonMissingPath('failedMail')->assertJsonMissingPath('syncWarnings');
        $this->getJson($url.'/team')->assertForbidden();
        $this->actingAs($this->u['M'])->getJson($url)->assertOk()
            ->assertJsonCount(0, 'requests')->assertJsonPath('leaveTasks', 1);
        $task = $this->inbox('M')[0]['workflow']['task_id'];
        $this->postJson(self::URL."/leave-requests/$id/decision", ['task_id' => $task, 'decision' => 'approve'])->assertOk();
        $this->getJson($url)->assertJsonPath('leaveTasks', 0);
        $this->actingAs($this->u['D'])->getJson($url)->assertJsonPath('leaveTasks', 1);
        $this->actingAs($this->u['O'])->getJson($url)->assertJsonPath('requests.0.stage', 'Director');
        $this->actingAs($this->u['H'])->getJson($url)->assertJsonMissingPath('balances')->assertJsonMissingPath('requests');
    }

    private function requestTables(): void
    {
        $this->leaveTables();
        DB::statement('CREATE TABLE attendance_events(id TEXT PRIMARY KEY, employee_id TEXT, event_type TEXT, occurred_at TEXT)');
        DB::statement('CREATE TABLE correction_requests(id INTEGER PRIMARY KEY, employee_id TEXT, kind TEXT, original_event_id TEXT,
            proposed_event_type TEXT, proposed_occurred_at TEXT, reason TEXT, status TEXT, requested_by INTEGER, decided_by INTEGER,
            decided_at TEXT, decision_note TEXT, resulting_event_id TEXT, created_at TEXT)');
        DB::statement('CREATE TABLE absence_reasons(id INTEGER PRIMARY KEY, employee_id TEXT, kind TEXT, start_date TEXT, end_date TEXT,
            reason TEXT, note TEXT, status TEXT, submitted_by INTEGER, created_at TEXT, decided_by INTEGER, decided_at TEXT, decision_note TEXT)');
        DB::statement('CREATE TABLE absence_documents(id INTEGER PRIMARY KEY, absence_reason_id INTEGER, original_name TEXT, bytes INTEGER,
            width INTEGER, height INTEGER, sha256 TEXT, content TEXT, uploaded_by INTEGER, created_at TEXT)');
    }

    /** One of each for the officer and one for a colleague, all numbered 1 and 2 in their own tables. */
    private function otherRequests(): void
    {
        foreach (['O' => 1, 'C2' => 2] as $who => $id) {
            DB::table('correction_requests')->insert(['id' => $id, 'employee_id' => $who, 'kind' => 'add', 'proposed_event_type' => 'IN',
                'proposed_occurred_at' => '2026-12-23 21:00:00', 'reason' => 'Kiosk was down', 'status' => 'approved',
                'requested_by' => $this->u[$who]->id, 'decided_by' => $this->u['M']->id, 'decided_at' => '2026-12-24 01:00:00', 'created_at' => '2026-12-24 00:00:00']);
            DB::table('absence_reasons')->insert(['id' => $id, 'employee_id' => $who, 'kind' => 'absence', 'start_date' => '2026-12-21', 'end_date' => '2026-12-22',
                'reason' => 'sick_certificate', 'note' => 'Private note '.$who, 'status' => 'rejected', 'submitted_by' => $this->u[$who]->id,
                'decided_by' => $this->u['H']->id, 'decided_at' => '2026-12-23 01:00:00', 'decision_note' => 'Report not readable', 'created_at' => '2026-12-22 00:00:00']);
            DB::table('absence_documents')->insert(['id' => $id, 'absence_reason_id' => $id, 'original_name' => 'report.jpg', 'content' => 'SECRET']);
        }
    }

    public function test_my_requests_lists_every_kind_with_search_and_filters(): void
    {
        $this->requestTables();
        $this->publishAnnual();
        $this->otherRequests();
        $leave = $this->submitLeave();
        $url = self::URL.'/me/requests';
        $list = fn (string $query = '') => $this->actingAs($this->u['O'])->getJson($url.$query)->assertOk();
        $list()->assertJsonPath('total', 3)->assertJsonPath('sources', ['leave', 'correction', 'absence'])
            ->assertJsonPath('counts', ['pending' => 1, 'approved' => 1, 'rejected' => 1]);
        // The same number in three tables gives three references, newest first.
        $this->assertSame(1, $leave);
        $this->assertSame(['AL-1', 'AC-1', 'AR-1'], array_column($list()->json('requests'), 'reference'));
        $list()->assertJsonPath('requests.0.stage', 'Manager')->assertJsonPath('requests.0.with', 'Person M')->assertJsonPath('requests.0.certificate', false)
            ->assertJsonPath('requests.1.with', 'Person M')->assertJsonPath('requests.2.with', 'Person H');
        $list('?search=ac-1')->assertJsonPath('total', 1)->assertJsonPath('requests.0.source', 'correction');
        $list('?search='.urlencode('annual al-'))->assertJsonPath('total', 1);
        $list('?search=nothing')->assertJsonPath('total', 0)->assertJsonPath('any', true)->assertJsonPath('counts', []);
        $list('?status=rejected')->assertJsonPath('requests.0.reference', 'AR-1')->assertJsonPath('total', 1)->assertJsonPath('counts.pending', 1);
        $list('?source=leave&page=99')->assertJsonPath('total', 1)->assertJsonPath('page', 1);
        $this->getJson($url.'?status=pending_hr')->assertUnprocessable();
        $this->getJson($url.'?source=people')->assertUnprocessable();
    }

    public function test_my_requests_never_shows_a_colleagues_request(): void
    {
        $this->requestTables();
        $this->publishAnnual();
        $this->otherRequests();
        $mine = $this->submitLeave();
        $theirs = $this->submitLeave('C2');
        $url = self::URL.'/me/requests/';
        $this->actingAs($this->u['O']);
        foreach (["leave/$mine", 'correction/1', 'absence/1'] as $path) {
            $this->getJson($url.$path)->assertOk();
        }
        foreach (["leave/$theirs", 'correction/2', 'absence/2', 'leave/999', 'people/1'] as $path) {
            $this->getJson($url.$path)->assertNotFound();
        }
        $this->getJson($url.'absence/1')->assertJsonPath('documents', [['id' => 1, 'name' => 'report.jpg']])
            ->assertJsonPath('timeline.1.title', 'Rejected')->assertJsonPath('timeline.1.note', 'Report not readable')
            ->assertDontSee('SECRET');
        // Reviewing a request does not make it the reviewer's own, and neither does being HR or the administrator.
        $this->actingAs($this->u['M'])->getJson($url."leave/$mine")->assertNotFound();
        $this->actingAs($this->u['M'])->getJson(rtrim($url, '/'))->assertOk()->assertJsonPath('total', 0)->assertJsonPath('any', false);
        $this->actingAs($this->u['H'])->getJson($url."leave/$mine")->assertNotFound();
        $this->actingAs($this->u['admin'])->getJson(rtrim($url, '/'))->assertForbidden();

        // An attendance-only officer follows corrections and reasons, never leave.
        DB::table('role_permissions')->where('module', 'my_leave')->delete();
        $this->actingAs(User::findOrFail($this->u['O']->id));
        $this->getJson(rtrim($url, '/'))->assertOk()->assertJsonPath('sources', ['correction', 'absence'])->assertJsonPath('total', 2);
        $this->getJson($url."leave/$mine")->assertNotFound();
        $this->getJson(rtrim($url, '/').'?source=leave')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_my_requests_follows_a_returned_leave_to_its_certificate_and_cancellation(): void
    {
        $this->requestTables();
        $this->publishAnnual();
        $id = $this->submitLeave();
        $show = fn () => $this->actingAs(User::findOrFail($this->u['O']->id))->getJson(self::URL."/me/requests/leave/$id")->assertOk();
        $titles = fn () => array_column($show()->json('timeline'), 'title');
        $decide = fn (string $who, string $decision = 'approve') => $this->actingAs($this->u[$who])->postJson(self::URL."/leave-requests/$id/decision",
            ['task_id' => $this->inbox($who)[0]['workflow']['task_id'], 'decision' => $decision, 'note' => 'Note from '.$who])->assertOk();
        $this->assertSame(['Submitted', 'Now: Manager', 'Next: Director', 'Next: Review', 'Next: HR'], $titles());
        $this->assertSame(['Person O', 'Person M', 'Person D', 'ICT Corporate Services', 'HR'], array_column($show()->json('timeline'), 'by'));

        $decide('M', 'return');
        $show()->assertJsonPath('status', 'returned')->assertJsonPath('with', 'You')->assertJsonPath('timeline.1.note', 'Note from M');
        $this->assertSame(['Submitted', 'Manager: returned for changes', 'Correct the request and send it again'], $titles());
        $this->actingAs($this->u['O'])->postJson(self::URL."/me/leave-requests/$id/resubmit",
            ['reason' => 'New dates', 'start_date' => '2026-12-30', 'end_date' => '2026-12-31'])->assertSuccessful();
        $this->assertSame(['Submitted', 'Manager: returned for changes', 'Corrected and sent again', 'Now: Manager'], array_slice($titles(), 0, 4));
        $show()->assertJsonPath('status', 'pending')->assertJsonPath('facts.0.value', '30 Dec 2026 to 31 Dec 2026');

        foreach (['M', 'D', 'C1', 'H'] as $who) {
            $show()->assertJsonPath('certificate', false);
            $decide($who);
        }
        $show()->assertJsonPath('status', 'approved')->assertJsonPath('certificate', true)->assertJsonPath('stage', 'HR')->assertJsonPath('with', 'Person H')
            ->assertJsonMissingPath('annual_form');
        $this->assertSame(['Manager: approved', 'Director: approved', 'Review: recommended', 'HR: completed'], array_slice($titles(), -4));

        DB::table('leave_and_duty')->where('leave_request_id', $id)->update(['cancelled_at' => '2026-12-28 10:00:00']);
        DB::table('leave_requests')->where('id', $id)->update(['status' => 'cancelled', 'cancelled_by' => $this->u['H']->id, 'cancelled_at' => '2026-12-28 10:00:00', 'cancel_note' => 'Recalled']);
        $show()->assertJsonPath('status', 'cancelled')->assertJsonPath('certificate', false)->assertJsonPath('stage', null);
        $last = collect($show()->json('timeline'))->last();
        $this->assertSame(['Cancelled', 'Person H', 'Recalled'], [$last['title'], $last['by'], $last['note']]);
    }

    /** Where no workflow is on (UAT today) the supervisor, then HR, decide. */
    public function test_my_requests_shows_the_present_approval_where_no_workflow_is_on(): void
    {
        $this->requestTables();
        config(['attendance.leave_workflow' => 'check']);
        $id = $this->submitLeave();
        $show = fn () => $this->actingAs($this->u['O'])->getJson(self::URL."/me/requests/leave/$id")->assertOk();
        $show()->assertJsonPath('status', 'pending')->assertJsonPath('stage', 'HR')->assertJsonPath('timeline.1.title', 'Now: HR');
        $this->actingAs($this->u['H'])->postJson(self::URL."/leave-requests/$id/decision", ['decision' => 'reject', 'note' => 'Too busy'])->assertOk();
        $show()->assertJsonPath('status', 'rejected')->assertJsonPath('with', 'Person H')
            ->assertJsonPath('timeline.1.title', 'HR: rejected')->assertJsonPath('timeline.1.note', 'Too busy')->assertJsonCount(2, 'timeline');
    }

    private function approvals(string $who, string $query = ''): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::findOrFail($this->u[$who]->id))->getJson(self::URL.'/me/approvals'.$query);
    }

    private function references(string $who): array
    {
        $rows = array_column($this->approvals($who)->assertOk()->json('approvals'), 'reference');
        // The menu, the list and Home always agree.
        $this->getJson(self::URL.'/me/approvals/count')->assertOk()->assertExactJson(['total' => count($rows)]);
        $home = $this->getJson(self::URL.'/home')->assertOk();
        $this->assertSame(count($rows), array_sum(array_map(fn ($s) => (int) $home->json($s.'Tasks'), ['leave', 'correction', 'absence'])));

        return $rows;
    }

    private function approvalTables(): void
    {
        $this->requestTables();
        DB::statement('CREATE TABLE card_clock_ins(id TEXT PRIMARY KEY, employee_id TEXT, outcome TEXT, review TEXT, rejected_by TEXT)');
    }

    public function test_my_approvals_shows_a_step_to_its_whole_team_until_one_decides(): void
    {
        $this->approvalTables();
        $this->icts();
        $id = $this->submitLeave();
        $act = fn (string $who, string $decision = 'approve') => $this->actingAs($this->u[$who])->postJson(self::URL."/leave-requests/$id/decision",
            ['task_id' => $this->inbox($who)[0]['workflow']['task_id'], 'decision' => $decision, 'note' => 'because'])->assertOk();
        $this->assertSame(["AL-$id"], $this->references('M'));
        $this->approvals('M')->assertJsonPath('approvals.0.officer', 'Person O')->assertJsonPath('approvals.0.stage', 'Manager')
            ->assertJsonPath('approvals.0.action', 'Recommend')->assertJsonPath('approvals.0.acting_for', null)->assertJsonMissingPath('approvals.0.reason');
        foreach (['D', 'C1'] as $later) {
            $this->assertSame([], $this->references($later));
        }
        $this->approvals('O')->assertForbidden(); // the applicant takes no steps

        $act('M');
        $this->assertSame([], $this->references('M'));
        $this->assertSame(["AL-$id"], $this->references('D'));
        $act('D');
        // Two people, one task: after one acts the other neither sees it nor can decide it.
        $this->assertSame(["AL-$id"], $this->references('C1'));
        $this->assertSame(["AL-$id"], $this->references('C2'));
        $task = $this->inbox('C2')[0]['workflow']['task_id'];
        $act('C1', 'return');
        $this->assertSame([], $this->references('C2'));
        $this->actingAs($this->u['C2'])->postJson(self::URL."/leave-requests/$id/decision", ['task_id' => $task, 'decision' => 'approve'])->assertConflict();
        $this->assertSame([], $this->references('M')); // with the officer now
        $this->actingAs($this->u['O'])->postJson(self::URL."/me/leave-requests/$id/resubmit", ['reason' => 'again'])->assertSuccessful();
        $this->assertSame(["AL-$id"], $this->references('M'));
        $this->actingAs($this->u['O'])->postJson(self::URL."/leave-requests/$id/cancel")->assertSuccessful();
        $this->assertSame([], $this->references('M'));
    }

    public function test_my_approvals_for_a_stand_in_and_overdue_steps(): void
    {
        $this->approvalTables();
        $this->icts();
        $first = $this->submitLeave();
        $this->travel(1)->hours();
        $second = $this->submitLeave('O', 1, '2026-12-30');
        $this->approvals('X')->assertForbidden();
        $this->role('lead', 'team', ['leave_approval' => 'RU']);
        DB::table('users')->where('id', $this->u['M']->id)->update(['role' => 'lead']);
        DB::table('acting_supervisors')->insert(['supervisor_user_id' => $this->u['M']->id, 'acting_user_id' => $this->u['X']->id,
            'starts_on' => '2026-12-28', 'ends_on' => '2026-12-28']);
        $this->assertSame(["AL-$first", "AL-$second"], $this->references('X')); // longest waiting first
        $this->approvals('X')->assertJsonPath('approvals.0.acting_for', 'Person M');
        DB::table('approval_tasks')->where('request_id', DB::table('approval_requests')->where('subject_id', $second)->value('id'))
            ->where('status', 'open')->update(['late' => true]);
        $this->approvals('M')->assertJsonPath('approvals.0.reference', "AL-$second")->assertJsonPath('approvals.0.late', true)->assertJsonPath('late', 1);
        $this->travel(1)->days();
        $this->approvals('X')->assertForbidden(); // the period is over
    }

    public function test_my_approvals_adds_reviews_in_scope_but_never_ones_own(): void
    {
        $this->approvalTables();
        config(['attendance.leave_workflow' => 'off']);
        $this->role('reviewer', 'organisation', ['leave_approval' => 'RU', 'leave_admin' => 'RU', 'attendance_review' => 'RU', 'absence' => 'RU']);
        $this->role('reader', 'organisation', ['leave_approval' => 'R', 'leave_admin' => 'R', 'attendance_review' => 'R', 'absence' => 'R']);
        DB::table('users')->where('id', $this->u['H']->id)->update(['role' => 'reviewer']);
        DB::table('users')->where('id', $this->u['H2']->id)->update(['role' => 'reader']);
        $n = 0;
        // For O; their own; one they sent in for O; in another ministry; already decided.
        foreach ([['O', 'O', 'pending'], ['H', 'H', 'pending'], ['O', 'H', 'pending'], ['X', 'X', 'pending'], ['O', 'O', 'approved']] as [$who, $by, $status]) {
            $n++;
            DB::table('correction_requests')->insert(['id' => $n, 'employee_id' => $who, 'kind' => 'add', 'status' => $status, 'reason' => 'SECRET',
                'requested_by' => $this->u[$by]->id, 'created_at' => '2026-12-2'.$n.' 00:00:00']);
            DB::table('absence_reasons')->insert(['id' => $n, 'employee_id' => $who, 'kind' => 'absence', 'start_date' => '2026-12-21', 'end_date' => '2026-12-22',
                'reason' => 'sick_certificate', 'note' => 'SECRET', 'status' => $status === 'approved' ? 'accepted' : $status,
                'submitted_by' => $this->u[$by]->id, 'created_at' => '2026-12-2'.$n.' 01:00:00']);
            DB::table('card_clock_ins')->insert(['id' => 'P'.$n, 'employee_id' => $who, 'outcome' => 'recorded', 'review' => $status === 'approved' ? 'accepted' : 'needs_review']);
        }
        $leave = $this->submitLeave();
        $elsewhere = $this->submitLeave('X');
        $this->assertSame(['AC-1', 'AR-1', "AL-$leave"], $this->references('H'));
        $this->approvals('H')->assertJsonPath('photos', 2)->assertJsonPath('counts', ['correction' => 1, 'absence' => 1, 'leave' => 1])
            ->assertDontSee('SECRET')->assertDontSee('sick');
        $this->approvals('H', '?source=absence')->assertJsonPath('total', 1)->assertJsonPath('approvals.0.detail', '21 Dec 2026 to 22 Dec 2026');
        $this->approvals('H', '?search='.urlencode('person o annual'))->assertJsonPath('total', 1)->assertJsonPath('approvals.0.reference', "AL-$leave");
        $this->approvals('H', '?source=photos')->assertUnprocessable();
        $this->approvals('H2')->assertForbidden(); // reads, decides nothing

        // Every listed review is one its own page lets them decide, opened alone.
        foreach (['/corrections' => 'requests', '/absence-reasons' => 'reasons'] as $path => $key) {
            $this->getJson(self::URL.$path.'?request=1')->assertOk(); // as the reader
            $page = $this->actingAs(User::findOrFail($this->u['H']->id))->getJson(self::URL.$path.'?request=1')->assertOk();
            $page->assertJsonCount(1, $key)->assertJsonPath($key.'.0.can_decide', true);
            $this->getJson(self::URL.$path.'?request=4')->assertOk()->assertJsonCount(0, $key);
            $can = collect($this->getJson(self::URL.$path)->json($key))->where('can_decide', true)->pluck('id')->all();
            $this->assertSame([1], $can);
            $this->actingAs(User::findOrFail($this->u['H2']->id));
        }
        $this->assertNotSame($leave, $elsewhere);
    }

    public function test_team_calendar_keeps_fresh_outlook_separate_from_approved_records(): void
    {
        $this->leaveTables();
        DB::statement('ALTER TABLE employees ADD COLUMN entra_object_id TEXT');
        DB::statement('ALTER TABLE users ADD COLUMN entra_object_id TEXT');
        DB::statement('CREATE TABLE directory_links(tenant_id TEXT, employee_id TEXT, object_id TEXT)');
        DB::statement('ALTER TABLE leave_types ADD COLUMN kind TEXT');
        $this->role('supervisor', 'team', ['reports'=>'R', 'leave_approval'=>'RU']);
        DB::table('users')->where('id', $this->u['M']->id)->update(['role'=>'supervisor']);
        $this->actingAs(User::findOrFail($this->u['M']->id));
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-28 10:00', 'Pacific/Guadalcanal'));
        config(['attendance.mail.tenant_id'=>'test','attendance.entra.tenant_id'=>'test',
            'attendance.mail.client_id'=>'test','attendance.mail.client_secret'=>'test']);
        DB::table('settings')->insert(['key'=>'outlook.pilot','value'=>json_encode(['enabled'=>true,'generation'=>'test'])]);
        $stamp = fn ($time) => \Illuminate\Support\Carbon::parse($time, 'Pacific/Guadalcanal')->timestamp;
        $oid = 'aaaaaaaa-0000-4000-8000-000000000001';
        DB::table('employees')->where('employee_id','O')->update(['entra_object_id'=>$oid]);
        $state = ['success'=>now()->timestamp, 'mailbox'=>$oid, 'events'=>[
            ['kind'=>'busy','start'=>$stamp('2026-12-28 09:00'),'end'=>$stamp('2026-12-28 10:30'),
                'id'=>'SECRET','share'=>true,'subject'=>'SECRET','expected_return'=>'SECRET'],
            ['kind'=>'automatic_reply','start'=>$stamp('2026-12-29 08:00'),'end'=>$stamp('2026-12-31 00:00'),'expected_return'=>'2027-01-04'],
            ['kind'=>'training','start'=>$stamp('2026-12-31 12:00'),'end'=>$stamp('2027-01-01 00:00')],
        ]];
        $key = 'calendar:'.hash('sha256','test|O');
        \Illuminate\Support\Facades\Cache::put($key,$state,3600);
        $url = self::URL.'/me/team?month=2026-12';
        $this->getJson($url)->assertOk()->assertJsonPath('outlook.O.days.2026-12-28.0.kind','busy')
            ->assertJsonPath('outlook.O.days.2026-12-28.0.current',true)->assertJsonPath('outlook.O.days.2026-12-28.0.return',null)
            ->assertJsonPath('outlook.O.days.2026-12-29.0.return','2027-01-04')
            ->assertJsonPath('outlook.O.days.2026-12-30.0.to','24:00')
            ->assertJsonPath('outlook.O.days.2026-12-31.0.kind','training')
            ->assertJsonPath('away.27',0)->assertDontSee('SECRET')->assertDontSee($oid);
        $this->getJson($url.'&search=Person%20C1')->assertJsonMissingPath('outlook.O');
        $this->getJson($url.'&away=1')->assertJsonCount(0,'people');
        $this->getJson(self::URL.'/me/team?month=2027-01')->assertJsonMissingPath('outlook.O.days.2027-01-01');
        $this->travel(21)->minutes();
        $this->getJson($url)->assertJsonMissingPath('outlook.O');
        $this->travelBack();
        DB::table('role_permissions')->where('module','leave_approval')->update(['can_update'=>0]);
        $this->actingAs(User::findOrFail($this->u['M']->id))->getJson($url)->assertJsonPath('outlook_enabled',false);
    }

    public function test_my_team_shows_a_supervisor_who_is_away_but_never_why(): void
    {
        $this->leaveTables();
        DB::statement('ALTER TABLE leave_types ADD COLUMN kind TEXT');
        DB::table('leave_types')->update(['kind' => 'leave']);
        DB::table('leave_types')->insert(['id' => 3, 'name' => 'Official duty', 'active' => 1, 'code' => 'official_duty', 'kind' => 'duty']);
        DB::statement('DROP TABLE public_holidays');
        DB::statement('CREATE TABLE public_holidays(id INTEGER PRIMARY KEY, holiday_date TEXT, name TEXT, province TEXT, deleted_at TEXT)');
        DB::table('public_holidays')->insert(['holiday_date' => '2027-01-01 00:00:00', 'name' => 'New Year']);
        DB::table('departments')->insert(['id' => 3, 'name' => 'Networks', 'parent_id' => 2, 'active' => 1]);
        DB::table('employees')->where('employee_id', 'C1')->update(['department_id' => 3]);
        $this->role('supervisor', 'team', ['reports' => 'R']);
        $as = fn (string $who, string $query = '') => $this->actingAs(User::findOrFail($this->u[$who]->id))->getJson(self::URL.'/me/team'.$query);
        DB::table('users')->where('id', $this->u['M']->id)->update(['role' => 'supervisor']);
        // M's team is their unit and those below; X, in another ministry, reports to M too.
        DB::table('employees')->where('employee_id', 'X')->update(['supervisor_id' => 'M']);
        DB::table('employees')->insert(['employee_id' => 'Z', 'display_name' => 'Person Z', 'department_id' => 9, 'employment_status' => 'active']);
        DB::table('employees')->insert(['employee_id' => 'L', 'display_name' => 'Person L', 'department_id' => 2, 'employment_status' => 'inactive']);
        $record = fn (string $who, int $type, string $from, string $to, ?string $cancelled = null) => DB::table('leave_and_duty')->insert(['employee_id' => $who,
            'leave_type_id' => $type, 'category' => [1 => 'annual', 2 => 'sick', 3 => 'official_duty'][$type], 'start_date' => $from, 'end_date' => $to,
            'approval_reference' => 'SECRET-REF', 'cancelled_at' => $cancelled]);
        $record('O', 2, '2026-12-30', '2027-01-04'); // ill over New Year's Day and a weekend
        $record('C1', 3, '2027-01-05', '2027-01-05');
        $record('X', 1, '2027-01-04', '2027-01-04');
        $record('Z', 1, '2027-01-04', '2027-01-04'); // not in the team
        $record('H', 1, '2027-01-04', '2027-01-04', '2026-12-27 00:00:00'); // cancelled
        $record('H2', 1, '2027-06-01', '2027-06-02'); // too far ahead for "coming up"
        DB::table('leave_requests')->insert(['employee_id' => 'C2', 'leave_type_id' => 1, 'start_date' => '2027-01-06', 'end_date' => '2027-01-06', 'status' => 'pending_hr']);

        $page = $as('M', '?month=2027-01')->assertOk()->assertJsonPath('team', 8)->assertJsonPath('today', '2026-12-28')->assertJsonCount(31, 'dates')
            ->assertDontSee('SECRET')->assertDontSee('ick')->assertDontSee('Annual')->assertDontSee('annual')->assertDontSee('Person Z')->assertDontSee('Person L');
        $page->assertJsonPath('coming.0.return', '2027-01-05')->assertJsonPath('outlook_enabled', false);
        $days = collect($page->json('people'))->pluck('days', 'employee_id');
        // 1 January is a holiday, 2 and 3 a weekend, 4 the last day away, 5 back at work.
        $this->assertSame(['holiday', 'off', 'off', 'leave', ''], array_slice($days['O'], 0, 5));
        $this->assertSame('duty', $days['C1'][4]);
        $this->assertSame('', $days['C2'][5]); // only asked for
        $this->assertSame('', $days['H'][3]);
        $this->assertSame([0, 0, 0, 2, 1, 0], array_slice($page->json('away'), 0, 6));
        $this->assertSame([['Person O', 'leave'], ['Person X', 'leave'], ['Person C1', 'duty']], array_map(fn ($c) => [$c['name'], $c['kind']], $page->json('coming')));
        $this->assertSame(['Elsewhere', 'Ministry › ICT', 'Ministry › ICT › Networks'], array_column($page->json('units'), 'name'));

        $names = fn (string $query) => array_column($as('M', '?month=2027-01&'.$query)->assertOk()->json('people'), 'employee_id');
        $this->assertSame(['C1', 'O', 'X'], $names('away=1'));
        $this->assertSame(['C1'], $names('unit=3'));
        $this->assertSame(['C1'], $names('away=1&unit=2&search='.urlencode('person c')));
        $this->assertSame([], $names('unit=1&search=zz'));
        foreach (['month=2027-13', 'month=2025-11', 'month=2028-01', 'unit=x'] as $bad) {
            $as('M', '?'.$bad)->assertUnprocessable();
        }

        DB::table('leave_and_duty')->insert(['employee_id'=>'O','category'=>'remote','start_date'=>'2027-01-05','end_date'=>'2027-01-08','leave_type_id'=>3]);
        $as('M', '?month=2027-01&away=1')->assertOk()->assertJsonPath('people.1.days.4','remote')
            ->assertJsonPath('coming.0.return','2027-01-11')->assertJsonPath('away.4',2);

        // Only supervisors: not officers, HR, the Administrator, or (for now) somebody standing in.
        DB::table('acting_supervisors')->insert(['supervisor_user_id' => $this->u['M']->id, 'acting_user_id' => $this->u['C2']->id,
            'starts_on' => '2026-12-28', 'ends_on' => '2026-12-28']);
        $this->assertTrue(User::findOrFail($this->u['C2']->id)->may('reports'));
        foreach (['O', 'C2', 'H', 'admin'] as $who) {
            $as($who)->assertForbidden();
            $as($who, '/today')->assertForbidden();
        }
        // A supervisor who also stands in for M still sees only their own team.
        DB::table('users')->where('id', $this->u['X']->id)->update(['role' => 'supervisor']);
        DB::table('acting_supervisors')->insert(['supervisor_user_id' => $this->u['M']->id, 'acting_user_id' => $this->u['X']->id,
            'starts_on' => '2026-12-28', 'ends_on' => '2026-12-28']);
        $this->assertSame(['X', 'Z'], array_column($as('X')->assertOk()->json('people'), 'employee_id'));
    }

    public function test_my_documents_lists_own_certificates_and_attachments_only(): void
    {
        $this->requestTables();
        $this->publishAnnual();
        $this->otherRequests(); // one attachment for O and one for C2
        DB::table('absence_documents')->update(['uploaded_by' => $this->u['O']->id, 'created_at' => '2026-12-22 00:00:00']);
        DB::table('absence_documents')->insert(['id' => 3, 'absence_reason_id' => 1, 'original_name' => 'page 2.jpg', 'content' => 'SECRET',
            'uploaded_by' => $this->u['H']->id, 'created_at' => '2026-12-23 00:00:00']);
        $list = fn (string $who = 'O', string $query = '') => $this->actingAs(User::findOrFail($this->u[$who]->id))->getJson(self::URL.'/me/documents'.$query);
        $file = fn (int $id) => $this->actingAs(User::findOrFail($this->u['O']->id))->get(self::URL."/me/leave-requests/$id/certificate.pdf");
        $id = $this->submitLeave();
        $approve = function (int $id, string $by) {
            foreach (['M', 'D', 'C1', 'H'] as $who) {
                $this->assertSame([], array_values(array_filter($this->actingAs($this->u[$by])->getJson(self::URL.'/me/documents')->json('documents'), fn ($d) => $d['kind'] === 'certificate' && $d['id'] === $id)));
                $this->actingAs($this->u[$who])->postJson(self::URL."/leave-requests/$id/decision",
                    ['task_id' => collect($this->inbox($who))->firstWhere('id', $id)['workflow']['task_id'], 'decision' => 'approve'])->assertOk();
            }
        };
        $approve($id, 'O'); // not in the list before the last step
        $theirs = $this->submitLeave('C2');
        DB::table('leave_requests')->where('id', $theirs)->update(['status' => 'approved']);
        DB::table('leave_and_duty')->insert(['leave_request_id' => $theirs, 'employee_id' => 'C2', 'leave_type_id' => 1, 'category' => 'annual',
            'start_date' => '2026-12-29', 'end_date' => '2026-12-29', 'created_at' => '2026-12-28 09:00:00']);

        $page = $list()->assertOk()->assertJsonPath('total', 3)->assertJsonPath('counts', ['certificate' => 1, 'attachment' => 2])->assertDontSee('SECRET');
        $this->assertSame([['certificate', "AL-$id"], ['attachment', 'AR-1'], ['attachment', 'AR-1']], array_map(fn ($d) => [$d['kind'], $d['reference']], $page->json('documents')));
        $page->assertJsonPath('documents.0.detail', '29 Dec 2026')->assertJsonPath('documents.0.date', '2026-12-28')
            ->assertJsonPath('documents.1.added_by', 'Person H')->assertJsonPath('documents.2.added_by', null);
        $list('O', '?kind=attachment&search=page')->assertJsonPath('total', 1)->assertJsonPath('documents.0.id', 3);
        $list('O', '?search='.urlencode('dec 2026 al-'))->assertJsonPath('total', 1);
        $list('O', '?kind=payslip')->assertUnprocessable();
        $list('C2')->assertJsonPath('documents.0.reference', "AL-$theirs")->assertJsonPath('total', 2);
        $file($theirs)->assertNotFound();
        $list('M')->assertOk()->assertJsonPath('any', false); // approving it gives the approver no copy
        $list('admin')->assertForbidden();

        // An attendance-only officer has no certificates; cancelled leave has none either.
        DB::table('leave_requests')->where('id', $id)->update(['status' => 'cancelled']);
        DB::table('leave_and_duty')->where('leave_request_id', $id)->update(['cancelled_at' => '2026-12-28 10:00:00']);
        $list()->assertJsonPath('counts', ['attachment' => 2]);
        $file($id)->assertNotFound();
        DB::table('role_permissions')->where('module', 'my_leave')->delete();
        $list('C2')->assertJsonPath('kinds', ['attachment'])->assertJsonPath('total', 1);
    }

    public function test_an_advisor_clocks_in_but_has_no_leave(): void
    {
        $this->leaveTables();
        DB::table('role_permissions')->where('module', 'my_leave')->delete();
        $migration = require database_path('migrations/2026_12_26_000140_my_leave_permission.php');
        $migration->up();
        $migration->up(); // nothing twice
        $role = fn (string $code) => DB::table('roles')->where('code', $code)->value('id');
        $modules = fn (string $code) => DB::table('role_permissions')->where('role_id', $role($code))->orderBy('module')->pluck('module')->all();
        $this->assertSame(['my_leave', 'self_service'], $modules('officer')); // everyone else keeps leave
        $this->assertSame(['notice_board', 'self_service'], $modules('advisor'));
        $this->assertNotContains('my_leave', $modules('hr')); // a role without own attendance gains nothing

        DB::table('users')->where('id', $this->u['O']->id)->update(['role' => 'advisor']);
        $advisor = User::findOrFail($this->u['O']->id);
        $this->assertTrue($advisor->may('self_service', 'create'));
        $body = ['leave_type_id' => 1, 'start_date' => '2026-12-29', 'end_date' => '2026-12-29'];
        $this->actingAs($advisor)->postJson(self::URL.'/me/leave-requests', $body)->assertForbidden();
        $this->postJson(self::URL.'/me/leave-requests/1/resubmit', ['reason' => 'x'])->assertForbidden();
        foreach (['/me/leave', '/me/leave-requests/1/certificate.pdf', '/leave/days?'.http_build_query($body)] as $path) {
            $this->getJson(self::URL.$path)->assertForbidden();
        }
        $this->assertDatabaseCount('leave_requests', 0);
        $approver = new \ReflectionMethod(User::class, 'takesApprovals');
        $this->assertFalse($approver->invoke($advisor));
        $this->party('team', 'Advisers', ['O']);
        $this->assertTrue($approver->invoke($advisor)); // still finds the steps they must take
    }

    public function test_publish_does_not_capture_old_requests_other_units_or_other_types(): void
    {
        $this->leaveTables();
        $this->submitLeave();
        $this->publishAnnual();
        $this->submitLeave('O', 2, '2026-12-30');
        $this->submitLeave('X');
        $this->assertDatabaseCount('approval_requests', 0);
    }


    public function test_missing_supervisor_is_held_for_authorised_reassignment(): void
    {
        $this->leaveTables();
        $this->publishAnnual();
        DB::table('employees')->where('employee_id', 'O')->update(['supervisor_id' => null]);
        $this->submitLeave();
        $this->assertSame([], $this->inbox('H'));
        $task = $this->actingAs($this->u['admin'])->getJson(self::URL.'/workflows')
            ->assertOk()->assertJsonPath('review.0.blocked', true)->json('review.0.id');
        $url = self::URL."/workflows/tasks/$task/reassign";
        $payload = ['employee_id' => 'M', 'reason' => 'Approved cover'];
        $this->actingAs($this->u['O'])->postJson($url, $payload)->assertForbidden();
        $this->actingAs($this->u['admin'])->postJson($url, $payload)->assertNoContent();
        $this->postJson($url, $payload)->assertConflict();
        $this->assertSame($task, $this->inbox('M')[0]['workflow']['task_id']);
        $this->assertDatabaseCount('leave_and_duty', 0);
    }
}
