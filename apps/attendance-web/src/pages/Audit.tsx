import { useEffect, useState } from 'react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';

interface AuditEvent {
  id: number;
  at: string;
  actor: string;
  action: string;
  object: string | null;
  metadata: Record<string, unknown> | null;
}

export default function Audit() {
  const [events, setEvents] = useState<AuditEvent[]>([]);
  const [action, setAction] = useState('');
  const [error, setError] = useState('');

  useEffect(() => {
    const timer = setTimeout(() => {
      api<{ events: AuditEvent[] }>(`/audit?action=${encodeURIComponent(action)}`)
        .then((r) => setEvents(r.events))
        .catch((e) => setError(describeError(e)));
    }, 250);
    return () => clearTimeout(timer);
  }, [action]);

  return (
    <>
      <h1>Audit trail</h1>
      <p className="muted">Most recent 300 entries. Metadata is redacted: no credential claims, tokens or presentations are recorded.</p>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        <label>
          Action starts with
          <input value={action} onChange={(e) => setAction(e.target.value)} placeholder="e.g. session., correction." />
        </label>
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Time</th>
              <th scope="col">Actor</th>
              <th scope="col">Action</th>
              <th scope="col">Object</th>
              <th scope="col">Details</th>
            </tr>
          </thead>
          <tbody>
            {events.map((e) => (
              <tr key={e.id}>
                <td>{e.at}</td>
                <td>{e.actor}</td>
                <td>{e.action}</td>
                <td>
                  <small>{e.object}</small>
                </td>
                <td>
                  <small>{e.metadata ? JSON.stringify(e.metadata) : ''}</small>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </>
  );
}
