#!/usr/bin/env bash
#
# DineAI: update the Laravel backend on Hostinger from GitHub's main branch.
#
#   RUN ON THE HOSTINGER SERVER, over SSH:   bash ~/dineai-src/deploy/hostinger/deploy-backend.sh
#
# What it does, in order (it stops at the first failure):
#   1. Pre-flight checks: tools, PHP >= 8.3, production .env, clean Git checkout on main.
#   2. Shows the commits (and migration files) that will be deployed, and asks to continue.
#   3. Backs up the production .env and the database (mysqldump) into $DINEAI_BACKUP_DIR.
#   4. Maintenance mode on (php artisan down).
#   5. git pull --ff-only origin main   (never a merge, reset or force).
#   6. composer install --no-dev --optimize-autoloader.
#   7. php artisan migrate --force      (additive; never fresh/refresh/reset/rollback).
#   8. php artisan optimize             (config, route, event and view caches).
#   9. Installs/refreshes public_html/index.php (Laravel loader) and the /storage link.
#  10. Maintenance mode off, then health and chatbot model checks.
#
# It never runs migrate:fresh/refresh/reset/rollback, db:wipe or db:seed, never deletes
# uploads, and never edits backend/.env (it only backs it up and chmods it 600).
#
# Settings come from ~/.dineai-deploy.env (see DEPLOYMENT.md, "Server settings file"):
#   DINEAI_PUBLIC_HTML   required: the domain's document root (shown in hPanel's File Manager)
#   DINEAI_REPO          default: the Git checkout this script is in
#   DINEAI_BRANCH        default: main
#   DINEAI_BACKUP_DIR    default: ~/dineai-backups
#   PHP_BIN              default: php   (a full path if `php -v` over SSH is not 8.3+)
#   COMPOSER_BIN         default: composer
#
# Options:
#   --yes             don't ask for confirmation (required when there is no terminal)
#   --no-pull         deploy the commit that is already checked out (used for a rollback)
#   --backup-storage  also archive uploaded photos and the installed chatbot and KNN models
#   --skip-db-backup  skip the database dump (NOT recommended; only if mysqldump is unavailable
#                     and you have just taken a backup in hPanel)
#   -h, --help

# The whole script is one { ... } block: bash reads it completely before running it, so the
# `git pull` below can safely replace this file while it runs.
{
set -Eeuo pipefail
umask 022

# ---------------------------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------------------------
step_name="starting"
in_maintenance=0
previous_commit=""

say()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
info() { printf '    %s\n' "$*"; }
warn() { printf '\033[1;33m    WARNING: %s\033[0m\n' "$*" >&2; }

recovery_note() {
    if [[ $in_maintenance -eq 1 ]]; then
        cat >&2 <<NOTE

The site is still in MAINTENANCE MODE (the API answers 503; the React pages still load).
Nothing was deleted. Choose one:
  - Fix the problem shown above and run this script again, or
  - Go back to the previous code (${previous_commit:-see $DINEAI_BACKUP_DIR/deploy-history.log}):
        git -C "$DINEAI_REPO" checkout --detach ${previous_commit:-<previous-commit>}
        bash "$DINEAI_REPO/deploy/hostinger/deploy-backend.sh" --no-pull
  - Or only bring the site back up as it is:  cd "$DINEAI_REPO/backend" && $PHP_BIN artisan up
Backups: $DINEAI_BACKUP_DIR (read DEPLOYMENT.md before restoring a database dump).
NOTE
    fi
}

die() {
    printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2
    recovery_note
    exit 1
}

on_error() {
    local code=$?
    printf '\n\033[1;31mDEPLOYMENT FAILED during: %s (exit code %s)\033[0m\n' "$step_name" "$code" >&2
    recovery_note
    exit "$code"
}
trap on_error ERR

# ---------------------------------------------------------------------------------------------
# Settings
# ---------------------------------------------------------------------------------------------
assume_yes=0
do_pull=1
backup_storage=0
backup_db=1
for arg in "$@"; do
    case "$arg" in
        --yes) assume_yes=1 ;;
        --no-pull) do_pull=0 ;;
        --backup-storage) backup_storage=1 ;;
        --skip-db-backup) backup_db=0 ;;
        -h|--help) sed -n '2,38p' "$0"; exit 0 ;;
        *) die "Unknown option: $arg (see --help)" ;;
    esac
