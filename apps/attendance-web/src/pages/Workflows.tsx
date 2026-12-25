import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { Link } from 'react-router-dom';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { localToday } from '../types';
import './workflows.css';

type Who = 'direct_manager' | 'new_manager' | 'office' | 'team' | 'hr';
type Step = { name: string; who: Who; action: 'recommend' | 'approve' | 'complete'; party_id: number | null; leave_type_id: number | null; remind_days: number };
type Workflow = {
  id: number; type: string; unit_id: number; path: string; version: number; status: 'draft' | 'published' | 'retired'; revision: number;
  reference: string | null; module_on: boolean; drafted: { by: string | null; at: string; me: boolean }; published: { by: string | null; at: string } | null;
  retired_at: string | null; steps: Step[];
};
type Member = { id: number; employee_id: string; name: string; starts_on: string; ends_on: string | null; reference: string; ended: boolean };
type Party = { id: number; unit_id: number; path: string; kind: 'office' | 'team'; name: string; active: boolean; has_login: boolean; members: Member[] };
type Type = { key: string; name: string; who: Who[]; live: boolean };
type Data = {
  types: Type[]; second_person: boolean; workflows: Workflow[]; parties: Party[];
  units: { id: number; path: string }[]; leave_types: { id: number; name: string }[];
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

function TypeCard({ type, data, busy, run, canDraft, canPublish }: {
  type: Type; data: Data; busy: boolean; run: Run; canDraft: boolean; canPublish: boolean;
}) {
  const [unit, setUnit] = useState('');
  const all = data.workflows.filter(w => w.type === type.key);
  const units = [...new Set(all.map(w => w.unit_id))];
  const start = (unitId: number) => run(() => api('/workflows', { method: 'POST', body: { type: type.key, unit_id: unitId } }), 'Draft created. Check the steps, then publish.');
  const free = data.units.filter(u => !units.includes(u.id));
  return (
    <section className="card">
      <h2>{type.name}</h2>
      {!type.live && <Notice kind="info">You can prepare and publish this workflow now. Requests do not use it yet: that part is still to be built.</Notice>}
      {!units.length && <p>No workflow yet.</p>}
      {units.map(id => {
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
      {canDraft && free.length > 0 && <form className="module-form" onSubmit={e => { e.preventDefault(); void start(Number(unit)).then(ok => ok && setUnit('')); }}>
        <label>Add a workflow for
          <select required value={unit} onChange={e => setUnit(e.target.value)}>
            <option value="">Choose a unit…</option>
            {free.map(u => <option key={u.id} value={u.id}>{u.path}</option>)}
          </select>
        </label>
        <button disabled={busy || !unit}><Plus size={14} /> Start a draft</button>
      </form>}
    </section>
  );
}

function StepList({ steps, data }: { steps: Step[]; data: Data }) {
  return <ol className="wf-steps">{steps.map((s, i) => <li key={i}>
    <strong>{s.name}</strong> · {ACTION[s.action]} · {s.party_id ? data.parties.find(p => p.id === s.party_id)?.name : WHO[s.who]}
    {s.leave_type_id && <> · only {data.leave_types.find(t => t.id === s.leave_type_id)?.name ?? 'one leave type'}</>}
    <span className="muted"> · reminder after {s.remind_days} working {s.remind_days === 1 ? 'day' : 'days'}</span>
  </li>)}</ol>;
}

function Published({ workflow: w, type, data, busy, run, canPublish }: { workflow: Workflow; type: Type; data: Data; busy: boolean; run: Run; canPublish: boolean }) {
  const [reference, setReference] = useState('');
  return <div>
    <p><strong>{STATUS[w.status]} · version {w.version}</strong> <span className="muted">by {w.published?.by} on {w.published && when(w.published.at)} · {w.reference}</span></p>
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
    setSteps([...steps.slice(0, at), { name: '', who: 'hr', action: 'approve', party_id: null, leave_type_id: null, remind_days: 3 }, ...steps.slice(at)]);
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
        <label>Reminder after (working days)<input type="number" min={1} max={30} required value={s.remind_days} onChange={e => set(i, { remind_days: Number(e.target.value) })} /></label>
        <div className="wf-move">
          <button type="button" aria-label={`Move step ${i + 1} up`} disabled={i === 0} onClick={() => move(i, -1)}><ArrowUp size={14} /></button>
          <button type="button" aria-label={`Move step ${i + 1} down`} disabled={i === steps.length - 1} onClick={() => move(i, 1)}><ArrowDown size={14} /></button>
          <button type="button" aria-label={`Remove step ${i + 1}`} disabled={steps.length === 1} onClick={() => setSteps(steps.filter((_, n) => n !== i))}><Trash2 size={14} /></button>
        </div>
      </fieldset>)}
      <div className="wf-actions">
        <button type="button" disabled={busy || steps.length >= 10} onClick={add}><Plus size={14} /> Add step</button>
        <button className="primary" disabled={busy || !changed}>Save draft</button>
        <button type="button" disabled={busy} onClick={() => window.confirm('Discard this draft? The published version, if any, stays in use.')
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
  const [leave, setLeave] = useState('');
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
      <button disabled={!person || (type.key === 'manager_change' && !manager)}>Show steps</button>
    </form>
    <Notice kind="error">{error}</Notice>
    {result && <>
      {!result.covered && <p className="wf-warn">{result.name} is not in a unit this workflow covers.</p>}
      <ol className="wf-steps">{result.steps.map((s, i) => <li key={i}>
        <strong>{s.name}</strong> · {ACTION[s.action]} · {s.skipped ? <span className="muted">Skipped. {s.reason}</span>
          : s.needs_review ? <span className="wf-warn">Nobody. It would wait in the review queue.</span>
          : s.people.join(', ') + (s.count > s.people.length ? ` and ${s.count - s.people.length} more` : '')}
      </li>)}</ol>
    </>}
  </details>;
}

function Parties({ data, busy, run, canEdit }: { data: Data; busy: boolean; run: Run; canEdit: boolean }) {
  const [form, setForm] = useState({ kind: 'office', unit: '', name: '' });
  return (
    <section className="card">
      <h2>Offices and teams</h2>
      <p className="muted">An office has one holder at a time, such as ICTS Director. A team has several members, and any one of them can act. Recording someone here lets them
        act on workflow steps. It gives no other access.</p>
      {!data.parties.length && <p>None recorded.</p>}
      {data.parties.map(p => <PartyRow key={p.id} party={p} busy={busy} run={run} canEdit={canEdit} />)}
      {canEdit && data.units.length > 0 && <form className="module-form" onSubmit={e => {
        e.preventDefault();
        void run(() => api('/approval-parties', { method: 'POST', body: { unit_id: Number(form.unit), kind: form.kind, name: form.name.trim() } }), `${form.name.trim()} added.`)
          .then(ok => ok && setForm({ ...form, name: '' }));
      }}>
        <label>Add<select value={form.kind} onChange={e => setForm({ ...form, kind: e.target.value })}><option value="office">Office</option><option value="team">Team</option></select></label>
        <label>Unit<select required value={form.unit} onChange={e => setForm({ ...form, unit: e.target.value })}>
          <option value="">Choose…</option>{data.units.map(u => <option key={u.id} value={u.id}>{u.path}</option>)}</select></label>
        <label>Name<input required minLength={2} maxLength={100} value={form.name} onChange={e => setForm({ ...form, name: e.target.value })} /></label>
        <button disabled={busy}><Plus size={14} /> Add</button>
      </form>}
    </section>
  );
}

function PartyRow({ party, busy, run, canEdit }: { party: Party; busy: boolean; run: Run; canEdit: boolean }) {
  const [person, setPerson] = useState<Person | null>(null);
  const [from, setFrom] = useState(localToday());
  const [to, setTo] = useState('');
  const [reference, setReference] = useState('');
  const [ending, setEnding] = useState<{ id: number; day: string; reference: string } | null>(null);
  const current = party.members.filter(m => !m.ended);
  const past = party.members.filter(m => m.ended);
  const url = `/approval-parties/${party.id}`;
  const dates = (m: Member) => `from ${m.starts_on}${m.ends_on ? ' to ' + m.ends_on : ''} · ${m.reference}`;
  return <div className="wf-unit">
    <h3>{party.name} <span className="muted">{party.kind === 'office' ? 'Office' : 'Team'} · {party.path}{!party.active && ' · Closed'}</span></h3>
    {party.active && !party.has_login && <p className="wf-warn">Nobody here can act today: record {party.kind === 'office' ? 'the holder' : 'a member'} with an active login.</p>}
    <ul>{current.map(m => <li key={m.id}><strong>{m.name}</strong> <span className="muted">{dates(m)}</span>{' '}
      {canEdit && ending?.id !== m.id && <button className="link" disabled={busy} onClick={() => setEnding({ id: m.id, day: localToday(), reference: '' })}>End</button>}
      {ending?.id === m.id && <form className="module-form" onSubmit={e => {
        e.preventDefault();
        void run(() => api(`/approval-party-members/${m.id}/end`, { method: 'POST', body: { last_day: ending.day, reference: ending.reference.trim() } }), `End date recorded for ${m.name}.`).then(ok => ok && setEnding(null));
      }}>
        <label>Last day<input type="date" required value={ending.day} onChange={e => setEnding({ ...ending, day: e.target.value })} /></label>
        <label>Approval reference<input {...REFERENCE} value={ending.reference} onChange={e => setEnding({ ...ending, reference: e.target.value })} /></label>
        <button disabled={busy}>Save</button><button type="button" onClick={() => setEnding(null)}>Cancel</button>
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
        <button disabled={busy || !person}>Save</button>
      </form>
    </details>}
    {canEdit && <button className="link" disabled={busy} onClick={() => (!party.active || window.confirm(`Close ${party.name}? It can be opened again.`))
      && void run(() => api(url, { method: 'PUT', body: { name: party.name, active: !party.active } }), party.active ? `${party.name} closed.` : `${party.name} opened.`)}>{party.active ? 'Close' : 'Open again'}</button>}
  </div>;
}
