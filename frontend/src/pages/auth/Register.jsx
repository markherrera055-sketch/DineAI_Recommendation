import { useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import Button from '../../components/ui/Button';
import { Alert, TextField } from '../../components/ui/FormField';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { firstName, homePathFor, ROLES } from '../../lib/roles';

/** Only these two account types can be self-registered. Admin access is never offered here. */
const ACCOUNT_TYPES = [
  { value: ROLES.customer, title: 'Customer', description: 'Discover food and get recommendations.', emoji: '🍽️' },
  { value: ROLES.restaurantStaff, title: 'Restaurant Owner/Staff', description: 'Manage your restaurant on DineAI.', emoji: '🏪' },
];

/** Registration form, rendered inside the sliding card on AuthPage. */
export default function RegisterForm({ headingRef, onSwitch }) {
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
  // Blocks a second submit (e.g. a double Enter) before the disabled button has re-rendered.
  const submitting = useRef(false);

  const update = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

  async function handleSubmit(event) {
    event.preventDefault();
    if (submitting.current) return;
    submitting.current = true;
    setIsSubmitting(true);
    setErrors({});
    setFormError('');

    try {
      const user = await register(form);
      notify(`Welcome to DineAI, ${firstName(user.name)}! Your account has been created.`, 'success');
      navigate(homePathFor(user.role), { replace: true });
    } catch (error) {
      const { message, fieldErrors } = describeApiError(error);
      setErrors(fieldErrors);
      setFormError(message);
      setIsSubmitting(false);
      submitting.current = false;
    }
  }

  return (
    <>
      <h1 ref={headingRef} tabIndex={-1} className="text-[26px] leading-tight font-bold tracking-tight focus:outline-none">
        Create your account
      </h1>
      <p className="mt-1.5 text-[15px] text-muted">Join DineAI to find food that fits you.</p>

      <form onSubmit={handleSubmit} noValidate aria-busy={isSubmitting} className="mt-6 space-y-4">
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
        {/* Side by side only when the panel is wide enough for both inputs. */}
        <div className="grid gap-4 @min-[22rem]:grid-cols-2 @min-[22rem]:gap-3">
          <TextField
            label="Password"
            type="password"
            name="password"
            autoComplete="new-password"
            placeholder="8+ characters"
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
            placeholder="Re-enter"
            value={form.password_confirmation}
            onChange={update('password_confirmation')}
            error={errors.password_confirmation}
            required
          />
        </div>

        <fieldset>
          <legend className="mb-1.5 text-sm font-semibold">Account type</legend>
          <div className="grid gap-3 @min-[22rem]:grid-cols-2">
            {ACCOUNT_TYPES.map((type) => {
              const selected = form.role === type.value;
              return (
                <label
                  key={type.value}
                  className={cn(
                    'flex cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 transition-colors',
                    selected ? 'border-forest bg-mint' : 'border-line bg-white hover:border-sage',
                    errors.role && !selected && 'border-danger/60',
                  )}
                >
                  <input type="radio" name="role" value={type.value} checked={selected} onChange={update('role')} className="mt-0.5 size-4 shrink-0 accent-forest" />
                  <span className="min-w-0">
                    <span className="flex items-center gap-1.5 text-[13px] leading-snug font-semibold">
                      <span aria-hidden="true">{type.emoji}</span>
                      {type.title}
                    </span>
                    <span className="mt-0.5 block text-xs leading-snug text-muted">{type.description}</span>
                  </span>
                </label>
              );
            })}
          </div>
          {errors.role && <p className="mt-1.5 text-[13px] text-danger">{errors.role}</p>}
        </fieldset>

        <Button type="submit" size="lg" block disabled={isSubmitting} className="auth-submit">
          {isSubmitting ? 'Creating account…' : 'Create account'}
        </Button>
      </form>

      <p className="mt-6 text-center text-sm text-muted md:hidden">
        Already have an account?{' '}
        <button type="button" onClick={onSwitch} className="font-semibold text-forest hover:underline">
          Log in
        </button>
      </p>
    </>
  );
}
