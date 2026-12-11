<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Role names: the full-access role (code super_admin) is now "Administrator", and the
 * organisation-level administrator (code admin) is "Ministry administrator". Codes and
 * permissions are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Names are unique: the limited role gives up "Administrator" first.
        foreach (['admin', 'super_admin'] as $code) {
            [$name, , $description] = Modules::DEFAULT_ROLES[$code];
            DB::table('roles')->where('code', $code)->update(['name' => $name, 'description' => $description]);
        }
        DB::table('users')->where('username', 'admin')->where('display_name', 'Super Administrator')->update(['display_name' => 'Administrator']);
    }

    public function down(): void
    {
        DB::table('roles')->where('code', 'super_admin')->update(['name' => 'Super administrator']);
        DB::table('roles')->where('code', 'admin')->update(['name' => 'Administrator']);
    }
};
