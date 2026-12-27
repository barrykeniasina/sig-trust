import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, describeError, messageFor } from '../api';
import type { User } from '../auth';
import Notice from '../components/Notice';
import { LOGO_URL } from '../branding';

interface Options {
  entra: boolean;
  self_registration: boolean;
}

export default function Login({ onSignedIn }: { onSignedIn: (user: User) => void }) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState(() => {
    const code = new URLSearchParams(window.location.search).get('sso_error');
    return code ? messageFor(code) : '';
  });
  const [busy, setBusy] = useState(false);
  const [options, setOptions] = useState<Options>({ entra: false, self_registration: false });
  const [loaded, setLoaded] = useState(false);
  // With Microsoft sign-in, the username and password fields are behind a link.
  const [showPassword, setShowPassword] = useState(false);

  useEffect(() => {
    api<Options>('/auth/options')
      .then(setOptions)
      .catch(() => undefined)
      .finally(() => setLoaded(true));
    // Drop ?sso_error from the address bar so a reload does not repeat the message.
    const url = new URL(window.location.href);
    if (url.searchParams.has('sso_error')) {
      url.searchParams.delete('sso_error');
      window.history.replaceState(window.history.state, '', url);
    }
  }, []);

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
      <div className="card login-card">
        <img src={LOGO_URL} alt="SIG Workforce" className="login-logo" />
        <h1>Sign in to SIG Workforce</h1>
        <p className="muted">
          Check your attendance, apply for leave and track your requests. Reviewers can also see which requests need their approval.
        </p>
        <Notice kind="error">{error}</Notice>
        {options.entra && (
          <>
            <a className="microsoft" href="/attendance/api/v1/auth/entra/redirect">
              <MicrosoftLogo /> Sign in with Microsoft
            </a>
            {!showPassword && (
              <p className="login-links">
                <button type="button" className="link" onClick={() => setShowPassword(true)}>
                  Sign in with a username and password
                </button>
              </p>
            )}
          </>
        )}
        {loaded && (!options.entra || showPassword) && (
          <>
          {options.entra && <div className="sso-divider">or use a username and password</div>}
          <form onSubmit={submit}>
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
          </form>
          </>
        )}
        {options.self_registration && (
          <p className="login-links">
            {options.entra ? 'No Workforce or government Microsoft account?' : 'New to SIG Workforce?'}{' '}
            <Link to="/register">Request an account</Link>
          </p>
        )}
      </div>
    </div>
  );
}

function MicrosoftLogo() {
  return (
    <svg width="18" height="18" viewBox="0 0 21 21" aria-hidden="true">
      <rect x="1" y="1" width="9" height="9" fill="#f25022" />
      <rect x="11" y="1" width="9" height="9" fill="#7fba00" />
      <rect x="1" y="11" width="9" height="9" fill="#00a4ef" />
      <rect x="11" y="11" width="9" height="9" fill="#ffb900" />
    </svg>
  );
}
