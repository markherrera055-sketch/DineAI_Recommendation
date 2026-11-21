/*
 * DineAI service worker.
 *
 * `npm run build` turns this file into dist/sw.js (see pwa/vite-plugin.js), prefixed with
 * `self.__DINEAI_BUILD__ = { version, precache }` for that build. A new deployment therefore
 * always ships a different sw.js, the browser installs it, and the old caches are deleted.
 *
 * What it does, and deliberately does not do:
 *   - Pages (navigations): always from the network, so a deployment is picked up immediately.
 *     Only when the network fails does it show /offline.html. index.html is never cached.
 *   - /assets/*: build files with a content hash in their name (they never change), served
 *     from the cache once fetched. Icons, the manifest and offline.html are cached at install.
 *   - Everything else is NOT handled and goes to the network exactly as without a service
 *     worker: every non-GET request (POST/PUT/PATCH/DELETE), Laravel (/api, /sanctum, /up),
 *     uploaded photos (/storage), and other origins (map tiles, routing). So no API response,
 *     personal data, cookie, token or CSRF exchange is ever stored or replayed, and nothing
 *     is queued to be sent "later" while offline.
 */

const { version: VERSION, precache: PRECACHE } = self.__DINEAI_BUILD__;

const CACHE_PREFIX = 'dineai-';
const CACHE = `${CACHE_PREFIX}static-${VERSION}`;
const OFFLINE_PAGE = '/offline.html';

/** Paths that always belong to Laravel or to user uploads: never touched by this worker. */
const NEVER_HANDLE = /^\/(?:api|sanctum|storage)(?:\/|$)|^\/up\/?$|^\/index\.php/i;

self.addEventListener('install', (event) => {
  event.waitUntil(
    (async () => {
      const cache = await caches.open(CACHE);
      // cache: 'reload' skips the HTTP cache, so the files really belong to this deployment.
      await cache.addAll(PRECACHE.map((url) => new Request(url, { cache: 'reload' })));
      // Pages always come from the network, so the new worker can take over right away.
      await self.skipWaiting();
    })(),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      const names = await caches.keys();
      await Promise.all(names.filter((name) => name.startsWith(CACHE_PREFIX) && name !== CACHE).map((name) => caches.delete(name)));
      // Starts the page request while the worker boots, so pages aren't slower with it.
      if (self.registration.navigationPreload) await self.registration.navigationPreload.enable();
      await self.clients.claim();
    })(),
  );
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin || NEVER_HANDLE.test(url.pathname)) return;

  if (request.mode === 'navigate') {
    event.respondWith(networkFirstPage(event));
  } else if (url.pathname.startsWith('/assets/') || PRECACHE.includes(url.pathname)) {
    event.respondWith(cacheFirst(event, url));
  }
});

/** Lets the app (and tests) ask which build this worker belongs to. */
self.addEventListener('message', (event) => {
  if (event.data?.type === 'DINEAI_VERSION') event.ports[0]?.postMessage({ version: VERSION });
});

async function networkFirstPage(event) {
  try {
    const preloaded = await event.preloadResponse;
    if (preloaded) return preloaded;
    return await fetch(event.request);
  } catch {
    // Only a network failure gets here; server responses (404, 500, ...) are returned as they are.
    return (await caches.match(OFFLINE_PAGE, { cacheName: CACHE })) ?? Response.error();
  }
}

async function cacheFirst(event, url) {
  const { request } = event;
  // caches.match (unlike caches.open) never creates a cache, so a worker that a newer
  // deployment has replaced can't bring back the cache the new worker just deleted.
  const cached = await caches.match(request, { cacheName: CACHE, ignoreVary: true });
  if (cached) return cached;

  const response = await fetch(request);
  // Only complete, same-origin build files: never errors, partial or opaque responses.
  if (response.ok && response.status === 200 && response.type === 'basic' && url.pathname.startsWith('/assets/')) {
    event.waitUntil(storeIfCurrent(request, response.clone()));
  }
  return response;
}

/** Adds a file to this build's cache, unless a newer worker has already removed that cache. */
async function storeIfCurrent(request, response) {
  if (!(await caches.has(CACHE))) return;
  await (await caches.open(CACHE)).put(request, response);
}
