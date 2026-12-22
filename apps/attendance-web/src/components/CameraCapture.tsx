import { useCallback, useEffect, useRef, useState } from 'react';

/** Square JPEG sent to the API: large enough for face matching, small enough to upload quickly. */
const SIZE = 480;
const QUALITY = 0.85;

/** Centre-crop any image or video frame to a SIZE x SIZE JPEG data URL. */
function toJpeg(source: CanvasImageSource, width: number, height: number, mirror: boolean): string {
  const side = Math.min(width, height);
  const canvas = document.createElement('canvas');
  canvas.width = SIZE;
  canvas.height = SIZE;
  const ctx = canvas.getContext('2d')!;
  if (mirror) {
    // The preview is mirrored like a mirror; save the photo the same way the person saw it.
    ctx.translate(SIZE, 0);
    ctx.scale(-1, 1);
  }
  ctx.drawImage(source, (width - side) / 2, (height - side) / 2, side, side, 0, 0, SIZE, SIZE);
  return canvas.toDataURL('image/jpeg', QUALITY);
}

/**
 * Takes a face photo with the device camera, or from a file when there is no camera
 * (or permission is refused). Calls onChange with a JPEG data URL, or '' after "Retake".
 * liveOnly: no file choice, so the photo is of the person at the camera (officer self-service).
 */
export default function CameraCapture({ value, onChange, facing = 'user', liveOnly = false }: {
  value: string;
  onChange: (dataUrl: string) => void;
  facing?: 'user' | 'environment';
  liveOnly?: boolean;
}) {
  const video = useRef<HTMLVideoElement>(null);
  const stream = useRef<MediaStream | null>(null);
  const [state, setState] = useState<'idle' | 'starting' | 'live' | 'unavailable'>('idle');
  const [error, setError] = useState('');

  const stop = useCallback(() => {
    stream.current?.getTracks().forEach((t) => t.stop());
    stream.current = null;
  }, []);

  useEffect(() => stop, [stop]);

  async function start() {
    setError('');
    if (!navigator.mediaDevices?.getUserMedia) {
      setState('unavailable');
      return;
    }
    setState('starting');
    try {
      stream.current = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: facing, width: { ideal: 1280 }, height: { ideal: 720 } },
        audio: false,
      });
      setState('live');
    } catch (e) {
      setState('unavailable');
      setError(
        e instanceof DOMException && e.name === 'NotAllowedError'
          ? `Camera permission was refused. Allow the camera in the browser${liveOnly ? ' and try again' : ', or choose a photo file below'}.`
          : liveOnly ? 'No camera was found. Use a phone or a computer with a camera.' : 'No camera was found. Choose a photo file below.',
      );
    }
  }

  // Attach the stream once the <video> element is on screen.
  useEffect(() => {
    if (state === 'live' && video.current && stream.current) {
      video.current.srcObject = stream.current;
      video.current.play().catch(() => undefined);
    }
  }, [state]);

  function snap() {
    const v = video.current;
    if (!v || !v.videoWidth) return;
    onChange(toJpeg(v, v.videoWidth, v.videoHeight, facing === 'user'));
    stop();
    setState('idle');
  }

  function fromFile(file: File | undefined) {
    if (!file) return;
    setError('');
    if (file.size > 15 * 1024 * 1024) {
      setError('That file is too large. Use a photo under 15 MB.');
      return;
    }
    // A data URL, not a blob: URL: the site's Content-Security-Policy allows data: images only.
    const reader = new FileReader();
    reader.onload = () => {
      const img = new Image();
      img.onload = () => {
        if (Math.min(img.naturalWidth, img.naturalHeight) < 240) setError('That photo is too small. Use a larger one.');
        else onChange(toJpeg(img, img.naturalWidth, img.naturalHeight, false));
      };
      img.onerror = () => setError('That file is not a photo this browser can read. Use a JPEG or PNG.');
      img.src = String(reader.result);
    };
    reader.onerror = () => setError('That file could not be read.');
    reader.readAsDataURL(file);
  }

  if (value) {
    return (
      <div className="camera">
        <img src={value} alt="Photo taken" className="camera-frame" />
        <div className="camera-actions">
          <button type="button" className="secondary" onClick={() => { onChange(''); start(); }}>
            Retake
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="camera">
      {state === 'live' ? (
        <div className="camera-live">
          <video ref={video} className={`camera-frame${facing === 'user' ? ' mirrored' : ''}`} playsInline muted />
          <div className="camera-guide" aria-hidden="true" />
        </div>
      ) : (
        <div className="camera-frame camera-placeholder">
          {state === 'starting' ? 'Starting the camera…' : 'Face the camera in good light, without a hat or sunglasses.'}
        </div>
      )}
      {error && <p className="field-error" role="alert">{error}</p>}
      <div className="camera-actions">
        {state === 'live' ? (
          <button type="button" className="primary" onClick={snap}>
            Take photo
          </button>
        ) : state !== 'unavailable' ? (
          <button type="button" className="primary" onClick={start} disabled={state === 'starting'}>
            Open camera
          </button>
        ) : null}
        {liveOnly ? (
          state === 'unavailable' && (
            <button type="button" className="secondary" onClick={start}>
              Try the camera again
            </button>
          )
        ) : (
          <label className="file-fallback">
            {state === 'unavailable' ? 'Choose a photo' : 'Or choose a photo file'}
            <input type="file" accept="image/jpeg,image/png" capture={facing} onChange={(e) => fromFile(e.target.files?.[0])} />
          </label>
        )}
      </div>
    </div>
  );
}
