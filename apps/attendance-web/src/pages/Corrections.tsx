import { useCallback, useEffect, useState } from 'react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';

interface Correction {
  id: number;
  employee_id: string;
  employee_name: string | null;
  kind: 'add' | 'void' | 'replace';
  original_event: { type: string; at: string } | null;
  proposed_event_type: string | null;
  proposed_at: string | null;
  reason: string;
  status: 'pending' | 'approved' | 'rejected';
  requested_by: string | null;
  decided_by: string | null;
  decision_note: string | null;
  created_at: string;
  can_decide: boolean;
}

const KIND: Record<string, string> = { add: 'Add missing punch', void: 'Remove punch', replace: 'Replace punch' };

export default function Corrections() {
  const { user } = useAuth();
  const [status, setStatus] = useState(user.role === 'officer' ? 'all' : 'pending');
  const [items, setItems] = useState<Correction[]>([]);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const load = useCallback(async () => {
    try {
      setItems((await api<{ requests: Correction[] }>(`/corrections?status=${status}`)).requests);
    } catch (e) {
      setError(describeError(e));
    }
  }, [status]);

  useEffect(() => {
    load();
  }, [load]);

  async function decide(id: number, decision: 'approve' | 'reject') {
    setError('');
    setMessage('');
    let note: string | null = null;
    if (decision === 'reject') {
      note = window.prompt('Reason for rejecting this request (shown to the officer):');
      if (!note) return;
    }
    try {
      await api(`/corrections/${id}/decision`, { method: 'POST', body: { decision, note } });
      setMessage(decision === 'approve' ? 'Approved. A correction record was added; the original is preserved.' : 'Rejected.');
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <>
      <h1>{user.role === 'officer' ? 'My correction requests' : 'Correction requests'}</h1>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{message}</Notice>
      <div className="toolbar">
        <label>
          Show
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="pending">Pending</option>
            <option value="approved">Approved</option>
            <option value="rejected">Rejected</option>
            <option value="all">All</option>
          </select>
        </label>
      </div>
      {items.length === 0 ? (
        <p className="empty">No requests.</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th scope="col">Requested</th>
                <th scope="col">Officer</th>
                <th scope="col">Change</th>
                <th scope="col">Reason</th>
                <th scope="col">Status</th>
                <th scope="col">Action</th>
              </tr>
            </thead>
            <tbody>
              {items.map((c) => (
                <tr key={c.id}>
                  <td>{c.created_at}</td>
                  <td>
                    {c.employee_name}
                    <br />
                    <small>{c.employee_id}</small>
                  </td>
                  <td>
                    <strong>{KIND[c.kind]}</strong>
                    {c.original_event && (
                      <div>
                        <small>
                          Was: {c.original_event.type} {c.original_event.at}
                        </small>
                      </div>
                    )}
                    {c.proposed_at && (
                      <div>
                        <small>
                          New: {c.proposed_event_type} {c.proposed_at}
                        </small>
                      </div>
                    )}
                  </td>
                  <td className="reason">{c.reason}</td>
                  <td>
                    <span className={`status status-${c.status}`}>{c.status}</span>
                    {c.decided_by && <div><small>by {c.decided_by}</small></div>}
                    {c.decision_note && <div><small>{c.decision_note}</small></div>}
                  </td>
                  <td>
                    {c.can_decide ? (
                      <div className="actions">
                        <button className="primary small" onClick={() => decide(c.id, 'approve')}>
                          Approve
                        </button>
                        <button className="danger small" onClick={() => decide(c.id, 'reject')}>
                          Reject
                        </button>
                      </div>
                    ) : (
                      '—'
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
