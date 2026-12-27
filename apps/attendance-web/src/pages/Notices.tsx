import { useEffect, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ChevronRight, Download, FileText, Megaphone, Pin, Plus } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { localToday } from '../types';
import './notices.css';

type Draft = {
  kind: 'announcement' | 'circular'; title: string; reference: string | null; body: string;
  pinned: boolean; starts_on: string; ends_on: string | null; unit_id: number | null | '';
  id?: number; revision?: number;
};
type Entry = Draft & { id: number; status?: string; delivery?: Delivery[]; audience: string };
type Result = { notices: Entry[]; units: {id: number; label: string}[] };
const title = 'Announcements & Circulars';

function date(value: string) {
  return new Date(value + 'T00:00:00').toLocaleDateString('en-GB', {dateStyle: 'medium'});
}

export function NoticeFeed({ refresh }: { refresh: number }) {
  const [items, setItems] = useState<Entry[] | null>();
  useEffect(() => {
    let active = true;
    api<Result>('/notices?feed=1').then(r => { if (active) setItems(r.notices); })
      .catch(() => { if (active) setItems(null); });
    return () => { active = false; };
  }, [refresh]);
  return <section className="card">
    <h2>{title}</h2>
    {items?.map(n => <Link key={n.id} className="home-row" to={'/announcements?notice=' + n.id}>
      {n.pinned ? <Pin size={18} aria-label="Pinned" /> : n.kind === 'circular' ? <FileText size={18} /> : <Megaphone size={18} />}
      <span>{n.title}<small>{n.reference || 'Announcement'} · {date(n.starts_on)}</small></span>
      <ChevronRight size={15} aria-hidden />
    </Link>)}
    {!items?.length && <p className="muted">{items === null ? 'Notices unavailable.' : items ? 'No current notices.' : 'Loading…'}</p>}
    <Link className="button small" to="/announcements">View all notices</Link>
  </section>;
}

type Plan = {mode:'preview'|'logged'|'off'|'live'|'test'; count:number; missing:number; token:string; html:string};
type Delivery = {mode:Plan['mode']; status:string; total:number; attempts:number; last_at:string; attach_pdf:boolean};
const modes = {
  preview: 'Preview only. No email leaves Workforce.',
  logged: 'Simulation only. No email leaves Workforce.',
  off: 'Email is unavailable. You can publish on Workforce only.',
  test: 'Test mode. One copy goes to the configured test mailbox.',
  live: 'Live email. Each eligible mailbox receives a separate message.',
};

function Distribution({n, busy, publish}: {n:Entry; busy:boolean; publish:(options:object)=>void}) {
  const [plan,setPlan] = useState<Plan>();
  const [error,setError] = useState('');
  const [email,setEmail] = useState(n.kind === 'circular');
  const [pdf,setPdf] = useState(false);
  async function review() {
    setError('');
    try {
      const data = await api<Plan>('/notices/'+n.id+'/distribution');
      setEmail(n.kind === 'circular' && data.mode !== 'off' && (data.mode !== 'live' || data.count > 0));
      setPdf(false);
      setPlan(data);
    } catch(e) { setError(describeError(e)); }
  }
  if (!plan) return <><button disabled={busy} className="primary" onClick={review}>Review & publish</button>
    {error && <Notice kind="error">{error}</Notice>}</>;
  return <section className="distribution">
    <strong>{n.audience} · {plan.count} unique mailboxes</strong>
    <p>{plan.missing} active accounts without a valid email address. {modes[plan.mode]}</p>
    <label className="notice-pin"><input type="checkbox" checked={email}
      disabled={busy || plan.mode==='off' || (plan.mode==='live' && !plan.count)}
      onChange={e=>setEmail(e.target.checked)}/>Send email when the notice becomes visible</label>
    {email && n.kind==='circular' && <label className="notice-pin"><input type="checkbox" checked={pdf}
      onChange={e=>setPdf(e.target.checked)}/>Attach circular PDF</label>}
    {email && <details><summary>Preview email</summary><iframe sandbox="" title="Email preview" srcDoc={plan.html}/></details>}
    <div className="actions">
      <button className="primary" disabled={busy} onClick={()=>{
        const delivery = !email ? 'Workforce only.' : modes[plan.mode] + (plan.mode==='live' ? ' Recipients: '+plan.count+'.' : '') + (pdf ? ' PDF attached.' : '');
        if(window.confirm('Publish “'+n.title+'” for '+n.audience+' from '+date(n.starts_on)+'? '+delivery+' Published text cannot be edited.'))
          publish(email ? {email,attach_pdf:pdf,token:plan.token} : {email:false});
      }}>{email ? 'Confirm publication' : 'Publish on Workforce only'}</button>
      <button disabled={busy} onClick={()=>setPlan(undefined)}>Cancel</button>
    </div>
  </section>;
}

