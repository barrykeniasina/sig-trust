<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Identity sources for officers who clock in:
//  - registry: the HR registry file (existing behaviour);
//  - entra:    Microsoft Entra ID directory sync and "Sign in with Microsoft";
//  - self:     self-registration, approved by HR or an administrator.
// Employees also carry the claims the wallet credential needs (organisation, division).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('source', 20)->default('registry');
            $table->string('email', 254)->nullable();
            $table->string('entra_object_id', 64)->nullable();
            $table->string('organisation', 200)->nullable();
            $table->string('division', 200)->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX ux_employees_entra ON employees(entra_object_id) WHERE entra_object_id IS NOT NULL');

        Schema::table('users', function (Blueprint $table) {
            // Entra ID accounts have no local password.
            $table->string('password')->nullable()->change();
            $table->string('auth_source', 20)->default('local'); // local | entra
            $table->string('email', 254)->nullable();
            $table->string('entra_object_id', 64)->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX ux_users_entra ON users(entra_object_id) WHERE entra_object_id IS NOT NULL');

        Schema::create('registration_requests', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->string('display_name', 200);
            $table->string('email', 254);
            $table->string('username', 100);
            $table->string('password_hash');
            $table->foreignId('department_id')->nullable()->constrained('departments')->noActionOnDelete();
            $table->string('organisation', 200);
            $table->string('division', 200);
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('decided_by', 100)->nullable();
            $table->dateTime('decided_at', 3)->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('created_at', 3);
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE registration_requests ADD CONSTRAINT ck_registration_status CHECK (status IN ('pending','approved','rejected'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_requests');
        DB::statement('DROP INDEX ux_users_entra ON users');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['auth_source', 'email', 'entra_object_id']);
        });
        DB::statement('DROP INDEX ux_employees_entra ON employees');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['source', 'email', 'entra_object_id', 'organisation', 'division']);
        });
    }
};
