// Calls to the attendance API as a registered kiosk (terminal token).
import type { Settings } from './store';

export class ApiError extends Error {
  constructor(public status: number, public code: string) {
    super(code);
  }
}

export async function call<T = any>(settings: Settings, method: 'GET' | 'POST', path: string, body?: unknown, timeoutMs = 15000): Promise<T> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    Authorization: `Bearer ${settings.token}`,
  };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  // The public attendance address is behind Cloudflare Access: a service token lets the
  // tablet through without a browser login.
  if (settings.accessClientId && settings.accessClientSecret) {
    headers['CF-Access-Client-Id'] = settings.accessClientId;
    headers['CF-Access-Client-Secret'] = settings.accessClientSecret;
  }
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const response = await fetch(`${settings.server.replace(/\/+$/, '')}/attendance/api/v1${path}`, {
      method,
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
      signal: controller.signal,
      redirect: 'manual',
    });
    // React Native follows redirects whatever `redirect` says: a Cloudflare Access login
    // arrives as a 200 HTML page from cloudflareaccess.com, not as a 302.
    if ((response.status >= 300 && response.status < 400) || /cloudflareaccess\.com/.test(response.url ?? '')) {
      throw new ApiError(response.status, 'ACCESS_LOGIN_REQUIRED');
    }
    const text = await response.text();
    let json: any = null;
    try {
      json = text ? JSON.parse(text) : null;
    } catch {
      throw new ApiError(response.status, response.ok ? 'ACCESS_LOGIN_REQUIRED' : `HTTP_${response.status}`);
    }
    // Some 4xx carry a useful result (e.g. 410 for an expired wallet session).
    if (!response.ok && !(response.status === 410 && json)) {
      throw new ApiError(response.status, json?.error ?? `HTTP_${response.status}`);
    }
    return json as T;
  } catch (e) {
    if (e instanceof ApiError) throw e;
    throw new ApiError(0, 'OFFLINE');
  } finally {
    clearTimeout(timer);
  }
}

export const MESSAGES: Record<string, string> = {
  OFFLINE: 'The server cannot be reached.',
  TERMINAL_UNAUTHORISED: 'This terminal token is not valid. Register the kiosk again.',
  TERMINAL_DISABLED: 'This kiosk has been disabled in Administration.',
  ACCESS_LOGIN_REQUIRED: 'The server asked for a Cloudflare Access login: add the Access service token in settings.',
  VERIFIER_UNAVAILABLE: 'The wallet check is unavailable. Use your QR card.',
};

export const describe = (e: unknown) =>
  e instanceof ApiError ? MESSAGES[e.code] ?? `Request failed (${e.code}).` : 'Something went wrong.';
