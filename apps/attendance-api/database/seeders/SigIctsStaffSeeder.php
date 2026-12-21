<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Employee;
use App\Support\Audit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * SIG ICT Services staff, by name and work email, placed in "SIG ICT Services Division (SIG-ICTS)".
 * On the UAT server: ./uat.sh seed SigIctsStaffSeeder
 *
 * Idempotent. A person whose email is already on a staff record (any unit, or deleted by HR) is
 * left as it is. Each record is HR-entered ("manual"): the Entra ID sync and the first Microsoft
 * sign-in link it to the account with the same email, and the next sign-in read then fills in the
 * person's Windows sign-ins of the last 7 days.
 */
class SigIctsStaffSeeder extends Seeder
{
    public const UNIT = 'SIG ICT Services Division (SIG-ICTS)';

    /** Employee numbers: ICTS- and the email name, until HR has the payroll numbers. */
    public const PREFIX = 'ICTS-';

    /** @var array<int, array{0: string, 1: string}> name, work email */
    public const STAFF = [
        ['Faynold Kabolo', 'fkabolo@sig.gov.sb'],
        ['Forest Leketo', 'FLeketo@sig.gov.sb'],
        ['Gloria Kila', 'GKila@sig.gov.sb'],
        ['Hautahi Puia Tango', 'HTango@sig.gov.sb'],
        ['Hugo Oto Maelasi', 'HOto@sig.gov.sb'],
        ['Jacinta Butafa', 'JButafa@sig.gov.sb'],
        ['Jeffrey Jionisi', 'JJionisi@sig.gov.sb'],
        ['Jenny Maomanasi', 'jmaomanasi@sig.gov.sb'],
        ['Jessica Kuve', 'JKuve@sig.gov.sb'],
        ['John Bosamata Vunagi', 'JBosamataVunagi@sig.gov.sb'],
        ['John Masakolo', 'jmasakolo@sig.gov.sb'],
        ['John Stanley', 'JStanley@sig.gov.sb'],
        ["Judith Ulufa'alu", 'JUlufaalu@sig.gov.sb'],
        ['Junior Dion', 'JDion@sig.gov.sb'],
        ['Junior Lonsdale', 'JLonsdale@sig.gov.sb'],
        ['Leonisha Rario', 'lrario@sig.gov.sb'],
        ['Lipton Belo', 'LBelo@sig.gov.sb'],
        ["Loise Kana'au", 'LKanaau@sig.gov.sb'],
        ['Luke Siota', 'lsiota@sig.gov.sb'],
        ['Marcelyn Bobby', 'MBobby@sig.gov.sb'],
        ['Nixon Batalibasi', 'NBatalibasi@sig.gov.sb'],
        ['Nobert Pitu', 'nobert.pitu@sig.gov.sb'],
        ['Oreen Tiubule', 'otiubule@sig.gov.sb'],
        ['Patrina Pirani', 'PPirani@sig.gov.sb'],
        ['Philip Manehoua', 'pmanehoua@sig.gov.sb'],
        ['Robbie Sanga', 'RSanga@sig.gov.sb'],
        ['Seli-Ann Palmer', 'spalmer@sig.gov.sb'],
        ['Shelton Rongonao', 'srongonao@sig.gov.sb'],
        ['Stephanie Esther Ene', 'SEne@sig.gov.sb'],
        ['Steve Erehiru', 'SErehiru@sig.gov.sb'],
        ['Terry Haridi', 'tharidi@sig.gov.sb'],
        ['Trini Taqala Kere', 'TKere@sig.gov.sb'],
        ['Willy Maefasia', 'WMaefasia@sig.gov.sb'],
        ['Zedscah Nanu', 'ZNanu@sig.gov.sb'],
    ];

    /** @return array{added: string[], already: string[], unit_missing: bool} */
    public function run(): array
    {
        $unit = Department::where('name', self::UNIT)->where('active', true)->first();
        if (! $unit) {
            $this->command?->error('The unit "'.self::UNIT.'" is not in the organisation tree (or is inactive). Nothing added.');

            return ['added' => [], 'already' => [], 'unit_missing' => true];
        }
        $added = $already = [];
        DB::transaction(function () use ($unit, &$added, &$already) {
            foreach (self::STAFF as [$name, $email]) {
                $email = strtolower(trim($email));
                $existing = Employee::whereRaw('LOWER(email) = ?', [$email])->first();
                if ($existing) {
                    $already[] = "$name: already a staff record, {$existing->employee_id}"
                        .($existing->isDeleted() ? ' (deleted by HR, restore it under Deleted items)' : '');

                    continue;
                }
                $id = self::PREFIX.strtoupper(preg_replace('/[^A-Za-z0-9._-]/', '', strstr($email, '@', true)));
                if (Employee::whereKey($id)->exists() || Employee::where('hr_reference', $id)->exists()) {
                    $already[] = "$name: employee number $id is taken by another record; add them on the People page";

                    continue;
                }
                Employee::create([
                    'employee_id' => $id, 'hr_reference' => $id, 'display_name' => $name, 'email' => $email,
                    'department_id' => $unit->id, 'employment_status' => 'active', 'source' => 'manual',
                ]);
                Audit::record('system:seed', 'employee.created', 'employee:'.$id, ['source' => 'manual', 'seeder' => 'SigIctsStaffSeeder']);
                $added[] = "$name ($id)";
            }
        });
        $this->command?->info(sprintf('%s: %d added, %d already there', self::UNIT, count($added), count($already)));
        foreach ($already as $line) {
            $this->command?->line("  $line");
        }

        return ['added' => $added, 'already' => $already, 'unit_missing' => false];
    }
}
