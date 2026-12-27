import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ArrowLeft, Download, ExternalLink, FileImage, RefreshCw } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import { routeAccess } from '../navigation';
import Notice from '../components/Notice';
import './my-requests.css';

type Source = 'leave' | 'correction' | 'absence';
type Status = 'pending' | 'returned' | 'approved' | 'rejected' | 'cancelled';
export type MyRequest = {
  source: Source; id: number; reference: string; title: string; at: number; submitted: string;
  status: Status; stage: string | null; with: string | null; certificate: boolean;
};
type Detail = MyRequest & {
  facts: { label: string; value: string }[];
  timeline: { title: string; by: string | null; at: string | null; note: string | null; state: 'done' | 'current' | 'next' }[];
  documents: { id: number; name: string }[];
};
type Result = {
  requests: MyRequest[]; sources: Source[]; counts: Partial<Record<Status, number>>;
  any: boolean; total: number; page: number; pages: number;
};

export const REQUEST_STATUS: Record<Status, string> = {
  pending: 'Pending', returned: 'Returned to you', approved: 'Approved', rejected: 'Rejected', cancelled: 'Cancelled',
};
const SOURCES: Record<Source, string> = {
  leave: 'Leave', correction: 'Attendance corrections', absence: 'Absence & lateness reasons',
};
const FILES = '/attendance/api/v1';
export const requestLink = (r: Pick<MyRequest, 'source' | 'id'>) => `/my-requests?request=${r.source}-${r.id}`;

/** The page the request was made on, where it is corrected or cancelled. */
const original = (r: MyRequest): [string, '/my-leave' | '/corrections' | '/absence'] =>
  r.source === 'leave' ? ['/my-leave?request=' + r.id, '/my-leave']
    : r.source === 'correction' ? ['/corrections?mine=1', '/corrections'] : ['/absence?mine=1', '/absence'];

function nextAction(r: MyRequest): string {
  if (r.status === 'returned') return 'Correct it and send it again';
  if (r.status === 'pending') return `Waiting for ${r.with === 'Your supervisor' ? 'your supervisor' : r.with}`;
  return r.certificate ? 'Certificate ready to download' : 'Nothing to do';
}

function Badge({ status }: { status: Status }) {
  return <span className={`status status-${status === 'returned' ? 'needs_review' : status}`}>{REQUEST_STATUS[status]}</span>;
}

function Certificate({ r }: { r: MyRequest }) {
  return <a className="button small" href={`${FILES}/me/leave-requests/${r.id}/certificate.pdf`} download
    aria-label={`Download certificate PDF for ${r.reference}`}>
    <Download size={14} aria-hidden />Certificate PDF
  </a>;
}

export default function MyRequests() {
  const [params] = useSearchParams();
  const request = params.get('request');
  return request ? <One key={request} request={request} /> : <List />;
}

