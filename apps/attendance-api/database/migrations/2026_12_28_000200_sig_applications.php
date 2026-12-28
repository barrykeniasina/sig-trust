<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sig_applications', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 300)->nullable();
            $table->string('category', 80);
            $table->string('owner', 120);
            $table->string('url', 500);
            $table->string('icon', 30);
            $table->string('status', 20);
            $table->boolean('featured');
            $table->integer('display_order');
            $table->uuid('tenant_id')->nullable();
            $table->text('access_groups');
            $table->integer('revision')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sig_applications');
    }
};
