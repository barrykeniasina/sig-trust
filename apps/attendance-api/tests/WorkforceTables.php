<?php

namespace Tests;

use App\Support\Modules;
use Illuminate\Support\Facades\DB;

/** Roles and module switches for tests that build their own small SQLite schema. */
trait WorkforceTables
{
    /** The Administrator role, then the real migration: it adds the permissions and switches on approved units. */
    private function permissions(): void
    {
        DB::statement('CREATE TABLE roles(id INTEGER PRIMARY KEY, code TEXT, name TEXT, scope TEXT, description TEXT, built_in INTEGER, deleted_at TEXT)');
        DB::statement('CREATE TABLE role_permissions(id INTEGER PRIMARY KEY, role_id INTEGER, module TEXT, can_create INTEGER,
            can_read INTEGER, can_update INTEGER, can_delete INTEGER)');
        DB::statement('CREATE TABLE acting_supervisors(id INTEGER PRIMARY KEY, supervisor_user_id INTEGER, acting_user_id INTEGER,
            starts_on TEXT, ends_on TEXT, cancelled_at TEXT)');
        DB::table('roles')->insert(['code' => Modules::LOCKED_ROLE, 'name' => 'Administrator', 'scope' => 'all']);
        (require database_path('migrations/2026_12_25_000070_unit_modules.php'))->up();
    }

    private function role(string $code, string $scope, array $grants): void
    {
        $id = DB::table('roles')->insertGetId(['code' => $code, 'name' => $code, 'scope' => $scope]);
        foreach ($grants as $module => $letters) {
            DB::table('role_permissions')->insert(['role_id' => $id, 'module' => $module] + array_combine(
                ['can_create', 'can_read', 'can_update', 'can_delete'], array_map(fn ($l) => str_contains($letters, $l), ['C', 'R', 'U', 'D'])));
        }
    }

    private function moduleOn(int $unit, string $module = 'directory'): void
    {
        DB::table('unit_modules')->insert(['unit_id' => $unit, 'module' => $module, 'enabled' => true,
            'reference' => 'TEST', 'changed_at' => now()]);
    }
}
