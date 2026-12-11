<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A public holiday: national (province null) or for staff in one province only. Removing one only marks it deleted. */
class PublicHoliday extends Model
{
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['holiday_date', 'name', 'province', 'created_by'];

    protected function casts(): array
    {
        return ['holiday_date' => 'date'];
    }
}
