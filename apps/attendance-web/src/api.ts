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
    // Always same-origin: behind Cloudflare Access the CF_Authorization cookie
    // must reach the edge, or Access answers with a redirect to its login page.
    // The kiosk API is stateless and ignores cookies.
    credentials: 'same-origin',
    redirect: 'manual',
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    cache: 'no-store',
  });
  // The API never redirects; a redirect means an edge login (Cloudflare Access) expired.
  if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
    throw new ApiError(response.status, 'ACCESS_EXPIRED');
  }
  return parse(response);
}

export const dailyPdfUrl = (params: URLSearchParams) => `${BASE}/reports/attendance.pdf?${params}`;
export const csvUrl = (params: URLSearchParams) => `${BASE}/reports/attendance.csv?${params}`;
export const summaryPdfUrl = (params: URLSearchParams) => `${BASE}/reports/summary.pdf?${params}`;
export const summaryCsvUrl = (params: URLSearchParams) => `${BASE}/reports/summary.csv?${params}`;
/** path: /me/performance or /people/{id}/performance */
export const performancePdfUrl = (path: string, params: URLSearchParams) => `${BASE}${path}.pdf?${params}`;
export const absenceDocumentUrl = (reasonId: number, documentId: number) => `${BASE}/absence-reasons/${reasonId}/documents/${documentId}`;

