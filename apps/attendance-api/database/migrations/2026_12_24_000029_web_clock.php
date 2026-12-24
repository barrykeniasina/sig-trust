<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Web clock-in and clock-out with a photo (1.1.25, docs/web-clock-and-location.md, phase A).
// Attendance events get the source "web". A web clock-in is kept like a kiosk card clock-in, in
// card_clock_ins with channel "web" (no terminal): the same photo check and Card reviews. It also
// records the network type (onsite, remote, unknown), the head-turn prompt and its result, and
// the second (turned) photo. Photos are cleared after 90 days. clock_out_reminders: one reminder
// to clock out per person and work day. (000024 was kept for an earlier draft; it is not used.)
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE attendance_events DROP CONSTRAINT ck_attendance_events_source');
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_source CHECK (source IN ('credential','manual','correction','card','web'))");

        // A web clock-in has no terminal.
        Schema::table('card_clock_ins', fn (Blueprint $t) => $t->dropForeign(['terminal_id']));
        DB::statement('ALTER TABLE card_clock_ins ALTER COLUMN terminal_id uniqueidentifier NULL');
        Schema::table('card_clock_ins', function (Blueprint $table) {
            $table->foreign('terminal_id')->references('id')->on('terminals')->noActionOnDelete();
            $table->string('channel', 10)->default('kiosk');
            $table->string('network_type', 10)->nullable();
            $table->string('client_address', 45)->nullable();
            $table->string('prompt', 10)->nullable();
            $table->string('prompt_result', 20)->nullable();
            $table->longText('turn_photo')->nullable(); // encrypted JPEG
            $table->dateTime('photo_deleted_at', 3)->nullable();
        });
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_channel CHECK (channel IN ('kiosk','web'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_network CHECK (network_type IS NULL OR network_type IN ('onsite','remote','unknown'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_prompt CHECK (prompt IS NULL OR prompt IN ('left','right'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_prompt_result CHECK (prompt_result IS NULL OR prompt_result IN ('passed','failed','no_face','not_checked'))");
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_terminal CHECK (channel = 'web' OR terminal_id IS NOT NULL)");

        Schema::create('clock_out_reminders', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->date('work_date');
            $table->dateTime('sent_at', 3);
            $table->unique(['employee_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clock_out_reminders');
        foreach (['ck_card_clock_channel', 'ck_card_clock_network', 'ck_card_clock_prompt', 'ck_card_clock_prompt_result', 'ck_card_clock_terminal'] as $c) {
            DB::statement("ALTER TABLE card_clock_ins DROP CONSTRAINT $c");
        }
        // Web clock-ins have no terminal: their review rows go; the events stay, as manual entries.
        DB::table('card_clock_ins')->where('channel', 'web')->delete();
        Schema::table('card_clock_ins', function (Blueprint $table) {
            $table->dropColumn(['channel', 'network_type', 'client_address', 'prompt', 'prompt_result', 'turn_photo', 'photo_deleted_at']);
            $table->dropForeign(['terminal_id']);
        });
        DB::statement('ALTER TABLE card_clock_ins ALTER COLUMN terminal_id uniqueidentifier NOT NULL');
        Schema::table('card_clock_ins', fn (Blueprint $t) => $t->foreign('terminal_id')->references('id')->on('terminals')->noActionOnDelete());
        DB::table('attendance_events')->where('source', 'web')->update(['source' => 'manual']);
        DB::statement('ALTER TABLE attendance_events DROP CONSTRAINT ck_attendance_events_source');
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_source CHECK (source IN ('credential','manual','correction','card'))");
    }
};
