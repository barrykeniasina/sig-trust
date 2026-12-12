<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each person was added to the system (employees.created_at, UTC). The year summary
 * for a Director / PS counts working days only from that day: someone added in December
 * is not "absent" since January. Existing people get the earliest of their first audit
 * entry (employee.created, sync, placement, ...) and their first clock-in; people with
 * neither stay null and count from the start of the year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dateTime('created_at', 3)->nullable();
        });
        DB::statement("UPDATE e SET created_at = x.first_at FROM employees e JOIN (
            SELECT SUBSTRING(object_ref, 10, 50) AS employee_id, MIN(occurred_at) AS first_at
            FROM audit_events WHERE object_ref LIKE 'employee:%' GROUP BY SUBSTRING(object_ref, 10, 50)
        ) x ON x.employee_id = e.employee_id");
        DB::statement('UPDATE e SET created_at = x.first_at FROM employees e JOIN (
            SELECT employee_id, MIN(occurred_at) AS first_at FROM attendance_events GROUP BY employee_id
        ) x ON x.employee_id = e.employee_id WHERE e.created_at IS NULL OR x.first_at < e.created_at');
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('created_at'));
    }
};
