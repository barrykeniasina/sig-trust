<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "My attendance and leave" becomes two permissions. Every role keeps what it had: whoever could use
 * both still can. The new Advisor role has attendance only.
 */
return new class extends Migration
{
    private const ROLE = 'advisor';

    public function up(): void
    {
        // On a new installation the roles migration has already created everything from the defaults.
        $advisor = DB::table('roles')->where('code', self::ROLE)->value('id');
        $done = DB::table('role_permissions')->where('module', 'my_leave')->pluck('role_id')->all();
        foreach (DB::table('role_permissions')->where('module', 'self_service')->get() as $row) {
            if ($row->role_id == $advisor || in_array($row->role_id, $done)) {
                continue;
            }
            DB::table('role_permissions')->insert(['role_id' => $row->role_id, 'module' => 'my_leave',
                'can_create' => $row->can_create, 'can_read' => $row->can_read, 'can_update' => false, 'can_delete' => false]);
        }
        if (! $advisor) {
            [$name, $scope, $description, $grants] = Modules::DEFAULT_ROLES[self::ROLE];
            $advisor = DB::table('roles')->insertGetId(['code' => self::ROLE, 'name' => $name, 'description' => $description, 'scope' => $scope, 'built_in' => true]);
            foreach ($grants as $module => $letters) {
                DB::table('role_permissions')->insert(['role_id' => $advisor, 'module' => $module,
                    'can_create' => str_contains($letters, 'C'), 'can_read' => str_contains($letters, 'R'),
                    'can_update' => str_contains($letters, 'U'), 'can_delete' => str_contains($letters, 'D')]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('module', 'my_leave')->delete();
        $advisor = DB::table('roles')->where('code', self::ROLE)->value('id');
        if ($advisor && ! DB::table('users')->where('role', self::ROLE)->exists()) {
            DB::table('role_permissions')->where('role_id', $advisor)->delete();
            DB::table('roles')->where('id', $advisor)->delete();
        }
    }
};
