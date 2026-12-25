<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reporting_groups', function (Blueprint $table) {
            $table->id();
            $table->string('tenant', 36);
            $table->string('group_id', 36);
            $table->unique(['tenant', 'group_id']);
            $table->string('name', 256);
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reporting_groups');
    }
};
