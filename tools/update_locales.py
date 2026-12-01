#!/usr/bin/env python3
# Menu Manager – rename, hide, move and add entries of the GLPI main menu.
#
# @link      https://developer-labs.com/en/glpi-development/
# @copyright Developer Labs LLC
# @license   GPL-3.0-or-later – see LICENSE
# @version   0.9.0
# @created   2026-10-23
"""Updates the translation files of the Menu Manager plugin.

  1. Extracts all strings of the domain "menumanager" from the PHP and Twig files
     into locales/menumanager.pot (with file:line references),
  2. merges them into all locales/*.po files (existing translations are kept, new strings
     appear untranslated, changed ones as "fuzzy", strings no longer used are removed),
  3. compiles the .mo files and prints statistics per language.

Usage:  tools/update_locales.py [--check]

  --check  only report missing / untranslated / fuzzy entries, do not change any file
           (exit code 1 if a language other than English is incomplete).

After translating new entries, run the script again and clear the GLPI cache
(bin/console cache:clear), because GLPI caches translations in production mode.

Only calls with the explicit domain are extracted, e.g. __('Text', 'menumanager'),
_n('One', 'Many', $n, 'menumanager'), _x('context', 'Text', 'menumanager').
The texts of the editor's JavaScript come from ConfigController::getEditorTexts().
Calls without domain (GLPI core strings) or with another domain are ignored.

Requires GNU gettext (msgmerge, msgattrib, msgfmt) and python3.
"""

import glob
import os
import re
import subprocess
import sys
import tempfile

DOMAIN = 'menumanager'
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
POT = os.path.join(ROOT, 'locales', DOMAIN + '.pot')

# A quoted string literal: '...' or "..." including backslash escapes (e.g. 'It\'s').
STRING = r"""('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")"""
SPACE = r'\s*'
COMMA = SPACE + ',' + SPACE

# __('msg', 'domain') and __s('msg', 'domain')
RE_SINGULAR = re.compile(r'\b__s?\(' + SPACE + STRING + COMMA + STRING + SPACE + r'\)', re.S)
# _x('context', 'msg', 'domain') and _sx(...)
RE_CONTEXT = re.compile(r'\b_s?x\(' + SPACE + STRING + COMMA + STRING + COMMA + STRING + SPACE + r'\)', re.S)
# _n('singular', 'plural', <count expression without commas>, 'domain') and _sn(...)
RE_PLURAL = re.compile(r'\b_s?n\(' + SPACE + STRING + COMMA + STRING + COMMA + r'[^,]+?' + COMMA + STRING + SPACE + r'\)', re.S)
# _nx('context', 'singular', 'plural', <count>, 'domain')
RE_PLURAL_CONTEXT = re.compile(r'\b_nx\(' + SPACE + STRING + COMMA + STRING + COMMA + STRING + COMMA + r'[^,]+?' + COMMA + STRING + SPACE + r'\)', re.S)


def unquote(literal: str) -> str:
    """Returns the value of a PHP/JS/Twig string literal (quotes removed, escapes resolved)."""
    quote, body = literal[0], literal[1:-1]
    if quote == "'":
        # Single quotes: only \' and \\ are escapes
        return re.sub(r"\\([\\'])", r'\1', body)
    # Double quotes: \" \\ \n \t \$ are escapes
    escapes = {'n': '\n', 't': '\t', '"': '"', '\\': '\\', '$': '$'}
    return re.sub(r'\\(.)', lambda m: escapes.get(m.group(1), '\\' + m.group(1)), body)


def po_quote(text: str) -> str:
    """Formats a text as a quoted .po string."""
    return '"' + text.replace('\\', '\\\\').replace('"', '\\"').replace('\n', '\\n').replace('\t', '\\t') + '"'


def source_files() -> list:
    """All files which may contain translatable strings (without vendor and node_modules)."""
    files = []
    for pattern in ('*.php', 'src/**/*.php', 'templates/*.twig'):
        files += glob.glob(os.path.join(ROOT, pattern), recursive=True)
    return sorted(set(files))


def extract() -> dict:
    """Returns {(context, msgid, plural): [references]} of all strings of the domain."""
    entries = {}

    def add(context, msgid, plural, path, source, pos):
        line = source.count('\n', 0, pos) + 1
        entries.setdefault((context, msgid, plural), []).append(f'{os.path.relpath(path, ROOT)}:{line}')

    for path in source_files():
        source = open(path, encoding='utf-8').read()
        for m in RE_SINGULAR.finditer(source):
            if unquote(m.group(2)) == DOMAIN:
                add(None, unquote(m.group(1)), None, path, source, m.start())
        for m in RE_CONTEXT.finditer(source):
            if unquote(m.group(3)) == DOMAIN:
                add(unquote(m.group(1)), unquote(m.group(2)), None, path, source, m.start())
        for m in RE_PLURAL.finditer(source):
            if unquote(m.group(3)) == DOMAIN:
                add(None, unquote(m.group(1)), unquote(m.group(2)), path, source, m.start())
        for m in RE_PLURAL_CONTEXT.finditer(source):
            if unquote(m.group(4)) == DOMAIN:
                add(unquote(m.group(1)), unquote(m.group(2)), unquote(m.group(3)), path, source, m.start())

    # A string used as singular and in a plural call can only exist once in a .po file:
    # keep the plural entry (its msgstr[0] is also used for the singular call).
    for (context, msgid, plural) in [k for k in entries if k[2] is not None]:
        if (context, msgid, None) in entries:
            entries[(context, msgid, plural)] += entries.pop((context, msgid, None))
    return entries


