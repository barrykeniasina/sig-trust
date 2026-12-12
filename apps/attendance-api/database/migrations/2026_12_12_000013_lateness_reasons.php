<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lateness reasons: the same workflow as absence reasons, for a day the person clocked in
 * after the start time plus grace (flag "late"). kind = absence | late. A late reason covers
 * one day; an accepted one marks the day "late (reason accepted)" instead of needing review.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE absence_reasons ADD kind nvarchar(10) NOT NULL CONSTRAINT df_absence_kind DEFAULT 'absence'");
        DB::statement("ALTER TABLE absence_reasons ADD CONSTRAINT ck_absence_kind CHECK (kind IN ('absence','late'))");
        DB::statement("ALTER TABLE absence_reasons ADD CONSTRAINT ck_absence_late_one_day CHECK (kind <> 'late' OR start_date = end_date)");
        DB::statement('CREATE INDEX absence_reasons_kind_index ON absence_reasons (employee_id, kind, start_date)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX absence_reasons_kind_index ON absence_reasons');
        DB::statement('ALTER TABLE absence_reasons DROP CONSTRAINT ck_absence_late_one_day');
        DB::statement('ALTER TABLE absence_reasons DROP CONSTRAINT ck_absence_kind');
        DB::statement('ALTER TABLE absence_reasons DROP CONSTRAINT df_absence_kind');
        DB::statement('ALTER TABLE absence_reasons DROP COLUMN kind');
    }
};
