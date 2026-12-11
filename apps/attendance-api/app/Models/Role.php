<?php

namespace App\Models;

use App\Support\Modules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A role: a scope (own, team, organisation, all) and Create/Read/Update/Delete per module. Removing one only marks it deleted. */
class Role extends Model
{
    use SoftDeletes;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public $timestamps = false;

    protected $fillable = ['code', 'name', 'description', 'scope', 'built_in'];

    protected function casts(): array
    {
        return ['built_in' => 'boolean'];
    }

    public function permissions()
    {
        return $this->hasMany(RolePermission::class);
    }

    /** @return array<string, list<string>> module => actions granted (only modules with any) */
    public function grants(): array
    {
        $out = [];
        foreach ($this->permissions as $p) {
            $actions = array_values(array_filter(Modules::ACTIONS, fn ($a) => $p->{'can_'.$a} && Modules::applies($p->module, $a)));
            if ($actions) {
                $out[$p->module] = $actions;
            }
        }

        return $out;
    }
}
