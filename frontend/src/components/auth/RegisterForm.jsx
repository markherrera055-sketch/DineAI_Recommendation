import { useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { describeApiError } from '../../lib/api';
import { evaluatePassword } from '../../lib/passwordPolicy';
import { firstName, homePathForUser } from '../../lib/roles';
import Button from '../ui/Button';
import { Alert, TextField } from '../ui/FormField';
import PasswordStrength from '../ui/PasswordStrength';
import { email, maxLength, required, validate } from '../../lib/validation';
import { AuthFormHeader, AuthSwitchPrompt } from './AuthFormParts';
import GoogleSignIn from './GoogleSignIn';

/**
 * Customer registration, the right-hand side of the sliding auth card (AuthPage).
 * Customers can use DineAI as soon as the account is created.
 */
export default function RegisterForm({ onSwitch }) {
  const { register } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();

  const [form, setForm] = useState({ name: '', email: '', password: '', password_confirmation: '' });
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  // Set synchronously, so rapid clicks in the same frame can't create a second request.
  const submitting = useRef(false);

  const update = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

  async function handleSubmit(event) {
    event.preventDefault();
    if (submitting.current) return;

    // Quick feedback before the round trip. Laravel validates the same policy regardless.
    const { meetsPolicy } = evaluatePassword(form.password, form.email);
    const fieldProblems = validate(form, { name: [required('name'), maxLength(255, 'name')], email: [required('email address'), email()] });
    if (!meetsPolicy || form.password !== form.password_confirmation || Object.keys(fieldProblems).length > 0) {
      setErrors({
        ...fieldProblems,
        ...(!meetsPolicy && { password: 'Please choose a password that meets every requirement below.' }),
        ...(meetsPolicy && form.password !== form.password_confirmation && { password_confirmation: 'The passwords do not match.' }),
      });
      setFormError('');
      return;
    }

    submitting.current = true;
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
      submitting.current = false;
      setIsSubmitting(false);
    }
  }

  return (
    <>
      <AuthFormHeader title="Create your account" subtitle="Join DineAI to find food that fits you." />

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
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField
            label="Password"
            type="password"
            name="password"
            autoComplete="new-password"
            placeholder="12+ characters"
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
        <PasswordStrength password={form.password} email={form.email} compact />

        <Button type="submit" size="lg" block disabled={isSubmitting} className="auth-submit">
          {isSubmitting ? 'Creating account…' : 'Create customer account'}
        </Button>
      </form>

      <GoogleSignIn label="Sign up with Google" />

      <AuthSwitchPrompt prompt="Already have an account?" action="Log in" onSwitch={onSwitch}>
        Restaurant owner? Your account is set up by the DineAI administrator. Log in with the details you were given.
      </AuthSwitchPrompt>
    </>
  );
}
