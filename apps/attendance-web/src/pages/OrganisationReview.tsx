import { useState } from 'react';
import { api, ApiError, describeError } from '../api';
import type { Member } from './EmployeeDirectory';
import Notice from '../components/Notice';
import './directory.css';

export type ReviewUnit = { id: number; name: string; path: string; ancestors: number[]; kind: string; open?: boolean };

export function useOrganisationFilter(units?: ReviewUnit[], targets?: number[]) {
  const [ministry, setMinistry] = useState('');
  const [division, setDivision] = useState('');
  const index = new Map(units?.map(u => [u.id, u]));
  const branches = new Set(targets?.flatMap(id => index.get(id)?.ancestors ?? []));
  const available = units?.filter(u => !targets || branches.has(u.id)) ?? [];
  const ministries = available.filter(u => u.kind === 'ministry' || u.kind === 'agency');
  const parent = ministries.find(u => u.id === Number(ministry));
  const divisions = available.filter(u => u.kind === 'division' && (!parent || u.ancestors.includes(parent.id)));
  const selected = divisions.find(u => u.id === Number(division)) ?? parent;
  const matches = (row: { unitId?: number }) => !selected || !!index.get(row.unitId ?? 0)?.ancestors.includes(selected.id);
  const reset = () => { setMinistry(''); setDivision(''); };
  function controls() {
    if (!units) return null;
    return <div className="org-filters">
      <label>Ministry or agency
        <select value={parent?.id ?? ''} onChange={e => { setMinistry(e.target.value); setDivision(''); }}>
          <option value="">All ministries and agencies</option>
          {ministries.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
        </select>
      </label>
      <label>Division
        <select value={selected?.kind === 'division' ? selected.id : ''} disabled={!divisions.length} onChange={e => setDivision(e.target.value)}>
          <option value="">All divisions</option>
          {divisions.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
        </select>
      </label>
      <button type="button" onClick={reset}>Clear filters</button>
    </div>;
  }
  return { matches, controls, reset, key: selected?.id ?? 0 };
}

export function ReviewForm({ person, rows, units, revision, onSaved }: {
  person: Member; rows: Member[]; units: ReviewUnit[]; revision: string; onSaved: () => void;
}) {
  const [decision, setDecision] = useState('placement');
  const [target, setTarget] = useState('');
  const [reference, setReference] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const manager = decision === 'manager';
  const current = manager ? person.managerOverride : person.placement;
  const path = (id?: number) => units.find(u => u.id === id)?.path ?? (id ? 'Unavailable' : 'Unassigned');
  async function save() {
    setBusy(true);
    try {
      await api('/org/employee-directory/reviews', { method: 'POST', body: {
        object_id: person.id, decision, revision, confirmed: true, approval_reference: reference,
        unit_id: !manager && target !== '-' ? Number(target) : null,
        manager_id: manager && target !== '-' ? target : null,
      } });
      onSaved();
    } catch (e) {
      setError(e instanceof ApiError ? Object.values(e.fields).flat()[0] || describeError(e) : describeError(e));
    } finally { setBusy(false); }
  }
  return <>
    <h3>Organisation preview</h3>
    <p>{path(person.unitId)} · {person.placement ? 'Individual decision' : person.unitId ? 'From linked group' : 'Awaiting review'}</p>
    {person.managerOverride && <p>Reviewed manager · {rows.find(r => r.id === person.reviewManager)?.name || 'Unavailable, showing Entra relationship'}</p>}
    <details className="org-review">
      <summary>Review placement or manager</summary>
      <form key={decision} onSubmit={e => { e.preventDefault(); void save(); }}>
        <label>Change
          <select value={decision} onChange={e => { setDecision(e.target.value); setTarget(''); setError(''); }}>
            <option value="placement">This person’s unit</option>
            <option value="manager">Reporting manager</option>
          </select>
        </label>
        <label>{manager ? 'Manager' : 'Organisation'}
          <select required value={target} onChange={e => setTarget(e.target.value)}>
            <option value="">Choose…</option>
            {current && <option value="-">{manager ? 'Restore Entra manager' : 'Restore linked group placement'}</option>}
            {manager ? rows.filter(r => !r.disabled && r.id !== person.id).map(r => <option key={r.id} value={r.id}>{r.name} · {r.email || r.title}</option>)
              : units.filter(u => u.open).map(u => <option key={u.id} value={u.id}>{u.path}</option>)}
          </select>
        </label>
        <label>HR approval reference<input required minLength={3} maxLength={80} value={reference} onChange={e => setReference(e.target.value)} /></label>
        <label key={target}><input type="checkbox" required /> HR approved this preview change. Entra, employee records and leave routing stay unchanged.</label>
        <Notice kind="error">{error}</Notice>
        <button className="primary" disabled={busy}>Save review</button>
      </form>
    </details>
  </>;
}
