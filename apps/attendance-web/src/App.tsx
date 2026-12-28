import { Applications, ManageApplications } from "./pages/Applications";
import Notices from './pages/Notices';
import Home from './pages/Home';
import MyApprovals from './pages/MyApprovals';
import MyDocuments from './pages/MyDocuments';
import MyRequests from './pages/MyRequests';
import MyTeam from './pages/MyTeam';
import ApplicationAccess from './pages/ApplicationAccess';
import EmailDelivery from './pages/EmailDelivery';
import { activeItem, navigationFor, routeAccess, type Group } from './navigation';
import { ENV_NAME } from './environment';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, Navigate, Route, Routes, useLocation, useNavigate } from 'react-router-dom';
import {
  ChevronDown, ChevronRight, House, Eye, LogOut, Menu, UserCheck, X,
} from 'lucide-react';
import { api, ApiError } from './api';
import { AuthContext, may, type User } from './auth';
import Login from './pages/Login';
import MyAttendance from './pages/MyAttendance';
import Today from './pages/Today';
import Reports from './pages/Reports';
import SummaryReport from './pages/Summary';
import PersonAttendance from './pages/PersonAttendance';
import Corrections from './pages/Corrections';
import Leave from './pages/Leave';
import MyLeave from './pages/MyLeave';
import Admin from './pages/Admin';
import Audit from './pages/Audit';
import Kiosk from './pages/Kiosk';
import People from './pages/People';
import EmployeeDirectory from './pages/EmployeeDirectory';
import Payroll from './pages/Payroll';
import Roles from './pages/Roles';
import Supervisors from './pages/Supervisors';
import ViewAs from './pages/ViewAs';
import Workflows from './pages/Workflows';
import Modules from './pages/Modules';
import Organisation from './pages/Organisation';
import Schedules from './pages/Schedules';
import Register from './pages/Register';
import Deleted from './pages/Deleted';
import Acting from './pages/Acting';
import Absence from './pages/Absence';
import GetWallet, { GetWalletPoster } from './pages/GetWallet';
import { LOGO_URL } from './branding';
import Bell from './components/Bell';

const initials = (name: string) =>
  name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0]!.toUpperCase())
    .join('') || 'U';

export default function App() {
  return (
    <Routes>
      {/* The kiosk is a separate full-screen app authenticated by its device token. */}
      <Route path="/kiosk" element={<Kiosk />} />
      {/* "Get SIG Identity" (1.1.23): public, opened from a QR code without signing in. */}
      <Route path="/get" element={<GetWallet />} />
      <Route path="/get/poster" element={<GetWalletPoster />} />
      <Route path="/*" element={<Portal />} />
    </Routes>
  );
}

