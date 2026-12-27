<?php

namespace App\Services\Identity;

use App\Models\Employee;
use App\Models\User;
use App\Services\Organisation\OrgStructure;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Who may use Workforce: one Entra security group per ministry, and one for people who cover the
 * whole of government (unit_id null). A person needs the group of their own ministry. The ministry
 * comes from the employee record; an access group never places anyone.
 *
 * Monitor only: it records what each sign-in would have met and never refuses one. There is no
 * enforcing mode here yet.
 */
final class ApplicationAccess
{
    public const MODES = ['off', 'monitor'];

    public const EMERGENCY = 'access.emergency_user_id';

    private const KEEP_DAYS = 90;

    /** @var array<int, array> member lists already decrypted, by row and time of reading */
    private array $lists = [];

    public function __construct(private EntraClient $entra, private OrgStructure $org) {}

    public static function tenant(): string
    {
        return strtolower((string) (config('reporting.tenant_id') ?: config('attendance.entra.tenant_id')));
    }

    /** @return Collection<int, object> every access group, the whole-of-government one first */
    public function groups(): Collection
    {
        return DB::table('application_access')->orderBy('id')->get()
            ->sortBy(fn ($g) => $g->unit_id === null ? '' : $this->org->path((int) $g->unit_id))->values();
    }

    public function group(int $id): ?object
    {
        return DB::table('application_access')->where('id', $id)->first();
    }

    /** Ministries: active units with nothing above them. @return Collection<int, \App\Models\Department> */
    public function ministries(): Collection
    {
        return $this->org->units()->filter(fn ($u) => $u->parent_id === null && $u->active);
    }

    private function ministryOf(int|string|null $unit): ?int
    {
        $chain = $this->org->chain($unit === null ? null : (int) $unit);

        return $chain ? (int) end($chain)->id : null;
    }

    public function emergency(): ?int
    {
        $id = DB::table('settings')->where('key', self::EMERGENCY)->value('value');

        return $id ? (int) $id : null;
    }

    public function setEmergency(?int $user, string $reference, User $actor): void
    {
        DB::transaction(function () use ($user, $reference, $actor) {
            $before = $this->emergency();
            DB::table('settings')->updateOrInsert(['key' => self::EMERGENCY], ['value' => (string) $user, 'updated_by' => $actor->username, 'updated_at' => self::now()]);
            Audit::record(Audit::actorFor($actor), 'access.emergency_changed', 'application:workforce', ['before' => $before, 'after' => $user, 'reference' => $reference]);
        });
    }

    /** Read a group now, without saving anything. */
    public function test(string $group): array
    {
        if (self::tenant() === '') {
            throw new EntraException('ENTRA_NOT_SET_UP');
        }
        try {
            $found = $this->entra->forReporting()->accessGroup($group);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new EntraException('GRAPH_UNAVAILABLE');
        }
        if (! $found['security']) {
            throw new EntraException('NOT_SECURITY_GROUP');
        }

        return $found;
    }

    /** @param array{unit_id: ?int, group_id: string, mode: string, interval_minutes: int, max_age_hours: int, reference: string} $data */
    public function add(array $data, User $actor): int
    {
        if ($data['unit_id'] !== null && ! $this->ministries()->has($data['unit_id'])) {
            throw new EntraException('NOT_A_MINISTRY');
        }
        $data['group_id'] = strtolower($data['group_id']);
        $this->free($data, null);
        $found = $this->test($data['group_id']);

        return $this->unique(fn () => DB::transaction(function () use ($data, $actor, $found) {
            $id = DB::table('application_access')->insertGetId($data + ['revision' => 1] + $this->stamp($actor) + $this->identity($found, null));
            $this->audit($actor, 'access.group_added', $id, ['after' => $this->loggable($data), 'reference' => $data['reference']]);

            return $id;
        }));
    }

