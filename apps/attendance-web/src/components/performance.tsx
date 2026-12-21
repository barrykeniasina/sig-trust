import { useState, type ReactNode } from 'react';
import { localToday } from '../types';

// Shared by the Summary report and one person's attendance page.

export type Band = 'good' | 'watch' | 'concern' | null;
export type MeasureKey = 'attendance_rate' | 'unexplained' | 'late' | 'hours' | 'no_clock_out';

export interface Measures {
  due: number;
  attended: number;
  leave: number;
  explained: number;
  unexplained: number;
  pending_reason: number;
  late: number;
  late_unexplained: number;
  early_departure: number;
  no_clock_out: number;
  clock_out_days: number;
  hours_left_out: number;
  worked_minutes: number;
  expected_minutes: number;
  worked_days_off: number;
  /** Scheduled time not covered by work, leave or an accepted reason; and the same in working days. */
  unaccounted_hours: number;
  unaccounted_days: number;
  methods: Record<string, number>;
  attendance_rate: number | null;
  unexplained_rate: number | null;
  late_rate: number | null;
  late_unexplained_rate: number | null;
  average_late_minutes: number | null;
  hours_rate: number | null;
  no_clock_out_rate: number | null;
  average_hours_per_day: number | null;
  usual_in: string | null;
  usual_out: string | null;
  bands: Record<MeasureKey, Band>;
  band: Band;
  concerns: string[];
  watches: string[];
}

export const pct = (v: number | null | undefined) => (v === null || v === undefined ? '—' : `${v.toFixed(1)}%`);
export const pad = (n: number) => String(n).padStart(2, '0');
const lastDay = (y: number, m: number) => new Date(y, m, 0).getDate();

export function BandChip({ band }: { band: Band }) {
  if (!band) return <span className="band band-none" title="Fewer than 10 days: not enough to judge">—</span>;
  return <span className={`band band-${band}`}>{band[0].toUpperCase() + band.slice(1)}</span>;
}

/** Change from the period before, in percentage points; green when it got better. */
export function Change({ now, before, higherIsBetter }: { now: number | null; before: number | null | undefined; higherIsBetter: boolean }) {
  if (now === null || before === null || before === undefined) return null;
  const d = Math.round((now - before) * 10) / 10;
  if (Math.abs(d) < 0.05) return <small>same as before</small>;
  const better = higherIsBetter ? d > 0 : d < 0;
  return (
    <small className={better ? 'change-up' : 'change-down'}>
      {d > 0 ? '▲' : '▼'} {Math.abs(d).toFixed(1)} pts vs before
    </small>
  );
}

export function BandTile({ label, value, band, children }: { label: string; value: string | number; band?: Band; children?: ReactNode }) {
  return (
    <div className={`tile${band === 'concern' ? ' tile-danger' : band === 'watch' ? ' tile-warn' : ''}`}>
      <span>
        {label} {band !== undefined && <BandChip band={band} />}
      </span>
      <strong>{value}</strong>
      {children}
    </div>
  );
}

export const METHOD_COLOURS: Record<string, string> = { card: 'm-card', wallet: 'm-wallet', computer: 'm-computer', web: 'm-web', manual: 'm-manual' };

/** The first choice of the picker for a period given in the link (from, to). */
function periodOf(from: string | null, to: string | null) {
  const iso = /^\d{4}-\d{2}-\d{2}$/;
  if (!from || !to || !iso.test(from) || !iso.test(to)) return null;
  const [y, m, d] = from.split('-').map(Number);
  const [y2, m2, d2] = to.split('-').map(Number);
  const whole = d === 1 && y === y2 && d2 === lastDay(y2, m2);
  const kind = whole && m === m2 ? 'month' : whole && m % 3 === 1 && m2 === m + 2 ? 'quarter' : whole && m === 1 && m2 === 12 ? 'year' : 'custom';
  return { kind: kind as PeriodKind, year: y, month: m, from, to };
}

