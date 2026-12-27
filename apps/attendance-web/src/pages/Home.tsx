import { NoticeFeed } from './Notices';
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  ArrowUpRight, CalendarCheck, CalendarDays, CalendarPlus, ChevronRight, ClipboardCheck,
  Clock, FileText, HeartPulse, IdCard, KeyRound, Mail, Network, RefreshCw, Users, Workflow,
  type LucideIcon,
} from 'lucide-react';
import { api } from '../api';
import { useAuth } from '../auth';
import { navigationFor, routeAccess } from '../navigation';
import { daysText, LEAVE_STATUS } from '../types';
import './home.css';

type Recent = { id: number; at: number; name?: string; status: string; stage?: string | null };
type Count = number | null;
type Data = {
  asOf: string;
  webClock?: boolean;
  attendance?: { category: string; first_in: string | null; last_out: string | null; holiday: string | null } | null;
  balances?: { code: string; available: number }[] | null;
  leave?: Recent[] | null;
  corrections?: Recent[] | null;
  absence?: Recent[] | null;
  leaveTasks?: Count;
  correctionTasks?: Count;
  absenceTasks?: Count;
  review?: Count;
  failedMail?: Count;
  syncWarnings?: Count;
};
type Team = { total: number; categories: Record<string, number> };
type Shortcut = [string, string, LucideIcon];
type Row = [...Shortcut, Count | undefined];
const timeZone = 'Pacific/Guadalcanal';
const dayLabels: Record<string, string> = {
  present: 'Present', leave: 'On leave', duty: 'Official duty', later: 'Not yet due',
  missing: 'No clock-in', explained: 'Explained absence', unscheduled: 'Not scheduled',
};
const statuses: Record<string, string> = {
  ...LEAVE_STATUS, pending: 'Pending', accepted: 'Accepted', withdrawn: 'Withdrawn', returned: 'Returned for changes',
};

function ActionList({ title, rows }: { title: string; rows: Row[] }) {
  const visible = rows.filter(row => row[3] !== undefined);
  if (!visible.length) return null;
  return <section className="card">
    <h2>{title}</h2>
    {visible.map(([url, label, Icon, count]) => <Link key={url} className="home-row" to={url}>
      <Icon size={18} aria-hidden /><span>{label}</span>
      <strong className={count ? 'home-count needs-action' : 'home-count'}>{count ?? 'Unavailable'}</strong>
      <ChevronRight size={15} aria-hidden />
    </Link>)}
  </section>;
}

function RecentRequests({ data }: { data: Data }) {
  const sources = ['leave', 'corrections', 'absence'] as const;
  if (!sources.some(key => data[key] !== undefined)) return null;
  const requests = sources.flatMap(key => (data[key] ?? []).map(row => ({
    ...row, url: key === 'leave' ? '/my-leave?request=' + row.id : '/' + key + '?mine=1',
    title: row.name ?? (key === 'absence' ? 'Absence or lateness' : 'Attendance correction'),
  }))).sort((a,b) => b.at - a.at).slice(0,5);
  return <section className="card">
    <h2>My recent requests</h2>
    {sources.some(key => data[key] === null) ? <p className="hint">Some requests could not be loaded.</p>
      : !requests.length && <p className="muted">Your latest submissions will appear here.</p>}
    {requests.map(row => <Link className="home-row" key={row.url + ':' + row.id} to={row.url}>
      <FileText size={18} aria-hidden />
      <span>{row.title}<small>#{row.id} · {new Date(row.at * 1000).toLocaleDateString('en-GB', { timeZone, dateStyle: 'medium' })}</small></span>
      <strong className={'home-state state-' + row.status}>{row.stage || statuses[row.status] || row.status}</strong>
      <ChevronRight size={15} aria-hidden />
    </Link>)}
  </section>;
}

function TeamSummary({ refresh }: { refresh: number }) {
  const [team, setTeam] = useState<Team | null>();
  useEffect(() => {
    let active = true;
    api<Team>('/home/team').then(result => { if (active) setTeam(result); })
      .catch(() => { if (active) setTeam(null); });
    return () => { active = false; };
  }, [refresh]);
  return <Link className="card home-team" to="/today">
    <h2><Users size={19} aria-hidden /> Today’s attendance <ArrowUpRight size={17} aria-hidden /></h2>
    {team ? <>
      <p className="muted">{team.total} staff in your reporting scope</p>
      <div className="home-stats">{Object.entries(dayLabels).map(([key, label]) =>
        (team.categories[key] || ['present', 'leave', 'missing'].includes(key)) ?
          <div key={key}><strong>{team.categories[key] ?? 0}</strong>{label}</div> : null)}</div>
    </> : <span>{team === null ? 'Summary unavailable · Open attendance' : 'Loading attendance…'}</span>}
  </Link>;
}

