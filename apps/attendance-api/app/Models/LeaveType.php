<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A kind of leave or duty. Types with a balance have a yearly entitlement in days. */
class LeaveType extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name', 'kind', 'tracks_balance', 'default_days', 'max_carry_over', 'hr_approval', 'active'];

    protected function casts(): array
    {
        return ['tracks_balance' => 'boolean', 'hr_approval' => 'boolean', 'active' => 'boolean',
            'default_days' => 'float', 'max_carry_over' => 'float'];
    }

    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'kind' => $this->kind,
            'tracks_balance' => $this->tracks_balance,
            'default_days' => (float) $this->default_days,
            'max_carry_over' => $this->max_carry_over === null ? null : (float) $this->max_carry_over,
            'hr_approval' => $this->hr_approval,
            'active' => $this->active,
        ];
    }
}
