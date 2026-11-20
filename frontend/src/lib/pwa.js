/**
 * Installable-app (PWA) support: service worker registration, the install prompt, and
 * connection/update state, shared with React through useSyncExternalStore (see hooks/usePwa.js).
 *
 * Imported once from main.jsx before React renders, because browsers can fire
 * `beforeinstallprompt` as soon as the page loads.
 */

const UPDATE_CHECK_INTERVAL_MS = 30 * 60 * 1000;

const hasWindow = typeof window !== 'undefined';
const listeners = new Set();

let deferredPrompt = null;
let updateReady = false;
let state = computeState();

function isStandalone() {
  if (!hasWindow) return false;
  return (
    window.matchMedia('(display-mode: standalone)').matches ||
    window.matchMedia('(display-mode: fullscreen)').matches ||
    window.navigator.standalone === true
  );
}

/** iPhone and iPad (iPadOS reports itself as a Mac with a touch screen). */
function isIos() {
  if (!hasWindow) return false;
  const { userAgent, platform, maxTouchPoints } = window.navigator;
  return /iPad|iPhone|iPod/.test(userAgent) || (platform === 'MacIntel' && maxTouchPoints > 1);
}

/**
 * installMode:
 *   'installed'   running as the installed app: no install UI at all
 *   'prompt'      the browser can show its own install dialog (Android/desktop Chrome, Edge, ...)
 *   'ios'         iPhone/iPad: installing is manual (Share -> Add to Home Screen), so show steps
 *   'unavailable' this browser can't install DineAI (or it is already installed there)
 */
function computeState() {
  const installed = isStandalone();
  let installMode = 'unavailable';
  if (installed) installMode = 'installed';
  else if (deferredPrompt) installMode = 'prompt';
  else if (isIos()) installMode = 'ios';

  return {
    installMode,
    online: hasWindow ? window.navigator.onLine !== false : true,
    updateReady,
  };
}

function emit() {
  state = computeState();
  listeners.forEach((listener) => listener());
}

export function subscribe(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export function getState() {
  return state;
}

/**
 * Opens the browser's install dialog. Resolves to 'accepted', 'dismissed' or 'unavailable'.
 * A prompt can only be used once; the browser offers a new one later if the user declines.
 */
export async function promptInstall() {
  const prompt = deferredPrompt;
  if (!prompt) return 'unavailable';
  deferredPrompt = null;
  emit();
  await prompt.prompt();
  const { outcome } = await prompt.userChoice;
  return outcome;
}

export function dismissUpdate() {
  updateReady = false;
  emit();
}

if (hasWindow) {
  // No preventDefault(): the browser's own install hints stay available too. Keeping the event
  // lets the "Install app" buttons open the same dialog.
  window.addEventListener('beforeinstallprompt', (event) => {
    deferredPrompt = event;
    emit();
  });
  window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    emit();
  });
  window.matchMedia('(display-mode: standalone)').addEventListener?.('change', emit);
  window.addEventListener('online', emit);
  window.addEventListener('offline', emit);
}

/**
 * Registers /sw.js in production builds. The dev server never uses a service worker (Vite
 * serves source files that change on every save); one left over from a local production
 * preview on the same address is removed.
 */
export function registerServiceWorker() {
  if (!hasWindow || !('serviceWorker' in navigator)) return;

  if (!import.meta.env.PROD) {
    navigator.serviceWorker
      .getRegistrations()
      .then((registrations) => registrations.forEach((registration) => registration.unregister()))
      .catch(() => {});
    return;
  }

  // A page that is already controlled gets a new worker only when a new version was deployed
  // (sw.js activates immediately). The open page still runs the previous code until reloaded.
  // The very first worker taking control of the page is not an update.
  let controlled = Boolean(navigator.serviceWorker.controller);
  navigator.serviceWorker.addEventListener('controllerchange', () => {
    if (controlled) {
      updateReady = true;
      emit();
    }
    controlled = true;
  });

  const register = async () => {
    try {
      // updateViaCache 'none': the browser always asks the server for a fresh sw.js.
      const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' });

      // An installed app can stay open for days without loading a page, so also look for a new
      // version whenever it comes back to the foreground (at most every 30 minutes).
      let lastCheck = Date.now();
      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible' || Date.now() - lastCheck < UPDATE_CHECK_INTERVAL_MS) return;
        lastCheck = Date.now();
        registration.update().catch(() => {});
      });
    } catch (error) {
      // The site keeps working without a service worker (no offline page or app caching).
      console.warn('DineAI: the service worker could not be registered.', error);
    }
  };

  if (document.readyState === 'complete') register();
  else window.addEventListener('load', register, { once: true });
}
