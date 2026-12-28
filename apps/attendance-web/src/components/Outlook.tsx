import { useEffect, useState } from 'react';
import { api, describeError } from '../api';
import Notice from './Notice';
import { StatusChip } from './OutlookNotices';
import type { ReconciliationEntry } from '../types';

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

export function ActivityCell({ employee, calendar, reconciliation }: { employee: string; calendar?: CalendarView | null; reconciliation?: ReconciliationEntry[] }) {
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
    {reconciliation?.map(r => <div key={r.notice_id}><StatusChip group={r.group} label={r.status_label} /></div>)}
    <Updated calendar={calendar} />
  </div>;
}

interface Settings {
  ready: boolean; enabled: boolean; minutes: number;
  staff: { employee_id: string; name: string; reason: string | null; success: string | null; attempt: string | null; reply_error?: string | null; error: string | null }[];
  ok?: boolean;
}

export function CalendarAdmin() {
  const [data, setData] = useState<Settings>();
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState('eligible');
  const staff = data?.staff ?? [];
  const eligible = staff.filter(s => !s.reason);
  const warnings = eligible.filter(s => s.error || s.reply_error);
  const filtered = (filter === 'eligible' ? eligible : filter === 'warnings' ? warnings :
    filter === 'excluded' ? staff.filter(s => s.reason) : staff)
    .filter(s => [s.name,s.employee_id,s.reason,s.error,s.reply_error].join(' ').toLowerCase().includes(query.trim().toLowerCase()));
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
    <h2>Outlook calendars</h2>
    <Notice kind="error">{error}</Notice>
    <p>When enabled, Workforce reads availability and scheduled automatic replies for active staff with a unique Microsoft link. Changes take effect automatically. Private events appear as Busy.</p>
    {data && <>
      {!data.ready && <Notice kind="info">Check the Microsoft Graph configuration and tenant before enabling calendar reads.</Notice>}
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

      <div className="outlook-roster">
        <strong>{data.enabled ? data.ready ? 'Enabled' : 'Unavailable' : 'Off'} · {eligible.length} eligible · {staff.length-eligible.length} excluded · {warnings.length} with warnings</strong>
        <div className="toolbar">
          <label>Show staff
            <select value={filter} onChange={e=>setFilter(e.target.value)}>
              <option value="eligible">Eligible ({eligible.length})</option>
              <option value="excluded">Excluded ({staff.length-eligible.length})</option>
              <option value="warnings">Read warnings ({warnings.length})</option>
              <option value="all">All staff ({staff.length})</option>
            </select>
          </label>
          <label>Find staff<input type="search" value={query} onChange={e=>setQuery(e.target.value)} placeholder="Name, number or reason"/></label>
        </div>
        <div className="outlook-staff">
          {!filtered.length && <p>No matching staff.</p>}
          {filtered.map(s => <div key={s.employee_id} className="outlook-row">
            <div><strong>{s.name}</strong><br/><small>{s.employee_id}</small></div>
            {s.reason ? <span>{s.reason}</span> : <>
              <span>Last attempt {s.attempt ?? '—'}</span><span>Last success {s.success ?? '—'}</span>
              {s.reply_error && <span role="alert">{s.reply_error}</span>}
              {s.error && <span role="alert">{s.error}</span>}
              <button className="small secondary" disabled={busy || !data.ready || !data.enabled}
                onClick={() => request('POST', { employee_id: s.employee_id })}>Sync now</button>
            </>}
          </div>)}
        </div>
      </div>
    </>}
  </section>;
}
