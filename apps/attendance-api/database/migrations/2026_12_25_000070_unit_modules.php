<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modules switched on per ministry, division or unit (the nearest setting above a unit wins;
 * none means off), and permissions for reporting lines and the employee directory in place of
 * the user ID lists in the server settings.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['reporting_lines', 'directory'];

    public function up(): void
    {
        Schema::create('unit_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->string('module', 30);
            $table->unique(['unit_id', 'module']);
            $table->boolean('enabled');
            $table->string('reference', 80);
            $table->foreignId('changed_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('changed_at', 3);
        });
        Schema::table('directory_group_approvals', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->string('approval_reference', 80)->nullable();
            $table->dateTime('approved_at', 3)->nullable();
        });

        // Units already approved for the directory keep it. Every other unit starts switched off.
        foreach (DB::table('directory_group_approvals')->distinct()->pluck('unit_id') as $unit) {
            DB::table('unit_modules')->insert(['unit_id' => $unit, 'module' => 'directory', 'enabled' => true,
                'reference' => 'Existing pilot', 'changed_at' => now()->format('Y-m-d H:i:s.v')]);
        }

        foreach (Modules::DEFAULT_ROLES as $code => [, , , $grants]) {
            $role = DB::table('roles')->where('code', $code)->value('id');
            foreach (self::PERMISSIONS as $module) {
                if (! $role || ! isset($grants[$module])
                    || DB::table('role_permissions')->where(['role_id' => $role, 'module' => $module])->exists()) {
                    continue;
                }
                DB::table('role_permissions')->insert([
                    'role_id' => $role, 'module' => $module,
                    'can_create' => str_contains($grants[$module], 'C'), 'can_read' => str_contains($grants[$module], 'R'),
                    'can_update' => str_contains($grants[$module], 'U'), 'can_delete' => str_contains($grants[$module], 'D'),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('module', self::PERMISSIONS)->delete();
        Schema::table('directory_group_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approval_reference', 'approved_at']);
        });
        Schema::dropIfExists('unit_modules');
    }
};
