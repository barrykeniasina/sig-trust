<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// HR disables or deletes a staff record on the People page. The hold keeps it that way: the
// registry file, Entra ID and group syncs do not change the status, link, re-add or remove a
// held record. Deleting is a soft delete (restored under Deleted items); the history stays.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('status_hold', 10)->nullable(); // disabled | deleted
            $table->string('status_hold_by', 100)->nullable();
            $table->dateTime('status_hold_at', 3)->nullable();
            $table->string('status_hold_reason', 500)->nullable();
            // Status before HR disabled the record, restored on "Enable".
            $table->string('status_before_hold', 50)->nullable();
            $table->index('status_hold');
        });
        DB::statement("ALTER TABLE employees ADD CONSTRAINT ck_employees_status_hold CHECK (status_hold IN ('disabled','deleted'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employees DROP CONSTRAINT ck_employees_status_hold');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropIndex(['status_hold']);
            $table->dropColumn(['status_hold', 'status_hold_by', 'status_hold_at', 'status_hold_reason', 'status_before_hold']);
        });
    }
};
