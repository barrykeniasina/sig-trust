import { useEffect, useState } from 'react';
import { api, describeError } from '../api';
import LeaveDatePicker from './LeaveDatePicker';
import Notice from './Notice';

const names = {
  automatic_reply: 'Out of office · Outlook automatic replies',
  holiday: 'Holiday reported', leave: 'Leave reported', duty: 'Duty reported',
  busy: 'Busy', away: 'Out of office', elsewhere: 'Working elsewhere',
  training: 'Training', travel: 'Travel', remote: 'Remote work',
};
type Activity = { key: string; kind: keyof typeof names; start: string; end: string; all_day: boolean; shared: boolean; expected_return?: string | null; conflict?: boolean };
export type CalendarView = { updated: string | null; stale: boolean; reply_unavailable?: boolean; events: Activity[] };

function dates(event: Activity) {
  const { start, end } = event;
  const same = start.slice(0, 10) === end.slice(0, 10);
  if (event.all_day) return start.slice(0, 10) + (same ? '' : ' – ' + end.slice(0, 10));
  return same ? start.slice(11) + ' – ' + end.slice(11) : start + ' – ' + end;
}

function SharedTitle({ employee, event }: { employee: string; event: Activity }) {
  const [title, setTitle] = useState('');
  const [loading, setLoading] = useState(false);
  useEffect(() => {
    if (!title) return;
    const clear = () => setTitle('');
    document.addEventListener('visibilitychange', clear);
    const timer = window.setTimeout(clear, 30000);
    return () => { clearTimeout(timer); document.removeEventListener('visibilitychange', clear); };
  }, [title]);
  async function show() {
    setLoading(true);
    try {
      const result = await api<{ title: string | null }>('/people/' + encodeURIComponent(employee) + '/calendar/title',
        { method: 'POST', body: { key: event.key } });
      if (!document.hidden) setTitle(result.title || 'Activity unavailable');
    } catch { setTitle('Activity unavailable'); }
    finally { setLoading(false); }
  }
  return title ? <div>{title}</div> : <button type="button" className="link small" disabled={loading} onClick={show}>
    {loading ? 'Checking…' : 'View activity'}
  </button>;
}

function Updated({ calendar }: { calendar: CalendarView }) {
  return <small className="muted">{calendar.stale && 'Unavailable · '}
    {calendar.updated ? 'Last sync ' + calendar.updated : 'Awaiting first sync'}</small>;
}

export function ActivityCell({ employee, calendar }: { employee: string; calendar?: CalendarView | null }) {
  if (!calendar) return <>—</>;
  return <div className="outlook-cell">
    {!calendar.stale && !calendar.reply_unavailable && !calendar.events.length && <div>No current activity</div>}
    {calendar.events.map(e => <div key={e.key}>
      <strong>{names[e.kind]}</strong> · {dates(e)}
      {e.expected_return && <div>Expected return {e.expected_return}</div>}
      {e.conflict && <div>Check against approved leave or duty</div>}
      {e.shared && <SharedTitle event={e} employee={employee} />}
    </div>)}
    {calendar.reply_unavailable && <small>Automatic replies unavailable</small>}
    <Updated calendar={calendar} />
  </div>;
}

export function LeaveSuggestions({ calendar, from, to, select, reload }: {
  calendar: CalendarView; from: string; to: string; select: (from: string, to: string, kind?: Activity['kind']) => void; reload: () => void;
}) {
  const [error, setError] = useState('');
  async function dismiss(event: Activity) {
    setError('');
    try {
      await api('/me/calendar/dismiss', { method: 'POST', body: { key: event.key } });
      reload();
    } catch (e) { setError(describeError(e)); }
  }
  return <section className="card">
    <h2>Dates from Outlook</h2>
    <Updated calendar={calendar} />
    <Notice kind="error">{error}</Notice>
    <div className="leave-picker">
      <LeaveDatePicker from={from} to={to} dates={calendar.events} select={select} />
      <div>
        {!!calendar.events.length && <p>Choose dates to preview a request below. Check the leave type and any existing requests before submitting. Hiding a suggestion only changes this list.</p>}
        {!calendar.stale && !calendar.events.length && <p>No upcoming all-day suggestions.</p>}
        {calendar.events.map(e => {
          const start = e.start.slice(0, 10), end = e.end.slice(0, 10);
          const selected = from === start && to === end;
          return <div className="outlook-row" key={e.key}>
            <strong>{names[e.kind]}</strong><span>{dates(e)}</span>
            <button type="button" className={selected ? 'small' : 'small secondary'} aria-pressed={selected}
              onClick={() => select(start, end, e.kind)}>{selected ? 'Dates selected' : 'Use dates'}</button>
            <button type="button" className="link small" onClick={() => dismiss(e)}>Hide</button>
          </div>;
        })}
      </div>
    </div>
  </section>;
}

interface Settings {
  ready: boolean; enabled: boolean; minutes: number;
  staff: { employee_id: string; success: string | null; attempt: string | null; reply_error?: string | null; error: string | null }[];
  ok?: boolean;
}

export function CalendarAdmin() {
  const [data, setData] = useState<Settings>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  async function request(method: 'GET' | 'POST' | 'PUT', body?: Record<string, unknown>) {
    setBusy(true);
    setError('');
    try {
      const result = await api<Settings>('/settings/calendar' + (method === 'POST' ? '/sync' : ''), { method, body });
      setData(result);
      if (result.ok === false) setError('Sync failed or is already running. Check the status below.');
    } catch (e) { setError(describeError(e)); }
    finally { setBusy(false); }
  }
  useEffect(() => { request('GET'); }, []);
  return <section className="card">
    <h2>Outlook calendar pilot</h2>
    <Notice kind="error">{error}</Notice>
    <p>Read calendar availability and scheduled automatic replies for selected officers. Calendar entries do not approve leave or change attendance.</p>
    {data && <>
      {!data.ready && <Notice kind="info">Configure the Graph app and ATTENDANCE_OUTLOOK_PILOT employee list on the server first.</Notice>}
      <div className="toolbar">
        <label>Read every
          <select disabled={busy} value={data.minutes} onChange={e => request('PUT', { enabled: data.enabled, minutes: Number(e.target.value) })}>
            {[15, 30, 60].map(n => <option key={n} value={n}>{n} minutes</option>)}
          </select>
        </label>
        <button disabled={busy || (!data.enabled && !data.ready)} onClick={() => request('PUT', { enabled: !data.enabled, minutes: data.minutes })}>
          {data.enabled ? 'Disable calendar reads' : 'Enable calendar reads'}
        </button>
        <button className="secondary" disabled={busy} onClick={() => request('GET')}>Refresh status</button>
      </div>
      <strong>{data.enabled && data.ready ? 'Enabled' : 'Off'} · {data.staff.length} selected</strong>
      {data.staff.map(s => <div key={s.employee_id} className="outlook-row">
        <strong>{s.employee_id}</strong><span>Last attempt {s.attempt ?? '—'}</span><span>Last success {s.success ?? '—'}</span>
        {s.reply_error && <span role="alert">{s.reply_error}</span>}
        {s.error && <span role="alert">{s.error}</span>}
        <button className="small secondary" disabled={busy || !data.ready || !data.enabled}
          onClick={() => request('POST', { employee_id: s.employee_id })}>Sync now</button>
      </div>)}
    </>}
  </section>;
}
