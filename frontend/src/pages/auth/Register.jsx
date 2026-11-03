import { useState } from 'react';
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router';
import AccountTypeSwitch from '../../components/auth/AccountTypeSwitch';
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
  const [searchParams] = useSearchParams();

  const [form, setForm] = useState({ name: '', email: '', password: '', password_confirmation: '' });
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);

  // Older links such as /register?role=restaurant_staff now have their own page.
  if (['restaurant_staff', 'restaurant_owner'].includes(searchParams.get('role'))) {
    return <Navigate to="/register/restaurant-owner" replace />;
  }

  const update = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

  async function handleSubmit(event) {
    event.preventDefault();
    setIsSubmitting(true);
    setErrors({});
    setFormError('');

    try {
      const { data: user } = await register(form, 'customer');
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

      <div className="mt-7">
        <AccountTypeSwitch current="customer" />
      </div>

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
