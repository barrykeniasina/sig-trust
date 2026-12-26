import type { Reference } from './types';

export type Unit = Reference['departments'][number];

/** The unit itself or the nearest one above it of this kind. An agency counts as a ministry. */
export function ancestor(unit: Unit | undefined, kind: string, units: Map<number, Unit>) {
  const seen = new Set<number>();
  while (unit && !seen.has(unit.id)) {
    if (unit.kind === kind || (kind === 'ministry' && unit.kind === 'agency')) return unit;
    seen.add(unit.id);
    unit = units.get(unit.parent_id ?? 0);
  }
}

/** The unit and everything above it. */
export function chain(id: number | null, units: Map<number, Unit>) {
  const ids = new Set<number>();
  for (let unit = units.get(id ?? 0); unit && !ids.has(unit.id); unit = units.get(unit.parent_id ?? 0)) ids.add(unit.id);
  return ids;
}

/** Each unit under the one above it, by name, with how deep it is. A unit whose parent is out of the reader's scope starts a branch. */
export function tree(units: Unit[]) {
  const ids = new Set(units.map((u) => u.id));
  const below = new Map<number, Unit[]>();
  for (const u of units) {
    const above = u.parent_id && ids.has(u.parent_id) ? u.parent_id : 0;
    below.set(above, [...(below.get(above) ?? []), u]);
  }
  const rows: { unit: Unit; depth: number }[] = [];
  const add = (above: number, depth: number) => {
    for (const unit of (below.get(above) ?? []).sort((a, b) => a.name.localeCompare(b.name))) {
      rows.push({ unit, depth });
      add(unit.id, depth + 1);
    }
  };
  add(0, 0);
  return rows;
}
