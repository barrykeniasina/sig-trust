<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A rejected photo check can be reopened (the rejection was a mistake). It goes back to
// "needs review" and counts again until decided; a different reviewer must decide it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_clock_ins', function (Blueprint $table) {
            $table->string('rejected_by', 150)->nullable(); // who rejected it before it was reopened
            $table->string('reopened_by', 150)->nullable();
            $table->dateTime('reopened_at', 3)->nullable();
            $table->string('reopen_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('card_clock_ins', function (Blueprint $table) {
            $table->dropColumn(['rejected_by', 'reopened_by', 'reopened_at', 'reopen_note']);
        });
    }
};
