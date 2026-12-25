import { useCallback, useEffect, useState } from 'react';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';

type Module = { key: string; name: string; description: string; units_on: number };
type Setting = { unit_id: number; path: string; module: string; enabled: boolean; reference: string; changed_by: string | null; changed_at: string };
type Data = { modules: Module[]; settings: Setting[]; units: { id: number; path: string }[] };

/** Which ministries, divisions and units use a module. A setting covers everything below it; the nearest one wins. */
export default function Modules() {
  const [data, setData] = useState<Data>();
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const load = useCallback(async () => {
    try { setData(await api<Data>('/modules')); } catch (e) { setError(describeError(e)); }
  }, []);
  useEffect(() => { void load(); }, [load]);
  return (
    <>
      <h1>Modules</h1>
      <p className="muted">
        Switch a module on for a ministry, division or unit. The setting covers everything below it, unless a lower unit has its own.
        People also need the permission in Roles &amp; permissions.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      {data?.modules.map(m => <ModuleCard key={m.key} module={m} data={data}
        onError={setError} onDone={message => { setError(''); setDone(message); void load(); }} />)}
    </>
  );
}

function ModuleCard({ module, data, onError, onDone }: {
  module: Module; data: Data; onError: (m: string) => void; onDone: (m: string) => void;
}) {
  const settings = data.settings.filter(s => s.module === module.key);
  const [unit, setUnit] = useState('');
  const [action, setAction] = useState('on');
  const [reference, setReference] = useState('');
  const [busy, setBusy] = useState(false);
  const own = settings.some(s => s.unit_id === Number(unit));
  // An inactive unit is not in the list of units, but its setting can still be removed.
  const units = [...data.units, ...settings.filter(s => !data.units.some(u => u.id === s.unit_id)).map(s => ({ id: s.unit_id, path: s.path }))];
  async function save() {
    setBusy(true);
    try {
      await api('/modules', { method: 'PUT', body: { unit_id: Number(unit), module: module.key, reference: reference.trim(),
        enabled: action === 'remove' ? null : action === 'on' } });
      setUnit('');
      setAction('on');
      setReference('');
      onDone(`${module.name} updated.`);
    } catch (e) {
      onError(e instanceof ApiError ? Object.values(e.fields).flat()[0] || describeError(e) : describeError(e));
    } finally { setBusy(false); }
  }
  return (
    <section className="card">
      <h2>{module.name}</h2>
      <p>{module.description}</p>
      <p className="muted">On for {module.units_on} {module.units_on === 1 ? 'unit' : 'units'}, counting those below each setting.</p>
      {settings.length ? <div className="table-wrap"><table>
        <thead><tr><th>Unit</th><th>Setting</th><th>Reference</th><th>Changed</th></tr></thead>
        <tbody>{settings.map(s => <tr key={s.unit_id}>
          <td>{s.path}</td><td><strong>{s.enabled ? 'On' : 'Off'}</strong></td><td>{s.reference}</td>
          <td>{new Date(s.changed_at.replace(' ', 'T') + 'Z').toLocaleString()}{s.changed_by ? ' by ' + s.changed_by : ''}</td>
        </tr>)}</tbody>
      </table></div> : <p>Off everywhere.</p>}
      <form className="module-form" onSubmit={e => { e.preventDefault(); void save(); }}>
        <label>Ministry, division or unit
          <select required value={unit} onChange={e => { setUnit(e.target.value); setAction('on'); }}>
            <option value="">Choose…</option>
            {units.map(u => <option key={u.id} value={u.id}>{u.path}</option>)}
          </select>
        </label>
        <label>Setting
          <select value={action} onChange={e => setAction(e.target.value)}>
            <option value="on">On</option>
            <option value="off">Off</option>
            {own && <option value="remove">Remove (follow the unit above)</option>}
          </select>
        </label>
        <label>Approval reference
          <input required minLength={3} maxLength={80} pattern="[a-zA-Z0-9][a-zA-Z0-9._\/\-]+" title="Letters, numbers, dot, dash, underscore and slash"
            value={reference} onChange={e => setReference(e.target.value)} />
        </label>
        <button className="primary" disabled={busy || !unit}>Save</button>
      </form>
      {action !== 'on' && <p className="muted">People in units where this ends up off lose access at once. Nothing is deleted.</p>}
    </section>
  );
}
