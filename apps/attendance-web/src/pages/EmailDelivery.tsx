import { useSearchParams } from 'react-router-dom';
import { useEffect, useState } from 'react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';

interface History {
  driver: string;
  blocked: boolean;
  sender: string | null;
  test_to: string;
  more: boolean;
  messages: {
    id: number; event: string; recipient: string; destination: string | null;
    time: string; status: string; error: string | null;
  }[];
}

export default function EmailDelivery() {
  const [search] = useSearchParams();
  const [status, setStatus] = useState(search.get('status') === 'failed' ? 'failed' : '');
  const [page, setPage] = useState(1);
  const [refresh, setRefresh] = useState(0);
  const [data, setData] = useState<History>();
  const [error, setError] = useState('');
  const [preview, setPreview] = useState('');
  useEffect(() => {
    let current = true;
    setError('');
    setPreview('');
    api<History>('/email-delivery?page=' + page + (status ? '&status=' + status : ''))
      .then(result => { if (current) setData(result); })
      .catch(e => { if (current) setError(describeError(e)); });
    return () => { current = false; };
  }, [page, status, refresh]);

  function open(id: number) {
    setPreview('/attendance/api/v1/email-delivery/' + id);
  }

  return <>
    <h1>Email delivery</h1>
    <Notice kind="error">{error}</Notice>
    {data && <section className="card">
      <h2>{data.driver === 'log' ? 'Log only · No email leaves Workforce' : data.driver === 'preview' ? 'Preview only · No email leaves Workforce'
        : data.blocked ? 'Sending blocked · Configure a valid test mailbox' : data.driver === 'off' ? 'Email is off' : data.test_to ? 'Test mode · All email goes to ' + data.test_to : 'Microsoft Graph'}</h2>
      <p className="muted">Sender {data.sender || 'not configured'} · Sent means Microsoft Graph accepted the message. Inbox delivery is unconfirmed.</p>
      <div className="toolbar">
        <label>Delivery status
          <select value={status} onChange={e => { setStatus(e.target.value); setPage(1); }}>
            <option value="">All statuses</option>
            <option value="pending">Pending</option><option value="sent">Sent</option>
            <option value="failed">Failed</option><option value="preview">Preview</option><option value="logged">Logged</option>
          </select>
        </label>
        <button className="secondary" onClick={() => setRefresh(v => v + 1)}>Refresh</button>
        <button className="secondary" onClick={() => open(0)}>Preview sample email</button>
      </div>
      {data.messages.length ? <div className="table-wrap"><table>
        <thead><tr><th>Time</th><th>Notification</th><th>Intended recipient</th><th>Destination</th><th>Status</th><th>Details</th></tr></thead>
        <tbody>{data.messages.map(row => <tr key={row.id}>
          <td>{row.time}</td><td>{row.event.replace(/[._]/g, ' ')}</td><td>{row.recipient}</td><td>{row.destination || '—'}</td>
          <td><strong>{row.status}</strong></td>
          <td>{row.error}{row.status === 'preview' && <button className="small secondary" onClick={() => open(row.id)}>View email</button>}</td>
        </tr>)}</tbody>
      </table></div> : <p className="empty">No matching email notifications yet.</p>}
      {(page > 1 || data.more) && <div className="actions">
        <button disabled={page === 1} onClick={() => setPage(page - 1)}>Previous</button>
        Page {page}
        <button disabled={!data.more} onClick={() => setPage(page + 1)}>Next</button>
      </div>}
    </section>}
    {preview && <dialog className="annual-dialog" aria-label="Email preview" ref={el => { if (el && !el.open) el.showModal(); }} onClose={() => setPreview('')}>
      <button className="secondary" onClick={() => setPreview('')}>Close</button>
      <iframe title="Email preview" sandbox="" src={preview} style={{ width: '100%', height: '70vh', border: 0 }} />
    </dialog>}
  </>;
}
