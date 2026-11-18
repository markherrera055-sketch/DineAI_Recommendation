import api from './api';

/**
 * Shared GET layer for the Laravel API.
 *
 * - Identical GETs that are in flight at the same time share one network request
 *   (React StrictMode mounts effects twice in development, and several components often
 *   ask for the same list, e.g. food categories).
 * - URLs listed in CACHE_TTL are reused for a few minutes. Only small, rarely changing
 *   lists are cached, and every place that changes them calls `invalidateCache()`.
 * - The cache lives in this tab's memory only and is cleared whenever the signed-in user
 *   changes (see AuthContext), so one account never sees another account's data.
 */

/** Milliseconds a response may be reused, by exact path (query strings are not cached). */
const CACHE_TTL = {
  '/api/food-categories': 5 * 60 * 1000,
  '/api/user/preferences': 5 * 60 * 1000,
};

const inFlight = new Map();
const cache = new Map();
let generation = 0;

/**
 * GET `url` and resolve with the response body.
 *
 * @param {string} url path plus query string
 * @param {{ force?: boolean }} options `force` skips the cache and any shared request (used by reload buttons)
 */
export function cachedGet(url, { force = false } = {}) {
  const ttl = CACHE_TTL[url] ?? 0;

  if (!force) {
    const hit = cache.get(url);
    if (hit && hit.expires > Date.now()) return Promise.resolve(hit.data);

    const pending = inFlight.get(url);
    if (pending) return pending;
  }

  const startedIn = generation;
  const request = api
    .get(url)
    .then(({ data }) => {
      // Don't keep a response that arrived after the user changed.
      if (ttl > 0 && startedIn === generation) cache.set(url, { data, expires: Date.now() + ttl });
      return data;
    })
    .finally(() => {
      if (inFlight.get(url) === request) inFlight.delete(url);
    });

  inFlight.set(url, request);
  return request;
}

/** Forget cached responses whose URL starts with `prefix` (e.g. after saving them). */
export function invalidateCache(prefix) {
  [...cache.keys()].filter((url) => url.startsWith(prefix)).forEach((url) => cache.delete(url));
  [...inFlight.keys()].filter((url) => url.startsWith(prefix)).forEach((url) => inFlight.delete(url));
}

/** Forget everything, e.g. when someone signs in or out. */
export function clearCache() {
  generation += 1;
  cache.clear();
  inFlight.clear();
}
