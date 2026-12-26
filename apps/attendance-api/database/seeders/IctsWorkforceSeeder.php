<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\Identity\ApplicationAccess;
use App\Services\Organisation\OrgStructure;
use App\Services\Organisation\UnitModules;
use App\Services\Workflow\Parties;
use App\Services\Workflow\WorkflowException;
use App\Services\Workflow\Workflows;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ICTS pilot setup: teams, modules, Entra groups, application access, attendance-only staff and
 * the Annual Leave workflow. See "ICTS setup as a seed" in sig-workforce-implementation.md.
 *
 * Preview (changes nothing):  ./uat.sh seed IctsWorkforceSeeder preview
 * Apply:                      ./uat.sh seed IctsWorkforceSeeder
 *
 * Safe to run again. It adds what is missing and never undoes a choice made on screen: anything
 * already set differently is reported and left. It creates no staff records and no logins, because
 * employee numbers come from HR, and it never publishes the workflow.
 */
class IctsWorkforceSeeder extends Seeder
{
    public const MINISTRY = 'Ministry of Finance and Treasury';

    public const ICTS = 'SIG ICT Services Division (SIG-ICTS)';

    public const REFERENCE = 'ICTS-SETUP-SEED';

    /** Former names of a team, renamed instead of adding a second unit. */
    public const TEAMS = ['IS Team' => 'Information Systems', 'Infrastructure Team' => null, 'DTSP Team' => null, 'Client Support Team' => null,
        'Cyber Security Team' => null, 'Assets Team' => null, 'Admin Team' => null];

    /** unit, module. Workflow stays with ICTS. */
    public const MODULES = [[self::MINISTRY, 'directory'], [self::ICTS, 'directory'], [self::ICTS, 'workflow']];

    /** Who works where: unit, Entra group. */
    public const STAFF_GROUPS = [
        [self::MINISTRY, 'MoFT-AllStaff', '2d1d2a8e-34fb-4ec0-810a-d2bf2b0302a6'],
        [self::ICTS, 'ICTSU-GrpIT', '50e35e0d-1e6e-4e7f-84d0-8a59da5804e5'],
    ];

    /** Who may use Workforce (Application access), monitor only. */
    public const ACCESS_GROUP = [self::MINISTRY, 'GrpSIGWorkforce', 'c2ca1fdb-2bd9-4b52-9501-555bf45fda07'];

    /** name, work email (before @sig.gov.sb), team (null: the division itself), supervisor's email */
    public const STAFF = [
        ['Costello Tuitupu', 'ctuitupu', 'Admin Team', null],
        ['Jacinta Butafa', 'jbutafa', 'Admin Team', 'serehiru'],
        ["Loise Kana'au", 'lkanaau', 'Admin Team', null],
        ['Stephanie Esther Ene', 'sene', 'Admin Team', null],
        ['Charles Huta', 'chuta', 'Assets Team', 'pmanehoua'],
        ['Philip Manehoua', 'pmanehoua', 'Assets Team', 'serehiru'],
        ['Alex Bale', 'abale', 'Client Support Team', 'fwalton'],
        ['Faylyn Walton', 'fwalton', 'Client Support Team', 'serehiru'],
        ['Marcelyn Bobby', 'mbobby', 'Client Support Team', 'fwalton'],
        ['Nixon Batalibasi', 'nbatalibasi', 'Client Support Team', 'fwalton'],
        ['Zedscah Nanu', 'znanu', 'Client Support Team', 'fwalton'],
        ['Trini Taqala Kere', 'tkere', 'Cyber Security Team', null],
        ['Cornell Hivae', 'chivae', 'DTSP Team', 'serehiru'],
        ['Gary Grossmith', 'ggrossmith', 'DTSP Team', 'chivae'],
        ['Gloria Kila', 'gkila', 'DTSP Team', 'chivae'],
        ['Jeffrey Jionisi', 'jjionisi', 'DTSP Team', 'chivae'],
        ['Charlie Tuzakana', 'ctuzakana', 'Infrastructure Team', 'serehiru'],
        ['Forest Leketo', 'fleketo', 'Infrastructure Team', 'ctuzakana'],
        ['Hautahi Puia Tango', 'htango', 'Infrastructure Team', 'ctuzakana'],
        ['Hugo Oto Maelasi', 'hoto', 'Infrastructure Team', 'ctuzakana'],
        ['Junior Dion', 'jdion', 'Infrastructure Team', 'ctuzakana'],
        ['Luke Siota', 'lsiota', 'Infrastructure Team', 'ctuzakana'],
        ['Michael Tealiklava', 'mtealiklava', 'Infrastructure Team', 'ctuzakana'],
        ['Robbie Sanga', 'rsanga', 'Infrastructure Team', 'ctuzakana'],
        ['Barry Keni', 'bkeni', 'IS Team', 'serehiru'],
        ['Gideon Garebola', 'ggarebola', 'IS Team', 'bkeni'],
        ['John Bosamata Vunagi', 'jbosamatavunagi', 'IS Team', 'bkeni'],
        ['Mark Apai Galo', 'mgalo', 'IS Team', 'bkeni'],
        ['David Air', 'dair', null, null],
        ['Jerold Young', 'jyoung', null, null],
        ['Jessica Kuve', 'jkuve', null, null],
        ['John Stanley', 'jstanley', null, null],
        ['Steve Erehiru', 'serehiru', null, null],
    ];

