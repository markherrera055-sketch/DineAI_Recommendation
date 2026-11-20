#!/usr/bin/env bash
#
# DineAI: publish a React production build into public_html.
#
#   RUN ON THE HOSTINGER SERVER, over SSH:
#     bash ~/dineai-src/deploy/hostinger/publish-frontend.sh                 # build made on the server (frontend/dist)
#     bash ~/dineai-src/deploy/hostinger/publish-frontend.sh <uploaded-dir>  # build uploaded from Windows with scp
#
# Safety:
#   - Validates the build first: index.html, assets/, DineAI's one-domain .htaccess, the API
#     origin compiled in, no localhost/127.0.0.1 API addresses, no PHP or .env files.
#   - Backs up the currently published frontend (index.html, .htaccess, assets/, ...) first.
#   - Copies assets/ first and index.html LAST, so visitors never get an index.html whose
#     scripts are not there yet.
#   - Deletes nothing: Laravel's index.php loader, the storage link and old assets are kept.
#
# Settings: ~/.dineai-deploy.env (DINEAI_PUBLIC_HTML required; DINEAI_SITE_URL default
# https://dineai.site; DINEAI_BACKUP_DIR default ~/dineai-backups). Option: --yes (no prompt).

set -Eeuo pipefail
umask 022

say()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
info() { printf '    %s\n' "$*"; }
warn() { printf '\033[1;33m    WARNING: %s\033[0m\n' "$*" >&2; }
die()  { printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }
trap 'printf "\n\033[1;31mPublishing FAILED (line %s). The previous frontend backup is in %s.\033[0m\n" "$LINENO" "${DINEAI_BACKUP_DIR:-~/dineai-backups}" >&2' ERR

assume_yes=0
dist=""
for arg in "$@"; do
    case "$arg" in
        --yes) assume_yes=1 ;;
        -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
        -*) die "Unknown option: $arg" ;;
        *) dist="$arg" ;;
    esac
done

if [[ -f "$HOME/.dineai-deploy.env" ]]; then
    # shellcheck disable=SC1091
    source "$HOME/.dineai-deploy.env"
fi
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DINEAI_REPO="${DINEAI_REPO:-$(cd "$script_dir/../.." && pwd)}"
DINEAI_BACKUP_DIR="${DINEAI_BACKUP_DIR:-$HOME/dineai-backups}"
DINEAI_SITE_URL="${DINEAI_SITE_URL:-https://dineai.site}"
DINEAI_PUBLIC_HTML="${DINEAI_PUBLIC_HTML:-}"
dist="${dist:-$DINEAI_REPO/frontend/dist}"
stamp="$(date +%Y%m%d-%H%M%S)"

# ---------------------------------------------------------------------------------------------
say "Checking the build in $dist"
[[ -n "$DINEAI_PUBLIC_HTML" ]] || die "DINEAI_PUBLIC_HTML is not set. Put it in ~/.dineai-deploy.env (see DEPLOYMENT.md)."
[[ -d "$DINEAI_PUBLIC_HTML" ]] || die "DINEAI_PUBLIC_HTML does not exist: $DINEAI_PUBLIC_HTML"
[[ -d "$dist" ]] || die "Build folder not found: $dist"
dist="$(cd "$dist" && pwd -P)"
[[ "$dist" != "$(cd "$DINEAI_PUBLIC_HTML" && pwd -P)" ]] || die "The build folder is public_html itself."

[[ -f "$dist/index.html" ]] || die "index.html is missing from the build."
[[ -d "$dist/assets" ]] && [[ -n "$(ls -A "$dist/assets")" ]] || die "assets/ is missing or empty in the build."
grep -q "DineAI on ONE domain" "$dist/.htaccess" 2>/dev/null \
    || die ".htaccess is missing from the build or is not DineAI's one-domain routing file (frontend/public/.htaccess). When uploading with scp, make sure hidden files were copied."
for pwa_file in sw.js manifest.webmanifest offline.html apple-touch-icon.png icons/icon-192.png icons/icon-512.png; do
    [[ -f "$dist/$pwa_file" ]] || die "$pwa_file is missing from the build (installable app). Rebuild with npm run build."
done
grep -q "__DINEAI_BUILD__" "$dist/sw.js" || die "sw.js is not DineAI's generated service worker."
if [[ -n "$(find "$dist" \( -name '*.php' -o -name '.env*' -o -name 'node_modules' \) -print -quit)" ]]; then
    die "The build contains PHP, .env or node_modules files. Only the output of 'npm run build' may be published."
fi
# A development API address: localhost/0.0.0.0/[::1] WITH a port, 127.0.0.1, or a Laragon *.test
# host. (Bundled libraries use a bare "http://localhost" as a dummy base for URL parsing; that
# one is harmless and not matched.)
local_api='https?://((localhost|0\.0\.0\.0|\[::1\]):[0-9]+|127\.0\.0\.1|[A-Za-z0-9-]+\.test([:/"`'"'"']|$))'
if grep -R -l -E "$local_api" "$dist/assets" "$dist/index.html" >/dev/null 2>&1; then
    grep -R -l -E "$local_api" "$dist/assets" "$dist/index.html" | sed 's/^/      /'
    die "The build contains a local development address (files above). Rebuild with VITE_API_BASE_URL=$DINEAI_SITE_URL."
