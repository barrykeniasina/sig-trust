import { useEffect, useState } from 'react';
import QRCode from 'qrcode';
import { LOGO_URL } from '../branding';

export interface PrintableCard {
  card_id: string;
  number: string;
  status: string;
  issued_at: string;
  expires_on: string;
  token: string;
  employee_id: string;
  display_name: string;
  department: string | null;
  division: string | null;
  organisation: string;
}

/**
 * The card's QR as an SVG data URL: vector, so it prints with sharp module edges at any size
 * (a scaled bitmap blurs them, which a tablet's fixed-focus front camera cannot afford).
 * Margin 2 modules; the white around it completes the quiet zone.
 */
function useQr(token: string) {
  const [qr, setQr] = useState('');
  useEffect(() => {
    QRCode.toString(token, { type: 'svg', errorCorrectionLevel: 'M', margin: 2 }).then((svg) =>
      setQr(`data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`),
    );
  }, [token]);
  return qr;
}

/**
 * A printed QR card, 105 x 66 mm (larger than a bank card so the QR is 44 mm wide and the
 * kiosk scans it easily), with the approved photo. Printing shows only the card, at its real
 * size, in the top-left corner of the page: print on card stock and cut along the border.
 *
 * variant "qr": only the QR with the name and card number, large, for the person to take a
 * photo of with their phone (and show it at the kiosk) or to print on plain paper.
 */
export default function PrintedCard({
  card,
  photoUrl,
  variant = 'card',
  own = false,
  onClose,
}: {
  card: PrintableCard;
  photoUrl: string;
  variant?: 'card' | 'qr';
  /** The officer's own QR in My attendance: wording for them, and a picture to save. */
  own?: boolean;
  onClose: () => void;
}) {
  const qr = useQr(card.token);
  const [png, setPng] = useState('');
  useEffect(() => {
    if (own) QRCode.toDataURL(card.token, { errorCorrectionLevel: 'M', margin: 4, width: 720 }).then(setPng);
  }, [own, card.token]);

  return (
    <section className="photo-panel" aria-label={`QR card for ${card.display_name}`}>
      <h2>
        {variant === 'qr' ? 'QR code' : 'QR card'}: {card.display_name}
      </h2>
      <p className="hint">
        Card {card.number}, valid until {card.expires_on}.{own ? '' : ' Printing a new card cancels the previous one.'} The QR holds a signed
        card number, not personal details.
        {variant === 'qr' && !own &&
          ' The person can take a photo of this code with their phone and show it to the kiosk camera (screen brightness up), or print it. It works like their card: cancelling the card stops it too.'}
      </p>
      {variant === 'qr' ? (
        <div className="print-qr">
          {qr && <img src={qr} alt="Card QR code" />}
          <strong>{card.display_name}</strong>
          <span>
            No. {card.employee_id} · Card {card.number}
          </span>
          <span>Valid until {card.expires_on}</span>
        </div>
      ) : (
        <div className="print-card">
          <div className="print-card-band">
            <img src={LOGO_URL} alt="" />
            <div>
              <strong>SIG Employee Card</strong>
              <span>{card.organisation}</span>
            </div>
          </div>
          <div className="print-card-body">
            <div className="print-card-left">
              <img className="print-card-photo" src={photoUrl} alt={`Photo of ${card.display_name}`} />
              <div className="print-card-details">
                <strong className="print-card-name">{card.display_name}</strong>
                <span>No. {card.employee_id}</span>
                {card.department && <span>{card.department}</span>}
                {card.division && <span>{card.division}</span>}
              </div>
            </div>
            {qr && <img className="print-card-qr" src={qr} alt="Card QR code" />}
          </div>
          <div className="print-card-foot">
            <span>Card {card.number}</span>
            <span>Valid until {card.expires_on}</span>
          </div>
        </div>
      )}
      <p className="camera-actions">
        <button className="primary" onClick={() => window.print()} disabled={!qr}>
          {variant === 'qr' ? 'Print QR code' : 'Print card'}
        </button>
        {own && png && (
          <a className="button secondary" href={png} download={`sig-qr-${card.number.replace(/\s+/g, '')}.png`}>
            Save image
          </a>
        )}
        <button className="secondary" onClick={onClose}>
          Close
        </button>
      </p>
    </section>
  );
}
