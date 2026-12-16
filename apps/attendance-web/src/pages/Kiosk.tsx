import { ENV_NAME } from '../environment';
import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import QRCode from 'qrcode';
import { api, ApiError } from '../api';
import { LOGO_URL } from '../branding';

// Registered office kiosk (plan sections 6 and 10). The officer chooses IN or OUT,
// scans the short-lived QR with SIG Trust Wallet and consents in the wallet. The
// kiosk shows a minimal confirmation, then clears it.

const TOKEN_KEY = 'sig-attendance-terminal-token';
const RESULT_SECONDS = 6;
const POLL_MS = 2000;

type Action = 'IN' | 'OUT';
type Screen =
  | { kind: 'setup'; error?: string }
  | { kind: 'idle' }
  | { kind: 'starting'; action: Action }
  | { kind: 'scan'; action: Action; id: string; qr: string; expiresAt: number }
  | { kind: 'success'; action: Action; name: string; time: string; duplicate: boolean }
  | { kind: 'failure'; message: string };

interface SessionBody {
  id: string;
  action: Action;
  state: 'pending' | 'completed' | 'failed' | 'expired';
  seconds_left: number;
  qr?: string;
  failure_code?: string;
  display_name?: string;
  recorded_at_local?: string;
  duplicate?: boolean;
}

const FAILURES: Record<string, string> = {
  SESSION_EXPIRED: 'The code expired before a credential was received. Please start again.',
  WALLET_DECLINED: 'The request was declined in the wallet. Nothing was recorded.',
  WALLET_ERROR: 'The wallet reported a problem. Please try again.',
  CREDENTIAL_EXPIRED: 'Your employee credential has expired. Please contact HR or the ICT helpdesk.',
  CREDENTIAL_REVOKED: 'Your employee credential is no longer valid. Please contact HR.',
  EMPLOYEE_INELIGIBLE: 'Your employment record is not active for attendance. Please contact HR.',
  EMPLOYEE_UNKNOWN: 'Your employee record was not found. Please contact HR.',
  NONCE_MISMATCH: 'The credential was not presented for this session. Please scan the code on this screen.',
  ISSUER_UNTRUSTED: 'This credential was not issued by SIG Trust.',
  EMPLOYEE_ID_NOT_DISCLOSED:
    'Your Employee ID was not shared. In the wallet, open the card on the share screen, tick Employee ID, then share again.',
  HOLDER_BINDING_INVALID: 'This credential could not be confirmed as yours on this phone. Please contact HR to issue it again.',
  VERIFIER_UNAVAILABLE: 'The verification service is unavailable. Use the manual attendance procedure.',
  ACCESS_EXPIRED: 'This kiosk’s sign-in to the site has expired. Reload the page and sign in again.',
  NETWORK: 'The attendance service could not be reached. Check the connection and try again.',
};

