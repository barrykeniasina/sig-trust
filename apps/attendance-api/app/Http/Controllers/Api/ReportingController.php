<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\EmployeeDirectory;
use App\Services\Organisation\DirectoryReview;
use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingSnapshot;
use App\Services\Organisation\ReportingGroups;
use App\Support\Audit;
use Illuminate\Http\Request;

final class ReportingController
{
    public function __construct(private DirectoryReview $review) {}

    private function scope(Request $request, ReportingSnapshot $snapshot): ReportingSnapshot
    {
        if ($request->query('scope') === 'organisation' && ! $request->boolean('linked')
            && ReportingAccess::directory($request->user()) && ! ReportingAccess::demo()) {
            $links = app(ReportingGroups::class)->enabled();

            return $snapshot->linked($links);
        }
        if (! $request->boolean('linked')) {
            return $snapshot;
        }
        abort_unless(ReportingAccess::directory($request->user()) && ! ReportingAccess::demo(), 403);
        $links = app(ReportingGroups::class)->enabled();
        abort_unless($links, 404);

        return $snapshot->linked($links);
    }

    public function decide(Request $request, ReportingSnapshot $snapshot)
    {
        abort_unless(ReportingAccess::directory($request->user()) && ! ReportingAccess::demo(), 403);
        $data = $request->validate([
            'object_id' => 'required|uuid', 'revision' => 'required|string|size:64',
            'decision' => 'required|in:placement,manager',
            'manager_id' => 'present|nullable|uuid', 'unit_id' => 'present|nullable|integer:strict|min:1',
            'approval_reference' => 'required|string|min:3|max:80|regex:/^[a-zA-Z0-9][a-zA-Z0-9._\/-]+$/',
            'confirmed' => 'accepted',
        ]);
        abort_if($request->boolean('linked') || $request->query('scope') === 'organisation', 422);
        $snapshot->withCurrent(fn ($state) => $this->review->save($state, $data, $request->user()));

        return response()->noContent();
    }

    private function chart(Request $request, array $state)
    {
        if ($state['chart'] && ! $state['demo'] && ReportingAccess::directory($request->user())) {
            $preview = $this->review->preview($state);
            if (isset($state['linked'])) {
                $state['groups'] = $state['chart']['links'];
                $preview['chart']['unit'] = 'linked';
            }
            $state['chart'] = $preview['chart'];
            $state['units'] = $preview['units'];
        }
        unset($state['chart']['directory']);

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }

    public function directory(Request $request, ReportingSnapshot $snapshot, EmployeeDirectory $directory)
    {
        abort_unless(ReportingAccess::directory($request->user()), 403);
        $state = $snapshot->current();
        $rows = $state['chart'] ? $directory->rows($state['chart']) : [];
        if ($state['chart'] && ! $state['demo']) {
            $preview = $this->review->preview($state);
            $state['units'] = $preview['units'];
            $state['revision'] = $preview['revision'];
            $rows = array_map(fn ($row) => $row + ($preview['profiles'][$row['id']] ?? []), $rows);
        }
        unset($state['chart']);
        Audit::record(Audit::actorFor($request->user()), 'directory.viewed', 'unit:SIG-ICTS', [
            'demo' => $state['demo'], 'members' => count($rows), 'failure' => $state['failure'],
        ]);

        return response()->json($state + ['members' => $rows])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, ReportingSnapshot $snapshot)
    {
        $access = ReportingAccess::forUser($request->user());
        abort_unless($access, 403);
        $state = $this->scope($request, $snapshot)->current();
        ReportingSnapshot::audit(Audit::actorFor($request->user()), 'viewed', $state);

        return $this->chart($request, $state);
    }

    public function refresh(Request $request, ReportingSnapshot $snapshot)
    {
        abort_unless(ReportingAccess::forUser($request->user()) === 'refresh', 403);
        $state = $this->scope($request, $snapshot)->refresh(Audit::actorFor($request->user()));
        if (! $state) {
            return response()->json(['error' => 'REFRESH_BUSY'], 409);
        }

        return $this->chart($request, $state);
    }
}
