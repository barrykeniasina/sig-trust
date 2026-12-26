import { useEffect, useRef, useState } from 'react';
import { api, describeError } from '../api';
import { dateRange, daysText, type LeaveRequest } from '../types';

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

const labels: Record<string, string> = {
  start_date: 'First day', end_date: 'Last day away', days: 'Working days', reason: 'Reason',
  ...Object.assign({}, ...sections.map(([title, fields]) => Object.fromEntries(Object.entries(fields)
    .map(([key, label]) => [key, /^(out|back)_/.test(key) ? `${title} · ${label}` : label])))),
};

/** What changed each time the request was returned and sent again. */
export function Corrections({ request }: { request: LeaveRequest }) {
  if (!request.corrections?.length) return null;
  return <details className="corrections">
    <summary>{request.corrections.length === 1 ? 'Corrected once' : `Corrected ${request.corrections.length} times`}</summary>
    {request.corrections.map(c => <div key={c.round}>
      <strong>Sent again {c.at}</strong>
      {c.changes.length === 0 ? <div>No details changed.</div> : c.changes.map(x =>
        <div key={x.field}>{labels[x.field] ?? x.field}: <s>{x.from || 'blank'}</s> → {x.to || 'blank'}</div>)}
    </div>)}
  </details>;
}

/** View an application, or (with saved) correct a returned one: dates, form and reason. */
export function AnnualDialog({ request, saved }: { request: LeaveRequest; saved?: () => void }) {
  const dialog = useRef<HTMLDialogElement>(null);
  const annual = request.type.code === 'annual';
  const [open, setOpen] = useState(false);
  const [values, setValues] = useState<Values>({});
  const [reason, setReason] = useState('');
  const [from, setFrom] = useState(request.start_date);
  const [to, setTo] = useState(request.end_date);
  const [preview, setPreview] = useState<{ days: number; available: number | null } | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const moved = from !== request.start_date || to !== request.end_date;
  const crossesYear = from.slice(0, 4) !== to.slice(0, 4);

  // New dates: count the working days again. This request's own days are free to use in the same year.
  useEffect(() => {
    setPreview(null);
    if (!open || !saved || !moved || !from || !to || to < from || crossesYear) return;
    let current = true;
    const handle = setTimeout(() => {
      api<{ days: number; available: number | null }>(`/leave/days?leave_type_id=${request.type.id}&start_date=${from}&end_date=${to}`)
        .then(r => {
          if (!current) return;
          const own = from.slice(0, 4) === request.start_date.slice(0, 4) ? request.days : 0;
          setPreview({ days: r.days, available: r.available === null ? null : r.available + own });
          if (annual) setValues(v => ({ ...v, applied: String(r.days), years: from.slice(0, 4) }));
        })
        .catch(e => { if (current) setError(describeError(e)); });
    }, 250);
    return () => { current = false; clearTimeout(handle); };
  }, [open, from, to, moved, crossesYear]); // eslint-disable-line react-hooks/exhaustive-deps

  const over = !!preview && preview.available !== null && preview.days > preview.available;
  const blocked = moved && (crossesYear || !preview || preview.days === 0 || over);
  const close = () => dialog.current?.close();

  return <>
    <button type="button" className={saved ? 'small primary' : 'small secondary'} onClick={() => {
      setValues(request.annual_form ?? {});
      setReason(request.reason ?? '');
      setFrom(request.start_date);
      setTo(request.end_date);
      setError('');
      setOpen(true);
      dialog.current?.showModal();
    }}>{saved ? 'Correct and send again' : 'View application'}</button>
    <dialog ref={dialog} className="annual-dialog" aria-label={`${request.type.name} application`} onClose={() => setOpen(false)}>
      <form onSubmit={async e => {
        e.preventDefault();
        if (!saved || busy || blocked) return;
        setBusy(true);
        setError('');
        try {
          await api('/me/leave-requests/' + request.id + '/resubmit', { method: 'POST',
            body: { reason, start_date: from, end_date: to, ...(annual ? { annual_form: values } : {}) } });
          close();
          saved();
        } catch (err) { setError(describeError(err)); }
        finally { setBusy(false); }
      }}>
        <button type="button" className="secondary small" onClick={close}>Close</button>
        <h2>{request.type.name} · {request.employee_name}</h2>
        {saved ? <>
          {request.workflow?.history.filter(h => h.decision === 'return').slice(-1).map((h, i) =>
            <p key={i} className="hint"><strong>{h.actor} returned this request:</strong> “{h.note}”</p>)}
          <div className="form-grid">
            <label>From
              <input type="date" required value={from} onChange={e => { setFrom(e.target.value); if (e.target.value > to) setTo(e.target.value); }} />
            </label>
            <label>To (last day away)
              <input type="date" required min={from} value={to} onChange={e => setTo(e.target.value)} />
            </label>
          </div>
          {crossesYear ? <p role="alert">Choose dates in one calendar year. Submit a separate request for each year.</p>
            : <p className={`hint${over ? ' text-danger' : ''}`} role="status">{!moved ? `${daysText(request.days)} working days`
              : !preview ? 'Counting working days…'
                : preview.days === 0 ? 'No working days in your schedule on those dates.'
                  : `${daysText(preview.days)} working day${preview.days === 1 ? '' : 's'} (was ${daysText(request.days)})`
                    + (preview.available !== null ? ` · ${daysText(preview.available)} available` : '') + (over ? ' · not enough left' : '')}</p>}
        </> : <p>{dateRange(request.start_date, request.end_date)} · {daysText(request.days)} working days</p>}
        {annual && <AnnualLeaveForm values={values} change={saved ? (key, value) => setValues(previous => ({ ...previous, [key]: value })) : undefined} end={to} />}
        {saved && <label>Reason or changes made<textarea required value={reason} maxLength={1000} onChange={e => setReason(e.target.value)} /></label>}
        {saved && <p className="hint">It goes back to the first step. Your earlier answers are kept, and approvers can see what you changed.</p>}
        {error && <p role="alert">{error}</p>}
        <div className="actions">
          {saved && <button disabled={busy || blocked} type="submit" className="primary">{busy ? 'Sending…' : 'Send again'}</button>}
          <button type="button" className="secondary" onClick={close}>Close</button>
        </div>
      </form>
    </dialog>
  </>;
}
