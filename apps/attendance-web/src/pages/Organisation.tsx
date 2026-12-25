import { ReportingGroups } from './ReportingGroups';
import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Building2, ChevronDown, ChevronRight, Landmark, Plus, RefreshCw, Search, UserPlus, Users } from 'lucide-react';
import { Link, useSearchParams } from 'react-router-dom';
import ReportingLines from './ReportingLines';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import { useAuth } from '../auth';
import { localToday, treeOrder, type Reference, type Schedule } from '../types';

interface Unit {
  id: number;
  name: string;
  code: string | null;
  kind: 'ministry' | 'agency' | 'division' | 'unit';
  parent_id: number | null;
  province: string | null;
  province_inherited: string | null;
  schedule_id: number | null;
  active: boolean;
  staff: number;
  supervisors: string[];
  hr: HrOfficer[];
}

interface StaffMember {
  employee_id: string;
  display_name: string;
  position_title: string | null;
  employment_status: string;
  source: string | null;
  unit_id: number | null;
  unit_from_source: boolean;
  supervisor: { employee_id: string; display_name: string } | null;
  supervisor_source: 'entra' | 'manual' | null;
  entra_linked: boolean;
  schedule: { id: number; name: string } | null;
  schedule_source: 'own' | 'unit' | 'default';
  schedule_from: string | null;
  next_schedule: { name: string | null; from: string } | null;
}

interface EntraGroup {
  id: number;
  unit_id: number;
  unit: string | null;
  group_id: string;
  display_name: string;
  add_members: boolean;
  placement: 'never' | 'unplaced' | 'within';
  follow_managers: boolean;
  active: boolean;
  staff: number;
  last_synced_at: string | null;
  last_counts: Record<string, number> | null;
}

const PLACEMENT_LABEL: Record<EntraGroup['placement'], string> = {
  unplaced: 'Place members who are in no unit yet in this unit',
  within: 'Keep members in this unit or a unit below it (move them here if they are elsewhere)',
  never: 'Do not place members (HR places them)',
};

const KIND_LABEL: Record<Unit['kind'], string> = { ministry: 'Ministry', agency: 'Agency', division: 'Division', unit: 'Unit' };
const KIND_ICON = { ministry: Landmark, agency: Building2, division: Building2, unit: Users };
const NO_UNIT = 0;

interface HrOfficer {
  id: number;
  display_name: string;
  username: string;
  role: string;
  role_code: string;
  active: boolean;
  auth_source: 'local' | 'entra';
  employee_id: string | null;
}

type UnitForm = { name: string; code: string; kind: Unit['kind']; parent_id: string; province: string; schedule_id: string; active: boolean };
const emptyUnit = (parent: Unit | null): UnitForm => ({
  name: '',
  code: '',
  kind: parent ? (['ministry', 'agency'].includes(parent.kind) ? 'division' : 'unit') : 'ministry',
  parent_id: parent ? String(parent.id) : '',
  province: '',
  schedule_id: '',
  active: true,
});

export default function Organisation() {
  const { user, may } = useAuth();
  const [params] = useSearchParams();
  const structure = may('organisation');
  const reporting = user.reporting_access && (!structure || params.get('view') === 'reporting-lines');
  return (
    <>
      <h1>Organisation</h1>
      {user.reporting_access && (
        <nav className="tabs rl-tabs" aria-label="Organisation views">
          {structure && <Link className={`tab ${!reporting ? 'is-active' : ''}`} to="/organisation" aria-current={!reporting ? 'page' : undefined}>Organisation structure</Link>}
          <Link className={`tab ${reporting ? 'is-active' : ''}`} to="/organisation?view=reporting-lines" aria-current={reporting ? 'page' : undefined}>Reporting lines</Link>
        </nav>
      )}
      {reporting ? <ReportingLines /> : structure && <OrganisationStructure />}
    </>
  );
}

