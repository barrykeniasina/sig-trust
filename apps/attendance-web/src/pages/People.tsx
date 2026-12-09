import { useCallback, useEffect, useState } from 'react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import CredentialOffer, { type Offer } from '../components/CredentialOffer';
import Notice from '../components/Notice';

interface Person {
  employee_id: string;
  display_name: string;
  department: string | null;
  employment_status: string;
  source: 'registry' | 'entra' | 'self';
  email: string | null;
  entra_linked: boolean;
  account: { username: string; auth_source: string } | null;
}
interface Registration {
  id: number;
  employee_id: string;
  display_name: string;
  email: string;
  username: string;
  department: string | null;
  organisation: string;
  division: string;
  status: 'pending' | 'approved' | 'rejected';
  requested_at: string;
  decided_by: string | null;
  decision_note: string | null;
  existing_employee: { display_name: string; source: string; employment_status: string } | null;
  employee_has_account: boolean;
}
interface EntraStatus {
  enabled: boolean;
  group_scoped: boolean;
  employee_id_attribute: string;
  auto_provision: boolean;
  redirect_uri: string;
  employees: number;
  last_sync: { at: string; by: string; counts: Record<string, number> } | null;
}

const SOURCE_LABELS: Record<string, string> = { registry: 'HR registry', entra: 'Entra ID', self: 'Self-registered' };

