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
            'site_id' => 'required|integer|exists:sites,id,deleted_at,NULL',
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
        $terminal = Terminal::with('site')->findOrFail($id);
        if ($status === 'enable' && $terminal->site?->trashed()) {
            return response()->json(['error' => 'SITE_DELETED'], 409);
        }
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
        ], ['name.unique' => 'A site with this name exists. If it was deleted, restore it under Deleted items.']);
        $site = Site::create($data + ['active' => true]);
        Audit::record(Audit::actorFor($request->user()), 'site.created', 'site:'.$site->id);

        return response()->json($site, 201);
    }

    /** DELETE /sites/{id}: marks it deleted. Not while a kiosk is in use there, nor the one web clock-ins need. */
    public function destroySite(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $sites = Site::orderBy('id')->lockForUpdate()->get();
            $site = $sites->firstWhere('id', $id) ?? abort(404);
            if (Terminal::where('site_id', $id)->where('status', 'active')->exists()) {
                return response()->json(['error' => 'SITE_HAS_KIOSKS'], 409);
            }
            if ((int) config('attendance.web_clock.site_id') === $id
                || ($site->active && $sites->where('active', true)->count() === 1)) {
                return response()->json(['error' => 'SITE_NEEDED'], 409);
            }
            $site->forceFill(['deleted_at' => now(), 'deleted_by' => $request->user()->id])->save();
            Audit::record(Audit::actorFor($request->user()), 'site.deleted', 'site:'.$id, ['name' => $site->name]);

            return response()->noContent();
        });
    }

    /**
     * Accounts within the user's scope: with a unit in their organisation, or linked to an
     * employee in it. Only roles the user may give are offered.
     */
    public function users(Request $request)
    {
        $actor = $request->user();

        return ['users' => $this->accountsQuery($actor)->with(['department', 'employee.department', 'roleRecord.permissions'])->orderBy('username')->get()->map(fn (User $u) => [
            'id' => $u->id, 'username' => $u->username, 'display_name' => $u->display_name, 'role' => $u->role,
            'role_name' => $u->roleRecord?->name ?? $u->role, 'scope' => $u->scope(), 'employee_id' => $u->employee_id,
            'department_id' => $u->department_id, 'department' => $u->department?->name, 'auth_source' => $u->auth_source ?? 'local',
            'active' => $u->active,
            // Where the linked staff record is placed; most officer accounts have no unit of their own.
            'staff_unit_id' => $u->employee && $actor->coversUnit((int) $u->employee->department_id) ? $u->employee->department_id : null,
            'staff_unit' => $u->employee && $actor->coversUnit((int) $u->employee->department_id) ? $u->employee->department?->name : null,
        ]), 'roles' => Role::orderByDesc('built_in')->orderBy('name')->get(['code', 'name', 'scope', 'description'])
            ->filter(fn (Role $r) => $actor->mayAssignRole($r))->values()];
    }

    private function accountsQuery(User $actor)
    {
        $units = $actor->unitIds();
        $people = $actor->visibleEmployeeIds();

        return User::query()->whereNull('deleted_at')->when($units !== null, fn ($q) => $q->where(fn ($q) => $q
            ->whereIn('department_id', $units ?: [0])
            ->orWhereInList('employee_id', $people ?? [])));
    }

    /** The account must be in scope; returns a 404 response if not. */
    private function accountInScope(User $actor, int $id): User
    {
        $user = $this->accountsQuery($actor)->find($id);
        abort_unless($user, response()->json(['error' => 'NOT_FOUND'], 404));

        return $user;
    }

    /**
     * Role, unit and linked employee must be within what the actor may give: HR and
     * administrator roles only from the Administrator (full access); units and employees within the
     * actor's organisation. Returns error messages by field.
     */
    private function assignmentErrors(User $actor, array $data): array
    {
        $errors = [];
        $role = Role::where('code', $data['role'])->first();
        if (! $actor->mayAssignRole($role)) {
            $errors['role'] = ['Only the Administrator gives this role.'];
        }
        if (! empty($data['department_id']) && ! $actor->coversUnit((int) $data['department_id'])) {
            $errors['department_id'] = ['Choose a unit in your organisation.'];
        }
        if ($actor->scope() !== 'all' && empty($data['department_id']) && empty($data['employee_id'])) {
            $errors['department_id'] = ['Choose a unit or a linked employee in your organisation.'];
        }
        if (! empty($data['employee_id']) && ! $actor->coversEmployee((string) $data['employee_id'])) {
            $errors['employee_id'] = ['That employee is not in your organisation.'];
        }

        return $errors;
    }

    /** Organisation roles work from a unit; for team roles a unit is optional. */
    private static function needsUnit(Request $request): bool
    {
        // Supervisors may have no unit: they then see only the people who report to them.
        return Role::where('code', $request->input('role'))->value('scope') === 'organisation';
    }

    public function storeUser(Request $request)
    {
        // sign_in=entra: the person signs in with Microsoft; the username is their Microsoft
        // username (UPN) and the account is linked on first sign-in. No local password.
        if (($deleted = self::deletedAccountNamed((string) $request->input('username'))) !== null) {
            return $deleted;
        }
        $data = $request->validate([
            'sign_in' => 'nullable|in:local,entra',
            'username' => ['required', 'string', 'max:100', 'unique:users,username',
                $request->input('sign_in') === 'entra' ? 'email:rfc' : 'alpha_dash'],
            'display_name' => 'required|string|max:200',
            'role' => ['required', 'string', Rule::exists('roles', 'code')->whereNull('deleted_at')],
            'employee_id' => 'nullable|string|exists:employees,employee_id',
            'department_id' => [Rule::requiredIf(fn () => self::needsUnit($request)), 'nullable', 'integer', 'exists:departments,id'],
            'password' => 'exclude_if:sign_in,entra|required|string|min:12|max:200',
        ]);
        if ($errors = $this->assignmentErrors($request->user(), $data)) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => $errors], 422);
        }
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
        $actor = $request->user();
        $user = $this->accountInScope($actor, $id);
        $data = $request->validate([
            'display_name' => 'required|string|max:200',
            'role' => ['required', 'string', Rule::exists('roles', 'code')->whereNull('deleted_at')],
            'department_id' => [Rule::requiredIf(fn () => self::needsUnit($request)), 'nullable', 'integer', 'exists:departments,id'],
            'employee_id' => ['nullable', 'string', 'exists:employees,employee_id', Rule::unique('users', 'employee_id')->ignore($user->id)],
            // Microsoft accounts: the Microsoft username (UPN); others: letters, numbers, dash, underscore.
            'username' => ['sometimes', 'string', 'max:100', Rule::unique('users', 'username')->ignore($user->id),
                ($user->auth_source ?? 'local') === 'entra' ? 'email:rfc' : 'alpha_dash'],
        ], ['employee_id.unique' => 'Another account is already linked to this employee.',
            'username.unique' => 'Another account has this username.']);
        if (isset($data['username'])) {
            $data['username'] = trim($data['username']);
            if (($user->auth_source ?? 'local') === 'entra') {
                $data['username'] = strtolower($data['username']);
                $data['email'] = $data['username'];
            }
            if ($data['username'] !== $user->username && ($deleted = self::deletedAccountNamed($data['username'])) !== null) {
                return $deleted;
            }
        }
        if ($user->id === $actor->id && ($data['role'] !== $user->role || (isset($data['department_id']) ? (int) $data['department_id'] : null) !== $user->department_id)) {
            return response()->json(['error' => 'CANNOT_CHANGE_OWN_ACCOUNT'], 409);
        }
        // An organisation administrator cannot change HR or administrator accounts either.
        if ($user->id !== $actor->id && ! $actor->mayAssignRole($user->roleRecord)) {
            return response()->json(['error' => 'SUPER_ADMIN_ONLY'], 403);
        }
        if ($errors = $this->assignmentErrors($actor, $data)) {
            return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => $errors], 422);
        }
        $user->fill($data);
        $changed = array_keys($user->getDirty());
        $user->save();
        if (array_intersect(['role', 'department_id'], $changed)) {
            // New permissions apply from the next sign-in.
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Audit::record(Audit::actorFor($request->user()), 'user.updated', 'user:'.$user->username, ['changed' => $changed, 'role' => $user->role]);

        return ['id' => $user->id, 'changed' => $changed];
    }

    /**
     * DELETE /users/{id}: the account is marked deleted and disabled, never removed: the audit
     * trail keeps its name, and it is restored (still disabled) under Deleted items.
     */
    public function destroyUser(Request $request, int $id)
    {
        $actor = $request->user();
        $user = $this->accountInScope($actor, $id);
        if ($user->id === $actor->id) {
            return response()->json(['error' => 'CANNOT_CHANGE_OWN_ACCOUNT'], 409);
        }
        if (! $actor->mayAssignRole($user->roleRecord)) {
            return response()->json(['error' => 'SUPER_ADMIN_ONLY'], 403);
        }
        // Somebody must keep user and role management (the Administrator role).
        $locked = \App\Support\Modules::LOCKED_ROLE;
        if ($user->role === $locked && ! User::whereNull('deleted_at')->where('active', true)->where('id', '!=', $user->id)->where('role', $locked)->exists()) {
            return response()->json(['error' => 'LAST_ADMINISTRATOR'], 409);
        }
        $user->forceFill(['active' => false, 'deleted_at' => now()->format('Y-m-d H:i:s.v'), 'deleted_by' => $actor->id])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        Audit::record(Audit::actorFor($actor), 'user.deleted', 'user:'.$user->username, ['role' => $user->role, 'unit' => $user->department_id]);

        return ['deleted' => true];
    }

    /** A deleted account keeps its username: say where to find it, instead of "already taken". */
    private static function deletedAccountNamed(string $username): ?\Illuminate\Http\JsonResponse
    {
        $username = trim($username);
        if ($username === '' || ! User::whereNotNull('deleted_at')->whereRaw('LOWER(username) = ?', [strtolower($username)])->exists()) {
            return null;
        }

        return response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['username' => [
            'A deleted account has this username. Restore it under Deleted items, then enable it.']]], 422);
    }

    public function setUserActive(Request $request, int $id)
    {
        $data = $request->validate(['active' => 'required|boolean']);
        $user = $this->accountInScope($request->user(), $id);
        if ($user->id === $request->user()->id) {
            return response()->json(['error' => 'CANNOT_CHANGE_OWN_ACCOUNT'], 409);
        }
        if (! $request->user()->mayAssignRole($user->roleRecord)) {
            return response()->json(['error' => 'SUPER_ADMIN_ONLY'], 403);
        }
        // The staff record is disabled or deleted by HR: enable that first (People page).
        if ($data['active'] && $user->employee_id && \App\Models\Employee::whereKey($user->employee_id)->whereNotNull('status_hold')->exists()) {
            return response()->json(['error' => 'EMPLOYEE_DISABLED'], 409);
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

    public function registry(Request $request)
    {
        $units = $request->user()->unitIds();

        return ['employees' => Employee::with('department')->tap(fn ($q) => $request->user()->limitToVisible($q))
            ->orderBy('employee_id')->get()->map(fn (Employee $e) => [
            'employee_id' => $e->employee_id,
            'display_name' => $e->display_name,
            'department' => $e->department?->name,
            'employment_status' => $e->employment_status,
        ]), 'departments' => Department::when($units !== null, fn ($q) => $q->whereIn('id', $units ?: [0]))->orderBy('name')->get(['id', 'name'])];
    }
}
