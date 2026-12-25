<?php

namespace App\Services\Organisation;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Preview decisions do not modify employee, login, approval or Graph records. */
final class DirectoryReview
{
    public function __construct(private OrgStructure $org, private ReportingLines $lines, private UnitModules $modules) {}

    public function preview(array $state): array
    {
        $chart = $state['chart'];
        $rules = ! $chart['reviewable'] ? collect() : DB::table('directory_reviews')->where('tenant', $chart['tenant'])
            ->whereIn('decision', ['placement', 'manager'])
            ->orderBy('id')->get()->keyBy(fn ($r) => $r->decision.':'.$r->subject);
        $units = [];
        foreach ($this->org->units() as $unit) {
            $chain = $this->org->chain($unit->id);
            if (collect($chain)->contains(fn ($parent) => ! $parent->active)) {
                continue;
            }
            $units[$unit->id] = ['id' => $unit->id, 'name' => $unit->name, 'kind' => $unit->kind,
                'path' => $this->org->path($unit->id), 'ancestors' => array_column($chain, 'id')];
        }
        $open = array_flip($this->modules->units('directory'));
        uasort($units, fn ($a, $b) => strcasecmp($a['path'], $b['path']));
        $people = $chart['connected'] + $chart['unresolved'];
        $profiles = $changes = [];
        $mapped = array_column($chart['links'] ?? [], 'unit_id', 'id');
        foreach ($people as $id => $person) {
            $extra = $chart['directory'][$id] ?? [];
            $individual = $rules->get('placement:'.$id)?->unit_id;
            $manager = $rules->get('manager:'.$id)?->manager_id;
            $conflict = ! empty($extra['conflict']) || in_array('conflicting_records', $person['issues'], true);
            $unit = ! $conflict && $individual && isset($open[$individual]) ? ($units[$individual] ?? null) : null;
            if (! $unit) {
                // A child wins over its ancestor. Unrelated branches require review.
                $targets = array_unique(array_map(fn ($group) => $mapped[$group], $person['groups'] ?? []));
                $specific = array_filter($targets, fn ($target) => isset($units[$target])
                    && ! array_diff($targets, $units[$target]['ancestors']));
                $unit = $conflict || ! $specific ? null : $units[reset($specific)];
                if (! $unit) {
                    $people[$id]['issues']['groups'] = 'ambiguous';
                }
            }
            $people[$id]['unitId'] = $unit['id'] ?? null;
            if ($manager && $id !== $chart['director'] && isset($people[$manager]) && ! $conflict
                && empty($chart['directory'][$manager]['conflict'])
                && ! in_array('conflicting_records', $people[$manager]['issues'], true)) {
                $changes[$id] = $manager;
            }
            $profiles[$id] = ['placement' => $individual,
                'unitId' => $unit['id'] ?? null, 'managerOverride' => (bool) $manager,
                'reviewManager' => $changes[$id] ?? null];
        }
        $reviewed = $this->lines->reviewed($chart, $people, $changes);
        $revision = hash('sha256', json_encode([$chart['tenant'], $chart['links'] ?? [], $state['success'], $rules->pluck('id'), $units], JSON_THROW_ON_ERROR));

        return ['profiles' => $profiles, 'units' => array_values($units), 'revision' => $revision, 'chart' => $reviewed];
    }

