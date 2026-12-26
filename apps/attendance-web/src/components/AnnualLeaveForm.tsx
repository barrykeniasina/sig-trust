import { useRef, useState } from 'react';
import { api, describeError } from '../api';
import { dateRange, type LeaveRequest } from '../types';

type Values = Record<string, string | null>;
const journey = (prefix: string) => ({
  [prefix + '_date']: prefix === 'out' ? 'Departure date' : 'Return travel date',
  [prefix + '_details']: 'Travel details (ship, plane, route)',
  [prefix + '_spouse']: 'Spouse accompanying you? (Yes / No)',
  [prefix + '_name']: 'Spouse’s name',
  [prefix + '_count']: 'Number of children',
  [prefix + '_children']: 'Children’s names',
  [prefix + '_ages']: 'Children’s ages',
});

const sections: [string, Record<string, string>][] = [
  ['Annual leave entitlement', {
    years: 'Entitlement year(s)', entitlement: 'Entitlement (days)', applied: 'Days applied for',
    deferred: 'Plus deferred leave', travel_time: 'Plus travelling time', recuperation: 'Leave recuperation',
    earned: 'Total leave earned', debits: 'Less leave debits', due: 'Total leave due',
    resume_date: 'Resume duty date (required)', salary_advance: 'Advance salary or wages? (Yes / No)',
  }],
  ['Passage arrangements', {
    passages: 'Arrange passages? (Yes / No)', departure_place: 'Leaving from', destination: 'Destination',
  }],
  ['Beginning of leave', journey('out')],
  ['End of leave', journey('back')],
  ['Government quarters', { quarters: 'If you occupy government quarters, will you vacate them during leave? (Yes / No)' }],
];

function nextDay(end: string) {
  return end && new Date(Date.parse(end) + 86400000).toISOString().slice(0, 10);
}

export function AnnualLeaveForm({ values, change, end }: {
  values: Values; change?: (key: string, value: string) => void; end: string;
}) {
  return <div className="wide annual-form">
    {change && <p className="hint">Enter the details that apply to you. The system uses your leave dates and work schedule to calculate the days deducted. Entered totals do not change your balance.</p>}
    {sections.map(([title, fields]) => {
      const entries = Object.entries(fields).filter(([key]) => change || values[key]);
      if (!entries.length) return null;
      return <fieldset key={title}>
        <legend>{title}</legend>
        <div className="form-grid">
          {entries.map(([key, label]) => {
            const date = key.endsWith('_date');
            const limit = title === 'Annual leave entitlement' && key !== 'salary_advance' ? 32
              : ['departure_place', 'destination'].includes(key) ? 100 : 500;
            if (!change) return <div key={key}><small className="muted">{label}</small><div>{values[key]}</div></div>;
            return <label key={key} className={key === 'quarters' ? 'wide' : ''}>{label}
              <input type={date ? 'date' : 'text'} maxLength={date ? undefined : limit}
                required={key === 'resume_date'} min={key === 'resume_date' ? nextDay(end) : key === 'back_date' ? values.out_date || undefined : undefined}
                value={values[key] ?? ''} onChange={e => change(key, e.target.value)} />
            </label>;
          })}
        </div>
        {change && title === 'Government quarters' && <p className="hint">If you keep your quarters, you will be charged rent during your absence.</p>}
      </fieldset>;
    })}
    {change && <p className="hint"><strong>Wait for your leave certificate before going on leave.</strong> You are responsible for returning to duty on time, whether or not return passages are arranged. If you cannot return on time, inform your ministry or department as soon as possible and explain why.</p>}
  </div>;
}

export function AnnualDialog({ request, saved }: { request: LeaveRequest; saved?: () => void }) {
  const dialog = useRef<HTMLDialogElement>(null);
  const [values, setValues] = useState<Values>({});
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  return <>
    <button type="button" className={saved ? 'small primary' : 'small secondary'} onClick={() => {
      setValues(request.annual_form ?? {});
      setReason(request.reason ?? '');
      setError('');
      dialog.current?.showModal();
    }}>{saved ? 'Edit and resubmit' : 'View application'}</button>
    <dialog ref={dialog} className="annual-dialog" aria-label="Annual leave application">
      <form onSubmit={async e => {
        e.preventDefault();
        if (!saved || busy) return;
        setBusy(true);
        try {
          await api('/me/leave-requests/' + request.id + '/resubmit', { method: 'POST', body: { reason, annual_form: values } });
          dialog.current?.close();
          saved();
        } catch (err) { setError(describeError(err)); }
        finally { setBusy(false); }
      }}>
        <button type="button" className="secondary small" onClick={() => dialog.current?.close()}>Close</button>
        <h2>Annual leave · {request.employee_name}</h2>
        <p>{dateRange(request.start_date, request.end_date)} · {request.days} working days</p>
        <AnnualLeaveForm values={values} change={saved ? (key, value) => setValues(previous => ({ ...previous, [key]: value })) : undefined} end={request.end_date} />
        {saved && <label>Reason or changes made<textarea required value={reason} maxLength={1000} onChange={e => setReason(e.target.value)} /></label>}
        {error && <p role="alert">{error}</p>}
        <div className="actions">
          {saved && <button disabled={busy} type="submit" className="primary">Resubmit</button>}
          <button type="button" className="secondary" onClick={() => dialog.current?.close()}>Close</button>
        </div>
      </form>
    </dialog>
  </>;
}
