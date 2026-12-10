<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Employee photos, for the face check when an officer clocks in with a printed QR card.
//  - self_registration: taken by the officer when requesting an account; "pending" until
//    HR confirms it against the person in front of them.
//  - hr_capture: taken by HR in person; "approved" at once.
// One approved photo per employee. Rejected and replaced photos keep their row (who did
// what, when) but lose the image itself. Images are encrypted with the application key.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_photos', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50)->nullable();
            $table->foreignId('registration_request_id')->nullable()->constrained('registration_requests')->noActionOnDelete();
            $table->string('status', 20); // pending | approved | rejected | replaced
            $table->string('source', 20); // self_registration | hr_capture
            $table->longText('image')->nullable(); // encrypted JPEG
            $table->char('sha256', 64);
            $table->string('captured_by', 150);
            $table->dateTime('captured_at', 3);
            $table->string('reviewed_by', 150)->nullable();
            $table->dateTime('reviewed_at', 3)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->index(['employee_id', 'status']);
        });
        DB::statement("ALTER TABLE employee_photos ADD CONSTRAINT ck_photo_status CHECK (status IN ('pending','approved','rejected','replaced'))");
        DB::statement("ALTER TABLE employee_photos ADD CONSTRAINT ck_photo_source CHECK (source IN ('self_registration','hr_capture'))");
        DB::statement("CREATE UNIQUE INDEX ux_employee_photo_approved ON employee_photos(employee_id) WHERE status = 'approved'");
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_photos');
    }
};
