<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Deleting an account (Organisation page, HR officers; 1.1.10) only marks it (deleted_at,
// deleted_by) and disables it: the audit trail keeps its name, and it can be restored under
// Deleted items. The Administrator role gets the new "delete accounts" permission.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('deleted_at', 3)->nullable()->index();
            $table->unsignedBigInteger('deleted_by')->nullable();
        });
        foreach (Modules::DEFAULT_ROLES as $code => [, , , $grants]) {
            if (! str_contains($grants['users'] ?? '', 'D')) {
                continue;
            }
            $roleId = DB::table('roles')->where('code', $code)->value('id');
            if ($roleId) {
                DB::table('role_permissions')->where(['role_id' => $roleId, 'module' => 'users'])->update(['can_delete' => true]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('module', 'users')->update(['can_delete' => false]);
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['deleted_at', 'deleted_by']);
        });
    }
};