/** POST a multipart form (file uploads), same-origin, with the CSRF token. */
export async function upload<T = any>(path: string, form: FormData): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const token = xsrfToken();
  if (token) headers['X-XSRF-TOKEN'] = token;
  const response = await fetch(BASE + path, { method: 'POST', headers, credentials: 'same-origin', redirect: 'manual', body: form, cache: 'no-store' });
  if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
    throw new ApiError(response.status, 'ACCESS_EXPIRED');
  }
  return parse(response);
}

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
  ABSENCE_OVERLAP: 'A reason is already given (or waiting for a decision) for some of these days. Withdraw it first, or choose other dates.',
  TOO_MANY_ATTEMPTS: 'Too many attempts. Wait a few minutes and try again.',
  UNAUTHENTICATED: 'Your session has ended. Sign in again.',
  VIEW_ONLY: 'You are viewing as another role, so nothing can be changed. Exit the view first.',
  FORBIDDEN: 'You do not have permission for this action.',
  CSRF_TOKEN_INVALID: 'The page expired. Reload and try again.',
  ACCESS_EXPIRED: 'Your sign-in to the site has expired. Reload the page and sign in again.',
  SELF_ENTRY_NOT_ALLOWED: 'You cannot record or approve your own attendance.',
  ALREADY_DECIDED: 'This request has already been decided.',
  SAME_REVIEWER: 'You rejected this clock-in before it was reopened. Another reviewer must decide it.',
  NOT_REJECTED: 'This clock-in is not rejected, so there is nothing to reopen.',
  EVENT_ALREADY_CORRECTED: 'That event has already been corrected.',
  NO_EMPLOYEE_RECORD: 'This account is not linked to an employee record.',
  WEB_CLOCK_OFF: 'Clocking in and out on the web is not turned on. Use the kiosk.',
  STAFF_RECORD_INACTIVE: 'Your staff record is not active. Ask HR.',
  SITE_HAS_KIOSKS: 'A kiosk is still in use at this site. Disable it first.',
  SITE_NEEDED: 'This site is needed for web clock-ins. Add another site first, or ask the server administrator which site web clock-ins use.',
  SITE_DELETED: 'The site of this kiosk was deleted. Restore it under Deleted items first.',
  NO_SITE: 'No work site is set up for web clock-ins. Ask the administrator.',
  PROMPT_EXPIRED: 'That took too long. Please try again.',
  CANNOT_CHANGE_OWN_ACCOUNT: 'You cannot change your own role or unit, or disable your own account.',
  SUPER_ADMIN_ONLY: 'Only the Administrator can do this.',
  LAST_ADMINISTRATOR: 'This is the last active Administrator account: add or enable another Administrator first.',
  OUTSIDE_YOUR_ORGANISATION: 'That is outside the ministry, division or unit assigned to you.',
  PLACE_IN_A_UNIT_FIRST: 'Choose a unit to place this person in.',
  PAYROLL_DUPLICATE: 'This payroll file for the same pay period is already there.',
  PAYROLL_NO_NUMBER_COLUMN: 'The file has no employee number column.',
  ACTING_OVERLAP: 'This supervisor already has a stand-in for some of those days. Cancel it first or choose other dates.',
  ACTING_NOT_ACTIVE: 'This stand-in has already ended or been cancelled.',
  NAME_IN_USE: 'Another role now uses that name or code. Rename it first, then restore.',
  NOT_IN_ENTRA: 'This person is not in Microsoft Entra ID, so choose their supervisor here.',
  // Registration and credentials
  REGISTRATION_DISABLED: 'Self-registration is not available.',
  USERNAME_TAKEN: 'That username is already in use. Reject the request and ask the officer to choose another.',
  EMPLOYEE_HAS_ACCOUNT: 'This employee already has an account.',
  EMPLOYEE_INACTIVE: 'This employee is not active, so no credential or account can be issued.',
  CLAIMS_INCOMPLETE: 'The employee record has no department. Complete the record before issuing a credential.',
  ISSUER_UNAVAILABLE: 'The credential issuer is unavailable. Try again shortly.',
  SELF_SERVICE_DISABLED: 'Ask HR to issue your credential.',
  // Employee photos
  OWN_PHOTO_NOT_ALLOWED: 'You cannot take or confirm your own photo.',
  NO_PHOTO: 'There is no photo waiting for this employee.',
  // Printed QR cards
  OWN_CARD_NOT_ALLOWED: 'You cannot print your own card. Ask another HR officer.',
  PHOTO_REQUIRED: 'This employee needs an approved photo before a card can be printed.',
  CARD_NOT_ACTIVE: 'This card is no longer active.',
  CARD_KEY_RETIRED: 'This card was signed with a retired key. Print a new card instead.',
  // Organisation and schedules
  UNIT_LOOP: 'A unit cannot be placed under itself or one of its own sub-units.',
  UNIT_IN_USE: 'This unit still has active staff or sub-units. Move them first.',
  UNIT_FROM_SOURCE: "This person's unit comes from the HR registry or Microsoft Entra ID. Change it there.",
  SUPERVISOR_LOOP: 'That would make a loop: the chosen supervisor already reports to this person.',
  OWN_RECORD_NOT_ALLOWED: 'You cannot change your own placement. Ask another HR officer.',
  DEFAULT_REQUIRED: 'There must be a default schedule. Make another schedule the default instead.',
  SCHEDULE_IN_USE: 'This schedule is in use (or is the default), so it cannot be switched off.',
  HOLIDAY_EXISTS: 'This holiday is already in the list.',
  // Leave
  NO_WORKING_DAYS: 'Those dates have no working days in your schedule (days off and public holidays do not count).',
  NOT_RETURNED: 'This request is no longer waiting for your correction. Reload the page.',
  OUTSIDE_NOTICE_DATES: 'These dates are outside the Outlook absence this request is linked to.',
  LEAVE_OVERLAP: 'You already have leave, or a request waiting, on some of those days.',
  INSUFFICIENT_BALANCE: 'Not enough leave left for those dates.',
  LEAVE_TYPE_INACTIVE: 'This kind of leave is no longer offered.',
  SAME_DECIDER: 'You gave the supervisor decision on this request. Another HR officer must give the HR decision.',
  CANCEL_BY_HR: 'Approved leave can only be cancelled by HR. Ask HR to cancel it.',
  CANCEL_THE_REQUEST: 'This leave came from a request. Cancel the request instead.',
  // Microsoft Entra ID
  ENTRA_DISABLED: 'Microsoft sign-in is not configured yet.',
  NO_GROUPS_FOR_UNIT: 'No Entra ID group is attached to your units. Attach one on the Organisation page.',
  GROUP_NOT_READABLE: 'The group could not be read from Microsoft Graph. The app registration needs the GroupMember.Read.All permission (application, admin consent).',
  GROUP_PAUSED: 'This group is paused. Turn it on again to sync it.',
  ENTRA_CANCELLED: 'Microsoft sign-in was cancelled.',
  ENTRA_FAILED: 'Microsoft sign-in failed. Try again.',
  ENTRA_STATE_INVALID: 'The Microsoft sign-in expired or was interrupted. Try again.',
  ENTRA_UNAVAILABLE: 'Microsoft sign-in is unavailable. Try again shortly.',
  EMPLOYEE_DISABLED: 'This staff record has been disabled by HR. HR can enable it again on the People page.',
  CANNOT_CHANGE_OWN_RECORD: 'You cannot disable or delete your own staff record.',
  DISABLE_FIRST: 'Disable the staff record first, then delete it.',
  ALREADY_IN_THAT_STATE: 'The staff record is already in that state.',
  ENTRA_NOT_EMPLOYEE: 'Your Microsoft account is not linked to an employee: it has no SIG employee number, HR has not recorded your work email, or you are not in the attendance group. Contact HR.',
  ENTRA_NO_ACCOUNT: 'There is no attendance account for this Microsoft account. Contact HR.',
  ENTRA_ACCOUNT_DISABLED: 'Your attendance account is disabled. Contact HR.',
  TOKEN_EXCHANGE_FAILED: 'Microsoft sign-in could not be completed. Try again.',
  ID_TOKEN_INVALID: 'Microsoft sign-in could not be verified. Try again.',
  GRAPH_UNAVAILABLE: 'Microsoft Graph is unavailable or the app lacks permission. Check the app registration.',
};

/** Message for an error code passed in the URL (e.g. after a Microsoft sign-in). */
export const messageFor = (code: string) => MESSAGES[code] ?? `Sign-in failed (${code}).`;
