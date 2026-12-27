import { ContactRound } from 'lucide-react';
import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, describeError } from '../api';
import Notice from '../components/Notice';

type Group = {
  id: number; unit_id: number | null; ministry: string | null; group_id: string; group_name: string; mode: 'off' | 'monitor';
  interval_minutes: number; max_age_hours: number; revision: number; attempted_at: string | null; synced_at: string | null; failure: string | null; members: number;
};
type Member = {
  id: string; name: string; mail: string | null; employee: { id: string; name: string } | null; unit: string | null;
  login: string | null; supervisor: string | null; privileged: string | null; issues: string[];
};
type Outcome = 'allowed' | 'denied' | 'pending' | 'unverified';
type Data = {
  tenant: string | null; microsoft_sign_in: boolean; groups: Group[]; ministries: { id: number; name: string }[];
  emergency_user_id: number | null; emergency_accounts: { id: number; username: string }[];
};
type Detail = {
  group: Group; members: Member[];
  outside: { username: string; name: string; role: string; privileged: boolean; employee_id: string | null; central: boolean; outcome: Outcome; reason: string }[];
  removed: { name: string; at: string }[]; nested: number; other: number; from_ad: boolean; stale: boolean;
  week: Partial<Record<Outcome, number>>;
  checks: { id: number; username: string; method: 'password' | 'microsoft'; outcome: Outcome; reason: string; created_at: string }[];
};
type Run = (action: () => Promise<string>) => Promise<boolean>;

const CENTRAL = 'Whole of government';
const GROUP_ID = { required: true, pattern: '[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}', title: 'The Object ID shown in Entra' };
const REFERENCE = { required: true, minLength: 3, maxLength: 80, pattern: '[a-zA-Z0-9][a-zA-Z0-9._\\/\\-]+', title: 'Letters, numbers, dot, dash, underscore and slash' };
const ISSUES: Record<string, string> = {
  no_employee: 'Not linked to an employee', no_login: 'No active login', no_supervisor: 'No supervisor', no_unit: 'No unit',
  employee_inactive: 'Employee not active', disabled: 'Disabled in Entra', conflict: 'Two different Entra identities',
  other_ministry: 'Employee of another ministry',
};
/** Missing these, the person could not use Workforce if access were enforced. */
const BLOCKING = ['no_employee', 'no_login', 'employee_inactive', 'disabled', 'conflict', 'other_ministry', 'no_unit'];
const OUTCOMES: Record<Outcome, string> = { allowed: 'Allowed', denied: 'Would be refused', pending: 'Waiting for HR to link', unverified: 'Could not be checked' };
const REASONS: Record<string, string> = {
  MEMBER: 'In the group and linked', CENTRAL_MEMBER: 'In the whole of government group', OTHER_MINISTRY: 'Only in another ministry\'s group',
  NO_MINISTRY: 'Employee record has no ministry', EMERGENCY: 'Emergency administrator', NO_ENTRA_IDENTITY: 'Account is not linked to an Entra person',
  NOT_MEMBER: 'Not in the group', REMOVED: 'Removed from the group', DISABLED_IN_ENTRA: 'Disabled in Entra', NOT_LINKED: 'No approved employee link',
  EMPLOYEE_INACTIVE: 'Employee record is not active', IDENTITY_CONFLICT: 'Two different Entra identities', LIST_TOO_OLD: 'Member list is too old',
  NEVER_SYNCED: 'Member list was never read',
};
const when = (at: string | null) => (at ? new Date(at.replace(' ', 'T') + 'Z').toLocaleString() : 'Never');

