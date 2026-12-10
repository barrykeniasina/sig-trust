import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import QRCode from 'qrcode';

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
  employee_id: string | null;
  department: string | null;
  active: boolean;
  auth_source?: string;
}
interface RegistryRow {
  employee_id: string;
  display_name: string;
  department: string | null;
  employment_status: string;
}

const ROLES = ['officer', 'supervisor', 'hr', 'admin', 'auditor'];

export default function Admin() {
  const [terminals, setTerminals] = useState<Terminal[]>([]);
  const [sites, setSites] = useState<Site[]>([]);
  const [users, setUsers] = useState<UserRow[]>([]);
  const [registry, setRegistry] = useState<RegistryRow[]>([]);
  const [departments, setDepartments] = useState<{ id: number; name: string }[]>([]);
  const [error, setError] = useState('');
  const [newToken, setNewToken] = useState('');

  const load = useCallback(async () => {
    try {
      const [t, s, u, r] = await Promise.all([
        api<{ terminals: Terminal[] }>('/terminals'),
        api<{ sites: Site[] }>('/sites'),
        api<{ users: UserRow[] }>('/users'),
        api<{ employees: RegistryRow[]; departments: { id: number; name: string }[] }>('/registry'),
      ]);
      setTerminals(t.terminals);
      setSites(s.sites);
      setUsers(u.users);
      setRegistry(r.employees);
      setDepartments(r.departments);
    } catch (e) {
      setError(describeError(e));
    }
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

  return (
    <>
      <h1>Administration</h1>
      <Notice kind="error">{error}</Notice>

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
        <TerminalForm sites={sites} onCreated={(token) => { setNewToken(token); load(); }} onError={setError} />
      </section>

      <SharedFieldsSettings onError={setError} />

      <section className="card">
        <h2>Sites</h2>
        <ul className="plain">
          {sites.map((s) => (
            <li key={s.id}>
              {s.name} <small>({s.time_zone})</small>
            </li>
          ))}
        </ul>
        <SiteForm onSaved={load} onError={setError} />
      </section>

      <section className="card">
        <h2>Accounts</h2>
        <table>
          <thead>
            <tr>
              <th scope="col">Username</th>
              <th scope="col">Name</th>
              <th scope="col">Role</th>
              <th scope="col">Employee</th>
              <th scope="col">Department scope</th>
              <th scope="col">Status</th>
            </tr>
          </thead>
          <tbody>
            {users.map((u) => (
              <tr key={u.id}>
                <td>
                  {u.username}
                  {u.auth_source === 'entra' && <small> (Microsoft)</small>}
                </td>
                <td>{u.display_name}</td>
                <td>{u.role}</td>
                <td>{u.employee_id ?? '—'}</td>
                <td>{u.department ?? '—'}</td>
                <td>
                  <button
                    className={u.active ? 'danger small' : 'secondary small'}
                    onClick={() => run(() => api(`/users/${u.id}/active`, { method: 'POST', body: { active: !u.active } }))}
                  >
                    {u.active ? 'Disable' : 'Enable'}
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <UserForm registry={registry} departments={departments} onSaved={load} onError={setError} />
      </section>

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

function UserForm({ registry, departments, onSaved, onError }: {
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
          {ROLES.map((r) => (
            <option key={r}>{r}</option>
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
      {form.role === 'supervisor' && (
        <label>
          Supervises department
          <select value={form.department_id} onChange={set('department_id')} required>
            <option value="">Choose…</option>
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
        When an officer scans the kiosk code, SIG Trust Wallet shares these fields from their Office Digital ID automatically, with no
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
        <button type="submit" disabled={!changed || busy}>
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
