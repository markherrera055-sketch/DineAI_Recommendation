# Deploying DineAI to Hostinger shared hosting

This guide deploys DineAI to a Hostinger shared hosting plan as two sites on one domain:

| Part | Address | What is served |
| --- | --- | --- |
| Frontend (React) | `https://YOUR-DOMAIN.com` | Static files built on your own computer (`frontend/dist`) |
| API (Laravel) | `https://api.YOUR-DOMAIN.com` | Only Laravel's `public/` folder |

Everything else stays **outside** any web root: the Laravel code, `vendor/`, `.env`, `storage/`
(logs, sessions, uploaded images' originals) and the chatbot's intent model.

`YOUR-DOMAIN.com`, `uXXXXXXXXX` (your Hostinger username) and every `YOUR-*` value are
placeholders. Never write real passwords or keys into this file or any committed file.

Items marked **[verify]** depend on your exact Hostinger plan and hPanel version. Check them
before you rely on them; this guide does not assume they are available.

---

## 1. Hosting prerequisites

### A. Required

| Requirement | Why | How to check |
| --- | --- | --- |
| PHP **8.3** for the web (hPanel → Advanced → PHP Configuration) | `composer.json` requires `^8.3`; Laravel 13 | hPanel shows the version; `/up` responds |
| PHP **8.3 CLI** over SSH **[verify]** | `composer install`, `php artisan …` | `php -v` over SSH must say 8.3. If it doesn't, find the 8.3 binary (often `/opt/alt/php83/usr/bin/php`) and use that path everywhere below |
| **SSH access** **[verify]** | Composer, migrations, model install | hPanel → Advanced → SSH Access must offer "Enable" |
| **Composer 2** **[verify]** | Installs `vendor/` | `composer --version` (Hostinger usually provides `composer`/`composer2`). If missing, see §7 |
| **MySQL 8.0+ or MariaDB 10.6+** **[verify]** | The database | §9 shows how to check the engine and version |
| A domain plus an `api` **subdomain** with its own folder | Two sites (frontend + API) | hPanel → Domains → Subdomains |
| Free **SSL** for both `YOUR-DOMAIN.com` and `api.YOUR-DOMAIN.com` | Login cookies are HTTPS-only; the browser only allows GPS on HTTPS | hPanel → Security → SSL |
| Symbolic links (`ln -s`) **[verify]** | `/storage` image URLs, and option A in §5 | `ln -s` over SSH; option B and §16 describe alternatives |
| Outbound HTTPS from PHP | Breach check of new passwords (`api.pwnedpasswords.com`). If blocked, the check is skipped and sign-up still works | Register a test customer (§18) |

### B. Optional

- **OPcache** (hPanel → PHP Configuration → PHP extensions). Strongly recommended: it makes
  every request several times faster and lets the chatbot model load from a compiled cache.
- **Hostinger CDN.** Fine for the frontend. For the API, leave it off or make sure it never
  caches `/api/*`, `/sanctum/*` or `/up` (see §14 about proxies).
- **Cron** for routine cleanup (§17). DineAI needs no cron to work.
- **Git over SSH** for deploying code (§6 shows an upload alternative).
- **A dedicated OSRM routing server** for the Explore Map (§12).

### C. Not supported or not guaranteed on shared hosting (DineAI doesn't need them)

- Python/FastAPI processes. The chatbot model runs **inside PHP** (`DINEAI_AI_DRIVER=local`).
  The optional Python service (`DINEAI_AI_DRIVER=service`) is for development only.
- Node.js. The React app is built on your computer and uploaded as static files.
- Long-running processes: queue workers, `php artisan serve`, websockets. DineAI queues nothing
  (`QUEUE_CONNECTION=sync`) and broadcasts nothing.
- Redis/Memcached. Sessions and cache use the database.
- Root access, custom Apache/LiteSpeed server config, or a document root outside your home
  folder chosen freely **[verify]**. §5 works without them.

## 2. Required PHP extensions

Enable them in hPanel → Advanced → PHP Configuration → PHP extensions, then confirm over SSH
with `php -m` (the CLI and web can have different settings **[verify]**).

| Extension | Used for |
| --- | --- |
| `pdo_mysql` | Database |
| `mbstring` | Laravel and the chatbot's text processing |
| `intl` | Text normalisation in the chatbot model (a polyfill exists, but the model's install self-test is the judge: §11) |
| `openssl`, `tokenizer`, `ctype`, `filter`, `hash`, `json`, `session` | Laravel core (normally always on) |
| `fileinfo` | Validating uploaded restaurant/dish photos (JPG/PNG/WebP) |
| `dom`, `xml` | Laravel/Composer packages |
| `curl` | Outgoing HTTP (password breach check) |
| `zip` | Faster `composer install` |
| `opcache` | Optional, recommended |

PHP settings: `memory_limit` 256M or more for the CLI (the model install runs an 833-message
self-test; normal requests use about 35 MB), `upload_max_filesize` and `post_max_size` at
least 4M (photos are limited to 2 MB), `max_execution_time` 60.

## 3. Domain and DNS

1. Point the domain at Hostinger (hPanel → Domains). If the domain is registered elsewhere,
   use Hostinger's nameservers or add the `A` records hPanel shows.
2. Create the subdomain `api` (hPanel → Domains → Subdomains). hPanel creates a folder for it;
   note its exact path, called **`<API_DOCROOT>`** below. Depending on hPanel it is something
   like `~/domains/YOUR-DOMAIN.com/public_html/api` or `~/domains/api.YOUR-DOMAIN.com/public_html`
   **[verify]**.
3. Decide on `www`: redirect `www.YOUR-DOMAIN.com` to `YOUR-DOMAIN.com` (hPanel → Domains →
   Redirects) so the app has **one** origin. If you serve both, list both in
   `CORS_ALLOWED_ORIGINS` and `SANCTUM_STATEFUL_DOMAINS` (§14).

## 4. Frontend/API architecture

```
Browser ── https://YOUR-DOMAIN.com ─────▶ public_html/ (index.html + assets/, .htaccess)
   │
   └──── XHR with cookies ─▶ https://api.YOUR-DOMAIN.com ─▶ <API_DOCROOT> = Laravel public/
                                                              └─▶ ~/dineai-api (Laravel, outside web root)
                                                                     ├─ MySQL/MariaDB
                                                                     └─ storage/app/intent-model (chatbot model)
Explore Map tiles: tile.openstreetmap.org, server.arcgisonline.com (straight from the browser)
Road routes:       VITE_ROUTING_URL (default router.project-osrm.org, from the browser)
```

Sign-in uses Laravel Sanctum's cookie (SPA) mode. Both sites are on `YOUR-DOMAIN.com`, so the
browser treats them as the same *site*. That is why the session cookie can be `SameSite=Lax`
with the domain `.YOUR-DOMAIN.com`. Using a different domain for the API would break sign-in.

## 5. Secure directory structure

```
/home/uXXXXXXXXX/
├── dineai-api/                    ← the repository's backend/ folder (NOT web-accessible)
│   ├── app/ bootstrap/ config/ database/ routes/ resources/ tests/
│   ├── vendor/                    ← composer install --no-dev
│   ├── storage/                   ← logs, sessions/cache files, uploaded images, intent model
│   │   ├── app/public/            ← uploaded photos (served through the /storage link only)
│   │   └── app/intent-model/      ← installed model releases
│   ├── public/                    ← the ONLY folder the API domain may serve
│   ├── .env                       ← chmod 600
│   └── artisan
├── dineai-model-bundle/           ← uploaded once (§11), can be deleted after installing
├── backups/                       ← database dumps and previous releases (§19)
└── domains/YOUR-DOMAIN.com/public_html/   ← frontend build (contents of frontend/dist)
```

Never upload the whole project (or `backend/`) into `public_html`. Connect the API domain to
Laravel's `public/` folder in one of two ways.

**Option A: the subdomain folder is a link to `public/` (preferred).**

```bash
# <API_DOCROOT> must be empty (hPanel may have put a default index there; check first)
ls -la <API_DOCROOT>
mv <API_DOCROOT> ~/backups/api-docroot-original
ln -s ~/dineai-api/public <API_DOCROOT>
```

If hPanel lets you set the subdomain's document root directly to `/home/uXXXXXXXXX/dineai-api/public`
**[verify]**, that is equivalent and simpler.

**Option B: copy `public/` and point its `index.php` at the app (if links aren't followed).**

```bash
cp -a ~/dineai-api/public/. <API_DOCROOT>/
```

Then replace `<API_DOCROOT>/index.php` with the version below. It is Laravel's own
`public/index.php` with absolute paths plus `usePublicPath()`, so Laravel knows the real web root:

```php
<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$app_path = '/home/uXXXXXXXXX/dineai-api';

if (file_exists($maintenance = $app_path.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $app_path.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $app_path.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
```

With option B, re-copy `public/.htaccess` after updates and create the storage link inside
`<API_DOCROOT>` (§16).

**If `<API_DOCROOT>` is inside the main site's `public_html`** (e.g. `public_html/api`), the API's
public files can also be requested as `https://YOUR-DOMAIN.com/api/...`. In production Laravel
only answers requests addressed to `APP_URL`'s host (the `TrustHosts` middleware returns HTTP 400
otherwise), so nothing can be used that way. §18 includes a check for it.

## 6. Production environment variables

### Backend (`~/dineai-api/.env`)

Start from `backend/.env.production.example` (committed, placeholders only):

```bash
cd ~/dineai-api
cp .env.production.example .env
nano .env                    # replace every YOUR-* value (see the table)
chmod 600 .env
```

| Variable | Production value | Notes |
| --- | --- | --- |
| `APP_ENV` | `production` | Enables production behaviour (no demo account, trusted hosts, HSTS) |
| `APP_DEBUG` | `false` | Errors return `{"message":"Server Error"}`, never a stack trace |
| `APP_KEY` | *(generated, §8)* | Keep a private copy; losing it logs everyone out |
| `APP_URL` | `https://api.YOUR-DOMAIN.com` | Image URLs and the allowed host are derived from it |
| `FRONTEND_URL` | `https://YOUR-DOMAIN.com` | |
| `CORS_ALLOWED_ORIGINS` | `https://YOUR-DOMAIN.com` | Comma-separated; exact origins, no wildcards |
| `SANCTUM_STATEFUL_DOMAINS` | `YOUR-DOMAIN.com` | Host names (no scheme) whose requests get cookie sessions |
| `SESSION_DOMAIN` | `.YOUR-DOMAIN.com` | **Required**: lets the frontend read the `XSRF-TOKEN` cookie the API sets |
| `SESSION_SECURE_COOKIE` | `true` | Cookies only over HTTPS |
| `SESSION_SAME_SITE` | `lax` | Correct for same-site subdomains |
| `SESSION_DRIVER` / `CACHE_STORE` | `database` / `database` | No Redis needed |
| `SESSION_ENCRYPT` | `true` | |
| `QUEUE_CONNECTION` | `sync` | Nothing is queued; no worker needed |
| `LOG_STACK` / `LOG_LEVEL` / `LOG_DAILY_DAYS` | `daily` / `warning` / `14` | `storage/logs/laravel-YYYY-MM-DD.log`, 14 days kept |
| `DB_*` | from hPanel | `DB_HOST=localhost` on Hostinger **[verify]** |
| `TRUSTED_PROXIES` | *(empty)* | See §14 |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | your admin email / *(empty)* | Remove both after §10 |
| `PASSWORD_CHECK_COMPROMISED` | `true` | |
| `DINEAI_AI_ENABLED` / `DINEAI_AI_DRIVER` | `true` / `local` | Chatbot model in PHP |
| `DINEAI_MODEL_MANIFEST_SHA256` | optional pin | `d9304bbd5c115489315bffd73456092ec1883c8efcb8f2f1afdca8e018ab76aa` for release `intent-2d08430cfb6e` |

Variables that only matter in development (`DINEAI_AI_URL`, `DINEAI_AI_TOKEN`, `VITE_*`) can be
left out.

### Frontend (`frontend/.env.production`, on your computer)

```bash
cd frontend
cp .env.production.example .env.production
# edit: VITE_API_BASE_URL=https://api.YOUR-DOMAIN.com
```

`npm run build` **refuses to build** if `VITE_API_BASE_URL` is missing, still the placeholder,
not a URL, a local address (`localhost`, `127.0.0.1`, `*.test`) or plain `http://`. A production
bundle can no longer quietly call `http://localhost:8000`.

## 7. Composer installation

Upload the code (pick one):

- **Git:** `git clone <your repository URL> ~/dineai-src` (for a private repository, add an SSH
  deploy key on GitHub), then `cp -a ~/dineai-src/backend ~/dineai-api`. Deploy committed code
  only: run `git status` locally first.
- **Archive:** on your computer, `git archive --format=zip -o dineai-backend.zip HEAD:backend`,
  upload it with hPanel's File Manager to your home folder, then
  `unzip dineai-backend.zip -d ~/dineai-api`. `git archive` leaves out `.env`, `vendor/`,
  `node_modules/`, logs and local uploads automatically.

Never upload your local `backend/.env`, `backend/vendor`, `backend/public/hot`,
`backend/public/storage` (a Windows link) or `backend/storage/framework/*` contents.

Install the production dependencies:

```bash
cd ~/dineai-api
composer install --no-dev --optimize-autoloader --no-interaction
composer audit               # expect: "No security vulnerability advisories found."
```

If `composer` isn't available, run `php composer.phar install …` after downloading Composer
following getcomposer.org's instructions (verify the installer's checksum).

## 8. Laravel production setup

```bash
cd ~/dineai-api
php artisan key:generate --force        # writes APP_KEY into .env, once
php artisan about --only=environment    # must show production, debug OFF, the right URL
```

After §9 and §10:

```bash
php artisan storage:link                 # option A; for option B see §16
php artisan optimize                     # caches config, routes, events and views
```

Run `php artisan optimize` again after **every** `.env` change or code update; with a cached
configuration Laravel ignores `.env` until you do. `php artisan optimize:clear` undoes it.

## 9. Database creation and migration

1. hPanel → Databases → MySQL Databases: create a database and a user with a long random
   password, and give the user all privileges on that database. Put the values in `.env`.
2. Check the engine and version before migrating:

   ```bash
   php artisan db:show                  # connection, engine/version, table count
   ```

   DineAI's full test suite (379 tests) passes on **MySQL 8.4**. If the server runs **MariaDB**,
   it must be **10.6 or newer**, and you must check the migration on it before going public: run
   §9.3 on a separate, empty test database first and confirm `php artisan migrate:status`
   lists all 27 migrations as "Ran". The schema uses only portable features: JSON columns,
   ordinary indexes, foreign keys with `cascade`/`set null`, and one nullable-change
   (`customer_interactions.restaurant_id`). Analytics date bucketing uses
   `DATE(DATE_ADD(col, INTERVAL n MINUTE))`, which both engines support.
3. Create the tables on the **new, empty** database:

   ```bash
   php artisan migrate --force
   php artisan migrate:status
   ```

**Never** run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe` or `db:seed` with a
demo seeder against production. They delete data.

Foreign keys to know about. The admin screens **archive** restaurants (soft delete) and
**suspend** users; nothing in the app hard-deletes either. Deleting rows with direct SQL
(phpMyAdmin) cascades:

- Deleting a **restaurant owner's user row** deletes **their restaurant** (`restaurants.owner_id`
  is `ON DELETE CASCADE`), and with it the restaurant's menu items, favorites, reviews, ROI
  records and interactions. To remove an owner, suspend the account or reassign the restaurant
  in the admin screens instead.
- Deleting any other **user** deletes their preferences, favorites, reviews and review reports;
  their activity-log and recommendation-log entries are kept without the user.
- Deleting a **restaurant row** deletes its menu items, favorites, reviews, ROI records and
  interactions.

### Populating restaurants, menus and images

A fresh database contains only the 12 food categories and the administrator. Restaurants are
**not** seeded (DineAI uses no fake data). Add them through the app:

1. Admin → Restaurants → Add: name, municipality, address, coordinates (needed for the Explore
   Map pin), opening hours, categories, photo.
2. Admin → Menu items (or the owner's Menu page): dishes, prices, photos.
3. Admin → Users → Add restaurant owner, linked to a restaurant, if the owner manages it.

Copying the development database's restaurants instead is possible, but it carries test
accounts and IDs along with them. If you do it, dump only `restaurants`, `menu_items` and
`food_category_restaurant` (with `owner_id` cleared), upload the matching files from
`backend/storage/app/public/restaurants` and `.../menu-items` into the same folders on the
server, and review every row afterwards. Never import the development `users` table.

## 10. Administrator account

`ADMIN_EMAIL` is set in `.env` and `ADMIN_PASSWORD` is **empty**:

```bash
php artisan db:seed --force
```

In production this creates **only** the 12 food categories and the administrator. The
`test@example.com` demo customer is created only when `APP_ENV` is `local` or `testing`. The
seeder generates a 20-character password and prints it **once**: store it in a password manager.
If you set `ADMIN_PASSWORD` yourself, it must pass the password policy (12+ characters, upper and
lower case, a number, a symbol, not a common or breached password) or the seeder refuses it.

Running the seeder again changes nothing once an administrator exists. Afterwards:

```bash
sed -i '/^ADMIN_PASSWORD=/d' .env        # and clear ADMIN_EMAIL too
php artisan optimize
```

## 11. Chatbot model bundle (PHP inference)

The trained model is **not in Git** (`dineai-ml/exports/` is ignored). The release in use is:

| | |
| --- | --- |
| Folder on your computer | `dineai-ml/exports/intent-2d08430cfb6e/bundle` (about 12 MB, 6 files) |
| Files | `manifest.json`, `model.json`, `vocab.json`, `weights.bin`, `nlp.json`, `selftest.json` |
| Release name after install | `intent-2d08430cfb6e--d9304bbd5c11` |
| `manifest.json` SHA-256 | `d9304bbd5c115489315bffd73456092ec1883c8efcb8f2f1afdca8e018ab76aa` |

Keep a backup of that folder (it can be re-exported with `export_model.py`, but only from the
same `.joblib`). Upload **only the `bundle` folder**, never `dineai-ml/models` or the dataset.

```bash
# upload the 6 files to ~/dineai-model-bundle (File Manager or scp), then:
sha256sum ~/dineai-model-bundle/manifest.json         # must match the value above
cd ~/dineai-api
php -d memory_limit=512M artisan dineai:model:install ~/dineai-model-bundle
php artisan dineai:model:status --verify
```

`install` checks every file's SHA-256 against the manifest, runs the 833-message self-test
(the PHP results must equal Python's) and then switches the active release atomically. The
model lives in `storage/app/intent-model`, outside the web root. The command refuses any path
inside `public/`. Optionally pin it with `DINEAI_MODEL_MANIFEST_SHA256` (§6) and run
`php artisan optimize`.

If the model is missing, damaged or doesn't match the pin, the chatbot answers HTTP 503 ("The
DineAI assistant is temporarily unavailable") and logs the reason. It never falls back to a
different model or silently to rules. `dineai:model:status --verify` names the problem.
Other commands: `dineai:model:rollback`, `dineai:model:activate <release>`,
`dineai:model:prune --keep=3`.

## 12. React production build

On your computer:

```bash
cd frontend
npm ci                     # exact versions from package-lock.json
npm audit --omit=dev       # runtime dependencies; expect 0 vulnerabilities
npm run lint
npm run build              # uses .env.production (§6); output in dist/
```

The build prints a warning while Explore Map routing uses the **public OSRM demo server**
(`router.project-osrm.org`). It is free but fair-use only (about one request per second, no
uptime guarantee, may refuse heavy traffic). For real traffic, run your own OSRM (car profile)
on a VPS or use a hosted OSRM-compatible service, then set `VITE_ROUTING_URL=https://…` and
rebuild. If routing is unreachable, the map, pins, filters and restaurant cards keep working;
the route panel says routing is unavailable.

The map tiles come from OpenStreetMap's and Esri's public tile servers, with attribution shown
on the map. Both have usage policies; for heavy traffic use a commercial tile provider.

## 13. Frontend upload

Upload the **contents** of `frontend/dist` (not the folder) into
`~/domains/YOUR-DOMAIN.com/public_html`. That is `index.html`, `assets/`, `favicon.svg`,
`robots.txt` and the hidden **`.htaccess`**. In File Manager, enable "show hidden files" and
check that `.htaccess` arrived. It provides:

- the fallback to `index.html`, so reloading `/explore` or `/restaurants/12` works;
- `Cache-Control: no-cache` for `index.html` and one-year immutable caching for hashed assets;
- `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and a `Permissions-Policy` that
  allows geolocation for this site only.

Remove files from older builds that aren't in the new `dist` once the new version works.

## 14. Sanctum, CORS and cookies

The settings in §6 must agree with each other:

- The browser address of the frontend (`https://YOUR-DOMAIN.com`) must be **exactly** in
  `CORS_ALLOWED_ORIGINS` (scheme + host) and its host in `SANCTUM_STATEFUL_DOMAINS`.
- `VITE_API_BASE_URL` (frontend) = `APP_URL` (backend) = `https://api.YOUR-DOMAIN.com`.
- `SESSION_DOMAIN=.YOUR-DOMAIN.com`, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax`.

Symptoms of a mismatch: CORS errors in the browser console (origin list), HTTP **419** on
login (session domain, or the frontend opened under another host such as `www`), or being
signed out after every reload (stateful domains).

**Proxies/CDN.** By default no proxy is trusted, so `X-Forwarded-*` headers from visitors are
ignored and the client IP is the connection's address. That is correct when visitors reach the
server directly. If a CDN or proxy sits in front of the API **[verify]**, every visitor would
appear to share the proxy's IP, and the per-IP login limit (30 requests/minute) would then apply
to all of them together. Only then, set `TRUSTED_PROXIES` to the proxy's published IP ranges
(comma-separated CIDRs) and run `php artisan optimize`. Wildcards (`*`) are refused on purpose.
`X-Forwarded-Host` is never trusted.

## 15. HTTPS

1. hPanel → Security → SSL: install the free certificate for `YOUR-DOMAIN.com` **and**
   `api.YOUR-DOMAIN.com`. Wait until both show as active.
2. Enable "Force HTTPS" for both.
3. Then open `https://api.YOUR-DOMAIN.com/up`. In production the API also sends
   `Strict-Transport-Security: max-age=31536000` on HTTPS responses.

Location sharing (Explore Map "Use my current location") only works on HTTPS.

## 16. Storage and file permissions

```bash
cd ~/dineai-api
chmod 600 .env
find storage bootstrap/cache -type d -exec chmod 755 {} \;
find storage bootstrap/cache -type f -exec chmod 644 {} \;
```

PHP on Hostinger runs as your own user, so `755`/`644` are enough. Never use `777`.

Uploaded photos are stored in `storage/app/public` and served as
`https://api.YOUR-DOMAIN.com/storage/...`:

- **Option A:** `php artisan storage:link` creates `public/storage → storage/app/public`.
- **Option B:** `ln -s ~/dineai-api/storage/app/public <API_DOCROOT>/storage`.
- If links aren't allowed at all **[verify]**: photos won't display until they are. Ask
  Hostinger support to allow symlinks. Don't copy `storage/` into a public folder.

`public/.htaccess` refuses dotfiles (`/.env`, `/.git`) and any script under `/storage`
(`.php`, `.phtml`, `.phar`, …) with HTTP 403, and directory listings are off.

## 17. Cron jobs

**None are required.** DineAI has no queued jobs, no scheduled commands and sends no email.
Expired sessions are removed automatically.

Optional housekeeping (hPanel → Advanced → Cron Jobs). Laravel's database cache never deletes
expired rows by itself, so expired chatbot conversation contexts (6-hour lifetime) and
rate-limit entries slowly accumulate in the `cache` table. They are small, and a weekly cleanup
keeps the table tidy. Put the database password in `~/.my.cnf` (`chmod 600`) rather than on the
command line:

```
# ~/.my.cnf
[client]
user=YOUR-DB-USER
password=YOUR-DB-PASSWORD
```

```
30 3 * * 0  mysql YOUR-DB-NAME -e "DELETE FROM cache WHERE expiration < UNIX_TIMESTAMP()" >/dev/null 2>&1
```

`php artisan cache:clear` empties the cache table entirely. It signs no one out (sessions are
stored separately) but resets login lockouts and open chatbot contexts.

## 18. Post-deployment verification

From any computer (replace the domain):

```bash
curl -sI https://api.YOUR-DOMAIN.com/up                  # 200, X-Frame-Options: DENY, Strict-Transport-Security
curl -s  https://api.YOUR-DOMAIN.com/api/user            # 401 {"message":"Unauthenticated."}
curl -sI https://api.YOUR-DOMAIN.com/.env                # 403 (or 404), never the file
curl -sI https://api.YOUR-DOMAIN.com/vendor/autoload.php # 404
curl -sI https://api.YOUR-DOMAIN.com/storage/x.php       # 403
curl -s  https://YOUR-DOMAIN.com/api/up | head -c 120    # React's index.html or HTTP 400, never Laravel's health page (§5)
curl -sI https://YOUR-DOMAIN.com/explore                 # 200 (SPA fallback), Cache-Control: no-cache
curl -si -X OPTIONS https://api.YOUR-DOMAIN.com/api/login \
  -H "Origin: https://YOUR-DOMAIN.com" -H "Access-Control-Request-Method: POST" | grep -i "access-control"
#   → Access-Control-Allow-Origin: https://YOUR-DOMAIN.com and Access-Control-Allow-Credentials: true
```

On the server:

```bash
php artisan about --only=environment     # production, debug off
php artisan dineai:model:status --verify
php artisan migrate:status
tail -n 50 storage/logs/laravel-$(date +%F).log   # should be quiet
```

In a browser (desktop and phone, over HTTPS):

- [ ] Register a customer, finish food preferences, sign out, sign in again.
- [ ] Three wrong passwords on one email lock that email for 2 minutes; another email still works.
- [ ] Discover shows personalised recommendations; Restaurants list, filters and search work.
- [ ] Restaurant details: menu, photos, opening hours, reviews; add a favorite; write a review.
- [ ] **Explore Map:** tiles load (map and satellite), pins appear, clicking a pin selects the
      restaurant, "Use my current location" asks for permission and shows your position, a road
      route and travel time appear.
- [ ] Chatbot: "cheap seafood in Pinamalayan", "magkano ang pagkain dito?" give grounded answers.
- [ ] Owner: dashboard, restaurant edit with photo upload, menu items, insights/ROI, reviews.
- [ ] Admin: dashboard analytics, restaurants (add/suspend/restore), owners, users, review
      moderation, food categories, activity log, account settings.
- [ ] Reload on a deep link (e.g. `/admin/dashboard`) works; no browser console errors.

## 19. Backups, updates and rollback

**Before every update:**

```bash
mkdir -p ~/backups
mysqldump --no-tablespaces -u YOUR-DB-USER -p YOUR-DB-NAME | gzip > ~/backups/db-$(date +%F-%H%M).sql.gz
tar czf ~/backups/storage-$(date +%F-%H%M).tgz -C ~/dineai-api storage/app/public storage/app/intent-model
cp ~/dineai-api/.env ~/backups/env-$(date +%F-%H%M)      # contains secrets: keep ~/backups private
```

Also download these files regularly (hPanel backups are a second copy, not the only one).

**Updating the API:** `php artisan down`, upload the new code into a new folder (e.g.
`~/dineai-api-new`), copy `.env` and `storage/` into it, then `composer install --no-dev
--optimize-autoloader`, then swap folders
(`mv ~/dineai-api ~/backups/dineai-api-prev && mv ~/dineai-api-new ~/dineai-api`). After that,
`php artisan migrate --force`, `php artisan optimize`, `php artisan up`. With option B, re-copy
`public/` into `<API_DOCROOT>` (keeping the edited `index.php`).

**Updating the frontend:** keep the previous `dist` as a zip, then upload the new one.

**Rolling back:**

- Code: swap `~/backups/dineai-api-prev` back into place, run `php artisan optimize`.
- Database: migrations only add tables, columns and indexes, so older code normally keeps
  working. If data must be restored, put the site in maintenance (`php artisan down`), restore
  the dump (`gunzip < dump.sql.gz | mysql -u … -p …`) and `php artisan up`. Avoid
  `migrate:rollback` on live data unless you've read that migration's `down()`.
- Chatbot model: `php artisan dineai:model:rollback` (re-verifies before switching).
- Frontend: re-upload the previous `dist`.

If `APP_KEY` is ever lost or leaked: generate a new one (everyone is signed out) and treat the
old one as compromised.
