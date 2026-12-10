import { FLAG_LABELS, STATUS_LABELS, hours, type DaySummary } from '../types';

export default function DaysTable({ days, showEmployee }: { days: DaySummary[]; showEmployee: boolean }) {
  if (days.length === 0) return <p className="empty">No attendance days in this range.</p>;
  return (
    <div className="table-wrap">
      <table>
        <thead>
          <tr>
            <th scope="col">Date</th>
            {showEmployee && <th scope="col">Officer</th>}
            <th scope="col">Status</th>
            <th scope="col">First IN</th>
            <th scope="col">Last OUT</th>
            <th scope="col">Worked</th>
            <th scope="col">Flags</th>
            <th scope="col">Events</th>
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
                <span className={`status status-${d.status}`}>{STATUS_LABELS[d.status]}</span>
                {d.leave && <small> ({d.leave.replace('_', ' ')})</small>}
              </td>
              <td>{d.first_in ?? '—'}</td>
              <td>{d.last_out ?? '—'}</td>
              <td>{hours(d.worked_minutes)}</td>
              <td>
                {d.flags.map((f) => (
                  <span key={f} className={`flag flag-${f}`}>
                    {FLAG_LABELS[f] ?? f}
                  </span>
                ))}
              </td>
              <td className="events">
                {d.events.map((e) => (
                  <span key={e.id} className={`event event-${e.type.toLowerCase()}`} title={e.source}>
                    {e.type} {e.time}
                    {e.source !== 'credential' && e.source !== 'card' && '*'}
                  </span>
                ))}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <p className="hint">* manual entry or approved correction. "No record" means no events were recorded; it does not mean absence.</p>
    </div>
  );
}