export default function ApplicationAccess() {
  const [data, setData] = useState<Data>();
  const [open, setOpen] = useState<number>();
  const [detail, setDetail] = useState<Detail>();
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [busy, setBusy] = useState(false);
  const load = useCallback(async () => {
    const next = await api<Data>('/application-access');
    setData(next);
    return next;
  }, []);
  useEffect(() => {
    load().then(d => setOpen(o => o ?? d.groups.find(g => g.mode === 'monitor')?.id ?? d.groups[0]?.id)).catch(e => setError(describeError(e)));
  }, [load]);
  const show = useCallback(async (id: number) => setDetail(await api<Detail>('/application-access/' + id)), []);
  useEffect(() => {
    if (open === undefined) return;
    let current = true;
    setDetail(undefined);
    api<Detail>('/application-access/' + open).then(d => current && setDetail(d)).catch(e => current && setError(describeError(e)));
    return () => { current = false; };
  }, [open]);
  const run: Run = async action => {
    setBusy(true);
    setError('');
    setDone('');
    let ok = true;
    try { setDone(await action()); } catch (e) { setError(describeError(e)); ok = false; }
    try {
      const next = await load();
      if (open !== undefined) {
        if (next.groups.some(g => g.id === open)) await show(open);
        else { setOpen(next.groups[0]?.id); setDetail(undefined); }
      }
    } catch (e) { setError(describeError(e)); }
    setBusy(false);
    return ok;
  };
  return <>
    <h1>Application access</h1>
    <p className="muted">One Entra security group for each ministry decides who there may use SIG Workforce. A person needs the group of the ministry in their employee
      record. The group gives no role, unit or approval rights, and it never moves anyone.</p>
    <Notice kind="info"><strong>Monitor only.</strong> Nobody is blocked. Workforce records what each sign-in would have met. Enforcing access is not available yet.</Notice>
    <Notice kind="error">{error}</Notice>
    <Notice kind="success">{done}</Notice>
    {data && <section className="card">
      <h2>Ministries</h2>
      {data.groups.length ? <div className="table-wrap"><table>
        <thead><tr><th>Ministry</th><th>Access group</th><th>Mode</th><th>Members</th><th>Last complete read</th><th aria-label="Actions" /></tr></thead>
        <tbody>{data.groups.map(g => <tr key={g.id}>
          <td><strong>{g.ministry ?? CENTRAL}</strong></td><td>{g.group_name}</td><td>{g.mode === 'monitor' ? 'Monitor only' : 'Off'}</td><td>{g.members}</td>
          <td>{when(g.synced_at)}{g.failure && <><br /><strong>Last read failed</strong></>}</td>
          <td><button className="small secondary" aria-pressed={open === g.id} disabled={open === g.id} onClick={() => setOpen(g.id)}>{open === g.id ? 'Shown below' : 'Open'}</button></td>
        </tr>)}</tbody>
      </table></div> : <p>No access group yet.</p>}
      <p className="muted">Ministries that are not listed, or are off, are not checked.</p>
      <details><summary>Add a ministry</summary><GroupForm ministries={data.ministries} central={!data.groups.some(g => g.unit_id === null)} busy={busy} run={run} added={setOpen} /></details>
    </section>}
    {detail && <GroupDetail key={detail.group.id} detail={detail} microsoft={data?.microsoft_sign_in ?? false} busy={busy} run={run} />}
    {data && <Emergency key={'e' + data.emergency_user_id} data={data} busy={busy} run={run} />}
  </>;
}

function GroupDetail({ detail: d, microsoft, busy, run }: { detail: Detail; microsoft: boolean; busy: boolean; run: Run }) {
  const g = d.group;
  return <>
    <section className="card">
      <h2>{g.ministry ?? CENTRAL} <small className="muted">{g.group_name}</small></h2>
      {g.failure && <Notice kind="error">Last sync failed: {g.failure} The list below is from {when(g.synced_at)}.</Notice>}
      {!g.failure && d.stale && <Notice kind="error">The member list is older than {g.max_age_hours} hours, so sign-ins cannot be checked against it.</Notice>}
      {d.nested > 0 && <Notice kind="info">{d.nested} nested {d.nested === 1 ? 'group is' : 'groups are'} ignored. Add people to the group directly.</Notice>}
      <p>{g.mode === 'monitor' ? `Monitoring · read every ${g.interval_minutes} minutes` : 'Off · not read automatically'} · {d.from_ad ? 'Synced from AD' : 'Not synced from AD'}</p>
      <p className="muted">Last complete read {when(g.synced_at)} · Last attempt {when(g.attempted_at)}</p>
      <button disabled={busy} onClick={() => run(async () => { await api(`/application-access/${g.id}/sync`, { method: 'POST' }); return 'Member list read from Entra.'; })}>Sync now</button>
      <details><summary>Settings</summary>
        <GroupForm key={g.revision} group={g} busy={busy} run={run} />
        <RemoveGroup group={g} busy={busy} run={run} />
      </details>
    </section>
    <Members members={d.members} />
    {d.outside.length > 0 && <section className="card">
      <h2>Active accounts that would be refused <small className="muted">{d.outside.length}</small></h2>
      <div className="table-wrap"><table>
        <thead><tr><th>Account</th><th>Role</th><th>If enforced</th><th>Why</th></tr></thead>
        <tbody>{d.outside.map(o => <tr key={o.username}>
          <td>{o.name || o.username}<br /><small>{o.username}{o.employee_id && ' · ' + o.employee_id}{o.central && ' · Belongs to no ministry'}</small></td>
          <td>{o.privileged ? <strong>{o.role}</strong> : o.role}</td><td>{OUTCOMES[o.outcome]}</td><td>{REASONS[o.reason] ?? o.reason}</td>
        </tr>)}</tbody>
      </table></div>
    </section>}
    {d.removed.length > 0 && <section className="card">
      <h2>Removed from the group</h2>
      <ul>{d.removed.map(r => <li key={r.name + r.at}>{r.name} <span className="muted">noticed {when(r.at)}</span></li>)}</ul>
    </section>}
    <section className="card">
      <h2>Sign-ins checked</h2>
      <p>Last 7 days: {(Object.keys(OUTCOMES) as Outcome[]).map(o => `${OUTCOMES[o]} ${d.week[o] ?? 0}`).join(' · ')}</p>
      {!microsoft && <p className="muted">Microsoft sign-in is not set up here, so everyone signs in with a password. Enforced access will need Microsoft sign-in.</p>}
      {d.checks.length ? <div className="table-wrap"><table>
        <thead><tr><th>Time</th><th>Account</th><th>Signed in with</th><th>If enforced</th><th>Why</th></tr></thead>
        <tbody>{d.checks.map(k => <tr key={k.id}><td>{when(k.created_at)}</td><td>{k.username}</td><td>{k.method === 'microsoft' ? 'Microsoft' : 'Password'}</td>
          <td>{OUTCOMES[k.outcome]}</td><td>{REASONS[k.reason] ?? k.reason}</td></tr>)}</tbody>
      </table></div> : <p className="empty">No sign-ins recorded yet.</p>}
    </section>
  </>;
}

