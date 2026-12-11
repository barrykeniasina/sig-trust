// SIG Kiosk: attendance tablet app (stage 3 of docs/qr-card-face-check-and-offline-kiosk.md).
//
// Officers tap IN or OUT, then either show their printed QR card to the camera (works
// offline: the card is checked on the tablet, a photo is taken, the clock-in is queued in
// SQLite and sent when the network is back) or use SIG Trust Wallet (online only).
import { useCallback, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator,
  Image,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
  useWindowDimensions,
} from 'react-native';
import { StatusBar } from 'expo-status-bar';
import { CameraView, useCameraPermissions } from 'expo-camera';
import { useKeepAwake } from 'expo-keep-awake';
import * as Crypto from 'expo-crypto';
import QRCode from 'react-native-qrcode-svg';
import { ApiError, call, describe } from './src/api';
import { checkCard, REFUSAL_TEXT } from './src/card';
import { takeFacePhoto } from './src/photo';
import { checkFace, loadFaceModels, type FaceResult } from './src/face';
import { counts, enqueue, getTrust, getValue, loadSettings, result as storedResult, saveSettings, wipe, type Settings } from './src/store';
import { syncNow, type SyncState, type Terminal } from './src/sync';

const NAVY = '#0b2a5e';
const YELLOW = '#fcd116';
const GREEN = '#1b7a3d';
const RED = '#b42318';
const SYNC_EVERY_MS = 15_000;

type Action = 'IN' | 'OUT';
type Screen =
  | { name: 'loading' }
  | { name: 'setup' }
  | { name: 'home' }
  | { name: 'scan'; action: Action }
  | { name: 'photo'; action: Action; token: string; employeeId: string }
  | { name: 'done'; action: Action; employeeId: string; id: string }
  | { name: 'refused'; message: string }
  | { name: 'wallet'; action: Action }
  | { name: 'settings' };

export default function App() {
  useKeepAwake();
  const [screen, setScreen] = useState<Screen>({ name: 'loading' });
  const [settings, setSettings] = useState<Settings | null>(null);
  const [sync, setSync] = useState<SyncState | null>(null);
  const [terminal, setTerminal] = useState<Terminal | null>(null);
  const [queue, setQueue] = useState({ queued: 0, sent: 0, refused: 0 });

  const refresh = useCallback(async (force = false) => {
    const state = await syncNow(force);
    setSync(state);
    setTerminal(await getValue<Terminal>('terminal'));
    setQueue(await counts());
    return state;
  }, []);

  useEffect(() => {
    loadSettings().then(async (s) => {
      setSettings(s);
      setScreen(s ? { name: 'home' } : { name: 'setup' });
      if (s) {
        loadFaceModels().catch(() => {}); // ready before the first clock-in
        setTerminal(await getValue<Terminal>('terminal'));
        setSync(await getValue<SyncState>('sync'));
        refresh();
      }
    });
  }, [refresh]);

  useEffect(() => {
    if (!settings) return;
    const timer = setInterval(() => refresh(), SYNC_EVERY_MS);
    return () => clearInterval(timer);
  }, [settings, refresh]);

  // Stable across renders: the 15 s sync re-renders this component, and screens with timers
  // or a wallet session must not restart because onClose changed.
  const home = useCallback(() => setScreen({ name: 'home' }), []);

  let body: React.ReactNode;
  switch (screen.name) {
    case 'loading':
      body = <ActivityIndicator size="large" color={NAVY} />;
      break;
    case 'setup':
      body = (
        <Setup
          onSaved={async (s) => {
            setSettings(s);
            await refresh(true);
            home();
          }}
        />
      );
      break;
    case 'home':
      body = <Home onAction={(action) => setScreen({ name: 'scan', action })} />;
      break;
    case 'scan':
      body = (
        <ScanCard
          action={screen.action}
          online={!!sync?.online}
          onCard={(token, employeeId) => setScreen({ name: 'photo', action: screen.action, token, employeeId })}
          onRefused={(message) => setScreen({ name: 'refused', message })}
          onWallet={() => setScreen({ name: 'wallet', action: screen.action })}
          onCancel={home}
        />
      );
      break;
    case 'photo':
      body = (
        <Photo
          employeeId={screen.employeeId}
          onPhoto={async (photo, face) => {
            const id = Crypto.randomUUID();
            await enqueue({
              id,
              token: screen.token,
              action: screen.action,
              occurred_at: new Date().toISOString(),
              photo,
              face_result: face.result,
              face_score: face.score,
              offline: sync?.online ? 0 : 1,
              employee_id: screen.employeeId,
            });
            setScreen({ name: 'done', action: screen.action, employeeId: screen.employeeId, id });
            refresh();
          }}
          onCancel={home}
        />
      );
      break;
    case 'done':
      body = <Done action={screen.action} employeeId={screen.employeeId} id={screen.id} onClose={home} />;
      break;
    case 'refused':
      body = <Refused message={screen.message} onClose={home} />;
      break;
    case 'wallet':
      body = settings && <Wallet settings={settings} action={screen.action} onClose={home} />;
      break;
    case 'settings':
      body = settings && (
        <SettingsScreen
          settings={settings}
          sync={sync}
          queue={queue}
          terminal={terminal}
          onSync={() => refresh(true)}
          onUnregister={async () => {
            await wipe();
            setSettings(null);
            setTerminal(null);
            setSync(null);
            setScreen({ name: 'setup' });
          }}
          onClose={home}
        />
      );
      break;
  }

  return (
    <View style={styles.root}>
      <StatusBar style="light" hidden />
      <Header
        terminal={terminal}
        online={sync?.online}
        queued={queue.queued}
        // Hidden door to the settings: hold the title for three seconds.
        onLongPress={() => settings && setScreen({ name: 'settings' })}
      />
      <View style={styles.body}>{body}</View>
    </View>
  );
}

