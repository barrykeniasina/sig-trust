export interface DayEvent {
  id: string;
  type: 'IN' | 'OUT';
  time: string;
  source: 'credential' | 'manual' | 'correction' | 'card' | 'web';
  /** Card clock-ins only: waiting for a reviewer, or confirmed as the card holder. */
  photo_check?: 'pending' | 'passed' | null;
}

export interface ReportActivity {
  key: string;
  kind: string;
  label: string;
  dates: string;
  review: 'pending' | 'confirmed' | null;
  expected_return?: string | null;
  can_review: boolean;
}

/** One Outlook notice covering a report day, with its leave reconciliation status. */
export interface ReconciliationEntry {
  notice_id: number;
  kind: string;
  label: string;
  dates: string;
  status: string;
  status_label: string;
  group: 'unresolved' | 'pending' | 'approved' | 'explained' | 'conflicting';
  flags: string[];
  clarification: { note: string | null; open: boolean } | null;
  officer_note: string | null;
  can_clarify: boolean;
  can_acknowledge: boolean;
}

/** An officer's own Outlook notice in My leave. */
export interface OutlookNotice {
  id: number;
  source: 'automatic_reply' | 'calendar';
  kind: string;
  label: string;
  all_day: boolean;
  start: string;
  end: string;
  start_date: string;
  end_date: string;
  dates: string;
  status: string;
  status_label: string;
  group: ReconciliationEntry['group'];
  working_days: number;
  uncovered: string[];
  flags: string[];
  requests: number[];
  classification: 'neither' | null;
  officer_note: string | null;
  clarification: { note: string | null; at: string; open: boolean } | null;
}

export const NOTICE_FLAGS: Record<string, string> = {
  changed: 'The notice changed in Outlook after a decision. A reviewer checks it.',
  removed: 'The notice was removed in Outlook after a decision. A reviewer checks it.',
  partial_day: 'Part of one day only. Requests are for whole days: decide whether to include it.',
  source_unavailable: 'Outlook could not be read recently. Existing decisions are kept.',
};

export interface DaySummary {
  reconciliation?: ReconciliationEntry[];
  reply_unavailable?: boolean;
  outlook?: ReportActivity[] | null;
  date: string;
  employee_id: string;
  display_name: string;
  department: string | null;
  status: 'recorded' | 'exception' | 'leave' | 'explained' | 'no_record';
  first_in: string | null;
  last_out: string | null;
  worked_minutes: number;
  shift: string | null;
  /** Expected working time without the unpaid break; 0 on days off and holidays. */
  scheduled_minutes?: number;
  holiday?: string | null;
  leave: string | null;
  /** Absence reason covering a day with no clock-in and no leave: pending or accepted. */
  absence?: { id: number; reason: string; label: string; status: 'pending' | 'accepted' } | null;
  /** Lateness reason for a late arrival this day: pending or accepted. */
  late_reason?: { id: number; reason: string; label: string; status: 'pending' | 'accepted' } | null;
  flags: string[];
  events: DayEvent[];
  /** Card clock-ins rejected in the photo check: not counted, shown as an attempt. */
  rejected_events?: { id: string; type: 'IN' | 'OUT'; time: string; reviewed_by: string | null; note: string | null }[];
  /**
   * Windows sign-ins on the office network (Entra ID). used: they made the day's record because
   * there was no kiosk record (secondary); otherwise shown as evidence only.
   */
  computer?: { first: string; last: string; count: number; used: boolean } | null;
  /** No clock-out by the end of the official hours: the schedule's end time (HH:MM) counts as the clock-out. */
  official_clock_out?: string | null;
}

export interface Reference {
  departments: { id: number; name: string; parent_id?: number | null; kind?: string; active?: boolean }[];
  sites: { id: number; name: string; active: boolean }[];
  employees: { employee_id: string; display_name: string; employment_status: string; department_id: number | null }[];
  timezone: string;
}

export const FLAG_LABELS: Record<string, string> = {
  late: 'Late',
  leave_activity: 'Activity during leave or duty',
  late_explained: 'Late (reason accepted)',
  early_departure: 'Early departure',
  missing_out: 'Missing OUT',
  missing_in: 'Missing IN',
  repeated_in: 'Repeated IN',
  manual_or_corrected: 'Manual / corrected',
  computer_sign_in: 'From computer sign-in',
  official_clock_out: 'Official clock-out',
  web_clock: 'Clocked on the web',
  web_remote: 'Remote (VPN)',
  web_network_unknown: 'Web: network not known',
  photo_check: 'Photo check',
  photo_rejected: 'Photo check failed',
  holiday: 'Public holiday',
  off_day: 'Day off',
};

export const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

export interface Schedule {
  id: number;
  name: string;
  start: string;
  end: string;
  work_days: number[];
  break_minutes: number;
  grace_minutes: number;
  scheduled_minutes: number;
  overnight: boolean;
  is_default: boolean;
  active: boolean;
  /** No clock-out by the end of the official hours: the end time is recorded as the clock-out. */
  auto_clock_out?: boolean;
  people?: number;
  units?: number;
}

