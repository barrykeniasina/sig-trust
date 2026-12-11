<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Roles as data: each role has a scope (own | team | all) and Create/Read/Update/Delete
// per module (role_permissions). users.role refers to roles.code. The five built-in roles
// are created with the defaults in App\Support\Modules and can be changed by an administrator.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100)->unique();
            $table->string('description', 300)->nullable();
            $table->string('scope', 20);
            $table->boolean('built_in')->default(false);
        });
        DB::statement("ALTER TABLE roles ADD CONSTRAINT ck_roles_scope CHECK (scope IN ('own','team','organisation','all'))");

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('module', 40);
            $table->boolean('can_create')->default(false);
            $table->boolean('can_read')->default(false);
            $table->boolean('can_update')->default(false);
            $table->boolean('can_delete')->default(false);
            $table->unique(['role_id', 'module']);
        });

        foreach (Modules::DEFAULT_ROLES as $code => [$name, $scope, $description, $grants]) {
            $id = DB::table('roles')->insertGetId(['code' => $code, 'name' => $name, 'description' => $description, 'scope' => $scope, 'built_in' => true]);
            foreach ($grants as $module => $letters) {
                DB::table('role_permissions')->insert([
                    'role_id' => $id, 'module' => $module,
                    'can_create' => str_contains($letters, 'C'), 'can_read' => str_contains($letters, 'R'),
                    'can_update' => str_contains($letters, 'U'), 'can_delete' => str_contains($letters, 'D'),
                ]);
            }
        }

        Schema::table('users', function (Blueprint $table) {
            $table->foreign('role')->references('code')->on('roles')->noActionOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['role']));
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('roles');
    }
};
