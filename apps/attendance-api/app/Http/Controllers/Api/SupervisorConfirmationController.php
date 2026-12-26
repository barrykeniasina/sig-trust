<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\SupervisorConfirmation;
use App\Support\Audit;
use Illuminate\Http\Request;

final class SupervisorConfirmationController
{
    public function index(Request $request, SupervisorConfirmation $service)
    {
        abort_unless(ReportingAccess::supervisors($request->user()), 403);
        $list = $service->listing($request->user());
        Audit::record(Audit::actorFor($request->user()), 'directory.supervisors_viewed', 'reporting:directory',
            ['count' => count($list['rows'])]);

        return response()->json($list)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, SupervisorConfirmation $service)
    {
        abort_unless(ReportingAccess::supervisors($request->user()), 403);
        $data = $request->validate([
            'reference' => DirectoryLinkController::REFERENCE, 'confirmed' => 'accepted',
            'rows' => 'required|array|list|min:1|max:20', 'rows.*' => 'array:id,revision',
            'rows.*.id' => 'required|uuid|distinct:ignore_case', 'rows.*.revision' => 'required|string|size:64',
        ]);
        $service->confirm($request->user(), $data);

        return response()->noContent();
    }
}
