import { useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router';
import AuthLayout from '../../components/layout/AuthLayout';
import Button from '../../components/ui/Button';
import { Alert, TextField } from '../../components/ui/FormField';
import { useAuth } from '../../context/AuthContext';
import { describeApiError } from '../../lib/api';
import { canAccessPath, homePathForUser, isApproved, needsPersonalization } from '../../lib/roles';

export default function Login() {
  const { login } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();

  const [form, setForm] = useState({ email: '', password: '', remember: false });
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);

  const update = (field) => (event) => {
    const value = event.target.type === 'checkbox' ? event.target.checked : event.target.value;
    setForm((current) => ({ ...current, [field]: value }));
  };

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSubmitting(true);
    setErrors({});
    setFormError('');

    try {
      const user = await login(form);
      const requested = location.state?.from;
      // Accounts awaiting review go to their status page; new customers start with onboarding.
      const canUseRequested =
        requested && isApproved(user) && !needsPersonalization(user) && canAccessPath(user.role, requested.split('#')[0]);
      const destination = canUseRequested ? requested : homePathForUser(user);
      navigate(destination, { replace: true });
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(fieldErrors.email && Object.keys(fieldErrors).length === 1 ? '' : message);
      setIsSubmitting(false);
    }
  }

  return (
    <AuthLayout>
      <h1 className="text-[28px] leading-tight font-bold tracking-tight">Welcome back</h1>
      <p className="mt-2 text-[15px] text-muted">Log in to continue to DineAI.</p>

      <form onSubmit={handleSubmit} noValidate className="mt-8 space-y-5">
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

        <Button type="submit" size="lg" block disabled={isSubmitting}>
          {isSubmitting ? 'Logging in…' : 'Log in'}
        </Button>
      </form>

      <p className="mt-8 text-center text-sm text-muted">
        New to DineAI?{' '}
        <Link to="/register" className="font-semibold text-forest hover:underline">
          Create an account
        </Link>
      </p>
    </AuthLayout>
  );
}
