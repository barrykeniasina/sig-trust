<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\DirectoryLinks;
use App\Services\Organisation\ReportingAccess;
use App\Services\Organisation\ReportingSnapshot;
use App\Support\Audit;
use Illuminate\Http\Request;

final class DirectoryLinkController
{
    public const REFERENCE = 'required|string|min:3|max:80|regex:/^[a-zA-Z0-9][a-zA-Z0-9._\/-]+$/';

    public function __construct(private ReportingSnapshot $snapshot, private DirectoryLinks $links) {}

    private function authorize(Request $request, string $action): void
    {
        abort_unless(ReportingAccess::directory($request->user(), $action) && ! ReportingAccess::demo(), 403);
    }

    public function matches(Request $request)
    {
        $this->authorize($request, 'create');
        $data = $request->validate(['object_id' => 'required|uuid']);
        $state = $this->snapshot->current();
        $options = $this->links->candidates($state, $data['object_id'], $request->user());
        Audit::record(Audit::actorFor($request->user()), 'directory.matches_viewed', 'directory-member:'.strtolower($data['object_id']), ['count' => count($options)]);

        return response()->json(['options' => $options, 'success' => $state['success']])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $this->authorize($request, 'create');
        $data = $request->validate([
            'object_id' => 'required|uuid', 'employee_id' => 'required|string|max:50',
            'user_id' => 'present|nullable|integer:strict|min:1', 'revision' => 'required|string|size:64',
            'approval_reference' => self::REFERENCE, 'confirmed' => 'accepted',
        ]);
        $this->snapshot->withCurrent(fn ($state) => $this->links->link($state, $data, $request->user()));

        return response()->noContent();
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorize($request, 'update');
        $data = $request->validate(['approval_reference' => self::REFERENCE, 'confirmed' => 'accepted']);
        $this->snapshot->withCurrent(fn ($state) => $this->links->unlink($state, $id, $data['approval_reference'], $request->user()));

        return response()->noContent();
    }
}
