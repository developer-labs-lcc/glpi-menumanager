#!/usr/bin/env bash
# Menu Manager – rename, hide, move and add entries of the GLPI main menu.
#
# @link      https://developer-labs.com/en/glpi-development/
# @copyright Developer Labs LLC
# @license   GPL-3.0-or-later – see LICENSE
# @version   0.9.0
# @created   2026-10-23
#
# Browser test of the menu editor: renders the editor page with GLPI (tests/ui/render_editor.php),
# opens it in headless Chromium with tests/ui/editor-test.js, which clicks through the editor, and
# prints the results. Then tests/ui/usermenu-test.html: GLPI's user menu arranged by menumanager.js,
# and tests/ui/header-test.html, tests/ui/header-full-test.html: the header built by menumanager.js,
# tests/ui/frequent-test.html: "Frequently visited" (stars, favorites bar, click reports),
# tests/ui/layouts-test.html: horizontal layout, right-to-left pages, a narrow window and a page load
# with the extra menu as a column (its stand-in before panel.js, built before DOMContentLoaded).
# Needs no login: GLPI's styles and scripts are loaded from $GLPI_URL.
#
# Variables: CHROMIUM (browser binary; for an AppImage use an extracted copy, see README), GLPI_URL (address of this GLPI, default
# https://glpi.localhost), MENUMANAGER_CONTAINER / MENUMANAGER_USER as for tests/run.sh,
# MENUMANAGER_CONTAINER_PATH (required with a container: the plugin in a pure test instance – the
# run replaces its layouts, settings and backup for a while),
# SCREENSHOT (optional file for a screenshot of the editor after the test).
set -u
cd "$(dirname "$0")/../.."
chromium="${CHROMIUM:-chromium}"
url="${GLPI_URL:-https://glpi.localhost}"
container="${MENUMANAGER_CONTAINER:-}"
user="${MENUMANAGER_USER:-glpi}"
mkdir -p var
page="var/editor.html"

if [ -n "$container" ]; then
    # No default: the test replaces layouts, settings and the backup of the instance for its run
    # (and puts them back afterwards), so it must never hit an instance people work in
    in_container="${MENUMANAGER_CONTAINER_PATH:-}"
    if [ -z "$in_container" ]; then
        echo "MENUMANAGER_CONTAINER_PATH must name the plugin in a test instance (e.g. /var/www/html/glpi12-auto/plugins/menumanager)" >&2
        exit 1
    fi
    # The instance may be another copy of the plugin than this folder: the page is fetched from there
    # (else the page left here by an earlier run would be tested)
    rm -f "$page"
    docker exec "$container" php "$in_container/tests/ui/render_editor.php" "$user" "$in_container/$page" "$url" >/dev/null 2>&1
    # (through a second file: this folder can be that copy, and ">" would empty the file being read)
    docker exec "$container" cat "$in_container/$page" > "$page.fetched" && mv "$page.fetched" "$page"
else
    php tests/ui/render_editor.php "$user" "$page" "$url" >/dev/null 2>&1
fi
[ -s "$page" ] || { echo "editor page could not be rendered" >&2; exit 1; }

# The test script runs after the editor (appended at the end of the page).
cp "$page" var/editor-test.html
printf '<script>%s</script>\n' "$(cat tests/ui/editor-test.js)" >> var/editor-test.html

profile=$(mktemp -d)
trap 'rm -rf "$profile"' EXIT
# Fresh profile; web security off only so the local file may load GLPI's fonts from $GLPI_URL.
flags=(--headless=new --no-sandbox --disable-gpu --user-data-dir="$profile" --ignore-certificate-errors
       --disable-web-security --allow-file-access-from-files --window-size=1400,1600 --virtual-time-budget=400000)
# Opens a page and keeps its DOM ($2). Headless Chromium now and then ends without anything (it
# crashed or gave up): then the page is opened again, up to three times in all, and a retry is
# reported; a page that has a result never runs twice.
dump() {
    local try
    for try in 1 2 3; do
        # (extra flags for one page after the first two arguments)
        "$chromium" "${flags[@]}" "${@:3}" --dump-dom "$1" 2>/dev/null > "$2"
        # (the pages write their results into <pre id="ui-result">[...]</pre>)
        if grep -q '<pre id="ui-result">\[' "$2"; then
            return
        fi
        [ "$try" = 3 ] || echo "  (no result from $2, Chromium started again)"
    done
}
dump "file://$PWD/var/editor-test.html" var/editor-test.dom
if [ -n "${SCREENSHOT:-}" ]; then
    "$chromium" "${flags[@]}" --screenshot="$SCREENSHOT" "file://$PWD/var/editor-test.html" >/dev/null 2>&1
fi
# Second page: GLPI's user menu arranged by menumanager.js (static page, needs no GLPI)
dump "file://$PWD/tests/ui/usermenu-test.html" var/usermenu-test.dom
# Third page: the header with parts of GLPI's top bar moved into it (static page, needs no GLPI)
dump "file://$PWD/tests/ui/header-test.html" var/header-test.dom
dump "file://$PWD/tests/ui/header-full-test.html" var/header-full-test.dom
# GLPI's horizontal layout, right-to-left pages and a narrow window (extra menu). Headless Chromium
# has no mouse: the page is told it has one, so the menus hiding at the edge (CSS "hover") apply
dump "file://$PWD/tests/ui/frequent-test.html" var/frequent-test.dom
dump "file://$PWD/tests/ui/layouts-test.html" var/layouts-test.dom \
    --blink-settings=primaryPointerType=4,availablePointerTypes=4,primaryHoverType=2,availableHoverTypes=2

# The results are in <pre id="ui-result">[...]</pre> of each page.
python3 - var/editor-test.dom var/usermenu-test.dom var/header-test.dom var/header-full-test.dom var/frequent-test.dom var/layouts-test.dom <<'PY'
import html, json, re, sys
failures = 0
for dom in sys.argv[1:]:
    page = open(dom, encoding='utf-8').read()
    # The last match: the comment of editor-test.js mentions the element too.
    matches = re.findall(r'<pre id="ui-result">(\[.*?)</pre>', page, re.S)
    match = matches[-1] if matches else None
    if not match:
        print(f'  FAIL no test result in {dom}')
        # The last check reached (editor-test.js writes it into <pre id="ui-progress">)
        progress = re.findall(r'<pre id="ui-progress" hidden[^>]*>(.*?)</pre>', page, re.S)
        if progress:
            print('       last check reached: ' + html.unescape(progress[-1]))
        failures += 1
        continue
    for r in json.loads(html.unescape(match)):
        print(('  OK   ' if r['ok'] else '  FAIL ') + r['label'] + (f"  -> {r['extra']}" if r['extra'] else ''))
        failures += 0 if r['ok'] else 1
print(f'FAILURES: {failures}')
sys.exit(1 if failures else 0)
PY
