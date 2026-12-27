<?php

namespace App\Http\Controllers\Api;

use App\Models\ActingSupervisor;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Services\Leave\LeaveWorkflow;
use App\Services\Organisation\OrgStructure;
use App\Services\Organisation\UnitModules;
use App\Services\Workflow\Approvals;
use App\Services\Workflow\Parties;
use App\Services\Workflow\StepResolver;
use App\Services\Workflow\WorkflowException;
use App\Services\Workflow\Workflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Administration → Workflows. Everything is limited to the units the user covers. */
final class WorkflowController
{
    public function __construct(private Workflows $workflows, private Parties $parties, private StepResolver $resolver,
        private OrgStructure $org, private UnitModules $modules) {}

    private function guarded(callable $action)
    {
        try {
            return $action() ?? response()->noContent();
        } catch (WorkflowException $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage(), 'errors' => ['workflow' => [$e->getMessage()]]], $e->status);
        }
    }

    private function covers(Request $request, int|string $unit): void
    {
        abort_unless($request->user()->coversUnit((int) $unit), 403);
    }

    private function route(Request $request, int $id): object
    {
        $route = $this->workflows->find($id);
        $this->covers($request, $route->unit_id);

        return $route;
    }

    private function party(Request $request, int $id): object
    {
        $party = $this->parties->find($id);
        $this->covers($request, $party->unit_id);

        return $party;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $covered = fn ($row) => $user->coversUnit((int) $row->unit_id);
        $names = DB::table('users')->pluck('display_name', 'id');
        $steps = DB::table('approval_route_steps')->orderBy('position')->get()->groupBy('route_id');
        $today = ActingSupervisor::today();
        $members = DB::table('approval_party_members as m')->join('employees as e', 'e.employee_id', '=', 'm.employee_id')
            ->orderByDesc('m.starts_on')->get(['m.*', 'e.display_name'])->groupBy('party_id');
        $on = $this->modules->units('workflow');
        $uses = array_map(fn ($type) => $this->workflows->coverage($type), array_combine(array_keys(Workflows::TYPES), array_keys(Workflows::TYPES)));

        return response()->json([
            'review' => ! $user->may('workflows', 'update') ? [] : DB::table('approval_tasks as t')
                ->join('approval_requests as r', 'r.id', '=', 't.request_id')
                ->join('approval_route_steps as s', 's.id', '=', 't.step_id')
                ->where('r.request_type', 'leave')->where('r.status', 'in_progress')->where('t.status', 'open')
                ->where(fn ($q) => $q->where('t.needs_review', true)->orWhere('t.late', true))
                ->orderBy('t.id')->get(['t.id', 'r.unit_id', 'r.title', 's.name', 't.needs_review'])
                ->filter($covered)->values()->map(fn ($t) => ['id' => (int) $t->id, 'title' => $t->title,
                    'step' => $t->name, 'blocked' => (bool) $t->needs_review]),
            'types' => collect(Workflows::TYPES)->map(fn ($t, $key) => ['key' => $key, 'name' => $t['name'], 'who' => $t['who'], 'live' => $key === 'leave' ? LeaveWorkflow::mode() === 'on' : $t['live']])->values(),
            'leave_mode' => LeaveWorkflow::mode(),
            // To compare before switching the workflow on; not needed after.
            'checks' => LeaveWorkflow::mode() !== 'on' && $user->may('workflows', 'update') ? $this->checks($covered) : [],
            'second_person' => $this->workflows->secondPerson(),
            'workflows' => DB::table('approval_routes')->orderByDesc('version')->get()->filter($covered)->map(fn ($r) => [
                'id' => (int) $r->id, 'type' => $r->request_type, 'unit_id' => (int) $r->unit_id, 'path' => $this->org->path((int) $r->unit_id),
                'version' => (int) $r->version, 'status' => $r->status, 'revision' => (int) $r->revision, 'reference' => $r->reference,
                'module_on' => in_array((int) $r->unit_id, $on, true),
                'drafted' => ['by' => $names[$r->drafted_by] ?? null, 'at' => $r->drafted_at, 'me' => (int) $r->drafted_by === (int) $user->id],
                'published' => $r->published_at ? ['by' => $names[$r->published_by] ?? null, 'at' => $r->published_at] : null,
                'retired_at' => $r->retired_at,
                'steps' => ($steps[$r->id] ?? collect())->map(fn ($s) => ['name' => $s->name, 'who' => $s->who, 'action' => $s->action,
                    'party_id' => $s->party_id ? (int) $s->party_id : null, 'leave_type_id' => $s->leave_type_id ? (int) $s->leave_type_id : null,
                    'skip_party_id' => $s->skip_party_id ? (int) $s->skip_party_id : null,
                    'remind_days' => (int) $s->remind_days])->values(),
            ])->values(),
            'parties' => DB::table('approval_parties')->orderBy('name')->get()->filter($covered)->map(fn ($p) => [
                'id' => (int) $p->id, 'unit_id' => (int) $p->unit_id, 'path' => $this->org->path((int) $p->unit_id), 'kind' => $p->kind,
                'name' => $p->name, 'active' => (bool) $p->active,
                'has_login' => $this->resolver->accounts($this->resolver->members((int) $p->id))->isNotEmpty(),
                'members' => ($members[$p->id] ?? collect())->map(fn ($m) => ['id' => (int) $m->id, 'employee_id' => $m->employee_id,
                    'name' => $m->display_name, 'starts_on' => substr($m->starts_on, 0, 10), 'ends_on' => $m->ends_on ? substr($m->ends_on, 0, 10) : null,
                    'reference' => $m->reference, 'ended' => $m->ends_on && substr($m->ends_on, 0, 10) < $today])->values(),
            ])->values(),
            'units' => collect($on)->filter(fn ($id) => $user->coversUnit($id))
                ->map(fn ($id) => ['id' => $id, 'path' => $this->org->path($id)])->sortBy('path')->values(),
            // Every unit the reader covers, to filter and to add a workflow: whether the module is on and whose workflow it uses.
            'places' => $this->org->units()->filter(fn ($u) => $user->coversUnit((int) $u->id))->sortBy('name')->values()->map(fn ($u) => [
                'id' => (int) $u->id, 'name' => $u->name, 'parent_id' => $u->parent_id ? (int) $u->parent_id : null, 'kind' => $u->kind, 'active' => (bool) $u->active,
                'module_on' => in_array((int) $u->id, $on, true),
                'uses' => array_map(fn ($used) => isset($used[$u->id]) ? ['unit_id' => $used[$u->id], 'path' => $this->org->path($used[$u->id])] : null, $uses),
            ]),
            'leave_types' => LeaveType::where('active', true)->orderBy('name')->get(['id', 'name']),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Check mode: the newest requests, who was asked and decided, and who the workflow would have asked. */
    private function checks(callable $covered): array
    {
        return DB::table('leave_workflow_checks as c')->join('leave_requests as l', 'l.id', '=', 'c.leave_request_id')
            ->join('employees as e', 'e.employee_id', '=', 'l.employee_id')->join('approval_routes as r', 'r.id', '=', 'c.route_id')
            ->leftJoin('users as s', 's.id', '=', 'l.supervisor_decided_by')->leftJoin('users as h', 'h.id', '=', 'l.hr_decided_by')
            ->orderByDesc('c.created_at')->limit(200)
            ->get(['l.id', 'c.unit_id', 'e.display_name', 'l.status', 'c.plan', 'c.unresolved', 'c.created_at', 'r.version', 's.display_name as supervisor', 'h.display_name as hr'])
            ->filter($covered)->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->display_name, 'status' => $c->status, 'at' => $c->created_at,
                'version' => (int) $c->version, 'unresolved' => (bool) $c->unresolved, 'supervisor' => $c->supervisor, 'hr' => $c->hr]
                + json_decode($c->plan, true))->values()->all();
    }

    /** Staff to choose from, within scope. */
    public function people(Request $request)
    {
        $term = '%'.addcslashes($request->validate(['search' => 'required|string|min:2|max:80'])['search'], '%_[\\').'%';

        return Employee::where('employment_status', 'active')->whereNull('status_hold')->tap(fn ($q) => $request->user()->limitToVisible($q))
            ->where(fn ($q) => $q->whereRaw("display_name like ? escape '\\'", [$term])->orWhereRaw("employee_id like ? escape '\\'", [$term]))
            ->orderBy('display_name')->limit(20)->get(['employee_id', 'display_name', 'position_title']);
    }

    public function draft(Request $request)
    {
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(Workflows::TYPES))], 'unit_id' => 'required|integer:strict|min:1']);
        $this->covers($request, $data['unit_id']);

        return $this->guarded(fn () => response()->json(['id' => $this->workflows->draft($data['type'], $data['unit_id'], $request->user())], 201));
    }

    public function save(Request $request, int $id)
    {
        $data = $request->validate([
            'revision' => 'required|integer:strict', 'steps' => 'required|array|list|min:1|max:10',
            'steps.*.name' => 'required|string|max:80', 'steps.*.who' => ['required', Rule::in(['direct_manager', 'new_manager', 'office', 'team', 'hr'])],
            'steps.*.action' => ['required', Rule::in(Workflows::ACTIONS)], 'steps.*.party_id' => 'nullable|integer:strict', 'steps.*.skip_party_id' => 'nullable|integer:strict',
            'steps.*.leave_type_id' => 'nullable|integer:strict|exists:leave_types,id', 'steps.*.remind_days' => 'required|integer:strict|min:1|max:30',
        ]);

        return $this->guarded(function () use ($request, $id, $data) {
            $this->route($request, $id);
            foreach ($data['steps'] as $step) {
                foreach (['party_id', 'skip_party_id'] as $key) {
                    if (! empty($step[$key])) {
                        $this->party($request, $step[$key]);
                    }
                }
            }
            $this->workflows->save($id, $data['steps'], $data['revision'], $request->user());
        });
    }

    public function discard(Request $request, int $id)
    {
        return $this->guarded(function () use ($request, $id) {
            $this->route($request, $id);
            $this->workflows->discard($id, $request->user());
        });
    }

    public function reassign(Request $request, int $id, Approvals $engine)
    {
        $data = $request->validate(['employee_id' => 'required|string|max:50', 'reason' => 'required|string|min:3|max:200']);
        $actor = $request->user();
        abort_unless($actor->coversEmployee($data['employee_id']), 403);

        return $this->guarded(fn () => DB::transaction(function () use ($engine, $id, $actor, $data) {
            $route = $engine->request((int) $engine->task($id)->request_id, true);
            $task = $engine->task($id);
            abort_unless($route->request_type === 'leave' && $actor->coversUnit((int) $route->unit_id)
                && $actor->employee_id !== $route->applicant_id && (int) $route->requested_by !== (int) $actor->id, 403);
            abort_unless($task->needs_review || $task->late, 409);
            $engine->reassign($actor, $id, $data['employee_id'], $data['reason']);
        }));
    }

    public function publish(Request $request, int $id)
    {
        $data = $request->validate(['revision' => 'required|integer:strict', 'reference' => DirectoryLinkController::REFERENCE]);

        return $this->guarded(function () use ($request, $id, $data) {
            $this->route($request, $id);
            $this->workflows->publish($id, $data['revision'], $data['reference'], $request->user());
        });
    }

    public function retire(Request $request, int $id)
    {
        $data = $request->validate(['reference' => DirectoryLinkController::REFERENCE]);

        return $this->guarded(function () use ($request, $id, $data) {
            $this->route($request, $id);
            $this->workflows->retire($id, $data['reference'], $request->user());
        });
    }

    public function secondPerson(Request $request)
    {
        abort_unless($request->user()->scope() === 'all', 403);
        $this->workflows->setSecondPerson($request->validate(['on' => 'required|boolean:strict'])['on'], $request->user());

        return response()->noContent();
    }

    /** Who each step would go to for one person. Nothing is sent or saved. */
    public function try(Request $request, int $id)
    {
        $data = $request->validate(['employee_id' => 'required|string|max:50|exists:employees,employee_id',
            'new_manager_id' => 'nullable|string|max:50|exists:employees,employee_id', 'leave_type_id' => 'nullable|integer:strict|exists:leave_types,id']);
        foreach (array_filter([$data['employee_id'], $data['new_manager_id'] ?? null]) as $person) {
            abort_unless($request->user()->coversEmployee($person), 403);
        }

        return $this->guarded(function () use ($request, $id, $data) {
            $route = $this->route($request, $id);
            $person = Employee::find($data['employee_id']);
            $plan = $this->resolver->plan($this->workflows->steps($id), (object) ['request_type' => $route->request_type,
                'unit_id' => $person->department_id, 'applicant_id' => $person->employee_id, 'new_manager_id' => $data['new_manager_id'] ?? null,
                'leave_type_id' => $data['leave_type_id'] ?? null, 'requested_by' => 0]);
            $covered = $person->department_id && in_array((int) $route->unit_id, array_map(fn ($u) => (int) $u->id, $this->org->chain($person->department_id)), true);

            return response()->json(['name' => $person->display_name, 'covered' => $covered, 'steps' => array_map(fn ($row) => [
                'name' => $row['step']->name, 'action' => $row['action'], 'skipped' => $row['status'] === 'skipped',
                'needs_review' => $row['needs_review'], 'reason' => $row['reason'],
                'people' => $row['users']->take(10)->map(fn ($u) => $u->display_name)->values(), 'count' => $row['users']->count(),
            ], $plan)]);
        });
    }

    public function storeParty(Request $request)
    {
        $data = $request->validate(['unit_id' => 'required|integer:strict|min:1', 'kind' => 'required|in:office,team', 'name' => 'required|string|min:2|max:100']);
        abort_unless($this->org->units()->has($data['unit_id']), 422);
        $this->covers($request, $data['unit_id']);

        return $this->guarded(fn () => response()->json(['id' => $this->parties->create($data['unit_id'], $data['kind'], trim($data['name']), $request->user())], 201));
    }

    public function updateParty(Request $request, int $id)
    {
        $data = $request->validate(['name' => 'required|string|min:2|max:100', 'active' => 'required|boolean:strict']);

        return $this->guarded(function () use ($request, $id, $data) {
            $this->party($request, $id);
            $this->parties->update($id, trim($data['name']), $data['active'], $request->user());
        });
    }

    public function addMember(Request $request, int $id)
    {
        $data = $request->validate(['employee_id' => 'required|string|max:50', 'starts_on' => 'required|date_format:Y-m-d|after_or_equal:'.ActingSupervisor::today(),
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on', 'reference' => DirectoryLinkController::REFERENCE]);

        return $this->guarded(function () use ($request, $id, $data) {
            $this->party($request, $id);
            abort_unless($request->user()->coversEmployee($data['employee_id']), 403);
            $this->parties->add($id, $data['employee_id'], $data['starts_on'], $data['ends_on'] ?? null, $data['reference'], $request->user());
        });
    }

    public function endMember(Request $request, int $id)
    {
        $data = $request->validate(['last_day' => 'required|date_format:Y-m-d', 'reference' => DirectoryLinkController::REFERENCE]);

        return $this->guarded(function () use ($request, $id, $data) {
            $this->party($request, (int) $this->parties->member($id)->party_id);
            $this->parties->end($id, $data['last_day'], $data['reference'], $request->user());
        });
    }
}
