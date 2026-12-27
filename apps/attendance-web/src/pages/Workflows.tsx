import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { ArrowDown, ArrowUp, ChevronRight, Plus, Trash2 } from 'lucide-react';
import { Link } from 'react-router-dom';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import UnitFilters, { ANYWHERE, type Place as PlaceChoice } from '../components/UnitFilters';
import { localToday } from '../types';
import { chain, type Unit } from '../units';
import './workflows.css';

type Who = 'direct_manager' | 'new_manager' | 'office' | 'team' | 'hr';
type Step = { name: string; who: Who; action: 'recommend' | 'approve' | 'complete'; party_id: number | null; skip_party_id: number | null; leave_type_id: number | null; remind_days: number };
type Workflow = {
  id: number; type: string; unit_id: number; path: string; version: number; status: 'draft' | 'published' | 'retired'; revision: number;
  reference: string | null; module_on: boolean; drafted: { by: string | null; at: string; me: boolean }; published: { by: string | null; at: string } | null;
  retired_at: string | null; steps: Step[];
};
type Member = { id: number; employee_id: string; name: string; starts_on: string; ends_on: string | null; reference: string; ended: boolean };
type Party = { id: number; unit_id: number; path: string; kind: 'office' | 'team'; name: string; active: boolean; has_login: boolean; members: Member[] };
type Type = { key: string; name: string; who: Who[]; live: boolean };
type ReviewTask = { id: number; title: string; step: string; blocked: boolean };
type Check = {
  id: number; name: string; status: string; at: string; version: number; unresolved: boolean; supervisor: string | null; hr: string | null;
  asked: string[]; steps: Result['steps'];
};
type Data = {
  leave_mode: 'off' | 'check' | 'on'; checks: Check[];
  review: ReviewTask[];
  types: Type[]; second_person: boolean; workflows: Workflow[]; parties: Party[];
  units: { id: number; path: string }[]; places: (Unit & { module_on: boolean; uses: Record<string, { unit_id: number; path: string } | null> })[]; leave_types: { id: number; name: string }[];
};
type Person = { employee_id: string; display_name: string; position_title: string | null };
type Run = (action: () => Promise<unknown>, done: string) => Promise<boolean>;

const WHO: Record<Who, string> = { direct_manager: "Person's supervisor", new_manager: 'New manager', office: 'Office holder', team: 'Team', hr: 'HR officers for the unit' };
const ACTION: Record<Step['action'], string> = { recommend: 'Recommend', approve: 'Approve', complete: 'Check and complete' };
const STATUS = { draft: 'Draft', published: 'Published', retired: 'Retired' };
const REFERENCE = { required: true, minLength: 3, maxLength: 80, pattern: '[a-zA-Z0-9][a-zA-Z0-9._\\/\\-]+', title: 'Letters, numbers, dot, dash, underscore and slash' };
const when = (at: string) => new Date(at.replace(' ', 'T') + 'Z').toLocaleDateString();
const explain = (e: unknown) => (e instanceof ApiError ? Object.values(e.fields).flat()[0] || describeError(e) : describeError(e));

export default function Workflows() {
  const { user, may } = useAuth();
  const [data, setData] = useState<Data>();
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [busy, setBusy] = useState(false);
  const load = useCallback(async () => {
    try { setData(await api<Data>('/workflows')); } catch (e) { setError(explain(e)); }
  }, []);
  useEffect(() => { void load(); }, [load]);
  const run: Run = async (action, message) => {
    setBusy(true);
    setError('');
    setDone('');
    try {
      await action();
      setDone(message);
      await load();
      return true;
    } catch (e) {
      setError(explain(e));
      return false;
    } finally { setBusy(false); }
  };
  const canDraft = may('workflows', 'create');
  const canPublish = may('workflows', 'update');
  return (
    <div className="wf">
      <h1>Approval workflows</h1>
      <p className="muted">
        Who approves a request, step by step. A unit uses its own published workflow, or the nearest one above it. A published version is never edited:
        make a new version, and open requests finish on the old one.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      {data && !data.units.length && <Notice kind="info">The Workflow module is off everywhere. {user.role === 'super_admin' && <>Turn it on for a unit under <Link to="/modules">Modules</Link>.</>}</Notice>}
      {canPublish && data?.review?.map(task => <ReviewStep key={task.id} task={task} run={run} busy={busy} />)}
      {data?.types.map(type => <TypeCard key={type.key} type={type} data={data} busy={busy} run={run} canDraft={canDraft} canPublish={canPublish} />)}
      {data && <Parties data={data} busy={busy} run={run} canEdit={canDraft} />}
      {data && user.scope === 'all' && canPublish && <section className="card">
        <h2>Publishing rule</h2>
        <label className="wf-check"><input type="checkbox" checked={data.second_person} disabled={busy} onChange={e => {
          const on = e.target.checked;
          void run(() => api('/workflows/second-person', { method: 'PUT', body: { on } }), on ? 'A second person must now publish.' : 'The person who drafts can now publish.');
        }} /> Someone other than the person who drafted a workflow must publish it</label>
        <p className="muted">Turn this on once a second person can publish. Every version records who drafted and who published it.</p>
      </section>}
    </div>
  );
}

