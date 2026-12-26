<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('mail_status', 12)->nullable();
            $table->string('mail_to', 320)->nullable();
            $table->string('mail_error', 100)->nullable();
            $table->dateTime('mail_at', 3)->nullable();
            $table->longText('mail_preview')->nullable();
            $table->index(['mail_status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['mail_status', 'id']);
            $table->dropColumn(['mail_status', 'mail_to', 'mail_error', 'mail_at', 'mail_preview']);
        });
    }
};
