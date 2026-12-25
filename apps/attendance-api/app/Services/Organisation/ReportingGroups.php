<?php

namespace App\Services\Organisation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReportingGroups
{
    public function __construct(private OrgStructure $org) {}

    public function tenant(): string
    {
        $tenant = strtolower((string) (config('reporting.tenant_id') ?: config('attendance.entra.tenant_id')));
        abort_unless(Str::isUuid($tenant), 503);

        return $tenant;
    }

    public function active(int $id): bool
    {
        $chain = $this->org->chain($id);

        return $chain && ! collect($chain)->contains(fn ($unit) => ! $unit->active);
    }

    public function links(): array
    {
        return DB::table('reporting_groups')->where('tenant', $this->tenant())->orderBy('name')->orderBy('id')
            ->get()->map(fn ($link) => [
                'id' => (int) $link->id, 'name' => $link->name, 'group_id' => $link->group_id,
                'unit_id' => (int) $link->unit_id, 'path' => $this->org->path($link->unit_id),
                'active' => $this->active($link->unit_id),
            ])->all();
    }

    /** Only approved group/unit pairs can enter the separate reconciliation snapshot. */
    public function directoryLinks(): array
    {
        $approved = DB::table('directory_group_approvals')->where('tenant', $this->tenant())
            ->get()->keyBy(fn ($row) => $row->group_id.':'.$row->unit_id);

        $links = array_values(array_filter($this->enabled(),
            fn ($link) => $approved->has($link['group_id'].':'.$link['unit_id'])));

        // Reconciliation currently supports one approved subtree only.
        return count(array_unique(array_column($links, 'unit_id'))) === 1 ? $links : [];
    }

    public function enabled(): array
    {
        return array_values(array_filter($this->links(), fn ($link) => $link['active']));
    }
}
