import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { dateRange } from '../types';
import './my-team.css';

type Mark = '' | 'remote' | 'leave' | 'duty' | 'holiday' | 'off';
type Result = {
  outlook_enabled: boolean; outlook: Record<string, {days:Record<string,Hint[]>; partial:boolean}>;
  month: string; today: string; ahead: number; dates: string[]; away: number[]; team: number;
  people: { employee_id: string; name: string; unit: string | null; days: Mark[] }[];
  total: number; page: number; pages: number; units: { id: number; name: string }[];
  coming: { name: string; unit: string | null; kind: 'leave' | 'duty' | 'remote'; return: string | null; from: string; to: string }[]; coming_total: number;
};
const OUTLOOK = { busy: 'Busy', training: 'Training', duty: 'Official duty', remote: 'Remote work', elsewhere: 'Working elsewhere', away: 'Out of office' };
type Hint = { kind: keyof typeof OUTLOOK; from: string; to: string; current: boolean; return: string | null };
type Today = { date: string; as_of: string; total: number; categories: Record<string, number>; status: Record<string, Status> };
const MARKS = {
  present: ['P','Present'], leave: ['L','On leave'], duty: ['D','Official duty'], remote: ['R','Remote work'],
  missing: ['–','No clock-in'], explained: ['A','Explained absence'], later: ['','Not yet due'],
  holiday: ['H','Public holiday'], off: ['','Day off'], unscheduled: ['','Not scheduled'],
};
type Status = keyof typeof MARKS;
const TILES: Status[] = ['present','leave','duty','remote','later','missing','explained','unscheduled'];
const shortDate = (date: string) => day(date, {weekday:'short',day:'numeric',month:'short'});
function hours(h: Hint) {
  return h.from === '00:00' && h.to === '24:00' ? 'All day' : h.from + '–' + h.to;
}
const day = (date: string, options: Intl.DateTimeFormatOptions) => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', options);
function shift(month: string, by: number) {
  const [y, m] = month.split('-').map(Number);
  const n = y * 12 + m - 1 + by;
  return `${Math.floor(n / 12)}-${String(n % 12 + 1).padStart(2, '0')}`;
}

/** A supervisor's own team: today, who is away soon, and the month. Never why someone is away. */
export default function MyTeam() {
  const [today, setToday] = useState<Today | null>();
  const [refresh, setRefresh] = useState(0);
  useEffect(() => {
    const update = () => { if (!document.hidden) setRefresh(n=>n+1); };
    const timer = window.setInterval(update, 5 * 60 * 1000);
    document.addEventListener('visibilitychange', update);
    return () => { clearInterval(timer); document.removeEventListener('visibilitychange', update); };
  }, []);
  useEffect(() => {
    let active = true;
    api<Today>('/me/team/today').then(r => { if (active) setToday(r); }).catch(() => { if (active) setToday(null); });
    return () => { active = false; };
  }, [refresh]);
  return <div className="my-team">
    <div className="card-heading">
      <h1>My Team</h1>
      <button type="button" className="small secondary" onClick={()=>setRefresh(n=>n+1)}>Refresh</button>
    </div>
    <section className="card">
      <div className="card-heading"><h2>Today</h2><Link className="button small" to="/today">Open Today’s Attendance</Link></div>
      {today ? <>
        <div className="team-tiles">{TILES.filter(key => today.categories[key] || ['present','leave','missing'].includes(key)).map(key =>
          <div key={key} className={'mark-'+key}><strong>{today.categories[key] ?? 0}</strong>{MARKS[key][1]}</div>)}</div>
        <small>{today.total} staff across your team · {shortDate(today.date)}, {today.as_of} Solomon Islands time</small>
      </> : <p className="muted">{today === null ? 'Today’s figures are unavailable.' : 'Loading…'}</p>}
    </section>
    <Calendar today={today ?? undefined} refresh={refresh} />
  </div>;
}

