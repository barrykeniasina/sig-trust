<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 1.1.19: an officer may take their own photo in My attendance when HR has none on record.
//  - self_service: taken by the officer with the device camera; "approved" so the kiosk can
//    match the face, but not confirmed (reviewed_at stays empty) until HR checks it with the
//    officer in front of them. Kiosk clock-ins against an unconfirmed photo go to review.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE employee_photos DROP CONSTRAINT ck_photo_source');
        DB::statement("ALTER TABLE employee_photos ADD CONSTRAINT ck_photo_source CHECK (source IN ('self_registration','hr_capture','self_service'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employee_photos DROP CONSTRAINT ck_photo_source');
        // Rows already taken by officers keep their source; the old rule applies to new rows only.
        DB::statement("ALTER TABLE employee_photos WITH NOCHECK ADD CONSTRAINT ck_photo_source CHECK (source IN ('self_registration','hr_capture'))");
    }
};
