import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ChevronRight, Network, RefreshCw, Search } from 'lucide-react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import DirectoryDetails, { differs } from './DirectoryDetails';
import DirectoryMatch from './DirectoryMatch';
import Notice from '../components/Notice';
import { ReviewForm, useOrganisationFilter, type ReviewUnit } from './OrganisationReview';

export type Member = {
  unitId?: number;
  placement?: number;
  managerOverride?: boolean;
  reviewManager?: string;
  linkId: number | null;
  record?: { name: string; title: string | null } | null;
  id: string;
  name: string;
  disabled: boolean;
  title: string | null;
  email: string | null;
  entraNumber: string | null;
  manager: string | null;
  managerIssue: string | null;
  reports: string[];
  employeeNumber: string | null;
  employment: string | null;
  account: 'active' | 'inactive' | null;
  supervisor: 'matches' | 'differs' | 'unverified' | null;
  supervisorSource: string | null;
  flags: string[];
};
type Directory = {
  unconfigured?: boolean;
  demo: boolean;
  success: string | null;
  failure: string | null;
  attempt: string | null;
  interval: number;
  units?: ReviewUnit[];
  revision?: string;
  members: Member[];
};

const reasons: Record<string, string> = {
  not_set: 'Manager not set', outside_scope: 'Manager outside this directory', outside_view: 'Manager outside your organisation', broken_chain: 'Incomplete chain',
  cycle: 'Circular reporting line', account_conflict: 'Login and employee record disagree',
  supervisor_conflict: 'Workforce supervisor differs from Entra', tenant_unverified: 'Link tenant unverified',
  directory_conflict: 'Conflicting directory records', link_changed: 'Linked record changed. Review with HR.',
};
const verified = (m: Member) => !m.flags.includes('tenant_unverified') && !m.flags.includes('link_changed');
const filters: [string, (m: Member) => boolean][] = [
  ['Active members', m => !m.disabled],
  ['Employee linked', m => !m.disabled && !!m.employeeNumber],
  ['Employee unlinked', m => !m.disabled && verified(m) && !m.employeeNumber],
  ['No login link', m => !m.disabled && verified(m) && !m.account],
  ['Missing manager', m => !m.disabled && m.managerIssue === 'not_set'],
  ['Missing title', m => !m.disabled && !m.title],
  ['Details differ', m => !m.disabled && differs(m)],
  ['Conflicts', m => m.flags.length > 0],
  ['Unassigned', m => !m.disabled && !m.unitId],
  ['Disabled in Entra', m => m.disabled],
];
const label = (m: Member) => m.name || 'Name unavailable';
const date = (value: string | null) => value ? new Date(value).toLocaleString() : 'Never';
const linkStatus = (m: Member) => !verified(m) ? 'Unverified' : m.employeeNumber || 'Unlinked';
const loginStatus = (m: Member) => !verified(m) ? 'Unverified' : m.account === 'active' ? 'Active' : m.account === 'inactive' ? 'Inactive' : 'Unlinked';

