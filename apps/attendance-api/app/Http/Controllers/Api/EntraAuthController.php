<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraDirectorySync;
use App\Services\Identity\EntraException;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Sign in with Microsoft". The browser is sent to Entra ID and comes back to the
 * callback; both are top-level navigations, so they answer with redirects to the
 * portal (errors as ?sso_error=CODE), not JSON.
 */
class EntraAuthController extends Controller
{
    private const PORTAL = '/attendance/';

    public function __construct(private EntraClient $entra, private EntraDirectorySync $directory) {}

    public function redirect(Request $request)
    {
        if (! EntraClient::enabled()) {
            return $this->toPortal('ENTRA_DISABLED');
        }
        $flow = ['state' => Str::random(40), 'nonce' => Str::random(40), 'verifier' => Str::random(64), 'at' => time()];
        $request->session()->put('entra_flow', $flow);
        try {
            return $this->location($this->entra->authorizeUrl($flow['state'], $flow['nonce'], $flow['verifier']));
        } catch (EntraException $e) {
            report($e);

            return $this->toPortal($e->reason);
        }
    }

    public function callback(Request $request)
    {
        $flow = $request->session()->pull('entra_flow');
        $state = (string) $request->query('state', '');
        if (! is_array($flow) || $state === '' || ! hash_equals($flow['state'], $state) || time() - $flow['at'] > 600) {
            return $this->toPortal('ENTRA_STATE_INVALID');
        }
        if ($request->query('error')) {
            return $this->toPortal($request->query('error') === 'access_denied' ? 'ENTRA_CANCELLED' : 'ENTRA_FAILED');
        }
        try {
            $claims = $this->entra->redeemCode((string) $request->query('code', ''), $flow['verifier'], $flow['nonce']);
            $user = $this->resolveUser($claims);
        } catch (EntraException $e) {
            if (! str_starts_with($e->reason, 'ENTRA_') && $e->reason !== 'EMPLOYEE_INACTIVE') {
                report($e);
            }
            Audit::record('anonymous', 'login.failed', null, ['method' => 'entra', 'reason' => $e->reason]);

            return $this->toPortal($e->reason);
        }
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('sig_apps_oid', strtolower($claims['oid']));
        Audit::record(Audit::actorFor($user), 'login.succeeded', null, ['method' => 'entra']);
        app(\App\Services\Identity\ApplicationAccess::class)->observe($user, 'microsoft');

        return $this->location(self::PORTAL);
    }

    /** Find, link or (for employees) create the portal account for an Entra identity. */
    private function resolveUser(array $claims): User
    {
        $oid = $claims['oid'];
        $upn = mb_substr((string) ($claims['preferred_username'] ?? $claims['email'] ?? $oid), 0, 100);
        $email = $claims['email'] ?? (str_contains($upn, '@') ? $upn : null);

        $user = User::where('entra_object_id', $oid)->first();
        if (! $user) {
            // An administrator pre-created the account with the person's Microsoft username.
            $user = User::where('username', $upn)->whereNull('entra_object_id')->first();
            $user?->fill(['entra_object_id' => $oid, 'email' => $user->email ?? $email])->save();
        }
        if (! $user && config('attendance.entra.auto_provision')) {
            $employee = Employee::where('entra_object_id', $oid)->first();
            if (! $employee) {
                $graphUser = $this->entra->user($oid);
                $employee = $graphUser ? $this->directory->upsert($graphUser) : null;
                // Not matched: a member of a group attached to a unit that adds its members.
                $employee ??= $graphUser ? $this->directory->addFromGroupsOnSignIn($graphUser) : null;
            }
            if (! $employee) {
                throw new EntraException('ENTRA_NOT_EMPLOYEE', 'no employee number for '.$oid);
            }
            if ($employee->isHeld()) {
                throw new EntraException('EMPLOYEE_DISABLED', 'staff record disabled or deleted by HR: '.$employee->employee_id);
            }
            $user = DB::transaction(function () use ($employee, $oid, $upn, $email, $claims) {
                // An account that already belongs to this employee (e.g. self-registered) is linked.
                $existing = User::where('employee_id', $employee->employee_id)->whereNull('entra_object_id')->lockForUpdate()->first();
                if ($existing) {
                    $existing->fill(['entra_object_id' => $oid, 'email' => $existing->email ?? $email])->save();

                    return $existing;
                }
                $username = User::where('username', $upn)->exists() ? mb_substr($upn, 0, 91).'-'.Str::lower(Str::random(8)) : $upn;
                $user = User::create([
                    'username' => $username,
                    'display_name' => mb_substr((string) ($claims['name'] ?? $employee->display_name), 0, 200),
                    'password' => null,
                    // Someone's manager in Entra ID approves for the people who report to them.
                    'role' => config('attendance.entra.managers_supervise')
                        && Employee::where('supervisor_id', $employee->employee_id)->where('supervisor_source', 'entra')->exists()
                        ? 'supervisor' : 'officer',
                    'employee_id' => $employee->employee_id,
                    'active' => true,
                    'auth_source' => 'entra',
                    'email' => $email,
                    'entra_object_id' => $oid,
                ]);
                Audit::record('system:entra', 'user.provisioned', 'user:'.$user->username, ['employee' => $employee->employee_id]);

                return $user;
            });
        }
        if (! $user) {
            throw new EntraException('ENTRA_NO_ACCOUNT');
        }
        if (! $user->active) {
            throw new EntraException('ENTRA_ACCOUNT_DISABLED');
        }
        // Whatever the role: someone who left (or is disabled in Entra ID) no longer signs in with Microsoft.
        if ($user->employee && ! $user->employee->isActive()) {
            throw new EntraException('EMPLOYEE_INACTIVE');
        }

        return $user;
    }

    private function toPortal(string $code)
    {
        return $this->location(self::PORTAL.'?sso_error='.rawurlencode($code));
    }

    /** Relative redirect: correct behind any public hostname (Cloudflare, loopback). */
    private function location(string $url)
    {
        return response('', 302)->header('Location', $url)->header('Cache-Control', 'no-store');
    }
}
