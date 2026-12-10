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
 * A printed QR card at ID-1 size (85.6 x 54 mm, like a bank card), with the approved photo.
 * Printing shows only the card, at its real size, in the top-left corner of the page:
 * print on card stock and cut along the border, or use a card printer.
 */
export default function PrintedCard({ card, photoUrl, onClose }: { card: PrintableCard; photoUrl: string; onClose: () => void }) {
  const [qr, setQr] = useState('');

  useEffect(() => {
    // Margin 1 module: the card's white background is the rest of the quiet zone.
    QRCode.toDataURL(card.token, { errorCorrectionLevel: 'M', margin: 1, width: 480 }).then(setQr);
  }, [card.token]);

  return (
    <section className="photo-panel" aria-label={`QR card for ${card.display_name}`}>
      <h2>QR card: {card.display_name}</h2>
      <p className="hint">
        Card {card.number}, valid until {card.expires_on}. Printing a new card cancels the previous one. The QR holds a signed card
        number, not personal details.
      </p>
      <div className="print-card">
        <div className="print-card-band">
          <img src={LOGO_URL} alt="" />
          <div>
            <strong>SIG Employee Card</strong>
            <span>{card.organisation}</span>
          </div>
        </div>
        <div className="print-card-body">
          <img className="print-card-photo" src={photoUrl} alt={`Photo of ${card.display_name}`} />
          <div className="print-card-details">
            <strong className="print-card-name">{card.display_name}</strong>
            <span>No. {card.employee_id}</span>
            {card.department && <span>{card.department}</span>}
            {card.division && <span>{card.division}</span>}
          </div>
          {qr && <img className="print-card-qr" src={qr} alt="Card QR code" />}
        </div>
        <div className="print-card-foot">
          <span>Card {card.number}</span>
          <span>Valid until {card.expires_on}</span>
        </div>
      </div>
      <p className="camera-actions">
        <button className="primary" onClick={() => window.print()} disabled={!qr}>
          Print card
        </button>
        <button className="secondary" onClick={onClose}>
          Close
        </button>
      </p>
    </section>
  );
}
