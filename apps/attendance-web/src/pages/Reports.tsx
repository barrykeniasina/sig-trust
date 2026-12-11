import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, csvUrl, describeError } from '../api';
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
          <Tile label="Late arrivals" value={report.totals.late} />
          <Tile label="Missing OUT" value={report.totals.missing_out} />
          <Tile label="Leave / duty" value={report.totals.leave} />
          <Tile label="No record (weekdays)" value={report.totals.no_record} />
          <Tile label="Worked (paired)" value={hours(report.totals.worked_minutes)} />
        </div>
      )}
      {manualOpen && ref && <ManualEntry reference={ref} onDone={() => { setManualOpen(false); load(); }} />}
      {report && <DaysTable days={report.days} showEmployee />}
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
