export interface DayEvent {
  id: string;
  type: 'IN' | 'OUT';
  time: string;
  source: 'credential' | 'manual' | 'correction' | 'card';
  /** Card clock-ins only: waiting for a reviewer, or confirmed as the card holder. */
  photo_check?: 'pending' | 'passed' | null;
}

export interface DaySummary {
  date: string;
  employee_id: string;
  display_name: string;
  department: string | null;
  status: 'recorded' | 'exception' | 'leave' | 'no_record';
  first_in: string | null;
  last_out: string | null;
  worked_minutes: number;
  shift: string | null;
  leave: string | null;
  flags: string[];
  events: DayEvent[];
  /** Card clock-ins rejected in the photo check: not counted, shown as an attempt. */
  rejected_events?: { id: string; type: 'IN' | 'OUT'; time: string; reviewed_by: string | null; note: string | null }[];
}

export interface Reference {
  departments: { id: number; name: string }[];
  sites: { id: number; name: string; active: boolean }[];
  employees: { employee_id: string; display_name: string; employment_status: string; department_id: number | null }[];
  timezone: string;
}

export const FLAG_LABELS: Record<string, string> = {
  late: 'Late',
  early_departure: 'Early departure',
  missing_out: 'Missing OUT',
  missing_in: 'Missing IN',
  repeated_in: 'Repeated IN',
  manual_or_corrected: 'Manual / corrected',
  photo_check: 'Photo check',
  photo_rejected: 'Photo check failed',
};

export const STATUS_LABELS: Record<string, string> = {
  recorded: 'Recorded',
  exception: 'Needs review',
  leave: 'Leave / duty',
  no_record: 'No record',
};

export function hours(minutes: number): string {
  if (!minutes) return '—';
  return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}m`;
}

/** Today's date (YYYY-MM-DD) in Solomon Islands time (UTC+11, no daylight saving). */
export function localToday(offsetDays = 0): string {
  const now = new Date(Date.now() + 11 * 3600 * 1000 + offsetDays * 86400 * 1000);
  return now.toISOString().slice(0, 10);
}
