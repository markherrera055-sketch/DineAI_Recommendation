import process from 'node:process';
import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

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

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, import.meta.dirname, '');
  const target = env.VITE_API_PROXY_TARGET || 'http://127.0.0.1:8000';
  const proxy = Object.fromEntries(['/api', '/sanctum', '/storage'].map((path) => [path, { target, changeOrigin: false }]));
  const port = cliPort();

  return {
    cacheDir: port && port !== '5173' ? `node_modules/.vite-${port}` : 'node_modules/.vite',
    plugins: [react(), tailwindcss(), revalidateOptimizedDeps()],
    server: {
      host: 'localhost',
      port: 5173,
      strictPort: true,
      proxy,
    },
  };
});
