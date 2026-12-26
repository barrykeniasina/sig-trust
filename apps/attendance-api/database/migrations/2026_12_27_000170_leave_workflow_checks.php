<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Check mode (ATTENDANCE_LEAVE_WORKFLOW=check): who the published workflow would have asked for each request. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_workflow_checks', function (Blueprint $table) {
            $table->foreignId('leave_request_id')->primary()->constrained('leave_requests')->cascadeOnDelete();
            $table->foreignId('route_id')->constrained('approval_routes')->noActionOnDelete();
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->text('plan'); // steps, with the names on that day
            $table->boolean('unresolved'); // a step nobody could take
            $table->dateTime('created_at', 3)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_workflow_checks');
    }
};
