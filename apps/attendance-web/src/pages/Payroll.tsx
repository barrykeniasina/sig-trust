import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Upload } from 'lucide-react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { localToday } from '../types';

interface Run {
  id: number;
  label: string;
  period_from: string;
  period_to: string;
  file_name: string | null;
  lines: number;
  uploaded_by: string | null;
  uploaded_at: string;
}
interface Stats {
  scheduled_days: number;
  leave_days: number;
  expected_days: number;
  attended_days: number;
  rate: number | null;
}
interface Line {
  id: number;
  line_no: number;
  employee_number: string;
  name: string | null;
  unit: string | null;
  employee: { employee_id: string; display_name: string; status: string; unit: string | null } | null;
  stats: Stats | null;
  findings: string[];
  review: { status: 'explained' | 'investigate'; note: string; by: string | null; at: string | null } | null;
}
interface Missing {
  employee_id: string;
  display_name: string;
  unit: string | null;
  source: string | null;
  enrolled: boolean;
  stats: Stats;
}
interface Result {
  run: Run;
  lines: Line[];
  not_on_payroll: Missing[];
  summary: Record<string, number>;
  low_attendance_below: number;
}

/** What each finding means; most serious first. */
const FINDINGS: { key: string; label: string; help: string; tone: 'danger' | 'warn' | 'info' }[] = [
  { key: 'not_in_records', label: 'Not in staff records', help: 'Paid, but no staff record has this number.', tone: 'danger' },
  { key: 'other_organisation', label: 'Other organisation', help: 'The staff record belongs to another ministry or division: their HR checks this person.', tone: 'warn' },
  { key: 'inactive', label: 'Inactive record', help: 'Paid, but the staff record is not active.', tone: 'danger' },
  { key: 'duplicate', label: 'Paid twice', help: 'The same number appears more than once on the list.', tone: 'danger' },
  { key: 'no_attendance', label: 'No attendance', help: 'Expected at work, not on leave, and never clocked in during the period.', tone: 'warn' },
  { key: 'low_attendance', label: 'Low attendance', help: 'Clocked in on less than half of the expected days.', tone: 'warn' },
  { key: 'name_differs', label: 'Name differs', help: 'The name on the payroll does not match the staff record.', tone: 'warn' },
  { key: 'not_enrolled', label: 'Not enrolled', help: 'No card, no wallet credential and never clocked in: attendance cannot confirm this person yet.', tone: 'info' },
];
const FINDING = Object.fromEntries(FINDINGS.map((f) => [f.key, f]));

