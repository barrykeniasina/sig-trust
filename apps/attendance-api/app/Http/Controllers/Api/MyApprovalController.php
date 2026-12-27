<?php

namespace App\Http\Controllers\Api;

use App\Services\Requests\MyApprovals;
use App\Services\Requests\MyRequests;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** My Approvals: what the signed-in reviewer can decide now. Decisions are made on the original pages. */
final class MyApprovalController
{
    public function __construct(private readonly MyApprovals $approvals) {}

    /** GET /me/approvals?search=&source=&page= */
    public function index(Request $request)
    {
        $user = $request->user();
        $sources = MyApprovals::sources($user);
        abort_unless($sources, 403);
        $data = $request->validate([
            'search' => 'nullable|string|max:100',
            'source' => ['nullable', Rule::in(MyRequests::SOURCES)],
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $all = $this->approvals->all($user);
        $found = Listing::search($all, $data['search'] ?? null, ['reference', 'title', 'officer', 'unit']);
        $list = Listing::page($found->when($data['source'] ?? null, fn ($c, $source) => $c->where('source', $source)), (int) ($data['page'] ?? 1));

        return response()->json(['approvals' => $list['rows'], 'sources' => $sources, 'counts' => (object) $found->countBy('source')->all(),
            'any' => $all->isNotEmpty(), 'late' => $all->where('late', true)->count(), 'photos' => $this->approvals->photos($user),
            'total' => $list['total'], 'page' => $list['page'], 'pages' => $list['pages']])->header('Cache-Control', 'private, no-store');
    }

    /** GET /me/approvals/count: for the menu. */
    public function count(Request $request)
    {
        return response()->json(['total' => $this->approvals->all($request->user())->count()])->header('Cache-Control', 'private, no-store');
    }
}
