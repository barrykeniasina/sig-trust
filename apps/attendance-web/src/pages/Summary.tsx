import { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api, describeError, summaryCsvUrl, summaryPdfUrl } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import PersonPerformance from '../components/PersonPerformance';
import { BandChip, BandTile, Change, METHOD_COLOURS, pct, unaccounted, type Measures } from '../components/performance';
import { hours, localToday, type Reference } from '../types';

interface Summary {
  kind: 'month' | 'quarter' | 'year' | 'custom';
  label: string;
  from: string;
  to: string | null;
  organisation: string;
  staff: number;
  totals: Measures;
  previous: { label: string; totals: Partial<Measures> };
  explained_by_reason: { reason: string; label: string; days: number }[];
  months: { month: string; key: string; due: number; unexplained: number; attendance_rate: number | null; late_rate: number | null; future: boolean }[];
  methods: { method: string; label: string; days: number; share: number | null }[];
  units: (Measures & { unit: string; staff: number })[];
  per_person: boolean;
  band_counts?: { good: number; watch: number; concern: number; not_enough: number };
  watch?: (Measures & { employee_id: string; name: string; unit: string })[];
  people: (Measures & { employee_id: string; name: string; unit: string })[];
}

/**
 * The Summary report, on its own page: an organisation's or unit's attendance between two dates
 * (up to 366 days), against the same number of days before, with bands, the recording method mix,
 * units and (with the "Attendance performance" permission) the staff in each band and the watch list.
 */
