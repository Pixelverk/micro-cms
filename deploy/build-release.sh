#!/bin/sh
set -eu

# Build the runtime template the app provisions from.
#
#   CMS_TEMPLATE_DIR=/srv/templates/site ./deploy/build-release.sh
#
# The directory must be new or empty. Only the runtime paths are copied; tests,
# storage, config.php, docs, references and .git never reach the release.

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

if [ "${CMS_TEMPLATE_DIR:-}" = "" ]; then
    echo "build-release: CMS_TEMPLATE_DIR is required" >&2
    exit 2
fi

TEMPLATE=$CMS_TEMPLATE_DIR

if [ -e "$TEMPLATE" ] && [ -n "$(ls -A "$TEMPLATE" 2>/dev/null || true)" ]; then
    echo "build-release: CMS_TEMPLATE_DIR is not empty: $TEMPLATE" >&2
    exit 2
fi

mkdir -p "$TEMPLATE"

for path in index.php admin core theme bin config.example.php VERSION .htaccess; do
    if [ ! -e "$ROOT/$path" ]; then
        echo "build-release: missing runtime path: $path" >&2
        exit 2
    fi
done

for path in index.php admin core theme bin config.example.php VERSION .htaccess; do
    cp -pR "$ROOT/$path" "$TEMPLATE/"
done

if [ -d "$ROOT/deploy/caddy" ]; then
    mkdir -p "$TEMPLATE/deploy"
    cp -pR "$ROOT/deploy/caddy" "$TEMPLATE/deploy/"
fi

if [ "${CMS_RELEASE_VERSION:-}" != "" ]; then
    printf '%s\n' "$CMS_RELEASE_VERSION" > "$TEMPLATE/VERSION"
fi

printf 'Built %s at %s\n' "$(cat "$TEMPLATE/VERSION")" "$TEMPLATE"
