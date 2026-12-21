import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { api, csvUrl, describeError, summaryCsvUrl, summaryPdfUrl } from '../api';
import { useAuth } from '../auth';
import DaysTable from '../components/DaysTable';
import Notice from '../components/Notice';
import { hours, localToday, type DaySummary, type Reference } from '../types';

interface Report {
  days: DaySummary[];
  totals: Record<string, number>;
}

export default function Reports() {
  const { user, may } = useAuth();
  const [ref, setRef] = useState<Reference | null>(null);
  const [filters, setFilters] = useState({ from: localToday(-6), to: localToday(), department_id: '', site_id: '', employee_id: '' });
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [manualOpen, setManualOpen] = useState(false);
  const [summaryOpen, setSummaryOpen] = useState(false);

  const params = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== ''));

  const load = useCallback(async () => {
    setError('');
    try {
      setReport(await api<Report>(`/reports/attendance?${params}`));
    } catch (e) {
      setError(describeError(e));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [params.toString()]);

  useEffect(() => {
    api<Reference>('/reference').then(setRef).catch((e) => setError(describeError(e)));
  }, []);
  useEffect(() => {
    load();
  }, [load]);

  const set = (key: keyof typeof filters) => (e: { target: { value: string } }) => setFilters({ ...filters, [key]: e.target.value });
  const canEnterManual = may('attendance_review', 'create');

  return (
    <>
      <h1>{user.scope === 'team' || user.scope === 'organisation' ? `${user.scope === 'team' ? 'Team' : 'Organisation'} attendance${user.department ? ` — ${user.department}` : ''}` : 'Attendance reports'}</h1>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        <label>
          From <input type="date" value={filters.from} max={filters.to} onChange={set('from')} />
        </label>
        <label>
          To <input type="date" value={filters.to} min={filters.from} onChange={set('to')} />
        </label>
        {user.scope !== 'team' && (
          <label>
            Department
            <select value={filters.department_id} onChange={set('department_id')}>
              <option value="">All</option>
              {ref?.departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </select>
          </label>
        )}
        <label>
          Site
          <select value={filters.site_id} onChange={set('site_id')}>
            <option value="">All</option>
            {ref?.sites.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          Officer
          <select value={filters.employee_id} onChange={set('employee_id')}>
            <option value="">All</option>
            {ref?.employees.map((e) => (
              <option key={e.employee_id} value={e.employee_id}>
                {e.display_name}
              </option>
            ))}
          </select>
        </label>
        <a className="button secondary" href={csvUrl(params)}>
          Export CSV
        </a>
        <button className="secondary" onClick={() => setSummaryOpen((v) => !v)}>
          {summaryOpen ? 'Close summary report' : 'Summary report'}
        </button>
        {canEnterManual && (
          <button className="secondary" onClick={() => setManualOpen((v) => !v)}>
            {manualOpen ? 'Close manual entry' : 'Manual entry'}
          </button>
        )}
      </div>
      {report && (
        <div className="tiles">
          <Tile label="Recorded days" value={report.totals.recorded} />
          <Tile label="Needs review" value={report.totals.exception} />
          <Tile label="Late arrivals" value={report.totals.late + (report.totals.late_explained ?? 0)} />
          <Tile label="Late, reason accepted" value={report.totals.late_explained ?? 0} />
          <Tile label="Missing OUT" value={report.totals.missing_out} />
          <Tile label="Leave / duty" value={report.totals.leave} />
          <Tile label="Explained absence" value={report.totals.explained ?? 0} />
          <Tile label="No record (unexplained)" value={report.totals.no_record} />
          <Tile label="Worked (paired)" value={hours(report.totals.worked_minutes)} />
        </div>
      )}
      {summaryOpen && (
        <SummaryReport
          departmentId={user.scope === 'team' ? '' : filters.department_id}
          departments={user.scope === 'team' ? [] : ref?.departments ?? []}
          onShowDays={(employeeId, from, to) => {
            setFilters({ ...filters, from, to, employee_id: employeeId });
            setSummaryOpen(false);
          }}
        />
      )}
      {manualOpen && ref && <ManualEntry reference={ref} onDone={() => { setManualOpen(false); load(); }} />}
      {report && <DaysTable days={report.days} showEmployee explainLink={may('absence', 'create')} />}
      <p className="hint">Reports show recorded presence events, not continuous presence or productivity. Exports are for reconciliation only and have no payroll effect during the pilot.</p>
    </>
  );
}

function Tile({ label, value }: { label: string; value: number | string }) {
  return (
    <div className="tile">
      <span>{label}</span>
      <strong>{value}</strong>
    </div>
  );
}

function ManualEntry({ reference, onDone }: { reference: Reference; onDone: () => void }) {
  const { user } = useAuth();
  const [form, setForm] = useState({ employee_id: '', event_type: 'IN', occurred_at: '', site_id: String(reference.sites[0]?.id ?? ''), reason: '' });
  const [error, setError] = useState('');
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    try {
      await api('/manual-events', { method: 'POST', body: { ...form, site_id: Number(form.site_id) } });
      onDone();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <form className="card form-grid" onSubmit={submit}>
      <h2>Manual attendance entry</h2>
      <p className="hint wide">For officers without a phone, an inaccessible device or during an outage (ATT-11). Recorded as manual and audited.</p>
      <Notice kind="error">{error}</Notice>
      <label>
        Officer
        <select value={form.employee_id} onChange={set('employee_id')} required>
          <option value="">Choose…</option>
          {reference.employees
            .filter((e) => e.employee_id !== user.employee_id)
            .map((e) => (
              <option key={e.employee_id} value={e.employee_id}>
                {e.display_name} ({e.employee_id})
              </option>
            ))}
        </select>
      </label>
      <label>
        Type
        <select value={form.event_type} onChange={set('event_type')}>
          <option value="IN">IN</option>
          <option value="OUT">OUT</option>
        </select>
      </label>
      <label>
        Date and time
        <input type="datetime-local" value={form.occurred_at} onChange={set('occurred_at')} required />
      </label>
      <label>
        Site
        <select value={form.site_id} onChange={set('site_id')} required>
          {reference.sites.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </select>
      </label>
      <label className="wide">
        Reason
        <textarea value={form.reason} onChange={set('reason')} minLength={5} maxLength={500} required />
      </label>
      <div className="wide">
        <button type="submit" className="primary">
          Record entry
        </button>
      </div>
    </form>
  );
}

type Band = 'good' | 'watch' | 'concern' | null;
type MeasureKey = 'attendance_rate' | 'unexplained' | 'late' | 'hours' | 'no_clock_out';

interface Measures {
  due: number;
  attended: number;
  leave: number;
  explained: number;
  unexplained: number;
  pending_reason: number;
  late: number;
  late_unexplained: number;
  early_departure: number;
  no_clock_out: number;
  worked_minutes: number;
  expected_minutes: number;
  worked_days_off: number;
  methods: Record<string, number>;
  attendance_rate: number | null;
  unexplained_rate: number | null;
  late_rate: number | null;
  late_unexplained_rate: number | null;
  average_late_minutes: number | null;
  hours_rate: number | null;
  no_clock_out_rate: number | null;
  average_hours_per_day: number | null;
  usual_in: string | null;
  usual_out: string | null;
  bands: Record<MeasureKey, Band>;
  band: Band;
  concerns: string[];
  watches: string[];
}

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

const pct = (v: number | null | undefined) => (v === null || v === undefined ? '—' : `${v.toFixed(1)}%`);
const pad = (n: number) => String(n).padStart(2, '0');
const lastDay = (y: number, m: number) => new Date(y, m, 0).getDate();

function BandChip({ band }: { band: Band }) {
  if (!band) return <span className="band band-none" title="Fewer than 5 days: not enough to judge">—</span>;
  return <span className={`band band-${band}`}>{band[0].toUpperCase() + band.slice(1)}</span>;
}

/** Change from the period before, in percentage points; green when it got better. */
function Change({ now, before, higherIsBetter }: { now: number | null; before: number | null | undefined; higherIsBetter: boolean }) {
  if (now === null || before === null || before === undefined) return null;
  const d = Math.round((now - before) * 10) / 10;
  if (Math.abs(d) < 0.05) return <small>same as before</small>;
  const better = higherIsBetter ? d > 0 : d < 0;
  return (
    <small className={better ? 'change-up' : 'change-down'}>
      {d > 0 ? '▲' : '▼'} {Math.abs(d).toFixed(1)} pts vs before
    </small>
  );
}

function BandTile({ label, value, band, children }: { label: string; value: string | number; band?: Band; children?: ReactNode }) {
  return (
    <div className={`tile${band === 'concern' ? ' tile-danger' : band === 'watch' ? ' tile-warn' : ''}`}>
      <span>
        {label} {band !== undefined && <BandChip band={band} />}
      </span>
      <strong>{value}</strong>
      {children}
    </div>
  );
}

const METHOD_COLOURS: Record<string, string> = { card: 'm-card', wallet: 'm-wallet', computer: 'm-computer', web: 'm-web', manual: 'm-manual' };

/**
 * The Summary report: an organisation's or unit's attendance for a month, quarter, year or
 * range, against the period before, with bands, the recording method mix, units and (with the
 * "Attendance performance" permission) the staff in each band and the watch list.
 */
function SummaryReport({ departmentId, departments, onShowDays }: { departmentId: string; departments: Reference['departments']; onShowDays: (employeeId: string, from: string, to: string) => void }) {
  const today = localToday();
  const thisYear = Number(today.slice(0, 4));
  const thisMonth = Number(today.slice(5, 7));
  const [kind, setKind] = useState<'month' | 'quarter' | 'year' | 'custom'>('quarter');
  const [month, setMonth] = useState(today.slice(0, 7));
  const [quarter, setQuarter] = useState(`${thisYear}-${Math.ceil(thisMonth / 3)}`);
  const [year, setYear] = useState(thisYear);
  const [custom, setCustom] = useState({ from: localToday(-30), to: localToday(-1) });
  const [unit, setUnit] = useState(departmentId);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  let from: string;
  let to: string;
  if (kind === 'month') {
    const [y, m] = month.split('-').map(Number);
    from = `${month}-01`;
    to = `${month}-${pad(lastDay(y, m))}`;
  } else if (kind === 'quarter') {
    const [y, q] = quarter.split('-').map(Number);
    from = `${y}-${pad(q * 3 - 2)}-01`;
    to = `${y}-${pad(q * 3)}-${pad(lastDay(y, q * 3))}`;
  } else if (kind === 'year') {
    from = `${year}-01-01`;
    to = `${year}-12-31`;
  } else {
    ({ from, to } = custom);
  }
  const params = new URLSearchParams(Object.entries({ from, to, department_id: unit }).filter(([, v]) => v !== ''));

  useEffect(() => {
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
  }, [params.toString()]);

  const quarters: string[] = [];
  for (let y = thisYear; y >= thisYear - 2; y--) for (let q = 4; q >= 1; q--) if (y < thisYear || q <= Math.ceil(thisMonth / 3)) quarters.push(`${y}-${q}`);
  const t = summary?.totals;
  const p = summary?.previous.totals;
  const methodTotal = summary ? summary.methods.reduce((n, m) => n + m.days, 0) : 0;
  const showDays = (employeeId: string) => {
    if (!summary?.to) return;
    // The day report shows at most 62 days: the last 62 of the period.
    const end = new Date(`${summary.to}T00:00:00`);
    const start = new Date(end);
    start.setDate(start.getDate() - 61);
    const iso = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    onShowDays(employeeId, iso(start) > summary.from ? iso(start) : summary.from, summary.to);
  };

  return (
    <div className="card">
      <h2>Summary report</h2>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        <label>
          Period
          <select value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}>
            <option value="month">Month</option>
            <option value="quarter">Quarter</option>
            <option value="year">Year</option>
            <option value="custom">Choose days</option>
          </select>
        </label>
        {kind === 'month' && (
          <label>
            Month <input type="month" value={month} min="2020-01" max={today.slice(0, 7)} onChange={(e) => e.target.value && setMonth(e.target.value)} />
          </label>
        )}
        {kind === 'quarter' && (
          <label>
            Quarter
            <select value={quarter} onChange={(e) => setQuarter(e.target.value)}>
              {quarters.map((q) => (
                <option key={q} value={q}>
                  Q{q.split('-')[1]} {q.split('-')[0]}
                </option>
              ))}
            </select>
          </label>
        )}
        {kind === 'year' && (
          <label>
            Year
            <select value={year} onChange={(e) => setYear(Number(e.target.value))}>
              {[thisYear, thisYear - 1, thisYear - 2].map((y) => (
                <option key={y} value={y}>
                  {y}
                </option>
              ))}
            </select>
          </label>
        )}
        {kind === 'custom' && (
          <>
            <label>
              From <input type="date" value={custom.from} max={custom.to} onChange={(e) => e.target.value && setCustom({ ...custom, from: e.target.value })} />
            </label>
            <label>
              To <input type="date" value={custom.to} min={custom.from} onChange={(e) => e.target.value && setCustom({ ...custom, to: e.target.value })} />
            </label>
          </>
        )}
        {departments.length > 0 && (
          <label>
            Unit
            <select value={unit} onChange={(e) => setUnit(e.target.value)}>
              <option value="">All in my scope</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </select>
          </label>
        )}
        <a className="button primary" href={summaryPdfUrl(params)}>
          Download PDF
        </a>
        <a className="button secondary" href={summaryCsvUrl(params)}>
          Download for Excel (CSV)
        </a>
      </div>
      {loading && <p className="hint">Working out the summary…</p>}
      {summary && t && p && !loading && (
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
            <BandTile label="Late without a reason" value={pct(t.late_unexplained_rate)} band={t.bands.late}>
              <Change now={t.late_unexplained_rate} before={p.late_unexplained_rate} higherIsBetter={false} />
              {t.average_late_minutes !== null && <small>{t.average_late_minutes} min late on average</small>}
            </BandTile>
            <BandTile label="Hours worked of expected" value={pct(t.hours_rate)} band={t.bands.hours}>
              <small>
                {hours(t.worked_minutes)} of {hours(t.expected_minutes)}
              </small>
            </BandTile>
            <BandTile label="No clock-out" value={pct(t.no_clock_out_rate)} band={t.bands.no_clock_out}>
              <small>{t.no_clock_out} days</small>
            </BandTile>
            <BandTile label="Leave / duty days" value={t.leave}>
              <small>{t.explained} explained absences</small>
            </BandTile>
            <BandTile label="Usual times" value={`${t.usual_in ?? '—'} – ${t.usual_out ?? '—'}`}>
              <small>average first IN and last OUT</small>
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
                  <small>fewer than 5 days due or attended</small>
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
                        <th scope="col">Why</th>
                        <th scope="col"></th>
                      </tr>
                    </thead>
                    <tbody>
                      {summary.watch.map((w) => (
                        <tr key={w.employee_id}>
                          <td>{w.name}</td>
                          <td>{w.unit}</td>
                          <td>{pct(w.attendance_rate)}</td>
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
            absence reason; it includes forgotten clock-ins. The CSV has every {summary.per_person ? 'person' : 'unit'} with all measures.
          </p>
        </>
      )}
    </div>
  );
}
