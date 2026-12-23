import { useState } from 'react';
import { api, describeError } from '../api';
import CredentialOffer, { type Offer } from './CredentialOffer';
import Notice from './Notice';
import { GET_ADDRESS, useQr, useWalletApp } from '../pages/GetWallet';

/** Officer self-service: put the SIG Employee Credential into SIG Identity. */
export default function WalletCard() {
  const [offer, setOffer] = useState<Offer | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const wallet = useWalletApp();
  const getQr = useQr(GET_ADDRESS, 280);

  async function request() {
    setBusy(true);
    setError('');
    try {
      setOffer(await api<Offer>('/me/credential-offer', { method: 'POST' }));
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card">
      <h2>Clock in with your phone</h2>
      <p>
        Add your SIG Employee Credential to <strong>SIG Identity</strong>, then scan the code on the attendance kiosk to clock in
        and out. Open this page on a computer so you can scan the code with your phone.
      </p>
      <Notice kind="error">{error}</Notice>
      {offer ? (
        <CredentialOffer offer={offer} onClose={() => setOffer(null)} />
      ) : (
        <button className="primary" onClick={request} disabled={busy}>
          {busy ? 'Preparing…' : 'Get my wallet credential'}
        </button>
      )}
      {wallet?.available && (
        <div className="wallet-get">
          {getQr && <img src={getQr} alt={`QR code for ${GET_ADDRESS}`} />}
          <div>
            <p>
              <strong>Don't have SIG Identity?</strong> Scan to install it on your Android phone.
            </p>
            <p className="muted">
              Or open <strong>{GET_ADDRESS.replace(/^https:\/\//, '')}</strong> in the phone's browser.
            </p>
          </div>
        </div>
      )}
    </section>
  );
}
