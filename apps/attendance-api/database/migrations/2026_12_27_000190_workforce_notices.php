<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->nullable()->constrained('departments')->noActionOnDelete();
            $table->string('kind', 20);
            $table->string('title', 160);
            $table->string('reference', 80)->nullable();
            $table->text('body');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('pinned')->default(false);
            $table->string('status', 12);
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('published_at')->nullable();
            $table->index(['status', 'unit_id', 'starts_on']);
        });

        $role = DB::table('roles')->where('code', Modules::LOCKED_ROLE)->value('id');
        if ($role && ! DB::table('role_permissions')->where('role_id', $role)->where('module', 'notices')->exists()) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'module' => 'notices',
                'can_read' => true, 'can_create' => true, 'can_update' => true, 'can_delete' => false]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('module', 'notices')->delete();
        Schema::dropIfExists('workforce_notices');
    }
};
