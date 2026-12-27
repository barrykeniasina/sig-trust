import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Settings2 } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';
import UnitFilters, { ANYWHERE, type Place } from '../components/UnitFilters';
import { chain, type Unit } from '../units';

type Module = { key: string; name: string; description: string; on: number[] };
type Setting = { unit_id: number; path: string; module: string; enabled: boolean; reference: string; changed_by: string | null; changed_at: string };
type Data = { modules: Module[]; settings: Setting[]; units: (Unit & { path: string })[] };

/** The lowest of ministry, division and unit that is chosen. */
const lowest = (place: Place) => Number(place.unit || place.division || place.ministry);

/** Which ministries, divisions and units use a module. A setting covers everything below it; the nearest one wins. */
export default function Modules() {
  const [data, setData] = useState<Data>();
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [place, setPlace] = useState(ANYWHERE);
  const [state, setState] = useState('');
  const within = lowest(place);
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
      {data && <div className="toolbar unit-filters">
        <UnitFilters units={data.units} place={place} onChange={setPlace} />
        <label>Setting
          <select value={state} onChange={e => setState(e.target.value)}>
            <option value="">On or off</option>
            <option value="on">On</option>
            <option value="off">Off</option>
          </select>
        </label>
        {(within > 0 || state) && <button className="secondary" onClick={() => { setPlace(ANYWHERE); setState(''); }}>Clear</button>}
      </div>}
      {data?.modules.map(m => <ModuleCard key={m.key} module={m} data={data} place={place} state={state}
        onDone={message => { setError(''); setDone(message); void load(); }} />)}
    </>
  );
}

function ModuleCard({ module, data, place, state, onDone }: {
  module: Module; data: Data; place: Place; state: string; onDone: (m: string) => void;
}) {
  const settings = data.settings.filter(s => s.module === module.key);
  const within = lowest(place);
  const byId = new Map<number, Unit>(data.units.map(u => [u.id, u]));
  const inside = (id: number) => !within || chain(id, byId).has(within);
  const shown = settings.filter(s => inside(s.unit_id) && (!state || s.enabled === (state === 'on')));
  const chosen = data.units.find(u => u.id === within);
  const nearest = nearestSetting(within, settings, byId);
  const [changing, setChanging] = useState(false);
  return (
    <section className="card">
      <div className="card-heading">
        <h2>{module.name}</h2>
        <button className="primary" onClick={() => setChanging(true)}><Settings2 size={14} aria-hidden /> Change setting</button>
      </div>
      <p>{module.description}</p>
      <p className="muted">On for {module.on.length} {module.on.length === 1 ? 'unit' : 'units'}, counting those below each setting.</p>
      {chosen && <p><strong>{module.on.includes(within) ? 'On' : 'Off'} for {chosen.name}</strong>{!chosen.active ? ': the unit is inactive.' : !nearest ? ': no setting here or above.'
        : nearest.unit_id === within ? ': its own setting.' : `: it follows ${nearest.path}.`}</p>}
      {settings.length > 0 && shown.length < settings.length && <p className="muted" role="status">{shown.length} of {settings.length} settings</p>}
      {shown.length ? <div className="table-wrap"><table>
        <thead><tr><th>Unit</th><th>Setting</th><th>Reference</th><th>Changed</th></tr></thead>
        <tbody>{shown.map(s => <tr key={s.unit_id}>
          <td>{s.path}</td><td><strong>{s.enabled ? 'On' : 'Off'}</strong></td><td>{s.reference}</td>
          <td>{new Date(s.changed_at.replace(' ', 'T') + 'Z').toLocaleString()}{s.changed_by ? ' by ' + s.changed_by : ''}</td>
        </tr>)}</tbody>
      </table></div> : !settings.length && <p>Off everywhere.</p>}
      {changing && <ChangeSetting module={module} data={data} settings={settings} from={place} onClose={() => setChanging(false)}
        onSaved={message => { setChanging(false); onDone(message); }} />}
    </section>
  );
}

/** The nearest setting, from the unit upwards. */
const nearestSetting = (id: number, settings: Setting[], byId: Map<number, Unit>) =>
  [...chain(id, byId)].map(unit => settings.find(s => s.unit_id === unit)).find(s => s);

function ChangeSetting({ module, data, settings, from, onClose, onSaved }: {
  module: Module; data: Data; settings: Setting[]; from: Place; onClose: () => void; onSaved: (m: string) => void;
}) {
  const [place, setPlace] = useState(from);
  const [action, setAction] = useState('');
  const [reference, setReference] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => { dialog.current?.showModal(); }, []);
  const byId = new Map<number, Unit>(data.units.map(u => [u.id, u]));
  const unit = data.units.find(u => u.id === lowest(place));
  const own = settings.find(s => s.unit_id === unit?.id);
  const nearest = unit && nearestSetting(unit.id, settings, byId);
  async function save(event: FormEvent) {
    event.preventDefault();
    if (!unit) return;
    setBusy(true);
    setError('');
    try {
      await api('/modules', { method: 'PUT', body: { unit_id: unit.id, module: module.key, reference: reference.trim(),
        enabled: action === 'remove' ? null : action === 'on' } });
      onSaved(`${module.name} updated for ${unit.name}.`);
    } catch (e) {
      setError(e instanceof ApiError ? Object.values(e.fields).flat()[0] || describeError(e) : describeError(e));
      setBusy(false);
    }
  }
  const title = 'module-' + module.key;
  return <dialog ref={dialog} className="form-dialog" aria-labelledby={title} onClose={onClose} onCancel={e => { if (busy) e.preventDefault(); }}>
    <form onSubmit={save}>
      <h2 id={title}>Change setting: {module.name}</h2>
      <p className="muted">The setting is for the lowest one you choose and everything below it that has no setting of its own.</p>
      <Notice kind="error">{error}</Notice>
      <UnitFilters units={data.units} place={place} onChange={p => { setPlace(p); setAction(''); setError(''); }} />
      {unit && <p>{module.name} is <strong>{module.on.includes(unit.id) ? 'on' : 'off'}</strong> for {unit.name} now{!unit.active ? ': the unit is inactive.'
        : !nearest ? ': no setting here or above.' : own ? ': its own setting.' : `: it follows ${nearest.path}.`}</p>}
      <label>Setting
        <select required value={action} disabled={!unit} onChange={e => setAction(e.target.value)}>
          <option value="">Choose…</option>
          {unit?.active && <option value="on">On</option>}
          <option value="off">Off</option>
          {own && <option value="remove">Remove (follow the unit above)</option>}
        </select>
      </label>
      <label>Approval reference
        <input required minLength={3} maxLength={80} pattern="[a-zA-Z0-9][a-zA-Z0-9._\/\-]+" title="Letters, numbers, dot, dash, underscore and slash"
          value={reference} onChange={e => setReference(e.target.value)} />
      </label>
      {(action === 'off' || action === 'remove') && <p className="muted">People in units where this ends up off lose access at once. Nothing is deleted.</p>}
      <div className="form-dialog-actions">
        <button type="button" disabled={busy} onClick={() => dialog.current?.close()}>Cancel</button>
        <button className="primary" disabled={busy || !unit || !action}>{busy ? 'Saving…' : 'Save'}</button>
      </div>
    </form>
  </dialog>;
}
