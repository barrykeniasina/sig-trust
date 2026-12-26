import { useState } from 'react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import type { Member } from './EmployeeDirectory';

/** The employee record has another name, or another job title than the one in Entra. */
export const differs = (m: Member) => !!m.record && !m.disabled
  && ((!!m.name && m.record.name !== m.name.trim()) || (!!m.title?.trim() && m.record.title !== m.title.trim()));

/** Shows the Entra and Workforce details side by side, and copies the Entra ones on confirmation. */
export default function DirectoryDetails({ member, canEdit, onDone }: { member: Member; canEdit: boolean; onDone: (message: string) => void }) {
  const [reference, setReference] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const record = member.record!;
  const title = member.title?.trim() || null;

  async function save() {
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      await api(`/org/employee-directory/links/${member.linkId}/details`, { method: 'POST', body: {
        name: member.name.trim(), title, record_name: record.name, record_title: record.title,
        approval_reference: reference.trim(), confirmed: true,
      } });
      onDone(`Name and job title updated from Entra for ${member.name}.`);
    } catch (e) {
      setError(describeError(e));
      setBusy(false);
    }
  }

  return <form onSubmit={e => { e.preventDefault(); void save(); }}>
    <h3>Employee record differs from Entra</h3>
    <Notice kind="error">{error}</Notice>
    <dl>
      <dt>Name in Entra</dt><dd>{member.name}</dd>
      <dt>Name in Workforce</dt><dd>{record.name}</dd>
      <dt>Job title in Entra</dt><dd>{title || 'Not set. The Workforce title is kept.'}</dd>
      <dt>Job title in Workforce</dt><dd>{record.title || 'Not recorded'}</dd>
    </dl>
    {canEdit && <>
      <label>HR reference
        <input required minLength={3} maxLength={80} pattern="[A-Za-z0-9][A-Za-z0-9._\/\-]+" title="Letters, numbers, dots, dashes and slashes. No spaces."
          disabled={busy} value={reference} onChange={e => setReference(e.target.value)} />
      </label>
      <button className="primary" disabled={busy || reference.trim().length < 3}>{busy ? 'Saving…' : 'Use Entra name and job title'}</button>
    </>}
  </form>;
}
