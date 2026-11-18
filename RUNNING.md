
# Running DineAI locally (Windows + Laragon)

DineAI is three separate applications that talk over local HTTP:

```
React (frontend, :5173) ──/api──▶ Laravel (backend, :8000) ──▶ MySQL (Laragon, :3306)
                                        │
                                        └──POST /analyze──▶ Python AI service (dineai-ml, :8010)
```

- **React** only talks to Laravel (through the Vite dev proxy).
- **Laravel** owns authentication, the database, conversation memory, recommendations
  and the wording of every reply. It calls the AI service for each chat message.
- **Python AI service** loads the trained intent model once and returns the intent,
  entities (budget, town, food, cuisine, dietary needs) and language of a message.
  It is stateless and never touches the database.

**Default since the PHP inference work: no Python at runtime.** With `DINEAI_AI_DRIVER=local`
(the default) Laravel runs the same trained model itself, from a bundle exported by
`dineai-ml/export_model.py` and installed with `php artisan dineai:model:install`
(see "Trained model inside Laravel" below). The Python service is then only needed for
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
# Python environment for the AI service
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
DINEAI_AI_URL=http://127.0.0.1:8010
DINEAI_AI_TOKEN=<any long random string; the AI service must get the same value>
DINEAI_AI_TIMEOUT=3
```

## Start everything

Start **MySQL** in Laragon first, then from `C:\laragon\www\DineAI`:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-dineai.ps1
```

It opens one window per service, skips any service whose port is already in use, passes
the token from `backend\.env` to the AI service, and waits for the model to load.

### Or start each service yourself (three terminals)

```powershell
# Terminal 1 - Python AI service
cd C:\laragon\www\DineAI\dineai-ml
$env:DINEAI_AI_TOKEN = "<value of DINEAI_AI_TOKEN in backend\.env>"
venv\Scripts\python -m uvicorn service.app:app --host 127.0.0.1 --port 8010

# Terminal 2 - Laravel API
cd C:\laragon\www\DineAI\backend
php artisan serve --host=127.0.0.1 --port=8000

# Terminal 3 - React frontend
cd C:\laragon\www\DineAI\frontend
npm run dev
```

Open http://localhost:5173, sign in as a customer and open **Assistant**.

## Checks

```powershell
Invoke-RestMethod http://127.0.0.1:8010/health        # AI service + model details

cd C:\laragon\www\DineAI\backend;  php artisan test   # Laravel tests (AI calls are faked)
cd C:\laragon\www\DineAI\dineai-ml; venv\Scripts\python -m unittest tests.test_service -v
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
