<?php

use App\Support\Modules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Workflows: versioned approval steps per request type and unit, the offices and teams they
 * name, and the approval record of each request (approval_requests, approval_tasks).
 */
return new class extends Migration
{
    private const PERMISSIONS = ['workflows', 'directory_changes'];

    public function up(): void
    {
        // An office has one holder at a time; a team has many members. Both are dated.
        Schema::create('approval_parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->string('kind', 10);
            $table->string('name', 100);
            $table->unique(['unit_id', 'name']);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
        });
        Schema::create('approval_party_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained('approval_parties')->noActionOnDelete();
            $table->string('employee_id', 50);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('reference', 80);
            $table->foreignId('created_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('created_at', 3);
            $table->index(['party_id', 'starts_on']);
        });

        Schema::create('approval_routes', function (Blueprint $table) {
            $table->id();
            $table->string('request_type', 30);
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->unsignedInteger('version');
            $table->unique(['request_type', 'unit_id', 'version']);
            $table->string('status', 10);
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('drafted_by')->constrained('users')->noActionOnDelete();
            $table->dateTime('drafted_at', 3);
            $table->foreignId('published_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('published_at', 3)->nullable();
            $table->string('reference', 80)->nullable();
            $table->foreignId('retired_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('retired_at', 3)->nullable();
        });
        foreach (['draft', 'published'] as $status) {
            DB::statement("CREATE UNIQUE INDEX ux_approval_routes_$status ON approval_routes(request_type, unit_id) WHERE status = '$status'");
        }
        Schema::create('approval_route_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('route_id')->constrained('approval_routes')->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->unique(['route_id', 'position']);
            $table->string('name', 80);
            $table->string('who', 20);
            $table->foreignId('party_id')->nullable()->constrained('approval_parties')->noActionOnDelete();
            $table->string('action', 10);
            $table->foreignId('leave_type_id')->nullable()->constrained('leave_types')->noActionOnDelete();
            $table->unsignedTinyInteger('remind_days')->default(3);
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('route_id')->constrained('approval_routes')->noActionOnDelete();
            $table->string('request_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->unique(['request_type', 'subject_id']);
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->string('applicant_id', 50)->nullable();
            $table->string('new_manager_id', 50)->nullable();
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->foreignId('requested_by')->constrained('users')->noActionOnDelete();
            $table->string('title', 200);
            $table->string('link', 200);
            $table->string('status', 12);
            $table->unsignedSmallInteger('round')->default(1);
            $table->dateTime('created_at', 3);
            $table->dateTime('finished_at', 3)->nullable();
        });
        Schema::create('approval_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('approval_requests')->noActionOnDelete();
            $table->unsignedSmallInteger('round');
            $table->foreignId('step_id')->constrained('approval_route_steps')->noActionOnDelete();
            $table->unsignedTinyInteger('position');
            $table->unique(['request_id', 'round', 'position']);
            $table->string('status', 10);
            $table->string('assigned_to', 50)->nullable(); // one person; null: the step's team or HR officers
            $table->boolean('reassigned')->default(false);
            $table->boolean('needs_review')->default(false);
            $table->boolean('late')->default(false);
            $table->string('reason', 200)->nullable();
            $table->dateTime('opened_at', 3)->nullable();
            $table->date('due_on')->nullable();
            $table->date('reminded_on')->nullable();
            $table->string('decision', 10)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->foreignId('acting_for')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('decided_at', 3)->nullable();
            $table->string('note', 1000)->nullable();
            $table->index(['status', 'assigned_to']);
        });

        foreach (Modules::DEFAULT_ROLES as $code => [, , , $grants]) {
            $role = DB::table('roles')->where('code', $code)->value('id');
            foreach (self::PERMISSIONS as $module) {
                if (! $role || ! isset($grants[$module])
                    || DB::table('role_permissions')->where(['role_id' => $role, 'module' => $module])->exists()) {
                    continue;
                }
                DB::table('role_permissions')->insert([
                    'role_id' => $role, 'module' => $module,
                    'can_create' => str_contains($grants[$module], 'C'), 'can_read' => str_contains($grants[$module], 'R'),
                    'can_update' => str_contains($grants[$module], 'U'), 'can_delete' => str_contains($grants[$module], 'D'),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('module', self::PERMISSIONS)->delete();
        DB::table('unit_modules')->where('module', 'workflow')->delete();
        foreach (['approval_tasks', 'approval_requests', 'approval_route_steps', 'approval_routes', 'approval_party_members', 'approval_parties'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
