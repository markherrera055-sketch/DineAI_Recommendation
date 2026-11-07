import { useCallback, useRef, useState } from 'react';
import { findPanorama, StreetViewError } from '../lib/streetView';

/**
 * Street View lookups for a map.
 *
 * `state.status` is one of:
 * - `idle`        nothing requested
 * - `loading`     asking Google whether imagery exists near `state.target`
 * - `ready`       `state.panorama` holds the panorama to show
 * - `unavailable` Google has no imagery near `state.target`
 * - `error`       Street View couldn't be reached; `state.message` says why
 *
 * Only the latest request counts, so a slow answer for an earlier click is ignored.
 */
export default function useStreetView() {
  const [state, setState] = useState({ status: 'idle' });
  const requestRef = useRef(0);

  const open = useCallback(async (target) => {
    const request = ++requestRef.current;
    setState({ status: 'loading', target });

    try {
      const panorama = await findPanorama({ lat: target.lat, lng: target.lng }, target.radius);
      if (request !== requestRef.current) return;
      setState(panorama ? { status: 'ready', target, panorama } : { status: 'unavailable', target });
    } catch (error) {
      if (request !== requestRef.current) return;
      const message = error instanceof StreetViewError ? error.message : 'Street View is unavailable right now. Please try again later.';
      setState({ status: 'error', target, message, reason: error?.reason });
    }
  }, []);

  const close = useCallback(() => {
    requestRef.current += 1;
    setState({ status: 'idle' });
  }, []);

  return { state, open, close };
}
