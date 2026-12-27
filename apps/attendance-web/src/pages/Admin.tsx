import { CalendarAdmin } from '../components/Outlook';
import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import { useAuth } from '../auth';
import { treeOrder } from '../types';
import UnitFilters, { ANYWHERE } from '../components/UnitFilters';
import { chain, type Unit } from '../units';
import QRCode from 'qrcode';
import type { WalletApp } from './GetWallet';

interface Terminal {
  id: string;
  name: string;
  site: string | null;
  status: 'active' | 'disabled';
  last_seen_at: string | null;
}
interface Site {
  id: number;
  name: string;
  time_zone: string;
  active: boolean;
}
interface UserRow {
  id: number;
  username: string;
  display_name: string;
  role: string;
  role_name: string;
  scope: string;
  employee_id: string | null;
  department_id: number | null;
  department: string | null;
  active: boolean;
  auth_source?: string;
  staff_unit_id: number | null;
  staff_unit: string | null;
}
interface RoleOption {
  code: string;
  name: string;
  scope: 'own' | 'team' | 'organisation' | 'all';
  description: string | null;
}
interface RegistryRow {
  employee_id: string;
  display_name: string;
  department: string | null;
  employment_status: string;
}


/** Accounts shown before searching. */
const FEW = 10;

export default function Admin() {
  const { may, user: me } = useAuth();
  const [roles, setRoles] = useState<RoleOption[]>([]);
  const [editing, setEditing] = useState<UserRow | null>(null);
  const [terminals, setTerminals] = useState<Terminal[]>([]);
  const [sites, setSites] = useState<Site[]>([]);
  const [users, setUsers] = useState<UserRow[]>([]);
  const [registry, setRegistry] = useState<RegistryRow[]>([]);
  const [departments, setDepartments] = useState<Unit[]>([]);
  const [place, setPlace] = useState(ANYWHERE);
  const [error, setError] = useState('');
  const [newToken, setNewToken] = useState('');
  const [find, setFind] = useState('');
  const [all, setAll] = useState(false);

  const load = useCallback(async () => {
    try {
      // Each section only when the role may read it.
      if (may('devices')) {
        const [t, s] = await Promise.all([api<{ terminals: Terminal[] }>('/terminals'), api<{ sites: Site[] }>('/sites')]);
        setTerminals(t.terminals);
        setSites(s.sites);
      }
      if (may('users')) {
        const u = await api<{ users: UserRow[]; roles: RoleOption[] }>('/users');
        setUsers(u.users);
        setRoles(u.roles);
      }
      const ref = await api<{ employees: RegistryRow[]; departments: Unit[] }>('/reference');
      setRegistry(ref.employees.map((e) => ({ ...e, department: null })));
      setDepartments(ref.departments);
    } catch (e) {
      setError(describeError(e));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  async function run(action: () => Promise<unknown>) {
    setError('');
    try {
      await action();
      await load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  function removeSite(s: Site) {
    if (window.confirm(`Delete the site "${s.name}"? Past clock-ins keep it. You can restore it under Deleted items.`)) {
      void run(() => api(`/sites/${s.id}`, { method: 'DELETE' }));
    }
  }

  const words = find.trim().toLowerCase().split(/\s+/).filter(Boolean);
  const byId = new Map(departments.map((d) => [d.id, d]));
  const within = Number(place.unit || place.division || place.ministry);
  const filtering = words.length > 0 || within > 0;
  const found = users.filter((u) => {
    if (within && ![u.department_id, u.staff_unit_id].some((id) => chain(id, byId).has(within))) return false;
    const text = [u.username, u.display_name, u.role_name, u.employee_id, u.department, u.staff_unit, u.active ? 'active' : 'disabled'].join(' ').toLowerCase();
    return words.every((w) => text.includes(w));
  });
  const shown = all || filtering ? found : found.slice(0, FEW);
  const jump = (id: string) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth' });

  return (
    <>
      <h1>Administration</h1>
      <p className="actions">
        {may('users') && <button type="button" className="small secondary" onClick={() => jump('accounts')}>Go to Accounts</button>}
        {may('devices') && <button type="button" className="small secondary" onClick={() => jump('sites')}>Go to Sites</button>}
      </p>
      <Notice kind="error">{error}</Notice>

      {me.role === 'super_admin' && may('users', 'update') && <CalendarAdmin />}
      {may('devices') && (
      <>
      <section className="card">
        <h2>Kiosk terminals</h2>
        {newToken && (
          <div className="notice notice-success" role="status">
            <p>
              <strong>Terminal token (shown once).</strong> Enter it on the kiosk at <code>/attendance/kiosk</code>. Only its hash is stored.
            </p>
            <code className="token">{newToken}</code>
            <KioskAppSetup token={newToken} />
            <button className="link" onClick={() => setNewToken('')}>
              Hide
            </button>
          </div>
        )}
        <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Name</th>
              <th scope="col">Site</th>
              <th scope="col">Status</th>
              <th scope="col">Last seen</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            {terminals.map((t) => (
              <tr key={t.id}>
                <td>{t.name}</td>
                <td>{t.site}</td>
                <td>
                  <span className={`status status-${t.status}`}>{t.status}</span>
                </td>
                <td>{t.last_seen_at ?? 'never'}</td>
                <td>
                  <button
                    className={t.status === 'active' ? 'danger small' : 'secondary small'}
                    onClick={() => run(() => api(`/terminals/${t.id}/${t.status === 'active' ? 'disable' : 'enable'}`, { method: 'POST' }))}
                  >
                    {t.status === 'active' ? 'Disable' : 'Enable'}
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        </div>
        {may('devices', 'create') && <TerminalForm sites={sites} onCreated={(token) => { setNewToken(token); load(); }} onError={setError} />}
      </section>

      <SharedFieldsSettings onError={setError} />
      <WalletDownloadSettings onError={setError} canChange={may('devices', 'update')} />

      <section className="card" id="sites">
        <h2>Sites</h2>
        <ul className="plain">
          {sites.map((s) => (
            <li key={s.id}>
              {s.name} <small>({s.time_zone})</small>{' '}
              {may('devices', 'delete') && (
                <button type="button" className="danger small" aria-label={`Delete site ${s.name}`} onClick={() => removeSite(s)}>
                  Delete
                </button>
              )}
            </li>
          ))}
        </ul>
        {may('devices', 'create') && <SiteForm onSaved={load} onError={setError} />}
      </section>
      </>
      )}

      {may('users') && (
      <section className="card" id="accounts">
        <h2>Accounts</h2>
        <div className="toolbar unit-filters">
          <UnitFilters units={departments} place={place} onChange={setPlace} />
          <label>
            Search
            <input type="search" value={find} onChange={(e) => setFind(e.target.value)} placeholder="Name, username, role, employee number or unit" />
          </label>
          {filtering && <button type="button" className="secondary" onClick={() => { setFind(''); setPlace(ANYWHERE); }}>Clear</button>}
        </div>
        <p className="muted" role="status">
            {filtering ? `${found.length} of ${users.length} accounts` : `Showing ${shown.length} of ${users.length} accounts`}
            {!filtering && users.length > FEW && (
              <>
                {' · '}
                <button type="button" className="link" onClick={() => setAll(!all)}>{all ? 'Show fewer' : 'Show all'}</button>
              </>
            )}
        </p>
        {editing && (
          <EditUser
            key={editing.id}
            user={editing}
            roles={roles}
            registry={registry}
            departments={departments}
            self={editing.username === me.username}
            onDone={() => {
              setEditing(null);
              load();
            }}
            onError={setError}
          />
        )}
        <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Username</th>
              <th scope="col">Name</th>
              <th scope="col">Role</th>
              <th scope="col">Employee</th>
              <th scope="col">Unit</th>
              <th scope="col">Status</th>
            </tr>
          </thead>
          <tbody>
            {shown.length === 0 && <tr><td colSpan={6} className="muted">No account matches.</td></tr>}
            {shown.map((u) => (
              <tr key={u.id}>
                <td>
                  {u.username}
                  {u.auth_source === 'entra' && <small> (Microsoft)</small>}
                </td>
                <td>{u.display_name}</td>
                <td>
                  {u.role_name}
                  <br />
                  <small className="muted">{u.scope === 'all' ? 'Everyone' : u.scope === 'organisation' ? 'Organisation' : u.scope === 'team' ? 'Team' : 'Own records'}</small>
                </td>
                <td>{u.employee_id ?? '—'}</td>
                <td>
                  {u.department ?? u.staff_unit ?? '—'}
                  {u.department && u.staff_unit && u.staff_unit_id !== u.department_id && <><br /><small className="muted">Staff record: {u.staff_unit}</small></>}
                </td>
                <td>
                  {may('users', 'update') && (
                    <div className="actions">
                      <button className="secondary small" onClick={() => { setEditing(u); jump('accounts'); }}>
                        Edit
                      </button>
                      <button
                        className={u.active ? 'danger small' : 'secondary small'}
                        onClick={() => run(() => api(`/users/${u.id}/active`, { method: 'POST', body: { active: !u.active } }))}
                      >
                        {u.active ? 'Disable' : 'Enable'}
                      </button>
                    </div>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        </div>
        {may('users', 'create') && <UserForm roles={roles} registry={registry} departments={departments} onSaved={load} onError={setError} />}
      </section>
      )}

      <section className="card">
        <h2>Employees and credentials</h2>
        <p>
          Employees from the HR registry, Entra ID and self-registration, account requests and wallet credential issuance are on{' '}
          <Link to="/people">People &amp; credentials</Link>.
        </p>
      </section>
    </>
  );
}

function TerminalForm({ sites, onCreated, onError }: { sites: Site[]; onCreated: (token: string) => void; onError: (m: string) => void }) {
  const [name, setName] = useState('');
  const [siteId, setSiteId] = useState('');
  async function submit(event: FormEvent) {
    event.preventDefault();
    try {
      const result = await api<{ token: string }>('/terminals', { method: 'POST', body: { name, site_id: Number(siteId || sites[0]?.id) } });
      setName('');
      onCreated(result.token);
    } catch (e) {
      onError(describeError(e));
    }
  }
  return (
    <form className="inline-form" onSubmit={submit}>
      <input placeholder="Terminal name" value={name} onChange={(e) => setName(e.target.value)} required maxLength={200} />
      <select value={siteId} onChange={(e) => setSiteId(e.target.value)} aria-label="Site">
        {sites.map((s) => (
          <option key={s.id} value={s.id}>
            {s.name}
          </option>
        ))}
      </select>
      <button type="submit" className="primary">
        Register terminal
      </button>
    </form>
  );
}

function SiteForm({ onSaved, onError }: { onSaved: () => void; onError: (m: string) => void }) {
  const [name, setName] = useState('');
  async function submit(event: FormEvent) {
    event.preventDefault();
    try {
      await api('/sites', { method: 'POST', body: { name, time_zone: 'Pacific/Guadalcanal' } });
      setName('');
      onSaved();
    } catch (e) {
      onError(describeError(e));
    }
  }
  return (
    <form className="inline-form" onSubmit={submit}>
      <input placeholder="Site name" value={name} onChange={(e) => setName(e.target.value)} required maxLength={200} />
      <button type="submit" className="primary">
        Add site
      </button>
    </form>
  );
}

function EditUser({ user, roles, registry, departments, self, onDone, onError }: {
  user: UserRow;
  roles: RoleOption[];
  registry: RegistryRow[];
  departments: { id: number; name: string }[];
  self: boolean;
  onDone: () => void;
  onError: (m: string) => void;
}) {
  const [form, setForm] = useState({
    display_name: user.display_name,
    role: user.role,
    department_id: user.department_id ? String(user.department_id) : '',
    employee_id: user.employee_id ?? '',
  });
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  const role = roles.find((r) => r.code === form.role);
  async function submit(event: FormEvent) {
    event.preventDefault();
    try {
      await api(`/users/${user.id}`, {
        method: 'PUT',
        body: { ...form, department_id: form.department_id ? Number(form.department_id) : null, employee_id: form.employee_id || null },
      });
      onDone();
    } catch (e) {
      onError(describeError(e));
    }
  }
  return (
    <form className="form-grid photo-panel" onSubmit={submit}>
      <h3 className="wide">Edit {user.username}</h3>
      <label>
        Display name
        <input value={form.display_name} onChange={set('display_name')} required maxLength={200} />
      </label>
      <label>
        Role
        <select value={form.role} onChange={set('role')} disabled={self}>
          {roles.map((r) => (
            <option key={r.code} value={r.code}>
              {r.name}
            </option>
          ))}
        </select>
        {self ? <small className="hint">You cannot change your own role.</small> : role?.description && <small className="hint">{role.description}</small>}
      </label>
      {(role?.scope === 'team' || role?.scope === 'organisation') && (
        <label>
          {role.scope === 'team' ? 'Unit they supervise (optional)' : 'Ministry, division or unit they work for'}
          <select value={form.department_id} onChange={set('department_id')} required={role.scope === 'organisation'}>
            <option value="">{role?.scope === 'team' ? 'None: only the people who report to them' : 'Choose…'}</option>
            {treeOrder(departments).map((d) => (
              <option key={d.id} value={d.id}>
                {'\u00a0\u00a0'.repeat(d.depth)}
                {d.name}
              </option>
            ))}
          </select>
        </label>
      )}
      <label>
        Linked employee
        <select value={form.employee_id} onChange={set('employee_id')}>
          <option value="">None</option>
          {registry.map((r) => (
            <option key={r.employee_id} value={r.employee_id}>
              {r.display_name} ({r.employee_id})
            </option>
          ))}
        </select>
      </label>
      <p className="wide hint">Changing the role signs the person out; the new permissions apply when they sign in again.</p>
      <div className="wide actions">
        <button type="submit" className="primary">
          Save
        </button>
        <button type="button" className="secondary" onClick={onDone}>
          Cancel
        </button>
      </div>
    </form>
  );
}

function UserForm({ roles, registry, departments, onSaved, onError }: {
  roles: RoleOption[];
  registry: RegistryRow[];
  departments: { id: number; name: string }[];
  onSaved: () => void;
  onError: (m: string) => void;
}) {
  const empty = { sign_in: 'local', username: '', display_name: '', role: 'officer', employee_id: '', department_id: '', password: '' };
  const [form, setForm] = useState(empty);
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  async function submit(event: FormEvent) {
    event.preventDefault();
    try {
      await api('/users', {
        method: 'POST',
        body: {
          ...form,
          password: form.sign_in === 'entra' ? undefined : form.password,
          employee_id: form.employee_id || null,
          department_id: form.department_id ? Number(form.department_id) : null,
        },
      });
      setForm(empty);
      onSaved();
    } catch (e) {
      onError(describeError(e));
    }
  }
  return (
    <form className="form-grid" onSubmit={submit}>
      <h3 className="wide">Add account</h3>
      <label>
        Sign-in
        <select value={form.sign_in} onChange={set('sign_in')}>
          <option value="local">Username and password</option>
          <option value="entra">Microsoft (Entra ID)</option>
        </select>
      </label>
      {form.sign_in === 'entra' ? (
        <label>
          Microsoft username (e.g. jsmith@mof.gov.sb)
          <input type="email" value={form.username} onChange={set('username')} required />
        </label>
      ) : (
        <label>
          Username
          <input value={form.username} onChange={set('username')} required pattern="[A-Za-z0-9_-]+" />
        </label>
      )}
      <label>
        Display name
        <input value={form.display_name} onChange={set('display_name')} required />
      </label>
      <label>
        Role
        <select value={form.role} onChange={set('role')}>
          {roles.map((r) => (
            <option key={r.code} value={r.code}>
              {r.name}
            </option>
          ))}
        </select>
      </label>
      <label>
        Linked employee
        <select value={form.employee_id} onChange={set('employee_id')}>
          <option value="">None</option>
          {registry.map((r) => (
            <option key={r.employee_id} value={r.employee_id}>
              {r.display_name} ({r.employee_id})
            </option>
          ))}
        </select>
      </label>
      {['team', 'organisation'].includes(roles.find((r) => r.code === form.role)?.scope ?? '') && (
        <label>
          {roles.find((r) => r.code === form.role)?.scope === 'team' ? 'Unit they supervise (optional)' : 'Ministry, division or unit they work for'}
          <select value={form.department_id} onChange={set('department_id')} required={roles.find((r) => r.code === form.role)?.scope === 'organisation'}>
            <option value="">{roles.find((r) => r.code === form.role)?.scope === 'team' ? 'None: only the people who report to them' : 'Choose…'}</option>
            {departments.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </select>
        </label>
      )}
      {form.sign_in === 'local' && (
        <label>
          Initial password (12+ characters)
          <input type="password" value={form.password} onChange={set('password')} minLength={12} required autoComplete="new-password" />
        </label>
      )}
      <div className="wide">
        <button type="submit" className="primary">
          Create account
        </button>
      </div>
    </form>
  );
}

/** "Get SIG Identity" (1.1.23): the APK download page for staff, until Intune installs the app. */
function WalletDownloadSettings({ onError, canChange }: { onError: (m: string) => void; canChange: boolean }) {
  const [info, setInfo] = useState<WalletApp | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api<WalletApp>('/wallet-app')
      .then(setInfo)
      .catch((e) => onError(describeError(e)));
  }, [onError]);

  if (!info) return null;

  async function change(enabled: boolean) {
    setBusy(true);
    onError('');
    try {
      setInfo(await api<WalletApp>('/settings/wallet-download', { method: 'PUT', body: { enabled } }));
    } catch (e) {
      onError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  const address = `${window.location.origin}/get`;
  return (
    <section className="card">
      <h2>SIG Identity download</h2>
      <p>
        Staff install the SIG Identity wallet on Android phones from <a href="/get">{address.replace(/^https:\/\//, '')}</a>, without the
        Play Store. My attendance shows its QR code. Turn it off once Intune installs the app: the page then tells staff to use
        Company Portal.
      </p>
      <p>
        {info.apk ? (
          <>
            On this server: SIG Identity <strong>{info.apk.version}</strong>, {Math.round(info.apk.size / 1e6)} MB
            {info.apk.date && `, ${info.apk.date}`}.
          </>
        ) : (
          <>No SIG Identity APK on this server yet. It comes with a SIG Workforce update.</>
        )}
      </p>
      <label className="checkbox">
        <input type="checkbox" checked={info.enabled} disabled={!canChange || busy} onChange={(e) => change(e.target.checked)} /> Offer
        SIG Identity download
      </label>
      <p>
        <Link to="/get/poster">Print a poster</Link> with the QR code and the address, for notice boards and HR induction.
      </p>
    </section>
  );
}

interface SharedFields {
  selected: string[];
  available: { claim: string; label: string; required: boolean }[];
}

function SharedFieldsSettings({ onError }: { onError: (m: string) => void }) {
  const [settings, setSettings] = useState<SharedFields | null>(null);
  const [draft, setDraft] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    api<SharedFields>('/settings/kiosk-shared-fields')
      .then((s) => {
        setSettings(s);
        setDraft(s.selected);
      })
      .catch((e) => onError(describeError(e)));
  }, [onError]);

  if (!settings) return null;
  const changed = draft.join(',') !== settings.selected.join(',');

  function toggle(claim: string, on: boolean) {
    setSaved(false);
    setDraft((d) => (on ? [...d, claim] : d.filter((c) => c !== claim)));
  }

  async function save(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    onError('');
    try {
      const s = await api<SharedFields>('/settings/kiosk-shared-fields', { method: 'PUT', body: { fields: draft } });
      setSettings(s);
      setDraft(s.selected);
      setSaved(true);
    } catch (e) {
      onError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card">
      <h2>Fields shared at the kiosk</h2>
      <p>
        When an officer scans the kiosk code, SIG Identity shares these fields from their Office Digital ID automatically, with no
        prompts, and the clock-in or clock-out is recorded. Nothing else on the card is shared. Employee ID is always required.
      </p>
      <form onSubmit={save}>
        <fieldset>
          <legend>Shared fields</legend>
          {settings.available.map((f) => (
            <label key={f.claim} className="checkbox">
              <input
                type="checkbox"
                checked={f.required || draft.includes(f.claim)}
                disabled={f.required || busy}
                onChange={(e) => toggle(f.claim, e.target.checked)}
              />{' '}
              {f.label}
              {f.required && <small> (required)</small>}
            </label>
          ))}
        </fieldset>
        <button className="primary" type="submit" disabled={!changed || busy}>
          {busy ? 'Saving…' : 'Save'}
        </button>
        {saved && !changed && <span role="status"> Saved. New kiosk codes use these fields.</span>}
      </form>
    </section>
  );
}

/**
 * Setup code for the SIG Kiosk tablet app: it scans this to learn the server address and its
 * terminal token. Shown once with the token. The address must be one the tablet can reach.
 */
function KioskAppSetup({ token }: { token: string }) {
  const [server, setServer] = useState(() =>
    window.location.hostname === 'localhost' ? 'https://trust-attendance.support-si.quest' : window.location.origin,
  );
  const [qr, setQr] = useState('');

  useEffect(() => {
    QRCode.toDataURL(JSON.stringify({ sigkiosk: 1, server: server.replace(/\/+$/, ''), token }), {
      errorCorrectionLevel: 'M',
      margin: 2,
      width: 320,
    }).then(setQr);
  }, [server, token]);

  return (
    <details>
      <summary>Set up the SIG Kiosk tablet app</summary>
      <label>
        Server address the tablet uses
        <input value={server} onChange={(e) => setServer(e.target.value)} />
      </label>
      {qr && <img src={qr} alt="Kiosk app setup code" className="setup-qr" />}
      <p className="hint">In the app, choose <strong>Scan setup code</strong>. This code contains the terminal token: do not share it.</p>
    </details>
  );
}