    /** @param array{group_id: string, mode: string, interval_minutes: int, max_age_hours: int, reference: string, revision: int} $data */
    public function save(int $id, array $data, User $actor): void
    {
        $data['group_id'] = strtolower($data['group_id']);
        $row = $this->group($id) ?? throw new EntraException('NOT_FOUND');
        $this->free(['unit_id' => $row->unit_id] + $data, $id);
        // A different group is checked in Entra first, and its name is taken from there.
        $found = $row->group_id === $data['group_id'] && $row->tenant_id === self::tenant() ? null : $this->test($data['group_id']);
        $this->unique(fn () => DB::transaction(function () use ($id, $data, $actor, $found) {
            $row = DB::table('application_access')->where('id', $id)->lockForUpdate()->first();
            if (! $row || (int) $row->revision !== $data['revision']) {
                throw new EntraException('CHANGED_MEANWHILE');
            }
            DB::table('application_access')->where('id', $id)->update(
                ['revision' => $data['revision'] + 1] + $data + $this->stamp($actor) + ($found ? $this->identity($found, null) : []));
            $this->audit($actor, 'access.group_changed', $id, ['before' => $this->loggable((array) $row), 'after' => $this->loggable($data), 'reference' => $data['reference']]);
        }));
    }

    public function remove(int $id, string $reference, User $actor): void
    {
        DB::transaction(function () use ($id, $reference, $actor) {
            $row = DB::table('application_access')->where('id', $id)->lockForUpdate()->first() ?? throw new EntraException('NOT_FOUND');
            DB::table('application_access')->where('id', $id)->delete();
            $this->audit($actor, 'access.group_removed', $id, ['before' => $this->loggable((array) $row), 'reference' => $reference]);
        });
    }

    /** One group per ministry, and a group serves one ministry. */
    private function free(array $data, ?int $except): void
    {
        foreach ($this->groups() as $g) {
            if ((int) $g->id === $except) {
                continue;
            }
            if ($g->group_id === $data['group_id']) {
                throw new EntraException('GROUP_IN_USE');
            }
            if ($except === null && ($g->unit_id === null ? null : (int) $g->unit_id) === $data['unit_id']) {
                throw new EntraException('MINISTRY_HAS_GROUP');
            }
        }
    }

