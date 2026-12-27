import { ClipboardCheck, FileText } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import DaysTable from '../components/DaysTable';
import CorrectionForm from '../components/CorrectionForm';
import Notice from '../components/Notice';
import PersonPerformance from '../components/PersonPerformance';
import QrClockIn from '../components/QrClockIn';
import WalletCard from '../components/WalletCard';
import WebClock from '../components/WebClock';
import { hours, localToday, type DaySummary } from '../types';

const TABS = [['summary', 'My summary'], ['days', 'My days'], ['identity', 'My Identity']] as const;
type Tab = (typeof TABS)[number][0];

export default function MyAttendance() {
  const { user, may } = useAuth();
  const [from, setFrom] = useState(localToday(-13));
  const [to, setTo] = useState(localToday());
  const [days, setDays] = useState<DaySummary[]>([]);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [showForm, setShowForm] = useState(false);
  // The summary first, for this year: officers see their year at a glance. ?tab= opens another one.
  const [search, setSearch] = useSearchParams();
  const asked = search.get('tab');
  const tab: Tab = !user.employee_id ? 'days' : TABS.some(([key]) => key === asked) ? (asked as Tab) : 'summary';
  const year = localToday().slice(0, 4);

  const load = useCallback(async () => {
    setError('');
    try {
      const result = await api<{ days: DaySummary[]; note?: string }>(`/me/attendance?from=${from}&to=${to}`);
      setDays(result.days);
      setNote(result.note ?? '');
    } catch (e) {
      setError(describeError(e));
    }
  }, [from, to]);

  useEffect(() => {
    load();
  }, [load]);

  const worked = days.reduce((sum, d) => sum + d.worked_minutes, 0);
  const exceptions = days.filter((d) => d.status === 'exception').length;

  return (
    <>
      <h1>My attendance</h1>
      {user.employee_id && may('self_service', 'create') && (
        <nav className="toolbar attendance-requests" aria-label="Attendance requests">
          <Link className="button" to="/corrections"><ClipboardCheck size={17} aria-hidden />Correction requests</Link>
          <Link className="button" to="/absence"><FileText size={17} aria-hidden />Absence &amp; lateness reasons</Link>
        </nav>
      )}
      {/* Clocking in belongs to attendance, not to the identity card. */}
      {user.employee_id && tab !== 'identity' && <WebClock onClocked={load} />}
      {user.employee_id && (
        <div className="tabs" role="tablist">
          {TABS.map(([key, label]) => (
            <button key={key} role="tab" aria-selected={tab === key} className={`tab ${tab === key ? 'is-active' : ''}`}
              onClick={() => setSearch(key === 'summary' ? {} : { tab: key })}>
              {label}
            </button>
          ))}
        </div>
      )}
      {tab === 'summary' ? (
        <PersonPerformance path="/me/performance" own from={`${year}-01-01`} to={`${year}-12-31`} />
      ) : tab === 'identity' ? (
        <>
          <WalletCard />
          <QrClockIn />
        </>
      ) : (
        <>
      <Notice kind="info">{note}</Notice>
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        <label>
          From <input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label>
          To <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} />
        </label>
        {user.employee_id && (
          <button className="secondary" onClick={() => setShowForm((v) => !v)}>
            {showForm ? 'Close correction form' : 'Request a correction'}
          </button>
        )}
      </div>
      {user.employee_id && (
        <div className="tiles">
          <div className="tile">
            <span>Days with records</span>
            <strong>{days.filter((d) => d.events.length).length}</strong>
          </div>
          <div className="tile">
            <span>Worked (paired IN/OUT)</span>
            <strong>{hours(worked)}</strong>
          </div>
          <div className="tile">
            <span>Days needing review</span>
            <strong>{exceptions}</strong>
          </div>
        </div>
      )}
      {showForm && <CorrectionForm days={days} onDone={() => { setShowForm(false); load(); }} />}
      <DaysTable days={days} showEmployee={false} explainLink={!!user.employee_id} />
        </>
      )}
    </>
  );
}
