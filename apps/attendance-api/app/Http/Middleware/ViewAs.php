<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Organisation\OrgStructure;
use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * "View as": the Administrator sees Workforce as a role in one ministry, division or unit would.
 * The choice is in the session and applies to this request only, in memory: every permission and
 * scope check then answers as for that role. Nothing can be changed meanwhile.
 */
class ViewAs
{
    public const KEY = 'view_as';

    /** Always as the real account: leaving, switching and signing out. */
    private const REAL = ['attendance/api/v1/view-as', 'attendance/api/v1/logout', 'attendance/api/v1/login'];

    public function handle(Request $request, Closure $next)
    {
        $view = $request->hasSession() ? $request->session()->get(self::KEY) : null;
        if (! $view || ! $request->user()) {
            return $next($request);
        }
        // Read again: the account may have lost the role since.
        $real = User::find($request->user()->id);
        $role = self::roles()->firstWhere('code', $view['role'] ?? null);
        $unit = app(OrgStructure::class)->units()->get((int) ($view['unit_id'] ?? 0));
        if (! $real || ! $real->active || $real->role !== Modules::LOCKED_ROLE || (int) ($view['user_id'] ?? 0) !== (int) $real->id || ! $role || ! $unit) {
            $request->session()->forget(self::KEY);
            if ($real) {
                Auth::setUser($real);
            }

            return $next($request);
        }
        if ($request->is(...self::REAL)) {
            Auth::setUser($real);

            return $next($request);
        }
        if (! $request->isMethodSafe()) {
            return response()->json(['error' => 'VIEW_ONLY'], 403);
        }
        Auth::setUser($real->viewingAs($role->code, (int) $unit->id));

        return $next($request);
    }

    /** Roles that work within a ministry, division or unit. */
    public static function roles()
    {
        return DB::table('roles')->whereNull('deleted_at')->where('scope', 'organisation')->orderBy('name')->get(['code', 'name', 'description']);
    }
}
