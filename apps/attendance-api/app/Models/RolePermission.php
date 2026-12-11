<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RolePermission extends Model
{
    public $timestamps = false;

    protected $fillable = ['role_id', 'module', 'can_create', 'can_read', 'can_update', 'can_delete'];

    protected function casts(): array
    {
        return ['can_create' => 'boolean', 'can_read' => 'boolean', 'can_update' => 'boolean', 'can_delete' => 'boolean'];
    }
}
