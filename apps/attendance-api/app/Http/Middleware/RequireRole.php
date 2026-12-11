<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->user();
        if (! $user || ! $user->active) {
            return response()->json(['error' => 'UNAUTHENTICATED'], 401);
        }
        if ($roles && ! in_array($user->role, $roles, true)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }

        return $next($request);
    }
}
