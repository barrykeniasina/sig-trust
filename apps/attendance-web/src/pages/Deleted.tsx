import { useCallback, useEffect, useState } from 'react';
import { api, describeError } from '../api';
import Notice from '../components/Notice';

interface DeletedItem {
  type: 'holiday' | 'payroll_run' | 'role' | 'employee' | 'account' | 'site';
  type_label: string;
  id: number | string;
  name: string | null;
  detail: string;
  deleted_at: string | null;
  deleted_by_name: string | null;
}

/**
 * Deleted items: removing a public holiday, payroll staff list or role only marks it deleted,
 * so it can be brought back here. Photos are the exception: a purged photo is gone for good.
 */
export default function Deleted() {
  const [items, setItems] = useState<DeletedItem[] | null>(null);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const load = useCallback(async () => {
    try {
      setItems((await api<{ items: DeletedItem[] }>('/deleted')).items);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);
  useEffect(() => {
    load();
  }, [load]);

  async function restore(item: DeletedItem) {
    setError('');
    setDone('');
    try {
      await api(`/deleted/${item.type}/${encodeURIComponent(String(item.id))}/restore`, { method: 'POST' });
      setDone(`${item.type_label} “${item.name ?? item.id}” restored.`);
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <>
      <h1>Deleted items</h1>
      <p className="muted">
        Removed public holidays, payroll staff lists, sites, roles, deleted user accounts and staff records deleted on the People page are kept here and can be
        restored. A restored staff record comes back disabled: check it, then enable it on the People page. A restored account also comes
        back disabled: enable it on the Organisation page or under Kiosks &amp; accounts. Cards, leave and units are never deleted: they are
        cancelled or made inactive instead. Purged photos cannot be restored.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{done}</Notice>
      {items && items.length === 0 && <p className="empty">Nothing has been deleted.</p>}
      {items && items.length > 0 && (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Kind</th>
                <th>Name</th>
                <th>Details</th>
                <th>Deleted</th>
                <th>By</th>
                <th aria-label="Actions" />
              </tr>
            </thead>
            <tbody>
              {items.map((i) => (
                <tr key={`${i.type}-${i.id}`}>
                  <td>{i.type_label}</td>
                  <td>{i.name ?? '—'}</td>
                  <td className="muted">{i.detail}</td>
                  <td>{i.deleted_at ? new Date(i.deleted_at).toLocaleString() : '—'}</td>
                  <td>{i.deleted_by_name ?? '—'}</td>
                  <td>
                    <button type="button" className="small secondary" onClick={() => restore(i)}>
                      Restore
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
