<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function kinds(string $allowed): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            DB::statement('ALTER TABLE departments DROP CONSTRAINT ck_departments_kind');
            DB::statement("ALTER TABLE departments ADD CONSTRAINT ck_departments_kind CHECK (kind IN ($allowed))");
        }
    }

    public function up(): void
    {
        $this->kinds("'ministry','agency','division','unit'");
        Schema::create('directory_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('tenant', 36);
            $table->string('decision', 12);
            $table->string('subject', 64);
            $table->unique(['tenant', 'decision', 'subject']);
            $table->foreignId('unit_id')->nullable()->constrained('departments')->noActionOnDelete();
            $table->string('manager_id', 36)->nullable();
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->string('approval_reference', 80);
            $table->dateTime('created_at', 3);
        });
    }

    public function down(): void
    {
        $this->kinds("'ministry','division','unit'");
        Schema::dropIfExists('directory_reviews');
    }
};
