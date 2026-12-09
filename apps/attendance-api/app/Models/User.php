<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public const ROLES = ['officer', 'supervisor', 'hr', 'admin', 'auditor'];

    protected $fillable = ['username', 'display_name', 'password', 'role', 'employee_id', 'department_id', 'active',
        'auth_source', 'email', 'entra_object_id'];

    protected $hidden = ['password'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'department_id' => 'integer'];
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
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
        return match ($this->role) {
            'hr', 'admin', 'auditor' => null,
            'supervisor' => Employee::where('department_id', $this->department_id)->pluck('employee_id')->all(),
            default => $this->employee_id ? [$this->employee_id] : [],
        };
    }

    public function toPublic(): array
    {
        return [
            'username' => $this->username,
            'display_name' => $this->display_name,
            'role' => $this->role,
            'employee_id' => $this->employee_id,
            'department' => $this->department?->name,
            'auth_source' => $this->auth_source ?? 'local',
        ];
    }
}