export default function SummaryReport() {
  const { user, may } = useAuth();
  const navigate = useNavigate();
  const [search] = useSearchParams();
  const [from, setFrom] = useState(search.get('from') ?? localToday().slice(0, 8) + '01');
  const [to, setTo] = useState(search.get('to') ?? localToday());
  const [departments, setDepartments] = useState<Reference['departments']>([]);
  const [employees, setEmployees] = useState<Reference['employees']>([]);
  // Drill down to one officer: their own summary for the same dates (needs "Attendance performance").
  const [officer, setOfficer] = useState(search.get('employee_id') ?? '');
  const canDrill = may('performance');
  useEffect(() => {
    api<Reference>('/reference').then((r) => {
      if (user.scope !== 'team') setDepartments(r.departments);
      setEmployees(r.employees);
    }).catch(() => undefined);
  }, [user.scope]);
  const days = from && to ? (Date.parse(to) - Date.parse(from)) / 86400000 + 1 : 0;
  const tooLong = days > 366;
  const [unit, setUnit] = useState(search.get('department_id') ?? '');
  const inUnit = (departmentId: number | null) => {
    if (!unit) return true;
    for (let id = departmentId, seen = 0; id !== null && id !== undefined && seen < 50; seen++) {
      if (String(id) === unit) return true;
      id = departments.find((d) => d.id === id)?.parent_id ?? null;
    }
    return false;
  };
  const officers = employees.filter((e) => inUnit(e.department_id)).sort((a, b) => a.display_name.localeCompare(b.display_name));
  const [summary, setSummary] = useState<Summary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const params = new URLSearchParams(Object.entries({ from, to, department_id: unit }).filter(([, v]) => v !== ''));

  useEffect(() => {
    if (officer || tooLong || !from || !to || from > to) {
      setSummary(null);
      return;
    }
    let cancelled = false;
    setLoading(true);
    setError('');
    api<Summary>(`/reports/summary?${params}`)
      .then((s) => !cancelled && setSummary(s))
      .catch((e) => !cancelled && setError(describeError(e)))
      .finally(() => !cancelled && setLoading(false));
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [params.toString(), officer]);

  const t = summary?.totals;
  const p = summary?.previous.totals;
  const methodTotal = summary ? summary.methods.reduce((n, m) => n + m.days, 0) : 0;
  // The day report holds up to 366 days: the whole period.
  const showDays = (employeeId: string) => {
    if (summary?.to) navigate(`/reports?${new URLSearchParams({ employee_id: employeeId, from: summary.from, to: summary.to })}`);
  };

  return (
    <>
      <h1>Summary report</h1>
      <Notice kind="error">{error || (tooLong ? 'Choose at most 366 days, so one report covers up to a whole year.' : '')}</Notice>
      <div className="toolbar">
        <label>
          From
          <input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} required />
        </label>
        <label>
          To
          <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} required />
        </label>
        <button type="button" className="secondary small" onClick={() => { setFrom(localToday().slice(0, 4) + '-01-01'); setTo(localToday()); }}>This year so far</button>
        <Link className="button secondary" to="/reports">Back to reports</Link>
        {departments.length > 0 && (
          <label>
            Unit
            <select value={unit} onChange={(e) => { setUnit(e.target.value); setOfficer(''); }}>
              <option value="">All in my scope</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </select>
          </label>
        )}
        {canDrill && officers.length > 0 && (
          <label>
            Officer
            <select value={officer} onChange={(e) => setOfficer(e.target.value)}>
              <option value="">All officers</option>
              {officers.map((e) => (
                <option key={e.employee_id} value={e.employee_id}>
                  {e.display_name} ({e.employee_id})
                </option>
              ))}
            </select>
          </label>
        )}
        {!officer && <>
        <a className="button primary" href={summaryPdfUrl(params)}>
          Download PDF
        </a>
        <a className="button secondary" href={summaryCsvUrl(params)}>
          Download for Excel (CSV)
        </a>
        </>}
      </div>
      {officer && !tooLong && from && to && from <= to && (
        <PersonPerformance key={`${officer}|${from}|${to}`} path={`/people/${encodeURIComponent(officer)}/performance`} fixed={{ from, to }} />
      )}
      {!officer && loading && <p className="hint">Working out the summary…</p>}
      {!officer && summary && t && p && !loading && (
        <>
          <p className="hint">
            <strong>{summary.label}</strong> · {summary.organisation} · {summary.to ? `${summary.from} to ${summary.to}` : 'no days yet'} · {summary.staff} staff ·
            compared with {summary.previous.label}
          </p>
          <div className="tiles">
            <BandTile label="Attendance rate" value={pct(t.attendance_rate)} band={t.bands.attendance_rate}>
              <Change now={t.attendance_rate} before={p.attendance_rate} higherIsBetter />
            </BandTile>
            <BandTile label="Unexplained absent days" value={t.unexplained} band={t.bands.unexplained}>
              <small>
                {pct(t.unexplained_rate)} of days due{p.unexplained !== undefined ? ` · before: ${p.unexplained}` : ''}
              </small>
            </BandTile>
            <BandTile label="Unaccounted hours" value={`${t.unaccounted_hours.toFixed(1)} h`}>
              <small>({t.unaccounted_days.toFixed(1)} working days) · unexplained absent days, late arrivals and early departures</small>
            </BandTile>
            <BandTile label="Late without a reason" value={pct(t.late_unexplained_rate)} band={t.bands.late}>
              <Change now={t.late_unexplained_rate} before={p.late_unexplained_rate} higherIsBetter={false} />
              {t.average_late_minutes !== null && <small>{t.average_late_minutes} min late on average</small>}
            </BandTile>
            <BandTile label="Hours worked of expected" value={pct(t.hours_rate)} band={t.bands.hours}>
              <small>
                {hours(t.worked_minutes)} of {hours(t.expected_minutes)}
              </small>
              {t.hours_left_out > 0 && <small>{t.hours_left_out} days without a leaving time left out</small>}
            </BandTile>
            <BandTile label="No clock-out" value={pct(t.no_clock_out_rate)} band={t.bands.no_clock_out}>
              <small>
                {t.no_clock_out} of {t.clock_out_days} days (without computer sign-ins)
              </small>
            </BandTile>
            <BandTile label="Leave / duty days" value={t.leave}>
              <small>{t.explained} explained absences</small>
            </BandTile>
            <BandTile label="Usual times" value={`${t.usual_in ?? '—'} – ${t.usual_out ?? '—'}`}>
              <small>average first IN and real clock-out</small>
            </BandTile>
            <BandTile label="Days due" value={t.due}>
              <small>{t.attended} attended</small>
            </BandTile>
          </div>

          {summary.months.length > 1 && (
            <>
              <h3>Month by month</h3>
              <div className="summary-months" style={{ gridTemplateColumns: `repeat(${summary.months.length}, 1fr)` }} aria-label="Attendance rate by month">
                {summary.months.map((m) => (
                  <div key={m.key} title={m.attendance_rate === null ? 'No days' : `${pct(m.attendance_rate)} attendance, ${pct(m.late_rate)} late, ${m.unexplained} unexplained`}>
                    <i style={{ height: `${Math.round((m.attendance_rate ?? 0) * 0.6)}px` }} />
                    {m.month}
                    <br />
                    {m.future || m.attendance_rate === null ? '—' : pct(m.attendance_rate)}
                  </div>
                ))}
              </div>
            </>
          )}

          <h3>How attended days were recorded</h3>
          {methodTotal === 0 ? (
            <p className="hint">No attended days in this period.</p>
          ) : (
            <>
              <div className="method-bar" aria-hidden="true">
                {summary.methods.filter((m) => m.days > 0).map((m) => (
                  <i key={m.method} className={METHOD_COLOURS[m.method]} style={{ width: `${m.share}%` }} title={`${m.label}: ${m.days} days`} />
                ))}
              </div>
              <ul className="method-legend">
                {summary.methods.map((m) => (
                  <li key={m.method}>
                    <i className={METHOD_COLOURS[m.method]} /> {m.label}: <strong>{m.days}</strong> days ({pct(m.share)})
                  </li>
                ))}
              </ul>
            </>
          )}

          {summary.units.length > 0 && (
            <>
              <h3>Units</h3>
              <div className="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th scope="col">Unit</th>
                      <th scope="col">Staff</th>
                      <th scope="col">Attendance</th>
                      <th scope="col">Unexplained days</th>
                      <th scope="col">Unaccounted hours</th>
                      <th scope="col">Late (no reason)</th>
                      <th scope="col">Hours</th>
                      <th scope="col">No clock-out</th>
                      <th scope="col">Band</th>
                    </tr>
                  </thead>
                  <tbody>
                    {summary.units.map((u) => (
                      <tr key={u.unit}>
                        <td>{u.unit}</td>
                        <td>{u.staff}</td>
                        <td>{pct(u.attendance_rate)}</td>
                        <td>{u.unexplained}</td>
                        <td>{unaccounted(u)}</td>
                        <td>{pct(u.late_unexplained_rate)}</td>
                        <td>{pct(u.hours_rate)}</td>
                        <td>{pct(u.no_clock_out_rate)}</td>
                        <td>
                          <BandChip band={u.band} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}

          {summary.per_person && summary.band_counts && (
            <>
              <h3>Staff by band</h3>
              <div className="tiles">
                <BandTile label="Good" value={summary.band_counts.good} />
                <BandTile label="Watch" value={summary.band_counts.watch} band={summary.band_counts.watch ? 'watch' : undefined} />
                <BandTile label="Concern" value={summary.band_counts.concern} band={summary.band_counts.concern ? 'concern' : undefined} />
                <BandTile label="Not enough days" value={summary.band_counts.not_enough}>
                  <small>fewer than 10 days due</small>
                </BandTile>
              </div>
              <h3>Watch list</h3>
              {summary.watch && summary.watch.length > 0 ? (
                <div className="table-wrap">
                  <table>
                    <thead>
                      <tr>
                        <th scope="col">Name</th>
                        <th scope="col">Unit</th>
                        <th scope="col">Attendance</th>
                        <th scope="col">Unaccounted hours</th>
                        <th scope="col">Why</th>
                        <th scope="col"></th>
                      </tr>
                    </thead>
                    <tbody>
                      {summary.watch.map((w) => (
                        <tr key={w.employee_id}>
                          <td>
                            <Link to={`/reports/person/${encodeURIComponent(w.employee_id)}?from=${from}&to=${to}`}>{w.name}</Link>
                          </td>
                          <td>{w.unit}</td>
                          <td>{pct(w.attendance_rate)}</td>
                          <td>{unaccounted(w)}</td>
                          <td className="reason">{w.concerns.join('; ')}</td>
                          <td>
                            <button className="secondary small" onClick={() => showDays(w.employee_id)}>
                              Show days
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="hint">Nobody is in the Concern band for this period.</p>
              )}
            </>
          )}

          {t.pending_reason > 0 && <p className="hint">{t.pending_reason} unexplained days have an absence reason waiting for a decision.</p>}
          {summary.explained_by_reason.length > 0 && (
            <p className="hint">Explained absences: {summary.explained_by_reason.map((r) => `${r.label} ${r.days}`).join(' · ')}</p>
          )}
          <p className="hint">
            Bands (Good, Watch, Concern) are prompts for a conversation, not decisions. Unexplained: a working day with no clock-in, no approved leave and no accepted
            absence reason; it includes forgotten clock-ins. Unaccounted hours: the scheduled hours of unexplained days plus time short of the
            schedule on days with a known leaving time (not on days with an accepted late reason); in brackets, the same in working days. The CSV has every {summary.per_person ? 'person' : 'unit'} with all measures.
          </p>
        </>
      )}
    </>
  );
}
