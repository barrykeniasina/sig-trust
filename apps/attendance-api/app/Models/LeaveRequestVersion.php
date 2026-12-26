<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A leave request as it was before a correction. Written once by LeaveService::correct. */
class LeaveRequestVersion extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $hidden = ['annual_form'];

    protected $fillable = ['leave_request_id', 'round', 'start_date', 'end_date', 'days', 'reason', 'annual_form', 'replaced_by', 'replaced_at'];

    protected function casts(): array
    {
        return ['annual_form' => 'encrypted:array', 'start_date' => 'date', 'end_date' => 'date', 'days' => 'float',
            'round' => 'integer', 'replaced_at' => 'datetime'];
    }
}
