import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import CredentialOffer, { type Offer } from '../components/CredentialOffer';
import Notice from '../components/Notice';
import CameraCapture from '../components/CameraCapture';
import type { Reference } from '../types';
import UnitFilters, { ANYWHERE } from '../components/UnitFilters';
import { chain, type Unit } from '../units';
import PrintedCard, { type PrintableCard } from '../components/PrintedCard';

const PHOTO_BASE = '/attendance/api/v1';

interface Person {
  employee_id: string;
  display_name: string;
  department: string | null;
  department_id: number | null;
  employment_status: string;
  /** Disabled by HR here: syncs keep it disabled until HR enables it. */
  hold: { by: string | null; at: string; reason: string | null } | null;
  source: 'registry' | 'entra' | 'self' | 'manual';
  email: string | null;
  entra_linked: boolean;
  account: { username: string; auth_source: string } | null;
  /** face: the approved photo has a usable face for the kiosk's face check (null: not computed yet). */
  photo: { approved: boolean; pending: boolean; self_provided?: boolean; face: 'found' | 'not_found' | null };
  card: { card_id: string; number: string; expires_on: string } | null;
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
  has_photo: boolean;
}
interface EntraStatus {
  enabled: boolean;
  group_scoped: boolean;
  /** Active groups attached to units (Organisation page): the sync reads only those. */
  unit_groups?: number;
  employee_id_attribute: string;
  auto_provision: boolean;
  redirect_uri: string;
  employees: number;
  last_sync: { at: string; by: string; counts: Record<string, number> } | null;
}

const SOURCE_LABELS: Record<string, string> = { registry: 'HR registry', entra: 'Entra ID', self: 'Self-registered', manual: 'Entered by HR' };

