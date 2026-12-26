<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sites can be deleted (kept under Deleted items). Only the Administrator role gets the permission. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dateTime('deleted_at', 3)->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
        });
        $role = DB::table('roles')->where('code', Modules::LOCKED_ROLE)->value('id');
        DB::table('role_permissions')->where(['role_id' => $role, 'module' => 'devices'])->update(['can_delete' => true]);
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('module', 'devices')->update(['can_delete' => false]);
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn(['deleted_at', 'deleted_by']));
    }
};
