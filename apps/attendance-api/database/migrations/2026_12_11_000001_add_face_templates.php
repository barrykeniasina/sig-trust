<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Face check (stage 5). An approved photo gets a face template (encrypted, like the image),
// sent to the kiosks for the check on the tablet. The server also checks each card
// clock-in's photo itself; its result decides whether a reviewer must look.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_photos', function (Blueprint $table) {
            $table->text('face_template')->nullable(); // encrypted 128 x float32
            $table->string('face_model', 60)->nullable(); // 'none' = no usable face in the photo
        });
        DB::statement('ALTER TABLE employee_photos ALTER COLUMN face_template varchar(max) NULL');
        Schema::table('card_clock_ins', function (Blueprint $table) {
            $table->string('server_face_result', 20)->nullable();
            $table->decimal('server_face_score', 6, 4)->nullable();
        });
        DB::statement("ALTER TABLE card_clock_ins ADD CONSTRAINT ck_card_clock_ins_server_face
            CHECK (server_face_result IS NULL OR server_face_result IN ('not_checked','match','no_match','no_face'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE card_clock_ins DROP CONSTRAINT ck_card_clock_ins_server_face');
        Schema::table('card_clock_ins', fn (Blueprint $t) => $t->dropColumn(['server_face_result', 'server_face_score']));
        Schema::table('employee_photos', fn (Blueprint $t) => $t->dropColumn(['face_template', 'face_model']));
    }
};
