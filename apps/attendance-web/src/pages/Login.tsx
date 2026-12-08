import { useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import type { User } from '../auth';
import Notice from '../components/Notice';

export default function Login({ onSignedIn }: { onSignedIn: (user: User) => void }) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const result = await api<{ user: User }>('/login', { method: 'POST', body: { username, password } });
      onSignedIn(result.user);
    } catch (e) {
      setError(describeError(e));
      setPassword('');
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="login">
      <form className="card login-card" onSubmit={submit}>
        <img src="/attendance/sig-trust-logo.png" alt="SIG Trust" className="login-logo" />
        <h1>SIG Smart Attendance</h1>
        <p className="muted">Development environment. Synthetic records only.</p>
        <Notice kind="error">{error}</Notice>
        <label>
          Username
          <input value={username} onChange={(e) => setUsername(e.target.value)} autoComplete="username" required autoFocus />
        </label>
        <label>
          Password
          <input type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" required />
        </label>
        <button type="submit" className="primary" disabled={busy}>
          {busy ? 'Signing in…' : 'Sign in'}
        </button>
        <p className="hint">Government sign-in (Entra ID) replaces these development accounts before UAT.</p>
      </form>
    </div>
  );
}