function DayList({data, date, today}: {data:Result; date:string; today?:Today}) {
  const index = data.dates.indexOf(date);
  const showOutlook = data.outlook_enabled && date >= data.today;
  return <>
    <div className="team-columns"><strong>Officer</strong><strong>Workforce</strong>{showOutlook && <strong>Outlook availability</strong>}</div>
    <ul className="team-day">
    {data.people.map(p=>{
      const status = p.days[index] || (today?.date === date ? today.status[p.employee_id] : undefined);
      const source = data.outlook[p.employee_id];
      const events = source?.days[date] ?? [];
      return <li key={p.employee_id}>
        <span><strong>{p.name}</strong><small>{p.unit}</small></span>
        <span>{status ? <span className={'team-kind mark-'+status}>{MARKS[status][1]}</span> :
          <small>{date===data.today ? 'Attendance unavailable' : 'No approved time away'}</small>}</span>
        {showOutlook && <div className="team-hints">
          <small className="team-mobile-label">Outlook availability</small>
          {events.map((h,i)=><div key={i}>
            <span className={'team-kind mark-'+h.kind}>{OUTLOOK[h.kind]}</span> {hours(h)} {h.current && <strong>Now</strong>}
            {h.return && <small>Estimated return {shortDate(h.return)}</small>}
          </div>)}
          {!events.length && <small>{source ? 'No reported activity' : 'Outlook unavailable'}</small>}
          {source?.partial && <small>Automatic replies unavailable</small>}
        </div>}
      </li>;
    })}
  </ul></>;
}