export default function Kiosk() {
  const [token, setToken] = useState(() => localStorage.getItem(TOKEN_KEY) ?? '');
  const [site, setSite] = useState<{ terminal: string; site: string } | null>(null);
  const [screen, setScreen] = useState<Screen>(token ? { kind: 'idle' } : { kind: 'setup' });
  const [now, setNow] = useState(Date.now());
  const pollTimer = useRef<number>();

  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 500);
    return () => window.clearInterval(timer);
  }, []);

  const forgetToken = useCallback((error: string) => {
    localStorage.removeItem(TOKEN_KEY);
    setToken('');
    setSite(null);
    setScreen({ kind: 'setup', error });
  }, []);

  // Identify the terminal (and validate the stored token).
  useEffect(() => {
    if (!token) return;
    api<{ terminal: string; site: string }>('/terminal', { token })
      .then(setSite)
      .catch((e) => {
        if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
          forgetToken(e.code === 'TERMINAL_DISABLED' ? 'This terminal has been disabled by an administrator.' : 'The terminal token is not valid.');
        }
      });
  }, [token, forgetToken]);

  const reset = useCallback(() => {
    window.clearTimeout(pollTimer.current);
    setScreen({ kind: 'idle' });
  }, []);

  // Results clear themselves: personal data stays on screen only briefly.
  useEffect(() => {
    if (screen.kind !== 'success' && screen.kind !== 'failure') return;
    const timer = window.setTimeout(reset, RESULT_SECONDS * 1000);
    return () => window.clearTimeout(timer);
  }, [screen, reset]);

  // Polling reads the latest token and handlers through a ref (no stale closures).
  const pollRef = useRef<(id: string) => void>(() => undefined);
  pollRef.current = async (id: string) => {
    try {
      const body = await api<SessionBody>(`/verification-sessions/${id}`, { token });
      if (body.state === 'completed') {
        setScreen({ kind: 'success', action: body.action, name: body.display_name ?? '', time: body.recorded_at_local ?? '', duplicate: !!body.duplicate });
      } else if (body.state === 'failed' || body.state === 'expired') {
        setScreen({ kind: 'failure', message: FAILURES[body.failure_code ?? ''] ?? 'The credential could not be verified. Nothing was recorded.' });
      } else {
        pollTimer.current = window.setTimeout(() => pollRef.current(id), POLL_MS);
      }
    } catch (e) {
      if (e instanceof ApiError && e.status === 410) {
        setScreen({ kind: 'failure', message: FAILURES.SESSION_EXPIRED });
      } else if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
        forgetToken('This terminal is no longer authorised.');
      } else {
        pollTimer.current = window.setTimeout(() => pollRef.current(id), POLL_MS * 2);
      }
    }
  };

  async function start(action: Action) {
    setScreen({ kind: 'starting', action });
    try {
      const body = await api<SessionBody>('/verification-sessions', { method: 'POST', body: { action }, token });
      const qr = await QRCode.toDataURL(body.qr!, { errorCorrectionLevel: 'M', margin: 2, width: 420 });
      setScreen({ kind: 'scan', action, id: body.id, qr, expiresAt: Date.now() + body.seconds_left * 1000 });
      pollTimer.current = window.setTimeout(() => pollRef.current(body.id), POLL_MS);
    } catch (e) {
      const code = e instanceof ApiError ? e.code : 'NETWORK';
      setScreen({ kind: 'failure', message: FAILURES[code] ?? 'Could not start. Please try again.' });
    }
  }

  useEffect(() => () => window.clearTimeout(pollTimer.current), []);

  const clock = new Intl.DateTimeFormat('en-AU', { timeZone: 'Pacific/Guadalcanal', hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(now);
  const date = new Intl.DateTimeFormat('en-AU', { timeZone: 'Pacific/Guadalcanal', weekday: 'long', day: 'numeric', month: 'long' }).format(now);

  if (screen.kind === 'setup') {
    return <KioskSetup error={screen.error} onSave={(t) => { localStorage.setItem(TOKEN_KEY, t); setToken(t); setScreen({ kind: 'idle' }); }} />;
  }

  return (
    <div className="kiosk">
      <header className="kiosk-header">
        <img src={LOGO_URL} alt="SIG TIME" />
        <div>
          <strong>{site?.site ?? '…'}</strong>
          <span>{site?.terminal}</span>
        </div>
        <div className="kiosk-clock" aria-label="Current time">
          <strong>{clock}</strong>
          <span>{date}</span>
        </div>
      </header>

      <main className="kiosk-body" aria-live="polite">
        {screen.kind === 'idle' && (
          <>
            <h1>Clock in or out</h1>
            <p className="kiosk-lead">Choose IN or OUT, then scan the code with SIG Trust Wallet.</p>
            <div className="kiosk-actions">
              <button className="kiosk-in" onClick={() => start('IN')}>
                IN
              </button>
              <button className="kiosk-out" onClick={() => start('OUT')}>
                OUT
              </button>
            </div>
            <p className="kiosk-help">No phone or a problem with the wallet? Ask your supervisor to record a manual entry.</p>
          </>
        )}

        {screen.kind === 'starting' && <p className="kiosk-lead">Preparing code…</p>}

        {screen.kind === 'scan' && (
          <>
            <h1>
              Clock <span className={screen.action === 'IN' ? 'text-in' : 'text-out'}>{screen.action}</span>
            </h1>
            <p className="kiosk-lead">Open SIG Trust Wallet and scan this code. Your attendance is recorded automatically.</p>
            <img className="kiosk-qr" src={screen.qr} alt="Presentation request QR code" />
            <Countdown seconds={Math.max(0, Math.ceil((screen.expiresAt - now) / 1000))} />
            <button className="secondary" onClick={reset}>
              Cancel
            </button>
          </>
        )}

        {screen.kind === 'success' && (
          <div className="kiosk-result kiosk-success" role="status">
            <div className="kiosk-icon" aria-hidden="true">✓</div>
            <h1>
              {screen.duplicate ? 'Already recorded' : `Clocked ${screen.action}`} at {screen.time}
            </h1>
            <p className="kiosk-name">{screen.name}</p>
            {screen.duplicate && <p>Your {screen.action} was already recorded a moment ago. No second entry was made.</p>}
          </div>
        )}

        {screen.kind === 'failure' && (
          <div className="kiosk-result kiosk-failure" role="alert">
            <div className="kiosk-icon" aria-hidden="true">!</div>
            <h1>Not recorded</h1>
            <p>{screen.message}</p>
            <button className="primary" onClick={reset}>
              Start again
            </button>
          </div>
        )}
      </main>
      <footer className="kiosk-footer">Attendance · {ENV_NAME} · No biometric data is collected.</footer>
    </div>
  );
}

function Countdown({ seconds }: { seconds: number }) {
  return (
    <p className={`kiosk-countdown ${seconds <= 10 ? 'urgent' : ''}`}>
      Code expires in <strong>{seconds}</strong> s
    </p>
  );
}

function KioskSetup({ error, onSave }: { error?: string; onSave: (token: string) => void }) {
  const [value, setValue] = useState('');
  function submit(event: FormEvent) {
    event.preventDefault();
    onSave(value.trim());
  }
  return (
    <div className="login">
      <form className="card login-card" onSubmit={submit}>
        <img src={LOGO_URL} alt="SIG TIME" className="login-logo" />
        <h1>Kiosk setup</h1>
        <p className="muted">Enter the terminal token issued when this kiosk was registered (Administration → Kiosk terminals).</p>
        {error && (
          <div className="notice notice-error" role="alert">
            {error}
          </div>
        )}
        <label>
          Terminal token
          <input value={value} onChange={(e) => setValue(e.target.value)} required minLength={32} autoComplete="off" spellCheck={false} />
        </label>
        <button className="primary" type="submit">
          Save
        </button>
        <p className="hint">{ENV_NAME} measure. Production kiosks use managed-device certificates.</p>
      </form>
    </div>
  );
}
