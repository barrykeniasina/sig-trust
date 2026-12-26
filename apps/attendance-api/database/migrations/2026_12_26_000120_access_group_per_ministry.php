<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One access group per ministry, plus one for people who cover the whole of government (no unit).
 * The emergency administrator belongs to the application, not to a group.
 */
return new class extends Migration
{
    private const EMERGENCY = 'access.emergency_user_id';

    public function up(): void
    {
        Schema::table('application_access', function (Blueprint $table) {
            $table->foreignId('unit_id')->nullable()->constrained('departments')->noActionOnDelete();
        });
        Schema::table('access_checks', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_id')->nullable();
        });

        // The group already set up goes to the ministry whose staff groups are linked, if there is only one.
        if ($row = DB::table('application_access')->first()) {
            $roots = DB::table('reporting_groups')->pluck('unit_id')->map(function ($id) {
                for ($i = 0; $i < 20 && ($parent = DB::table('departments')->where('id', $id)->value('parent_id')); $i++) {
                    $id = $parent;
                }

                return (int) $id;
            })->unique();
            if ($roots->count() === 1) {
                DB::table('application_access')->where('id', $row->id)->update(['unit_id' => $roots->first()]);
            }
            if ($row->emergency_user_id) {
                DB::table('settings')->updateOrInsert(['key' => self::EMERGENCY], ['value' => (string) $row->emergency_user_id,
                    'updated_at' => now()->format('Y-m-d H:i:s.v')]);
            }
        }
        Schema::table('application_access', function (Blueprint $table) {
            $table->dropConstrainedForeignId('emergency_user_id');
            $table->unique('unit_id'); // SQL Server counts "no unit" as one value, so there is one whole-of-government group
            $table->unique(['tenant_id', 'group_id']);
        });
    }

    public function down(): void
    {
        Schema::table('application_access', function (Blueprint $table) {
            $table->dropUnique(['unit_id']);
            $table->dropUnique(['tenant_id', 'group_id']);
            $table->foreignId('emergency_user_id')->nullable()->constrained('users')->noActionOnDelete();
        });
        if ($user = DB::table('settings')->where('key', self::EMERGENCY)->value('value')) {
            DB::table('application_access')->update(['emergency_user_id' => (int) $user]);
        }
        DB::table('settings')->where('key', self::EMERGENCY)->delete();
        Schema::table('application_access', fn (Blueprint $table) => $table->dropConstrainedForeignId('unit_id'));
        Schema::table('access_checks', fn (Blueprint $table) => $table->dropColumn('unit_id'));
    }
};
