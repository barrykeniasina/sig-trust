<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Site;
use App\Models\Terminal;
use App\Models\User;
use App\Services\Settings\KioskShareFields;
use App\Support\Audit;
use App\Support\Jose;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Terminals, sites, accounts (admin); audit trail (admin, auditor). */
class AdminController extends Controller
{
    public function terminals()
    {
        return ['terminals' => Terminal::with('site')->orderBy('name')->get()->map(fn (Terminal $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'site' => $t->site?->name,
            'status' => $t->status,
            'last_seen_at' => $t->last_seen_at?->setTimezone(config('attendance.timezone'))->format('Y-m-d H:i'),
        ])];
    }

    public function storeTerminal(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'site_id' => 'required|integer|exists:sites,id',
        ]);
        // Shown once; only the hash is stored.
        $token = Jose::b64url(random_bytes(32));
        $terminal = Terminal::create($data + ['token_hash' => Terminal::hashToken($token), 'status' => 'active']);
        Audit::record(Audit::actorFor($request->user()), 'terminal.created', 'terminal:'.$terminal->id);

        return response()->json(['id' => $terminal->id, 'token' => $token], 201);
    }

    /** POST /api/v1/terminals/{id}/disable (plan section 9) and the matching enable. */
    public function setTerminalStatus(Request $request, string $id, string $status)
    {
        $terminal = Terminal::findOrFail($id);
        $terminal->status = $status === 'disable' ? 'disabled' : 'active';
        $terminal->save();
        Audit::record(Audit::actorFor($request->user()), 'terminal.'.$terminal->status, 'terminal:'.$terminal->id);

        return ['status' => $terminal->status];
    }

    /** GET /api/v1/settings/kiosk-shared-fields */
    public function kioskSharedFields(KioskShareFields $settings)
    {
        return $this->describeSharedFields($settings->get());
    }

    /** PUT /api/v1/settings/kiosk-shared-fields: applies to kiosk QR codes created afterwards. */
    public function updateKioskSharedFields(Request $request, KioskShareFields $settings)
    {
        $data = $request->validate([
            'fields' => 'present|array',
            'fields.*' => ['string', Rule::in(array_keys(KioskShareFields::AVAILABLE))],
        ]);

        return $this->describeSharedFields($settings->set($data['fields'], Audit::actorFor($request->user())));
    }

    private function describeSharedFields(array $selected): array
    {
        return [
            'selected' => $selected,
            'available' => array_map(fn ($claim, $label) => [
                'claim' => $claim,
                'label' => $label,
                'required' => in_array($claim, KioskShareFields::REQUIRED, true),
            ], array_keys(KioskShareFields::AVAILABLE), KioskShareFields::AVAILABLE),
        ];
    }

    public function sites()
    {
        return ['sites' => Site::orderBy('name')->get()];
    }

    public function storeSite(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:200|unique:sites,name',
            'time_zone' => ['required', 'string', Rule::in(\DateTimeZone::listIdentifiers())],
        ]);
        $site = Site::create($data + ['active' => true]);
        Audit::record(Audit::actorFor($request->user()), 'site.created', 'site:'.$site->id);

        return response()->json($site, 201);
    }

    public function users()
    {
        return ['users' => User::with(['department', 'roleRecord.permissions'])->orderBy('username')->get()->map(fn (User $u) => [
            'id' => $u->id, 'username' => $u->username, 'display_name' => $u->display_name, 'role' => $u->role,
            'role_name' => $u->roleRecord?->name ?? $u->role, 'scope' => $u->scope(), 'employee_id' => $u->employee_id,
            'department_id' => $u->department_id, 'department' => $u->department?->name, 'auth_source' => $u->auth_source ?? 'local',
            'active' => $u->active,
        ]), 'roles' => Role::orderByDesc('built_in')->orderBy('name')->get(['code', 'name', 'scope', 'description'])];
    }

    public function storeUser(Request $request)
    {
        // sign_in=entra: the person signs in with Microsoft; the username is their Microsoft
        // username (UPN) and the account is linked on first sign-in. No local password.
        $data = $request->validate([
            'sign_in' => 'nullable|in:local,entra',
            'username' => ['required', 'string', 'max:100', 'unique:users,username',
                $request->input('sign_in') === 'entra' ? 'email:rfc' : 'alpha_dash'],
            'display_name' => 'required|string|max:200',
            'role' => 'required|string|exists:roles,code',
            'employee_id' => 'nullable|string|exists:employees,employee_id',
            'department_id' => [Rule::requiredIf(fn () => Role::where('code', $request->input('role'))->value('scope') === 'team'),
                'nullable', 'integer', 'exists:departments,id'],
            'password' => 'exclude_if:sign_in,entra|required|string|min:12|max:200',
        ]);
        $entra = ($data['sign_in'] ?? 'local') === 'entra';
        unset($data['sign_in']);
        $user = User::create($data + [
            'active' => true,
            'auth_source' => $entra ? 'entra' : 'local',
            'password' => null,
            'email' => $entra ? $data['username'] : null,
        ]);
        Audit::record(Audit::actorFor($request->user()), 'user.created', 'user:'.$user->username,
            ['role' => $user->role, 'sign_in' => $entra ? 'entra' : 'local']);

        return response()->json(['id' => $user->id], 201);
    }

    /**
     * PUT /users/{id}: name, role, unit (needed for team roles) and linked employee record.
     * Nobody changes their own role (an administrator cannot lock themselves out).
     */
    public function updateUser(Request $request, int $id)
    {
        $user = User::findOrFail($id);
        $data = $request->validate([
            'display_name' => 'required|string|max:200',
            'role' => 'required|string|exists:roles,code',
            'department_id' => [Rule::requiredIf(fn () => Role::where('code', $request->input('role'))->value('scope') === 'team'),
                'nullable', 'integer', 'exists:departments,id'],
            'employee_id' => ['nullable', 'string', 'exists:employees,employee_id', Rule::unique('users', 'employee_id')->ignore($user->id)],
        ], ['employee_id.unique' => 'Another account is already linked to this employee.']);
        if ($user->id === $request->user()->id && $data['role'] !== $user->role) {
            return response()->json(['error' => 'CANNOT_CHANGE_OWN_ACCOUNT'], 409);
        }
        $user->fill($data);
        $changed = array_keys($user->getDirty());
        $user->save();
        if (in_array('role', $changed, true)) {
            // New permissions apply from the next sign-in.
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Audit::record(Audit::actorFor($request->user()), 'user.updated', 'user:'.$user->username, ['changed' => $changed, 'role' => $user->role]);

        return ['id' => $user->id, 'changed' => $changed];
    }

    public function setUserActive(Request $request, int $id)
    {
        $data = $request->validate(['active' => 'required|boolean']);
        $user = User::findOrFail($id);
        if ($user->id === $request->user()->id) {
            return response()->json(['error' => 'CANNOT_CHANGE_OWN_ACCOUNT'], 409);
        }
        $user->active = $data['active'];
        $user->save();
        if (! $user->active) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Audit::record(Audit::actorFor($request->user()), $user->active ? 'user.enabled' : 'user.disabled', 'user:'.$user->username);

        return ['active' => $user->active];
    }

    public function shifts()
    {
        return ['shifts' => Shift::orderBy('name')->get()];
    }

    public function audit(Request $request)
    {
        $data = $request->validate(['action' => 'nullable|string|max:80']);
        $tz = config('attendance.timezone');

        return ['events' => DB::table('audit_events')
            ->when($data['action'] ?? null, fn ($q, $a) => $q->where('action', 'like', str_replace(['%', '_'], ['[%]', '[_]'], $a).'%'))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn ($e) => [
                'id' => (int) $e->id,
                'at' => \Illuminate\Support\Carbon::parse($e->occurred_at, 'UTC')->setTimezone($tz)->format('Y-m-d H:i:s'),
                'actor' => $e->actor,
                'action' => $e->action,
                'object' => $e->object_ref,
                'metadata' => $e->metadata ? json_decode($e->metadata, true) : null,
            ])];
    }

    public function registry()
    {
        return ['employees' => Employee::with('department')->orderBy('employee_id')->get()->map(fn (Employee $e) => [
            'employee_id' => $e->employee_id,
            'display_name' => $e->display_name,
            'department' => $e->department?->name,
            'employment_status' => $e->employment_status,
        ]), 'departments' => Department::orderBy('name')->get(['id', 'name'])];
    }
}
