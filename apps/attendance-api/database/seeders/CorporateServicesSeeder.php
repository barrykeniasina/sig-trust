<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * MoFT Corporate Services staff who see reports, staff and leave for the whole ministry and change
 * nothing: a staff record in their division, and a Microsoft login with the Corporate Services
 * officer role. They sign in with their work account; there is no password here.
 *
 * Preview (changes nothing):  ./uat.sh seed CorporateServicesSeeder preview
 * Apply:                      ./uat.sh seed CorporateServicesSeeder
 *
 * Safe to run again. A record or login that is already there is kept; only a plain Officer login is
 * given the role. Employee numbers are placeholders until HR gives the real ones.
 */
class CorporateServicesSeeder extends Seeder
{
    public const MINISTRY = 'Ministry of Finance and Treasury';

    public const DIVISION = 'Corporate Services Support Division';

    public const ROLE = 'corporate_services';

    public const PREFIX = 'MOFT-';

    /** name, Microsoft username (also the work email) */
    public const STAFF = [['Frank Wate', 'fwate@mof.gov.sb']];

    /** @return array{added: list<string>, left: list<string>, error: ?string} */
    public function run(?bool $preview = null): array
    {
        $preview ??= getenv('SEED_PREVIEW') === '1';
        $added = $left = [];
        $ministry = Department::where('name', self::MINISTRY)->where('active', true)->first();
        $division = $ministry ? Department::where('name', self::DIVISION)->where('parent_id', $ministry->id)->where('active', true)->first() : null;
        if (! $division || ! DB::table('roles')->where('code', self::ROLE)->whereNull('deleted_at')->exists()) {
            $error = 'This needs "'.self::DIVISION.'" directly under "'.self::MINISTRY.'", and the Corporate Services officer role. Nothing changed.';
            $this->command?->error($error);

            return ['added' => [], 'left' => [], 'error' => $error];
        }
        DB::beginTransaction();
        try {
            foreach (self::STAFF as [$name, $email]) {
                $this->person($name, $email, $ministry, $division, $added, $left);
            }
            $preview ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->command?->info(($preview ? 'PREVIEW, nothing saved. Would change: ' : 'Changed: ').count($added));
        foreach ($added as $line) {
            $this->command?->line('  + '.$line);
        }
        foreach ($left as $line) {
            $this->command?->line('  ! '.$line);
        }

        return ['added' => $added, 'left' => $left, 'error' => null];
    }

    private function person(string $name, string $email, Department $ministry, Department $division, array &$added, array &$left): void
    {
        $records = Employee::whereRaw('LOWER(email) = ?', [$email])->get();
        if ($records->count() > 1 || $records->first()?->isDeleted()) {
            $left[] = "$name: several staff records have this email, or HR deleted the record. Nothing done.";

            return;
        }
        $person = $records->first();
        if (! $person) {
            $id = self::PREFIX.strtoupper(strstr($email, '@', true));
            if (Employee::whereKey($id)->exists() || Employee::where('hr_reference', $id)->exists()) {
                $left[] = "$name: employee number $id is taken by another record. Nothing done.";

                return;
            }
            $person = Employee::create(['employee_id' => $id, 'hr_reference' => $id, 'display_name' => $name, 'email' => $email,
                'department_id' => $division->id, 'employment_status' => 'active', 'source' => 'manual']);
            Audit::record('system:seed', 'employee.created', 'employee:'.$id, ['source' => 'manual', 'seeder' => 'CorporateServicesSeeder']);
            $added[] = "$name: staff record $id (placeholder number) in ".self::DIVISION;
        }
        $logins = User::where(fn ($q) => $q->whereRaw('LOWER(username) = ?', [$email])->orWhere('employee_id', (string) $person->employee_id))->get();
        if ($logins->isEmpty()) {
            User::create(['username' => $email, 'display_name' => $name, 'role' => self::ROLE, 'department_id' => $ministry->id, 'employee_id' => (string) $person->employee_id,
                'active' => true, 'auth_source' => 'entra', 'password' => null, 'email' => $email]);
            Audit::record('system:seed', 'user.created', 'user:'.$email, ['role' => self::ROLE, 'sign_in' => 'entra', 'unit' => $ministry->id]);
            $added[] = "$name: Microsoft login $email, Corporate Services officer for ".self::MINISTRY;

            return;
        }
        foreach ($logins as $login) {
            if ($login->deleted_at || ! $login->active) {
                $left[] = "$name: the login {$login->username} is disabled or deleted.";
            } elseif ($login->role === 'officer') {
                $login->update(['role' => self::ROLE, 'department_id' => $ministry->id]);
                DB::table('sessions')->where('user_id', $login->id)->delete(); // applies from the next sign-in
                Audit::record('system:seed', 'user.updated', 'user:'.$login->username, ['changed' => ['role', 'department_id'], 'role' => self::ROLE]);
                $added[] = "$name: Corporate Services officer role on {$login->username}";
            } elseif ($login->role !== self::ROLE) {
                $left[] = "$name: the login {$login->username} has the role {$login->role}. Kept.";
            }
        }
    }
}