function Members({ members }: { members: Member[] }) {
  const [filter, setFilter] = useState('');
  const ready = (m: Member) => !m.issues.some(i => BLOCKING.includes(i));
  const shown = members.filter(m => !filter || (filter === 'ready' ? ready(m) : filter === 'privileged' ? !!m.privileged : m.issues.includes(filter)));
  const count = (issue: string) => members.filter(m => m.issues.includes(issue)).length;
  return <section className="card">
    <h2>Group members <small className="muted">{members.length} · {members.filter(ready).length} ready</small></h2>
    <div className="toolbar">
      <label>Show
        <select value={filter} onChange={e => setFilter(e.target.value)}>
          <option value="">Everyone ({members.length})</option>
          <option value="ready">Ready ({members.filter(ready).length})</option>
          {Object.entries(ISSUES).filter(([key]) => count(key) > 0).map(([key, name]) => <option key={key} value={key}>{name} ({count(key)})</option>)}
          <option value="privileged">HR and administrator roles ({members.filter(m => m.privileged).length})</option>
        </select>
      </label>
      <Link className="button" to="/employee-directory"><ContactRound size={16} aria-hidden />Link people in the Employee Directory</Link>
    </div>
    {shown.length ? <div className="table-wrap"><table>
      <thead><tr><th>Entra person</th><th>Employee</th><th>Login</th><th>Supervisor</th><th>Status</th></tr></thead>
      <tbody>{shown.map(m => <tr key={m.id}>
        <td>{m.name}<br /><small>{m.mail}</small></td>
        <td>{m.employee ? <>{m.employee.name}<br /><small>{m.employee.id}{m.unit && ' · ' + m.unit}</small></> : '—'}</td>
        <td>{m.login ?? '—'}{m.privileged && <><br /><small>{m.privileged}</small></>}</td>
        <td>{m.supervisor ?? '—'}</td>
        <td>{ready(m) && <strong>Ready</strong>}{m.issues.map(i => <div key={i} className={BLOCKING.includes(i) ? '' : 'muted'}>{ISSUES[i]}</div>)}</td>
      </tr>)}</tbody>
    </table></div> : <p className="empty">Nobody matches.</p>}
  </section>;
}

