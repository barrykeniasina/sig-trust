// Local storage on the tablet.
//  - Settings (server address, terminal token, optional Cloudflare Access service token):
//    Android Keystore-backed secure storage.
//  - SQLite: the clock-in queue (each clock-in is written here before anything is sent)
//    and cached server data (card keys, refused cards, terminal details).
import * as SecureStore from 'expo-secure-store';
import * as SQLite from 'expo-sqlite';
import type { TrustList } from './card';

export interface Settings {
  server: string; // e.g. https://trust-attendance.support-si.quest
  token: string; // terminal token from Administration
  accessClientId?: string; // Cloudflare Access service token (optional)
  accessClientSecret?: string;
}

const SETTINGS_KEY = 'sig-kiosk-settings';

export async function loadSettings(): Promise<Settings | null> {
  const raw = await SecureStore.getItemAsync(SETTINGS_KEY);
  return raw ? (JSON.parse(raw) as Settings) : null;
}

export async function saveSettings(settings: Settings): Promise<void> {
  await SecureStore.setItemAsync(SETTINGS_KEY, JSON.stringify(settings));
}

export async function clearSettings(): Promise<void> {
  await SecureStore.deleteItemAsync(SETTINGS_KEY);
}

export interface QueuedClockIn {
  id: string;
  token: string;
  action: 'IN' | 'OUT';
  occurred_at: string;
  photo: string | null; // JPEG data URL; removed once the server has it
  face_result: 'not_checked' | 'match' | 'no_match' | 'no_face';
  face_score: number | null;
  offline: number; // 1 when the tablet had no connection at the time
  employee_id: string;
  status: 'queued' | 'sent';
  result: string | null; // server result (JSON)
  attempts: number;
  created_at: string;
}

let dbPromise: Promise<SQLite.SQLiteDatabase> | null = null;

export function db(): Promise<SQLite.SQLiteDatabase> {
  dbPromise ??= (async () => {
    const database = await SQLite.openDatabaseAsync('sig-kiosk.db');
    await database.execAsync(`
      PRAGMA journal_mode = WAL;
      CREATE TABLE IF NOT EXISTS clock_ins (
        id TEXT PRIMARY KEY NOT NULL,
        token TEXT NOT NULL,
        action TEXT NOT NULL,
        occurred_at TEXT NOT NULL,
        photo TEXT,
        face_result TEXT NOT NULL,
        face_score REAL,
        offline INTEGER NOT NULL DEFAULT 0,
        employee_id TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'queued',
        result TEXT,
        attempts INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL
      );
      CREATE INDEX IF NOT EXISTS ix_clock_ins_status ON clock_ins(status, created_at);
      CREATE TABLE IF NOT EXISTS kv (key TEXT PRIMARY KEY NOT NULL, value TEXT NOT NULL);
    `);
    return database;
  })();
  return dbPromise;
}

export async function enqueue(item: Omit<QueuedClockIn, 'status' | 'result' | 'attempts' | 'created_at'>): Promise<void> {
  const database = await db();
  await database.runAsync(
    `INSERT INTO clock_ins (id, token, action, occurred_at, photo, face_result, face_score, offline, employee_id, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
    [item.id, item.token, item.action, item.occurred_at, item.photo, item.face_result, item.face_score, item.offline,
      item.employee_id, new Date().toISOString()],
  );
}

export async function queued(limit: number): Promise<QueuedClockIn[]> {
  return (await db()).getAllAsync<QueuedClockIn>(
    `SELECT * FROM clock_ins WHERE status = 'queued' ORDER BY created_at LIMIT ?`, [limit]);
}

/** The server has it: keep the result, drop the photo (it is stored on the server). */
export async function markSent(id: string, result: unknown): Promise<void> {
  await (await db()).runAsync(`UPDATE clock_ins SET status = 'sent', result = ?, photo = NULL WHERE id = ?`,
    [JSON.stringify(result), id]);
}

export async function markAttempt(ids: string[]): Promise<void> {
  const database = await db();
  for (const id of ids) await database.runAsync(`UPDATE clock_ins SET attempts = attempts + 1 WHERE id = ?`, [id]);
}

export async function counts(): Promise<{ queued: number; sent: number; refused: number }> {
  const row = await (await db()).getFirstAsync<{ queued: number; sent: number; refused: number }>(
    `SELECT
       SUM(CASE WHEN status = 'queued' THEN 1 ELSE 0 END) AS queued,
       SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent,
       SUM(CASE WHEN status = 'sent' AND result LIKE '%"outcome":"refused"%' THEN 1 ELSE 0 END) AS refused
     FROM clock_ins`);
  return { queued: row?.queued ?? 0, sent: row?.sent ?? 0, refused: row?.refused ?? 0 };
}

export async function result(id: string): Promise<any | null> {
  const row = await (await db()).getFirstAsync<{ result: string | null }>(`SELECT result FROM clock_ins WHERE id = ?`, [id]);
  return row?.result ? JSON.parse(row.result) : null;
}

/** Sent clock-ins are kept a week for the settings screen, then removed. */
export async function prune(): Promise<void> {
  const cutoff = new Date(Date.now() - 7 * 86400_000).toISOString();
  await (await db()).runAsync(`DELETE FROM clock_ins WHERE status = 'sent' AND created_at < ?`, [cutoff]);
}

export async function getValue<T>(key: string): Promise<T | null> {
  const row = await (await db()).getFirstAsync<{ value: string }>(`SELECT value FROM kv WHERE key = ?`, [key]);
  return row ? (JSON.parse(row.value) as T) : null;
}

export async function setValue(key: string, value: unknown): Promise<void> {
  await (await db()).runAsync(`INSERT OR REPLACE INTO kv (key, value) VALUES (?, ?)`, [key, JSON.stringify(value)]);
}

export const getTrust = () => getValue<TrustList>('trust');

/** Forget everything (unregistering the tablet). */
export async function wipe(): Promise<void> {
  await (await db()).execAsync(`DELETE FROM clock_ins; DELETE FROM kv;`);
  await clearSettings();
}
