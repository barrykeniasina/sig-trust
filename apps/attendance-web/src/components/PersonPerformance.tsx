import { useCallback, useEffect, useState } from 'react';
import { api, describeError, performancePdfUrl } from '../api';
import { useAuth } from '../auth';
import { hours, WEEKDAYS, type DaySummary } from '../types';
import CorrectionForm from './CorrectionForm';
import DaysTable from './DaysTable';
import Notice from './Notice';
import { BandChip, BandTile, Change, METHOD_COLOURS, pct, usePeriod, type Measures } from './performance';

type Code = 'P' | 'C' | 'L' | 'A' | 'E' | 'V' | 'R' | 'H' | 'W' | '';

const CODES: Record<Exclude<Code, ''>, string> = {
  P: 'Present (kiosk or in person)',
  C: 'Present by computer sign-in only',
  L: 'Late, no reason',
  A: 'Unexplained absence',
  E: 'Explained absence',
  V: 'Leave or duty',
  R: 'Leave requested, waiting for a decision',
  H: 'Public holiday',
  W: 'Worked on a day off',
};

interface Day {
  date: string;
  code: Code;
  holiday: string | null;
  row: DaySummary | null;
}

interface Snapshot {
  employee: { employee_id: string; name: string; unit: string | null; added_on: string | null };
  label: string;
  from: string;
  to: string | null;
  previous: { label: string; totals: Measures };
  totals: Measures;
  methods: { method: string; label: string; days: number; share: number | null }[];
  calendar: Day[];
  months: { key: string; month: string; attendance_rate: number | null; late_rate: number | null; unexplained: number }[];
  leave_by_type: { label: string; days: number }[];
  explained_by_reason: { reason: string; label: string; days: number }[];
  waiting: { reasons: number; leave: number; corrections: number };
}

const list = (rows: { label: string; days: number }[]) => (rows.length ? rows.map((r) => `${r.label}: ${r.days}`).join(' · ') : 'None');

/**
 * One person's attendance for a period: bands and reasons, the five measures, a calendar, the last
 * 12 months, usual times, leave and reasons. own: the signed-in person's page (corrections).
 */
