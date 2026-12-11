<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Route guard: perm:module,action (action = create | read | update | delete). */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string $module, string $action = 'read')
    {
        $user = $request->user();
        if (! $user || ! $user->active) {
            return response()->json(['error' => 'UNAUTHENTICATED'], 401);
        }
        if (! $user->may($module, $action)) {
            return response()->json(['error' => 'FORBIDDEN'], 403);
        }

        return $next($request);
    }
}
