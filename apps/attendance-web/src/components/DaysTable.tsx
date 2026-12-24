import { Link } from 'react-router-dom';
import { FLAG_LABELS, NOTICE_FLAGS, STATUS_LABELS, hours, type DayEvent, type DaySummary, type ReconciliationEntry, type ReportActivity } from '../types';
import { StatusChip } from './OutlookNotices';

const SOURCE: Record<DayEvent['source'], string> = {
  credential: 'Wallet',
  card: 'QR card',
  manual: 'Manual entry',
  correction: 'Correction',
  web: 'Web',
};

/** One line per clock-in or clock-out, in time order, including rejected card clock-ins. */
function eventLines(d: DaySummary) {
  const lines = [
    ...d.events.map((e) => ({ key: e.id, type: e.type, time: e.time, source: SOURCE[e.source] ?? e.source, check: e.photo_check ?? null, rejected: null as null | { by: string | null; note: string | null } })),
    ...(d.rejected_events ?? []).map((e) => ({ key: e.id, type: e.type, time: e.time, source: SOURCE.card, check: null, rejected: { by: e.reviewed_by, note: e.note } })),
  ];
  return lines.sort((a, b) => a.time.localeCompare(b.time));
}

/**
 * explainLink: show "Give a reason" on working days with no record and no reason yet
 * (the officer's own days, or people in scope for supervisors and HR).
 */
