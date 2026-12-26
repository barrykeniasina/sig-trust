<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A work site. Removing one only marks it deleted: past clock-ins keep it. */
class Site extends Model
{
    use SoftDeletes;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $hidden = ['deleted_at', 'deleted_by'];

    public $timestamps = false;

    protected $fillable = ['name', 'time_zone', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