done

if [[ -f "$HOME/.dineai-deploy.env" ]]; then
    # shellcheck disable=SC1091
    source "$HOME/.dineai-deploy.env"
fi

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DINEAI_REPO="${DINEAI_REPO:-$(cd "$script_dir/../.." && pwd)}"
DINEAI_BRANCH="${DINEAI_BRANCH:-main}"
DINEAI_BACKUP_DIR="${DINEAI_BACKUP_DIR:-$HOME/dineai-backups}"
DINEAI_PUBLIC_HTML="${DINEAI_PUBLIC_HTML:-}"
PHP_BIN="${PHP_BIN:-php}"
read -r -a composer_cmd <<< "${COMPOSER_BIN:-composer}"

backend="$DINEAI_REPO/backend"
stamp="$(date +%Y%m%d-%H%M%S)"

artisan() { "$PHP_BIN" "$backend/artisan" "$@"; }

# Reads one KEY=value from backend/.env (surrounding quotes removed). Used only for checks.
env_value() {
    local line
    line="$(grep -E "^$1=" "$backend/.env" | tail -n 1 || true)"
    line="${line#*=}"
    line="${line%\"}"; line="${line#\"}"
    line="${line%\'}"; line="${line#\'}"
    printf '%s' "$line"
}

# ---------------------------------------------------------------------------------------------
# 1. Pre-flight checks
# ---------------------------------------------------------------------------------------------
step_name="pre-flight checks"
say "Pre-flight checks"

[[ -n "$DINEAI_PUBLIC_HTML" ]] || die "DINEAI_PUBLIC_HTML is not set. Put it in ~/.dineai-deploy.env (see DEPLOYMENT.md)."
[[ -d "$DINEAI_PUBLIC_HTML" ]] || die "DINEAI_PUBLIC_HTML does not exist: $DINEAI_PUBLIC_HTML"
[[ -d "$DINEAI_REPO/.git" ]] || die "Not a Git checkout: $DINEAI_REPO"
[[ -f "$backend/artisan" ]] || die "Laravel not found at $backend"

public_real="$(cd "$DINEAI_PUBLIC_HTML" && pwd -P)"
repo_real="$(cd "$DINEAI_REPO" && pwd -P)"
case "$public_real/" in "$repo_real/"*) die "public_html must not be inside the Git checkout." ;; esac
case "$repo_real/" in "$public_real/"*) die "The Git checkout must not be inside public_html (that would expose .env and the source code)." ;; esac

for tool in git "$PHP_BIN" "${composer_cmd[0]}"; do
    command -v "$tool" >/dev/null 2>&1 || die "'$tool' was not found. See DEPLOYMENT.md (Hostinger requirements)."
done
if [[ $backup_db -eq 1 ]]; then
    command -v mysqldump >/dev/null 2>&1 || die "mysqldump was not found. Back up the database in hPanel, then re-run with --skip-db-backup."
fi

"$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' \
    || die "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') is too old; DineAI needs PHP 8.3+. Set PHP_BIN to the PHP 8.3 binary (see DEPLOYMENT.md)."
info "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;')  ($PHP_BIN)"

