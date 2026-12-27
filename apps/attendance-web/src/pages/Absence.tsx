import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ArrowLeft } from 'lucide-react';
import { routeAccess } from '../navigation';
import { absenceDocumentUrl, api, describeError, upload } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { DOCUMENT_TYPES, kilobytes, shrinkImage } from '../images';
import { localToday, type Reference } from '../types';

type Kind = 'absence' | 'late';

interface AbsenceReason {
  id: number;
  kind: Kind;
  employee_id: string;
  employee_name: string | null;
  department: string | null;
  start_date: string;
  end_date: string;
  days: number;
  reason: string;
  reason_label: string;
  note: string | null;
  status: 'pending' | 'accepted' | 'rejected' | 'withdrawn';
  submitted_by: string | null;
  submitted_by_self: boolean;
  created_at: string;
  decided_by: string | null;
  decided_at: string | null;
  decision_note: string | null;
  documents: { id: number; name: string; bytes: number; width: number; height: number }[];
  can_decide: boolean;
  can_edit: boolean;
}

interface ReasonCode {
  code: string;
  label: string;
  needs_document: boolean;
}

interface Limits {
  max_days: number;
  max_age_days: number;
  max_documents: number;
  max_side: number;
}

const STATUS: Record<AbsenceReason['status'], string> = {
  pending: 'Waiting for decision',
  accepted: 'Accepted',
  rejected: 'Not accepted',
  withdrawn: 'Withdrawn',
};

/** Shrinks the chosen PNG/JPG files in the browser; refuses anything else. */
async function shrinkAll(files: FileList | null, maxSide: number): Promise<File[]> {
  const out: File[] = [];
  for (const file of Array.from(files ?? [])) out.push(await shrinkImage(file, maxSide));
  return out;
}

