import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ContactRound, Network, RefreshCw } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import './supervisors.css';

type Row = {
  id: string;
  name: string;
  title: string | null;
  current: string | null;
  manager: string | null;
  reason: string | null;
  revision: string | null;
};
type Result = { rows: Row[]; success: string | null; problem: string | null };
const endpoint = '/directory-changes/supervisors';
const categories = ['Missing supervisor', 'Different supervisor', 'Needs attention'];
const category = (r: Row) => r.reason ? 2 : r.current !== null ? 1 : 0;

export default function Supervisors() {
  const { user } = useAuth();
  const [data, setData] = useState<Result>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [tab, setTab] = useState(0);
  const [query, setQuery] = useState('');
  const [ids, setIds] = useState<string[]>([]);
  const [reference, setReference] = useState('');
  const dialog = useRef<HTMLDialogElement>(null);
  const rows = data?.rows ?? [];
  const visible = rows.filter(r => category(r) === tab && [r.name, r.title, r.current, r.manager, r.reason]
    .some(v => v?.toLowerCase().includes(query.trim().toLowerCase()))).sort((a,b) => a.name.localeCompare(b.name));
  const selected = rows.filter(r => ids.includes(r.id));

  async function load() {
    setBusy(true);
    setError('');
    setIds([]);
    try {
      const result = await api<Result>(endpoint);
      setData(result);
      setTab(result.rows.length ? Math.min(...result.rows.map(category)) : 0);
      setQuery('');
    } catch (e) { setData(undefined); setError(describeError(e)); }
    finally { setBusy(false); }
  }
  useEffect(() => { void load(); }, []);

  async function confirm() {
    setBusy(true);
    setError('');
    setDone('');
    try {
      await api(endpoint, { method: 'POST', body: {
        reference: reference.trim(), confirmed: true, rows: selected.map(({ id, revision }) => ({ id, revision })),
      } });
      setDone(selected.length === 1 ? 'Supervisor confirmed.' : selected.length + ' supervisors confirmed.');
      await load();
    } catch (e) {
      setError(e instanceof ApiError && e.status === 409 ? 'A refresh is running. Reload and review again.'
        : e instanceof ApiError ? Object.values(e.fields).flat()[0] || describeError(e) : describeError(e));
      setIds([]);
    } finally {
      dialog.current?.close();
      setBusy(false);
    }
  }

  return <section className="supervisors">
    <header>
      <h1>Supervisors to confirm</h1>
      {user.directory_access && <Link className="button" to="/employee-directory"><ContactRound size={16} aria-hidden />Employee Directory</Link>}
      {user.reporting_access && <Link className="button" to="/organisation?view=reporting-lines"><Network size={16} aria-hidden />Reporting lines</Link>}
      <button disabled={busy} onClick={() => { setDone(''); void load(); }}><RefreshCw size={15} /> Reload list</button>
    </header>
    <p>Compare the Entra manager with the supervisor saved in Workforce. Only confirmed changes update employee records.</p>
    <Notice kind="success">{done}</Notice>
    <Notice kind="error">{error}</Notice>
    {busy && !data && <p role="status">Checking supervisors…</p>}
    {data?.success && <p className="muted">Directory refreshed {new Date(data.success).toLocaleString()}</p>}
    <Notice kind="info">{data?.problem}</Notice>
    {data && !data.problem && <>
      <div className="sc-tabs" role="group" aria-label="Supervisor status">
        {categories.map((label, i) => <button key={label} aria-pressed={tab === i}
          onClick={() => { setTab(i); setIds([]); setQuery(''); }}>{label} · {rows.filter(r => category(r) === i).length}</button>)}
      </div>
      <div className="sc-actions">
        <input type="search" value={query} aria-label="Search supervisors" placeholder="Search people or managers" onChange={e => { setQuery(e.target.value); setIds([]); }} />
        {tab === 0 && <button disabled={!visible.length} onClick={() => setIds(visible.slice(0,20).map(r => r.id))}>Select first {Math.min(20,visible.length)}</button>}
        {tab !== 2 && <button disabled={busy || !selected.length} className="primary" onClick={() => {
          setReference(''); dialog.current?.showModal();
        }}>Review selected ({selected.length})</button>}
      </div>
      <p className="muted">{['Fill up to 20 empty supervisors together.', 'Review each replacement individually. Check why the current supervisor was chosen.', 'Resolve these issues before confirming.'][tab]}</p>
      <div className="sc-table">
        <div className="sc-row sc-head"><span>Person</span><span>Workforce supervisor</span><span>Entra manager</span><span>{tab === 2 ? 'Reason' : 'Select'}</span></div>
        {!visible.length && <p>{query ? 'No matches.' : 'No records in this list.'}</p>}
        {visible.map(r => <label className="sc-row" key={r.id}>
          <span><strong>{r.name || 'Name unavailable'}</strong><small>{r.title}</small></span>
          <span><b>Workforce supervisor</b>{r.current ?? 'Not set'}</span>
          <span><b>Entra manager</b>{r.manager || 'Unavailable'}</span>
          <span>{r.reason || <input type={tab === 0 ? 'checkbox' : 'radio'} aria-label={'Select ' + r.name}
            checked={ids.includes(r.id)} disabled={busy || (ids.length >= 20 && !ids.includes(r.id))}
            onChange={e => setIds(tab === 1 ? [r.id] : e.target.checked ? [...ids, r.id] : ids.filter(id => id !== r.id))} />}</span>
        </label>)}
      </div>
    </>}
    <dialog ref={dialog} aria-labelledby="sc-review" onCancel={e => { if (busy) e.preventDefault(); }}>
      <form onSubmit={e => { e.preventDefault(); void confirm(); }}>
        <h2 id="sc-review">{tab === 1 ? 'Replace supervisor?' : 'Confirm supervisors'}</h2>
        {selected.map(r => <p key={r.id}><strong>{r.name}</strong><br />{r.current ?? 'Not set'} → {r.manager}</p>)}
        <p>Workforce saves this as an HR decision. Current leave routing may change immediately. Existing workflow assignments stay in place. AD and Entra stay unchanged.</p>
        <label>HR reference<input required minLength={3} maxLength={80} value={reference} placeholder="HR-123" onChange={e => setReference(e.target.value)} /></label>
        <div className="sc-actions">
          <button type="button" disabled={busy} onClick={() => dialog.current?.close()}>Cancel</button>
          <button className="primary" disabled={busy || !selected.length}>{busy ? 'Verifying…' : 'Use Entra manager'}</button>
        </div>
      </form>
    </dialog>
  </section>;
}
