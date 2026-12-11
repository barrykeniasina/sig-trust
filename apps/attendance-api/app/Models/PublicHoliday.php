<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A public holiday: national (province null) or for staff in one province only. */
class PublicHoliday extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['holiday_date', 'name', 'province', 'created_by'];

    protected function casts(): array
    {
        return ['holiday_date' => 'date'];
    }
}
