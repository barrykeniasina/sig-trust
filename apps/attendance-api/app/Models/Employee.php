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
        'source', 'email', 'entra_object_id', 'organisation', 'division', 'position_title', 'supervisor_id', 'supervisor_source', 'entra_unit_group_id'];

    protected function casts(): array
    {
        return ['department_id' => 'integer', 'entra_unit_group_id' => 'integer'];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function supervisor()
    {
        return $this->belongsTo(Employee::class, 'supervisor_id', 'employee_id');
    }

    /**
     * Records kept by the HR registry or Entra ID: their unit is changed there, not here. People
     * from a group attached to a unit are the exception: HR places them within the organisation.
     */
    public function unitFromSource(): bool
    {
        return $this->source === 'registry' || ($this->source === 'entra' && $this->entra_unit_group_id === null);
    }

    /** HR disabled or deleted the record: syncs leave it as it is. */
    public function isHeld(): bool
    {
        return $this->status_hold !== null;
    }

    public function isDeleted(): bool
    {
        return $this->status_hold === 'deleted';
    }

    /** Records not deleted by HR (deleted ones show only under Deleted items). */
    public function scopeNotDeleted($query)
    {
        return $query->where(fn ($q) => $q->whereNull('status_hold')->orWhere('status_hold', '!=', 'deleted'));
    }

    public function isActive(): bool
    {
        return strtolower($this->employment_status) === 'active';
    }
}
