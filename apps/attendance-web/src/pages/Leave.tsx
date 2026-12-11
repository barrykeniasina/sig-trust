import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import LeaveRequestsTable from '../components/LeaveRequestsTable';
import { daysText, localToday, treeOrder, type LeaveBalance, type LeaveRequest, type LeaveType, type Reference } from '../types';

type Tab = 'approvals' | 'balances' | 'records' | 'types';

/** Leave for supervisors (approvals) and HR (approvals, balances, direct records, leave types). */
export default function Leave() {
  const { may } = useAuth();
  const hrOrAdmin = may('leave_admin');
  const tabs: { id: Tab; label: string }[] = [
    { id: 'approvals', label: 'Approvals' },
    ...(hrOrAdmin
      ? ([
          { id: 'balances', label: 'Balances' },
          { id: 'records', label: 'Leave & duty records' },
          { id: 'types', label: 'Leave types' },
        ] as const)
      : []),
  ];
  const [tab, setTab] = useState<Tab>('approvals');

  return (
    <>
      <h1>Leave</h1>
      <nav className="tabs" aria-label="Leave sections">
        {tabs.map((t) => (
          <button key={t.id} type="button" className={`tab${tab === t.id ? ' is-active' : ''}`} aria-current={tab === t.id} onClick={() => setTab(t.id)}>
            {t.label}
          </button>
        ))}
      </nav>
      {tab === 'approvals' && <Approvals />}
      {tab === 'balances' && <Balances />}
      {tab === 'records' && <Records />}
      {tab === 'types' && <Types />}
    </>
  );
}