function OrganisationStructure() {
  const { may, user } = useAuth();
  const canCreate = may('organisation', 'create');
  // Ministries (top-level units): the Administrator (full access) only. HR officers and
  // ministry administrators work within the ministry, division or unit assigned to them.
  const everyone = user?.scope === 'all';
  // The Administrator creates the HR officers of each ministry, division and unit.
  const canAddHr = everyone && may('users', 'create');
  const [addingHr, setAddingHr] = useState(false);
  // ... and edits, disables, removes or deletes them (deleted accounts are under Deleted items).
  const canManageHr = everyone && may('users', 'update');
  const canDeleteHr = everyone && may('users', 'delete');
  const [editingHr, setEditingHr] = useState<HrOfficer | null>(null);
  const [hrBusy, setHrBusy] = useState<number | null>(null);
  // The tree starts closed: only the top level (for HR: their own ministry or division, opened
  // one level). Units open with the arrow or when chosen; typing in the search box shows matches.
  const [expanded, setExpanded] = useState<Set<number>>(new Set());
  const [filter, setFilter] = useState('');
  const [unplaced, setUnplaced] = useState(0);
  const canUpdate = may('organisation', 'update');
  const [units, setUnits] = useState<Unit[]>([]);
  const [schedules, setSchedules] = useState<Schedule[]>([]);
  const [provinces, setProvinces] = useState<string[]>([]);
  const [people, setPeople] = useState<Reference['employees']>([]);
  const [selected, setSelected] = useState<number | null>(null);
  const [staff, setStaff] = useState<StaffMember[] | null>(null);
  const [form, setForm] = useState<UnitForm | null>(null);
  const [editing, setEditing] = useState<'new' | 'edit' | null>(null);
  const [placing, setPlacing] = useState<StaffMember | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [groups, setGroups] = useState<EntraGroup[]>([]);
  const [entraOn, setEntraOn] = useState(false);
  const loadGroups = useCallback(async () => {
    try {
      const result = await api<{ enabled: boolean; groups: EntraGroup[] }>('/org/entra-groups');
      setGroups(result.groups);
      setEntraOn(result.enabled);
    } catch {
      setGroups([]);
    }
  }, []);

  const load = useCallback(async () => {
    try {
      const result = await api<{ units: Unit[]; schedules: Schedule[]; provinces: string[]; unplaced: number; roots: number[] | null }>('/org');
      setUnits(result.units);
      if (result.roots) {
        const roots = result.roots;
        setExpanded((open) => (open.size ? open : new Set(roots)));
      }
      setUnplaced(result.unplaced);
      setSchedules(result.schedules);
      setProvinces(result.provinces);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  /** Disable, enable, remove from HR (they keep an officer account) or delete an HR officer's account. */
  async function hrAction(unit: Unit, h: HrOfficer, action: 'disable' | 'enable' | 'remove' | 'delete') {
    const question = {
      disable: `Disable ${h.display_name}'s account? They are signed out and cannot sign in until it is enabled again.`,
      enable: `Enable ${h.display_name}'s account again?`,
      remove: `Remove ${h.display_name} from HR for ${unit.name}? Their account stays, as an officer: they keep their own attendance and leave, and lose HR access from their next sign-in.`,
      delete: `Delete ${h.display_name}'s account (${h.username})? They are signed out and cannot sign in. It is kept under Deleted items and can be restored there.`,
    }[action];
    if (!window.confirm(question)) return;
    setError('');
    setDone('');
    setHrBusy(h.id);
    try {
      if (action === 'disable' || action === 'enable') {
        await api(`/users/${h.id}/active`, { method: 'POST', body: { active: action === 'enable' } });
        setDone(`${h.display_name}'s account ${action === 'enable' ? 'enabled' : 'disabled'}.`);
      } else if (action === 'remove') {
        await api(`/users/${h.id}`, {
          method: 'PUT',
          body: { display_name: h.display_name, role: 'officer', department_id: unit.id, employee_id: h.employee_id },
        });
        setDone(`${h.display_name} is no longer ${h.role === 'HR officer' ? 'an HR officer' : `a ${h.role.toLowerCase()}`} for ${unit.name}. Their account stays, as an officer.`);
      } else {
        await api(`/users/${h.id}`, { method: 'DELETE' });
        setDone(`${h.display_name}'s account deleted. Restore it under Deleted items if needed.`);
      }
      if (editingHr?.id === h.id) setEditingHr(null);
      await load();
    } catch (e) {
      setError(describeError(e));
    } finally {
      setHrBusy(null);
    }
  }

  const loadStaff = useCallback(async (unitId: number | null) => {
    if (unitId === null) return setStaff(null);
    try {
      const query = unitId === NO_UNIT ? '' : `?unit_id=${unitId}`;
      setStaff((await api<{ staff: StaffMember[] }>(`/org/staff${query}`)).staff);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  useEffect(() => {
    load();
    loadGroups();
    api<Reference>('/reference').then((r) => setPeople(r.employees)).catch(() => undefined);
  }, [load]);
  useEffect(() => {
    loadStaff(selected);
    setAddingHr(false);
  }, [selected, loadStaff]);

  const tree = useMemo(() => treeOrder(units), [units]);
  const hasChildren = useMemo(() => new Set(units.map((u) => u.parent_id).filter((id): id is number => id !== null)), [units]);
  // With a search: the matching units and the units above them, all open.
  const matches = useMemo(() => {
    const q = filter.trim().toLowerCase();
    if (!q) return null;
    const show = new Set<number>();
    for (const u of units) {
      if (u.name.toLowerCase().includes(q) || (u.code ?? '').toLowerCase().includes(q)) {
        for (let cur: Unit | undefined = u; cur && !show.has(cur.id); cur = units.find((x) => x.id === cur!.parent_id)) show.add(cur.id);
      }
    }
    return show;
  }, [filter, units]);
  const visible = useMemo(() => {
    if (matches) return tree.filter((u) => matches.has(u.id));
    const out: typeof tree = [];
    let closedBelow: number | null = null; // depth under which units are hidden
    for (const u of tree) {
      if (closedBelow !== null && u.depth > closedBelow) continue;
      closedBelow = null;
      out.push(u);
      if (hasChildren.has(u.id) && !expanded.has(u.id)) closedBelow = u.depth;
    }
    return out;
  }, [tree, matches, expanded, hasChildren]);
  const toggle = (id: number) =>
    setExpanded((open) => {
      const next = new Set(open);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  // Choosing a unit opens it and every unit above it.
  useEffect(() => {
    if (selected === null || selected === NO_UNIT) return;
    setExpanded((open) => {
      const next = new Set(open);
      for (let cur = units.find((x) => x.id === selected); cur; cur = units.find((x) => x.id === cur!.parent_id)) next.add(cur.id);
      return next.size === open.size ? open : next;
    });
  }, [selected, units]);
  const unit = units.find((u) => u.id === selected) ?? null;
  const scheduleName = (id: number | null) => schedules.find((s) => s.id === id)?.name;
  const inheritedSchedule = (u: Unit | null): string | undefined => {
    for (let cur = u; cur; cur = units.find((x) => x.id === cur!.parent_id) ?? null) {
      if (cur.schedule_id) return scheduleName(cur.schedule_id);
    }
    return schedules.find((s) => s.is_default)?.name;
  };

  function openNew(parent: Unit | null) {
    setForm(emptyUnit(parent));
    setEditing('new');
    setDone('');
  }
  function openEdit(u: Unit) {
    setForm({
      name: u.name,
      code: u.code ?? '',
      kind: u.kind,
      parent_id: u.parent_id ? String(u.parent_id) : '',
      province: u.province ?? '',
      schedule_id: u.schedule_id ? String(u.schedule_id) : '',
      active: u.active,
    });
    setEditing('edit');
    setDone('');
  }

  async function saveUnit(event: FormEvent) {
    event.preventDefault();
    if (!form) return;
    setError('');
    const body = {
      name: form.name,
      code: form.code || null,
      kind: form.kind,
      parent_id: form.parent_id ? Number(form.parent_id) : null,
      province: form.province || null,
      schedule_id: form.schedule_id ? Number(form.schedule_id) : null,
      active: form.active,
    };
    try {
      if (editing === 'new') {
        const created = await api<{ id: number }>('/org/units', { method: 'POST', body });
        setSelected(created.id);
        setDone(`${form.name} added.`);
      } else if (unit) {
        await api(`/org/units/${unit.id}`, { method: 'PUT', body });
        setDone(`${form.name} saved.`);
      }
      setEditing(null);
      setForm(null);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  const setF = (key: keyof UnitForm) => (e: { target: { value: string } }) => form && setForm({ ...form, [key]: e.target.value });
  const parentChoices = tree.filter((u) => u.active && !(editing === 'edit' && unit && isWithin(units, u.id, unit.id)));

  return (
    <>
      <p className="muted">
        Ministries, divisions and units, and where each person works. A unit's province decides which provincial holidays apply, and its
        schedule is used by everyone in it (and in the units below it) who has no schedule of their own.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>

      <div className="split">
        <section className="card tree-card">
          <h2>
            Units
            {canCreate && everyone && (
              <button type="button" className="small secondary push-right" onClick={() => openNew(null)}>
                <Plus size={14} aria-hidden /> Ministry or agency
              </button>
            )}
          </h2>
          {units.length > 8 && (
            <div className="tree-tools">
              <label className="tree-search">
                <Search size={14} aria-hidden />
                <input value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Find a unit" aria-label="Find a unit" />
              </label>
              {!matches && (
                <span className="tree-links">
                  <button type="button" className="link" onClick={() => setExpanded(new Set(hasChildren))}>Open all</button>
                  {' · '}
                  <button type="button" className="link" onClick={() => setExpanded(new Set())}>Close all</button>
                </span>
              )}
            </div>
          )}
          <ul className="tree" role="tree">
            {matches && visible.length === 0 && <li className="muted tree-none">No unit matches “{filter.trim()}”.</li>}
            {visible.map((u) => {
              const Icon = KIND_ICON[u.kind];
              const open = matches !== null || expanded.has(u.id);
              return (
                <li key={u.id} role="treeitem" aria-selected={u.id === selected} aria-expanded={hasChildren.has(u.id) ? open : undefined} className="tree-row" style={{ paddingLeft: `${u.depth * 18}px` }}>
                  {hasChildren.has(u.id) ? (
                    <button type="button" className="tree-toggle" onClick={() => toggle(u.id)} disabled={matches !== null} aria-label={open ? `Close ${u.name}` : `Open ${u.name}`}>
                      {open ? <ChevronDown size={14} aria-hidden /> : <ChevronRight size={14} aria-hidden />}
                    </button>
                  ) : (
                    <span className="tree-toggle" aria-hidden />
                  )}
                  <button type="button" className={`tree-item${u.id === selected ? ' is-selected' : ''}${u.active ? '' : ' is-inactive'}`} onClick={() => { setSelected(u.id); setEditing(null); setPlacing(null); }}>
                    <Icon size={15} aria-hidden />
                    <span className="tree-name">{u.name}</span>
                    {u.staff > 0 && <span className="tree-count">{u.staff}</span>}
                  </button>
                </li>
              );
            })}
            {(everyone || user?.scope === 'organisation') && (
              <li role="treeitem" aria-selected={selected === NO_UNIT} className="tree-row">
                <span className="tree-toggle" aria-hidden />
                <button type="button" className={`tree-item is-muted${selected === NO_UNIT ? ' is-selected' : ''}`} onClick={() => { setSelected(NO_UNIT); setEditing(null); setPlacing(null); }}>
                  <Users size={15} aria-hidden />
                  <span className="tree-name">New staff, not placed</span>
                  {unplaced > 0 && <span className="tree-count">{unplaced}</span>}
                </button>
              </li>
            )}
          </ul>
          {tree.length === 0 && (
            <p className="empty">{everyone ? 'No units yet.' : 'No ministry or division is assigned to your account yet. Ask the Administrator.'}</p>
          )}
        </section>

        <div>
          {editing && form && (
            <form className="card form-grid" onSubmit={saveUnit}>
              <h2>{editing === 'new' ? 'New unit' : `Edit ${unit?.name}`}</h2>
              <label>
                Name
                <input value={form.name} onChange={setF('name')} maxLength={200} required />
              </label>
              <label>
                Code <small>(optional)</small>
                <input value={form.code} onChange={setF('code')} maxLength={20} pattern="[A-Za-z0-9._-]+" placeholder="e.g. MOFT-TRS" />
              </label>
              <label>
                Type
                <select value={form.kind} onChange={setF('kind')}>
                  {Object.entries(KIND_LABEL).map(([k, label]) => (
                    <option key={k} value={k}>
                      {label}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Part of
                <select value={form.parent_id} onChange={setF('parent_id')}>
                  {(everyone || !form.parent_id) && <option value="">— Top level —</option>}
                  {parentChoices.map((u) => (
                    <option key={u.id} value={u.id}>
                      {'  '.repeat(u.depth)}
                      {u.name}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Province
                <select value={form.province} onChange={setF('province')}>
                  <option value="">{form.parent_id ? 'Same as the unit above' : 'Not set'}</option>
                  {provinces.map((p) => (
                    <option key={p}>{p}</option>
                  ))}
                </select>
              </label>
              <label>
                Work schedule
                <select value={form.schedule_id} onChange={setF('schedule_id')}>
                  <option value="">{form.parent_id ? 'Same as the unit above' : 'Default schedule'}</option>
                  {schedules
                    .filter((s) => s.active)
                    .map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name}
                      </option>
                    ))}
                </select>
              </label>
              {editing === 'edit' && (
                <label className="checkbox wide">
                  <input type="checkbox" checked={form.active} onChange={(e) => setForm({ ...form, active: e.target.checked })} />
                  Active (an inactive unit is hidden from registration and cannot take new staff)
                </label>
              )}
              <div className="wide actions">
                <button type="submit" className="primary">
                  {editing === 'new' ? 'Add unit' : 'Save'}
                </button>
                <button type="button" className="secondary" onClick={() => { setEditing(null); setForm(null); }}>
                  Cancel
                </button>
              </div>
            </form>
          )}

          {unit && !editing && (
            <section className="card">
              <h2>
                {unit.name}
                <span className="badge">{KIND_LABEL[unit.kind]}</span>
                {!unit.active && <span className="status status-inactive">Inactive</span>}
                <span className="push-right actions">
                  {canUpdate && (
                    <button type="button" className="small secondary" onClick={() => openEdit(unit)}>
                      Edit
                    </button>
                  )}
                  {canCreate && unit.kind !== 'unit' && unit.active && (
                    <button type="button" className="small secondary" onClick={() => openNew(unit)}>
                      <Plus size={14} aria-hidden /> {['ministry', 'agency'].includes(unit.kind) ? 'Division' : 'Unit'}
                    </button>
                  )}
                </span>
              </h2>
              <dl className="facts">
                <div>
                  <dt>Part of</dt>
                  <dd>{breadcrumb(units, unit.parent_id) || '—'}</dd>
                </div>
                <div>
                  <dt>Code</dt>
                  <dd>{unit.code ?? '—'}</dd>
                </div>
                <div>
                  <dt>Province</dt>
                  <dd>{unit.province ?? (unit.province_inherited ? `${unit.province_inherited} (from above)` : 'Not set')}</dd>
                </div>
                <div>
                  <dt>Work schedule</dt>
                  <dd>{unit.schedule_id ? scheduleName(unit.schedule_id) : `${inheritedSchedule(unit) ?? '—'} (inherited)`}</dd>
                </div>
                <div>
                  <dt>Supervisor accounts</dt>
                  <dd>{unit.supervisors.length ? unit.supervisors.join(', ') : '—'}</dd>
                </div>
                <div>
                  <dt>HR officers</dt>
                  <dd>
                    {canManageHr && unit.hr.length > 0 && (
                      <ul className="hr-list">
                        {unit.hr.map((h) => (
                          <li key={h.id}>
                            <span>
                              {h.display_name}
                              {h.role !== 'HR officer' && <small className="muted"> ({h.role})</small>}
                              {!h.active && <small className="muted"> (disabled)</small>}
                              <br />
                              <small className="muted">
                                {h.username}
                                {h.auth_source === 'entra' ? ' · Microsoft account' : ''}
                              </small>
                            </span>
                            <span className="actions">
                              <button type="button" className="small secondary" disabled={hrBusy !== null} onClick={() => { setAddingHr(false); setEditingHr(h); }}>
                                Edit
                              </button>
                              <button type="button" className="small secondary" disabled={hrBusy !== null} onClick={() => hrAction(unit, h, h.active ? 'disable' : 'enable')}>
                                {h.active ? 'Disable' : 'Enable'}
                              </button>
                              <button type="button" className="small secondary" disabled={hrBusy !== null} onClick={() => hrAction(unit, h, 'remove')}>
                                Remove from HR
                              </button>
                              {canDeleteHr && (
                                <button type="button" className="small secondary danger" disabled={hrBusy !== null} onClick={() => hrAction(unit, h, 'delete')}>
                                  Delete
                                </button>
                              )}
                            </span>
                          </li>
                        ))}
                      </ul>
                    )}
                    {!canManageHr && unit.hr.length
                      ? unit.hr.map((h, i) => (
                          <span key={h.id}>
                            {i > 0 && ', '}
                            {h.display_name}
                            {h.role !== 'HR officer' && <small className="muted"> ({h.role})</small>}
                            {!h.active && <small className="muted"> (disabled)</small>}
                          </span>
                        ))
                      : !unit.hr.length && '—'}
                    {canAddHr && unit.active && !addingHr && (
                      <button type="button" className="small secondary" style={{ marginLeft: 8 }} onClick={() => { setEditingHr(null); setAddingHr(true); }}>
                        <UserPlus size={14} aria-hidden /> Add HR officer
                      </button>
                    )}
                  </dd>
                </div>
              </dl>
              {editingHr && unit.hr.some((h) => h.id === editingHr.id) && (
                <EditHrOfficer
                  officer={editingHr}
                  unit={unit}
                  units={units}
                  onCancel={() => setEditingHr(null)}
                  onSaved={(message) => {
                    setEditingHr(null);
                    setDone(message);
                    load();
                  }}
                />
              )}
              {addingHr && (
                <AddHrOfficer
                  unit={unit}
                  onCancel={() => setAddingHr(false)}
                  onSaved={(message) => {
                    setAddingHr(false);
                    setDone(message);
                    load();
                  }}
                />
              )}
              {user.reporting_access === 'refresh' && everyone && <ReportingGroups key={unit.id} unit={unit} />}
              {(entraOn || groups.some((g) => g.unit_id === unit.id)) && (
                <EntraGroups
                  unit={unit}
                  units={units}
                  groups={groups}
                  canUpdate={canUpdate}
                  canSync={may('people', 'update')}
                  onChanged={(message) => {
                    if (message) setDone(message);
                    loadGroups();
                    load();
                    loadStaff(selected);
                  }}
                  onError={setError}
                />
              )}
            </section>
          )}

          {placing && (
            <Placement
              person={placing}
              units={tree}
              schedules={schedules}
              people={people}
              onCancel={() => setPlacing(null)}
              onSaved={(message) => {
                setPlacing(null);
                setDone(message);
                load();
                loadStaff(selected);
              }}
            />
          )}

          {selected !== null && staff && (
            <section className="card">
              <h2>
                {selected === NO_UNIT ? 'New staff, not placed in any unit' : `Staff in ${unit?.name ?? ''}`}
                <small className="muted">{staff.length} active</small>
              </h2>
              {staff.length === 0 ? (
                <p className="empty">{selected === NO_UNIT ? 'Everyone is placed in a unit.' : 'Nobody is placed directly in this unit.'}</p>
              ) : (
                <div className="table-wrap">
                  <table>
                    <thead>
                      <tr>
                        <th scope="col">Officer</th>
                        <th scope="col">Position</th>
                        <th scope="col">Supervisor</th>
                        <th scope="col">Work schedule</th>
                        <th scope="col" aria-label="Actions" />
                      </tr>
                    </thead>
                    <tbody>
                      {staff.map((p) => (
                        <tr key={p.employee_id}>
                          <td>
                            {p.display_name}
                            <br />
                            <small>{p.employee_id}</small>
                          </td>
                          <td>{p.position_title ?? <span className="muted">—</span>}</td>
                          <td>
                            {p.supervisor?.display_name ?? <span className="muted">—</span>}
                            {p.supervisor_source === 'entra' && <small className="muted"> (Entra ID)</small>}
                          </td>
                          <td>
                            {p.schedule?.name ?? '—'}
                            <br />
                            <small className="muted">
                              {p.schedule_source === 'own' ? `Own schedule${p.schedule_from ? ` since ${p.schedule_from}` : ''}` : p.schedule_source === 'unit' ? "Unit's schedule" : 'Default schedule'}
                              {p.next_schedule && ` · from ${p.next_schedule.from}: ${p.next_schedule.name ?? "unit's schedule"}`}
                            </small>
                          </td>
                          <td>
                            {canUpdate && (
                              <button type="button" className="small secondary" onClick={() => { setPlacing(p); setEditing(null); }}>
                                Change
                              </button>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          )}

          {selected === null && !editing && <p className="empty">Choose a unit to see its details and staff.</p>}
        </div>
      </div>
    </>
  );
}

function Placement({
  person,
  units,
  schedules,
  people,
  onCancel,
  onSaved,
}: {
  person: StaffMember;
  units: (Unit & { depth: number })[];
  schedules: Schedule[];
  people: Reference['employees'];
  onCancel: () => void;
  onSaved: (message: string) => void;
}) {
  const [form, setForm] = useState({
    unit_id: person.unit_id ? String(person.unit_id) : '',
    position_title: person.position_title ?? '',
    supervisor_id: person.supervisor?.employee_id ?? '',
    // Linked to Entra ID and not chosen by HR: the supervisor is their Entra manager.
    follow_entra: person.entra_linked && person.supervisor_source !== 'manual',
    schedule_id: person.schedule_source === 'own' && person.schedule ? String(person.schedule.id) : '',
    effective_from: localToday(),
  });
  const [error, setError] = useState('');
  const originalSchedule = person.schedule_source === 'own' && person.schedule ? String(person.schedule.id) : '';
  const set = (key: Exclude<keyof typeof form, 'follow_entra'>) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  // Units from the HR registry or Entra ID are changed there, except for new staff who have none yet.
  const unitEditable = !person.unit_from_source || person.unit_id === null;

  async function save(event: FormEvent) {
    event.preventDefault();
    setError('');
    const body: Record<string, unknown> = { position_title: form.position_title || null };
    if (form.follow_entra) {
      if (person.supervisor_source !== 'entra') body.supervisor_from_entra = true;
    } else {
      body.supervisor_id = form.supervisor_id || null;
    }
    if (unitEditable) body.unit_id = form.unit_id ? Number(form.unit_id) : null;
    if (form.schedule_id !== originalSchedule) {
      body.schedule_id = form.schedule_id ? Number(form.schedule_id) : null;
      body.effective_from = form.effective_from;
    }
    try {
      await api(`/people/${encodeURIComponent(person.employee_id)}/placement`, { method: 'PUT', body });
      onSaved(`${person.display_name} updated.`);
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <form className="card form-grid photo-panel" onSubmit={save}>
      <h2>
        {person.display_name} <small className="muted">{person.employee_id}</small>
      </h2>
      <Notice kind="error">{error}</Notice>
      <label>
        Unit
        <select value={form.unit_id} onChange={set('unit_id')} disabled={!unitEditable}>
          <option value="">— No unit —</option>
          {units
            .filter((u) => u.active || String(u.id) === form.unit_id)
            .map((u) => (
              <option key={u.id} value={u.id}>
                {'  '.repeat(u.depth)}
                {u.name}
              </option>
            ))}
        </select>
        {!unitEditable && <small className="hint">Kept in {person.source === 'entra' ? 'Microsoft Entra ID' : 'the HR registry'}: change it there.</small>}
      </label>
      <label>
        Position
        <input value={form.position_title} onChange={set('position_title')} maxLength={200} placeholder="e.g. Senior Accounts Officer" />
      </label>
      <label>
        Supervisor
        <select value={form.supervisor_id} onChange={set('supervisor_id')} disabled={form.follow_entra}>
          <option value="">— None —</option>
          {people
            .filter((p) => p.employee_id !== person.employee_id && p.employment_status === 'active')
            .map((p) => (
              <option key={p.employee_id} value={p.employee_id}>
                {p.display_name} ({p.employee_id})
              </option>
            ))}
        </select>
        {person.entra_linked && !form.follow_entra && <small className="hint">Chosen by HR: the Entra ID sync leaves it as it is.</small>}
      </label>
      {person.entra_linked && (
        <label className="checkbox">
          <input type="checkbox" checked={form.follow_entra} onChange={(e) => setForm({ ...form, follow_entra: e.target.checked })} />
          Supervisor is their manager in Microsoft Entra ID (kept up to date by the sync)
        </label>
      )}
      <label>
        Work schedule
        <select value={form.schedule_id} onChange={set('schedule_id')}>
          <option value="">Same as their unit</option>
          {schedules
            .filter((s) => s.active || String(s.id) === form.schedule_id)
            .map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
        </select>
      </label>
      {form.schedule_id !== originalSchedule && (
        <label>
          Schedule applies from
          <input type="date" value={form.effective_from} onChange={set('effective_from')} required />
        </label>
      )}
      <div className="wide actions">
        <button type="submit" className="primary">
          Save
        </button>
        <button type="button" className="secondary" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}

/**
 * The Administrator changes an HR officer's (or ministry administrator's) name, position, unit or
 * username. New permissions apply from their next sign-in.
 */
function EditHrOfficer({ officer, unit, units, onCancel, onSaved }: {
  officer: HrOfficer;
  unit: Unit;
  units: Unit[];
  onCancel: () => void;
  onSaved: (message: string) => void;
}) {
  const [form, setForm] = useState({ display_name: officer.display_name, role: officer.role_code, username: officer.username, department_id: String(unit.id) });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  const microsoft = officer.auth_source === 'entra';
  const choices = useMemo(() => treeOrder(units.filter((u) => u.active || u.id === unit.id)), [units, unit.id]);

  async function save(event: FormEvent) {
    event.preventDefault();
    setError('');
    setBusy(true);
    try {
      await api(`/users/${officer.id}`, {
        method: 'PUT',
        body: {
          display_name: form.display_name.trim(),
          role: form.role,
          department_id: Number(form.department_id),
          employee_id: officer.employee_id,
          username: form.username.trim(),
        },
      });
      const moved = Number(form.department_id) !== unit.id ? ` and moved to ${units.find((u) => u.id === Number(form.department_id))?.name}` : '';
      onSaved(`${form.display_name.trim()} updated${moved}. Changes to the position or unit apply from their next sign-in.`);
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form-grid" onSubmit={save} style={{ marginTop: 12 }}>
      <h3>Edit {officer.display_name}</h3>
      <Notice kind="error">{error}</Notice>
      <label>
        Full name
        <input value={form.display_name} onChange={set('display_name')} required maxLength={200} />
      </label>
      <label>
        Position
        <select value={form.role} onChange={set('role')}>
          <option value="hr">HR officer</option>
          <option value="admin">Ministry administrator (units, people and officer accounts; no leave decisions)</option>
        </select>
      </label>
      <label>
        Ministry, division or unit
        <select value={form.department_id} onChange={set('department_id')} required>
          {choices.map((u) => (
            <option key={u.id} value={u.id}>
              {'\u00a0\u00a0'.repeat(u.depth)}
              {u.name}
            </option>
          ))}
        </select>
      </label>
      <label>
        {microsoft ? 'Microsoft username' : 'Username'}
        <input
          value={form.username}
          onChange={set('username')}
          required
          maxLength={100}
          type={microsoft ? 'email' : 'text'}
          autoComplete="off"
        />
      </label>
      <div className="actions">
        <button type="submit" className="primary" disabled={busy}>
          Save
        </button>
        <button type="button" className="secondary" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}

/** The Administrator creates an HR officer (or ministry administrator) for a ministry, division or unit. */
function AddHrOfficer({ unit, onCancel, onSaved }: { unit: Unit; onCancel: () => void; onSaved: (message: string) => void }) {
  const [form, setForm] = useState({ display_name: '', sign_in: 'entra', username: '', password: '', role: 'hr' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  const microsoft = form.sign_in === 'entra';

  async function save(event: FormEvent) {
    event.preventDefault();
    setError('');
    setBusy(true);
    try {
      await api('/users', {
        method: 'POST',
        body: {
          display_name: form.display_name.trim(),
          sign_in: form.sign_in,
          username: form.username.trim(),
          role: form.role,
          department_id: unit.id,
          ...(microsoft ? {} : { password: form.password }),
        },
      });
      onSaved(`${form.display_name.trim()} is now ${form.role === 'hr' ? 'an HR officer' : 'a ministry administrator'} for ${unit.name}.`);
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form-grid" onSubmit={save} style={{ marginTop: 12 }}>
      <h3>Add HR officer for {unit.name}</h3>
      <p className="muted">They will see and manage the staff of {unit.name} and every unit below it.</p>
      <Notice kind="error">{error}</Notice>
      <label>
        Full name
        <input value={form.display_name} onChange={set('display_name')} required maxLength={200} />
      </label>
      <label>
        Position
        <select value={form.role} onChange={set('role')}>
          <option value="hr">HR officer</option>
          <option value="admin">Ministry administrator (units, people and officer accounts; no leave decisions)</option>
        </select>
      </label>
      <label>
        Sign-in
        <select value={form.sign_in} onChange={set('sign_in')}>
          <option value="entra">Microsoft account</option>
          <option value="local">Username and password</option>
        </select>
      </label>
      <label>
        {microsoft ? 'Microsoft username' : 'Username'}
        <input
          value={form.username}
          onChange={set('username')}
          required
          maxLength={100}
          type={microsoft ? 'email' : 'text'}
          placeholder={microsoft ? 'name@mof.gov.sb' : 'e.g. hr-moft'}
          autoComplete="off"
        />
      </label>
      {!microsoft && (
        <label>
          Password (at least 12 characters)
          <input type="password" value={form.password} onChange={set('password')} required minLength={12} maxLength={200} autoComplete="new-password" />
        </label>
      )}
      <div className="actions">
        <button type="submit" className="primary" disabled={busy}>
          Create account
        </button>
        <button type="button" className="secondary" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}

/**
 * Entra ID groups attached to the unit: the directory sync reads only attached groups. Each group
 * says whether members with no staff record are added, where members are placed, and whether
 * their Entra managers become their supervisors.
 */
function EntraGroups({
  unit,
  units,
  groups,
  canUpdate,
  canSync,
  onChanged,
  onError,
}: {
  unit: Unit;
  units: Unit[];
  groups: EntraGroup[];
  canUpdate: boolean;
  canSync: boolean;
  onChanged: (message: string) => void;
  onError: (message: string) => void;
}) {
  const here = groups.filter((g) => g.unit_id === unit.id);
  // Groups of the units above also cover this unit (with "keep members within").
  const above = groups.filter((g) => g.unit_id !== unit.id && isWithin(units, unit.id, g.unit_id));
  const [form, setForm] = useState<null | { id: number | null; group_id: string; add_members: boolean; placement: EntraGroup['placement']; follow_managers: boolean }>(null);
  const [busy, setBusy] = useState<number | 'save' | null>(null);
  const [formError, setFormError] = useState('');

  async function save(event: FormEvent) {
    event.preventDefault();
    if (!form) return;
    setBusy('save');
    setFormError('');
    try {
      const options = { add_members: form.add_members, placement: form.placement, follow_managers: form.follow_managers };
      if (form.id === null) {
        const g = await api<EntraGroup>('/org/entra-groups', { method: 'POST', body: { unit_id: unit.id, group_id: form.group_id.trim(), ...options } });
        onChanged(`Entra ID group "${g.display_name}" attached to ${unit.name}. Use "Sync now" to read its members.`);
      } else {
        await api(`/org/entra-groups/${form.id}`, { method: 'PUT', body: options });
        onChanged('Group settings saved.');
      }
      setForm(null);
    } catch (e) {
      setFormError(describeError(e));
    } finally {
      setBusy(null);
    }
  }

  async function act(g: EntraGroup, what: 'sync' | 'pause' | 'resume' | 'detach') {
    if (what === 'detach' && !window.confirm(`Detach "${g.display_name}" from ${unit.name}? Nobody is removed or moved; HR places its members from now on.`)) return;
    setBusy(g.id);
    try {
      if (what === 'sync') {
        const r = await api<{ groups: { counts: Record<string, number> }[] }>(`/org/entra-groups/${g.id}/sync`, { method: 'POST' });
        const c = r.groups[0]?.counts ?? {};
        onChanged(
          `"${g.display_name}": ${c.seen ?? 0} members read, ${c.added ?? 0} added, ${c.linked ?? 0} linked, ${c.placed ?? 0} placed, ${c.updated ?? 0} updated, ${c.removed ?? 0} removed, ${c.skipped ?? 0} skipped.`,
        );
      } else if (what === 'detach') {
        await api(`/org/entra-groups/${g.id}`, { method: 'DELETE' });
        onChanged(`"${g.display_name}" detached.`);
      } else {
        await api(`/org/entra-groups/${g.id}`, { method: 'PUT', body: { active: what === 'resume' } });
        onChanged(what === 'pause' ? `"${g.display_name}" paused: the sync skips it.` : `"${g.display_name}" is synced again.`);
      }
    } catch (e) {
      onError(describeError(e));
    } finally {
      setBusy(null);
    }
  }

  return (
    <div className="entra-groups">
      <h3>Microsoft Entra ID groups</h3>
      <p className="hint">
        The Entra ID sync reads only the groups attached to units. Members are matched to staff records by employee number or work
        email. Give the group's Object ID (Entra admin centre › Groups › the group › Overview).
      </p>
      {here.length === 0 && <p className="muted">No group attached to {unit.name}.</p>}
      <ul className="entra-group-list">
        {here.map((g) => (
          <li key={g.id}>
            <strong>{g.display_name}</strong> {!g.active && <span className="status status-inactive">Paused</span>}
            <br />
            <small className="muted">
              {g.group_id} · {g.staff} staff from this group · {g.add_members ? 'adds members with no staff record' : 'links existing staff only'} ·{' '}
              {PLACEMENT_LABEL[g.placement].toLowerCase()} · {g.follow_managers ? 'supervisors from Entra managers' : 'HR chooses supervisors'}
            </small>
            <br />
            <small className="muted">
              {g.last_synced_at
                ? `Last sync ${g.last_synced_at}: ${g.last_counts?.seen ?? 0} read, ${g.last_counts?.added ?? 0} added, ${g.last_counts?.linked ?? 0} linked, ${g.last_counts?.skipped ?? 0} skipped`
                : 'Not synced yet'}
            </small>
            <div className="actions">
              {canSync && g.active && (
                <button type="button" className="small" onClick={() => act(g, 'sync')} disabled={busy !== null}>
                  <RefreshCw size={14} aria-hidden /> {busy === g.id ? 'Syncing…' : 'Sync now'}
                </button>
              )}
              {canUpdate && (
                <>
                  <button
                    type="button"
                    className="small secondary"
                    onClick={() => setForm({ id: g.id, group_id: g.group_id, add_members: g.add_members, placement: g.placement, follow_managers: g.follow_managers })}
                    disabled={busy !== null}
                  >
                    Settings
                  </button>
                  <button type="button" className="small secondary" onClick={() => act(g, g.active ? 'pause' : 'resume')} disabled={busy !== null}>
                    {g.active ? 'Pause' : 'Resume'}
                  </button>
                  <button type="button" className="small secondary" onClick={() => act(g, 'detach')} disabled={busy !== null}>
                    Detach
                  </button>
                </>
              )}
            </div>
          </li>
        ))}
      </ul>
      {above.length > 0 && (
        <p className="hint">
          Also covered by: {above.map((g) => `${g.display_name} (${g.unit ?? ''})`).join('; ')}.
        </p>
      )}
      {canUpdate && unit.active && !form && (
        <button
          type="button"
          className="small secondary"
          onClick={() => setForm({ id: null, group_id: '', add_members: false, placement: 'unplaced', follow_managers: true })}
        >
          <Plus size={14} aria-hidden /> Attach an Entra ID group
        </button>
      )}
      {form && (
        <form className="entra-group-form" onSubmit={save}>
          {formError && <Notice kind="error">{formError}</Notice>}
          {form.id === null && (
            <label>
              Group Object ID
              <input
                value={form.group_id}
                onChange={(e) => setForm({ ...form, group_id: e.target.value })}
                placeholder="2d1d2a8e-34fb-4ec0-810a-d2bf2b0302a6"
                pattern="[0-9a-fA-F-]{36}"
                required
              />
            </label>
          )}
          <label className="checkbox">
            <input type="checkbox" checked={form.add_members} onChange={(e) => setForm({ ...form, add_members: e.target.checked })} />
            Add members who have no staff record as staff of this unit (they get a number like E-3F2A9C1B7D, and can sign in with
            Microsoft at once). Off: only existing staff are linked, by employee number or work email.
          </label>
          <label>
            Placement
            <select value={form.placement} onChange={(e) => setForm({ ...form, placement: e.target.value as EntraGroup['placement'] })}>
              {(Object.keys(PLACEMENT_LABEL) as EntraGroup['placement'][]).map((k) => (
                <option key={k} value={k}>
                  {PLACEMENT_LABEL[k]}
                </option>
              ))}
            </select>
          </label>
          <label className="checkbox">
            <input type="checkbox" checked={form.follow_managers} onChange={(e) => setForm({ ...form, follow_managers: e.target.checked })} />
            Supervisors from the members' managers in Entra ID (a supervisor chosen by HR is kept)
          </label>
          <div className="actions">
            <button type="submit" className="primary" disabled={busy !== null}>
              {busy === 'save' ? 'Checking the group…' : form.id === null ? 'Attach group' : 'Save'}
            </button>
            <button type="button" className="secondary" onClick={() => { setForm(null); setFormError(''); }}>
              Cancel
            </button>
          </div>
        </form>
      )}
    </div>
  );
}

function isWithin(units: Unit[], id: number, ancestor: number): boolean {
  for (let cur = units.find((u) => u.id === id); cur; cur = units.find((u) => u.id === cur!.parent_id)) {
    if (cur.id === ancestor) return true;
  }
  return false;
}

function breadcrumb(units: Unit[], id: number | null) {
  const names: string[] = [];
  for (let cur = units.find((u) => u.id === id); cur && names.length < 20; cur = units.find((u) => u.id === cur!.parent_id)) names.unshift(cur.name);
  return names.length ? (
    <>
      {names.map((n, i) => (
        <span key={i}>
          {i > 0 && <ChevronRight size={12} aria-hidden />}
          {n}
        </span>
      ))}
    </>
  ) : null;
}