function List() {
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
    api<Result>('/me/requests?' + query).then(r => { if (active) { setData(r); setError(''); } })
      .catch(e => { if (active) setError(describeError(e)); }).finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [query, refresh]);

  const status = params.get('status') ?? '';
  const filtered = !!(status || params.get('source') || params.get('search'));
  return <div className="my-requests">
    <div className="card-heading">
      <h1>My Requests</h1>
      <button type="button" className="small secondary" disabled={busy} onClick={() => setRefresh(v => v + 1)}>
        <RefreshCw size={14} aria-hidden />{busy ? 'Updating…' : 'Refresh'}
      </button>
    </div>
    <p className="muted">Everything you have asked for, and where it is now. Open a request to see each step.</p>
    <Notice kind="error">{error}</Notice>
    <div className="toolbar">
      <label>Search
        <input type="search" value={text} maxLength={100} placeholder="Reference or type" onChange={e => setText(e.target.value)} />
      </label>
      {(data?.sources.length ?? 0) > 1 && <label>Type
        <select value={params.get('source') ?? ''} onChange={e => change('source', e.target.value)}>
          <option value="">All types</option>
          {data!.sources.map(s => <option key={s} value={s}>{SOURCES[s]}</option>)}
        </select>
      </label>}
      <label>Status
        <select value={status} onChange={e => change('status', e.target.value)}>
          <option value="">All statuses</option>
          {(Object.keys(REQUEST_STATUS) as Status[]).map(s =>
            <option key={s} value={s}>{REQUEST_STATUS[s]} ({data?.counts[s] ?? 0})</option>)}
        </select>
      </label>
      {filtered && <button type="button" className="secondary" onClick={() => { setText(''); setParams({}, { replace: true }); }}>Clear</button>}
    </div>
    {!data ? !error && <p className="empty">Loading…</p>
      : !data.requests.length ? <p className="empty">{data.any ? 'No requests match. Change or clear the filters.' : 'You have not made any requests yet.'}</p>
      : <div className="table-wrap">
        <table>
          <thead><tr>
            <th scope="col">Request</th><th scope="col">Submitted</th><th scope="col">Current stage</th>
            <th scope="col">Status</th><th scope="col">Next step</th>
          </tr></thead>
          <tbody>{data.requests.map(r => <tr key={r.reference}>
            <td><Link to={requestLink(r)}><strong>{r.title}</strong></Link><small>{r.reference}</small></td>
            <td data-label="Submitted">{r.submitted.slice(0, 10)}</td>
            <td data-label="Stage">{r.stage ?? '—'}{r.with && r.status !== 'pending' && r.status !== 'returned' && <small>{r.with}</small>}</td>
            <td data-label="Status"><Badge status={r.status} /></td>
            <td data-label="Next">{r.certificate ? <Certificate r={r} /> : nextAction(r)}</td>
          </tr>)}</tbody>
        </table>
      </div>}
    {data && data.pages > 1 && <div className="actions my-requests-pages">
      <button type="button" className="small secondary" disabled={busy || data.page === 1} onClick={() => change('page', String(data.page - 1))}>Previous</button>
      <span>Page {data.page} of {data.pages} · {data.total} requests</span>
      <button type="button" className="small secondary" disabled={busy || data.page === data.pages} onClick={() => change('page', String(data.page + 1))}>Next</button>
    </div>}
  </div>;
}

function One({ request }: { request: string }) {
  const { user } = useAuth();
  const [r, setR] = useState<Detail>();
  const [error, setError] = useState('');
  useEffect(() => {
    let active = true;
    const [, source, id] = /^(leave|correction|absence)-(\d{1,15})$/.exec(request) ?? [];
    if (!source) { setError('This request is not available.'); return; }
    api<Detail>(`/me/requests/${source}/${id}`).then(d => { if (active) setR(d); })
      .catch(e => { if (active) setError(e instanceof ApiError && e.status === 404 ? 'This request is not available.' : describeError(e)); });
    return () => { active = false; };
  }, [request]);

  const back = <Link className="button small" to="/my-requests"><ArrowLeft size={14} aria-hidden />All my requests</Link>;
  if (!r) return <div className="my-requests"><h1>My Requests</h1>{error ? <Notice kind="error">{error}</Notice> : <p>Loading…</p>}{back}</div>;
  const [url, path] = original(r);
  return <div className="my-requests">
    {back}
    <div className="card-heading"><h1>{r.title} <small>{r.reference}</small></h1><Badge status={r.status} /></div>
    <div className="my-requests-columns">
      <section className="card">
        <h2>Progress</h2>
        <ol className="timeline">{r.timeline.map((e, i) => <li key={i} className={e.state} aria-current={e.state === 'current' ? 'step' : undefined}>
          <strong>{e.title}</strong>
          <small>{[e.by, e.at].filter(Boolean).join(' · ')}</small>
          {e.note && <q>{e.note}</q>}
        </li>)}</ol>
      </section>
      <section className="card">
        <h2>Request</h2>
        <dl>
          <dt>Submitted</dt><dd>{r.submitted}</dd>
          {r.facts.map(f => <div key={f.label}><dt>{f.label}</dt><dd>{f.value}</dd></div>)}
          <dt>Next step</dt><dd>{nextAction(r)}</dd>
          {r.documents.length > 0 && <><dt>Supporting documents</dt><dd>{r.documents.map(d =>
            <a key={d.id} className="document" href={`${FILES}/absence-reasons/${r.id}/documents/${d.id}`} target="_blank" rel="noreferrer">
              <FileImage size={14} aria-hidden />{d.name}
            </a>)}</dd></>}
        </dl>
        <div className="actions">
          {r.certificate && <Certificate r={r} />}
          {routeAccess[path](user) && <Link className={r.status === 'returned' ? 'button primary' : 'button small'} to={url}>
            {r.status !== 'returned' && <ExternalLink size={14} aria-hidden />}
            {r.status === 'returned' ? 'Correct and send again' : r.source === 'leave' ? 'Open in My Leave' : 'Open the original page'}
          </Link>}
        </div>
      </section>
    </div>
  </div>;
}
