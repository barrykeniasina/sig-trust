<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a person's supervisor comes from: 'entra' (their manager in Microsoft Entra ID,
 * kept up to date by the sync) or 'manual' (chosen by HR, which the sync leaves alone).
 * Supervisors chosen before this change were chosen by HR, so they are kept as 'manual'.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'supervisor_source')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->string('supervisor_source', 10)->nullable();
            });
        }
        DB::statement("IF OBJECT_ID('ck_employees_supervisor_source') IS NULL
            ALTER TABLE employees ADD CONSTRAINT ck_employees_supervisor_source CHECK (supervisor_source IN ('entra', 'manual'))");
        DB::table('employees')->whereNotNull('supervisor_id')->whereNull('supervisor_source')->update(['supervisor_source' => 'manual']);
    }

    public function down(): void
    {
        DB::statement("IF OBJECT_ID('ck_employees_supervisor_source') IS NOT NULL
            ALTER TABLE employees DROP CONSTRAINT ck_employees_supervisor_source");
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('supervisor_source');
        });
    }
};
