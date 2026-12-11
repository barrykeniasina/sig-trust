<?php

namespace App\Services\Organisation;

use App\Models\Department;
use App\Models\Employee;
use Illuminate\Support\Collection;

/**
 * The organisation tree (departments with parent_id) and the supervisor chain. The tree
 * is small (hundreds of units at most), so it is loaded once and walked in memory.
 */
class OrgStructure
{
    /** @var Collection<int, Department>|null */
    private ?Collection $units = null;

    /** @return Collection<int, Department> keyed by id */
    public function units(): Collection
    {
        return $this->units ??= Department::all()->keyBy('id');
    }

    public function forget(): void
    {
        $this->units = null;
    }

    /** @return list<int> the unit and every unit below it */
    public function subtreeIds(int $id): array
    {
        $children = $this->units()->groupBy(fn (Department $d) => (int) $d->parent_id);
        $ids = [];
        $queue = [$id];
        while ($queue) {
            $current = array_shift($queue);
            if (in_array($current, $ids, true)) {
                continue;
            }
            $ids[] = $current;
            foreach ($children->get($current, collect()) as $child) {
                $queue[] = (int) $child->id;
            }
        }

        return $ids;
    }

    /** @return list<Department> the unit first, then its parents up to the top */
    public function chain(?int $id): array
    {
        $chain = [];
        while ($id && ($unit = $this->units()->get($id)) && ! in_array($unit, $chain, true)) {
            $chain[] = $unit;
            $id = $unit->parent_id;
        }

        return $chain;
    }

    /** Province of the unit, or of the nearest parent that has one. */
    public function provinceOf(?int $id): ?string
    {
        foreach ($this->chain($id) as $unit) {
            if ($unit->province) {
                return $unit->province;
            }
        }

        return null;
    }

    /** Default work schedule of the unit, or of the nearest parent that has one. */
    public function scheduleIdOf(?int $id): ?int
    {
        foreach ($this->chain($id) as $unit) {
            if ($unit->shift_id) {
                return $unit->shift_id;
            }
        }

        return null;
    }

    /** "Ministry of Finance › Treasury › Payroll" */
    public function path(?int $id): ?string
    {
        $chain = $this->chain($id);

        return $chain ? implode(' › ', array_reverse(array_map(fn ($u) => $u->name, $chain))) : null;
    }

    /** True if making $parentId the parent of $id would put the unit under itself. */
    public function wouldLoop(int $id, ?int $parentId): bool
    {
        return $parentId !== null && in_array($parentId, $this->subtreeIds($id), true);
    }

    /** @return list<string> everyone who reports to the employee, directly or further down */
    public function reportsOf(string $employeeId): array
    {
        $bySupervisor = Employee::whereNotNull('supervisor_id')->get(['employee_id', 'supervisor_id'])
            ->groupBy(fn ($e) => (string) $e->supervisor_id);
        $found = [];
        $queue = [$employeeId];
        while ($queue) {
            foreach ($bySupervisor->get(array_shift($queue), collect()) as $report) {
                $id = (string) $report->employee_id;
                if ($id !== $employeeId && ! in_array($id, $found, true)) {
                    $found[] = $id;
                    $queue[] = $id;
                }
            }
        }

        return $found;
    }

    /** True if $supervisorId already reports (at any level) to $employeeId. */
    public function supervisorWouldLoop(string $employeeId, string $supervisorId): bool
    {
        return $supervisorId === $employeeId || in_array($supervisorId, $this->reportsOf($employeeId), true);
    }
}
