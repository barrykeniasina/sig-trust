<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Leave balances and approvals.
// - leave_types: the kinds of leave and duty. Types with a balance have a yearly
//   entitlement (set by HR from the General Orders; none are assumed here) and an
//   optional carry-over limit.
// - leave_entitlements: a person's entitlement for a type and year, with carried-over
//   days and manual adjustments. Missing rows mean the type's default entitlement.
// - leave_requests: officer requests, decided by their supervisor and then (if the type
//   needs it) by HR. Final approval writes the leave_and_duty record the reports use.
// - leave_and_duty gains the type, the number of working days, the request, and a
//   cancellation (records are never deleted).
return new class extends Migration
{
    private const TYPES = [
        // code, name, kind, tracks balance, HR approval
        ['annual', 'Annual leave', 'leave', true, true],
        ['sick', 'Sick leave', 'leave', true, true],
        ['maternity', 'Maternity leave', 'leave', false, true],
        ['paternity', 'Paternity leave', 'leave', false, true],
        ['compassionate', 'Compassionate leave', 'leave', false, true],
        ['study', 'Study leave', 'leave', false, true],
        ['unpaid', 'Leave without pay', 'leave', false, true],
        ['official_duty', 'Official duty', 'duty', false, false],
        ['remote', 'Remote work', 'duty', false, false],
        ['other', 'Other', 'leave', false, true],
    ];

    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100)->unique();
            $table->string('kind', 10)->default('leave'); // leave | duty (away on work)
            $table->boolean('tracks_balance')->default(false);
            $table->decimal('default_days', 5, 1)->default(0);
            $table->decimal('max_carry_over', 5, 1)->nullable(); // null = nothing carries over
            $table->boolean('hr_approval')->default(true);
            $table->boolean('active')->default(true);
        });
        DB::statement("ALTER TABLE leave_types ADD CONSTRAINT ck_leave_types_kind CHECK (kind IN ('leave','duty'))");
        foreach (self::TYPES as [$code, $name, $kind, $balance, $hr]) {
            DB::table('leave_types')->insert(['code' => $code, 'name' => $name, 'kind' => $kind, 'tracks_balance' => $balance, 'hr_approval' => $hr]);
        }

        Schema::create('leave_entitlements', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->foreignId('leave_type_id')->constrained('leave_types')->noActionOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('entitled_days', 5, 1);
            $table->decimal('carried_over_days', 5, 1)->default(0);
            $table->decimal('adjusted_days', 5, 1)->default(0);
            $table->string('note', 500)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('updated_at', 3)->nullable();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->unique(['employee_id', 'leave_type_id', 'year']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 50);
            $table->foreignId('leave_type_id')->constrained('leave_types')->noActionOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('days', 5, 1);
            $table->string('reason', 1000)->nullable();
            // pending_supervisor | pending_hr | approved | rejected | cancelled
            $table->string('status', 20);
            $table->foreignId('requested_by')->constrained('users')->noActionOnDelete();
            $table->foreignId('supervisor_decided_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('supervisor_decided_at', 3)->nullable();
            $table->string('supervisor_note', 1000)->nullable();
            $table->foreignId('hr_decided_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('hr_decided_at', 3)->nullable();
            $table->string('hr_note', 1000)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('cancelled_at', 3)->nullable();
            $table->string('cancel_note', 1000)->nullable();
            $table->dateTime('created_at', 3);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->index(['status', 'created_at']);
            $table->index(['employee_id', 'start_date']);
        });
        DB::statement("ALTER TABLE leave_requests ADD CONSTRAINT ck_leave_requests_status CHECK (status IN ('pending_supervisor','pending_hr','approved','rejected','cancelled'))");
        DB::statement('ALTER TABLE leave_requests ADD CONSTRAINT ck_leave_requests_dates CHECK (end_date >= start_date)');

        Schema::table('leave_and_duty', function (Blueprint $table) {
            $table->foreignId('leave_type_id')->nullable()->constrained('leave_types')->noActionOnDelete();
            $table->decimal('days', 5, 1)->nullable();
            $table->foreignId('leave_request_id')->nullable()->constrained('leave_requests')->noActionOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->noActionOnDelete();
            $table->dateTime('cancelled_at', 3)->nullable();
        });

        // Existing records: link the type by its code and count Monday-Friday days.
        $types = DB::table('leave_types')->pluck('id', 'code');
        foreach (DB::table('leave_and_duty')->get(['id', 'category', 'start_date', 'end_date']) as $record) {
            $days = 0;
            for ($d = Carbon::parse($record->start_date); $d->lte(Carbon::parse($record->end_date)); $d->addDay()) {
                $days += $d->isWeekday() ? 1 : 0;
            }
            DB::table('leave_and_duty')->where('id', $record->id)
                ->update(['leave_type_id' => $types[$record->category] ?? $types['other'], 'days' => $days]);
        }
    }

    public function down(): void
    {
        Schema::table('leave_and_duty', function (Blueprint $table) {
            $table->dropConstrainedForeignId('leave_type_id');
            $table->dropConstrainedForeignId('leave_request_id');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['days', 'cancelled_at']);
        });
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_entitlements');
        Schema::dropIfExists('leave_types');
    }
};
