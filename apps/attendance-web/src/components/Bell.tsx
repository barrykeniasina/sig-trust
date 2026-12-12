import { useCallback, useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Bell as BellIcon } from 'lucide-react';
import { api } from '../api';

interface Item {
  id: number;
  kind: string;
  title: string;
  body: string | null;
  link: string | null;
  count: number;
  read: boolean;
  created_at: string;
}

/** Checked every minute while the page is open, and on each page change. */
const POLL_MS = 60_000;

/**
 * The bell: things waiting for this user's decision, and decisions on what they submitted.
 * Opening one marks it read and goes to the page where it is handled.
 */
export default function Bell() {
  const [items, setItems] = useState<Item[]>([]);
  const [unread, setUnread] = useState(0);
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const navigate = useNavigate();
  const location = useLocation();

  const load = useCallback(async () => {
    try {
      const result = await api<{ unread: number; notifications: Item[] }>('/notifications');
      setItems(result.notifications);
      setUnread(result.unread);
    } catch {
      // The bell never gets in the way: try again at the next poll.
    }
  }, []);

  useEffect(() => {
    load();
  }, [load, location.pathname]);
  useEffect(() => {
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') load();
    }, POLL_MS);
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [load]);
  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent | KeyboardEvent) => {
      if (e instanceof KeyboardEvent ? e.key === 'Escape' : !ref.current?.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [open]);

  async function choose(item: Item) {
    setOpen(false);
    if (!item.read) {
      setItems((list) => list.map((i) => (i.id === item.id ? { ...i, read: true } : i)));
      setUnread((n) => Math.max(0, n - 1));
      api(`/notifications/${item.id}/read`, { method: 'POST' }).catch(() => undefined);
    }
    if (item.link) navigate(item.link);
  }

  async function readAll() {
    setItems((list) => list.map((i) => ({ ...i, read: true })));
    setUnread(0);
    await api('/notifications/read-all', { method: 'POST' }).catch(() => undefined);
  }

  return (
    <div className="ax-bell" ref={ref}>
      <button
        type="button"
        className="ax-icon-btn ax-bell-button"
        onClick={() => setOpen(!open)}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-label={unread ? `Notifications: ${unread} unread` : 'Notifications'}
        title="Notifications"
      >
        <BellIcon size={19} aria-hidden />
        {unread > 0 && <span className="ax-bell-count">{unread > 99 ? '99+' : unread}</span>}
      </button>
      {open && (
        <div className="ax-menu ax-bell-menu" role="menu">
          <div className="ax-bell-head">
            <strong>Notifications</strong>
            {unread > 0 && (
              <button type="button" className="link small" onClick={readAll}>
                Mark all as read
              </button>
            )}
          </div>
          {items.length === 0 ? (
            <p className="ax-bell-empty">Nothing yet. Requests waiting for you, and decisions on what you sent, appear here.</p>
          ) : (
            <ul className="ax-bell-list">
              {items.map((i) => (
                <li key={i.id}>
                  <button type="button" role="menuitem" className={`ax-bell-item${i.read ? '' : ' is-unread'}`} onClick={() => choose(i)}>
                    <span className="ax-bell-title">
                      {i.title}
                      {i.count > 1 && <span className="ax-bell-times"> ×{i.count}</span>}
                    </span>
                    {i.body && <span className="ax-bell-body">{i.body}</span>}
                    <span className="ax-bell-time">{i.created_at}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
