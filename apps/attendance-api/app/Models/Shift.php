<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'start_local', 'end_local', 'grace_minutes', 'is_default'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }
}
