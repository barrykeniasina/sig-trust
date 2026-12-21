import { useEffect, useState } from 'react';
import { localToday } from '../types';

type Dates = { start: string; end: string };
const iso = (date: Date) => date.toISOString().slice(0, 10);

/** Date-only arithmetic. Avoid interpreting a Solomon Islands date in the browser's timezone. */
export default function LeaveDatePicker({ from, to, dates, select }: {
  from: string; to: string; dates: Dates[]; select: (from: string, to: string) => void;
}) {
  const [month, setMonth] = useState((from || localToday()).slice(0, 7));
  const [anchor, setAnchor] = useState('');
  useEffect(() => {
    if (from) setMonth(from.slice(0, 7));
    setAnchor('');
  }, [from, to]);
  const first = new Date(month + '-01T00:00:00Z');
  const offset = (first.getUTCDay() + 6) % 7;
  const year = first.getUTCFullYear(), index = first.getUTCMonth();
  const count = new Date(Date.UTC(year, index + 1, 0)).getUTCDate();
  const move = (by: number) => setMonth(iso(new Date(Date.UTC(year, index + by, 1))).slice(0, 7));
  function pick(day: string) {
    if (!anchor) {
      setAnchor(day);
      return;
    }
    const [start, end] = [anchor, day].sort();
    select(start, end);
    setAnchor('');
  }
  return <div className="leave-month">
    <div className="leave-controls">
      <button type="button" className="secondary small" aria-label="Previous month" onClick={() => move(-1)}>‹</button>
      <strong aria-live="polite">{first.toLocaleDateString('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' })}</strong>
      <button type="button" className="secondary small" aria-label="Next month" onClick={() => move(1)}>›</button>
    </div>
    <div className="leave-grid">
      {['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map(label => <small key={label}>{label}</small>)}
      {Array.from({ length: offset }, (_, i) => <span key={i} />)}
      {Array.from({ length: count }, (_, i) => {
        const day = month + '-' + String(i + 1).padStart(2, '0');
        const suggested = dates.some(e => e.start.slice(0, 10) <= day && day <= e.end.slice(0, 10));
        const selected = anchor ? anchor === day : from <= day && day <= to && !!from;
        return <button key={day} type="button" className={suggested ? 'suggested' : ''}
          aria-label={day + (suggested ? ' Outlook suggestion' : '')} aria-pressed={selected}
          onClick={() => pick(day)}>{i + 1}</button>;
      })}
    </div>
    <small aria-live="polite">{anchor ? 'First date ' + anchor + ' · Choose the other date, or the same day for one day.'
      : 'Choose two dates to update the form. A dot marks an Outlook suggestion.'}</small>
    {anchor && <button type="button" className="link small" onClick={() => setAnchor('')}>Cancel selection</button>}
  </div>;
}
