<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EntraUnitGroup;
use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraDirectorySync;
use App\Services\Identity\EntraException;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Entra ID groups attached to units of the organisation tree (Organisation page). HR officers
 * and ministry administrators attach and sync the groups of their own units; the Administrator
 * those of every unit.
 */
class EntraGroupController extends Controller
{
    private const GUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public function __construct(private readonly OrgStructure $org) {}

    /** GET /org/entra-groups: the groups of the units this user manages. */
    public function index(Request $request)
    {
        $units = $request->user()->unitIds();
        $staff = Employee::whereNotNull('entra_unit_group_id')->where('employment_status', 'active')
            ->select('entra_unit_group_id', DB::raw('count(*) as n'))->groupBy('entra_unit_group_id')->pluck('n', 'entra_unit_group_id');

        return [
            'enabled' => EntraClient::enabled(),
            'groups' => EntraUnitGroup::when($units !== null, fn ($q) => $q->whereIn('department_id', $units ?: [0]))
                ->orderBy('display_name')->get()->map(fn (EntraUnitGroup $g) => $this->present($g, (int) ($staff[$g->id] ?? 0))),
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'unit_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'group_id' => ['required', 'string', 'regex:'.self::GUID],
        ] + $this->optionRules());
        if (! $request->user()->coversUnit((int) $data['unit_id'])) {
            return response()->json(['error' => 'OUTSIDE_YOUR_ORGANISATION'], 403);
        }
        $groupId = strtolower($data['group_id']);
        if ($taken = EntraUnitGroup::whereRaw('LOWER(group_id) = ?', [$groupId])->first()) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['group_id' => [
                'This group is already attached to '.($this->org->path($taken->department_id) ?? 'another unit').'.']]], 422);
        }
        if (! EntraClient::enabled()) {
            return response()->json(['error' => 'ENTRA_DISABLED'], 409);
        }
        try {
            $group = app(EntraClient::class)->group($groupId);
        } catch (EntraException $e) {
            report($e);

            return response()->json(['error' => 'GROUP_NOT_READABLE'], 503);
        }
        if (! $group) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['group_id' => ['No group with this Object ID in Entra ID.']]], 422);
        }
        $link = EntraUnitGroup::create([
            'department_id' => (int) $data['unit_id'],
            'group_id' => $groupId,
            'display_name' => mb_substr($group['displayName'], 0, 256),
            'add_members' => (bool) ($data['add_members'] ?? false),
            'placement' => $data['placement'] ?? 'unplaced',
            'follow_managers' => (bool) ($data['follow_managers'] ?? true),
            'active' => true,
            'created_by' => Audit::actorFor($request->user()),
        ]);
        Audit::record(Audit::actorFor($request->user()), 'entra.group_attached', 'entra_group:'.$link->id,
            ['group' => $link->display_name, 'group_id' => $groupId, 'unit' => $link->department_id] + $this->options($link));

        return response()->json($this->present($link, 0), 201);
    }

    public function update(Request $request, int $id)
    {
        $link = $this->find($request, $id);
        $data = $request->validate([
            'unit_id' => ['sometimes', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'active' => 'sometimes|boolean',
        ] + $this->optionRules());
        if (isset($data['unit_id']) && ! $request->user()->coversUnit((int) $data['unit_id'])) {
            return response()->json(['error' => 'OUTSIDE_YOUR_ORGANISATION'], 403);
        }
        $link->fill(array_filter([
            'department_id' => $data['unit_id'] ?? null,
            'add_members' => $data['add_members'] ?? null,
            'placement' => $data['placement'] ?? null,
            'follow_managers' => $data['follow_managers'] ?? null,
            'active' => $data['active'] ?? null,
        ], fn ($v) => $v !== null));
        $changed = array_keys($link->getDirty());
        $link->save();
        if ($changed) {
            Audit::record(Audit::actorFor($request->user()), 'entra.group_changed', 'entra_group:'.$link->id,
                ['group' => $link->display_name, 'changed' => $changed] + $this->options($link));
        }

        return $this->present($link, null);
    }

    /** Detach: nobody is removed or moved; the people keep their unit, HR places them from now on. */
    public function destroy(Request $request, int $id)
    {
        $link = $this->find($request, $id);
        DB::transaction(function () use ($link) {
            Employee::where('entra_unit_group_id', $link->id)->update(['entra_unit_group_id' => null]);
            $link->delete();
        });
        Audit::record(Audit::actorFor($request->user()), 'entra.group_detached', 'entra_group:'.$link->id,
            ['group' => $link->display_name, 'group_id' => $link->group_id, 'unit' => $link->department_id]);

        return response()->noContent();
    }

    /** POST /org/entra-groups/{id}/sync: read this one group now. */
    public function sync(Request $request, int $id, EntraDirectorySync $sync)
    {
        $link = $this->find($request, $id);
        if (! EntraClient::enabled()) {
            return response()->json(['error' => 'ENTRA_DISABLED'], 409);
        }
        if (! $link->active) {
            return response()->json(['error' => 'GROUP_PAUSED'], 409);
        }
        try {
            return $sync->syncGroups(Audit::actorFor($request->user()), null, $link->id);
        } catch (EntraException $e) {
            report($e);

            return response()->json(['error' => $e->reason], 503);
        }
    }

    private function find(Request $request, int $id): EntraUnitGroup
    {
        $link = EntraUnitGroup::findOrFail($id);
        abort_unless($request->user()->coversUnit($link->department_id), 404);

        return $link;
    }

    private function optionRules(): array
    {
        return [
            'add_members' => 'sometimes|boolean',
            'placement' => ['sometimes', Rule::in(EntraUnitGroup::PLACEMENTS)],
            'follow_managers' => 'sometimes|boolean',
        ];
    }

    private function options(EntraUnitGroup $g): array
    {
        return ['add_members' => $g->add_members, 'placement' => $g->placement, 'follow_managers' => $g->follow_managers, 'active' => $g->active];
    }

    private function present(EntraUnitGroup $g, ?int $staff): array
    {
        return [
            'id' => $g->id,
            'unit_id' => $g->department_id,
            'unit' => $this->org->path($g->department_id),
            'group_id' => $g->group_id,
            'display_name' => $g->display_name,
            'staff' => $staff ?? Employee::where('entra_unit_group_id', $g->id)->where('employment_status', 'active')->count(),
            'last_synced_at' => $g->last_synced_at?->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i'),
            'last_counts' => $g->last_counts,
        ] + $this->options($g);
    }
}