type PeriodKind = 'month' | 'quarter' | 'year' | 'custom';

/** Month, quarter (the current one at first), year or chosen days: the dates and the controls. */
export function usePeriod(initialFrom: string | null = null, initialTo: string | null = null) {
  const today = localToday();
  const thisYear = Number(today.slice(0, 4));
  const thisMonth = Number(today.slice(5, 7));
  const [given] = useState(() => periodOf(initialFrom, initialTo));
  const [kind, setKind] = useState<PeriodKind>(given?.kind ?? 'quarter');
  const [month, setMonth] = useState(given?.kind === 'month' ? given.from.slice(0, 7) : today.slice(0, 7));
  const [quarter, setQuarter] = useState(given?.kind === 'quarter' ? `${given.year}-${Math.ceil(given.month / 3)}` : `${thisYear}-${Math.ceil(thisMonth / 3)}`);
  const [year, setYear] = useState(given?.kind === 'year' ? given.year : thisYear);
  const [custom, setCustom] = useState(given?.kind === 'custom' ? { from: given.from, to: given.to } : { from: localToday(-30), to: localToday(-1) });

  let from: string;
  let to: string;
  if (kind === 'month') {
    const [y, m] = month.split('-').map(Number);
    from = `${month}-01`;
    to = `${month}-${pad(lastDay(y, m))}`;
  } else if (kind === 'quarter') {
    const [y, q] = quarter.split('-').map(Number);
    from = `${y}-${pad(q * 3 - 2)}-01`;
    to = `${y}-${pad(q * 3)}-${pad(lastDay(y, q * 3))}`;
  } else if (kind === 'year') {
    from = `${year}-01-01`;
    to = `${year}-12-31`;
  } else {
    ({ from, to } = custom);
  }
  const quarters: string[] = [];
  for (let y = thisYear; y >= thisYear - 2; y--) for (let q = 4; q >= 1; q--) if (y < thisYear || q <= Math.ceil(thisMonth / 3)) quarters.push(`${y}-${q}`);

  const picker = (
    <>
        <label>
          Period
          <select value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}>
            <option value="month">Month</option>
            <option value="quarter">Quarter</option>
            <option value="year">Year</option>
            <option value="custom">Choose days</option>
          </select>
        </label>
        {kind === 'month' && (
          <label>
            Month <input type="month" value={month} min="2020-01" max={today.slice(0, 7)} onChange={(e) => e.target.value && setMonth(e.target.value)} />
          </label>
        )}
        {kind === 'quarter' && (
          <label>
            Quarter
            <select value={quarter} onChange={(e) => setQuarter(e.target.value)}>
              {quarters.map((q) => (
                <option key={q} value={q}>
                  Q{q.split('-')[1]} {q.split('-')[0]}
                </option>
              ))}
            </select>
          </label>
        )}
        {kind === 'year' && (
          <label>
            Year
            <select value={year} onChange={(e) => setYear(Number(e.target.value))}>
              {[thisYear, thisYear - 1, thisYear - 2].map((y) => (
                <option key={y} value={y}>
                  {y}
                </option>
              ))}
            </select>
          </label>
        )}
        {kind === 'custom' && (
          <>
            <label>
              From <input type="date" value={custom.from} max={custom.to} onChange={(e) => e.target.value && setCustom({ ...custom, from: e.target.value })} />
            </label>
            <label>
              To <input type="date" value={custom.to} min={custom.from} onChange={(e) => e.target.value && setCustom({ ...custom, to: e.target.value })} />
            </label>
          </>
        )}
    </>
  );
  return { from, to, picker };
}

/** "123.5 h (15.4 days)". */
export function unaccounted(m: Pick<Measures, 'unaccounted_hours' | 'unaccounted_days'>) {
  return `${m.unaccounted_hours.toFixed(1)} h (${m.unaccounted_days.toFixed(1)} days)`;
}
