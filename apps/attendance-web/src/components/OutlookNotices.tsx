import { useState } from 'react';
import { api, describeError } from '../api';
import { NOTICE_FLAGS, type LeaveRequest, type OutlookNotice, type ReconciliationEntry } from '../types';
import LeaveDatePicker from './LeaveDatePicker';
import Notice from './Notice';
import type { CalendarView } from './Outlook';

/** Requests are for one calendar year: split a notice at each year end. */
export function yearParts(from: string, to: string): [string, string][] {
  const parts: [string, string][] = [];
  for (let year = Number(from.slice(0, 4)); year <= Number(to.slice(0, 4)); year++) {
    parts.push([year === Number(from.slice(0, 4)) ? from : year + '-01-01', year === Number(to.slice(0, 4)) ? to : year + '-12-31']);
  }
  return parts;
}

const short = (date: string) => new Date(date + 'T00:00:00Z').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });

export function StatusChip({ group, label }: { group: ReconciliationEntry['group']; label: string }) {
  return <span className={'chip reconcile-' + group}>{label}</span>;
}

type Reason = '' | 'leave' | 'duty' | 'neither';

function NoticeRow({ notice, requests, use, reload }: {
  notice: OutlookNotice; requests: LeaveRequest[]; reload: (message: string) => void;
  use: (from: string, to: string, notice: number, reason: 'leave' | 'duty') => void;
}) {
  const [reason, setReason] = useState<Reason>('');
  const [note, setNote] = useState('');
  const [link, setLink] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const linkable = requests.filter(r => (r.status === 'approved' || r.status.startsWith('pending'))
    && !notice.requests.includes(r.id) && r.start_date <= notice.end_date && r.end_date >= notice.start_date);
  const settled = notice.group === 'approved' || notice.status === 'no_working_days';
  // Offer only what is still uncovered: a partly covered notice suggests its open dates.
  const open = notice.uncovered.length ? [notice.uncovered[0], notice.uncovered[notice.uncovered.length - 1]] : [notice.start_date, notice.end_date];
  async function act(action: 'link' | 'classify' | 'dismiss', body: Record<string, unknown>, message: string) {
    setBusy(true);
    setError('');
    try {
      await api('/me/outlook-notices/' + notice.id + '/' + action, { method: 'POST', body });
      reload(message);
    } catch (e) { setError(describeError(e)); }
    finally { setBusy(false); }
  }
  return <div className="notice-row">
    <div className="notice-head">
      <strong>{notice.label}</strong>
      <span>{notice.dates}</span>
      <StatusChip group={notice.group} label={notice.status_label} />
    </div>
    <small className="muted">{notice.working_days} working day{notice.working_days === 1 ? '' : 's'} in your schedule
      {notice.requests.length > 0 && ' · Linked to request ' + notice.requests.map(id => '#' + id).join(', ')}</small>
    {notice.uncovered.length > 0 && <small>Not yet covered: {notice.uncovered.join(', ')}</small>}
    {notice.flags.map(f => NOTICE_FLAGS[f] && <small key={f} className="text-warn">{NOTICE_FLAGS[f]}</small>)}
    {notice.clarification?.open && <div className="callout" role="note">
      <strong>A reviewer asked you to explain this absence.</strong>{notice.clarification.note && <> “{notice.clarification.note}”</>}
      <small className="muted"> {notice.clarification.at}</small>
    </div>}
    {notice.classification === 'neither' && <div className="callout">
      You said this is not leave or duty{notice.officer_note && <>: “{notice.officer_note}”</>}
      <button type="button" className="link small" disabled={busy} onClick={() => act('classify', { note: null }, 'Answer removed.')}>Undo</button>
    </div>}
    <Notice kind="error">{error}</Notice>
    {!settled && notice.group !== 'pending' && notice.classification !== 'neither' && <div className="notice-actions">
      <label>Reason for this absence
        <select value={reason} onChange={e => setReason(e.target.value as Reason)}>
          <option value="">Choose…</option>
          <option value="leave">Leave</option>
          <option value="duty">Official duty</option>
          <option value="neither">Neither (I was working)</option>
        </select>
      </label>
      {(reason === 'leave' || reason === 'duty') && yearParts(open[0], open[1]).map(([from, to]) =>
        <button key={from} type="button" className="small" onClick={() => use(from, to, notice.id, reason)}>
          Use dates {short(from)} – {short(to)}
        </button>)}
      {reason === 'neither' && <>
        <label className="wide">Short explanation
          <input value={note} maxLength={500} onChange={e => setNote(e.target.value)} placeholder="For example: working from the office, reply left on by mistake" />
        </label>
        <button type="button" className="small" disabled={busy || note.trim().length < 3}
          onClick={() => act('classify', { note: note.trim() }, 'Answer saved.')}>Save answer</button>
      </>}
    </div>}
    {!settled && <div className="notice-actions">
      {linkable.length > 0 && <>
        <label>Link existing request
          <select value={link} onChange={e => setLink(e.target.value)}>
            <option value="">Choose…</option>
            {linkable.map(r => <option key={r.id} value={r.id}>#{r.id} · {r.type.name} · {r.start_date} – {r.end_date}</option>)}
          </select>
        </label>
        <button type="button" className="small secondary" disabled={busy || !link}
          onClick={() => act('link', { leave_request_id: Number(link) }, 'Request linked.')}>Link</button>
      </>}
      <button type="button" className="link small" disabled={busy || !!notice.clarification?.open}
        title={notice.clarification?.open ? 'Answer the reviewer first' : 'Hide from this list only. Reports still show it.'}
        onClick={() => act('dismiss', {}, 'Notice hidden from your list.')}>Hide</button>
    </div>}
  </div>;
}

/** My leave: Outlook automatic replies and all-day events, with what covers them. */
export default function OutlookNotices({ calendar, notices, requests, from, to, select, use, reload }: {
  calendar: CalendarView; notices: OutlookNotice[]; requests: LeaveRequest[]; from: string; to: string;
  select: (from: string, to: string) => void;
  use: (from: string, to: string, notice: number, reason: 'leave' | 'duty') => void;
  reload: (message: string) => void;
}) {
  return <section className="card">
    <h2>Absences in Outlook</h2>
    <small className="muted">{calendar.stale && 'Outlook unavailable · '}{calendar.updated ? 'Last successful sync ' + calendar.updated : 'Awaiting first sync'}
      {' '}· Solomon Islands time</small>
    <p className="hint">Automatic replies and all-day calendar entries do not apply for leave by themselves. Choose the reason, then check the
      working days and balance before sending. Requests run within one calendar year, so an absence over the new year needs two requests.</p>
    <div className="leave-picker">
      <LeaveDatePicker from={from} to={to} dates={notices.map(n => ({ start: n.start_date, end: n.end_date }))} select={select} />
      <div>
        {!notices.length && <p>{calendar.stale ? 'Outlook could not be read. You can still request leave below.' : 'No current or recent absences in Outlook.'}</p>}
        {notices.map(n => <NoticeRow key={n.id} notice={n} requests={requests} use={use} reload={reload} />)}
      </div>
    </div>
  </section>;
}
