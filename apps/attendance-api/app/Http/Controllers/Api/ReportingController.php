<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingSnapshot;
use App\Support\Audit;
use Illuminate\Http\Request;

final class ReportingController
{
    public function show(Request $request, ReportingSnapshot $snapshot)
    {
        $access = ReportingAccess::forUser($request->user());
        abort_unless($access, 403);
        $state = $snapshot->current();
        ReportingSnapshot::audit(Audit::actorFor($request->user()), 'viewed', $state);

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }

    public function refresh(Request $request, ReportingSnapshot $snapshot)
    {
        abort_unless(ReportingAccess::forUser($request->user()) === 'refresh', 403);
        $state = $snapshot->refresh(Audit::actorFor($request->user()));
        if (! $state) {
            return response()->json(['error' => 'REFRESH_BUSY'], 409);
        }

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }
}
