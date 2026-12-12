import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import { useAuth } from '../auth';
import { localToday } from '../types';

interface Person {
  id: number;
  display_name: string | null;
  username: string | null;
}

interface StandIn {
  id: number;
  supervisor: Person;
  acting: Person;
  starts_on: string;
  ends_on: string;
  note: string | null;
  status: 'planned' | 'in_force' | 'ended' | 'cancelled';
}

interface Overview {
  is_supervisor: boolean;
  manages: boolean;
  mine: StandIn[];
  covering: StandIn[];
  managed: StandIn[];
  supervisors: Person[];
  max_days: number;
}

const STATUS: Record<StandIn['status'], string> = { planned: 'Planned', in_force: 'In force', ended: 'Ended', cancelled: 'Cancelled' };

/**
 * Acting supervisors: while a supervisor is away, a stand-in sees their team and does their
 * work for it (reports, corrections and photo checks, leave approvals). Supervisors name their
 * own stand-in; HR and administrators can do it for supervisors in their organisation.
 */
export default function Acting() {
  const { user } = useAuth();
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      setData(await api<Overview>('/acting'));
    } catch (e) {
      setError(describeError(e));
    }
  }, []);
  useEffect(() => {
    load();
  }, [load]);

  async function cancel(row: StandIn) {
    if (!window.confirm(`Cancel ${row.acting.display_name} standing in for ${row.supervisor.display_name}?`)) return;
    setError('');
    try {
      await api(`/acting/${row.id}/cancel`, { method: 'POST' });
      setDone('Stand-in cancelled.');
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  const saved = (message: string) => {
    setDone(message);
    setError('');
    load();
  };

  return (
    <>
      <h1>Stand-ins</h1>
      <p className="muted">
        While a supervisor is away, their stand-in sees the supervisor's team and does their work for it: reports, corrections and photo
        checks, and leave approvals. It starts and ends on the dates given.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      {user.acting_for && user.acting_for.length > 0 && (
        <Notice kind="info">You are standing in today for {user.acting_for.map((a) => a.display_name).join(', ')}.</Notice>
      )}

      {data && data.covering.length > 0 && (
        <section className="card">
          <h2>I stand in for</h2>
          <StandInTable rows={data.covering} show="supervisor" />
        </section>
      )}

      {data?.is_supervisor && (
        <section className="card">
          <h2>My stand-in while I am away</h2>
          <StandInForm supervisorId={null} maxDays={data.max_days} onSaved={saved} />
          {data.mine.length > 0 && <StandInTable rows={data.mine} show="acting" onCancel={cancel} />}
        </section>
      )}

      {data?.manages && (
        <section className="card">
          <h2>Supervisors in my organisation</h2>
          {data.supervisors.length === 0 ? (
            <p className="empty">No supervisor accounts in your organisation.</p>
          ) : (
            <ManagedForm supervisors={data.supervisors} maxDays={data.max_days} onSaved={saved} />
          )}
          {data.managed.length > 0 && <StandInTable rows={data.managed} show="both" onCancel={cancel} />}
        </section>
      )}

      {data && !data.is_supervisor && !data.manages && data.covering.length === 0 && (
        <p className="empty">You are not standing in for anyone.</p>
      )}
    </>
  );
}

function ManagedForm({ supervisors, maxDays, onSaved }: { supervisors: Person[]; maxDays: number; onSaved: (m: string) => void }) {
  const [supervisorId, setSupervisorId] = useState('');
  return (
    <>
      <label>
        Supervisor who will be away
        <select value={supervisorId} onChange={(e) => setSupervisorId(e.target.value)}>
          <option value="">Choose…</option>
          {supervisors.map((s) => (
            <option key={s.id} value={s.id}>
              {s.display_name} ({s.username})
            </option>
          ))}
        </select>
      </label>
      {supervisorId && <StandInForm key={supervisorId} supervisorId={Number(supervisorId)} maxDays={maxDays} onSaved={onSaved} />}
    </>
  );
}

function StandInForm({ supervisorId, maxDays, onSaved }: { supervisorId: number | null; maxDays: number; onSaved: (m: string) => void }) {
  const [candidates, setCandidates] = useState<(Person & { employee_id: string })[] | null>(null);
  const [form, setForm] = useState({ acting_user_id: '', starts_on: localToday(), ends_on: localToday(), note: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const query = supervisorId ? `?supervisor_user_id=${supervisorId}` : '';
    api<{ candidates: (Person & { employee_id: string })[] }>(`/acting/candidates${query}`)
      .then((r) => setCandidates(r.candidates))
      .catch((e) => setError(describeError(e)));
  }, [supervisorId]);

  async function save(event: FormEvent) {
    event.preventDefault();
    setError('');
    setBusy(true);
    try {
      const row = await api<StandIn>('/acting', {
        method: 'POST',
        body: { ...form, acting_user_id: Number(form.acting_user_id), supervisor_user_id: supervisorId, note: form.note || null },
      });
      setForm({ ...form, acting_user_id: '', note: '' });
      onSaved(`${row.acting.display_name} stands in for ${row.supervisor.display_name} from ${row.starts_on} to ${row.ends_on}.`);
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  return (
    <form className="form-grid" onSubmit={save}>
      <Notice kind="error">{error}</Notice>
      <label>
        Stand-in
        <select value={form.acting_user_id} onChange={set('acting_user_id')} required>
          <option value="">{candidates === null ? 'Loading…' : 'Choose someone in the same ministry…'}</option>
          {(candidates ?? []).map((c) => (
            <option key={c.id} value={c.id}>
              {c.display_name} ({c.employee_id})
            </option>
          ))}
        </select>
      </label>
      <label>
        From
        <input type="date" value={form.starts_on} min={localToday()} onChange={set('starts_on')} required />
      </label>
      <label>
        Until (included)
        <input type="date" value={form.ends_on} min={form.starts_on} onChange={set('ends_on')} required />
        <small className="hint">At most {maxDays} days.</small>
      </label>
      <label>
        Note (optional)
        <input value={form.note} onChange={set('note')} maxLength={300} placeholder="e.g. annual leave, training in Brisbane" />
      </label>
      <div className="actions">
        <button type="submit" className="primary" disabled={busy}>
          Name stand-in
        </button>
      </div>
    </form>
  );
}

function StandInTable({ rows, show, onCancel }: { rows: StandIn[]; show: 'acting' | 'supervisor' | 'both'; onCancel?: (r: StandIn) => void }) {
  const today = localToday();
  return (
    <div className="table-wrap">
      <table>
        <thead>
          <tr>
            {show !== 'acting' && <th>Supervisor away</th>}
            {show !== 'supervisor' && <th>Stand-in</th>}
            <th>From</th>
            <th>Until</th>
            <th>Status</th>
            <th>Note</th>
            {onCancel && <th aria-label="Actions" />}
          </tr>
        </thead>
        <tbody>
          {rows.map((r) => (
            <tr key={r.id}>
              {show !== 'acting' && <td>{r.supervisor.display_name}</td>}
              {show !== 'supervisor' && <td>{r.acting.display_name}</td>}
              <td>{r.starts_on}</td>
              <td>{r.ends_on}</td>
              <td>
                <span className={`status status-${r.status === 'in_force' ? 'active' : r.status === 'planned' ? 'pending' : 'inactive'}`}>{STATUS[r.status]}</span>
              </td>
              <td className="muted">{r.note ?? '—'}</td>
              {onCancel && (
                <td>
                  {(r.status === 'planned' || r.status === 'in_force') && r.ends_on >= today && (
                    <button type="button" className="small secondary" onClick={() => onCancel(r)}>
                      Cancel
                    </button>
                  )}
                </td>
              )}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
