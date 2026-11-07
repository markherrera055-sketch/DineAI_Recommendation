import { useCallback, useEffect, useRef, useState } from 'react';
import { isValidCoordinate, straightLineDistanceMeters } from '../lib/geo';

const WATCH_OPTIONS = { enableHighAccuracy: true, timeout: 20000, maximumAge: 10000 };
/** A manual refresh always asks the device for a brand-new fix. */
const REFRESH_OPTIONS = { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 };

/** Ignore position updates smaller than this so tiny GPS jitter doesn't redraw the map. */
const MIN_MOVE_M = 5;

export const LOCATION_MESSAGES = {
  unsupported: 'Your browser can’t share its location, so distances can’t be calculated.',
  insecure: 'Location sharing only works over a secure connection (HTTPS or localhost). Open DineAI over HTTPS to use your current location.',
  denied: 'Location access is blocked. Allow location for this site in your browser’s settings, then try again.',
  unavailable: 'Your device couldn’t determine its location. Check that location services (GPS) are turned on, then try again.',
  timeout: 'Finding your location took too long. Check that GPS is on or move somewhere with a clearer signal, then try again.',
  invalid: 'Your device reported an invalid location. Please try again.',
};

const REFRESH_FAILED_MESSAGE = 'Couldn’t get a fresh location fix, so the last known position is still shown. Try again in a moment.';

const ERROR_KINDS = { 1: 'denied', 2: 'unavailable', 3: 'timeout' };

function initialStatus() {
  if (typeof navigator === 'undefined' || !('geolocation' in navigator)) return 'unsupported';
  if (typeof window !== 'undefined' && window.isSecureContext === false) return 'insecure';
  return 'idle';
}

/**
 * The customer's live GPS position, only after they ask for it.
 *
 * Nothing is requested until `locate()` is called (normally from a "Use My Current Location"
 * button), so the browser's permission prompt only appears on purpose. Once allowed, the
 * position keeps updating as the device moves until `stop()` is called or the page unmounts.
 * The position isn't sent to DineAI's server; the Explore Map only shares it with the road
 * routing service (see `lib/routing.js`) to calculate routes.
 *
 * `refresh()` asks for a brand-new fix while keeping the current position on screen until it
 * arrives; `refreshCount` goes up after each successful refresh so routes can be recalculated.
 *
 * `status`: idle | locating | ready | error | unsupported | insecure.
 * `position`: `{ latitude, longitude, accuracy, timestamp }` or null.
 * `permission`: the browser's current permission state when it can tell us (granted | denied | prompt), else null.
 */
export default function useGeolocation() {
  const [state, setState] = useState(() => {
    const status = initialStatus();
    return { status, position: null, errorKind: status === 'unsupported' || status === 'insecure' ? status : null };
  });
  const [permission, setPermission] = useState(null);
  const [refreshState, setRefreshState] = useState({ refreshing: false, failed: false, count: 0 });
  const watchIdRef = useRef(null);
  const positionRef = useRef(null);

  const clearWatch = useCallback(() => {
    if (watchIdRef.current !== null) {
      navigator.geolocation.clearWatch(watchIdRef.current);
      watchIdRef.current = null;
    }
  }, []);

  const fail = useCallback(
    (errorKind) => {
      clearWatch();
      positionRef.current = null;
      setState({ status: 'error', position: null, errorKind });
    },
    [clearWatch],
  );

  const locate = useCallback(() => {
    const status = initialStatus();
    if (status !== 'idle') {
      setState({ status, position: null, errorKind: status });
      return;
    }

    clearWatch();
    positionRef.current = null;
    setState({ status: 'locating', position: null, errorKind: null });
    setRefreshState((current) => ({ ...current, refreshing: false, failed: false }));

    watchIdRef.current = navigator.geolocation.watchPosition(
      ({ coords, timestamp }) => {
        const next = { latitude: coords.latitude, longitude: coords.longitude, accuracy: coords.accuracy, timestamp };
        if (!isValidCoordinate(next)) {
          if (!positionRef.current) fail('invalid');
          return;
        }

        const previous = positionRef.current;
        const moved = previous ? straightLineDistanceMeters(previous, next) : Infinity;
        const accuracyChanged = previous ? Math.abs(previous.accuracy - next.accuracy) > Math.max(5, previous.accuracy * 0.25) : true;
        if (moved < MIN_MOVE_M && !accuracyChanged) return;

        positionRef.current = next;
        setState({ status: 'ready', position: next, errorKind: null });
      },
      (error) => {
        const errorKind = ERROR_KINDS[error.code] ?? 'unavailable';
        // A dropped GPS fix after a good one keeps the last known position; a denial always stops.
        if (errorKind !== 'denied' && positionRef.current) return;
        fail(errorKind);
      },
      WATCH_OPTIONS,
    );
  }, [clearWatch, fail]);

  const refresh = useCallback(() => {
    // Without a position (or after stopping) a refresh is simply a new request.
    if (!positionRef.current || watchIdRef.current === null) {
      locate();
      return;
    }

    setRefreshState((current) => ({ ...current, refreshing: true, failed: false }));
    navigator.geolocation.getCurrentPosition(
      ({ coords, timestamp }) => {
        // Stopped while the fix was on its way: don't bring the position back.
        if (watchIdRef.current === null) return setRefreshState((current) => ({ ...current, refreshing: false }));
        const next = { latitude: coords.latitude, longitude: coords.longitude, accuracy: coords.accuracy, timestamp };
        if (!isValidCoordinate(next)) return setRefreshState((current) => ({ ...current, refreshing: false, failed: true }));

        positionRef.current = next;
        setState({ status: 'ready', position: next, errorKind: null });
        setRefreshState((current) => ({ refreshing: false, failed: false, count: current.count + 1 }));
      },
      (error) => {
        if (ERROR_KINDS[error.code] === 'denied') {
          setRefreshState((current) => ({ ...current, refreshing: false, failed: false }));
          fail('denied');
          return;
        }
        setRefreshState((current) => ({ ...current, refreshing: false, failed: true }));
      },
      REFRESH_OPTIONS,
    );
  }, [locate, fail]);

  const stop = useCallback(() => {
    clearWatch();
    positionRef.current = null;
    setRefreshState((current) => ({ ...current, refreshing: false, failed: false }));
    const status = initialStatus();
    setState({ status, position: null, errorKind: status === 'idle' ? null : status });
  }, [clearWatch]);

  // Track the permission state (where supported) so a blocked permission can be explained up front.
  useEffect(() => {
    if (!navigator.permissions?.query) return undefined;
    let permissionStatus = null;
    let active = true;
    const sync = () => {
      if (!active || !permissionStatus) return;
      setPermission(permissionStatus.state);
      if (permissionStatus.state === 'denied' && watchIdRef.current !== null) fail('denied');
    };

    navigator.permissions
      .query({ name: 'geolocation' })
      .then((result) => {
        permissionStatus = result;
        sync();
        result.addEventListener('change', sync);
      })
      .catch(() => {});

    return () => {
      active = false;
      permissionStatus?.removeEventListener('change', sync);
    };
  }, [fail]);

  useEffect(() => clearWatch, [clearWatch]);

  return {
    ...state,
    message: state.errorKind ? LOCATION_MESSAGES[state.errorKind] : null,
    permission,
    refreshing: refreshState.refreshing,
    refreshCount: refreshState.count,
    refreshMessage: refreshState.failed && state.position ? REFRESH_FAILED_MESSAGE : null,
    locate,
    refresh,
    stop,
  };
}
