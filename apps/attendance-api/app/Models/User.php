<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** Grants of this user's role, loaded once per request. */
    private ?array $grantsCache = null;

    /** @var \Illuminate\Support\Collection<int, User>|null supervisors this user stands in for today */
    private ?\Illuminate\Support\Collection $actingCache = null;

    /** @var list<string>|null people this user sees only as a stand-in */
    private ?array $actingIdsCache = null;

    /** The Administrator is looking at Workforce as another role (ViewAs middleware). */
    private bool $viewing = false;

    protected $fillable = ['username', 'display_name', 'password', 'role', 'employee_id', 'department_id', 'active',
        'auth_source', 'email', 'entra_object_id'];

    protected $hidden = ['password'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected static function booted(): void
    {
        // The role and unit of a view are for reading only. They must never reach the database.
        static::saving(function (User $user) {
            if ($user->viewing) {
                throw new \LogicException('A "view as" account cannot be saved.');
            }
        });
    }

    /** A copy with this role and unit, for one request. Personal records are left out: they are the Administrator's own. */
    public function viewingAs(string $role, int $unitId): self
    {
        $copy = (new self)->setRawAttributes(['role' => $role, 'department_id' => $unitId, 'employee_id' => null] + $this->getAttributes(), true);
        $copy->exists = true;
        $copy->viewing = true;

        return $copy;
    }

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'department_id' => 'integer'];
    }

    public function roleRecord()
    {
        return $this->belongsTo(Role::class, 'role', 'code');
    }

    /**
     * module => actions: the role's grants, plus, while standing in for a supervisor who is
     * away, that supervisor's duties (reports, corrections and photo checks, leave approvals).
     *
     * @return array<string, list<string>>
     */
    public function grants(): array
    {
        if ($this->grantsCache !== null) {
            return $this->grantsCache;
        }
        $grants = $this->roleGrants();
        foreach ($this->actingFor() as $supervisor) {
            foreach (array_intersect_key($supervisor->roleGrants(), array_flip(ActingSupervisor::MODULES)) as $module => $actions) {
                $grants[$module] = array_values(array_unique(array_merge($grants[$module] ?? [], $actions)));
            }
        }

        if ($this->viewing) {
            unset($grants['self_service'], $grants['my_leave']);
        }

        return $this->grantsCache = $grants;
    }

    /** @return array<string, list<string>> the role's own grants (no stand-in duties) */
    public function roleGrants(): array
    {
        return $this->roleRecord?->load('permissions')->grants() ?? [];
    }

    /**
     * Supervisors this user stands in for today (active accounts with a team role). Not passed
     * on: a stand-in's own stand-in does not inherit it.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public function actingFor(): \Illuminate\Support\Collection
    {
        if ($this->actingCache !== null) {
            return $this->actingCache;
        }
        if (! $this->id || ! $this->active || $this->viewing) {
            return $this->actingCache = collect();
        }

        return $this->actingCache = ActingSupervisor::inForce()->where('acting_user_id', $this->id)->with('supervisor.roleRecord')->get()
            ->map(fn (ActingSupervisor $a) => $a->supervisor)
            ->filter(fn (?User $u) => $u && $u->active && $u->scope() === 'team')
            ->unique('id')->values();
    }

    /** @return list<string> people this user sees only because they stand in for a supervisor */
    private function actingEmployeeIds(): array
    {
        // Not the away supervisor themselves: a stand-in never decides about their supervisor.
        return $this->actingIdsCache ??= array_values(array_unique(array_merge(
            [], ...$this->actingFor()->map(fn (User $u) => array_values(array_diff($u->supervisedEmployeeIds(), [(string) $u->employee_id])))->all())));
    }

    /** The supervisor this user stands in for when deciding about $employeeId (null: their own scope covers it). */
    public function actingForEmployee(string $employeeId): ?User
    {
        $own = $this->ownVisibleEmployeeIds();
        if ($own === null || in_array($employeeId, array_map('strval', $own), true)) {
            return null;
        }

        return $this->actingFor()->first(fn (User $u) => $employeeId !== (string) $u->employee_id
            && in_array($employeeId, $u->supervisedEmployeeIds(), true));
    }

    /** May this user do $action (create | read | update | delete) in $module? */
    public function may(string $module, string $action = 'read'): bool
    {
        return in_array($action, $this->grants()[$module] ?? [], true);
    }

    /** Whose records the role reaches: own, team, organisation or all. */
    public function scope(): string
    {
        return $this->roleRecord?->scope ?? 'own';
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    /**
     * Employees whose records this user may see (including, while standing in, the away
     * supervisor's team). null = everyone (Administrator, auditor).
     */
    public function visibleEmployeeIds(): ?array
    {
        $own = $this->ownVisibleEmployeeIds();
        $acting = $own === null ? [] : $this->actingEmployeeIds();

        return $acting ? array_values(array_unique(array_merge(array_map('strval', $own), $acting))) : $own;
    }

    /** Employees this user's own role reaches (no stand-in duties). */
    public function ownVisibleEmployeeIds(): ?array
    {
        return match ($this->scope()) {
            'all' => null,
            'team' => $this->supervisedEmployeeIds(),
            'organisation' => $this->department_id
                ? Employee::whereIn('department_id', $this->unitIds() ?: [0])->pluck('employee_id')->map(fn ($id) => (string) $id)->all()
                : [],
            default => $this->employee_id ? [$this->employee_id] : [],
        };
    }

    /**
     * Limits a query to people this user may see, by unit with a subquery (no long ID lists:
     * SQL Server allows at most 2100 parameters, and a ministry can have thousands of staff).
     */
    public function limitToVisible($query, string $column = 'employee_id')
    {
        if ($this->scope() === 'all') {
            return $query;
        }
        $acting = $this->actingEmployeeIds();

        return $query->where(function ($q) use ($column, $acting) {
            $this->limitToOwnScope($q, $column);
            if ($acting) {
                $q->orWhereInList($column, $acting);
            }
        });
    }

    private function limitToOwnScope($query, string $column)
    {
        $inUnits = fn ($units) => Employee::select('employee_id')->whereIn('department_id', $units ?: [0]);

        return match ($this->scope()) {
            'all' => $query,
            'organisation' => $query->whereIn($column, $inUnits($this->unitIds())),
            'team' => $query->where(fn ($q) => $q->whereIn($column, $inUnits($this->unitIds()))
                ->orWhereInList($column, $this->employee_id ? app(\App\Services\Organisation\OrgStructure::class)->reportsOf($this->employee_id) : [])),
            default => $query->where($column, $this->employee_id ?? ''),
        };
    }

    /**
     * Units this user works within: null = all; team and organisation: the account's unit and
     * every unit below it; own: none.
     *
     * @return list<int>|null
     */
    public function unitIds(): ?array
    {
        return match ($this->scope()) {
            'all' => null,
            'team', 'organisation' => $this->department_id
                ? app(\App\Services\Organisation\OrgStructure::class)->subtreeIds($this->department_id)
                : [],
            default => [],
        };
    }

    public function coversUnit(?int $unitId): bool
    {
        $units = $this->unitIds();

        return $units === null || ($unitId !== null && in_array($unitId, $units, true));
    }

    public function coversEmployee(string $employeeId): bool
    {
        $ids = $this->visibleEmployeeIds();

        return $ids === null || in_array($employeeId, array_map('strval', $ids), true);
    }

    /** Somebody's supervisor, in an approval office or team today, or given an open step. */
    public function takesApprovals(): bool
    {
        $today = ActingSupervisor::today();

        return Employee::where('supervisor_id', $this->employee_id)->exists()
            || DB::table('approval_tasks')->where('status', 'open')->where('assigned_to', $this->employee_id)->exists()
            || DB::table('approval_party_members as m')->join('approval_parties as p', 'p.id', '=', 'm.party_id')->where('p.active', true)
                ->where('m.employee_id', $this->employee_id)->where('m.starts_on', '<=', $today)
                ->where(fn ($q) => $q->whereNull('m.ends_on')->orWhere('m.ends_on', '>=', $today))->exists();
    }

    /** Sees staff not yet placed in any unit, to add them to a unit of their organisation. */
    public function seesUnplaced(): bool
    {
        return in_array($this->scope(), ['organisation', 'all'], true);
    }

    /** May give this role to someone (HR and administrator roles are assigned centrally). */
    public function mayAssignRole(?Role $role): bool
    {
        return $role !== null && ($this->scope() === 'all' || ! in_array($role->scope, \App\Support\Modules::CENTRALLY_ASSIGNED_SCOPES, true));
    }

    /**
     * A supervisor sees their unit and every unit below it, plus everyone who reports to
     * them (directly or further down), wherever those people are placed.
     */
    public function supervisedEmployeeIds(): array
    {
        $org = app(\App\Services\Organisation\OrgStructure::class);
        $ids = $this->department_id
            ? Employee::whereIn('department_id', $org->subtreeIds($this->department_id))->pluck('employee_id')->map(fn ($id) => (string) $id)->all()
            : [];
        if ($this->employee_id) {
            $ids = array_merge($ids, $org->reportsOf($this->employee_id));
        }

        return array_values(array_unique($ids));
    }

    public function applicationIdentity(): ?string
    {
        if ($this->viewing || ! $this->active) {
            return null;
        }
        $oid = strtolower((string) $this->entra_object_id);
        if (session()->has('sig_apps_oid')) {
            return \Illuminate\Support\Str::isUuid($oid) && session('sig_apps_oid') === $oid ? $oid : null;
        }

        // Local launcher testing only. Require a confirmed link and reject conflicting identities.
        $tenant = strtolower((string) config('reporting.tenant_id'));
        $primary = strtolower((string) config('attendance.entra.tenant_id'));
        if (! app()->environment('local') || ! config('reporting.local_launcher') || ! config('reporting.enabled')
            || ! $tenant || ($primary && $primary !== $tenant) || ! $this->employee_id || $this->auth_source !== 'local') {
            return null;
        }
        $link = DB::table('directory_links')->where('tenant_id', $tenant)
            ->where('employee_id', $this->employee_id)->value('object_id');
        if (! $link) {
            return null;
        }
        $verified = app(\App\Services\Microsoft\CalendarRoster::class)->mailbox($this->employee_id);

        return $verified === strtolower($link) ? $verified : null;
    }

    public function toPublic(): array
    {
        return [
            'username' => $this->username,
            'display_name' => $this->display_name,
            'role' => $this->role,
            'role_name' => $this->roleRecord?->name ?? $this->role,
            'scope' => $this->scope(),
            'permissions' => $this->grants(),
            // Shows the approvals page to people who take workflow steps, whatever their role.
            'approver' => $this->employee_id !== null && $this->takesApprovals(),
            'supervisor_confirmation' => \App\Services\Organisation\ReportingAccess::supervisors($this),
            'directory_access' => \App\Services\Organisation\ReportingAccess::directory($this),
            'reporting_access' => \App\Services\Organisation\ReportingAccess::forUser($this),
            'employee_id' => $this->employee_id,
            'department' => $this->department?->name,
            'department_id' => $this->department_id,
            'viewing' => $this->viewing ? app(\App\Services\Organisation\OrgStructure::class)->path($this->department_id) : null,
            'application_login' => $this->applicationIdentity() !== null,
            'auth_source' => $this->auth_source ?? 'local',
            // Supervisors this user stands in for today (their duties are in permissions).
            'acting_for' => $this->actingFor()->map(fn (User $u) => ['display_name' => $u->display_name, 'username' => $u->username])->values(),
        ];
    }
}
