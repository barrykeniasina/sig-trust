<?php

namespace App\Services\Workflow;

use App\Models\ActingSupervisor;
use App\Models\Employee;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/** Offices (one holder at a time) and teams (many members), with dates. Nothing is deleted: a member's time is ended. */
final class Parties
{
    public function find(int $id): object
    {
        return DB::table('approval_parties')->where('id', $id)->first() ?? throw new WorkflowException('NOT_FOUND', 'This office or team no longer exists.', 404);
    }

    public function create(int $unit, string $kind, string $name, User $actor): int
    {
        return DB::transaction(function () use ($unit, $kind, $name, $actor) {
            $this->unique($unit, $name);
            $id = DB::table('approval_parties')->insertGetId(['unit_id' => $unit, 'kind' => $kind, 'name' => $name, 'active' => true,
                'created_by' => $actor->id, 'created_at' => Workflows::now()]);
            Audit::record(Audit::actorFor($actor), 'approval_party.created', 'party:'.$id, ['unit' => $unit, 'kind' => $kind, 'name' => $name]);

            return $id;
        });
    }

    private function unique(int $unit, string $name, ?int $except = null): void
    {
        if (DB::table('approval_parties')->where('unit_id', $unit)->where('name', $name)->when($except, fn ($q) => $q->where('id', '<>', $except))->exists()) {
            throw new WorkflowException('NAME_TAKEN', 'This unit already has an office or team with that name.');
        }
    }

    public function update(int $id, string $name, bool $active, User $actor): void
    {
        DB::transaction(function () use ($id, $name, $active, $actor) {
            $party = $this->find($id);
            $this->unique((int) $party->unit_id, $name, $id);
            if (! $active && DB::table('approval_route_steps as s')->join('approval_routes as r', 'r.id', '=', 's.route_id')
                ->where(fn ($q) => $q->where('s.party_id', $id)->orWhere('s.skip_party_id', $id))->where('r.status', 'published')->exists()) {
                throw new WorkflowException('IN_USE', 'A published workflow uses this. Publish a version without it first.', 409);
            }
            DB::table('approval_parties')->where('id', $id)->update(['name' => $name, 'active' => $active]);
            Audit::record(Audit::actorFor($actor), 'approval_party.changed', 'party:'.$id,
                ['name' => [$party->name, $name], 'active' => [(bool) $party->active, $active]]);
        });
    }

    public function add(int $id, string $employee, string $from, ?string $to, string $reference, User $actor): void
    {
        DB::transaction(function () use ($id, $employee, $from, $to, $reference, $actor) {
            $party = DB::table('approval_parties')->where('id', $id)->lockForUpdate()->first();
            if (! $party || ! $party->active) {
                throw new WorkflowException('NOT_FOUND', 'This office or team is not active.');
            }
            if (! Employee::whereKey($employee)->where('employment_status', 'active')->whereNull('status_hold')->exists()) {
                throw new WorkflowException('EMPLOYEE_INACTIVE', 'Choose an active employee.');
            }
            $overlap = DB::table('approval_party_members')->where('party_id', $id)
                ->when($party->kind === 'team', fn ($q) => $q->where('employee_id', $employee))
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from))
                ->when($to, fn ($q) => $q->where('starts_on', '<=', $to))->exists();
            if ($overlap) {
                throw new WorkflowException('OVERLAP', $party->kind === 'office' ? 'Someone already holds this office in those dates. End their time first.'
                    : 'This person is already in the team in those dates.', 409);
            }
            $row = DB::table('approval_party_members')->insertGetId(['party_id' => $id, 'employee_id' => $employee, 'starts_on' => $from, 'ends_on' => $to,
                'reference' => $reference, 'created_by' => $actor->id, 'created_at' => Workflows::now()]);
            Audit::record(Audit::actorFor($actor), 'approval_party.member_added', 'party:'.$id,
                ['member' => $row, 'employee' => $employee, 'from' => $from, 'to' => $to, 'reference' => $reference]);
        });
    }

    public function member(int $id): object
    {
        return DB::table('approval_party_members')->where('id', $id)->first() ?? throw new WorkflowException('NOT_FOUND', 'This entry no longer exists.', 404);
    }

    /** $last: their last day. Yesterday or later, so nobody's past authority is rewritten. */
    public function end(int $id, string $last, string $reference, User $actor): void
    {
        DB::transaction(function () use ($id, $last, $reference, $actor) {
            $member = DB::table('approval_party_members')->where('id', $id)->lockForUpdate()->first();
            $yesterday = now()->parse(ActingSupervisor::today())->subDay()->toDateString();
            if ($last < $yesterday || ($member->ends_on && $last > substr($member->ends_on, 0, 10))) {
                throw new WorkflowException('BAD_DATE', 'Choose yesterday or later, and no later than the end already recorded.');
            }
            DB::table('approval_party_members')->where('id', $id)->update(['ends_on' => $last]);
            Audit::record(Audit::actorFor($actor), 'approval_party.member_ended', 'party:'.$member->party_id,
                ['member' => $id, 'employee' => $member->employee_id, 'to' => $last, 'reference' => $reference]);
        });
    }
}