    /** Attendance only: the Advisor role on their login. */
    public const ADVISORS = ['David Air' => 'dair@sig.gov.sb', 'Lewis Harold Herbertson' => 'lewis.herbertson@rsipf.gov.sb'];

    /** name => kind, members (emails before @sig.gov.sb) */
    public const PARTIES = [
        'Director' => ['office', ['serehiru']],
        'ICTS Deputies and Heads' => ['team', ['bkeni', 'chivae', 'ctuzakana', 'jbutafa']],
        'ICTS Management Team' => ['team', ['bkeni', 'chivae']],
        'ICTS Director Team' => ['team', ['serehiru', 'ctuzakana']],
        'ICTS Corporate Team' => ['team', ['jbutafa', 'ctuitupu']],
    ];

    /** name, party, action, whose own requests start after the step */
    public const STEPS = [
        ['Management team Approval', 'ICTS Management Team', 'recommend', 'ICTS Deputies and Heads'],
        ['Director team Approval', 'ICTS Director Team', 'approve', 'Director'],
        ['ICT Corporate Services, check and complete', 'ICTS Corporate Team', 'complete', null],
    ];

    /** @var list<string> */
    private array $added = [];

    /** @var list<string> */
    private array $left = [];

    private User $actor;

    /** @var array<string, ?Employee> */
    private array $found = [];

    /** @return array{added: list<string>, left: list<string>, preview: bool, error: ?string} */
    public function run(?bool $preview = null): array
    {
        $preview ??= getenv('SEED_PREVIEW') === '1';
        $this->added = $this->left = $this->found = [];
        $error = null;
        DB::beginTransaction();
        try {
            $error = $this->setUp();
            $preview || $error ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            app(OrgStructure::class)->forget();
        }
        if ($error) {
            $this->command?->error($error.' Nothing changed.');

            return ['added' => [], 'left' => [], 'preview' => $preview, 'error' => $error];
        }
        $this->command?->info(($preview ? 'PREVIEW, nothing saved. Would change: ' : 'Changed: ').count($this->added));
        foreach ($this->added as $line) {
            $this->command?->line('  + '.$line);
        }
        $this->command?->info('For you to check: '.count($this->left));
        foreach ($this->left as $line) {
            $this->command?->line('  ! '.$line);
        }

        return ['added' => $this->added, 'left' => $this->left, 'preview' => $preview, 'error' => null];
    }

    private function setUp(): ?string
    {
        $actor = User::where('role', Modules::LOCKED_ROLE)->where('active', true)->orderBy('id')->first();
        $icts = Department::where('name', self::ICTS)->where('active', true)->first();
        $ministry = Department::where('name', self::MINISTRY)->where('active', true)->first();
        if (! $actor || ! $icts || ! $ministry || (int) $icts->parent_id !== (int) $ministry->id) {
            return 'This needs an active Administrator account, and "'.self::ICTS.'" directly under "'.self::MINISTRY.'".';
        }
        // Rows need a real account; the audit trail shows that the seed did it. Never saved.
        $this->actor = $actor;
        $this->actor->username = 'seed:IctsWorkforceSeeder';
        $units = [self::MINISTRY => (int) $ministry->id, self::ICTS => (int) $icts->id];

        $this->teams($units);
        app(OrgStructure::class)->forget();
        $this->modules($units);
        $this->staff($units);
        $this->groups($units);
        $this->access($units);
        $this->roles();
        $this->workflow($units[self::ICTS]);

        return null;
    }

    private function audit(string $action, string $ref, array $data = []): void
    {
        Audit::record(Audit::actorFor($this->actor), $action, $ref, $data + ['reference' => self::REFERENCE]);
    }

