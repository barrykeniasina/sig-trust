<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Microsoft\CalendarHistory;
use App\Services\Microsoft\CalendarPilot;
use App\Services\Microsoft\OutlookNotices;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\Request;

final class CalendarController extends Controller
{
    public function settings(Request $request, CalendarPilot $pilot)
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
        if ($request->isMethod('put')) {
            $data = $request->validate(['enabled' => 'required|boolean', 'minutes' => 'required|integer|in:15,30,60']);
            $pilot->configure((bool) $data['enabled'], (int) $data['minutes'], Audit::actorFor($request->user()));
        }

        return response()->json($pilot->status())->header('Cache-Control', 'private, no-store');
    }

    public function sync(Request $request, CalendarPilot $pilot)
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
        $id = $request->validate(['employee_id' => 'required|string|max:50'])['employee_id'];
        abort_unless($pilot->enabled() && in_array($id, $pilot->ids(), true), 422);
        Audit::record(Audit::actorFor($request->user()), 'calendar.refresh', 'employee:'.$id);

        return response()->json(['ok' => $pilot->sync($id, true)] + $pilot->status())->header('Cache-Control', 'private, no-store');
    }

    public function title(Request $request, string $employeeId, CalendarPilot $pilot)
    {
        $token = $request->validate(['key' => 'required|string|size:64'])['key'];
        $title = $pilot->title($employeeId, $token);

        return response()->json(['title' => $title])->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, string $employeeId, CalendarPilot $pilot)
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'key' => 'required|string|size:64',
            'confirm' => 'required|boolean']);
        CalendarHistory::review($request->user(), $pilot, $employeeId, $data['date'], $data['key'], (bool) $data['confirm']);

        return response()->noContent();
    }

    /** POST /me/outlook-notices/{id}/{action}: the officer's own notices. */
    public function notice(Request $request, int $id, string $action, CalendarPilot $pilot)
    {
        abort_unless($pilot->enabled(), 409);
        $user = $request->user();
        match ($action) {
            'link' => OutlookNotices::link($user, $id, (int) $request->validate(['leave_request_id' => 'required|integer|min:1'])['leave_request_id']),
            'classify' => OutlookNotices::classify($user, $id, $request->validate(['note' => 'nullable|string|min:3|max:500'])['note'] ?? null),
            'dismiss' => OutlookNotices::dismiss($user, $id),
        };

        return response()->noContent();
    }

    /** POST /people/{employeeId}/outlook-notices/{id}/{clarify|reviewed}: scoped reviewers. */
    public function reviewNotice(Request $request, string $employeeId, int $id, string $action, CalendarPilot $pilot)
    {
        abort_unless($pilot->enabled(), 409);
        if ($action === 'clarify') {
            $note = $request->validate(['note' => 'required|string|min:3|max:500'])['note'];
            OutlookNotices::requestClarification($request->user(), $employeeId, $id, $note);
        } else {
            OutlookNotices::acknowledgeChange($request->user(), $employeeId, $id);
        }

        return response()->noContent();
    }

    public function dismiss(Request $request, CalendarPilot $pilot)
    {
        $token = $request->validate(['key' => 'required|string|size:64'])['key'];
        $pilot->dismiss((string) $request->user()->employee_id, $token);

        return response()->noContent();
    }
}
