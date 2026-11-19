# Running DineAI locally (Windows + Laragon)

DineAI is two applications that talk over local HTTP, plus the Python project that trains
the chatbot's intent model:

```
React (frontend, :5173) ──/api──▶ Laravel (backend, :8000) ──▶ MySQL (Laragon, :3306)
                                        │
                                        └── trained intent model, run in PHP
                                            (storage\app\intent-model, exported from dineai-ml)
```

- **React** only talks to Laravel (through the Vite dev proxy).
- **Laravel** owns authentication, the database, conversation memory, recommendations
  and the wording of every reply. For each chat message it runs the trained intent model
  itself and gets the intent, entities (budget, town, food, cuisine, dietary needs) and
  language, exactly as scikit-learn would.
- **dineai-ml (Python)** trains the model and exports it for Laravel. It is not needed
  while the app runs.

**No Python at runtime by default.** With `DINEAI_AI_DRIVER=local` (the default) Laravel
runs the trained model from a bundle exported by `dineai-ml/export_model.py` and installed
with `php artisan dineai:model:install` (see "Trained model inside Laravel" below). The
optional Python AI service (`dineai-ml/service`, :8010) is only used with
`DINEAI_AI_DRIVER=service`.

If the model (or, with the `service` driver, the AI service) is unavailable, the chatbot
answers HTTP 503 with "The DineAI assistant is temporarily unavailable" and logs the cause.
It does not fall back to rules. Only `DINEAI_AI_ENABLED=false` selects the rule-based
interpreter (the reply metadata then says `analyzer: "rules"` and the chat shows a notice).

## Trained model inside Laravel (PHP inference)

```powershell
# 1. Export the trained model (reads models\dineai_intent_model.joblib, never changes it).
#    Refuses to finish unless the exported files reproduce scikit-learn on every message.
cd C:\laragon\www\DineAI\dineai-ml
venv\Scripts\python export_model.py            # --force to replace an existing export

# 2. Install it: SHA-256 check + self-test against Python's outputs, then atomic activation.
cd C:\laragon\www\DineAI\backend
php artisan dineai:model:install ..\dineai-ml\exports\<version>\bundle

php artisan dineai:model:status --verify       # active release, integrity, self-test
php artisan dineai:model:activate <release>    # switch releases (re-verified first)
php artisan dineai:model:rollback              # back to the previous release
php artisan dineai:model:prune --keep=3        # delete old releases (active/previous kept)
```

Releases live in `backend\storage\app\intent-model` (not web-accessible, ignored by git).
On a server, upload only the `bundle` folder and run the same `install` command.

## One-time setup

```powershell
# Python environment (training, export, and the optional AI service)
cd C:\laragon\www\DineAI\dineai-ml
python -m venv venv
venv\Scripts\python -m pip install -r requirements.txt

# The production model, if models\dineai_intent_model.joblib is missing
venv\Scripts\python build_dataset.py      # only if dataset\intents_final.csv is missing
venv\Scripts\python preprocess_data.py
venv\Scripts\python train_model.py
```

In `backend\.env` (already set on this machine):

```
DINEAI_AI_ENABLED=true
DINEAI_AI_DRIVER=local        # "service" = ask the Python AI service instead

# Only used with DINEAI_AI_DRIVER=service:
DINEAI_AI_URL=http://127.0.0.1:8010
DINEAI_AI_TOKEN=<any long random string; the AI service must get the same value>
DINEAI_AI_TIMEOUT=3
```

## Start everything

Start **MySQL** in Laragon first, then from `C:\laragon\www\DineAI`:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-dineai.ps1
```

It opens a window for Laravel and one for the frontend, skips any service whose port is
already in use, and reports whether a verified model release is active. With
`DINEAI_AI_DRIVER=service` it also starts the Python AI service (passing the token from
`backend\.env`) and waits for the model to load.

### Or start each service yourself (two terminals)

```powershell
# Terminal 1 - Laravel API
cd C:\laragon\www\DineAI\backend
php artisan serve --host=127.0.0.1 --port=8000

# Terminal 2 - React frontend
cd C:\laragon\www\DineAI\frontend
npm run dev