function ReviewStep({ task, run, busy }: { task: ReviewTask; run: Run; busy: boolean }) {
  const [person, setPerson] = useState<Person | null>(null);
  const [reason, setReason] = useState('');
  return <section className="card">
    <h2>{task.title}</h2>
    <p>{task.step} · {task.blocked ? 'No eligible reviewer' : 'Overdue'}</p>
    <form className="module-form" onSubmit={e => {
      e.preventDefault();
      if (person) void run(() => api(`/workflows/tasks/${task.id}/reassign`, {
        method: 'POST', body: { employee_id: person.employee_id, reason: reason.trim() },
      }), 'Step reassigned. The new reviewer can now decide.');
    }}>
      <PersonPicker label="Authorised replacement" value={person} onChange={setPerson} />
      <label>Reason for reassignment<input required minLength={3} maxLength={200} value={reason} onChange={e => setReason(e.target.value)} /></label>
      <button className="primary" disabled={busy || !person || reason.trim().length < 3}>Reassign step</button>
    </form>
  </section>;
}

const places = (data: Data) => new Map<number, Unit>(data.places.map(p => [p.id, p]));
/** The lowest of ministry, division and unit that is chosen. */
const lowest = (place: PlaceChoice) => Number(place.unit || place.division || place.ministry);

function TypeCard({ type, data, busy, run, canDraft, canPublish }: {
  type: Type; data: Data; busy: boolean; run: Run; canDraft: boolean; canPublish: boolean;
}) {
  const [place, setPlace] = useState(ANYWHERE);
  const [status, setStatus] = useState('');
  const [adding, setAdding] = useState(false);
  const all = data.workflows.filter(w => w.type === type.key);
  const byId = places(data);
  const units = [...new Set(all.map(w => w.unit_id))].sort((a, b) => pathOf(all, a).localeCompare(pathOf(all, b)));
  const within = lowest(place);
  const chosen = data.places.find(p => p.id === within);
  const shown = units.filter(id => (!within || chain(id, byId).has(within)) && (!status || all.some(w => w.unit_id === id && w.status === status)));
  const above = chosen?.uses[type.key];
  const start = (unitId: number) => run(() => api('/workflows', { method: 'POST', body: { type: type.key, unit_id: unitId } }), 'Draft created. Check the steps, then publish.');
  return (
    <section className="card">
      <div className="card-heading">
        <h2>{type.name}</h2>
        {canDraft && data.places.length > 0 && <button className="primary" disabled={busy} onClick={() => setAdding(true)}><Plus size={14} aria-hidden /> Add workflow</button>}
      </div>
      {type.live && type.key === 'leave' && <Notice kind="info">Published routes apply to new Annual Leave requests only. Other leave types keep their existing approvals.</Notice>}
      {type.key === 'leave' && data.leave_mode === 'check' && <Notice kind="info">Check mode: leave is still approved by the supervisor and HR. For each new Annual Leave request, Workforce records who this workflow would have asked.</Notice>}
      {type.key === 'leave' && data.leave_mode === 'off' && <Notice kind="info">Leave does not use this workflow on this server. The supervisor and HR approve it, as before.</Notice>}
      {!type.live && type.key !== 'leave' && <Notice kind="info">You can prepare and publish this workflow now. Requests do not use it yet: that part is still to be built.</Notice>}
      {units.length > 0 && <>
        <div className="toolbar unit-filters">
          <UnitFilters units={data.places} place={place} onChange={setPlace} />
          <label>Status
            <select value={status} onChange={e => setStatus(e.target.value)}>
              <option value="">Any status</option>
              <option value="published">Published</option>
              <option value="draft">With a draft</option>
            </select>
          </label>
          {(within > 0 || status) && <button className="secondary" onClick={() => { setPlace(ANYWHERE); setStatus(''); }}>Clear</button>}
        </div>
        <p className="muted" role="status">{shown.length === units.length ? `Workflows for ${units.length} ${units.length === 1 ? 'unit' : 'units'}` : `${shown.length} of ${units.length} units with a workflow`}</p>
      </>}
      {chosen && above && above.unit_id !== chosen.id && <Notice kind="info">
        {chosen.name} has no published workflow of its own. It uses the one for {above.path}.
      </Notice>}
      {chosen && !above && !shown.length && <p>{chosen.name} has no published workflow, and nothing above it has one that applies here.</p>}
      {!units.length && <p>No workflow yet.</p>}
      {shown.map(id => {
        const mine = all.filter(w => w.unit_id === id);
        const draft = mine.find(w => w.status === 'draft');
        const live = mine.find(w => w.status === 'published');
        const old = mine.filter(w => w.status === 'retired');
        return <div key={id} className="wf-unit">
          <h3>{mine[0].path}</h3>
          {!mine[0].module_on && <p className="wf-warn">The Workflow module is off here, so this workflow is not used.</p>}
          {live && <Published workflow={live} type={type} data={data} busy={busy} run={run} canPublish={canPublish} />}
          {draft ? <Draft key={draft.id + ':' + draft.revision} workflow={draft} type={type} data={data} busy={busy} run={run} canDraft={canDraft} canPublish={canPublish} />
            : canDraft && mine[0].module_on && <button disabled={busy} onClick={() => start(id)}>New version</button>}
          {old.length > 0 && <details><summary>Earlier versions ({old.length})</summary>
            {old.map(w => <div key={w.id}><strong>Version {w.version}</strong> <span className="muted">retired {w.retired_at && when(w.retired_at)}</span><StepList steps={w.steps} data={data} /></div>)}
          </details>}
        </div>;
      })}
      {type.key === 'leave' && data.checks.length > 0 && <Checks checks={data.checks} />}
      {adding && <AddWorkflow type={type} data={data} onClose={() => setAdding(false)} onAdded={where => {
        setAdding(false);
        setStatus('');
        setPlace(where); // show the new draft
        void run(async () => undefined, 'Draft created. Check the steps, then publish.');
      }} />}
    </section>
  );
}