export default function EmployeeDirectory() {
  const { user, may } = useAuth();
  const [data, setData] = useState<Directory>();
  const [decision, setDecision] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const pending = useRef(false);
  const [filter, setFilter] = useState(0);
  const [query, setQuery] = useState('');
  const [selected, setSelected] = useState('');
  const details = useRef<HTMLElement>(null);
  const load = useCallback(async () => {
    if (pending.current) return;
    pending.current = true;
    setBusy(true);
    try {
      setData(await api<Directory>('/org/employee-directory'));
      setError('');
    } catch (e) {
      setData(undefined);
      setError(describeError(e));
    } finally {
      pending.current = false;
      setBusy(false);
    }
  }, []);
  useEffect(() => {
    void load();
    const check = () => { if (!document.hidden) void load(); };
    const timer = window.setInterval(check, 60000);
    document.addEventListener('visibilitychange', check);
    return () => { window.clearInterval(timer); document.removeEventListener('visibilitychange', check); };
  }, [load]);

  const rows = [...(data?.members ?? [])].sort((a, b) => label(a).localeCompare(label(b)));
  const org = useOrganisationFilter(data?.units, rows.map(m => m.unitId ?? 0));
  const scoped = rows.filter(org.matches);
  const index = new Map(rows.map(m => [m.id, m]));
  const manager = (m: Member) => m.manager ? index.get(m.manager) : undefined;
  const managerText = (m: Member) => {
    const boss = manager(m);
    return boss ? label(boss) : m.disabled ? '—' : reasons[m.managerIssue ?? ''] ?? 'Division boundary';
  };
  const text = query.trim().toLowerCase();
  const visible = scoped.filter(filters[filter][1]).filter(m =>
    [m.name, m.title, m.email, m.entraNumber, m.employeeNumber, manager(m)?.name]
      .some(value => value?.toLowerCase().includes(text)) || !text);
  const person = visible.find(m => m.id === selected) ?? visible[0];
  const choose = (id: string, related = false) => {
    if (related) { org.reset(); setFilter(0); setQuery(''); }
    setSelected(id);
    requestAnimationFrame(() => {
      details.current?.focus({ preventScroll: true });
      if (window.matchMedia('(max-width: 850px)').matches) details.current?.scrollIntoView({ block: 'nearest' });
    });
  };

  return (
    <section className="ed">
      <header>
        <div>
          <h1>Employee Directory</h1>
          <span>{data?.demo ? 'Synthetic preview' : 'Staff in linked groups approved for the directory'}</span>
        </div>
        {user.supervisor_confirmation && <Link className="button" to="/directory-changes/supervisors">Supervisors to confirm</Link>}
        {user.reporting_access && <Link className="button" to="/organisation?view=reporting-lines"><Network size={16} />Reporting lines</Link>}
        <button onClick={load} disabled={busy}><RefreshCw size={15} />Reload directory</button>
      </header>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{decision}</Notice>
      {busy && !data && <p role="status">Loading directory…</p>}
      {data && <>
        <p className="muted">Last successful Entra refresh {date(data.success)} · Last attempt {date(data.attempt)} · Every {data.interval} min</p>
        {data.failure && <Notice kind="error">Directory refresh failed. {data.success ? 'Showing the last successful snapshot.' : 'No snapshot available.'}</Notice>}
        {!data.failure && data.success && Date.now() - Date.parse(data.success) > (data.interval + 2) * 60000 &&
          <Notice kind="info">The scheduled refresh is overdue. Check Reporting lines.</Notice>}
        {data.unconfigured && <p>No approved directory group is linked in <Link to="/organisation">Organisation structure</Link>.</p>}
        {!data.unconfigured && !data.success && !data.failure && <Notice kind="info">Waiting for the first scheduled directory refresh.</Notice>}
        {data.success && <>
          {org.controls()}
          <div className="ed-filters" role="group" aria-label="Filter directory">
            {filters.map(([name, match], i) => <button key={name} aria-pressed={filter === i} onClick={() => { setFilter(i); setSelected(''); }}>
              {name}<strong>{scoped.filter(match).length}</strong>
            </button>)}
          </div>
          <div className="ed-search">
            <Search size={16} />
            <input type="search" aria-label="Search directory" placeholder="Search by name, title, email, employee number or manager"
              value={query} onChange={e => { setQuery(e.target.value); setSelected(''); }} />
            <span role="status">{visible.length} {visible.length === 1 ? 'result' : 'results'}</span>
          </div>
          <div className="ed-grid">
            <div className="ed-list">
              {visible.length === 0 && <div className="ed-empty">No members match this view. <button className="link" onClick={() => { org.reset(); setFilter(0); setQuery(''); }}>Show active members</button></div>}
              {visible.map(m => <button key={m.id} aria-pressed={person.id === m.id} className="ed-row" onClick={() => choose(m.id)}>
                <span><strong>{label(m)}</strong><small>{m.disabled ? 'Disabled in Entra' : m.title || 'Title missing'}</small></span>
                <span><small>Entra manager</small>{managerText(m)}</span>
                <span><small>Employee record</small>{linkStatus(m)}</span>
                <ChevronRight size={15} />
              </button>)}
            </div>
            {person && <aside ref={details} tabIndex={-1} aria-label="Employee details">
              <h2>{label(person)}</h2>
              <span>{person.disabled ? 'Disabled in Entra' : person.title || 'Title missing'}</span>
              {person.flags.map(flag => <p className="ed-alert" key={flag}>{reasons[flag]}</p>)}
              {!person.disabled && <>
                <h3>Microsoft Entra</h3>
                <dl>
                  <dt>Work email</dt><dd>{person.email || 'Not provided'}</dd>
                  <dt>Employee number</dt><dd>{person.entraNumber || 'Not provided'}</dd>
                  <dt>Manager</dt><dd>{person.manager ? <button className="link" onClick={() => choose(person.manager!, true)}>{managerText(person)}</button> : managerText(person)}</dd>
                  {person.manager && person.managerIssue && <dd className="ed-alert">{reasons[person.managerIssue]}</dd>}
                  <dt>Direct reports ({person.reports.length})</dt>
                  {person.reports.map(id => <dd key={id}><button className="link" onClick={() => choose(id, true)}>{label(index.get(id)!)}</button></dd>)}
                </dl>
              </>}
              {may('directory', 'update') && data.units && data.revision && !person.disabled && !data.failure &&
                <ReviewForm key={person.id + data.revision} person={person} units={data.units} revision={data.revision} rows={rows}
                  onSaved={() => { setDecision('Review saved.'); void load(); }} />}
              <h3>Workforce</h3>
              <dl>
                <dt>Employee record</dt><dd>{linkStatus(person)}</dd>
                <dt>Linked Workforce login</dt><dd>{loginStatus(person)}</dd>
                {person.employment && <><dt>Employment status</dt><dd>{person.employment}</dd></>}
                {person.supervisor && <><dt>Supervisor comparison</dt><dd>{person.supervisor} · {person.supervisorSource || 'Source unknown'}</dd></>}
              </dl>
              {!data.demo && person.linkId && differs(person) &&
                <DirectoryDetails key={'details' + person.id + data.success} member={person} canEdit={may('directory', 'update') && !data.failure}
                  onDone={message => { setDecision(message); void load(); }} />}
              {!data.demo && may('directory', person.linkId ? 'update' : 'create') && (person.linkId || (!person.disabled && !person.employeeNumber && !person.account && !person.flags.length)) &&
                <DirectoryMatch key={person.id + ':' + person.linkId} member={person} success={data.success} stale={!!data.failure}
                  onDone={message => { setDecision(message); void load(); }} />}
              <small>Unlinked means there is no verified Entra ID link. A local account or HR record may already exist.</small>
            </aside>}
          </div>
        </>}
      </>}
    </section>
  );
}