    private function unique(callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw new EntraException('CHANGED_MEANWHILE');
        }
    }

    private function stamp(User $actor): array
    {
        return ['changed_by' => $actor->id, 'changed_at' => self::now()];
    }

    private function identity(array $found, ?array $before): array
    {
        return ['tenant_id' => self::tenant(), 'group_name' => mb_substr($found['name'], 0, 256)] + $this->result($found, $before);
    }

    private function loggable(array $row): array
    {
        return array_intersect_key($row, array_flip(['unit_id', 'group_id', 'mode', 'interval_minutes', 'max_age_hours']));
    }

    private function audit(User $actor, string $action, int $id, array $data): void
    {
        Audit::record(Audit::actorFor($actor), $action, 'access-group:'.$id, $data);
    }

    /** Read every group that is due. @return array<int, string> failures by group */
    public function syncDue(): array
    {
        $failed = [];
        foreach ($this->groups() as $row) {
            if ($row->mode !== 'off' && (! $row->attempted_at || self::time($row->attempted_at) <= now()->timestamp - $row->interval_minutes * 60)
                && ($failure = $this->sync((int) $row->id, 'system:scheduler', true))) {
                $failed[(int) $row->id] = $failure;
            }
        }
        DB::table('access_checks')->where('created_at', '<', now()->subDays(self::KEEP_DAYS)->format('Y-m-d H:i:s.v'))->delete();

        return $failed;
    }

    /** @return ?string why it failed. The last complete list is then kept. */
    public function sync(int $id, string $actor, bool $quiet = false): ?string
    {
        $lock = Cache::store(app()->environment('testing') ? 'array' : 'database')->lock('application-access:sync:'.$id, 300);
        if (! $lock->get()) {
            return $quiet ? null : 'SYNC_RUNNING';
        }
        try {
            $row = $this->group($id) ?? throw new EntraException('NOT_FOUND');
            $failure = null;
            $before = $this->snapshot($row);
            try {
                if ($row->tenant_id !== self::tenant()) {
                    throw new EntraException('TENANT_CHANGED');
                }
                $found = $this->test($row->group_id);
                // An emptied group is far more often a sync fault than a decision to remove everyone.
                if (! $found['members'] && $before['members']) {
                    throw new EntraException('GROUP_EMPTY');
                }
                $set = $this->identity($found, $before);
            } catch (\Throwable $e) {
                $failure = $e instanceof EntraException ? $e->reason : 'GRAPH_UNAVAILABLE';
                $set = ['attempted_at' => self::now(), 'failure' => mb_substr($failure, 0, 40)];
            }
            // Settings saved while Entra was being read win.
            $saved = DB::table('application_access')->where('id', $id)->where('revision', $row->revision)->update($set);
            $added = $failure ? [] : array_diff_key($found['members'], $before['members']);
            $gone = $failure ? [] : array_diff_key($before['members'], $found['members']);
            if ($saved && (! $quiet || $added || $gone || $failure !== $row->failure)) {
                Audit::record($actor, $failure ? 'access.sync_failed' : 'access.synced', 'access-group:'.$id, $failure ? ['reason' => $failure]
                    : ['members' => count($found['members']), 'added' => array_keys($added), 'removed' => array_keys($gone)]);
            }

            return $failure;
        } finally {
            $lock->release();
        }
    }

    private function result(array $found, ?array $before): array
    {
        $now = self::now();
        $removed = array_filter($before['removed'] ?? [], fn ($r) => self::time($r['at']) > now()->subDays(self::KEEP_DAYS)->timestamp);
        foreach ($before['members'] ?? [] as $id => $m) {
            $removed[$id] = ['name' => $m['name'], 'at' => $now];
        }

        return ['attempted_at' => $now, 'synced_at' => $now, 'failure' => null, 'snapshot' => Crypt::encrypt([
            'members' => $found['members'], 'removed' => array_diff_key($removed, $found['members']),
            'nested' => $found['nested'], 'other' => $found['other'], 'synced' => $found['synced']])];
    }

    private function snapshot(object $row): array
    {
        return $this->lists[$row->id.'|'.md5((string) $row->snapshot)] ??= $row->snapshot ? Crypt::decrypt($row->snapshot)
            : ['members' => [], 'removed' => [], 'nested' => 0, 'other' => 0, 'synced' => false];
    }

    public function syncWarnings(): int
    {
        return DB::table('application_access')->where('mode', 'monitor')
            ->get(['synced_at', 'failure', 'tenant_id', 'max_age_hours'])
            ->filter(fn ($group) => $group->failure || $this->stale($group))->count();
    }

    /** Is the last complete list too old, or from another tenant, to rely on? */
    private function stale(object $row): bool
    {
        return ! $row->synced_at || $row->tenant_id !== self::tenant() || self::time($row->synced_at) < now()->timestamp - $row->max_age_hours * 3600;
    }

    /**
     * What this account would meet if its ministry's group were enforced. Works on data already loaded.
     *
     * @param  Collection<int, object>  $groups  the groups being monitored
     * @return array{0: string, 1: string, 2: ?string, 3: ?int} outcome, reason, Entra object ID, ministry
     */
    private function decide(User $user, Collection $groups, ?int $emergency, ?string $linked, ?Employee $employee): array
    {
        $ministry = $this->ministryOf($employee?->department_id ?? $user->department_id);
        // An identity from Microsoft sign-in counts only if it comes from the same tenant.
        $signed = $user->entra_object_id && strtolower((string) config('attendance.entra.tenant_id')) === self::tenant()
            ? strtolower($user->entra_object_id) : null;
        $id = $signed ?? $linked;
        $say = fn (string $outcome, string $reason) => [$outcome, $reason, $id, $ministry];

        if ($emergency !== null && $emergency === (int) $user->id && $user->role === Modules::LOCKED_ROLE && $user->auth_source === 'local') {
            return $say('allowed', 'EMERGENCY');
        }
        $own = $groups->first(fn ($g) => $g->unit_id !== null && (int) $g->unit_id === $ministry);
        $central = $groups->firstWhere('unit_id', null);
        $in = fn (?object $g) => $g && $id !== null && isset($this->snapshot($g)['members'][$id]);
        // The whole-of-government group is enough for any ministry. Otherwise the person's own ministry decides.
        $group = $in($central) ? $central : $own;
        if (! $group && $ministry !== null) {
            return $say('not_started', 'MINISTRY_NOT_STARTED');
        }
        if ($signed !== null && $linked !== null && $signed !== $linked) {
            return $say('denied', 'IDENTITY_CONFLICT');
        }
        if ($id === null) {
            return $say('denied', 'NO_ENTRA_IDENTITY');
        }
        $group ??= $central;
        if ($group && $this->stale($group)) {
            return $say('unverified', $group->synced_at ? 'LIST_TOO_OLD' : 'NEVER_SYNCED');
        }
        if (! $in($group)) {
            $elsewhere = $groups->first(fn ($g) => $g !== $group && $g !== $central && $in($g));

            return match (true) {
                // Without a unit the ministry is unknown, so HR has to place or link the person first.
                $elsewhere && $ministry === null => $say('pending', $linked === null ? 'NOT_LINKED' : 'NO_MINISTRY'),
                (bool) $elsewhere => $say('denied', 'OTHER_MINISTRY'),
                $group && isset($this->snapshot($group)['removed'][$id]) => $say('denied', 'REMOVED'),
                default => $say('denied', 'NOT_MEMBER'),
            };
        }

        return match (true) {
            ! $this->snapshot($group)['members'][$id]['enabled'] => $say('denied', 'DISABLED_IN_ENTRA'),
            $linked === null => $say('pending', 'NOT_LINKED'),
            ! $employee || ! self::working($employee) => $say('denied', 'EMPLOYEE_INACTIVE'),
            default => $say('allowed', $group === $central ? 'CENTRAL_MEMBER' : 'MEMBER'),
        };
    }

    private static function working(Employee $e): bool
    {
        return $e->employment_status === 'active' && $e->status_hold === null;
    }

    /** Record what this sign-in would have met. A fault here must never stop anyone signing in. */
    public function observe(User $user, string $method): void
    {
        try {
            $groups = $this->groups()->where('mode', 'monitor')->values();
            if ($groups->isEmpty()) {
                return;
            }
            $link = $user->employee_id === null ? null : DB::table('directory_links')
                ->where(['tenant_id' => self::tenant(), 'employee_id' => $user->employee_id])->value('object_id');
            [$outcome, $reason, , $ministry] = $this->decide($user, $groups, $this->emergency(), $link ? strtolower($link) : null,
                $user->employee_id === null ? null : Employee::find($user->employee_id));
            if ($outcome === 'not_started') {
                return; // their ministry is not being monitored
            }
            $group = $groups->first(fn ($g) => $g->unit_id !== null && (int) $g->unit_id === $ministry) ?? $groups->firstWhere('unit_id', null);
            DB::table('access_checks')->insert(['user_id' => $user->id, 'username' => mb_substr($user->username, 0, 100), 'method' => $method,
                'outcome' => $outcome, 'reason' => $reason, 'unit_id' => $ministry, 'synced_at' => $group?->synced_at, 'created_at' => self::now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** One group beside Workforce: who is ready, what is missing, and its ministry's accounts that would be refused. */
    public function compare(object $row): array
    {
        $snapshot = $this->snapshot($row);
        $unit = $row->unit_id === null ? null : (int) $row->unit_id;
        // This group is judged as if it were monitored, even while it is off.
        $groups = $this->groups()->map(fn ($g) => $g->id == $row->id ? $row : $g)->filter(fn ($g) => $g->mode === 'monitor' || $g->id == $row->id)->values();
        $emergency = $this->emergency();
        $links = DB::table('directory_links')->where('tenant_id', $row->tenant_id)->get()
            ->mapWithKeys(fn ($l) => [strtolower($l->object_id) => (string) $l->employee_id])->all();
        $linkOf = array_flip($links);
        $users = User::with('roleRecord')->orderBy('username')->get();
        $employees = Employee::whereIn('employee_id', $users->pluck('employee_id')->filter()->merge(array_values($links))->unique())->get()
            ->keyBy(fn ($e) => (string) $e->employee_id);
        $bosses = Employee::whereIn('employee_id', $employees->pluck('supervisor_id')->filter()->unique())->pluck('display_name', 'employee_id');
        $byEmployee = $users->filter(fn ($u) => $u->employee_id !== null)->groupBy(fn ($u) => (string) $u->employee_id);
        $decided = [];
        foreach ($users->where('active', true) as $u) {
            $e = $u->employee_id === null ? null : (string) $u->employee_id;
            $decided[$u->id] = $this->decide($u, $groups, $emergency, $e === null ? null : ($linkOf[$e] ?? null), $e === null ? null : ($employees[$e] ?? null));
        }
        $power = fn (?User $u) => $u && ! in_array($u->scope(), ['own', 'team'], true) ? ($u->roleRecord?->name ?? $u->role) : null;

        $members = [];
        foreach ($snapshot['members'] as $id => $m) {
            $employee = isset($links[$id]) ? ($employees[$links[$id]] ?? null) : null;
            $logins = $employee ? ($byEmployee[(string) $employee->employee_id] ?? collect()) : $users->filter(fn ($u) => strtolower((string) $u->entra_object_id) === $id);
            $login = $logins->firstWhere('active', true);
            $members[] = ['id' => $id, 'name' => $m['name'], 'mail' => $m['mail'],
                'employee' => $employee ? ['id' => (string) $employee->employee_id, 'name' => $employee->display_name] : null,
                'unit' => $employee?->department_id ? $this->org->path((int) $employee->department_id) : null,
                'login' => $login?->username, 'supervisor' => $employee?->supervisor_id ? ($bosses[$employee->supervisor_id] ?? null) : null,
                'privileged' => $power($login),
                'issues' => array_keys(array_filter([
                    'disabled' => ! $m['enabled'],
                    'conflict' => $login && ($decided[$login->id][1] ?? null) === 'IDENTITY_CONFLICT',
                    'no_employee' => ! $employee,
                    'employee_inactive' => $employee && ! self::working($employee),
                    'other_ministry' => $employee?->department_id && $unit !== null && $this->ministryOf($employee->department_id) !== $unit,
                    'no_unit' => $employee && ! $employee->department_id,
                    'no_login' => $employee && ! $login,
                    'no_supervisor' => $employee && ! $employee->supervisor_id,
                ]))];
        }
        usort($members, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        $outside = [];
        foreach ($users->where('active', true) as $u) {
            [$outcome, $reason, $id, $ministry] = $decided[$u->id];
            // Accounts that belong to no ministry are listed with the whole-of-government group, or here if there is none.
            $here = $ministry === $unit || ($ministry === null && ! $groups->contains(fn ($g) => $g->unit_id === null));
            if ($here && ! in_array($outcome, ['allowed', 'not_started'], true) && ($id === null || ! isset($snapshot['members'][$id]))) {
                $outside[] = ['username' => $u->username, 'name' => $u->display_name, 'role' => $u->roleRecord?->name ?? $u->role,
                    'privileged' => $power($u) !== null, 'employee_id' => $u->employee_id, 'central' => $ministry === null, 'outcome' => $outcome, 'reason' => $reason];
            }
        }

        return ['members' => $members, 'outside' => $outside, 'removed' => array_values($snapshot['removed']),
            'nested' => $snapshot['nested'], 'other' => $snapshot['other'], 'from_ad' => $snapshot['synced'], 'stale' => $this->stale($row)];
    }

    /** For the list of groups: how many people, without comparing them. */
    public function size(object $row): int
    {
        return count($this->snapshot($row)['members']);
    }

    public static function now(): string
    {
        return now()->format('Y-m-d H:i:s.v');
    }

    private static function time(string $at): int
    {
        return Carbon::parse($at)->timestamp;
    }
}
