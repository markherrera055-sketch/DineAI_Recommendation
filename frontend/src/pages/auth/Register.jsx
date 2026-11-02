import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import AuthLayout from '../../components/layout/AuthLayout';
import Button from '../../components/ui/Button';
import { Alert, TextField } from '../../components/ui/FormField';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { firstName, homePathForUser, ROLES } from '../../lib/roles';

/** Only these two account types can be self-registered. Admin access is never offered here. */
const ACCOUNT_TYPES = [
  { value: ROLES.customer, title: 'Customer', description: 'Discover food and get recommendations.', emoji: '🍽️' },
  { value: ROLES.restaurantStaff, title: 'Restaurant Owner/Staff', description: 'Manage your restaurant on DineAI.', emoji: '🏪' },
];

export default function Register() {
  const { register } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();

  // Links such as /register?role=restaurant_staff preselect an allowed account type.
  const requestedRole = searchParams.get('role');
  const initialRole = ACCOUNT_TYPES.some((type) => type.value === requestedRole) ? requestedRole : '';

  const [form, setForm] = useState({ name: '', email: '', password: '', password_confirmation: '', role: initialRole });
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
      const user = await register(form);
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

      <form onSubmit={handleSubmit} noValidate className="mt-8 space-y-5">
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

        <fieldset>
          <legend className="mb-1.5 text-sm font-semibold">Account type</legend>
          <div className="grid gap-3 sm:grid-cols-2">
            {ACCOUNT_TYPES.map((type) => {
              const selected = form.role === type.value;
              return (
                <label
                  key={type.value}
                  className={cn(
                    'flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition-colors',
                    selected ? 'border-forest bg-mint' : 'border-line bg-white hover:border-sage',
                    errors.role && !selected && 'border-danger/60',
                  )}
                >
                  <input type="radio" name="role" value={type.value} checked={selected} onChange={update('role')} className="mt-1 size-4 accent-forest" />
                  <span>
                    <span className="flex items-center gap-2 text-sm font-semibold">
                      <span aria-hidden="true">{type.emoji}</span>
                      {type.title}
                    </span>
                    <span className="mt-1 block text-[13px] text-muted">{type.description}</span>
                  </span>
                </label>
              );
            })}
          </div>
          {errors.role && <p className="mt-1.5 text-[13px] text-danger">{errors.role}</p>}
        </fieldset>

        <Button type="submit" size="lg" block disabled={isSubmitting}>
          {isSubmitting ? 'Creating account…' : 'Create account'}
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
