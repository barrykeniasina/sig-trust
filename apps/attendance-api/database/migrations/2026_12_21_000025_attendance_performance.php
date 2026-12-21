<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Summary report (1.1.12): per-person measures, bands and the watch list need the new
// "Attendance performance" permission. Built-in roles get it as in Modules::DEFAULT_ROLES
// (supervisors, HR officers, ministry administrators, the Administrator); custom roles: an
// administrator adds it on Roles.
return new class extends Migration
{
    public function up(): void
    {
        foreach (Modules::DEFAULT_ROLES as $code => [, , , $grants]) {
            $roleId = DB::table('roles')->where('code', $code)->value('id');
            if (! $roleId || ! isset($grants['performance']) || DB::table('role_permissions')->where(['role_id' => $roleId, 'module' => 'performance'])->exists()) {
                continue;
            }
            $letters = $grants['performance'];
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'module' => 'performance',
                'can_create' => str_contains($letters, 'C'), 'can_read' => str_contains($letters, 'R'),
                'can_update' => str_contains($letters, 'U'), 'can_delete' => str_contains($letters, 'D'),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('module', 'performance')->delete();
    }
};
