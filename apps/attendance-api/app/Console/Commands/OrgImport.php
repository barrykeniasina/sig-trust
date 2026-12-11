<?php

namespace App\Console\Commands;

use App\Models\Department;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the government organisation tree from a text outline (├── / └── branches, as in
 * Ministry.md). Top level = ministries ("01. Name (ACRONYM)", acronym becomes the code),
 * second level = divisions, deeper levels = division if they have sub-units, else unit.
 * Tags such as [V], [F], [A/V] are left out of the names. A name used more than once
 * gets the ministry acronym, e.g. "Corporate Services (MAL)", because unit names are unique.
 * Units are matched by name, so running it again updates rather than duplicates.
 * Units not in the file are left alone.
 */
class OrgImport extends Command
{
    protected $signature = 'org:import {file=database/data/sig-organisation.md} {--dry-run : Show what would change, change nothing}';

    protected $description = 'Import ministries, divisions and units from an outline file';

    public const DEFAULT_FILE = 'database/data/sig-organisation.md';

    public function handle(): int
    {
        $path = str_starts_with($this->argument('file'), '/') ? $this->argument('file') : base_path($this->argument('file'));
        if (! is_readable($path) || filesize($path) === 0) {
            $this->error("File missing or empty: {$this->argument('file')}");

            return self::FAILURE;
        }
        $nodes = self::parse(file_get_contents($path));
        if (! $nodes) {
            $this->error('No ministries found in the file.');

            return self::FAILURE;
        }

        $created = $updated = $unchanged = 0;
        DB::transaction(function () use ($nodes, &$created, &$updated, &$unchanged) {
            $ids = [];
            foreach ($nodes as $i => $n) {
                $values = [
                    'parent_id' => $n['parent'] === null ? null : $ids[$n['parent']],
                    'kind' => $n['kind'],
                ];
                if ($n['code'] !== null) {
                    $values['code'] = $n['code'];
                }
                $unit = Department::where('name', $n['name'])->first();
                if (! $unit) {
                    $unit = $this->option('dry-run')
                        ? new Department(['name' => $n['name']] + $values)
                        : Department::create(['name' => $n['name'], 'active' => true] + $values);
                    $created++;
                } else {
                    $unit->fill($values);
                    if ($unit->isDirty()) {
                        $updated++;
                        if (! $this->option('dry-run')) {
                            $unit->save();
                        }
                    } else {
                        $unchanged++;
                    }
                }
                // In a dry run new units have no id; use a placeholder so children resolve.
                $ids[$i] = $unit->id ?? -1 - $i;
            }
        });

        $kinds = array_count_values(array_column($nodes, 'kind'));
        $this->info(sprintf('%s%d units in the file (%d ministries, %d divisions, %d units): %d new, %d updated, %d unchanged.',
            $this->option('dry-run') ? 'Dry run. ' : '', count($nodes), $kinds['ministry'] ?? 0, $kinds['division'] ?? 0,
            $kinds['unit'] ?? 0, $created, $updated, $unchanged));

        return self::SUCCESS;
    }

    /** @return list<array{name:string, code:?string, kind:string, parent:?int, depth:int}> */
    public static function parse(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (preg_match('/^((?:[│ ]   )*)[├└]── (.+)$/u', rtrim($line), $m)) {
                $rows[] = ['depth' => mb_strlen($m[1]) / 4, 'text' => trim($m[2])];
            } elseif ($rows && preg_match('/^[│ ]+\S/u', $line)) {
                // Continuation of a long name on the next line.
                $rows[array_key_last($rows)]['text'] .= ' '.trim($line, " │\t");
            }
            // Anything else (the root line) is not a unit.
        }

        $nodes = [];
        $stack = []; // depth => node index
        foreach ($rows as $r) {
            $text = preg_replace('/\s+/u', ' ', $r['text']);
            $tag = preg_match('/\s*\[([^\]]*)\]\s*$/u', $text, $t) ? $t[1] : null;
            $name = trim(preg_replace('/\s*\[[^\]]*\]\s*$/u', '', $text));
            $depth = $r['depth'];
            $parent = $depth === 0 ? null : ($stack[$depth - 1] ?? null);
            if ($depth > 0 && $parent === null) {
                continue;
            }
            // Notes in the outline, not units.
            if (preg_match('/\brequires\b|\bto be confirmed\b/i', $name)) {
                continue;
            }
            $code = null;
            if ($depth === 0) {
                $name = preg_replace('/^\d+\.\s*/u', '', $name);
                if (preg_match('/\s*\(([A-Za-z][A-Za-z0-9-]{1,19})\)$/u', $name, $a)) {
                    $code = strtoupper($a[1]);
                    $name = trim(substr($name, 0, -strlen($a[0])));
                }
            }
            $nodes[] = ['name' => $name, 'code' => $code, 'tag' => $tag, 'depth' => $depth, 'parent' => $parent, 'children' => 0];
            $i = array_key_last($nodes);
            $stack[$depth] = $i;
            foreach (array_keys($stack) as $d) {
                if ($d > $depth) {
                    unset($stack[$d]);
                }
            }
            if ($parent !== null) {
                $nodes[$parent]['children']++;
            }
        }

        // Kind and ministry of each node.
        foreach ($nodes as $i => &$n) {
            $n['kind'] = $n['depth'] === 0 ? 'ministry' : ($n['depth'] === 1 || $n['children'] > 0 ? 'division' : 'unit');
            $m = $i;
            while ($nodes[$m]['parent'] !== null) {
                $m = $nodes[$m]['parent'];
            }
            $n['ministry'] = $nodes[$m]['code'] ?? $nodes[$m]['name'];
        }
        unset($n);

        // Unique names: repeated names get the ministry acronym, then the parent's name.
        $count = array_count_values(array_map(fn ($n) => mb_strtolower($n['name']), $nodes));
        foreach ($nodes as &$n) {
            if ($n['depth'] > 0 && $count[mb_strtolower($n['name'])] > 1) {
                $n['name'] .= " ({$n['ministry']})";
            }
        }
        unset($n);
        $count = array_count_values(array_map(fn ($n) => mb_strtolower($n['name']), $nodes));
        foreach ($nodes as &$n) {
            if ($count[mb_strtolower($n['name'])] > 1) {
                $n['name'] = preg_replace('/\)$/u', ', '.$nodes[$n['parent']]['name'].')', $n['name']);
            }
            $n['name'] = mb_substr($n['name'], 0, 200);
        }
        unset($n);

        return array_map(fn ($n) => array_intersect_key($n, array_flip(['name', 'code', 'kind', 'parent', 'depth', 'tag'])), $nodes);
    }
}
