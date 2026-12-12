<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ministry administrators see and decide absence and lateness reasons for their ministry or
 * division (Read + Update of the "absence" module). Their role description says so. A role
 * an administrator has already changed by hand keeps its own description.
 */
return new class extends Migration
{
    private const OLD = 'Sets up their ministry or division: units, people and officer and supervisor accounts. Does not decide leave or attendance.';

    public function up(): void
    {
        $role = DB::table('roles')->where('code', 'admin')->first();
        if (! $role) {
            return;
        }
        $grant = ['can_create' => false, 'can_read' => true, 'can_update' => true, 'can_delete' => false];
        if (DB::table('role_permissions')->where(['role_id' => $role->id, 'module' => 'absence'])->exists()) {
            DB::table('role_permissions')->where(['role_id' => $role->id, 'module' => 'absence'])->update(['can_read' => true, 'can_update' => true]);
        } else {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'module' => 'absence'] + $grant);
        }
        if ($role->description === self::OLD) {
            DB::table('roles')->where('id', $role->id)->update(['description' => Modules::DEFAULT_ROLES['admin'][2]]);
        }
    }

    public function down(): void
    {
        $id = DB::table('roles')->where('code', 'admin')->value('id');
        DB::table('role_permissions')->where(['role_id' => $id, 'module' => 'absence'])->delete();
        DB::table('roles')->where('id', $id)->update(['description' => self::OLD]);
    }
};
