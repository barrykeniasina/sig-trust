import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Building2, ChevronRight, Landmark, Plus, Users } from 'lucide-react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';
import { useAuth } from '../auth';
import { localToday, treeOrder, type Reference, type Schedule } from '../types';

interface Unit {
  id: number;
  name: string;
  code: string | null;
  kind: 'ministry' | 'division' | 'unit';
  parent_id: number | null;
  province: string | null;
  province_inherited: string | null;
  schedule_id: number | null;
  active: boolean;
  staff: number;
  supervisors: string[];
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
  schedule: { id: number; name: string } | null;
  schedule_source: 'own' | 'unit' | 'default';
  schedule_from: string | null;
  next_schedule: { name: string | null; from: string } | null;
}

const KIND_LABEL: Record<Unit['kind'], string> = { ministry: 'Ministry', division: 'Division', unit: 'Unit' };
const KIND_ICON = { ministry: Landmark, division: Building2, unit: Users };
const NO_UNIT = 0;

type UnitForm = { name: string; code: string; kind: Unit['kind']; parent_id: string; province: string; schedule_id: string; active: boolean };
const emptyUnit = (parent: Unit | null): UnitForm => ({
  name: '',
  code: '',
  kind: parent ? (parent.kind === 'ministry' ? 'division' : 'unit') : 'ministry',
  parent_id: parent ? String(parent.id) : '',
  province: '',
  schedule_id: '',
  active: true,
});

export default function Organisation() {
  const { may, user } = useAuth();
  const canCreate = may('organisation', 'create');
  // Ministries (top-level units): super administrator only. HR and administrators work
  // within the ministry or division assigned to them.
  const everyone = user?.scope === 'all';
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

  const load = useCallback(async () => {
    try {
      const result = await api<{ units: Unit[]; schedules: Schedule[]; provinces: string[]; unplaced: number }>('/org');
      setUnits(result.units);
      setUnplaced(result.unplaced);
      setSchedules(result.schedules);
      setProvinces(result.provinces);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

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
    api<Reference>('/reference').then((r) => setPeople(r.employees)).catch(() => undefined);
  }, [load]);
  useEffect(() => {
    loadStaff(selected);
  }, [selected, loadStaff]);

  const tree = useMemo(() => treeOrder(units), [units]);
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
      <h1>Organisation</h1>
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
                <Plus size={14} aria-hidden /> Ministry
              </button>
            )}
          </h2>
          <ul className="tree" role="tree">
            {tree.map((u) => {
              const Icon = KIND_ICON[u.kind];
              return (
                <li key={u.id} role="treeitem" aria-selected={u.id === selected} style={{ paddingLeft: `${u.depth * 18}px` }}>
                  <button type="button" className={`tree-item${u.id === selected ? ' is-selected' : ''}${u.active ? '' : ' is-inactive'}`} onClick={() => { setSelected(u.id); setEditing(null); setPlacing(null); }}>
                    <Icon size={15} aria-hidden />
                    <span className="tree-name">{u.name}</span>
                    {u.staff > 0 && <span className="tree-count">{u.staff}</span>}
                  </button>
                </li>
              );
            })}
            {(everyone || user?.scope === 'organisation') && (
              <li role="treeitem" aria-selected={selected === NO_UNIT}>
                <button type="button" className={`tree-item is-muted${selected === NO_UNIT ? ' is-selected' : ''}`} onClick={() => { setSelected(NO_UNIT); setEditing(null); setPlacing(null); }}>
                  <Users size={15} aria-hidden />
                  <span className="tree-name">New staff, not placed</span>
                  {unplaced > 0 && <span className="tree-count">{unplaced}</span>}
                </button>
              </li>
            )}
          </ul>
          {tree.length === 0 && (
            <p className="empty">{everyone ? 'No units yet.' : 'No ministry or division is assigned to your account yet. Ask the super administrator.'}</p>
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
                      <Plus size={14} aria-hidden /> {unit.kind === 'ministry' ? 'Division' : 'Unit'}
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
              </dl>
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
                          <td>{p.supervisor?.display_name ?? <span className="muted">—</span>}</td>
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
    schedule_id: person.schedule_source === 'own' && person.schedule ? String(person.schedule.id) : '',
    effective_from: localToday(),
  });
  const [error, setError] = useState('');
  const originalSchedule = person.schedule_source === 'own' && person.schedule ? String(person.schedule.id) : '';
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });
  // Units from the HR registry or Entra ID are changed there, except for new staff who have none yet.
  const unitEditable = !person.unit_from_source || person.unit_id === null;

  async function save(event: FormEvent) {
    event.preventDefault();
    setError('');
    const body: Record<string, unknown> = {
      position_title: form.position_title || null,
      supervisor_id: form.supervisor_id || null,
    };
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
        <select value={form.supervisor_id} onChange={set('supervisor_id')}>
          <option value="">— None —</option>
          {people
            .filter((p) => p.employee_id !== person.employee_id && p.employment_status === 'active')
            .map((p) => (
              <option key={p.employee_id} value={p.employee_id}>
                {p.display_name} ({p.employee_id})
              </option>
            ))}
        </select>
      </label>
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
