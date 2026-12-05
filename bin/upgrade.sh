#!/bin/sh
set -eu

usage() {
    cat >&2 <<'TXT'
usage: CMS_TEMPLATE_DIR=/path/to/release bin/upgrade.sh /path/to/site

Re-sync the prepared release into the site root. config.php, storage/ and
theme/ are preserved. Caddy and PHP-FPM are reloaded by the app, not here.
TXT
    exit 2
}

if [ "${CMS_TEMPLATE_DIR:-}" = "" ] || [ "$#" -ne 1 ]; then
    usage
fi

TEMPLATE=$CMS_TEMPLATE_DIR
SITE=$1

if [ ! -d "$TEMPLATE" ] || [ ! -f "$TEMPLATE/index.php" ] || [ ! -f "$TEMPLATE/VERSION" ]; then
    echo "upgrade: CMS_TEMPLATE_DIR is not a release (index.php and VERSION are required)" >&2
    exit 2
fi

if [ ! -d "$SITE" ]; then
    echo "upgrade: site directory not found: $SITE" >&2
    exit 2
fi

if ! command -v rsync >/dev/null 2>&1; then
    echo "upgrade: rsync is required" >&2
    exit 2
fi

OLD=$(cat "$SITE/VERSION" 2>/dev/null || echo unknown)
NEW=$(cat "$TEMPLATE/VERSION" 2>/dev/null || echo unknown)

rsync -a --delete \
    --exclude 'config.php' \
    --exclude 'storage/' \
    --exclude 'theme/' \
    "$TEMPLATE"/ "$SITE"/

printf 'Upgraded %s from %s to %s\n' "$SITE" "$OLD" "$NEW"
printf 'Reload Caddy and PHP-FPM from the app; this script does not.\n'