[[ -f "$backend/.env" ]] || die "backend/.env is missing. Create it from backend/.env.production.example first (DEPLOYMENT.md, first deployment)."
[[ "$(env_value APP_ENV)" == "production" ]] || die "backend/.env must have APP_ENV=production."
[[ "$(env_value APP_DEBUG)" == "false" ]] || die "backend/.env must have APP_DEBUG=false."
[[ -n "$(env_value APP_KEY)" ]] || die "APP_KEY is empty. Run once: cd $backend && $PHP_BIN artisan key:generate --force"
app_url="$(env_value APP_URL)"
[[ "$app_url" == https://* ]] || die "APP_URL in backend/.env must start with https://"
info "APP_URL $app_url"

cd "$DINEAI_REPO"
if [[ $do_pull -eq 1 ]]; then
    current_branch="$(git symbolic-ref --quiet --short HEAD || true)"
    [[ "$current_branch" == "$DINEAI_BRANCH" ]] \
        || die "The checkout is on '${current_branch:-a detached commit}', not '$DINEAI_BRANCH'. Run: git -C $DINEAI_REPO checkout $DINEAI_BRANCH"
fi
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    git status --short --untracked-files=no
    die "Tracked files were changed on the server (listed above). Production code must only change through GitHub. Look at them with 'git diff' and copy anything important elsewhere; this script will not discard them."
fi
previous_commit="$(git rev-parse HEAD)"
info "Current commit $(git log -1 --format='%h %s' HEAD)"

# ---------------------------------------------------------------------------------------------
# 2. What will be deployed
# ---------------------------------------------------------------------------------------------
changed_files=""
if [[ $do_pull -eq 1 ]]; then
    step_name="git fetch"
    say "Fetching origin/$DINEAI_BRANCH"
    git fetch --prune origin "$DINEAI_BRANCH"
    target="origin/$DINEAI_BRANCH"
    git merge-base --is-ancestor HEAD "$target" \
        || die "The server's commit is not an ancestor of $target (history diverged). Nothing was changed. Investigate with: git log --oneline --graph HEAD $target"
    if [[ "$(git rev-parse HEAD)" == "$(git rev-parse "$target")" ]]; then
        info "Already up to date with $target; the deployment steps are re-applied."
    else
        info "Commits to deploy:"
        git log --oneline --no-decorate "HEAD..$target" | sed 's/^/      /'
        changed_files="$(git diff --name-only HEAD "$target")"
        migration_changes="$(git diff --name-only HEAD "$target" -- backend/database/migrations)"
        if [[ -n "$migration_changes" ]]; then
            info "Migration files in this update (they change the database schema):"
            sed 's/^/      /' <<< "$migration_changes"
            if [[ -n "$(git diff --name-only --diff-filter=MDR HEAD "$target" -- backend/database/migrations)" ]]; then
                warn "An EXISTING migration was modified, renamed or deleted. Migrations that already ran never run again, so production will not get that change. Review it before continuing."
            fi
        fi
    fi
fi

if [[ $assume_yes -ne 1 ]]; then
    [[ -t 0 ]] || die "No terminal to confirm on. Run it interactively, or pass --yes."
    printf '\n    Deploy now? The API is in maintenance mode for about a minute; .env and the database are backed up first. [y/N] '
    read -r answer
    if [[ "$answer" != "y" && "$answer" != "Y" ]]; then
        printf '    Cancelled. Nothing was changed.\n'
        exit 0
    fi
fi

# ---------------------------------------------------------------------------------------------
# 3. Backups (before anything changes)
# ---------------------------------------------------------------------------------------------
step_name="backup"
say "Backing up to $DINEAI_BACKUP_DIR"
mkdir -p "$DINEAI_BACKUP_DIR"
chmod 700 "$DINEAI_BACKUP_DIR"

cp "$backend/.env" "$DINEAI_BACKUP_DIR/env-$stamp"
chmod 600 "$DINEAI_BACKUP_DIR/env-$stamp" "$backend/.env"
info "Saved .env -> env-$stamp"

if [[ $backup_db -eq 1 && -f "$backend/vendor/autoload.php" ]]; then
    defaults_file="$(mktemp)"
    chmod 600 "$defaults_file"
    trap 'rm -f "$defaults_file"' EXIT
    # Laravel resolves the connection exactly as the application does (including a cached
    # config) and writes a private mysql option file: the password never appears on a command
    # line or in the process list.
    db_name="$(cd "$backend" && "$PHP_BIN" -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $c = config("database.connections.".config("database.default"));
        if (! in_array($c["driver"] ?? "", ["mysql", "mariadb"], true)) { fwrite(STDERR, "The database connection is not MySQL/MariaDB.\n"); exit(1); }
        $q = fn ($v) => "\"".addcslashes((string) $v, "\\\"")."\"";
        $lines = ["[client]", "user=".$q($c["username"]), "password=".$q($c["password"])];
        if (! empty($c["unix_socket"])) { $lines[] = "socket=".$q($c["unix_socket"]); }
        else { $lines[] = "host=".$q($c["host"]); $lines[] = "port=".(int) $c["port"]; }
        file_put_contents($argv[1], implode("\n", $lines)."\n");
        echo $c["database"];
    ' "$defaults_file")"
    dump="$DINEAI_BACKUP_DIR/db-$stamp.sql.gz"
    mysqldump --defaults-extra-file="$defaults_file" --single-transaction --quick --no-tablespaces "$db_name" | gzip > "$dump"
    chmod 600 "$dump"
    rm -f "$defaults_file"
    [[ -s "$dump" ]] || die "The database dump is empty: $dump"
    info "Saved database '$db_name' -> $(basename "$dump") ($(du -h "$dump" | cut -f1))"
elif [[ $backup_db -eq 1 ]]; then
    info "No vendor/ yet (first deployment): there is no application database to back up."
else
    warn "Database backup skipped (--skip-db-backup)."
fi

if [[ $backup_storage -eq 1 ]]; then
    storage_parts=(storage/app/public)
    if [[ -d "$backend/storage/app/intent-model" ]]; then storage_parts+=(storage/app/intent-model); fi
    if [[ -d "$backend/storage/app/recommendation-model" ]]; then storage_parts+=(storage/app/recommendation-model); fi
    tar czf "$DINEAI_BACKUP_DIR/storage-$stamp.tgz" -C "$backend" "${storage_parts[@]}"
    chmod 600 "$DINEAI_BACKUP_DIR/storage-$stamp.tgz"
    info "Saved uploads/models -> storage-$stamp.tgz"
fi

# ---------------------------------------------------------------------------------------------
# 4. Maintenance mode
# ---------------------------------------------------------------------------------------------
if [[ -f "$backend/vendor/autoload.php" ]]; then
    step_name="maintenance mode"
    say "Maintenance mode ON"
    artisan down --retry=60
    in_maintenance=1
fi

# ---------------------------------------------------------------------------------------------
# 5. New code
# ---------------------------------------------------------------------------------------------
if [[ $do_pull -eq 1 ]]; then
    step_name="git pull"
    say "git pull --ff-only origin $DINEAI_BRANCH"
    git pull --ff-only origin "$DINEAI_BRANCH"
fi
new_commit="$(git rev-parse HEAD)"
info "Now at $(git log -1 --format='%h %s' HEAD)"

# ---------------------------------------------------------------------------------------------
# 6. PHP dependencies (exactly as locked in composer.lock, without development packages)
# ---------------------------------------------------------------------------------------------
step_name="composer install"
say "composer install --no-dev"
# --no-scripts + package:discover run directly: Composer starts its scripts through PHP's
# proc_open, which Hostinger disables (disable_functions), so they would fail there.
(cd "$backend" && "${composer_cmd[@]}" install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts)
artisan package:discover --ansi
# Drop the previous release's cached config/routes/events/views so migrations read the current
# .env. The application cache is kept (--except=cache): it holds login lockouts and open
# chatbot conversations, and on a first deployment its database table does not exist yet.
artisan optimize:clear --except=cache

# Writable folders. PHP runs as your own user on Hostinger, so 755/644 are enough (never 777).
mkdir -p "$backend/storage/app/public" "$backend/storage/framework/cache" "$backend/storage/framework/sessions" \
    "$backend/storage/framework/views" "$backend/storage/logs"
find "$backend/storage" "$backend/bootstrap/cache" -type d -exec chmod 755 {} +
find "$backend/storage" "$backend/bootstrap/cache" -type f -exec chmod 644 {} +
chmod 600 "$backend/.env"

# ---------------------------------------------------------------------------------------------
# 7. Database migrations (additive only; never fresh/refresh/reset/rollback)
# ---------------------------------------------------------------------------------------------
step_name="database migrations"
say "Database migrations"
if pending="$(artisan migrate:status --pending=1 2>&1)"; then
    info "No pending migrations."
else
    sed 's/^/    /' <<< "$pending"
    artisan migrate --force --no-interaction
fi

# ---------------------------------------------------------------------------------------------
# 8. Caches
# ---------------------------------------------------------------------------------------------
step_name="php artisan optimize"
say "Caching configuration, routes, events and views"
artisan optimize

# ---------------------------------------------------------------------------------------------
# 9. Web root wiring (public_html/index.php loader, /storage link)
# ---------------------------------------------------------------------------------------------
step_name="public_html wiring"
say "Wiring $DINEAI_PUBLIC_HTML"

# PHP resolves the path itself, so the loader holds a path PHP can open (symlinks resolved).
laravel_public="$("$PHP_BIN" -r '$p = realpath($argv[1]); if ($p === false) { exit(1); } echo str_replace("\\", "/", $p);' "$backend/public")"
loader_tmp="$DINEAI_PUBLIC_HTML/.index.php.new"
sed "s|__DINEAI_LARAVEL_PUBLIC_DIR__|$(printf '%s' "$laravel_public" | sed 's/[&|\\]/\\&/g')|" "$script_dir/index.php" > "$loader_tmp"
if grep -q "__DINEAI_LARAVEL_PUBLIC_DIR__" "$loader_tmp"; then
    die "Could not write the Laravel path into public_html/index.php."
fi
if [[ -f "$DINEAI_PUBLIC_HTML/index.php" ]] && ! grep -q "DineAI: Laravel entry point" "$DINEAI_PUBLIC_HTML/index.php"; then
    cp "$DINEAI_PUBLIC_HTML/index.php" "$DINEAI_BACKUP_DIR/public_html-index.php-$stamp"
    info "Kept a copy of the previous (non-DineAI) public_html/index.php in $DINEAI_BACKUP_DIR"
fi
chmod 644 "$loader_tmp"
mv -f "$loader_tmp" "$DINEAI_PUBLIC_HTML/index.php"
info "public_html/index.php -> $laravel_public/index.php"

storage_target="$backend/storage/app/public"
storage_link="$DINEAI_PUBLIC_HTML/storage"
if [[ -L "$storage_link" ]]; then
    if [[ "$(readlink "$storage_link")" != "$storage_target" ]]; then ln -sfn "$storage_target" "$storage_link"; fi
elif [[ -e "$storage_link" ]]; then
    die "$storage_link exists and is not a link. Move its contents into $storage_target yourself, remove the empty folder, and run this script again."
else
    ln -s "$storage_target" "$storage_link"
fi
cp "$script_dir/storage.htaccess" "$storage_target/.htaccess"
info "public_html/storage -> $storage_target"

for leftover in default.php index.htm; do
    if [[ -e "$DINEAI_PUBLIC_HTML/$leftover" ]]; then
        warn "public_html/$leftover is a hosting placeholder; remove it once the site works."
    fi
done
if [[ ! -f "$DINEAI_PUBLIC_HTML/index.html" ]]; then
    warn "public_html/index.html is missing: publish the React build (publish-frontend.sh)."
fi
if ! grep -q "DineAI on ONE domain" "$DINEAI_PUBLIC_HTML/.htaccess" 2>/dev/null; then
    warn "public_html/.htaccess is not DineAI's routing file yet: publish the React build (it contains it)."
fi

# ---------------------------------------------------------------------------------------------
# 10. Back online, then checks
# ---------------------------------------------------------------------------------------------
step_name="maintenance mode off"
if [[ $in_maintenance -eq 1 ]]; then
    artisan up
    in_maintenance=0
fi
say "Maintenance mode OFF"
printf '%s %s -> %s\n' "$stamp" "$previous_commit" "$new_commit" >> "$DINEAI_BACKUP_DIR/deploy-history.log"

trap - ERR
set +e
say "Checks"
# (`artisan about` needs proc_open, which Hostinger disables.)
for key in app.env app.debug app.url; do artisan config:show "$key"; done
if ! artisan dineai:model:status --verify; then
    warn "The chatbot model is missing or invalid, so the chatbot answers 503. See DEPLOYMENT.md (Chatbot model)."
fi
if command -v curl >/dev/null 2>&1; then
    code="$(curl -s -o /dev/null -w '%{http_code}' "$app_url/up")"
    if [[ "$code" == "200" ]]; then info "$app_url/up -> 200"; else warn "$app_url/up answered HTTP $code (expected 200)"; fi
    code="$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$app_url/api/user")"
    if [[ "$code" == "401" ]]; then info "$app_url/api/user -> 401 (Laravel answers /api)"; else warn "$app_url/api/user answered HTTP $code (expected 401)"; fi
fi

if grep -q '^frontend/' <<< "$changed_files"; then
    warn "This update changed frontend/ files: build and publish the React app too (DEPLOYMENT.md, section 9 'Publishing the frontend')."
fi

say "Backend deployed: $(git -C "$DINEAI_REPO" log -1 --format='%h %s')"
info "Previous commit (for a rollback): $previous_commit"
exit 0
}
