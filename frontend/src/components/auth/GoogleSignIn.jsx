import { useEffect, useState } from 'react';
import { useLocation } from 'react-router';
import { API_BASE_URL } from '../../lib/api';
import { cachedGet } from '../../lib/requestCache';
import { Alert } from '../ui/FormField';

/** Why the Google sign-in came back to the login page (?oauth_error=… from Laravel). */
const OAUTH_ERRORS = {
  unavailable: 'Google sign-in isn’t available right now. Please log in with your email and password.',
  cancelled: 'Google sign-in was cancelled.',
  failed: 'Google sign-in didn’t complete. Please try again.',
  unverified: 'Your Google account’s email address isn’t verified, so it can’t be used for DineAI.',
  admin_password_required: 'Administrator accounts must log in with their email and password.',
  inactive: 'This account is inactive. Please contact a DineAI administrator.',
  linked_elsewhere: 'This DineAI account is already linked to a different Google account.',
};

/** The Google "G" mark. */
function GoogleMark() {
  return (
    <svg viewBox="0 0 48 48" width="18" height="18" aria-hidden="true">
      <path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.4-.4-3.5z" />
      <path fill="#FF3D00" d="M6.3 14.7l6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z" />
      <path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-7.9l-6.5 5C9.5 39.6 16.2 44 24 44z" />
      <path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.4-.4-3.5z" />
    </svg>
  );
}

/**
 * "Continue with Google", shown only when the server has Google sign-in configured
 * (GET /api/auth/providers). It is a full-page link: Laravel sends the browser to Google
 * and back, then the app opens signed in. With `showError`, a failed attempt's reason
 * (?oauth_error=…) is displayed.
 */
export default function GoogleSignIn({ label = 'Continue with Google', showError = false }) {
  const { search } = useLocation();
  const [provider, setProvider] = useState(null);
  const errorCode = showError ? new URLSearchParams(search).get('oauth_error') : null;
  const errorMessage = errorCode ? (OAUTH_ERRORS[errorCode] ?? OAUTH_ERRORS.failed) : '';

  useEffect(() => {
    let active = true;
    cachedGet('/api/auth/providers')
      .then((data) => active && setProvider(data?.google ?? null))
      .catch(() => active && setProvider(null));
    return () => {
      active = false;
    };
  }, []);

  return (
    <>
      {errorMessage && (
        <div className="mt-5">
          <Alert>{errorMessage}</Alert>
        </div>
      )}
      {provider?.enabled && provider.url && (
        <div className="mt-5">
          <div className="flex items-center gap-3 text-[12px] font-medium tracking-wide text-muted uppercase">
            <span className="h-px flex-1 bg-line" aria-hidden="true" />
            or
            <span className="h-px flex-1 bg-line" aria-hidden="true" />
          </div>
          <a
            href={`${API_BASE_URL}${provider.url}`}
            className="mt-4 inline-flex h-12 w-full items-center justify-center gap-2.5 rounded-lg border border-line bg-white text-[15px] font-semibold text-ink transition-colors hover:bg-canvas focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-forest"
          >
            <GoogleMark />
            {label}
          </a>
        </div>
      )}
    </>
  );
}
