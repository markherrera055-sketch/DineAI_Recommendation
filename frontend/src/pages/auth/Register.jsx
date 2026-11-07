import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import AuthLayout from '../../components/layout/AuthLayout';
import Button from '../../components/ui/Button';
import { Alert, TextField } from '../../components/ui/FormField';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { firstName, homePathForUser } from '../../lib/roles';

/** Customer registration. Customers can use DineAI as soon as the account is created. */
export default function Register() {
  const { register } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();

  const [form, setForm] = useState({ name: '', email: '', password: '', password_confirmation: '' });
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);

  const update = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSubmitting(true);
    setErrors({});
    setFormError('');

    try {
      const { data: user } = await register(form);
      notify(`Welcome to DineAI, ${firstName(user.name)}! Your account has been created.`, 'success');
      navigate(homePathForUser(user), { replace: true });
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
      setIsSubmitting(false);
    }
  }

  return (
    <AuthLayout>
      <h1 className="text-[28px] leading-tight font-bold tracking-tight">Create your account</h1>
      <p className="mt-2 text-[15px] text-muted">Join DineAI to find food that fits you.</p>

      <p className="mt-5 rounded-xl border border-line bg-canvas px-4 py-3 text-[13px] text-muted">
        <span className="font-semibold text-ink">Restaurant owner?</span> Owner accounts are set up by the DineAI administrator and linked to your
        restaurant. Use the sign-in details you were given to{' '}
        <Link to="/login" className="font-semibold text-forest hover:underline">
          log in
        </Link>
        .
      </p>

      <form onSubmit={handleSubmit} noValidate className="mt-7 space-y-5">
        {formError && <Alert>{formError}</Alert>}

        <TextField label="Full name" name="name" autoComplete="name" placeholder="Juan Dela Cruz" value={form.name} onChange={update('name')} error={errors.name} required />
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
        <div className="grid gap-5 sm:grid-cols-2">
          <TextField
            label="Password"
            type="password"
            name="password"
            autoComplete="new-password"
            placeholder="At least 8 characters"
            value={form.password}
            onChange={update('password')}
            error={errors.password}
            required
          />
          <TextField
            label="Confirm password"
            type="password"
            name="password_confirmation"
            autoComplete="new-password"
            placeholder="Re-enter password"
            value={form.password_confirmation}
            onChange={update('password_confirmation')}
            error={errors.password_confirmation}
            required
          />
        </div>

        <Button type="submit" size="lg" block disabled={isSubmitting}>
          {isSubmitting ? 'Creating account…' : 'Create customer account'}
        </Button>
      </form>

      <p className="mt-8 text-center text-sm text-muted">
        Already have an account?{' '}
        <Link to="/login" className="font-semibold text-forest hover:underline">
          Log in
        </Link>
      </p>
    </AuthLayout>
  );
}
