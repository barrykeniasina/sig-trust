<?php

namespace App\Services\Workflow;

use App\Models\User;
use App\Services\Organisation\OrgStructure;
use App\Services\Organisation\UnitModules;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Drafts, versions and publishing. A published version is never edited: a change is a new draft,
 * and requests already open stay on the version they started with.
 */
final class Workflows
{
    /** 'hr': the permission that makes someone an HR officer for the type. 'live': requests use it. */
    public const TYPES = [
        'manager_change' => ['name' => 'Manager change', 'hr' => ['directory_changes', 'update'], 'live' => false,
            'who' => ['new_manager', 'direct_manager', 'office', 'team', 'hr'],
            'start' => [['New manager accepts', 'new_manager', 'recommend'], ['HR approves', 'hr', 'approve']]],
        'leave' => ['name' => 'Leave', 'hr' => ['leave_admin', 'update'], 'live' => false,
            'who' => ['direct_manager', 'office', 'team', 'hr'],
            'start' => [['Manager approves', 'direct_manager', 'approve'], ['HR checks and completes', 'hr', 'complete']]],
    ];

    public const ACTIONS = ['recommend', 'approve', 'complete'];

    public const SECOND_PERSON = 'workflow.second_person';

    public function __construct(private OrgStructure $org, private UnitModules $modules, private StepResolver $resolver) {}

    /** Must a different person publish what someone drafted? Off until there are two people to do it. */
    public function secondPerson(): bool
    {
        return json_decode((string) DB::table('settings')->where('key', self::SECOND_PERSON)->value('value')) === true;
    }

    public function setSecondPerson(bool $on, User $actor): void
    {
        $before = $this->secondPerson();
        DB::table('settings')->updateOrInsert(['key' => self::SECOND_PERSON],
            ['value' => json_encode($on), 'updated_by' => Audit::actorFor($actor), 'updated_at' => now('UTC')]);
        if ($before !== $on) {
            Audit::record(Audit::actorFor($actor), 'settings.workflow_second_person', 'setting:'.self::SECOND_PERSON, ['from' => $before, 'to' => $on]);
        }
    }

    /** @return Collection<int, object> */
    public function steps(int $route): Collection
    {
        return DB::table('approval_route_steps')->where('route_id', $route)->orderBy('position')->get();
    }