# Only with DINEAI_AI_DRIVER=service - Python AI service
cd C:\laragon\www\DineAI\dineai-ml
$env:DINEAI_AI_TOKEN = "<value of DINEAI_AI_TOKEN in backend\.env>"
venv\Scripts\python -m uvicorn service.app:app --host 127.0.0.1 --port 8010
```

Open http://localhost:5173, sign in as a customer and open **Assistant**.

## Checks

```powershell
cd C:\laragon\www\DineAI\backend
php artisan dineai:model:status --verify   # active model release, checksums, self-test
php artisan test                           # Laravel tests, incl. PHP/Python parity on every
                                           # exported message (needs an export, else skipped)
cd C:\laragon\www\DineAI\dineai-ml
venv\Scripts\python -m unittest tests.test_service -v

Invoke-RestMethod http://127.0.0.1:8010/health   # only with DINEAI_AI_DRIVER=service
```

`dineai-ml\tests\e2e_chatbot.py` runs the full React-API → Laravel → AI → MySQL
scenario. It creates a restaurant and menu items through the admin API, so run it only
against a **copy** of the database (see its docstring), never against `dineai`.

## Notes

- Restaurants, menus, prices, ratings and availability are read from MySQL on every
  message, so anything added or edited in the admin/owner pages is used immediately.
  The model never needs retraining for new restaurants or dishes.
- The chatbot never stores what customers type. Laravel's cache keeps only the
  structured search (town, budget, food, IDs of restaurants shown) per conversation for
  6 hours; chat history lives in the customer's own browser.
- Performance tip: enable OPcache in Laragon's `php.ini`. Most of each reply's time is
  Laravel booting on `php artisan serve`, not the AI model (about 15 ms per message).

## Production notes (Hostinger shared hosting, one domain)

The complete step-by-step procedure is in [DEPLOYMENT.md](DEPLOYMENT.md); the notes below
are a summary.

- **One domain:** `https://dineai.site` serves the React build, and `https://dineai.site/api`,
  `/sanctum/csrf-cookie` and `/up` are answered by Laravel. `public_html` holds only the
  React build, its `.htaccess` (from `frontend\public\.htaccess`), a small `index.php`
  loader (`deploy\hostinger\index.php`) and a `storage` link. The Laravel code, `vendor`,
  `.env`, `storage` and the model stay in the Git checkout outside `public_html`.
- **Updates:** merge into `main` on GitHub, then over SSH run
  `bash ~/dineai-src/deploy/hostinger/deploy-backend.sh` (backups, `git pull --ff-only`,
  `composer install --no-dev`, `migrate --force`, `optimize`) and publish the React build with
  `deploy/hostinger/publish-frontend.sh` (built on the server, or on Windows with
  `deploy\windowsuild-frontend.ps1` + `upload-frontend.ps1`).
- **No Python on the server.** Keep `DINEAI_AI_DRIVER=local`. Upload only
  `dineai-ml\exports\<version>undle` (outside the web root) and run
  `php artisan dineai:model:install <path to bundle>` over SSH. Releases live in
  `storage/app/intent-model`; never upload `dineai-ml\models` (the `.joblib` files).
- PHP 8.3 with the `intl` and `mbstring` extensions (the model's text normalisation needs
  them) and OPcache. No queue worker or cron job is needed: nothing is queued or scheduled.
- `.env`: start from `backend\.env.production.example` (already set for `https://dineai.site`:
  `APP_URL`, `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS=dineai.site`, `SESSION_DOMAIN=null`).
  Never `migrate:fresh`. Outside `local`/`testing`, `db:seed` creates only the food
  categories and the administrator, never the `test@example.com` demo customer.
- `frontend\.env.production` sets `VITE_API_BASE_URL=https://dineai.site` (origin only: the
  request paths already start with `/api`). `npm run build` refuses a missing, local, plain
  HTTP or path-carrying value.
- The Explore Map's road routing defaults to the public OSRM demo server, and the map
  tiles to public tile servers. Both are fair-use only; set `VITE_ROUTING_URL` to an OSRM
  server you control before real traffic.
