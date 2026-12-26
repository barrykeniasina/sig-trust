import { useEffect, useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import UnitFilters, { ANYWHERE } from '../components/UnitFilters';
import type { Unit } from '../units';

type Options = { roles: { code: string; name: string; description: string | null }[]; units: Unit[] };

/** The Administrator chooses a role and a ministry, division or unit to look at Workforce as. */
export default function ViewAs() {
  const [options, setOptions] = useState<Options>();
  const [role, setRole] = useState('hr');
  const [place, setPlace] = useState(ANYWHERE);
  const [error, setError] = useState('');
  useEffect(() => { api<Options>('/view-as').then(setOptions).catch((e) => setError(describeError(e))); }, []);
  const unit = Number(place.unit || place.division || place.ministry);

  async function start(e: FormEvent) {
    e.preventDefault();
    try {
      await api('/view-as', { method: 'POST', body: { role, unit_id: unit } });
      window.location.assign('/attendance/'); // everything on the page belongs to the former view
    } catch (e) { setError(describeError(e)); }
  }

  return (
    <>
      <h1>View as</h1>
      <p className="muted">
        See Workforce as a role in one ministry, division or unit would: the same menu, pages and people. You can look at everything and change
        nothing until you exit. Starting and ending a view is in the audit trail.
      </p>
      <Notice kind="error">{error}</Notice>
      {options && <form className="card" onSubmit={start}>
        <label>Role
          <select value={role} onChange={(e) => setRole(e.target.value)}>
            {options.roles.map((r) => <option key={r.code} value={r.code}>{r.name}</option>)}
          </select>
        </label>
        <p className="hint">{options.roles.find((r) => r.code === role)?.description}</p>
        <div className="toolbar unit-filters"><UnitFilters units={options.units} place={place} onChange={setPlace} /></div>
        <p className="hint">The lowest one you choose counts, with everything below it.</p>
        <button className="primary" disabled={!unit}>Start view</button>
      </form>}
    </>
  );
}
