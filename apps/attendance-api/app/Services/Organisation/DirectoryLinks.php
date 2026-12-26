<?php

namespace App\Services\Organisation;

use App\Models\Employee;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DirectoryLinks
{
    public function __construct(private readonly OrgStructure $org, private readonly DirectoryReview $review) {}

    /** @return list<int> units with an approved group, and those below them, where the module is on */
    public function units(?User $actor = null): array
    {
        $roots = array_column(app(ReportingGroups::class)->directoryLinks(), 'unit_id');
        $units = array_unique(array_merge([], ...array_map(fn ($id) => $this->org->subtreeIds($id), $roots)));

        return array_values(array_intersect($units,
            $actor ? ReportingAccess::units($actor) : app(UnitModules::class)->units('directory')));
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['link' => $message]);
    }

    private function unlinkedMember(array $state, string $oid, User $actor): array
    {
        $chart = $state['chart'];
        if ($state['demo'] || ! $chart || $state['failure'] || ! $state['success']
            || strtotime($state['success']) < now()->timestamp - ($state['interval'] + 2) * 60) {
            $this->reject('Refresh Reporting lines from Entra before reviewing matches.');
        }
        $person = $chart['connected'][$oid] ?? $chart['unresolved'][$oid] ?? null;
        $identity = $chart['directory'][$oid] ?? null;
        $member = $this->review->members($state, $actor)[$oid] ?? null;
        if (! $person || ! $identity || ! $member || ! empty($identity['disabled']) || ! empty($identity['conflict'])
            || in_array('conflicting_records', $person['issues'], true)) {
            $this->reject('This identity is unavailable or has conflicting directory records.');
        }
        if (DB::table('directory_links')->where('tenant_id', $chart['tenant'])->where('object_id', $oid)->exists()
            || Employee::where('entra_object_id', $oid)->exists() || User::where('entra_object_id', $oid)->exists()) {
            $this->reject('This identity already has a link. Reload the directory.');
        }

        return $member;
    }

    /** Suggestions are hints. Only a reviewed, still-eligible pair can be saved. */
    public function candidates(array $state, string $oid, User $actor, bool $lock = false): array
    {
        $person = $this->unlinkedMember($state, $oid, $actor);
        $chart = $state['chart'];
        $identity = $chart['directory'][$oid];
        $staff = Employee::whereIn('department_id', $this->units($actor))->whereNull('status_hold')
            ->where('employment_status', 'active')->whereNull('entra_object_id')
            ->whereNotIn('employee_id', DB::table('directory_links')->select('employee_id'))
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('employee_id')
            ->get(['employee_id', 'display_name', 'email', 'position_title', 'department_id']);
        $accounts = User::whereInList('employee_id', $staff->pluck('employee_id')->all())
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'employee_id', 'username', 'role', 'active', 'deleted_at', 'entra_object_id'])
            ->groupBy('employee_id');
        $email = strtolower(trim($identity['mail'] ?? ''));
        $number = trim($identity['employeeId'] ?? '');
        $options = [];
        foreach ($staff as $employee) {
            $users = $accounts->get($employee->employee_id, collect());
            $account = $users->first();
            if ($users->count() > 1 || ($account && (! $account->active || $account->deleted_at || $account->entra_object_id))) {
                continue;
            }
            $hints = [];
            if ($email !== '' && strtolower(trim((string) $employee->email)) === $email) {
                $hints[] = 'Work email';
            }
            if ($number !== '' && strcasecmp($number, $employee->employee_id) === 0) {
                $hints[] = 'Employee number';
            }
            $option = [
                'employee' => $employee->employee_id, 'name' => $employee->display_name,
                'email' => $employee->email, 'title' => $employee->position_title, 'hints' => $hints,
                'unit' => $this->org->units()->get($employee->department_id)->name,
                'account' => $account ? ['id' => $account->id, 'username' => $account->username, 'role' => $account->role] : null,
            ];
            // Bind the review to the snapshot, person and exact local details shown.
            $option['revision'] = hash('sha256', json_encode([
                $chart['tenant'], $oid, $state['success'], $identity, $person['displayName'], $option,
            ], JSON_THROW_ON_ERROR));
            $options[] = $option;
        }
        usort($options, fn ($a, $b) => count($b['hints']) <=> count($a['hints']));

        return $options;
    }

    public function link(array $state, array $data, User $actor): void
    {
        try {
            DB::transaction(function () use ($state, $data, $actor) {
                $options = $this->candidates($state, $data['object_id'], $actor, true);
                $match = collect($options)->first(fn ($item) => $item['revision'] === $data['revision']);
                if (! $match || $match['employee'] !== $data['employee_id']
                    || ($data['user_id'] !== null && $data['user_id'] !== ($match['account']['id'] ?? null))) {
                    $this->reject('The member, employee or account changed. Review the match again.');
                }
                $this->recordLink($state, $data, $actor, $data['user_id']);
            });
        } catch (UniqueConstraintViolationException) {
            $this->reject('An identity, employee or account is already linked. Reload the directory.');
        }
    }

    private function recordLink(array $state, array $data, User $actor, ?int $userId): void
    {
        $id = DB::table('directory_links')->insertGetId([
            'tenant_id' => $state['chart']['tenant'], 'object_id' => $data['object_id'],
            'employee_id' => $data['employee_id'], 'user_id' => $userId,
            'approval_reference' => $data['approval_reference'], 'created_by' => $actor->id,
            'created_at' => now()->format('Y-m-d H:i:s.v'),
        ]);
        Audit::record(Audit::actorFor($actor), 'directory.linked', 'directory-link:'.$id,
            ['employee' => $data['employee_id'], 'user_id' => $userId, 'approval' => $data['approval_reference']]);
    }

    /** Return only a reason for conflicts, even if the matching record is outside the actor's scope. */
    public function onboarding(array $state, string $oid, User $actor): array
    {
        $member = $this->unlinkedMember($state, $oid, $actor);
        $unit = $member['unitId'] ?? null;
        if (! $unit || ! in_array($unit, $this->units($actor), true)) {
            return ['reason' => 'Review the organisation placement before creating an employee.'];
        }
        $identity = $state['chart']['directory'][$oid];
        $email = strtolower(trim($identity['mail'] ?? ''));
        $name = trim($member['displayName'] ?? '');
        $number = trim($identity['employeeId'] ?? '');
        $title = $member['jobTitle'] ?? null;
        if (! $name || mb_strlen($name) > 200 || mb_strlen($title ?? '') > 200
            || validator(['email' => $email], ['email' => 'required|email:rfc|max:254'])->fails()) {
            return ['reason' => 'Check the name, job title and work email in AD before creating an employee.'];
        }
        foreach ($state['chart']['directory'] as $id => $other) {
            if ($id !== $oid && (strtolower(trim($other['mail'] ?? '')) === $email
                || ($number !== '' && strcasecmp(trim($other['employeeId'] ?? ''), $number) === 0))) {
                return ['reason' => 'Multiple directory members share an email or employee number. Check with HR.'];
            }
        }
        if (Employee::whereRaw('LOWER(email) = ?', [$email])->orWhereRaw('LOWER(display_name) = ?', [mb_strtolower($name)])->exists()
            || User::whereRaw('LOWER(email) = ?', [$email])->orWhereRaw('LOWER(username) = ?', [$email])->exists()) {
            return ['reason' => 'A possible record already exists. Review existing matches or ask HR to check inactive and linked records.'];
        }
        $profile = ['name' => $name, 'email' => $email, 'title' => $title, 'unit' => $this->org->path($unit),
            'unitId' => $unit, 'number' => $number];

        return $profile + ['revision' => hash('sha256', json_encode([
            'onboard', $state['chart']['tenant'], $oid, $state['success'], $profile,
        ], JSON_THROW_ON_ERROR))];
    }

    public function onboard(array $state, array $data, User $actor): void
    {
        try {
            DB::transaction(function () use ($state, $data, $actor) {
                $profile = $this->onboarding($state, $data['object_id'], $actor);
                if (($profile['revision'] ?? null) !== $data['revision']) {
                    $this->reject($profile['reason'] ?? 'The directory or placement changed. Review the member again.');
                }
                $id = $data['employee_id'];
                if ($profile['number'] !== '' && strcasecmp($profile['number'], $id) !== 0) {
                    $this->reject('The employee number differs from Entra. Check with HR before proceeding.');
                }
                foreach ($state['chart']['directory'] as $oid => $identity) {
                    if ($oid !== $data['object_id'] && strcasecmp(trim($identity['employeeId'] ?? ''), $id) === 0) {
                        $this->reject('Check this employee number with HR. It appears on another directory member.');
                    }
                }
                if (Employee::whereRaw('LOWER(employee_id) = ? OR LOWER(hr_reference) = ?', [strtolower($id), strtolower($id)])->exists()
                    || User::where('employee_id', $id)->exists()) {
                    $this->reject('This number is already in use. Review existing matches or check with HR.');
                }
                Employee::create([
                    'employee_id' => $id, 'hr_reference' => $id, 'source' => 'manual', 'employment_status' => 'active',
                    'display_name' => $profile['name'], 'email' => $profile['email'],
                    'department_id' => $profile['unitId'], 'position_title' => $profile['title'],
                ]);
                Audit::record(Audit::actorFor($actor), 'employee.created', 'employee:'.$id,
                    ['source' => 'manual', 'unit' => $profile['unitId'], 'approval' => $data['approval_reference']]);
                $this->recordLink($state, $data, $actor, null);
            });
        } catch (UniqueConstraintViolationException) {
            $this->reject('The employee or link already exists. Review matches again.');
        }
    }

    /**
     * Copy the name and job title from Entra to the linked employee record, and the name to their
     * login. $shown is what the reviewer saw; any difference since then is refused. A title missing
     * in Entra never clears the one recorded here.
     *
     * @param  array{name: string, title: ?string, record_name: string, record_title: ?string, approval_reference: string}  $shown
     */
    public function useDetails(array $state, int $id, array $shown, User $actor): void
    {
        DB::transaction(function () use ($state, $id, $shown, $actor) {
            $chart = $state['chart'];
            if ($state['demo'] || ! $chart || $state['failure'] || ! $state['success']
                || strtotime($state['success']) < now()->timestamp - ($state['interval'] + 2) * 60) {
                $this->reject('Refresh Reporting lines from Entra before copying details.');
            }
            $link = DB::table('directory_links')->where('id', $id)->where('tenant_id', $chart['tenant'])->lockForUpdate()->first();
            $person = $link ? ($chart['connected'][$link->object_id] ?? $chart['unresolved'][$link->object_id] ?? null) : null;
            $identity = $link ? ($chart['directory'][$link->object_id] ?? null) : null;
            if (! $person || ! $identity || ! empty($identity['disabled']) || ! empty($identity['conflict'])
                || in_array('conflicting_records', $person['issues'], true)
                || ! isset($this->review->members($state, $actor)[$link->object_id])) {
                $this->reject('This link is no longer available. Reload the directory.');
            }
            $employee = Employee::whereIn('department_id', $this->units($actor))->whereNull('status_hold')
                ->where('employment_status', 'active')->whereNull('entra_object_id')->lockForUpdate()->find($link->employee_id);
            if (! $employee) {
                $this->reject('This employee record is not active in your organisation.');
            }
            if ($actor->employee_id !== null && (string) $actor->employee_id === (string) $employee->employee_id) {
                $this->reject('Someone else must update your own record.');
            }
            $name = trim((string) $person['displayName']);
            $title = trim((string) ($person['jobTitle'] ?? '')) ?: null;
            if ($name !== $shown['name'] || $title !== $shown['title'] || $employee->display_name !== $shown['record_name']
                || $employee->position_title !== $shown['record_title']) {
                $this->reject('The details changed. Reload the directory and check them again.');
            }
            if ($name === '' || mb_strlen($name) > 200 || mb_strlen((string) $title) > 200) {
                $this->reject('Check the name and job title in AD first.');
            }
            $old = ['name' => $employee->display_name, 'title' => $employee->position_title];
            $new = ['name' => $name, 'title' => $title ?? $employee->position_title];
            if ($old === $new) {
                $this->reject('The employee record already matches Entra.');
            }
            $employee->fill(['display_name' => $new['name'], 'position_title' => $new['title']])->save();
            // Approvals and the leave form show the login's name.
            $logins = $old['name'] === $new['name'] ? 0 : User::where('employee_id', $employee->employee_id)->whereNull('deleted_at')
                ->where('display_name', $old['name'])->update(['display_name' => $new['name']]);
            Audit::record(Audit::actorFor($actor), 'employee.details_from_entra', 'employee:'.$employee->employee_id,
                ['old' => $old, 'new' => $new, 'logins' => $logins, 'snapshot' => $state['success'], 'approval' => $shown['approval_reference']]);
        });
    }

    public function unlink(array $state, int $id, string $reference, User $actor): void
    {
        DB::transaction(function () use ($state, $id, $reference, $actor) {
            $chart = $state['chart'];
            $link = DB::table('directory_links')->where('id', $id)->where('tenant_id', $chart['tenant'] ?? null)
                ->lockForUpdate()->first();
            if (! $link || $state['demo'] || ! isset($this->review->members($state, $actor)[$link->object_id])) {
                $this->reject('This link is no longer available. Reload the directory.');
            }
            DB::table('directory_links')->where('id', $id)->delete();
            Audit::record(Audit::actorFor($actor), 'directory.unlinked', 'directory-link:'.$id,
                ['employee' => $link->employee_id, 'user_id' => $link->user_id, 'approval' => $reference]);
        });
    }
}
