<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Entra ID groups attached to units of the organisation tree (Organisation page). The directory
// sync reads only these groups: each HR officer manages the groups of their own ministry,
// division or unit. With no group attached, the sync works as before (ENTRA_SYNC_GROUP_ID or
// the whole tenant).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entra_unit_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('group_id', 36)->unique(); // the group's Object ID in Entra ID
            $table->string('display_name', 256);
            // Members with no record here: skip (default), or add them as staff of the unit.
            $table->boolean('add_members')->default(false);
            // Where matched members are placed: never | unplaced (only people in no unit) |
            // within (anyone outside this unit and the units below it is moved into it).
            $table->string('placement', 10)->default('unplaced');
            // Supervisors from the members' Entra ID managers.
            $table->boolean('follow_managers')->default(true);
            $table->boolean('active')->default(true);
            $table->string('created_by', 100);
            $table->dateTime('last_synced_at', 3)->nullable();
            $table->string('last_counts', 1000)->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->foreign('department_id')->references('id')->on('departments')->noActionOnDelete();
            $table->index('department_id');
        });
        DB::statement("ALTER TABLE entra_unit_groups ADD CONSTRAINT ck_entra_unit_groups_placement CHECK (placement IN ('never','unplaced','within'))");

        Schema::table('employees', function (Blueprint $table) {
            // The attached group that last placed or added the person (null: not from a group).
            $table->unsignedBigInteger('entra_unit_group_id')->nullable();
            $table->index('entra_unit_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropIndex(['entra_unit_group_id']);
            $table->dropColumn('entra_unit_group_id');
        });
        Schema::dropIfExists('entra_unit_groups');
    }
};