function GroupForm({ group: g, ministries = [], central = false, busy, run, added }: {
  group?: Group; ministries?: Data['ministries']; central?: boolean; busy: boolean; run: Run; added?: (id: number) => void;
}) {
  const blank = { unit: '', group_id: g?.group_id ?? '', mode: g?.mode ?? 'monitor', interval: g?.interval_minutes ?? 15, age: g?.max_age_hours ?? 24, reference: '' };
  const [form, setForm] = useState(blank);
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  const id = form.group_id.trim();
  async function save(event: FormEvent) {
    event.preventDefault();
    const body = { group_id: id, mode: form.mode, interval_minutes: Number(form.interval), max_age_hours: Number(form.age), reference: form.reference.trim() };
    let made: number | undefined;
    const ok = await run(async () => {
      if (g) await api('/application-access/' + g.id, { method: 'PUT', body: { ...body, revision: g.revision } });
      else made = (await api<{ id: number }>('/application-access', { method: 'POST', body: { ...body, unit_id: form.unit === 'central' ? null : Number(form.unit) } })).id;
      return g ? 'Settings saved.' : 'Access group added.';
    });
    if (ok && made) { setForm(blank); added?.(made); }
  }
  return <form className="form-grid" onSubmit={save}>
    {!g && <label>Ministry<select required value={form.unit} onChange={set('unit')}><option value="">Choose…</option>
      {ministries.map(m => <option key={m.id} value={m.id}>{m.name}</option>)}
      {central && <option value="central">{CENTRAL} (people who cover every ministry)</option>}</select></label>}
    <label>Group Object ID<input {...GROUP_ID} value={form.group_id} onChange={set('group_id')} /></label>
    <label>Mode<select value={form.mode} onChange={set('mode')}><option value="off">Off</option><option value="monitor">Monitor only</option></select></label>
    <label>Read the group every (minutes)<input type="number" required min={5} max={1440} value={form.interval} onChange={set('interval')} /></label>
    <label>Member list is too old after (hours)<input type="number" required min={1} max={168} value={form.age} onChange={set('age')} /></label>
    <label>Approval reference<input {...REFERENCE} value={form.reference} onChange={set('reference')} /></label>
    <div className="wide actions">
      <button type="submit" className="primary" disabled={busy}>{g ? 'Save' : 'Add access group'}</button>
      <button type="button" className="secondary" disabled={busy || !id} onClick={() => run(async () => {
        const r = await api<{ name: string; from_ad: boolean; members: number; nested: number }>('/application-access/test', { method: 'POST', body: { group_id: id } });
        return `Connected. ${r.name} has ${r.members} direct members${r.nested ? ` and ${r.nested} nested groups` : ''}${r.from_ad ? ', synced from AD' : ''}. Nothing was saved.`;
      })}>Test connection</button>
    </div>
  </form>;
}

function RemoveGroup({ group: g, busy, run }: { group: Group; busy: boolean; run: Run }) {
  const [reference, setReference] = useState('');
  return <form className="module-form" onSubmit={e => {
    e.preventDefault();
    if (window.confirm(`Stop using ${g.group_name} for ${g.ministry ?? CENTRAL}? The group in Entra is not changed.`)) {
      void run(async () => { await api('/application-access/' + g.id, { method: 'DELETE', body: { reference: reference.trim() } }); return 'Access group removed.'; });
    }
  }}>
    <label>To stop using this group, enter an approval reference<input {...REFERENCE} value={reference} onChange={e => setReference(e.target.value)} /></label>
    <button className="danger" disabled={busy}>Remove</button>
  </form>;
}

function Emergency({ data, busy, run }: { data: Data; busy: boolean; run: Run }) {
  const [user, setUser] = useState(data.emergency_user_id ? String(data.emergency_user_id) : '');
  const [reference, setReference] = useState('');
  return <section className="card">
    <h2>Emergency administrator</h2>
    <p className="muted">A local Administrator account that keeps working if Entra does not, whatever the groups say. Entra tenant {data.tenant ?? 'not set up'}.</p>
    {!data.emergency_user_id && <Notice kind="info">None chosen. Choose one before access is ever enforced.</Notice>}
    <form className="module-form" onSubmit={e => {
      e.preventDefault();
      void run(async () => { await api('/application-access/emergency', { method: 'PUT', body: { user_id: user ? Number(user) : null, reference: reference.trim() } }); return 'Emergency administrator saved.'; })
        .then(ok => ok && setReference(''));
    }}>
      <label>Account<select value={user} onChange={e => setUser(e.target.value)}><option value="">None chosen</option>
        {data.emergency_accounts.map(a => <option key={a.id} value={a.id}>{a.username}</option>)}</select></label>
      <label>Approval reference<input {...REFERENCE} value={reference} onChange={e => setReference(e.target.value)} /></label>
      <button disabled={busy}>Save</button>
    </form>
  </section>;
}
