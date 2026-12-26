<?php

namespace App\Services\Organisation;

use App\Models\Employee;
use App\Models\User;
use App\Services\Identity\EntraClient;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SupervisorConfirmation
{
    public function __construct(
        private ReportingSnapshot $snapshot,
        private DirectoryReview $review,
        private EmployeeDirectory $directory,
        private EntraClient $entra,
    ) {}

    private function problem(array $state): ?string
    {
        if (! empty($state['unconfigured'])) {
            return 'No active group is approved for the directory.';
        }
        if (! $state['chart'] || $state['failure'] || ! $state['success']
            || strtotime($state['success']) < now()->timestamp - ($state['interval'] + 2) * 60) {
            return 'A successful directory refresh is required. Refresh Reporting lines or wait for the scheduler.';
        }

        return null;
    }

    public function listing(User $actor): array
    {
        $state = $this->snapshot->current();
        $problem = $this->problem($state);
        $rows = $problem ? [] : $this->rows($state, $actor);
        foreach ($rows as &$row) {
            unset($row['employee'], $row['old'], $row['new']);
        }
        unset($row);

        return ['success' => $state['success'], 'problem' => $problem, 'rows' => array_values($rows)];
    }

    /** Use the review only for visibility. Manager relationships must come from the raw snapshot. */
    private function rows(array $state, User $actor, bool $lock = false): array
    {
        $chart = $state['chart'];
        $visible = $this->review->members($state, $actor);
        $units = ReportingAccess::units($actor);
        $members = collect($this->directory->rows($chart))->keyBy('id')->only(array_keys($visible))
            ->reject(fn ($row) => $row['disabled'] || in_array('link_changed', $row['flags'], true));
        $ownLink = DB::table('directory_links')->where('tenant_id', $chart['tenant'])
            ->where('user_id', $actor->id)->value('object_id');
        $ids = $members->pluck('employeeNumber')->filter()->unique()->values()->all();
        $staff = Employee::whereInList('employee_id', $ids)->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['employee_id', 'display_name', 'department_id', 'supervisor_id', 'supervisor_source', 'employment_status', 'status_hold'])
            ->keyBy('employee_id');
        $oldNames = Employee::whereInList('employee_id', $staff->pluck('supervisor_id')->filter()->unique()->values()->all())
            ->whereIn('department_id', $units)->whereNull('status_hold')->pluck('display_name', 'employee_id');
        $open = DB::table('approval_requests')->where('request_type', 'manager_change')->whereNull('finished_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('applicant_id')->flip();
        $parents = DB::table('employees')->whereNotNull('supervisor_id')->pluck('supervisor_id', 'employee_id')->all();
        $rows = [];
        foreach ($members as $oid => $member) {
            $person = $staff->get($member['employeeNumber']);
            if ($person && ($open->has($person->employee_id) || ! in_array($person->department_id, $units, true))) {
                continue;
            }
            $boss = $members->get($member['manager']);
            $manager = $boss ? $staff->get($boss['employeeNumber']) : null;
            $outside = $manager && ! in_array($manager->department_id, $units, true);
            $old = $person?->supervisor_id;
            $new = $manager?->employee_id;
            if ($old !== null && $old === $new) {
                continue;
            }
            $reason = match (true) {
                ! $person => 'Match the person to an employee record.',
                $actor->employee_id !== null && (string) $actor->employee_id === $person->employee_id,
                $ownLink === $oid,
                ($actor->entra_object_id && strtolower($actor->entra_object_id) === $oid) => 'You cannot confirm your own supervisor.',
                ! $member['manager'] && $member['managerIssue'] !== 'outside_scope' => 'No Entra manager is set.',
                ! $boss || $outside => 'Manager outside the approved directory or your organisation.',
                ! $manager => 'Match the manager to an employee record.',
                $person->status_hold !== null || $manager->status_hold !== null ||
                    $person->employment_status !== 'active' || $manager->employment_status !== 'active' => 'Both employee records must be active.',
                array_diff(array_merge($member['flags'], $boss['flags']), ['supervisor_conflict']) !== [] => 'Resolve the directory conflict first.',
                $old !== null && ! $oldNames->has($old) => 'Current supervisor unavailable in your organisation.',
                $member['managerIssue'] === 'cycle' || $this->loops($person->employee_id, $new, $parents) => 'Circular reporting line.',
                default => null,
            };
            $row = [
                'id' => $oid, 'name' => $member['name'], 'title' => $member['title'],
                'current' => $old !== null ? $oldNames->get($old, 'Outside view') : null,
                'manager' => $outside ? null : ($boss['name'] ?? null), 'reason' => $reason,
                'employee' => $person?->employee_id, 'old' => $old, 'new' => $new,
            ];
            $row['revision'] = $reason ? null : hash_hmac('sha256', json_encode([
                $actor->id, $chart['tenant'], $row, $member['manager'], $person->supervisor_source,
                $member['linkId'], $boss['linkId'], $person->department_id, $manager->department_id,
            ], JSON_THROW_ON_ERROR), config('app.key'));
            $rows[$oid] = $row;
        }

        return $rows;
    }

    private function loops(string $employee, string $manager, array $parents): bool
    {
        $seen = [$employee => true];
        while ($manager !== null) {
            if (isset($seen[$manager])) {
                return true;
            }
            $seen[$manager] = true;
            $manager = $parents[$manager] ?? null;
        }

        return false;
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['rows' => $reason]);
    }

    public function confirm(User $actor, array $data): void
    {
        $this->snapshot->withCurrent(function ($state) use ($actor, $data) {
            if ($problem = $this->problem($state)) {
                $this->reject($problem);
            }
            $selected = $data['rows'];
            $this->validateRows($this->rows($state, $actor), $selected);
            // Only ask Graph about visible, eligible subjects. Never accept a manager ID from the client.
            try {
                $fresh = $this->entra->forReporting()->managers(array_column($selected, 'id'));
            } catch (\App\Services\Identity\EntraException|\Illuminate\Http\Client\ConnectionException) {
                $this->reject('Could not verify managers with Entra. Try again after a successful refresh.');
            }
            $people = $state['chart']['connected'] + $state['chart']['unresolved'];
            DB::transaction(function () use ($actor, $data, $state, $selected, $fresh, $people) {
                // The group approvals or module settings can change during the live check.
                $current = $this->snapshot->current();
                if ($this->problem($current) || $current['chart']['links'] !== $state['chart']['links']
                    || $current['success'] !== $state['success']) {
                    $this->reject('The directory changed. Reload and review again.');
                }
                $rows = $this->rows($current, $actor, true);
                $this->validateRows($rows, $selected);
                foreach ($selected as $item) {
                    $id = $item['id'];
                    $row = $rows[$id];
                    if (strtolower((string) ($fresh[$id] ?? '')) !== $people[$id]['manager']) {
                        $this->reject($row['name'].' has a different manager in Entra. Refresh Reporting lines and review again.');
                    }
                    // Include earlier writes in this transaction when testing the combined batch.
                    $cursor = $row['new'];
                    $seen = [$row['employee'] => true];
                    while ($cursor !== null) {
                        if (isset($seen[$cursor])) {
                            $this->reject($row['name'].' would create a circular reporting line.');
                        }
                        $seen[$cursor] = true;
                        $cursor = DB::table('employees')->where('employee_id', $cursor)->lockForUpdate()->value('supervisor_id');
                    }
                    DB::table('employees')->where('employee_id', $row['employee'])->update([
                        'supervisor_id' => $row['new'], 'supervisor_source' => 'manual', 'updated_at' => now(),
                    ]);
                    Audit::record(Audit::actorFor($actor), 'directory.supervisor_confirmed', 'employee:'.$row['employee'], [
                        'old' => $row['old'], 'new' => $row['new'], 'reference' => $data['reference'], 'refresh' => $state['success'],
                    ]);
                }
            });
        });
    }

    private function validateRows(array $rows, array $selected): void
    {
        foreach ($selected as $i => $item) {
            $row = $rows[$item['id']] ?? null;
            if (! $row || $row['reason'] || ! hash_equals($row['revision'], $item['revision'])) {
                $this->reject('Row '.($i + 1).' changed or is unavailable. Reload and review again.');
            }
            if ($row['old'] !== null && count($selected) !== 1) {
                $this->reject('Replace the existing supervisor for '.$row['name'].' separately.');
            }
        }
    }
}
