<?php

namespace App\Http\Controllers\Api;

use App\Services\Requests\MyRequests;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** My Requests: the signed-in officer's own requests, never anyone else's. */
final class MyRequestController
{
    private const PER_PAGE = 20;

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
        $words = preg_split('/\s+/', mb_strtolower(trim($data['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $found = $all
            ->when($data['source'] ?? null, fn ($c, $source) => $c->where('source', $source))
            ->filter(function ($row) use ($words) {
                $text = mb_strtolower($row['reference'].' '.$row['title']);

                return collect($words)->every(fn ($word) => str_contains($text, $word));
            });
        // Counts follow the search, not the chosen status, so the choices stay comparable.
        $counts = $found->countBy('status');
        $found = $found->when($data['status'] ?? null, fn ($c, $status) => $c->where('status', $status))->values();
        $pages = max(1, (int) ceil($found->count() / self::PER_PAGE));
        $page = min((int) ($data['page'] ?? 1), $pages);

        return response()->json(['requests' => $found->forPage($page, self::PER_PAGE)->values(), 'sources' => $sources,
            'counts' => (object) $counts->all(), 'any' => $all->isNotEmpty(),
            'total' => $found->count(), 'page' => $page, 'pages' => $pages])->header('Cache-Control', 'private, no-store');
    }

    /** GET /me/requests/{source}/{id}: someone else's request looks the same as none. */
    public function show(Request $request, string $source, int $id)
    {
        $found = $this->requests->find($request->user(), $source, $id);

        return $found ? response()->json($found)->header('Cache-Control', 'private, no-store')
            : response()->json(['error' => 'NOT_FOUND'], 404);
    }
}