const pathOf = (all: Workflow[], unit: number) => all.find(w => w.unit_id === unit)?.path ?? '';

function AddWorkflow({ type, data, onClose, onAdded }: { type: Type; data: Data; onClose: () => void; onAdded: (place: PlaceChoice) => void }) {
  const { user } = useAuth();
  const [place, setPlace] = useState(ANYWHERE);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => { dialog.current?.showModal(); }, []);
  const unit = data.places.find(p => p.id === lowest(place));
  const existing = data.workflows.filter(w => w.type === type.key && w.unit_id === unit?.id);
  const has = existing.some(w => w.status !== 'retired');
  const above = unit?.uses[type.key];
  async function add(event: FormEvent) {
    event.preventDefault();
    if (!unit) return;
    setBusy(true);
    setError('');
    try {
      await api('/workflows', { method: 'POST', body: { type: type.key, unit_id: unit.id } });
      onAdded(place);
    } catch (e) {
      setError(explain(e));
      setBusy(false);
    }
  }
  const title = 'wf-add-' + type.key;
  return <dialog ref={dialog} className="form-dialog" aria-labelledby={title} onClose={onClose} onCancel={e => { if (busy) e.preventDefault(); }}>
    <form onSubmit={add}>
      <h2 id={title}>Add workflow: {type.name}</h2>
      <p className="muted">Choose who it is for. It covers the lowest one you choose and everything below it that has no workflow of its own.</p>
      <Notice kind="error">{error}</Notice>
      <UnitFilters units={data.places} place={place} onChange={p => { setPlace(p); setError(''); }} />
      {unit && (!unit.module_on ? <p className="wf-warn">The Workflow module is off for {unit.name}. {user.role === 'super_admin'
          ? <>Turn it on under <Link to="/modules">Modules</Link> first.</> : 'Ask the Administrator to turn it on first.'}</p>
        : has ? <p className="wf-warn">{unit.name} already has a workflow. Close this and use New version, or continue its draft.</p>
        : <p>{above ? `${unit.name} uses the workflow for ${above.path} until you publish this one.` : `${unit.name} has no published workflow now.`} This makes a draft. Nothing changes until it is published.</p>)}
      <div className="form-dialog-actions">
        <button type="button" disabled={busy} onClick={() => dialog.current?.close()}>Cancel</button>
        <button className="primary" disabled={busy || !unit || !unit.module_on || has}>{busy ? 'Creating…' : 'Create draft'}</button>
      </div>
    </form>
  </dialog>;
}