function Portal() {
  const [user, setUser] = useState<User | null | undefined>(undefined);
  const navigate = useNavigate();

  useEffect(() => {
    api<{ user: User }>('/me')
      .then((r) => setUser(r.user))
      .catch(() => setUser(null));
  }, []);

  const logout = useCallback(async () => {
    try {
      await api('/logout', { method: 'POST' });
    } catch (e) {
      if (!(e instanceof ApiError)) throw e;
    }
    setUser(null);
    navigate('/');
  }, [navigate]);

  if (user === undefined) return <p className="loading">Loading…</p>;
  if (user === null) {
    return (
      <Routes>
        <Route path="/register" element={<Register />} />
        <Route path="*" element={<Login onSignedIn={setUser} />} />
      </Routes>
    );
  }

  const groups = navigationFor(user);


  return (
    <AuthContext.Provider value={{ user, logout }}>
      <Shell user={user} groups={groups} logout={logout}>
        <Routes>
          <Route path="/announcements" element={<Guard show={routeAccess['/announcements']}><Notices key="board" /></Guard>} />
          <Route path="/manage-notices" element={<Guard show={routeAccess['/manage-notices']}><Notices key="manage" manage /></Guard>} />
          <Route path="/home" element={<Home />} />
          <Route path="/my-approvals" element={<Guard show={routeAccess['/my-approvals']}><MyApprovals /></Guard>} />
          <Route path="/my-documents" element={<Guard show={routeAccess['/my-documents']}><MyDocuments /></Guard>} />
          <Route path="/my-requests" element={<Guard show={routeAccess['/my-requests']}><MyRequests /></Guard>} />
          <Route path="/me" element={<Guard show={routeAccess['/me']}><MyAttendance /></Guard>} />
          <Route path="/my-leave" element={<Guard show={routeAccess['/my-leave']}><MyLeave /></Guard>} />
          <Route path="/reports/person/:employeeId" element={<Guard show={(u) => may(u, 'performance')}><PersonAttendance /></Guard>} />
          <Route path="/my-team" element={<Guard show={routeAccess['/my-team']}><MyTeam /></Guard>} />
          <Route path="/today" element={<Guard show={routeAccess['/today']}><Today /></Guard>} />
          <Route path="/reports" element={<Guard show={routeAccess['/reports']}><Reports /></Guard>} />
          <Route path="/summary" element={<Guard show={routeAccess['/summary']}><SummaryReport /></Guard>} />
          <Route path="/directory-changes/supervisors" element={<Guard show={routeAccess['/directory-changes/supervisors']}><Supervisors /></Guard>} />
          <Route path="/corrections" element={<Guard show={routeAccess['/corrections']}><Corrections /></Guard>} />
          <Route path="/leave" element={<Guard show={routeAccess['/leave']}><Leave /></Guard>} />
          <Route path="/people" element={<Guard show={routeAccess['/people']}><People /></Guard>} />
          <Route path="/employee-directory" element={<Guard show={routeAccess['/employee-directory']}><EmployeeDirectory /></Guard>} />
          <Route path="/organisation" element={<Guard show={routeAccess['/organisation']}><Organisation /></Guard>} />
          <Route path="/schedules" element={<Guard show={routeAccess['/schedules']}><Schedules /></Guard>} />
          <Route path="/payroll" element={<Guard show={routeAccess['/payroll']}><Payroll /></Guard>} />
          <Route path="/admin" element={<Guard show={routeAccess['/admin']}><Admin /></Guard>} />
          <Route path="/roles" element={<Guard show={routeAccess['/roles']}><Roles /></Guard>} />
          <Route path="/workflows" element={<Guard show={routeAccess['/workflows']}><Workflows /></Guard>} />
          <Route path="/modules" element={<Guard show={routeAccess['/modules']}><Modules /></Guard>} />
          <Route path="/application-access" element={<Guard show={routeAccess['/application-access']}><ApplicationAccess /></Guard>} />
          <Route path="/applications" element={<Guard show={routeAccess["/applications"]}><Applications /></Guard>} />
          <Route path="/manage-applications" element={<Guard show={routeAccess["/manage-applications"]}><ManageApplications /></Guard>} />
          <Route path="/email-delivery" element={<Guard show={routeAccess['/email-delivery']}><EmailDelivery /></Guard>} />
          <Route path="/view-as" element={<Guard show={(u) => u.role === 'super_admin'}><ViewAs /></Guard>} />
          <Route path="/audit" element={<Guard show={routeAccess['/audit']}><Audit /></Guard>} />
          <Route path="/deleted" element={<Guard show={routeAccess['/deleted']}><Deleted /></Guard>} />
          <Route path="/absence" element={<Guard show={routeAccess['/absence']}><Absence /></Guard>} />
          <Route path="/acting" element={<Guard show={routeAccess['/acting']}><Acting /></Guard>} />
          <Route path="*" element={<Navigate to="/home" replace />} />
        </Routes>
      </Shell>
    </AuthContext.Provider>
  );
}

function Waiting({ count }: { count: number }) {
  return <span className="ax-count" aria-label={`${count} waiting for you`}>{count > 99 ? '99+' : count}</span>;
}

