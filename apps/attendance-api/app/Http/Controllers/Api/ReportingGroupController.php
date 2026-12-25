<?php

namespace App\Http\Controllers\Api;

use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraException;
use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingGroups;
use App\Services\Organisation\UnitModules;
use App\Support\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportingGroupController
{
    public function __construct(private ReportingGroups $groups, private EntraClient $entra, private UnitModules $modules) {}

    private function authorize(Request $request): void
    {
        abort_unless(ReportingAccess::central($request->user(), 'reporting_lines'), 403);
    }

    public function index(Request $request)
    {
        $this->authorize($request);
        $data = $request->validate(['search' => 'sometimes|required|string|min:2|max:256']);
        try {
            $result = isset($data['search'])
                ? $this->entra->forReporting()->findReportingGroups($data['search'])
                : $this->groups->links();
        } catch (EntraException) {
            abort(503);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $this->authorize($request);
        $data = $request->validate(['unit_id' => 'required|integer:strict|min:1', 'group_id' => 'required|uuid']);
        abort_unless($this->groups->active($data['unit_id']), 422);
        if (! in_array($data['unit_id'], $this->modules->units('directory'), true)) {
            throw ValidationException::withMessages(['group_id' => 'Turn on the Directory module for this unit first (Administration, Modules).']);
        }
        $oid = strtolower($data['group_id']);
        try {
            $group = $this->entra->forReporting()->group($oid);
        } catch (EntraException) {
            abort(503);
        }
        abort_unless($group && strtolower($group['id']) === $oid, 422);
        $actor = $request->user();
        try {
            $id = DB::transaction(function () use ($actor, $data, $group, $oid) {
                $id = DB::table('reporting_groups')->insertGetId([
                    'tenant' => $this->groups->tenant(), 'group_id' => $oid, 'name' => $group['displayName'],
                    'unit_id' => $data['unit_id'], 'created_by' => $actor->id, 'created_at' => now(),
                ]);
                Audit::record(Audit::actorFor($actor), 'reporting.group_linked', 'reporting-group:'.$id, ['unit' => $data['unit_id']]);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['group_id' => 'This group is already linked. Remove its existing link before moving it.']);
        }

        return response()->json(['id' => $id], 201);
    }

    private function approvalKey(object $link): array
    {
        return ['tenant' => $link->tenant, 'group_id' => $link->group_id, 'unit_id' => $link->unit_id];
    }

    /** PUT {approved, reference}: only an approved group has staff details read and can be matched. */
    public function approve(Request $request, int $id)
    {
        abort_unless(ReportingAccess::central($request->user(), 'directory'), 403);
        $data = $request->validate(['approved' => 'required|boolean:strict', 'reference' => DirectoryLinkController::REFERENCE]);
        DB::transaction(function () use ($request, $id, $data) {
            $link = DB::table('reporting_groups')->where('tenant', $this->groups->tenant())->where('id', $id)->lockForUpdate()->first();
            abort_unless($link, 404);
            if ($data['approved']) {
                DB::table('directory_group_approvals')->updateOrInsert($this->approvalKey($link), ['approved_by' => $request->user()->id,
                    'approval_reference' => $data['reference'], 'approved_at' => now()->format('Y-m-d H:i:s.v')]);
            } else {
                DB::table('directory_group_approvals')->where($this->approvalKey($link))->delete();
            }
            Audit::record(Audit::actorFor($request->user()), 'directory.group_'.($data['approved'] ? 'approved' : 'withdrawn'),
                'reporting-group:'.$id, ['unit' => (int) $link->unit_id, 'reference' => $data['reference']]);
        });

        return response()->noContent();
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorize($request);
        DB::transaction(function () use ($request, $id) {
            $query = DB::table('reporting_groups')->where('tenant', $this->groups->tenant())->where('id', $id);
            $link = $query->lockForUpdate()->first();
            abort_unless($link, 404);
            $query->delete();
            // Linking the group again needs a new directory approval.
            DB::table('directory_group_approvals')->where($this->approvalKey($link))->delete();
            Audit::record(Audit::actorFor($request->user()), 'reporting.group_unlinked', 'reporting-group:'.$id, ['unit' => $link->unit_id]);
        });

        return response()->noContent();
    }
}
