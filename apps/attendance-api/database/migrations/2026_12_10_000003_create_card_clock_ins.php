<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Clock-ins with a printed QR card from the kiosk tablet app (stage 3 of
// docs/qr-card-face-check-and-offline-kiosk.md). The tablet gives each one an ID and
// stores it before sending, so it may arrive late (offline) or twice (retries): the ID
// makes sending idempotent.
//  - outcome: recorded (an attendance event exists), duplicate (an event in the duplicate
//    window already covers it), refused (card not acceptable; nothing recorded).
//  - review: needs_review when the face check did not confirm a match (or the tablet clock
//    looked wrong); HR accepts or rejects. A rejected clock-in no longer counts.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_clock_ins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('terminal_id');
            $table->string('card_id', 12)->nullable();
            $table->string('employee_id', 50)->nullable();
            $table->string('event_type', 3);
            $table->dateTime('occurred_at', 3);
            $table->dateTime('received_at', 3);
            $table->boolean('recorded_offline')->default(false);
            $table->integer('clock_skew_seconds')->nullable();
            $table->string('outcome', 20); // recorded | duplicate | refused
            $table->string('refusal_reason', 50)->nullable();
            $table->string('face_result', 20); // not_checked | match | no_match | no_face
            $table->decimal('face_score', 6, 4)->nullable();
            $table->string('review', 20)->default('none'); // none | needs_review | accepted | rejected
            $table->string('reviewed_by', 150)->nullable();
            $table->dateTime('reviewed_at', 3)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->longText('photo')->nullable(); // encrypted JPEG
            $table->uuid('event_id')->nullable();
            $table->foreign('terminal_id')->references('id')->on('terminals')->noActionOnDelete();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->foreign('event_id')->references('id')->on('attendance_events')->noActionOnDelete();
            $table->index(['review', 'occurred_at']);
            $table->index('event_id');
        });
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_type CHECK (event_type IN ('IN','OUT'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_outcome CHECK (outcome IN ('recorded','duplicate','refused'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_face CHECK (face_result IN ('not_checked','match','no_match','no_face'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_review CHECK (review IN ('none','needs_review','accepted','rejected'))");

        DB::statement('ALTER TABLE attendance_events DROP CONSTRAINT ck_attendance_events_source');
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_source CHECK (source IN ('credential','manual','correction','card'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE attendance_events DROP CONSTRAINT ck_attendance_events_source');
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_source CHECK (source IN ('credential','manual','correction'))");
        Schema::dropIfExists('card_clock_ins');
    }
};
