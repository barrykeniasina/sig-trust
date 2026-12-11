<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// HR and administrators work within their organisation (the ministry, division or unit
// assigned to their account, and everything below it). A super administrator sees
// everything, keeps the system-wide settings and assigns HR and administrators.
// - roles.scope gains "organisation";
// - built-in roles are brought to the current defaults (Modules::DEFAULT_ROLES), and the
//   super administrator role is added;
// - administrator accounts with no unit become super administrators (they could see
//   nothing otherwise);
// - each payroll run belongs to the organisation of the person who uploaded it.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("IF OBJECT_ID('ck_roles_scope', 'C') IS NOT NULL ALTER TABLE roles DROP CONSTRAINT ck_roles_scope");
        DB::statement('ALTER TABLE roles ALTER COLUMN scope nvarchar(20) NOT NULL');
        DB::statement("ALTER TABLE roles ADD CONSTRAINT ck_roles_scope CHECK (scope IN ('own','team','organisation','all'))");

        foreach (Modules::DEFAULT_ROLES as $code => [$name, $scope, $description, $grants]) {
            $id = DB::table('roles')->where('code', $code)->value('id');
            if ($id) {
                DB::table('roles')->where('id', $id)->update(['name' => $name, 'description' => $description, 'scope' => $scope, 'built_in' => true]);
                DB::table('role_permissions')->where('role_id', $id)->delete();
            } else {
                $id = DB::table('roles')->insertGetId(['code' => $code, 'name' => $name, 'description' => $description, 'scope' => $scope, 'built_in' => true]);
            }
            foreach ($grants as $module => $letters) {
                DB::table('role_permissions')->insert([
                    'role_id' => $id, 'module' => $module,
                    'can_create' => str_contains($letters, 'C'), 'can_read' => str_contains($letters, 'R'),
                    'can_update' => str_contains($letters, 'U'), 'can_delete' => str_contains($letters, 'D'),
                ]);
            }
        }

        $promoted = DB::table('users')->where('role', 'admin')->whereNull('department_id')->pluck('id');
        DB::table('users')->whereIn('id', $promoted->all() ?: [0])->update(['role' => Modules::LOCKED_ROLE]);
        // New permissions apply from the next sign-in.
        DB::table('sessions')->whereIn('user_id', $promoted->all() ?: [0])->delete();

        Schema::table('payroll_runs', function (Blueprint $table) {
            // null: uploaded by someone who sees everyone.
            $table->foreignId('department_id')->nullable()->constrained('departments')->noActionOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', fn (Blueprint $table) => $table->dropConstrainedForeignId('department_id'));
        DB::table('users')->where('role', Modules::LOCKED_ROLE)->update(['role' => 'admin']);
        $id = DB::table('roles')->where('code', Modules::LOCKED_ROLE)->value('id');
        DB::table('role_permissions')->where('role_id', $id)->delete();
        DB::table('roles')->where('id', $id)->delete();
        DB::table('roles')->where('scope', 'organisation')->update(['scope' => 'all']);
        DB::statement('ALTER TABLE roles DROP CONSTRAINT ck_roles_scope');
        DB::statement("ALTER TABLE roles ADD CONSTRAINT ck_roles_scope CHECK (scope IN ('own','team','all'))");
    }
};