export default function Absence() {
  const { user, may } = useAuth();
  const [params] = useSearchParams();
  const mine = params.has('mine');
  // One reason, opened from My Approvals.
  const target = Number(params.get('request')) || 0;
  const reviewer = may('absence');
  const [status, setStatus] = useState(!mine && reviewer ? 'pending' : 'all');
  const [items, setItems] = useState<AbsenceReason[]>([]);
  const [kinds, setKinds] = useState<ReasonCode[]>([]);
  const [lateKinds, setLateKinds] = useState<ReasonCode[]>([]);
  const [kindFilter, setKindFilter] = useState('all');
  const [limits, setLimits] = useState<Limits>({ max_days: 31, max_age_days: 365, max_documents: 5, max_side: 1600 });
  const [ref, setRef] = useState<Reference | null>(null);
  const [formOpen, setFormOpen] = useState(params.has('from'));
  const [viewing, setViewing] = useState<{ reason: AbsenceReason; documentId: number } | null>(null);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const load = useCallback(async () => {
    try {
      const result = await api<{ reasons: AbsenceReason[]; kinds: ReasonCode[]; late_kinds: ReasonCode[]; limits: Limits }>(
        `/absence-reasons?mine=${mine ? 1 : 0}&status=${target ? 'all' : status}&kind=${target ? 'all' : kindFilter}${target ? '&request=' + target : ''}`,
      );
      setItems(result.reasons);
      setKinds(result.kinds);
      setLateKinds(result.late_kinds);
      setLimits(result.limits);
    } catch (e) {
      setError(describeError(e));
    }
  }, [status, kindFilter, mine, target]);

  useEffect(() => {
    load();
  }, [load]);
  useEffect(() => {
    if (may('absence', 'create')) api<Reference>('/reference').then(setRef).catch(() => undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function act(reason: AbsenceReason, action: 'accept' | 'reject' | 'withdraw') {
    setError('');
    setMessage('');
    try {
      if (action === 'withdraw') {
        if (!window.confirm(`Withdraw the reason for ${reason.employee_name} (${reason.start_date}${reason.end_date !== reason.start_date ? ` to ${reason.end_date}` : ''})?`)) return;
        await api(`/absence-reasons/${reason.id}/withdraw`, { method: 'POST' });
        setMessage('Withdrawn.');
      } else {
        let note: string | null = null;
        if (action === 'reject') {
          note = window.prompt('Why is the reason not accepted? (shown to the officer)');
          if (!note) return;
        }
        await api(`/absence-reasons/${reason.id}/decision`, { method: 'POST', body: { decision: action, note } });
        setMessage(
          action === 'accept'
            ? reason.kind === 'late'
              ? 'Accepted. The day shows as late with an accepted reason.'
              : 'Accepted. These days now show as explained absence.'
            : 'Not accepted. The days stay unexplained.',
        );
      }
      setViewing(null);
      window.dispatchEvent(new Event('approvals-changed'));
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function addDocuments(reason: AbsenceReason, files: FileList | null) {
    setError('');
    setMessage('');
    try {
      const shrunk = await shrinkAll(files, limits.max_side);
      if (!shrunk.length) return;
      const form = new FormData();
      shrunk.forEach((f) => form.append('documents[]', f));
      await upload(`/absence-reasons/${reason.id}/documents`, form);
      setMessage(`${shrunk.length} document${shrunk.length > 1 ? 's' : ''} added.`);
      load();
    } catch (e) {
      setError(e instanceof Error && !('status' in e) ? e.message : describeError(e));
    }
  }

  const canGiveOwn = may('self_service', 'create') && !!user.employee_id;

  return (
    <>
      <h1>{reviewer ? 'Absence and lateness reasons' : 'My absence and lateness reasons'}</h1>
      <p className="hint">
        Why someone was away on working days with no clock-in (sick, with or without a doctor&apos;s report, a medical appointment, a family
        emergency and so on), or why they arrived late on a day flagged Late. Late arrivals with an accepted reason no longer need review. {reviewer ? 'A supervisor or HR officer accepts or rejects each one, never their own or one they recorded.' : 'Your supervisor or HR accepts it.'}{' '}
        Accepted reasons show those days as &quot;Explained absence&quot; in reports. Planned time away is leave, not an absence reason.
      </p>
      {mine && <p>Showing my requests · <Link to="/absence">All reasons</Link></p>}
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{message}</Notice>
      {!!target && <p className="actions">AR-{target} {routeAccess['/my-approvals'](user) && <Link className="button small" to="/my-approvals"><ArrowLeft size={14} aria-hidden />My Approvals</Link>} <Link className="button small" to="/absence">All reasons</Link></p>}
      {!target && <div className="toolbar">
        <label>
          Type
          <select value={kindFilter} onChange={(e) => setKindFilter(e.target.value)}>
            <option value="all">Absence and lateness</option>
            <option value="absence">Absence</option>
            <option value="late">Lateness</option>
          </select>
        </label>
        <label>
          Show
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="pending">Waiting for decision</option>
            <option value="accepted">Accepted</option>
            <option value="rejected">Not accepted</option>
            <option value="withdrawn">Withdrawn</option>
            <option value="all">All</option>
          </select>
        </label>
        {(canGiveOwn || may('absence', 'create')) && (
          <button className="primary" onClick={() => setFormOpen((v) => !v)}>
            {formOpen ? 'Close form' : 'Give a reason'}
          </button>
        )}
      </div>}
      {formOpen && (
        <AbsenceForm
          kinds={kinds}
          lateKinds={lateKinds}
          limits={limits}
          reference={ref}
          canGiveOwn={canGiveOwn}
          initial={{ kind: params.get('kind') === 'late' ? 'late' : 'absence', employee_id: params.get('employee_id') ?? '', from: params.get('from') ?? '', to: params.get('to') ?? params.get('from') ?? '' }}
          onDone={(text) => {
            setFormOpen(false);
            setMessage(text);
            setStatus(reviewer ? 'pending' : 'all');
            load();
          }}
        />
      )}
      {viewing && (
        <div className="card doc-viewer">
          <h2>
            {viewing.reason.employee_name}: {viewing.reason.reason_label}, {viewing.reason.start_date}
            {viewing.reason.end_date !== viewing.reason.start_date ? ` to ${viewing.reason.end_date}` : ''}
          </h2>
          <div className="doc-list">
            {viewing.reason.documents.map((d, i) => (
              <button key={d.id} className={`small ${d.id === viewing.documentId ? 'primary' : 'secondary'}`} onClick={() => setViewing({ ...viewing, documentId: d.id })}>
                Page {i + 1}
              </button>
            ))}
            <button className="small secondary" onClick={() => setViewing(null)}>
              Close
            </button>
          </div>
          <p>
            <img src={absenceDocumentUrl(viewing.reason.id, viewing.documentId)} alt={`Document for absence ${viewing.reason.id}`} />
          </p>
          {viewing.reason.can_decide && (
            <div className="actions">
              <button className="primary small" onClick={() => act(viewing.reason, 'accept')}>
                Accept
              </button>
              <button className="danger small" onClick={() => act(viewing.reason, 'reject')}>
                Do not accept
              </button>
            </div>
          )}
        </div>
      )}
      {items.length === 0 ? (
        <p className="empty">{target ? 'This reason is not available.' : 'No absence reasons.'}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th scope="col">Officer</th>
                <th scope="col">Days</th>
                <th scope="col">Reason</th>
                <th scope="col">Documents</th>
                <th scope="col">Status</th>
                <th scope="col">Action</th>
              </tr>
            </thead>
            <tbody>
              {items.map((r) => (
                <tr key={r.id}>
                  <td>
                    {r.employee_name}
                    <br />
                    <small>
                      {r.employee_id}
                      {r.department ? ` · ${r.department}` : ''}
                    </small>
                  </td>
                  <td>
                    {r.start_date}
                    {r.end_date !== r.start_date && <> to {r.end_date}</>}
                    <br />
                    <small>
                      {r.days} day{r.days > 1 ? 's' : ''}
                    </small>
                  </td>
                  <td className="reason">
                    <span className={`flag ${r.kind === 'late' ? 'flag-late' : 'flag-manual_or_corrected'}`}>{r.kind === 'late' ? 'Late' : 'Absent'}</span>{' '}
                    <strong>{r.reason_label}</strong>
                    {r.note && <div>{r.note}</div>}
                    <small className="muted">
                      Given {r.created_at}
                      {r.submitted_by && !r.submitted_by_self ? ` by ${r.submitted_by}` : ''}
                    </small>
                  </td>
                  <td>
                    {r.documents.length === 0 && <small className="muted">None</small>}
                    {r.documents.map((d, i) => (
                      <div key={d.id}>
                        <button className="link small" onClick={() => setViewing({ reason: r, documentId: d.id })}>
                          Page {i + 1}
                        </button>{' '}
                        <small className="muted">{kilobytes(d.bytes)}</small>
                      </div>
                    ))}
                    {r.can_edit && r.documents.length < limits.max_documents && (
                      <label className="small-upload">
                        <small>Add a page</small>
                        <input type="file" accept={DOCUMENT_TYPES.join(',')} multiple onChange={(e) => { addDocuments(r, e.target.files); e.target.value = ''; }} />
                      </label>
                    )}
                  </td>
                  <td>
                    <span className={`status status-${r.status}`}>{STATUS[r.status]}</span>
                    {r.decided_by && r.status !== 'pending' && (
                      <div>
                        <small>by {r.decided_by}</small>
                      </div>
                    )}
                    {r.decision_note && (
                      <div>
                        <small>{r.decision_note}</small>
                      </div>
                    )}
                  </td>
                  <td>
                    <div className="actions">
                      {r.can_decide && (
                        <>
                          <button className="primary small" onClick={() => act(r, 'accept')}>
                            Accept
                          </button>
                          <button className="danger small" onClick={() => act(r, 'reject')}>
                            Do not accept
                          </button>
                        </>
                      )}
                      {r.can_edit && (
                        <button className="secondary small" onClick={() => act(r, 'withdraw')}>
                          Withdraw
                        </button>
                      )}
                      {!r.can_decide && !r.can_edit && '—'}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

function AbsenceForm({
  kinds,
  lateKinds,
  limits,
  reference,
  canGiveOwn,
  initial,
  onDone,
}: {
  kinds: ReasonCode[];
  lateKinds: ReasonCode[];
  limits: Limits;
  reference: Reference | null;
  canGiveOwn: boolean;
  initial: { kind: Kind; employee_id: string; from: string; to: string };
  onDone: (message: string) => void;
}) {
  const { user, may } = useAuth();
  const forOthers = may('absence', 'create');
  const [kind, setKind] = useState<Kind>(initial.kind);
  const [form, setForm] = useState({
    employee_id: initial.employee_id || (canGiveOwn ? user.employee_id ?? '' : ''),
    start_date: initial.from,
    end_date: initial.to,
    reason: initial.kind === 'late' ? 'transport_weather' : 'sick_certificate',
    note: '',
  });
  const [files, setFiles] = useState<File[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  const late = kind === 'late';
  const codes = late ? lateKinds : kinds;
  const chosen = codes.find((k) => k.code === form.reason);
  const switchKind = (next: Kind) => {
    setKind(next);
    setForm((f) => ({ ...f, reason: next === 'late' ? 'transport_weather' : 'sick_certificate', end_date: next === 'late' ? f.start_date : f.end_date }));
  };
  const today = localToday();

  async function choose(list: FileList | null) {
    setError('');
    try {
      const shrunk = await shrinkAll(list, limits.max_side);
      setFiles((current) => [...current, ...shrunk].slice(0, limits.max_documents));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'The image could not be read.');
    }
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    if (chosen?.needs_document && files.length === 0) {
      setError("Attach a photo or scan of the doctor's report.");
      return;
    }
    setBusy(true);
    try {
      const body = new FormData();
      body.append('kind', kind);
      Object.entries({ ...form, end_date: late ? form.start_date : form.end_date }).forEach(([k, v]) => body.append(k, v));
      files.forEach((f) => body.append('documents[]', f));
      await upload('/absence-reasons', body);
      onDone(form.employee_id === user.employee_id ? 'Reason sent. Your supervisor or HR will review it.' : 'Reason recorded. Another supervisor or HR officer accepts it.');
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  const people = (reference?.employees ?? []).filter((e) => e.employee_id !== user.employee_id);

  return (
    <form className="card form-grid" onSubmit={submit}>
      <h2>{late ? 'Give a reason for arriving late' : 'Give a reason for an absence'}</h2>
      <Notice kind="error">{error}</Notice>
      <label>
        Type
        <select value={kind} onChange={(e) => switchKind(e.target.value as Kind)}>
          <option value="absence">Absent (no clock-in)</option>
          <option value="late">Arrived late</option>
        </select>
      </label>
      {forOthers ? (
        <label>
          Officer
          <select value={form.employee_id} onChange={set('employee_id')} required>
            <option value="">Choose…</option>
            {canGiveOwn && <option value={user.employee_id ?? ''}>Myself ({user.display_name})</option>}
            {people.map((e) => (
              <option key={e.employee_id} value={e.employee_id}>
                {e.display_name} ({e.employee_id})
              </option>
            ))}
          </select>
        </label>
      ) : (
        <label>
          Officer
          <input value={user.display_name} disabled />
        </label>
      )}
      {late ? (
        <label>
          Day of the late arrival
          <input type="date" value={form.start_date} max={today} onChange={set('start_date')} required />
        </label>
      ) : (
        <>
          <label>
            First day absent
            <input type="date" value={form.start_date} max={form.end_date || today} onChange={set('start_date')} required />
          </label>
          <label>
            Last day absent
            <input type="date" value={form.end_date} min={form.start_date} max={today} onChange={set('end_date')} required />
          </label>
        </>
      )}
      <label>
        Reason
        <select value={form.reason} onChange={set('reason')}>
          {codes.map((k) => (
            <option key={k.code} value={k.code}>
              {k.label}
            </option>
          ))}
        </select>
      </label>
      <label className="wide">
        Note (optional)
        <textarea value={form.note} onChange={set('note')} maxLength={1000} placeholder={late ? 'For example: the boat was delayed, arrived 09:20.' : 'For example: clinic name, or when the report will be handed in.'} />
      </label>
      <label className="wide">
        {chosen?.needs_document ? "Doctor's report (required)" : 'Documents (optional)'}: photos or scans, PNG or JPG only, up to {limits.max_documents} pages
        <input type="file" accept={DOCUMENT_TYPES.join(',')} multiple onChange={(e) => { choose(e.target.files); e.target.value = ''; }} />
      </label>
      {files.length > 0 && (
        <div className="wide doc-list">
          {files.map((f, i) => (
            <span key={i} className="badge">
              Page {i + 1}: {kilobytes(f.size)}
              <button type="button" className="link small" aria-label={`Remove page ${i + 1}`} onClick={() => setFiles(files.filter((_, j) => j !== i))}>
                ✕
              </button>
            </span>
          ))}
        </div>
      )}
      <p className="hint wide">
        Images are shrunk to at most {limits.max_side} pixels before they are sent, and stored encrypted. Only the officer, their supervisors and HR
        can open them. {late ? 'A lateness reason is for one day with a late arrival on record' : `One reason covers at most ${limits.max_days} days`}, within the last {limits.max_age_days} days.
      </p>
      <div className="wide">
        <button type="submit" className="primary" disabled={busy}>
          {busy ? 'Sending…' : 'Send'}
        </button>
      </div>
    </form>
  );
}
