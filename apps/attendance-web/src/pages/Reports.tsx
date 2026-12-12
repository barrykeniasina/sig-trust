import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, csvUrl, describeError, summaryPdfUrl } from '../api';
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
          {summaryOpen ? 'Close summary' : 'Summary for Director / PS'}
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
      {summaryOpen && <YearSummary departmentId={user.scope === 'team' ? '' : filters.department_id} departments={ref?.departments ?? []} />}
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

interface Summary {
  year: number;
  from: string;
  to: string | null;
  organisation: string;
  staff: number;
  totals: {
    due: number;
    attended: number;
    leave: number;
    explained: number;
    unexplained: number;
    pending_reason: number;
    late: number;
    late_explained: number;
    missing_out: number;
    attendance_rate: number | null;
    accounted_rate: number | null;
    unexplained_rate: number | null;
    worked_hours: number;
    expected_hours: number;
    worked_minutes: number;
    expected_minutes: number;
    hours_rate: number | null;
    average_hours_per_day: number | null;
  };
  explained_by_reason: { reason: string; label: string; days: number }[];
  months: { month: string; due: number; attended: number; unexplained: number; rate: number | null; future: boolean }[];
  units: { unit: string; staff: number; due: number; unexplained: number; rate: number | null }[];
  unit_count: number;
  people: { employee_id: string; name: string; unit: string; unexplained: number; rate: number | null }[];
}

const pct = (v: number | null) => (v === null ? '—' : `${v.toFixed(2)}%`);

/** One-page year summary for a Director or Permanent Secretary, with a PDF download. */
function YearSummary({ departmentId, departments }: { departmentId: string; departments: Reference['departments'] }) {
  const thisYear = Number(localToday().slice(0, 4));
  const [year, setYear] = useState(thisYear);
  const [unit, setUnit] = useState(departmentId);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const params = new URLSearchParams(Object.entries({ year: String(year), department_id: unit }).filter(([, v]) => v !== ''));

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
  return (
    <div className="card">
      <h2>Attendance summary for the Director / Permanent Secretary</h2>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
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
          Download PDF (1 page)
        </a>
      </div>
      {loading && <p className="hint">Working out the year…</p>}
      {summary && t && !loading && (
        <>
          <p className="hint">
            {summary.organisation} · {summary.to ? `${summary.from} to ${summary.to}` : 'no days yet'} · {summary.staff} staff
          </p>
          <div className="tiles">
            <Tile label="Attendance rate" value={pct(t.attendance_rate)} />
            <Tile label="Unexplained absent days" value={t.unexplained} />
            <Tile label="Explained absences" value={t.explained} />
            <Tile label="Leave / duty days" value={t.leave} />
            <Tile label="Hours worked" value={`${hours(t.worked_minutes)} of ${hours(t.expected_minutes)}`} />
            <Tile label="Late arrivals (reason accepted)" value={`${t.late} (${t.late_explained})`} />
            <Tile label="Missing clock-outs" value={t.missing_out} />
            <Tile label="Days due" value={t.due} />
          </div>
          <div className="summary-months" aria-label="Attendance rate by month">
            {summary.months.map((m) => (
              <div key={m.month} title={m.rate === null ? 'No days' : `${pct(m.rate)}, ${m.unexplained} unexplained`}>
                <i style={{ height: `${Math.round((m.rate ?? 0) * 0.6)}px` }} />
                {m.month}
                <br />
                {m.future || m.rate === null ? '—' : `${m.rate.toFixed(2)}%`}
              </div>
            ))}
          </div>
          {t.pending_reason > 0 && <p className="hint">{t.pending_reason} unexplained days have an absence reason waiting for a decision.</p>}
          {summary.people.length > 0 && (
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th scope="col">Staff with the most unexplained absent days</th>
                    <th scope="col">Unit</th>
                    <th scope="col">Days</th>
                    <th scope="col">Attendance</th>
                  </tr>
                </thead>
                <tbody>
                  {summary.people.map((p) => (
                    <tr key={p.employee_id}>
                      <td>{p.name}</td>
                      <td>{p.unit}</td>
                      <td>{p.unexplained}</td>
                      <td>{pct(p.rate)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <p className="hint">
            Unexplained: a working day with no clock-in, no approved leave and no accepted absence reason. It includes forgotten clock-ins, so it shows where to
            follow up; it is not proof of absence. The PDF adds units and explained absences by reason.
          </p>
        </>
      )}
    </div>
  );
}
