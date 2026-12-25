import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { ChevronDown, ChevronRight, List, Maximize, Minus, Network, Plus, RefreshCw, Search, TriangleAlert } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import './reporting.css';
import { Link, useSearchParams } from 'react-router-dom';
import type { GroupLink } from './ReportingGroups';
import { useOrganisationFilter, type ReviewUnit } from './OrganisationReview';

type Officer = {
  groups?: number[];
  unitId?: number;
  corrected?: boolean;
  id: string;
  displayName: string;
  jobTitle: string;
  manager: string | null;
  reports: string[];
  issues: Record<string, string>;
};
type Chart = { director: string | null; roots: string[]; connected: Record<string, Officer>; unresolved: Record<string, Officer> };
type Snapshot = {
  groups?: GroupLink[];
  linked?: boolean;
  unconfigured?: boolean;
  units?: ReviewUnit[];
  chart: Chart | null;
  demo: boolean;
  interval: number;
  attempt: string | null;
  success: string | null;
  failure: string | null;
};

const endpoint = '/org/reporting-lines';
const errors: Record<string, string> = {
  REPORTING_SCOPE_INVALID: 'Check the tenant, approved ICTS groups and any optional Director ID.',
  REPORTING_NO_MEMBERS: 'No active group members were returned. Check group membership.',
  REPORTING_DIRECTOR_MISSING: 'The confirmed Director was absent from the active membership.',
  REPORTING_DIRECTOR_CONFLICT: 'The Director has a manager inside ICTS. Check the directory relationship.',
  REPORTING_DATA_INVALID: 'The directory returned incomplete or inconsistent staff records.',
  REPORTING_ACCESS_REVOKED: 'Access to an approved group is unavailable. Check directory permissions.',
};
const warnings: Record<string, string> = {
  filtered: 'Manager outside selected view', cycle: 'Circular reporting line', broken_chain: 'Reporting chain is incomplete', not_set: 'Manager not set',
  ambiguous: 'Review overlapping group placements', outside_icts: 'Reports outside this scope', missing: 'Missing value', conflicting_records: 'Conflicting directory records',
};
const timestamp = (value: string | null) => value ? new Date(value).toLocaleString() : 'Never';
const name = (officer: Officer) => officer.displayName || 'Name missing';
const title = (officer: Officer) => officer.jobTitle || 'Title missing';
const issues = (officer: Officer) => Object.entries(officer.issues).map(([field, code]) => (
  <small key={field} className="rl-warning">{warnings[code] ?? code} · {field}</small>
));

export default function ReportingLines() {
  const { user } = useAuth();
  const [params] = useSearchParams();
  const selected = user.directory_access ? params.getAll('group').map(Number).filter(n => Number.isSafeInteger(n) && n > 0) : [];
  return <Scope key={selected.join(',')} selected={selected} />;
}

