import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { Archive, Banknote, ExternalLink, Files, Headphones, LayoutGrid, Plus, Search, ShieldCheck, Users, X } from 'lucide-react';
import { api, ApiError, describeError } from '../api';
import './applications.css';

const icons = { apps: LayoutGrid, finance: Banknote, people: Users, support: Headphones, files: Files, security: ShieldCheck, assets: Archive };
type Group = { id: string; displayName: string };
type Card = { logo?: string | null; name: string; category: string; description: string | null; icon: keyof typeof icons; featured: boolean; url: string | null; id?: number };
type Entry = Card & { group_match: 'all' | 'any'; url: string; owner: string; access_groups: Group[]; status: string; display_order: number; revision?: number };
const blank: Entry = { group_match: 'all', name: '', category: '', description: '', icon: 'apps', featured: false, url: '', owner: '', access_groups: [], status: 'draft', display_order: 10 };
const base = '/sig-applications';

function Brand({ app, small = false }: { app: Card; small?: boolean }) {
  const Icon = icons[app.icon];
  return app.logo ? <img className="sig-logo" src={app.logo} alt="" width={small ? 32 : 88} height={small ? 26 : 52} />
    : <Icon className={small ? undefined : 'sig-icon'} size={small ? 18 : 42}/>;
}

export function Applications({ home = false, refresh = 0 }: { home?: boolean; refresh?: number }) {
  const [items, setItems] = useState<Card[] | null>();
  const [query, setQuery] = useState('');
  useEffect(() => {
    let active = true;
    let loading = false;
    async function load() {
      if (loading || document.hidden) return;
      loading = true;
      try {
        const result = await api<Card[]>('/me/applications');
        if (active) setItems(result);
      } catch {
        if (active) setItems(null);
      } finally { loading = false; }
    }
    load();
    const timer = setInterval(load, 60000);
    document.addEventListener('visibilitychange', load);
    return () => { active = false; clearInterval(timer); document.removeEventListener('visibilitychange', load); };
  }, [refresh]);

  if (home) {
    if (!items?.length) return null;
    return <section className="card">
      <h2>SIG Applications</h2>
      {items.filter(a => a.featured && a.url).map(a => {
        return <a className="home-row" key={a.id} href={a.url!} target="_blank" rel="noopener noreferrer">
          <Brand app={a} small/><span>{a.name}</span><ExternalLink size={15} aria-label="Opens in new tab"/>
        </a>;
      })}
      <Link className="button small" to="/applications">View all applications</Link>
    </section>;
  }
  const matches = items?.filter(a => [a.name, a.description, a.category].join(' ').toLowerCase().includes(query.trim().toLowerCase())) ?? [];
  return <div className="sig-apps sig-launcher">
    <h1>SIG Applications</h1>
    <p>Open your government applications in a new tab. Each service checks your access.</p>
    {!!items?.length && <div className="sig-search">
      <Search size={20} aria-hidden/>
      <input type="search" aria-label="Search applications" placeholder="Search applications or categories" value={query} onChange={e => setQuery(e.target.value)}/>
    </div>}
    {!matches.length && <p role="status">{items === undefined ? 'Checking your applications…' : items === null ? 'Unable to verify Microsoft access. We’ll retry shortly.' :
      items.length ? 'No matching applications.' : 'No applications are currently listed for your account.'}</p>}
    {Array.from(new Set(matches.map(a => a.category))).map(category => <section key={category}>
      <h2>{category}</h2>
      <div className="sig-grid">{matches.filter(a => a.category === category).map(a =>
        <article className="sig-tile" key={a.id}>
          <div className="sig-tile-brand"><Brand app={a}/></div>
          <h3>{a.name}</h3>
          {a.description && <p>{a.description}</p>}
          <div className="sig-tile-footer">
            {a.url ? <a href={a.url} target="_blank" rel="noopener noreferrer" aria-label={'Open application ' + a.name + ' in a new tab'}>
              Open application <ExternalLink size={16} aria-hidden/>
            </a> : <span>Under maintenance</span>}
          </div>
        </article>
      )}</div>
    </section>)}
  </div>;
}

