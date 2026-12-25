<?php

namespace App\Services\Organisation;

use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraException;
use Illuminate\Support\Str;

/** Build one complete ICTS preview in memory. No employee, role or leave writes. */
final class ReportingLines
{
    public function __construct(private readonly EntraClient $entra) {}

    private function objectId(mixed $value, string $error = 'REPORTING_DATA_INVALID'): string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new EntraException($error);
        }

        return strtolower($value);
    }

    public function preview(): array
    {
        if (! config('reporting.enabled')) {
            throw new EntraException('REPORTING_DISABLED');
        }
        $tenant = $this->objectId(config('reporting.tenant_id') ?: config('attendance.entra.tenant_id'), 'REPORTING_SCOPE_INVALID');
        $director = config('reporting.director');
        $director = $director === null || $director === '' ? null : $this->objectId($director, 'REPORTING_SCOPE_INVALID');
        $groups = config('reporting.groups');
        if (! is_array($groups) || ! $groups) {
            throw new EntraException('REPORTING_SCOPE_INVALID');
        }
        $groups = array_unique(array_map(fn ($id) => $this->objectId($id, 'REPORTING_SCOPE_INVALID'), $groups));

        $reader = $this->entra->forReporting();
        $people = $enabled = [];
        foreach ($groups as $group) {
            foreach ($reader->reportingMembers($group) as $row) {
                $id = $this->objectId($row['id'] ?? null);
                $active = $row['accountEnabled'] ?? null;
                if (! is_bool($active) || (isset($enabled[$id]) && $enabled[$id] !== $active)) {
                    throw new EntraException('REPORTING_DATA_INVALID');
                }
                $enabled[$id] = $active;
                if (! $active) {
                    continue;
                }
                $people[$id] ??= ['id' => $id, 'issues' => [], 'reports' => []];
                foreach (['displayName', 'department', 'jobTitle'] as $field) {
                    $value = $row[$field] ?? '';
                    if (! is_string($value)) {
                        throw new EntraException('REPORTING_DATA_INVALID');
                    }
                    $value = trim($value);
                    if (isset($people[$id][$field]) && $people[$id][$field] !== $value) {
                        $people[$id]['issues'][$field] = 'conflicting_records';
                    } elseif ($value === '' && $field !== 'department') {
                        $people[$id]['issues'][$field] = 'missing';
                    }
                    $people[$id][$field] ??= $value;
                }
            }
        }
        if ($director === null && ! $people) {
            throw new EntraException('REPORTING_NO_MEMBERS');
        }
        if ($director !== null && ! isset($people[$director])) {
            throw new EntraException('REPORTING_DIRECTOR_MISSING');
        }

        $managers = $reader->managers(array_keys($people));
        return $this->assemble($tenant, $director, $people, $managers);
    }

    /** Synthetic identities never touch Graph or the employee registry. */
    public function demo(): array
    {
        $rows = [
            ['Ari Demo', 'Director', null],
            ['Bea Demo', 'Deputy Director, Operations', 0],
            ['Cal Demo', 'Deputy Director, Digital Services', 0],
            ['Dee Demo', 'Administration Officer', 0],
            ['Eli Demo', 'Network Manager', 1],
            ['Fia Demo', 'Service Desk Manager', 1],
            ['Gus Demo', 'Applications Manager', 2],
            ['Hana Demo', 'Network Engineer', 4],
            ['Isa Demo', 'Support Officer', 5],
            ['Jae Demo', 'Developer', 6],
            ['Kai Demo', '', 6],
            ['Lea Demo', 'Project Officer', null],
            ['Max Demo', 'Systems Officer', 99],
            ['Nia Demo', 'Analyst', 14],
            ['Oli Demo', 'Technician', 13],
            ['Pia Demo', 'Support Officer', 13],
        ];
        $people = $managers = [];
        foreach ($rows as $n => [$name, $title, $manager]) {
            $id = "demo-$n";
            $people[$id] = ['id' => $id, 'displayName' => $name, 'jobTitle' => $title,
                'department' => 'SIG ICT Services', 'reports' => [], 'issues' => $title ? [] : ['jobTitle' => 'missing']];
            $managers[$id] = $manager === null ? null : "demo-$manager";
        }

        return $this->assemble('demo', 'demo-0', $people, $managers);
    }

    private function assemble(string $tenant, ?string $director, array $people, array $managers): array
    {
        foreach (array_keys($people) as $id) {
            if (! array_key_exists($id, $managers)) {
                throw new EntraException('REPORTING_DATA_INVALID');
            }
            $manager = $managers[$id];
            if ($tenant !== 'demo' && $manager !== null) {
                $manager = $this->objectId($manager);
            }
            $people[$id]['manager'] = null;
            if ($id === $director) {
                if (isset($people[$manager])) {
                    throw new EntraException('REPORTING_DIRECTOR_CONFLICT');
                }
                continue;
            }
            if (! isset($people[$manager])) {
                $people[$id]['issues']['manager'] = $manager === null ? 'not_set' : 'outside_icts';
                continue;
            }
            $people[$id]['manager'] = $manager;
            $people[$manager]['reports'][] = $id;
        }

        // In discovery mode each branch stops at its own boundary. A missing
        // manager is still a warning, and nobody is assigned a Director title.
        $roots = $director === null ? [] : [$director];
        if ($director === null) {
            foreach ($people as $id => $person) {
                if ($person['manager'] === null && ($person['reports'] || $person['issues']['manager'] === 'outside_icts')) {
                    $roots[] = $id;
                }
            }
        }
        // Memoise each path. Only members of the loop itself get the cycle warning.
        $connected = array_fill_keys($roots, true);
        foreach (array_keys($people) as $id) {
            $path = [];
            $cursor = $id;
            while ($cursor !== null && ! isset($connected[$cursor]) && ! isset($path[$cursor])) {
                $path[$cursor] = count($path);
                $cursor = $people[$cursor]['manager'];
            }
            $cycleStart = $path[$cursor] ?? PHP_INT_MAX;
            foreach ($path as $member => $position) {
                $connected[$member] = $connected[$cursor] ?? false;
                if (! $connected[$member]) {
                    $people[$member]['issues']['manager'] ??= $position >= $cycleStart ? 'cycle' : 'broken_chain';
                }
            }
        }

        return [
            'tenant' => $tenant, 'unit' => 'SIG-ICTS', 'director' => $director, 'roots' => $roots,
            'connected' => array_intersect_key($people, array_filter($connected)),
            'unresolved' => array_diff_key($people, array_filter($connected)),
        ];
    }
}
