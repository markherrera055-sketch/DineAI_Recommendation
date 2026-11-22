import { useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { useLoginLockout } from '../../hooks/useLoginLockout';
import { describeApiError } from '../../lib/api';
import { latestLockedEmail, normalizeEmail } from '../../lib/loginLockout';
import { canAccessPath, homePathForUser, isApproved, needsPersonalization } from '../../lib/roles';
import Button from '../ui/Button';
import { Alert, TextField } from '../ui/FormField';
import { email, required, validate } from '../../lib/validation';
import { AuthFormHeader, AuthSwitchPrompt } from './AuthFormParts';
import GoogleSignIn from './GoogleSignIn';
import LockoutCard from './LockoutCard';

/**
 * Sign-in, the left-hand side of the sliding auth card (AuthPage). Wrong passwords are
 * limited per email by Laravel; LockoutCard shows the countdown when an email is locked.
 */
export default function LoginForm({ onSwitch }) {
  const { login } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();
  const location = useLocation();
  const emailInput = useRef(null);
  // Set synchronously, so rapid clicks in the same frame can't send a second request
  // (each extra request would use up one of the email's three attempts).
  const submitting = useRef(false);

  // After a refresh, refill the email that was locked so its countdown continues.
  const [form, setForm] = useState(() => ({ email: latestLockedEmail(), password: '', remember: false }));
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [attemptsLeft, setAttemptsLeft] = useState(null);
  const [isSubmitting, setIsSubmitting] = useState(false);

  const { lockout, lock } = useLoginLockout(form.email, {
    onUnlock: () => notify('The lock has ended. You can try logging in again.', 'success'),
  });

  const update = (field) => (event) => {
    const value = event.target.type === 'checkbox' ? event.target.checked : event.target.value;
    setForm((current) => ({ ...current, [field]: value }));
    // The attempts warning belongs to the email it was shown for.
    if (field === 'email' && normalizeEmail(value) !== normalizeEmail(form.email)) {
      setAttemptsLeft(null);
      setErrors({});
      setFormError('');
    }
  };

  function switchEmail() {
    setForm((current) => ({ ...current, email: '', password: '' }));
    setErrors({});
    setFormError('');
    setAttemptsLeft(null);
    emailInput.current?.focus();
  }

  async function handleSubmit(event) {
    event.preventDefault();
    if (lockout || submitting.current) return;

    // Blank or malformed fields are caught here, so they never use up one of the email's attempts.
    const problems = validate(form, { email: [required('email address'), email()], password: [required('password')] });
    if (Object.keys(problems).length > 0) {
      setErrors(problems);
      setFormError('');
      return;
    }

    submitting.current = true;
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
      const { status, data } = error?.response ?? {};

      if (status === 429 && data?.locked) {
        // Laravel locked this email: show the countdown from its remaining time.
        lock(form.email, data);
        setForm((current) => ({ ...current, password: '' }));
        setAttemptsLeft(null);
      } else {
        const { message, fieldErrors } = describeApiError(error);
        setErrors(fieldErrors);
        setFormError(fieldErrors.email && Object.keys(fieldErrors).length === 1 ? '' : message);
        setAttemptsLeft(Number.isInteger(data?.attempts_remaining) ? data.attempts_remaining : null);
      }
      submitting.current = false;
      setIsSubmitting(false);
    }
  }

  return (
    <>
      <AuthFormHeader title="Welcome back" subtitle="Log in to continue to DineAI." />

      <form onSubmit={handleSubmit} noValidate className="mt-6 space-y-4">
        {formError && <Alert>{formError}</Alert>}

        <TextField
          ref={emailInput}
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

        {lockout ? (
          <LockoutCard {...lockout} onUseDifferentEmail={switchEmail} />
        ) : (
          <>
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

            {attemptsLeft !== null && attemptsLeft > 0 && (
              <p role="status" className="-mt-2 flex items-start gap-2 rounded-lg border border-tangerine/40 bg-[#fff6ef] px-3.5 py-2.5 text-[13px] text-[#8a3f0f]">
                <span aria-hidden="true" className="mt-px font-bold">!</span>
                <span>
                  {attemptsLeft === 1 ? '1 attempt' : `${attemptsLeft} attempts`} left. After that, this email is locked for 2 minutes.
                </span>
              </p>
            )}

            <label className="flex items-center gap-2.5 text-sm text-muted">
              <input type="checkbox" checked={form.remember} onChange={update('remember')} className="size-4 accent-forest" />
              Keep me logged in on this device
            </label>

            <Button type="submit" size="lg" block disabled={isSubmitting} className="auth-submit">
              {isSubmitting ? 'Logging in…' : 'Log in'}
            </Button>
          </>
        )}
      </form>

      <GoogleSignIn showError />

      <AuthSwitchPrompt prompt="New to DineAI?" action="Create an account" onSwitch={onSwitch} />
    </>
  );
}
