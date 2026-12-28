import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError, api, describeError } from '../api';
import Notice from './Notice';

/** GET /me/clock (1.1.25). */
interface ClockState {
  enabled: boolean;
  allowed: boolean;
  reason: string | null;
  address: string;
  network: 'onsite' | 'remote' | 'unknown';
  last: { type: 'IN' | 'OUT'; time: string; source: string } | null;
  next: 'IN' | 'OUT';
  prompt: { id: string; direction: 'left' | 'right' } | null;
  has_reference_photo: boolean;
}

const SOURCE: Record<string, string> = { web: 'on the web', card: 'at the kiosk', credential: 'at the kiosk', manual: 'by HR', correction: 'by correction' };
const NETWORK: Record<ClockState['network'], string> = {
  onsite: 'On site',
  remote: 'Remote (VPN)',
  unknown: 'Network not known yet',
};

/** Square JPEG for the face check, NOT mirrored: "left" is the officer's own left on the server. */
const SIZE = 480;
function frame(v: HTMLVideoElement): string {
  const side = Math.min(v.videoWidth, v.videoHeight);
  const canvas = document.createElement('canvas');
  canvas.width = SIZE;
  canvas.height = SIZE;
  canvas.getContext('2d')!.drawImage(v, (v.videoWidth - side) / 2, (v.videoHeight - side) / 2, side, side, 0, 0, SIZE, SIZE);
  return canvas.toDataURL('image/jpeg', 0.8);
}

type Step = 'idle' | 'front' | 'turn' | 'sending';

/** Seconds to read the direction and turn the head before the second photo is taken by itself. */
const TURN_SECONDS = 4;

/**
 * Web clock-in and clock-out with photos (docs/web-clock-and-location.md, phase A): one photo
 * facing the camera, then one with the head turned to the side shown. One click: the second is
 * taken by itself after a countdown. Recorded as on site, remote (VPN) or unknown network. A photo that is not a clear match still counts and goes to a
 * supervisor's photo check. Hidden when web clock-in is not turned on.
 */
