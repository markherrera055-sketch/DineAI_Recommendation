import api, { fetchCsrfCookie } from './api';

/**
 * Login lockout bookkeeping for the login page.
 *
 * Laravel decides whether an email is locked (App\Services\LoginThrottle) and returns the
 * seconds left. The browser only remembers when each lockout ends so the countdown can
 * resume after a refresh and stay in step across tabs (localStorage `storage` events).
 * Clearing this storage changes nothing: the next attempt is refused by the server, which
 * sends the real remaining time again.
 */

const STORAGE_KEY = 'dineai.loginLockouts';

/** Mirrors LoginThrottle::normalizeEmail(): trimmed and lowercase. */
export const normalizeEmail = (email) => (email ?? '').trim().toLowerCase();

export const looksLikeEmail = (email) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);

/**
 * Converts the server's lockout payload to absolute times on this device's clock.
 * Using the time left (`retry_after_ms`) rather than `locked_until` keeps the countdown correct
 * even when the device clock is wrong.
 *
 * @returns {{ endsAt: number, totalMs: number, lockedAt: number }}
 */
export function lockoutFromServer({ retry_after: retryAfter, retry_after_ms: retryAfterMs, lockout_seconds: lockoutSeconds }) {
  const now = Date.now();
  const remainingMs = Number.isFinite(retryAfterMs) ? retryAfterMs : (retryAfter ?? 0) * 1000;
  return { endsAt: now + Math.max(0, remainingMs), totalMs: (lockoutSeconds || 120) * 1000, lockedAt: now };
}

function readStored() {
  try {
    const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}');
    return stored && typeof stored === 'object' ? stored : {};
  } catch {
    return {};
  }
}

/** @returns {Record<string, { endsAt: number, totalMs: number, lockedAt: number }>} unexpired lockouts by email */
export function readLockouts() {
  const now = Date.now();
  return Object.fromEntries(
    Object.entries(readStored()).filter(([, lockout]) => Number.isFinite(lockout?.endsAt) && lockout.endsAt > now && Number.isFinite(lockout.totalMs)),
  );
}

function writeLockouts(lockouts) {
  try {
    if (Object.keys(lockouts).length === 0) localStorage.removeItem(STORAGE_KEY);
    else localStorage.setItem(STORAGE_KEY, JSON.stringify(lockouts));
  } catch {
    // Storage unavailable (private mode, blocked): the countdown still works for this page.
  }
}

export function saveLockout(email, lockout) {
  writeLockouts({ ...readLockouts(), [normalizeEmail(email)]: lockout });
}

/**
 * Forgets an email's lockout. Checks the raw storage, not readLockouts(): at the moment a
 * lockout ends it is already filtered out there, yet the write must still happen so other
 * tabs get the `storage` event and unlock too.
 */
export function removeLockout(email) {
  const key = normalizeEmail(email);
  if (!(key in readStored())) return;
  const { [key]: _removed, ...rest } = readLockouts();
  writeLockouts(rest);
}

/** The most recently locked email that is still locked, to refill the form after a refresh. */
export function latestLockedEmail() {
  const entries = Object.entries(readLockouts());
  if (entries.length === 0) return '';
  return entries.sort(([, a], [, b]) => b.lockedAt - a.lockedAt)[0][0];
}

export function isLockoutStorageEvent(event) {
  return event.key === STORAGE_KEY || event.key === null;
}

/** Asks Laravel whether the email is locked right now: `{ locked, retry_after, retry_after_ms, lockout_seconds }`. */
export async function fetchLockoutStatus(email, signal) {
  // A POST needs the CSRF cookie, which a brand-new browser may not have yet.
  if (!document.cookie.split('; ').some((cookie) => cookie.startsWith('XSRF-TOKEN='))) await fetchCsrfCookie();
  const { data } = await api.post('/api/login/lockout', { email: normalizeEmail(email) }, { signal });
  return data;
}
