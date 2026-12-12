<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In-app notifications (the bell): something waits for this user's decision, or a decision
 * was made on something they submitted. group_key folds repeated unread notices of the
 * same kind into one with a count (photo checks from kiosks, for example).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->noActionOnDelete();
            $table->string('kind', 40);
            $table->string('title', 200);
            $table->string('body', 500)->nullable();
            $table->string('link', 200)->nullable();
            $table->string('group_key', 80)->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->dateTime('created_at', 3);
            $table->dateTime('read_at', 3)->nullable();
            $table->index(['user_id', 'read_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
