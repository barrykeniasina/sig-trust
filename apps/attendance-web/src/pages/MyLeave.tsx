import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';
import LeaveRequestsTable from '../components/LeaveRequestsTable';
import { daysText, localToday, type LeaveBalance, type LeaveRequest, type LeaveType } from '../types';

interface MyLeaveData {
  employee: boolean;
  year: number;
  types: LeaveType[];
  balances: ({ type: LeaveType } & LeaveBalance)[];
  requests: LeaveRequest[];
}

export default function MyLeave() {
  const [year, setYear] = useState(Number(localToday().slice(0, 4)));
  const [data, setData] = useState<MyLeaveData | null>(null);
  const [form, setForm] = useState({ leave_type_id: '', start_date: localToday(1), end_date: localToday(1), reason: '' });
  const [preview, setPreview] = useState<{ days: number; available: number | null } | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      const result = await api<MyLeaveData>(`/me/leave?year=${year}`);
      setData(result);
      setForm((f) => (f.leave_type_id || !result.types.length ? f : { ...f, leave_type_id: String(result.types.find((t) => t.code === 'annual')?.id ?? result.types[0].id) }));
    } catch (e) {
      setError(describeError(e));
    }
  }, [year]);

  useEffect(() => {
    load();
  }, [load]);

  // Working days and balance for the dates chosen, before asking.
  useEffect(() => {
    setPreview(null);
    if (!form.leave_type_id || !form.start_date || !form.end_date || form.end_date < form.start_date) return;
    const handle = setTimeout(() => {
      api<{ days: number; available: number | null }>(`/leave/days?leave_type_id=${form.leave_type_id}&start_date=${form.start_date}&end_date=${form.end_date}`)
        .then(setPreview)
        .catch(() => undefined);
    }, 250);
    return () => clearTimeout(handle);
  }, [form.leave_type_id, form.start_date, form.end_date]);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    setDone('');
    try {
      const result = await api<{ status: string; days: number }>('/me/leave-requests', { method: 'POST', body: { ...form, leave_type_id: Number(form.leave_type_id) } });
      setDone(
        `Request sent for ${daysText(result.days)} working day${result.days === 1 ? '' : 's'}. ` +
          (result.status === 'pending_hr' ? 'It goes straight to HR (there is no supervisor account for your unit).' : 'Your supervisor decides first.'),
      );
      setForm({ ...form, reason: '' });
      load();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'INSUFFICIENT_BALANCE') setError('Not enough leave left for those dates. Choose fewer days or another kind of leave.');
      else setError(describeError(e));
    }
  }

  async function cancel(r: LeaveRequest) {
    if (!window.confirm(`Cancel your ${r.type.name.toLowerCase()} request for ${r.start_date}?`)) return;
    try {
      await api(`/leave-requests/${r.id}/cancel`, { method: 'POST', body: {} });
      setDone('Request cancelled.');
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  if (data && !data.employee) {
    return (
      <>
        <h1>My leave</h1>
        <Notice kind="info">This account is not linked to an employee record, so it has no leave.</Notice>
      </>
    );
  }

  const chosen = data?.types.find((t) => String(t.id) === form.leave_type_id);
  const over = preview && preview.available !== null && preview.days > preview.available;

  return (
    <>
      <h1>My leave</h1>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      <div className="toolbar">
        <label>
          Year
          <select value={year} onChange={(e) => setYear(Number(e.target.value))}>
            {[year - 1, year, year + 1].map((y) => (
              <option key={y}>{y}</option>
            ))}
          </select>
        </label>
      </div>

      <div className="tiles">
        {data?.balances.map((b) => (
          <div className="tile" key={b.type.id}>
            <span>{b.type.name}</span>
            <strong>
              {daysText(b.available)} <small className="muted">days left</small>
            </strong>
            <small className="muted">
              {daysText(b.entitled)} for {data.year}
              {b.carried_over ? ` + ${daysText(b.carried_over)} carried over` : ''}
              {b.adjusted ? ` ${b.adjusted > 0 ? '+' : '−'} ${daysText(Math.abs(b.adjusted))} adjusted` : ''} · {daysText(b.taken)} taken
              {b.pending ? ` · ${daysText(b.pending)} waiting` : ''}
            </small>
          </div>
        ))}
      </div>

      <form className="card form-grid" onSubmit={submit}>
        <h2>Request leave</h2>
        <label>
          Kind of leave
          <select value={form.leave_type_id} onChange={(e) => setForm({ ...form, leave_type_id: e.target.value })} required>
            {data?.types.map((t) => (
              <option key={t.id} value={t.id}>
                {t.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          From
          <input type="date" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value, end_date: e.target.value > form.end_date ? e.target.value : form.end_date })} required />
        </label>
        <label>
          To (last day away)
          <input type="date" value={form.end_date} min={form.start_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} required />
        </label>
        <label className="wide">
          Reason <small>(optional)</small>
          <textarea value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} maxLength={1000} rows={2} />
        </label>
        {preview && (
          <p className={`wide hint${over ? ' text-danger' : ''}`}>
            {preview.days === 0
              ? 'No working days in your schedule on those dates.'
              : `${daysText(preview.days)} working day${preview.days === 1 ? '' : 's'}` +
                (preview.available !== null ? ` · ${daysText(preview.available)} available` : '') +
                (over ? ' — not enough left.' : '')}
            {chosen && !chosen.hr_approval && preview.days > 0 && ' · Your supervisor approves this.'}
          </p>
        )}
        <div className="wide">
          <button type="submit" className="primary" disabled={!preview || preview.days === 0 || !!over}>
            Send request
          </button>
        </div>
      </form>

      <section className="card">
        <h2>My requests</h2>
        <LeaveRequestsTable requests={data?.requests ?? []} showEmployee={false} onCancel={cancel} empty="No leave requests yet." />
      </section>
    </>
  );
}
