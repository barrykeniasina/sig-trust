import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api, ApiError, csvUrl, dailyPdfUrl, describeError } from '../api';
import { useAuth } from '../auth';
import DaysTable from '../components/DaysTable';
import Notice from '../components/Notice';
import UnitOptions from '../components/UnitOptions';
import { chain } from '../units';
import { hours, localToday, type DaySummary, type ReconciliationEntry, type ReportActivity, type Reference } from '../types';

interface Report {
  calendar: boolean;
  days: DaySummary[];
  totals: Record<string, number>;
}

/** Rows drawn on the page. A whole year for a ministry is far more: the CSV has them all. */
const SHOWN = 1000;

export default function Reports() {
  const { user, may } = useAuth();
  const [ref, setRef] = useState<Reference | null>(null);
  const [search] = useSearchParams();
  const [filters, setFilters] = useState({ from: search.get('from') ?? localToday(-6), to: search.get('to') ?? localToday(),
    department_id: search.get('department_id') ?? '', site_id: '', employee_id: search.get('employee_id') ?? '', outlook: '', reconciliation: '' });
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [reviewing, setReviewing] = useState(false);
  const [notice, setNotice] = useState('');
  const sequence = useRef(0);
  const [manualOpen, setManualOpen] = useState(false);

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

  async function noticeAction(day: DaySummary, entry: ReconciliationEntry, action: 'clarify' | 'reviewed') {
    let body: Record<string, unknown> = {};
    if (action === 'clarify') {
      const note = window.prompt(`Ask ${day.display_name} to explain the Outlook absence ${entry.dates}. They are notified once and can apply, link a request or explain. Your note is shown only to them and reviewers:`);
      if (note === null) return;
      if (note.trim().length < 3) { setError('Write a short note (at least 3 characters).'); return; }
      body = { note: note.trim() };
    } else if (!window.confirm(`Mark the Outlook change for ${day.display_name} (${entry.dates}) as reviewed? Approved leave and requests stay as they are.`)) return;
    const current = sequence.current;
    setReviewing(true);
    setNotice('');
    try {
      await api('/people/' + encodeURIComponent(day.employee_id) + '/outlook-notices/' + entry.notice_id + '/' + action, { method: 'POST', body });
      if (sequence.current === current) {
        setNotice(action === 'clarify' ? `Clarification requested from ${day.display_name}.` : 'Change marked as reviewed.');
        await load();
      }
    } catch (e) {
      if (sequence.current === current) { await load(); setError(describeError(e)); }
    } finally { setReviewing(false); }
  }

  // Officers of the chosen department and everything below it.
  const units = new Map(ref?.departments.map((d) => [d.id, d]));
  const officersIn = (department: string) => (ref?.employees ?? []).filter((e) => !department || chain(e.department_id, units).has(Number(department)));
  const officers = officersIn(filters.department_id);
  const setDepartment = (department: string) => setFilters({ ...filters, department_id: department,
    // An officer from elsewhere would leave an empty report.
    employee_id: officersIn(department).some((e) => e.employee_id === filters.employee_id) ? filters.employee_id : '' });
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
            <select value={filters.department_id} onChange={(e) => setDepartment(e.target.value)}>
              <option value="">All</option>
              <UnitOptions units={ref?.departments ?? []} />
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
            <option value="">{ref && !officers.length ? 'No officers here' : 'All'}</option>
            {officers.map((e) => (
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
        {(report?.calendar || filters.reconciliation) && (
          <label>Reconciliation
            <select value={filters.reconciliation} onChange={set('reconciliation')}>
              <option value="">All attendance</option>
              <option value="unresolved">Unresolved (needs clarification)</option>
              <option value="pending">Request pending</option>
              <option value="approved">Approved leave or duty</option>
              <option value="explained">Explained by officer</option>
              <option value="conflicting">Conflicts and changes</option>
            </select>
          </label>
        )}
        <a className="button secondary" href={dailyPdfUrl(params)}>Export PDF</a>
        <a className="button secondary" href={csvUrl(params)}>
          Export CSV
        </a>
        <Link className="button secondary" to={'/summary' + (filters.department_id && user.scope !== 'team' ? '?department_id=' + filters.department_id : '')}>
          Summary report
        </Link>
        {canEnterManual && (
          <button className="secondary" onClick={() => setManualOpen((v) => !v)}>
            {manualOpen ? 'Close manual entry' : 'Manual entry'}
          </button>
        )}
      </div>
      <Notice kind="success">{notice}</Notice>
      {report?.calendar && <p className="hint">
        {report.days.length} {report.days.length === 1 ? 'officer-day' : 'officer-days'} shown. Out of office includes scheduled automatic replies. Expected return is an estimate based on the work schedule. Confirmation does not approve leave or change attendance or balances. Reconciliation shows whether a request or approved record covers each working day.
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
            <Tile label="Leave follow-up" value={report.days.filter(d => d.reconciliation?.some(e => e.group === 'unresolved' || e.group === 'conflicting')).length} />
          </>}
          <Tile label="Worked (paired)" value={hours(report.totals.worked_minutes)} />
        </div>
      )}
      {manualOpen && ref && <ManualEntry reference={ref} onDone={() => { setManualOpen(false); load(); }} />}
      {report && report.days.length > SHOWN && <Notice kind="info">
        Showing the first {SHOWN.toLocaleString()} of {report.days.length.toLocaleString()} officer-days. The totals above cover all of them.
        Use Export CSV for every row, or choose an officer or unit.</Notice>}
      {report && <DaysTable days={report.days.slice(0, SHOWN)} onReview={report.calendar ? review : undefined} onNotice={report.calendar ? noticeAction : undefined} reviewing={reviewing} showEmployee explainLink={may('absence', 'create')} />}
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