/** Every unit the reader covers: an office or team can be prepared before the Workflow module is on. */
function AddParty({ data, onClose, onAdded }: { data: Data; onClose: () => void; onAdded: (name: string) => void }) {
  const { user } = useAuth();
  const [place, setPlace] = useState(ANYWHERE);
  const [kind, setKind] = useState('office');
  const [name, setName] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => { dialog.current?.showModal(); }, []);
  const unit = data.places.find(p => p.id === lowest(place));
  async function add(event: FormEvent) {
    event.preventDefault();
    if (!unit) return;
    setBusy(true);
    setError('');
    try {
      await api('/approval-parties', { method: 'POST', body: { unit_id: unit.id, kind, name: name.trim() } });
      onAdded(name.trim());
    } catch (e) {
      setError(explain(e));
      setBusy(false);
    }
  }
  return <dialog ref={dialog} className="form-dialog" aria-labelledby="wf-add-party" onClose={onClose} onCancel={e => { if (busy) e.preventDefault(); }}>
    <form onSubmit={add}>
      <h2 id="wf-add-party">Add office or team</h2>
      <p className="muted">Choose where it belongs. It is added to the lowest one you choose.</p>
      <Notice kind="error">{error}</Notice>
      <UnitFilters units={data.places} place={place} onChange={p => { setPlace(p); setError(''); }} />
      <label>Type<select value={kind} onChange={e => setKind(e.target.value)}><option value="office">Office</option><option value="team">Team</option></select></label>
      <label>Name<input required minLength={2} maxLength={100} value={name} onChange={e => setName(e.target.value)} /></label>
      {unit && !unit.module_on && <p className="wf-warn">The Workflow module is off for {unit.name}. You can add this now, but {unit.name} cannot use its own workflow until {user.role === 'super_admin'
        ? <>it is on under <Link to="/modules">Modules</Link>.</> : 'the Administrator turns it on.'}</p>}
      <div className="form-dialog-actions">
        <button type="button" disabled={busy} onClick={() => dialog.current?.close()}>Cancel</button>
        <button className="primary" disabled={busy || !unit || name.trim().length < 2}>{busy ? 'Adding…' : 'Add'}</button>
      </div>
    </form>
  </dialog>;
}

/** Check mode: the present approval beside the workflow's. */
function Checks({ checks }: { checks: Check[] }) {
  const gaps = checks.filter(c => c.unresolved).length;
  return <details open>
    <summary>Check mode results ({checks.length}{gaps ? `, ${gaps} with a step nobody could take` : ''})</summary>
    <div className="table-wrap"><table>
      <thead><tr><th>Request</th><th>Asked and decided now</th><th>The workflow would ask</th></tr></thead>
      <tbody>{checks.map(c => <tr key={c.id}>
        <td><strong>{c.name}</strong><br /><span className="muted">No. {c.id} · {when(c.at)}<br />{c.status.replace(/_/g, ' ')}</span></td>
        <td>Asked first: {c.asked.length ? c.asked.join(', ') : 'HR'}
          {c.supervisor && <><br />Supervisor step: {c.supervisor}</>}{c.hr && <><br />HR step: {c.hr}</>}</td>
        <td><span className="muted">Version {c.version}</span><PlanList steps={c.steps} /></td>
      </tr>)}</tbody>
    </table></div>
  </details>;
}

function PlanList({ steps }: { steps: Result['steps'] }) {
  return <ol className="wf-steps">{steps.map((s, i) => <li key={i}>
    <strong>{s.name}</strong> · {ACTION[s.action]} · {s.skipped ? <span className="muted">Skipped. {s.reason}</span>
      : s.needs_review ? <span className="wf-warn">Nobody. It would wait in the review queue.</span>
      : s.people.join(', ') + (s.count > s.people.length ? ` and ${s.count - s.people.length} more` : '')}
    {!s.skipped && !s.needs_review && s.reason && <span className="muted"> · {s.reason}</span>}
  </li>)}</ol>;
}

function StepList({ steps, data }: { steps: Step[]; data: Data }) {
  return <ol className="wf-steps">{steps.map((s, i) => <li key={i}>
    <strong>{s.name}</strong> · {ACTION[s.action]} · {s.party_id ? data.parties.find(p => p.id === s.party_id)?.name : WHO[s.who]}
    {s.leave_type_id && <> · only {data.leave_types.find(t => t.id === s.leave_type_id)?.name ?? 'one leave type'}</>}
    {s.skip_party_id && <> · <em>{data.parties.find(p => p.id === s.skip_party_id)?.name ?? 'one team'} start after this step</em></>}
    <span className="muted"> · reminder after {s.remind_days} working {s.remind_days === 1 ? 'day' : 'days'}</span>
  </li>)}</ol>;
}

function Published({ workflow: w, type, data, busy, run, canPublish }: { workflow: Workflow; type: Type; data: Data; busy: boolean; run: Run; canPublish: boolean }) {
  const [reference, setReference] = useState('');
  // Green only where requests really use it: published, connected and the module on.
  const inUse = type.live && w.module_on;
  return <div className={inUse ? 'wf-live' : undefined}>
    <p>{inUse && <><span className="status status-active">In use now</span>{' '}</>}<strong>{STATUS[w.status]} · version {w.version}</strong> <span className="muted">by {w.published?.by} on {w.published && when(w.published.at)} · {w.reference}</span></p>
    <StepList steps={w.steps} data={data} />
    <TryIt workflow={w} type={type} data={data} />
    {canPublish && <details><summary>Retire this workflow</summary>
      <form className="module-form" onSubmit={e => {
        e.preventDefault();
        void run(() => api(`/workflows/${w.id}/retire`, { method: 'POST', body: { reference: reference.trim() } }), 'Workflow retired. New requests no longer use it.');
      }}>
        <label>Approval reference<input {...REFERENCE} value={reference} onChange={e => setReference(e.target.value)} /></label>
        <button className="danger" disabled={busy}>Retire</button>
      </form>
    </details>}
  </div>;
}

