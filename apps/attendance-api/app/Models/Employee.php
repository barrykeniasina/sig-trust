<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $primaryKey = 'employee_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public const CREATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'hr_reference', 'display_name', 'department_id', 'employment_status',
        'source', 'email', 'entra_object_id', 'organisation', 'division'];

    protected function casts(): array
    {
        return ['department_id' => 'integer'];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function isActive(): bool
    {
        return strtolower($this->employment_status) === 'active';
    }
}
