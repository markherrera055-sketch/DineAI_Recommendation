# Deploying DineAI to Hostinger shared hosting (one domain, Git + SSH)

This guide takes DineAI from your Windows computer to **https://dineai.site** on a Hostinger
shared hosting plan, and explains how every later update gets there safely.

| Part | Address | Served by |
| --- | --- | --- |
| React frontend | `https://dineai.site`, `/explore`, `/restaurants/12`, `/admin/dashboard`, … | Static files in `public_html` |
| Laravel API | `https://dineai.site/api/...` (and `/api/v1/...`) | Laravel, through `public_html/index.php` |
| CSRF cookie (Sanctum) | `https://dineai.site/sanctum/csrf-cookie` | Laravel |
| Health check | `https://dineai.site/up` | Laravel |
| Uploaded photos | `https://dineai.site/storage/...` | Files in Laravel's `storage/app/public` (through a link) |
| Database | Hostinger MySQL/MariaDB | |
| Chatbot | Inside Laravel (PHP inference, no Python on the server) | |

There is **one domain only**: no `api.` subdomain, no second origin, no CORS setup.

**Conventions in this guide**

- 💻 **Windows** = run on your computer (PowerShell or the VS Code terminal, in the project folder
  `C:\laragon\www\DineAI`).
- 🖥️ **Hostinger** = run on the server, after connecting with `ssh` (section 4).
- `<SSH-USER>`, `<SSH-HOST>`, `<SSH-PORT>`, `<DB-NAME>`, `<DB-USER>`, … are **placeholders**:
  replace them with the values hPanel shows you. Never write real passwords into this file or
  into any committed file.
- **[verify]** marks something that depends on your exact Hostinger plan. Check it in hPanel or
  over SSH before relying on it.

> A normal `git push` to GitHub **does not** change the live site. Production only changes
> when you connect over SSH and run the deployment script (section 8).

---

## Contents