export default function People() {
  const { user } = useAuth();
  const [people, setPeople] = useState<Person[]>([]);
  const [registrations, setRegistrations] = useState<Registration[]>([]);
  const [entra, setEntra] = useState<EntraStatus | null>(null);
  const [filter, setFilter] = useState('');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [offer, setOffer] = useState<Offer | null>(null);
  const [busy, setBusy] = useState('');

  const load = useCallback(async () => {
    try {
      const [p, r, e] = await Promise.all([
        api<{ employees: Person[] }>('/people'),
        api<{ registrations: Registration[] }>('/registrations'),
        api<EntraStatus>('/entra/status'),
      ]);
      setPeople(p.employees);
      setRegistrations(r.registrations);
      setEntra(e);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  async function run(key: string, action: () => Promise<string | void>) {
    setBusy(key);
    setError('');
    setMessage('');
    try {
      const done = await action();
      if (done) setMessage(done);
      await load();
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy('');
    }
  }

  const issue = (p: Person) =>
    run(`issue:${p.employee_id}`, async () => {
      setOffer(await api<Offer>(`/people/${encodeURIComponent(p.employee_id)}/credential-offer`, { method: 'POST' }));
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });

  const decide = (r: Registration, decision: 'approve' | 'reject') => {
    let note: string | null = null;
    if (decision === 'reject') {
      note = window.prompt(`Reason for rejecting ${r.display_name} (shown in the audit trail):`);
      if (note === null) return;
    }
    run(`reg:${r.id}`, async () => {
      await api(`/registrations/${r.id}/decision`, { method: 'POST', body: { decision, note } });
      return decision === 'approve'
        ? `${r.display_name} can now sign in as "${r.username}". Issue their wallet credential below or let them get it from My attendance.`
        : `The request from ${r.display_name} was rejected.`;
    });
  };

  const sync = () =>
    run('sync', async () => {
      const result = await api<{ counts: Record<string, number> }>('/entra/sync', { method: 'POST' });
      const c = result.counts;
      return `Entra ID sync: ${c.seen} users read, ${c.created} added, ${c.updated} updated, ${c.linked} linked to registry records, ${c.removed} removed, ${c.skipped} skipped (no employee number).`;
    });

  const pending = registrations.filter((r) => r.status === 'pending');
  const decided = registrations.filter((r) => r.status !== 'pending').slice(0, 10);
  const q = filter.trim().toLowerCase();
  const shown = q ? people.filter((p) => `${p.employee_id} ${p.display_name} ${p.department ?? ''} ${p.email ?? ''}`.toLowerCase().includes(q)) : people;

  return (
    <>
      <h1>People &amp; credentials</h1>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{message}</Notice>
      {offer && <CredentialOffer offer={offer} onClose={() => setOffer(null)} />}

      <section className="card">
        <h2>Account requests {pending.length > 0 && <span className="badge">{pending.length} waiting</span>}</h2>
        <p className="hint">
          Officers without a government Microsoft account can request an account. Check each request against HR records before
          approving: an approved officer can get a credential that clocks them in.
        </p>
        {pending.length === 0 ? (
          <p className="muted">No requests waiting.</p>
        ) : (
          <table>
            <thead>
              <tr>
                <th scope="col">Requested</th>
                <th scope="col">Employee</th>
                <th scope="col">Department</th>
                <th scope="col">Username / email</th>
                <th scope="col">Check</th>
                <th scope="col">Decision</th>
              </tr>
            </thead>
            <tbody>
              {pending.map((r) => (
                <tr key={r.id}>
                  <td>{r.requested_at}</td>
                  <td>
                    {r.display_name}
                    <br />
                    <small>{r.employee_id}</small>
                  </td>
                  <td>
                    {r.department}
                    {r.division && <small> / {r.division}</small>}
                  </td>
                  <td>
                    {r.username}
                    <br />
                    <small>{r.email}</small>
                  </td>
                  <td>
                    {r.employee_has_account ? (
                      <span className="status status-inactive">Employee already has an account</span>
                    ) : r.existing_employee ? (
                      <>
                        Known as <strong>{r.existing_employee.display_name}</strong> ({SOURCE_LABELS[r.existing_employee.source]},{' '}
                        {r.existing_employee.employment_status})
                      </>
                    ) : (
                      <span className="status status-pending">Not in any directory: verify identity</span>
                    )}
                  </td>
                  <td className="actions">
                    <button className="primary small" disabled={!!busy || r.employee_has_account} onClick={() => decide(r, 'approve')}>
                      Approve
                    </button>{' '}
                    <button className="danger small" disabled={!!busy} onClick={() => decide(r, 'reject')}>
                      Reject
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {decided.length > 0 && (
          <details>
            <summary>Recent decisions</summary>
            <ul className="plain">
              {decided.map((r) => (
                <li key={r.id}>
                  {r.display_name} ({r.employee_id}): <strong>{r.status}</strong> by {r.decided_by}
                  {r.decision_note && <> — {r.decision_note}</>}
                </li>
              ))}
            </ul>
          </details>
        )}
      </section>

      {entra && (
        <section className="card">
          <h2>Microsoft Entra ID</h2>
          {entra.enabled ? (
            <>
              <p>
                Officers sign in with their government Microsoft account
                {entra.auto_provision ? '; an officer account is created on first sign-in' : ''}. Employees are matched on the Entra
                property <code>{entra.employee_id_attribute}</code>
                {entra.group_scoped ? ' and must be members of the attendance group' : ''}.
              </p>
              <p>
                {entra.employees} employees from Entra ID.{' '}
                {entra.last_sync ? `Last sync ${entra.last_sync.at} by ${entra.last_sync.by}.` : 'Not synchronised yet.'}
              </p>
              {user.role === 'admin' || user.role === 'hr' ? (
                <button className="primary" onClick={sync} disabled={!!busy}>
                  {busy === 'sync' ? 'Synchronising…' : 'Sync employees from Entra ID'}
                </button>
              ) : null}
            </>
          ) : (
            <Notice kind="info">
              Not configured. Register an app in Entra ID with the redirect URI <code>{entra.redirect_uri}</code>, grant Microsoft
              Graph <code>User.Read.All</code> (application, admin consent), then set <code>ENTRA_TENANT_ID</code>,{' '}
              <code>ENTRA_CLIENT_ID</code> and <code>ENTRA_CLIENT_SECRET</code> in <code>.env</code> and restart the attendance API.
            </Notice>
          )}
        </section>
      )}

      <section className="card">
        <h2>Employees</h2>
        <p className="hint">
          From the HR registry file, Entra ID and approved self-registrations. Issue a credential while the officer is present: they
          scan the QR code with SIG Trust Wallet and enter the one-time code.
        </p>
        <input className="filter" placeholder="Filter by name, number, department or email" value={filter} onChange={(e) => setFilter(e.target.value)} />
        <table>
          <thead>
            <tr>
              <th scope="col">Employee</th>
              <th scope="col">Department</th>
              <th scope="col">Source</th>
              <th scope="col">Account</th>
              <th scope="col">Status</th>
              <th scope="col">Wallet credential</th>
            </tr>
          </thead>
          <tbody>
            {shown.map((p) => (
              <tr key={p.employee_id}>
                <td>
                  {p.display_name}
                  <br />
                  <small>{p.employee_id}</small>
                </td>
                <td>{p.department ?? '—'}</td>
                <td>
                  <span className={`source source-${p.source}`}>{SOURCE_LABELS[p.source] ?? p.source}</span>
                  {p.entra_linked && p.source !== 'entra' && <small> + Entra</small>}
                </td>
                <td>{p.account ? `${p.account.username}${p.account.auth_source === 'entra' ? ' (Microsoft)' : ''}` : '—'}</td>
                <td>
                  <span className={`status status-${p.employment_status}`}>{p.employment_status}</span>
                </td>
                <td>
                  <button
                    className="secondary small"
                    disabled={!!busy || p.employment_status !== 'active'}
                    onClick={() => issue(p)}
                  >
                    {busy === `issue:${p.employee_id}` ? 'Creating…' : 'Issue credential'}
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  );
}
