<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Attendance data model (implementation plan section 8). All times are UTC
// datetime2; display converts to Pacific/Guadalcanal. Raw presentations, private
// keys and biometric data are never stored here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->string('employee_id', 50)->primary();
            $table->string('hr_reference', 50)->unique();
            $table->string('display_name', 200);
            $table->foreignId('department_id')->nullable()->constrained('departments')->noActionOnDelete();
            $table->string('employment_status', 20);
            $table->dateTime('updated_at', 3);
        });

        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200)->unique();
            $table->string('time_zone', 64);
            $table->boolean('active')->default(true);
        });

        Schema::create('terminals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('site_id')->constrained('sites')->noActionOnDelete();
            $table->string('name', 200);
            // SHA-256 of the provisioned device token; the token itself is shown once.
            $table->char('token_hash', 64)->unique();
            $table->string('status', 20)->default('active'); // active | disabled
            $table->dateTime('last_seen_at', 3)->nullable();
            $table->dateTime('created_at', 3);
        });

        Schema::create('credential_references', function (Blueprint $table) {
            // Digest of the issuer-signed credential (not the credential itself).
            $table->char('credential_ref', 64)->primary();
            $table->string('employee_id', 50)->index();
            $table->string('issuer_id', 300);
            $table->string('status', 20)->default('seen');
            $table->dateTime('expiry_at', 3)->nullable();
            $table->dateTime('first_seen_at', 3);
            $table->dateTime('last_seen_at', 3);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
        });

        Schema::create('verification_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('terminal_id');
            $table->string('action', 3); // IN | OUT
            $table->char('nonce_hash', 64);
            $table->string('verifier_request_id', 100)->nullable();
            $table->string('verifier_transaction_id', 100)->nullable();
            // pending | completed | failed | expired
            $table->string('state', 20)->default('pending');
            $table->string('failure_code', 50)->nullable();
            $table->uuid('event_id')->nullable();
            $table->boolean('duplicate')->default(false);
            $table->dateTime('created_at', 3);
            $table->dateTime('expires_at', 3);
            $table->dateTime('consumed_at', 3)->nullable();
            $table->foreign('terminal_id')->references('id')->on('terminals')->noActionOnDelete();
            $table->index(['terminal_id', 'created_at']);
        });
        DB::statement("ALTER TABLE verification_sessions ADD CONSTRAINT ck_verification_sessions_action CHECK (action IN ('IN','OUT'))");
        DB::statement("ALTER TABLE verification_sessions ADD CONSTRAINT ck_verification_sessions_state CHECK (state IN ('pending','completed','failed','expired'))");

        Schema::create('verification_results', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('session_id')->unique();
            $table->string('employee_id', 50)->nullable();
            $table->dateTime('verified_at', 3);
            $table->string('policy_version', 50);
            $table->string('outcome', 20); // accepted | rejected
            $table->string('failure_code', 50)->nullable();
            $table->char('credential_ref', 64)->nullable();
            $table->foreign('session_id')->references('id')->on('verification_sessions')->noActionOnDelete();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
        });

        Schema::create('attendance_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Null only for manual entries and approved corrections (separate source).
            $table->uuid('verification_id')->nullable();
            $table->string('employee_id', 50);
            $table->foreignId('site_id')->constrained('sites')->noActionOnDelete();
            $table->uuid('terminal_id')->nullable();
            $table->string('event_type', 3); // IN | OUT
            $table->dateTime('occurred_at', 3);
            $table->string('source', 20); // credential | manual | correction
            $table->foreignId('created_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->string('note', 500)->nullable();
            $table->dateTime('recorded_at', 3);
            $table->foreign('verification_id')->references('id')->on('verification_results')->noActionOnDelete();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->foreign('terminal_id')->references('id')->on('terminals')->noActionOnDelete();
            $table->index(['employee_id', 'occurred_at']);
            $table->index(['site_id', 'occurred_at']);
        });
        // One event per verification. SQL Server unique constraints treat NULLs as
        // equal, so use a filtered unique index.
        DB::statement('CREATE UNIQUE INDEX ux_attendance_events_verification ON attendance_events (verification_id) WHERE verification_id IS NOT NULL');
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_type CHECK (event_type IN ('IN','OUT'))");
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_source CHECK (source IN ('credential','manual','correction'))");
        DB::statement("ALTER TABLE attendance_events ADD CONSTRAINT ck_attendance_events_credential CHECK (source <> 'credential' OR verification_id IS NOT NULL)");

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->time('start_local');
            $table->time('end_local');
            $table->unsignedSmallInteger('grace_minutes')->default(10);
            $table->boolean('is_default')->default(false);
        });

        Schema::create('shift_assignments', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->foreignId('shift_id')->constrained('shifts')->noActionOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
        });

        Schema::create('leave_and_duty', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('category', 30); // annual | sick | official_duty | remote | other
            $table->string('approval_reference', 100);
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->index(['employee_id', 'start_date']);
        });

        Schema::create('correction_requests', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            // add: missing punch | void: wrong event | replace: void + add
            $table->string('kind', 10);
            $table->uuid('original_event_id')->nullable();
            $table->string('proposed_event_type', 3)->nullable();
            $table->dateTime('proposed_occurred_at', 3)->nullable();
            $table->string('reason', 1000);
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->foreignId('requested_by')->constrained('users')->noActionOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('decided_at', 3)->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->uuid('resulting_event_id')->nullable();
            $table->dateTime('created_at', 3);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->foreign('original_event_id')->references('id')->on('attendance_events')->noActionOnDelete();
            $table->index(['status', 'created_at']);
        });

        // Adjustments are separate records: an approved correction voids an event
        // without changing or deleting it (ATT-08).
        Schema::create('attendance_event_voids', function (Blueprint $table) {
            $table->uuid('event_id')->primary();
            $table->foreignId('correction_request_id')->constrained('correction_requests')->noActionOnDelete();
            $table->dateTime('voided_at', 3);
            $table->foreign('event_id')->references('id')->on('attendance_events')->noActionOnDelete();
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('actor', 150);
            $table->string('action', 80);
            $table->string('object_ref', 150)->nullable();
            $table->dateTime('occurred_at', 3)->index();
            $table->string('correlation_id', 64)->nullable();
            // Redacted metadata only: no claims, tokens or presentations.
            $table->text('metadata')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['audit_events', 'attendance_event_voids', 'correction_requests', 'leave_and_duty',
            'shift_assignments', 'shifts', 'attendance_events', 'verification_results',
            'verification_sessions', 'credential_references', 'terminals', 'sites', 'employees'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