/** "Mon–Fri", "Mon–Thu", "Mon, Wed, Fri" */
export function describeDays(days: number[]): string {
  const sorted = [...days].sort((a, b) => a - b);
  const run = sorted.length > 2 && sorted.every((d, i) => i === 0 || d === sorted[i - 1] + 1);
  if (run) return `${WEEKDAYS[sorted[0] - 1]}–${WEEKDAYS[sorted[sorted.length - 1] - 1]}`;
  return sorted.map((d) => WEEKDAYS[d - 1]).join(', ');
}

/** Units in tree order with their depth, for indented lists and selects. */
export function treeOrder<T extends { id: number; name: string; parent_id?: number | null }>(units: T[]): (T & { depth: number })[] {
  const ids = new Set(units.map((u) => u.id));
  const children = new Map<number | null, T[]>();
  for (const u of units) {
    const parent = u.parent_id != null && ids.has(u.parent_id) ? u.parent_id : null;
    children.set(parent, [...(children.get(parent) ?? []), u]);
  }
  const out: (T & { depth: number })[] = [];
  const seen = new Set<number>();
  const walk = (parent: number | null, depth: number) => {
    for (const u of (children.get(parent) ?? []).sort((a, b) => a.name.localeCompare(b.name))) {
      if (seen.has(u.id)) continue;
      seen.add(u.id);
      out.push({ ...u, depth });
      walk(u.id, depth + 1);
    }
  };
  walk(null, 0);
  return out;
}

export const STATUS_LABELS: Record<string, string> = {
  recorded: 'Recorded',
  exception: 'Needs review',
  leave: 'Leave / duty',
  explained: 'Explained absence',
  no_record: 'No record',
};

/** Minutes as hours and minutes: 450 -> "7h 30m", 20400 -> "340h 00m". */
export function hours(minutes: number): string {
  if (!minutes) return '—';
  const whole = Math.round(minutes);
  return `${Math.floor(whole / 60).toLocaleString('en')}h ${String(whole % 60).padStart(2, '0')}m`;
}

/** Today's date (YYYY-MM-DD) in Solomon Islands time (UTC+11, no daylight saving). */
export function localToday(offsetDays = 0): string {
  const now = new Date(Date.now() + 11 * 3600 * 1000 + offsetDays * 86400 * 1000);
  return now.toISOString().slice(0, 10);
}

export interface LeaveType {
  id: number;
  code: string;
  name: string;
  kind: 'leave' | 'duty';
  tracks_balance: boolean;
  default_days: number;
  max_carry_over: number | null;
  hr_approval: boolean;
  active: boolean;
}

export interface LeaveBalance {
  entitled: number;
  carried_over: number;
  adjusted: number;
  taken: number;
  pending: number;
  available: number;
  note?: string | null;
}

export interface LeaveRequest {
  annual_form?: Record<string, string | null> | null;
  certificate?: boolean;
  /** What the officer changed each time the request was returned. */
  corrections?: { round: number; at: string; changes: { field: string; from: string | number | null; to: string | number | null }[] }[];
  id: number;
  employee_id: string;
  employee_name: string | null;
  type: { id: number; code: string; name: string; tracks_balance: boolean };
  start_date: string;
  end_date: string;
  days: number;
  reason: string | null;
  status: 'pending_supervisor' | 'pending_hr' | 'approved' | 'rejected' | 'cancelled';
  requested_by: string | null;
  requested_at: string | null;
  supervisor: { by: string | null; at: string | null; note: string | null } | null;
  hr: { by: string | null; at: string | null; note: string | null } | null;
  cancelled: { at: string | null; note: string | null } | null;
  /** The decision the signed-in user may give now. */
  step: 'supervisor' | 'hr' | null;
  workflow?: {
    name: string | null; task_id: number | null; returned: boolean;
    decisions: string[]; action: string | null;
    history: { name: string; action: string; actor: string; decision: string; note: string | null; round: number }[];
  } | null;
  can_cancel: boolean;
}

export const LEAVE_STATUS: Record<LeaveRequest['status'], string> = {
  pending_supervisor: 'Waiting for supervisor',
  pending_hr: 'Waiting for HR',
  approved: 'Approved',
  rejected: 'Rejected',
  cancelled: 'Cancelled',
};

/** "12", "12.5" */
export const daysText = (n: number) => (Number.isInteger(n) ? String(n) : n.toFixed(1));

/** "1 Mar 2027" or "1–5 Mar 2027" */
export function dateRange(start: string, end: string): string {
  const f = (d: string, opts: Intl.DateTimeFormatOptions) => new Date(`${d}T00:00:00`).toLocaleDateString('en-AU', opts);
  if (start === end) return f(start, { day: 'numeric', month: 'short', year: 'numeric' });
  if (start.slice(0, 7) === end.slice(0, 7)) return `${f(start, { day: 'numeric' })}–${f(end, { day: 'numeric', month: 'short', year: 'numeric' })}`;
  return `${f(start, { day: 'numeric', month: 'short' })} – ${f(end, { day: 'numeric', month: 'short', year: 'numeric' })}`;
}