function Header({ terminal, online, queued, onLongPress }: { terminal: Terminal | null; online?: boolean; queued: number; onLongPress: () => void }) {
  return (
    <View style={styles.header}>
      <Pressable onLongPress={onLongPress} delayLongPress={3000} style={styles.headerTitle}>
        <Image source={require('./assets/sig-trust-logo.png')} style={styles.logo} />
        <View>
          <Text style={styles.headerText}>SIG Smart Attendance</Text>
          {terminal && <Text style={styles.headerSub}>{terminal.site} · {terminal.terminal}</Text>}
        </View>
      </Pressable>
      <View style={styles.headerStatus}>
        <View style={[styles.dot, { backgroundColor: online ? '#3ccf6e' : '#f0a020' }]} />
        <Text style={styles.headerSub}>
          {online ? 'Online' : 'Offline'}
          {queued > 0 ? ` · ${queued} to send` : ''}
        </Text>
      </View>
    </View>
  );
}

function Home({ onAction }: { onAction: (a: Action) => void }) {
  const [clock, setClock] = useState(new Date());
  useEffect(() => {
    const timer = setInterval(() => setClock(new Date()), 1000);
    return () => clearInterval(timer);
  }, []);
  return (
    <View style={styles.center}>
      <Text style={styles.clock}>{clock.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</Text>
      <Text style={styles.date}>{clock.toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long' })}</Text>
      <View style={styles.actions}>
        <BigButton label="IN" color={GREEN} onPress={() => onAction('IN')} />
        <BigButton label="OUT" color={NAVY} onPress={() => onAction('OUT')} />
      </View>
      <Text style={styles.hint}>Tap IN or OUT, then show your QR card to the camera.</Text>
    </View>
  );
}

function BigButton({ label, color, onPress }: { label: string; color: string; onPress: () => void }) {
  return (
    <Pressable onPress={onPress} style={({ pressed }) => [styles.bigButton, { backgroundColor: color, opacity: pressed ? 0.8 : 1 }]}>
      <Text style={styles.bigButtonText}>{label}</Text>
    </Pressable>
  );
}

function Button({ label, onPress, kind = 'primary', disabled }: { label: string; onPress: () => void; kind?: 'primary' | 'secondary' | 'danger'; disabled?: boolean }) {
  const colors = { primary: [NAVY, '#fff'], secondary: ['#fff', NAVY], danger: ['#fff', RED] }[kind];
  return (
    <Pressable
      onPress={onPress}
      disabled={disabled}
      style={({ pressed }) => [styles.button, { backgroundColor: colors[0], borderColor: colors[1] === '#fff' ? colors[0] : colors[1], opacity: disabled ? 0.4 : pressed ? 0.8 : 1 }]}
    >
      <Text style={[styles.buttonText, { color: colors[1] }]}>{label}</Text>
    </Pressable>
  );
}

/** Ask for the camera once; explain if it was refused. */
function useCamera() {
  const [permission, request] = useCameraPermissions();
  useEffect(() => {
    if (permission && !permission.granted && permission.canAskAgain) request();
  }, [permission, request]);
  return permission;
}

function ScanCard({ action, online, onCard, onRefused, onWallet, onCancel }: {
  action: Action;
  online: boolean;
  onCard: (token: string, employeeId: string) => void;
  onRefused: (message: string) => void;
  onWallet: () => void;
  onCancel: () => void;
}) {
  const permission = useCamera();
  const handled = useRef(false);
  // Go back to the start if nobody shows a card.
  useEffect(() => {
    const timer = setTimeout(onCancel, 30_000);
    return () => clearTimeout(timer);
  }, [onCancel]);

  const scanned = async ({ data }: { data: string }) => {
    if (handled.current) return;
    handled.current = true;
    const check = checkCard(data, await getTrust());
    if (check.ok) onCard(data.trim(), check.claims.sub);
    else onRefused(REFUSAL_TEXT[check.reason] ?? 'This card cannot be used.');
  };

  return (
    <View style={styles.center}>
      <Text style={styles.title}>Clock {action}: show your QR card</Text>
      {permission?.granted ? (
        <CameraView
          style={styles.camera}
          facing="front"
          barcodeScannerSettings={{ barcodeTypes: ['qr'] }}
          onBarcodeScanned={scanned}
        />
      ) : (
        <Text style={styles.hint}>The kiosk needs the camera. Allow it in Android settings.</Text>
      )}
      <Text style={styles.hint}>Hold the card about 20 cm from the camera.</Text>
      <View style={styles.row}>
        {online && <Button label="Use SIG Trust Wallet instead" kind="secondary" onPress={onWallet} />}
        <Button label="Cancel" kind="secondary" onPress={onCancel} />
      </View>
    </View>
  );
}

const FACE_TRIES = 3;

/**
 * Countdown, photo, face check against the card holder's template. A match is recorded at
 * once; no face or no match asks to try again (up to 3 photos), then records it anyway for
 * HR to check: the agreed rule is "needs review", never "refuse".
 */
function Photo({
  employeeId,
  onPhoto,
  onCancel,
}: {
  employeeId: string;
  onPhoto: (dataUrl: string, face: { result: FaceResult; score: number | null }) => void;
  onCancel: () => void;
}) {
  const camera = useRef<CameraView>(null);
  const [count, setCount] = useState(3);
  const [ready, setReady] = useState(false);
  const [checking, setChecking] = useState(false);
  const [error, setError] = useState('');
  const taken = useRef(false);
  const tries = useRef(0);
  const done = useRef(onPhoto);
  done.current = onPhoto;

  useEffect(() => {
    if (!ready) return;
    if (count === 0) {
      if (taken.current) return;
      taken.current = true;
      (async () => {
        let photo: string;
        try {
          photo = await takeFacePhoto(camera.current);
        } catch {
          setError('The photo could not be taken. Try again.');
          taken.current = false;
          setCount(3);
          return;
        }
        setChecking(true);
        let face: { result: FaceResult; score: number | null };
        try {
          face = await checkFace(photo, employeeId, await getTrust());
        } catch {
          face = { result: 'not_checked', score: null }; // the server checks it anyway
        }
        setChecking(false);
        tries.current += 1;
        if (face.result === 'match' || face.result === 'not_checked' || tries.current >= FACE_TRIES) {
          done.current(photo, face);
          return;
        }
        setError(
          face.result === 'no_face'
            ? 'No face found. Come a little closer and look straight at the camera.'
            : 'Your face does not match the card. Remove glasses or a cap, look straight at the camera.',
        );
        taken.current = false;
        setCount(3);
      })();
      return;
    }
    const timer = setTimeout(() => setCount((c) => c - 1), 1000);
    return () => clearTimeout(timer);
  }, [count, ready, employeeId]);

  return (
    <View style={styles.center}>
      <Text style={styles.title}>{checking ? 'Checking your face…' : 'Look at the camera'}</Text>
      <View>
        <CameraView ref={camera} style={styles.camera} facing="front" onCameraReady={() => setReady(true)} />
        {count > 0 && !checking && <Text style={styles.countdown}>{count}</Text>}
      </View>
      {error ? (
        <Text style={[styles.hint, { color: RED }]}>
          {error} (try {tries.current + 1} of {FACE_TRIES})
        </Text>
      ) : (
        <Text style={styles.hint}>Your face is compared with the photo HR took for your card.</Text>
      )}
      <Button label="Cancel" kind="secondary" onPress={onCancel} />
    </View>
  );
}

function Done({ action, employeeId, id, onClose }: { action: Action; employeeId: string; id: string; onClose: () => void }) {
  const [server, setServer] = useState<any>(null);
  useEffect(() => {
    // Show the server's answer if it arrives quickly (online); otherwise it is queued.
    const poll = setInterval(async () => setServer(await storedResult(id)), 700);
    const close = setTimeout(onClose, 6000);
    return () => {
      clearInterval(poll);
      clearTimeout(close);
    };
  }, [id, onClose]);
  const refused = server?.outcome === 'refused';
  return (
    <Pressable style={styles.center} onPress={onClose}>
      <Text style={[styles.resultIcon, { color: refused ? RED : GREEN }]}>{refused ? '✕' : '✓'}</Text>
      <Text style={styles.title}>
        {refused ? 'Not recorded' : `${action === 'IN' ? 'Clocked IN' : 'Clocked OUT'}`}
      </Text>
      <Text style={styles.resultName}>{server?.display_name ?? employeeId}</Text>
      <Text style={styles.hint}>
        {refused
          ? REFUSAL_TEXT[server.reason] ?? 'This card cannot be used.'
          : server
            ? server.outcome === 'duplicate'
              ? 'Already recorded a moment ago.'
              : 'Recorded.'
            : 'Saved on this kiosk. It is sent as soon as the network is available.'}
      </Text>
    </Pressable>
  );
}

function Refused({ message, onClose }: { message: string; onClose: () => void }) {
  useEffect(() => {
    const timer = setTimeout(onClose, 6000);
    return () => clearTimeout(timer);
  }, [onClose]);
  return (
    <Pressable style={styles.center} onPress={onClose}>
      <Text style={[styles.resultIcon, { color: RED }]}>✕</Text>
      <Text style={styles.title}>Not recorded</Text>
      <Text style={styles.hint}>{message}</Text>
    </Pressable>
  );
}

/** Clock-in with SIG Trust Wallet: the same verifier session as the web kiosk (online only). */
function Wallet({ settings, action, onClose }: { settings: Settings; action: Action; onClose: () => void }) {
  const [session, setSession] = useState<{ id: string; qr: string } | null>(null);
  const [state, setState] = useState<any>(null);
  const [error, setError] = useState('');
  const { width, height } = useWindowDimensions();
  // One verifier session per visit to this screen. Re-renders (the 15 s sync, new props) must
  // not start a new one: the wallet answers the session in the QR it scanned.
  const close = useRef(onClose);
  close.current = onClose;
  const { server, token } = settings;

  useEffect(() => {
    const onClose = () => close.current();
    let stop = false;
    let timer: ReturnType<typeof setTimeout>;
    (async () => {
      try {
        const created = await call(settings, 'POST', '/verification-sessions', { action });
        if (stop) return;
        setSession({ id: created.session_id ?? created.id, qr: created.qr });
        const poll = async () => {
          try {
            const s = await call(settings, 'GET', `/verification-sessions/${created.session_id ?? created.id}`);
            if (stop) return;
            setState(s);
            if (s.state === 'pending') timer = setTimeout(poll, 1500);
            else timer = setTimeout(onClose, 6000);
          } catch (e) {
            if (!stop) timer = setTimeout(poll, 3000);
          }
        };
        poll();
      } catch (e) {
        setError(describe(e));
        timer = setTimeout(onClose, 6000);
      }
    })();
    return () => {
      stop = true;
      clearTimeout(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- settings fields listed; see above
  }, [server, token, action]);

  if (error) return <Refused message={error} onClose={onClose} />;
  if (state && state.state !== 'pending') {
    const ok = state.state === 'completed';
    return (
      <Pressable style={styles.center} onPress={onClose}>
        <Text style={[styles.resultIcon, { color: ok ? GREEN : RED }]}>{ok ? '✓' : '✕'}</Text>
        <Text style={styles.title}>{ok ? (action === 'IN' ? 'Clocked IN' : 'Clocked OUT') : 'Not recorded'}</Text>
        {state.display_name && <Text style={styles.resultName}>{state.display_name}</Text>}
        {!ok && <Text style={styles.hint}>{state.state === 'expired' ? 'The code expired.' : 'The wallet could not be verified.'}</Text>}
      </Pressable>
    );
  }
  return (
    <View style={styles.center}>
      <Text style={styles.title}>Clock {action}: scan with SIG Trust Wallet</Text>
      {session ? (
        <View style={styles.qrBox}>
          <QRCode value={session.qr} size={Math.min(width, height) * 0.5} quietZone={12} />
        </View>
      ) : (
        <ActivityIndicator size="large" color={NAVY} />
      )}
      <Button label="Cancel" kind="secondary" onPress={onClose} />
    </View>
  );
}

/** First start: scan the setup code from Administration, or type the details. */
function Setup({ onSaved }: { onSaved: (s: Settings) => void }) {
  const permission = useCamera();
  const [scanning, setScanning] = useState(false);
  const [form, setForm] = useState<Settings>({ server: 'https://trust-attendance.support-si.quest', token: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const handled = useRef(false);

  const save = async (s: Settings) => {
    setBusy(true);
    setError('');
    try {
      await call(s, 'GET', '/terminal');
      await saveSettings(s);
      onSaved(s);
    } catch (e) {
      setError(describe(e));
    } finally {
      setBusy(false);
    }
  };

  const scanned = ({ data }: { data: string }) => {
    if (handled.current) return;
    handled.current = true;
    setScanning(false);
    try {
      const code = JSON.parse(data);
      if (code.sigkiosk !== 1 || typeof code.server !== 'string' || typeof code.token !== 'string') throw new Error();
      const next = { ...form, server: code.server, token: code.token };
      setForm(next);
      save(next);
    } catch {
      setError('That is not a SIG Kiosk setup code. Create one in Administration → Kiosk terminals.');
    }
  };

  return (
    <ScrollView contentContainerStyle={styles.form}>
      <Text style={styles.title}>Set up this kiosk</Text>
      <Text style={styles.hint}>
        In the attendance portal, Administration → Kiosk terminals, register a terminal and open "Set up the SIG Kiosk tablet
        app". Then scan its code here.
      </Text>
      {scanning && permission?.granted ? (
        <CameraView style={styles.camera} facing="back" barcodeScannerSettings={{ barcodeTypes: ['qr'] }} onBarcodeScanned={scanned} />
      ) : (
        <Button label="Scan setup code" onPress={() => { handled.current = false; setScanning(true); }} />
      )}
      <Text style={styles.label}>Server address</Text>
      <TextInput style={styles.input} value={form.server} onChangeText={(server) => setForm({ ...form, server })} autoCapitalize="none" autoCorrect={false} />
      <Text style={styles.label}>Terminal token</Text>
      <TextInput style={styles.input} value={form.token} onChangeText={(token) => setForm({ ...form, token })} autoCapitalize="none" autoCorrect={false} secureTextEntry />
      <Text style={styles.label}>Cloudflare Access service token (only if the address is behind Access)</Text>
      <TextInput style={styles.input} placeholder="Client ID" value={form.accessClientId ?? ''} onChangeText={(accessClientId) => setForm({ ...form, accessClientId })} autoCapitalize="none" autoCorrect={false} />
      <TextInput style={styles.input} placeholder="Client secret" value={form.accessClientSecret ?? ''} onChangeText={(accessClientSecret) => setForm({ ...form, accessClientSecret })} autoCapitalize="none" autoCorrect={false} secureTextEntry />
      {error ? <Text style={[styles.hint, { color: RED }]}>{error}</Text> : null}
      <Button label={busy ? 'Checking…' : 'Save'} onPress={() => save(form)} disabled={busy || !form.server || form.token.length < 32} />
    </ScrollView>
  );
}

function SettingsScreen({ settings, sync, queue, terminal, onSync, onUnregister, onClose }: {
  settings: Settings;
  sync: SyncState | null;
  queue: { queued: number; sent: number; refused: number };
  terminal: Terminal | null;
  onSync: () => Promise<unknown>;
  onUnregister: () => void;
  onClose: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [confirm, setConfirm] = useState(false);
  const [keys, setKeys] = useState<{ keys: number; refused: number; faces: number; at: string | null }>({ keys: 0, refused: 0, faces: 0, at: null });
  useEffect(() => {
    getTrust().then((t) =>
      setKeys({ keys: t?.keys.length ?? 0, refused: t?.refused_cards.length ?? 0, faces: Object.keys(t?.faces ?? {}).length, at: t?.generated_at ?? null }),
    );
  }, [sync]);
  const rows: [string, string][] = [
    ['Server', settings.server],
    ['Terminal', terminal ? `${terminal.terminal} (${terminal.site})` : '—'],
    ['Connection', sync?.online ? 'Online' : `Offline${sync?.lastError ? ` (${sync.lastError})` : ''}`],
    ['Last contact', sync?.lastContact ? new Date(sync.lastContact).toLocaleString() : 'Never'],
    ['Clock difference', sync?.clockSkewSeconds != null ? `${sync.clockSkewSeconds} s` : '—'],
    ['Waiting to send', String(queue.queued)],
    ['Sent (last 7 days)', `${queue.sent} (${queue.refused} refused by the server)`],
    ['Card keys', `${keys.keys} key(s), ${keys.refused} refused card(s), from ${keys.at ? new Date(keys.at).toLocaleString() : 'never'}`],
    ['Face check', `${keys.faces} card holder(s) with a face template`],
  ];
  return (
    <ScrollView contentContainerStyle={styles.form}>
      <Text style={styles.title}>Kiosk settings</Text>
      {rows.map(([k, v]) => (
        <View key={k} style={styles.settingRow}>
          <Text style={styles.settingKey}>{k}</Text>
          <Text style={styles.settingValue}>{v}</Text>
        </View>
      ))}
      <View style={styles.row}>
        <Button label={busy ? 'Syncing…' : 'Sync now'} disabled={busy} onPress={async () => { setBusy(true); await onSync(); setBusy(false); }} />
        <Button label="Back" kind="secondary" onPress={onClose} />
      </View>
      {confirm ? (
        <>
          <Text style={[styles.hint, { color: RED }]}>
            {queue.queued > 0 ? `${queue.queued} clock-in(s) have not been sent and will be lost. ` : ''}Remove this kiosk's
            registration and all its data?
          </Text>
          <View style={styles.row}>
            <Button label="Yes, unregister" kind="danger" onPress={onUnregister} />
            <Button label="No" kind="secondary" onPress={() => setConfirm(false)} />
          </View>
        </>
      ) : (
        <Button label="Unregister this kiosk" kind="danger" onPress={() => setConfirm(true)} />
      )}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: '#f4f6f9' },
  header: { backgroundColor: NAVY, paddingHorizontal: 20, paddingVertical: 12, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  headerTitle: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  logo: { width: 40, height: 40, borderRadius: 6, backgroundColor: '#fff' },
  headerText: { color: '#fff', fontSize: 20, fontWeight: '700' },
  headerSub: { color: '#dfe6f2', fontSize: 14 },
  headerStatus: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  dot: { width: 12, height: 12, borderRadius: 6 },
  body: { flex: 1, padding: 24 },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 18 },
  clock: { fontSize: 72, fontWeight: '700', color: NAVY },
  date: { fontSize: 22, color: '#5b6475' },
  actions: { flexDirection: 'row', gap: 32, marginVertical: 24 },
  bigButton: { width: 220, height: 220, borderRadius: 24, alignItems: 'center', justifyContent: 'center', elevation: 3 },
  bigButtonText: { color: '#fff', fontSize: 56, fontWeight: '800' },
  hint: { fontSize: 18, color: '#5b6475', textAlign: 'center', maxWidth: 640 },
  title: { fontSize: 28, fontWeight: '700', color: NAVY, textAlign: 'center' },
  camera: { width: 420, height: 420, borderRadius: 16, overflow: 'hidden', backgroundColor: '#000' },
  countdown: { position: 'absolute', alignSelf: 'center', top: 150, fontSize: 96, fontWeight: '800', color: YELLOW },
  row: { flexDirection: 'row', gap: 16, flexWrap: 'wrap', justifyContent: 'center' },
  button: { paddingHorizontal: 22, paddingVertical: 14, borderRadius: 10, borderWidth: 2, minWidth: 140, alignItems: 'center' },
  buttonText: { fontSize: 18, fontWeight: '700' },
  resultIcon: { fontSize: 120, fontWeight: '800' },
  resultName: { fontSize: 32, fontWeight: '700', color: '#111' },
  qrBox: { backgroundColor: '#fff', padding: 16, borderRadius: 16 },
  form: { gap: 12, paddingBottom: 40, maxWidth: 720, alignSelf: 'center', width: '100%' },
  label: { fontSize: 16, fontWeight: '600', color: NAVY, marginTop: 8 },
  input: { backgroundColor: '#fff', borderWidth: 1, borderColor: '#c9d1dc', borderRadius: 8, padding: 12, fontSize: 16 },
  settingRow: { flexDirection: 'row', borderBottomWidth: 1, borderBottomColor: '#e1e6ee', paddingVertical: 8, gap: 16 },
  settingKey: { width: 200, fontWeight: '600', color: NAVY },
  settingValue: { flex: 1, color: '#222' },
});