    private function teams(array &$units): void
    {
        foreach (self::TEAMS as $name => $former) {
            $unit = Department::where('name', $name)->first();
            if ($unit && ((int) $unit->parent_id !== $units[self::ICTS] || ! $unit->active)) {
                $this->left[] = "$name: a unit with this name is closed or outside ICTS. Its staff were not placed.";

                continue;
            }
            if (! $unit && $former && ($unit = Department::where('name', $former)->where('parent_id', $units[self::ICTS])->where('active', true)->first())) {
                $unit->update(['name' => $name]);
                $this->audit('org.unit_updated', 'unit:'.$unit->id, ['changed' => ['name'], 'from' => $former]);
                $this->added[] = "Unit renamed: $former to $name";
            } elseif (! $unit) {
                $unit = Department::create(['name' => $name, 'kind' => 'unit', 'parent_id' => $units[self::ICTS], 'active' => true]);
                $this->audit('org.unit_created', 'unit:'.$unit->id, ['name' => $name]);
                $this->added[] = "Unit: $name";
            }
            $units[$name] = (int) $unit->id;
        }
    }

    private function modules(array $units): void
    {
        foreach (self::MODULES as [$unit, $module]) {
            $own = DB::table('unit_modules')->where(['unit_id' => $units[$unit], 'module' => $module])->first();
            if (! $own) {
                app(UnitModules::class)->set($units[$unit], $module, true, self::REFERENCE, $this->actor);
                $this->added[] = "Module $module on for $unit";
            } elseif (! $own->enabled) {
                $this->left[] = "Module $module is switched off for $unit.";
            }
        }
    }

    /** By work email; failing that, by exact name for someone already in ICTS. Employee numbers differ between systems. */
    private function person(string $mail): ?Employee
    {
        if (array_key_exists($mail, $this->found)) {
            return $this->found[$mail];
        }
        $by = fn ($q) => $q->where('employment_status', 'active')->whereNull('status_hold')->get();
        $match = $by(Employee::whereRaw('LOWER(email) = ?', [str_contains($mail, '@') ? $mail : $mail.'@sig.gov.sb']));
        if ($match->isEmpty() && ($row = collect(self::STAFF)->firstWhere(1, $mail))) {
            $icts = Department::where('name', self::ICTS)->value('id');
            $match = $by(Employee::where('display_name', $row[0])->whereIn('department_id', app(OrgStructure::class)->subtreeIds((int) $icts)));
        }

        return $this->found[$mail] = $match->count() === 1 ? $match->first() : null;
    }

    private function staff(array $units): void
    {
        $missing = [];
        foreach (self::STAFF as [$name, $mail, $team, $boss]) {
            $person = $this->person($mail);
            if (! $person) {
                $missing[] = $name;

                continue;
            }
            $changed = [];
            $target = $units[$team ?? self::ICTS] ?? null;
            if ($target && (int) $person->department_id !== $target) {
                // Only from the division itself or from no unit: any other place was somebody's decision.
                if ($person->department_id !== null && (int) $person->department_id !== $units[self::ICTS]) {
                    $this->left[] = "$name is placed in another unit, not ".($team ?? 'the division').'.';
                } elseif ($person->department_id !== null && $person->unitFromSource()) {
                    $this->left[] = "$name: the unit comes from {$person->source}, so change it there.";
                } else {
                    $person->department_id = $target;
                    $changed[] = $team ?? 'ICTS';
                }
            }
            if ($boss) {
                $manager = $this->person($boss);
                if (! $manager) {
                    $this->left[] = "$name: no staff record for their supervisor yet.";
                } elseif (! $person->supervisor_id && ! app(OrgStructure::class)->supervisorWouldLoop((string) $person->employee_id, (string) $manager->employee_id)) {
                    $person->supervisor_id = (string) $manager->employee_id;
                    $person->supervisor_source = 'manual';
                    $changed[] = 'reports to '.$manager->display_name;
                } elseif ((string) $person->supervisor_id !== (string) $manager->employee_id) {
                    $this->left[] = "$name has a different supervisor from the one in the setup.";
                }
            }
            if ($changed) {
                $person->save();
                $this->audit('org.placement_updated', 'employee:'.$person->employee_id, ['changed' => array_keys($person->getChanges())]);
                $this->added[] = "$name: ".implode(', ', $changed);
            }
        }
        if ($missing) {
            $this->left[] = count($missing).' without a single active staff record. HR adds them with their real numbers, then run this again: '.implode(', ', $missing);
        }
    }

