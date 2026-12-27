import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../auth';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';

export type GroupLink = { id: number; name: string; group_id: string; unit_id: number; path: string; active: boolean; module_on?: boolean; directory?: boolean };
type Match = { id: string; displayName: string };
const url = '/org/reporting-groups';

export function ReportingGroups({ unit }: { unit: { id: number; name: string; active: boolean } }) {
  const { may, user } = useAuth();
  const [links, setLinks] = useState<GroupLink[]>([]);
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<Match[]>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const reload = useCallback(async () => setLinks(await api<GroupLink[]>(url)), []);
  useEffect(() => { reload().catch(e => setError(describeError(e))); }, [reload]);
  const here = links.filter(link => link.unit_id === unit.id);
  async function run(action: () => Promise<void>) {
    setError('');
    setBusy(true);
    try { await action(); }
    catch (e) { setError(e instanceof ApiError ? Object.values(e.fields).flat()[0] || describeError(e) : describeError(e)); }
    finally { setBusy(false); }
  }
  function change(item: Match, unlink?: number) {
    if (!window.confirm(unlink ? `Remove ${item.displayName} from reporting at ${unit.name}?`
      : `Link ${item.displayName} to ${unit.name}? People with access to reporting lines here will see its active members, including nested groups.`)) return;
    void run(async () => {
      await api(unlink ? url + '/' + unlink : url, unlink ? { method: 'DELETE' }
        : { method: 'POST', body: { unit_id: unit.id, group_id: item.id } });
      setResults(undefined);
      setQuery('');
      await reload();
    });
  }
  function approve(link: GroupLink) {
    const reference = window.prompt(link.directory
      ? `Withdraw ${link.name} from the Employee Directory? Staff links already made are kept but not shown. Enter the HR reference.`
      : `Approve ${link.name} for the Employee Directory? Work emails and employee numbers of its members are then read, and staff can be matched. Enter the HR approval reference.`);
    if (!reference?.trim()) return;
    void run(async () => {
      await api(`${url}/${link.id}/directory`, { method: 'PUT', body: { approved: !link.directory, reference: reference.trim() } });
      await reload();
    });
  }
  return <div className="entra-groups">
    <h3>Reporting groups</h3>
    <p className="muted">Link synced AD groups for the reporting chart. Members are read from Entra. Employee records and sign-in stay unchanged.</p>
    <Notice kind="error">{error}</Notice>
    {!here.length && <p>No reporting groups linked here.</p>}
    {here.map(link => <div className="rg-row" key={link.id}>
      <span><strong>{link.name}</strong><br />{link.active
        ? <Link className="button small" to={'/organisation?view=reporting-lines&group=' + link.id}>View reporting lines</Link>
        : 'Inactive organisation'}
        {link.active && !link.module_on && <><br />Not read: the Directory module is off here. {user.role === 'super_admin' && <Link to="/modules">Modules</Link>}</>}
        <br /><small>{link.directory ? 'Approved for directory' : 'Chart only, not approved for directory'}</small></span>
      {may('directory', 'update') && <button disabled={busy} onClick={() => approve(link)}>{link.directory ? 'Withdraw approval' : 'Approve for directory'}</button>}
      <button className="danger" disabled={busy} onClick={() => change({ id: link.group_id, displayName: link.name }, link.id)}>Unlink</button>
    </div>)}
    {unit.active && <form className="rg-row" onSubmit={e => {
      e.preventDefault();
      void run(async () => setResults(await api<Match[]>(url + '?search=' + encodeURIComponent(query.trim()))));
    }}>
      <input type="search" placeholder="Group name prefix or Entra object ID" aria-label="Find reporting group"
        value={query} maxLength={256} disabled={busy} onChange={e => { setQuery(e.target.value); setResults(undefined); }} />
      <button className="primary" disabled={busy || query.trim().length < 2}>Find groups</button>
    </form>}
    {results?.length === 0 && <p>No groups found. Check the name or Entra sync.</p>}
    {results?.length === 25 && <p>Showing 25 results. Enter more of the group name to narrow the list.</p>}
    {results?.map(g => {
      const existing = links.find(link => link.group_id === g.id);
      return <div key={g.id} className="rg-row">
        <span><strong>{g.displayName}</strong><br /><small>{g.id}</small></span>
        {existing ? <span>Linked · {existing.path}</span> : <button disabled={busy} onClick={() => change(g)}>Link group</button>}
      </div>;
    })}
  </div>;
}
