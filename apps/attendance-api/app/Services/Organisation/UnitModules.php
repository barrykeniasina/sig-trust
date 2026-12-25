<?php

namespace App\Services\Organisation;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/** Modules the Administrator switches on for a unit and everything below it. The nearest setting wins; none is off. */
final class UnitModules
{
    public const ALL = [
        'directory' => ['Directory', 'Reporting lines, the employee directory and matching staff to employee records.'],
        'workflow' => ['Workflow', 'Approval steps for manager changes and leave, set per ministry, division or unit.'],
    ];

    public function __construct(private OrgStructure $org) {}

    /** @return list<int> active units where the module is on */
    public function units(string $module): array
    {
        $settings = DB::table('unit_modules')->where('module', $module)->pluck('enabled', 'unit_id');
        if ($settings->isEmpty()) {
            return [];
        }
        $on = [];
        foreach ($this->org->units() as $unit) {
            $chain = $this->org->chain((int) $unit->id);
            if (collect($chain)->contains(fn ($parent) => ! $parent->active)) {
                continue;
            }
            $nearest = collect($chain)->first(fn ($parent) => $settings->has($parent->id));
            if ($nearest && $settings[$nearest->id]) {
                $on[] = (int) $unit->id;
            }
        }

        return $on;
    }

    /** $enabled null removes the unit's own setting, so it follows the unit above again. */
    public function set(int $unit, string $module, ?bool $enabled, string $reference, User $actor): void
    {
        $key = ['unit_id' => $unit, 'module' => $module];
        DB::transaction(function () use ($key, $enabled, $reference, $actor) {
            $before = DB::table('unit_modules')->where($key)->lockForUpdate()->first();
            if ($enabled === null) {
                DB::table('unit_modules')->where($key)->delete();
            } else {
                DB::table('unit_modules')->updateOrInsert($key, ['enabled' => $enabled, 'reference' => $reference,
                    'changed_by' => $actor->id, 'changed_at' => now()->format('Y-m-d H:i:s.v')]);
            }
            Audit::record(Audit::actorFor($actor), 'module.changed', 'unit:'.$key['unit_id'], ['module' => $key['module'],
                'from' => $before ? (bool) $before->enabled : null, 'to' => $enabled, 'reference' => $reference]);
        });
    }
}
