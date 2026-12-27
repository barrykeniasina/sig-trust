import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { dateRange } from '../types';
import './my-team.css';

type Mark = '' | 'leave' | 'duty' | 'holiday' | 'off';
type Result = {
  month: string; today: string; ahead: number; dates: string[]; away: number[]; team: number;
  people: { employee_id: string; name: string; unit: string | null; days: Mark[] }[];
  total: number; page: number; pages: number; units: { id: number; name: string }[];
  coming: { name: string; unit: string | null; kind: 'leave' | 'duty'; from: string; to: string }[]; coming_total: number;
};
type Today = { total: number; categories: Record<string, number> };
const MARKS: Record<Exclude<Mark, ''>, [string, string]> = {
  leave: ['L', 'On leave'], duty: ['D', 'Official duty'], holiday: ['H', 'Public holiday'], off: ['', 'Day off'],
};
const TILES: [string, string][] = [
  ['present', 'Present'], ['leave', 'On leave'], ['duty', 'Official duty'], ['later', 'Not yet due'], ['missing', 'No clock-in'],
  ['explained', 'Explained absence'], ['unscheduled', 'Not scheduled'],
];
const day = (date: string, options: Intl.DateTimeFormatOptions) => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', options);
function shift(month: string, by: number) {
  const [y, m] = month.split('-').map(Number);
  const n = y * 12 + m - 1 + by;
  return `${Math.floor(n / 12)}-${String(n % 12 + 1).padStart(2, '0')}`;
}

/** A supervisor's own team: today, who is away soon, and the month. Never why someone is away. */
export default function MyTeam() {
  return <div className="my-team">
    <h1>My Team</h1>
    <TodayCounts />
    <Calendar />
  </div>;
}

function TodayCounts() {
  const [today, setToday] = useState<Today | null>();
  useEffect(() => {
    let active = true;
    const load = () => { if (!document.hidden) api<Today>('/me/team/today').then(r => { if (active) setToday(r); }).catch(() => { if (active) setToday(null); }); };
    load();
    const timer = window.setInterval(load, 5 * 60 * 1000);
    return () => { active = false; clearInterval(timer); };
  }, []);
  return <section className="card">
    <div className="card-heading"><h2>Today</h2><Link className="button small" to="/today">Open Today’s Attendance</Link></div>
    {today ? <>
      <div className="team-tiles">{TILES.filter(([key]) => today.categories[key] || ['present', 'leave', 'missing'].includes(key)).map(([key, label]) =>
        <div key={key}><strong>{today.categories[key] ?? 0}</strong>{label}</div>)}</div>
      <p className="muted">{today.total} staff in your team</p>
    </> : <p className="muted">{today === null ? 'Today’s figures are not available.' : 'Loading…'}</p>}
  </section>;
}

function Calendar() {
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
      .catch(e => { if (active) setError(describeError(e)); }).finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [query]);

  // Narrow screens: start at today, not at the 1st.
  const grid = useRef<HTMLDivElement>(null);
  const month = data?.month;
  useEffect(() => {
    const box = grid.current;
    if (!box) return;
    const now = box.querySelector<HTMLElement>('thead .is-today');
    const names = box.querySelector<HTMLElement>('thead th');
    box.scrollLeft = now && names ? now.offsetLeft - names.offsetWidth - 2 * now.offsetWidth : 0;
  }, [month]);

  if (!data) return error ? <Notice kind="error">{error}</Notice> : <p className="empty">Loading…</p>;
  const thisMonth = data.today.slice(0, 7);
  const filtered = !!(params.get('unit') || params.get('search') || params.get('away'));
  const go = (month: string) => change('month', month === thisMonth ? '' : month);
  return <>
    <Notice kind="error">{error}</Notice>
    <section className="card">
      <h2>Away in the next {data.ahead} days</h2>
      {data.coming.length ? <ul className="team-coming">{data.coming.map((c, i) => <li key={i}>
        <span><strong>{c.name}</strong>{c.unit && <small>{c.unit}</small>}</span>
        <span>{dateRange(c.from, c.to)}</span>
        <span className={'team-kind mark-' + c.kind}>{MARKS[c.kind][1]}</span>
      </li>)}</ul> : <p className="muted">Nobody{filtered ? ' in this selection' : ''} has approved leave or duty coming up.</p>}
      {data.coming_total > data.coming.length && <p className="muted">Showing the first {data.coming.length} of {data.coming_total}. Choose a unit or use the calendar for the rest.</p>}
    </section>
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
          <input type="checkbox" checked={params.get('away') === '1'} onChange={e => change('away', e.target.checked ? '1' : '')} />Only people away this month
        </label>
      </div>
      {!data.people.length ? <p className="empty">{filtered ? 'Nobody matches.' : 'There is nobody in your team yet.'}</p> : <>
        <div className="table-wrap" ref={grid} tabIndex={0} role="region" aria-label="Team calendar, scrolls sideways">
          <table className="team-grid">
            <thead><tr>
              <th scope="col">Officer</th>
              {data.dates.map(d => <th key={d} scope="col" className={d === data.today ? 'is-today' : ''} aria-label={day(d, { weekday: 'long', day: 'numeric', month: 'long' })}>
                <small>{day(d, { weekday: 'narrow' })}</small>{Number(d.slice(8))}
              </th>)}
            </tr></thead>
            <tbody>
              {data.people.map(p => <tr key={p.employee_id}>
                <th scope="row">{may('performance') ? <Link to={'/reports/person/' + encodeURIComponent(p.employee_id)}>{p.name}</Link> : p.name}{p.unit && <small>{p.unit}</small>}</th>
                {p.days.map((m, i) => <td key={i} className={[m && 'mark-' + m, data.dates[i] === data.today ? 'is-today' : ''].filter(Boolean).join(' ') || undefined}
                  title={m ? MARKS[m][1] : undefined}>{m ? MARKS[m][0] : ''}</td>)}
              </tr>)}
            </tbody>
            <tfoot><tr>
              <th scope="row">People away</th>
              {data.away.map((n, i) => <td key={i} className={data.dates[i] === data.today ? 'is-today' : undefined}>{n || ''}</td>)}
            </tr></tfoot>
          </table>
        </div>
        <ul className="cal-legend">
          {(['leave', 'duty', 'holiday', 'off'] as const).map(m => <li key={m}><span className={'team-key mark-' + m}>{MARKS[m][0]}</span> {MARKS[m][1]}</li>)}
        </ul>
        <p className="muted">Approved leave and duty only. The kind of leave and the reason are not shown.</p>
      </>}
      {data.pages > 1 && <div className="actions">
        <button type="button" className="small secondary" disabled={busy || data.page === 1} onClick={() => change('page', String(data.page - 1))}>Previous</button>
        <span>Page {data.page} of {data.pages} · {data.total} people</span>
        <button type="button" className="small secondary" disabled={busy || data.page === data.pages} onClick={() => change('page', String(data.page + 1))}>Next</button>
      </div>}
    </section>
  </>;
}
