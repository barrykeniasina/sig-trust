<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A step can name an office or team whose members start after it: their own requests skip it and
 * every step before it. When that leaves no approval, the last step approves for that request,
 * which is kept on the task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_route_steps', fn (Blueprint $table) => $table->foreignId('skip_party_id')->nullable()->constrained('approval_parties')->noActionOnDelete());
        Schema::table('approval_tasks', fn (Blueprint $table) => $table->string('action', 10)->nullable()); // null: the step's own action
    }

    public function down(): void
    {
        Schema::table('approval_tasks', fn (Blueprint $table) => $table->dropColumn('action'));
        Schema::table('approval_route_steps', fn (Blueprint $table) => $table->dropConstrainedForeignId('skip_party_id'));
    }
};
