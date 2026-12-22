import { useCallback, useEffect, useState } from 'react';
import { api, ApiError, describeError } from '../api';
import CameraCapture from './CameraCapture';
import Notice from './Notice';
import PrintedCard, { type PrintableCard } from './PrintedCard';

const PHOTO_URL = '/attendance/api/v1/me/identity/photo';

interface Identity {
  employee: boolean;
  active?: boolean;
  photo?: { state: 'none' | 'pending' | 'self' | 'confirmed'; taken_at: string | null; face: 'found' | 'not_found' | null };
  card?: { number: string; expires_on: string } | null;
}

const MESSAGES: Record<string, string> = {
  PHOTO_ON_RECORD: 'A photo is already on your record. To change it, ask HR.',
  NO_FACE_FOUND: 'No face was found in that photo. Face the camera in good light, without a hat or sunglasses, and take it again.',
  PHOTO_REQUIRED: 'Take your photo first.',
  CARD_EXISTS: 'You already have a QR card. It is shown below.',
  EMPLOYEE_INACTIVE: 'Your staff record is not active. Ask HR.',
};
const say = (e: unknown) => (e instanceof ApiError && e.code && MESSAGES[e.code]) || describeError(e);

/**
 * Officer self-service (1.1.19): a QR to clock in and out at the kiosk, and the photo the
 * kiosk compares the face with. The QR is the same as the printed card from HR.
 */
export default function QrClockIn() {
  const [me, setMe] = useState<Identity | null>(null);
  const [card, setCard] = useState<PrintableCard | null>(null);
  const [photo, setPhoto] = useState('');
  const [error, setError] = useState('');
  const [info, setInfo] = useState('');
  const [busy, setBusy] = useState(false);
  const [version, setVersion] = useState(0);

  const load = useCallback(() => api<Identity>('/me/identity').then(setMe).catch((e) => setError(say(e))), []);
  useEffect(() => {
    load();
  }, [load]);

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setError('');
    setInfo('');
    try {
      await action();
    } catch (e) {
      setError(say(e));
    } finally {
      setBusy(false);
    }
  }

  const savePhoto = () =>
    run(async () => {
      const r = await api<{ face: string }>('/me/identity/photo', { method: 'POST', body: { photo } });
      setPhoto('');
      setVersion((v) => v + 1);
      setInfo(
        r.face === 'found'
          ? 'Photo saved. You can now create your QR.'
          : 'Photo saved. The face check could not run just now; it will be done shortly. You can create your QR.',
      );
      await load();
    });
  const showQr = () => run(async () => setCard(await api<PrintableCard>('/me/identity/card')));
  const createQr = () =>
    run(async () => {
      setCard(await api<PrintableCard>('/me/identity/card', { method: 'POST' }));
      await load();
    });

  if (!me?.employee) return error ? <Notice kind="error">{error}</Notice> : null;
  const state = me.photo?.state ?? 'none';
  const onRecord = state === 'self' || state === 'confirmed';

  return (
    <section className="card qr-clock">
      <h2>Clock in with QR</h2>
      <p>
        A QR code you can print, save on your phone or take a picture of. Show it to the camera on the attendance kiosk to clock
        in and out. It works like the QR card from HR: it is the same code.
      </p>
      <p className="hint">
        Each time you use it, the kiosk also takes your photo and compares your face with the photo on your record, so only you can
        clock in with your QR. If the faces do not match, the clock-in is still recorded and HR checks it. Keep your QR to
        yourself; if you lose your printed card, ask HR to replace it, which stops the old code.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{info}</Notice>

      <h3>1. Your photo</h3>
      {onRecord ? (
        <div className="qr-photo">
          <img className="thumb-large" src={`${PHOTO_URL}?v=${version}`} alt="Your photo on record" />
          <div>
            {state === 'confirmed' ? (
              <p>
                <span className="status status-active">Confirmed by HR</span> This photo is on your record. To change it, ask HR.
              </p>
            ) : (
              <p>
                <span className="status status-pending">Taken by you</span> Your photo is on your record and the kiosk uses it. Until HR
                confirms it with you in person, your QR clock-ins are checked by HR. To change it, ask HR.
              </p>
            )}
            {me.photo?.face === 'not_found' && (
              <Notice kind="error">The kiosk cannot find a face in this photo. Ask HR to take a new one.</Notice>
            )}
          </div>
        </div>
      ) : (
        <>
          <p>
            HR has no photo of you yet. Take one now with this device's camera: face the camera in good light, without a hat or
            sunglasses. You can take it once; after that only HR can change it. HR will confirm it with you in person.
            {state === 'pending' && ' (This replaces the photo you sent with your account request.)'}
          </p>
          {me.active === false ? (
            <Notice kind="info">Your staff record is not active. Ask HR.</Notice>
          ) : (
            <div className="qr-camera">
              <CameraCapture value={photo} onChange={setPhoto} liveOnly />
              {photo && (
                <p className="camera-actions">
                  <button className="primary" disabled={busy} onClick={savePhoto}>
                    {busy ? 'Saving…' : 'Use this photo'}
                  </button>
                </p>
              )}
            </div>
          )}
        </>
      )}

      <h3>2. Your QR</h3>
      {card ? (
        <PrintedCard card={card} photoUrl={PHOTO_URL} variant="qr" own onClose={() => setCard(null)} />
      ) : me.card ? (
        <p>
          Card {me.card.number}, valid until {me.card.expires_on}.{' '}
          <button className="primary" disabled={busy} onClick={showQr}>
            Show my QR
          </button>
        </p>
      ) : onRecord ? (
        <p>
          You have no QR card yet.{' '}
          <button className="primary" disabled={busy || me.active === false} onClick={createQr}>
            {busy ? 'Creating…' : 'Create my QR'}
          </button>
        </p>
      ) : (
        <p className="hint">Take your photo first; then you can create your QR here.</p>
      )}
    </section>
  );
}
