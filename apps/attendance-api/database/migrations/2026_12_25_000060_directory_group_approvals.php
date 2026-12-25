<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reporting-only links must never expand directory or pilot reviewer access.
        Schema::create('directory_group_approvals', function (Blueprint $table) {
            $table->string('tenant', 36);
            $table->string('group_id', 36);
            $table->foreignId('unit_id')->constrained('departments')->noActionOnDelete();
            $table->primary(['tenant', 'group_id', 'unit_id']);
        });

        // Carry forward the existing ICTS approval once. This creates no reporting links.
        $tenant = strtolower((string) (config('reporting.tenant_id') ?: config('attendance.entra.tenant_id')));
        $unit = DB::table('departments')->where('name', 'SIG ICT Services Division (SIG-ICTS)')->value('id');
        if ($unit && Illuminate\Support\Str::isUuid($tenant)) {
            foreach (array_unique(array_map('strtolower', config('reporting.legacy_icts_groups', []))) as $group) {
                if (Illuminate\Support\Str::isUuid($group)) {
                    DB::table('directory_group_approvals')->insert(['tenant' => $tenant, 'group_id' => $group, 'unit_id' => $unit]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_group_approvals');
    }
};