export default function DaysTable({ days, showEmployee, explainLink = false, onReview, onNotice, reviewing }: {
  days: DaySummary[]; showEmployee: boolean; explainLink?: boolean;
  onReview?: (day: DaySummary, activity: ReportActivity) => void; reviewing?: boolean;
  onNotice?: (day: DaySummary, entry: ReconciliationEntry, action: 'clarify' | 'reviewed') => void;
}) {
  if (days.length === 0) return <p className="empty">No attendance days in this range.</p>;
  return (
    <div className="table-wrap">
      <table>
        <thead>
          <tr>
            <th scope="col">Date</th>
            {showEmployee && <th scope="col">Officer</th>}
            <th scope="col">Status</th>
            {onReview && <th scope="col">Outlook activity</th>}
            <th scope="col">First IN</th>
            <th scope="col">Last OUT</th>
            <th scope="col">Worked</th>
            <th scope="col">Flags</th>
            <th scope="col">Clock-ins and clock-outs</th>
          </tr>
        </thead>
        <tbody>
          {days.map((d) => (
            <tr key={d.employee_id + d.date}>
              <td>{d.date}</td>
              {showEmployee && (
                <td>
                  {d.display_name}
                  <br />
                  <small>{d.employee_id}</small>
                </td>
              )}
              <td>
                <span className={`status status-${d.flags.includes('photo_rejected') ? 'photo_rejected' : d.status}`}>{STATUS_LABELS[d.status]}</span>
                {d.leave && <small> ({d.leave.replace('_', ' ')})</small>}
                {d.absence && (
                  <div>
                    <small>
                      {d.absence.label}
                      {d.absence.status === 'pending' ? ' (waiting for decision)' : ''}
                    </small>
                  </div>
                )}
                {explainLink && (d.status === 'no_record' || (d.flags.includes('photo_rejected') && !d.first_in && !d.last_out && !d.leave)) && !d.absence && (
                  <div>
                    <Link className="link small" to={`/absence?from=${d.date}&to=${d.date}&employee_id=${encodeURIComponent(d.employee_id)}`}>
                      Give a reason
                    </Link>
                  </div>
                )}
              </td>
              {onReview && (
                <td className="report-outlook">
                  {d.outlook == null ? <small className="muted">No calendar history</small> :
                    !d.outlook.length && !d.reply_unavailable ? <small className="muted">No activity</small> :
                    d.outlook.map(item => <div key={item.key} className={'activity ' + (item.review ?? '')}>
                      <strong>{item.label}</strong>
                      <small>{item.dates}</small>
                      {item.expected_return && <small>Expected return {item.expected_return}</small>}
                      {item.can_review && <button type="button" className="small secondary" disabled={reviewing}
                        onClick={() => onReview(d, item)}>
                        {item.review === 'confirmed' ? 'Reopen day' : 'Confirm day'}
                      </button>}
                    </div>)}
                  {d.reply_unavailable && <small>Automatic replies unavailable</small>}
                  {d.reconciliation?.map(r => <div key={r.notice_id} className="activity reconcile">
                    <StatusChip group={r.group} label={r.status_label} />
                    <small>{r.label} · {r.dates}</small>
                    {r.flags.filter(f => f !== 'changed' && f !== 'removed').map(f => <small key={f} className="muted">{NOTICE_FLAGS[f] ?? f}</small>)}
                    {r.officer_note && <small>Officer: “{r.officer_note}”</small>}
                    {r.clarification && <small>{r.clarification.open ? 'Clarification requested' : 'Clarification answered'}{r.clarification.note && <>: “{r.clarification.note}”</>}</small>}
                    {onNotice && r.can_clarify && <button type="button" className="small secondary" disabled={reviewing}
                      onClick={() => onNotice(d, r, 'clarify')}>Ask officer</button>}
                    {onNotice && r.can_acknowledge && <button type="button" className="small secondary" disabled={reviewing}
                      onClick={() => onNotice(d, r, 'reviewed')}>Mark change reviewed</button>}
                  </div>)}
                </td>
              )}
              <td>{d.first_in ?? '—'}</td>
              <td>{d.last_out ?? '—'}</td>
              <td>
                {hours(d.worked_minutes)}
                {d.scheduled_minutes ? (
                  <small className="muted" title={d.shift ?? undefined}>
                    <br />
                    of {hours(d.scheduled_minutes)}
                  </small>
                ) : null}
              </td>
              <td>
                {d.flags.map((f) => (
                  <span key={f} className={`flag flag-${f}`}>
                    {f === 'holiday' && d.holiday ? d.holiday : FLAG_LABELS[f] ?? f}
                  </span>
                ))}
                {d.late_reason && (
                  <div>
                    <small>
                      Late: {d.late_reason.label}
                      {d.late_reason.status === 'pending' ? ' (waiting for decision)' : ''}
                    </small>
                  </div>
                )}
                {explainLink && d.flags.includes('late') && !d.late_reason && (
                  <div>
                    <Link className="link small" to={`/absence?kind=late&from=${d.date}&employee_id=${encodeURIComponent(d.employee_id)}`}>
                      Give a reason for being late
                    </Link>
                  </div>
                )}
              </td>
              <td className="events">
                <ul className="event-lines">
                  {eventLines(d).map((e) => (
                    <li key={e.key}>
                      <span className={`event ${e.rejected ? 'event-rejected' : `event-${e.type.toLowerCase()}`}`}>
                        {e.type} {e.time}
                      </span>
                      <small className="event-source">{e.source}</small>
                      {e.check === 'pending' && <span className="flag flag-photo_check">Photo check</span>}
                      {e.check === 'passed' && <span className="flag flag-photo_passed">Photo checked ✓</span>}
                      {e.rejected && (
                        <span
                          className="flag flag-photo_rejected"
                          title={`${e.rejected.by ? `Rejected by ${e.rejected.by.replace(/^user:/, '')}` : 'Rejected'}${e.rejected.note ? `: ${e.rejected.note}` : ''}`}
                        >
                          Not counted: not the card holder
                        </span>
                      )}
                    </li>
                  ))}
                  {d.official_clock_out && (
                    <li>
                      <span className="event event-out">OUT {d.official_clock_out}</span>
                      <small className="event-source" title="Nobody clocked out: the end of the official hours counts as the clock-out. Clocking out (or signing in again) later replaces it.">
                        Official clock-out
                      </small>
                    </li>
                  )}
                  {d.computer && (
                    <li>
                      <small className="event-source" title="Windows sign-ins on the office network (Entra ID). Sign-outs are not recorded.">
                        Computer sign-in {d.computer.first}
                        {d.computer.count > 1 ? `, last seen ${d.computer.last}` : ''}
                        {d.computer.used ? ' (used: no kiosk record)' : ''}
                      </small>
                    </li>
                  )}
                </ul>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <p className="hint">
        Photo check: a QR card clock-in waiting for a supervisor or HR to compare the kiosk photo with the approved photo (Corrections).
        It counts meanwhile. Struck through: rejected in the photo check (not the card holder), not counted. "No record" means no events
        were recorded; it does not mean absence. From computer sign-in: no kiosk record, so the first Windows sign-in
        on the office network counts as IN and the last one as OUT (the last time the person was seen, not when they left). Official clock-out: nobody clocked out, so the end of the
        official hours (the work schedule) counts as the clock-out; a later clock-out of their own replaces it. Explained absence: no record, with an accepted absence reason (Absence reasons).
      </p>
    </div>
  );
}
