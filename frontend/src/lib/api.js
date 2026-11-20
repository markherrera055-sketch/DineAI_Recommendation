import axios from 'axios';

/**
 * Where the Laravel API is. When VITE_API_BASE_URL isn't set, development uses the same
 * origin (Vite proxies /api, /sanctum and /storage to Laravel; see vite.config.js), which
 * avoids a CORS preflight before every call.
 *
 * Production builds never guess: `vite build` stops unless VITE_API_BASE_URL is a valid
 * HTTPS address (see checkBuildEnvironment in vite.config.js and .env.production.example).
 */
export const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL ?? '').trim().replace(/\/+$/, '');

/**
 * Axios instance for the Laravel API.
 *
 * Authentication uses Laravel Sanctum's SPA (cookie + session) mode:
 * - `withCredentials` sends the session cookie cross-origin.
 * - `withXSRFToken` copies the XSRF-TOKEN cookie into the X-XSRF-TOKEN header.
 */
const api = axios.create({
  baseURL: API_BASE_URL,
  withCredentials: true,
  withXSRFToken: true,
  headers: {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
});

/** Fetches a fresh CSRF cookie. Required before login/register. */
export function fetchCsrfCookie() {
  return api.get('/sanctum/csrf-cookie');
}

/**
 * Turns an Axios error into something forms can display.
 *
 * @returns {{ message: string, fieldErrors: Record<string, string> }}
 */
export function describeApiError(error) {
  const response = error?.response;

  if (!response) {
    // The request never reached DineAI, so nothing was saved. Never word this as a success.
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      return { message: 'You’re offline, so this wasn’t sent. Reconnect to the internet and try again.', fieldErrors: {} };
    }
    return {
      message: `Can't reach the DineAI server${API_BASE_URL ? ` at ${API_BASE_URL}` : ''}. Make sure the Laravel backend is running.`,
      fieldErrors: {},
    };
  }

  const fieldErrors = Object.fromEntries(
    Object.entries(response.data?.errors ?? {}).map(([field, messages]) => [field, messages[0]]),
  );

  const messagesByStatus = {
    419: 'Your session expired. Please try again.',
    429: 'Too many attempts. Please wait a minute and try again.',
  };

  const message =
    messagesByStatus[response.status] ??
    (response.status === 422 ? 'Please fix the highlighted fields.' : response.data?.message) ??
    'Something went wrong. Please try again.';

  return { message, fieldErrors };
}

export default api;