function Scope({ selected }: { selected: number[] }) {
  const { user } = useAuth();
  const focused = selected.length > 0;
  const [state, setState] = useState<Snapshot>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const pending = useRef(false);
  const load = useCallback(async (refresh = false) => {
    if (pending.current) return;
    pending.current = true;
    setBusy(true);
    try {
      setState(await api<Snapshot>(endpoint + (refresh ? '/refresh' : '') + (focused ? '?linked=1' : '?scope=organisation'), { method: refresh ? 'POST' : 'GET' }));
      setError('');
    } catch (e) {
      if (focused || (e instanceof ApiError && [401, 403, 419].includes(e.status))) setState(undefined);
      setError(focused && e instanceof ApiError && e.status === 404 ? 'No active reporting groups. Check the links in Organisation structure.'
        : e instanceof ApiError && e.status === 409 ? 'A refresh is already running. Try again shortly.'
        : e instanceof ApiError && e.status === 429 ? 'Please wait a minute before refreshing again.' : describeError(e));
    } finally {
      pending.current = false;
      setBusy(false);
    }
  }, [focused]);

  useEffect(() => {
    void load();
    const timer = window.setInterval(() => { if (!document.hidden) void load(); }, 60000);
    const check = () => { if (!document.hidden) void load(); };
    document.addEventListener('visibilitychange', check);
    return () => { window.clearInterval(timer); document.removeEventListener('visibilitychange', check); };
  }, [load]);

  const groups = state?.groups?.filter(g => !focused || selected.includes(g.id));
  const pilotUnits = state?.chart && !groups
    ? Object.values({ ...state.chart.connected, ...state.chart.unresolved }).map(p => p.unitId ?? 0)
    : undefined;
  const org = useOrganisationFilter(state?.units, groups?.map(g => g.unit_id) ?? pilotUnits);
  const matching = new Set(groups?.filter(g => org.matches({ unitId: g.unit_id })).map(g => g.id));
  const chart = state?.chart && filterChart(state.chart, p =>
    groups ? !!p.groups?.some(id => matching.has(id)) : org.matches(p));
  const stale = state?.success && Date.now() - Date.parse(state.success) > (state.interval + 2) * 60000;
  return (
    <section className="rl" aria-label="Reporting lines">
      <div className="rl-heading">
        <div>
          <h2>{focused ? groups?.map(g => g.name).join(', ') || 'Reporting group' : 'Reporting lines'} {state?.demo && <span className="rl-tag">Synthetic preview</span>}</h2>
          {state && <div className="muted">Last successful refresh {timestamp(state.success)} · Last attempt {timestamp(state.attempt)} · Every {state.interval} min</div>}
        </div>
        {state && !state.unconfigured && user.reporting_access === 'refresh' && (
          <button className="primary" onClick={() => load(true)} disabled={busy}>
            <RefreshCw size={15} /> {state.demo ? 'Refresh preview' : 'Refresh from Entra'}
          </button>
        )}
      </div>
      {focused && <Link to="/organisation?view=reporting-lines">View all reporting groups</Link>}
      <Notice kind="error">{error}</Notice>
      {state?.failure && <Notice kind="error">{errors[state.failure] ?? 'Directory refresh failed.'} {state.chart && 'Showing the last successful snapshot.'}</Notice>}
      {stale && !state?.failure && <Notice kind="info">The scheduled refresh is overdue. Check the last successful refresh time.</Notice>}
      {!state && busy && <p role="status">Loading reporting lines…</p>}
      {state?.unconfigured && <p>{state.linked ? <>Link a reporting group in <Link to="/organisation">Organisation structure</Link> to see reporting lines.</> : 'No approved reporting groups are linked.'}</p>}
      {state && !state.unconfigured && !state.chart && !state.failure && <p>No snapshot yet. Refresh from Entra or wait for the scheduled refresh.</p>}
      {chart && org.controls()}
      {state?.linked && chart && <p className="muted">Group membership and managers sync from Active Directory through Entra.</p>}
      {chart && state && (Object.keys(chart.connected).length + Object.keys(chart.unresolved).length
        ? <Explorer key={String(org.key) + chart.director} chart={chart} demo={state.demo} units={state.units} state={state} />
        : <p>No officers match these filters.</p>)}
    </section>
  );
}

function filterChart(chart: Chart, matches: (p: Officer) => boolean): Chart {
  const all = { ...chart.connected, ...chart.unresolved };
  const keep = new Set(Object.values(all).filter(matches).map(p => p.id));
  const result: Chart = { connected: {}, unresolved: {}, roots: [],
    director: chart.director && keep.has(chart.director) ? chart.director : null };
  for (const id of keep) {
    const p = all[id];
    const hidden = p.manager && !keep.has(p.manager);
    const row = { ...p, reports: p.reports.filter(child => keep.has(child)),
      manager: hidden ? null : p.manager, issues: hidden ? { ...p.issues, manager: 'filtered' } : p.issues };
    if (chart.connected[id]) {
      result.connected[id] = row;
      if (!row.manager) result.roots.push(id);
    } else result.unresolved[id] = row;
  }
  return result;
}

