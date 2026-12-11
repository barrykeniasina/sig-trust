<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Shift;
use App\Models\Site;
use App\Models\Terminal;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Development reference data and accounts. Idempotent: existing rows are kept,
 * so passwords changed later are not reset. Never use these accounts beyond
 * the local development environment.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $site = Site::firstOrCreate(['name' => 'ICTS Head Office, Honiara'], ['time_zone' => 'Pacific/Guadalcanal', 'active' => true]);

        Shift::firstOrCreate(['name' => 'Standard day (08:00-16:30)'], [
            'start_local' => '08:00:00', 'end_local' => '16:30:00', 'grace_minutes' => 10, 'is_default' => true,
        ]);

        $token = config('attendance.seed.dev_terminal_token');
        if ($token && ! Terminal::where('token_hash', Terminal::hashToken($token))->exists()) {
            Terminal::create(['site_id' => $site->id, 'name' => 'Development kiosk', 'token_hash' => Terminal::hashToken($token), 'status' => 'active']);
        }

        // Government organisation tree, loaded once; HR edits it in the app afterwards.
        if (! Department::where('code', 'OPMC')->exists() && is_readable(base_path(\App\Console\Commands\OrgImport::DEFAULT_FILE))) {
            $this->command?->call('org:import');
            // The registry's Information Systems unit belongs to SIG ICT Services (MoFT).
            $icts = Department::where('name', 'SIG ICT Services Division (SIG-ICTS)')->first();
            if ($icts) {
                Department::where('name', 'Information Systems')->whereNull('parent_id')->update(['parent_id' => $icts->id]);
            }
        }

        $department = Department::where('name', 'Information Systems')->first();
        $accounts = [
            ['admin', 'Super Administrator', \App\Support\Modules::LOCKED_ROLE, null, null, config('attendance.seed.admin_password')],
            ['officer1', 'Example Officer One', 'officer', 'SIG-TEST-001', null, config('attendance.seed.demo_password')],
            ['supervisor1', 'Example Supervisor', 'supervisor', null, $department?->id, config('attendance.seed.demo_password')],
            ['hr1', 'Example HR Officer', 'hr', null, null, config('attendance.seed.demo_password')],
            ['auditor1', 'Example Auditor', 'auditor', null, null, config('attendance.seed.demo_password')],
        ];
        // The development HR officer works for the Ministry of Finance and Treasury (where the
        // registry's Information Systems unit sits); HR sees only their organisation.
        $moft = Department::where('code', 'MOFT')->value('id');
        if ($moft) {
            \App\Models\User::where('username', 'hr1')->whereNull('department_id')->update(['department_id' => $moft]);
        }
        $accounts[3][4] = $moft;

        foreach ($accounts as [$username, $name, $role, $employeeId, $departmentId, $password]) {
            if (! $password || User::where('username', $username)->exists()) {
                continue;
            }
            if ($employeeId && ! \App\Models\Employee::find($employeeId)) {
                $employeeId = null;
            }
            User::create([
                'username' => $username, 'display_name' => $name, 'password' => $password, 'role' => $role,
                'employee_id' => $employeeId, 'department_id' => $departmentId, 'active' => true,
            ]);
        }
    }
}
