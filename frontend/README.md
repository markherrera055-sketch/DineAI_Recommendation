# DineAI — Frontend (React + Vite + Tailwind CSS)

The user interface for DineAI. It talks to the Laravel API in `../backend` using
Laravel Sanctum's cookie-based SPA authentication.

## Setup

```bash
npm install
cp .env.example .env    # PowerShell: Copy-Item .env.example .env
npm run dev             # http://localhost:5173
```

In development leave `VITE_API_BASE_URL` unset: the dev server proxies `/api`, `/sanctum` and
`/storage` to Laravel (`VITE_API_PROXY_TARGET`, default `http://127.0.0.1:8000`).
Open the app at **http://localhost:5173** (not `127.0.0.1`) so the session cookie is shared with the API.

**Production build:** copy `.env.production.example` to `.env.production` (it already holds
`VITE_API_BASE_URL=https://dineai.site`: the app and API share one domain, and the value is
the origin only because every request path starts with `/api`), then `npm run build`. The build stops with an
error if that address is missing, still the placeholder, local (`localhost`, `127.0.0.1`,
`*.test`) or plain HTTP, so a bundle that calls a developer's machine can't be produced by
accident. See `../DEPLOYMENT.md`.

## Explore Map

The map (`src/components/map/DistrictMap.jsx`) is built on Leaflet and needs no API keys:

| Base map  | Tiles                                                |
| --------- | ---------------------------------------------------- |
| Map       | OpenStreetMap (slightly desaturated so pins stand out) |
| Satellite | Esri World Imagery + Esri roads and place labels       |

**Your location and distances.** "Use My Current Location" asks the browser for permission and
then follows the device's GPS position (`src/hooks/useGeolocation.js`). The distance from the
customer to each restaurant is calculated in the browser from the restaurant's stored
`latitude`/`longitude` with the Haversine formula (`src/lib/geo.js`). It is a **straight-line**
distance, not a road or travel distance, and the UI labels it that way. The customer's position
is never sent to the server.

Browsers only allow location access on secure origins: `https://…` or `http://localhost`.
Opening the app from another HTTP address (e.g. a LAN IP on a phone) shows an explanation
instead of asking for location.

## Scripts

| Command           | Purpose                         |
| ----------------- | ------------------------------- |
| `npm run dev`     | Start the dev server on :5173   |
| `npm run build`   | Production build into `dist/`   |
| `npm run preview` | Serve the production build      |
| `npm run lint`    | Run ESLint                      |

## Installable app (PWA)

`npm run build` also writes `dist/sw.js` (from `pwa/service-worker.js`, via `pwa/vite-plugin.js`).
`public/` holds `manifest.webmanifest`, `offline.html` and the icons; regenerate the PNG icons
from `pwa/icons/*.svg` with `node pwa/generate-icons.js` (uses a local Chrome or Edge). The dev
server never registers a service worker. To try the installable app locally, run
`npm run build && npm run preview` (`http://localhost` counts as secure). Caching rules and
deployment notes: `DEPLOYMENT.md`, section 17.

## Structure

```
pwa/                   service worker source, its Vite plugin, icon sources + generator
src/
  components/layout/   CustomerLayout, OwnerLayout, AuthLayout, UserMenu
  components/ui/       Button, Card, Badge, FormField, Metric, Icons, Logo, PageStates
  context/             AuthContext (session), NoticeContext (toasts)
  hooks/               useSampleData (loads role-protected sample data)
  lib/                 api client, role helpers
  pages/auth/          Login, Register
  pages/customer/      Discover, Chatbot, RestaurantDetails
  pages/owner/         Dashboard, Insights
  routes/guards.jsx    RequireRole, GuestOnly, HomeRedirect
```

Only registration, login, logout and role-based access are functional. All other screens are UI
prototypes filled with sample data served by the API and labelled "Sample data".
