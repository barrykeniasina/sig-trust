<?php

namespace App\Http\Middleware;

use App\Models\Terminal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Kiosk authentication with a provisioned device token (Bearer). Development
 * measure: UAT needs managed-device identity (e.g. mTLS client certificates).
 */
class AuthenticateTerminal
{
    public function handle(Request $request, Closure $next)
    {
        $token = (string) $request->bearerToken();
        $terminal = strlen($token) >= 32 ? Terminal::with('site')->where('token_hash', Terminal::hashToken($token))->first() : null;
        if (! $terminal) {
            return response()->json(['error' => 'TERMINAL_UNAUTHORISED'], 401);
        }
        if ($terminal->status !== 'active' || ! $terminal->site?->active || $terminal->site->trashed()) {
            return response()->json(['error' => 'TERMINAL_DISABLED'], 403);
        }
        if (! $terminal->last_seen_at || $terminal->last_seen_at->lt(Carbon::now()->subMinute())) {
            $terminal->forceFill(['last_seen_at' => Carbon::now('UTC')])->save();
        }
        $request->attributes->set('terminal', $terminal);

        return $next($request);
    }
}
