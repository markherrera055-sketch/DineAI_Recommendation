import process from 'node:process';
import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import dineaiPwa from './pwa/vite-plugin.js';

// The dev server must run on the origin listed in the backend's FRONTEND_URL
// and SANCTUM_STATEFUL_DOMAINS (http://localhost:5173) for cookie auth to work.
//
// In development the browser calls the API on this same origin (VITE_API_BASE_URL empty)
// and Vite forwards /api, /sanctum and /storage to Laravel. Same-origin requests need no
// CORS preflight, and the proxy connects to 127.0.0.1 directly: `php artisan serve`
// listens on IPv4 only, so a browser connecting to "localhost" tries IPv6 (::1) first and
// waits for it to fail on every request.
//
// A second dev server (e.g. `vite --port 5174` for testing) gets its own dependency cache.
// Sharing node_modules/.vite lets one server re-bundle React while the other is running,
// and the running one then serves react-leaflet linked to a stale second copy of React,
// which crashes the Explore Map ("Invalid hook call").
function cliPort() {
  const args = process.argv;
  const index = args.findIndex((arg) => arg === '--port' || arg.startsWith('--port='));
  if (index === -1) return null;
  return args[index].includes('=') ? args[index].split('=')[1] : args[index + 1];
}

// Vite serves its pre-bundled packages (node_modules/.vite/deps/*?v=<hash>) as "immutable"
// for a year, but a restart can re-bundle them under the SAME ?v= hash. A browser then keeps
// old copies that import chunks which no longer exist, and the whole app renders a blank
// page ("Invalid hook call", react-*.js 404). Development only: make the browser revalidate
// them instead (unchanged files come back as a cheap 304 via their ETag).
function revalidateOptimizedDeps() {
  return {
    name: 'dineai:revalidate-optimized-deps',
    apply: 'serve',
    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        if (req.url?.includes('/node_modules/.vite')) {
          const setHeader = res.setHeader.bind(res);
          res.setHeader = (name, value) =>
            setHeader(name, String(name).toLowerCase() === 'cache-control' ? 'no-cache' : value);
        }
        next();
      });
    },
  };
}

const PUBLIC_OSRM_HOST = 'router.project-osrm.org';

/** Hosts that only exist on a developer's machine (Laragon serves *.test sites). */
function isLocalHost(hostname) {
  return ['localhost', '127.0.0.1', '0.0.0.0', '[::1]'].includes(hostname) || hostname.endsWith('.localhost') || hostname.endsWith('.test');
}

/**
 * Checks an absolute service address. Returns a problem description, or null when it's fine.
 * `strict` (production mode) also refuses local hosts and plain HTTP: the session cookie is
 * HTTPS-only in production and browsers block HTTP calls from an HTTPS page anyway.
 */
function urlProblem(name, value, strict) {
  let url;
  try {
    url = new URL(value);
  } catch {
    return { fatal: true, message: `${name} "${value}" is not a valid absolute URL (expected e.g. https://dineai.site).` };
  }
  if (!['http:', 'https:'].includes(url.protocol)) return { fatal: true, message: `${name} must start with https:// (got "${value}").` };
  if (url.search || url.hash) return { fatal: true, message: `${name} must not contain a query string or #fragment (got "${value}").` };
  if (/your-domain/i.test(url.hostname)) return { fatal: true, message: `${name} still contains the YOUR-DOMAIN placeholder. Put the real address in .env.production.` };
  if (isLocalHost(url.hostname)) return { fatal: strict, message: `${name} points at a local address (${url.host}), which visitors' browsers can't reach.` };
  if (url.protocol === 'http:') return { fatal: strict, message: `${name} uses plain HTTP (${url.host}). Production must use HTTPS.` };
  return null;
}

/**
 * Production builds must know where the API is. The address is compiled into the bundle, so
 * a missing or wrong value would ship an app that can't sign anyone in. `vite build` (mode
 * "production") stops on any problem; other modes, e.g. `vite build --mode staging` for a
 * local test build, only warn about local or HTTP addresses.
 */
function checkBuildEnvironment(mode, env) {
  const strict = mode === 'production';
  const problems = [];

  const apiBaseUrl = (env.VITE_API_BASE_URL ?? '').trim();
  if (apiBaseUrl === '') {
    problems.push({
      fatal: true,
      message: 'VITE_API_BASE_URL is not set. Copy frontend/.env.production.example to frontend/.env.production (it holds the site origin, e.g. https://dineai.site).',
    });
  } else {
    const problem = urlProblem('VITE_API_BASE_URL', apiBaseUrl, strict);
    if (problem) problems.push(problem);
    // Every request path in src/lib already starts with /api/... or /sanctum/..., so the base
    // must be an origin only. "https://dineai.site/api" would call /api/api/... in production.
    else if (new URL(apiBaseUrl).pathname.replace(/\/+$/, '') !== '') {
      problems.push({
        fatal: true,
        message: `VITE_API_BASE_URL must be the origin only, without a path (got "${apiBaseUrl}"; expected e.g. https://dineai.site). Requests already start with /api or /sanctum.`,
      });
    }
  }

  const routingUrl = (env.VITE_ROUTING_URL ?? '').trim();
  if (routingUrl !== '') {
    const problem = urlProblem('VITE_ROUTING_URL', routingUrl, strict);
    if (problem) problems.push(problem);
  }
  if (routingUrl === '' || routingUrl.includes(PUBLIC_OSRM_HOST)) {
    problems.push({
      fatal: false,
      message: `Explore Map routes use the public OSRM demo server (${PUBLIC_OSRM_HOST}), which is fair-use only and has no uptime guarantee. Set VITE_ROUTING_URL to a dedicated OSRM server for heavy traffic.`,
    });
  }

  for (const { message } of problems.filter((problem) => !problem.fatal)) console.warn(`\n[dineai] warning: ${message}`);
  const errors = problems.filter((problem) => problem.fatal);
  if (errors.length > 0) {
    throw new Error(`DineAI ${mode} build stopped:\n${errors.map(({ message }) => `  - ${message}`).join('\n')}\n`);
  }
}

export default defineConfig(({ command, mode, isPreview }) => {
  const env = loadEnv(mode, import.meta.dirname, '');
  if (command === 'build' && !isPreview) checkBuildEnvironment(mode, env);
  const target = env.VITE_API_PROXY_TARGET || 'http://127.0.0.1:8000';
  const proxy = Object.fromEntries(['/api', '/sanctum', '/storage'].map((path) => [path, { target, changeOrigin: false }]));
  const port = cliPort();

  return {
    cacheDir: port && port !== '5173' ? `node_modules/.vite-${port}` : 'node_modules/.vite',
    // dineaiPwa: production builds also write dist/sw.js (the service worker; see pwa/).
    plugins: [react(), tailwindcss(), revalidateOptimizedDeps(), dineaiPwa()],
    server: {
      host: 'localhost',
      port: 5173,
      strictPort: true,
      proxy,
    },
  };
});