function Approvals() {
  const { user, may } = useAuth();
  const [status, setStatus] = useState('pending');
  const [year, setYear] = useState(Number(localToday().slice(0, 4)));
  const [requests, setRequests] = useState<LeaveRequest[]>([]);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      setRequests((await api<{ requests: LeaveRequest[] }>(`/leave-requests?status=${status}&year=${year}`)).requests);
    } catch (e) {
      setError(describeError(e));
    }
  }, [status, year]);

  useEffect(() => {
    load();
  }, [load]);

  async function decide(r: LeaveRequest, decision: 'approve' | 'reject') {
    setError('');
    setDone('');
    const note = notes[r.id]?.trim() ?? '';
    if (decision === 'reject' && !note) return setError('Write the reason for the rejection in the note box first.');
    try {
      const result = await api<{ status: string }>(`/leave-requests/${r.id}/decision`, { method: 'POST', body: { decision, note: note || null } });
      setDone(`${r.employee_name}: ${result.status === 'pending_hr' ? 'approved, now waiting for HR' : result.status}.`);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function cancel(r: LeaveRequest) {
    const note = window.prompt(`Cancel ${r.employee_name}'s ${r.type.name.toLowerCase()} (${r.start_date})? Reason:`);
    if (note === null) return;
    try {
      await api(`/leave-requests/${r.id}/cancel`, { method: 'POST', body: { note } });
      setDone('Request cancelled.');
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <>
      <p className="muted">
        {user.scope === 'team'
          ? 'Leave requests from your staff. After you approve, HR gives the final decision (except official duty and remote work).'
          : 'Requests waiting for a decision. HR may stand in for an absent supervisor; another HR officer then gives the HR decision.'}
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      <div className="toolbar">
        <label>
          Show
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="pending">Waiting for a decision</option>
            <option value="approved">Approved</option>
            <option value="rejected">Rejected</option>
            <option value="cancelled">Cancelled</option>
            <option value="all">All</option>
          </select>
        </label>
        {status !== 'pending' && (
          <label>
            Year
            <input type="number" value={year} min={2000} max={2100} onChange={(e) => setYear(Number(e.target.value))} />
          </label>
        )}
      </div>
      <LeaveRequestsTable
        requests={requests}
        showEmployee
        onCancel={may('leave_admin', 'delete') ? cancel : undefined}
        empty={status === 'pending' ? 'Nothing is waiting for a decision.' : 'No requests.'}
        actions={(r) =>
          r.step && (
            <div className="decision">
              <input
                value={notes[r.id] ?? ''}
                onChange={(e) => setNotes({ ...notes, [r.id]: e.target.value })}
                placeholder={r.step === 'hr' ? 'Note (HR)' : 'Note'}
                aria-label="Decision note"
                maxLength={1000}
              />
              <button type="button" className="small primary" onClick={() => decide(r, 'approve')}>
                Approve{r.step === 'supervisor' && user.scope !== 'team' ? ' (for supervisor)' : ''}
              </button>
              <button type="button" className="small danger" onClick={() => decide(r, 'reject')}>
                Reject
              </button>
            </div>
          )
        }
      />
    </>
  );
}

interface BalanceRow {
  employee_id: string;
  display_name: string;
  unit: string | null;
  balances: Record<string, LeaveBalance>;
}

function Balances() {
  const { may } = useAuth();
  const [year, setYear] = useState(Number(localToday().slice(0, 4)));
  const [unit, setUnit] = useState('');
  const [units, setUnits] = useState<Reference['departments']>([]);
  const [types, setTypes] = useState<LeaveType[]>([]);
  const [people, setPeople] = useState<BalanceRow[]>([]);
  const [filter, setFilter] = useState('');
  const [editing, setEditing] = useState<{ row: BalanceRow; type: LeaveType; entitled: string; adjusted: string; note: string } | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      const result = await api<{ types: LeaveType[]; people: BalanceRow[] }>(`/leave/balances?year=${year}${unit ? `&unit_id=${unit}` : ''}`);
      setTypes(result.types);
      setPeople(result.people);
    } catch (e) {
      setError(describeError(e));
    }
  }, [year, unit]);

  useEffect(() => {
    load();
  }, [load]);
  useEffect(() => {
    api<Reference>('/reference').then((r) => setUnits(r.departments)).catch(() => undefined);
  }, []);

  async function save(event: FormEvent) {
    event.preventDefault();
    if (!editing) return;
    setError('');
    try {
      await api('/leave/balances', {
        method: 'PUT',
        body: {
          employee_id: editing.row.employee_id,
          leave_type_id: editing.type.id,
          year,
          entitled_days: Number(editing.entitled),
          adjusted_days: Number(editing.adjusted),
          note: editing.note,
        },
      });
      setDone(`${editing.row.display_name}: ${editing.type.name} for ${year} saved.`);
      setEditing(null);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function carryOver() {
    if (!window.confirm(`Carry unused days from ${year - 1} into ${year}, up to each leave type's limit? Running it again recalculates.`)) return;
    try {
      const result = await api<{ balances: number }>('/leave/carry-over', { method: 'POST', body: { year } });
      setDone(`Carry-over into ${year} done: ${result.balances} balance(s) updated.`);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  const shown = people.filter((p) => !filter || `${p.display_name} ${p.employee_id}`.toLowerCase().includes(filter.toLowerCase()));
  const unset = types.filter((t) => t.default_days === 0);

  return (
    <>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      {unset.length > 0 && (
        <Notice kind="info">
          No yearly entitlement is set for {unset.map((t) => t.name.toLowerCase()).join(' and ')} yet. Set it under Leave types (from the General Orders), or per person
          here.
        </Notice>
      )}
      <div className="toolbar">
        <label>
          Year
          <input type="number" value={year} min={2000} max={2100} onChange={(e) => setYear(Number(e.target.value))} />
        </label>
        <label>
          Unit
          <select value={unit} onChange={(e) => setUnit(e.target.value)}>
            <option value="">All units</option>
            {treeOrder(units).map((u) => (
              <option key={u.id} value={u.id}>
                {'  '.repeat(u.depth)}
                {u.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          Find
          <input value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Name or number" />
        </label>
        {may('leave_admin', 'update') && (
          <button type="button" className="secondary" onClick={carryOver}>
            Carry over from {year - 1}
          </button>
        )}
      </div>

      {editing && (
        <form className="card form-grid photo-panel" onSubmit={save}>
          <h2>
            {editing.row.display_name} · {editing.type.name} {year}
          </h2>
          <label>
            Entitlement (days)
            <input type="number" step="0.5" min={0} max={365} value={editing.entitled} onChange={(e) => setEditing({ ...editing, entitled: e.target.value })} required />
          </label>
          <label>
            Adjustment (days, + or −)
            <input type="number" step="0.5" min={-365} max={365} value={editing.adjusted} onChange={(e) => setEditing({ ...editing, adjusted: e.target.value })} required />
          </label>
          <label className="wide">
            Reason for the change
            <input value={editing.note} onChange={(e) => setEditing({ ...editing, note: e.target.value })} minLength={3} maxLength={500} required placeholder="e.g. Pro rata: joined 1 July" />
          </label>
          <div className="wide actions">
            <button type="submit" className="primary">
              Save
            </button>
            <button type="button" className="secondary" onClick={() => setEditing(null)}>
              Cancel
            </button>
          </div>
        </form>
      )}

      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Officer</th>
              {types.map((t) => (
                <th key={t.id} scope="col">
                  {t.name}
                  <br />
                  <small>left / total</small>
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {shown.map((p) => (
              <tr key={p.employee_id}>
                <td>
                  {p.display_name}
                  <br />
                  <small>
                    {p.employee_id}
                    {p.unit ? ` · ${p.unit}` : ''}
                  </small>
                </td>
                {types.map((t) => {
                  const b = p.balances[String(t.id)];
                  if (!b) return <td key={t.id}>—</td>;
                  const total = b.entitled + b.carried_over + b.adjusted;
                  return (
                    <td key={t.id}>
                      <strong className={b.available < 0 ? 'text-danger' : undefined}>{daysText(b.available)}</strong> / {daysText(total)}
                      <br />
                      <small className="muted">
                        {daysText(b.taken)} taken{b.pending ? `, ${daysText(b.pending)} waiting` : ''}
                        {b.carried_over ? `, ${daysText(b.carried_over)} carried` : ''}
                      </small>
                      {may('leave_admin', 'update') && (
                        <>
                          {' '}
                          <button
                            type="button"
                            className="link"
                            onClick={() => setEditing({ row: p, type: t, entitled: String(b.entitled), adjusted: String(b.adjusted), note: b.note ?? '' })}
                          >
                            Change
                          </button>
                        </>
                      )}
                    </td>
                  );
                })}
              </tr>
            ))}
          </tbody>
        </table>
        {shown.length === 0 && <p className="empty">No active staff here.</p>}
      </div>
    </>
  );
}

interface LeaveRow {
  id: number;
  employee_id: string;
  employee_name: string | null;
  start_date: string;
  end_date: string;
  type: string;
  days: number | null;
  approval_reference: string;
  from_request: boolean;
  cancelled: boolean;
}

function Records() {
  const { may } = useAuth();
  const [year, setYear] = useState(Number(localToday().slice(0, 4)));
  const [rows, setRows] = useState<LeaveRow[]>([]);
  const [types, setTypes] = useState<LeaveType[]>([]);
  const [ref, setRef] = useState<Reference | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [form, setForm] = useState({ employee_id: '', leave_type_id: '', start_date: localToday(), end_date: localToday(), approval_reference: '' });

  const load = useCallback(async () => {
    try {
      const result = await api<{ leave: LeaveRow[]; types: LeaveType[] }>(`/leave?year=${year}`);
      setRows(result.leave);
      setTypes(result.types);
      setForm((f) => (f.leave_type_id || !result.types.length ? f : { ...f, leave_type_id: String(result.types[0].id) }));
    } catch (e) {
      setError(describeError(e));
    }
  }, [year]);

  useEffect(() => {
    load();
    api<Reference>('/reference').then(setRef).catch(() => undefined);
  }, [load]);

  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    setDone('');
    try {
      const result = await api<{ days: number }>('/leave', { method: 'POST', body: { ...form, leave_type_id: Number(form.leave_type_id) } });
      setDone(`Recorded: ${daysText(result.days)} working day(s).`);
      setForm({ ...form, approval_reference: '' });
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function cancel(r: LeaveRow) {
    if (!window.confirm(`Cancel ${r.employee_name}'s ${r.type.toLowerCase()} (${r.start_date} to ${r.end_date})?`)) return;
    try {
      await api(`/leave/${r.id}/cancel`, { method: 'POST' });
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  const employees = useMemo(() => ref?.employees.filter((e) => e.employment_status === 'active') ?? [], [ref]);

  return (
    <>
      <p className="muted">
        Every leave and duty record that reports use: approved requests, and leave HR records directly from a paper approval. Records are never deleted;
        cancelled ones are kept and marked.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      {may('leave_admin', 'create') && (
        <form className="card form-grid" onSubmit={submit}>
          <h2>Record approved leave or duty</h2>
          <label>
            Officer
            <select value={form.employee_id} onChange={set('employee_id')} required>
              <option value="">Choose…</option>
              {employees.map((e) => (
                <option key={e.employee_id} value={e.employee_id}>
                  {e.display_name} ({e.employee_id})
                </option>
              ))}
            </select>
          </label>
          <label>
            Kind
            <select value={form.leave_type_id} onChange={set('leave_type_id')}>
              {types.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            From
            <input type="date" value={form.start_date} onChange={set('start_date')} required />
          </label>
          <label>
            To
            <input type="date" value={form.end_date} min={form.start_date} onChange={set('end_date')} required />
          </label>
          <label>
            Approval reference
            <input value={form.approval_reference} onChange={set('approval_reference')} maxLength={100} required placeholder="e.g. memo number" />
          </label>
          <div className="wide">
            <button type="submit" className="primary">
              Record
            </button>
          </div>
        </form>
      )}
      <div className="toolbar">
        <label>
          Year
          <input type="number" value={year} min={2000} max={2100} onChange={(e) => setYear(Number(e.target.value))} />
        </label>
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Officer</th>
              <th scope="col">Kind</th>
              <th scope="col">From</th>
              <th scope="col">To</th>
              <th scope="col">Days</th>
              <th scope="col">Approval</th>
              <th scope="col" aria-label="Actions" />
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className={r.cancelled ? 'is-cancelled' : undefined}>
                <td>
                  {r.employee_name} <small>({r.employee_id})</small>
                </td>
                <td>
                  {r.type}
                  {r.cancelled && <span className="status status-cancelled ms-2">Cancelled</span>}
                </td>
                <td>{r.start_date}</td>
                <td>{r.end_date}</td>
                <td>{r.days === null ? '—' : daysText(r.days)}</td>
                <td>{r.approval_reference}</td>
                <td>
                  {may('leave_admin', 'delete') && !r.cancelled && !r.from_request && (
                    <button type="button" className="small secondary" onClick={() => cancel(r)}>
                      Cancel
                    </button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {rows.length === 0 && <p className="empty">No leave or duty recorded in {year}.</p>}
      </div>
    </>
  );
}

function Types() {
  const { may } = useAuth();
  const [types, setTypes] = useState<LeaveType[]>([]);
  const [editing, setEditing] = useState<(Omit<LeaveType, 'id' | 'default_days' | 'max_carry_over'> & { id?: number; default_days: string; max_carry_over: string }) | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      setTypes((await api<{ types: LeaveType[] }>('/leave/types')).types);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  async function save(event: FormEvent) {
    event.preventDefault();
    if (!editing) return;
    setError('');
    const body = {
      ...editing,
      default_days: Number(editing.default_days || 0),
      max_carry_over: editing.max_carry_over === '' ? null : Number(editing.max_carry_over),
    };
    try {
      if (editing.id) await api(`/leave/types/${editing.id}`, { method: 'PUT', body });
      else await api('/leave/types', { method: 'POST', body });
      setDone(`${editing.name} saved.`);
      setEditing(null);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  // Leave types apply to everyone: set by the super administrator.
  const canEdit = may('schedules', 'update');

  return (
    <>
      <p className="muted">
        Kinds of leave and duty. For a kind with a balance, the yearly entitlement applies to everyone unless HR sets a person's own entitlement under Balances.
        Enter the entitlements and carry-over limits from the General Orders.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      {canEdit && !editing && (
        <div className="toolbar">
          <button
            type="button"
            className="secondary"
            onClick={() => setEditing({ code: '', name: '', kind: 'leave', tracks_balance: false, default_days: '0', max_carry_over: '', hr_approval: true, active: true })}
          >
            New kind of leave
          </button>
        </div>
      )}
      {editing && (
        <form className="card form-grid" onSubmit={save}>
          <h2>{editing.id ? `Edit ${editing.name}` : 'New kind of leave'}</h2>
          <label>
            Name
            <input value={editing.name} onChange={(e) => setEditing({ ...editing, name: e.target.value })} maxLength={100} required />
          </label>
          {!editing.id && (
            <label>
              Code
              <input value={editing.code} onChange={(e) => setEditing({ ...editing, code: e.target.value.toLowerCase() })} pattern="[a-z0-9_]+" maxLength={30} required placeholder="e.g. special_leave" />
            </label>
          )}
          <label>
            Counts as
            <select value={editing.kind} onChange={(e) => setEditing({ ...editing, kind: e.target.value as 'leave' | 'duty' })}>
              <option value="leave">Leave</option>
              <option value="duty">Duty (away on work)</option>
            </select>
          </label>
          <label className="checkbox">
            <input type="checkbox" checked={editing.tracks_balance} onChange={(e) => setEditing({ ...editing, tracks_balance: e.target.checked })} />
            Has a yearly balance
          </label>
          {editing.tracks_balance && (
            <>
              <label>
                Days per year
                <input type="number" step="0.5" min={0} max={365} value={editing.default_days} onChange={(e) => setEditing({ ...editing, default_days: e.target.value })} required />
              </label>
              <label>
                Most days carried into the next year
                <input type="number" step="0.5" min={0} max={365} value={editing.max_carry_over} onChange={(e) => setEditing({ ...editing, max_carry_over: e.target.value })} placeholder="None" />
              </label>
            </>
          )}
          <label className="checkbox">
            <input type="checkbox" checked={editing.hr_approval} onChange={(e) => setEditing({ ...editing, hr_approval: e.target.checked })} />
            HR approves after the supervisor
          </label>
          <label className="checkbox">
            <input type="checkbox" checked={editing.active} onChange={(e) => setEditing({ ...editing, active: e.target.checked })} />
            Offered to staff
          </label>
          <div className="wide actions">
            <button type="submit" className="primary">
              Save
            </button>
            <button type="button" className="secondary" onClick={() => setEditing(null)}>
              Cancel
            </button>
          </div>
        </form>
      )}
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Kind</th>
              <th scope="col">Counts as</th>
              <th scope="col">Days per year</th>
              <th scope="col">Carry over</th>
              <th scope="col">Approved by</th>
              <th scope="col" aria-label="Actions" />
            </tr>
          </thead>
          <tbody>
            {types.map((t) => (
              <tr key={t.id}>
                <td>
                  {t.name}
                  {!t.active && <span className="status status-inactive ms-2">Not offered</span>}
                  <br />
                  <small className="muted">{t.code}</small>
                </td>
                <td>{t.kind === 'duty' ? 'Duty' : 'Leave'}</td>
                <td>{t.tracks_balance ? (t.default_days ? daysText(t.default_days) : <span className="flag">Not set</span>) : <span className="muted">No balance</span>}</td>
                <td>{t.tracks_balance && t.max_carry_over !== null ? `up to ${daysText(t.max_carry_over)}` : '—'}</td>
                <td>{t.hr_approval ? 'Supervisor, then HR' : 'Supervisor'}</td>
                <td>
                  {canEdit && (
                    <button
                      type="button"
                      className="small secondary"
                      onClick={() => setEditing({ ...t, default_days: String(t.default_days), max_carry_over: t.max_carry_over === null ? '' : String(t.max_carry_over) })}
                    >
                      Edit
                    </button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </>
  );
}
