import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Moon, Plus } from 'lucide-react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import { useAuth } from '../auth';
import { WEEKDAYS, describeDays, hours, type Schedule } from '../types';

interface Holiday {
  id: number;
  date: string;
  weekday: string;
  name: string;
  province: string | null;
}

type ScheduleForm = { name: string; start: string; end: string; work_days: number[]; break_minutes: string; grace_minutes: string; is_default: boolean; active: boolean; auto_clock_out: boolean };
const NEW_SCHEDULE: ScheduleForm = { name: '', start: '08:00', end: '16:30', work_days: [1, 2, 3, 4, 5], break_minutes: '60', grace_minutes: '10', is_default: false, active: true, auto_clock_out: false };

export default function Schedules() {
  const { may } = useAuth();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [schedules, setSchedules] = useState<Schedule[]>([]);
  const [holidays, setHolidays] = useState<Holiday[]>([]);
  const [provinces, setProvinces] = useState<string[]>([]);
  const [form, setForm] = useState<ScheduleForm | null>(null);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [holiday, setHoliday] = useState({ date: '', name: '', province: '' });
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      const result = await api<{ schedules: Schedule[]; holidays: Holiday[]; provinces: string[] }>(`/schedules?year=${year}`);
      setSchedules(result.schedules);
      setHolidays(result.holidays);
      setProvinces(result.provinces);
    } catch (e) {
      setError(describeError(e));
    }
  }, [year]);

  useEffect(() => {
    load();
  }, [load]);

  function edit(s: Schedule) {
    setEditingId(s.id);
    setForm({
      name: s.name,
      start: s.start,
      end: s.end,
      work_days: s.work_days,
      break_minutes: String(s.break_minutes),
      grace_minutes: String(s.grace_minutes),
      is_default: s.is_default,
      active: s.active,
      auto_clock_out: !!s.auto_clock_out,
    });
    setDone('');
  }

  async function saveSchedule(event: FormEvent) {
    event.preventDefault();
    if (!form) return;
    setError('');
    const body = { ...form, break_minutes: Number(form.break_minutes), grace_minutes: Number(form.grace_minutes) };
    try {
      if (editingId) await api(`/schedules/${editingId}`, { method: 'PUT', body });
      else await api('/schedules', { method: 'POST', body });
      setDone(`${form.name} saved.`);
      setForm(null);
      setEditingId(null);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function addHoliday(event: FormEvent) {
    event.preventDefault();
    setError('');
    try {
      await api('/holidays', { method: 'POST', body: { ...holiday, province: holiday.province || null } });
      setDone(`${holiday.name} added.`);
      setHoliday({ date: '', name: '', province: holiday.province });
      const added = Number(holiday.date.slice(0, 4));
      if (added !== year) setYear(added);
      else load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function removeHoliday(h: Holiday) {
    if (!window.confirm(`Remove ${h.name} (${h.date}) from the holiday list? (It can be restored from Deleted items.)`)) return;
    setError('');
    try {
      await api(`/holidays/${h.id}`, { method: 'DELETE' });
      setDone(`${h.name} removed.`);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  const toggleDay = (d: number) => form && setForm({ ...form, work_days: form.work_days.includes(d) ? form.work_days.filter((x) => x !== d) : [...form.work_days, d].sort() });
  const set = (key: keyof ScheduleForm) => (e: { target: { value: string } }) => form && setForm({ ...form, [key]: e.target.value });
  const overnight = form && form.end <= form.start;

  return (
    <>
      <h1>Work schedules</h1>
      <p className="muted">
        Working days and hours for each group of staff, and the public holidays. Reports expect people only on their working days, flag late
        arrival and early departure against their own hours, and show work on days off without counting it as an exception.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      <section className="card">
        <h2>
          Schedules
          {!form && may('schedules', 'create') && (
            <button type="button" className="small secondary push-right" onClick={() => { setForm(NEW_SCHEDULE); setEditingId(null); setDone(''); }}>
              <Plus size={14} aria-hidden /> New schedule
            </button>
          )}
        </h2>

        {form && (
          <form className="form-grid schedule-form" onSubmit={saveSchedule}>
            <h3 className="wide">{editingId ? `Edit ${form.name}` : 'New schedule'}</h3>
            <label className="wide">
              Name
              <input value={form.name} onChange={set('name')} maxLength={100} required placeholder="e.g. Standard day (08:00-16:30)" />
            </label>
            <label>
              Starts
              <input type="time" value={form.start} onChange={set('start')} required />
            </label>
            <label>
              Ends
              <input type="time" value={form.end} onChange={set('end')} required />
              {overnight && (
                <small className="hint">
                  <Moon size={12} aria-hidden /> Overnight: ends the next morning.
                </small>
              )}
            </label>
            <label>
              Unpaid break (minutes)
              <input type="number" min={0} max={240} value={form.break_minutes} onChange={set('break_minutes')} required />
            </label>
            <label>
              Grace before "late" (minutes)
              <input type="number" min={0} max={120} value={form.grace_minutes} onChange={set('grace_minutes')} required />
            </label>
            <fieldset className="wide">
              <legend>Working days</legend>
              <div className="day-picker">
                {WEEKDAYS.map((label, i) => (
                  <label key={label} className={`day-chip${form.work_days.includes(i + 1) ? ' is-on' : ''}`}>
                    <input type="checkbox" checked={form.work_days.includes(i + 1)} onChange={() => toggleDay(i + 1)} />
                    {label}
                  </label>
                ))}
              </div>
            </fieldset>
            <label className="checkbox">
              <input type="checkbox" checked={form.is_default} onChange={(e) => setForm({ ...form, is_default: e.target.checked })} />
              Default schedule (for anyone without a unit or own schedule)
            </label>
            <label className="checkbox">
              <input type="checkbox" checked={form.auto_clock_out} onChange={(e) => setForm({ ...form, auto_clock_out: e.target.checked })} />
              Official clock-out: when someone clocked in and did not clock out, record the end time ({form.end}) as their clock-out once
              the official hours are over. Clocking out themselves later (or signing in again) replaces it.
            </label>
            <label className="checkbox">
              <input type="checkbox" checked={form.active} onChange={(e) => setForm({ ...form, active: e.target.checked })} />
              Active
            </label>
            <div className="wide actions">
              <button type="submit" className="primary" disabled={form.work_days.length === 0}>
                Save schedule
              </button>
              <button type="button" className="secondary" onClick={() => { setForm(null); setEditingId(null); }}>
                Cancel
              </button>
            </div>
          </form>
        )}

        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th scope="col">Schedule</th>
                <th scope="col">Hours</th>
                <th scope="col">Days</th>
                <th scope="col">Break</th>
                <th scope="col">Grace</th>
                <th scope="col">Working time</th>
                <th scope="col">Used by</th>
                <th scope="col" aria-label="Actions" />
              </tr>
            </thead>
            <tbody>
              {schedules.map((s) => (
                <tr key={s.id}>
                  <td>
                    {s.name}
                    {s.is_default && <span className="badge ms-2">Default</span>}
                    {!s.active && <span className="status status-inactive ms-2">Off</span>}
                    {s.auto_clock_out && (
                      <span className="badge ms-2" title={`No clock-out by ${s.end}: ${s.end} is recorded as the clock-out`}>
                        Official clock-out
                      </span>
                    )}
                  </td>
                  <td>
                    {s.start}–{s.end}
                    {s.overnight && (
                      <span className="muted" title="Overnight: ends the next morning">
                        {' '}
                        <Moon size={12} aria-label="overnight" />
                      </span>
                    )}
                  </td>
                  <td>{describeDays(s.work_days)}</td>
                  <td>{s.break_minutes ? `${s.break_minutes} min` : '—'}</td>
                  <td>{s.grace_minutes} min</td>
                  <td>{hours(s.scheduled_minutes)}</td>
                  <td>
                    {s.people || s.units ? (
                      <small>
                        {s.people ? `${s.people} ${s.people === 1 ? 'person' : 'people'}` : ''}
                        {s.people && s.units ? ', ' : ''}
                        {s.units ? `${s.units} unit${s.units === 1 ? '' : 's'}` : ''}
                      </small>
                    ) : s.is_default ? (
                      <small className="muted">Everyone else</small>
                    ) : (
                      <small className="muted">—</small>
                    )}
                  </td>
                  <td>
                    {may('schedules', 'update') && (
                      <button type="button" className="small secondary" onClick={() => edit(s)}>
                        Edit
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section className="card">
        <h2>
          Public holidays
          <span className="push-right actions">
            <button type="button" className="small secondary" onClick={() => setYear(year - 1)} aria-label="Previous year">
              ‹
            </button>
            <strong>{year}</strong>
            <button type="button" className="small secondary" onClick={() => setYear(year + 1)} aria-label="Next year">
              ›
            </button>
          </span>
        </h2>
        <p className="hint">Enter the dates as gazetted each year. A provincial holiday applies only to staff in units in that province.</p>
        {may('schedules', 'create') && (
        <form className="inline-form" onSubmit={addHoliday}>
          <input type="date" value={holiday.date} onChange={(e) => setHoliday({ ...holiday, date: e.target.value })} required aria-label="Date" />
          <input value={holiday.name} onChange={(e) => setHoliday({ ...holiday, name: e.target.value })} maxLength={150} required placeholder="Holiday name" aria-label="Holiday name" />
          <select value={holiday.province} onChange={(e) => setHoliday({ ...holiday, province: e.target.value })} aria-label="Applies to">
            <option value="">National</option>
            {provinces.map((p) => (
              <option key={p} value={p}>
                {p} only
              </option>
            ))}
          </select>
          <button type="submit" className="primary">
            Add holiday
          </button>
        </form>
        )}
        <div className="table-wrap mt-3">
          <table>
            <thead>
              <tr>
                <th scope="col">Date</th>
                <th scope="col">Day</th>
                <th scope="col">Holiday</th>
                <th scope="col">Applies to</th>
                <th scope="col" aria-label="Actions" />
              </tr>
            </thead>
            <tbody>
              {holidays.map((h) => (
                <tr key={h.id}>
                  <td>{h.date}</td>
                  <td>{h.weekday}</td>
                  <td>{h.name}</td>
                  <td>{h.province ? <span className="source source-self">{h.province}</span> : <span className="source source-entra">National</span>}</td>
                  <td>
                    {may('schedules', 'delete') && (
                      <button type="button" className="small danger" onClick={() => removeHoliday(h)}>
                        Remove
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {holidays.length === 0 && <p className="empty">No holidays entered for {year}.</p>}
        </div>
      </section>
    </>
  );
}
