import ApplicationAccess from './pages/ApplicationAccess';
import EmailDelivery from './pages/EmailDelivery';
import { Mail } from 'lucide-react';
import { ENV_NAME } from './environment';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, Navigate, NavLink, Route, Routes, useLocation, useNavigate } from 'react-router-dom';
import {
  BarChart3, CalendarCheck, CalendarDays, CalendarPlus, ChevronDown, ChevronRight, ClipboardCheck, Clock, IdCard, Network, LogOut, Menu,
  Blocks, Eye, KeyRound, ContactRound, FileText, Workflow, Scale, ScrollText, Settings, ShieldCheck, Trash2, UserCheck, X, type LucideIcon,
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

type Item = { to: string; label: string; short?: string; icon: LucideIcon; show: (u: User) => boolean };

/** Pages, grouped; each shown only when the user's role grants the module (see Roles & permissions). */
const NAV: { group: string; items: Item[] }[] = [
  {
    group: 'Overview',
    items: [
      { to: '/me', label: 'My attendance', icon: CalendarCheck, show: (u) => may(u, 'self_service') },
      { to: '/my-leave', label: 'My leave', icon: CalendarPlus, show: (u) => may(u, 'my_leave') && !!u.employee_id },
      { to: '/today', label: 'Today', icon: Clock, show: (u) => may(u, 'reports') && (u.scope !== 'own' || !!u.acting_for?.length) },
      { to: '/reports', label: 'Reports', icon: BarChart3, show: (u) => may(u, 'reports') },
      { to: '/summary', label: 'Summary report', short: 'Summary', icon: BarChart3, show: (u) => may(u, 'reports') },
    ],
  },
  {
    group: 'Workflows',
    items: [
      { to: '/directory-changes/supervisors', label: 'Supervisors to confirm', icon: UserCheck, show: (u) => !!u.supervisor_confirmation },
      { to: '/corrections', label: 'Corrections', icon: ClipboardCheck, show: (u) => may(u, 'attendance_review') || (may(u, 'self_service', 'create') && !!u.employee_id) },
      { to: '/absence', label: 'Absence & lateness reasons', short: 'Reasons', icon: FileText, show: (u) => may(u, 'absence') || (may(u, 'self_service', 'create') && !!u.employee_id) },
      { to: '/leave', label: 'Leave approvals & balances', short: 'Leave', icon: CalendarDays, show: (u) => may(u, 'leave_approval') || may(u, 'leave_admin') || !!u.approver || !!u.acting_for?.length },
      // Supervisors name a stand-in; HR and administrators do it for their organisation.
      { to: '/acting', label: 'Stand-ins', icon: UserCheck, show: (u) => u.scope === 'team' || may(u, 'leave_admin', 'update') || may(u, 'users', 'update') || !!u.acting_for?.length },
    ],
  },
  {
    group: 'People',
    items: [
      { to: '/people', label: 'People & credentials', short: 'People', icon: IdCard, show: (u) => may(u, 'people') },
      { to: '/employee-directory', label: 'Employee Directory', icon: ContactRound, show: (u) => !!u.directory_access },
      { to: '/organisation', label: 'Organisation', icon: Network, show: (u) => may(u, 'organisation') || !!u.reporting_access },
      { to: '/schedules', label: 'Work schedules', short: 'Schedules', icon: Clock, show: (u) => may(u, 'schedules') },
      { to: '/payroll', label: 'Payroll headcount check', short: 'Payroll check', icon: Scale, show: (u) => may(u, 'payroll_check') },
    ],
  },
  {
    group: 'Administration',
    items: [
      { to: '/admin', label: 'Kiosks & accounts', short: 'Admin', icon: Settings, show: (u) => may(u, 'devices') || may(u, 'users') },
      { to: '/roles', label: 'Roles & permissions', short: 'Roles', icon: ShieldCheck, show: (u) => may(u, 'roles') },
      { to: '/workflows', label: 'Approval workflows', icon: Workflow, show: (u) => may(u, 'workflows') },
      { to: '/modules', label: 'Modules', icon: Blocks, show: (u) => u.role === 'super_admin' },
      { to: '/application-access', label: 'Application access', icon: KeyRound, show: (u) => u.role === 'super_admin' },
      { to: '/email-delivery', label: 'Email delivery', icon: Mail, show: (u) => u.role === 'super_admin' },
      { to: '/audit', label: 'Audit trail', short: 'Audit', icon: ScrollText, show: (u) => may(u, 'audit') },
      { to: '/deleted', label: 'Deleted items', short: 'Deleted', icon: Trash2, show: (u) => may(u, 'schedules', 'delete') || may(u, 'payroll_check', 'delete') || may(u, 'roles', 'delete') || may(u, 'people', 'delete') || may(u, 'devices', 'delete') },
    ],
  },
];

const showFor = (to: string) => (u: User) => NAV.flatMap((g) => g.items).find((i) => i.to === to)!.show(u);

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

  const groups = NAV.map((g) => ({ ...g, items: g.items.filter((i) => i.show(user)) })).filter((g) => g.items.length);
  const home = groups[0]?.items[0]?.to ?? '/me';

  return (
    <AuthContext.Provider value={{ user, logout }}>
      <Shell user={user} groups={groups} logout={logout}>
        <Routes>
          <Route path="/me" element={<Guard show={showFor('/me')}><MyAttendance /></Guard>} />
          <Route path="/my-leave" element={<Guard show={showFor('/my-leave')}><MyLeave /></Guard>} />
          <Route path="/reports/person/:employeeId" element={<Guard show={(u) => may(u, 'performance')}><PersonAttendance /></Guard>} />
          <Route path="/today" element={<Guard show={showFor('/today')}><Today /></Guard>} />
          <Route path="/reports" element={<Guard show={showFor('/reports')}><Reports /></Guard>} />
          <Route path="/summary" element={<Guard show={showFor('/summary')}><SummaryReport /></Guard>} />
          <Route path="/directory-changes/supervisors" element={<Guard show={showFor('/directory-changes/supervisors')}><Supervisors /></Guard>} />
          <Route path="/corrections" element={<Guard show={showFor('/corrections')}><Corrections /></Guard>} />
          <Route path="/leave" element={<Guard show={showFor('/leave')}><Leave /></Guard>} />
          <Route path="/people" element={<Guard show={showFor('/people')}><People /></Guard>} />
          <Route path="/employee-directory" element={<Guard show={showFor('/employee-directory')}><EmployeeDirectory /></Guard>} />
          <Route path="/organisation" element={<Guard show={showFor('/organisation')}><Organisation /></Guard>} />
          <Route path="/schedules" element={<Guard show={showFor('/schedules')}><Schedules /></Guard>} />
          <Route path="/payroll" element={<Guard show={showFor('/payroll')}><Payroll /></Guard>} />
          <Route path="/admin" element={<Guard show={showFor('/admin')}><Admin /></Guard>} />
          <Route path="/roles" element={<Guard show={showFor('/roles')}><Roles /></Guard>} />
          <Route path="/workflows" element={<Guard show={showFor('/workflows')}><Workflows /></Guard>} />
          <Route path="/modules" element={<Guard show={showFor('/modules')}><Modules /></Guard>} />
          <Route path="/application-access" element={<Guard show={showFor('/application-access')}><ApplicationAccess /></Guard>} />
          <Route path="/email-delivery" element={<Guard show={showFor('/email-delivery')}><EmailDelivery /></Guard>} />
          <Route path="/view-as" element={<Guard show={(u) => u.role === 'super_admin'}><ViewAs /></Guard>} />
          <Route path="/audit" element={<Guard show={showFor('/audit')}><Audit /></Guard>} />
          <Route path="/deleted" element={<Guard show={showFor('/deleted')}><Deleted /></Guard>} />
          <Route path="/absence" element={<Guard show={showFor('/absence')}><Absence /></Guard>} />
          <Route path="/acting" element={<Guard show={showFor('/acting')}><Acting /></Guard>} />
          <Route path="*" element={<Navigate to={home} replace />} />
        </Routes>
      </Shell>
    </AuthContext.Provider>
  );
}

