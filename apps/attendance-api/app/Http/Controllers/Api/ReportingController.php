<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\DirectoryReview;
use App\Services\Organisation\EmployeeDirectory;
use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingGroups;
use App\Services\Organisation\ReportingSnapshot;
use App\Support\Audit;
use Illuminate\Http\Request;

/** Reporting lines chart and employee directory. Every answer is cut to the user's units on the server. */
final class ReportingController
{
    public function __construct(private DirectoryReview $review) {}

    /** The chart covers every linked group; the directory only those approved for it. */
    private function chartSnapshot(ReportingSnapshot $snapshot): ReportingSnapshot
    {
        return ReportingAccess::demo() ? $snapshot : $snapshot->linked(app(ReportingGroups::class)->enabled());
    }

    public function decide(Request $request, ReportingSnapshot $snapshot)
    {
        abort_unless(ReportingAccess::directory($request->user(), 'update') && ! ReportingAccess::demo(), 403);
        $data = $request->validate([
            'object_id' => 'required|uuid', 'revision' => 'required|string|size:64',
            'decision' => 'required|in:placement,manager',
            'manager_id' => 'present|nullable|uuid', 'unit_id' => 'present|nullable|integer:strict|min:1',
            'approval_reference' => DirectoryLinkController::REFERENCE,
            'confirmed' => 'accepted',
        ]);
        $snapshot->withCurrent(fn ($state) => $this->review->save($state, $data, $request->user()));

        return response()->noContent();
    }

    private function chart(Request $request, array $state): array
    {
        if ($state['chart'] && ! $state['demo']) {
            $visible = $this->review->visible($state, $this->review->preview($state), ReportingAccess::units($request->user()));
            if (! $visible['groups'] && ! $visible['members']) {
                return ['chart' => null, 'unconfigured' => true] + $state;
            }
            $state = ['chart' => $visible['chart'], 'units' => $visible['units'], 'groups' => $visible['groups']] + $state;
        }
        unset($state['chart']['directory'], $state['chart']['links']);

        return $state;
    }

    public function directory(Request $request, ReportingSnapshot $snapshot, EmployeeDirectory $directory)
    {
        abort_unless(ReportingAccess::directory($request->user()), 403);
        $state = $snapshot->current();
        $rows = $state['chart'] ? $directory->rows($state['chart']) : [];
        if ($state['chart'] && ! $state['demo']) {
            $preview = $this->review->preview($state);
            $visible = $this->review->visible($state, $preview, ReportingAccess::units($request->user()));
            $members = $visible['members'];
            $state['units'] = $visible['units'];
            $state['revision'] = $preview['revision'];
            $state['unconfigured'] = ! $visible['groups'] && ! $members;
            $rows = array_map(function ($row) use ($preview, $members) {
                if ($row['manager'] !== null && ! isset($members[$row['manager']])) {
                    $row['manager'] = null;
                    $row['managerIssue'] = 'outside_view';
                }
                $row['reports'] = array_values(array_filter($row['reports'], fn ($id) => isset($members[$id])));
                $row += $preview['profiles'][$row['id']] ?? [];
                if (isset($row['reviewManager']) && ! isset($members[$row['reviewManager']])) {
                    $row['reviewManager'] = null;
                }

                return $row;
            }, array_values(array_filter($rows, fn ($row) => isset($members[$row['id']]))));
        }
        unset($state['chart']);
        Audit::record(Audit::actorFor($request->user()), 'directory.viewed', 'reporting:directory', [
            'demo' => $state['demo'], 'members' => count($rows), 'failure' => $state['failure'],
        ]);

        return response()->json($state + ['members' => $rows])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, ReportingSnapshot $snapshot)
    {
        abort_unless(ReportingAccess::forUser($request->user()), 403);
        $state = $this->chart($request, $this->chartSnapshot($snapshot)->current());
        ReportingSnapshot::audit(Audit::actorFor($request->user()), 'viewed', $state);

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }

    public function refresh(Request $request, ReportingSnapshot $snapshot)
    {
        abort_unless(ReportingAccess::forUser($request->user()) === 'refresh', 403);
        $actor = Audit::actorFor($request->user());
        $state = $this->chartSnapshot($snapshot)->refresh($actor);
        if (! $state) {
            return response()->json(['error' => 'REFRESH_BUSY'], 409);
        }
        if (! $state['demo'] && ! $state['failure']) {
            $snapshot->refresh($actor); // matching works from the directory's own snapshot
        }

        return response()->json($this->chart($request, $state))->header('Cache-Control', 'private, no-store');
    }
}