export default function WebClock({ onClocked }: { onClocked: () => void }) {
  const [state, setState] = useState<ClockState | null>(null);
  const [type, setType] = useState<'IN' | 'OUT'>('IN');
  const [step, setStep] = useState<Step>('idle');
  const [front, setFront] = useState('');
  const [ready, setReady] = useState(false);
  const [count, setCount] = useState(TURN_SECONDS);
  const [done, setDone] = useState('');
  const [error, setError] = useState('');
  const video = useRef<HTMLVideoElement>(null);
  const stream = useRef<MediaStream | null>(null);

  const refresh = useCallback(async () => {
    try {
      setState(await api<ClockState>('/me/clock'));
    } catch {
      setState(null);
    }
  }, []);

  const stopCamera = useCallback(() => {
    stream.current?.getTracks().forEach((t) => t.stop());
    stream.current = null;
  }, []);

  useEffect(() => {
    refresh();
    return stopCamera;
  }, [refresh, stopCamera]);

  // Attach the camera once the <video> is on screen.
  useEffect(() => {
    if ((step === 'front' || step === 'turn') && video.current && stream.current && video.current.srcObject !== stream.current) {
      video.current.srcObject = stream.current;
      video.current.play().catch(() => undefined);
    }
  }, [step]);

  // The second photo: count down, then take it and send both.
  useEffect(() => {
    if (step !== 'turn') return;
    if (count > 0) {
      const timer = setTimeout(() => setCount(count - 1), 1000);
      return () => clearTimeout(timer);
    }
    const v = video.current;
    if (v?.videoWidth && stream.current?.active) {
      send(front, frame(v));
    } else {
      cancel();
      setError('The camera stopped before the second photo. Please try again.');
    }
    // send and cancel only use what this step already has.
  }, [step, count]);

  if (!state?.enabled) return null;

  async function begin(t: 'IN' | 'OUT') {
    if (state?.last?.type === t && !window.confirm(`You are already clocked ${t === 'IN' ? 'in' : 'out'} (${state.last.time}). Clock ${t === 'IN' ? 'in' : 'out'} again?`)) return;
    setType(t);
    setDone('');
    setError('');
    setFront('');
    setReady(false);
    if (!navigator.mediaDevices?.getUserMedia) {
      setError('This browser cannot use a camera. Use the kiosk or your QR card.');
      return;
    }
    try {
      stream.current = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
      setStep('front');
    } catch (e) {
      setError(
        e instanceof DOMException && e.name === 'NotAllowedError'
          ? 'Camera permission was refused. Allow the camera in the browser and try again, or use the kiosk.'
          : 'No camera was found. Use the kiosk or your QR card.',
      );
    }
  }

  function cancel() {
    stopCamera();
    setStep('idle');
  }

  function snap() {
    const v = video.current;
    if (!v || !v.videoWidth) return;
    const jpeg = frame(v);
    if (step === 'front' && state?.prompt) {
      setFront(jpeg);
      setCount(TURN_SECONDS);
      setStep('turn');
      return;
    }
    send(jpeg, null);
  }

  async function send(photo: string, turnPhoto: string | null) {
    stopCamera();
    setStep('sending');
    try {
      const r = await api<ClockState & { time: string; duplicate: boolean; review: string }>('/me/clock', {
        method: 'POST',
        body: { type, photo, turn_photo: turnPhoto, prompt_id: state?.prompt?.id ?? null },
      });
      setState(r);
      const word = type === 'IN' ? 'in' : 'out';
      setDone(
        r.duplicate
          ? `Already recorded at ${r.time}.`
          : `Clocked ${word} at ${r.time}.${r.review === 'needs_review' ? ' A supervisor will check the photo.' : ''}`,
      );
      onClocked();
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'PROMPT_EXPIRED' ? 'That took too long. Please try again.' : describeError(e));
      refresh();
    } finally {
      setStep('idle');
    }
  }

  const status = state.last
    ? `Clocked ${state.last.type === 'IN' ? 'in' : 'out'} at ${state.last.time} ${SOURCE[state.last.source] ?? ''}`.trim()
    : 'Not clocked in today';
  const turnText = state.prompt?.direction === 'left' ? 'LEFT' : 'RIGHT';

  return (
    <section className="card clock-card" aria-label="Clock in and out">
      <div className="clock-head">
        <div className="clock-status">
          <strong>{status}</strong>
          {state.allowed ? (
            <small className="muted">
              This computer: <span className={`net net-${state.network}`}>{NETWORK[state.network]}</span>. Clock in and out here with a photo, or at the
              kiosk.
            </small>
          ) : (
            <small className="muted">{describeError(new ApiError(403, state.reason ?? 'FORBIDDEN'))}</small>
          )}
          {state.allowed && !state.has_reference_photo && (
            <small className="muted">You have no confirmed photo on record yet, so a supervisor checks each web clock-in.</small>
          )}
        </div>
        {step === 'idle' && (
          <div className="actions">
            <button type="button" className={state.next === 'IN' ? 'primary' : 'secondary'} disabled={!state.allowed} onClick={() => begin('IN')}>
              Clock in
            </button>
            <button type="button" className={state.next === 'OUT' ? 'primary' : 'secondary'} disabled={!state.allowed} onClick={() => begin('OUT')}>
              Clock out
            </button>
          </div>
        )}
      </div>
      <Notice kind="success">{done}</Notice>
      <Notice kind="error">{error}</Notice>

      {(step === 'front' || step === 'turn') && (
        <div className="clock-camera">
          <p className="clock-instruction" role="status">
            {step === 'front' ? (
              <>
                Look straight at the camera with your face in the circle, then choose <strong>Take photo</strong>.
                {state.prompt && ' Then turn your head when asked: the second photo is taken by itself.'}
              </>
            ) : (
              <>
                Turn your head to your <strong>{turnText}</strong> and hold still. The photo is taken by itself.
              </>
            )}
          </p>
          <div className="camera-live">
            <video ref={video} className="camera-frame mirrored" playsInline muted onPlaying={() => setReady(true)} />
            <div className="camera-guide" aria-hidden="true" />
            {step === 'turn' && (
              // The picture is mirrored, so the officer's left is on the left of the screen.
              <div className={`camera-turn camera-turn-${state.prompt?.direction}`} aria-hidden="true">
                <span>{state.prompt?.direction === 'left' ? '←' : '→'}</span>
                <strong>{count || ''}</strong>
              </div>
            )}
          </div>
          <div className="camera-actions">
            {step === 'front' && (
              <button type="button" className="primary" disabled={!ready} onClick={snap}>
                {ready ? 'Take photo' : 'Starting camera…'}
              </button>
            )}
            <button type="button" className="secondary" onClick={cancel}>
              Cancel
            </button>
          </div>
          <small className="muted">The photos are kept for 90 days for the attendance check, then deleted.</small>
        </div>
      )}
      {step === 'sending' && <p className="muted">Recording…</p>}
    </section>
  );
}
