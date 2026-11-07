# DineAI — Frontend (React + Vite + Tailwind CSS)

The user interface for DineAI. It talks to the Laravel API in `../backend` using
Laravel Sanctum's cookie-based SPA authentication.

## Setup

```bash
npm install
cp .env.example .env    # PowerShell: Copy-Item .env.example .env
npm run dev             # http://localhost:5173
```

`VITE_API_BASE_URL` in `.env` must point at the Laravel server (default `http://localhost:8000`).
Open the app at **http://localhost:5173** (not `127.0.0.1`) so the session cookie is shared with the API.

## Explore Map

The map (`src/components/map/DistrictMap.jsx`) is 2D Leaflet by default, with a lazy-loaded
3D view built on MapLibre GL. All map types need no keys:

| Map type  | Tiles                                            |
| --------- | ------------------------------------------------ |
| Roadmap   | OpenStreetMap                                    |
| Satellite | Esri World Imagery                               |
| Hybrid    | Esri World Imagery + Esri roads and place labels |
| Terrain   | OpenTopoMap                                      |

The 3D view adds AWS Terrain Tiles (elevation) and OpenFreeMap building heights.

**Street View** uses Google's Maps JavaScript API and is off until `VITE_GOOGLE_MAPS_API_KEY`
is set in `.env`. It needs a Google Cloud project with billing enabled and the
*Maps JavaScript API* turned on. The key reaches the browser by design, so restrict it to that
API and to your site's HTTP referrers. Never commit `.env`.

## Scripts

| Command           | Purpose                         |
| ----------------- | ------------------------------- |
| `npm run dev`     | Start the dev server on :5173   |
| `npm run build`   | Production build into `dist/`   |
| `npm run preview` | Serve the production build      |
| `npm run lint`    | Run ESLint                      |

## Structure

```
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
