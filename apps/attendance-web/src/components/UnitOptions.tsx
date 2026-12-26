import { tree, type Unit } from '../units';

/** Options for a unit list, drawn as a tree: ministry, division, unit. */
export default function UnitOptions({ units }: { units: Unit[] }) {
  return tree(units).map(({ unit, depth }) => (
    <option key={unit.id} value={unit.id}>
      {(depth ? '\u00a0\u00a0\u00a0\u00a0'.repeat(depth - 1) + '└ ' : '') + unit.name + (unit.active === false ? ' (inactive)' : '')}
    </option>
  ));
}
