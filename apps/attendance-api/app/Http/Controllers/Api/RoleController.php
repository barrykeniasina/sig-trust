<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Roles and permissions: each role's scope and Create/Read/Update/Delete per module.
 * Built-in roles can be changed but not removed; the administrator role always keeps
 * the right to manage accounts and roles, so the system cannot be locked.
 */
class RoleController extends Controller
{
    public function index()
    {
        $counts = User::where('active', true)->select('role', DB::raw('count(*) as n'))->groupBy('role')->pluck('n', 'role');

        return [
            'modules' => collect(Modules::ALL)->map(fn ($m, $key) => [
                'key' => $key, 'name' => $m[0], 'group' => $m[1], 'actions' => $m[2],
            ])->values(),
            'scopes' => Modules::SCOPES,
            'locked' => Modules::ADMIN_LOCKED,
            'roles' => Role::with('permissions')->orderByDesc('built_in')->orderBy('id')->get()->map(fn (Role $r) => [
                'id' => $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'description' => $r->description,
                'scope' => $r->scope,
                'built_in' => $r->built_in,
                'users' => (int) ($counts[$r->code] ?? 0),
                'grants' => (object) $r->grants(),
            ]),
        ];
    }

    /** POST /roles {code, name, description, scope, copy_from?} */
    public function store(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('roles', 'code')], // also deleted roles: codes are never reused
            'name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')->whereNull('deleted_at')],
            'description' => 'nullable|string|max:300',
            'scope' => ['required', Rule::in(Modules::SCOPES)],
            'copy_from' => ['nullable', 'integer', Rule::exists('roles', 'id')->whereNull('deleted_at')],
        ]);
        $role = DB::transaction(function () use ($data) {
            $role = Role::create(['code' => $data['code'], 'name' => trim($data['name']), 'description' => $data['description'] ?? null,
                'scope' => $data['scope'], 'built_in' => false]);
            if (! empty($data['copy_from'])) {
                $this->saveGrants($role, Role::with('permissions')->find($data['copy_from'])->grants());
            }

            return $role;
        });
        Audit::record(Audit::actorFor($request->user()), 'role.created', 'role:'.$role->code, ['scope' => $role->scope, 'copied_from' => $data['copy_from'] ?? null]);

        return response()->json(['id' => $role->id], 201);
    }

    /** PUT /roles/{id} {name, description, scope, grants: {module: [actions]}} */
    public function update(Request $request, int $id)
    {
        $role = Role::with('permissions')->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')->ignore($role->id)->whereNull('deleted_at')],
            'description' => 'nullable|string|max:300',
            'scope' => ['required', Rule::in(Modules::SCOPES)],
            'grants' => 'present|array',
            'grants.*' => 'array',
            'grants.*.*' => ['string', Rule::in(Modules::ACTIONS)],
        ]);
        $grants = [];
        foreach ($data['grants'] as $module => $actions) {
            if (! isset(Modules::ALL[$module])) {
                return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['grants' => ["Unknown module: $module"]]], 422);
            }
            $grants[$module] = array_values(array_unique(array_filter($actions, fn ($a) => Modules::applies($module, $a))));
        }
        if ($role->code === Modules::LOCKED_ROLE) {
            foreach (Modules::ADMIN_LOCKED as $module => $actions) {
                if (array_diff($actions, $grants[$module] ?? [])) {
                    return response()->json(['error' => 'ADMIN_LOCKED'], 409);
                }
            }
            if ($data['scope'] !== 'all') {
                return response()->json(['error' => 'ADMIN_LOCKED'], 409);
            }
        }
        // A role that someone in it uses to edit roles must keep that right (no self lock-out).
        if ($request->user()->role === $role->code && ! in_array('update', $grants['roles'] ?? [], true)) {
            return response()->json(['error' => 'ADMIN_LOCKED'], 409);
        }
        $before = $role->grants();
        DB::transaction(function () use ($role, $data, $grants) {
            $role->fill(['name' => trim($data['name']), 'description' => $data['description'] ?? null, 'scope' => $data['scope']])->save();
            $this->saveGrants($role, $grants);
        });
        $after = Role::with('permissions')->find($role->id)->grants();
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $module) {
            $added = array_values(array_diff($after[$module] ?? [], $before[$module] ?? []));
            $removed = array_values(array_diff($before[$module] ?? [], $after[$module] ?? []));
            if ($added || $removed) {
                $changes[$module] = array_filter(['added' => $added, 'removed' => $removed]);
            }
        }
        Audit::record(Audit::actorFor($request->user()), 'role.updated', 'role:'.$role->code, ['scope' => $role->scope, 'changes' => $changes]);

        return ['id' => $role->id, 'changes' => $changes];
    }

    public function destroy(Request $request, int $id)
    {
        $role = Role::findOrFail($id);
        if ($role->built_in) {
            return response()->json(['error' => 'ROLE_BUILT_IN'], 409);
        }
        if (User::where('role', $role->code)->exists()) {
            return response()->json(['error' => 'ROLE_IN_USE'], 409);
        }
        $role->forceFill(['deleted_by' => $request->user()->id])->save();
        $role->delete(); // soft: Administration → Deleted items restores it
        Audit::record(Audit::actorFor($request->user()), 'role.removed', 'role:'.$role->code);

        return response()->noContent();
    }

    /** @param array<string, list<string>> $grants */
    private function saveGrants(Role $role, array $grants): void
    {
        RolePermission::where('role_id', $role->id)->delete();
        foreach ($grants as $module => $actions) {
            if (! $actions) {
                continue;
            }
            RolePermission::create(['role_id' => $role->id, 'module' => $module] + array_combine(
                array_map(fn ($a) => 'can_'.$a, Modules::ACTIONS),
                array_map(fn ($a) => in_array($a, $actions, true), Modules::ACTIONS),
            ));
        }
    }
}
