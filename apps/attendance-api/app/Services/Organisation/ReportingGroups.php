<?php

namespace App\Services\Organisation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReportingGroups
{
    public function __construct(private OrgStructure $org, private UnitModules $modules) {}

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
        $on = array_flip($this->modules->units('directory'));
        $approved = $this->approvals();

        return DB::table('reporting_groups')->where('tenant', $this->tenant())->orderBy('name')->orderBy('id')
            ->get()->map(fn ($link) => [
                'id' => (int) $link->id, 'name' => $link->name, 'group_id' => $link->group_id,
                'unit_id' => (int) $link->unit_id, 'path' => $this->org->path($link->unit_id),
                'active' => $this->active($link->unit_id),
                'module_on' => isset($on[$link->unit_id]),
                'directory' => isset($approved[$link->group_id.':'.$link->unit_id]),
            ])->all();
    }

    private function approvals(): array
    {
        return DB::table('directory_group_approvals')->where('tenant', $this->tenant())->get(['group_id', 'unit_id'])
            ->mapWithKeys(fn ($row) => [$row->group_id.':'.$row->unit_id => true])->all();
    }

    /** Only groups approved for the directory have staff details read and can be matched. */
    public function directoryLinks(): array
    {
        $approved = $this->approvals();

        return array_values(array_filter($this->enabled(), fn ($link) => isset($approved[$link['group_id'].':'.$link['unit_id']])));
    }

    /** Links that are read from Entra: an active unit where the Directory module is on. */
    public function enabled(): array
    {
        // Leave out the flags: approving a group must not discard the chart snapshot.
        return array_map(fn ($link) => array_diff_key($link, ['module_on' => 1, 'directory' => 1]),
            array_values(array_filter($this->links(), fn ($link) => $link['active'] && $link['module_on'])));
    }
}
