import { useCallback, useEffect, useState } from 'react';
import { Navigate, NavLink, Route, Routes, useNavigate } from 'react-router-dom';
import { api, ApiError } from './api';
import { AuthContext, type Role, type User } from './auth';
import Login from './pages/Login';
import MyAttendance from './pages/MyAttendance';
import Reports from './pages/Reports';
import Corrections from './pages/Corrections';
import Leave from './pages/Leave';
import Admin from './pages/Admin';
import Audit from './pages/Audit';
import Kiosk from './pages/Kiosk';
import People from './pages/People';
import Register from './pages/Register';
import { LOGO_URL } from './branding';

const NAV: { to: string; label: string; roles: Role[] }[] = [
  { to: '/me', label: 'My attendance', roles: ['officer', 'supervisor', 'hr', 'admin', 'auditor'] },
  { to: '/reports', label: 'Reports', roles: ['supervisor', 'hr', 'admin', 'auditor'] },
  { to: '/corrections', label: 'Corrections', roles: ['officer', 'supervisor', 'hr'] },
  { to: '/leave', label: 'Leave & duty', roles: ['hr', 'admin'] },
  { to: '/people', label: 'People & credentials', roles: ['hr', 'admin'] },
  { to: '/admin', label: 'Administration', roles: ['admin'] },
  { to: '/audit', label: 'Audit trail', roles: ['admin', 'auditor'] },
];

export default function App() {
  return (
    <Routes>
      {/* The kiosk is a separate full-screen app authenticated by its device token. */}
      <Route path="/kiosk" element={<Kiosk />} />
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

  const links = NAV.filter((item) => item.roles.includes(user.role));
  const home = { officer: '/me', admin: '/admin', hr: '/people' }[user.role as string] ?? '/reports';

  return (
    <AuthContext.Provider value={{ user, logout }}>
      <header className="topbar">
        <img src={LOGO_URL} alt="" className="topbar-logo" />
        <div className="topbar-title">
          <strong>Attendance</strong>
          <span className="badge">Development</span>
        </div>
        <nav aria-label="Main">
          {links.map((item) => (
            <NavLink key={item.to} to={item.to}>
              {item.label}
            </NavLink>
          ))}
        </nav>
        <div className="topbar-user">
          <span>
            {user.display_name} <small>({user.role})</small>
          </span>
          <button className="link" onClick={logout}>
            Sign out
          </button>
        </div>
      </header>
      <main className="page">
        <Routes>
          <Route path="/me" element={<MyAttendance />} />
          <Route path="/reports" element={<Guard roles={['supervisor', 'hr', 'admin', 'auditor']}><Reports /></Guard>} />
          <Route path="/corrections" element={<Guard roles={['officer', 'supervisor', 'hr']}><Corrections /></Guard>} />
          <Route path="/leave" element={<Guard roles={['hr', 'admin']}><Leave /></Guard>} />
          <Route path="/people" element={<Guard roles={['hr', 'admin']}><People /></Guard>} />
          <Route path="/admin" element={<Guard roles={['admin']}><Admin /></Guard>} />
          <Route path="/audit" element={<Guard roles={['admin', 'auditor']}><Audit /></Guard>} />
          <Route path="*" element={<Navigate to={home} replace />} />
        </Routes>
      </main>
      <footer className="footer">
        Development environment with synthetic data only. Times are Solomon Islands time (Pacific/Guadalcanal).
      </footer>
    </AuthContext.Provider>
  );
}

function Guard({ roles, children }: { roles: Role[]; children: JSX.Element }) {
  return (
    <AuthContext.Consumer>
      {(ctx) => (ctx && roles.includes(ctx.user.role) ? children : <Navigate to="/me" replace />)}
    </AuthContext.Consumer>
  );
}
