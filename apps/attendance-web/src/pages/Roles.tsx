import { Fragment, useCallback, useEffect, useState, type FormEvent } from 'react';
import { Lock } from 'lucide-react';
import { api, describeError } from '../api';
import { useAuth, type Action, type Scope } from '../auth';
import Notice from '../components/Notice';

interface Module {
  key: string;
  name: string;
  group: string;
  actions: Partial<Record<Action, string>>;
}
interface RoleRow {
  id: number;
  code: string;
  name: string;
  description: string | null;
  scope: Scope;
  built_in: boolean;
  users: number;
  grants: Record<string, Action[]>;
}

const ACTIONS: { key: Action; label: string }[] = [
  { key: 'create', label: 'Create' },
  { key: 'read', label: 'Read' },
  { key: 'update', label: 'Update' },
  { key: 'delete', label: 'Delete' },
];
const SCOPE_LABEL: Record<Scope, string> = {
  own: 'Own records only',
  team: 'Their unit, units below it, and people who report to them',
  organisation: 'Their ministry, division or unit and everything below it',
  all: 'Everyone (Administrator, auditor)',
};

/** Roles: each one's scope and Create / Read / Update / Delete for every module. */
export default function Roles() {
  const { may, user } = useAuth();
  const [modules, setModules] = useState<Module[]>([]);
  const [roles, setRoles] = useState<RoleRow[]>([]);
  const [locked, setLocked] = useState<Record<string, Action[]>>({});
  const [selected, setSelected] = useState<number | null>(null);
  const [draft, setDraft] = useState<RoleRow | null>(null);
  const [adding, setAdding] = useState(false);
  const [newRole, setNewRole] = useState({ code: '', name: '', description: '', scope: 'own' as Scope, copy_from: '' });
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async (keep?: number) => {
    try {
      const result = await api<{ modules: Module[]; roles: RoleRow[]; locked: Record<string, Action[]> }>('/roles');
      setModules(result.modules);
      setRoles(result.roles);
      setLocked(result.locked);
      const pick = result.roles.find((r) => r.id === keep) ?? result.roles[0];
      if (pick) {
        setSelected(pick.id);
        setDraft(structuredClone({ ...pick, grants: Array.isArray(pick.grants) ? {} : pick.grants }));
      }
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  function choose(r: RoleRow) {
    setSelected(r.id);
    setDraft(structuredClone({ ...r, grants: Array.isArray(r.grants) ? {} : r.grants }));
    setDone('');
    setError('');
  }

  const isLocked = (module: string, action: Action) => draft?.code === 'super_admin' && (locked[module] ?? []).includes(action);
  const has = (module: string, action: Action) => draft?.grants[module]?.includes(action) ?? false;
  function toggle(module: string, action: Action) {
    if (!draft || isLocked(module, action)) return;
    const current = draft.grants[module] ?? [];
    let next = current.includes(action) ? current.filter((a) => a !== action) : [...current, action];
    // Changing anything needs seeing it: turning on create/update/delete turns on read; turning off read turns off the rest.
    if (action !== 'read' && next.includes(action) && modules.find((m) => m.key === module)?.actions.read && !next.includes('read')) next = [...next, 'read'];
    if (action === 'read' && !next.includes('read')) next = next.filter((a) => isLocked(module, a));
    setDraft({ ...draft, grants: { ...draft.grants, [module]: next } });
  }
  function toggleRow(module: Module) {
    if (!draft) return;
    const all = ACTIONS.map((a) => a.key).filter((a) => module.actions[a]);
    const full = all.every((a) => has(module.key, a));
    setDraft({ ...draft, grants: { ...draft.grants, [module.key]: full ? all.filter((a) => isLocked(module.key, a)) : all } });
  }

  async function save() {
    if (!draft) return;
    setError('');
    setDone('');
    try {
      const result = await api<{ changes: Record<string, { added?: string[]; removed?: string[] }> }>(`/roles/${draft.id}`, {
        method: 'PUT',
        body: { name: draft.name, description: draft.description, scope: draft.scope, grants: draft.grants },
      });
      const n = Object.keys(result.changes).length;
      setDone(`${draft.name} saved${n ? ` (${n} module${n === 1 ? '' : 's'} changed)` : ''}. Changes apply straight away.`);
      load(draft.id);
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function addRole(event: FormEvent) {
    event.preventDefault();
    setError('');
    try {
      const created = await api<{ id: number }>('/roles', {
        method: 'POST',
        body: { ...newRole, description: newRole.description || null, copy_from: newRole.copy_from ? Number(newRole.copy_from) : null },
      });
      setAdding(false);
      setNewRole({ code: '', name: '', description: '', scope: 'own', copy_from: '' });
      setDone(`${newRole.name} added. Choose what it may do, then save.`);
      load(created.id);
    } catch (e) {
      setError(describeError(e));
    }
  }

  async function remove() {
    if (!draft || !window.confirm(`Remove the role ${draft.name}? (It can be restored from Deleted items.)`)) return;
    try {
      await api(`/roles/${draft.id}`, { method: 'DELETE' });
      setDone(`${draft.name} removed.`);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  const canEdit = may('roles', 'update');
  const original = roles.find((r) => r.id === selected);
  const dirty = !!draft && !!original && JSON.stringify(normalise(draft)) !== JSON.stringify(normalise(original));
  const groups = [...new Set(modules.map((m) => m.group))];

  return (
    <>
      <h1>Roles and permissions</h1>
      <p className="muted">
        Each account has one role. A role says which people it reaches (its scope) and, for every module, whether it may create, read, update or
        delete. Changes apply straight away, without signing in again. Rules that protect people still apply on top: nobody approves their own
        leave or corrections, and leave needs two different people.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      <details className="card" id="announcement-access" open={window.location.hash === '#announcement-access' || undefined}>
        <summary style={{cursor:'pointer'}}><strong>Announcements &amp; Circulars · Who has access?</strong></summary>
        <p>Saved permissions by role. Board readers see notices for their audience. Management applies within the assigned unit and its subunits. Only the Administrator can target all Workforce users.</p>
        <div className="table-wrap">
          <table>
            <thead><tr>{['Role','Active accounts','Board','Manage view','Draft','Publish & withdraw','Email & retry'].map(h=><th key={h}>{h}</th>)}</tr></thead>
            <tbody>{roles.map(r=>{
              const manage = r.scope !== 'own' && r.grants.notices?.includes('read');
              const publish = manage && r.grants.notices?.includes('update');
              return <tr key={r.id}><td><button type="button" className="link" disabled={dirty} onClick={()=>{
                choose(r);
                document.getElementById('notice-grants')?.scrollIntoView({block:'center'});
              }}>{r.name}</button></td><td>{r.users}</td>
              {[r.grants.notice_board?.includes('read'), manage, manage && r.grants.notices?.includes('create'),
                publish, publish && r.grants.notice_email?.includes('update')].map((yes,i)=><td key={i}>{yes ? 'Yes' : '—'}</td>)}</tr>;
            })}</tbody>
          </table>
        </div>
        <p className="muted">Select a role to review its permissions. Save or undo pending changes before switching.</p>
      </details>

      <div className="split">
        <section className="card tree-card">
          <h2>
            Roles
            {may('roles', 'create') && !adding && (
              <button type="button" className="small secondary push-right" onClick={() => setAdding(true)}>
                New role
              </button>
            )}
          </h2>
          {adding && (
            <form className="role-new" onSubmit={addRole}>
              <label>
                Name
                <input value={newRole.name} onChange={(e) => setNewRole({ ...newRole, name: e.target.value, code: newRole.code || '' })} required maxLength={100} />
              </label>
              <label>
                Code <small>(lower case, for the system)</small>
                <input value={newRole.code} onChange={(e) => setNewRole({ ...newRole, code: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') })} required pattern="[a-z][a-z0-9_]*" maxLength={20} placeholder="e.g. payroll_officer" />
              </label>
              <label>
                Scope
                <select value={newRole.scope} onChange={(e) => setNewRole({ ...newRole, scope: e.target.value as Scope })}>
                  {(Object.keys(SCOPE_LABEL) as Scope[]).map((s) => (
                    <option key={s} value={s}>
                      {SCOPE_LABEL[s]}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Start from
                <select value={newRole.copy_from} onChange={(e) => setNewRole({ ...newRole, copy_from: e.target.value })}>
                  <option value="">No permissions</option>
                  {roles.map((r) => (
                    <option key={r.id} value={r.id}>
                      A copy of {r.name}
                    </option>
                  ))}
                </select>
              </label>
              <div className="actions">
                <button type="submit" className="small primary">
                  Add role
                </button>
                <button type="button" className="small secondary" onClick={() => setAdding(false)}>
                  Cancel
                </button>
              </div>
            </form>
          )}
          <ul className="tree">
            {roles.map((r) => (
              <li key={r.id}>
                <button type="button" className={`tree-item${r.id === selected ? ' is-selected' : ''}`} onClick={() => choose(r)}>
                  <span className="tree-name">{r.name}</span>
                  {r.code === user.role && <span className="badge">You</span>}
                  <span className="tree-count" title="Active accounts">
                    {r.users}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </section>

        {draft && (
          <section className="card">
            <h2>
              {draft.name}
              {draft.built_in ? <span className="badge">Built in</span> : <span className="source source-self">Custom</span>}
              <span className="push-right actions">
                {canEdit && (
                  <button type="button" className="small primary" onClick={save} disabled={!dirty}>
                    Save changes
                  </button>
                )}
                {dirty && (
                  <button type="button" className="small secondary" onClick={() => original && choose(original)}>
                    Undo
                  </button>
                )}
                {may('roles', 'delete') && !draft.built_in && (
                  <button type="button" className="small danger" onClick={remove} disabled={draft.users > 0} title={draft.users ? 'Move its accounts to another role first' : undefined}>
                    Remove
                  </button>
                )}
              </span>
            </h2>
            <div className="form-grid">
              <label>
                Name
                <input value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} disabled={!canEdit} maxLength={100} />
              </label>
              <label>
                Scope
                <select value={draft.scope} onChange={(e) => setDraft({ ...draft, scope: e.target.value as Scope })} disabled={!canEdit || draft.code === 'super_admin'}>
                  {(Object.keys(SCOPE_LABEL) as Scope[]).map((s) => (
                    <option key={s} value={s}>
                      {SCOPE_LABEL[s]}
                    </option>
                  ))}
                </select>
              </label>
              <label className="wide">
                Description
                <input value={draft.description ?? ''} onChange={(e) => setDraft({ ...draft, description: e.target.value })} disabled={!canEdit} maxLength={300} />
              </label>
            </div>

            <div className="table-wrap mt-3">
              <table className="perm-matrix">
                <thead>
                  <tr>
                    <th scope="col">Module</th>
                    {ACTIONS.map((a) => (
                      <th key={a.key} scope="col" className="perm-col">
                        {a.label}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {groups.map((group) => (
                    <Fragment key={group}>
                      <tr className="perm-group" id={group === 'Announcements & Circulars' ? 'notice-grants' : undefined}>
                        <th colSpan={5} scope="rowgroup">
                          {group}
                          {group === 'Announcements & Circulars' && <p style={{textTransform:'none',letterSpacing:'normal'}}>
                            Board Read includes Home, downloads and receiving email. Manage notices needs Read plus Create to draft or Update to publish. Email distribution also needs publishing access.
                            {draft.scope === 'own' && ' Own records only gives no management audience.'}
                          </p>}
                        </th>
                      </tr>
                      {modules
                        .filter((m) => m.group === group)
                        .map((m) => (
                          <tr key={m.key}>
                            <td>
                              {canEdit ? (
                                <button type="button" className="link" onClick={() => toggleRow(m)} title="Turn all on or off">
                                  {m.name}
                                </button>
                              ) : (
                                m.name
                              )}
                            </td>
                            {ACTIONS.map((a) => (
                              <td key={a.key} className="perm-col">
                                {m.actions[a.key] ? (
                                  <label className="perm-cell" title={m.actions[a.key]}>
                                    <input
                                      type="checkbox"
                                      checked={has(m.key, a.key)}
                                      disabled={!canEdit || isLocked(m.key, a.key)}
                                      onChange={() => toggle(m.key, a.key)}
                                      aria-label={`${draft.name}: ${a.label} — ${m.actions[a.key]}`}
                                    />
                                    {isLocked(m.key, a.key) && <Lock size={11} aria-label="always on for the Administrator" />}
                                  </label>
                                ) : (
                                  <span className="muted" aria-label="does not apply">
                                    ·
                                  </span>
                                )}
                              </td>
                            ))}
                          </tr>
                        ))}
                    </Fragment>
                  ))}
                </tbody>
              </table>
            </div>
            <p className="hint mt-2">Hover over a box to see exactly what it allows. Click a module name to turn all of its actions on or off.</p>
          </section>
        )}
      </div>
    </>
  );
}

function normalise(r: RoleRow) {
  const grants = Object.fromEntries(
    Object.entries(Array.isArray(r.grants) ? {} : r.grants)
      .filter(([, a]) => a.length)
      .map(([m, a]) => [m, [...a].sort()])
      .sort(([a], [b]) => String(a).localeCompare(String(b))),
  );
  return { name: r.name, description: r.description ?? '', scope: r.scope, grants };
}
