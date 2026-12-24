<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Attendance\WebClock;
use App\Services\Attendance\WebClockRefused;
use Illuminate\Http\Request;

/** GET and POST /me/clock: the officer's own web clock-in and clock-out, with photos (1.1.25). */
class WebClockController extends Controller
{
    public function __construct(private readonly WebClock $clock) {}

    public function state(Request $request)
    {
        return $this->clock->state($request->user(), (string) $request->ip());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:IN,OUT',
            'photo' => 'required|string',
            'turn_photo' => 'nullable|string',
            'prompt_id' => 'nullable|string|max:40',
        ]);
        try {
            [$event, $duplicate, $review] = $this->clock->clock($request->user(), (string) $request->ip(), $data['type'],
                $data['photo'], $data['turn_photo'] ?? null, $data['prompt_id'] ?? null);
        } catch (WebClockRefused $e) {
            $status = match ($e->reason) { 'NO_SITE' => 409, 'PROMPT_EXPIRED' => 409, default => 403 };

            return response()->json(['error' => $e->reason] + $this->clock->state($request->user(), (string) $request->ip()), $status);
        }
        $time = $event->occurred_at->copy()->setTimezone(config('attendance.timezone'))->format('H:i');

        return response()->json(['id' => $event->id, 'type' => $event->event_type, 'time' => $time, 'duplicate' => $duplicate,
            'review' => $review] + $this->clock->state($request->user(), (string) $request->ip()), $duplicate ? 200 : 201);
    }
}