fi
grep -R -q -F "$DINEAI_SITE_URL" "$dist/assets" \
    || die "The build was not made for $DINEAI_SITE_URL (VITE_API_BASE_URL). Rebuild with frontend/.env.production."
info "OK: $(find "$dist" -type f | wc -l) files, API origin $DINEAI_SITE_URL"

if [[ ! -f "$DINEAI_PUBLIC_HTML/index.php" ]]; then
    warn "public_html/index.php (Laravel loader) is missing: /api will not work until deploy-backend.sh has run."
fi

if [[ $assume_yes -ne 1 ]]; then
    [[ -t 0 ]] || die "No terminal to confirm on. Run it interactively, or pass --yes."
    printf '\n    Publish this build to %s? [y/N] ' "$DINEAI_PUBLIC_HTML"
    read -r answer
    if [[ "$answer" != "y" && "$answer" != "Y" ]]; then
        printf '    Cancelled. Nothing was changed.\n'
        exit 0
    fi
fi

# ---------------------------------------------------------------------------------------------
say "Backing up the published frontend"
mkdir -p "$DINEAI_BACKUP_DIR"
chmod 700 "$DINEAI_BACKUP_DIR"
current=()
backup_file=""
for entry in "$dist"/* "$dist"/.htaccess; do
    name="$(basename "$entry")"
    if [[ -e "$DINEAI_PUBLIC_HTML/$name" && "$name" != "storage" && "$name" != "index.php" ]]; then current+=("$name"); fi
done
if [[ ${#current[@]} -gt 0 ]]; then
    backup_file="$DINEAI_BACKUP_DIR/frontend-$stamp.tgz"
    tar czf "$backup_file" -C "$DINEAI_PUBLIC_HTML" "${current[@]}"
    chmod 600 "$backup_file"
    info "Saved ${current[*]} -> $(basename "$backup_file")"
else
    info "Nothing published yet."
fi

# ---------------------------------------------------------------------------------------------
say "Publishing"
# 1) Hashed assets first (new file names; existing ones are identical by definition).
mkdir -p "$DINEAI_PUBLIC_HTML/assets"
cp -R "$dist/assets/." "$DINEAI_PUBLIC_HTML/assets/"
# 2) Other top-level files and folders (favicon.svg, robots.txt, ...).
for entry in "$dist"/*; do
    name="$(basename "$entry")"
    case "$name" in
        assets|index.html) ;;
        storage|index.php) die "The build must not contain '$name'." ;;
        *) cp -R "$entry" "$DINEAI_PUBLIC_HTML/" ;;
    esac
done
# 3) Routing rules, then 4) index.html last. Each is written to a temporary name and renamed,
#    so a visitor never receives a half-written file.
cp "$dist/.htaccess" "$DINEAI_PUBLIC_HTML/.htaccess.new" && mv -f "$DINEAI_PUBLIC_HTML/.htaccess.new" "$DINEAI_PUBLIC_HTML/.htaccess"
cp "$dist/index.html" "$DINEAI_PUBLIC_HTML/.index.html.new" && mv -f "$DINEAI_PUBLIC_HTML/.index.html.new" "$DINEAI_PUBLIC_HTML/index.html"
find "$DINEAI_PUBLIC_HTML" -maxdepth 1 \( -name index.html -o -name .htaccess \) -exec chmod 644 {} +
find "$DINEAI_PUBLIC_HTML/assets" -type d -exec chmod 755 {} +
find "$DINEAI_PUBLIC_HTML/assets" -type f -exec chmod 644 {} +

# (A plain loop: Hostinger's CageFS has no /dev/fd, so `comm <(...) <(...)` cannot be used.)
old_assets=0
for published in "$DINEAI_PUBLIC_HTML"/assets/*; do
    if [[ ! -e "$dist/assets/$(basename "$published")" ]]; then old_assets=$((old_assets + 1)); fi
done
info "Published. $old_assets older asset file(s) from previous builds were kept (harmless; see DEPLOYMENT.md to clean up)."

if command -v curl >/dev/null 2>&1; then
    code="$(curl -s -o /dev/null -w '%{http_code}' "$DINEAI_SITE_URL/explore")"
    if [[ "$code" == "200" ]]; then info "$DINEAI_SITE_URL/explore -> 200"; else warn "$DINEAI_SITE_URL/explore answered HTTP $code"; fi
fi
say "Frontend published."
if [[ -n "$backup_file" ]]; then info "To go back to the previous frontend: tar xzf $backup_file -C $DINEAI_PUBLIC_HTML"; fi
