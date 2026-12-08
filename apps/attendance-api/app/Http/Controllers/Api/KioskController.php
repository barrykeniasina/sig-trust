<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VerificationSession;
use App\Services\Attendance\KioskSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Registered kiosk endpoints (plan section 9): create and poll terminal-bound sessions. */
class KioskController extends Controller
{
    public function __construct(private readonly KioskSessionService $sessions) {}

    public function terminal(Request $request)
    {
        $terminal = $request->attributes->get('terminal');

        return [
            'terminal' => $terminal->name,
            'site' => $terminal->site->name,
            'timezone' => config('attendance.timezone'),
            'session_ttl' => (int) config('attendance.session_ttl'),
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['action' => 'required|in:IN,OUT']);
        try {
            $created = $this->sessions->create($request->attributes->get('terminal'), $data['action']);
        } catch (\Throwable $e) {
            Log::error('Verification session creation failed', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'VERIFIER_UNAVAILABLE'], 503);
        }

        return response()->json($this->sessions->describe($created['session']) + ['qr' => $created['qr']], 201);
    }

    public function show(Request $request, string $id)
    {
        $session = VerificationSession::where('terminal_id', $request->attributes->get('terminal')->id)->find($id);
        if (! $session) {
            return response()->json(['error' => 'SESSION_NOT_FOUND'], 404);
        }
        $body = $this->sessions->poll($session);
        $status = $body['state'] === 'expired' ? 410 : 200;

        return response()->json($body, $status);
    }
}