/**
 * The SIG Workforce app shell ("Executive Slate & Ledger"): dark sidebar with grouped pages,
 * a 64 px header with the breadcrumb and the user menu, the page, and a footer bar.
 * The sidebar folds to icons on wide screens and slides in on small ones.
 */
function Shell({
  user,
  groups,
  logout,
  children,
}: {
  user: User;
  groups: typeof NAV;
  logout: () => void;
  children: ReactNode;
}) {
  const location = useLocation();
  const [drawer, setDrawer] = useState(false);
  const [menu, setMenu] = useState(false);
  const [openGroup, setOpenGroup] = useState<string | null>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const navRef = useRef<HTMLElement>(null);
  const links = groups.flatMap((g) => g.items);
  const current = links.find((i) => location.pathname.startsWith(i.to));

  useEffect(() => {
    setDrawer(false);
    setMenu(false);
    setOpenGroup(null);
  }, [location.pathname]);
  useEffect(() => {
    if (!openGroup) return;
    const close = (e: MouseEvent | KeyboardEvent) => {
      if (e instanceof KeyboardEvent ? e.key === 'Escape' : !navRef.current?.contains(e.target as Node)) setOpenGroup(null);
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [openGroup]);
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

          <nav className="ax-topnav" aria-label="Main navigation" ref={navRef}>
            {groups.map((g) =>
              g.group === 'Overview' || g.items.length === 1 ? (
                g.items.map(({ to, label, short, icon: Icon }) => (
                  <NavLink key={to} to={to} className="ax-topnav-link" title={label}>
                    <Icon size={15} aria-hidden />
                    <span>{short ?? label}</span>
                  </NavLink>
                ))
              ) : (
                <div key={g.group} className="ax-topnav-group">
                  <button
                    type="button"
                    className={`ax-topnav-link${g.items.some((i) => location.pathname.startsWith(i.to)) ? ' active' : ''}`}
                    aria-haspopup="menu"
                    aria-expanded={openGroup === g.group}
                    onClick={() => setOpenGroup(openGroup === g.group ? null : g.group)}
                  >
                    <span>{g.group}</span>
                    <ChevronDown size={13} aria-hidden />
                  </button>
                  {openGroup === g.group && (
                    <div className="ax-topnav-menu" role="menu">
                      {g.items.map(({ to, label, icon: Icon }) => (
                        <NavLink key={to} to={to} className="ax-topnav-menu-item" role="menuitem">
                          <Icon size={15} aria-hidden />
                          <span>{label}</span>
                        </NavLink>
                      ))}
                    </div>
                  )}
                </div>
              ),
            )}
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
            <button type="button" className="ax-icon-btn ax-menu-toggle" onClick={() => setDrawer(!drawer)} aria-label={drawer ? 'Close menu' : 'Open menu'} aria-expanded={drawer}>
              {drawer ? <X size={20} aria-hidden /> : <Menu size={20} aria-hidden />}
            </button>
          </div>
        </div>

        {drawer && (
          <nav className="ax-drawer" aria-label="Main navigation">
            {groups.map((g) => (
              <div key={g.group} className="ax-drawer-group">
                <div className="ax-nav-caption">{g.group}</div>
                {g.items.map(({ to, label, icon: Icon }) => (
                  <NavLink key={to} to={to} className="ax-drawer-link">
                    <Icon size={16} aria-hidden />
                    <span>{label}</span>
                  </NavLink>
                ))}
              </div>
            ))}
          </nav>
        )}
      </header>

      <div className="ax-subbar">
        <div className="ax-subbar-inner">
          <nav aria-label="Breadcrumb" className="ax-breadcrumb">
            <Link to="/">SIG Workforce</Link>
            <ChevronRight size={13} aria-hidden />
            <span className="ax-breadcrumb-current">{current?.label ?? (location.pathname === '/view-as' ? 'View as' : 'Home')}</span>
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
