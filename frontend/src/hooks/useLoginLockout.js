import { useCallback, useEffect, useRef, useState } from 'react';
import {
  fetchLockoutStatus,
  isLockoutStorageEvent,
  lockoutFromServer,
  looksLikeEmail,
  normalizeEmail,
  readLockouts,
  removeLockout,
  saveLockout,
} from '../lib/loginLockout';
import { useDebouncedValue } from './useDebouncedValue';

const TICK_MS = 200;
const STATUS_CHECK_DELAY_MS = 450;

/**
 * The lockout state of the email typed on the login page, for display only.
 *
 * - `lock(email, payload)` starts a countdown from the server's 429 response.
 * - When the typed email changes (or the page loads), Laravel is asked whether that email
 *   is locked, so the countdown is right after a refresh and in other browsers. The server
 *   answer always replaces what this browser remembered.
 * - Other tabs follow along through localStorage `storage` events.
 * - Only the typed email's lockout is shown; other emails get the normal form.
 *
 * @returns {{ lockout: null | { email: string, remainingMs: number, totalMs: number, endsAt: number }, lock: Function }}
 */
export function useLoginLockout(email, { onUnlock } = {}) {
  const key = normalizeEmail(email);
  const [lockouts, setLockouts] = useState(readLockouts);
  const [now, setNow] = useState(() => Date.now());
  const onUnlockRef = useRef(onUnlock);
  const keyRef = useRef(key);
  const lockoutsRef = useRef(lockouts);

  useEffect(() => {
    onUnlockRef.current = onUnlock;
    keyRef.current = key;
    lockoutsRef.current = lockouts;
  });

  const current = lockouts[key];

  const lock = useCallback((lockedEmail, payload) => {
    const lockout = lockoutFromServer(payload);
    saveLockout(lockedEmail, lockout);
    setLockouts((existing) => ({ ...existing, [normalizeEmail(lockedEmail)]: lockout }));
    setNow(Date.now());
  }, []);

  const forget = useCallback((lockedEmail) => {
    removeLockout(lockedEmail);
    setLockouts((existing) => {
      const { [normalizeEmail(lockedEmail)]: _removed, ...rest } = existing;
      return rest;
    });
  }, []);

  // Tick while the typed email is locked; release it when the time is up.
  useEffect(() => {
    if (!current) return undefined;

    const tick = () => {
      const time = Date.now();
      setNow(time);
      if (time >= current.endsAt) {
        forget(key);
        onUnlockRef.current?.(key);
      }
    };

    const first = setTimeout(tick, 0);
    const interval = setInterval(tick, TICK_MS);
    return () => {
      clearTimeout(first);
      clearInterval(interval);
    };
  }, [current, key, forget]);

  /** Replaces what this browser remembers with the server's answer for the email. */
  const verify = useCallback(
    (lockedEmail, signal) =>
      fetchLockoutStatus(lockedEmail, signal)
        .then((status) => (status.locked ? lock(lockedEmail, status) : forget(lockedEmail)))
        // Offline or throttled: keep what we know. The server still refuses locked sign-ins.
        .catch(() => {}),
    [lock, forget],
  );

  // Another tab locked or unlocked an email.
  useEffect(() => {
    const onStorage = (event) => {
      if (!isLockoutStorageEvent(event)) return;

      const watched = keyRef.current;
      const previous = lockoutsRef.current[watched];
      const next = readLockouts();
      const time = Date.now();

      if (previous && !next[watched]) {
        if (previous.endsAt <= time + 1000) {
          // It ran out in another tab first: tell this tab's user too.
          onUnlockRef.current?.(watched);
        } else {
          // Removed early (e.g. storage cleared): keep the countdown until the server answers.
          next[watched] = previous;
          verify(watched);
        }
      }

      setLockouts(next);
      setNow(time);
    };

    window.addEventListener('storage', onStorage);
    return () => window.removeEventListener('storage', onStorage);
  }, [verify]);

  // Ask the server about the typed email once typing pauses.
  const emailToCheck = useDebouncedValue(key, STATUS_CHECK_DELAY_MS);
  useEffect(() => {
    if (!looksLikeEmail(emailToCheck)) return undefined;

    const controller = new AbortController();
    verify(emailToCheck, controller.signal);
    return () => controller.abort();
  }, [emailToCheck, verify]);

  const isLocked = Boolean(current) && current.endsAt > now;

  return {
    lockout: isLocked ? { email: key, remainingMs: current.endsAt - now, totalMs: current.totalMs, endsAt: current.endsAt } : null,
    lock,
  };
}
