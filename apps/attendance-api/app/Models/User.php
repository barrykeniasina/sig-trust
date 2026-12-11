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

    /** Whose records the role reaches: own, team or all. */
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

    /** Employees whose attendance this user may see. null = all (HR, admin, auditor). */
    public function visibleEmployeeIds(): ?array
    {
        return match ($this->scope()) {
            'all' => null,
            'team' => $this->supervisedEmployeeIds(),
            default => $this->employee_id ? [$this->employee_id] : [],
        };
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
            'auth_source' => $this->auth_source ?? 'local',
        ];
    }
}