export default function Payroll() {
  const { may } = useAuth();
  const [runs, setRuns] = useState<Run[]>([]);
  const [selected, setSelected] = useState<number | null>(null);
  const [result, setResult] = useState<Result | null>(null);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const loadRuns = useCallback(async () => {
    try {
      const list = (await api<{ runs: Run[] }>('/payroll/runs')).runs;
      setRuns(list);
      setSelected((s) => s ?? list[0]?.id ?? null);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);
  const loadResult = useCallback(async (id: number | null) => {
    if (!id) return setResult(null);
    try {
      setResult(await api<Result>(`/payroll/runs/${id}`));
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  useEffect(() => {
    loadRuns();
  }, [loadRuns]);
  useEffect(() => {
    loadResult(selected);
  }, [selected, loadResult]);

  async function remove(run: Run) {
    if (!window.confirm(`Remove the payroll list "${run.label}" and its results? (It can be restored from Deleted items.)`)) return;
    try {
      await api(`/payroll/runs/${run.id}`, { method: 'DELETE' });
      setSelected(null);
      setResult(null);
      setDone(`${run.label} removed.`);
      loadRuns();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <>
      <h1>Payroll headcount check</h1>
      <p className="muted">
        Compare the people paid in a pay period with the staff records and with attendance. Findings are leads to check, not conclusions: people
        on field work, on leave recorded elsewhere or not yet enrolled can be paid correctly without clocking in. Only the employee number, name and
        unit are kept from the file; pay and bank columns are ignored.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      <div className="toolbar">
        <label>
          Payroll list
          <select value={selected ?? ''} onChange={(e) => setSelected(e.target.value ? Number(e.target.value) : null)}>
            {runs.length === 0 && <option value="">None uploaded yet</option>}
            {runs.map((r) => (
              <option key={r.id} value={r.id}>
                {r.label} ({r.period_from} to {r.period_to})
              </option>
            ))}
          </select>
        </label>
        {may('payroll_check', 'create') && !uploading && (
          <button type="button" className="primary" onClick={() => setUploading(true)}>
            <Upload size={15} aria-hidden /> Upload payroll list
          </button>
        )}
        {result && (
          <a className="button secondary" href={`/attendance/api/v1/payroll/runs/${result.run.id}/findings.csv`}>
            Export findings (CSV)
          </a>
        )}
        {result && may('payroll_check', 'delete') && (
          <button type="button" className="danger" onClick={() => remove(result.run)}>
            Remove this list
          </button>
        )}
      </div>

      {uploading && (
        <UploadForm
          onCancel={() => setUploading(false)}
          onUploaded={(id, message) => {
            setUploading(false);
            setDone(message);
            setSelected(id);
            loadRuns();
          }}
        />
      )}

      {result && <RunResult result={result} canReview={may('payroll_check', 'update')} onChanged={() => loadResult(result.run.id)} onError={setError} />}
    </>
  );
}

function UploadForm({ onCancel, onUploaded }: { onCancel: () => void; onUploaded: (id: number, message: string) => void }) {
  const [form, setForm] = useState({ label: '', period_from: localToday(-13), period_to: localToday() });
  const [file, setFile] = useState<File | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!file) return;
    setError('');
    setBusy(true);
    try {
      const csv = await file.text();
      const result = await api<{ id: number; lines: number; ignored_columns: string[] }>('/payroll/runs', {
        method: 'POST',
        body: { ...form, file_name: file.name, csv },
      });
      onUploaded(
        result.id,
        `${result.lines} payroll line(s) checked.` + (result.ignored_columns.length ? ` Not used or stored: ${result.ignored_columns.join(', ')}.` : ''),
      );
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="card form-grid photo-panel" onSubmit={submit}>
      <h2>Upload a payroll list</h2>
      <Notice kind="error">{error}</Notice>
      <label>
        Name
        <input value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} required maxLength={100} placeholder="e.g. Fortnight 25, 2026" />
      </label>
      <label>
        Pay period from
        <input type="date" value={form.period_from} onChange={(e) => setForm({ ...form, period_from: e.target.value })} required />
      </label>
      <label>
        to
        <input type="date" value={form.period_to} min={form.period_from} max={localToday()} onChange={(e) => setForm({ ...form, period_to: e.target.value })} required />
      </label>
      <label className="wide">
        CSV file
        <input type="file" accept=".csv,text/csv" onChange={(e) => setFile(e.target.files?.[0] ?? null)} required />
        <small className="hint">
          Needs a column with the employee number (e.g. "Employee number", "Emp No", "Staff ID"). A name column ("Name", "Full name") and a unit
          column ("Department", "Cost centre") are used if present. Other columns are ignored and not stored.
        </small>
      </label>
      <div className="wide actions">
        <button type="submit" className="primary" disabled={busy || !file}>
          {busy ? 'Checking…' : 'Upload and check'}
        </button>
        <button type="button" className="secondary" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}

function RunResult({ result, canReview, onChanged, onError }: { result: Result; canReview: boolean; onChanged: () => void; onError: (m: string) => void }) {
  const [filter, setFilter] = useState<string>('open');
  const [find, setFind] = useState('');
  const [reviewing, setReviewing] = useState<Line | null>(null);
  const s = result.summary;

  const lines = useMemo(() => {
    const q = find.trim().toLowerCase();
    return result.lines.filter((l) => {
      if (q && !`${l.employee_number} ${l.name ?? ''} ${l.employee?.display_name ?? ''}`.toLowerCase().includes(q)) return false;
      if (filter === 'open') return l.findings.length > 0 && !l.review;
      if (filter === 'findings') return l.findings.length > 0;
      if (filter === 'reviewed') return !!l.review;
      if (filter === 'clear') return l.findings.length === 0;
      if (filter === 'all') return true;
      return l.findings.includes(filter);
    });
  }, [result.lines, filter, find]);

  return (
    <>
      <div className="tiles">
        <Tile label="On the payroll" value={s.lines} sub={`${s.matched} matched to staff records`} />
        <Tile label="Clear" value={s.clear} sub="nothing found" onClick={() => setFilter('clear')} />
        <Tile label="To check" value={s.open} sub="findings without an outcome" tone="warn" onClick={() => setFilter('open')} />
        {FINDINGS.filter((f) => s[f.key]).map((f) => (
          <Tile key={f.key} label={f.label} value={s[f.key]} tone={f.tone} sub={f.help} onClick={() => setFilter(f.key)} />
        ))}
        <Tile label="Not on the payroll" value={s.not_on_payroll} sub="active staff records with no payroll line" tone="info" onClick={() => setFilter('missing')} />
      </div>

      {reviewing && (
        <ReviewForm
          runId={result.run.id}
          line={reviewing}
          onCancel={() => setReviewing(null)}
          onSaved={() => {
            setReviewing(null);
            onChanged();
          }}
          onError={onError}
        />
      )}

      <section className="card">
        <h2>
          {result.run.label}
          <small className="muted">
            {result.run.period_from} to {result.run.period_to} · uploaded by {result.run.uploaded_by} on {result.run.uploaded_at}
          </small>
        </h2>
        <div className="toolbar">
          <label>
            Show
            <select value={filter} onChange={(e) => setFilter(e.target.value)}>
              <option value="open">Findings to check</option>
              <option value="findings">All findings</option>
              <option value="reviewed">With an outcome</option>
              {FINDINGS.map((f) => (
                <option key={f.key} value={f.key}>
                  {f.label}
                </option>
              ))}
              <option value="clear">Clear</option>
              <option value="all">Every line</option>
              <option value="missing">Not on the payroll</option>
            </select>
          </label>
          <label>
            Find
            <input value={find} onChange={(e) => setFind(e.target.value)} placeholder="Number or name" />
          </label>
        </div>

        {filter === 'missing' ? (
          <MissingTable people={result.not_on_payroll} find={find} />
        ) : lines.length === 0 ? (
          <p className="empty">Nothing to show.</p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th scope="col">Line</th>
                  <th scope="col">On the payroll</th>
                  <th scope="col">Staff record</th>
                  <th scope="col">Attendance</th>
                  <th scope="col">Findings</th>
                  <th scope="col">Outcome</th>
                </tr>
              </thead>
              <tbody>
                {lines.map((l) => (
                  <tr key={l.id}>
                    <td>{l.line_no}</td>
                    <td>
                      {l.name ?? '—'}
                      <br />
                      <small>
                        {l.employee_number}
                        {l.unit ? ` · ${l.unit}` : ''}
                      </small>
                    </td>
                    <td>
                      {l.employee ? (
                        <>
                          {l.employee.display_name}
                          <br />
                          <small>
                            {l.employee.unit ?? 'No unit'} · {l.employee.status}
                          </small>
                        </>
                      ) : (
                        <span className="muted">None</span>
                      )}
                    </td>
                    <td>{l.stats ? <Attendance stats={l.stats} /> : '—'}</td>
                    <td>
                      {l.findings.length === 0 && <span className="status status-approved">Clear</span>}
                      {l.findings.map((f) => (
                        <span key={f} className={`flag finding-${FINDING[f]?.tone ?? 'info'}`} title={FINDING[f]?.help}>
                          {FINDING[f]?.label ?? f}
                        </span>
                      ))}
                    </td>
                    <td className="reason">
                      {l.review && (
                        <small>
                          <span className={`status status-${l.review.status === 'explained' ? 'approved' : 'pending'}`}>
                            {l.review.status === 'explained' ? 'Explained' : 'Investigate'}
                          </span>{' '}
                          {l.review.note}
                          <br />
                          <span className="muted">
                            {l.review.by} · {l.review.at}
                          </span>
                        </small>
                      )}
                      {canReview && l.findings.length > 0 && (
                        <>
                          {l.review && <br />}
                          <button type="button" className="link" onClick={() => setReviewing(l)}>
                            {l.review ? 'Change' : 'Record outcome'}
                          </button>
                        </>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  );
}

function Attendance({ stats }: { stats: Stats }) {
  return (
    <small>
      <strong>{stats.attended_days}</strong> of {stats.expected_days} expected day{stats.expected_days === 1 ? '' : 's'}
      {stats.leave_days ? (
        <>
          <br />
          {stats.leave_days} on leave
        </>
      ) : null}
    </small>
  );
}

function MissingTable({ people, find }: { people: Missing[]; find: string }) {
  const q = find.trim().toLowerCase();
  const shown = people.filter((p) => !q || `${p.employee_id} ${p.display_name}`.toLowerCase().includes(q));
  if (shown.length === 0) return <p className="empty">Every active staff record is on this payroll list.</p>;
  return (
    <>
      <p className="hint">Active staff records with no line on this payroll list: new starters not yet paid, people paid elsewhere, or records to close.</p>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Staff record</th>
              <th scope="col">Unit</th>
              <th scope="col">Source</th>
              <th scope="col">Attendance</th>
            </tr>
          </thead>
          <tbody>
            {shown.map((p) => (
              <tr key={p.employee_id}>
                <td>
                  {p.display_name}
                  <br />
                  <small>{p.employee_id}</small>
                </td>
                <td>{p.unit ?? '—'}</td>
                <td>{p.source ?? '—'}</td>
                <td>{p.enrolled ? <Attendance stats={p.stats} /> : <span className="muted">Not enrolled</span>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </>
  );
}

function ReviewForm({ runId, line, onCancel, onSaved, onError }: { runId: number; line: Line; onCancel: () => void; onSaved: () => void; onError: (m: string) => void }) {
  const [status, setStatus] = useState<'explained' | 'investigate' | 'clear'>(line.review?.status ?? 'explained');
  const [note, setNote] = useState(line.review?.note ?? '');

  async function submit(event: FormEvent) {
    event.preventDefault();
    try {
      await api(`/payroll/runs/${runId}/reviews`, { method: 'POST', body: { line_id: line.id, status, note: status === 'clear' ? null : note } });
      onSaved();
    } catch (e) {
      onError(describeError(e));
    }
  }

  return (
    <form className="card form-grid photo-panel" onSubmit={submit}>
      <h2>
        Line {line.line_no}: {line.name ?? line.employee_number}
      </h2>
      <p className="wide muted">{line.findings.map((f) => FINDING[f]?.help ?? f).join(' ')}</p>
      <label>
        Outcome
        <select value={status} onChange={(e) => setStatus(e.target.value as typeof status)}>
          <option value="explained">Explained: no problem</option>
          <option value="investigate">Refer for investigation</option>
          {line.review && <option value="clear">Remove the outcome</option>}
        </select>
      </label>
      {status !== 'clear' && (
        <label className="wide">
          Note
          <input value={note} onChange={(e) => setNote(e.target.value)} minLength={3} maxLength={1000} required placeholder="e.g. On field work in Western Province (memo 12/2026)" />
        </label>
      )}
      <div className="wide actions">
        <button type="submit" className="primary">
          Save
        </button>
        <button type="button" className="secondary" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}

function Tile({ label, value, sub, tone, onClick }: { label: string; value: number; sub?: string; tone?: 'danger' | 'warn' | 'info'; onClick?: () => void }) {
  const body = (
    <>
      <span>{label}</span>
      <strong>{value}</strong>
      {sub && <small className="muted">{sub}</small>}
    </>
  );
  return onClick ? (
    <button type="button" className={`tile tile-button${tone ? ` tile-${tone}` : ''}`} onClick={onClick}>
      {body}
    </button>
  ) : (
    <div className={`tile${tone ? ` tile-${tone}` : ''}`}>{body}</div>
  );
}