1. [How it fits together](#1-how-it-fits-together)
2. [What is in the repository](#2-what-is-in-the-repository)
3. [Hostinger requirements to check in hPanel](#3-hostinger-requirements-to-check-in-hpanel)
4. [Connecting with SSH from Windows](#4-connecting-with-ssh-from-windows)
5. [Server directory structure](#5-server-directory-structure)
6. [Same-domain routing and the .htaccess file](#6-same-domain-routing-and-the-htaccess-file)
7. [First deployment](#7-first-deployment)
8. [Future updates (the normal workflow)](#8-future-updates-the-normal-workflow)
9. [Publishing the frontend: method A and method B](#9-publishing-the-frontend-method-a-and-method-b)
10. [Sign-in, cookies and CSRF on one domain](#10-sign-in-cookies-and-csrf-on-one-domain)
11. [Chatbot model and adaptive recommendations](#11-chatbot-model-and-adaptive-recommendations)
12. [Verifying the live site](#12-verifying-the-live-site)
13. [Backups, rollback and failed deployments](#13-backups-rollback-and-failed-deployments)
14. [Troubleshooting](#14-troubleshooting)
15. [Security checklist](#15-security-checklist)
16. [Script reference](#16-script-reference)
17. [Installable app (PWA)](#17-installable-app-pwa)

---

## 1. How it fits together

```text
Browser ──► https://dineai.site/...            (one domain, HTTPS)
               │
               ▼
   public_html/.htaccess  (Apache/LiteSpeed rewrite rules, from frontend/public/.htaccess)
               │
   ┌───────────┼──────────────────────────────┬───────────────────────────────┐
   │ /api/*, /sanctum/*, /up                  │ /storage/*                    │ everything else
   ▼                                          ▼                               ▼
 public_html/index.php  (6-line loader)   public_html/storage  (link)     real file? → serve it
   │ require                                  │                            (index.html, assets/…)
   ▼                                          ▼                            otherwise → index.html
 ~/dineai-src/backend/public/index.php    ~/dineai-src/backend/              (React Router route)
   │  Laravel 13 (outside public_html)       storage/app/public
   ├─ MySQL/MariaDB (Hostinger)
   └─ storage/app/intent-model  (chatbot model, PHP inference)
```

The React app calls `https://dineai.site/api/...` with the session cookie. Because the app and the
API are the **same origin**, the browser sends cookies normally and no CORS rules are involved.

## 2. What is in the repository

| Path | What it is |
| --- | --- |
| `backend/` | Laravel 13 API (PHP `^8.3`, Sanctum 4). Routes: `routes/api.php` → `routes/api/v1.php` (served under `/api/v1/*` and, unchanged, under `/api/*`) |
| `frontend/` | React 19 + Vite 8 app. API client: `src/lib/api.js` (axios, `withCredentials`, `withXSRFToken`); endpoint paths in `src/lib/*` already start with `/api/…` |
| `frontend/public/.htaccess` | **The web root's routing and security rules.** Vite copies it into `dist/` on every build |
| `frontend/.env.production.example` | `VITE_API_BASE_URL=https://dineai.site` (copy to `.env.production`) |
| `backend/.env.production.example` | Production `.env` template for `https://dineai.site` (copy to `.env` on the server) |
| `deploy/hostinger/deploy-backend.sh` | 🖥️ Backend deployment script (backups → pull → composer → migrate → caches) |
| `deploy/hostinger/publish-frontend.sh` | 🖥️ Publishes a React build into `public_html` (validates, backs up, never deletes) |
| `deploy/hostinger/index.php` | Template of the `public_html/index.php` loader (installed by the backend script) |
| `deploy/hostinger/storage.htaccess` | Extra protection for the uploads folder (installed by the backend script) |
| `deploy/windows/*.ps1` | 💻 Build the frontend, upload it with `scp`, verify the live site |
| `dineai-ml/` | Python training code for the chatbot and KNN recommendation models. **Not used on the server**; only exported bundles are uploaded (section 11) |

## 3. Hostinger requirements to check in hPanel

Hostinger plans differ. Check each item; nothing here assumes your plan has it.

| Requirement | Why DineAI needs it | How to check |
| --- | --- | --- |
| **SSH access** | Git, Composer, Artisan | hPanel → Advanced → **SSH Access** → Enable. Note the **IP/host, port and username** shown there **[verify]** (shared plans often use port `65002`) |
| **PHP 8.3 for the website** | `composer.json` requires `^8.3` (Laravel 13) | hPanel → Advanced → **PHP Configuration** → choose 8.3 |
| **PHP 8.3 on the command line** | `composer`, `php artisan` over SSH | 🖥️ `php -v`. If it is not 8.3, find the 8.3 binary (often `/opt/alt/php83/usr/bin/php`) **[verify]** and set `PHP_BIN` (section 7.6) |
| **Composer 2** | Installs `vendor/` | 🖥️ `composer --version` (Hostinger usually provides it **[verify]**) |
| **Git** | `git clone` / `git pull` | 🖥️ `git --version` |
| **MySQL 8.0+ or MariaDB 10.6+** | Database | hPanel → Databases. Version: 🖥️ `php artisan db:show` after setup |
| **mysqldump** | Automatic backup before each deployment | 🖥️ `mysqldump --version` |
| **Symbolic links** | `public_html/storage` → uploaded photos | 🖥️ the backend script creates it; it fails clearly if links aren't allowed **[verify]** |
| **SSL certificate for dineai.site** | Secure cookies, location sharing, HSTS | hPanel → Security → **SSL** → install the free certificate; wait until **Active** |
| **Node.js on the command line** (optional) | Only for building React **on the server** (method A) | 🖥️ `node -v` must print 20.19+ or 22.12+. If not, use method B (build on Windows) |
| **Outbound HTTPS** (optional) | Password breach check at sign-up (`api.pwnedpasswords.com`) | If blocked, the check is skipped and sign-up still works |
| **Disk space** | Checkout with Git history (~16 MB), `vendor/` (~42 MB), model (~12 MB per release), `frontend/node_modules` (method A only), uploads, backups | hPanel → Dashboard / Files |
| **PHP limits** | | hPanel → PHP Configuration → PHP options: `memory_limit` ≥ 256M, `upload_max_filesize` and `post_max_size` ≥ 4M (photos are limited to 2 MB), `max_execution_time` ≥ 60 |

**PHP extensions** (hPanel → PHP Configuration → PHP extensions; confirm over SSH with `php -m`,
because the CLI and the website can differ **[verify]**): `pdo_mysql`, `mbstring`, `intl`,
`openssl`, `tokenizer`, `ctype`, `fileinfo` (photo upload validation), `dom`, `xml`, `curl`, `zip`,
and **`opcache`** (strongly recommended: several times faster responses).

**Not needed** (DineAI doesn't use them): Python, a permanently running Node.js process, queue
workers, cron jobs, Redis, root access, or changing the domain's document root.

## 4. Connecting with SSH from Windows

Windows 10/11 include `ssh` and `scp` (Settings → System → Optional features → **OpenSSH Client**).

💻 Connect (the values come from hPanel → SSH Access):

```powershell
ssh -p <SSH-PORT> <SSH-USER>@<SSH-HOST>
```

**Recommended: sign in with a key instead of a password.**

```powershell
ssh-keygen -t ed25519 -C "dineai-hostinger"        # press Enter for the default file; set a passphrase
Get-Content $env:USERPROFILE\.ssh\id_ed25519.pub   # copy this one line
```

Paste that public key in hPanel → SSH Access → **SSH keys** → Add. Never share the private key
(`id_ed25519` without `.pub`).

Optional shortcut, so you can type `ssh dineai`: add this to `C:\Users\<you>\.ssh\config`:

```text
Host dineai
    HostName <SSH-HOST>
    Port <SSH-PORT>
    User <SSH-USER>
```

## 5. Server directory structure

```text
/home/<SSH-USER>/                         (your home folder, "~")
├── dineai-src/                           Git checkout of the repository (NOT web-accessible)
│   ├── backend/                          ← the Laravel application runs from here
│   │   ├── app/ bootstrap/ config/ database/ routes/ …   (from Git)
│   │   ├── vendor/                       composer install --no-dev   (ignored by Git)
│   │   ├── .env                          production settings, chmod 600 (ignored by Git)
│   │   └── storage/                      logs, sessions, uploads, model (ignored by Git)
│   │       ├── app/public/               uploaded photos  ← public_html/storage links here
│   │       └── app/intent-model/         installed chatbot model releases
│   ├── frontend/                         React source (built on the server only with method A)
│   └── deploy/                           deployment scripts
├── dineai-backups/                       created by the scripts: DB dumps, .env copies,
│                                         frontend archives, deploy-history.log (chmod 700)
├── dineai-uploads/                       React builds uploaded from Windows (method B)
├── dineai-model-bundle/                  chatbot model bundle, uploaded once (section 11)
├── .dineai-deploy.env                    server settings for the scripts (section 7.6)
└── domains/dineai.site/public_html/      the domain's document root  [verify the exact path]
    ├── index.html  assets/  favicon.svg  robots.txt     React production build
    ├── .htaccess                         routing + security rules (from the build)
    ├── index.php                         loader → ~/dineai-src/backend/public/index.php
    └── storage → ~/dineai-src/backend/storage/app/public
```

Why this layout:

- **Nothing private is under `public_html`.** `.env`, the source code, `vendor/`, logs, the model,
  backups and `.git` all live outside it, so no web request can reach them, even if a rewrite
  rule were wrong.
- **Laravel runs directly from the Git checkout.** `git pull` updates only files tracked by Git;
  `.env`, `vendor/`, uploads, logs and the model are ignored by Git, so a pull never touches them.
  Rolling back is just checking out an earlier commit (section 13).
- **`public_html` only receives build output**, through the publish script, which never deletes.
- `index.php` in `public_html` is a 6-line loader (template: `deploy/hostinger/index.php`). It
  `require`s Laravel's own `backend/public/index.php`, so Laravel upgrades never need it changed.
  If the Laravel folder is missing, it answers a plain `503 {"message":"Service temporarily
  unavailable."}` and reveals nothing.

> Hostinger usually puts the domain's web root at `~/domains/dineai.site/public_html` **[verify]**:
> open hPanel → Files → File Manager and note the exact folder. You never need to change the
> document root setting.

## 6. Same-domain routing and the .htaccess file

The rules live in **`frontend/public/.htaccess`** (Vite copies it into every build, and the publish
script installs it as `public_html/.htaccess`). They are evaluated top to bottom:

| # | Rule | Result |
| --- | --- | --- |
| 1 | `http://` or `www.` | `301` to `https://dineai.site` + same path (one canonical origin) |
| 2 | Any hidden path (`/.env`, `/.git/…`, `/.htaccess`), except `/.well-known/` | `403` |
| 3 | Source/backup/model files (`composer.json`, `*.sql`, `*.log`, `*.zip`, `*.joblib`, `*.md`, …) | `403` |
| 4 | Any `.php` (or other script) except `/index.php` | `403` (so nothing among the uploads can ever run) |
| 5 | `Authorization` header | Passed to PHP (API tokens) |
| 6 | `/api`, `/api/...`, `/sanctum/...`, `/up` | **Laravel** (`index.php`), always, before any React rule |
| 7 | `/storage/...` that doesn't exist | `404` (never the React page) |
| 8 | An existing file or folder | Served as it is (`index.html`, `assets/…`, `favicon.svg`) |
| 9 | `/assets/...` that doesn't exist | `404` (a stale chunk never receives HTML) |
| 10 | Everything else (`/explore`, `/restaurants/12`, `/admin/dashboard`, …) | `index.html` → React Router |

Plus: `DirectoryIndex index.html` (so `/` is React, never the PHP loader), `Options -Indexes` (no
folder listings), `-MultiViews`, `Cache-Control: no-cache` for `index.html`, one-year `immutable`
caching for hashed files in `assets/`, compression, and `nosniff` / `X-Frame-Options` /
`Referrer-Policy` / `Permissions-Policy` headers.

Why the API can never fall through to React: rule 6 sends `/api…` to Laravel **before** rules
8–10 run, and Laravel answers unknown API paths with a JSON `404`. Why there is no `/api/api/...`:
Laravel's routes are registered under `/api/...` and the loader is at the web root, so the path
reaches Laravel unchanged; the frontend's base URL is the origin only (`https://dineai.site`)
because its request paths already begin with `/api`. The build refuses a base URL with a path.

Laravel paths that exist only in development (`/docs` from Scribe, `/_boost`) are not installed on
the server (`composer install --no-dev`), so those addresses just show React's "not found" page.

The uploads folder gets a second `.htaccess` (`deploy/hostinger/storage.htaccess`, installed by the
backend script) that also refuses scripts and hidden files there.

> **hPanel "Force HTTPS".** The `.htaccess` already forces HTTPS. If you switch on hPanel's Force
> HTTPS, hPanel may add its own lines to `public_html/.htaccess`; the next frontend publish replaces
> the file with DineAI's version (a backup is kept), which is expected.

## 7. First deployment

Do these once, in order. Steps 7.1–7.3 are in hPanel; the rest is over SSH unless marked 💻.

### 7.1 Domain and SSL (hPanel)

1. Point `dineai.site` at Hostinger (hPanel → Domains). If the domain is registered elsewhere,
   use Hostinger's nameservers or the `A` record hPanel shows.
2. Add `www.dineai.site` too if hPanel offers it (the `.htaccess` redirects it to the bare domain).
3. hPanel → Security → SSL → install the free certificate for `dineai.site` (and `www`). Wait until
   it is **Active**. HTTPS is required: the session cookie is `Secure`.
4. hPanel → Advanced → PHP Configuration → **PHP 8.3**, the extensions from section 3, OPcache on.

### 7.2 SSH (hPanel)

hPanel → Advanced → SSH Access → **Enable**, then add your public key (section 4). Note the
host, port and username.

### 7.3 Database (hPanel)

hPanel → Databases → **MySQL Databases** → create a database and a user with a long random
password, with all privileges on that database. Hostinger prefixes the names with your account ID
(for example `u123456789_dineai`) **[verify]**. Keep the three values for step 7.7.

### 7.4 Give the server read access to GitHub

🖥️ Check the tools first:

```bash
php -v && composer --version && git --version && mysqldump --version
node -v    # optional; only for method A in section 9
```

**If the GitHub repository is private** (recommended way: a read-only *deploy key*):

```bash
ssh-keygen -t ed25519 -C "hostinger-dineai-deploy" -f ~/.ssh/github_dineai -N ""
cat ~/.ssh/github_dineai.pub          # copy this line
touch ~/.ssh/config && chmod 600 ~/.ssh/config
cat >> ~/.ssh/config <<'EOF'

Host github-dineai
    HostName github.com
    User git
    IdentityFile ~/.ssh/github_dineai
    IdentitiesOnly yes
EOF
ssh-keyscan -q github.com >> ~/.ssh/known_hosts
ssh-keygen -lf ~/.ssh/known_hosts | grep ED25519   # must show SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU (GitHub's published key)
```

The separate name `github-dineai` matters when the hosting account has other websites: their own
Git access to `github.com` keeps working unchanged.

On GitHub: repository → Settings → **Deploy keys** → Add deploy key → paste it, and leave
**"Allow write access" unchecked** (the server only ever reads). Then test it:
`ssh -T github-dineai` (it says you authenticated successfully).

**If the repository is public**, nothing is needed; use its `https://` address below.

### 7.5 Clone the repository (outside public_html)

💻 Your repository's owner and name: `git remote get-url origin`. For a private repository, the
address on the server is `git@github-dineai:<GITHUB-OWNER>/<REPOSITORY>.git` (the name from 7.4).

🖥️

```bash
cd ~
git clone git@github-dineai:<GITHUB-OWNER>/<REPOSITORY>.git dineai-src     # or the https:// address of a public repository
cd ~/dineai-src
git checkout main
git log -1 --oneline                   # the commit you are about to deploy
```

### 7.6 Server settings file

🖥️ The scripts read `~/.dineai-deploy.env`. Only `DINEAI_PUBLIC_HTML` is required: use the exact
folder you noted in section 5.

```bash
cat > ~/.dineai-deploy.env <<'EOF'
DINEAI_PUBLIC_HTML="$HOME/domains/dineai.site/public_html"
# Only if `php -v` is not 8.3:
# PHP_BIN=/opt/alt/php83/usr/bin/php
# COMPOSER_BIN="/opt/alt/php83/usr/bin/php /usr/local/bin/composer"
EOF
chmod 600 ~/.dineai-deploy.env
ls -la "$HOME/domains/dineai.site/public_html"   # must exist; note any default files Hostinger put there
```

### 7.7 Install PHP dependencies and create the production `.env`

🖥️

```bash
cd ~/dineai-src/backend
composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
php artisan package:discover
cp .env.production.example .env
chmod 600 .env
nano .env
```

In `nano`, fill in only these (everything else is already set for `https://dineai.site`):

| Variable | Value |
| --- | --- |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | From step 7.3 (`DB_HOST=localhost` on Hostinger **[verify]**) |
| `ADMIN_EMAIL` | Your administrator email (leave `ADMIN_PASSWORD` empty) |

Save with `Ctrl+O`, `Enter`, exit with `Ctrl+X`. Then generate the application key **once**:

```bash
php artisan key:generate --force
php artisan config:show app.env      # production
php artisan config:show app.debug    # false
php artisan db:show                  # connects; shows MariaDB/MySQL version and 0 tables
```

> **Hostinger disables PHP's `proc_open`, `exec` and `symlink`** (`php -r 'echo ini_get("disable_functions");'`).
> That is why Composer runs with `--no-scripts` followed by `php artisan package:discover`
> (Composer starts its scripts through `proc_open`), why `php artisan about` fails there (use
> `config:show`), and why the storage link is made with `ln -s` instead of `php artisan storage:link`.
> `deploy-backend.sh` already does all of this.

Keep a private copy of `APP_KEY` (for example in a password manager). Losing it signs everyone out;
leaking it means generating a new one.

The settings that make one-domain sign-in work, already in the template:

| Variable | Value | Why |
| --- | --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | No stack traces; production behaviour |
| `APP_URL` | `https://dineai.site` | Photo URLs; the only host Laravel answers (`TrustHosts`) |
| `FRONTEND_URL` | `https://dineai.site` | Redirects |
| `SANCTUM_STATEFUL_DOMAINS` | `dineai.site` | Requests from the site get a cookie session |
| `SESSION_DOMAIN` | `null` | Host-only cookies (never sent to subdomains) |
| `SESSION_SECURE_COOKIE` / `SESSION_SAME_SITE` | `true` / `lax` | Cookies only over HTTPS; not sent on cross-site POSTs |
| `CORS_ALLOWED_ORIGINS` | `https://dineai.site` | Same origin needs no CORS; no other site may call the API with cookies |
| `SESSION_DRIVER` / `CACHE_STORE` / `QUEUE_CONNECTION` | `database` / `database` / `sync` | No Redis or worker needed |
| `LOG_STACK` / `LOG_LEVEL` | `daily` / `warning` | `storage/logs/laravel-YYYY-MM-DD.log`, 14 days |
| `DINEAI_AI_ENABLED` / `DINEAI_AI_DRIVER` | `true` / `local` | Chatbot runs inside PHP |

### 7.8 Run the backend deployment script

🖥️

```bash
bash ~/dineai-src/deploy/hostinger/deploy-backend.sh
```

It shows what it will do and asks `Deploy now? [y/N]`. Then it backs up `.env` (and the database,
once one exists), runs `composer install --no-dev`, creates all tables with
`php artisan migrate --force` (28 migrations on an empty database), caches the configuration,
installs `public_html/index.php` and the `public_html/storage` link, and runs checks. Warnings that
`index.html` is missing and that the chatbot model is not installed are expected at this point.

### 7.9 Create the administrator

🖥️

```bash
cd ~/dineai-src/backend
php artisan db:seed --force
```

In production this creates **only** the 12 food categories and the administrator from
`ADMIN_EMAIL`. It prints a generated 20-character password **once**: store it in a password manager.
The `test@example.com` demo customer is never created in production. Running it again changes
nothing once an administrator exists. Afterwards remove the admin lines and refresh the cache:

```bash
sed -i -e 's/^ADMIN_EMAIL=.*/ADMIN_EMAIL=/' -e '/^ADMIN_PASSWORD=/d' .env
php artisan optimize
```

Never run other seeders, `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:wipe` on
production: they delete data.

### 7.10 Install the chatbot model

See section 11 (upload the bundle once, then one command).

### 7.11 Build and publish the frontend

Follow section 9 (method A if `node -v` works on the server, otherwise method B from Windows).

### 7.12 Remove hosting placeholders and verify

If Hostinger put a `default.php` or similar welcome page in `public_html`, delete it after the site
works (the scripts warn about it but never delete it themselves). Then run the checks in section 12.

### 7.13 Restaurants and menus

A fresh database has no restaurants (DineAI uses no fake data). Add them in the app:
Admin → Restaurants → Add (name, municipality, address, **coordinates** for the Explore Map, opening
hours, categories, photo) → Menu items → Users → Add restaurant owner (optional).

To copy restaurants from your development database instead, dump only `restaurants`, `menu_items`
and `food_category_restaurant` (with `owner_id` cleared), upload the matching photos from
`backend/storage/app/public/restaurants` and `…/menu-items` into the same folders on the server, and
review every row. **Never** import the development `users` table.

## 8. Future updates (the normal workflow)

### 💻 On your computer

```text
Make changes → test locally → feature branch → commit → push → Pull Request → review → merge into main
```

```powershell
git switch main
git pull origin main
git switch -c feat/short-description        # a new branch for the change
# … edit and test (RUNNING.md: php artisan test, npm run lint, npm run build) …
git status                                  # check that no .env or build output is listed
git add <the files you changed>
git commit -m "feat: short description"
git push -u origin feat/short-description
```

Open the Pull Request on GitHub, review it (look especially at new files in
`backend/database/migrations`), and **merge it into `main`**.

### 🖥️ On Hostinger

```text
Connect with SSH → deploy-backend.sh (backup, pull main, composer, migrate, caches) → publish the frontend if it changed → verify
```

```bash
ssh -p <SSH-PORT> <SSH-USER>@<SSH-HOST>         # 💻 (or: ssh dineai)

bash ~/dineai-src/deploy/hostinger/deploy-backend.sh
```

The script, step by step, stopping at the first error:

1. Checks PHP 8.3, the tools, the production `.env` (`APP_ENV=production`, `APP_DEBUG=false`,
   `APP_KEY` set, `https://` URL), that the checkout is on `main` and that **no tracked file was
   edited on the server** (it refuses rather than discard anything).
2. `git fetch` and lists the commits that will be deployed, **and any migration files** in them
   (it warns if an existing migration was modified). You confirm with `y`.
3. Saves `~/dineai-backups/env-<time>` and `~/dineai-backups/db-<time>.sql.gz` (`mysqldump`, using a
   private temporary option file so the password never appears on a command line).
4. `php artisan down` (the API answers 503 for about a minute; React pages keep loading).
5. `git pull --ff-only origin main` (never a merge, reset or force; it stops if histories diverged).
6. `composer install --no-dev --optimize-autoloader --no-interaction --no-scripts` and
   `php artisan package:discover` (Hostinger disables `proc_open`), then clears the cached
   config/routes/views (the application cache with login lockouts and chatbot conversations is kept).
7. `php artisan migrate --force` (only adds what is pending).
8. `php artisan optimize` (config, route, event and view caches).
9. Refreshes `public_html/index.php` and the `storage` link.
10. `php artisan up`, then checks: environment, chatbot model, `/up` → 200 and `/api/user` → 401.

If the update changed anything under `frontend/`, the script reminds you to publish the frontend
(section 9). Then verify (section 12).

What `git pull origin main` alone would **not** do (and why the script exists): it does not install
new Composer packages, run migrations, rebuild Laravel's caches (with a cached config Laravel
ignores `.env` and new config until `php artisan optimize` runs again), back anything up, or
publish the React build.

Options: `--backup-storage` (also archive uploads and the installed models), `--yes` (no prompt, e.g. when run
without a terminal), `--no-pull` (redeploy the checked-out commit; used for rollbacks),
`--skip-db-backup` (only if `mysqldump` is unavailable and you just took an hPanel backup).

## 9. Publishing the frontend: method A and method B

Both methods end with `publish-frontend.sh` on the server, which:

- refuses a build without `index.html`, `assets/`, or DineAI's one-domain `.htaccess`; one that
  contains a development address (`localhost:<port>`, `127.0.0.1`, `*.test`); one not built for
  `https://dineai.site`; or one containing PHP, `.env` or `node_modules`;
- backs up the current `index.html`, `.htaccess`, `assets/`, … to `~/dineai-backups/frontend-<time>.tgz`;
- copies `assets/` first and `index.html` **last** (renamed into place), so a visitor never gets a
  page whose scripts aren't uploaded yet;
- **deletes nothing**: the loader, the storage link and older assets stay.

### Method A: build on the server (only if `node -v` shows 20.19+ or 22.12+)

🖥️

```bash
cd ~/dineai-src/frontend
cp -n .env.production.example .env.production   # once; it already contains https://dineai.site
npm ci
npm run build
bash ~/dineai-src/deploy/hostinger/publish-frontend.sh
```

### Method B: build on Windows, upload with SCP

💻 In `C:\laragon\www\DineAI` (PowerShell):

```powershell
git switch main; git pull origin main            # build exactly what was deployed
powershell -ExecutionPolicy Bypass -File deploy\windows\build-frontend.ps1
powershell -ExecutionPolicy Bypass -File deploy\windows\upload-frontend.ps1 -SshUser <SSH-USER> -SshHost <SSH-HOST> -SshPort <SSH-PORT>
```

`build-frontend.ps1` checks Node.js, creates `frontend\.env.production` from the example if needed
(and refuses any other API address), runs `npm ci`, `npm run lint` and `npm run build`, and validates
`frontend\dist`. `upload-frontend.ps1` validates again, copies `dist` with `scp` into a **new** folder
`~/dineai-uploads/frontend-<time>` and runs `publish-frontend.sh` on it over `ssh` (it asks you to
confirm).

The same steps by hand, if you prefer:

```powershell
cd frontend
npm ci
npm run build
scp -P <SSH-PORT> -r dist <SSH-USER>@<SSH-HOST>:dineai-uploads/frontend-YYYYMMDD-HHMM
ssh -t -p <SSH-PORT> <SSH-USER>@<SSH-HOST> "bash ~/dineai-src/deploy/hostinger/publish-frontend.sh ~/dineai-uploads/frontend-YYYYMMDD-HHMM"
```

(`scp -r dist …` copies the folder including the hidden `.htaccess`; create `~/dineai-uploads` first
with `ssh … "mkdir -p ~/dineai-uploads"`.) Never upload `node_modules`, the `frontend` folder itself,
or an old `dist` built for another address: the publish script refuses those.

**Cleaning up old assets** (optional, after the new version has worked for a while): files in
`public_html/assets` that no longer appear in the current build are unused. List them with
`for f in ~/domains/dineai.site/public_html/assets/*; do [ -e ~/dineai-uploads/<latest>/assets/"$(basename "$f")" ] || echo "$f"; done`
and delete only those, after taking a fresh frontend backup. (Hostinger's shell has no `/dev/fd`,
so `comm <(…) <(…)` does not work there.)

**Explore Map services.** Road routes use the public OSRM demo server unless `VITE_ROUTING_URL` is
set (fair-use, no uptime guarantee; the build prints a reminder). Map tiles come from OpenStreetMap
and Esri. For heavy traffic, use your own or a commercial service and rebuild.

## 10. Sign-in, cookies and CSRF on one domain

DineAI uses Laravel **Sanctum's SPA cookie authentication** (unchanged; it was already the design):

1. The app calls `GET /sanctum/csrf-cookie`; Laravel sets the `XSRF-TOKEN` cookie and the session cookie.
2. axios (`withCredentials: true`, `withXSRFToken: true` in `frontend/src/lib/api.js`) sends the
   cookie and copies `XSRF-TOKEN` into the `X-XSRF-TOKEN` header on `POST /api/login`.
3. Laravel recognises requests from `dineai.site` as stateful (`SANCTUM_STATEFUL_DOMAINS`) and keeps
   the user signed in through the session cookie, also after a page refresh.

On one domain the cookies are **host-only** (`SESSION_DOMAIN=null`), `Secure`, `HttpOnly` (session)
and `SameSite=Lax`. CORS is not involved for the app's own requests. API tokens
(`POST /api/v1/tokens`, `Authorization: Bearer …`) keep working too; the `.htaccess` passes the
`Authorization` header to PHP.

| Symptom | Likely cause |
| --- | --- |
| HTTP **419** on login | Site opened under another host (e.g. `www` without the redirect), or HTTP instead of HTTPS, or a stale cached config (`php artisan optimize`) |
| Signed out after every refresh | `SANCTUM_STATEFUL_DOMAINS` doesn't match the address bar host |
| HTTP **400** on every API call | `APP_URL` host differs from the domain in the address bar (`TrustHosts`) |
| API calls go to the wrong address | The build was made with another `VITE_API_BASE_URL` (the publish script refuses those) |

### Optional: "Continue with Google"

The login and register card show a Google button only when the server has Google OAuth
credentials. Without them nothing changes: email and password sign-in keep working.

1. Google Cloud Console → APIs & Services → Credentials → **Create OAuth client ID**, type
   **Web application**. Authorised JavaScript origin: `https://dineai.site`. Authorised redirect
   URI: `https://dineai.site/api/auth/google/callback` (exactly; for local development also
   `http://localhost:5173/api/auth/google/callback`).
2. On the server, add to `~/dineai-src/backend/.env` (never commit these):
   `GOOGLE_CLIENT_ID=…`, `GOOGLE_CLIENT_SECRET=…`,
   `GOOGLE_REDIRECT_URI=https://dineai.site/api/auth/google/callback`.
3. Run `php artisan optimize` (the deploy script does this) and reload the login page.

Rules (`App\Http\Controllers\GoogleAuthController`): only verified Google emails are accepted; an
existing account with the same email is linked; otherwise a new **customer** account is created.
Administrators must use their password, and inactive accounts are refused. Every attempt appears
in **Admin → Authentication Logs** with the channel "Google".

## 11. Chatbot model and adaptive recommendations

The chatbot runs **inside Laravel** (`DINEAI_AI_DRIVER=local`): no Python and no extra process on
the server. The trained model is not in Git. The release in use:

| | |
| --- | --- |
| Folder on your computer | `dineai-ml\exports\intent-2d08430cfb6e\bundle` (6 files, about 12 MB) |
| Files | `manifest.json`, `model.json`, `vocab.json`, `weights.bin`, `nlp.json`, `selftest.json` |
| Release name after install | `intent-2d08430cfb6e--d9304bbd5c11` |
| `manifest.json` SHA-256 | `d9304bbd5c115489315bffd73456092ec1883c8efcb8f2f1afdca8e018ab76aa` |

💻 Upload **only the bundle folder** (never `dineai-ml\models` or the dataset):

```powershell
scp -P <SSH-PORT> -r dineai-ml\exports\intent-2d08430cfb6e\bundle <SSH-USER>@<SSH-HOST>:dineai-model-bundle
```

🖥️ Install it (checks every file's SHA-256, runs the 833-message self-test, which must match
Python's results exactly, then activates it atomically):

```bash
sha256sum ~/dineai-model-bundle/manifest.json         # must match the value above
cd ~/dineai-src/backend
php -d memory_limit=512M artisan dineai:model:install ~/dineai-model-bundle
php artisan dineai:model:status --verify
```

The model is stored in `backend/storage/app/intent-model` (outside `public_html`; the command
refuses any public folder) and survives every `git pull`. If it is missing or damaged, the chatbot
answers HTTP 503 and logs the reason; it never guesses. Other commands: `dineai:model:rollback`,
`dineai:model:activate <release>`, `dineai:model:prune --keep=3`. Optionally pin the release with
`DINEAI_MODEL_MANIFEST_SHA256=<hash above>` in `.env`, then `php artisan optimize`.

Memory: about 35 MB per request with the model loaded; the install self-test needs ~512 MB (hence
`-d memory_limit=512M`). With OPcache the model loads from a compiled cache.

### Adaptive recommendations: learned interests and the KNN model

Discover's ranking can adapt to each customer in two ways, on top of the content-based ranking
(saved preferences, budget, location, ratings). The chatbot always uses the content-based ranking
only.

| Layer | What it uses | Where it runs | Needs |
| --- | --- | --- | --- |
| Content-based | Saved preferences, budget, municipality, ratings, popularity | PHP, every request | Nothing (always on) |
| Learned interests | The customer's own searches, views, favorites, reviews (decayed, half-life 30 days) | PHP, updated live on every interaction | The migrations below; no model |
| Collaborative (KNN) | Customers with similar learned interests | PHP, from an installed model | A model trained offline in Python on enough real activity |

Rules that never change: eligibility, budget and municipality filters run first; the "% match" shown
is always the content-based match; learned interests get at most 20% of the rank and both signals
together at most 50%; a new customer gets exactly the content-based order; a KNN model is used only
after a person has recorded a **manual quality review** of it (passing the training gate is not
approval, and the server refuses to activate or serve an unreviewed model). A customer who **pauses
learning** gets the content-based order too: nothing new is collected for personalisation and what
was learned before is kept but not used until they resume. **Reset** permanently deletes what was
learned. Training exports never contain names, emails, user ids or search text, and leave out
customers who paused learning.

There is no Python, Node.js, queue worker or cron job on the server for any of this: learned
interests update inside the request that records an interaction, and KNN scores are computed per
request from the customer's live profile and the installed model.

#### First deployment of this feature

After the change is merged into `main`, deploy as usual (section 8). The script backs up the
database, then runs three **additive** migrations: new nullable columns on `customer_interactions`
(with a backfill of each event's municipality), the `user_behavior_scores` table, and
`user_preferences.behavior_learning_paused`. Nothing is dropped or rewritten.

🖥️ Then, once:

```bash
cd ~/dineai-src/backend
php artisan dineai:behavior:rebuild          # builds learned interests from the interactions already stored
php artisan dineai:knn:status                # expected: "Active release: none. Recommendations are content-based."
```

`dineai:behavior:rebuild` is safe to repeat (it recomputes every score from the stored events).
Leave `DINEAI_KNN_PSEUDONYM_KEY` **empty** on this first deployment: learned interests need no key,
KNN stays off, and nothing can be exported. The rest of this section (the key, the readiness check,
training, review, activation) starts only once the production KNN setup itself has been approved.
Publish the frontend (section 9): it adds the customer page **What DineAI learned**
(`/learned-preferences`, from the account menu) and the note on Discover. Then verify (section 12),
and sign in as a test customer: Discover loads, the learned-preferences page loads, and pausing then
resuming learning works.

Optional `.env` settings (each documented in `backend/.env.production.example`; run
`php artisan optimize` after any `.env` change):

| Setting | Default | Meaning |
| --- | --- | --- |
| `DINEAI_HYBRID_LEARNED_WEIGHT` | `0.20` | Most that learned interests can move the order. Capped at 0.20; `0` turns them off |
| `DINEAI_HYBRID_COLLABORATIVE_WEIGHT` | `0.25` | Most that the KNN model can move the order (max 0.50); `0` turns it off |
| `DINEAI_BEHAVIOR_HALF_LIFE_DAYS` | `30` | An interaction counts half as much after this many days. After changing it, run `dineai:behavior:rebuild` |
| `DINEAI_KNN_ENABLED` | `true` | `false` ignores any installed KNN model |
| `DINEAI_KNN_PSEUDONYM_KEY` | empty | Secret for training exports (below). Without it, learned interests still work and KNN stays off |
| `DINEAI_KNN_MANIFEST_SHA256` | empty | Optionally pin one KNN release |

#### The pseudonymisation secret (`DINEAI_KNN_PSEUDONYM_KEY`)

Each customer in a training export is replaced by an HMAC-SHA256 pseudonym keyed with this secret,
so only the server can link a pseudonym back to a customer. The server also uses it to recognise a
customer's own row in the model, and the evaluation uses it to find the customers it judges.

> **Only after the production KNN setup is approved.** Do not generate or configure this secret as
> part of a normal deployment. Without it, exports, the readiness check (`dineai:recommendations:evaluate`
> stops with "Refused: DINEAI_KNN_PSEUDONYM_KEY is not set …") and KNN scores are unavailable, while learned interests keep
> working.

🖥️ When approved, generate it **on the server** (64 hex characters) and add it to `~/dineai-src/backend/.env`:

```bash
cd ~/dineai-src/backend
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
nano .env          # add: DINEAI_KNN_PSEUDONYM_KEY=<the value printed above>
php artisan optimize
php artisan dineai:knn:status     # "Pseudonym key: set (key id ...)"
```

- Use a **different** value for every environment (local, staging, production). Never commit it, put
  it in `.env.example`, paste it into chat or email, or reuse another secret (such as `APP_KEY`).
- Keep a copy with your other server secrets (a password manager). If it is lost, nothing breaks:
  set a new one, then re-export and retrain.
- **Rotating** it (for example after a leak): set the new value, `php artisan optimize`, re-export,
  retrain and install. Until then `dineai:knn:status` reports a key mismatch and the active model is
  not used (recommendations stay content-based plus learned interests).
- At least 32 characters; shorter values are refused.

#### Is there enough data yet?

🖥️ Once the approved KNN setup has set the pseudonym key, at any time, without exporting anything
you keep:

```bash
cd ~/dineai-src/backend
php artisan dineai:recommendations:evaluate
```

It exports a temporary pseudonymised dataset under `storage/app/knn-datasets/`, runs the readiness
check, deletes the temporary export and writes a report to
`storage/app/recommendation-evaluations/<time>/report.md`. Exit code **3** with
**INSUFFICIENT_DATA** means: not enough real activity to train or to measure anything, so no numbers
are reported. Requirements (the same in Python and PHP, not lowerable for real data):

| Check | Required |
| --- | --- |
| Customers with 5+ interactions | 20 |
| Distinct dishes/restaurants with positive interest | 10 |
| Customers to judge in the validation window | 10 |
| Customers to judge in the test window | 10 |

Until these pass, skip the rest of this section, and never install or activate a model: Discover
keeps working with content-based ranking plus learned interests.

#### Training a model (💻 Windows) and evaluating it (🖥️ server)

The split used everywhere is time-based: events are ordered by time; the first 70% train, the next
15% validate (tuning), the last 15% test. "Relevant" items are dishes and restaurants a customer
newly showed interest in after the cut.

**1. 🖥️ Export the training data** (read-only on the database):

```bash
cd ~/dineai-src/backend
php artisan dineai:knn:export-dataset storage/app/knn-datasets/$(date +%F)
```

**2. 💻 Copy it to your computer** into the ignored folder `dineai-ml\recommender\datasets\`:

```powershell
scp -P <SSH-PORT> -r <SSH-USER>@<SSH-HOST>:dineai-src/backend/storage/app/knn-datasets/<date> dineai-ml\recommender\datasets\<date>
```

**3. 💻 Train:**

```powershell
cd dineai-ml
venv\Scripts\python -m recommender.train --dataset recommender\datasets\<date>
```

Exit code `0` = a bundle was exported; `3` = no bundle (insufficient data, or the model was worse
than the popularity baseline on held-out data; see `report.md`); `2` = refused (damaged or synthetic
dataset). The run folder `recommender\exports\<run>\` holds:

| Folder / file | Purpose |
| --- | --- |
| `report.md`, `report.json` | Readiness, chosen settings, held-out KNN metrics, the gate |
| `bundle\` | The installable model (trained on all the data) |
| `evaluation\bundle\` | Evaluation-only model, trained on history **before the test window**. Never installed (the server refuses it) |

**4. 💻 Upload both bundles:**

```powershell
scp -P <SSH-PORT> -r dineai-ml\recommender\exports\<run>\bundle <SSH-USER>@<SSH-HOST>:dineai-knn-bundle-<run>
scp -P <SSH-PORT> -r dineai-ml\recommender\exports\<run>\evaluation\bundle <SSH-USER>@<SSH-HOST>:dineai-knn-eval-<run>
```

**5. 🖥️ Compare content-based and hybrid Discover rankings** on the same split. This must run on
the server, because it needs the real customers' saved preferences and the catalog:

```bash
cd ~/dineai-src/backend
php -d memory_limit=512M artisan dineai:recommendations:evaluate storage/app/knn-datasets/<date> --knn-model=$HOME/dineai-knn-eval-<run>
cat storage/app/recommendation-evaluations/<time>/report.md
```

It replays the real Discover engine **as of the test cut** (popularity, ratings, favorites and clicks
only count what happened before it) and reports Precision, Recall, NDCG and hit rate at 5 and 10,
separately for restaurants and dishes and for customers with enough history and cold-start
customers, for four methods: popularity baseline, content-based, content + learned interests, and
hybrid (content + learned + KNN, using the evaluation model). Any group with fewer than 10 judged
customers is reported as insufficient data, without numbers. The report contains counts and
averages only: no customer, pseudonym or per-customer score. It refuses an evaluation model trained
on another dataset or split, a production bundle passed as `--knn-model`, a dataset exported with
another pseudonym key, and synthetic data.

> **Known limitation: today's saved preferences and catalog.** Only the interaction history is
> replayed as of the test cut (no future events leak in). Customers' saved preferences (favourite
> categories, budget, municipality) and the catalog (restaurants, dishes, prices, categories,
> listing status) are read as they are **today**, because their past versions are not stored. So a
> customer who changed their preferences after the cut is ranked with information from after the
> cut; dishes and restaurants added since can be recommended, and ones removed, delisted or repriced
> out of budget since cannot, even if the customer chose them in the test window. The popularity
> baseline ignores preferences and catalog rules, so the comparison with popularity is the most
> affected; content-based, learned and hybrid share the same snapshot, so comparing them with each
> other is fairer but still not exact. Treat the numbers as offline estimates, not predictions of
> live results: evaluate soon after exporting, and weigh any large recent change to preferences or
> the catalog in the review below. Every evaluated `report.md` repeats this before its numbers.

**6. Manual quality review (mandatory).** A bundle that passed the training gate is **not**
approved. A person must review both reports and approve the release before it can be activated;
the server enforces this (`dineai:knn:activate` refuses a release with no recorded review, and the
runtime refuses to serve one). Approve only if **all** of these hold:

- [ ] `report.md` from training says **exported** and is not marked synthetic.
- [ ] The evaluation report says **evaluated**, with at least one evaluated group for customers with
      enough history.
- [ ] The hybrid-versus-content-based NDCG@10 differences (shown by `dineai:knn:activate` before
      it asks you to confirm) are what you expect. A hybrid below content-based is never approvable.
- [ ] The known limitation above was considered (for example no big catalog or preference change
      since the export), and nothing in either report looks surprising (for example a group much
      smaller than expected).

If any box is unchecked, don't approve. Nothing changes for customers; try again with more data.
The server also refuses a review whose evaluation report is not **evaluated**, did not evaluate the
hybrid, has no evaluated group of customers with enough history, shows the hybrid ranking worse
than content-based (lower NDCG@10) in any evaluated group, or evaluated a different dataset than
the one the bundle was trained on. Those are minimum checks; the judgement is yours.

**7. 🖥️ Install, record the review and activate:**

```bash
cd ~/dineai-src/backend
php artisan dineai:knn:install ~/dineai-knn-bundle-<run>   # SHA-256 + self-test against Python; does NOT activate
php artisan dineai:knn:activate <release printed above> \
    --reviewed-by="<your name>" \
    --evaluation-report=storage/app/recommendation-evaluations/<time>/report.json
php artisan dineai:knn:status --verify
```

`dineai:knn:activate` lists the review items and asks you to confirm them. Answer `yes` only if you
completed the review. It cannot be confirmed with `--no-interaction`, so no script can approve a
model. It then records the review (who, when, the SHA-256 of the evaluation report, the dataset, and
the hybrid-versus-content differences) in `storage/app/recommendation-model/reviews/<release>.json`,
re-verifies the release and activates it. `--notes="…"` adds a comment to the record.

The install refuses tampered files, bundles that failed the training gate, synthetic (test) bundles,
evaluation-only bundles, and any bundle whose PHP results differ from Python's self-test. Releases
live in `backend/storage/app/recommendation-model` (outside `public_html`, survives `git pull`),
separate from the chatbot model. Sign in as a test customer and check that Discover loads.

**8. Clean up.** The dataset is pseudonymised personal data:

```bash
rm -r ~/dineai-src/backend/storage/app/knn-datasets/<date> ~/dineai-knn-eval-<run>   # 🖥️
php artisan dineai:knn:prune --keep=3                                                # keeps the 3 newest releases
```

```powershell
Remove-Item -Recurse dineai-ml\recommender\datasets\<date>                           # 💻
```

Keep the two `report.md` files and the evaluation `report.json` (they contain no personal data)
next to the review record, as the evidence for why the model was approved.

#### Retraining

Retrain (steps 1–8 again) when activity has grown noticeably (for example 50% more active customers
since the last model), at least every few months while the site is active, after rotating
`DINEAI_KNN_PSEUDONYM_KEY`, and after changing the behaviour weights or the half-life (run
`dineai:behavior:rebuild` first). A new install keeps the previous releases, so rollback stays one
command. Between retrainings nothing needs to run: the installed model scores each customer's live,
continuously updated profile.

#### Rollback and switching off

| Situation | 🖥️ What to do |
| --- | --- |
| The newly installed model looks wrong | `php artisan dineai:knn:rollback` (re-verifies, then activates the previous release) |
| Go back to no KNN at all | `php artisan dineai:knn:rollback --off` (content-based + learned interests) |
| Activate a specific installed release | `php artisan dineai:knn:status` lists them with their reviewer; `php artisan dineai:knn:activate <release>` (a release never reviewed needs the review options of step 7) |
| Switch KNN off without touching releases | `DINEAI_KNN_ENABLED=false` (or `DINEAI_HYBRID_COLLABORATIVE_WEIGHT=0`) in `.env`, then `php artisan optimize` |
| Switch learned interests off | `DINEAI_HYBRID_LEARNED_WEIGHT=0` in `.env`, then `php artisan optimize` |
| Roll back the code itself | Section 13. The migrations only add columns and a table; **leave them in place** (do not run `migrate:rollback` on production). Older code ignores them |

None of these deletes customers' learned interests. To restore the model folder from a backup, use
the `storage-<time>.tgz` made by `deploy-backend.sh --backup-storage` (it now includes
`storage/app/recommendation-model`).

#### Hostinger Premium notes

- **No Python or Node.js on the server**: training happens only on your computer; the server only
  exports data, evaluates and serves the model in PHP. No new PHP extensions or Composer packages.
- **Disabled functions** (`proc_open`, `exec`): none of these commands use them.
- **No cron job, queue worker or background process** is needed.
- **Memory**: Discover with a model loaded needs only a few MB more per request; the KNN bundle is
  small (kilobytes to a few MB). Give `dineai:recommendations:evaluate` and `dineai:knn:install` more
  room with `php -d memory_limit=512M artisan …` if they stop with "Allowed memory size exhausted".
  **[verify]** your plan's PHP memory limit in hPanel → Advanced → PHP Configuration.
- **CPU and process limits**: the evaluation runs the Discover engine three or four times per judged
  customer. With today's data it takes seconds; with hundreds of customers it can take a few minutes.
  Run it outside busy hours. **[verify]** the plan's CPU/entry-process limits in hPanel if a command
  is killed.
- **Disk and inodes**: datasets live in `backend/storage/app/knn-datasets/` until you delete them;
  models in `backend/storage/app/recommendation-model/` (one folder per release, pruned with
  `dineai:knn:prune`); reports in `backend/storage/app/recommendation-evaluations/`. All are outside
  `public_html` and ignored by Git; the export and evaluate commands refuse public folders.
- **Backups**: the database dump made by every deployment includes the learned interests
  (`user_behavior_scores`); `--backup-storage` adds the installed models.

## 12. Verifying the live site

💻 Automatic, read-only checks (sends only GET requests, signs in nowhere):

```powershell
powershell -ExecutionPolicy Bypass -File deploy\windows\verify-production.ps1
```

It checks:
- **React:** `/`, `/explore`, `/restaurants/12`, `/admin/dashboard` and `/login` return React.
- **Assets:** they are cached as `immutable`, and a missing asset returns 404.
- **Laravel:** `/up`, `/api/user` (401 JSON), `/api/v1/user`, and an unknown `/api/...` path (404
  JSON, never React) are answered by Laravel, and `/sanctum/csrf-cookie` sets a `Secure` cookie with
  no Domain attribute.
- **Refused:** `/.env`, `/.git/config`, `/composer.json`, `/vendor/autoload.php`, `/storage/*.php` and
  similar private paths.
- **Redirects and HSTS:** `http://` and `www` redirect, and API responses carry HSTS.

To test the server **before** DNS points at it, add `-ConnectTo <SERVER-IP>:443`.

🖥️ On the server:

```bash
cd ~/dineai-src/backend
php artisan config:show app.env          # production (`about` needs proc_open, disabled on Hostinger)
php artisan migrate:status               # every migration "Ran"
php artisan dineai:model:status --verify
tail -n 50 storage/logs/laravel-$(date +%F).log
```

In a browser (desktop and phone, over HTTPS):

- [ ] Register a customer, choose food preferences, sign out, sign in again; reload: still signed in.
- [ ] Wrong passwords lock that email for 2 minutes; another email still works.
- [ ] Discover, Restaurants (filters, search), restaurant details, favorites, reviews.
- [ ] Explore Map: tiles, pins, "Use my current location", a road route.
- [ ] Chatbot: "cheap seafood in Pinamalayan", "magkano ang pagkain dito?".
- [ ] Owner: dashboard, restaurant edit with a photo upload (the photo shows at `/storage/...`), menu.
- [ ] Admin: dashboard, restaurants, owners, users, review moderation, categories, activity log.
- [ ] Reload on a deep link such as `/admin/dashboard`; no errors in the browser console.
- [ ] Sign out; the protected pages send you to sign-in.

## 13. Backups, rollback and failed deployments

### What is backed up, and where

| What | When | File in `~/dineai-backups` |
| --- | --- | --- |
| Production `.env` | Every backend deployment | `env-<time>` (contains secrets: the folder is `chmod 700`) |
| Database | Every backend deployment | `db-<time>.sql.gz` |
| Uploaded photos + chatbot and KNN models | `deploy-backend.sh --backup-storage` | `storage-<time>.tgz` |
| Published frontend | Every frontend publish | `frontend-<time>.tgz` |
| Deployed commits | Every backend deployment | `deploy-history.log` (`<time> <previous> -> <new>`) |

Manual backups, any time:

```bash
cd ~/dineai-src/backend
php artisan db:show                                     # confirms the database name
mysqldump --no-tablespaces --single-transaction -u <DB-USER> -p <DB-NAME> | gzip > ~/dineai-backups/db-manual-$(date +%F-%H%M).sql.gz
tar czf ~/dineai-backups/uploads-$(date +%F-%H%M).tgz -C ~/dineai-src/backend storage/app/public
```

Download backups regularly (💻 `scp -P <SSH-PORT> <SSH-USER>@<SSH-HOST>:dineai-backups/db-<time>.sql.gz .`);
hPanel's own backups are a second copy, not the only one. Delete old backups yourself when you no
longer need them: the scripts never delete anything.

### Rolling back the backend code

🖥️ `deploy-history.log` and the script's last line show the previous commit.

```bash
tail -n 5 ~/dineai-backups/deploy-history.log
git -C ~/dineai-src checkout --detach <PREVIOUS-COMMIT>
bash ~/dineai-src/deploy/hostinger/deploy-backend.sh --no-pull
```

This redeploys the older code (with a fresh backup first) and keeps all data. Migrations are not
undone: DineAI's migrations only add tables, columns and indexes, so older code keeps working with
the newer schema. Avoid `migrate:rollback` on live data unless you have read that migration's `down()`.

When the problem is fixed on GitHub (merged into `main`), return to normal updates:

```bash
git -C ~/dineai-src checkout main
bash ~/dineai-src/deploy/hostinger/deploy-backend.sh
```

(While the checkout is on an older commit, the normal command refuses to run and tells you this.)

### Rolling back the frontend

```bash
tar xzf ~/dineai-backups/frontend-<time>.tgz -C ~/domains/dineai.site/public_html
```

The backup includes the previous `sw.js`. Browsers notice that it differs from the one they have,
install it and drop the newer build's cache, so installed apps follow the rollback by themselves.

### If a deployment fails

The script stops at the first error and prints what failed. If it stopped after maintenance mode
started, it also prints the three ways out, and nothing has been deleted:

1. Fix the cause (for example a missing PHP extension) and run the script again, or
2. roll back the code as above (`checkout --detach <previous>` + `--no-pull`), or
3. bring the current state back online: `cd ~/dineai-src/backend && php artisan up`.

### Restoring a database backup (last resort)

> ⚠️ **Restoring a dump replaces the whole database with its contents.** Everything written after
> the dump (new users, reviews, favorites, restaurant edits, activity logs) is **lost**. Only restore
> when the current data is genuinely broken, and take a fresh backup of the current state first so
> you can change your mind.

```bash
cd ~/dineai-src/backend
mysqldump --no-tablespaces --single-transaction -u <DB-USER> -p <DB-NAME> | gzip > ~/dineai-backups/db-before-restore-$(date +%F-%H%M).sql.gz
php artisan down
gunzip < ~/dineai-backups/db-<time>.sql.gz | mysql -u <DB-USER> -p <DB-NAME>
php artisan migrate:status          # if the dump is older than the code, pending migrations show here
php artisan up
```

### Restoring `.env` or uploads

```bash
cp ~/dineai-backups/env-<time> ~/dineai-src/backend/.env && chmod 600 ~/dineai-src/backend/.env && php artisan optimize
tar xzf ~/dineai-backups/storage-<time>.tgz -C ~/dineai-src/backend      # restores photos/model files from that time
```

### Foreign keys to know about

The admin screens **archive** restaurants and **suspend** users; nothing in the app hard-deletes
them. Deleting rows directly in phpMyAdmin cascades: deleting a **restaurant owner's user** deletes
**their restaurant** (`restaurants.owner_id` is `ON DELETE CASCADE`) with its menu, favorites, reviews
and ROI records; deleting another user deletes their preferences, favorites and reviews. Suspend
accounts or reassign restaurants in the admin screens instead.

## 14. Troubleshooting

| Problem | Check |
| --- | --- |
| `/explore` reload shows 404 | `public_html/.htaccess` missing or not DineAI's (`head -1` must say "DineAI on ONE domain"); publish the build again |
| `/api/...` returns the React page | Same as above (rule 6 missing) |
| `/api/...` returns `503 Service temporarily unavailable` (plain) | The loader can't find Laravel: run `deploy-backend.sh` (it rewrites `public_html/index.php`) |
| `/api/...` returns 503 with Laravel's maintenance message | A deployment stopped in maintenance mode: section 13 |
| HTTP 500 | `tail storage/logs/laravel-$(date +%F).log`; check PHP 8.3 + extensions; `php artisan optimize` after `.env` edits |
| Photos don't show | `ls -la ~/domains/dineai.site/public_html/storage` must be a link to `…/backend/storage/app/public` **[verify symlinks]** |
| `The Process class relies on proc_open, which is not available` | Hostinger disables `proc_open`: run Composer with `--no-scripts`, then `php artisan package:discover`; use `config:show` instead of `about` (section 7.7) |
| `composer install` fails with "Class Knuckles\Scribe…" | You are on code older than the fix in `config/scribe.php`; update to current `main` |
| Chatbot answers 503 | `php artisan dineai:model:status --verify` names the problem; section 11 |
| Verification says HSTS is missing | Laravel didn't see the request as HTTPS: usually a CDN/proxy in front of the site (hPanel → CDN **[verify]**). See `TRUSTED_PROXIES` in section 15 |
| Login 419 / logged out on refresh | Section 10 |
| `deploy-backend.sh` says tracked files changed | Someone edited code on the server. `git diff` shows what; save anything needed, then `git checkout -- <file>` yourself. Code changes go through GitHub |
| `deploy-backend.sh` says history diverged | The server has commits not on GitHub, or `main` was rewritten. Investigate with `git log --oneline --graph HEAD origin/main`; never force |

## 15. Security checklist

- [ ] `public_html` contains only: the React build, `.htaccess`, `index.php` (loader) and `storage` (link).
- [ ] `.env` is `chmod 600`, never committed, never inside `public_html`. `APP_DEBUG=false`.
- [ ] `ADMIN_PASSWORD` removed from `.env` after seeding; the admin password is in a password manager.
- [ ] The GitHub deploy key is read-only; your Windows SSH private key never leaves your computer.
- [ ] SSL active; `http://` and `www` redirect to `https://dineai.site` (section 12 checks it).
- [ ] `verify-production.ps1` passes: private files refused, API never falls through to React.
- [ ] `~/dineai-backups` is `chmod 700` and downloaded regularly.
- [ ] `TRUSTED_PROXIES` stays empty unless a CDN/proxy sits in front of the site (then its exact IP
      ranges, never `*`); otherwise every visitor appears to share the proxy's IP for rate limits.

## 16. Script reference

| Script | Where it runs | Changes | Never does |
| --- | --- | --- | --- |
| `deploy/hostinger/deploy-backend.sh` | 🖥️ Hostinger | Backups, code (`git pull --ff-only`), `vendor/`, migrations, caches, `public_html/index.php`, `public_html/storage` link | Edit `.env`, delete uploads, `migrate:fresh`/`reset`/`rollback`, `db:wipe`, `db:seed`, force-push/reset Git |
| `deploy/hostinger/publish-frontend.sh [dir]` | 🖥️ Hostinger | `public_html` build files (after a backup) | Delete files; touch `index.php` or `storage` |
| `deploy/windows/build-frontend.ps1` | 💻 Windows | `frontend\node_modules`, `frontend\dist`, `frontend\.env.production` (once) | Contact the server |
| `deploy/windows/upload-frontend.ps1` | 💻 Windows | A new `~/dineai-uploads/frontend-<time>` folder, then runs the publish script | Store your credentials |
| `deploy/windows/verify-production.ps1` | 💻 Windows (any computer) | Nothing (GET requests only) | Sign in or write data |

All scripts stop at the first failing command and print what to do next. Server settings:
`~/.dineai-deploy.env` (`DINEAI_PUBLIC_HTML` required; optional `DINEAI_REPO`, `DINEAI_BRANCH`,
`DINEAI_BACKUP_DIR`, `DINEAI_SITE_URL`, `PHP_BIN`, `COMPOSER_BIN`).

## 17. Installable app (PWA)

DineAI can be installed on phones and computers as an app. Nothing about the hosting changes:
the PWA files are ordinary static files in the React build, published by the same scripts.

| File (in `public_html`) | Source | Purpose |
| --- | --- | --- |
| `manifest.webmanifest` | `frontend/public/` | App name, icons, colours, `display: standalone`, `start_url: /login` |
| `sw.js` | generated by `npm run build` (`frontend/pwa/vite-plugin.js` from `frontend/pwa/service-worker.js`) | Service worker: offline page and caching of build files |
| `offline.html` | `frontend/public/` | Shown when a page can't load because there is no connection |
| `icons/*.png`, `apple-touch-icon.png` | `frontend/public/` (rendered from `frontend/pwa/icons/*.svg` by `node pwa/generate-icons.js`) | Install icons (192, 512, maskable, Apple) |

**Deploying.** Nothing extra: build and publish the frontend as usual (section 9). The build
check and `publish-frontend.sh` refuse a build without these files, and `verify-production.ps1`
checks them live. The `.htaccess` serves them as real files (before the React fallback), gives
`.webmanifest` its MIME type and sends `Cache-Control: no-cache` for `sw.js`, the manifest and
`offline.html`. No Laravel, database or `.env` change is needed. Service workers require HTTPS,
which the site already enforces.

**What the service worker caches, and what it never touches.**

- Pages are always loaded from the network, so a new deployment shows up on the next page load.
  Only when the network fails does the worker answer with `offline.html`.
- `/assets/*` (file names contain a content hash) are cached once used; the offline page, icons
  and manifest are cached when the worker installs.
- Never handled, always the network exactly as without a worker: every non-GET request,
  `/api/*`, `/sanctum/*`, `/up`, `/storage/*` and other origins (map tiles, routing). No API
  response, personal data, cookie, token or CSRF exchange is ever stored, and nothing is queued to
  be sent later. Offline, the app says so and reports submissions as not sent.

**Updates.** Every build produces a different `sw.js` (its version is a hash of the build). A
browser installs the new worker on the next visit (installed apps also check when they come back
to the foreground, at most every 30 minutes), deletes the old cache, and an open page shows "A new
version of DineAI is available" with a Reload button.

**Installing.**

- Android (Chrome, Edge, Samsung Internet): menu → *Install app* / *Add to Home screen*, or the
  app's own *Install app* button (landing page, or the account menu after signing in).
- iPhone / iPad: in Safari, Share → *Add to Home Screen* → *Add*. The app's *Install app* button
  shows these steps.
- Desktop Chrome / Edge: the install icon in the address bar, or the *Install app* button.

**Emergency switch-off.** If the service worker ever had to be removed, publish this as `sw.js`
(it deletes DineAI's caches and unregisters itself; the site then works as a normal website), and
remove `registerServiceWorker()` from `frontend/src/main.jsx` before the next build:

```js
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    for (const name of await caches.keys()) if (name.startsWith('dineai-')) await caches.delete(name);
    await self.registration.unregister();
  })());
});
```
