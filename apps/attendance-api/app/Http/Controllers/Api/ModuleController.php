<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\OrgStructure;
use App\Services\Organisation\ReportingGroups;
use App\Services\Organisation\UnitModules;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Administration → Modules: which ministries, divisions and units use a module. Administrator only. */
final class ModuleController
{
    public function __construct(private UnitModules $modules, private OrgStructure $org, private ReportingGroups $groups) {}

    private function authorize(Request $request): void
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
    }

    public function index(Request $request)
    {
        $this->authorize($request);
        $settings = DB::table('unit_modules')->leftJoin('users', 'users.id', '=', 'unit_modules.changed_by')
            ->orderBy('unit_modules.id')->get(['unit_id', 'module', 'enabled', 'reference', 'changed_at', 'users.username as changed_by']);

        return response()->json([
            'modules' => collect(UnitModules::ALL)->map(fn ($m, $key) => ['key' => $key, 'name' => $m[0], 'description' => $m[1],
                'on' => $this->modules->units($key)])->values(),
            'settings' => $settings->map(fn ($s) => ['unit_id' => (int) $s->unit_id, 'enabled' => (bool) $s->enabled,
                'path' => $this->org->path((int) $s->unit_id)] + (array) $s)->all(),
            // With inactive units, whose settings can still be removed.
            'units' => $this->org->units()->map(fn ($u) => ['id' => (int) $u->id, 'path' => $this->org->path((int) $u->id), 'name' => $u->name,
                'parent_id' => $u->parent_id ? (int) $u->parent_id : null, 'kind' => $u->kind, 'active' => $this->groups->active((int) $u->id)])->sortBy('path')->values(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request)
    {
        $this->authorize($request);
        $data = $request->validate([
            'unit_id' => 'required|integer:strict|min:1',
            'module' => ['required', Rule::in(array_keys(UnitModules::ALL))],
            'enabled' => 'present|nullable|boolean:strict',
            'reference' => DirectoryLinkController::REFERENCE,
        ]);
        abort_unless($this->org->units()->has($data['unit_id']), 422);
        abort_if($data['enabled'] && ! $this->groups->active($data['unit_id']), 422);
        $this->modules->set($data['unit_id'], $data['module'], $data['enabled'], $data['reference'], $request->user());

        return response()->noContent();
    }
}
