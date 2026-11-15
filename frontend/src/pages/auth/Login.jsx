import { useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import Button from '../../components/ui/Button';
import { Alert, TextField } from '../../components/ui/FormField';
import { useAuth } from '../../context/AuthContext';
import { describeApiError } from '../../lib/api';
import { canAccessPath, homePathFor } from '../../lib/roles';

/** Login form, rendered inside the sliding card on AuthPage. */
export default function LoginForm({ headingRef, onSwitch }) {
  const { login } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();

  const [form, setForm] = useState({ email: '', password: '', remember: false });
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  // Blocks a second submit (e.g. a double Enter) before the disabled button has re-rendered.
  const submitting = useRef(false);

  const update = (field) => (event) => {
    const value = event.target.type === 'checkbox' ? event.target.checked : event.target.value;
    setForm((current) => ({ ...current, [field]: value }));
  };

  async function handleSubmit(event) {
    event.preventDefault();
    if (submitting.current) return;
    submitting.current = true;
    setIsSubmitting(true);
    setErrors({});
    setFormError('');

    try {
      const user = await login(form);
      const requested = location.state?.from;
      const destination = requested && canAccessPath(user.role, requested.split('#')[0]) ? requested : homePathFor(user.role);
      navigate(destination, { replace: true });
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(fieldErrors.email && Object.keys(fieldErrors).length === 1 ? '' : message);
      setIsSubmitting(false);
      submitting.current = false;
    }
  }

  return (
    <>
      <h1 ref={headingRef} tabIndex={-1} className="text-[26px] leading-tight font-bold tracking-tight focus:outline-none">
        Welcome back
      </h1>
      <p className="mt-1.5 text-[15px] text-muted">Log in to continue to DineAI.</p>

      <form onSubmit={handleSubmit} noValidate aria-busy={isSubmitting} className="mt-6 space-y-4">
        {formError && <Alert>{formError}</Alert>}

        <TextField
          label="Email address"
          type="email"
          name="email"
          autoComplete="email"
          placeholder="you@example.com"
          value={form.email}
          onChange={update('email')}
          error={errors.email}
          required
        />
        <TextField
          label="Password"
          type="password"
          name="password"
          autoComplete="current-password"
          placeholder="Enter your password"
          value={form.password}
          onChange={update('password')}
          error={errors.password}
          required
        />

        <label className="flex items-center gap-2.5 text-sm text-muted">
          <input type="checkbox" checked={form.remember} onChange={update('remember')} className="size-4 accent-forest" />
          Keep me logged in on this device
        </label>

        <Button type="submit" size="lg" block disabled={isSubmitting} className="auth-submit">
          {isSubmitting ? 'Logging in…' : 'Log in'}
        </Button>
      </form>

      <p className="mt-6 text-center text-sm text-muted md:hidden">
        New to DineAI?{' '}
        <button type="button" onClick={onSwitch} className="font-semibold text-forest hover:underline">
          Create an account
        </button>
      </p>
    </>
  );
}
