<?php

namespace App\Http\Controllers\Api;

use App\Services\Requests\MyRequests;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** My Requests: the signed-in officer's own requests, never anyone else's. */
final class MyRequestController
{
    public function __construct(private readonly MyRequests $requests) {}

    /** GET /me/requests?search=&source=&status=&page= */
    public function index(Request $request)
    {
        $sources = MyRequests::sources($request->user());
        abort_unless($sources, 403);
        $data = $request->validate([
            'search' => 'nullable|string|max:100',
            'source' => ['nullable', Rule::in(MyRequests::SOURCES)],
            'status' => ['nullable', Rule::in(MyRequests::STATUSES)],
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $all = $this->requests->all($request->user());
        $found = Listing::search($all, $data['search'] ?? null, ['reference', 'title'])
            ->when($data['source'] ?? null, fn ($c, $source) => $c->where('source', $source));
        // Counts follow the search, not the chosen status, so the choices stay comparable.
        $counts = $found->countBy('status');
        $list = Listing::page($found->when($data['status'] ?? null, fn ($c, $status) => $c->where('status', $status)), (int) ($data['page'] ?? 1));

        return response()->json(['requests' => $list['rows'], 'sources' => $sources, 'counts' => (object) $counts->all(), 'any' => $all->isNotEmpty(),
            'total' => $list['total'], 'page' => $list['page'], 'pages' => $list['pages']])->header('Cache-Control', 'private, no-store');
    }

    /** GET /me/requests/{source}/{id}: someone else's request looks the same as none. */
    public function show(Request $request, string $source, int $id)
    {
        $found = $this->requests->find($request->user(), $source, $id);

        return $found ? response()->json($found)->header('Cache-Control', 'private, no-store')
            : response()->json(['error' => 'NOT_FOUND'], 404);
    }
}
