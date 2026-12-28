<?php

namespace App\Http\Controllers\Api;

use App\Services\Organisation\MyTeam;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** My Team: for supervisors, their own team only. */
final class MyTeamController
{
    public function __construct(private readonly MyTeam $team) {}

    /** GET /me/team?month=YYYY-MM&unit=&search=&away=&page= */
    public function index(Request $request)
    {
        abort_unless(MyTeam::allowed($request->user()), 403);
        $now = Carbon::now(config('attendance.timezone'));
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m', 'after_or_equal:'.$now->copy()->startOfMonth()->subMonthsNoOverflow(12)->format('Y-m'),
                'before_or_equal:'.$now->copy()->startOfMonth()->addMonthsNoOverflow(12)->format('Y-m')],
            'unit' => 'nullable|integer|min:1', 'search' => 'nullable|string|max:100', 'away' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $month = Carbon::createFromFormat('!Y-m', $data['month'] ?? $now->format('Y-m'), config('attendance.timezone'));

        return response()->json($this->team->calendar($request->user(), $month,
            ['unit' => isset($data['unit']) ? (int) $data['unit'] : null, 'away' => $request->boolean('away')] + $data))
            ->header('Cache-Control', 'private, no-store');
    }

    /** GET /me/team/today: counts and an attendance category per team member. */
    public function today(Request $request)
    {
        abort_unless(MyTeam::allowed($request->user()), 403);

        return response()->json($this->team->today($request->user(), Carbon::now(config('attendance.timezone'))))
            ->header('Cache-Control', 'private, no-store');
    }
}
