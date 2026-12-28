<?php

namespace App\Services\Microsoft;

use App\Models\Employee;
use App\Models\User;
use App\Services\Identity\ApplicationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Resolve Object IDs in both directions. Names, email and group membership never grant access. */
final class CalendarRoster
{
    public static function tenantMatches(): bool
    {
        $tenant = strtolower((string) config('attendance.mail.tenant_id'));
        $entra = strtolower((string) config('attendance.entra.tenant_id')) ?: ApplicationAccess::tenant();

        return ! $tenant || ! $entra || $tenant === $entra;
    }

    /** Personal pages need just one employee plus a reverse check of the same identity. */
    public function mailbox(string $id): ?string
    {
        $candidate = $this->rows($id)[$id]['mailbox'] ?? null;
        if (! $candidate) {
            return null;
        }

        return ($this->rows($id, $candidate)[$id]['mailbox'] ?? null) === $candidate ? $candidate : null;
    }

    /** Bulk for reports, or recheck one scheduled mailbox just before contacting Graph. */
    public function rows(?string $employee = null, ?string $expected = null): array
    {
        $tenant = strtolower((string) config('attendance.mail.tenant_id')) ?: ApplicationAccess::tenant();
        $owners = $identities = $disabled = [];
        $link = static function ($id, $oid) use (&$owners, &$identities) {
            if ($id !== null && $oid) {
                $oid = strtolower($oid);
                $owners[$oid][$id] = true;
                $identities[$id][$oid] = true;
            }
        };
        $scope = static function ($query, string $field) use ($employee, $expected) {
            if ($employee !== null) {
                $query->where(fn ($q) => $q->where('employee_id', $employee)
                    ->when($expected !== null, fn ($q) => $q->orWhereRaw("LOWER($field) = ?", [$expected])));
            }
            return $query;
        };
        $staff = $scope(Employee::query(), 'entra_object_id')
            ->get(['employee_id', 'display_name', 'employment_status', 'status_hold', 'entra_object_id']);
        foreach ($staff as $e) {
            $link($e->employee_id, $e->entra_object_id);
        }
        $users = $scope(User::whereNotNull('entra_object_id'), 'entra_object_id');
        foreach ($users->get(['employee_id', 'entra_object_id', 'active']) as $u) {
            if ($u->active) {
                $link($u->employee_id, $u->entra_object_id);
            } else {
                $disabled[strtolower($u->entra_object_id)] = true;
            }
        }
        if ($tenant !== '') {
            $links = $scope(DB::table('directory_links')->where('tenant_id', $tenant), 'object_id');
            foreach ($links->get(['employee_id', 'object_id']) as $l) {
                $link($l->employee_id, $l->object_id);
            }
        }
        $rows = [];
        foreach ($staff as $e) {
            $id = (string) $e->employee_id;
            if ($e->isDeleted() || ($employee !== null && $employee !== $id)) {
                continue;
            }
            $ids = $identities[$id] ?? [];
            $oid = array_key_first($ids);
            $reason = match (true) {
                ! $e->isActive() || $e->isHeld() => 'Staff inactive or on hold',
                ! self::tenantMatches() => 'Calendar tenant differs from Entra tenant',
                ! $ids => 'No Microsoft link',
                count($ids) !== 1 || ! Str::isUuid($oid) || count($owners[$oid]) !== 1 => 'Invalid or conflicting Microsoft links',
                isset($disabled[$oid]) => 'Linked account disabled',
                default => null,
            };
            $rows[$id] = ['employee_id' => $id, 'name' => $e->display_name, 'reason' => $reason,
                'mailbox' => $reason === null ? $oid : null];
        }

        return $rows;
    }
}