function Calendar({today,refresh}: {today?:Today;refresh:number}) {
  const [selected, setSelected] = useState('');
  const [dayView, setDayView] = useState(false);
  const { may } = useAuth();
  const [params, setParams] = useSearchParams();
  const [data, setData] = useState<Result>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(true);
  const [text, setText] = useState(params.get('search') ?? '');
  const query = params.toString();

  function change(key: string, value: string) {
    setParams(now => {
      const next = new URLSearchParams(now);
      if (value) next.set(key, value); else next.delete(key);
      if (key !== 'page') next.delete('page');
      return next;
    }, { replace: true });
  }
  useEffect(() => {
    const value = text.trim();
    if (value === (params.get('search') ?? '')) return;
    const timer = window.setTimeout(() => change('search', value), 300);
    return () => clearTimeout(timer);
  }, [text]);
  useEffect(() => {
    let active = true;
    setBusy(true);
    api<Result>('/me/team?' + query).then(r => { if (active) { setData(r); setError(''); } })
      .catch(e => { if (active) { setData(undefined); setError(describeError(e)); } }).finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [query, refresh]);

  // Narrow screens: start at today, not at the 1st.
  const grid = useRef<HTMLDivElement>(null);
  const month = data?.month;
  useEffect(() => {
    const box = grid.current;
    if (!box) return;
    const now = box.querySelector<HTMLElement>('thead .is-today');
    const names = box.querySelector<HTMLElement>('thead th');
    box.scrollLeft = now && names ? now.offsetLeft - names.offsetWidth - 2 * now.offsetWidth : 0;
  }, [month,dayView]);

  if (!data) return error ? <Notice kind="error">{error}</Notice> : <p className="empty">Loading…</p>;
  const date = data.dates.includes(selected) ? selected : data.dates.includes(data.today) ? data.today : data.dates[0];
  const thisMonth = data.today.slice(0, 7);
  const filtered = !!(params.get('unit') || params.get('search') || params.get('away'));
  const go = (month: string) => change('month', month === thisMonth ? '' : month);
  return <>
    <Notice kind="error">{error}</Notice>
    <section className="card">
      <div className="card-heading">
        <h2>Team calendar</h2>
        <div className="actions">
          <button type="button" className="small secondary" aria-label="Previous month" disabled={busy || data.month <= shift(thisMonth, -12)} onClick={() => go(shift(data.month, -1))}><ChevronLeft size={16} aria-hidden /></button>
          <strong className="team-month" aria-live="polite">{day(data.month + '-01', { month: 'long', year: 'numeric' })}</strong>
          <button type="button" className="small secondary" aria-label="Next month" disabled={busy || data.month >= shift(thisMonth, 12)} onClick={() => go(shift(data.month, 1))}><ChevronRight size={16} aria-hidden /></button>
          {data.month !== thisMonth && <button type="button" className="small secondary" disabled={busy} onClick={() => go(thisMonth)}>This month</button>}
        </div>
      </div>
      <div className="toolbar">
        <label>Search
          <input type="search" value={text} maxLength={100} placeholder="Name or number" onChange={e => setText(e.target.value)} />
        </label>
        {data.units.length > 1 && <label>Unit
          <select value={params.get('unit') ?? ''} onChange={e => change('unit', e.target.value)}>
            <option value="">All my team</option>
            {data.units.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select>
        </label>}
        <label className="team-check">
          <input type="checkbox" checked={params.get('away') === '1'} onChange={e => change('away', e.target.checked ? '1' : '')} />Approved time away this month
        </label>
      </div>
      {!data.people.length ? <p className="empty">{filtered ? 'Nobody matches.' : 'There is nobody in your team yet.'}</p> : <>
        <div className="team-switch">
          <div className="actions">
            <button type="button" className="small" aria-pressed={!dayView} onClick={()=>setDayView(false)}>Month</button>
            <button type="button" className="small" aria-pressed={dayView} onClick={()=>setDayView(true)}>Day</button>
            {dayView && <select aria-label="Day of month" value={date} onChange={e=>setSelected(e.target.value)}>
              {data.dates.map(d=><option key={d} value={d}>{shortDate(d)}</option>)}
            </select>}
          </div>
          <small>{dayView ? 'Solomon Islands time' : 'Select a date to see the day’s details.'}</small>
        </div>
        {dayView ? <DayList data={data} date={date} today={today}/> : <>
        <div className="table-wrap" ref={grid} tabIndex={0} role="region" aria-label="Team calendar, scrolls sideways">
          <table className="team-grid">
            <thead><tr>
              <th scope="col">Officer</th>
              {data.dates.map(d => <th key={d} scope="col" className={d === data.today ? 'is-today' : ''}>
                <button type="button" aria-label={'View '+day(d,{weekday:'long',day:'numeric',month:'long'})}
                  onClick={()=>{setSelected(d);setDayView(true);}}>
                  <small>{day(d, { weekday: 'narrow' })}</small>{Number(d.slice(8))}
                </button>
              </th>)}
            </tr></thead>
            <tbody>
              {data.people.map(p => <tr key={p.employee_id}>
                <th scope="row">{may('performance') ? <Link to={'/reports/person/' + encodeURIComponent(p.employee_id)}>{p.name}</Link> : p.name}{p.unit && <small>{p.unit}</small>}</th>
                {p.days.map((m, i) => {
                  const d = data.dates[i];
                  const mark = m || (today?.date === d ? today.status[p.employee_id] : undefined);
                  const events = data.outlook[p.employee_id]?.days[d] ?? [];
                  const hint = events.find(h=>h.current) ?? events[0];
                  const label = [mark && MARKS[mark][1],...events.map(h=>'Outlook · '+OUTLOOK[h.kind]+' '+hours(h))].filter(Boolean).join(' · ');
                  return <td key={d} className={[mark && 'mark-'+mark, d===data.today && 'is-today',hint && 'has-outlook'].filter(Boolean).join(' ')}
                    title={label || undefined} aria-label={label || undefined}>{mark ? MARKS[mark][0] : ''}</td>;
                })}
              </tr>)}
            </tbody>
            <tfoot><tr>
              <th scope="row">Approved away</th>
              {data.away.map((n, i) => <td key={i} className={data.dates[i] === data.today ? 'is-today' : undefined}>{n || ''}</td>)}
            </tr></tfoot>
          </table>
        </div>
        <ul className="cal-legend">
          {(['present','missing','explained','leave','duty','remote','holiday','off'] as const).map(m => <li key={m}><span className={'team-key mark-' + m}>{MARKS[m][0]}</span> {MARKS[m][1]}</li>)}
          {data.outlook_enabled && <li><span className="outlook-dot"/> Outlook activity</li>}
        </ul>
        </>}
        <small>Attendance is shown for today. Approved totals include leave, official duty and remote work.</small>
        {data.outlook_enabled && <small>Outlook shows reported availability from today, in Solomon Islands time. It does not change attendance or approved totals.</small>}
      </>}
      {data.pages > 1 && <div className="actions">
        <button type="button" className="small secondary" disabled={busy || data.page === 1} onClick={() => change('page', String(data.page - 1))}>Previous</button>
        <span>Page {data.page} of {data.pages} · {data.total} people</span>
        <button type="button" className="small secondary" disabled={busy || data.page === data.pages} onClick={() => change('page', String(data.page + 1))}>Next</button>
      </div>}
    </section>
    <section className="card">
      <h2>Approved time away in the next {data.ahead} days</h2>
      {data.coming.length ? <ul className="team-coming">{data.coming.map((c, i) => <li key={i}>
        <span><strong>{c.name}</strong>{c.unit && <small>{c.unit}</small>}</span>
        <span>{dateRange(c.from, c.to)}{c.return && <small>Expected back {shortDate(c.return)}</small>}</span>
        <span className={'team-kind mark-' + c.kind}>{MARKS[c.kind][1]}</span>
      </li>)}</ul> : <p className="muted">Nobody{filtered ? ' in this selection' : ''} has approved leave or duty coming up.</p>}
      {data.coming_total > data.coming.length && <p className="muted">Showing the first {data.coming.length} of {data.coming_total}. Choose a unit or use the calendar for the rest.</p>}
    </section>
  </>;
}