    /**
     * What a user may see: people placed in their units (or, with no placement yet, in a group linked
     * to one). A manager or report outside them is dropped, never named.
     *
     * @param  array{chart: array, units: list<array>}  $preview
     * @param  list<int>  $allowed
     */
    public function visible(array $state, array $preview, array $allowed): array
    {
        $allowed = array_flip($allowed);
        $links = array_values(array_filter($state['chart']['links'], fn ($link) => isset($allowed[$link['unit_id']])));
        $groups = array_flip(array_column($links, 'id'));
        $in = fn (array $person) => (bool) array_intersect_key($groups, array_flip($person['groups'] ?? []));
        $chart = $preview['chart'];
        $people = array_filter($chart['connected'] + $chart['unresolved'],
            fn ($p) => $p['unitId'] ? isset($allowed[$p['unitId']]) : $in($p));
        foreach ($people as $id => $person) {
            $people[$id]['groups'] = array_values(array_filter($person['groups'] ?? [], fn ($group) => isset($groups[$group])));
            $people[$id]['reports'] = array_values(array_filter($person['reports'], fn ($report) => isset($people[$report])));
            if ($person['manager'] !== null && ! isset($people[$person['manager']])) {
                $people[$id]['manager'] = null;
                $people[$id]['issues']['manager'] = 'outside_view';
            }
        }
        $chart['connected'] = array_intersect_key($people, $chart['connected']);
        $chart['unresolved'] = array_intersect_key($people, $chart['unresolved']);
        $chart['roots'] = array_keys(array_filter($chart['connected'], fn ($p) => $p['manager'] === null));
        $chart['director'] = isset($people[$chart['director']]) ? $chart['director'] : null;
        $disabled = array_filter($state['chart']['directory'] ?? [], fn ($entry) => ! empty($entry['disabled']) && $in($entry));

        // Units above the user's own are listed for their names only.
        $shown = [];
        foreach ($preview['units'] as $unit) {
            if (isset($allowed[$unit['id']])) {
                $shown += array_flip($unit['ancestors']);
            }
        }
        $units = [];
        foreach ($preview['units'] as $unit) {
            if (isset($shown[$unit['id']])) {
                $units[] = $unit + ['open' => isset($allowed[$unit['id']])];
            }
        }

        return ['chart' => $chart, 'groups' => $links, 'units' => $units, 'members' => $people + $disabled];
    }

    /** @return array<string, array> the directory members this user may act on */
    public function members(array $state, User $actor): array
    {
        return $state['chart'] ? $this->visible($state, $this->preview($state), ReportingAccess::units($actor))['members'] : [];
    }

    public function save(array $state, array $data, User $actor): void
    {
        $chart = $state['chart'];
        if (! $chart || ! $chart['reviewable'] || $state['failure'] || strtotime($state['success'] ?? '') < now()->timestamp - ($state['interval'] + 2) * 60) {
            $this->reject('Refresh Reporting lines before reviewing placements.');
        }
        $preview = $this->preview($state);
        $id = $data['object_id'];
        $profile = $preview['profiles'][$id] ?? null;
        $kind = $data['decision'];
        $unit = $data['unit_id'] ?? null;
        $manager = $data['manager_id'] ?? null;
        $people = $preview['chart']['connected'] + $preview['chart']['unresolved'];
        $visible = $this->visible($state, $preview, ReportingAccess::units($actor));
        if (! $profile || ! isset($visible['members'][$id]) || $preview['revision'] !== $data['revision']) {
            $this->reject('The directory changed. Reload and review again.');
        }
        if (($kind === 'manager' && $unit) || ($kind !== 'manager' && $manager)
            || ($unit && ! in_array($unit, array_column(array_filter($visible['units'], fn ($u) => $u['open']), 'id'), true))) {
            $this->reject('Choose an active unit or valid review action.');
        }
        foreach (array_filter([$id, $manager]) as $member) {
            if (! isset($visible['members'][$member], $people[$member]) || ! empty($chart['directory'][$member]['conflict'])
                || in_array('conflicting_records', $people[$member]['issues'], true)) {
                $this->reject('Resolve conflicting or unavailable identities first.');
            }
        }
        if ($manager) {
            if ($id === $chart['director']) {
                $this->reject('The confirmed director cannot have a manager in this directory.');
            }
            $seen = [$id => true];
            for ($next = $manager; $next !== null; $next = $people[$next]['manager']) {
                if (isset($seen[$next])) {
                    $this->reject('This manager would create or join a reporting cycle.');
                }
                $seen[$next] = true;
            }
        }
        $key = ['tenant' => $chart['tenant'], 'decision' => $kind, 'subject' => $id];
        DB::transaction(function () use ($key, $unit, $manager, $actor, $data) {
            $old = DB::table('directory_reviews')->where($key)->first();
            if ($old) {
                DB::table('directory_reviews')->where('id', $old->id)->delete();
            }
            $new = null;
            if ($manager || $unit) {
                $new = DB::table('directory_reviews')->insertGetId($key + ['unit_id' => $unit, 'manager_id' => $manager,
                    'created_by' => $actor->id, 'approval_reference' => $data['approval_reference'], 'created_at' => now()]);
            } elseif (! $old) {
                $this->reject('There is no review decision to remove.');
            }
            Audit::record(Audit::actorFor($actor), 'directory.'.$key['decision'], 'review:'.($new ?? $old->id),
                ['previous' => $old?->id, 'unit' => $unit, 'removed' => ! $new, 'reference' => $data['approval_reference']]);
        });
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['decision' => $message]);
    }
}
