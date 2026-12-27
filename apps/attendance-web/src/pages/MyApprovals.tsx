import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Camera, RefreshCw, UserCheck } from 'lucide-react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import './my-requests.css';

type Source = 'leave' | 'correction' | 'absence';
type Task = {
  source: Source; id: number; reference: string; title: string; detail: string; officer: string; unit: string | null;
  stage: string; since: string; acting_for: string | null; late: boolean; due: string | null; action: string;
};
type Result = {
  approvals: Task[]; sources: Source[]; counts: Partial<Record<Source, number>>; any: boolean; late: number;
  photos: number | null; total: number; page: number; pages: number;
};
const SOURCES: Record<Source, string> = {
  leave: 'Leave', correction: 'Attendance corrections', absence: 'Absence & lateness reasons',
};
const PAGES: Record<Source, string> = { leave: '/leave', correction: '/corrections', absence: '/absence' };
const link = (t: Task) => `${PAGES[t.source]}?request=${t.id}`;

/** Everything this person can decide now. The decision itself is made on the page each item opens. */
export default function MyApprovals() {
  const { user } = useAuth();
  const [params, setParams] = useSearchParams();
  const [data, setData] = useState<Result>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(true);
  const [refresh, setRefresh] = useState(0);
  const [text, setText] = useState(params.get('search') ?? '');
  const query = params.toString();

  function change(key: string, value: string) {
    setParams(now => {
      const next = new URLSearchParams(now);
      if (value) next.set(key, value); else next.delete(key);
      if (key !== 'page') next.delete('page');
      return next;
    }, { replace: true });
  }
  useEffect(() => {
    const value = text.trim();
    if (value === (params.get('search') ?? '')) return;
    const timer = window.setTimeout(() => change('search', value), 300);
    return () => clearTimeout(timer);
  }, [text]);
  useEffect(() => {
    let active = true;
    setBusy(true);
    api<Result>('/me/approvals?' + query).then(r => { if (active) { setData(r); setError(''); } })
      .catch(e => { if (active) setError(describeError(e)); }).finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [query, refresh]);
  useEffect(() => {
    const update = () => { if (!document.hidden) setRefresh(v => v + 1); };
    document.addEventListener('visibilitychange', update);
    return () => document.removeEventListener('visibilitychange', update);
  }, []);

  const source = params.get('source') ?? '';
  return <div className="my-requests">
    <div className="card-heading">
      <h1>My Approvals</h1>
      <button type="button" className="small secondary" disabled={busy}
        onClick={() => { setRefresh(v => v + 1); window.dispatchEvent(new Event('approvals-changed')); }}>
        <RefreshCw size={14} aria-hidden />{busy ? 'Updating…' : 'Refresh'}
      </button>
    </div>
    <p className="muted">Requests you can decide now, overdue first and then the longest waiting. If your team shares a step, it disappears here once a colleague decides it.</p>
    <Notice kind="error">{error}</Notice>
    {!!data?.late && <Notice kind="info">{data.late === 1 ? '1 request is' : `${data.late} requests are`} overdue.</Notice>}
    <div className="toolbar">
      <label>Search
        <input type="search" value={text} maxLength={100} placeholder="Officer or reference" onChange={e => setText(e.target.value)} />
      </label>
      {(data?.sources.length ?? 0) > 1 && <label>Type
        <select value={source} onChange={e => change('source', e.target.value)}>
          <option value="">All types</option>
          {data!.sources.map(s => <option key={s} value={s}>{SOURCES[s]} ({data!.counts[s] ?? 0})</option>)}
        </select>
      </label>}
      {!!(source || params.get('search')) && <button type="button" className="secondary" onClick={() => { setText(''); setParams({}, { replace: true }); }}>Clear</button>}
    </div>
    {!data ? !error && <p className="empty">Loading…</p>
      : !data.approvals.length ? <p className="empty">{data.any ? 'Nothing matches. Change or clear the filters.' : 'Nothing is waiting for you.'}</p>
      : <div className="table-wrap">
        <table>
          <thead><tr>
            <th scope="col">Officer</th><th scope="col">Request</th><th scope="col">Stage</th>
            <th scope="col">Waiting since</th><th scope="col">Action</th>
          </tr></thead>
          <tbody>{data.approvals.map(t => <tr key={t.reference}>
            <td><strong>{t.officer}</strong>{t.unit && <small>{t.unit}</small>}</td>
            <td data-label="Request"><span>{t.title}</span><small>{t.reference} · {t.detail}</small></td>
            <td data-label="Stage"><span>{t.stage}</span>{t.action !== 'Review' && <small>To do: {t.action.toLowerCase()}</small>}{t.acting_for && <small>You act for {t.acting_for}</small>}</td>
            <td data-label="Waiting"><span>{t.since.slice(0, 10)}</span>
              {t.late ? <small><span className="status status-rejected">Overdue</span></small> : t.due && <small>Due {t.due}</small>}</td>
            <td data-label="Action"><Link className="button small" to={link(t)} aria-label={`Review ${t.officer}, ${t.reference}`}>Review</Link></td>
          </tr>)}</tbody>
        </table>
      </div>}
    {data && data.pages > 1 && <div className="actions my-requests-pages">
      <button type="button" className="small secondary" disabled={busy || data.page === 1} onClick={() => change('page', String(data.page - 1))}>Previous</button>
      <span>Page {data.page} of {data.pages} · {data.total} requests</span>
      <button type="button" className="small secondary" disabled={busy || data.page === data.pages} onClick={() => change('page', String(data.page + 1))}>Next</button>
    </div>}
    {(!!data?.photos || user.supervisor_confirmation) && <section className="card other-checks">
      <h2>Other checks</h2>
      <p className="muted">These are done in batches on their own pages and are not in the count above.</p>
      <div className="actions">
        {!!data?.photos && <Link className="button small" to="/corrections"><Camera size={14} aria-hidden />Clock-in photos to check ({data.photos})</Link>}
        {user.supervisor_confirmation && <Link className="button small" to="/directory-changes/supervisors"><UserCheck size={14} aria-hidden />Supervisor confirmations</Link>}
      </div>
    </section>}
  </div>;
}
