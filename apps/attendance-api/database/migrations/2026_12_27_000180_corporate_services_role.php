<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The Corporate Services officer: sees reports, staff and leave of their organisation, changes nothing. */
return new class extends Migration
{
    private const ROLE = 'corporate_services';

    public function up(): void
    {
        // On a new installation the roles migration has already created it from the defaults.
        if (DB::table('roles')->where('code', self::ROLE)->exists()) {
            return;
        }
        [$name, $scope, $description, $grants] = Modules::DEFAULT_ROLES[self::ROLE];
        $id = DB::table('roles')->insertGetId(['code' => self::ROLE, 'name' => $name, 'description' => $description, 'scope' => $scope, 'built_in' => true]);
        foreach ($grants as $module => $letters) {
            DB::table('role_permissions')->insert(['role_id' => $id, 'module' => $module,
                'can_create' => str_contains($letters, 'C'), 'can_read' => str_contains($letters, 'R'),
                'can_update' => str_contains($letters, 'U'), 'can_delete' => str_contains($letters, 'D')]);
        }
    }

    public function down(): void
    {
        $id = DB::table('roles')->where('code', self::ROLE)->value('id');
        if ($id && ! DB::table('users')->where('role', self::ROLE)->exists()) {
            DB::table('role_permissions')->where('role_id', $id)->delete();
            DB::table('roles')->where('id', $id)->delete();
        }
    }
};
