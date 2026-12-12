<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $primaryKey = 'employee_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /** When the person was added to the system (see the employee_added_on migration). */
    public const CREATED_AT = 'created_at';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'hr_reference', 'display_name', 'department_id', 'employment_status',
        'source', 'email', 'entra_object_id', 'organisation', 'division', 'position_title', 'supervisor_id', 'supervisor_source'];

    protected function casts(): array
    {
        return ['department_id' => 'integer'];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function supervisor()
    {
        return $this->belongsTo(Employee::class, 'supervisor_id', 'employee_id');
    }

    /** Records kept by the HR registry or Entra ID: their unit is changed there, not here. */
    public function unitFromSource(): bool
    {
        return in_array($this->source, ['registry', 'entra'], true);
    }

    public function isActive(): bool
    {
        return strtolower($this->employment_status) === 'active';
    }
}
