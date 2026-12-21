<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Microsoft\CalendarHistory;
use App\Services\Microsoft\CalendarPilot;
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

        return $pilot->status();
    }

    public function sync(Request $request, CalendarPilot $pilot)
    {
        abort_unless($request->user()->role === Modules::LOCKED_ROLE, 403);
        $id = $request->validate(['employee_id' => 'required|string|max:50'])['employee_id'];
        abort_unless($pilot->enabled() && in_array($id, $pilot->ids(), true), 422);
        Audit::record(Audit::actorFor($request->user()), 'calendar.refresh', 'employee:'.$id);

        return ['ok' => $pilot->sync($id, true)] + $pilot->status();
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

    public function dismiss(Request $request, CalendarPilot $pilot)
    {
        $token = $request->validate(['key' => 'required|string|size:64'])['key'];
        $pilot->dismiss((string) $request->user()->employee_id, $token);

        return response()->noContent();
    }
}
