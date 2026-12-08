<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Development sign-in for the attendance portal. UAT replaces this with the
 * approved OIDC provider (Entra ID) and MFA for administrators.
 */
class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate([
            'username' => 'required|string|max:100',
            'password' => 'required|string|max:200',
        ]);
        $key = 'login:'.strtolower($data['username']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Audit::record('anonymous', 'login.throttled', 'user:'.$data['username']);

            return response()->json(['error' => 'TOO_MANY_ATTEMPTS', 'retry_after' => RateLimiter::availableIn($key)], 429);
        }
        if (! Auth::attempt(['username' => $data['username'], 'password' => $data['password'], 'active' => true])) {
            RateLimiter::hit($key, 300);
            Audit::record('anonymous', 'login.failed', 'user:'.$data['username']);

            return response()->json(['error' => 'INVALID_CREDENTIALS'], 422);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        /** @var User $user */
        $user = Auth::user();
        Audit::record(Audit::actorFor($user), 'login.succeeded');

        return ['user' => $user->toPublic()];
    }

    public function logout(Request $request)
    {
        Audit::record(Audit::actorFor($request->user()), 'logout');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        $user = $request->user();
        if (! $user || ! $user->active) {
            return response()->json(['error' => 'UNAUTHENTICATED'], 401);
        }

        return ['user' => $user->load('department')->toPublic()];
    }
}
