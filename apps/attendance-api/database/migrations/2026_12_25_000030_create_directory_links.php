<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reconciliation must not grant sign-in through users.entra_object_id.
        Schema::create('directory_links', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 36);
            $table->string('object_id', 36);
            $table->unique(['tenant_id', 'object_id']);
            $table->string('employee_id', 50)->unique();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->noActionOnDelete();
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->string('approval_reference', 80);
            $table->dateTime('created_at', 3);
        });
        DB::statement('CREATE UNIQUE INDEX ux_directory_user ON directory_links(user_id) WHERE user_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_links');
    }
};
