import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import DaysTable from '../components/DaysTable';
import Notice from '../components/Notice';
import WalletCard from '../components/WalletCard';
import { hours, localToday, type DaySummary } from '../types';

export default function MyAttendance() {
  const { user } = useAuth();
  const [from, setFrom] = useState(localToday(-13));
  const [to, setTo] = useState(localToday());
  const [days, setDays] = useState<DaySummary[]>([]);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [showForm, setShowForm] = useState(false);

  const load = useCallback(async () => {
    setError('');
    try {
      const result = await api<{ days: DaySummary[]; note?: string }>(`/me/attendance?from=${from}&to=${to}`);
      setDays(result.days);
      setNote(result.note ?? '');
    } catch (e) {
      setError(describeError(e));
    }
  }, [from, to]);

  useEffect(() => {
    load();
  }, [load]);

  const worked = days.reduce((sum, d) => sum + d.worked_minutes, 0);
  const exceptions = days.filter((d) => d.status === 'exception').length;

  return (
    <>
      <h1>My attendance</h1>
      {user.employee_id && <WalletCard />}
      <Notice kind="info">{note}</Notice>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        <label>
          From <input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label>
          To <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} />
        </label>
        {user.employee_id && (
          <button className="secondary" onClick={() => setShowForm((v) => !v)}>
            {showForm ? 'Close correction form' : 'Request a correction'}
          </button>
        )}
      </div>
      {user.employee_id && (
        <div className="tiles">
          <div className="tile">
            <span>Days with records</span>
            <strong>{days.filter((d) => d.events.length).length}</strong>
          </div>
          <div className="tile">
            <span>Worked (paired IN/OUT)</span>
            <strong>{hours(worked)}</strong>
          </div>
          <div className="tile">
            <span>Days needing review</span>
            <strong>{exceptions}</strong>
          </div>
        </div>
      )}
      {showForm && <CorrectionForm days={days} onDone={() => { setShowForm(false); load(); }} />}
      <DaysTable days={days} showEmployee={false} explainLink={!!user.employee_id} />
    </>
  );
}

function CorrectionForm({ days, onDone }: { days: DaySummary[]; onDone: () => void }) {
  const [kind, setKind] = useState<'add' | 'void' | 'replace'>('add');
  const [eventId, setEventId] = useState('');
  const [type, setType] = useState<'IN' | 'OUT'>('IN');
  const [at, setAt] = useState('');
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const events = days.flatMap((d) => d.events.map((e) => ({ ...e, date: d.date })));

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    try {
      await api('/corrections', {
        method: 'POST',
        body: {
          kind,
          original_event_id: kind === 'add' ? null : eventId,
          proposed_event_type: kind === 'void' ? null : type,
          proposed_occurred_at: kind === 'void' ? null : at,
          reason,
        },
      });
      setDone('Correction requested. Your supervisor will review it.');
      setTimeout(onDone, 1500);
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <form className="card form-grid" onSubmit={submit}>
      <h2>Request a correction</h2>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      <label>
        What needs correcting?
        <select value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}>
          <option value="add">A punch is missing (add)</option>
          <option value="replace">A punch has the wrong time or type (replace)</option>
          <option value="void">A punch should not be there (remove)</option>
        </select>
      </label>
      {kind !== 'add' && (
        <label>
          Event
          <select value={eventId} onChange={(e) => setEventId(e.target.value)} required>
            <option value="">Choose an event…</option>
            {events.map((e) => (
              <option key={e.id} value={e.id}>
                {e.date} {e.type} {e.time}
              </option>
            ))}
          </select>
        </label>
      )}
      {kind !== 'void' && (
        <>
          <label>
            Correct type
            <select value={type} onChange={(e) => setType(e.target.value as 'IN' | 'OUT')}>
              <option value="IN">IN</option>
              <option value="OUT">OUT</option>
            </select>
          </label>
          <label>
            Correct date and time
            <input type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} required />
          </label>
        </>
      )}
      <label className="wide">
        Reason
        <textarea value={reason} onChange={(e) => setReason(e.target.value)} minLength={5} maxLength={1000} required />
      </label>
      <div className="wide">
        <button type="submit" className="primary">
          Submit request
        </button>
      </div>
      <p className="hint wide">Original records are never changed. An approved correction is stored as a separate, audited record.</p>
    </form>
  );
}
