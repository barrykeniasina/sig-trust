<?php

namespace App\Http\Controllers\Api;

use App\Http\Middleware\ViewAs;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The Administrator looks at Workforce as a role in one ministry, division or unit (see the ViewAs middleware). */
final class ViewAsController
{
    public function __construct(private OrgStructure $org) {}

    private function administrator(Request $request): void
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
    }

    public function index(Request $request)
    {
        $this->administrator($request);

        return ['roles' => ViewAs::roles(), 'units' => $this->org->units()->sortBy('name')->values()
            ->map(fn ($u) => $u->only(['id', 'name', 'parent_id', 'kind', 'active']))];
    }

    public function store(Request $request)
    {
        $this->administrator($request);
        $data = $request->validate(['role' => ['required', 'string', Rule::in(ViewAs::roles()->pluck('code')->all())], 'unit_id' => 'required|integer:strict|min:1']);
        abort_unless($this->org->units()->has($data['unit_id']), 422);
        $request->session()->put(ViewAs::KEY, $data + ['user_id' => $request->user()->id]);
        Audit::record(Audit::actorFor($request->user()), 'view_as.started', 'unit:'.$data['unit_id'], ['role' => $data['role']]);

        return response()->noContent();
    }

    public function destroy(Request $request)
    {
        if ($request->session()->pull(ViewAs::KEY)) {
            Audit::record(Audit::actorFor($request->user()), 'view_as.ended');
        }

        return response()->noContent();
    }
}
