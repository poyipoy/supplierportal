#!/bin/sh
# Installs an unpacked release, or puts a previous one back.
# Usage: sh apply-release.sh <release-directory>      MIGRATE=1 also runs the migrations.
# Guide: docs/guides/MANUAL-RELEASE.md
set -eu

RELEASE=${1:?Usage: sh apply-release.sh <release-directory>}
APPPATH=${APPPATH:-$HOME/supplierportal}
WEBPATH=${WEBPATH:-$HOME/public_html}
PHP=${PHP:-php}
MIGRATE=${MIGRATE:-0}
KEEP_ASSET_DAYS=${KEEP_ASSET_DAYS:-30}

stop() { echo "$1" >&2; exit 1; }

RELEASE=$(cd "$RELEASE" && pwd)
CODE="app config database lang resources routes vendor"
FILES="artisan composer.json composer.lock bootstrap/app.php bootstrap/providers.php"

for path in $CODE; do
    [ -d "$RELEASE/$path" ] || stop "The release is incomplete: $path/ is missing."
done
for path in $FILES vendor/autoload.php public/build/manifest.json; do
    [ -f "$RELEASE/$path" ] || stop "The release is incomplete: $path is missing."
done
[ -f "$APPPATH/.env" ] || stop "$APPPATH has no .env. Check APPPATH."
[ -d "$WEBPATH" ] || stop "$WEBPATH does not exist. Check WEBPATH."
"$PHP" "$RELEASE/vendor/composer/platform_check.php" || stop "This PHP version cannot run the release packages."

PREVIOUS=$APPPATH/previous-$(date +%Y%m%d%H%M%S)
mkdir -p "$PREVIOUS/bootstrap" "$PREVIOUS/public/build" "$APPPATH/bootstrap/cache" "$WEBPATH/build/assets" "$WEBPATH/assets"
cp -R "$WEBPATH/assets" "$PREVIOUS/public/assets"
[ ! -f "$WEBPATH/build/manifest.json" ] || cp "$WEBPATH/build/manifest.json" "$PREVIOUS/public/build/manifest.json"
cp "$0" "$PREVIOUS/apply-release.sh"

[ "$MIGRATE" != 1 ] || (cd "$APPPATH" && "$PHP" artisan down --retry=30)
trap 'code=$?; [ $code -eq 0 ] || echo "Stopped before the end. The old version is in $PREVIOUS" >&2' EXIT

# New hashed files arrive before the code, and old ones stay for pages that are still open.
[ ! -d "$RELEASE/public/build/assets" ] || cp -R "$RELEASE/public/build/assets/." "$WEBPATH/build/assets/"

for path in $CODE; do
    [ ! -d "$APPPATH/$path" ] || mv "$APPPATH/$path" "$PREVIOUS/$path"
    mv "$RELEASE/$path" "$APPPATH/$path"
done
for path in $FILES RELEASE; do
    [ ! -f "$APPPATH/$path" ] || cp "$APPPATH/$path" "$PREVIOUS/$path"
    [ ! -f "$RELEASE/$path" ] || cp "$RELEASE/$path" "$APPPATH/$path"
done
# These name service providers and paths of the old packages.
rm -f "$APPPATH"/bootstrap/cache/*.php

cp -R "$RELEASE/public/assets/." "$WEBPATH/assets/"
cp "$RELEASE/public/build/manifest.json" "$WEBPATH/build/manifest.json.new"
mv "$WEBPATH/build/manifest.json.new" "$WEBPATH/build/manifest.json"

cd "$APPPATH"
"$PHP" artisan package:discover
if [ "$MIGRATE" = 1 ]; then
    "$PHP" artisan migrate --force
    "$PHP" artisan up
fi
for command in config:cache route:cache view:cache icons:cache menu:sync queue:restart; do
    "$PHP" artisan "$command"
done

# The copy above renewed the date of every file this release uses, so only unused files are old.
if [ -d "$RELEASE/public/build/assets" ]; then
    find "$WEBPATH/build/assets" -type f -mtime +"$KEEP_ASSET_DAYS" -exec rm -f {} +
fi

# cPanel writes the PHP version into this file, so it is never replaced here.
if [ -f "$RELEASE/public/.htaccess" ] && ! cmp -s "$RELEASE/public/.htaccess" "$WEBPATH/.htaccess"; then
    echo "Note: $WEBPATH/.htaccess differs from the release. Compare it by hand."
fi
echo "Release $(cat RELEASE 2>/dev/null || echo unknown) is active. Undo: sh $PREVIOUS/apply-release.sh $PREVIOUS"
