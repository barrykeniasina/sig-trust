import { ancestor, chain, type Unit } from '../units';

export type Place = { ministry: string; division: string; unit: string };

export const ANYWHERE: Place = { ministry: '', division: '', unit: '' };

/** Ministry, then division, then unit or team. Each list follows the choice before it. A reader of one division gets no ministry list. */
export default function UnitFilters({ units, place, onChange }: { units: Unit[]; place: Place; onChange: (place: Place) => void }) {
  const byId = new Map(units.map((u) => [u.id, u]));
  const top = (u: Unit) => u.kind === 'ministry' || u.kind === 'agency';
  const under = (u: Unit, id: string) => !id || (u.id !== Number(id) && chain(u.id, byId).has(Number(id)));
  // The same name can be used in several ministries.
  const label = (u: Unit, above: string) => {
    const m = above ? undefined : ancestor(u, 'ministry', byId);
    return u.name + (m && m.id !== u.id ? ` (${m.name})` : '') + (u.active === false ? ' (inactive)' : '');
  };
  const list = (all: Unit[], above: string) => all.map((u) => <option key={u.id} value={u.id}>{label(u, above)}</option>);
  return (
    <>
      {units.some(top) && <label>Ministry
        <select value={place.ministry} onChange={(e) => onChange({ ministry: e.target.value, division: '', unit: '' })}>
          <option value="">All ministries</option>
          {units.filter(top).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </select>
      </label>}
      {units.some((u) => u.kind === 'division') && <label>Division
        <select value={place.division} onChange={(e) => onChange({ ...place, division: e.target.value, unit: '' })}>
          <option value="">All divisions</option>
          {list(units.filter((u) => u.kind === 'division' && under(u, place.ministry)), place.ministry)}
        </select>
      </label>}
      <label>Unit or team
        <select value={place.unit} onChange={(e) => onChange({ ...place, unit: e.target.value })}>
          <option value="">All units</option>
          {list(units.filter((u) => !top(u) && u.kind !== 'division' && under(u, place.division || place.ministry)), place.division || place.ministry)}
        </select>
      </label>
    </>
  );
}
