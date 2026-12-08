<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Portal accounts and HTTP sessions. Development sign-in only: UAT replaces the
// password with the approved OIDC provider (Entra ID) and MFA for administrators.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200)->unique();
            $table->foreignId('parent_id')->nullable()->constrained('departments')->noActionOnDelete();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username', 100)->unique();
            $table->string('display_name', 200);
            $table->string('password');
            // officer | supervisor | hr | admin | auditor
            $table->string('role', 20);
            // Link to the officer's employee record (own attendance, corrections).
            $table->string('employee_id', 50)->nullable();
            // Supervisor scope: the department whose attendance they review.
            $table->foreignId('department_id')->nullable()->constrained('departments')->noActionOnDelete();
            $table->boolean('active')->default(true);
            $table->dateTime('created_at', 3)->nullable();
            $table->dateTime('updated_at', 3)->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
        Schema::dropIfExists('departments');
    }
};
