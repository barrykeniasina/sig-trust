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

    /** Suggestions are hints. Only a reviewed, still-eligible pair can be saved. */
    public function candidates(array $state, string $oid, User $actor, bool $lock = false): array
    {
        $chart = $state['chart'];
        if ($state['demo'] || ! $chart || $state['failure'] || ! $state['success']
            || strtotime($state['success']) < now()->timestamp - ($state['interval'] + 2) * 60) {
            $this->reject('Refresh Reporting lines from Entra before reviewing matches.');
        }
        $person = $chart['connected'][$oid] ?? $chart['unresolved'][$oid] ?? null;
        $identity = $chart['directory'][$oid] ?? null;
        if (! $person || ! $identity || ! isset($this->review->members($state, $actor)[$oid]) || ! empty($identity['disabled']) || ! empty($identity['conflict'])
            || in_array('conflicting_records', $person['issues'], true)) {
            $this->reject('This identity is unavailable or has conflicting directory records.');
        }
        if (DB::table('directory_links')->where('tenant_id', $chart['tenant'])->where('object_id', $oid)->exists()
            || Employee::where('entra_object_id', $oid)->exists() || User::where('entra_object_id', $oid)->exists()) {
            $this->reject('This identity already has a link. Reload the directory.');
        }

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
                $id = DB::table('directory_links')->insertGetId([
                    'tenant_id' => $state['chart']['tenant'], 'object_id' => $data['object_id'],
                    'employee_id' => $match['employee'], 'user_id' => $data['user_id'],
                    'approval_reference' => $data['approval_reference'], 'created_by' => $actor->id,
                    'created_at' => now()->format('Y-m-d H:i:s.v'),
                ]);
                Audit::record(Audit::actorFor($actor), 'directory.linked', 'directory-link:'.$id,
                    ['employee' => $match['employee'], 'user_id' => $data['user_id'], 'approval' => $data['approval_reference']]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->reject('An identity, employee or account is already linked. Reload the directory.');
        }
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
