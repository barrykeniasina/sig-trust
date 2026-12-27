import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Download, ExternalLink, FileImage, FileText } from 'lucide-react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import { requestLink } from './MyRequests';
import './my-requests.css';

type Kind = 'certificate' | 'attachment';
type Doc = {
  kind: Kind; id: number; source: 'leave' | 'absence'; request_id: number; reference: string; title: string;
  detail: string; date: string; added_by: string | null;
};
type Result = { documents: Doc[]; kinds: Kind[]; counts: Partial<Record<Kind, number>>; any: boolean; total: number; page: number; pages: number };
const KINDS: Record<Kind, string> = { certificate: 'Leave certificates', attachment: 'My supporting documents' };
const FILES = '/attendance/api/v1';

/** Own documents in one place. Each opens through its existing link, which checks the access again. */
export default function MyDocuments() {
  const [params, setParams] = useSearchParams();
  const [data, setData] = useState<Result>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(true);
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
    api<Result>('/me/documents?' + query).then(r => { if (active) { setData(r); setError(''); } })
      .catch(e => { if (active) setError(describeError(e)); }).finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [query]);

  const kind = params.get('kind') ?? '';
  return <div className="my-requests">
    <h1>My Documents</h1>
    <p className="muted">Your Annual Leave certificates and approval letters, and the documents attached to your absence or lateness reasons. Your supervisor and HR can also open documents attached to a reason they review.</p>
    <Notice kind="error">{error}</Notice>
    <div className="toolbar">
      <label>Search
        <input type="search" value={text} maxLength={100} placeholder="Reference, name or date" onChange={e => setText(e.target.value)} />
      </label>
      {(data?.kinds.length ?? 0) > 1 && <label>Type
        <select value={kind} onChange={e => change('kind', e.target.value)}>
          <option value="">All documents</option>
          {data!.kinds.map(k => <option key={k} value={k}>{KINDS[k]} ({data!.counts[k] ?? 0})</option>)}
        </select>
      </label>}
      {!!(kind || params.get('search')) && <button type="button" className="secondary" onClick={() => { setText(''); setParams({}, { replace: true }); }}>Clear</button>}
    </div>
    {!data ? !error && <p className="empty">Loading…</p>
      : !data.documents.length ? <p className="empty">{data.any ? 'No documents match. Change or clear the filters.'
        : data.kinds.includes('certificate') ? 'No documents yet. A certificate appears here once your Annual Leave has its final approval.' : 'No documents yet.'}</p>
      : <div className="table-wrap">
        <table>
          <thead><tr><th scope="col">Document</th><th scope="col">For</th><th scope="col">Date</th><th scope="col">Request</th><th scope="col">Open</th></tr></thead>
          <tbody>{data.documents.map(d => <tr key={d.kind + d.id}>
            <td><strong className="document-name">{d.kind === 'certificate' ? <FileText size={16} aria-hidden /> : <FileImage size={16} aria-hidden />}{d.title}</strong></td>
            <td data-label="For"><span>{d.detail}</span></td>
            <td data-label="Date"><span>{d.kind === 'certificate' ? 'Issued' : 'Added'} {d.date}</span>{d.added_by && <small>by {d.added_by}</small>}</td>
            <td data-label="Request"><Link to={requestLink({ source: d.source, id: d.request_id })}>{d.reference}</Link></td>
            <td data-label="Open">{d.kind === 'certificate'
              ? <a className="button small" href={`${FILES}/me/leave-requests/${d.id}/certificate.pdf`} download aria-label={`Download certificate PDF for ${d.reference}`}><Download size={14} aria-hidden />Download PDF</a>
              : <a className="button small" href={`${FILES}/absence-reasons/${d.request_id}/documents/${d.id}`} target="_blank" rel="noreferrer" aria-label={`View ${d.title}, opens in a new tab`}><ExternalLink size={14} aria-hidden />View</a>}</td>
          </tr>)}</tbody>
        </table>
      </div>}
    {data && data.pages > 1 && <div className="actions my-requests-pages">
      <button type="button" className="small secondary" disabled={busy || data.page === 1} onClick={() => change('page', String(data.page - 1))}>Previous</button>
      <span>Page {data.page} of {data.pages} · {data.total} documents</span>
      <button type="button" className="small secondary" disabled={busy || data.page === data.pages} onClick={() => change('page', String(data.page + 1))}>Next</button>
    </div>}
  </div>;
}
