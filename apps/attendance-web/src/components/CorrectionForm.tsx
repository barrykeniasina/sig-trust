import { useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import type { DaySummary } from '../types';
import Notice from './Notice';

/** A request to add, change or remove a clock-in. date: fills in the day for a missing one. */
export default function CorrectionForm({ days, date, onDone }: { days: DaySummary[]; date?: string; onDone: () => void }) {
  const [kind, setKind] = useState<'add' | 'void' | 'replace'>('add');
  const [eventId, setEventId] = useState('');
  const [type, setType] = useState<'IN' | 'OUT'>('IN');
  const [at, setAt] = useState(date ? `${date}T08:00` : '');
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
