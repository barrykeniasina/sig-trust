<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sig_applications', function (Blueprint $table) {
            $table->string('group_match', 3)->default('any');
            $table->text('logo')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sig_applications', function (Blueprint $table) {
            $table->dropColumn(['group_match', 'logo']);
        });
    }
};
