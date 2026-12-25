<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An organisation unit: ministry, division or unit, in a tree (parent_id). */
class Department extends Model
{
    public $timestamps = false;

    public const KINDS = ['ministry', 'agency', 'division', 'unit'];

    /** Solomon Islands provinces and the capital territory (for provincial holidays). */
    public const PROVINCES = ['Central', 'Choiseul', 'Guadalcanal', 'Honiara', 'Isabel', 'Makira-Ulawa',
        'Malaita', 'Rennell and Bellona', 'Temotu', 'Western'];

    protected $fillable = ['name', 'parent_id', 'code', 'kind', 'province', 'shift_id', 'active'];

    protected function casts(): array
    {
        return ['parent_id' => 'integer', 'shift_id' => 'integer', 'active' => 'boolean'];
    }

    public function parent()
    {
        return $this->belongsTo(Department::class, 'parent_id');
    }
}