    /** The published workflow for a unit: its own, or the nearest above. Null: none, or the module is off. */
    public function for(string $type, ?int $unit): ?object
    {
        if (! $unit || ! in_array($unit, $this->modules->units('workflow'), true)) {
            return null;
        }
        $routes = DB::table('approval_routes')->where('request_type', $type)->where('status', 'published')->get()->keyBy(fn ($r) => (int) $r->unit_id);
        foreach ($this->org->chain($unit) as $above) {
            if ($route = $routes->get((int) $above->id)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * for() for every unit at once.
     *
     * @return array<int, int> unit => the unit whose published workflow it uses
     */
    public function coverage(string $type): array
    {
        $routes = DB::table('approval_routes')->where('request_type', $type)->where('status', 'published')->pluck('unit_id')->map(fn ($id) => (int) $id)->flip();
        $used = [];
        foreach ($routes->isEmpty() ? [] : $this->modules->units('workflow') as $unit) {
            foreach ($this->org->chain($unit) as $above) {
                if ($routes->has((int) $above->id)) {
                    $used[$unit] = (int) $above->id;
                    break;
                }
            }
        }

        return $used;
    }

    public function draft(string $type, int $unit, User $actor): int
    {
        if (! in_array($unit, $this->modules->units('workflow'), true)) {
            throw new WorkflowException('MODULE_OFF', 'Turn on the Workflow module for this unit first (Administration, Modules).');
        }

        return DB::transaction(function () use ($type, $unit, $actor) {
            $all = DB::table('approval_routes')->where('request_type', $type)->where('unit_id', $unit)->lockForUpdate()->orderBy('version')->get();
            if ($all->contains('status', 'draft')) {
                throw new WorkflowException('DRAFT_EXISTS', 'There is already a draft for this unit. Continue with that one.', 409);
            }
            $id = DB::table('approval_routes')->insertGetId(['request_type' => $type, 'unit_id' => $unit, 'status' => 'draft',
                'version' => (int) $all->max('version') + 1, 'drafted_by' => $actor->id, 'drafted_at' => self::now()]);
            $from = $all->firstWhere('status', 'published') ?? $all->last();
            $steps = $from ? $this->steps((int) $from->id)->map(fn ($s) => (array) $s)->all()
                : array_map(fn ($s) => ['name' => $s[0], 'who' => $s[1], 'action' => $s[2]], self::TYPES[$type]['start']);
            $this->store($id, $steps);
            Audit::record(Audit::actorFor($actor), 'workflow.drafted', 'workflow:'.$id, ['type' => $type, 'unit' => $unit]);

            return $id;
        });
    }

    private function store(int $route, array $steps): void
    {
        DB::table('approval_route_steps')->where('route_id', $route)->delete();
        foreach (array_values($steps) as $i => $s) {
            DB::table('approval_route_steps')->insert(['route_id' => $route, 'position' => $i + 1, 'name' => trim($s['name']), 'who' => $s['who'],
                'party_id' => $s['party_id'] ?? null, 'skip_party_id' => $s['skip_party_id'] ?? null, 'action' => $s['action'], 'leave_type_id' => $s['leave_type_id'] ?? null,
                'remind_days' => $s['remind_days'] ?? 3]);
        }
    }

    public function find(int $id): object
    {
        return DB::table('approval_routes')->where('id', $id)->first() ?? throw new WorkflowException('NOT_FOUND', 'This workflow no longer exists.', 404);
    }

    private function lockDraft(int $id, ?int $revision = null): object
    {
        $route = DB::table('approval_routes')->where('id', $id)->lockForUpdate()->first();
        if (! $route || $route->status !== 'draft') {
            throw new WorkflowException('NOT_DRAFT', 'Only a draft can be changed. Make a new version instead.', 409);
        }
        if ($revision !== null && (int) $route->revision !== $revision) {
            throw new WorkflowException('CHANGED', 'The draft was changed by someone else. Reload and check it again.', 409);
        }

        return $route;
    }

    public function save(int $id, array $steps, int $revision, User $actor): void
    {
        DB::transaction(function () use ($id, $steps, $revision, $actor) {
            $route = $this->lockDraft($id, $revision);
            $this->validate($route, array_map(fn ($s) => (object) ($s + ['party_id' => null, 'leave_type_id' => null, 'skip_party_id' => null]), $steps));
            $this->store($id, $steps);
            // Whoever last changed the draft is its drafter, so they cannot also be the second person.
            DB::table('approval_routes')->where('id', $id)->update(['revision' => $revision + 1, 'drafted_by' => $actor->id, 'drafted_at' => self::now()]);
            Audit::record(Audit::actorFor($actor), 'workflow.saved', 'workflow:'.$id, ['steps' => array_map(fn ($s) => $s['who'].':'.$s['action'], $steps)]);
        });
    }

    /** The locks that no screen can switch off. */
    private function validate(object $route, array $steps): void
    {
        $fail = fn (string $message) => throw new WorkflowException('INVALID', $message);
        if (! $steps) {
            $fail('Add at least one step.');
        }
        $type = self::TYPES[$route->request_type];
        $parties = DB::table('approval_parties')->get()->keyBy(fn ($p) => (int) $p->id);
        $hasApproval = false;
        $unconditionalApproval = false;
        $onlyType = $steps[0]->leave_type_id;
        foreach ($steps as $i => $s) {
            $n = 'Step '.($i + 1).': ';
            if (! in_array($s->who, $type['who'], true)) {
                $fail($n.'this kind of person does not apply here.');
            }
            $named = in_array($s->who, ['office', 'team'], true);
            $party = $s->party_id ? $parties->get((int) $s->party_id) : null;
            if ($named && (! $party || $party->kind !== $s->who || ! $party->active)) {
                $fail($n.'choose an active '.$s->who.'.');
            }
            if (! $named && $s->party_id) {
                $fail($n.'only an office or a team step names one.');
            }
            if ($s->skip_party_id) {
                if (! ($parties->get((int) $s->skip_party_id)?->active)) {
                    $fail($n.'choose an active office or team for the people who start after this step.');
                }
                if ($i === count($steps) - 1) {
                    $fail($n.'nobody can start after the last step.');
                }
            }
            if ($s->leave_type_id && $route->request_type !== 'leave') {
                $fail($n.'a leave type applies to leave only.');
            }
            if ($s->action === 'complete' && $i !== count($steps) - 1) {
                $fail($n.'"check and complete" must be the last step.');
            }
            if ((int) $s->leave_type_id !== (int) $onlyType) {
                $onlyType = null;
            }
            if ($s->action === 'approve') {
                $hasApproval = true;
                $unconditionalApproval = $unconditionalApproval || ! $s->leave_type_id;
            }
        }
        if (! $hasApproval) {
            $fail('Choose Approve for at least one step. Recommend and Check and complete cannot authorise a request.');
        }
        // A dedicated Annual Leave route covers one type. Mixed routes still need a universal approval.
        if (! $unconditionalApproval && ! ($onlyType && DB::table('leave_types')
            ->where('id', $onlyType)->where('code', 'annual')->where('active', true)->exists())) {
            $fail('Set every step to Only Annual leave, or set an Approve step to All leave.');
        }
        if (end($steps)->action === 'recommend') {
            $fail('The last step must approve, or check and complete.');
        }
    }

    public function publish(int $id, int $revision, string $reference, User $actor): void
    {
        DB::transaction(function () use ($id, $revision, $reference, $actor) {
            $route = $this->lockDraft($id, $revision);
            if ($this->secondPerson() && (int) $route->drafted_by === (int) $actor->id) {
                throw new WorkflowException('SAME_PERSON', 'Someone other than the person who drafted it must publish this workflow.', 403);
            }
            if (! in_array((int) $route->unit_id, $this->modules->units('workflow'), true)) {
                throw new WorkflowException('MODULE_OFF', 'The Workflow module is off for this unit.');
            }
            $steps = $this->steps($id);
            $this->validate($route, $steps->all());
            foreach ($steps as $s) {
                if ($s->party_id && $this->resolver->accounts($this->resolver->members((int) $s->party_id))->isEmpty()) {
                    throw new WorkflowException('EMPTY_PARTY', '"'.$s->name.'" has nobody with an active login today. Record an office holder or team member first.');
                }
            }
            $old = DB::table('approval_routes')->where('request_type', $route->request_type)->where('unit_id', $route->unit_id)->where('status', 'published');
            $previous = $old->value('id');
            $old->update(['status' => 'retired', 'retired_by' => $actor->id, 'retired_at' => self::now()]);
            DB::table('approval_routes')->where('id', $id)->update(['status' => 'published', 'published_by' => $actor->id,
                'published_at' => self::now(), 'reference' => $reference]);
            Audit::record(Audit::actorFor($actor), 'workflow.published', 'workflow:'.$id, ['type' => $route->request_type, 'unit' => (int) $route->unit_id,
                'version' => (int) $route->version, 'replaces' => $previous ? (int) $previous : null, 'reference' => $reference,
                'same_person_drafted' => (int) $route->drafted_by === (int) $actor->id]);
        });
    }

    public function retire(int $id, string $reference, User $actor): void
    {
        DB::transaction(function () use ($id, $reference, $actor) {
            $done = DB::table('approval_routes')->where('id', $id)->where('status', 'published')
                ->update(['status' => 'retired', 'retired_by' => $actor->id, 'retired_at' => self::now()]);
            if (! $done) {
                throw new WorkflowException('NOT_PUBLISHED', 'Only a published workflow can be retired.', 409);
            }
            Audit::record(Audit::actorFor($actor), 'workflow.retired', 'workflow:'.$id, ['reference' => $reference]);
        });
    }

    public function discard(int $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor) {
            $route = $this->lockDraft($id);
            DB::table('approval_route_steps')->where('route_id', $id)->delete();
            DB::table('approval_routes')->where('id', $id)->delete();
            Audit::record(Audit::actorFor($actor), 'workflow.discarded', 'workflow:'.$id, ['type' => $route->request_type, 'unit' => (int) $route->unit_id]);
        });
    }

    public static function now(): string
    {
        return now()->format('Y-m-d H:i:s.v');
    }
}
