#!/usr/bin/env bash
# Builds the release zip: dist/event-importer-<version>.zip
#  - copies the plugin without development files (tests, tools, phpstan config, dev vendor),
#  - installs runtime dependencies only (composer install --no-dev, optimized autoloader),
#  - checks PHP syntax on PHP 8.1 (the minimum supported version) in Docker.
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION=$(sed -n 's/^ \* Version: *//p' event-importer/event-importer.php | tr -d '[:space:]')
[[ -n "$VERSION" ]] || { echo "Version not found in event-importer.php" >&2; exit 1; }

BUILD=build/event-importer
DIST="dist/event-importer-${VERSION}.zip"
rm -rf build && mkdir -p "$BUILD" dist

echo "==> Copying plugin files"
python3 - "$BUILD" <<'PY'
import shutil, sys
EXCLUDE = {'vendor', 'tests', 'tools', 'phpstan.neon.dist', '.gitkeep', '.phpunit.result.cache'}
shutil.copytree('event-importer', sys.argv[1], dirs_exist_ok=True,
                ignore=lambda d, names: [n for n in names if n in EXCLUDE])
PY

echo "==> Installing runtime dependencies"
if command -v composer >/dev/null; then
    composer install --working-dir="$BUILD" --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
else
    docker run --rm -u "$(id -u):$(id -g)" -v "$PWD/$BUILD:/app" -w /app composer:2 \
        install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
fi
rm -f "$BUILD/composer.lock"

echo "==> PHP 8.1 syntax check"
docker run --rm -v "$PWD/$BUILD:/app:ro" php:8.1-cli sh -c \
    'find /app -name "*.php" -not -path "*/vendor/woocommerce/action-scheduler/tests/*" -print0 | xargs -0 -n1 -P4 php -l | grep -v "^No syntax errors" || true' \
    | tee build/lint.txt
if grep -q "error" build/lint.txt; then
    echo "Syntax errors found" >&2
    exit 1
fi

echo "==> Packing $DIST"
rm -f "$DIST"
python3 - "$DIST" <<'PY'
import os, sys, zipfile
with zipfile.ZipFile(sys.argv[1], 'w', zipfile.ZIP_DEFLATED) as z:
    for root, dirs, files in os.walk('build/event-importer'):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(root, name)
            z.write(path, os.path.relpath(path, 'build'))
PY

echo "Done: $DIST ($(du -h "$DIST" | cut -f1))"
