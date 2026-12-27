<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notice_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained('workforce_notices');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('destination_key', 64);
            $table->string('mode', 12);
            $table->boolean('attach_pdf');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('updated_at');
            $table->unique(['notice_id', 'destination_key']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_deliveries');
    }
};
