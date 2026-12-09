import { useEffect, useState } from 'react';
import QRCode from 'qrcode';

export interface Offer {
  offer_uri: string;
  tx_code: string;
  expires_in: number;
  display_name: string;
}

/** A single-use wallet credential offer: QR code, transaction code and countdown. */
export default function CredentialOffer({ offer, onClose }: { offer: Offer; onClose: () => void }) {
  const [qr, setQr] = useState('');
  const [expiresAt] = useState(() => Date.now() + offer.expires_in * 1000);
  const [now, setNow] = useState(Date.now());

  useEffect(() => {
    QRCode.toDataURL(offer.offer_uri, { errorCorrectionLevel: 'M', margin: 2, width: 320 }).then(setQr);
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [offer.offer_uri]);

  const left = Math.max(0, Math.round((expiresAt - now) / 1000));
  const expired = left === 0;

  return (
    <div className="offer" role="dialog" aria-label="Credential offer">
      <h3>SIG Employee Credential for {offer.display_name}</h3>
      {expired ? (
        <p className="notice notice-error">This offer has expired. Create a new one.</p>
      ) : (
        <>
          <ol className="offer-steps">
            <li>Open <strong>SIG Trust Wallet</strong> on the phone and tap <strong>+</strong> (add card), then scan this code.</li>
            <li>
              When the wallet asks for the <strong>transaction code</strong>, enter the one-time code below (not the employee
              number). Each new offer has a new code.
            </li>
          </ol>
          {qr && <img src={qr} alt="Credential offer QR code" className="offer-qr" />}
          <p className="offer-code">
            Transaction code: <code>{offer.tx_code}</code>
          </p>
          <p className="hint">
            Valid for {Math.floor(left / 60)}:{String(left % 60).padStart(2, '0')} and usable once. A wrong code uses up the offer.
          </p>
        </>
      )}
      <button className="secondary" onClick={onClose}>
        Close
      </button>
    </div>
  );
}
