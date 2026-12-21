<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Computer sign-ins (1.1.8): the Entra ID account whose Windows sign-ins have been read for this
// person. Someone linked later (or to another account) has the look-back period read again for
// them, so their earlier days are not missing.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('signins_read_for', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('signins_read_for');
        });
    }
};
