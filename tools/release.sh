#!/usr/bin/env bash
# Menu Manager – rename, hide, move and add entries of the GLPI main menu.
#
# @link      https://developer-labs.com/en/glpi-development/
# @copyright Developer Labs LLC
# @license   GPL-3.0-or-later – see LICENSE
# @version   0.9.0
# @created   2026-10-23
#
# Builds the release archives dist/glpi-menumanager-<version>.tar.bz2 (for the GLPI plugin
# catalog) and dist/menumanager.zip (same content, for manual installation).
#
# The archive contains one directory "menumanager" (= plugin key, required by the marketplace)
# with the files needed at runtime. Tests, tools, QA configuration and the logo source are left
# out. The plugin has no Composer dependencies (GLPI provides everything it uses).
# Needs: bash, tar, bzip2 and (for the ZIP) zip.
#
# Usage: tools/release.sh            (version is read from setup.php)
set -euo pipefail
cd "$(dirname "$0")/.."

# Version from setup.php, e.g. define('PLUGIN_MENUMANAGER_VERSION', '0.9.0'); -> 0.9.0
version=$(sed -n "s/^define('PLUGIN_MENUMANAGER_VERSION', '\([^']*\)');/\1/p" setup.php)
if [ -z "$version" ]; then
    echo "Version not found in setup.php" >&2
    exit 1
fi

# The catalog description must offer this version, otherwise the marketplace does not see it.
if ! grep -q "<num>$version</num>" menumanager.xml; then
    echo "Version $version is missing in menumanager.xml" >&2
    exit 1
fi

# The compiled translations must match the .po files (tools/update_locales.py).
for po in locales/*.po; do
    if [ "$po" -nt "${po%.po}.mo" ]; then
        echo "$po is newer than its .mo file: run tools/update_locales.py first" >&2
        exit 1
    fi
done

build=$(mktemp -d)
trap 'rm -rf "$build"' EXIT
mkdir -p "$build/menumanager" dist

# Copy the plugin with tar (no rsync needed); the excluded paths are relative to the plugin root. The screenshots
# (pics/screenshots) are only for GitHub and GLPI's marketplace, not for the archive; copies left by a file sync after
# a conflict ("… (conflict_on_<date>) …") are never part of it.
tar -cf - \
    --exclude='./.git*' \
    --exclude='./vendor' --exclude='./var' --exclude='./dist' \
    --exclude='./tests' --exclude='./tools' \
    --exclude='./.php-cs-fixer.php' --exclude='./phpstan.neon' \
    --exclude='./pics/logo.svg' --exclude='./pics/screenshots' \
    --exclude='__pycache__' \
    --exclude='*(conflict_on_*' \
    . | tar -xf - -C "$build/menumanager"

archive="dist/glpi-menumanager-$version"
rm -f "$archive.tar.bz2" dist/menumanager.zip
tar -cjf "$archive.tar.bz2" -C "$build" menumanager
echo "$archive.tar.bz2"

# The ZIP is named after the plugin key and holds the plugin files without a parent directory:
# unpacking it by double-click (which creates a directory named like the ZIP file) inside the
# GLPI plugins directory directly gives "plugins/menumanager".
if command -v zip >/dev/null 2>&1; then
    (cd "$build/menumanager" && zip -qr -X "$OLDPWD/dist/menumanager.zip" .)
    echo "dist/menumanager.zip"
else
    echo "zip not installed: no ZIP archive built" >&2
fi