    private function groups(array $units): void
    {
        $tenant = ApplicationAccess::tenant();
        if (! Str::isUuid($tenant)) {
            $this->left[] = 'Entra is not set up here, so no staff group was linked.';

            return;
        }
        foreach (self::STAFF_GROUPS as [$unit, $name, $group]) {
            $link = DB::table('reporting_groups')->where(['tenant' => $tenant, 'group_id' => $group])->first();
            if ($link) {
                if ((int) $link->unit_id !== $units[$unit]) {
                    $this->left[] = "$name is linked to another unit.";
                } elseif (! DB::table('directory_group_approvals')->where(['tenant' => $tenant, 'group_id' => $group, 'unit_id' => $units[$unit]])->exists()) {
                    $this->left[] = "$name is linked, but not approved for the directory.";
                }

                continue;
            }
            $id = DB::table('reporting_groups')->insertGetId(['tenant' => $tenant, 'group_id' => $group, 'name' => $name, 'unit_id' => $units[$unit],
                'created_by' => $this->actor->id, 'created_at' => Workflows::now()]);
            DB::table('directory_group_approvals')->updateOrInsert(['tenant' => $tenant, 'group_id' => $group, 'unit_id' => $units[$unit]],
                ['approved_by' => $this->actor->id, 'approval_reference' => self::REFERENCE, 'approved_at' => Workflows::now()]);
            $this->audit('reporting.group_linked', 'reporting-group:'.$id, ['unit' => $units[$unit]]);
            $this->audit('directory.group_approved', 'reporting-group:'.$id, ['unit' => $units[$unit]]);
            $this->added[] = "Entra group $name for $unit, approved for the directory";
        }
    }

    private function access(array $units): void
    {
        [$unit, $name, $group] = self::ACCESS_GROUP;
        $row = DB::table('application_access')->where('unit_id', $units[$unit])->orWhere('group_id', $group)->first();
        if ($row) {
            if ($row->group_id !== $group || (int) $row->unit_id !== $units[$unit]) {
                $this->left[] = "Application access: $unit or $name is already set differently.";
            }
        } elseif (Str::isUuid($tenant = ApplicationAccess::tenant())) {
            $id = DB::table('application_access')->insertGetId(['tenant_id' => $tenant, 'group_id' => $group, 'group_name' => $name, 'unit_id' => $units[$unit],
                'mode' => 'monitor', 'interval_minutes' => 15, 'max_age_hours' => 24, 'revision' => 1, 'reference' => self::REFERENCE,
                'changed_by' => $this->actor->id, 'changed_at' => Workflows::now()]);
            $this->audit('access.group_added', 'access-group:'.$id, ['unit' => $units[$unit], 'mode' => 'monitor']);
            $this->added[] = "Application access: $name for $unit, monitor only";
        } else {
            $this->left[] = 'Entra is not set up here, so application access was not set.';
        }
    }

    private function roles(): void
    {
        // The Advisor role itself comes with the migrations.
        $advisor = DB::table('roles')->where('code', 'advisor')->whereNull('deleted_at')->value('id');
        if (! $advisor || DB::table('role_permissions')->where('role_id', $advisor)->where('module', 'my_leave')->where('can_read', true)->exists()) {
            $this->left[] = 'The Advisor role is missing or can use My leave. No login was changed to it.';
        } else {
            foreach (self::ADVISORS as $name => $mail) {
                $person = $this->person($mail);
                $logins = User::whereNull('deleted_at')->where(fn ($q) => $q->whereRaw('LOWER(username) = ?', [$mail])
                    ->when($person, fn ($q) => $q->orWhere('employee_id', (string) $person->employee_id)))->get();
                if ($logins->isEmpty()) {
                    $this->left[] = "$name has no login yet. Give it the Advisor role.";
                }
                foreach ($logins as $login) {
                    if ($login->role === 'officer') {
                        $login->update(['role' => 'advisor']);
                        DB::table('sessions')->where('user_id', $login->id)->delete(); // applies from the next sign-in
                        $this->audit('user.updated', 'user:'.$login->username, ['changed' => ['role'], 'role' => 'advisor']);
                        $this->added[] = "$name: Advisor role";
                    } elseif ($login->role !== 'advisor') {
                        $this->left[] = "$name has the role {$login->role}, not Advisor.";
                    }
                }
            }
        }
        // Whoever drafts a workflow cannot publish it, so a role that only publishes is needed.
        if (! DB::table('roles')->where('code', 'workflow_publisher')->exists()) {
            $id = DB::table('roles')->insertGetId(['code' => 'workflow_publisher', 'name' => 'Workflow Publishing Administrator',
                'description' => 'Checks and publishes approval workflows that someone else drafted.', 'scope' => 'organisation', 'built_in' => false]);
            DB::table('role_permissions')->insert(['role_id' => $id, 'module' => 'workflows', 'can_create' => false, 'can_read' => true, 'can_update' => true, 'can_delete' => false]);
            $this->audit('role.created', 'role:workflow_publisher');
            $this->added[] = 'Role: Workflow Publishing Administrator';
        }
        if (! DB::table('settings')->where('key', Workflows::SECOND_PERSON)->exists()) {
            app(Workflows::class)->setSecondPerson(true, $this->actor);
            $this->added[] = 'A second person must publish workflows';
        }
        if (! User::where('active', true)->where('role', 'workflow_publisher')->exists()) {
            $this->left[] = 'Nobody has the Workflow Publishing Administrator role yet.';
        }
    }

