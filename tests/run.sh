#!/usr/bin/env bash
# Menu Manager – rename, hide, move and add entries of the GLPI main menu.
#
# @link      https://developer-labs.com/en/glpi-development/
# @copyright Developer Labs LLC
# @license   GPL-3.0-or-later – see LICENSE
# @version   0.9.0
# @created   2026-10-23
#
# Runs all Menu Manager tests. Usage: tests/run.sh [pattern]
#
# LayoutTest and RendererTest need only GLPI's vendor/ directory (no database). GlpiTest boots
# GLPI and runs against the database of this instance (as user "glpi", or $MENUMANAGER_USER,
# who needs the right to change the configuration): stored layouts are saved before and
# restored exactly afterwards, the test profile it creates is purged. The plugin must be
# installed and active.
#
# MENUMANAGER_UNINSTALL_TEST=1 lets GlpiTest really uninstall and install the plugin (drops and
# recreates its tables; everything is restored afterwards). Only for instances used for automated
# tests, not for one somebody works with.
#
# If GLPI runs in the Docker container $MENUMANAGER_CONTAINER, the tests are executed there,
# with the PHP version and extensions of the web server. Otherwise PHP is called directly.
#
# Besides the tests of the features, FuzzUnitTest and FuzzGlpiTest feed random and hostile input
# to the cleaning code and to every address of the plugin (MENUMANAGER_FUZZ_RUNS inputs per
# target, default 400; MENUMANAGER_FUZZ_SEED=<seed> repeats a run, the seed is printed).
#
# Code coverage is measured with Xdebug (MENUMANAGER_COVERAGE=0 switches it off): the report at the
# end shows per file which share of its lines and branches ran, the lines no test ran are listed
# in var/coverage/uncovered.txt.
set -u
cd "$(dirname "$0")"
container="${MENUMANAGER_CONTAINER:-}"
user="${MENUMANAGER_USER:-glpi}"
pattern="${1:-}"
failed=0

coverage="${MENUMANAGER_COVERAGE:-1}"
if [ -n "$container" ]; then
    # Path of the plugin inside the container.
    plugin_dir="${MENUMANAGER_CONTAINER_PATH:-/var/www/html/glpi/plugins/menumanager}"
else
    plugin_dir="$(cd .. && pwd)"
fi
# Coverage data of this run (the files of an earlier run are removed first)
coverage_dir=""
xdebug_mode="off"
if [ "$coverage" != "0" ]; then
    coverage_dir="$plugin_dir/var/coverage"
    xdebug_mode="coverage"
fi

# Runs a PHP file of tests/ with the arguments after it, in the container or directly
if [ -n "$container" ]; then
    # MENUMANAGER_UNINSTALL_TEST=1: GlpiTest also really uninstalls and installs the plugin
    runphp() {
        local file="$1"
        shift
        docker exec -e MENUMANAGER_UNINSTALL_TEST="${MENUMANAGER_UNINSTALL_TEST:-}" -e MENUMANAGER_COVERAGE_DIR="$coverage_dir" \
            -e MENUMANAGER_FUZZ_RUNS="${MENUMANAGER_FUZZ_RUNS:-}" -e MENUMANAGER_FUZZ_SEED="${MENUMANAGER_FUZZ_SEED:-}" \
            "$container" php -d xdebug.mode="$xdebug_mode" "$plugin_dir/tests/$file" "$@"
    }
    [ -z "$coverage_dir" ] || docker exec "$container" rm -rf "$coverage_dir"
else
    runphp() {
        local file="$1"
        shift
        MENUMANAGER_COVERAGE_DIR="$coverage_dir" php -d xdebug.mode="$xdebug_mode" "$file" "$@"
    }
    [ -z "$coverage_dir" ] || rm -rf "$coverage_dir"
fi

for test in php/*Test.php; do
    if [ -n "$pattern" ] && [[ "$test" != *"$pattern"* ]]; then
        continue
    fi
    echo "== $test"
    output=$(runphp "$test" "$user" 2>&1)
    status=$?
    # Hide start-up noise of the PHP installation (double extension lines, Xdebug).
    grep -v -E '^(PHP )?Warning: +(Failed loading Zend extension|Module ".*" is already loaded)|Cannot load Xdebug|^(PHP )?Deprecated: +PHP Startup|^$' <<< "$output"
    [ "$status" -eq 0 ] || failed=1
done

if [ -n "$coverage_dir" ]; then
    runphp php/coverage-report.php "$coverage_dir" 2>&1 | grep -v -E 'Cannot load Xdebug|Failed loading Zend extension'
    # No coverage data is a failure: the coverage is part of every run
    [ "${PIPESTATUS[0]}" -eq 0 ] || failed=1
fi

exit $failed
