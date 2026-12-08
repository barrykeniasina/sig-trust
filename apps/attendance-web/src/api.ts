// Same-origin JSON client for the attendance API (/attendance/api/v1).
const BASE = '/attendance/api/v1';

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    public fields: Record<string, string[]> = {},
  ) {
    super(code);
  }
}

function xsrfToken(): string | undefined {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : undefined;
}

async function parse(response: Response) {
  if (response.status === 204) return null;
  const text = await response.text();
  let body: any = null;
  try {
    body = text ? JSON.parse(text) : null;
  } catch {
    body = null;
  }
  if (!response.ok) {
    const code = body?.error ?? (response.status === 422 ? 'VALIDATION_FAILED' : `HTTP_${response.status}`);
    throw new ApiError(response.status, code, body?.errors ?? {});
  }
  return body;
}

export async function api<T = any>(path: string, options: { method?: string; body?: unknown; token?: string } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (options.body !== undefined) headers['Content-Type'] = 'application/json';
  if (options.token) {
    headers.Authorization = `Bearer ${options.token}`;
  } else if (options.method && options.method !== 'GET') {
    const token = xsrfToken();
    if (token) headers['X-XSRF-TOKEN'] = token;
  }
  const response = await fetch(BASE + path, {
    method: options.method ?? 'GET',
    headers,
    credentials: options.token ? 'omit' : 'same-origin',
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    cache: 'no-store',
  });
  return parse(response);
}

export const csvUrl = (params: URLSearchParams) => `${BASE}/reports/attendance.csv?${params}`;

/** Human message for an API error, including the first validation message. */
export function describeError(error: unknown): string {
  if (error instanceof ApiError) {
    const first = Object.values(error.fields)[0]?.[0];
    if (first) return first;
    return MESSAGES[error.code] ?? `Request failed (${error.code}).`;
  }
  return 'The service could not be reached. Check the connection and try again.';
}

const MESSAGES: Record<string, string> = {
  INVALID_CREDENTIALS: 'Username or password is incorrect.',
  TOO_MANY_ATTEMPTS: 'Too many attempts. Wait a few minutes and try again.',
  UNAUTHENTICATED: 'Your session has ended. Sign in again.',
  FORBIDDEN: 'You do not have permission for this action.',
  CSRF_TOKEN_INVALID: 'The page expired. Reload and try again.',
  SELF_ENTRY_NOT_ALLOWED: 'You cannot record or approve your own attendance.',
  ALREADY_DECIDED: 'This request has already been decided.',
  EVENT_ALREADY_CORRECTED: 'That event has already been corrected.',
  NO_EMPLOYEE_RECORD: 'This account is not linked to an employee record.',
  CANNOT_CHANGE_OWN_ACCOUNT: 'You cannot disable your own account.',
};
