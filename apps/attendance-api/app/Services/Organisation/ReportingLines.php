<?php

namespace App\Services\Organisation;

use App\Services\Identity\EntraClient;
use App\Services\Identity\EntraException;
use Illuminate\Support\Str;

/** Build one complete reporting preview in memory. No employee, role or leave writes. */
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

    public function preview(array $links, bool $directoryScope = false): array
    {
        if (! config('reporting.enabled')) {
            throw new EntraException('REPORTING_DISABLED');
        }
        $tenant = $this->objectId(config('reporting.tenant_id') ?: config('attendance.entra.tenant_id'), 'REPORTING_SCOPE_INVALID');
        // One Director cannot head several units.
        $director = $directoryScope && count(array_unique(array_column($links, 'unit_id'))) < 2 ? config('reporting.director') : null;
        $director = $director === null || $director === '' ? null : $this->objectId($director, 'REPORTING_SCOPE_INVALID');
        $groups = array_column($links, 'group_id');
        $linkIds = array_column($links, 'id', 'group_id');
        if (! is_array($groups) || ! $groups) {
            throw new EntraException('REPORTING_SCOPE_INVALID');
        }
        $groups = array_unique(array_map(fn ($id) => $this->objectId($id, 'REPORTING_SCOPE_INVALID'), $groups));

        $reader = $this->entra->forReporting();
        $people = $enabled = $directory = [];
        foreach ($groups as $group) {
            foreach ($reader->reportingMembers($group, $directoryScope) as $row) {
                $id = $this->objectId($row['id'] ?? null);
                $active = $row['accountEnabled'] ?? null;
                if (! is_bool($active) || (isset($enabled[$id]) && $enabled[$id] !== $active)) {
                    throw new EntraException('REPORTING_DATA_INVALID');
                }
                $enabled[$id] = $active;
                if (! $active) {
                    if (! $directoryScope) {
                        continue;
                    }
                    // Keep disabled identities out of the tree and all manager lookups.
                    $directory[$id] = ['disabled' => true, 'displayName' => is_string($row['displayName'] ?? null) ? trim($row['displayName']) : '',
                        'groups' => [...($directory[$id]['groups'] ?? []), ...(isset($linkIds[$group]) ? [$linkIds[$group]] : [])]];
                    continue;
                }
                $people[$id] ??= ['id' => $id, 'issues' => [], 'reports' => []];
                if (isset($linkIds[$group])) {
                    $people[$id]['groups'][$linkIds[$group]] = $linkIds[$group];
                }
                foreach (['mail', 'employeeId'] as $field) {
                    $value = $row[$field] ?? '';
                    if (! is_string($value)) {
                        throw new EntraException('REPORTING_DATA_INVALID');
                    }
                    $value = trim($value);
                    if (isset($directory[$id][$field]) && $directory[$id][$field] !== $value) {
                        $directory[$id]['conflict'] = true;
                    }
                    $directory[$id][$field] ??= $value;
                }
                foreach (['displayName', 'jobTitle'] as $field) {
                    $value = $row[$field] ?? '';
                    if (! is_string($value)) {
                        throw new EntraException('REPORTING_DATA_INVALID');
                    }
                    $value = trim($value);
                    if (isset($people[$id][$field]) && $people[$id][$field] !== $value) {
                        $people[$id]['issues'][$field] = 'conflicting_records';
                    } elseif ($value === '') {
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

        foreach ($people as $id => $person) {
            $people[$id]['groups'] = array_values($person['groups'] ?? []);
        }
        $managers = $reader->managers(array_keys($people));

        return $this->assemble($tenant, $director, $people, $managers) + ['directory' => $directory];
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
                'reports' => [], 'issues' => $title ? [] : ['jobTitle' => 'missing']];
            $managers[$id] = $manager === null ? null : "demo-$manager";
        }

        return $this->assemble('demo', 'demo-0', $people, $managers);
    }

    /** Recompute both directions without changing the cached Entra graph. */
    public function reviewed(array $chart, array $people, array $changes): array
    {
        $managers = [];
        foreach ($people as $id => $person) {
            $external = ($person['issues']['manager'] ?? null) === 'outside_scope';
            $managers[$id] = $changes[$id] ?? $person['manager'] ?? ($external ? 'external' : null);
            unset($people[$id]['issues']['manager']);
            $people[$id]['reports'] = [];
            $people[$id]['corrected'] = isset($changes[$id]);
        }

        return $this->assemble($chart['tenant'], $chart['director'], $people, $managers, true);
    }

    private function assemble(string $tenant, ?string $director, array $people, array $managers, bool $reviewed = false): array
    {
        foreach (array_keys($people) as $id) {
            if (! array_key_exists($id, $managers)) {
                throw new EntraException('REPORTING_DATA_INVALID');
            }
            $manager = $managers[$id];
            if (! $reviewed && $tenant !== 'demo' && $manager !== null) {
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
                $people[$id]['issues']['manager'] = $manager === null ? 'not_set' : 'outside_scope';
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
                if ($person['manager'] === null && ($person['reports'] || $person['issues']['manager'] === 'outside_scope')) {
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
            'tenant' => $tenant, 'director' => $director, 'roots' => $roots,
            'connected' => array_intersect_key($people, array_filter($connected)),
            'unresolved' => array_diff_key($people, array_filter($connected)),
        ];
    }
}
