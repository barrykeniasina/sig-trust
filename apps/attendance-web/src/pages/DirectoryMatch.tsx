import { useRef, useState } from 'react';
import { Link2, Unlink, X } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';
import type { Member } from './EmployeeDirectory';

type Option = {
  employee: string;
  name: string;
  email: string | null;
  title: string | null;
  unit: string;
  account: { id: number; username: string; role: string } | null;
  hints: string[];
  revision: string;
};
type Review = {
  options: Option[];
  success: string;
  onboarding: null | { reason: string } | {
    revision: string; name: string; title: string | null; email: string; unit: string; number: string;
  };
};
const endpoint = '/org/employee-directory';

export default function DirectoryMatch({ member, success, stale, onDone }: {
  member: Member;
  success: string;
  stale: boolean;
  onDone: (message: string) => void;
}) {
  const dialog = useRef<HTMLDialogElement>(null);
  const [review, setReview] = useState<Review>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [search, setSearch] = useState('');
  const [revision, setRevision] = useState('');
  const [includeLogin, setIncludeLogin] = useState(false);
  const [reference, setReference] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const [creating, setCreating] = useState(false);
  const [number, setNumber] = useState('');
  const proposal = review?.onboarding;
  const draft = creating && proposal && 'revision' in proposal ? proposal : null;
  const removing = !!member.linkId;
  const selected = review?.options.find(o => o.revision === revision);
  const outdated = !removing && (stale || (review && review.success !== success));

  function resetChoice() {
    setConfirmed(false);
    setIncludeLogin(false);
    setReference('');
    setRevision('');
    setCreating(false);
    setNumber('');
  }

  async function open() {
    setError('');
    resetChoice();
    setSearch('');
    setReview(undefined);
    dialog.current?.showModal();
    if (removing) return;
    setBusy(true);
    try {
      setReview(await api<Review>(endpoint + '/matches', {
        method: 'POST', body: { object_id: member.id },
      }));
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  async function save() {
    if (busy || !confirmed || outdated || (!selected && !removing && !draft)) return;
    setBusy(true);
    setError('');
    const approval = { confirmed, approval_reference: reference.trim() };
    try {
      if (removing) {
        await api(endpoint + '/links/' + member.linkId, { method: 'DELETE', body: approval });
      } else if (draft) {
        await api(endpoint + '/onboard', { method: 'POST', body: {
          ...approval, object_id: member.id, employee_id: number.trim(), revision: draft.revision,
        } });
      } else if (selected) {
        await api(endpoint + '/links', { method: 'POST', body: {
          ...approval, object_id: member.id, employee_id: selected.employee,
          revision: selected.revision, user_id: includeLogin ? selected.account?.id : null,
        } });
      }
      dialog.current?.close();
      onDone(draft ? 'Employee created and linked. Review their supervisor separately.' : removing ? 'Directory link removed. The employee and login are unchanged.' : 'Directory link saved. Sign-in and permissions are unchanged.');
    } catch (e) {
      setConfirmed(false);
      setError(e instanceof ApiError && e.status === 409 ? 'Refresh in progress. Please reopen the review shortly.' : describeError(e));
    } finally {
      setBusy(false);
    }
  }

  return <>
    <button type="button" className={removing ? 'ed-match' : 'ed-match primary'} disabled={busy} onClick={open}>
      {removing ? <Unlink size={15} /> : <Link2 size={15} />}{removing ? 'Remove directory link' : 'Review matches'}
    </button>
    <dialog className="ed-dialog" ref={dialog} aria-labelledby="match-title" onCancel={event => { if (busy) event.preventDefault(); }}>
      <form onSubmit={event => { event.preventDefault(); void save(); }}>
        <header>
          <h2 id="match-title">{removing ? 'Remove directory link' : 'Review employee match'}</h2>
          <button type="button" disabled={busy} onClick={() => dialog.current?.close()} aria-label="Close review"><X size={16} /></button>
        </header>
        <Notice kind="error">{error}</Notice>
        {outdated && <Notice kind="error">The snapshot changed or a refresh failed. Reload the directory and review again.</Notice>}
        {busy && !review && !removing && <p role="status">Checking eligible employee records…</p>}
        <div className="ed-comparison">
          <section>
            <h3>Entra member</h3>
            <strong>{member.name || 'Name missing'}</strong>
            <div>{member.title || 'Title missing'}</div>
            <div>{member.email || 'Email unavailable'}</div>
            <div>Employee number · {member.entraNumber || 'Missing'}</div>
            <small>Object ID · {member.id}</small>
          </section>
          <section>
            <h3>Workforce record</h3>
            {removing ? <><strong>{member.employeeNumber || 'Record unavailable'}</strong><div>Directory link #{member.linkId}</div></>
              : draft ? <>
                <strong>New employee · {number || 'Number required'}</strong>
                <div>{draft.name}</div><div>{draft.title}</div><div>{draft.email}</div>
                <div>{draft.unit}</div>
              </> : selected ? <>
                <strong>{selected.name} · {selected.employee}</strong>
                <div>{selected.title || 'Title missing'}</div><div>{selected.email || 'Email unavailable'}</div>
                <div>{selected.unit}</div>
                <strong className="ed-alert">{selected.hints.length ? selected.hints.join(' and ') + ' match' : 'No matching email or employee number. Verify with HR.'}</strong>
              </> : <p>Select an existing employee below.</p>}
          </section>
        </div>
        {review && !draft && !outdated && <>
          {!review.options.length ? <p>No eligible unlinked employees. Check placement, status and existing links with HR.</p> : <>
            <label>Find a Workforce employee
              <input type="search" value={search} disabled={busy} onChange={e => { setSearch(e.target.value); resetChoice(); }} placeholder="Name, employee number or work email" />
            </label>
            <div className="ed-options" role="radiogroup" aria-label="Eligible employees">
              {review.options.filter(o => [o.name, o.employee, o.email].join(' ').toLowerCase().includes(search.trim().toLowerCase())).map(o =>
                <label key={o.employee}>
                  <input type="radio" name="employee" disabled={busy} checked={revision === o.revision} onChange={() => { resetChoice(); setRevision(o.revision); }} />
                  <span>{o.name} · {o.employee}<small>{o.email || 'No work email'}</small></span>
                  <span>{o.hints.length ? o.hints.join(' and ') + ' match' : 'Manual review'}</span>
                </label>)}
            </div>
          </>}
          {proposal && ('reason' in proposal ? <p>{proposal.reason}</p> :
            <button type="button" disabled={busy} onClick={() => { resetChoice(); setError(''); setCreating(true); }}>
              No existing match? Create employee
            </button>)}
        </>}
        {draft && !outdated && <>
          <button type="button" disabled={busy} onClick={() => { resetChoice(); setError(''); }}>Back to existing matches</button>
          <label>HR employee number
            <input required maxLength={50} pattern="[A-Za-z0-9._\-]+" disabled={busy} value={number}
              onChange={e => { setNumber(e.target.value); setConfirmed(false); }} />
          </label>
          {draft.number && <small>Check the roster against Entra employee number {draft.number}.</small>}
        </>}
        {(removing || selected || draft) && !outdated && <>
          {selected && (selected.account ?
            <label className="ed-check"><input type="checkbox" disabled={busy} checked={includeLogin} onChange={e => { setIncludeLogin(e.target.checked); setConfirmed(false); }} />
              Include existing login {selected.account.username} ({selected.account.role})</label>
            : <p>This employee has no existing login. Only the employee record will be linked.</p>)}
          {draft ? <p>This creates an active Workforce employee in the unit shown and links the directory entry. No login or supervisor is assigned.</p> :
          <p>{removing ? 'This removes only the directory association, including any linked login.' : 'This records the association in the directory only.'} Sign-in, roles, supervisors and leave approvals stay unchanged.</p>}
          <label>HR approval reference
            <input required minLength={3} maxLength={80} disabled={busy} placeholder="HR ticket or approval number" value={reference}
              onChange={e => { setReference(e.target.value); setConfirmed(false); }} />
          </label>
          <label className="ed-check"><input type="checkbox" required disabled={busy} checked={confirmed} onChange={e => setConfirmed(e.target.checked)} />
            {draft ? 'I checked for existing records and verified the number, identity and unit against the approved HR roster.' : removing ? 'HR approved removing this directory link.' : 'I verified the identity against the HR roster and have approval for this link.'}</label>
          <button className={removing ? 'danger' : 'primary'} type="submit" disabled={!confirmed || reference.trim().length < 3 || busy}>
            {busy ? 'Saving…' : draft ? 'Create and link employee' : removing ? 'Confirm removal' : 'Confirm link'}
          </button>
        </>}
      </form>
    </dialog>
  </>;
}
