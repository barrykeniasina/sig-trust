// Background exchange with the server: send queued clock-ins, refresh what the tablet needs
// to work offline (card keys and refused cards) and the terminal details.
import { ApiError, call } from './api';
import type { TrustList } from './card';
import { getValue, loadSettings, markAttempt, markSent, prune, queued, setValue } from './store';

/** Photos make clock-ins ~50 KB each: small batches keep each request quick on mobile data. */
const BATCH = 5;
const TRUST_EVERY_MS = 10 * 60_000;

export interface Terminal {
  terminal: string;
  site: string;
  timezone: string;
}

export interface SyncState {
  online: boolean;
  lastContact: string | null; // ISO time of the last successful request
  lastError: string | null;
  clockSkewSeconds: number | null;
}

let running: Promise<SyncState> | null = null;

/** One pass. Safe to call often: concurrent calls share the same pass. */
export function syncNow(force = false): Promise<SyncState> {
  running ??= pass(force).finally(() => {
    running = null;
  });
  return running;
}

async function pass(force: boolean): Promise<SyncState> {
  const previous = (await getValue<SyncState>('sync')) ?? { online: false, lastContact: null, lastError: null, clockSkewSeconds: null };
  const settings = await loadSettings();
  if (!settings) return previous;
  const state: SyncState = { ...previous };
  try {
    const lastTrust = await getValue<number>('trust_fetched_at');
    if (force || !lastTrust || Date.now() - lastTrust > TRUST_EVERY_MS) {
      const [trust, terminal] = await Promise.all([
        call<TrustList>(settings, 'GET', '/cards/trust'),
        call<Terminal>(settings, 'GET', '/terminal'),
      ]);
      await setValue('trust', trust);
      await setValue('terminal', terminal);
      await setValue('trust_fetched_at', Date.now());
    }
    for (;;) {
      const batch = await queued(BATCH);
      if (batch.length === 0) break;
      await markAttempt(batch.map((b) => b.id));
      const send = () => call<{ results: any[]; clock_skew_seconds: number }>(settings, 'POST', '/card-clock-ins', {
        sent_at: new Date().toISOString(),
        events: batch.map((b) => ({
          id: b.id,
          token: b.token,
          action: b.action,
          occurred_at: b.occurred_at,
          photo: b.photo,
          face_result: b.face_result,
          face_score: b.face_score,
          offline: b.offline === 1,
        })),
      }, 60000);
      let response;
      try {
        response = await send();
      } catch (e) {
        // A batch the server cannot accept at all (422) would block the queue forever:
        // set it aside as refused. Anything else (offline, 5xx, 401) is retried later.
        if (e instanceof ApiError && e.status === 422) {
          for (const b of batch) await markSent(b.id, { id: b.id, outcome: 'refused', reason: 'INVALID_REQUEST' });
          continue;
        }
        throw e;
      }
      for (const r of response.results) await markSent(r.id, r);
      state.clockSkewSeconds = response.clock_skew_seconds;
      if (batch.length < BATCH) break;
    }
    await prune();
    state.online = true;
    state.lastContact = new Date().toISOString();
    state.lastError = null;
  } catch (e) {
    state.online = false;
    state.lastError = e instanceof ApiError ? e.code : String(e);
  }
  await setValue('sync', state);
  return state;
}
