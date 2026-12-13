<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Outlook calendar event made for approved leave: which mailbox, the Graph event id, and
 * the state (created, removed, failed, skipped: no Microsoft 365 mailbox known).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_and_duty', function (Blueprint $table) {
            $table->string('outlook_mailbox', 200)->nullable();
            $table->string('outlook_event_id', 400)->nullable();
            $table->string('outlook_status', 12)->nullable();
            $table->string('outlook_error', 300)->nullable();
            $table->dateTime('outlook_synced_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leave_and_duty', fn (Blueprint $table) => $table->dropColumn(['outlook_mailbox', 'outlook_event_id', 'outlook_status', 'outlook_error', 'outlook_synced_at']));
    }
};