def write_pot(entries: dict) -> None:
    """Writes the template file locales/menumanager.pot."""
    out = [
        'msgid ""', 'msgstr ""',
        '"Project-Id-Version: GLPI plugin menumanager\\n"',
        '"MIME-Version: 1.0\\n"',
        '"Content-Type: text/plain; charset=UTF-8\\n"',
        '"Content-Transfer-Encoding: 8bit\\n"',
        '"Plural-Forms: nplurals=INTEGER; plural=EXPRESSION;\\n"',
        '',
    ]
    for (context, msgid, plural), refs in sorted(entries.items(), key=lambda e: (sorted(e[1])[0], e[0][1])):
        out.append('#: ' + ' '.join(sorted(set(refs))))
        # Mark strings with placeholders so that "msgfmt --check" verifies them in every language
        if re.search(r'%(\d+\$)?[sdf]', msgid + (plural or '')):
            out.append('#, php-format')
        if context is not None:
            out.append('msgctxt ' + po_quote(context))
        out.append('msgid ' + po_quote(msgid))
        if plural is None:
            out.append('msgstr ""')
        else:
            out += ['msgid_plural ' + po_quote(plural), 'msgstr[0] ""', 'msgstr[1] ""']
        out.append('')
    open(POT, 'w', encoding='utf-8').write('\n'.join(out))


def fill_english(po: str) -> None:
    """Sets the translation of every entry of an English .po file to the source text
    (msgstr = msgid, msgstr[0] = msgid, msgstr[1] = msgid_plural) and removes "fuzzy"."""
    blocks = open(po, encoding='utf-8').read().split('\n\n')
    for i, block in enumerate(blocks):
        # msgid / msgid_plural as written in the file (still quoted, escapes unchanged)
        msgid = re.search(r'^msgid (".*")$', block, re.M)
        plural = re.search(r'^msgid_plural (".*")$', block, re.M)
        if not msgid or msgid.group(1) == '""':
            continue
        lines = []
        for line in block.split('\n'):
            if line.startswith('#,'):
                # Keep all flags except "fuzzy"
                flags = [f.strip() for f in line[2:].split(',') if f.strip() and f.strip() != 'fuzzy']
                if flags:
                    lines.append('#, ' + ', '.join(flags))
            elif line.startswith('msgstr'):
                continue
            elif not line.startswith('"') or not lines or not lines[-1].startswith('msgstr'):
                lines.append(line)
        if plural:
            lines += ['msgstr[0] ' + msgid.group(1), 'msgstr[1] ' + plural.group(1)]
        else:
            lines.append('msgstr ' + msgid.group(1))
        blocks[i] = '\n'.join(lines)
    open(po, 'w', encoding='utf-8').write('\n\n'.join(blocks))


def statistics(po: str) -> str:
    """Returns the statistics line of msgfmt (translated / fuzzy / untranslated)."""
    result = subprocess.run(['msgfmt', '--check', '--statistics', '-o', os.devnull, po],
                            capture_output=True, text=True, env={**os.environ, 'LC_ALL': 'C'})
    return (result.stderr or result.stdout).strip().splitlines()[-1]


def main() -> int:
    check_only = '--check' in sys.argv
    entries = extract()
    languages = sorted(glob.glob(os.path.join(ROOT, 'locales', '*.po')))

    if check_only:
        # Merge into temporary copies and report the result
        incomplete = False
        with tempfile.TemporaryDirectory() as tmp:
            global POT
            POT = os.path.join(tmp, DOMAIN + '.pot')
            write_pot(entries)
            for po in languages:
                copy = os.path.join(tmp, os.path.basename(po))
                subprocess.run(['msgmerge', '--quiet', '--no-wrap', '--no-fuzzy-matching', '-o', copy, po, POT], check=True)
                stats = statistics(copy)
                print(f'{os.path.basename(po)}: {stats}')
                if not os.path.basename(po).startswith('en_') and ('fuzzy' in stats or 'untranslated' in stats):
                    incomplete = True
        return 1 if incomplete else 0

    write_pot(entries)
    for po in languages:
        # Merge: keep existing translations, add new strings, drop strings no longer used
        # (no fuzzy matching: its guesses for new strings are mostly wrong)
        subprocess.run(['msgmerge', '--quiet', '--no-wrap', '--no-fuzzy-matching', '--update', '--backup=none', po, POT], check=True)
        subprocess.run(['msgattrib', '--no-wrap', '--no-obsolete', '-o', po, po], check=True)
        # English: the source texts are English already, use them as translations
        if os.path.basename(po).startswith('en_'):
            fill_english(po)
        subprocess.run(['msgfmt', '--check', '-o', po[:-3] + '.mo', po], check=True)
        print(f'{os.path.basename(po)}: {statistics(po)}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