function message(e: unknown) {
  if (e instanceof ApiError && e.status === 503) return 'Microsoft Entra is unavailable. Check the connection and directory permissions.';
  if (e instanceof ApiError && e.status === 409) return 'Another administrator updated this entry. Reload before editing.';
  return describeError(e);
}

export function ManageApplications() {
  const [rows, setRows] = useState<Entry[]>();
  const [edit, setEdit] = useState<Entry>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [search, setSearch] = useState('');
  const [found, setFound] = useState<Group[]>();
  const [filter, setFilter] = useState('');
  const [saved, setSaved] = useState('');
  function reload() {
    return api<Entry[]>(base).then(setRows).catch(e => setError(message(e)));
  }
  useEffect(() => { void reload(); }, []);
  function open(entry?: Entry) {
    setEdit(entry); setSearch(''); setFound(undefined); setError(''); setSaved('');
  }
  function change(patch: Partial<Entry>) {
    setEdit(current => current && { ...current, ...patch });
  }
  async function find() {
    setBusy(true); setError(''); setFound(undefined);
    try { setFound(await api<Group[]>(base + '/groups?q=' + encodeURIComponent(search.trim()))); }
    catch (e) { setError(message(e)); }
    finally { setBusy(false); }
  }
  async function save(e: FormEvent) {
    e.preventDefault();
    if (!edit || busy) return;
    setBusy(true); setError('');
    const { access_groups, ...fields } = edit;
    try {
      await api(edit.id ? base + '/' + edit.id : base, { method: edit.id ? 'PUT' : 'POST',
        body: { ...fields, group_ids: access_groups.map(g => g.id) } });
      open(); setSaved(edit.name + ' saved.'); await reload();
    } catch (e) { setError(message(e)); }
    finally { setBusy(false); }
  }
  const shown = rows?.filter(a => [a.name, a.category, a.owner, a.status].join(' ').toLowerCase().includes(filter.trim().toLowerCase()));
  const Icon = icons[edit?.icon ?? 'apps'];
  return <div className="sig-apps">
    <h1>Manage SIG Applications</h1>
    <p>Publish verified Microsoft sign-in links. Choose whether officers must belong directly to all or any of the selected Entra groups.</p>
    {saved && <p role="status">{saved}</p>}
    {!edit && <>
      <div className="toolbar">
        <input type="search" aria-label="Filter applications" placeholder="Search name, owner or status" value={filter} onChange={e => setFilter(e.target.value)}/>
        <button className="primary" disabled={busy} onClick={() => open(blank)}><Plus size={16}/>Add application</button>
      </div>
      {shown?.length === 0 && <p>{rows?.length ? 'No matching applications.' : 'Your catalogue is empty. Add your first application to get started.'}</p>}
      {shown?.map(row => {
        return <section key={row.id} className="card sig-row">
          <Brand app={row}/>
          <div><strong>{row.name}</strong> · {row.status}
            <div>{row.category} · {row.owner}</div>
            <small>{row.group_match === 'all' ? 'All required' : 'Any one'} · {row.access_groups.map(g => g.displayName).join(', ') || 'No groups selected'}</small>
          </div>
          <button onClick={() => open(row)}>Edit</button>
        </section>;
      })}
    </>}
    {edit && <form className="card form-grid" onSubmit={save}>
      <h2>{edit.id ? 'Edit application' : 'Add application'}</h2>
      {([['name','Application name',100], ['owner','Application owner',120], ['category','Category',80],
        ['url','HTTPS sign-in URL',500], ['description','Description (optional)',300]] as const).map(([key,label,max]) =>
        <label key={key} className={key === 'url' || key === 'description' ? 'wide' : ''}>{label}
          <input required={key !== 'description'} type={key === 'url' ? 'url' : 'text'} maxLength={max} value={edit[key] ?? ''}
            onChange={e => change({[key]: e.target.value})}/>
          {key === 'url' && <small>Confirm the address with the owner. Omit credentials, query strings and fragments.</small>}
        </label>)}
      <div className="wide">
        <label>Application logo (optional)
          <input type="file" accept="image/png,image/jpeg" disabled={busy} onChange={e => {
            const file = e.target.files?.[0];
            e.target.value = '';
            if (!file) return;
            if (!['image/png','image/jpeg'].includes(file.type) || file.size > 524288) {
              setError('Choose a PNG or JPEG up to 512 KB.'); return;
            }
            const reader = new FileReader();
            setBusy(true); setError('');
            reader.onload = () => change({ logo: String(reader.result) });
            reader.onerror = () => setError('Could not read the logo.');
            reader.onloadend = () => setBusy(false);
            reader.readAsDataURL(file);
          }}/>
          <small>PNG or JPEG up to 512 KB and 2048 × 2048 pixels. The logo replaces the icon.</small>
        </label>
        {edit.logo && <div className="sig-row"><Brand app={edit}/>
          <button type="button" disabled={busy} onClick={() => change({logo: null})}>Remove logo</button></div>}
      </div>
      <label>Fallback icon<div className="actions"><Icon size={22}/><select value={edit.icon} onChange={e => change({icon: e.target.value as Entry['icon']})}>
        {Object.keys(icons).map(i => <option key={i}>{i}</option>)}</select></div></label>
      <label>Display order<input type="number" required min={0} max={99999} value={edit.display_order} onChange={e => change({display_order: Number(e.target.value)})}/></label>
      <label>Status<select value={edit.status} onChange={e => change({status: e.target.value})}>
        <option value="draft">Draft</option><option value="published">Published</option><option value="maintenance">Maintenance</option><option value="disabled">Disabled</option>
      </select></label>
      <label className="wide sig-check"><input type="checkbox" checked={edit.featured} onChange={e => change({featured: e.target.checked})}/>Feature on Home</label>
      <h2>Entra access groups</h2>
      <label className="wide">Required membership
        <select value={edit.group_match} onChange={e => change({group_match: e.target.value as Entry['group_match']})}>
          <option value="all">All selected groups</option>
          <option value="any">Any one selected group</option>
        </select>
      </label>
      <div className="wide">
        {edit.access_groups.map(g => <div key={g.id} className="sig-row"><div>{g.displayName}<br/><small>{g.id}</small></div>
          <button type="button" aria-label={'Remove ' + g.displayName} onClick={() => change({access_groups: edit.access_groups.filter(a => a.id !== g.id)})}><X size={16}/></button></div>)}
        <div className="toolbar">
          <input type="search" aria-label="Entra group" placeholder="Group name prefix or Object ID" value={search}
            onChange={e => {setSearch(e.target.value); setFound(undefined);}}
            onKeyDown={e => {if (e.key === 'Enter') {e.preventDefault(); if (!busy && search.trim().length >= 2) void find();}}}/>
          <button type="button" disabled={busy || search.trim().length < 2} onClick={find}>Search Entra</button>
        </div>
        {found?.length === 0 && <p>No matching groups.</p>}
        {found?.map(g => <div className="sig-row" key={g.id}><div>{g.displayName}<br/><small>{g.id}</small></div>
          <button type="button" disabled={edit.access_groups.some(a => a.id === g.id)} onClick={() => change({access_groups: [...edit.access_groups, g]})}>Add group</button></div>)}
      </div>
      <div className="wide actions">
        <button className="primary" disabled={busy}>Save application</button>
        <button type="button" disabled={busy} onClick={() => open()}>Cancel</button>
      </div>
    </form>}
    {error && <p role="alert">{error}</p>}
  </div>;
}
