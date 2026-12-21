<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlook_report_days', function (Blueprint $table) {
            $table->string('employee_id', 50);
            $table->date('activity_date');
            $table->char('mailbox_key', 64);
            $table->text('activities');
            $table->dateTime('synced_at');
            $table->primary(['employee_id', 'activity_date']);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlook_report_days');
    }
};