export default function People() {
  const { user, may } = useAuth();
  const [people, setPeople] = useState<Person[]>([]);
  const [registrations, setRegistrations] = useState<Registration[]>([]);
  const [entra, setEntra] = useState<EntraStatus | null>(null);
  const [filter, setFilter] = useState('');
  const [units, setUnits] = useState<Unit[]>([]);
  const [place, setPlace] = useState(ANYWHERE);
  // View only without these (the Corporate Services officer): the server refuses the rest too.
  const canCreate = may('people', 'create');
  const canUpdate = may('people', 'update');
  const seesRequests = may('registrations');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [offer, setOffer] = useState<Offer | null>(null);
  const [busy, setBusy] = useState('');
  const [photoFor, setPhotoFor] = useState<Person | null>(null);
  const [printing, setPrinting] = useState<PrintableCard | null>(null);
  const [printVariant, setPrintVariant] = useState<'card' | 'qr'>('card');
  // Changes after every reload so photo <img> tags fetch the current image.
  const [version, setVersion] = useState(0);

  const load = useCallback(async () => {
    try {
      const [p, r, e, ref] = await Promise.all([
        api<{ employees: Person[] }>('/people'),
        seesRequests ? api<{ registrations: Registration[] }>('/registrations') : { registrations: [] },
        api<EntraStatus>('/entra/status'),
        api<Reference>('/reference'),
      ]);
      setPeople(p.employees);
      setRegistrations(r.registrations);
      setEntra(e);
      setUnits(ref.departments);
      setVersion((v) => v + 1);
    } catch (e) {
      setError(describeError(e));
    }
  }, [seesRequests]);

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

  const top = () => window.scrollTo({ top: 0, behavior: 'smooth' });
  const enc = encodeURIComponent;

  const printNew = (p: Person, variant: 'card' | 'qr' = 'card') => {
    if (p.card && !window.confirm(`Printing a new card for ${p.display_name} cancels card ${p.card.number}. Continue?`)) return;
    run(`card:${p.employee_id}`, async () => {
      setPrinting(await api<PrintableCard>(`/people/${enc(p.employee_id)}/cards`, { method: 'POST' }));
      setPrintVariant(variant);
      setPhotoFor(null);
      top();
    });
  };

  const reprint = (p: Person, variant: 'card' | 'qr' = 'card') =>
    run(`card:${p.employee_id}`, async () => {
      setPrinting(await api<PrintableCard>(`/people/${enc(p.employee_id)}/cards/${p.card!.card_id}/reprint`, { method: 'POST' }));
      setPrintVariant(variant);
      setPhotoFor(null);
      top();
    });

  const cancelCard = (p: Person) => {
    const reason = window.prompt(`Why is card ${p.card!.number} of ${p.display_name} being cancelled? (for example: lost)`);
    if (reason === null) return;
    run(`card:${p.employee_id}`, async () => {
      await api(`/people/${enc(p.employee_id)}/cards/${p.card!.card_id}/cancel`, { method: 'POST', body: { reason } });
      if (printing?.card_id === p.card!.card_id) setPrinting(null);
      return `Card ${p.card!.number} of ${p.display_name} cancelled. Kiosks refuse it from their next update.`;
    });
  };

  const decide = (r: Registration, decision: 'approve' | 'reject') => {
    let note: string | null = null;
    if (decision === 'reject') {
      note = window.prompt(`Reason for rejecting ${r.display_name} (shown in the audit trail):`);
      if (note === null) return;
    }
    run(`reg:${r.id}`, async () => {
      await api(`/registrations/${r.id}/decision`, { method: 'POST', body: { decision, note } });
      return decision === 'approve'
        ? `${r.display_name} can now sign in as "${r.username}". Issue their wallet credential below or let them get it from My attendance. Confirm their photo with them in person (Photo column below).`
        : `The request from ${r.display_name} was rejected.`;
    });
  };

  const sync = () =>
    run('sync', async () => {
      const result = await api<{ mode: 'groups' | 'directory'; counts: Record<string, number>; groups?: { group: string; counts: Record<string, number> }[] }>('/entra/sync', { method: 'POST' });
      const c = result.counts;
      if (result.mode === 'groups') {
        return `Entra ID sync of ${result.groups?.length ?? 0} group(s) (${(result.groups ?? []).map((g) => g.group).join(', ')}): ${c.seen} members read, ${c.added} added, ${c.linked} linked, ${c.placed} placed in a unit, ${c.updated} updated, ${c.removed} removed, ${c.skipped} skipped (no record and the group does not add members). Supervisors from Entra managers: ${c.supervisors_set ?? 0} set, ${c.supervisors_kept ?? 0} kept as chosen by HR.`;
      }
      return `Entra ID sync: ${c.seen} users read, ${c.created} added, ${c.updated} updated, ${c.linked} linked to registry records, ${c.removed} removed, ${c.skipped} skipped (no employee number or matching email). Supervisors from Entra managers: ${c.supervisors_set ?? 0} set, ${c.supervisors_cleared ?? 0} cleared, ${c.supervisors_kept ?? 0} kept as chosen by HR, ${c.managers_unknown ?? 0} managers not in attendance, ${c.supervisor_roles_given ?? 0} new supervisor accounts.`;
    });

  const changeEmail = (p: Person) => {
    const value = window.prompt(
      `Work email of ${p.display_name}. Leave empty to remove it.\n\nA Microsoft account with this email and no employee number in Entra ID signs in as this employee.`,
      p.email ?? '',
    );
    if (value === null) return;
    run(`email:${p.employee_id}`, async () => {
      const r = await api<{ email: string | null }>(`/people/${enc(p.employee_id)}/email`, { method: 'PUT', body: { email: value.trim() || null } });
      return r.email ? `${p.display_name}: email set to ${r.email}.` : `${p.display_name}: email removed.`;
    });
  };

  /** Disable, enable or delete a staff record (delete: only a disabled one; restored under Deleted items). */
  const setHold = (p: Person, action: 'disable' | 'enable' | 'delete') => {
    let reason: string | null = null;
    if (action === 'disable') {
      reason = window.prompt(
        `Disable ${p.display_name} (${p.employee_id})?\n\nThey cannot clock in or sign in, and their accounts are disabled. Entra ID and the registry file do not turn them back on: only "Enable" here does.\n\nReason (optional):`,
        '',
      );
      if (reason === null) return;
    } else if (action === 'delete') {
      reason = window.prompt(
        `Delete the staff record of ${p.display_name} (${p.employee_id})?\n\nIt disappears from staff lists and reports. Their attendance history is kept, and the record can be restored under Deleted items.\n\nReason (optional):`,
        '',
      );
      if (reason === null) return;
    }
    run(`hold:${p.employee_id}`, async () => {
      const r = await api<{ accounts_disabled?: number; accounts_enabled?: number }>(`/people/${enc(p.employee_id)}/${action}`, {
        method: 'POST',
        body: { reason: reason?.trim() || null },
      });
      if (action === 'disable') return `${p.display_name} disabled${r.accounts_disabled ? `, with ${r.accounts_disabled} account(s)` : ''}.`;
      if (action === 'enable') return `${p.display_name} enabled again${r.accounts_enabled ? `, with ${r.accounts_enabled} account(s)` : ''}.`;
      return `${p.display_name} deleted. Restore it under Deleted items if needed.`;
    });
  };

  const own = (p: Person) => user.employee_id === p.employee_id;
  const pending = registrations.filter((r) => r.status === 'pending');
  const decided = registrations.filter((r) => r.status !== 'pending').slice(0, 10);
  const q = filter.trim().toLowerCase();
  const byId = new Map(units.map((u) => [u.id, u]));
  // The lowest one chosen counts, with everything below it.
  const within = Number(place.unit || place.division || place.ministry);
  const shown = people.filter((p) => (!q || `${p.employee_id} ${p.display_name} ${p.department ?? ''} ${p.email ?? ''}`.toLowerCase().includes(q))
    && (!within || chain(p.department_id, byId).has(within)));

  return (
    <>
      <h1>People &amp; credentials</h1>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{message}</Notice>
      {offer && <CredentialOffer offer={offer} onClose={() => setOffer(null)} />}
      {printing && (
        <PrintedCard
          card={printing}
          photoUrl={`${PHOTO_BASE}/people/${enc(printing.employee_id)}/photo?v=${version}`}
          variant={printVariant}
          onClose={() => setPrinting(null)}
        />
      )}
      {photoFor && (
        <PhotoPanel
          person={people.find((p) => p.employee_id === photoFor.employee_id) ?? photoFor}
          version={version}
          own={user.employee_id === photoFor.employee_id}
          onDone={(text) => { setMessage(text); load(); }}
          onClose={() => setPhotoFor(null)}
        />
      )}

      {seesRequests && <section className="card">
        <h2>Account requests {pending.length > 0 && <span className="badge">{pending.length} waiting</span>}</h2>
        <p className="hint">
          Officers without a government Microsoft account can request an account. Check each request against HR records before
          approving: an approved officer can get a credential that clocks them in.
        </p>
        {pending.length === 0 ? (
          <p className="muted">No requests waiting.</p>
        ) : (
          <div className="table-wrap"><table>
            <thead>
              <tr>
                <th scope="col">Requested</th>
                <th scope="col">Photo</th>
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
                    {r.has_photo ? (
                      <a href={`${PHOTO_BASE}/registrations/${r.id}/photo`} target="_blank" rel="noreferrer">
                        <img className="thumb" src={`${PHOTO_BASE}/registrations/${r.id}/photo?v=${version}`} alt={`Photo of ${r.display_name}`} loading="lazy" />
                      </a>
                    ) : (
                      <small>None</small>
                    )}
                  </td>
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
          </table></div>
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
      </section>}

      {entra && (
        <section className="card">
          <h2>Microsoft Entra ID</h2>
          {entra.enabled ? (
            <>
              <p>
                Officers sign in with their government Microsoft account
                {entra.auto_provision ? '; an officer account is created on first sign-in' : ''}. Employees are matched on the Entra
                property <code>{entra.employee_id_attribute}</code>, or, without it, on the email of an employee from the registry
                file or entered by HR
                {entra.unit_groups
                  ? `. The sync reads only the ${entra.unit_groups} Entra group(s) attached to units on the Organisation page`
                  : entra.group_scoped
                    ? '. They must be members of the attendance group'
                    : ''}
                .
              </p>
              <p>
                {entra.employees} employees from Entra ID.{' '}
                {entra.last_sync ? `Last sync ${entra.last_sync.at} by ${entra.last_sync.by}.` : 'Not synchronised yet.'}
              </p>
              {may('people', 'update') && (user?.scope === 'all' || (user?.scope === 'organisation' && !!entra.unit_groups)) ? (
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

      {canCreate && <AddEmployee onSaved={(text) => { setMessage(text); load(); }} />}

      <section className="card">
        <h2>Employees</h2>
        <p className="hint">
          From the HR registry file, Entra ID and approved self-registrations.
          {canCreate && ' Issue a credential while the officer is present: they scan the QR code with SIG Identity and enter the one-time code.'}
        </p>
        <div className="toolbar unit-filters">
          <UnitFilters units={units} place={place} onChange={setPlace} />
          <label>Search
            <input placeholder="Name, number, department or email" value={filter} onChange={(e) => setFilter(e.target.value)} />
          </label>
          {(q || within > 0) && <button className="secondary" onClick={() => { setFilter(''); setPlace(ANYWHERE); }}>Clear</button>}
        </div>
        <p className="muted" role="status">{shown.length === people.length ? `${people.length} employees` : `${shown.length} of ${people.length} employees`}</p>
        <div className="table-wrap"><table>
          <thead>
            <tr>
              <th scope="col">Employee</th>
              <th scope="col">Department</th>
              <th scope="col">Source</th>
              <th scope="col">Account</th>
              <th scope="col">Status</th>
              <th scope="col">Photo</th>
              <th scope="col">QR card</th>
              {canCreate && <th scope="col">Wallet credential</th>}
            </tr>
          </thead>
          <tbody>
            {shown.map((p) => (
              <tr key={p.employee_id}>
                <td>
                  {p.display_name}
                  <br />
                  <small>{p.employee_id}</small>
                  {p.email && (
                    <>
                      <br />
                      <small>{p.email}</small>
                    </>
                  )}
                  {may('performance') && (
                    <>
                      <br />
                      <Link className="link small" to={`/reports/person/${encodeURIComponent(p.employee_id)}`}>
                        Attendance
                      </Link>
                    </>
                  )}
                  {may('people', 'update') && p.source !== 'entra' && (
                    <>
                      <br />
                      <button className="link small" disabled={!!busy} onClick={() => changeEmail(p)}>
                        {p.email ? 'Change email' : 'Add email'}
                      </button>
                    </>
                  )}
                </td>
                <td>{p.department ?? '—'}</td>
                <td>
                  <span className={`source source-${p.source}`}>{SOURCE_LABELS[p.source] ?? p.source}</span>
                  {p.entra_linked && p.source !== 'entra' && <small> + Entra</small>}
                </td>
                <td>{p.account ? `${p.account.username}${p.account.auth_source === 'entra' ? ' (Microsoft)' : ''}` : '—'}</td>
                <td>
                  <span className={`status status-${p.hold ? 'inactive' : p.employment_status}`}>{p.hold ? 'disabled' : p.employment_status}</span>
                  {p.hold && (
                    <small className="muted" style={{ display: 'block' }} title={p.hold.reason ?? undefined}>
                      by {p.hold.by?.replace(/^user:/, '') ?? '—'}, {p.hold.at}
                      {p.hold.reason ? `: ${p.hold.reason}` : ''}
                    </small>
                  )}
                  {!own(p) && (
                    <div className="actions">
                      {may('people', 'update') && !p.hold && (
                        <button className="secondary small" disabled={!!busy} onClick={() => setHold(p, 'disable')}>
                          Disable
                        </button>
                      )}
                      {may('people', 'update') && p.hold && (
                        <button className="secondary small" disabled={!!busy} onClick={() => setHold(p, 'enable')}>
                          Enable
                        </button>
                      )}
                      {may('people', 'delete') && p.hold && (
                        <button className="secondary small danger" disabled={!!busy} onClick={() => setHold(p, 'delete')}>
                          Delete
                        </button>
                      )}
                    </div>
                  )}
                </td>
                <td>
                  <div className="actions">
                    {p.photo.approved && (
                      <img className="thumb" src={`${PHOTO_BASE}/people/${encodeURIComponent(p.employee_id)}/photo?v=${version}`} alt={`Photo of ${p.display_name}`} loading="lazy" />
                    )}
                    <div>
                      {p.photo.pending ? (
                        <span className="status status-pending">To confirm</span>
                      ) : !p.photo.approved ? (
                        <span className="status status-inactive">No photo</span>
                      ) : p.photo.self_provided ? (
                        <span className="status status-pending" title="Taken by the officer in My attendance. Their kiosk clock-ins go to review until you confirm it with them in person">
                          Taken by officer
                        </span>
                      ) : p.photo.face === 'not_found' ? (
                        <span className="status status-exception" title="The kiosk cannot check this person's face: retake the photo, facing the camera">
                          No face found
                        </span>
                      ) : null}
                      <br />
                      {canUpdate && <button className="secondary small" disabled={!!busy || p.employment_status !== 'active'} onClick={() => { setPhotoFor(p); window.scrollTo({ top: 0, behavior: 'smooth' }); }}>
                        {p.photo.pending || p.photo.self_provided ? 'Review' : p.photo.approved ? 'Retake' : 'Take photo'}
                      </button>}
                    </div>
                  </div>
                </td>
                <td>
                  {p.card ? (
                    <>
                      <small>
                        {p.card.number}
                        <br />
                        until {p.card.expires_on}
                      </small>
                      <div className="actions">
                        {canUpdate && <button className="secondary small" disabled={!!busy || own(p)} onClick={() => reprint(p)}>
                          Print
                        </button>}
                        {canUpdate && <button
                          className="secondary small"
                          disabled={!!busy || own(p)}
                          title="Show only the QR code, to photograph with a phone or print"
                          onClick={() => reprint(p, 'qr')}
                        >
                          QR only
                        </button>}
                        {canCreate && <button className="secondary small" disabled={!!busy || own(p) || p.employment_status !== 'active' || !p.photo.approved} onClick={() => printNew(p)}>
                          New
                        </button>}
                        {may('people', 'delete') && <button className="danger small" disabled={!!busy} onClick={() => cancelCard(p)}>
                          Cancel
                        </button>}
                      </div>
                    </>
                  ) : !canCreate ? (
                    '—'
                  ) : (
                    <button
                      className="secondary small"
                      disabled={!!busy || own(p) || p.employment_status !== 'active' || !p.photo.approved}
                      title={!p.photo.approved ? 'Needs an approved photo first' : own(p) ? 'Another HR officer must print your card' : undefined}
                      onClick={() => printNew(p)}
                    >
                      {busy === `card:${p.employee_id}` ? 'Creating…' : 'Print card'}
                    </button>
                  )}
                  {!p.card && canCreate && (
                    <button
                      className="secondary small"
                      disabled={!!busy || own(p) || p.employment_status !== 'active' || !p.photo.approved}
                      title="Create the card and show only its QR code, to photograph with a phone or print"
                      onClick={() => printNew(p, 'qr')}
                    >
                      QR only
                    </button>
                  )}
                </td>
                {canCreate && <td>
                  <button
                    className="secondary small"
                    disabled={!!busy || p.employment_status !== 'active'}
                    onClick={() => issue(p)}
                  >
                    {busy === `issue:${p.employee_id}` ? 'Creating…' : 'Issue credential'}
                  </button>
                </td>}
              </tr>
            ))}
          </tbody>
        </table></div>
      </section>
    </>
  );
}

interface Account {
  id: number;
  username: string;
  display_name: string;
  role: string;
  auth_source: string;
}

const EMPTY = { employee_id: '', display_name: '', department_id: '', division: '', email: '', account_id: '' };

/** HR enters an employee who is not in the registry file or Entra ID, optionally linking an account. */
function AddEmployee({ onSaved }: { onSaved: (message: string) => void }) {
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(EMPTY);
  const [departments, setDepartments] = useState<{ id: number; name: string }[]>([]);
  const [accounts, setAccounts] = useState<Account[]>([]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [error, setError] = useState('');
  const set = (key: keyof typeof EMPTY) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  useEffect(() => {
    if (!open) return;
    Promise.all([
      api<{ departments: { id: number; name: string }[] }>('/registry'),
      api<{ accounts: Account[] }>('/people/unlinked-accounts'),
    ])
      .then(([r, a]) => {
        setDepartments(r.departments);
        setAccounts(a.accounts);
      })
      .catch((e) => setError(describeError(e)));
  }, [open]);

  // Picking an account fills in the name when it is still empty.
  function pickAccount(id: string) {
    const account = accounts.find((a) => String(a.id) === id);
    setForm({ ...form, account_id: id, display_name: form.display_name || account?.display_name || '' });
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    setErrors({});
    setError('');
    try {
      const result = await api<{ employee_id: string; linked_account: string | null }>('/people', {
        method: 'POST',
        body: {
          ...form,
          department_id: Number(form.department_id),
          account_id: form.account_id ? Number(form.account_id) : null,
          email: form.email.trim(),
        },
      });
      setForm(EMPTY);
      setOpen(false);
      onSaved(
        `${result.employee_id} added` +
          (result.linked_account ? ` and linked to the account "${result.linked_account}"` : '') +
          '. Use Issue credential below to put the credential in their wallet.',
      );
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) setErrors(e.fields);
      else setError(describeError(e));
    }
  }

  const fieldError = (key: string) => (errors[key]?.[0] ? <span className="field-error" role="alert">{errors[key][0]}</span> : null);

  return (
    <section className="card">
      <h2>Add employee</h2>
      <p className="hint">
        For staff who are not in the HR registry file or Entra ID. Accounts created under Administration need an employee record
        before they can receive a wallet credential: link them here.
      </p>
      {!open ? (
        <button className="secondary" onClick={() => setOpen(true)}>
          Add employee
        </button>
      ) : (
        <form className="form-grid" onSubmit={submit}>
          <Notice kind="error">{error}</Notice>
          <label>
            Link to existing account (optional)
            <select value={form.account_id} onChange={(e) => pickAccount(e.target.value)}>
              <option value="">No account</option>
              {accounts.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.username} — {a.display_name} ({a.role})
                </option>
              ))}
            </select>
            {fieldError('account_id')}
          </label>
          <label>
            Employee number
            <input value={form.employee_id} onChange={set('employee_id')} required maxLength={50} pattern="[A-Za-z0-9._\-]+" />
            {fieldError('employee_id')}
          </label>
          <label>
            Full name (as on the credential)
            <input value={form.display_name} onChange={set('display_name')} required maxLength={200} />
            {fieldError('display_name')}
          </label>
          <label>
            Department
            <select value={form.department_id} onChange={set('department_id')} required>
              <option value="">Choose…</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </select>
            {fieldError('department_id')}
          </label>
          <label>
            Division (optional)
            <input value={form.division} onChange={set('division')} maxLength={200} />
          </label>
          <label>
            Work email
            <input type="email" value={form.email} onChange={set('email')} required maxLength={254} placeholder="name@sig.gov.sb" />
            {fieldError('email')}
          </label>
          <div className="wide">
            <button type="submit" className="primary">
              Add employee
            </button>{' '}
            <button type="button" className="secondary" onClick={() => setOpen(false)}>
              Cancel
            </button>
          </div>
        </form>
      )}
    </section>
  );
}

/**
 * HR checks the officer's photo with the officer in front of them: confirm the photo sent
 * with their registration, or take a new one (approved at once). Never for your own record.
 */
function PhotoPanel({ person, version, own, onDone, onClose }: {
  person: Person;
  version: number;
  own: boolean;
  onDone: (message: string) => void;
  onClose: () => void;
}) {
  const [photo, setPhoto] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const base = `${PHOTO_BASE}/people/${encodeURIComponent(person.employee_id)}/photo`;

  async function send(action: () => Promise<unknown>, message: string) {
    setBusy(true);
    setError('');
    try {
      const result = (await action()) as { face?: string } | null;
      setPhoto('');
      onDone(
        message +
          (result?.face === 'not_found'
            ? ' Warning: no face was found in this photo, so the kiosk cannot check it. Retake it with the person facing the camera, close up, in good light.'
            : result?.face === 'found'
              ? ' The kiosk can now check their face.'
              : ''),
      );
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'OWN_PHOTO_NOT_ALLOWED' ? 'You cannot take or confirm your own photo.' : describeError(e));
    } finally {
      setBusy(false);
    }
  }

  const decide = (decision: 'approve' | 'reject') => {
    let note: string | null = null;
    if (decision === 'reject') {
      note = window.prompt(`Why is this photo not right for ${person.display_name}? (shown in the audit trail)`);
      if (note === null) return;
    }
    send(
      () => api(`/people/${encodeURIComponent(person.employee_id)}/photo/decision`, { method: 'POST', body: { decision, note } }),
      decision === 'approve' ? `Photo of ${person.display_name} confirmed.` : `Photo of ${person.display_name} rejected. Take a new one with them.`,
    );
  };

  const save = () =>
    send(
      () => api(`/people/${encodeURIComponent(person.employee_id)}/photo`, { method: 'POST', body: { photo } }),
      `New photo of ${person.display_name} saved.`,
    );

  return (
    <section className="photo-panel" aria-label={`Photo of ${person.display_name}`}>
      <h2>
        Photo: {person.display_name} <small>{person.employee_id}</small>
      </h2>
      <p className="hint">
        Used for the face check when this person clocks in with a printed QR card. Check it with the person in front of you.
      </p>
      <Notice kind="error">{error}</Notice>
      {own ? (
        <Notice kind="info">This is your own employee record. Another HR officer must take or confirm your photo.</Notice>
      ) : (
        <div className="photo-compare">
          {person.photo.approved && (
            <figure>
              <img className="camera-frame" src={`${base}?v=${version}`} alt="Current photo" />
              <figcaption>{person.photo.self_provided ? 'Taken by the officer in My attendance, not yet confirmed' : 'Current photo (approved)'}</figcaption>
              {person.photo.self_provided && !person.photo.pending && (
                <div className="camera-actions">
                  <button className="primary" disabled={busy} onClick={() => decide('approve')}>
                    Confirm: this is them
                  </button>
                  <button className="danger" disabled={busy} onClick={() => decide('reject')}>
                    Reject
                  </button>
                </div>
              )}
            </figure>
          )}
          {person.photo.pending && (
            <figure>
              <img className="camera-frame" src={`${base}?status=pending&v=${version}`} alt="Photo sent by the officer" />
              <figcaption>Sent with their account request</figcaption>
              <div className="camera-actions">
                <button className="primary" disabled={busy} onClick={() => decide('approve')}>
                  Confirm: this is them
                </button>
                <button className="danger" disabled={busy} onClick={() => decide('reject')}>
                  Reject
                </button>
              </div>
            </figure>
          )}
          <figure>
            <CameraCapture value={photo} onChange={setPhoto} />
            <figcaption>{person.photo.approved || person.photo.pending ? 'Or take a new photo now' : 'Take their photo now'}</figcaption>
            {photo && (
              <div className="camera-actions">
                <button className="primary" disabled={busy} onClick={save}>
                  {busy ? 'Saving…' : 'Save photo'}
                </button>
              </div>
            )}
          </figure>
        </div>
      )}
      <p>
        <button className="secondary" onClick={onClose}>
          Close
        </button>
      </p>
    </section>
  );
}
