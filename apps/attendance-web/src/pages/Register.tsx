import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api, ApiError, describeError } from '../api';
import Notice from '../components/Notice';
import CameraCapture from '../components/CameraCapture';
import { LOGO_URL } from '../branding';

const EMPTY = {
  employee_id: '',
  display_name: '',
  email: '',
  department_id: '',
  division: '',
  username: '',
  password: '',
  password_confirmation: '',
  photo: '',
};

/** Self-registration: the request is checked and approved by HR before the account works. */
export default function Register() {
  const [form, setForm] = useState(EMPTY);
  const [departments, setDepartments] = useState<{ id: number; name: string }[]>([]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [error, setError] = useState('');
  const [done, setDone] = useState(false);
  const [busy, setBusy] = useState(false);
  const [consent, setConsent] = useState(false);
  const set = (key: keyof typeof EMPTY) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  useEffect(() => {
    api<{ departments: { id: number; name: string }[] }>('/registrations/departments')
      .then((r) => setDepartments(r.departments))
      .catch((e) => setError(describeError(e)));
  }, []);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError('');
    setErrors({});
    if (form.password !== form.password_confirmation) {
      setErrors({ password_confirmation: ['The passwords do not match.'] });
      return;
    }
    if (!form.photo) {
      setErrors({ photo: ['Take a photo of yourself.'] });
      return;
    }
    setBusy(true);
    try {
      await api('/registrations', { method: 'POST', body: { ...form, department_id: Number(form.department_id), photo_consent: consent } });
      setDone(true);
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) setErrors(e.fields);
      else if (e instanceof ApiError && e.status === 429) setError('Too many requests from this network. Try again later.');
      else setError(describeError(e));
    } finally {
      setBusy(false);
    }
  }

  const fieldError = (key: string) =>
    errors[key]?.[0] ? (
      <span className="field-error" role="alert">
        {errors[key][0]}
      </span>
    ) : null;

  return (
    <div className="login">
      <div className="card login-card">
        <img src={LOGO_URL} alt="SIG Workforce" className="login-logo" />
        <h1>Request an attendance account</h1>
        {done ? (
          <>
            <Notice kind="success">
              Your request was sent. HR will check it against your employee record. Once it is approved you can sign in with the
              username and password you chose, and get your SIG Employee Credential for the wallet. HR will also check your photo
              with you in person before printing your QR card.
            </Notice>
            <p className="login-links">
              <Link to="/">Back to sign-in</Link>
            </p>
          </>
        ) : (
          <form onSubmit={submit}>
            <p className="muted">
              For officers without a government Microsoft account. If you have one, use <strong>Sign in with Microsoft</strong> instead.
            </p>
            <Notice kind="error">{error}</Notice>
            <label>
              Employee number
              <input value={form.employee_id} onChange={set('employee_id')} required maxLength={50} pattern="[A-Za-z0-9._\-]+" />
              {fieldError('employee_id')}
            </label>
            <label>
              Full name (as on HR records)
              <input value={form.display_name} onChange={set('display_name')} required maxLength={200} autoComplete="name" />
              {fieldError('display_name')}
            </label>
            <label>
              Email
              <input type="email" value={form.email} onChange={set('email')} required maxLength={254} autoComplete="email" />
              {fieldError('email')}
            </label>
            <label>
              Department
              <select value={form.department_id} onChange={set('department_id')} required>
                <option value="">Choose…</option>
                {departments.map((d) => (
                  <option key={d.id} value={d.id}>
                    {d.name}
                  </option>
                ))}
              </select>
              {fieldError('department_id')}
            </label>
            <label>
              Division (optional)
              <input value={form.division} onChange={set('division')} maxLength={200} />
            </label>
            <label>
              Username
              <input value={form.username} onChange={set('username')} required minLength={3} maxLength={100} pattern="[A-Za-z0-9_\-]+" autoComplete="username" />
              {fieldError('username')}
            </label>
            <label>
              Password (12+ characters)
              <input type="password" value={form.password} onChange={set('password')} required minLength={12} autoComplete="new-password" />
              {fieldError('password')}
            </label>
            <label>
              Confirm password
              <input type="password" value={form.password_confirmation} onChange={set('password_confirmation')} required minLength={12} autoComplete="new-password" />
              {fieldError('password_confirmation')}
            </label>
            <fieldset>
              <legend>Your photo</legend>
              <p className="hint">
                Used only to check that it is you when you clock in with a printed QR card. HR will compare it with you in person.
              </p>
              <CameraCapture value={form.photo} onChange={(photo) => setForm({ ...form, photo })} />
              {fieldError('photo')}
              <label className="checkbox">
                <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} required />
                I agree that SIG may keep this photo and use it to confirm my identity when I record attendance.
              </label>
              {fieldError('photo_consent')}
            </fieldset>
            <button type="submit" className="primary" disabled={busy}>
              {busy ? 'Sending…' : 'Send request'}
            </button>
            <p className="login-links">
              <Link to="/">Back to sign-in</Link>
            </p>
          </form>
        )}
      </div>
    </div>
  );
}
