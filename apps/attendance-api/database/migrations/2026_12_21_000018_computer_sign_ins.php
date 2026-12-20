<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Windows sign-ins from the Entra ID sign-in log, on the office network only: a secondary
// clock-in and clock-out on days without a kiosk record (DailySummaryService). Only what the
// day needs is kept: no IP address, no location, no sign-ins from outside the office network.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('computer_sign_ins', function (Blueprint $table) {
            $table->id();
            $table->string('graph_id', 64)->unique(); // the sign-in's ID in Entra ID: read twice, stored once
            $table->string('employee_id', 50);
            $table->dateTime('occurred_at', 3);
            $table->string('app', 100);
            $table->string('device', 150)->nullable();
            $table->dateTime('recorded_at', 3);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->index(['employee_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('computer_sign_ins');
    }
};
