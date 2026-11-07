/*
 * Google Street View, loaded on demand.
 *
 * Street-level imagery only exists where Google (or a contributor) has captured it, so every
 * request first asks Google's StreetViewService whether a panorama exists near the point.
 * Nothing is shown when it doesn't. The Maps JavaScript API needs a browser key in
 * VITE_GOOGLE_MAPS_API_KEY (see .env.example); without one Street View is simply turned off.
 */

const API_KEY = import.meta.env.VITE_GOOGLE_MAPS_API_KEY?.trim() ?? '';
const READY_CALLBACK = '__dineaiGoogleMapsReady';
const LOOKUP_TIMEOUT_MS = 12000;

export const isStreetViewConfigured = API_KEY !== '';

export class StreetViewError extends Error {
  constructor(message, reason) {
    super(message);
    this.name = 'StreetViewError';
    this.reason = reason;
  }
}

/** Google calls window.gm_authFailure for a bad key, a missing API, disabled billing or a blocked referrer. */
let authFailed = false;
const authListeners = new Set();

function authError() {
  return new StreetViewError('Google rejected the Maps API key, so Street View is unavailable right now.', 'auth');
}

export function onGoogleMapsAuthFailure(listener) {
  authListeners.add(listener);
  return () => authListeners.delete(listener);
}

let loading = null;

function loadMapsApi() {
  if (!isStreetViewConfigured) return Promise.reject(new StreetViewError('Street View has not been set up for this site.', 'not-configured'));
  if (authFailed) return Promise.reject(authError());
  if (window.google?.maps?.importLibrary) return Promise.resolve(window.google.maps);

  loading ??= new Promise((resolve, reject) => {
    window.gm_authFailure = () => {
      authFailed = true;
      authListeners.forEach((listener) => listener());
    };
    window[READY_CALLBACK] = () => {
      delete window[READY_CALLBACK];
      resolve(window.google.maps);
    };

    const script = document.createElement('script');
    script.src = `https://maps.googleapis.com/maps/api/js?${new URLSearchParams({ key: API_KEY, v: 'weekly', loading: 'async', callback: READY_CALLBACK })}`;
    script.async = true;
    script.onerror = () => {
      script.remove();
      loading = null;
      reject(new StreetViewError('Couldn’t reach Google Maps. Check your connection and try again.', 'network'));
    };
    document.head.append(script);
  });

  return loading;
}

/** The Street View classes from the Maps JavaScript API. */
export async function loadStreetViewLibrary() {
  const maps = await loadMapsApi();
  return maps.importLibrary('streetView');
}

/** Compass bearing in degrees from `from` to `to`, so the panorama faces the chosen spot. */
function bearing(from, to) {
  const rad = Math.PI / 180;
  const dLng = (to.lng - from.lng) * rad;
  const y = Math.sin(dLng) * Math.cos(to.lat * rad);
  const x = Math.cos(from.lat * rad) * Math.sin(to.lat * rad) - Math.sin(from.lat * rad) * Math.cos(to.lat * rad) * Math.cos(dLng);
  return (Math.atan2(y, x) / rad + 360) % 360;
}

/**
 * The nearest outdoor panorama within `radius` metres of `target`, or `null` when Google has
 * no imagery there. Rejects with a StreetViewError if Street View can't be reached at all.
 */
export async function findPanorama(target, radius) {
  const { StreetViewService, StreetViewPreference, StreetViewSource } = await loadStreetViewLibrary();
  const service = new StreetViewService();

  return new Promise((resolve, reject) => {
    let settled = false;
    const finish = (callback) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      stopListening();
      callback();
    };
    const stopListening = onGoogleMapsAuthFailure(() => finish(() => reject(authError())));
    const timer = setTimeout(
      () => finish(() => reject(new StreetViewError('Street View took too long to respond. Please try again.', 'timeout'))),
      LOOKUP_TIMEOUT_MS,
    );

    service.getPanorama(
      {
        location: target,
        radius,
        preference: StreetViewPreference?.NEAREST ?? 'nearest',
        sources: [StreetViewSource?.OUTDOOR ?? 'outdoor'],
      },
      (data, status) =>
        finish(() => {
          if (status === 'OK' && data?.location?.pano) {
            const position = { lat: data.location.latLng.lat(), lng: data.location.latLng.lng() };
            resolve({
              pano: data.location.pano,
              position,
              heading: bearing(position, target),
              description: data.location.description || '',
              imageDate: data.imageDate || '',
            });
          } else if (status === 'ZERO_RESULTS') {
            resolve(null);
          } else {
            reject(new StreetViewError('Street View is unavailable right now. Please try again later.', 'service'));
          }
        }),
    );
  });
}
