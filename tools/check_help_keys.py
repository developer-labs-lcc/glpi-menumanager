#!/usr/bin/env python3
# Menu Manager – rename, hide, move and add entries of the GLPI main menu.
#
# @link      https://developer-labs.com/en/glpi-development/
# @copyright Developer Labs LLC
# @license   GPL-3.0-or-later – see LICENSE
# @version   0.9.0
"""Lists every key a "?" help button of the Menu Manager points to and checks that it lands on a
heading of the help: a chapter, a section (h4 / h5) or a question of the FAQ – not a bare paragraph.

Sources of "?" keys: mmhelp.button('<key>', …) in the templates, "help: '<key>'" in the setting
lists of config.html.twig (passed to mmhelp.button), helpButton('<key>' …) in editor.js and
help buttons built with a computed key (kind + '-bar'). Usage: tools/check_help_keys.py [plugin dir, default: the folder above tools] [rendered editor page]
Exit code 1 if a key does not land on a heading."""
import re, sys, pathlib
# The plugin: the first argument, else the folder above this script
root = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else pathlib.Path(__file__).resolve().parent.parent
help_src = (root / 'templates/help.html.twig').read_text()
# Kinds of targets in help.html.twig, by the first property after the key: "{key: 'x', icon: …}"
# a chapter, "q:" a question of the FAQ, "text:" a paragraph without a heading, anything else
# (title, sub, admin, pro) a section; a paragraph with "title:" has its own sub-heading
kinds = {}
for m in re.finditer(r"\{key: '([a-z0-9-]+)',\s*(\w+):", help_src):
    key, prop = m.group(1), m.group(2)
    kind = {'icon': 'chapter', 'q': 'question', 'text': 'paragraph'}.get(prop, 'section')
    # A paragraph with "title": rendered with its own sub-heading
    if kind == 'paragraph' and re.search(r"\{key: '" + re.escape(key) + r"', title:", help_src):
        kind = 'section'
    kinds[key] = kind
for m in re.finditer(r"\{key: '([a-z0-9-]+)', title:", help_src):
    kinds[m.group(1)] = 'subheading' if re.search(r"\{key: '" + re.escape(m.group(1)) + r"', title: [^}]*?, text:", help_src) else kinds.get(m.group(1), 'section')
keys = {}
def add(key, where):
    keys.setdefault(key, set()).add(where)
for path in list((root / 'templates').glob('*.twig')):
    text = path.read_text()
    for m in re.finditer(r"mmhelp\.button\(\s*'([a-z0-9-]+)'", text):
        add(m.group(1), path.name)
    if path.name == 'config.html.twig':
        for m in re.finditer(r"\bhelp: '([a-z0-9-]+)'", text):
            add(m.group(1), path.name + ' (settings list)')
        for m in re.finditer(r"data-mm-help=\"([a-z0-9-]+)\"", text):
            add(m.group(1), path.name + ' (data-mm-help)')
js = (root / 'public/js/editor.js').read_text()
for m in re.finditer(r"helpButton\(\s*'([a-z0-9-]+)'", js):
    add(m.group(1), 'editor.js')
for kind in ('header', 'footer'):
    add(kind + '-bar', 'editor.js (bars)')
if len(sys.argv) > 2:
    page = pathlib.Path(sys.argv[2]).read_text()
    for m in re.finditer(r'class="[^"]*mm-help-button[^"]*" data-mm-help="([a-z0-9-]+)"', page):
        add(m.group(1), 'rendered page')
bad = []
for key in sorted(keys):
    kind = kinds.get(key, 'MISSING')
    ok = kind in ('chapter', 'section', 'subheading', 'question')
    if not ok:
        bad.append((key, kind, sorted(keys[key])))
print(f'{len(keys)} "?" keys, {len(keys) - len(bad)} land on a heading, {len(bad)} do not')
for key, kind, where in bad:
    print(f'  {key}: {kind} ({", ".join(where)})')
sys.exit(1 if bad else 0)