export default function Notices({ manage = false }: { manage?: boolean }) {
  const { user, may } = useAuth();
  const [params] = useSearchParams();
  const target = !manage && Number(params.get('notice'));
  const [result, setResult] = useState<Result>();
  const [draft, setDraft] = useState<Draft>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [filter, setFilter] = useState('');
  const [query, setQuery] = useState('');
  const [refresh, setRefresh] = useState(0);
  const editor = manage && !user.viewing && may('notices', 'create');
  const canEmail = may('notice_email', 'update');
  const publisher = manage && !user.viewing && may('notices', 'update');
  useEffect(() => {
    let active = true;
    setResult(undefined);
    api<Result>(manage ? '/notices?manage=1' : '/notices').then(data => { if (active) setResult(data); })
      .catch(e => { if (active) setError(describeError(e)); });
    return () => { active = false; };
  }, [manage, refresh]);

  function begin(item?: Entry) {
    setMessage('');
    setError('');
    setDraft(item ?? { title: '', kind: 'announcement', reference: '', body: '', pinned: false,
      unit_id: '', starts_on: localToday(), ends_on: '' });
    window.scrollTo(0, 0);
  }

  async function run(path: string, method: string, body: object, done: string) {
    setBusy(true);
    setMessage('');
    setError('');
    try {
      await api(path, {method, body});
      setDraft(undefined);
      setFilter('');
      setQuery('');
      setMessage(done);
      setRefresh(n => n + 1);
      window.scrollTo(0, 0);
    } catch (e) {
      setError(e instanceof ApiError && e.status === 409 ? 'The notice or audience changed. Refresh and review before continuing.' :
        e instanceof ApiError && e.status === 422 && !Object.keys(e.fields).length ?
          'Check the expiry date and that the selected unit is active.' : describeError(e));
      window.scrollTo(0, 0);
    } finally { setBusy(false); }
  }

  function save(e: FormEvent) {
    e.preventDefault();
    if (!draft) return;
    const { id, title, unit_id, kind, reference, body, pinned, starts_on, ends_on, revision } = draft;
    void run(id ? '/notices/' + id : '/notices', id ? 'PUT' : 'POST',
      { title, unit_id, kind, reference, body, pinned, starts_on, ends_on: ends_on || null, revision }, 'Draft saved. Review it before publication.');
  }

  function archive(n: Entry) {
    if (window.confirm('Archive “' + n.title + '”? This removes it from the board, disables new PDF downloads and cancels pending emails.'))
      void run('/notices/' + n.id + '/archive', 'POST', {revision:n.revision}, 'Notice archived.');
  }

  const items = result?.notices.filter(n => target ? n.id === target :
    (!filter || filter === n.kind || filter === n.status) &&
    [n.title,n.reference,n.audience,n.body].join(' ').toLowerCase().includes(query.trim().toLowerCase()));
  return <div className="notice-board">
    <h1>{manage ? 'Manage Notices' : title}</h1>
    {manage && may('roles') && <Link className="button small" to="/roles#announcement-access">Who has access?</Link>}
    <Notice kind="error">{error}</Notice>
    <Notice kind="success">{message}</Notice>
    {draft && editor ? <form className="card form-grid" onSubmit={save}>
      <h2>{draft.id ? 'Edit draft' : 'New notice'}</h2>
      <label>Type<select value={draft.kind} onChange={e => setDraft({...draft,kind:e.target.value as Draft['kind']})}>
        <option value="announcement">Announcement</option><option value="circular">Public Service circular</option>
      </select></label>
      <label>Audience<select required value={draft.unit_id ?? 'all'} onChange={e => setDraft({...draft,unit_id:e.target.value === 'all' ? null : e.target.value ? Number(e.target.value) : ''})}>
        <option value="">Choose an audience…</option>
        {user.role === 'super_admin' && <option value="all">All SIG Workforce users</option>}
        {result?.units.map(u => <option key={u.id} value={u.id}>{u.label}</option>)}
      </select></label>
      <label>Reference {draft.kind === 'circular' ? '(required)' : '(optional)'}<input maxLength={80} required={draft.kind === 'circular'} value={draft.reference ?? ''} onChange={e => setDraft({...draft,reference:e.target.value})}/></label>
      <p className="wide hint">A selected unit includes its divisions and teams. Notices appear on Home and the notice board. {canEmail ? 'Choose email distribution when publishing.' : ''}</p>
      <label className="wide">Title<input required maxLength={160} value={draft.title} onChange={e => setDraft({...draft,title:e.target.value})}/></label>
      <label className="wide">Message<textarea rows={8} required maxLength={10000} value={draft.body} onChange={e => setDraft({...draft,body:e.target.value})}/></label>
      <label>Show from<input required type="date" value={draft.starts_on} onChange={e => setDraft({...draft,starts_on:e.target.value})}/></label>
      <label>Last day (optional)<input type="date" min={draft.starts_on} value={draft.ends_on ?? ''} onChange={e => setDraft({...draft,ends_on:e.target.value})}/></label>
      <label className="notice-pin"><input type="checkbox" checked={draft.pinned} onChange={e => setDraft({...draft,pinned:e.target.checked})}/> Pin above other notices</label>
      <div className="wide actions">
        <button className="primary" disabled={busy}>Save draft</button>
        <button type="button" disabled={busy} onClick={() => {setDraft(undefined); setError('');}}>Cancel</button>
      </div>
    </form> : <>
      <div className="toolbar">
        {editor && <button className="primary" disabled={!result || busy} onClick={() => begin()}><Plus size={16}/>New notice</button>}
        {target ? <Link className="button" to="/announcements">All notices</Link> : <>
          <label>Search<input type="search" value={query} placeholder="Title or reference" onChange={e => setQuery(e.target.value)} /></label>
          <label>Show<select value={filter} onChange={e => setFilter(e.target.value)}>
            <option value="">All notices</option><option value="announcement">Announcements</option><option value="circular">Circulars</option>
            {manage && ['draft','scheduled','published','expired','archived'].map(v => <option key={v} value={v}>{v}</option>)}
          </select></label>
        </>}
        {manage && <button disabled={busy} onClick={()=>setRefresh(r=>r+1)}>Refresh delivery history</button>}
        {manage ? may('notice_board') && <Link className="button" to="/announcements">View notice board</Link> :
          user.scope !== 'own' && may('notices') && <Link className="button" to="/manage-notices">Manage notices</Link>}
      </div>
      {!result && !error && <p>Loading notices…</p>}
      {items?.length === 0 && <p className="card">{target ? 'This notice is no longer available to you.' : 'No matching notices.'}</p>}
      {items?.map(n => <article className="card" key={n.id}>
        <div className="actions">
          {n.pinned && <Pin size={16} aria-label="Pinned" />}
          <strong>{n.kind === 'circular' ? 'Public Service circular' : 'Announcement'}</strong>
          {n.reference && <span>· {n.reference}</span>}
          {n.status && <span className="notice-label">{n.status}</span>}
        </div>
        <h2>{n.title}</h2>
        <small>{n.audience} · {date(n.starts_on)}{n.ends_on && ' – ' + date(n.ends_on)}</small>
        <p className="notice-body">{n.body}</p>
        <div className="actions">
          {!manage && n.kind === 'circular' && <a className="button" href={'/attendance/api/v1/notices/' + n.id + '/document'} download><Download size={16}/>Download circular (PDF)</a>}
          {editor && n.status === 'draft' && <button disabled={busy} onClick={() => begin(n)}>Edit draft</button>}
          {publisher && n.status === 'draft' && !canEmail && <button disabled={busy} className="primary" onClick={()=>{
            if (window.confirm('Publish “'+n.title+'” for '+n.audience+' from '+date(n.starts_on)+' on Workforce only? No email will be sent.'))
              void run('/notices/'+n.id+'/publish','POST',{revision:n.revision},n.starts_on > localToday() ? 'Notice scheduled.' : 'Notice published.');
          }}>Publish on Workforce only</button>}
          {publisher && canEmail && n.status === 'draft' && <Distribution n={n} busy={busy} publish={options=>
            void run('/notices/'+n.id+'/publish','POST',{revision:n.revision,...options},
              n.starts_on > localToday() ? 'Notice scheduled.' : 'Notice published.')} />}
          {publisher && n.status !== 'archived' && <button className="danger" disabled={busy} onClick={() => archive(n)}>Archive</button>}
        </div>
        {manage && !!n.delivery?.length && <section className="distribution">
          <strong>Email delivery history · {n.delivery[0].mode} {n.delivery[0].attach_pdf ? '· PDF attached' : ''}</strong>
          {n.delivery.map(d=><p key={d.status}>{d.total} {d.status === 'sent' ? 'accepted by Graph' : d.status} · {d.attempts} attempts · Last update {d.last_at} UTC</p>)}
          {publisher && canEmail && n.status==='published' && n.delivery.some(d=>d.status==='failed') &&
            <button disabled={busy} onClick={()=>{if(window.confirm('Retry failed messages only? A previous timeout may have occurred after delivery.'))
              void run('/notices/'+n.id+'/retry','POST',{revision:n.revision},'Failed messages queued for retry.')}}>Retry failed emails</button>}
        </section>}
      </article>)}
    </>}
  </div>;
}