export default function Home() {
  const { user, may } = useAuth();
  const [data, setData] = useState<Data>();
  const [failed, setFailed] = useState(false);
  const [busy, setBusy] = useState(true);
  const [refresh, setRefresh] = useState(0);
  function reload() { setRefresh(v => v + 1); }
  useEffect(() => {
    let active = true;
    setBusy(true);
    api<Data>('/home').then(next => { if (active) { setData(next); setFailed(false); } })
      .catch(() => { if (active) setFailed(true); }).finally(() => { if (active) setBusy(false); });
    return () => { active = false; };
  }, [refresh]);
  useEffect(() => {
    const update = () => { if (!document.hidden) reload(); };
    const timer = window.setInterval(update, 5 * 60 * 1000);
    document.addEventListener('visibilitychange', update);
    return () => { clearInterval(timer); document.removeEventListener('visibilitychange', update); };
  }, []);

  const now = data ? new Date(data.asOf) : new Date();
  const hour = Number(now.toLocaleString('en-GB', {timeZone, hour: '2-digit', hourCycle: 'h23'}));
  const greeting = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
  const day = data?.attendance;
  const shortcuts: Shortcut[] = [];
  if (routeAccess['/my-leave'](user)) shortcuts.push(['/my-leave', may('my_leave', 'create') ? 'Apply for leave' : 'My leave', CalendarPlus]);
  if (user.employee_id && routeAccess['/me'](user)) {
    shortcuts.push(['/me', data?.webClock ? 'Clock in or out' : 'My attendance', Clock], ['/me?tab=identity', 'My identity', IdCard]);
  }
  if (user.employee_id && may('self_service', 'create')) {
    shortcuts.push(['/corrections', 'Correction requests', ClipboardCheck], ['/absence', 'Absence & lateness', FileText]);
  }
  if (user.reporting_access) shortcuts.push(['/organisation?view=reporting-lines', 'Reporting lines', Network]);
  if (user.supervisor_confirmation) shortcuts.push(['/directory-changes/supervisors', 'Confirm supervisors', Users]);
  if (may('leave_admin')) shortcuts.push(['/leave?tab=balances', 'Leave balances', CalendarDays]);
  if (user.directory_access) shortcuts.push(['/employee-directory', 'Employee directory', Users]);
  if (!shortcuts.length) {
    for (const group of navigationFor(user)) {
      const { to, label, icon } = group.items[0];
      shortcuts.push([to, label, icon]);
    }
  }
  const team = routeAccess['/today'](user);
  const hasMain = team || (data && [data.leave, data.absence, data.corrections, data.leaveTasks, data.correctionTasks, data.absenceTasks].some(v => v !== undefined));

  return <div className="home-page">
    <header className="home-welcome">
      <div>
        <span>{now.toLocaleDateString('en-GB', { timeZone, dateStyle: 'full' })}</span>
        <h1>{greeting}, {user.display_name}</h1>
        <div>{[user.department, user.role_name ?? user.role].filter(Boolean).join(' · ')}</div>
      </div>
      <button type="button" onClick={reload} disabled={busy}>
        <RefreshCw size={15} aria-hidden />{busy ? 'Updating…' : 'Refresh'}
      </button>
    </header>
    {failed && <p role="alert">Home could not refresh. {data && 'Showing the last available figures.'} Use Refresh to try again.</p>}
    {data && (data.attendance !== undefined || data.balances?.length || data.balances === null) ? <section className="home-metrics" aria-label="My workplace">
      {day !== undefined && <Link to="/me?tab=days">
        <span><Clock size={18} /> My attendance <ArrowUpRight size={16} /></span>
        <strong>{day ? day.first_in ? 'In at ' + day.first_in : dayLabels[day.category] : 'Unavailable'}</strong>
        <small>{day?.last_out ? 'Last out at ' + day.last_out : day?.holiday || 'Today · View my days'}</small>
      </Link>}
      {data.balances === null && <Link to="/my-leave">Leave balances unavailable · Open My Leave</Link>}
      {data.balances?.map(balance => <Link key={balance.code} to="/my-leave">
        <span>{balance.code === 'annual' ? <><CalendarDays size={18} />Annual leave</> : <><HeartPulse size={18} />Sick leave</>}<ArrowUpRight size={16} /></span>
        <strong>{daysText(balance.available)} {balance.available === 1 ? 'day' : 'days'}</strong>
        <small>Available · {now.toLocaleDateString('en-GB', { timeZone, year: 'numeric' })}</small>
      </Link>)}
    </section> : null}
    <div className={hasMain ? 'home-columns' : ''}>
      {hasMain && <div>
        {data && <ActionList title="Waiting for my review" rows={[
          ['/leave', 'Leave approvals', CalendarCheck, data.leaveTasks],
          ['/corrections', 'Attendance corrections', ClipboardCheck, data.correctionTasks],
          ['/absence', 'Absence & lateness', Clock, data.absenceTasks],
        ]} />}
        {team && <TeamSummary refresh={refresh} />}
        {data && <RecentRequests data={data} />}
      </div>}
      <div>
        <section className="card">
          <h2>Quick actions</h2>
          {shortcuts.length ? shortcuts.map(([url, label, Icon]) =>
            <Link key={url} to={url} className="home-row"><Icon size={18} aria-hidden /><span>{label}</span><ChevronRight size={16} aria-hidden /></Link>)
            : <p>No pages are available for your account. Contact your Workforce administrator.</p>}
        </section>
        {may('notice_board') && <NoticeFeed refresh={refresh} />}
        {data && <ActionList title="Administration checks" rows={[
          ['/application-access', 'Access groups with failed or stale syncs', KeyRound, data.syncWarnings],
          ['/email-delivery?status=failed', 'Failed emails in the last 24 hours', Mail, data.failedMail],
          ['/workflows', 'Blocked or overdue workflow steps', Workflow, data.review],
        ]} />}
      </div>
    </div>
    {data && <small>Updated at {now.toLocaleTimeString('en-GB', { timeZone, hour: '2-digit', minute: '2-digit' })} · Solomon Islands time</small>}
  </div>;
}
