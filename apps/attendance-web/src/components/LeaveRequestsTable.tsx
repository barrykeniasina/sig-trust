import { Download } from 'lucide-react';
import { AnnualDialog, Corrections } from './AnnualLeaveForm';
import type { ReactNode } from 'react';
import { LEAVE_STATUS, dateRange, daysText, type LeaveRequest } from '../types';

/** Leave requests with dates, days, status and each decision (who, when, note). */
export default function LeaveRequestsTable({
  requests,
  showEmployee,
  onCancel,
  actions,
  empty,
}: {
  requests: LeaveRequest[];
  showEmployee: boolean;
  onCancel?: (r: LeaveRequest) => void;
  actions?: (r: LeaveRequest) => ReactNode;
  empty: string;
}) {
  if (requests.length === 0) return <p className="empty">{empty}</p>;
  return (
    <div className="table-wrap">
      <table>
        <thead>
          <tr>
            {showEmployee && <th scope="col">Officer</th>}
            <th scope="col">Leave</th>
            <th scope="col">Dates</th>
            <th scope="col">Days</th>
            <th scope="col">Status</th>
            <th scope="col">Decisions</th>
            <th scope="col" aria-label="Actions" />
          </tr>
        </thead>
        <tbody>
          {requests.map((r) => (
            <tr key={r.id}>
              {showEmployee && (
                <td>
                  {r.employee_name}
                  <br />
                  <small>{r.employee_id}</small>
                </td>
              )}
              <td>
                {r.type.name}
                {r.reason && (
                  <>
                    <br />
                    <small className="muted">{r.reason}</small>
                  </>
                )}
              </td>
              <td>{dateRange(r.start_date, r.end_date)}</td>
              <td>{daysText(r.days)}</td>
              <td>
                <span className={`status status-${r.status}`}>{r.workflow?.name || LEAVE_STATUS[r.status]}</span>
              </td>
              <td className="reason">
                <small>
                  Requested {r.requested_at}
                  {r.requested_by && r.requested_by !== r.employee_name ? ` by ${r.requested_by}` : ''}
                  {r.workflow?.history.map((entry, i) => <div key={i}>
                    {entry.name} · {entry.actor} · {entry.decision === 'approve'
                      ? ({ recommend: 'Recommended', complete: 'Completed' }[entry.action] || 'Approved')
                      : entry.decision === 'return' ? 'Returned' : 'Rejected'}
                    {entry.note && <em> — “{entry.note}”</em>}
                  </div>)}
                  <Corrections request={r} />
                  {!r.workflow && r.supervisor && (
                    <>
                      <br />
                      Supervisor: {r.supervisor.by} · {r.supervisor.at}
                      {r.supervisor.note && <em> — “{r.supervisor.note}”</em>}
                    </>
                  )}
                  {!r.workflow && r.hr && (
                    <>
                      <br />
                      HR: {r.hr.by} · {r.hr.at}
                      {r.hr.note && <em> — “{r.hr.note}”</em>}
                    </>
                  )}
                  {r.cancelled && (
                    <>
                      <br />
                      Cancelled {r.cancelled.at}
                      {r.cancelled.note && <em> — “{r.cancelled.note}”</em>}
                    </>
                  )}
                </small>
              </td>
              <td>
                <div className="actions">
                  {r.annual_form && <AnnualDialog request={r} />}
                  {r.certificate && (
                    <a className="button small" href={`/attendance/api/v1/me/leave-requests/${r.id}/certificate.pdf`} download
                      aria-label="Download certificate and approval letter (PDF)" title="Download certificate and approval letter (PDF)">
                      <Download size={16} aria-hidden />Certificate&nbsp;PDF
                    </a>
                  )}
                  {actions?.(r)}
                  {onCancel && r.can_cancel && (
                    <button type="button" className="small secondary" onClick={() => onCancel(r)}>
                      Cancel
                    </button>
                  )}
                </div>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
