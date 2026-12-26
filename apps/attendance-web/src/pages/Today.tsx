import { ActivityCell, type CalendarView } from '../components/Outlook';
import { useEffect, useState } from 'react';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';
import UnitOptions from '../components/UnitOptions';
import { ancestor, chain, type Unit } from '../units';
import { FLAG_LABELS, type DaySummary, type Reference } from '../types';

const labels = {
  present: 'Present', leave: 'On leave', duty: 'Official duty', later: 'Not yet due',
  missing: 'No clock-in', explained: 'Explained absence', unscheduled: 'Unscheduled',
};
type Day = DaySummary & { calendar?: CalendarView | null; category: keyof typeof labels; department_id: number | null; due: boolean; review: boolean };
type Snapshot = { days: Day[]; as_of: string };

export default function Today() {
  const [ref, setRef] = useState<Reference>();
  const [error, setError] = useState('');
  const [department, setDepartment] = useState('');
  const [officer, setOfficer] = useState('');
  const [site, setSite] = useState('');
  useEffect(() => {
    api<Reference>('/reference').then(setRef).catch(e => setError(describeError(e)));
  }, []);
  const units = new Map(ref?.departments.map(d => [d.id, d]));
  const params = new URLSearchParams();
  if (department) params.set('department_id', department);
  if (site) params.set('site_id', site);
  // Officers of the chosen department and everything below it.
  const officersIn = (unit: string) => (ref?.employees ?? []).filter(e => e.employment_status === 'active' && (!unit || chain(e.department_id, units).has(Number(unit))));
  const officers = officersIn(department);
  return (
    <section className="today">
      <h1>Attendance today</h1>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        <label>Department
          <select value={department} onChange={e => {
            setDepartment(e.target.value);
            if (!officersIn(e.target.value).some(o => o.employee_id === officer)) setOfficer('');
          }}>
            <option value="">All in scope</option>
            <UnitOptions units={ref?.departments ?? []} />
          </select>
        </label>
        <label>Event site
          <select value={site} onChange={e => setSite(e.target.value)}>
            <option value="">All sites</option>
            {ref?.sites.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </label>
        <label>Officer
          <select value={officer} onChange={e => setOfficer(e.target.value)}>
            <option value="">{ref && !officers.length ? 'No officers here' : 'All'}</option>
            {officers.map(e => <option key={e.employee_id} value={e.employee_id}>{e.display_name}</option>)}
          </select>
        </label>
      </div>
      {ref && <LiveReport key={params.toString()} query={params.toString()} units={units} site={!!site} officer={officer} />}
    </section>
  );
}

function LiveReport({ query, units, site, officer }: { query: string; units: Map<number, Unit>; site: boolean; officer: string }) {
  const [snapshot, setSnapshot] = useState<Snapshot>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const [selected, setSelected] = useState('');
  const [group, setGroup] = useState<number>();
  useEffect(() => {
    let active = true;
    let loading = false;
    async function load() {
      if (loading || document.hidden) return;
      loading = true;
      setBusy(true);
      try {
        const next = await api<Snapshot>('/reports/today?' + query);
        if (active) { setSnapshot(next); setError(''); }
      } catch (e) {
        if (active) {
          if (e instanceof ApiError && [401, 403, 419].includes(e.status)) setSnapshot(undefined);
          setError(describeError(e));
        }
      } finally {
        loading = false;
        if (active) setBusy(false);
      }
    }
    load();
    const timer = window.setInterval(load, 60000);
    document.addEventListener('visibilitychange', load);
    return () => {
      active = false;
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', load);
    };
  }, [query, refresh]);

  // A tile or division picked for another officer would hide this one.
  useEffect(() => { setSelected(''); setGroup(undefined); }, [officer]);

  const days = (snapshot?.days ?? []).filter(d => !officer || d.employee_id === officer);
  const groups = new Map<number, { name: string; rows: Day[] }>();
  for (const day of days) {
    const unit = units.get(day.department_id ?? 0);
    const division = ancestor(unit, 'division', units) ?? unit;
    const id = division?.id ?? day.department_id ?? 0;
    if (!groups.has(id)) groups.set(id, { name: division?.name ?? day.department ?? 'Unassigned', rows: [] });
    groups.get(id)!.rows.push(day);
  }
  const cards: [string, (d: Day) => boolean, string][] = [
    [site ? 'At site' : 'Scheduled', d => site || d.category !== 'unscheduled', ''],
    ['Present', d => d.category === 'present', ''],
    ['Late arrivals', d => d.flags.some(f => f === 'late' || f === 'late_explained'), 'warn'],
    ['On leave', d => d.category === 'leave', 'info'],
    ['Official duty', d => d.category === 'duty', 'info'],
    ['No clock-in', d => d.category === 'missing', 'danger'],
    ['Not yet due', d => d.category === 'later', 'info'],
    ['Explained absence', d => d.category === 'explained', 'info'],
    ['Needs review', d => d.review, 'warn'],
    ['Unscheduled', d => d.category === 'unscheduled', 'info'],
  ];
  const calendars = error ? [] : days.filter(d => d.calendar);
  const outlookCards: typeof cards = [
    ['Holiday / leave reported', d => !!d.calendar?.events.some(e => ['holiday', 'leave'].includes(e.kind)), 'info'],
    ['Out of office', d => !!d.calendar?.events.some(e => ['away', 'automatic_reply'].includes(e.kind)), 'warn'],
    ['Busy', d => !!d.calendar?.events.some(e => e.kind === 'busy'), 'info'],
    ['Duty / training / travel', d => !!d.calendar?.events.some(e => ['duty', 'training', 'travel'].includes(e.kind)), 'info'],
    ['Working elsewhere', d => !!d.calendar?.events.some(e => ['elsewhere', 'remote'].includes(e.kind)), 'info'],
    ['Leave follow-up', d => !!d.reconciliation?.some(r => r.group === 'unresolved' || r.group === 'conflicting'), 'warn'],
  ];
  const filter = [...cards, ...(calendars.length ? outlookCards : [])].find(([label]) => label === selected);
  const rows = group === undefined ? days : groups.get(group)?.rows ?? [];
  const visible = filter ? rows.filter(filter[1]) : rows;
  function rate(list: Day[]) {
    const due = list.filter(d => d.due);
    const attended = due.filter(d => d.first_in).length;
    return due.length ? Math.round(100 * attended / due.length) + '% (' + attended + '/' + due.length + ')' : '—';
  }
  return <>
    <div className="toolbar">
      <button className="secondary" disabled={busy} onClick={() => setRefresh(refresh + 1)}>{busy ? 'Refreshing…' : 'Refresh'}</button>
      <small className="muted">Updated {snapshot?.as_of ?? '—'} · Solomon Islands time · Every minute while visible</small>
    </div>
    <Notice kind="error">{error && (snapshot ? 'Showing older data. ' : '') + error}</Notice>
    {snapshot && <>
      {site ? <p>Officers with an event at this site. Times cover their full day across all sites. Site staffing is unknown.</p>
        : <p><strong>Attendance among officers due now · {rate(days)}</strong> — excludes leave, duty and shifts still within grace.</p>}
      <div className="tiles">
        {cards.map(([label, matches, colour]) => (
          <button key={label} className={'tile tile-button tile-' + colour} aria-pressed={selected === label}
            onClick={() => { setSelected(selected === label ? '' : label); setGroup(undefined); }}>
            <span>{label}</span><strong>{days.filter(matches).length}</strong>
          </button>
        ))}
      </div>
      <p className="hint">Present means a clock-in or qualifying computer sign-in. Late and review flags can overlap. A missing clock-in alone does not establish absence.</p>
      {!!calendars.length && <>
        <h2>Outlook now</h2>
        <p className="hint">Current activities for {calendars.length} selected officers · {calendars.filter(d => d.calendar?.stale).length} unavailable.
          Out of office includes scheduled automatic replies. Return dates are estimates based on work schedules.
          Reported activities may overlap and do not change attendance or approve leave. Leave follow-up lists absences with no request yet, conflicts and changes.</p>
        <div className="tiles">
          {outlookCards.map(([label, matches, colour]) => (
            <button key={label} className={'tile tile-button tile-' + colour} aria-pressed={selected === label}
              onClick={() => { setSelected(selected === label ? '' : label); setGroup(undefined); }}>
              <span>{label}</span><strong>{calendars.filter(matches).length}</strong>
            </button>
          ))}
        </div>
      </>}
      <h2>Divisions</h2>
      <div className="table-wrap"><table>
        <thead><tr><th>Division or unit</th><th>{site ? 'At site' : 'Scheduled'}</th><th>Present</th>{!site && <th>Attendance among those due</th>}</tr></thead>
        <tbody>{Array.from(groups).map(([id, g]) => <tr key={id}>
          <td><button className="link" aria-pressed={group === id} onClick={() => { setGroup(id); setSelected(''); }}>{g.name}</button></td>
          <td>{g.rows.filter(cards[0][1]).length}</td><td>{g.rows.filter(d => d.category === 'present').length}</td>
          {!site && <td>{rate(g.rows)}</td>}
        </tr>)}</tbody>
      </table></div>
      <h2>{filter?.[0] || groups.get(group ?? -1)?.name || 'All officers'} ({visible.length})</h2>
      {(selected || group !== undefined) && <button className="link" onClick={() => { setGroup(undefined); setSelected(''); }}>Show all officers</button>}
      {!visible.length ? <p className="empty">No officers match this view.</p> :
        <div className="table-wrap"><table>
          <thead><tr><th>Officer</th><th>Status</th><th>First IN</th><th>Last OUT</th>{!!calendars.length && <th>Outlook activity</th>}<th>Evidence and flags</th></tr></thead>
          <tbody>{visible.map(d => <tr key={d.employee_id}>
            <td><details><summary>{d.display_name}</summary>{d.employee_id} · {d.department} · {d.shift}
              {d.events.map(e => <div key={e.id}>{e.time} {e.type} · {e.source}</div>)}
              {d.computer && <div>Computer sign-ins · {d.computer.first} – {d.computer.last}</div>}
            </details></td>
            <td>{labels[d.category]}</td><td>{d.first_in ?? '—'}</td><td>{d.last_out ?? '—'}</td>
            {!!calendars.length && <td><ActivityCell key={snapshot.as_of} employee={d.employee_id} calendar={d.calendar} reconciliation={d.reconciliation} /></td>}
            <td>{d.flags.map(f => <span key={f} className={'flag flag-' + f}>{FLAG_LABELS[f] ?? f}</span>)}</td>
          </tr>)}</tbody>
        </table></div>}
    </>}
  </>;
}
