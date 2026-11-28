#!/usr/bin/env bash
# First-time (and repeatable) local setup:
#   WordPress + Polylang (wordpress.org) + Modern Events Calendar (local zip) + languages + test categories.
#
# MEC Lite is no longer on wordpress.org (closed 2022-05-11), so put its zip into docker/plugins/
# (e.g. modern-events-calendar-lite.zip from webnus.net, or the client's MEC Pro zip) before running.
set -euo pipefail
cd "$(dirname "$0")/.."

[[ -f .env ]] || { cp .env.example .env; echo "Created .env from .env.example"; }
set -a; # shellcheck disable=SC1091
. ./.env; set +a

wp() { docker compose run --rm -T wpcli wp "$@" 2> >(grep -v ' Container ' >&2); }
step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

step "Starting containers"
docker compose up -d --wait db wordpress adminer

step "Installing WordPress"
if wp core is-installed 2>/dev/null; then
    echo "Already installed"
else
    wp core install \
        --url="${WP_URL}" --title="${WP_TITLE}" \
        --admin_user="${WP_ADMIN_USER}" --admin_password="${WP_ADMIN_PASSWORD}" \
        --admin_email="${WP_ADMIN_EMAIL}" --skip-email
fi

step "Site settings"
wp option update timezone_string 'Europe/Madrid'
wp option update date_format 'd/m/Y'
wp option update time_format 'H:i'
wp rewrite structure '/%postname%/' --hard
wp plugin delete akismet hello 2>/dev/null || true

step "Core languages"
wp language core install es_ES ru_RU

step "Polylang"
wp plugin is-installed polylang || wp plugin install polylang
wp plugin activate polylang

step "Modern Events Calendar"
mec_zip=$(find docker/plugins -maxdepth 1 -iname 'modern-events-calendar*.zip' | sort | tail -n1 || true)
if wp plugin is-installed modern-events-calendar-lite 2>/dev/null; then
    wp plugin activate modern-events-calendar-lite
elif wp plugin is-installed modern-events-calendar 2>/dev/null; then
    wp plugin activate modern-events-calendar
elif [[ -n "${mec_zip}" ]]; then
    wp plugin install "/eia-plugins/$(basename "${mec_zip}")" --activate
else
    printf '\033[1;33mWARNING: MEC zip not found in docker/plugins/. MEC is skipped.\n' >&2
    printf 'Download it (see README), put it there and re-run bin/setup.sh.\033[0m\n' >&2
fi

step "Plugin translations"
wp language plugin install --all es_ES ru_RU || true

step "Polylang languages and test MEC categories"
wp eval-file /eia-bin/setup-content.php

step "Event Importer plugin"
if [[ ! -f event-importer/vendor/autoload.php ]]; then
    if command -v composer >/dev/null; then
        composer install --working-dir=event-importer --no-interaction
    else
        docker run --rm -u "$(id -u):$(id -g)" -v "$PWD/event-importer:/app" -w /app composer:2 install --no-interaction
    fi
fi
if wp plugin is-installed event-importer 2>/dev/null; then
    wp plugin activate event-importer
else
    echo "event-importer/ has no plugin file yet - skipped"
fi

step "Done"
echo "Site:    ${WP_URL}  (admin: ${WP_URL}/wp-admin, ${WP_ADMIN_USER} / ${WP_ADMIN_PASSWORD})"
echo "Adminer: http://localhost:${ADMINER_PORT}  (server: db, user: ${DB_USER}, password: ${DB_PASSWORD}, db: ${DB_NAME})"
