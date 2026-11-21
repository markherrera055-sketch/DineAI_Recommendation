import { useSyncExternalStore } from 'react';
import { getState, subscribe } from '../lib/pwa';

/** Install mode, connection and update state of the installable app (see lib/pwa.js). */
export default function usePwa() {
  return useSyncExternalStore(subscribe, getState, getState);
}
