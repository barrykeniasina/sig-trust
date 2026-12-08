import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, describeError } from '../api';
import { useAuth } from '../auth';
import Notice from '../components/Notice';
import { localToday, type Reference } from '../types';

interface LeaveRow {
  id: number;
  employee_id: string;
  employee_name: string | null;
  start_date: string;
  end_date: string;
  category: string;
  approval_reference: string;
}

export default function Leave() {
  const { user } = useAuth();
  const [rows, setRows] = useState<LeaveRow[]>([]);
  const [categories, setCategories] = useState<string[]>([]);
  const [ref, setRef] = useState<Reference | null>(null);
  const [error, setError] = useState('');
  const [form, setForm] = useState({ employee_id: '', start_date: localToday(), end_date: localToday(), category: 'annual', approval_reference: '' });

  const load = useCallback(async () => {
    try {
      const result = await api<{ leave: LeaveRow[]; categories: string[] }>('/leave');
      setRows(result.leave);
      setCategories(result.categories);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  useEffect(() => {
    load();
    api<Reference>('/reference').then(setRef).catch(() => undefined);
  }, [load]);

  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    try {
      await api('/leave', { method: 'POST', body: form });
      setForm({ ...form, approval_reference: '' });
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <>
      <h1>Leave and official duty</h1>
      <p className="muted">Approved leave, official duty and remote work, applied to reports before exceptions are flagged (ATT-05).</p>
      <Notice kind="error">{error}</Notice>
      {user.role === 'hr' && (
        <form className="card form-grid" onSubmit={submit}>
          <h2>Record approved leave or duty</h2>
          <label>
            Officer
            <select value={form.employee_id} onChange={set('employee_id')} required>
              <option value="">Choose…</option>
              {ref?.employees.map((e) => (
                <option key={e.employee_id} value={e.employee_id}>
                  {e.display_name} ({e.employee_id})
                </option>
              ))}
            </select>
          </label>
          <label>
            Category
            <select value={form.category} onChange={set('category')}>
              {categories.map((c) => (
                <option key={c} value={c}>
                  {c.replace('_', ' ')}
                </option>
              ))}
            </select>
          </label>
          <label>
            From
            <input type="date" value={form.start_date} onChange={set('start_date')} required />
          </label>
          <label>
            To
            <input type="date" value={form.end_date} min={form.start_date} onChange={set('end_date')} required />
          </label>
          <label>
            Approval reference
            <input value={form.approval_reference} onChange={set('approval_reference')} maxLength={100} required />
          </label>
          <div className="wide">
            <button type="submit" className="primary">
              Record
            </button>
          </div>
        </form>
      )}
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th scope="col">Officer</th>
              <th scope="col">Category</th>
              <th scope="col">From</th>
              <th scope="col">To</th>
              <th scope="col">Approval</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                <td>
                  {r.employee_name} <small>({r.employee_id})</small>
                </td>
                <td>{r.category.replace('_', ' ')}</td>
                <td>{r.start_date}</td>
                <td>{r.end_date}</td>
                <td>{r.approval_reference}</td>
              </tr>
            ))}
          </tbody>
        </table>
        {rows.length === 0 && <p className="empty">No leave or duty recorded.</p>}
      </div>
    </>
  );
}
