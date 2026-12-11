<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A person's entitlement for one leave type and year (otherwise the type's default applies). */
class LeaveEntitlement extends Model
{
    public const CREATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'leave_type_id', 'year', 'entitled_days', 'carried_over_days', 'adjusted_days', 'note', 'updated_by'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'leave_type_id' => 'integer', 'entitled_days' => 'float', 'carried_over_days' => 'float', 'adjusted_days' => 'float'];
    }
}
