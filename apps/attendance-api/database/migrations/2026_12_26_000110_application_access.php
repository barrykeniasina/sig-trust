<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Entra group that decides who may use Workforce, its last complete member list, and what each sign-in would have met. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_access', function (Blueprint $table) {
            $table->id(); // one row
            $table->string('tenant_id', 36);
            $table->string('group_id', 36);
            $table->string('group_name', 256);
            $table->string('mode', 10); // off | monitor
            $table->unsignedSmallInteger('interval_minutes');
            $table->unsignedSmallInteger('max_age_hours');
            $table->foreignId('emergency_user_id')->nullable()->constrained('users')->noActionOnDelete();
            $table->unsignedInteger('revision');
            $table->string('reference', 80);
            $table->foreignId('changed_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('changed_at', 3);
            $table->dateTime('attempted_at', 3)->nullable();
            $table->dateTime('synced_at', 3)->nullable();
            $table->string('failure', 40)->nullable();
            $table->longText('snapshot')->nullable(); // encrypted
        });
        Schema::create('access_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('username', 100);
            $table->string('method', 10); // password | microsoft
            $table->string('outcome', 12); // allowed | denied | pending | unverified
            $table->string('reason', 30);
            $table->dateTime('synced_at', 3)->nullable();
            $table->dateTime('created_at', 3)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_checks');
        Schema::dropIfExists('application_access');
    }
};