function Explorer({ chart, demo, units, state }: { chart: Chart; demo: boolean; units?: ReviewUnit[]; state: Snapshot }) {
  const { director, connected, unresolved } = chart;
  const people = { ...connected, ...unresolved };
  const all = Object.values(people);
  const review = all.filter(p => Object.keys(p.issues).length);
  // Older snapshots only recorded a confirmed Director.
  const roots = chart.roots ?? (director ? [director] : []);
  const initial = roots[0] ?? all[0].id;
  const [selected, setSelected] = useState(initial);
  const [team, setTeam] = useState<string | null>(null);
  const [expanded, setExpanded] = useState(() => new Set(roots));
  const [query, setQuery] = useState('');
  const [reviewOpen, setShowReview] = useState(false);
  const showReview = reviewOpen || !roots.length;
  const [list, setList] = useState(() => window.matchMedia('(max-width: 760px)').matches);
  const [zoom, setZoom] = useState(1);
  const viewport = useRef<HTMLDivElement>(null);
  const tree = useRef<HTMLUListElement>(null);
  const drag = useRef<{ x: number; y: number } | null>(null);
  const visibleRoots = team && connected[team] ? [team] : roots;
  const root = visibleRoots[0] ?? initial;
  const person = people[selected] ?? people[initial];
  const matches = query.trim() ? all.filter(p => (p.displayName + ' ' + p.jobTitle).toLowerCase().includes(query.trim().toLowerCase())) : [];
  const path = (id: string) => {
    const ids = new Set<string>();
    let cursor: string | null = id;
    while (cursor && people[cursor] && !ids.has(cursor)) {
      ids.add(cursor);
      cursor = people[cursor].manager;
    }
    return [...ids];
  };
  const chain = path(person.id);
  const center = (id: string, focus = false) => requestAnimationFrame(() => {
    const el = document.getElementById('rl-' + id);
    if (!el) return;
    if (focus) el.focus({ preventScroll: true });
    const box = viewport.current;
    if (!box) return;
    const card = el.getBoundingClientRect();
    const rect = box.getBoundingClientRect();
    box.scrollBy({ left: card.left - rect.left + (card.width - rect.width) / 2, top: card.top - rect.top + (card.height - rect.height) / 2 });
  });
  useEffect(() => {
    if (!list && roots.length === 1) center(root);
  }, []);

  const select = (id: string, reveal = false) => {
    setSelected(id);
    setQuery('');
    if (!connected[id]) {
      setShowReview(true);
      center(id, reveal);
    } else if (reveal) {
      setShowReview(false);
      const ancestors = path(id).slice(1);
      if (id !== root && !ancestors.includes(root)) setTeam(null);
      if (zoom < 0.65) setZoom(1);
      setExpanded(old => new Set([...old, ...ancestors]));
      center(id, true);
    }
  };
  const toggle = (id: string) => {
    setExpanded(old => {
      const next = new Set(old);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
    center(id);
  };
  const fit = () => {
    const box = viewport.current;
    const content = tree.current;
    if (!box || !content) return;
    setZoom(Math.min(1, (box.clientWidth - 8) / content.offsetWidth, (box.clientHeight - 8) / content.offsetHeight));
  };
  const branch = (id: string): ReactNode => {
    const p = connected[id];
    const open = expanded.has(id);
    return (
      <li key={id}>
        <div className={'rl-node' + (chain.includes(id) ? ' rl-path' : '') + (id === person.id ? ' rl-selected' : '')}>
          <button className="rl-person" id={'rl-' + id} aria-pressed={id === person.id} onClick={() => select(id)}>
            <strong>{name(p)}</strong><span>{title(p)}</span>
            {Object.keys(p.issues).length > 0 && <small className="rl-warning">Needs review</small>}
          </button>
          {p.reports.length ? (
            <button className="rl-toggle" aria-expanded={open} aria-label={(open ? 'Collapse ' : 'Expand ') + name(p)} onClick={() => toggle(id)}>
              {open ? <ChevronDown size={14} /> : <ChevronRight size={14} />}{p.reports.length} direct {p.reports.length === 1 ? 'report' : 'reports'}
            </button>
          ) : <small>No direct reports</small>}
        </div>
        {open && p.reports.length > 0 && <ul>{p.reports.map(branch)}</ul>}
      </li>
    );
  };

  return (
    <>
      {!director && <Notice kind="info">{roots.length
        ? `Found ${roots.length} possible reporting ${roots.length === 1 ? 'root' : 'roots'} from group membership and manager links. Review each branch before confirming the hierarchy.`
        : 'No reporting root found. Review the missing managers and circular reporting lines below.'}</Notice>}
      <div className="rl-tools">
        <div className="rl-search">
          <Search size={16} />
          <input type="search" value={query} placeholder="Find an officer or job title" aria-label="Find an officer or job title"
            onChange={e => setQuery(e.target.value)} onKeyDown={e => {
              if (e.key === 'Escape') setQuery('');
              if (e.key === 'Enter' && matches.length) select(matches[0].id, true);
            }} />
          {query.trim() && <div className="rl-results">
            {!matches.length && <p>No matching officers</p>}
            {matches.map(p => <button key={p.id} onClick={() => select(p.id, true)}>{name(p)} · {title(p)}</button>)}
          </div>}
        </div>
        <button disabled={!roots.length} aria-pressed={!showReview && !list} onClick={() => { setShowReview(false); setList(false); center(root); }}><Network size={16} />Chart</button>
        <button disabled={!roots.length} aria-pressed={!showReview && list} onClick={() => { setShowReview(false); setList(true); }}><List size={16} />List</button>
        <button aria-pressed={showReview} onClick={() => setShowReview(!showReview)}><TriangleAlert size={15} />Needs review ({review.length})</button>
        <span className="rl-count">{all.length} staff · {Object.keys(connected).length} connected · {Object.keys(unresolved).length} unresolved</span>
      </div>
      <div className="rl-layout">
        <div className="rl-board">
          {!showReview && <div className="rl-controls">
            <button onClick={() => { setTeam(null); setExpanded(old => new Set([...old, ...roots])); center(initial); }}>Show full chart</button>
            <button onClick={() => { setExpanded(new Set(Object.keys(connected))); center(root); }}>Expand all</button>
            <button onClick={() => { setExpanded(new Set()); center(root); }}>Collapse all</button>
            {!list && <>
              <button aria-label="Zoom out" onClick={() => setZoom(Math.max(0.1, zoom - 0.1))}><Minus size={14} /></button>
              <span>{Math.round(zoom * 100)}%</span>
              <button aria-label="Zoom in" onClick={() => setZoom(Math.min(2, zoom + 0.1))}><Plus size={14} /></button>
              <button onClick={fit}><Maximize size={14} />Fit to screen</button>
            </>}
          </div>}
          <div ref={viewport} className={'rl-view ' + (showReview ? 'rl-review' : list ? 'rl-list' : 'rl-chart')}
            onPointerDown={e => {
              if (list || showReview || e.pointerType !== 'mouse' || e.button !== 0 || (e.target as HTMLElement).closest('button')) return;
              e.currentTarget.setPointerCapture(e.pointerId);
              drag.current = { x: e.clientX + e.currentTarget.scrollLeft, y: e.clientY + e.currentTarget.scrollTop };
            }}
            onPointerMove={e => { if (drag.current) e.currentTarget.scrollTo(drag.current.x - e.clientX, drag.current.y - e.clientY); }}
            onLostPointerCapture={() => { drag.current = null; }}>
            {showReview ? <>
              <p>Check the fields below in {demo ? 'the sample records' : 'Entra or the source Active Directory'}. Refresh to verify corrections.</p>
              {!review.length && <p>No issues found.</p>}
              {review.map(p => <button id={'rl-' + p.id} key={p.id} aria-pressed={p.id === person.id} onClick={() => select(p.id)}>
                <strong>{name(p)} · {connected[p.id] ? 'Connected' : 'Unresolved'}</strong>{issues(p)}
              </button>)}
            </> : <ul ref={tree} style={{ zoom: list ? 1 : zoom }}>{visibleRoots.map(branch)}</ul>}
          </div>
        </div>
        <aside className="rl-details" aria-label="Officer details" aria-live="polite">
          <div className="rl-tag">{connected[person.id] ? 'Connected' : 'Unresolved'}</div>
          <h3>{name(person)}</h3><div>{title(person)}</div>
          {issues(person)}
          <h4>Organisational unit</h4>{units?.find(u => u.id === person.unitId)?.path || 'Unassigned'}
          <h4>{demo ? 'Sample manager' : person.corrected ? 'HR preview manager' : 'Entra manager'}</h4>
          {person.manager ? <button className="link" onClick={() => select(person.manager!, true)}>{name(people[person.manager])}</button>
            : person.id === director ? 'Top of ICTS' : warnings[person.issues.manager]}
          {state.groups && <>
            <h4>Reporting groups</h4>
            {state.groups.filter(g => person.groups?.includes(g.id)).map(g => <p key={g.id}>{g.name} · {g.path}</p>)}
          </>}
          <h4>Reporting chain</h4>
          <ol>{chain.map(id => <li key={id}><button className="link" onClick={() => select(id, true)}>{name(people[id])}</button></li>)}</ol>
          <h4>Direct reports ({person.reports.length})</h4>
          {person.reports.map(id => <button key={id} className="link" onClick={() => select(id, true)}>{name(people[id])}</button>)}
          {connected[person.id] && person.reports.length > 0 && <button className="primary" onClick={() => {
            setTeam(person.id); setExpanded(old => new Set([...old, person.id])); setShowReview(false); setZoom(1); center(person.id);
          }}>Focus on team</button>}
        </aside>
      </div>
      <p className="muted">{demo ? 'Fictional staff and reporting lines. No directory connection.' : 'Directory changes may take time to sync from Active Directory.'} Reporting lines do not change leave approvals or permissions.</p>
    </>
  );
}
