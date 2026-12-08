<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Site extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'time_zone', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