    private function workflow(int $icts): void
    {
        $parties = app(Parties::class);
        $ids = [];
        foreach (self::PARTIES as $name => [$kind, $members]) {
            $party = DB::table('approval_parties')->where(['unit_id' => $icts, 'name' => $name])->first();
            if ($party && (! $party->active || $party->kind !== $kind)) {
                $this->left[] = "$name is closed or of another kind, so the workflow was not drafted.";

                return;
            }
            $ids[$name] = $party ? (int) $party->id : $parties->create($icts, $kind, $name, $this->actor);
            $party || $this->added[] = ucfirst($kind).": $name";
            foreach ($members as $mail) {
                $person = $this->person($mail);
                // Someone whose time in it was ended stays out.
                if (! $person || DB::table('approval_party_members')->where(['party_id' => $ids[$name], 'employee_id' => (string) $person->employee_id])->exists()) {
                    $person || $this->left[] = "$name: no staff record yet for ".collect(self::STAFF)->firstWhere(1, $mail)[0].'.';

                    continue;
                }
                try {
                    $parties->add($ids[$name], (string) $person->employee_id, \App\Models\ActingSupervisor::today(), null, self::REFERENCE, $this->actor);
                    $this->added[] = "$name: {$person->display_name}";
                } catch (WorkflowException $e) {
                    $this->left[] = "$name: {$person->display_name} was not added. ".$e->getMessage();
                }
            }
        }

        $annual = DB::table('leave_types')->where('code', 'annual')->where('active', true)->value('id');
        if (! $annual) {
            $this->left[] = 'There is no active Annual leave type, so the workflow was not drafted.';

            return;
        }
        $steps = array_map(fn ($s) => ['name' => $s[0], 'who' => 'team', 'party_id' => $ids[$s[1]], 'action' => $s[2],
            'skip_party_id' => $s[3] ? $ids[$s[3]] : null, 'leave_type_id' => (int) $annual, 'remind_days' => 1], self::STEPS);
        $workflows = app(Workflows::class);
        $same = fn (int $route) => $workflows->steps($route)->map(fn ($s) => [$s->who, (int) $s->party_id, $s->action, (int) $s->skip_party_id, (int) $s->leave_type_id])->all()
            === array_map(fn ($s) => [$s['who'], $s['party_id'], $s['action'], (int) $s['skip_party_id'], $s['leave_type_id']], $steps);
        foreach (DB::table('approval_routes')->where(['request_type' => 'leave', 'unit_id' => $icts])->whereIn('status', ['draft', 'published'])->get() as $route) {
            if (! $same((int) $route->id)) {
                $this->left[] = "ICTS already has a {$route->status} leave workflow (version {$route->version}) with other steps.";
            } elseif ($route->status === 'draft') {
                $this->left[] = 'The Annual Leave workflow is a draft. Try it, then publish it.';
            }
            $exists = true;
        }
        if (isset($exists)) {
            return;
        }
        try {
            $draft = $workflows->draft('leave', $icts, $this->actor);
            $workflows->save($draft, $steps, (int) $workflows->find($draft)->revision, $this->actor);
            $this->added[] = 'Annual Leave workflow for ICTS, as a draft';
            $this->left[] = 'The Annual Leave workflow is a draft. Try it, then publish it.';
        } catch (WorkflowException $e) {
            $this->left[] = 'The Annual Leave workflow was not drafted. '.$e->getMessage();
        }
    }
}
