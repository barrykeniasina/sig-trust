<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    /** Grants of this user's role, loaded once per request. */
    private ?array $grantsCache = null;

    protected $fillable = ['username', 'display_name', 'password', 'role', 'employee_id', 'department_id', 'active',
        'auth_source', 'email', 'entra_object_id'];

    protected $hidden = ['password'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'department_id' => 'integer'];
    }

    public function roleRecord()
    {
        return $this->belongsTo(Role::class, 'role', 'code');
    }

    /** @return array<string, list<string>> module => actions */
    public function grants(): array
    {
        return $this->grantsCache ??= $this->roleRecord?->load('permissions')->grants() ?? [];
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

    /** Employees whose records this user may see. null = everyone (super administrator, auditor). */
    public function visibleEmployeeIds(): ?array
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
    private function supervisedEmployeeIds(): array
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

    public function toPublic(): array
    {
        return [
            'username' => $this->username,
            'display_name' => $this->display_name,
            'role' => $this->role,
            'role_name' => $this->roleRecord?->name ?? $this->role,
            'scope' => $this->scope(),
            'permissions' => $this->grants(),
            'employee_id' => $this->employee_id,
            'department' => $this->department?->name,
            'department_id' => $this->department_id,
            'auth_source' => $this->auth_source ?? 'local',
        ];
    }
}
