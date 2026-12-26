<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a returned leave request said before the officer corrected it. One row per round, never changed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_request_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_request_id')->constrained('leave_requests')->noActionOnDelete();
            $table->unsignedInteger('round');
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('days', 5, 1);
            $table->string('reason', 1000)->nullable();
            $table->longText('annual_form')->nullable(); // encrypted, as on the request
            $table->foreignId('replaced_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('replaced_at', 3);
            $table->unique(['leave_request_id', 'round']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_request_versions');
    }
};