export default function PersonPerformance({ path, own = false, from: firstFrom = null, to: firstTo = null, fixed }: {
  path: string; own?: boolean; from?: string | null; to?: string | null;
  /** Dates chosen by the page around it (Summary report): no period picker of its own. */
  fixed?: { from: string; to: string };
}) {
  const { may } = useAuth();
  const period = usePeriod(firstFrom, firstTo);
  const { from, to } = fixed ?? period;
  const picker = fixed ? null : period.picker;
  const [data, setData] = useState<Snapshot | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<string | null>(null);
  const [correcting, setCorrecting] = useState(false);
  const params = new URLSearchParams({ from, to });
  const query = params.toString();

  const load = useCallback(() => {
    let cancelled = false;
    setLoading(true);
    setError('');
    setSelected(null);
    setCorrecting(false);
    api<Snapshot>(`${path}?${query}`)
      .then((s) => !cancelled && setData(s))
      .catch((e) => {
        if (cancelled) return;
        setData(null);
        setError(describeError(e));
      })
      .finally(() => !cancelled && setLoading(false));
    return () => {
      cancelled = true;
    };
  }, [path, query]);
  useEffect(() => load(), [load]);

  const t = data?.totals;
  const before = data?.previous.totals;
  const day = data?.calendar.find((d) => d.date === selected) ?? null;
  const why = t ? [...t.concerns, ...t.watches] : [];
  const months = new Map<string, Day[]>();
  data?.calendar.forEach((d) => months.set(d.date.slice(0, 7), [...(months.get(d.date.slice(0, 7)) ?? []), d]));

  return (
    <>
      {data && !own && (
        <h1>
          {data.employee.name} <small>{data.employee.employee_id} · {data.employee.unit ?? 'No unit'}</small>
        </h1>
      )}
      <Notice kind="error">{error}</Notice>
      <div className="toolbar">
        {picker}
        <a className="button secondary" href={performancePdfUrl(path, params)}>
          Download PDF
        </a>
      </div>
      {loading && <p className="hint">Working out the summary…</p>}
      {data && t && before && !loading && (
        <>
          <p>
            <strong>{data.label}:</strong> {t.band ? <BandChip band={t.band} /> : 'not enough days for a band yet'}{' '}
            {why.length > 0 && why.join('; ')}
          </p>
          <p className="hint">
            {data.to ? `${data.from} to ${data.to}` : 'No days yet'} · {t.attended} days attended of {t.due} due · compared with {data.previous.label}
          </p>
          <div className="tiles">
            <BandTile label="Attendance rate" value={pct(t.attendance_rate)} band={t.bands.attendance_rate}>
              <Change now={t.attendance_rate} before={before.attendance_rate} higherIsBetter />
            </BandTile>
            <BandTile label="Unexplained absent days" value={t.unexplained} band={t.bands.unexplained}>
              <small>before: {before.unexplained}</small>
            </BandTile>
            <BandTile label="Late without a reason" value={pct(t.late_unexplained_rate)} band={t.bands.late}>
              <Change now={t.late_unexplained_rate} before={before.late_unexplained_rate} higherIsBetter={false} />
              {t.average_late_minutes !== null && <small>{t.average_late_minutes} min late on average</small>}
            </BandTile>
            <BandTile label="Hours worked of expected" value={pct(t.hours_rate)} band={t.bands.hours}>
              <small>
                {hours(t.worked_minutes)} of {hours(t.expected_minutes)}
              </small>
              {t.hours_left_out > 0 && <small>{t.hours_left_out} days without a leaving time left out</small>}
            </BandTile>
            <BandTile label="No clock-out" value={pct(t.no_clock_out_rate)} band={t.bands.no_clock_out}>
              <small>
                {t.no_clock_out} of {t.clock_out_days} days (without computer sign-ins)
              </small>
            </BandTile>
            <BandTile label="Unaccounted hours" value={`${t.unaccounted_hours.toFixed(1)} h`}>
              <small>({t.unaccounted_days.toFixed(1)} working days) · unexplained absent days, late arrivals and early departures</small>
            </BandTile>
          </div>

          <h2>Day by day</h2>
          <p className="hint">Choose a day to see its clock-ins.</p>
          <div className="cal-months">
            {[...months].map(([month, days]) => (
              <div key={month} className="cal-month">
                <h4>{new Date(`${month}-01T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })}</h4>
                <div className="cal-grid">
                  {WEEKDAYS.map((w) => (
                    <span key={w}>{w}</span>
                  ))}
                  {days.map((d, i) => {
                    const what = d.code ? CODES[d.code] : 'Not due';
                    return (
                      <button
                        key={d.date}
                        type="button"
                        className={`cal-day cal-${d.code || 'none'}${selected === d.date ? ' is-selected' : ''}`}
                        style={i === 0 ? { gridColumnStart: ((new Date(`${d.date}T00:00:00`).getDay() + 6) % 7) + 1 } : undefined}
                        disabled={!d.row}
                        title={`${d.date}: ${d.holiday ?? what}`}
                        aria-label={`${d.date}: ${d.holiday ?? what}`}
                        onClick={() => {
                          setSelected(d.date);
                          setCorrecting(false);
                        }}
                      >
                        {d.code}
                        <small>{Number(d.date.slice(8))}</small>
                      </button>
                    );
                  })}
                </div>
              </div>
            ))}
          </div>
          <ul className="cal-legend">
            {Object.entries(CODES).map(([code, label]) => (
              <li key={code}>
                <span className={`cal-day cal-${code}`}>{code}</span> {label}
              </li>
            ))}
          </ul>
          {day?.row && (
            <div className="card">
              <DaysTable days={[day.row]} showEmployee={false} explainLink={own || may('absence', 'create')} />
              {own && !correcting && (
                <button className="secondary" onClick={() => setCorrecting(true)}>
                  Request a correction
                </button>
              )}
              {own && correcting && <CorrectionForm key={day.date} days={[day.row]} date={day.date} onDone={load} />}
            </div>
          )}

          {data.months.length > 0 && (
            <>
              <h2>Month by month</h2>
              <div className="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th scope="col">Month</th>
                      <th scope="col">Attendance</th>
                      <th scope="col">Late</th>
                      <th scope="col">Unexplained days</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.months.map((m) => (
                      <tr key={m.key}>
                        <td>{m.month}</td>
                        <td>
                          <div className="method-bar" style={{ width: 160, height: 8, margin: '0 0 2px' }} aria-hidden="true">
                            <i className="m-card" style={{ width: `${m.attendance_rate ?? 0}%` }} />
                          </div>
                          {pct(m.attendance_rate)}
                        </td>
                        <td>{pct(m.late_rate)}</td>
                        <td>{m.unexplained}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}

          <h2>Usual times and records</h2>
          <p>
            Usual first IN <strong>{t.usual_in ?? '—'}</strong> · usual clock-out <strong>{t.usual_out ?? '—'}</strong>
          </p>
          <ul className="method-legend">
            {data.methods.filter((m) => m.days > 0).map((m) => (
              <li key={m.method}>
                <i className={METHOD_COLOURS[m.method]} /> {m.label}: <strong>{m.days}</strong> days
              </li>
            ))}
          </ul>
          <p>
            <strong>Leave and duty days:</strong> {list(data.leave_by_type)}
            <br />
            <strong>Explained absences:</strong> {list(data.explained_by_reason)}
            <br />
            <strong>Waiting for a decision now:</strong> {data.waiting.reasons} absence or lateness reasons, {data.waiting.leave} leave requests,{' '}
            {data.waiting.corrections} corrections
          </p>
          <p className="hint">
            Bands (Good, Watch, Concern) are a prompt for a conversation, not a decision. Unexplained absence includes forgotten clock-ins, and a clock-in rejected at
            the photo check until it is corrected or explained.
          </p>
        </>
      )}
    </>
  );
}
