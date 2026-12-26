<?php

namespace App\Services\Organisation;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Read-only comparison of the directory snapshot with existing, single-tenant Workforce links. */
final class EmployeeDirectory
{
    public function rows(array $chart): array
    {
        if ($chart['tenant'] === 'demo') {
            return $this->compare($chart, [], []);
        }

        $ids = array_keys($chart['connected'] + $chart['unresolved'] + ($chart['directory'] ?? []));
        $employees = Employee::notDeleted()->whereInList('entra_object_id', $ids)
            ->get(['entra_object_id', 'employee_id', 'employment_status', 'supervisor_id', 'supervisor_source'])
            ->keyBy(fn ($e) => strtolower($e->entra_object_id))->all();
        $accounts = User::whereInList('entra_object_id', $ids)->get(['entra_object_id', 'employee_id', 'active'])
            ->keyBy(fn ($u) => strtolower($u->entra_object_id))->all();

        $links = DB::table('directory_links')->where('tenant_id', $chart['tenant'])
            ->whereInList('object_id', $ids)->get(['id', 'object_id', 'employee_id', 'user_id'])->keyBy('object_id');
        if ($links->isEmpty()) {
            return $this->compare($chart, $employees, $accounts);
        }
        $local = Employee::whereIn('department_id', app(DirectoryLinks::class)->units())
            ->whereInList('employee_id', $links->pluck('employee_id')->all())->whereNull('status_hold')
            ->get(['employee_id', 'employment_status', 'supervisor_id', 'supervisor_source', 'entra_object_id', 'display_name', 'position_title'])->keyBy('employee_id');
        $logins = User::whereIn('id', $links->pluck('user_id')->filter()->all())->whereNull('deleted_at')
            ->get(['id', 'employee_id', 'active', 'entra_object_id'])->keyBy('id');
        $approved = [];
        foreach ($links as $oid => $link) {
            $employee = $local->get($link->employee_id);
            $user = $logins->get($link->user_id);
            $valid = $employee && ! $employee->entra_object_id && ! isset($employees[$oid]) && ! isset($accounts[$oid])
                && (! $link->user_id || ($user && ! $user->entra_object_id && $user->employee_id === $employee->employee_id));
            $approved[$oid] = ['id' => (int) $link->id, 'valid' => $valid];
            if ($valid) {
                $employees[$oid] = $employee;
                if ($user) {
                    $accounts[$oid] = $user;
                }
            }
        }

        return $this->compare($chart, $employees, $accounts, $approved);
    }

    /** @param array<string, Employee> $employees
     *  @param array<string, User> $accounts
     */
    public function compare(array $chart, array $employees, array $accounts, array $approved = []): array
    {
        // Legacy records store only object IDs. Never assume they belong to a different reporting tenant.
        $sameTenant = strtolower((string) config('attendance.entra.tenant_id')) === $chart['tenant'];
        $people = $chart['connected'] + $chart['unresolved'];
        $directory = $chart['directory'] ?? [];
        $rows = [];
        foreach ($people + $directory as $id => $person) {
            $extra = $directory[$id] ?? [];
            $disabled = $extra['disabled'] ?? false;
            $verified = $approved[$id]['valid'] ?? $sameTenant;
            $employee = $verified ? ($employees[$id] ?? null) : null;
            $account = $verified ? ($accounts[$id] ?? null) : null;
            $flags = [];
            if (isset($approved[$id]) && ! $verified) {
                $flags[] = 'link_changed';
            } elseif (! $verified && (isset($employees[$id]) || isset($accounts[$id]))) {
                $flags[] = 'tenant_unverified';
            }
            if (($extra['conflict'] ?? false) || in_array('conflicting_records', $person['issues'] ?? [], true)) {
                $flags[] = 'directory_conflict';
            }
            if ($account && $account->employee_id !== $employee?->employee_id) {
                $flags[] = 'account_conflict';
            }
            $manager = $person['manager'] ?? null;
            $managerEmployee = $manager && ($approved[$manager]['valid'] ?? $sameTenant) ? ($employees[$manager] ?? null) : null;
            $supervisor = null;
            if ($employee?->supervisor_id && ! $disabled) {
                $supervisor = $managerEmployee
                    ? ($employee->supervisor_id === $managerEmployee->employee_id ? 'matches' : 'differs')
                    : 'unverified';
                if ($supervisor === 'differs') {
                    $flags[] = 'supervisor_conflict';
                }
            }
            $rows[] = [
                'id' => $id, 'name' => $person['displayName'], 'disabled' => $disabled,
                'email' => $extra['mail'] ?? null, 'entraNumber' => $extra['employeeId'] ?? null,
                'title' => $person['jobTitle'] ?? null,
                'manager' => $manager, 'managerIssue' => $person['issues']['manager'] ?? null,
                'reports' => $person['reports'] ?? [], 'employeeNumber' => $employee?->employee_id,
                'employment' => $employee?->employment_status,
                'account' => $account ? ($account->active ? 'active' : 'inactive') : null,
                'supervisor' => $supervisor, 'supervisorSource' => $employee?->supervisor_source,
                'flags' => $flags, 'linkId' => $approved[$id]['id'] ?? null,
                // Only for approved links: what the employee record says, to compare with Entra.
                'record' => $employee && isset($approved[$id]) ? ['name' => $employee->display_name, 'title' => $employee->position_title] : null,
            ];
        }

        return $rows;
    }
}
