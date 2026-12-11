<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Organisation structure and work schedules.
// - departments become organisation units in a tree (ministry > division > unit), each
//   with an optional province (for provincial holidays) and a default work schedule.
// - employees get a position title and a supervisor (another employee).
// - shifts become work schedules: working days, an unpaid break, and overnight hours
//   (end before start).
// - public holidays: national (province null) or for one province.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->string('code', 20)->nullable();
            $table->string('kind', 20)->default('unit');
            $table->string('province', 40)->nullable();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->noActionOnDelete();
            $table->boolean('active')->default(true);
        });
        DB::statement("ALTER TABLE departments ADD CONSTRAINT ck_departments_kind CHECK (kind IN ('ministry','division','unit'))");
        DB::statement('CREATE UNIQUE INDEX ux_departments_code ON departments (code) WHERE code IS NOT NULL');

        Schema::table('employees', function (Blueprint $table) {
            $table->string('position_title', 200)->nullable();
            $table->string('supervisor_id', 50)->nullable()->index();
            $table->foreign('supervisor_id')->references('employee_id')->on('employees')->noActionOnDelete();
        });
        DB::statement('ALTER TABLE employees ADD CONSTRAINT ck_employees_not_own_supervisor CHECK (supervisor_id IS NULL OR supervisor_id <> employee_id)');

        Schema::table('shifts', function (Blueprint $table) {
            // ISO weekdays, Monday = 1 ... Sunday = 7, comma separated.
            $table->string('work_days', 13)->default('1,2,3,4,5');
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->boolean('active')->default(true);
        });

        Schema::table('shift_assignments', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3)->nullable();
            $table->index(['employee_id', 'effective_from']);
        });

        Schema::create('public_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('holiday_date');
            $table->string('name', 150);
            // null = national holiday; otherwise only staff in units in this province.
            $table->string('province', 40)->nullable();
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
            // SQL Server treats NULLs as equal here: one national holiday per date.
            $table->unique(['holiday_date', 'province']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_holidays');
        Schema::table('shift_assignments', function (Blueprint $table) {
            $table->dropIndex(['employee_id', 'effective_from']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('created_at');
        });
        Schema::table('shifts', fn (Blueprint $table) => $table->dropColumn(['work_days', 'break_minutes', 'active']));
        DB::statement('ALTER TABLE employees DROP CONSTRAINT ck_employees_not_own_supervisor');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['supervisor_id']);
            $table->dropIndex(['supervisor_id']);
            $table->dropColumn(['position_title', 'supervisor_id']);
        });
        DB::statement('DROP INDEX ux_departments_code ON departments');
        DB::statement('ALTER TABLE departments DROP CONSTRAINT ck_departments_kind');
        Schema::table('departments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shift_id');
            $table->dropColumn(['code', 'kind', 'province', 'active']);
        });
    }
};
