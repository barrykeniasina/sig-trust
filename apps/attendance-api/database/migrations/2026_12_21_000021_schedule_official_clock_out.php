<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Official clock-out (Schedules page, HR and administrators): when someone clocked in and did
// not clock out, the end of their schedule counts as their clock-out once the official hours are
// over. Their own later clock-out (after clocking in or signing in again) is used instead.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->boolean('auto_clock_out')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('auto_clock_out');
        });
    }
};
