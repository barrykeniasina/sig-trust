<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Payroll headcount check: HR uploads the list of people paid for a pay period; each line
// is compared with the staff records and with attendance in that period. Only the
// employee number, name and unit are kept from the file; pay amounts are never stored.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->string('label', 100);
            $table->date('period_from');
            $table->date('period_to');
            $table->string('file_name', 200)->nullable();
            $table->char('file_sha256', 64);
            $table->unsignedInteger('line_count');
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
            $table->index(['period_from', 'period_to']);
        });

        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->string('employee_number', 50);
            $table->string('name', 200)->nullable();
            $table->string('unit', 200)->nullable();
            // Outcome recorded by HR: explained (no problem) | investigate (referred on).
            $table->string('review_status', 20)->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('reviewed_at', 3)->nullable();
            $table->index(['payroll_run_id', 'employee_number']);
        });
        DB::statement("ALTER TABLE payroll_lines ADD CONSTRAINT ck_payroll_lines_review CHECK (review_status IS NULL OR review_status IN ('explained','investigate'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_lines');
        Schema::dropIfExists('payroll_runs');
    }
};
