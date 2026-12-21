import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, ApiError, csvUrl, dailyPdfUrl, describeError, summaryCsvUrl, summaryPdfUrl } from '../api';
import { useAuth } from '../auth';
import DaysTable from '../components/DaysTable';
import Notice from '../components/Notice';
import { BandChip, BandTile, Change, METHOD_COLOURS, pad, pct, usePeriod, type Measures } from '../components/performance';
import { hours, localToday, type DaySummary, type ReportActivity, type Reference } from '../types';

interface Report {
  calendar: boolean;
  days: DaySummary[];
  totals: Record<string, number>;
}

export default function Reports() {
  const { user, may } = useAuth();
  const [ref, setRef] = useState<Reference | null>(null);
  const [filters, setFilters] = useState({ from: localToday(-6), to: localToday(), department_id: '', site_id: '', employee_id: '', outlook: '' });
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [reviewing, setReviewing] = useState(false);
  const [notice, setNotice] = useState('');
  const sequence = useRef(0);
  const [manualOpen, setManualOpen] = useState(false);
  const [summaryOpen, setSummaryOpen] = useState(false);

  const params = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== ''));

  const load = useCallback(async () => {
    const current = ++sequence.current;
    setError('');
    setReport(null);
    try {
      const result = await api<Report>(`/reports/attendance?${params}`);
      if (sequence.current === current) setReport(result);
    } catch (e) {
      if (sequence.current === current) setError(describeError(e));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [params.toString()]);

  useEffect(() => {
    api<Reference>('/reference').then(setRef).catch((e) => setError(describeError(e)));
  }, []);
  useEffect(() => {
    setNotice('');
    load();
  }, [load]);

  async function review(day: DaySummary, activity: ReportActivity) {
    const confirm = activity.review === 'pending';
    const action = confirm ? 'Confirm' : 'Reopen';
    if (!window.confirm(`${action} the Outlook notice for ${day.display_name} on ${day.date}? This only records a review for this day. Leave approval and balances stay unchanged.`)) return;
    const current = sequence.current;
    setReviewing(true);
    setNotice('');
    try {
      await api('/people/' + encodeURIComponent(day.employee_id) + '/calendar/review', {
        method: 'POST', body: { key: activity.key, date: day.date, confirm },
      });
      if (sequence.current === current) {
        setNotice(`Outlook notice ${confirm ? 'confirmed' : 'reopened'} for ${day.display_name} on ${day.date}.`);
        await load();
      }
    } catch (e) {
      if (sequence.current === current) {
        await load();
        setError(e instanceof ApiError && e.status === 409 ? 'This notice changed. Review the latest dates before trying again.' : describeError(e));
      }
    } finally { setReviewing(false); }
  }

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
        {(report?.calendar || filters.outlook) && (
          <label>Outlook activity
            <select value={filters.outlook} onChange={set('outlook')}>
              <option value="">All attendance</option>
              <option value="reported">Holiday or leave reported</option>
              <option value="pending">Awaiting confirmation</option>
              <option value="confirmed">Confirmed by reviewer</option>
              <option value="holiday">Holiday</option>
              <option value="leave">Leave</option>
              <option value="away">Out of office</option>
              <option value="automatic_reply">Automatic replies only</option>
              <option value="busy">Busy</option>
              <option value="duty">Official duty</option>
              <option value="training">Training</option>
              <option value="travel">Travel</option>
              <option value="remote">Remote work</option>
              <option value="elsewhere">Working elsewhere</option>
              <option value="any">Any activity</option>
              <option value="none">No activity</option>
              <option value="unavailable">No calendar history</option>
            </select>
          </label>
        )}
        <a className="button secondary" href={dailyPdfUrl(params)}>Export PDF</a>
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
      <Notice kind="success">{notice}</Notice>
      {report?.calendar && <p className="hint">
        {report.days.length} {report.days.length === 1 ? 'officer-day' : 'officer-days'} shown. Out of office includes scheduled automatic replies. Expected return is an estimate based on the work schedule. Confirmation does not approve leave or change attendance or balances.
        The Outlook filter applies to daily rows and their exports. The summary report uses approved records.
      </p>}
      {report && (
        <div className="tiles">
          <Tile label="Recorded days" value={report.totals.recorded} />
          <Tile label="Needs review" value={report.totals.exception} />
          <Tile label="Late arrivals" value={report.totals.late + (report.totals.late_explained ?? 0)} />
          <Tile label="Late, reason accepted" value={report.totals.late_explained ?? 0} />
          <Tile label="Missing OUT" value={report.totals.missing_out} />
          <Tile label="Leave / duty" value={report.totals.leave} />
          <Tile label="Explained absence" value={report.totals.explained ?? 0} />
          <Tile label="No attendance record" value={report.totals.no_record} />
          {report.calendar && <>
            <Tile label="Outlook holiday / leave days" value={report.days.filter(d => d.outlook?.some(e => ['holiday', 'leave'].includes(e.kind))).length} />
            <Tile label="Out of office days" value={report.days.filter(d => d.outlook?.some(e => ['away', 'automatic_reply'].includes(e.kind))).length} />
            <Tile label="Awaiting confirmation" value={report.days.filter(d => d.outlook?.some(e => e.review === 'pending')).length} />
          </>}
          <Tile label="Worked (paired)" value={hours(report.totals.worked_minutes)} />
        </div>
      )}
      {summaryOpen && (
        <SummaryReport
          departmentId={user.scope === 'team' ? '' : filters.department_id}
          departments={user.scope === 'team' ? [] : ref?.departments ?? []}
          onShowDays={(employeeId, from, to) => {
            setFilters({ ...filters, from, to, employee_id: employeeId, outlook: '' });
            setSummaryOpen(false);
          }}
        />
      )}
      {manualOpen && ref && <ManualEntry reference={ref} onDone={() => { setManualOpen(false); load(); }} />}
      {report && <DaysTable days={report.days} onReview={report.calendar ? review : undefined} reviewing={reviewing} showEmployee explainLink={may('absence', 'create')} />}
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
 * The Summary report: an organisation's or unit's attendance for a month, quarter, year or
 * range, against the period before, with bands, the recording method mix, units and (with the
 * "Attendance performance" permission) the staff in each band and the watch list.
 */
function SummaryReport({ departmentId, departments, onShowDays }: { departmentId: string; departments: Reference['departments']; onShowDays: (employeeId: string, from: string, to: string) => void }) {
  const { from, to, picker } = usePeriod();
  const [unit, setUnit] = useState(departmentId);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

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
        {picker}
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
