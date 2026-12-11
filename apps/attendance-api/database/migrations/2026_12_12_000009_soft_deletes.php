<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Soft delete: removing a public holiday, a payroll staff list, a custom role or a planned
 * schedule change now only marks the row (deleted_at, deleted_by), so it can be restored
 * (Administration → Deleted items). Everything else was already kept (people are marked
 * removed, accounts disabled, cards and leave cancelled, units made inactive). Photos are
 * the exception on purpose: a purged photo is gone for good.
 *
 * Unique names apply to rows that are not deleted only (filtered unique indexes), so a
 * deleted role's name or a deleted holiday's date can be used again. Role codes stay unique
 * for good: accounts reference them (foreign key), and a deleted role keeps its code.
 */
return new class extends Migration
{
    private const TABLES = ['roles', 'public_holidays', 'payroll_runs', 'shift_assignments'];

    /** table => [old unique index, new filtered index, columns] */
    private const UNIQUE = [
        ['roles', 'roles_name_unique', 'ux_roles_name_live', 'name'],
        ['public_holidays', 'public_holidays_holiday_date_province_unique', 'ux_public_holidays_live', 'holiday_date, province'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dateTime('deleted_at', 3)->nullable()->index();
                    $t->unsignedBigInteger('deleted_by')->nullable();
                });
            }
        }
        foreach (self::UNIQUE as [$table, $old, $new, $columns]) {
            DB::statement("IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = '$old' AND object_id = OBJECT_ID('$table'))
                DROP INDEX [$old] ON [$table]");
            DB::statement("IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = '$new' AND object_id = OBJECT_ID('$table'))
                CREATE UNIQUE INDEX [$new] ON [$table] ($columns) WHERE deleted_at IS NULL");
        }
    }

    public function down(): void
    {
        // Rows marked deleted are removed for real before the old indexes come back.
        DB::table('payroll_runs')->whereNotNull('deleted_at')->delete();
        DB::table('role_permissions')->whereIn('role_id', DB::table('roles')->whereNotNull('deleted_at')->select('id'))->delete();
        foreach (['roles', 'public_holidays', 'shift_assignments'] as $table) {
            DB::table($table)->whereNotNull('deleted_at')->delete();
        }
        foreach (self::UNIQUE as [$table, $old, $new, $columns]) {
            DB::statement("IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = '$new' AND object_id = OBJECT_ID('$table'))
                DROP INDEX [$new] ON [$table]");
            DB::statement("CREATE UNIQUE INDEX [$old] ON [$table] ($columns)");
        }
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['deleted_at']);
                $t->dropColumn(['deleted_at', 'deleted_by']);
            });
        }
    }
};
