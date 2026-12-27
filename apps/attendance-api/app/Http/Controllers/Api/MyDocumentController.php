<?php

namespace App\Http\Controllers\Api;

use App\Services\Requests\MyDocuments;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** My Documents: the signed-in officer's own documents, never anyone else's. */
final class MyDocumentController
{
    /** GET /me/documents?search=&kind=&page= */
    public function index(Request $request, MyDocuments $documents)
    {
        $kinds = MyDocuments::kinds($request->user());
        abort_unless($kinds, 403);
        $data = $request->validate([
            'search' => 'nullable|string|max:100',
            'kind' => ['nullable', Rule::in(MyDocuments::KINDS)],
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $all = $documents->all($request->user());
        $found = Listing::search($all, $data['search'] ?? null, ['reference', 'title', 'detail']);
        $list = Listing::page($found->when($data['kind'] ?? null, fn ($c, $kind) => $c->where('kind', $kind)), (int) ($data['page'] ?? 1));

        return response()->json(['documents' => $list['rows'], 'kinds' => $kinds, 'counts' => (object) $found->countBy('kind')->all(),
            'any' => $all->isNotEmpty(), 'total' => $list['total'], 'page' => $list['page'], 'pages' => $list['pages']])
            ->header('Cache-Control', 'private, no-store');
    }
}
