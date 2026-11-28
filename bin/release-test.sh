#!/usr/bin/env bash
# Installs the release zip on a clean WordPress (PHP 8.1) with Polylang + MEC and runs a smoke test:
# activation, tables, sources, real collection, admin pages, uninstall. Everything is removed afterwards
# (pass --keep to leave the stack running on http://localhost:$EIA_TEST_PORT, admin / admin).
# Port: EIA_TEST_PORT (default 8095).
set -euo pipefail
cd "$(dirname "$0")/.."

ZIP=$(ls -t dist/event-importer-*.zip 2>/dev/null | head -n1 || true)
MEC=$(ls -t docker/plugins/modern-events-calendar*.zip 2>/dev/null | head -n1 || true)
[[ -n "$ZIP" ]] || { echo "No dist/*.zip: run bin/build.sh first" >&2; exit 1; }
[[ -n "$MEC" ]] || { echo "No MEC zip in docker/plugins/" >&2; exit 1; }

export EIA_TEST_PORT="${EIA_TEST_PORT:-8095}"
URL="http://localhost:${EIA_TEST_PORT}"
if ss -ltn 2>/dev/null | grep -qE ":${EIA_TEST_PORT}\b"; then
    echo "Port ${EIA_TEST_PORT} is busy: set EIA_TEST_PORT to a free port" >&2
    exit 1
fi

C=(docker compose -f docker/release-test.compose.yml)
wp() { "${C[@]}" run --rm -T wpcli wp "$@" 2> >(grep -v -E ' Container |Deprecated|_load_textdomain|^Notice' >&2); }
ok() { printf '\033[32m✔\033[0m %s\n' "$*"; }
fail() { printf '\033[31m✘ %s\033[0m\n' "$*"; FAILED=1; }
FAILED=0

cleanup() { [[ "${1:-}" == "--keep" ]] || "${C[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; }
trap 'cleanup "${KEEP:-}"' EXIT
[[ "${1:-}" == "--keep" ]] && KEEP=--keep

"${C[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
"${C[@]}" up -d --wait db wordpress >/dev/null

wp core install --url="$URL" --title="EIA release test" --admin_user=admin --admin_password=admin \
    --admin_email=admin@example.test --skip-email >/dev/null
wp option update timezone_string Europe/Madrid >/dev/null
wp rewrite structure '/%postname%/' >/dev/null 2>&1 || true
wp language core install es_ES ru_RU >/dev/null
wp plugin install polylang --activate >/dev/null
wp plugin install "/eia-plugins/$(basename "$MEC")" --activate >/dev/null
wp eval-file /eia-bin/setup-content.php >/dev/null
echo "PHP $(wp eval 'echo PHP_VERSION;'), WP $(wp core version)"

# --- install & activate the release
wp plugin install "/dist/$(basename "$ZIP")" --activate >/dev/null && ok "release zip installed and activated" || fail "activation"

tables=$(wp eval 'global $wpdb; echo implode(",", $wpdb->get_col("SHOW TABLES LIKE \"{$wpdb->prefix}eia_%\""));')
[[ "$tables" == *eia_events* && "$tables" == *eia_logs* && "$tables" == *eia_runs* ]] && ok "tables: $tables" || fail "tables: $tables"

[[ $(wp eval 'echo class_exists("ActionScheduler") ? 1 : 0;') == 1 ]] && ok "Action Scheduler loaded" || fail "Action Scheduler"
[[ $(wp eval 'echo is_dir(WP_PLUGIN_DIR . "/event-importer/tests") ? 1 : 0;') == 0 ]] && ok "no dev files in the package" || fail "dev files shipped"

# --- sources and a real collection
wp eia sources seed >/dev/null && ok "presets saved"
out=$(wp eia collect costablanca --sync | tail -n1)
[[ "$out" == Success* ]] && ok "costablanca collected: $out" || fail "collection: $out"
count=$(wp eval 'global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}eia_events WHERE status = \"ready\"");')
[[ "$count" -gt 0 ]] && ok "$count events ready (AI not configured: stop before publishing, as expected)" || fail "no ready events"

# --- admin pages
J=$(mktemp)
curl -s -c "$J" -b "$J" -o /dev/null "$URL/wp-login.php"
curl -s -c "$J" -b "$J" -o /dev/null --data-urlencode log=admin --data-urlencode pwd=admin -d 'testcookie=1&wp-submit=Log+In' $URL/wp-login.php
for tab in sources ai publishing banner categories review log; do
    code=$(curl -s -b "$J" -o /dev/null -w '%{http_code}' -L "$URL/wp-admin/admin.php?page=event-importer&tab=$tab")
    [[ "$code" == 200 ]] && ok "admin tab $tab" || fail "admin tab $tab: HTTP $code"
done
rm -f "$J"

errors=$("${C[@]}" exec -T wordpress sh -c 'grep -iE "event-importer|EventImporter" wp-content/debug.log 2>/dev/null | grep -iE "fatal|warning|error" | grep -v "\[event-importer\]" || true')
[[ -z "$errors" ]] && ok "no PHP errors from the plugin in debug.log" || { fail "PHP errors:"; echo "$errors"; }

# --- uninstall
wp plugin deactivate event-importer >/dev/null && wp plugin uninstall event-importer >/dev/null
left=$(wp eval 'global $wpdb; echo $wpdb->get_var("SHOW TABLES LIKE \"{$wpdb->prefix}eia_%\"") ?: "", get_option("eia_settings") !== false ? " eia_settings" : "";')
[[ -z "$left" ]] && ok "uninstall removed tables and options" || fail "left after uninstall: $left"

[[ $FAILED == 0 ]] && printf '\n\033[32mRelease test passed\033[0m (%s)\n' "$ZIP" || { printf '\n\033[31mRelease test FAILED\033[0m\n'; exit 1; }
