import { Link, useSearchParams } from 'react-router-dom';
import { AnnualDialog, AnnualLeaveForm } from '../components/AnnualLeaveForm';
import type { CalendarView } from '../components/Outlook';
import OutlookNotices from '../components/OutlookNotices';
import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';
import LeaveRequestsTable from '../components/LeaveRequestsTable';
import { daysText, localToday, type LeaveBalance, type LeaveRequest, type LeaveType, type OutlookNotice } from '../types';

interface MyLeaveData {
  employee: boolean;
  calendar?: CalendarView | null;
  notices?: OutlookNotice[] | null;
  year: number;
  types: LeaveType[];
  balances: ({ type: LeaveType } & LeaveBalance)[];
  requests: LeaveRequest[];
}

export default function MyLeave() {
  const [search] = useSearchParams();
  const target = Number(search.get('request')) || 0;
  const [year, setYear] = useState(Number(localToday().slice(0, 4)));
  const [data, setData] = useState<MyLeaveData | null>(null);
  const [form, setForm] = useState({ leave_type_id: '', start_date: localToday(1), end_date: localToday(1), reason: '' });
  const [annual, setAnnual] = useState<Record<string, string | null>>({});
  const [preview, setPreview] = useState<{ days: number; available: number | null } | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  // The Outlook notice the form's dates came from, linked to the request when it is sent.
  const [noticeId, setNoticeId] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      const result = await api<MyLeaveData>(`/me/leave?year=${year}&request=${target}`);
      setData(result);
      setForm((f) => (f.leave_type_id || !result.types.length ? f : { ...f, leave_type_id: String(result.types.find((t) => t.code === 'annual')?.id ?? result.types[0].id) }));
    } catch (e) {
      setError(describeError(e));
    }
  }, [year, target]);

  useEffect(() => {
    load();
  }, [load]);

  const crossesYear = !!form.start_date && !!form.end_date && form.start_date.slice(0, 4) !== form.end_date.slice(0, 4);

  // Working days and balance for the dates chosen, before asking.
  useEffect(() => {
    setPreview(null);
    if (crossesYear || !form.leave_type_id || !form.start_date || !form.end_date || form.end_date < form.start_date) return;
    let current = true;
    const handle = setTimeout(() => {
      api<{ days: number; available: number | null }>(`/leave/days?leave_type_id=${form.leave_type_id}&start_date=${form.start_date}&end_date=${form.end_date}`)
        .then(result => { if (current) setPreview(result); })
        .catch(() => undefined);
    }, 250);
    return () => { current = false; clearTimeout(handle); };
  }, [form.leave_type_id, form.start_date, form.end_date, crossesYear]);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    setDone('');
    try {
      const result = await api<{ status: string; days: number; workflow?: LeaveRequest['workflow'] }>('/me/leave-requests', {
        method: 'POST', body: { ...form, ...(chosen?.code === 'annual' ? { annual_form: annualValues } : {}), leave_type_id: Number(form.leave_type_id), ...(noticeId ? { notice_id: noticeId } : {}) },
      });
      setDone(
        `Request sent for ${daysText(result.days)} working day${result.days === 1 ? '' : 's'}. ` +
          (result.workflow?.name ? `Current step · ${result.workflow.name}` : result.status === 'pending_hr' ? 'It goes straight to HR (there is no supervisor account for your unit).' : 'Your supervisor decides first.'),
      );
      setAnnual({});
      setForm({ ...form, reason: '' });
      setNoticeId(null);
      load();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'INSUFFICIENT_BALANCE') setError('Not enough leave left for those dates. Choose fewer days or another kind of leave.');
      else if (e instanceof ApiError && e.code === 'LEAVE_OVERLAP') setError('You already have leave or a request on some of these dates. Link that request to the Outlook absence instead, or change the dates.');
      else if (e instanceof ApiError && e.code === 'OUTSIDE_NOTICE_DATES') setError('These dates are outside the Outlook absence. Unlink the absence to request other dates.');
      else setError(describeError(e));
    }
  }

  async function resubmit(r: LeaveRequest) {
    const reason = window.prompt('Update the reason or supporting details. To change dates, cancel and submit a new request.', r.reason ?? '');
    if (!reason?.trim()) return;
    setError('');
    setDone('');
    try {
      await api(`/me/leave-requests/${r.id}/resubmit`, { method: 'POST', body: { reason } });
      setDone('Request resubmitted for review.');
      load();
    } catch (e) {
      setError(describeError(e));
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
  const annualValues = {
    years: form.start_date.slice(0, 4), applied: preview ? String(preview.days) : '', ...annual,
  };
  const span = preview ? 1 + (Date.parse(form.end_date) - Date.parse(form.start_date)) / 86400000 : 0;
  const over = preview && preview.available !== null && preview.days > preview.available;

  return (
    <>
      <h1>My leave</h1>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      {target ? <p>Request #{target} · <Link to="/my-leave">All my leave</Link></p> : <>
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

      {data?.calendar && data.notices && <OutlookNotices calendar={data.calendar} notices={data.notices} requests={data.requests}
        from={form.start_date} to={form.end_date}
        reload={message => { setError(''); setDone(message); load(); }}
        select={(start, end) => setForm(f => ({ ...f, start_date: start, end_date: end }))}
        use={(start, end, notice, reason) => {
          setYear(Number(start.slice(0, 4)));
          setNoticeId(notice);
          // The officer chose the reason. Keep a matching type already chosen, else the usual one.
          const current = data.types.find(t => String(t.id) === form.leave_type_id);
          const kind = reason === 'duty' ? 'duty' : 'leave';
          const match = current?.kind === kind ? current
            : data.types.find(t => t.code === (reason === 'duty' ? 'official_duty' : 'annual')) ?? data.types.find(t => t.kind === kind);
          setForm(f => ({ ...f, start_date: start, end_date: end, leave_type_id: match ? String(match.id) : f.leave_type_id }));
          document.getElementById('leave-form')?.scrollIntoView({ behavior: 'smooth' });
        }} />}

      <form id="leave-form" className="card form-grid" onSubmit={submit}>
        <h2>Request leave</h2>
        {noticeId && <p className="wide hint">From the Outlook absence {data?.notices?.find(n => n.id === noticeId)?.dates ?? ''}. The request is linked to it.
          {' '}<button type="button" className="link small" onClick={() => setNoticeId(null)}>Unlink</button></p>}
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
        {chosen?.code === 'annual' && <AnnualLeaveForm values={annualValues} end={form.end_date}
          change={(key, value) => setAnnual(previous => ({ ...previous, [key]: value }))} />}
        <label className="wide">
          Reason <small>(optional)</small>
          <textarea value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} maxLength={1000} rows={2} />
        </label>
        {crossesYear && <p className="wide" role="alert">Choose dates in one calendar year. Submit a separate request for each year.</p>}
        {preview && !crossesYear && (
          <p className={`wide hint${over ? ' text-danger' : ''}`}>
            {data?.calendar && <>{span} calendar day{span === 1 ? '' : 's'} · {span - preview.days} excluded · </>}
            {preview.days === 0
              ? 'No working days in your schedule on those dates.'
              : `${daysText(preview.days)} working day${preview.days === 1 ? '' : 's'}` +
                (preview.available !== null ? ` · ${daysText(preview.available)} available` : '') +
                (over ? ' — not enough left.' : '')}
            {chosen && !chosen.hr_approval && preview.days > 0 && ' · Your supervisor approves this.'}
          </p>
        )}
        <div className="wide">
          <button type="submit" className="primary" disabled={crossesYear || !preview || preview.days === 0 || !!over}>
            Send request
          </button>
        </div>
      </form>

      </>}
      <section className="card">
        <h2>{target ? 'Leave request' : 'My requests'}</h2>
        <LeaveRequestsTable requests={(data?.requests ?? []).filter(r => !target || r.id === target)} showEmployee={false} onCancel={cancel}
          actions={r => r.workflow?.returned && (r.type.code === 'annual'
            ? <AnnualDialog request={r} saved={() => { setDone('Request resubmitted for review.'); load(); }} />
            : <button type="button" className="small primary" onClick={() => resubmit(r)}>Edit and resubmit</button>)} empty={target ? 'Request unavailable.' : 'No leave requests yet.'} />
      </section>
    </>
  );
}
