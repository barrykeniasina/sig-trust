<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Absence reasons: why someone was away on working days with no clock-in (sick with a
 * doctor's report, a medical appointment, a family emergency, ...), with scanned or
 * photographed documents. A supervisor or HR accepts or rejects each one; an accepted
 * reason turns those days from "no record" into "explained absence" in reports.
 * Documents are stored shrunk, as JPEG, encrypted like staff photos. Nothing is deleted:
 * a reason is withdrawn or rejected instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 30);
            $table->string('note', 1000)->nullable();
            $table->string('status', 12)->default('pending');
            $table->foreignId('submitted_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at', 3)->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->index(['employee_id', 'start_date', 'end_date']);
            $table->index(['status', 'created_at']);
        });
        DB::statement('ALTER TABLE absence_reasons ADD CONSTRAINT ck_absence_dates CHECK (end_date >= start_date)');
        DB::statement("ALTER TABLE absence_reasons ADD CONSTRAINT ck_absence_status CHECK (status IN ('pending','accepted','rejected','withdrawn'))");

        Schema::create('absence_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('absence_reason_id')->constrained('absence_reasons')->noActionOnDelete();
            $table->string('original_name', 150);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
        });
        // Encrypted JPEG (base64 text), like employee_photos.image.
        DB::statement('ALTER TABLE absence_documents ADD content varchar(max) NOT NULL');

        // Built-in roles get the new module (custom roles: an administrator adds it on Roles).
        foreach (Modules::DEFAULT_ROLES as $code => [, , , $grants]) {
            $roleId = DB::table('roles')->where('code', $code)->value('id');
            if (! $roleId || ! isset($grants['absence']) || DB::table('role_permissions')->where(['role_id' => $roleId, 'module' => 'absence'])->exists()) {
                continue;
            }
            $letters = $grants['absence'];
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'module' => 'absence',
                'can_create' => str_contains($letters, 'C'), 'can_read' => str_contains($letters, 'R'),
                'can_update' => str_contains($letters, 'U'), 'can_delete' => str_contains($letters, 'D'),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('module', 'absence')->delete();
        Schema::dropIfExists('absence_documents');
        Schema::dropIfExists('absence_reasons');
    }
};
