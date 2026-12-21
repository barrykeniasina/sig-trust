<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outlook notices (scheduled automatic replies and eligible all-day events) and their links to
 * leave requests. Digests only: no Graph identifiers, subjects or reply text. Review state is
 * kept apart from approval state, which stays on leave_requests and leave_records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlook_notices', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->char('mailbox_key', 64);
            $table->char('series_key', 64)->unique();
            $table->char('occurrence_key', 64);
            $table->string('source', 20); // automatic_reply | calendar
            $table->string('kind', 20);
            $table->boolean('all_day');
            $table->dateTime('starts_at'); // Solomon Islands time
            $table->dateTime('ends_at'); // exclusive
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('gone_at')->nullable();
            $table->dateTime('changed_at')->nullable();
            $table->unsignedBigInteger('change_reviewed_by')->nullable();
            $table->dateTime('change_reviewed_at')->nullable();
            $table->string('classification', 10)->nullable(); // neither
            $table->string('officer_note', 500)->nullable();
            $table->unsignedBigInteger('classified_by')->nullable();
            $table->dateTime('classified_at')->nullable();
            $table->dateTime('dismissed_at')->nullable();
            $table->unsignedBigInteger('clarification_by')->nullable();
            $table->dateTime('clarification_at')->nullable();
            $table->string('clarification_note', 500)->nullable();
            $table->dateTime('clarification_resolved_at')->nullable();
            $table->string('clarification_outcome', 20)->nullable();
            $table->index(['employee_id', 'ends_at']);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
        });

        Schema::create('outlook_notice_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained('outlook_notices')->noActionOnDelete();
            $table->foreignId('leave_request_id')->constrained('leave_requests')->noActionOnDelete();
            $table->unsignedBigInteger('linked_by');
            $table->dateTime('linked_at');
            $table->unique(['notice_id', 'leave_request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlook_notice_links');
        Schema::dropIfExists('outlook_notices');
    }
};
