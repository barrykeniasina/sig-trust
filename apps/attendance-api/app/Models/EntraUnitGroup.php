<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An Entra ID group attached to a unit of the organisation tree (see EntraDirectorySync::syncGroups). */
class EntraUnitGroup extends Model
{
    public const PLACEMENTS = ['never', 'unplaced', 'within'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['department_id', 'group_id', 'display_name', 'add_members', 'placement', 'follow_managers', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['department_id' => 'integer', 'add_members' => 'boolean', 'follow_managers' => 'boolean', 'active' => 'boolean',
            'last_synced_at' => 'datetime', 'last_counts' => 'array'];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }
}
