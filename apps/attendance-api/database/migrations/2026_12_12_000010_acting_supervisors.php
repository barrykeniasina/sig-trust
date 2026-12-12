<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Acting supervisors: while a supervisor is away (starts_on to ends_on, both included), a
 * stand-in sees the supervisor's team and does the supervisor's work for it: reports,
 * corrections and photo checks, leave approvals. Cancelling only marks the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acting_supervisors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supervisor_user_id')->constrained('users')->noActionOnDelete();
            $table->foreignId('acting_user_id')->constrained('users')->noActionOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('cancelled_at', 3)->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->index(['acting_user_id', 'starts_on', 'ends_on']);
            $table->index(['supervisor_user_id', 'starts_on', 'ends_on']);
        });
        DB::statement('ALTER TABLE acting_supervisors ADD CONSTRAINT ck_acting_dates CHECK (ends_on >= starts_on)');
        DB::statement('ALTER TABLE acting_supervisors ADD CONSTRAINT ck_acting_not_self CHECK (acting_user_id <> supervisor_user_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('acting_supervisors');
    }
};
