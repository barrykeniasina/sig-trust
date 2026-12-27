<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve the old board audience and existing publishers' distribution rights.
        foreach (DB::table('roles')->whereNull('deleted_at')->pluck('id') as $role) {
            $permissions = DB::table('role_permissions')->where('role_id', $role);
            $publisher = (clone $permissions)->where('module', 'notices')->where('can_read', true)->where('can_update', true)->exists();
            foreach (['notice_board', 'notice_email'] as $module) {
                if (($module === 'notice_email' && ! $publisher) || (clone $permissions)->where('module', $module)->exists()) {
                    continue;
                }
                DB::table('role_permissions')->insert(['role_id' => $role, 'module' => $module,
                    'can_read' => $module === 'notice_board', 'can_update' => $module === 'notice_email',
                    'can_create' => false, 'can_delete' => false]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('module', ['notice_board', 'notice_email'])->delete();
    }
};