function Draft({ workflow: w, type, data, busy, run, canDraft, canPublish }: {
  workflow: Workflow; type: Type; data: Data; busy: boolean; run: Run; canDraft: boolean; canPublish: boolean;
}) {
  const [steps, setSteps] = useState(w.steps);
  const [reference, setReference] = useState('');
  const changed = JSON.stringify(steps) !== JSON.stringify(w.steps);
  const set = (i: number, change: Partial<Step>) => setSteps(steps.map((s, n) => (n === i ? { ...s, ...change } : s)));
  const move = (i: number, by: number) => {
    const next = [...steps];
    [next[i], next[i + by]] = [next[i + by], next[i]];
    setSteps(next);
  };
  // "Check and complete" must stay last, so a new step goes above it.
  const add = () => {
    const at = steps[steps.length - 1]?.action === 'complete' ? steps.length - 1 : steps.length;
    setSteps([...steps.slice(0, at), { name: '', who: 'hr', action: 'approve', party_id: null, skip_party_id: null, leave_type_id: null, remind_days: 3 }, ...steps.slice(at)]);
  };
  const blocked = data.second_person && w.drafted.me;
  function save(event: FormEvent) {
    event.preventDefault();
    void run(() => api(`/workflows/${w.id}`, { method: 'PUT', body: { revision: w.revision, steps } }), 'Draft saved.');
  }
  return <div className="wf-draft">
    <p><strong>Draft · version {w.version}</strong> <span className="muted">last changed by {w.drafted.by} on {when(w.drafted.at)}</span></p>
    {canDraft ? <form onSubmit={save}>
      {steps.map((s, i) => <fieldset key={i} className="wf-step" disabled={busy}>
        <legend>Step {i + 1}</legend>
        <label>Name<input required maxLength={80} value={s.name} onChange={e => set(i, { name: e.target.value })} /></label>
        <label>Who
          <select value={s.who} onChange={e => set(i, { who: e.target.value as Who, party_id: null })}>
            {type.who.map(who => <option key={who} value={who}>{WHO[who]}</option>)}
          </select>
        </label>
        {(s.who === 'office' || s.who === 'team') && <label>{s.who === 'office' ? 'Office' : 'Team'}
          <select required value={s.party_id ?? ''} onChange={e => set(i, { party_id: Number(e.target.value) })}>
            <option value="">Choose…</option>
            {data.parties.filter(p => p.kind === s.who && p.active).map(p => <option key={p.id} value={p.id}>{p.name} ({p.path})</option>)}
          </select>
        </label>}
        <label>Action
          <select value={s.action} onChange={e => set(i, { action: e.target.value as Step['action'] })}>
            {Object.entries(ACTION).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
          </select>
        </label>
        {type.key === 'leave' && <label>Applies to
          <select value={s.leave_type_id ?? ''} onChange={e => set(i, { leave_type_id: e.target.value ? Number(e.target.value) : null })}>
            <option value="">All leave</option>
            {data.leave_types.map(t => <option key={t.id} value={t.id}>Only {t.name}</option>)}
          </select>
        </label>}
        {(i < steps.length - 1 || s.skip_party_id) && <label>Who starts after this step
          <select value={s.skip_party_id ?? ''} onChange={e => set(i, { skip_party_id: e.target.value ? Number(e.target.value) : null })}>
            <option value="">Nobody</option>
            {data.parties.filter(p => p.active || p.id === s.skip_party_id).map(p => <option key={p.id} value={p.id}>{p.name} ({p.path})</option>)}
          </select>
        </label>}
        <label>Reminder after (working days)<input type="number" min={1} max={30} required value={s.remind_days} onChange={e => set(i, { remind_days: Number(e.target.value) })} /></label>
        <div className="wf-move">
          <button type="button" aria-label={`Move step ${i + 1} up`} disabled={i === 0} onClick={() => move(i, -1)}><ArrowUp size={14} /></button>
          <button type="button" aria-label={`Move step ${i + 1} down`} disabled={i === steps.length - 1} onClick={() => move(i, 1)}><ArrowDown size={14} /></button>
          <button type="button" aria-label={`Remove step ${i + 1}`} disabled={steps.length === 1} onClick={() => setSteps(steps.filter((_, n) => n !== i))}><Trash2 size={14} /></button>
        </div>
      </fieldset>)}
      <p className="muted">
        When someone in "Who starts after this step" asks for leave, this step and the ones before it are skipped. If no approval is left, the last step approves.
      </p>
      <div className="wf-actions">
        <button type="button" disabled={busy || steps.length >= 10} onClick={add}><Plus size={14} /> Add step</button>
        <button className="primary" disabled={busy || !changed}>Save draft</button>
        <button className="danger" type="button" disabled={busy} onClick={() => window.confirm('Discard this draft? The published version, if any, stays in use.')
          && void run(() => api(`/workflows/${w.id}`, { method: 'DELETE' }), 'Draft discarded.')}>Discard draft</button>
      </div>
    </form> : <StepList steps={w.steps} data={data} />}
    {changed ? <p className="muted">Save the draft before you try or publish it.</p> : <>
      <TryIt workflow={w} type={type} data={data} />
      {canPublish && (blocked ? <p className="wf-warn">You drafted this version, so someone else must publish it.</p>
        : <form className="module-form" onSubmit={e => {
          e.preventDefault();
          void run(() => api(`/workflows/${w.id}/publish`, { method: 'POST', body: { revision: w.revision, reference: reference.trim() } }), 'Workflow published.');
        }}>
          <label>Approval reference<input {...REFERENCE} value={reference} onChange={e => setReference(e.target.value)} /></label>
          <button className="primary" disabled={busy}>Publish</button>
        </form>)}
    </>}
  </div>;
}

function PersonPicker({ label, value, onChange }: { label: string; value: Person | null; onChange: (p: Person | null) => void }) {
  const [query, setQuery] = useState('');
  const [found, setFound] = useState<Person[]>();
  useEffect(() => {
    if (query.trim().length < 2) return setFound(undefined);
    let current = true;
    const timer = window.setTimeout(() => {
      api<Person[]>('/workflows/people?search=' + encodeURIComponent(query.trim())).then(p => current && setFound(p)).catch(() => current && setFound([]));
    }, 250);
    return () => { current = false; window.clearTimeout(timer); };
  }, [query]);
  if (value) return <div className="wf-person"><span>{label}</span><div><strong>{value.display_name}</strong> <button type="button" className="link" onClick={() => onChange(null)}>Change</button></div></div>;
  return <div className="wf-person">
    <label>{label}<input type="search" value={query} placeholder="Name or employee number" onChange={e => setQuery(e.target.value)} /></label>
    {found && <div className="wf-found">{!found.length && <span>Nobody found.</span>}
      {found.map(p => <button key={p.employee_id} type="button" onClick={() => { onChange(p); setQuery(''); }}>{p.display_name} · {p.employee_id}</button>)}</div>}
  </div>;
}

type Result = { name: string; covered: boolean; steps: { name: string; action: Step['action']; skipped: boolean; needs_review: boolean; reason: string | null; people: string[]; count: number }[] };

function TryIt({ workflow, type, data }: { workflow: Workflow; type: Type; data: Data }) {
  const [person, setPerson] = useState<Person | null>(null);
  const [manager, setManager] = useState<Person | null>(null);
  const [leave, setLeave] = useState(() => {
    const first = workflow.steps[0]?.leave_type_id;
    return first && workflow.steps.every(step => step.leave_type_id === first) ? String(first) : '';
  });
  const [result, setResult] = useState<Result>();
  const [error, setError] = useState('');
  async function go(event: FormEvent) {
    event.preventDefault();
    setError('');
    try {
      setResult(await api<Result>(`/workflows/${workflow.id}/try`, { method: 'POST', body: {
        employee_id: person?.employee_id, new_manager_id: manager?.employee_id ?? null, leave_type_id: leave ? Number(leave) : null } }));
    } catch (e) { setError(explain(e)); }
  }
  return <details className="wf-try"><summary>Try it</summary>
    <p className="muted">See who each step would go to today. Nothing is sent.</p>
    <form className="module-form" onSubmit={go}>
      <PersonPicker label="Person the request is about" value={person} onChange={p => { setPerson(p); setResult(undefined); }} />
      {type.key === 'manager_change' && <PersonPicker label="New manager" value={manager} onChange={p => { setManager(p); setResult(undefined); }} />}
      {type.key === 'leave' && <label>Leave type<select value={leave} onChange={e => { setLeave(e.target.value); setResult(undefined); }}>
        <option value="">Any</option>{data.leave_types.map(t => <option key={t.id} value={t.id}>{t.name}</option>)}</select></label>}
      <button className="primary" disabled={!person || (type.key === 'manager_change' && !manager)}>Show steps</button>
    </form>
    <Notice kind="error">{error}</Notice>
    {result && <>
      {!result.covered && <p className="wf-warn">{result.name} is not in a unit this workflow covers.</p>}
      {!result.steps.length && <p className="wf-warn">No steps apply to this selection. Choose a leave type covered by this workflow.</p>}
      <PlanList steps={result.steps} />
    </>}
  </details>;
}

type Usage = { workflow: Workflow; label: string; step: string; position: number; live: boolean };

function workflowName(data: Data, workflow: Workflow) {
  const type = data.types.find(t => t.key === workflow.type);
  return type?.live && workflow.type === 'leave' ? 'Annual Leave' : type?.name ?? workflow.type;
}

function partyUsage(data: Data) {
  const uses = new Map<number, Usage[]>();
  const order = ['published', 'draft', 'retired'];
  const workflows = [...data.workflows].sort((a, b) => order.indexOf(a.status) - order.indexOf(b.status));
  for (const workflow of workflows) {
    const label = workflowName(data, workflow);
    const live = data.types.find(t => t.key === workflow.type)?.live ?? false;
    workflow.steps.forEach((step, index) => {
      if (step.skip_party_id) uses.set(step.skip_party_id, [...(uses.get(step.skip_party_id) ?? []),
        { workflow, label, step: `their own requests start after ${step.name}`, position: index + 1, live }]);
      if (!step.party_id || (step.who !== 'office' && step.who !== 'team')) return;
      const list = uses.get(step.party_id) ?? [];
      list.push({ workflow, label, step: step.name, position: index + 1, live });
      uses.set(step.party_id, list);
    });
  }
  return { uses, workflows };
}

function Parties({ data, busy, run, canEdit }: { data: Data; busy: boolean; run: Run; canEdit: boolean }) {
  const [adding, setAdding] = useState(false);
  const [filter, setFilter] = useState('');
  const { uses, workflows } = partyUsage(data);
  const selected = workflows.find(w => String(w.id) === filter);
  const value = selected || filter === 'unused' || filter === 'closed' ? filter : '';
  const rows = data.parties.filter(party => value === 'closed' ? !party.active : party.active).map(party => {
    const all = uses.get(party.id) ?? [];
    const current = all.filter(u => u.workflow.status !== 'retired');
    const visible = selected ? all.filter(u => u.workflow.id === selected.id) : current;
    const rank = current.some(u => u.workflow.status === 'published') ? 0 : current.length ? 1 : 2;
    return { party, visible, earlier: all.filter(u => u.workflow.status === 'retired'), rank };
  }).filter(row => selected ? row.visible.length > 0 : value !== 'unused' || row.visible.length === 0)
    .sort((a, b) => a.rank - b.rank || (a.visible[0]?.position ?? 0) - (b.visible[0]?.position ?? 0));

  return (
    <section className="card wf-parties">
      <div className="wf-party-heading">
        <div>
          <h2>Offices and teams</h2>
          <p className="muted">Expand a row to see appointments and manage members.</p>
        </div>
        <label>Filter by workflow
          <select value={value} onChange={e => setFilter(e.target.value)}>
            <option value="">All active offices and teams</option>
            {workflows.map(w => <option key={w.id} value={w.id}>
              {workflowName(data, w)} · {STATUS[w.status]} v{w.version} · {w.path}
            </option>)}
            <option value="unused">No published or draft assignment</option>
            <option value="closed">Closed</option>
          </select>
        </label>
        {canEdit && data.places.length > 0 && <button className="primary" disabled={busy} onClick={() => setAdding(true)}><Plus size={14} aria-hidden /> Add office or team</button>}
      </div>
      <div className="wf-party-grid wf-party-columns" aria-hidden="true">
        <span>Office or team</span><span>Workflow and step</span><span>Current members</span>
      </div>
      {!rows.length && <p className="empty">{data.parties.length ? 'No offices or teams match this filter.' : 'None recorded.'}</p>}
      {rows.map(({ party, visible, earlier }) => <PartyRow key={party.id} party={party} uses={visible}
        earlier={selected?.status === 'retired' ? [] : earlier} busy={busy} run={run} canEdit={canEdit} />)}
      {adding && <AddParty data={data} onClose={() => setAdding(false)} onAdded={name => {
        setAdding(false);
        setFilter('');
        void run(async () => undefined, `${name} added.`);
      }} />}
    </section>
  );
}

function Assignment({ usage, party }: { usage: Usage; party: Party }) {
  const { workflow, label, step, position, live } = usage;
  const inUse = live && workflow.status === 'published' && workflow.module_on;
  return <span className="wf-assignment">
    <span><strong>{label}</strong> <span className={`wf-version wf-version-${inUse ? 'live' : workflow.status}`}>{inUse ? 'In use' : STATUS[workflow.status]} · v{workflow.version}</span></span>
    <span>Step {position} · {step}</span>
    {workflow.unit_id !== party.unit_id && <small className="muted">{workflow.path}</small>}
    {!workflow.module_on && <small className="wf-warn">Workflow module off</small>}
  </span>;
}

function PartyRow({ party, uses, earlier, busy, run, canEdit }: { party: Party; uses: Usage[]; earlier: Usage[]; busy: boolean; run: Run; canEdit: boolean }) {
  const [person, setPerson] = useState<Person | null>(null);
  const [from, setFrom] = useState(localToday());
  const [to, setTo] = useState('');
  const [reference, setReference] = useState('');
  const [ending, setEnding] = useState<{ id: number; day: string; reference: string } | null>(null);
  const current = party.members.filter(m => !m.ended);
  const past = party.members.filter(m => m.ended);
  const url = `/approval-parties/${party.id}`;
  const dates = (m: Member) => `from ${m.starts_on}${m.ends_on ? ' to ' + m.ends_on : ''} · ${m.reference}`;
  const today = current.filter(m => m.starts_on <= localToday());
  return <details className="wf-party">
    <summary className="wf-party-grid">
      <span>
        <strong>{party.name}</strong> <small className="muted">{party.kind === 'office' ? 'Office' : 'Team'}{!party.active && ' · Closed'}</small>
        <small className="muted wf-party-path">{party.path}</small>
      </span>
      <span className="wf-assignments">
        {uses.map(u => <Assignment key={u.workflow.id + '-' + u.position} usage={u} party={party} />)}
        {!uses.length && <span className="muted">{earlier.length ? 'Earlier versions only' : 'No visible workflow assignment'}</span>}
      </span>
      <span>
        {party.active ? today.slice(0, 2).map(m => <span className="wf-member" key={m.id}>{m.name}</span>) : 'Closed'}
        {party.active && today.length > 2 && <small>+ {today.length - 2} more</small>}
        {party.active && !party.has_login && <span className="wf-member wf-warn">No active reviewer</span>}
      </span>
      <ChevronRight size={17} aria-hidden="true" />
    </summary>
    <div className="wf-party-body">
      {earlier.length > 0 && <details><summary>Earlier workflow steps ({earlier.length})</summary>
        {earlier.map(u => <Assignment key={u.workflow.id + '-' + u.position} usage={u} party={party} />)}
      </details>}
      <strong>{party.kind === 'office' ? 'Office holders' : 'Team members'}</strong>
      {party.active && !party.has_login && <p className="wf-warn">Record {party.kind === 'office' ? 'a holder' : 'a member'} with an active login to handle assigned steps.</p>}
      <ul>{current.map(m => <li key={m.id}><strong>{m.name}</strong> <span className="muted">{dates(m)}</span>{' '}
        {canEdit && ending?.id !== m.id && <button className="link" disabled={busy} onClick={() => setEnding({ id: m.id, day: localToday(), reference: '' })}>End</button>}
        {ending?.id === m.id && <form className="module-form" onSubmit={e => {
          e.preventDefault();
          void run(() => api(`/approval-party-members/${m.id}/end`, { method: 'POST', body: { last_day: ending.day, reference: ending.reference.trim() } }), `End date recorded for ${m.name}.`).then(ok => ok && setEnding(null));
        }}>
          <label>Last day<input type="date" required value={ending.day} onChange={e => setEnding({ ...ending, day: e.target.value })} /></label>
          <label>Approval reference<input {...REFERENCE} value={ending.reference} onChange={e => setEnding({ ...ending, reference: e.target.value })} /></label>
          <button className="primary" disabled={busy}>Save</button><button type="button" onClick={() => setEnding(null)}>Cancel</button>
        </form>}
      </li>)}</ul>
      {past.length > 0 && <details><summary>Past ({past.length})</summary><ul>{past.map(m => <li key={m.id}>{m.name} <span className="muted">{dates(m)}</span></li>)}</ul></details>}
      {canEdit && party.active && <details><summary>{party.kind === 'office' ? 'Record a holder' : 'Add a member'}</summary>
        <form className="module-form" onSubmit={e => {
          e.preventDefault();
          if (!person) return;
          void run(() => api(url + '/members', { method: 'POST', body: { employee_id: person.employee_id, starts_on: from, ends_on: to || null, reference: reference.trim() } }), `${person.display_name} added to ${party.name}.`)
            .then(ok => { if (ok) { setPerson(null); setReference(''); setTo(''); } });
        }}>
          <PersonPicker label="Person" value={person} onChange={setPerson} />
          <label>First day<input type="date" required min={localToday()} value={from} onChange={e => setFrom(e.target.value)} /></label>
          <label>Last day (optional)<input type="date" min={from} value={to} onChange={e => setTo(e.target.value)} /></label>
          <label>Approval reference<input {...REFERENCE} value={reference} onChange={e => setReference(e.target.value)} /></label>
          <button className="primary" disabled={busy || !person}>Save</button>
        </form>
      </details>}
      {canEdit && <button className="link" disabled={busy} onClick={() => (!party.active || window.confirm(`Close ${party.name}? It can be opened again.`))
        && void run(() => api(url, { method: 'PUT', body: { name: party.name, active: !party.active } }), party.active ? `${party.name} closed.` : `${party.name} opened.`)}>{party.active ? 'Close' : 'Open again'}</button>}
    </div>
  </details>;
}