function Shell({
  user,
  groups,
  logout,
  children,
}: {
  user: User;
  groups: Group[];
  logout: () => void;
  children: ReactNode;
}) {
  const location = useLocation();
  const [drawer, setDrawer] = useState(false);
  const [menu, setMenu] = useState(false);
  const [openGroup, setOpenGroup] = useState<string | null>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const navRef = useRef<HTMLElement>(null);
  const toggleRef = useRef<HTMLButtonElement>(null);
  const atHome = location.pathname === '/home';
  const current = activeItem(groups, location.pathname, location.search);
  const currentGroup = groups.find(g => current && g.items.includes(current));
  const pageLabel = current?.label ?? (location.pathname === '/view-as' ? 'View as' : 'Home');
  const tabLabel = current?.to === '/my-requests' ? 'My Request' : pageLabel;

  useEffect(() => {
    document.title = `${tabLabel} . SIG Workforce`;
    return () => { document.title = 'SIG Workforce'; };
  }, [tabLabel]);

  // Decisions waiting for this person: checked on each page change and every five minutes.
  const decides = routeAccess['/my-approvals'](user);
  const [waiting, setWaiting] = useState(0);
  useEffect(() => {
    if (!decides) return;
    let active = true;
    const load = () => {
      if (!document.hidden) api<{ total: number }>('/me/approvals/count').then(r => { if (active) setWaiting(r.total); }).catch(() => undefined);
    };
    load();
    const timer = window.setInterval(load, 5 * 60 * 1000);
    window.addEventListener('approvals-changed', load);
    return () => { active = false; clearInterval(timer); window.removeEventListener('approvals-changed', load); };
  }, [decides, location.pathname, location.search]);

  useEffect(() => {
    setDrawer(false);
    setMenu(false);
    setOpenGroup(null);
  }, [location.key]);

  useEffect(() => {
    if (!openGroup && !drawer) return;
    const close = (e: MouseEvent | KeyboardEvent) => {
      if (e instanceof KeyboardEvent) {
        if (e.key !== 'Escape') return;
        if (drawer) toggleRef.current?.focus();
        else navRef.current?.querySelector<HTMLButtonElement>('button[aria-expanded="true"]')?.focus();
      } else if (navRef.current?.contains(e.target as Node) || toggleRef.current?.contains(e.target as Node)) return;
      setOpenGroup(null);
      setDrawer(false);
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [openGroup, drawer]);
  useEffect(() => {
    if (!menu) return;
    const close = (e: MouseEvent | KeyboardEvent) => {
      if (e instanceof KeyboardEvent ? e.key === 'Escape' : !menuRef.current?.contains(e.target as Node)) setMenu(false);
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [menu]);

  return (
    <div className={`ax-shell${drawer ? ' is-drawer' : ''}`}>
      <header className="ax-topbar">
        <div className="ax-topbar-inner">
          <Link to="/" className="ax-brand-link" title="SIG Workforce">
            <span className="ax-brand-mark">
              <img src={LOGO_URL} alt="" />
            </span>
            <span className="ax-brand-name">SIG Workforce</span>
          </Link>

          <nav className="ax-topnav" id="workforce-nav" aria-label="Main navigation" ref={navRef}
            onBlur={e => {
              if (e.relatedTarget && !e.currentTarget.contains(e.relatedTarget) && e.relatedTarget !== toggleRef.current) {
                setOpenGroup(null);
                setDrawer(false);
              }
            }}>
            <Link to="/home" aria-label="Home" title="Home" aria-current={atHome ? 'page' : undefined} className={atHome ? 'ax-topnav-link active' : 'ax-topnav-link'}>
              <House size={16} aria-hidden />Home
            </Link>
            {groups.map(g => (
              <div key={g.group} className="ax-topnav-group">
                <button type="button" className={g === currentGroup ? 'ax-topnav-link active' : 'ax-topnav-link'}
                  aria-expanded={openGroup === g.group}
                  onClick={() => setOpenGroup(openGroup === g.group ? null : g.group)}>
                  <span>{g.group}</span>
                  {waiting > 0 && g.items.some(item => item.to === '/my-approvals') && <Waiting count={waiting} />}
                  <ChevronDown size={14} aria-hidden />
                </button>
                {openGroup === g.group && (
                  <div className="ax-topnav-menu">
                    {g.items.map(item => (
                      <Link key={item.to} to={item.to} aria-current={current === item ? 'page' : undefined}
                        className={current === item ? 'ax-topnav-menu-item active' : 'ax-topnav-menu-item'}>
                        <item.icon size={16} aria-hidden />
                        <span>{item.label}</span>
                        {waiting > 0 && item.to === '/my-approvals' && <Waiting count={waiting} />}
                      </Link>
                    ))}
                  </div>
                )}
              </div>
            ))}
          </nav>

          <div className="ax-header-right">
            {user.acting_for && user.acting_for.length > 0 && (
              <Link to="/acting" className="ax-env-pill" title="You are standing in for a supervisor who is away">
                <UserCheck size={13} aria-hidden /> Acting for {user.acting_for.map((a) => a.display_name).join(', ')}
              </Link>
            )}
            <span className="ax-env-pill" title={`${ENV_NAME} environment with synthetic data only`}>
              <span className="ax-dot is-pending" />
              {ENV_NAME}
            </span>
            {!user.viewing && <Bell />}
            <div className="ax-user" ref={menuRef}>
              <button type="button" className="ax-user-button" onClick={() => setMenu(!menu)} aria-haspopup="menu" aria-expanded={menu}>
                <span className="ax-avatar" aria-hidden>
                  {initials(user.display_name)}
                </span>
                <span className="ax-user-button-text">
                  <span className="ax-user-name">{user.display_name}</span>
                  <span className="ax-user-role">{user.role_name ?? user.role}</span>
                </span>
                <ChevronDown size={14} aria-hidden />
              </button>
              {menu && (
                <div className="ax-menu" role="menu">
                  <div className="ax-user-card">
                    <span className="ax-avatar ax-avatar-lg" aria-hidden>
                      {initials(user.display_name)}
                    </span>
                    <span>
                      <span className="ax-user-name">{user.display_name}</span>
                      <span className="ax-user-email">
                        {user.username}
                        {user.auth_source === 'entra' ? ' (Microsoft)' : ''}
                      </span>
                    </span>
                  </div>
                  <div className="ax-menu-divider" />
                  {user.role === 'super_admin' && (
                    <Link to="/view-as" className="ax-menu-item" role="menuitem">
                      <Eye size={14} aria-hidden />
                      View as…
                    </Link>
                  )}
                  <button type="button" className="ax-menu-item" role="menuitem" onClick={logout}>
                    <LogOut size={14} aria-hidden />
                    Sign out
                  </button>
                </div>
              )}
            </div>
            <button type="button" className="ax-icon-btn ax-menu-toggle" ref={toggleRef} aria-controls="workforce-nav" onClick={() => {
              setOpenGroup(drawer ? null : currentGroup?.group ?? groups[0]?.group ?? null);
              setDrawer(!drawer);
              if (!drawer) requestAnimationFrame(() => navRef.current?.querySelector<HTMLElement>(currentGroup ? 'button[aria-expanded="true"]' : 'a')?.focus());
            }} aria-label={drawer ? 'Close menu' : 'Open menu'} aria-expanded={drawer}>
              {drawer ? <X size={20} aria-hidden /> : <Menu size={20} aria-hidden />}
            </button>
          </div>
        </div>

      </header>

      <div className="ax-subbar">
        <div className="ax-subbar-inner">
          <nav aria-label="Breadcrumb" className="ax-breadcrumb">
            <Link to="/">SIG Workforce</Link>
            <ChevronRight size={13} aria-hidden />
            {currentGroup && <span className="ax-section-name">{currentGroup.group} <ChevronRight size={13} aria-hidden /></span>}
            <span className="ax-breadcrumb-current">{pageLabel}</span>
          </nav>
          <span className="ax-context-chip" title="Your access">
            <span className="ax-dot is-live" />
            {user.department ?? 'All departments'} · {user.role_name ?? user.role}
          </span>
        </div>
      </div>

      {user.viewing && (
        <div className="ax-viewing" role="status">
          <Eye size={16} aria-hidden />
          <span>Viewing as <strong>{user.role_name}</strong> for <strong>{user.viewing}</strong>. Nothing can be changed.</span>
          <button type="button" className="secondary small" onClick={() => {
            void api('/view-as', { method: 'DELETE' }).finally(() => window.location.assign('/attendance/view-as'));
          }}>Exit view</button>
        </div>
      )}
      <main className="ax-main page">{children}</main>
      <footer className="ax-footer">
        <span className="ax-footer-group">
          <strong>SIG Workforce</strong>
          <span className="ax-footer-sep">·</span>
          <span>Solomon Islands Government</span>
        </span>
        <span className="ax-footer-group">
          <span>Times in Solomon Islands time (Pacific/Guadalcanal)</span>
          <span className="ax-footer-sep">·</span>
          <span className="ax-mono">Synthetic data only</span>
        </span>
      </footer>
    </div>
  );
}

function Guard({ show, children }: { show: (u: User) => boolean; children: JSX.Element }) {
  return (
    <AuthContext.Consumer>
      {(ctx) => (ctx && show(ctx.user) ? children : <Navigate to="/" replace />)}
    </AuthContext.Consumer>
  );
}
