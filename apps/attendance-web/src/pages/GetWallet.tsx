import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import QRCode from 'qrcode';
import { api } from '../api';
import { IDENTITY_LOGO_URL } from '../branding';

/** GET /wallet-app: the SIG Identity APK on this server (1.1.23). */
export interface WalletApp {
  enabled: boolean;
  available: boolean;
  apk: { version: string; size: number; sha256: string; date: string } | null;
  download_url: string | null;
}

/** The short address on posters and QR codes: https://<SIG Workforce host>/get */
export const GET_ADDRESS = `${window.location.origin}/get`;

type Device = 'android' | 'iphone' | 'computer';

function device(): Device {
  const ua = navigator.userAgent;
  if (/Android/i.test(ua)) return 'android';
  // iPadOS reports itself as a Mac; a touch screen gives it away.
  if (/iPhone|iPad|iPod/i.test(ua) || (/Macintosh/i.test(ua) && navigator.maxTouchPoints > 1)) return 'iphone';
  return 'computer';
}

const megabytes = (bytes: number) => `${Math.round(bytes / 1e6)} MB`;

export function useWalletApp() {
  const [info, setInfo] = useState<WalletApp | null>(null);
  useEffect(() => {
    api<WalletApp>('/wallet-app').then(setInfo).catch(() => setInfo({ enabled: false, available: false, apk: null, download_url: null }));
  }, []);
  return info;
}

export function useQr(text: string, width = 320) {
  const [qr, setQr] = useState('');
  useEffect(() => {
    QRCode.toDataURL(text, { errorCorrectionLevel: 'M', margin: 2, width }).then(setQr);
  }, [text, width]);
  return qr;
}

/** "Get SIG Identity": public (no sign-in), opened from a QR code in My attendance or on a poster. */
export default function GetWallet() {
  const info = useWalletApp();
  const [kind, setKind] = useState<Device>(device);
  const qr = useQr(GET_ADDRESS);

  return (
    <div className="login get-wallet">
      <div className="card login-card">
        <img src={IDENTITY_LOGO_URL} alt="" className="login-logo" />
        <h1>Get SIG Identity</h1>
        <p className="muted">The SIG staff wallet, for Solomon Islands Government staff: clock in and out, and show who you are.</p>

        {!info ? (
          <p className="muted">Loading…</p>
        ) : !info.enabled ? (
          <div className="notice notice-info" role="status">
            <p>
              <strong>Install SIG Identity from Company Portal</strong> on your work phone. Ask IT if it is not there.
            </p>
          </div>
        ) : kind === 'android' ? (
          <Android info={info} />
        ) : kind === 'iphone' ? (
          <Iphone />
        ) : (
          <>
            <p>Scan this code with your Android phone to download SIG Identity.</p>
            {qr && <img src={qr} alt={`QR code for ${GET_ADDRESS}`} className="offer-qr get-qr" />}
            <p className="muted">
              Or type <strong>{GET_ADDRESS.replace(/^https:\/\//, '')}</strong> in the phone's browser.
            </p>
          </>
        )}

        <p className="login-links">
          {kind !== 'android' && info?.enabled && (
            <button className="link" onClick={() => setKind('android')}>
              Show the Android download
            </button>
          )}{' '}
          <Link to="/">SIG Workforce</Link>
        </p>
      </div>
    </div>
  );
}

function Android({ info }: { info: WalletApp }) {
  if (!info.available || !info.apk || !info.download_url) {
    return (
      <div className="notice notice-info" role="status">
        <p>SIG Identity is not available on this server yet. Ask HR or IT when it will be.</p>
      </div>
    );
  }
  const apk = info.apk;
  return (
    <>
      <a className="button primary get-download" href={info.download_url} download="SIG-Identity.apk">
        Download SIG Identity
      </a>
      <p className="muted">
        Version {apk.version} · {megabytes(apk.size)}
        {apk.date && ` · ${apk.date}`} · for Android phones
      </p>
      <ol className="get-steps">
        <li>
          <strong>Allow the install, once.</strong> When the phone asks, open <em>Settings</em> and turn on{' '}
          <em>Allow from this source</em> ("Install unknown apps") for your browser, then go back.
        </li>
        <li>
          <strong>Install.</strong> If Play Protect says the app is unknown, choose <em>More details</em> and <em>Install anyway</em>.
          SIG Identity is safe when it comes from this page.
        </li>
        <li>
          <strong>Open SIG Identity</strong> and set the app lock (PIN or fingerprint). Then sign in to SIG Workforce on a computer, open{' '}
          <em>My attendance</em> and choose <em>Get my wallet credential</em> to add your card.
        </li>
      </ol>
      <p className="muted get-rule">Install SIG Identity only from this SIG Workforce page, never from a message or a file someone sends you.</p>
      <details className="get-checksum">
        <summary>For IT staff: checksum</summary>
        <p>
          SHA-256 <code>{apk.sha256}</code>
        </p>
      </details>
    </>
  );
}

function Iphone() {
  return (
    <div className="notice notice-info" role="status">
      <p>
        <strong>There is no SIG Identity app for iPhone yet.</strong>
      </p>
      <p>You can still clock in and out:</p>
      <ul>
        <li>at the attendance kiosk,</li>
        <li>with your printed QR card, or the QR card in My attendance,</li>
        <li>or by signing in to Windows on your work computer.</li>
      </ul>
    </div>
  );
}

/** An A4 poster for notice boards and HR induction: the QR code and the address. */
export function GetWalletPoster() {
  const qr = useQr(GET_ADDRESS, 640);
  return (
    <div className="wallet-poster-page">
      <p className="no-print">
        <button className="primary" onClick={() => window.print()}>
          Print the poster
        </button>{' '}
        <Link to="/get">Back</Link>
      </p>
      <div className="wallet-poster">
        <img src={IDENTITY_LOGO_URL} alt="" className="wallet-poster-logo" />
        <h1>Get SIG Identity</h1>
        <p className="wallet-poster-lead">The SIG staff wallet: clock in and out with your phone.</p>
        {qr && <img src={qr} alt={`QR code for ${GET_ADDRESS}`} className="wallet-poster-qr" />}
        <p className="wallet-poster-address">{GET_ADDRESS.replace(/^https:\/\//, '')}</p>
        <p>Scan with your Android phone's camera, on the SIG network.</p>
        <p className="wallet-poster-small">
          No iPhone app yet: use the kiosk or your QR card. Install SIG Identity only from this address. For Solomon Islands Government
          staff.
        </p>
      </div>
    </div>
  );
}
