<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */

// Layout: cleaning of input (names, icons, addresses, structure) and completion with GLPI's
// menu. Needs no database.

use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\AutoHide;
use GlpiPlugin\Menumanager\Changes;
use GlpiPlugin\Menumanager\Cleanup;
use GlpiPlugin\Menumanager\Explain;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\Footer;
use GlpiPlugin\Menumanager\Frequent;
use GlpiPlugin\Menumanager\HtmlText;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\LicenceKey;
use GlpiPlugin\Menumanager\LicenceReturn;
use GlpiPlugin\Menumanager\LinkTargets;
use GlpiPlugin\Menumanager\MenuRenderer;
use GlpiPlugin\Menumanager\Placeholders;
use GlpiPlugin\Menumanager\PluginMenu;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\QrCode;
use GlpiPlugin\Menumanager\Recent;
use GlpiPlugin\Menumanager\Stats;
use GlpiPlugin\Menumanager\Templates;
use GlpiPlugin\Menumanager\Transfer;
use GlpiPlugin\Menumanager\UserMenu;

require __DIR__ . '/unit.php';
require __DIR__ . '/licence_keys.php';

section('Names');
check('plain name kept', Layout::sanitizeLabel('Wissensdatenbank') === 'Wissensdatenbank');
check('no HTML tag possible', Layout::sanitizeLabel('<script>alert(1)</script>Wiki') === 'scriptalert(1)/scriptWiki');
check('whitespace and control characters collapsed', Layout::sanitizeLabel("  a \n\t b\x07 ") === 'a b');
check('"&" and quotes are kept (plain text)', Layout::sanitizeLabel('R&D "Team"') === 'R&D "Team"');
check('cut to ' . Layout::MAX_LABEL . ' characters', mb_strlen(Layout::sanitizeLabel(str_repeat('ä', 300))) === Layout::MAX_LABEL);
check('non-string gives empty name', Layout::sanitizeLabel(['x']) === '');
$labels = Layout::sanitizeLabels(['de_DE' => ' Hilfe ', 'en_GB' => '', 'x' => 'bad', 'es_419' => 'Ayuda', 'de_DE<' => 'bad']);
check('names per language: valid codes, empty ones dropped', $labels === ['de_DE' => 'Hilfe', 'es_419' => 'Ayuda'], json_encode($labels) ?: '');

section('Icons');
check('Tabler classes kept', Layout::sanitizeIcon('ti ti-book') === 'ti ti-book');
check('uppercase lowered, duplicates removed', Layout::sanitizeIcon('TI ti  ti-Book') === 'ti ti-book');
check('cannot leave the class attribute', Layout::sanitizeIcon('ti" onmouseover="alert(1)') === '');
check('valid classes next to invalid ones kept', Layout::sanitizeIcon('ti ti-book x"y') === 'ti ti-book');
check('internal classes removed', Layout::sanitizeIcon('ti ti-x mm-hidden mm-newtab') === 'ti ti-x');

section('Addresses');
check('https address', Layout::sanitizeUrl('https://wiki.example.com/a?b=c#d') === 'https://wiki.example.com/a?b=c#d');
check('http address', Layout::sanitizeUrl('HTTP://intranet') === 'HTTP://intranet');
check('page of GLPI', Layout::sanitizeUrl('/front/ticket.php?criteria[0][field]=12') === '/front/ticket.php?criteria[0][field]=12');
check('surrounding spaces trimmed', Layout::sanitizeUrl('  /front/ticket.php ') === '/front/ticket.php');
foreach (['javascript:alert(1)', 'JAVASCRIPT:alert(1)', 'data:text/html,x', '//evil.example', 'https://', 'front/ticket.php', '/a b', '/a"b', "/a\nb", 'https://x/<script>', 'ftp://x', 'https:/\\evil'] as $bad) {
    check('rejected: ' . json_encode($bad), Layout::sanitizeUrl($bad) === '');
}
// Pages of GLPI: no "." or ".." part, also written "%2e" (would lead out of GLPI's folder)
foreach (['/../otherapp/', '/%2E%2e/x', '/front/../x.php', '/a/./b', '/a/..', '/.', '/%2e/x'] as $bad) {
    check('rejected (path leaves GLPI): ' . json_encode($bad), Layout::sanitizeUrl($bad) === '');
}
check('dots elsewhere are kept: in names, parameters and other websites', Layout::sanitizeUrl('/front/x.php?p=../y') === '/front/x.php?p=../y'
    && Layout::sanitizeUrl('/a..b/.c') === '/a..b/.c' && Layout::sanitizeUrl('https://ex.org/../x') === 'https://ex.org/../x');
// Patterns end with "D": "$" is the very end, not also before a final line break
check('a line break after a valid value is refused (click keys)', preg_match(Stats::KEY_PATTERN, "deadbeef\n") === 0
    && preg_match(Stats::KEY_PATTERN, 'deadbeef') === 1);
check('external address detected', Layout::isExternalUrl('https://x') && !Layout::isExternalUrl('/front/x.php'));

section('Structure');
$clean = Layout::sanitize([
    'sectors' => [
        ['id' => 'assets', 'hidden' => 1, 'label' => 'Inventar', 'evil' => 'x', 'entries' => [
            ['sector' => 'assets', 'key' => 'computer', 'label' => 'PCs', 'hidden' => true],
            ['sector' => 'assets', 'key' => 'computer'],                 // duplicate: dropped
            ['sector' => '', 'key' => 'monitor'],                       // no section: dropped
            ['custom' => true, 'id' => 'cabcd1234', 'label' => 'Wiki', 'url' => 'https://wiki', 'newtab' => 1],
            ['custom' => true, 'id' => 'cbad0001', 'label' => 'Bad', 'url' => 'javascript:alert(1)'], // bad address
            ['custom' => true, 'id' => 'cnoname1', 'url' => '/front/x.php'],                      // no name
            ['custom' => true, 'id' => 'X-1', 'label' => 'Bad id', 'url' => '/front/x.php'],      // bad id
        ]],
        ['id' => 'assets'],                                             // duplicate section: dropped
        ['id' => 'cnewsec01', 'custom' => true, 'labels' => ['de_DE' => 'Eigenes'], 'entries' => []],
        ['id' => 'cnoname02', 'custom' => true, 'entries' => []],      // own section without name: dropped
        ['id' => 'not-custom-pattern', 'custom' => true, 'label' => 'x'], // bad id: dropped
        'garbage',
    ],
]);
check('valid sections kept', keys(array_column($clean['sectors'], null, 'id')) === 'assets,cnewsec01', keys(array_column($clean['sectors'], null, 'id')));
$assets = $clean['sectors'][0];
check('unknown fields dropped, flags as booleans', !isset($assets['evil']) && $assets['hidden'] === true);
check('valid entries kept', implode(',', array_column($assets['entries'], 'id')) === 'assets/computer,cabcd1234', implode(',', array_column($assets['entries'], 'id')));
check('entry of GLPI gets its id', $assets['entries'][0]['id'] === 'assets/computer' && $assets['entries'][0]['label'] === 'PCs');
check('own link complete', $assets['entries'][1]['url'] === 'https://wiki' && $assets['entries'][1]['target'] === 'blank');

section('Own links: how they open, page options');
$link = static fn(array $extra): array => Layout::sanitize(['sectors' => [['id' => 'cs0001', 'custom' => true, 'label' => 'S', 'entries' => [
    ['custom' => true, 'id' => 'cl0001', 'label' => 'L', 'url' => 'https://example.com'] + $extra,
]]]])['sectors'][0]['entries'][0] ?? [];
check('default: same tab', ($link([])['target'] ?? '') === 'self');
check('new tab', ($link(['target' => 'blank'])['target'] ?? '') === 'blank');
check('embedded', ($link(['target' => 'embed'])['target'] ?? '') === 'embed');
check('older layouts: "newtab" means a new tab', ($link(['newtab' => true])['target'] ?? '') === 'blank' && !isset($link(['newtab' => true])['newtab']));
check('unknown target: same tab', ($link(['target' => 'popup'])['target'] ?? '') === 'self');
$internal = Layout::sanitize(['sectors' => [['id' => 'cs0001', 'custom' => true, 'label' => 'S', 'entries' => [
    ['custom' => true, 'id' => 'cl0002', 'label' => 'L', 'url' => '/front/ticket.php', 'target' => 'embed'],
]]]])['sectors'][0]['entries'][0];
check('pages of GLPI are not embedded', $internal['target'] === 'self');
$options = $link(['collapse' => 1, 'noheader' => 'yes', 'hidemenus' => '1']);
check('page options as booleans; "collapse" and "hidemenus" exclude each other (hidden menus win)', ($options['collapse'] ?? null) === false && ($options['noheader'] ?? null) === true && ($options['hidemenus'] ?? null) === true);
check('… "collapse" alone kept', ($link(['collapse' => 1])['collapse'] ?? null) === true);
check('… off when not given', ($link([])['hidemenus'] ?? null) === false);
check('"Hide the footer" only stored when set', ($link(['nofooter' => '1'])['nofooter'] ?? null) === true && !array_key_exists('nofooter', $link([])) && !array_key_exists('nofooter', $link(['nofooter' => 0])));
$glpi = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer', 'collapse' => true, 'hidemenus' => true]]]]])['sectors'][0]['entries'][0];
check('page options for entries of GLPI', $glpi['collapse'] === false && $glpi['noheader'] === false && $glpi['hidemenus'] === true && $glpi['target'] === 'self' && $glpi['url'] === '');
check('page options in the order of MenuRenderer::VIEW_OPTIONS', MenuRenderer::withViewOptions('/front/ticket.php', ['noheader' => true, 'collapse' => true]) === '/front/ticket.php?mm_view=collapse,noheader'
    && MenuRenderer::withViewOptions('/front/ticket.php', ['hidemenus' => true, 'noheader' => true, 'collapse' => true]) === '/front/ticket.php?mm_view=noheader,hidemenus'
    && MenuRenderer::withViewOptions('/front/ticket.php', ['nofooter' => true, 'noheader' => true]) === '/front/ticket.php?mm_view=noheader,nofooter');
$separator_nofooter = Layout::sanitize(['sectors' => [['id' => 'cown0009', 'custom' => true, 'label' => 'S', 'entries' => [['custom' => true, 'id' => 'csep0009', 'kind' => 'separator', 'nofooter' => true]]]]])['sectors'][0]['entries'][0] ?? [];
check('… "Hide the footer" not on separators', !array_key_exists('nofooter', $separator_nofooter), (string) json_encode($separator_nofooter));

check('garbage gives an empty layout', Layout::sanitize('x') === ['sectors' => []] && Layout::sanitize(null) === ['sectors' => []]);
$many = Layout::sanitize(['sectors' => array_map(static fn(int $i): array => ['id' => "s$i"], range(1, 80))]);
check('at most ' . Layout::MAX_SECTORS . ' sections', count($many['sectors']) === Layout::MAX_SECTORS);
check('sanitize is idempotent', Layout::sanitize($clean) === $clean);

section('Name for a language');
$node = ['label' => 'Inventar', 'labels' => ['en_GB' => 'Inventory']];
check('language-specific name wins', Layout::labelFor($node, 'en_GB', 'Assets') === 'Inventory');
check('else the name for all languages', Layout::labelFor($node, 'fr_FR', 'Assets') === 'Inventar');
check('else the name of GLPI', Layout::labelFor(['label' => '', 'labels' => []], 'fr_FR', 'Assets') === 'Assets');

section('Text colours');
$layout = Layout::sanitize(['sectors' => [['id' => 'assets', 'color' => '#ff0000', 'entries' => [
    ['sector' => 'assets', 'key' => 'computer', 'color' => ' #AA3300 '],
    ['custom' => true, 'id' => 'ccol0001', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'color' => '#112233'],
    ['custom' => true, 'id' => 'ccol0002', 'kind' => 'separator', 'label' => 'Heading', 'color' => '#00ff00'],
    ['sector' => 'assets', 'key' => 'monitor', 'color' => 'red'],
    ['sector' => 'assets', 'key' => 'printer', 'color' => '#abc" onmouseover="x'],
]]]]);
$colors = array_map(static fn(array $entry): string => $entry['color'] ?? '-', $layout['sectors'][0]['entries']);
check('own text colour of entries, links and headings ("#rrggbb", lowercase)', $colors === ['#aa3300', '#112233', '#00ff00', '-', '-'], implode(',', $colors));
check('… no field without a colour; sections keep theirs', !array_key_exists('color', $layout['sectors'][0]['entries'][3]) && ($layout['sectors'][0]['color'] ?? '') === '#ff0000');
$user_menu = UserMenu::sanitize([['key' => 'logout', 'color' => '#AA0000'], ['key' => 'preference', 'color' => 'red']]);
check('user menu: own text colour of its entries of GLPI, given to the page', ($user_menu[0]['color'] ?? '') === '#aa0000' && !isset($user_menu[1]['color'])
    && (UserMenu::render($user_menu, 'en_GB', 0, null, null, '')[0]['color'] ?? '') === '#aa0000');

section('Description and mark');
$layout = Layout::sanitize(['sectors' => [['id' => 'assets', 'description' => 'Section', 'tag' => 'New', 'entries' => [
    ['sector' => 'assets', 'key' => 'computer', 'description' => " All <b>computers</b>\n ", 'tag' => 'New', 'tag_until' => '2027-01-31'],
    ['custom' => true, 'id' => 'cext0001', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'description' => str_repeat('x', 300), 'tag' => str_repeat('y', 30), 'tag_until' => 'soon'],
    ['custom' => true, 'id' => 'cext0002', 'kind' => 'separator', 'label' => 'Heading', 'description' => 'no', 'tag' => 'no'],
    ['sector' => 'assets', 'key' => 'monitor', 'tag' => '', 'tag_until' => '2027-01-31'],
]]]]);
[$computer, $wiki, $heading, $monitor] = $layout['sectors'][0]['entries'];
check('description: plain text, no HTML', ($computer['description'] ?? '') === 'All bcomputers/b' && ($computer['tag'] ?? '') === 'New' && ($computer['tag_until'] ?? '') === '2027-01-31');
check('… cut to ' . Layout::MAX_DESCRIPTION . ' characters, the mark to ' . Layout::MAX_TAG . ', an invalid day dropped', mb_strlen($wiki['description'] ?? '') === Layout::MAX_DESCRIPTION
    && mb_strlen($wiki['tag'] ?? '') === Layout::MAX_TAG && !isset($wiki['tag_until']));
check('keyboard shortcut: one letter or digit, lowercase', (Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [
    ['sector' => 'assets', 'key' => 'computer', 'shortcut' => 'H'], ['sector' => 'assets', 'key' => 'monitor', 'shortcut' => 'ab'], ['sector' => 'assets', 'key' => 'printer', 'shortcut' => '#'],
]]]])['sectors'][0]['entries'] ?? []) === array_merge(
    [array_merge(Layout::sanitizeEntry(['sector' => 'assets', 'key' => 'computer']) ?? [], ['shortcut' => 'h'])],
    [Layout::sanitizeEntry(['sector' => 'assets', 'key' => 'monitor']), Layout::sanitizeEntry(['sector' => 'assets', 'key' => 'printer'])],
));
$homes = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer', 'home' => true], ['sector' => 'assets', 'key' => 'monitor', 'home' => 1]]],
    ['id' => 'helpdesk', 'entries' => [['sector' => 'helpdesk', 'key' => 'ticket', 'home' => true]]]]]);
check('start page: only the first one of the layout kept', ($homes['sectors'][0]['entries'][0]['home'] ?? false) === true && !isset($homes['sectors'][0]['entries'][1]['home'])
    && !isset($homes['sectors'][1]['entries'][0]['home']));
check('… not for separators and sections, no day without a mark', !isset($heading['description']) && !isset($heading['tag']) && !isset($layout['sectors'][0]['description'])
    && !isset($monitor['tag']) && !isset($monitor['tag_until']));

section('Separators and profiles');
$own = Layout::sanitize(['sectors' => [['id' => 'cs0002', 'custom' => true, 'label' => 'S', 'profiles' => ['4', 4, 0, -1, 'x', 2], 'entries' => [
    ['custom' => true, 'id' => 'csep0001', 'kind' => 'separator'],
    ['custom' => true, 'id' => 'csep0002', 'kind' => 'separator', 'label' => 'Software', 'icon' => 'ti ti-x', 'url' => 'https://x', 'collapse' => true],
    ['custom' => true, 'id' => 'clnk0009', 'kind' => 'unknown', 'label' => 'L', 'url' => '/front/x.php', 'profiles' => [7]],
]]]])['sectors'][0];
check('profiles: valid ids, unique, sorted', $own['profiles'] === [2, 4], json_encode($own['profiles']) ?: '');
check('separator without name kept (a line)', ($own['entries'][0]['kind'] ?? '') === 'separator' && $own['entries'][0]['label'] === '');
check('separator: no icon, address or page options', $own['entries'][1]['icon'] === '' && !isset($own['entries'][1]['url']) && $own['entries'][1]['collapse'] === false && $own['entries'][1]['label'] === 'Software');
check('unknown kind: a link', ($own['entries'][2]['kind'] ?? '') === 'link' && $own['entries'][2]['profiles'] === [7]);
check('visible without limit', Layout::isVisibleFor(['profiles' => []], 4));
check('visible for a listed profile', Layout::isVisibleFor(['profiles' => [2, 4]], 4));
check('not visible for other profiles', !Layout::isVisibleFor(['profiles' => [2, 4]], 5));
check('visible when no profile is known', Layout::isVisibleFor(['profiles' => [2]], null));

section('Completion with the menu of GLPI');
$complete = Layout::complete(['sectors' => []], native_menu());
check('without layout: all shown sections of GLPI in their order', keys(array_column($complete['sectors'], null, 'id')) === 'assets,helpdesk,tools,config');
check('"My settings" (not shown by GLPI) is not editable', !in_array('preference', array_column($complete['sectors'], 'id'), true));
check('only entries with a menu link', implode(',', array_column($complete['sectors'][2]['entries'], 'key')) === 'project,knowbaseitem');
check('names and icons of GLPI filled in', $complete['sectors'][0]['title'] === 'Assets' && $complete['sectors'][0]['entries'][0]['nicon'] === 'ti ti-device-laptop');

$layout = Layout::sanitize(['sectors' => [
    ['id' => 'tools', 'entries' => [['sector' => 'tools', 'key' => 'project']]],
    ['id' => 'gone', 'title' => 'Old plugin', 'entries' => [['sector' => 'gone', 'key' => 'x', 'title' => 'X']]],
    ['id' => 'assets', 'entries' => [
        ['sector' => 'helpdesk', 'key' => 'ticket'],
        ['sector' => 'assets', 'key' => 'monitor'],
    ]],
]]);
$complete = Layout::complete($layout, native_menu());
$ids = array_column($complete['sectors'], 'id');
check('order of the layout first, unknown sections of GLPI at the end', implode(',', $ids) === 'tools,gone,assets,helpdesk,config', implode(',', $ids));
check('new entry of GLPI at the end of its section', implode(',', array_column($complete['sectors'][0]['entries'], 'key')) === 'project,knowbaseitem');
check('moved entry stays where the layout has it', implode(',', array_column($complete['sectors'][2]['entries'], 'key')) === 'ticket,monitor,computer,allassets');
check('moved entry is not added again in its GLPI section', implode(',', array_column($complete['sectors'][3]['entries'], 'key')) === 'problem');
check('section missing in GLPI marked unavailable', $complete['sectors'][1]['available'] === false && $complete['sectors'][1]['title'] === 'Old plugin');
check('entry missing in GLPI marked unavailable', $complete['sectors'][1]['entries'][0]['available'] === false);
check('existing ones marked available', $complete['sectors'][0]['available'] === true && $complete['sectors'][0]['entries'][0]['available'] === true);

check('additions to a saved layout marked as new', ($complete['sectors'][3]['isnew'] ?? false) === true && ($complete['sectors'][0]['entries'][1]['isnew'] ?? false) === true);
check('… entries of the layout not', !isset($complete['sectors'][0]['entries'][0]['isnew']));
check('without a saved layout nothing is new', !in_array(true, array_column(Layout::complete(['sectors' => []], native_menu())['sectors'], 'isnew'), true));
check('"isnew" is not stored', !isset(Layout::sanitize($complete)['sectors'][3]['isnew']));
$help = Layout::complete(['sectors' => []], native_help_menu());
check('simplified interface: single-link sections marked', array_column($help['sectors'], 'linkonly', 'id') === ['home' => true, 'tickets' => true, 'faq' => true]);
check('simplified interface: entries without link not editable', $help['sectors'][1]['entries'] === []);
// A section of GLPI with neither entries nor a page of its own (e.g. "Plugins" without plugins
// adding to it) is not in GLPI's menu: not listed, unless entries were moved into it
$empty_native = native_menu() + ['plugins' => ['title' => 'Plugins', 'types' => []]];
check('section of GLPI without entries and page: left out', !in_array('plugins', array_column(Layout::complete(['sectors' => []], $empty_native)['sectors'], 'id'), true));
$moved_in = Layout::complete(Layout::sanitize(['sectors' => [['id' => 'plugins', 'entries' => [['sector' => 'tools', 'key' => 'project']]]]]), $empty_native);
check('… kept with entries moved into it (not a single link)', ($moved_in['sectors'][0]['id'] ?? '') === 'plugins' && ($moved_in['sectors'][0]['linkonly'] ?? null) === false);
check('… stored without entries: left out too', !in_array('plugins', array_column(Layout::complete(Layout::sanitize(['sectors' => [['id' => 'plugins', 'entries' => []], ['id' => 'tools', 'entries' => []]]]), $empty_native)['sectors'], 'id'), true));

section('Other page of entries of GLPI');
$entry = Layout::sanitize(['sectors' => [['id' => 'helpdesk', 'entries' => [
    ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => ' /front/ticket.php?is_deleted=0 ', 'target' => 'blank'],
    ['sector' => 'helpdesk', 'key' => 'problem', 'url' => 'https://example.com', 'target' => 'embed'],
    ['sector' => 'helpdesk', 'key' => 'change', 'url' => 'javascript:alert(1)'],
]]]])['sectors'][0]['entries'];
check('page of GLPI kept, new tab kept', $entry[0]['url'] === '/front/ticket.php?is_deleted=0' && $entry[0]['target'] === 'blank');
check('other website removed, "embed" not possible', $entry[1]['url'] === '' && $entry[1]['target'] === 'self');
check('invalid address removed, default same tab', $entry[2]['url'] === '' && $entry[2]['target'] === 'self');
$complete = Layout::complete(['sectors' => []], native_menu());
check('page of GLPI shown to the editor ("npage"), not stored', $complete['sectors'][0]['entries'][0]['npage'] === '/front/computer.php'
    && !isset(Layout::sanitize($complete)['sectors'][0]['entries'][0]['npage']));

section('The entry of the editor');
$locked = Layout::sanitize(['sectors' => [
    ['id' => 'ckeep0001', 'custom' => true, 'label' => 'Hidden own', 'hidden' => true, 'profiles' => [9], 'entries' => [
        ['sector' => 'config', 'key' => 'menumanager', 'hidden' => true, 'url' => '/front/ticket.php'],
    ]],
    ['id' => 'config', 'hidden' => true, 'entries' => [['sector' => 'config', 'key' => 'commondropdown', 'hidden' => true]]],
]]);
$own = $locked['sectors'][0];
check('can be hidden (the editor stays reachable through its symbol next to "Collapse menu"), never another page', $own['entries'][0]['hidden'] === true && $own['entries'][0]['url'] === '');
check('… its section can be hidden and limited like any other', $own['hidden'] === true && $own['profiles'] === [9] && $locked['sectors'][1]['hidden'] === true);

section('Line above embedded websites');
$bar = Layout::sanitize(['sectors' => [['id' => 'cbar00001', 'custom' => true, 'label' => 'B', 'entries' => [
    ['custom' => true, 'id' => 'cbar00002', 'label' => 'Default', 'url' => 'https://a.example.com', 'target' => 'embed'],
    ['custom' => true, 'id' => 'cbar00003', 'label' => 'Off', 'url' => 'https://b.example.com', 'target' => 'embed', 'bar' => false],
]]]])['sectors'][0]['entries'];
check('shown by default (also in layouts saved before the option)', $bar[0]['bar'] === true);
check('switched off per link', $bar[1]['bar'] === false);

section('QR code');
$qr = Layout::sanitize(['sectors' => [['id' => 'cqr00001', 'custom' => true, 'label' => 'Q', 'entries' => [
    ['custom' => true, 'id' => 'cqr00002', 'label' => 'Web', 'url' => 'https://a.example.com', 'qr' => true],
    ['custom' => true, 'id' => 'cqr00003', 'label' => 'Mail', 'url' => 'mailto:it@example.com', 'qr' => '1'],
    ['custom' => true, 'id' => 'cqr00004', 'label' => 'Phone', 'url' => 'tel:+41 44 123 45 67', 'qr' => 1],
    ['custom' => true, 'id' => 'cqr00005', 'label' => 'Off', 'url' => 'https://b.example.com', 'qr' => false],
    ['custom' => true, 'id' => 'cqr00006', 'label' => 'GLPI', 'url' => '/front/ticket.php', 'qr' => true],
    ['custom' => true, 'id' => 'cqr00007', 'label' => 'Text', 'text' => 'Hours', 'qr' => true],
    ['custom' => true, 'id' => 'cqr00008', 'kind' => 'separator', 'label' => 'Line', 'qr' => true],
    ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => '/front/ticket.php', 'qr' => true],
]]]])['sectors'][0]['entries'];
check('stored for other websites, e-mail and phone links when switched on (as true)', ($qr[0]['qr'] ?? null) === true && ($qr[1]['qr'] ?? null) === true && ($qr[2]['qr'] ?? null) === true);
check('… not stored when off', !array_key_exists('qr', $qr[3]));
check('… never for pages of GLPI, texts, separators or entries of GLPI', !array_key_exists('qr', $qr[4]) && !array_key_exists('qr', $qr[5]) && !array_key_exists('qr', $qr[6]) && !array_key_exists('qr', $qr[7]));
check('… kept when cleaned again', Layout::sanitize(['sectors' => [['id' => 'cqr00001', 'custom' => true, 'label' => 'Q', 'entries' => $qr]]])['sectors'][0]['entries'] === $qr);
check('the address of the code: the link\'s, only with the option', QrCode::address($qr[2]) === 'tel:+41441234567' && QrCode::address($qr[3]) === '' && QrCode::address(['qr' => true, 'url' => '/front/ticket.php']) === '');
check('footer and user menu items carry it for menumanager.js', (Footer::render(['hidden' => false, 'fixed' => false, 'align' => 'spread', 'entries' => [$qr[0], $qr[3]]], 'en_GB', 0, null, null, '')['items'][0]['qr'] ?? '') === 'https://a.example.com'
    && !isset(Footer::render(['hidden' => false, 'fixed' => false, 'align' => 'spread', 'entries' => [$qr[0], $qr[3]]], 'en_GB', 0, null, null, '')['items'][1]['qr'])
    && (UserMenu::render([$qr[1]], 'en_GB', 0, null, null, '')[0]['qr'] ?? '') === 'mailto:it@example.com');
check(
    'the QR code address: other websites, e-mail and phone links only, at most ' . QrCode::MAX_DATA . ' characters',
    QrCode::data('https://example.com/x') === 'https://example.com/x' && QrCode::data('tel:+41 44 123') === 'tel:+4144123' && QrCode::data('mailto:a@b.c?subject=Hi') === 'mailto:a@b.c?subject=Hi'
    && QrCode::data('/front/ticket.php') === null && QrCode::data('javascript:alert(1)') === null && QrCode::data('data:text/html,x') === null
    && QrCode::data('') === null && QrCode::data(['https://example.com']) === null && QrCode::data('https://example.com/' . str_repeat('a', 981)) === null
    && QrCode::data('https://example.com/' . str_repeat('a', 980)) !== null,
);
$svg = QrCode::svg('https://example.com');
check('… drawn as SVG, black on white', str_starts_with($svg, '<?xml') && str_contains($svg, '<svg') && str_contains($svg, '#000000') && str_contains($svg, '#ffffff'), substr($svg, 0, 300));

section('Number of results');
$entries = Layout::sanitize(['sectors' => [['id' => 'helpdesk', 'entries' => [
    ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => '/front/savedsearch.php?action=load&id=5', 'count' => true],
    ['sector' => 'helpdesk', 'key' => 'problem', 'url' => '/front/problem.php', 'count' => true],
    ['custom' => true, 'id' => 'ccount01', 'label' => 'Mine', 'url' => '/front/savedsearch.php?action=load&id=6', 'count' => 1],
    ['custom' => true, 'id' => 'ccount02', 'kind' => 'separator', 'count' => true],
]]]])['sectors'][0]['entries'];
check('kept for links to a saved search', $entries[0]['count'] === true && $entries[2]['count'] === true);
check('dropped for other pages and separators', $entries[1]['count'] === false && $entries[3]['count'] === false);
check('id of a saved search', Layout::savedSearchId('/front/savedsearch.php?action=load&id=12') === 12);
check('… only for exactly that link', Layout::savedSearchId('/front/savedsearch.php?action=load&id=12&x=1') === null
    && Layout::savedSearchId('/front/savedsearch.php?action=load&id=0') === null && Layout::savedSearchId('/front/ticket.php') === null);

section('Favorites ("Add to my favorites")');
check('page normalized: page options removed', Favorites::normalizePage('/front/ticket.php?mm_view=collapse') === '/front/ticket.php'
    && Favorites::normalizePage('/front/ticket.php?a=1&mm_view=noheader&b=2') === '/front/ticket.php?a=1&b=2'
    && Favorites::normalizePage('/front/ticket.php?a=1&mm_view=noheader') === '/front/ticket.php?a=1', Favorites::normalizePage('/front/ticket.php?a=1&mm_view=noheader&b=2'));
check('not allowed: other websites, pages of the plugin, AJAX, invalid', Favorites::normalizePage('https://example.com') === ''
    && Favorites::normalizePage('/plugins/menumanager/config') === '' && Favorites::normalizePage('/ajax/x.php') === ''
    && Favorites::normalizePage('//evil.example.com') === '' && Favorites::normalizePage('javascript:x') === '');
$added = Favorites::add([], '/front/ticket.php?is_deleted=0', 'My tickets', 'ti ti-alert-circle mm-count "><x');
check('page added as a favorite, with the icon of the menu entry (sanitized)', count($added) === 1 && $added[0]['url'] === '/front/ticket.php?is_deleted=0'
    && $added[0]['label'] === 'My tickets' && $added[0]['icon'] === 'ti ti-alert-circle' && $added[0]['custom'] === true, json_encode($added));
$twice = Favorites::add(Favorites::add($added, '/front/ticket.php?is_deleted=0', 'Again'), '/front/problem.php', '');
check('same page not added twice, next one appended (name: the address if empty)', count($twice) === 2
    && $twice[1]['label'] === '/front/problem.php' && $twice[0]['id'] !== $twice[1]['id']);
check('found', Favorites::find($twice, '/front/problem.php') === 1 && Favorites::find($twice, '/front/x.php') === null);
check('removed', Favorites::remove($twice, '/front/ticket.php?is_deleted=0') === [$twice[1]]);
$base = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer']]]]]);
$shown = Favorites::withFavorites($base, $twice, 'Favorites');
check('favorites shown at the top of the menu that applies, which stays as it is', $shown !== null && $shown['sectors'][0]['id'] === Favorites::SECTOR_ID
    && $shown['sectors'][0]['label'] === 'Favorites' && count($shown['sectors'][0]['entries']) === 2 && $shown['sectors'][1] === $base['sectors'][0]);
check('… also without a layout (the menu of GLPI)', (Favorites::withFavorites(null, $twice, 'F')['sectors'][0]['id'] ?? '') === Favorites::SECTOR_ID);
$with_parts = ['sectors' => [], 'footer' => ['hidden' => false, 'fixed' => true, 'align' => 'left', 'entries' => []], 'usermenu' => []];
check('… footer and user menu of the layout stay (also with the recently viewed objects)', (Favorites::withFavorites($with_parts, $twice, 'F')['footer']['fixed'] ?? false) === true
    && isset(Favorites::withFavorites($with_parts, $twice, 'F')['usermenu']) && (Recent::withSection($with_parts, Favorites::withFavorites(null, $twice, 'F')['sectors'][0] ?? null)['footer']['align'] ?? '') === 'left');
check('… no favorites: the layout unchanged', Favorites::withFavorites($base, [], 'F') === $base && Favorites::withFavorites(null, [], 'F') === null);
$legacy = Layout::sanitize(['sectors' => [['id' => Favorites::SECTOR_ID, 'custom' => true, 'label' => 'Old', 'entries' => []], ['id' => 'assets']]]);
check('… a section of the same id in the layout is replaced (not shown twice)', count(array_filter(Favorites::withFavorites($legacy, $twice, 'F')['sectors'] ?? [], static fn($sector) => $sector['id'] === Favorites::SECTOR_ID)) === 1);
$cleaned = Favorites::sanitizeEntries([['sector' => 'assets', 'key' => 'computer'], ['custom' => true, 'id' => 'cclean001', 'label' => 'L', 'url' => 'javascript:x'], ['custom' => true, 'id' => 'cclean002', 'label' => 'OK', 'url' => '/front/x.php']]);
check('entries cleaned like a layout (only own links, valid addresses)', count($cleaned) === 1 && $cleaned[0]['id'] === 'cclean002', json_encode($cleaned));

section('Favorites: groups (headings)');
$grouped = [
    ['id' => 'cfav00001', 'custom' => true, 'kind' => 'separator', 'label' => 'Servers', 'labels' => [], 'hidden' => false, 'icon' => '', 'collapse' => false, 'noheader' => false, 'count' => false, 'profiles' => []],
    ['id' => 'cfav00002', 'custom' => true, 'kind' => 'link', 'label' => 'S1', 'labels' => [], 'hidden' => false, 'icon' => '', 'collapse' => false, 'noheader' => false, 'count' => false, 'url' => '/front/s1.php', 'target' => 'self', 'bar' => true, 'profiles' => []],
    ['id' => 'cfav00003', 'custom' => true, 'kind' => 'separator', 'label' => 'Tickets', 'labels' => [], 'hidden' => false, 'icon' => '', 'collapse' => false, 'noheader' => false, 'count' => false, 'profiles' => []],
];
check('groups: the headings of the favorites', Favorites::groups($grouped) === [['id' => 'cfav00001', 'name' => 'Servers'], ['id' => 'cfav00003', 'name' => 'Tickets']]);
$added = array_column(Favorites::add($grouped, '/front/s2.php', 'S2', '', 'cfav00001'), 'label');
check('… a page added below a heading: at the end of its group', $added === ['Servers', 'S1', 'S2', 'Tickets'], implode(',', $added));
$added = array_column(Favorites::add($grouped, '/front/t1.php', 'T1', '', 'cfav00003'), 'label');
check('… below the last heading, or with an unknown one: at the end', $added === ['Servers', 'S1', 'Tickets', 'T1']
    && array_column(Favorites::add($grouped, '/front/x.php', 'X', '', 'cnope0001'), 'label') === ['Servers', 'S1', 'Tickets', 'X']);

section('Favorites: limits');
check('room for another favorite', !Favorites::limitReached([]));
$full = array_map(static fn(int $i): array => ['custom' => true, 'id' => 'cfull' . $i, 'label' => 'L', 'url' => '/front/x' . $i . '.php'], range(1, Layout::MAX_ENTRIES));
check('favorites full: no more', Favorites::limitReached(Favorites::sanitizeEntries($full)));

section('Placeholders');
$values = ['login' => 'j.doe', 'user_id' => '7', 'email' => 'j.doe@example.com', 'firstname' => 'Jo', 'lastname' => 'Doe Smith', 'entity_id' => '3', 'entity' => 'Branch/North', 'language' => 'de_DE'];
check('replaced and URL-encoded', Placeholders::replaceAfterHost('https://wiki.example.com/u/{login}?mail={email}&n={lastname}&e={entity}', $values)
    === 'https://wiki.example.com/u/j.doe?mail=j.doe%40example.com&n=Doe%20Smith&e=Branch%2FNorth');
check('all placeholders known', Placeholders::replace('{' . implode('}{', Placeholders::NAMES) . '}', $values) === 'j.doe7j.doe%40example.comJoDoe%20Smith3Branch%2FNorthde_DE');
check('unknown placeholders stay', Placeholders::replace('/x/{unknown}', $values) === '/x/{unknown}');
check('not replaced in the host', Placeholders::replaceAfterHost('https://{login}.example.com/{login}', $values) === 'https://{login}.example.com/j.doe');
check('values cannot add parameters', Placeholders::replaceAfterHost('https://x.example.com/?u={login}', ['login' => 'a&admin=1#x'] + $values) === 'https://x.example.com/?u=a%26admin%3D1%23x');
check('detected', Placeholders::has('https://x/{user_id}') && !Placeholders::has('https://x/{nope}'));
check('kept by the sanitizing of addresses', Layout::sanitizeUrl('https://x.example.com/{login}') === 'https://x.example.com/{login}');

section('E-mail and phone links');
check('e-mail link kept (also with subject, scheme lowercase)', Layout::sanitizeUrl('mailto:it@example.com?subject=Help%20please&body=x') === 'mailto:it@example.com?subject=Help%20please&body=x'
    && Layout::sanitizeUrl('MAILTO:it@example.com') === 'mailto:it@example.com' && Layout::sanitizeUrl('mailto:?subject=x') === 'mailto:?subject=x');
check('… invalid ones refused (empty, path, fragment, spaces)', Layout::sanitizeUrl('mailto:') === '' && Layout::sanitizeUrl('mailto:a/b@x') === ''
    && Layout::sanitizeUrl('mailto:a@x#y') === '' && Layout::sanitizeUrl('mailto:a b@x') === '');
check('phone link: spaces removed', Layout::sanitizeUrl('tel:+41 44 123 45 67') === 'tel:+41441234567' && Layout::sanitizeUrl('TEL:044/123-45.67') === 'tel:044/123-45.67');
check('… letters or other characters refused', Layout::sanitizeUrl('tel:call-me') === '' && Layout::sanitizeUrl('tel:') === '' && Layout::sanitizeUrl('tel:+41;x') === '');
check('other schemes still refused', Layout::sanitizeUrl('javascript:alert(1)') === '' && Layout::sanitizeUrl('sms:123') === '' && Layout::sanitizeUrl('mailtox:a@b') === '');
$app = Layout::sanitize(['sectors' => [['id' => 'cappl001', 'custom' => true, 'label' => 'S', 'entries' => [
    ['custom' => true, 'id' => 'cmail001', 'label' => 'Mail', 'url' => 'mailto:it@example.com', 'target' => 'blank', 'collapse' => true, 'noheader' => true],
    ['custom' => true, 'id' => 'cphon001', 'label' => 'Phone', 'url' => 'tel:+41 44 123', 'target' => 'embed'],
]]]]);
$mail  = $app['sectors'][0]['entries'][0];
$phone = $app['sectors'][0]['entries'][1];
check('… always opened in the same tab, without page options', $mail['target'] === 'self' && !$mail['collapse'] && !$mail['noheader'] && $phone['target'] === 'self' && $phone['url'] === 'tel:+4144123');
check('… through the redirect, not as a page of GLPI', Layout::isRedirectUrl('mailto:a@b') && Layout::isRedirectUrl('tel:1') && Layout::isRedirectUrl('https://x') && !Layout::isRedirectUrl('/front/x.php'));
$native_app = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer', 'url' => 'mailto:a@b.c']]]]]);
check('… not as the other page of an entry of GLPI', $native_app['sectors'][0]['entries'][0]['url'] === '');
$values_mail = ['login' => 'j.doe', 'user_id' => '7', 'email' => 'j@x', 'firstname' => 'Jo', 'lastname' => 'Doe', 'entity_id' => '3', 'entity' => 'B', 'language' => 'de_DE'];
check('placeholders in e-mail links: only in subject and text, not in the recipients', Placeholders::replaceAfterHost('mailto:{login}@example.com?subject=From%20{login}&body={email}', $values_mail)
    === 'mailto:{login}@example.com?subject=From%20j.doe&body=j%40x');
check('… phone links unchanged', Placeholders::forCurrentUser('tel:+4144123') === 'tel:+4144123');

section('Targets of GLPI (forms, new tickets, articles, documents)');
check('form', LinkTargets::parse('/Form/Render/3') === ['kind' => 'form', 'id' => 3] && LinkTargets::url('form', 3) === '/Form/Render/3');
check('article: standard and simplified interface', LinkTargets::parse('/front/knowbaseitem.form.php?id=7') === ['kind' => 'kb', 'id' => 7]
    && LinkTargets::parse('/front/helpdesk.faq.php?id=7') === ['kind' => 'kb', 'id' => 7]
    && LinkTargets::url('kb', 7, 'helpdesk') === '/front/helpdesk.faq.php?id=7' && LinkTargets::url('kb', 7) === '/front/knowbaseitem.form.php?id=7');
check('document', LinkTargets::parse('/front/document.send.php?docid=9') === ['kind' => 'document', 'id' => 9] && !LinkTargets::hasPage('/front/document.send.php?docid=9') && LinkTargets::hasPage('/Form/Render/3'));
check('saved search', LinkTargets::parse('/front/savedsearch.php?action=load&id=4') === ['kind' => 'search', 'id' => 4]);
check('new ticket with type and category, only one, none', LinkTargets::parse('/front/ticket.form.php?type=2&itilcategories_id=5') === ['kind' => 'ticket', 'id' => 0, 'type' => 2, 'category' => 5]
    && LinkTargets::parse('/front/ticket.form.php?itilcategories_id=5') === ['kind' => 'ticket', 'id' => 0, 'type' => 0, 'category' => 5]
    && LinkTargets::parse('/front/ticket.form.php?type=1') === ['kind' => 'ticket', 'id' => 0, 'type' => 1, 'category' => 0]
    && LinkTargets::parse('/front/ticket.form.php') === ['kind' => 'ticket', 'id' => 0, 'type' => 0, 'category' => 0]);
check('… address built the same way', LinkTargets::ticketUrl(2, 5) === '/front/ticket.form.php?type=2&itilcategories_id=5' && LinkTargets::ticketUrl(0, 5) === '/front/ticket.form.php?itilcategories_id=5'
    && LinkTargets::ticketUrl(3, 0) === '/front/ticket.form.php');
check('other addresses are no targets (also with more parameters or id 0)', LinkTargets::parse('/front/ticket.form.php?id=5') === null && LinkTargets::parse('/Form/Render/0') === null
    && LinkTargets::parse('/front/document.send.php?docid=9&x=1') === null && LinkTargets::parse('https://x/Form/Render/3') === null && LinkTargets::parse('/front/ticket.form.php?type=3') === null);
check('id replaced (import): article keeps its interface, ticket its type', LinkTargets::replaceId('/front/helpdesk.faq.php?id=7', 12) === '/front/helpdesk.faq.php?id=12'
    && LinkTargets::replaceId('/front/ticket.form.php?type=1&itilcategories_id=5', 8) === '/front/ticket.form.php?type=1&itilcategories_id=8'
    && LinkTargets::replaceId('/front/ticket.form.php?type=1&itilcategories_id=5', 0) === '/front/ticket.form.php?type=1' && LinkTargets::replaceId('/front/x.php', 3) === '/front/x.php');
$doc = Layout::sanitize(['sectors' => [['id' => 'cdocs001', 'custom' => true, 'label' => 'D', 'entries' => [['custom' => true, 'id' => 'cdoc0001', 'label' => 'Manual', 'url' => '/front/document.send.php?docid=9', 'collapse' => true]]]]]);
check('download of a document: no page options', $doc['sectors'][0]['entries'][0]['collapse'] === false);

section('Own links with a text instead of an address');
$text_link = Layout::sanitizeEntry(['custom' => true, 'id' => 'ctext001', 'label' => 'Hours', 'text' => "  Mo–Fr 8–17\r\n\r\n\r\n\r\nPhone <1234>\x07 ", 'url' => 'https://ignored.example', 'target' => 'embed', 'collapse' => true]);
check(
    'text kept as plain text: line breaks (at most one empty line), angle brackets, no control characters; no address, same tab, no page options',
    ($text_link['text'] ?? '') === "Mo–Fr 8–17\n\nPhone <1234>" && ($text_link['url'] ?? 'x') === '' && ($text_link['target'] ?? '') === 'self' && $text_link['collapse'] === false,
    json_encode($text_link),
);
check('… at most 5000 characters, a name is required', mb_strlen((string) (Layout::sanitizeEntry(['custom' => true, 'id' => 'ctext002', 'label' => 'L', 'text' => str_repeat('x', 6000)])['text'] ?? '')) === Layout::MAX_TEXT
    && Layout::sanitizeEntry(['custom' => true, 'id' => 'ctext003', 'text' => 'No name']) === null);
check('… opened through the page of its text (shown in a dialog by menumanager.js)', MenuRenderer::pageOf($text_link ?? []) === '/plugins/menumanager/text/ctext001');
check('… without a text: an address is needed as before', Layout::sanitizeEntry(['custom' => true, 'id' => 'ctext004', 'label' => 'L', 'text' => '   ']) === null);

section('Formatted text of own links');
check('formatting and lists kept, attributes removed', HtmlText::sanitize('<p style="x">Hi <b>bold</b> <em>em</em></p><ul><li>One</li></ul>', 1000) === '<p>Hi <b>bold</b> <em>em</em></p><ul><li>One</li></ul>');
check('scripts, styles and frames removed with their content, events and other elements without', HtmlText::sanitize('<p onclick="x()">A<script>alert(1)</script><style>p{}</style><iframe>f</iframe><span>B</span></p><img src=x onerror=alert(1)>', 1000) === '<p>AB</p>');
check('links: pages of GLPI and other websites (new tab), no scripts or "//host"', HtmlText::sanitize('<a href="/front/ticket.php">in</a><a href="https://e.org">out</a><a href="javascript:alert(1)">js</a><a href="//e.org">p</a>', 1000)
    === '<a href="/front/ticket.php">in</a><a href="https://e.org" target="_blank" rel="noopener noreferrer">out</a><a>js</a><a>p</a>');
check('headings 1/2 become 3; divs become lines', HtmlText::sanitize('<h1>T</h1><div>a</div><div>b</div>', 1000) === '<h3>T</h3>a<br>b<br>');
check('nothing but empty lines, too long or no text: none', HtmlText::sanitize('<p><br></p>', 1000) === '' && HtmlText::sanitize(str_repeat('<b>x</b>', 300), 1000) === '' && HtmlText::sanitize(['x'], 1000) === '');
check('… links to pages of GLPI get GLPI\'s path for the page', HtmlText::withRootDoc('<a href="/front/x.php">a</a><a href="https://e.org">b</a>', '/glpi') === '<a href="/glpi/front/x.php">a</a><a href="https://e.org">b</a>');

section('Images in formatted texts');
$text_image = str_repeat('ab', 20) . '.png';
$text_photo = str_repeat('cd', 20) . '.jpg';
check('image of the store: kept without GLPI\'s path, with alt and width, other attributes removed', HtmlText::sanitize('<p>x</p><img src="/glpi/plugins/menumanager/image/' . $text_image . '" alt="Screen" width="300" onerror="alert(1)" style="x" class="y" title="t">', 1000)
    === '<p>x</p><img src="/plugins/menumanager/image/' . $text_image . '" alt="Screen" width="300">');
check('… full address (pasted from a page) and without GLPI\'s path: the same; always an alt', HtmlText::sanitize('<img src="https://glpi.example/plugins/menumanager/image/' . $text_photo . '">', 1000) === '<img src="/plugins/menumanager/image/' . $text_photo . '" alt="">'
    && HtmlText::sanitize('<img src="/plugins/menumanager/image/' . $text_photo . '" alt="A">', 1000) === '<img src="/plugins/menumanager/image/' . $text_photo . '" alt="A">');
check('… an image alone is a text (not empty)', HtmlText::sanitize('<p><img src="/plugins/menumanager/image/' . $text_image . '"></p>', 1000) === '<p><img src="/plugins/menumanager/image/' . $text_image . '" alt=""></p>');
// The address the editor gets for an upload carries the version of the file (Appearance::imageUrl())
check('… with the version of the file ("?v=", as uploaded): kept, stored without it', HtmlText::sanitize('<img src="/glpi/plugins/menumanager/image/' . $text_image . '?v=0123456789" alt="V">', 1000)
    === '<img src="/plugins/menumanager/image/' . $text_image . '" alt="V">');
$rejected_images = [
    'https://tracker.example/pixel.png',
    '/plugins/menumanager/image/' . $text_image . '?v=XYZ',
    'http://e.org/x.jpg',
    '//e.org/plugins/menumanager/image/' . $text_image,
    'javascript:alert(1)',
    'data:image/png;base64,iVBORw0KGgo=',
    '/plugins/menumanager/image/' . $text_image . '?x=1',
    '/plugins/menumanager/image/' . $text_image . '#x',
    '/plugins/menumanager/image/' . strtoupper(str_repeat('ab', 20)) . '.png',
    '/plugins/menumanager/image/' . str_repeat('ab', 20) . '.gif',
    '/plugins/menumanager/image/../../../config/config_db.php',
    '/plugins/menumanager/text/ctext001',
    '/front/document.send.php?docid=1',
    'https://e.org/x/plugins/menumanager/image/' . $text_image . '.svg',
    '',
];
check('… other addresses (other websites, protocol-relative, javascript:, data:, query, other names or types): image removed', array_filter($rejected_images, static fn(string $src): bool => HtmlText::sanitize('<p>t<img src="' . $src . '" alt="a"></p>', 1000) !== '<p>t</p>') === []);
check('… alt: plain text, at most ' . HtmlText::MAX_ALT . ' characters; width: number up to ' . HtmlText::MAX_IMAGE_WIDTH . ' only', HtmlText::sanitize('<img src="/plugins/menumanager/image/' . $text_image . '" alt="a &lt;b&gt; &quot;q&quot;' . "\t" . 'z" width="1201">', 1000)
    // (libxml writes an attribute holding double quotes in single quotes: still valid HTML)
    === '<img src="/plugins/menumanager/image/' . $text_image . '" alt=\'a b "q" z\'>'
    && mb_strlen(html_entity_decode((string) preg_replace('~^.*alt="([^"]*)".*$~', '$1', HtmlText::sanitize('<img src="/plugins/menumanager/image/' . $text_image . '" alt="' . str_repeat('x', 500) . '">', 1000)))) === HtmlText::MAX_ALT
    && !str_contains(HtmlText::sanitize('<img src="/plugins/menumanager/image/' . $text_image . '" width="50%">', 1000), 'width')
    && !str_contains(HtmlText::sanitize('<img src="/plugins/menumanager/image/' . $text_image . '" width="0">', 1000), 'width'));
check('… cleaning again changes nothing', HtmlText::sanitize(HtmlText::sanitize('<p>a<img src="/glpi/plugins/menumanager/image/' . $text_image . '" alt="&quot;x&quot; &amp; y" width="12"></p>', 1000), 1000)
    === HtmlText::sanitize('<p>a<img src="/glpi/plugins/menumanager/image/' . $text_image . '" alt="&quot;x&quot; &amp; y" width="12"></p>', 1000));
check('… GLPI\'s path added to images for the page too', HtmlText::withRootDoc('<img src="/plugins/menumanager/image/' . $text_image . '" alt="">', '/glpi') === '<img src="/glpi/plugins/menumanager/image/' . $text_image . '" alt="">');
check('… names of the images of a layout\'s texts (all menus, any depth), each once', HtmlText::layoutImageNames([
    'sectors'  => [['entries' => [['text' => '<img src="/plugins/menumanager/image/' . $text_image . '" alt="">', 'html' => true], ['text' => 'plain /plugins/menumanager/image/' . $text_image]]]],
    'footer'   => ['entries' => [['text' => '<p><img src="/plugins/menumanager/image/' . $text_photo . '" alt=""></p>', 'html' => true]]],
    'usermenu' => [['label' => '/plugins/menumanager/image/' . str_repeat('ef', 20) . '.png']],
]) === [$text_image, $text_photo] && HtmlText::layoutImageNames('x') === [] && HtmlText::imageNames('<img src="/plugins/menumanager/image/x.png">') === []);
$image_link = Layout::sanitizeEntry(['custom' => true, 'id' => 'cimg0001', 'label' => 'Picture', 'text' => '<img src="/glpi/plugins/menumanager/image/' . $text_image . '" alt="Pic">', 'html' => true]);
check('… own link with only an image: kept, the address without GLPI\'s path', ($image_link['text'] ?? '') === '<img src="/plugins/menumanager/image/' . $text_image . '" alt="Pic">', json_encode($image_link));
$html_link = Layout::sanitizeEntry(['custom' => true, 'id' => 'chtml001', 'label' => 'Help', 'text' => '<p>See <a href="/plugins/menumanager/text/chtml002">more</a><script>x</script></p>', 'html' => true]);
check('own link with formatted text: cleaned, marked "html"', ($html_link['text'] ?? '') === '<p>See <a href="/plugins/menumanager/text/chtml002">more</a></p>' && ($html_link['html'] ?? false) === true, json_encode($html_link));
check('a section shown in the user menu: kept only when set', (Layout::sanitize(['sectors' => [['id' => 'assets', 'in_usermenu' => '1'], ['id' => 'tools']]])['sectors'][0]['in_usermenu'] ?? false) === true
    && !isset(Layout::sanitize(['sectors' => [['id' => 'tools', 'in_usermenu' => false]]])['sectors'][0]['in_usermenu']));

section('Export and import: targets of GLPI by their names');
$exported = Layout::sanitize(['sectors' => [['id' => 'ctarg001', 'custom' => true, 'label' => 'T', 'entries' => [
    ['custom' => true, 'id' => 'ctform01', 'label' => 'Form', 'url' => '/Form/Render/3'],
    ['custom' => true, 'id' => 'ctkb0001', 'label' => 'Article', 'url' => '/front/knowbaseitem.form.php?id=7'],
    ['custom' => true, 'id' => 'ctdoc001', 'label' => 'Manual', 'url' => '/front/document.send.php?docid=9'],
    ['custom' => true, 'id' => 'cttick01', 'label' => 'Printer', 'url' => '/front/ticket.form.php?type=1&itilcategories_id=5'],
    ['custom' => true, 'id' => 'cttick02', 'label' => 'Other', 'url' => '/front/ticket.form.php?itilcategories_id=6'],
]]]]);
$ids = Transfer::referencedIds($exported);
check('referenced objects found', $ids['targets'] === ['form' => [3], 'kb' => [7], 'document' => [9], 'category' => [5, 6]], json_encode($ids['targets']));
$names_there = ['form' => [3 => 'New PC'], 'kb' => [7 => 'VPN'], 'document' => [9 => 'Manual'], 'category' => [5 => 'Hardware > Printer', 6 => 'Gone']];
$described = Transfer::describe($exported, [], [], $names_there + ['form' => [3 => 'New PC', 4 => 'Unused']]);
check('described by their names (only the referenced ones)', $described['targets']['form'] === [3 => 'New PC'] && $described['targets']['category'] === [5 => 'Hardware > Printer', 6 => 'Gone']);
$references = Transfer::readReferences(['references' => $described + ['profiles' => [], 'searches' => []]]);
check('… read back from the file', $references !== null && $references['targets'] === $described['targets']);
// Here: the form under another id, the article not at all, the document with the same id, the category under another id, "Gone" missing
$adapted = Transfer::adapt($exported, $references, [], [], ['form' => [11 => 'New PC'], 'kb' => [7 => 'Other article'], 'document' => [9 => 'Manual'], 'category' => [15 => 'Hardware > Printer']]);
$entries = $adapted['layout']['sectors'][0]['entries'];
check('object found under another id: link changed', $entries[0]['url'] === '/Form/Render/11' && !$entries[0]['hidden'] && $entries[3]['url'] === '/front/ticket.form.php?type=1&itilcategories_id=15');
check('object missing (same id has another name): hidden', $entries[1]['hidden'] && $entries[1]['url'] === '/front/knowbaseitem.form.php?id=7');
check('same id and name: unchanged', $entries[2]['url'] === '/front/document.send.php?docid=9' && !$entries[2]['hidden']);
check('category missing: new ticket kept without it', $entries[4]['url'] === '/front/ticket.form.php' && !$entries[4]['hidden']);
check('… reported', $adapted['changed'] === ['Form', 'Printer', 'Other'] && $adapted['hidden'] === ['Article'], json_encode([$adapted['changed'], $adapted['hidden']]));
// The user menu and the footer: their own links are adapted the same way
$parts = Layout::sanitize(['sectors' => [], 'usermenu' => [['custom' => true, 'id' => 'cumform1', 'label' => 'User form', 'url' => '/Form/Render/3', 'profiles' => [4]]],
    'footer' => ['entries' => [['custom' => true, 'id' => 'cftkb001', 'label' => 'Footer article', 'url' => '/front/knowbaseitem.form.php?id=7'], ['kind' => 'section', 'key' => 'assets']]]]);
$parts_ids = Transfer::referencedIds($parts);
check('user menu and footer: their objects and profiles referenced too', $parts_ids['targets']['form'] === [3] && $parts_ids['targets']['kb'] === [7] && $parts_ids['profiles'] === [4], json_encode($parts_ids));
$parts_adapted = Transfer::adapt($parts, ['profiles' => [4 => 'Technician']] + $references, [9 => 'Technician'], [], ['form' => [11 => 'New PC'], 'kb' => [7 => 'Other article']]);
check('… adapted: form under another id, profile under another id, article missing hidden', ($parts_adapted['layout']['usermenu'][0]['url'] ?? '') === '/Form/Render/11'
    && ($parts_adapted['layout']['usermenu'][0]['profiles'] ?? []) === [9] && ($parts_adapted['layout']['footer']['entries'][0]['hidden'] ?? false) === true
    && ($parts_adapted['layout']['footer']['entries'][1]['kind'] ?? '') === 'section' && in_array('Footer article', $parts_adapted['hidden'], true), json_encode($parts_adapted));
check('files without targets in the references: links stay as they are', Transfer::adapt($exported, ['profiles' => [], 'searches' => [], 'targets' => []], [], [], [])['layout'] === $exported);
// Ids the file's list does not name (e.g. deleted at the source before the export): not kept as they are
$undescribed = Layout::sanitize(['sectors' => [['id' => 'cundes01', 'custom' => true, 'label' => 'Limited', 'profiles' => [4, 77], 'entries' => [
    ['custom' => true, 'id' => 'cundes02', 'label' => 'Only 77', 'url' => '/front/ticket.php', 'profiles' => [77]],
    ['custom' => true, 'id' => 'cundes03', 'label' => 'Group 8', 'url' => '/front/ticket.php', 'groups' => [8]],
    ['custom' => true, 'id' => 'cundes04', 'label' => 'Form 5', 'url' => '/Form/Render/5'],
]]]]);
$strict = Transfer::adapt($undescribed, ['profiles' => [4 => 'Technician'], 'searches' => [], 'targets' => ['form' => []], 'groups' => []], [4 => 'Technician', 77 => 'Admin'], [], ['form' => [5 => 'Other']], [8 => 'Team']);
$strict_entries = $strict['layout']['sectors'][0]['entries'];
check('import: an id the list of the file does not name is unresolved (hidden, reported), not kept', ($strict['layout']['sectors'][0]['profiles'] ?? null) === [4]
    && $strict_entries[0]['hidden'] && $strict_entries[1]['hidden'] && $strict_entries[2]['hidden']
    && $strict['changed'] === ['Limited'] && $strict['hidden'] === ['Only 77', 'Group 8', 'Form 5'], (string) json_encode([$strict['changed'], $strict['hidden']]));
$old_file = Transfer::adapt($undescribed, ['profiles' => [4 => 'Technician'], 'searches' => [], 'targets' => []], [4 => 'Technician'], [], ['form' => [5 => 'Other']], [8 => 'Team']);
check('… a kind the file has no list for at all (older files): its ids stay', ($old_file['layout']['sectors'][0]['entries'][1]['groups'] ?? null) === [8]
    && !$old_file['layout']['sectors'][0]['entries'][1]['hidden'] && $old_file['layout']['sectors'][0]['entries'][2]['url'] === '/Form/Render/5' && !$old_file['layout']['sectors'][0]['entries'][2]['hidden']);
check('… read from a file: only the kinds it has a list for', ($read = Transfer::readReferences(['references' => ['profiles' => [], 'targets' => ['kb' => []]]])) !== null
    && !isset($read['groups']) && array_keys($read['targets']) === ['kb'] && isset(Transfer::readReferences(['references' => ['groups' => []]])['groups']));
// Entries of GLPI whose other target does not exist here: back to GLPI's page instead of hidden
$glpi_targets = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [
    ['sector' => 'assets', 'key' => 'computer', 'title' => 'Computers', 'url' => '/front/savedsearch.php?action=load&id=5', 'count' => true],
    ['sector' => 'assets', 'key' => 'monitor', 'title' => 'Monitors', 'url' => '/Form/Render/3'],
]]]]);
$glpi_adapted = Transfer::adapt($glpi_targets, ['profiles' => [], 'searches' => [5 => ['name' => 'Gone', 'itemtype' => 'Computer']], 'targets' => ['form' => [3 => 'Gone form']]], [], [], ['form' => []]);
$glpi_entries = $glpi_adapted['layout']['sectors'][0]['entries'];
check('import: entry of GLPI with a missing other target keeps its place, opens GLPI\'s page, reported as changed', $glpi_entries[0]['url'] === '' && ($glpi_entries[0]['count'] ?? true) === false
    && !$glpi_entries[0]['hidden'] && $glpi_entries[1]['url'] === '' && !$glpi_entries[1]['hidden'] && $glpi_adapted['changed'] === ['Computers', 'Monitors'] && $glpi_adapted['hidden'] === [], (string) json_encode($glpi_adapted));

section('Side panel');
$panel_layout = Layout::sanitize(['sectors' => [['id' => 'assets', 'panel' => true], ['id' => 'tools', 'panel' => false], ['id' => 'cpanel01', 'custom' => true, 'label' => 'P', 'panel' => 1]]]);
check('flag kept for GLPI\'s and own sections, only stored when set', ($panel_layout['sectors'][0]['panel'] ?? null) === true && !array_key_exists('panel', $panel_layout['sectors'][1])
    && ($panel_layout['sectors'][2]['panel'] ?? null) === true);

section('Limits: groups, entities, period');
$limited = Layout::sanitize(['sectors' => [
    ['id' => 'climit01', 'custom' => true, 'label' => 'Customer A', 'groups' => ['3', 'x', -1, 3], 'entities' => [0, '5', -2], 'from' => '2027-01-01', 'until' => '2027-02-30', 'entries' => [
        ['custom' => true, 'id' => 'climit02', 'label' => 'Wiki', 'url' => '/front/ticket.php', 'groups' => [7], 'from' => 'tomorrow', 'until' => '2027-12-31'],
        ['custom' => true, 'id' => 'climit03', 'kind' => 'separator', 'label' => 'H', 'entities' => [4]],
    ]],
    ['id' => 'assets', 'groups' => [3], 'from' => '2027-01-01'],
]]);
$sector0 = $limited['sectors'][0];
check('groups and entities cleaned (root entity 0 kept), invalid date dropped', ($sector0['groups'] ?? null) === [3] && ($sector0['entities'] ?? null) === [0, 5]
    && ($sector0['from'] ?? '') === '2027-01-01' && !array_key_exists('until', $sector0), (string) json_encode($sector0));
check('… on own links and separators; only stored when set', ($sector0['entries'][0]['groups'] ?? null) === [7] && ($sector0['entries'][0]['until'] ?? '') === '2027-12-31'
    && !array_key_exists('from', $sector0['entries'][0]) && ($sector0['entries'][1]['entities'] ?? null) === [4] && !array_key_exists('groups', $sector0['entries'][1]));
check('… not for sections of GLPI', !array_key_exists('groups', $limited['sectors'][1]) && !array_key_exists('from', $limited['sectors'][1]));
check('date check: real dates only', Layout::sanitizeDate('2028-02-29') === '2028-02-29' && Layout::sanitizeDate('2027-02-29') === '' && Layout::sanitizeDate('2027-1-5') === '' && Layout::sanitizeDate(20270101) === '');
$member = new Audience([3, 9], [5, 0], '2027-01-15');
$node = ['profiles' => [], 'groups' => [3], 'entities' => [5], 'from' => '2027-01-01', 'until' => '2027-01-31'];
check('visible: in a group, in the entity (or below it), within the period', Layout::isVisibleFor($node, 4, $member));
check('… not in another group', !Layout::isVisibleFor(['groups' => [8]] + $node, 4, $member));
check('… not in another entity (an entity above counts: user in 5 below 0)', !Layout::isVisibleFor(['entities' => [6]] + $node, 4, $member) && Layout::isVisibleFor(['entities' => [0]] + $node, 4, $member));
check('… not before or after the period (both days included)', !Layout::isVisibleFor(['from' => '2027-01-16'] + $node, 4, $member) && !Layout::isVisibleFor(['until' => '2027-01-14'] + $node, 4, $member)
    && Layout::isVisibleFor(['from' => '2027-01-15', 'until' => '2027-01-15'] + $node, 4, $member));
check('… profiles still checked first', !Layout::isVisibleFor(['profiles' => [2]] + $node, 4, $member));
check('unknown groups and entities (preview): not checked, the period is', Layout::isVisibleFor(['groups' => [8], 'entities' => [6]] + $node, 4, new Audience(null, null, '2027-01-15'))
    && !Layout::isVisibleFor($node, 4, new Audience(null, null, '2027-03-01')));
check('without audience: only the profiles', Layout::isVisibleFor(['groups' => [8], 'until' => '2000-01-01'] + $node, 4) && !Layout::isVisibleFor(['profiles' => [2]] + $node, 4));
check('the section holding the editor keeps its limits', (Layout::sanitize(['sectors' => [['id' => 'cedit001', 'custom' => true, 'label' => 'E', 'groups' => [3], 'until' => '2000-01-01', 'entries' => [['id' => Layout::EDITOR_ENTRY_ID, 'sector' => 'config', 'key' => 'menumanager']]]]])['sectors'][0]['groups'] ?? []) === [3]);

section('Limits: users and a right of GLPI');
$limited = Layout::sanitize(['sectors' => [['id' => 'cusr0001', 'custom' => true, 'label' => 'U', 'users' => ['JDoe', ' jdoe', '', 5, "a\x00b"], 'not_users' => ['guest'],
    'right' => 'change:4', 'entries' => [
        ['custom' => true, 'id' => 'cusr0002', 'label' => 'L', 'url' => '/front/x.php', 'right' => 'change:3'],
        ['custom' => true, 'id' => 'cusr0003', 'label' => 'M', 'url' => '/front/y.php', 'right' => 'plugin_example_x:16'],
        ['custom' => true, 'id' => 'cusr0004', 'label' => 'N', 'url' => '/front/z.php', 'right' => 'Change:4" onclick="'],
    ]]]]);
$usr = $limited['sectors'][0];
check('logins: lowercase, unique, sorted, without control characters', ($usr['users'] ?? null) === ['ab', 'jdoe'] && ($usr['not_users'] ?? null) === ['guest'], (string) json_encode($usr['users'] ?? null));
check('right: name and one of the levels', ($usr['right'] ?? '') === 'change:4' && !isset($usr['entries'][0]['right']) && ($usr['entries'][1]['right'] ?? '') === 'plugin_example_x:16'
    && !isset($usr['entries'][2]['right']));
$jdoe = new Audience(null, null, '2027-01-15', 'jdoe', static fn(string $right, int $bit): bool => $right === 'change' && $bit === 4);
$guest = new Audience(null, null, '2027-01-15', 'guest', static fn(string $right, int $bit): bool => false);
check('visible: listed user with the right', Layout::isVisibleFor($usr, null, $jdoe));
check('… not for a user not listed, not for an excluded one, not without the right', !Layout::isVisibleFor($usr, null, $guest)
    && !Layout::isVisibleFor(['users' => [], 'not_users' => ['jdoe']], null, $jdoe) && !Layout::isVisibleFor(['right' => 'change:2'], null, $jdoe));
check('… user and rights unknown (preview): not checked', Layout::isVisibleFor($usr, null, new Audience(null, null, '2027-01-15')));

section('Required entries in own menus');
$shared = Layout::sanitize(['sectors' => [
    ['id' => 'creq00001', 'custom' => true, 'label' => 'Must have', 'required' => true, 'entries' => [['custom' => true, 'id' => 'creq00002', 'label' => 'A', 'url' => '/front/a.php']]],
    ['id' => 'assets', 'entries' => [['custom' => true, 'id' => 'creq00003', 'label' => 'Report', 'url' => '/front/r.php', 'required' => true], ['sector' => 'assets', 'key' => 'computer']]],
    ['id' => 'creq00004', 'custom' => true, 'label' => 'Optional', 'entries' => [['custom' => true, 'id' => 'creq00005', 'label' => 'B', 'url' => '/front/b.php', 'required' => true]]],
]]);
check('required: stored only on own nodes', ($shared['sectors'][0]['required'] ?? false) === true && ($shared['sectors'][1]['entries'][0]['required'] ?? false) === true
    && !isset($shared['sectors'][1]['required']));
$own = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer']]]]]);
$merged = Layout::withRequired($own, $shared);
$ids = array_map(static fn(array $sector): string => $sector['id'] . ':' . implode(',', array_column($sector['entries'], 'id')), $merged['sectors']);
check(
    '… added to an own menu: the required section, the required entry in its section, a copy of a section for a required entry',
    $ids === ['assets:assets/computer,creq00003', 'creq00001:creq00002', 'creq00004:creq00005'],
    implode(' | ', $ids),
);
check('… nothing twice, unchanged without a shared layout', Layout::withRequired($merged, $shared) === $merged && Layout::withRequired($own, null) === $own);
// The own menu moved an entry of the required section elsewhere: the added section leaves it out
$own_moved = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer'], ['custom' => true, 'id' => 'creq00002', 'label' => 'A', 'url' => '/front/a.php']]]]]);
$merged_moved = Layout::withRequired($own_moved, $shared);
$moved_ids = array_merge(...array_map(static fn(array $sector): array => array_column($sector['entries'], 'id'), $merged_moved['sectors']));
check('… a required section added without the entries the own menu already has elsewhere', count(array_keys($moved_ids, 'creq00002', true)) === 1
    && ($merged_moved['sectors'][1]['id'] ?? '') === 'creq00001' && ($merged_moved['sectors'][1]['entries'] ?? null) === [], (string) json_encode($moved_ids));

section('Export and import of groups and entities');
$with_limits = Layout::sanitize(['sectors' => [['id' => 'cgroup01', 'custom' => true, 'label' => 'Team', 'groups' => [3], 'entries' => [
    ['custom' => true, 'id' => 'cgroup02', 'label' => 'Customer', 'url' => '/front/ticket.php', 'entities' => [5]],
    ['custom' => true, 'id' => 'cgroup03', 'label' => 'Gone', 'url' => '/front/ticket.php', 'entities' => [6]],
]]]]);
$ids = Transfer::referencedIds($with_limits);
check('referenced groups and entities', $ids['groups'] === [3] && $ids['entities'] === [5, 6]);
$described = Transfer::describe($with_limits, [], [], [], [3 => 'IT > Network', 4 => 'Other'], [5 => 'Root > Customer A', 6 => 'Root > Old customer']);
check('… described by their full names', $described['groups'] === [3 => 'IT > Network'] && $described['entities'] === [5 => 'Root > Customer A', 6 => 'Root > Old customer']);
$references = Transfer::readReferences(['references' => $described]);
$adapted = Transfer::adapt($with_limits, $references ?? ['profiles' => [], 'searches' => [], 'targets' => []], [], [], [], [12 => 'IT > Network'], [5 => 'Root > Customer A']);
check('found under another id: changed; missing: hidden', ($adapted['layout']['sectors'][0]['groups'] ?? null) === [12] && !$adapted['layout']['sectors'][0]['entries'][0]['hidden']
    && $adapted['layout']['sectors'][0]['entries'][1]['hidden'] && $adapted['changed'] === ['Team'] && $adapted['hidden'] === ['Gone'], (string) json_encode([$adapted['changed'], $adapted['hidden']]));

section('Recently viewed');
$items = [];
foreach ([1, 2, 3] as $n) {
    $items = Recent::push($items, ['itemtype' => 'Ticket', 'id' => $n, 'name' => 'T' . $n, 'icon' => 'ti ti-alert-circle']);
}
$items = Recent::push($items, ['itemtype' => 'Ticket', 'id' => 1, 'name' => 'T1 renamed', 'icon' => 'ti ti-alert-circle']);
check('newest first, an object only once (with its new name)', array_column($items, 'name') === ['T1 renamed', 'T3', 'T2']);
for ($n = 10; $n < 40; $n++) {
    $items = Recent::push($items, ['itemtype' => 'Computer', 'id' => $n, 'name' => 'PC' . $n, 'icon' => '']);
}
check('at most ' . Recent::STORED . ' kept', count($items) === Recent::STORED && $items[0]['name'] === 'PC39');
check('stored list cleaned', Recent::sanitize([['itemtype' => 'Ticket', 'id' => '4', 'name' => 'A', 'icon' => 'ti ti-x mm-hidden'], ['itemtype' => '', 'id' => 5], 'bad', ['itemtype' => 'Ticket', 'id' => 0]])
    === [['itemtype' => 'Ticket', 'id' => 4, 'name' => 'A', 'icon' => 'ti ti-x']]);
$recent_section = ['id' => Recent::SECTOR_ID, 'custom' => true, 'hidden' => false, 'label' => 'R', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => [], 'profiles' => []];
$fav_layout = Favorites::withFavorites(['sectors' => [['id' => 'assets', 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => []]]], [['id' => 'cfav0001', 'custom' => true, 'kind' => 'link', 'hidden' => false, 'label' => 'F', 'labels' => [], 'icon' => '', 'collapse' => false, 'noheader' => false, 'url' => '/front/ticket.php']], 'Favorites');
check('section below the favorites, else at the top; none: layout unchanged', array_column(Recent::withSection($fav_layout, $recent_section)['sectors'] ?? [], 'id') === [Favorites::SECTOR_ID, Recent::SECTOR_ID, 'assets']
    && array_column(Recent::withSection(['sectors' => [['id' => 'assets'] + $recent_section]], $recent_section)['sectors'] ?? [], 'id') === [Recent::SECTOR_ID, 'assets']
    && Recent::withSection(null, null) === null && (Recent::withSection(null, $recent_section)['sectors'][0]['id'] ?? '') === Recent::SECTOR_ID);

section('Frequently visited');
// Scores: one point per click, halved every HALF_LIFE_DAYS days (Frequent::score(), add(), ranking())
$fq = Frequent::add([], 'aaaaaaaa', '2026-11-04');
check('a first click: one point, stored with its day', $fq === ['aaaaaaaa' => ['s' => 1.0, 'd' => '2026-11-04']], json_encode($fq));
$fq = Frequent::add($fq, 'aaaaaaaa', '2026-11-04');
check('… a second one the same day: two points, now shown', $fq['aaaaaaaa']['s'] === 2.0 && Frequent::ranking($fq, '2026-11-04') === ['aaaaaaaa']);
check('… one week later half of it (below the threshold: not shown), two weeks a quarter', abs(Frequent::score($fq['aaaaaaaa'], '2026-11-11') - 1.0) < 1e-9
    && abs(Frequent::score($fq['aaaaaaaa'], '2026-11-18') - 0.5) < 1e-9 && Frequent::ranking($fq, '2026-11-11') === []);
check('… a day before the stored one counts as the same day; an invalid day scores nothing', Frequent::score($fq['aaaaaaaa'], '2026-11-01') === 2.0
    && Frequent::score(['s' => 5.0, 'd' => '2026-02-30'], '2026-11-04') === 0.0);
$fq_old = ['bbbbbbbb' => ['s' => 1.0, 'd' => '2026-09-01'], 'cccccccc' => ['s' => 9.0, 'd' => '2026-11-03']];
$fq_new = Frequent::add($fq_old, 'dddddddd', '2026-11-04');
check('add(): old scores decayed to today, long unused ones forgotten', !isset($fq_new['bbbbbbbb']) && $fq_new['cccccccc']['d'] === '2026-11-04'
    && $fq_new['cccccccc']['s'] < 9.0 && $fq_new['cccccccc']['s'] > 8.0 && $fq_new['dddddddd']['s'] === 1.0, json_encode($fq_new));
$fq_many = [];
for ($i = 0; $i < Frequent::STORED + 5; $i++) {
    $fq_many[sprintf('%08x', $i)] = ['s' => 50.0 + $i, 'd' => '2026-11-04'];
}
$fq_many = Frequent::add($fq_many, 'ffffffff', '2026-11-04');
check('… at most ' . Frequent::STORED . ' kept (the highest), the clicked one always', count($fq_many) === Frequent::STORED && isset($fq_many['ffffffff'])
    && !isset($fq_many['00000000']) && isset($fq_many[sprintf('%08x', Frequent::STORED + 4)]));
$fq_rank = ['11111111' => ['s' => 3.0, 'd' => '2026-11-04'], '22222222' => ['s' => 8.0, 'd' => '2026-11-04'], '33333333' => ['s' => 3.0, 'd' => '2026-11-04'], '44444444' => ['s' => 1.5, 'd' => '2026-11-04']];
check('ranking(): highest first, the same score by key, below ' . Frequent::MIN_SCORE . ' left out', Frequent::ranking($fq_rank, '2026-11-04') === ['22222222', '11111111', '33333333']);
$fq_digits = Frequent::add(Frequent::add(['12345678' => ['s' => 1.0, 'd' => '2026-11-04']], '12345678', '2026-11-04'), '12345678', '2026-11-04');
check('… keys of digits only (integers in PHP arrays): the same entry counted on, ranked as text', count($fq_digits) === 1 && Frequent::ranking($fq_digits, '2026-11-04') === ['12345678'], json_encode($fq_digits));
check('sanitize(): only keys of 8 hexadecimal digits with a positive score and a valid day', Frequent::sanitize([
    'aaaaaaaa' => ['s' => 2, 'd' => '2026-11-04'], 'XYZ' => ['s' => 1, 'd' => '2026-11-04'], 'bbbbbbbb' => ['s' => -1, 'd' => '2026-11-04'],
    'cccccccc' => ['s' => 'many', 'd' => '2026-11-04'], 'dddddddd' => ['s' => 1, 'd' => 'today'], 'eeeeeeee' => 'x', 'ffffffff' => ['s' => INF, 'd' => '2026-11-04'],
]) === ['aaaaaaaa' => ['s' => 2.0, 'd' => '2026-11-04']] && Frequent::sanitize('nonsense') === [] && Frequent::sanitize(null) === []);

// The group in GLPI's menu array (Frequent::withGroup())
$k_tickets = hash('crc32b', 'helpdesk/ticket');
$k_wiki    = hash('crc32b', 'cwiki00001');
$k_pcs     = hash('crc32b', 'assets/computer');
$k_hidden  = hash('crc32b', 'assets/printer');
$k_text    = hash('crc32b', 'ctext00001');
$fq_menu = [
    'mm-' . Favorites::SECTOR_ID => ['title' => 'Favorites', 'icon' => 'ti ti-star', 'content' => ['mm-cfav0001' => ['title' => 'My PCs', 'page' => '/front/computer.php', 'icon' => 'ti ti-device-laptop']]],
    'helpdesk' => ['title' => 'Assistance', 'icon' => 'ti ti-headset', 'content' => [
        'ticket' => ['title' => 'Tickets', 'page' => '/front/ticket.php?mm_view=collapse', 'icon' => 'ti ti-alert-circle mm-k-' . $k_tickets],
        'mm-csep' => ['title' => '', 'page' => MenuRenderer::SEPARATOR_PAGE, 'icon' => MenuRenderer::SEPARATOR_CLASS],
        'mm-cwiki00001' => ['title' => 'Wiki', 'page' => '/plugins/menumanager/go/cwiki00001', 'icon' => 'ti ti-link mm-k-' . $k_wiki],
        'mm-ctext00001' => ['title' => 'Hours', 'page' => '/plugins/menumanager/text/ctext00001', 'icon' => 'ti ti-clock mm-k-' . $k_text],
    ]],
    'assets' => ['title' => 'Assets', 'icon' => 'ti ti-package', 'content' => [
        'computer' => ['title' => 'Computers', 'page' => '/front/computer.php', 'icon' => 'ti ti-device-laptop mm-k-' . $k_pcs],
        'printer' => ['title' => 'Printers', 'page' => '/front/printer.php', 'icon' => 'ti ti-printer mm-hidden mm-k-' . $k_hidden],
    ]],
];
$fq_ranked = [$k_hidden, $k_wiki, $k_pcs, $k_text, $k_tickets, 'deadbeef'];
$fq_with = Frequent::withGroup($fq_menu, $fq_ranked, ['/front/computer.php'], 'Favorites', 'Frequently visited');
$fq_content = $fq_with['mm-' . Favorites::SECTOR_ID]['content'] ?? [];
check('withGroup(): a heading and the pages at the end of the favorites; hidden entries, other websites, texts, favorites and unknown keys left out', array_keys($fq_content) === ['mm-cfav0001', Frequent::CONTENT_PREFIX . 'heading', Frequent::CONTENT_PREFIX . $k_tickets]
    && ($fq_content[Frequent::CONTENT_PREFIX . 'heading']['title'] ?? '') === 'Frequently visited'
    && str_contains($fq_content[Frequent::CONTENT_PREFIX . 'heading']['icon'] ?? '', Frequent::HEADING_CLASS)
    && ($fq_content[Frequent::CONTENT_PREFIX . $k_tickets]['page'] ?? '') === '/front/ticket.php?mm_view=collapse'
    && ($fq_content[Frequent::CONTENT_PREFIX . $k_tickets]['icon'] ?? '') === 'ti ti-alert-circle mm-k-' . $k_tickets . ' ' . Frequent::ITEM_CLASS, json_encode($fq_content));
check('… the rest of the menu unchanged', array_slice($fq_with, 1, null, true) === array_slice($fq_menu, 1, null, true));
$fq_nofav = $fq_menu;
unset($fq_nofav['mm-' . Favorites::SECTOR_ID]);
$fq_made = Frequent::withGroup($fq_nofav, $fq_ranked, [], 'Favorites', 'Frequently visited', 1);
check('… without favorites: the section of the favorites made at the top, with the group only (here at most 1 page)', array_key_first($fq_made) === 'mm-' . Favorites::SECTOR_ID
    && array_keys($fq_made['mm-' . Favorites::SECTOR_ID]['content']) === [Frequent::CONTENT_PREFIX . 'heading', Frequent::CONTENT_PREFIX . $k_pcs]
    && $fq_made['mm-' . Favorites::SECTOR_ID]['default'] === '/front/computer.php', json_encode($fq_made));
check('… nothing ranked, nothing found or no room: the menu unchanged', Frequent::withGroup($fq_menu, [], [], 'F', 'G') === $fq_menu
    && Frequent::withGroup($fq_menu, ['deadbeef', $k_wiki], [], 'F', 'G') === $fq_menu && Frequent::withGroup($fq_menu, $fq_ranked, [], 'F', 'G', 0) === $fq_menu);
check('… the same page once (two entries opening it)', count(Frequent::withGroup(['x' => ['content' => [
    'a' => ['title' => 'A', 'page' => '/front/ticket.php', 'icon' => 'ti mm-k-aaaaaaaa'], 'b' => ['title' => 'B', 'page' => '/front/ticket.php', 'icon' => 'ti mm-k-bbbbbbbb'],
]]], ['aaaaaaaa', 'bbbbbbbb'], [], 'F', 'G')['mm-' . Favorites::SECTOR_ID]['content']) === 2);

section('Compressed versions');
// A layout of realistic size: 20 own sections with 10 links each
$big_sectors = [];
for ($n = 0; $n < 20; $n++) {
    $links = [];
    for ($m = 0; $m < 10; $m++) {
        $links[] = ['custom' => true, 'id' => 'cl' . $n . 'x' . $m . 'ab', 'label' => 'Link ' . $n . '-' . $m, 'url' => '/front/ticket.php?id=' . $m];
    }
    $big_sectors[] = ['id' => 'cs' . $n . 'xabcd', 'custom' => true, 'label' => 'Section ' . $n, 'entries' => $links];
}
$version_json = (string) json_encode(Layout::sanitize(['sectors' => $big_sectors]));
$packed = LayoutRepository::compress($version_json);
check('stored with the prefix, much smaller', str_starts_with($packed, LayoutRepository::COMPRESSED_PREFIX) && strlen($packed) < strlen($version_json) / 4, strlen($version_json) . ' -> ' . strlen($packed));
check('… read back unchanged', LayoutRepository::uncompress($packed) === $version_json);
check('versions stored before (plain JSON) read as they are', LayoutRepository::uncompress($version_json) === $version_json);
check('broken data: empty, no error', LayoutRepository::uncompress(LayoutRepository::COMPRESSED_PREFIX . 'not base64 !') === '' && LayoutRepository::uncompress(LayoutRepository::COMPRESSED_PREFIX . base64_encode('no zlib')) === '');
check('at most 30 versions can be set', LayoutRepository::MAX_VERSIONS_LIMIT === 30);

section('User menu');
$um_layout = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['custom' => true, 'id' => 'cdupe001', 'label' => 'In menu', 'url' => '/front/a.php']]]], 'usermenu' => [
    ['key' => 'logout', 'label' => 'Sign off', 'icon' => 'ti ti-door-exit'],
    ['key' => 'language', 'label' => 'ignored'],
    ['key' => 'evil'],
    ['custom' => true, 'id' => 'cumlnk01', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'target' => 'blank'],
    ['custom' => true, 'id' => 'cdupe001', 'label' => 'Same id as in the menu', 'url' => '/front/b.php'],
    ['custom' => true, 'id' => 'cumsep01', 'kind' => 'separator', 'label' => 'Links'],
    ['key' => 'help', 'hidden' => true],
]]);
check('stored with the layout: entries of GLPI by key, own links and separators', array_column($um_layout['usermenu'] ?? [], 'id') === ['usermenu/logout', 'usermenu/language', 'cumlnk01', 'cumsep01', 'usermenu/help'], implode(',', array_column($um_layout['usermenu'] ?? [], 'id')));
check('… unknown keys and ids used in the menu left out, profile and language keep their text', ($um_layout['usermenu'][1]['label'] ?? 'x') === '' && ($um_layout['usermenu'][0]['label'] ?? '') === 'Sign off');
check('… not stored when not set', !isset(Layout::sanitize(['sectors' => []])['usermenu']));
check('… kept by the completion with the menu of GLPI', isset(Layout::complete($um_layout, native_menu())['usermenu']));
$um_complete = UserMenu::complete($um_layout['usermenu']);
check('completed for the editor: missing entries of GLPI at the end, with name and icon', count(array_filter($um_complete, static fn(array $e): bool => !$e['custom'])) === count(UserMenu::KEYS)
    && ($um_complete[0]['nicon'] ?? '') === UserMenu::KEYS['logout'] && ($um_complete[0]['title'] ?? '') !== '');
check('… GLPI\'s own user menu without a stored one (with its separators)', count(UserMenu::complete(null)) === count(UserMenu::KEYS) + 3 && UserMenu::complete(null)[0]['key'] === 'profile');
$um_items = UserMenu::render($um_layout['usermenu'], 'de_DE', 4, null, null, '/glpi');
check('rendered for the page: renamed entry, own link with its own address (new tab), heading, hidden entry', ($um_items[0] ?? []) === ['key' => 'logout', 'hidden' => false, 'title' => 'Sign off', 'icon' => 'ti ti-door-exit', 'k' => MenuRenderer::clickHash('usermenu/logout')]
    && ($um_items[2]['url'] ?? '') === 'https://wiki.example.com' && ($um_items[2]['blank'] ?? false) === true
    && ($um_items[3] ?? []) === ['kind' => 'separator', 'title' => 'Links'] && ($um_items[4]['hidden'] ?? false) === true, (string) json_encode($um_items));
check('… keys for the usage statistics: own links and GLPI\'s entries, not the choices of profile and language', ($um_items[2]['k'] ?? '') === MenuRenderer::clickHash('cumlnk01')
    && array_filter(UserMenu::render(UserMenu::complete(null), 'en_GB', 0, null, null, ''), static fn(array $item): bool => in_array($item['key'] ?? '', UserMenu::FIXED_TEXT, true) && isset($item['k'])) === []);
$um_limited = Layout::sanitize(['sectors' => [], 'usermenu' => [['custom' => true, 'id' => 'cumlnk02', 'label' => 'Only 7', 'url' => '/front/c.php', 'profiles' => [7]]]]);
check('… own entries limited to other profiles left out', UserMenu::render($um_limited['usermenu'], 'de_DE', 4, null, null, '') === [] && count(UserMenu::render($um_limited['usermenu'], 'de_DE', 7, null, null, '')) === 1);

// "Help": how it opens (stored only when not as in GLPI; only for "Help")
$um_help = Layout::sanitize(['sectors' => [], 'usermenu' => [['key' => 'help', 'target' => 'embed'], ['key' => 'about', 'target' => 'popup'], ['key' => 'logout', 'target' => 'evil']]]);
check('help: target kept for "Help" only, unknown ones left out', ($um_help['usermenu'][0]['target'] ?? '') === 'embed' && !isset($um_help['usermenu'][1]['target']) && !isset($um_help['usermenu'][2]['target'])
    && !isset(Layout::sanitize(['sectors' => [], 'usermenu' => [['key' => 'help', 'target' => 'self']]])['usermenu'][0]['target']));
$um_help_items = UserMenu::render($um_help['usermenu'], 'de_DE', 4, null, null, '/glpi');
check('… rendered: embedded with the page of the plugin, the others without a target', ($um_help_items[0]['target'] ?? '') === 'embed' && ($um_help_items[0]['url'] ?? '') === '/glpi' . UserMenu::HELP_PATH && !isset($um_help_items[1]['target']), (string) json_encode($um_help_items));
// Embedded "Help": the page options and the line above the website as for embedded own links (only while embedded)
$um_embed = Layout::sanitize(['sectors' => [], 'usermenu' => [['key' => 'help', 'target' => 'embed', 'noheader' => true, 'collapse' => true, 'hidemenus' => true, 'nofooter' => true, 'bar' => false]]])['usermenu'][0] ?? [];
$um_modal = Layout::sanitize(['sectors' => [], 'usermenu' => [['key' => 'help', 'target' => 'modal', 'noheader' => true, 'bar' => false]]])['usermenu'][0] ?? [];
check('help embedded: page options and the line above kept (hidden menus win over collapsed), not for other targets', ($um_embed['noheader'] ?? false) === true && ($um_embed['hidemenus'] ?? false) === true
    && ($um_embed['collapse'] ?? true) === false && ($um_embed['bar'] ?? true) === false && ($um_embed['nofooter'] ?? false) === true && ($um_modal['noheader'] ?? true) === false && !isset($um_modal['bar']) && !isset($um_modal['nofooter']), (string) json_encode($um_embed));
check('… rendered: the page of the plugin with the page options', (UserMenu::render([$um_embed], 'de_DE', 4, null, null, '/glpi')[0]['url'] ?? '') === '/glpi' . UserMenu::HELP_PATH . '?mm_view=noheader,hidemenus,nofooter');
$um_item = UserMenu::render(Layout::sanitize(['sectors' => [], 'usermenu' => [['key' => 'help', 'target' => 'modal']]])['usermenu'] ?? [], 'de_DE', 4, null, null, '')[0] ?? [];
check('… modal: the texts of the dialog, GLPI\'s link stays', ($um_item['target'] ?? '') === 'modal' && !isset($um_item['url']) && ($um_item['texts']['open_tab'] ?? '') !== '' && ($um_item['texts']['close'] ?? '') !== '', (string) json_encode($um_item));
foreach (['blank', 'popup'] as $um_target) {
    $um_item = UserMenu::render(Layout::sanitize(['sectors' => [], 'usermenu' => [['key' => 'help', 'target' => $um_target]]])['usermenu'] ?? [], 'de_DE', 4, null, null, '')[0] ?? [];
    check('… ' . $um_target . ': target without an address of its own (GLPI\'s link stays)', ($um_item['target'] ?? '') === $um_target && !isset($um_item['url']));
}

section('Plugins and sub-pages of entries');
$active = ['order' => 'Order management', 'orderx' => 'Other', 'formcreator' => 'Forms', 'escalade' => 'Escalade', 'grc' => 'GRC'];
check('plugin by the folder of the page', PluginMenu::pluginOf('anything', '/plugins/escalade/front/config.form.php', $active) === 'escalade');
check('… also in the folder "marketplace" and the route of the plugin', PluginMenu::pluginOf('x', '/marketplace/escalade/front/a.php', $active) === 'escalade' && PluginMenu::pluginOf('x', '/plugins/escalade', $active) === 'escalade');
check('… by the namespaced class', PluginMenu::pluginOf('glpiplugin\\escalade\\config', '/front/x.php', $active) === 'escalade' && PluginMenu::pluginOf('glpi\\plugin\\formcreator\\eolinfo', '', $active) === 'formcreator');
check('… page without "/" (as GLPI reads it)', PluginMenu::pluginOf('x', PluginMenu::glpiPath('plugins/escalade/front/a.php'), $active) === 'escalade');
check('… by the old class name, the longest key', PluginMenu::pluginOf('pluginordermenu', '', $active) === 'order' && PluginMenu::pluginOf('pluginorderxmenu', '', $active) === 'orderx');
check('… GLPI itself and inactive plugins: none', PluginMenu::pluginOf('computer', '/front/computer.php', $active) === null
    && PluginMenu::pluginOf('glpiplugin\\other\\menu', '/plugins/other/front/a.php', $active) === null && PluginMenu::pluginOf('pluginunknown', '', $active) === null);

$item = ['page' => '/front/project.php', 'links' => [
    'search'         => '/front/project.php',
    'add'            => '/front/project.form.php',
    'lists'          => '',
    'summary_kanban' => '/front/project.form.php?showglobalkanban=1',
    'config'         => '/front/project.php',
    '<i class="ti ti-chart-bar" title="x"></i>&nbsp;Overview' => '/plugins/timetamer/front/overview.php',
    '<span>Tasks</span>' => '/plugins/timetamer/front/tasks.php',
    'Bad'            => 'javascript:alert(1)',
    'External'       => 'https://example.org/',
    'Twice'          => '/plugins/timetamer/front/tasks.php',
    '<i class="ti ti-x"></i>' => '/plugins/timetamer/front/empty.php',
]];
$sub = PluginMenu::subPagesOf($item);
check('sub-pages: not the list, "add" or the own page; only pages of GLPI, each once', array_column($sub, 'url') === [
    '/front/project.form.php?showglobalkanban=1', '/plugins/timetamer/front/overview.php', '/plugins/timetamer/front/tasks.php',
], json_encode($sub));
check('… name and icon of GLPI\'s buttons', ($sub[0]['icon'] ?? '') === 'ti ti-layout-columns' && ($sub[0]['name'] ?? '') !== '');
check('… buttons of plugins: their text and icon (HTML removed, &nbsp; as a space)', ($sub[1] ?? null) === ['name' => 'Overview', 'url' => '/plugins/timetamer/front/overview.php', 'icon' => 'ti ti-chart-bar']);
check('… without an icon: a page', ($sub[2]['icon'] ?? '') === 'ti ti-file' && ($sub[2]['name'] ?? '') === 'Tasks');
check('… no links: none', PluginMenu::subPagesOf(['page' => '/front/a.php']) === [] && PluginMenu::subPagesOf(['page' => '/front/a.php', 'links' => 'x']) === []);
check('… addresses without "/" read as GLPI does (its path in front)', PluginMenu::glpiPath('plugins/timetamer/front/a.php') === '/plugins/timetamer/front/a.php'
    && PluginMenu::glpiPath(' /front/b.php ') === '/front/b.php' && PluginMenu::glpiPath('javascript:alert(1)') === 'javascript:alert(1)' && PluginMenu::glpiPath('https://example.org/') === 'https://example.org/' && PluginMenu::glpiPath('') === '');
$relative = PluginMenu::subPagesOf(['page' => 'plugins/timetamer/front/timetamer.php', 'links' => [
    'search' => 'plugins/timetamer/front/timetamer.php',
    '<span id="x-tticketlink">Tickets</span>' => 'plugins/timetamer/front/timetasks/timedticket.php',
    'Overview' => 'plugins/timetamer/front/timetamer.php',
]]);
check('… sub-pages given without "/" (TimeTamer), not the own page', $relative === [['name' => 'Tickets', 'url' => '/plugins/timetamer/front/timetasks/timedticket.php', 'icon' => 'ti ti-file']], json_encode($relative));
$many = ['page' => '/front/a.php', 'links' => []];
for ($i = 0; $i < 30; $i++) {
    $many['links']['Page ' . $i] = '/front/page' . $i . '.php';
}
check('… at most 20 of one entry', count(PluginMenu::subPagesOf($many)) === 20);
$sub_menu = ['tools' => ['title' => 'Tools', 'content' => ['project' => $item + ['title' => 'Projects'], 'nolinks' => ['title' => 'X', 'page' => '/front/x.php']]]];
// Menus hiding at the edge: only the blocks of the menus and the mode chosen, the strip, the side
$autohide_rules = (string) file_get_contents(dirname(__DIR__, 2) . '/public/css/autohide.css');
$autohide_glpi  = AutoHide::css($autohide_rules, ['glpi'], 'overlay', '8', 'left', 1200);
check('autohide: only the menus chosen', str_contains($autohide_glpi, '.sidebar') && !str_contains($autohide_glpi, '.mm-header {') && !str_contains($autohide_glpi, '.mm-side-panel {'));
check('… the mode chosen, the side of GLPI\'s menu', !str_contains($autohide_glpi, 'margin-inline-start: 15rem') && !str_contains($autohide_glpi, 'mm-autohide-off')
    && str_contains(AutoHide::css($autohide_rules, ['glpi'], 'push', '4', 'right', 1400), 'mm-autohide-off'));
check('… the strip, the width of the extra menu; unknown values: the defaults', str_contains($autohide_glpi, '--mm-edge: 8px') && str_contains(AutoHide::css($autohide_rules, ['panel'], 'x', '99', 'x', 1200), '@media (min-width: 1200px)')
    && str_contains(AutoHide::css($autohide_rules, ['panel'], 'x', '99', 'x', 1200), '--mm-edge: 4px'));
check('… no menu: no stylesheet', AutoHide::query(['autohide_glpi' => 'off'], 'left', 1400) === '' && str_contains(AutoHide::query(['autohide_footer' => 'on', 'autohide_mode' => 'push'], 'right', 1200), 'm=footer&mode=push'));
// Page option "Hide the menus": GLPI's menu and the extra menu forced, the user's other choices kept
$forced_query = AutoHide::query(['autohide_footer' => 'on', 'autohide_mode' => 'push', 'autohide_edge' => '8'], 'left', 1400, ['glpi', 'panel']);
check('… forced menus (page option "Hide the menus") added to the user\'s, mode and strip kept', $forced_query === 'm=glpi%2Cpanel%2Cfooter&mode=push&edge=8&side=left&w=1400'
    && AutoHide::query([], 'left', 1400, ['glpi', 'panel']) === 'm=glpi%2Cpanel&mode=overlay&edge=4&side=left&w=1400'
    && AutoHide::query(['autohide_glpi' => 'on'], 'left', 1400, ['glpi']) === 'm=glpi&mode=overlay&edge=4&side=left&w=1400', $forced_query);
// An id of a file here: same id and name = a hit, else the only one of that name, else nothing
$here_names = [1 => 'Admin', 2 => 'Tech', 3 => 'Tech', 4 => 'Other'];
check('import: same id and name a hit, also with a second one of that name', Transfer::resolve($here_names, 3, 'Tech') === 3);
check('… another name at the id: the only one with the same name', Transfer::resolve($here_names, 4, 'Admin') === 1 && Transfer::resolve($here_names, 99, 'Admin') === 1);
check('… several of that name: not guessed', Transfer::resolve($here_names, 1, 'Tech') === null && Transfer::candidates($here_names, 'Tech') === [2, 3]);
check('… no such name: nothing', Transfer::resolve($here_names, 1, 'Missing') === null);
// Parts of a layout copied on their own ("Copy to …")
$parts_source = ['sectors' => [['id' => 'tools', 'label' => 'Source']], 'footer' => ['entries' => [['custom' => true, 'id' => 'cpart0001', 'label' => 'From source', 'url' => '/a']]], 'appearance' => ['bg' => '#112233']];
$parts_target = ['sectors' => [['id' => 'assets', 'entries' => [['custom' => true, 'id' => 'cpart0001', 'label' => 'Kept', 'url' => '/b']]]], 'header' => ['fixed' => true, 'entries' => []], 'appearance' => ['bg' => '#445566']];
$only_footer = Layout::withParts($parts_target, $parts_source, ['footer']);
check('copying a part: the part comes from the source, the rest stays', ($only_footer['sectors'][0]['id'] ?? '') === 'assets' && ($only_footer['header']['fixed'] ?? false) === true
    && ($only_footer['footer']['entries'][0]['label'] ?? '') === 'From source' && ($only_footer['appearance']['bg'] ?? '') === '#445566', json_encode($only_footer));
$copied_id = $only_footer['footer']['entries'][0]['id'] ?? '';
check('… an own entry whose id the target uses gets a new one (not dropped when cleaned)', $copied_id !== 'cpart0001' && preg_match(Layout::CUSTOM_ID_PATTERN, $copied_id) === 1
    && ($only_footer['sectors'][0]['entries'][0]['id'] ?? '') === 'cpart0001', $copied_id);
$no_header = Layout::withParts($parts_target, $parts_source, ['header', 'appearance']);
check('… a part the source does not have goes in the target too', !isset($no_header['header']) && ($no_header['appearance']['bg'] ?? '') === '#112233');
// Footer entries standing for own sections the merged layout does not have are dropped
$section_source = ['sectors' => [['id' => 'cpsec001', 'custom' => true, 'label' => 'Source section'], ['id' => 'assets']],
    'footer' => ['entries' => [['kind' => 'section', 'key' => 'cpsec001'], ['kind' => 'section', 'key' => 'assets']]]];
$section_target = ['sectors' => [['id' => 'ctsec001', 'custom' => true, 'label' => 'Target section'], ['id' => 'assets']],
    'header' => ['entries' => [['kind' => 'section', 'key' => 'ctsec001'], ['kind' => 'section', 'key' => 'tools']]]];
$footer_only = Layout::withParts($section_target, $section_source, ['footer']);
check('… a copied footer loses the own sections the target does not have, GLPI\'s stay', array_column($footer_only['footer']['entries'] ?? [], 'key') === ['assets'], (string) json_encode($footer_only['footer'] ?? null));
$with_sectors = Layout::withParts($section_target, $section_source, ['sectors', 'footer']);
check('… kept when the sections are copied too; the header loses the own section no longer there', array_column($with_sectors['footer']['entries'] ?? [], 'key') === ['cpsec001', 'assets']
    && array_column($with_sectors['header']['entries'] ?? [], 'key') === ['tools'], (string) json_encode([$with_sectors['footer'] ?? null, $with_sectors['header'] ?? null]));
// The key of cleaned layouts in GLPI's cache changes with any file of the cleaning code
$cleaning_version = (string) (new ReflectionMethod(LayoutRepository::class, 'cleaningVersion'))->invoke(null);
check('cache key of cleaned layouts: the change times of all files of the cleaning code', count(explode('-', $cleaning_version)) === 8 && !str_contains($cleaning_version, '--'), $cleaning_version);
check('… a name with "&lt;" stays plain text', !str_contains(PluginMenu::subPagesOf(['links' => ['&lt;b&gt;Overview' => '/plugins/x/front/o.php']])[0]['name'] ?? '<', '<'));
check('sub-pages by entry id and by page', array_keys(PluginMenu::subPages($sub_menu)) === ['tools/project'] && array_keys(PluginMenu::subPagesByPage($sub_menu)) === ['/front/project.php']);


section('Import: profiles not found, private searches, older files, logins');
// A section and a link limited to profiles none of which exists here: hidden, the names kept
$lost_layout = Layout::sanitize(['sectors' => [['id' => 'clost001', 'custom' => true, 'label' => 'Support only', 'profiles' => [4, 77], 'entries' => [
    ['custom' => true, 'id' => 'clost002', 'label' => 'Only 4', 'url' => '/front/ticket.php', 'profiles' => [4]],
    ['custom' => true, 'id' => 'clost003', 'label' => 'Kept', 'url' => '/front/ticket.php', 'profiles' => [4, 5]],
]]]]);
$lost = Transfer::adapt($lost_layout, ['profiles' => [4 => 'Support', 5 => 'Admin'], 'searches' => [], 'targets' => []], [9 => 'Admin'], []);
$lost_sector = $lost['layout']['sectors'][0];
check('profiles not found: hidden, their names kept ("#id" for one the file does not name)', $lost_sector['hidden'] && $lost_sector['profiles'] === [] && ($lost_sector['lost_profiles'] ?? null) === ['Support', '#77']
    && $lost_sector['entries'][0]['hidden'] && ($lost_sector['entries'][0]['lost_profiles'] ?? null) === ['Support'], (string) json_encode($lost_sector));
check('… one of them found: limited to it, no mark', $lost_sector['entries'][1]['profiles'] === [9] && !isset($lost_sector['entries'][1]['lost_profiles']) && !$lost_sector['entries'][1]['hidden']);
check('… the mark kept by cleaning, also through JSON', Layout::sanitize(json_decode((string) json_encode($lost['layout']), true)) === $lost['layout']);
check('… the mark changes nothing about who sees it (no profiles: all, unless hidden)', Layout::isVisibleFor($lost_sector, 3, Audience::today()) && Layout::isVisibleFor($lost_sector['entries'][0], 3));
$relimited = Layout::sanitize(['sectors' => [['id' => 'clost004', 'custom' => true, 'label' => 'X', 'profiles' => [3], 'lost_profiles' => ['Support']]]]);
check('… profiles chosen again: the mark is dropped', !isset($relimited['sectors'][0]['lost_profiles']));
check('… names cleaned, unique, empty ones dropped, at most ' . Layout::MAX_LOST_PROFILES, Layout::sanitizeLostProfiles([' Support ', 'Support', '', '<b>x</b>', 5, ['y']]) === ['Support', 'bx/b']
    && count(Layout::sanitizeLostProfiles(array_map(static fn(int $i): string => 'P' . $i, range(1, 80)))) === Layout::MAX_LOST_PROFILES);
check('… not on entries of GLPI', !isset(Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer', 'lost_profiles' => ['X']]]]]])['sectors'][0]['entries'][0]['lost_profiles']));

// Private saved searches (own menus): only a search of the owner here stands for one, never
// somebody else's public search of the same name
$private_layout = Layout::sanitize(['sectors' => [['id' => 'cpriv001', 'custom' => true, 'label' => 'Mine', 'entries' => [
    ['custom' => true, 'id' => 'cpriv002', 'label' => 'My tickets', 'url' => '/front/savedsearch.php?action=load&id=5'],
    ['custom' => true, 'id' => 'cpriv003', 'label' => 'Shared tickets', 'url' => '/front/savedsearch.php?action=load&id=6'],
]]]]);
$private_refs = Transfer::readReferences(['references' => ['profiles' => [], 'targets' => [], 'searches' => [5 => ['name' => 'Open', 'itemtype' => 'Ticket', 'private' => true], 6 => ['name' => 'All', 'itemtype' => 'Ticket']]]]);
check('import: a private search of the file is marked so, a public one not', ($private_refs['searches'][5]['private'] ?? false) === true && !isset($private_refs['searches'][6]['private']));
$foreign = Transfer::adapt($private_layout, $private_refs ?? ['profiles' => [], 'searches' => [], 'targets' => []], [], [5 => ['name' => 'Open', 'itemtype' => 'Ticket'], 8 => ['name' => 'All', 'itemtype' => 'Ticket']]);
check('… only another user\'s public search of that name here: hidden, not taken', $foreign['layout']['sectors'][0]['entries'][0]['hidden'] && in_array('My tickets', $foreign['hidden'], true)
    && $foreign['layout']['sectors'][0]['entries'][1]['url'] === '/front/savedsearch.php?action=load&id=8', (string) json_encode($foreign));
$owned = Transfer::adapt($private_layout, $private_refs ?? ['profiles' => [], 'searches' => [], 'targets' => []], [], [3 => ['name' => 'Open', 'itemtype' => 'Ticket'], 7 => ['name' => 'Open', 'itemtype' => 'Ticket', 'mine' => true]]);
check('… the owner\'s search of that name here: taken (also with another one of that name)', $owned['layout']['sectors'][0]['entries'][0]['url'] === '/front/savedsearch.php?action=load&id=7'
    && !$owned['layout']['sectors'][0]['entries'][0]['hidden'], (string) json_encode($owned['layout']['sectors'][0]['entries'][0]));

// A file without "references" (older versions): nodes limited to profiles, groups or entities hidden
$old_limits = Layout::sanitize(['sectors' => [
    ['id' => 'cold0001', 'custom' => true, 'label' => 'For group 3', 'groups' => [3], 'entries' => [['custom' => true, 'id' => 'cold0002', 'label' => 'Dated', 'url' => '/a', 'from' => '2027-01-01']]],
    ['id' => 'tools', 'entries' => [['custom' => true, 'id' => 'cold0003', 'label' => 'For profile 4', 'url' => '/b', 'profiles' => [4]], ['custom' => true, 'id' => 'cold0004', 'label' => 'For jdoe', 'url' => '/c', 'users' => ['jdoe']]]],
], 'footer' => ['entries' => [['custom' => true, 'id' => 'cold0005', 'label' => 'Entity 2', 'url' => '/d', 'entities' => [2]]]]]);
$old_hidden = Transfer::hideLimited($old_limits);
check('file without names of profiles, groups, entities: those nodes hidden and named, limits kept, others stay', $old_hidden['hidden'] === ['For group 3', 'For profile 4', 'Entity 2']
    && $old_hidden['layout']['sectors'][0]['hidden'] && !$old_hidden['layout']['sectors'][0]['entries'][0]['hidden'] && $old_hidden['layout']['sectors'][1]['entries'][0]['profiles'] === [4]
    && !$old_hidden['layout']['sectors'][1]['entries'][1]['hidden'] && ($old_hidden['layout']['footer']['entries'][0]['hidden'] ?? false) === true, (string) json_encode($old_hidden));
check('logins of the limits: all of them, unique and sorted', Transfer::referencedLogins(Layout::sanitize(['sectors' => [['id' => 'clog0001', 'custom' => true, 'label' => 'L', 'not_users' => ['zed'], 'entries' => [['custom' => true, 'id' => 'clog0002', 'label' => 'x', 'url' => '/a', 'users' => ['jdoe', 'amy']]]]],
    'usermenu' => [['custom' => true, 'id' => 'clog0003', 'label' => 'y', 'url' => '/b', 'users' => ['jdoe']]]])) === ['amy', 'jdoe', 'zed']);

// The own menu starts from the layout of the profile as the user sees it
$shared = Layout::sanitize(['sectors' => [
    ['id' => 'cvis0001', 'custom' => true, 'label' => 'For others', 'profiles' => [7], 'entries' => [['custom' => true, 'id' => 'cvis0002', 'label' => 'Secret', 'url' => 'https://intra.example.com/secret']]],
    ['id' => 'cvis0003', 'custom' => true, 'label' => 'For me', 'users' => ['jdoe', 'amy'], 'entries' => [
        ['custom' => true, 'id' => 'cvis0004', 'label' => 'Not for me', 'url' => '/a', 'not_users' => ['jdoe']],
        ['custom' => true, 'id' => 'cvis0005', 'label' => 'Hidden own', 'url' => '/b', 'hidden' => true],
        ['custom' => true, 'id' => 'cvis0006', 'label' => 'Group 3', 'url' => '/c', 'groups' => [3], 'not_users' => ['amy']],
    ]],
    ['id' => 'assets', 'hidden' => true, 'entries' => [['sector' => 'assets', 'key' => 'computer', 'hidden' => true]]],
], 'footer' => ['entries' => [['kind' => 'section', 'key' => 'cvis0001'], ['kind' => 'section', 'key' => 'cvis0003']]]]);
$seen = Layout::visibleOnly($shared, 4, new Audience([3], [0], '2027-01-15', 'jdoe'));
check('own menu from the profile\'s layout: own sections and links of others left out, GLPI\'s stay (also hidden)', array_column($seen['sectors'], 'id') === ['cvis0003', 'assets']
    && array_column($seen['sectors'][0]['entries'], 'id') === ['cvis0006'] && $seen['sectors'][1]['entries'][0]['hidden'], (string) json_encode($seen));
check('… no logins of other users left; the footer loses the section left out', !isset($seen['sectors'][0]['users']) && !isset($seen['sectors'][0]['entries'][0]['not_users'])
    && ($seen['sectors'][0]['entries'][0]['groups'] ?? []) === [3] && array_column($seen['footer']['entries'] ?? [], 'key') === ['cvis0003'] && !str_contains((string) json_encode($seen), 'amy'), (string) json_encode($seen));

section('Own CSS of the appearance');
// The cleaned own CSS of one part ($text), '' if nothing of it is allowed
$own_css = static fn(string $text, string $key = 'glpi_entry'): string => Appearance::sanitize(['css' => [$key => $text]])['css'][$key] ?? '';
check('declarations kept, one per line, the property lowered, spaces and line breaks collapsed', $own_css("Color : #fff ;\n\n  border-radius:\t8px") === "color: #fff;\nborder-radius: 8px;", $own_css("Color : #fff ;\n\n  border-radius:\t8px"));
check('!important, var(), gradients, vendor prefixes and quoted font names kept', $own_css('background: linear-gradient(red, blue) !important; color: var(--tblr-primary); -webkit-line-clamp: 2; font-family: "Open Sans", \'Noto\', sans-serif')
    === "background: linear-gradient(red, blue) !important;\ncolor: var(--tblr-primary);\n-webkit-line-clamp: 2;\nfont-family: \"Open Sans\", 'Noto', sans-serif;");
check('comments removed, also an unclosed one at the end', $own_css('/* a; b: c */ color: red; /* rest: x; y') === 'color: red;');
check('only the allowed declarations of a text are kept', $own_css('.sidebar { color: red } ; font-weight: 600; @import x; margin: 0') === "font-weight: 600;\nmargin: 0;");
$store_name = str_repeat('a1', 20) . '.png';
$store_url  = 'background-image: url("/plugins/menumanager/image/' . $store_name . '");';
foreach (['url(/glpi/plugins/menumanager/image/' . $store_name . ')', "url('" . $store_name . "')", 'URL( "/plugins/menumanager/image/' . $store_name . '" )', 'url(/a_b/c.d~e/plugins/menumanager/image/' . $store_name . ')', 'url("/glpi/plugins/menumanager/image/' . $store_name . '?v=0123456789")'] as $address) {
    check('url() of the image store kept, written in one form: ' . $address, $own_css('background-image: ' . $address) === $store_url, $own_css('background-image: ' . $address));
}
foreach ([
    '.sidebar { color: red }', 'color: red } .x { color: blue', '@import url(https://evil.example/x.css)', 'color: red\\9', 'content: "\\61"',
    'background: url(https://evil.example/x.png)', 'background: url(//evil.example/plugins/menumanager/image/' . $store_name . ')',
    'background: url(/glpi/../plugins/menumanager/image/' . $store_name . ')', 'background: url(/plugins/menumanager/image/' . strtoupper(str_repeat('a1', 20)) . '.png)',
    'background: url(/plugins/menumanager/image/' . str_repeat('a1', 20) . '.gif)', 'background: url(/plugins/menumanager/image/' . $store_name . '")',
    'background: url(data:image/png;base64,AAAA)', 'background: url(x.png)', 'background: url(/plugins/menumanager/image/' . $store_name . '?x=1)', 'width: expression(alert(1))', 'width: EXPRESSION (alert(1))', 'background: url(javascript:alert(1))',
    'behavior: url(x.htc)', '-moz-binding: url(x.xml#y)', 'color: red</style><script>alert(1)</script>', 'color: red > blue',
    'background-image: image-set("https://evil.example/x.png" 1x)', 'background: -webkit-image-set(x 1x)', 'background: cross-fade(a, b)', 'background: element(#x)',
    'content: "unbalanced', "content: 'a\"", '--custom: red', 'color: ' . "\x01" . 'red', 'color: @red', '1color: red', 'col or: red', 'color:', ': red',
] as $bad) {
    check('left out: ' . json_encode($bad), $own_css($bad) === '', $own_css($bad));
}
$long = $own_css(str_repeat('color: red; ', 300));
check('at most ' . Appearance::CSS_MAX_LENGTH . ' characters per part, whole declarations only', mb_strlen($long) <= Appearance::CSS_MAX_LENGTH && substr_count($long, "\n") === 165 && str_ends_with($long, 'color: red;'));
check('invalid UTF-8: nothing', $own_css("color: r\xC3\x28d") === '');
$parts = Appearance::sanitize(['css' => ['user_menu' => 'color: blue', 'evil' => 'color: red', 'glpi_entry' => 'color: red', 0 => 'color: red', 'header_bar' => ['color: red'], 'footer_bar' => '{}']])['css'];
check('only parts of the catalog with declarations, in the order of the catalog', $parts === ['glpi_entry' => 'color: red;', 'user_menu' => 'color: blue;'], (string) json_encode($parts));
check('no own CSS: an empty list', Appearance::defaults()['css'] === [] && Appearance::sanitize(['css' => 'color: red'])['css'] === []);
$top_level = static function (string $selector): string {
    // Brackets with their content removed (innermost first, "[^()]*" = no bracket inside), so only commas outside of them stay
    do {
        $selector = (string) preg_replace('/\([^()]*\)/', '', $selector, -1, $count);
    } while ($count > 0);

    return $selector;
};
$bad_parts = array_filter(Appearance::CSS_PARTS, static fn(string $selector): bool => preg_match('/[{};@\\\\<]/', $selector) === 1 || str_contains($top_level($selector), ','));
check('catalog: at most ' . Appearance::CSS_MAX_PARTS . ' parts, keys of lowercase letters and "_", selectors without braces, ";" or a comma at the top level', count(Appearance::CSS_PARTS) <= Appearance::CSS_MAX_PARTS && $bad_parts === []
    && array_filter(array_keys(Appearance::CSS_PARTS), static fn(string $key): bool => preg_match('/^[a-z_]+$/', $key) !== 1) === [], (string) json_encode($bad_parts));
$styled = Appearance::sanitize(['css' => ['footer_bar' => 'background-image: url(' . $store_name . ')', 'glpi_menu' => 'border-right: 2px solid red']]);
check('own CSS alone is a change (stylesheet added), nothing allowed is none', Appearance::isCustomized($styled) && !Appearance::isCustomized(Appearance::sanitize(['css' => ['glpi_menu' => '{}']])));
$sheet = Appearance::css($styled, '', '', '', '', '', '', '', '/glpi');
check(
    'stylesheet: the selector of the catalog behind "html body:not(.mm-own-css-live)", the images of the store with GLPI\'s path, after the other rules',
    str_contains($sheet, "html body:not(.mm-own-css-live) .sidebar {\n    border-right: 2px solid red;\n}") && str_contains($sheet, "html body:not(.mm-own-css-live) .mm-footer {\n    background-image: url(\"/glpi/plugins/menumanager/image/" . $store_name . "\");\n}")
    && strpos($sheet, '.sidebar {') < strpos($sheet, '.mm-footer {'),
    $sheet,
);
check('… cleaning again changes nothing; also through a layout', Appearance::sanitize($styled) === $styled && (Layout::sanitize(['sectors' => [], 'appearance' => $styled])['appearance']['css'] ?? null) === $styled['css']);
check('images in own CSS count as used by the layout (garbage collection, export)', Appearance::layoutFileNames(['appearance' => ['css' => ['glpi_menu' => 'background: url("/glpi/plugins/menumanager/image/' . $store_name . '")', 'x' => 'url(' . $store_name . ')']]]) === [$store_name]);

section('Names of the image store');
// The part of a name taken from the name of the uploaded file (Appearance::fileSlug())
$slugs = [
    'Firmen Logo (neu).PNG'          => 'firmen-logo-neu',
    'Übersicht Größe.png'            => 'uebersicht-groesse',
    'ÄÖÜ äöü ß.jpg'                  => 'aeoeue-aeoeue-ss',
    'Café Crème – brûlée.jpeg'       => 'cafe-creme-brulee',
    'Screenshot 2026-11-03 at 10.15.42.png' => 'screenshot-2026-11-03-at-10-15-42',
    'image.png'                      => 'image',
    'archive.tar.gz'                 => 'archive-tar',
    '../../etc/passwd'               => 'passwd',
    '../x'                           => 'x',
    'C:\\Users\\me\\Bild 1.png'      => 'bild-1',
    "line\nbreak.png"                => 'line-break',
    '  __Spaces &  Symbols!!__  .png' => 'spaces-symbols',
    '.png'                           => 'image',
    '.htaccess'                      => 'image',
    '---.png'                        => 'image',
    '!!!'                            => 'image',
    ''                               => 'image',
    "\xff\xfe.png"                   => 'image',
];
foreach ($slugs as $original => $expected) {
    check('slug of ' . json_encode($original) . ': ' . $expected, Appearance::fileSlug((string) $original) === $expected, Appearance::fileSlug((string) $original));
}
$words = Appearance::fileSlug(str_repeat('wort ', 20) . '.png');
check('long name: at most ' . Appearance::MAX_FILE_SLUG . ' characters, cut after a whole word', $words === implode('-', array_fill(0, 12, 'wort')), $words);
check('… one long word: cut at the limit', Appearance::fileSlug(str_repeat('a', 200) . '.png') === str_repeat('a', Appearance::MAX_FILE_SLUG));
$other_script = Appearance::fileSlug('日本語 メニュー.png');
check('other scripts: in Latin letters where possible, always a valid part of a name', preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $other_script) === 1 && strlen($other_script) <= Appearance::MAX_FILE_SLUG, $other_script);
// Names of the store: the old ones (SHA-1 of the content) and the new ones ("<kind>-<words>")
$hash = sha1('x');
foreach ([$hash . '.png', $hash . '.jpg', 'logo-x.png', 'background-sky-2.jpg', 'text-image.png', 'text-' . str_repeat('a', 91) . '.png', 'logo-2026.png'] as $good) {
    check('name of the store accepted: ' . $good, Appearance::isFileName($good));
}
foreach ([
    '', 'logo.png', 'logo-.png', 'logo--x.png', 'logo-x-.png', '-logo-x.png', 'icon-x.png', 'LOGO-x.png', 'logo-X.png', 'logo-x.gif', 'logo-x.jpeg', 'logo-x.PNG',
    'logo-x..png', 'logo-x.png.php', 'logo-x.php.png', "logo-x.png\n", ' logo-x.png', 'logo-x.png ', 'logo_x.png', 'logo-ä.png', 'logo-x%2f.png',
    '../logo-x.png', 'logo-x.png/..', 'logo/x.png', 'logo-x/../../config.png', 'logo-x\\y.png', '..', '.', '.htaccess', 'text-' . str_repeat('a', 92) . '.png',
    strtoupper($hash) . '.png', substr($hash, 1) . '.png', $hash . 'a.png', $hash . '.gif', $hash . '-2.png',
] as $bad) {
    check('name of the store refused: ' . json_encode($bad), !Appearance::isFileName($bad));
}
check('old names: the SHA-1 kind only', Appearance::isHashName($hash . '.png') && !Appearance::isHashName('logo-x.png') && !Appearance::isHashName($hash . ".png\n"));
check('every slug gives a valid name of each kind', array_filter(array_merge(array_keys($slugs), [str_repeat('wort ', 30), '日本語']), static fn($original): bool => array_filter(
    Appearance::FILE_KINDS,
    static fn(string $kind): bool => !Appearance::isFileName($kind . '-' . Appearance::fileSlug((string) $original) . '.png'),
) !== []) === []);
// New names in formatted texts and own CSS, like the old ones
$new_name = 'text-screen-shot-2.png';
check('formatted text: an image with a new name kept, also with GLPI\'s path or a host', HtmlText::sanitize('<img src="/glpi/plugins/menumanager/image/' . $new_name . '" alt="a">', 1000) === '<img src="/plugins/menumanager/image/' . $new_name . '" alt="a">'
    && HtmlText::sanitize('<img src="https://g.example/plugins/menumanager/image/' . $new_name . '">', 1000) === '<img src="/plugins/menumanager/image/' . $new_name . '" alt="">'
    && HtmlText::imageNames('<img src="/plugins/menumanager/image/' . $new_name . '">') === [$new_name]);
foreach (['../' . $new_name, 'text-x/../../x.png', 'text-x.png/../../x', 'text-x.png?x=1', 'text-X.png', 'text--x.png', 'icon-x.png', 'text-' . str_repeat('a', 92) . '.png', 'text-x.png%0a'] as $bad) {
    check('… refused in a text: ' . $bad, HtmlText::sanitize('<p>t<img src="/plugins/menumanager/image/' . $bad . '" alt="a"></p>', 1000) === '<p>t</p>');
}
check('own CSS: url() of a new name kept in its one form, a traversal or other name left out', $own_css('background-image: url(\'/glpi/plugins/menumanager/image/background-sky.jpg\')') === 'background-image: url("/plugins/menumanager/image/background-sky.jpg");'
    && $own_css('background-image: url(/plugins/menumanager/image/../background-sky.jpg)') === '' && $own_css('background-image: url(/plugins/menumanager/image/background-sky.jpg/../../x.png)') === ''
    && $own_css('background-image: url(/plugins/menumanager/image/icon-sky.jpg)') === '' && Appearance::cssFileNames(['x' => 'url(logo-a.png) url(' . $hash . '.jpg)']) === ['logo-a.png', $hash . '.jpg']);
// Renaming the images of an imported layout (Appearance::renameImages()): name in the file => name here
$raw_layout = [
    'sectors'    => [['id' => 'cimgsec01', 'custom' => true, 'entries' => [['custom' => true, 'id' => 'cimglnk01', 'html' => true,
        'text' => '<p><img src="/plugins/menumanager/image/text-shot.png" alt="a"><img src="/glpi/plugins/menumanager/image/text-gone.png"><img src="/plugins/menumanager/image/' . $hash . '.png"></p>']]]],
    'usermenu'   => [['custom' => true, 'id' => 'cimglnk02', 'html' => true, 'text' => '<img src="/plugins/menumanager/image/text-shot.png">']],
    'footer'     => ['entries' => [['custom' => true, 'id' => 'cimglnk03', 'html' => true, 'text' => '<img src="/plugins/menumanager/image/text-shot.png">']]],
    'header'     => ['entries' => [['custom' => true, 'id' => 'cimglnk04', 'html' => true, 'text' => '<img src="/plugins/menumanager/image/text-shot.png">']]],
    'appearance' => ['logo' => 'custom', 'logo_file' => 'logo-firm.png', 'panel_logo_file' => 'logo-gone.png', 'bg_image_file' => $hash . '.jpg', 'header_bg_image_file' => 'background-sky.jpg',
        'css' => ['glpi_menu' => "background: url('/glpi/plugins/menumanager/image/background-sky.jpg') ;\ncolor: red", 'panel_menu' => 'background: url(logo-gone.png)']],
];
$renamed = Appearance::renameImages($raw_layout, ['text-shot.png' => 'text-shot-2.png', 'logo-firm.png' => 'logo-firm-3.png', 'background-sky.jpg' => $hash . '.jpg'], true);
$renamed_json = (string) json_encode($renamed, JSON_UNESCAPED_SLASHES);
check('rename: files of the appearance as mapped, unknown new names left out, old names kept', ($renamed['appearance']['logo_file'] ?? '') === 'logo-firm-3.png' && ($renamed['appearance']['panel_logo_file'] ?? null) === ''
    && ($renamed['appearance']['bg_image_file'] ?? '') === $hash . '.jpg' && ($renamed['appearance']['header_bg_image_file'] ?? '') === $hash . '.jpg', $renamed_json);
check('… url() of the own CSS (in its one form), an unknown one emptied (then left out by the cleaning)', ($renamed['appearance']['css']['glpi_menu'] ?? '') === "background: url(\"/plugins/menumanager/image/$hash.jpg\") ;\ncolor: red"
    && ($renamed['appearance']['css']['panel_menu'] ?? '') === 'background: url("/plugins/menumanager/image/")'
    && (Appearance::sanitize($renamed['appearance'])['css'] ?? []) === ['glpi_menu' => "background: url(\"/plugins/menumanager/image/$hash.jpg\");\ncolor: red;"], $renamed_json);
check('… images of the texts in sections, user menu, footer and header renamed; an unknown one removed by the cleaning, an old name kept', substr_count($renamed_json, '/plugins/menumanager/image/text-shot-2.png') === 4
    && !str_contains($renamed_json, 'text-shot.png') && !str_contains($renamed_json, 'text-gone') && str_contains($renamed_json, $hash . '.png')
    && HtmlText::sanitize($renamed['sectors'][0]['entries'][0]['text'] ?? '', 1000) === '<p><img src="/plugins/menumanager/image/text-shot-2.png" alt="a"><img src="/plugins/menumanager/image/' . $hash . '.png" alt=""></p>', $renamed_json);
check('… without "drop unknown": names not in the map stay; an empty map changes nothing', (Appearance::renameImages($raw_layout, ['text-shot.png' => 'text-x.png'])['appearance']['panel_logo_file'] ?? '') === 'logo-gone.png'
    && Appearance::renameImages($raw_layout, []) === $raw_layout);

section('Pro functions');
// State from the dates and the number of active users of the standard interface (Pro::compute())
$big = 13;
$trial = Pro::compute('2026-11-03', '2026-11-03', '', $big);
check('trial of 30 days from its start, the first day counts', $trial['state'] === 'trial' && $trial['days_left'] === Pro::TRIAL_DAYS && $trial['until'] === '2026-12-02', json_encode($trial));
$last = Pro::compute('2026-12-02', '2026-11-03', '', $big);
check('… on its last day: 1 day left', $last['state'] === 'trial' && $last['days_left'] === 1, json_encode($last));
$over = Pro::compute('2026-12-03', '2026-11-03', '', $big);
check('… the day after: expired, with the day it ended', $over['state'] === 'expired' && $over['days_left'] === 0 && $over['until'] === '2026-12-02', json_encode($over));
check('… without a start: the trial starts today', Pro::compute('2026-11-03', '', '', $big)['days_left'] === Pro::TRIAL_DAYS);
$few = Pro::compute('2026-11-03', '2026-11-03', '', 1);
check('few users: no free unlocking – the trial like everywhere, the users counted (no "small" flag)', $few['state'] === 'trial' && $few['users'] === 1
    && !array_key_exists('small', $few) && !array_key_exists('limit', $few) && $trial['users'] === $big, json_encode($few));
// The first day of the trial is kept in GLPI's configuration and in a file: the earlier one counts
check('trial start from two places: the earlier day, one missing or broken is left out', Pro::earlierDay('2026-11-05', '2026-11-03') === '2026-11-03'
    && Pro::earlierDay('', '2026-11-03') === '2026-11-03' && Pro::earlierDay('2026-11-03', 'garbage') === '2026-11-03' && Pro::earlierDay('', '') === '');
$licensed = Pro::compute('2026-11-03', '2026-01-01', '2026-11-12', $big);
check('licence: unlocked until its last day (days left, today counts), also after the trial', $licensed['state'] === 'licensed' && $licensed['days_left'] === 10 && $licensed['until'] === '2026-11-12', json_encode($licensed));
check('… ended licence: the trial or its end applies again; invalid dates are ignored', Pro::compute('2026-11-13', '2026-01-01', '2026-11-12', $big)['state'] === 'expired'
    && Pro::compute('2026-11-03', 'soon', 'never', $big)['state'] === 'trial');

// Pro::freeze(): the Pro settings of the stored layout, while the Pro functions are switched off
$stored_pro = Layout::sanitize([
    'sectors' => [
        ['id' => 'cprosec1', 'custom' => true, 'label' => 'Team', 'groups' => [3], 'from' => '2027-01-01', 'entries' => [
            ['id' => 'cembed01', 'custom' => true, 'kind' => 'link', 'label' => 'Wiki', 'url' => 'https://wiki.example.com/', 'target' => 'embed', 'bar' => false, 'noheader' => true, 'qr' => true, 'users' => ['jdoe']],
            ['id' => 'cplain01', 'custom' => true, 'kind' => 'link', 'label' => 'Docs', 'url' => 'https://docs.example.com/', 'target' => 'blank', 'entities' => [0], 'required' => true],
            ['id' => 'csep0001', 'custom' => true, 'kind' => 'separator', 'label' => 'Line', 'right' => 'change:4'],
        ]],
        ['id' => 'assets', 'custom' => false, 'entries' => [['sector' => 'assets', 'key' => 'computer', 'target' => 'blank']]],
    ],
    'header' => ['entries' => [['id' => 'chead001', 'custom' => true, 'kind' => 'link', 'label' => 'Head', 'url' => 'https://head.example.com/']], 'hide_glpi' => false],
]);
$changed_pro = $stored_pro;
// The user tries to change every Pro setting, to add new Pro settings and a new embedded website
$changed_pro['sectors'][0]['groups'] = [4, 5];
unset($changed_pro['sectors'][0]['from']);
$changed_pro['sectors'][0]['until'] = '2027-12-31';
$changed_pro['sectors'][0]['entries'][0]['target'] = 'blank';
$changed_pro['sectors'][0]['entries'][0]['url'] = 'https://other.example.com/';
$changed_pro['sectors'][0]['entries'][0]['bar'] = true;
unset($changed_pro['sectors'][0]['entries'][0]['qr'], $changed_pro['sectors'][0]['entries'][0]['users']);
$changed_pro['sectors'][0]['entries'][0]['label'] = 'Wiki renamed';
$changed_pro['sectors'][0]['entries'][1]['target'] = 'embed';
$changed_pro['sectors'][0]['entries'][1]['qr'] = true;
unset($changed_pro['sectors'][0]['entries'][1]['required']);
$changed_pro['sectors'][0]['entries'][2]['right'] = 'ticket:1';
$changed_pro['sectors'][0]['entries'][] = ['id' => 'cnew0001', 'custom' => true, 'kind' => 'link', 'label' => 'New', 'url' => 'https://new.example.com/', 'target' => 'embed', 'qr' => true, 'groups' => [1], 'until' => '2030-01-01', 'not_users' => ['guest']];
$changed_pro['header']['hide_glpi'] = true;
$changed_pro['header']['entries'] = [];
$frozen_pro = Layout::sanitize(Pro::freeze($stored_pro, Layout::sanitize($changed_pro)));
$frozen_entries = array_column($frozen_pro['sectors'][0]['entries'], null, 'id');
check('freeze: limits of an own section stay as stored (groups, period), none added or removed', ($frozen_pro['sectors'][0]['groups'] ?? null) === [3]
    && ($frozen_pro['sectors'][0]['from'] ?? '') === '2027-01-01' && !isset($frozen_pro['sectors'][0]['until']), json_encode($frozen_pro['sectors'][0]));
$wiki = $frozen_entries['cembed01'] ?? [];
check('… an embedded website stays one with its address, line and page options, QR code and users – its name is free', ($wiki['target'] ?? '') === 'embed'
    && ($wiki['url'] ?? '') === 'https://wiki.example.com/' && ($wiki['bar'] ?? true) === false && ($wiki['noheader'] ?? false) === true
    && ($wiki['qr'] ?? false) === true && ($wiki['users'] ?? []) === ['jdoe'] && ($wiki['label'] ?? '') === 'Wiki renamed', json_encode($wiki));
$docs = $frozen_entries['cplain01'] ?? [];
check('… a link is not newly embedded (new tab instead), gets no QR code, keeps its limits (entities, required)', ($docs['target'] ?? '') === 'blank'
    && !isset($docs['qr']) && ($docs['entities'] ?? []) === [0] && ($docs['required'] ?? false) === true, json_encode($docs));
check('… a separator keeps its right', ($frozen_entries['csep0001']['right'] ?? '') === 'change:4');
$new_link = $frozen_entries['cnew0001'] ?? [];
check('… a new link gets no Pro settings: no limits, no QR code, a new tab instead of embedded', $new_link !== [] && ($new_link['target'] ?? '') === 'blank' && !isset($new_link['qr'])
    && array_intersect_key($new_link, array_flip(Pro::LIMIT_KEYS)) === [], json_encode($new_link));
check('… the header stays as stored', ($frozen_pro['header']['hide_glpi'] ?? true) === false && count($frozen_pro['header']['entries'] ?? []) === 1);
$no_header = $changed_pro;
$frozen_no_header = Pro::freeze(['sectors' => []], Layout::sanitize($no_header));
check('… no header without one stored; entries of GLPI unchanged', !isset($frozen_no_header['header'])
    && ($frozen_pro['sectors'][1]['entries'][0]['target'] ?? '') === 'blank');
check('… without a reference (nothing stored): no Pro settings at all', (Pro::freeze(null, Layout::sanitize($changed_pro))['sectors'][0]['groups'] ?? null) === null);
// The appearance: background images and own CSS as stored; logo, colours and fonts free
$with_bg = ['bg' => '#112233', 'bg_image' => true, 'bg_image_file' => 'bg-x.png', 'user_bg_image' => 'glpi', 'user_bg_veil' => 25, 'css' => ['glpi_menu' => 'color: red;']];
$app_frozen = Pro::freeze(['sectors' => [], 'appearance' => $with_bg], ['sectors' => [], 'appearance' => Appearance::sanitize(['bg' => '#445566', 'user_bg_image' => 'none', 'user_bg_veil' => 75, 'css' => []])]);
check('freeze: background image settings and own CSS stay as stored, the colour is free', ($app_frozen['appearance']['bg'] ?? '') === '#445566'
    && ($app_frozen['appearance']['user_bg_image'] ?? '') === 'glpi' && ($app_frozen['appearance']['user_bg_veil'] ?? 0) === 25
    && ($app_frozen['appearance']['css'] ?? []) === ['glpi_menu' => 'color: red;'], json_encode($app_frozen['appearance'] ?? null));
check('… an own appearance with a background image or own CSS stays when it is switched off', isset(Pro::freeze(['sectors' => [], 'appearance' => $with_bg], ['sectors' => []])['appearance'])
    && !isset(Pro::freeze(['sectors' => [], 'appearance' => ['bg' => '#112233']], ['sectors' => []])['appearance']));
$new_app = Pro::freeze(['sectors' => []], ['sectors' => [], 'appearance' => Appearance::sanitize(['user_bg_image' => 'glpi', 'css' => ['glpi_menu' => 'color: red;']])], Appearance::sanitize(['user_bg_image' => 'panel']));
check('… a new own appearance: the background images of the inherited one (what the menus showed), no own CSS', ($new_app['appearance']['user_bg_image'] ?? '') === 'panel'
    && ($new_app['appearance']['css'] ?? null) === [], json_encode($new_app['appearance'] ?? null));
// Start page and number of results (also entries of GLPI): as stored, none for new entries
$search = '/front/savedsearch.php?action=load&id=';
$stored_home = Layout::sanitize(['sectors' => [
    ['id' => 'helpdesk', 'custom' => false, 'entries' => [
        ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => $search . '5', 'count' => true, 'home' => true],
        ['sector' => 'helpdesk', 'key' => 'problem', 'url' => $search . '6'],
    ]],
    ['id' => 'chomesec', 'custom' => true, 'label' => 'Own', 'entries' => [
        ['id' => 'ccount01', 'custom' => true, 'kind' => 'link', 'label' => 'Mine', 'url' => $search . '7', 'count' => true],
    ]],
]]);
$changed_home = $stored_home;
// The user tries to move the start page and to switch the numbers of results the other way round
unset($changed_home['sectors'][0]['entries'][0]['home']);
$changed_home['sectors'][0]['entries'][0]['count'] = false;
$changed_home['sectors'][0]['entries'][1]['home'] = true;
$changed_home['sectors'][0]['entries'][1]['count'] = true;
$changed_home['sectors'][1]['entries'][0]['count'] = false;
$changed_home['sectors'][1]['entries'][] = ['id' => 'ccount02', 'custom' => true, 'kind' => 'link', 'label' => 'New', 'url' => $search . '8', 'count' => true, 'home' => true];
$frozen_home = Layout::sanitize(Pro::freeze($stored_home, Layout::sanitize($changed_home)));
$home_entries = array_column(array_merge($frozen_home['sectors'][0]['entries'], $frozen_home['sectors'][1]['entries']), null, 'id');
check('freeze: the start page stays where it was stored (also at an entry of GLPI), no new one', ($home_entries['helpdesk/ticket']['home'] ?? false) === true
    && !isset($home_entries['helpdesk/problem']['home']) && !isset($home_entries['ccount02']['home']), json_encode($home_entries));
check('… the numbers of results stay as stored (on and off), a new entry gets none', ($home_entries['helpdesk/ticket']['count'] ?? false) === true
    && ($home_entries['helpdesk/problem']['count'] ?? true) === false && ($home_entries['ccount01']['count'] ?? false) === true
    && ($home_entries['ccount02']['count'] ?? true) === false, json_encode($home_entries));
// Logos: an own logo stays, no new one; GLPI's logo, none and "like GLPI's menu" are free (the new
// appearance not cleaned before: here, without the image store, cleaning drops an own logo anyway)
$logo_frozen = Pro::freeze(['sectors' => [], 'appearance' => ['logo' => 'hidden', 'panel_logo' => 'glpi']], ['sectors' => [], 'appearance' => ['logo' => 'custom', 'logo_file' => 'logo-x.png', 'panel_logo' => 'custom', 'panel_logo_file' => 'logo-x.png']]);
check('freeze: no new own logo – the stored choice applies (no logo, like GLPI\'s menu)', ($logo_frozen['appearance']['logo'] ?? '') === 'hidden' && ($logo_frozen['appearance']['panel_logo'] ?? '') === 'glpi'
    && ($logo_frozen['appearance']['logo_file'] ?? 'x') === '', json_encode($logo_frozen['appearance'] ?? null));
$logo_free = Pro::freeze(['sectors' => [], 'appearance' => ['logo' => 'hidden']], ['sectors' => [], 'appearance' => Appearance::sanitize(['logo' => 'default', 'panel_logo' => 'hidden'])]);
check('… GLPI\'s logo and no logo can be chosen freely for GLPI\'s menu (the extra menu is a Pro function as a whole: its logo stays)', ($logo_free['appearance']['logo'] ?? '') === 'default' && ($logo_free['appearance']['panel_logo'] ?? '') === 'glpi');
// (a stored own logo needs its file in the image store: tested in GlpiTest)
check('… an own appearance with an own logo stays when it is switched off', isset(Pro::freeze(['sectors' => [], 'appearance' => ['logo' => 'custom', 'logo_file' => 'logo-own.png']], ['sectors' => []])['appearance']));
check('… the new Pro functions are named', isset(Pro::features()['logo'], Pro::features()['home'], Pro::features()['count']));
// The extra menu (key "panel"): the marks of the sections as stored, none new; its appearance and the
// one of the header (key "header") as stored
$stored_panel = Layout::sanitize(['sectors' => [
    ['id' => 'assets', 'custom' => false, 'panel' => true, 'entries' => []],
    ['id' => 'helpdesk', 'custom' => false, 'entries' => []],
    ['id' => 'cpanel01', 'custom' => true, 'label' => 'Own', 'panel' => true, 'entries' => []],
], 'header' => ['entries' => [['id' => 'chead002', 'custom' => true, 'kind' => 'link', 'label' => 'Head', 'url' => 'https://head.example.com/']]],
    'appearance' => ['bg' => '#112233', 'header_bg' => '#aabbcc', 'header_height' => 60, 'header_font' => 16, 'panel_bg' => '#334455', 'panel_find' => false, 'panel_font' => 16]]);
$changed_panel = $stored_panel;
unset($changed_panel['sectors'][0]['panel'], $changed_panel['sectors'][2]['panel']);
$changed_panel['sectors'][1]['panel'] = true;
$changed_panel['sectors'][] = ['id' => 'cpanel02', 'custom' => true, 'label' => 'New', 'panel' => true, 'entries' => []];
$changed_panel['appearance'] = Appearance::sanitize(['bg' => '#556677', 'header_bg' => 'glpi', 'header_height' => 40, 'panel_bg' => '#000000', 'panel_find' => true, 'panel_font' => 0]);
$frozen_panel = Layout::sanitize(Pro::freeze($stored_panel, Layout::sanitize($changed_panel)));
$panel_marks = array_column(array_map(static fn(array $sector): array => ['id' => $sector['id'], 'panel' => $sector['panel'] ?? false], $frozen_panel['sectors']), 'panel', 'id');
check('freeze: the marks for the extra menu stay as stored (also sections of GLPI), none new', $panel_marks === ['assets' => true, 'helpdesk' => false, 'cpanel01' => true, 'cpanel02' => false], json_encode($panel_marks));
check('… the appearance of the header and of the extra menu stays as stored, GLPI\'s menu is free', ($frozen_panel['appearance']['bg'] ?? '') === '#556677'
    && ($frozen_panel['appearance']['header_bg'] ?? '') === '#aabbcc' && ($frozen_panel['appearance']['header_height'] ?? 0) === 60 && ($frozen_panel['appearance']['header_font'] ?? 0) === 16
    && ($frozen_panel['appearance']['panel_bg'] ?? '') === '#334455' && ($frozen_panel['appearance']['panel_find'] ?? true) === false && ($frozen_panel['appearance']['panel_font'] ?? 0) === 16, json_encode($frozen_panel['appearance'] ?? null));
$panel_off = $changed_panel;
unset($panel_off['appearance']);
check('… an own appearance with an own look of the header or the extra menu in use stays when it is switched off', isset(Pro::freeze($stored_panel, Layout::sanitize($panel_off))['appearance'])
    && !isset(Pro::freeze(['sectors' => [], 'appearance' => ['bg' => '#112233', 'header_bg' => '#aabbcc', 'panel_bg' => '#334455']], ['sectors' => []])['appearance']));
$new_header_app = Pro::freeze(['sectors' => []], ['sectors' => [], 'appearance' => Appearance::sanitize(['header_bg' => '#123123', 'panel_bg' => '#321321'])], Appearance::sanitize(['header_bg' => 'user']));
check('… a new own appearance: the header and the extra menu look as inherited', ($new_header_app['appearance']['header_bg'] ?? '') === 'user'
    && ($new_header_app['appearance']['panel_bg'] ?? 'x') === '', json_encode($new_header_app['appearance'] ?? null));
// Parts of the appearance, each with its own switch "Own appearance" ("inherit"): one switched off never changes another
check('appearance parts: each setting belongs to one part', Appearance::partOf('bg_image') === 'glpi' && Appearance::partOf('logo_file') === 'glpi' && Appearance::partOf('panel_bg') === 'panel'
    && Appearance::partOf('user_font') === 'user' && Appearance::partOf('footer_height') === 'footer' && Appearance::partOf('header_bg_image_file') === 'header' && Appearance::partOf('css') === 'css');
$parts_clean = Appearance::sanitize(['bg' => '#112233', 'panel_bg' => '#445566', 'inherit' => ['panel', 'evil', ['x'], 'panel', 'glpi']]);
check('… "inherit": known parts only, in their order; an inherited part keeps its own values (to come back when switched on)', $parts_clean['inherit'] === ['glpi', 'panel'] && $parts_clean['bg'] === '#112233' && $parts_clean['panel_bg'] === '#445566');
check('… kept values of an inherited part are not applied', Appearance::withInherited($parts_clean, null)['bg'] === '' && Appearance::withInherited($parts_clean, null)['panel_bg'] === '');
// Scrollbars per part (one setting each: '' automatic, else "<bar>,<track>,<narrow>"): free
$scroll = Appearance::sanitize(['panel_scroll' => '#112233,red,0', 'user_scroll' => ',#445566,0', 'footer_scroll' => ',,1', 'header_scroll' => 'garbage']);
check('scrollbars: automatic by default, own colours need a bar colour, narrow ones', Appearance::defaults()['scroll'] === '' && $scroll['panel_scroll'] === '#112233,,0'
    && $scroll['user_scroll'] === '' && $scroll['footer_scroll'] === ',,1' && $scroll['header_scroll'] === '' && Appearance::partOf('header_scroll') === 'header' && Appearance::partOf('scroll') === 'glpi');
$scroll_css = Appearance::css($scroll, '');
check('… in the stylesheet: the colours of the extra menu, narrow footer menus, nothing for automatic parts', str_contains($scroll_css, ".mm-side-panel {\n    scrollbar-color: #112233 transparent !important;")
    && str_contains($scroll_css, '.mm-footer .dropdown-menu, .mm-footer .dropdown-menu * {') && !str_contains($scroll_css, 'aside.sidebar {') && Appearance::isCustomized($scroll) && !Appearance::isCustomized(Appearance::defaults()));
$parts_merged = Appearance::withInherited(['bg' => '#112233', 'panel_bg' => '#445566', 'inherit' => ['panel']], ['bg' => '#999999', 'panel_bg' => '#888888']);
check('… withInherited(): the own parts as they are, the inherited ones from the next level', $parts_merged['bg'] === '#112233' && $parts_merged['panel_bg'] === '#888888' && $parts_merged['inherit'] === []);
check('… a layout with every part inherited has no own appearance', !isset(Layout::sanitize(['sectors' => [], 'appearance' => ['inherit' => Appearance::PARTS]])['appearance'])
    && isset(Layout::sanitize(['sectors' => [], 'appearance' => ['inherit' => ['panel']]])['appearance']));
$parts_frozen = Pro::freeze(['sectors' => [], 'appearance' => ['bg_image' => true, 'bg' => '#303030', 'user_bg' => '#101010']], ['sectors' => [], 'appearance' => Appearance::sanitize(['user_bg' => '#202020', 'inherit' => ['glpi', 'panel']])]);
check('Pro::freeze per part: a part switched off without Pro settings inherits, the others keep theirs', in_array('panel', $parts_frozen['appearance']['inherit'] ?? [], true)
    && ($parts_frozen['appearance']['user_bg'] ?? '') === '#202020', json_encode($parts_frozen['appearance'] ?? null));
check('… the header, the extra menu and the versions are named Pro functions', isset(Pro::features()['header'], Pro::features()['panel'], Pro::features()['versions']));
// Versions kept per layout: up to MAX_VERSIONS_FREE (5) without the Pro functions, up to MAX_VERSIONS_LIMIT (30) with them
check('versions: 5 by default, the same as without the Pro functions (the former default 10 kept for updated installations)', LayoutRepository::MAX_VERSIONS === LayoutRepository::MAX_VERSIONS_FREE && LayoutRepository::MAX_VERSIONS_OLD_DEFAULT === 10);
check('versions: with the Pro functions the setting (1 … 30)', LayoutRepository::effectiveMaxVersions(12, true) === 12 && LayoutRepository::effectiveMaxVersions(99, true) === LayoutRepository::MAX_VERSIONS_LIMIT
    && LayoutRepository::effectiveMaxVersions(0, true) === 1);
check('… without them at most ' . LayoutRepository::MAX_VERSIONS_FREE . ' (a smaller setting stays)', LayoutRepository::effectiveMaxVersions(12, false) === LayoutRepository::MAX_VERSIONS_FREE
    && LayoutRepository::effectiveMaxVersions(3, false) === 3 && LayoutRepository::effectiveMaxVersions(LayoutRepository::MAX_VERSIONS, false) === 5 && LayoutRepository::effectiveMaxVersions(-4, false) === 1);
check('freezeEntries (favorites): a new embedded favorite opens in a new tab', (Pro::freezeEntries([['id' => 'cfav0001', 'custom' => true, 'kind' => 'link', 'target' => 'embed', 'url' => 'https://x.example/']], [])[0]['target'] ?? '') === 'blank');

// Licence keys (Licence::verify()): fixed keys made by Developer Labs (tests/php/licence_keys.php –
// the plugin cannot make keys), 25 blocks of five characters, signed with Ed25519, bound to the licensee
$key  = MM_TEST_KEY_UMLAUT;
$name = MM_TEST_KEYS[$key][0];
// ^([2-9A-HJ-NP-Z]{5}-){24}[2-9A-HJ-NP-Z]{5}$ = 25 blocks of five characters of the alphabet (2–9,
// A–Z without I and O) joined by "-"
check('licence: a key has 25 blocks of five characters of the alphabet', preg_match('/^([2-9A-HJ-NP-Z]{5}-){24}[2-9A-HJ-NP-Z]{5}$/', $key) === 1
    && strlen(Licence::ALPHABET) === 32 && strpbrk(Licence::ALPHABET, '01IO') === false && Licence::VERSION === 6 && Licence::LENGTH === 125, $key);
$good = Licence::verify($key, $name, '2026-11-03');
check('… decoded: its last day, its serial and users, the key in its normal form, the licensee', $good === ['error' => '', 'until' => '2027-12-31', 'serial' => MM_TEST_KEYS[$key][2], 'reserve' => 0, 'users' => 25, 'key' => $key, 'name' => $name], json_encode($good));
$fixed_ok = true;
foreach (MM_TEST_KEYS as $fixed => [$fixed_name, $until, $serial, $users]) {
    $made     = Licence::verify($fixed, $fixed_name, '2026-01-01');
    $fixed_ok = $fixed_ok && $made === ['error' => '', 'until' => $until, 'serial' => $serial, 'reserve' => 0, 'users' => $users, 'key' => $fixed, 'name' => $fixed_name];
}
check('… every fixed key with its values (also the limits of the day, the users and the longest name)', $fixed_ok);
// The licensee: case, spaces at the ends and runs of spaces, tabs or line breaks do not matter (also
// in umlauts); invisible characters copied along are left out; another name is refused
check('… the licensee in another case and with extra spaces: valid, shown as entered without the extra spaces', Licence::verify($key, "  müller &\t SÖHNE\n gmbh ", '2026-11-03')['error'] === ''
    && Licence::verify($key, "  müller &\t SÖHNE\n gmbh ", '2026-11-03')['name'] === 'müller & SÖHNE gmbh'
    && Licence::verify($key, "M\u{00FC}ller\u{00A0}&\u{200B} S\u{00F6}hne GmbH", '2026-11-03')['error'] === '');
check('… another licensee: "licensee", nothing of the licence returned', Licence::verify($key, 'Mueller & Soehne GmbH', '2026-11-03') === ['error' => 'licensee', 'until' => '', 'serial' => 0, 'reserve' => 0, 'users' => 0, 'key' => '', 'name' => '']
    && Licence::verify($key, 'Müller & Söhne', '2026-11-03')['error'] === 'licensee' && Licence::verify(MM_TEST_KEY, 'Example Corp', '2026-11-03')['error'] === 'licensee');
check('… no licensee, only spaces, more than ' . Licence::MAX_NAME . ' characters or invalid UTF-8: "name"', Licence::verify($key, '', '2026-11-03')['error'] === 'name'
    && Licence::verify($key, " \n\t", '2026-11-03')['error'] === 'name' && Licence::verify($key, str_repeat('Ä', Licence::MAX_NAME + 1), '2026-11-03')['error'] === 'name'
    && Licence::verify($key, "M\xFCller", '2026-11-03')['error'] === 'name' && Licence::verify($key, str_repeat(' ', 2000) . $name, '2026-11-03')['error'] === 'name');
// (a made-up key of version 6: "F" = value 13 = bits 01101, so the first four bits are 0110 = 6)
$made_up = 'F' . str_repeat('A', Licence::LENGTH - 1);
check('… the name is checked after the key: a wrong key with a wrong name is "checksum"', Licence::verify($made_up, '', '2026-11-03')['error'] === 'checksum');
check('… signed and right checks but another version number (5, the later 7): "version"', Licence::verify(MM_TEST_KEY_V5, MM_TEST_NAME, '2026-11-03')['error'] === 'version'
    && Licence::verify(MM_TEST_KEY_V7, MM_TEST_NAME, '2026-11-03') === ['error' => 'version', 'until' => '', 'serial' => 0, 'reserve' => 0, 'users' => 0, 'key' => '', 'name' => '']);
check('… a real key of the earlier format 5 (25 characters): no longer valid, "format"', Licence::verify(MM_TEST_KEY_FORMAT5, MM_TEST_NAME, '2026-11-03')['error'] === 'format');
// The signature: a key built in the right format with right checks but signed with another key than
// the one of Developer Labs (as anybody could, the format being public) is refused
check('… a key signed with another signing key: "checksum"', Licence::verify(MM_TEST_KEY_FORGED, MM_TEST_NAME, '2026-11-03')['error'] === 'checksum');
check('… two keys of the same licence (another random serial): both valid, they differ', Licence::verify(array_keys(MM_TEST_KEYS)[9], MM_TEST_NAME, '2026-11-03')['error'] === ''
    && array_keys(MM_TEST_KEYS)[9] !== MM_TEST_KEY && MM_TEST_KEYS[array_keys(MM_TEST_KEYS)[9]][2] !== MM_TEST_KEYS[MM_TEST_KEY][2]);
// The reserve (7 bits for a later use): its value is not checked, only returned – a key made later
// with a reserve still unlocks; it is signed, so the name must still fit
$reserved = Licence::verify(MM_TEST_KEY_RESERVE, MM_TEST_NAME, '2026-11-03');
check('… a key with a reserve (127): valid, the reserve returned, bound to its licensee', $reserved === ['error' => '', 'until' => '2205-06-07', 'serial' => 776206035, 'reserve' => 127, 'users' => 0,
    'key' => MM_TEST_KEY_RESERVE, 'name' => MM_TEST_NAME] && Licence::verify(MM_TEST_KEY_RESERVE, 'Other Corp.', '2026-11-03')['error'] === 'licensee', json_encode($reserved));
// LicenceKey runs without GLPI and makes no keys (only Developer Labs can, on its website): it uses
// no other class, has no function make() and no secret key, and a PHP without any settings but the extension
// sodium (for the signature) checks a key with it
$key_source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/LicenceKey.php');
preg_match_all('/^use [^;]+;/m', $key_source, $key_uses);
$standalone = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d extension=sodium -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__, 2) . '/src/LicenceKey.php', true)
    . '; $r = GlpiPlugin\\Menumanager\\LicenceKey::verify(' . var_export($key, true) . ', ' . var_export(strtoupper($name), true) . ', "2026-11-04"); echo $r["users"] === 25 && $r["error"] === "" ? "ok" : "wrong";') . ' 2>/dev/null');
check(
    'LicenceKey: no dependencies, no way to make keys, the same result in a plain PHP',
    $key_uses[0] === [] && !str_contains($key_source, 'function make') && !str_contains($key_source, 'SECRET') && !method_exists(Licence::class, 'make') && !is_file(dirname(__DIR__, 2) . '/tools/licence.php')
    && str_ends_with(trim((string) $standalone), 'ok'),
    implode(' ', $key_uses[0]) . ' / ' . trim((string) $standalone),
);
check('… tolerant input: lower case, spaces, line breaks, missing and extra hyphens', Licence::verify(strtolower($key), $name, '2026-11-03')['error'] === ''
    && Licence::verify(str_replace('-', '', $key), $name, '2026-11-03')['error'] === '' && Licence::verify(' ' . chunk_split(str_replace('-', '', $key), 3, "\n -") . ' ', $name, '2026-11-03')['key'] === $key);
check('… expired the day after its last day, valid on it', Licence::verify($key, $name, '2028-01-01')['error'] === 'expired' && Licence::verify($key, $name, '2028-01-01')['until'] === '2027-12-31'
    && Licence::verify($key, $name, '2027-12-31')['error'] === '' && Licence::verify(MM_TEST_KEY_EXPIRED, MM_TEST_NAME, '2026-11-03')['error'] === 'expired');
// One character changed: the check against typing errors no longer fits (every position, the next character
// of the alphabet; in the first character, which holds the version, also "version")
$mistyped = 0;
$clean = str_replace('-', '', $key);
for ($i = 0; $i < Licence::LENGTH; $i++) {
    $other = $clean;
    $other[$i] = Licence::ALPHABET[(strpos(Licence::ALPHABET, $other[$i]) + 1) % 32];
    $mistyped += in_array(Licence::verify($other, $name, '2026-11-03')['error'], ['checksum', 'version'], true) ? 1 : 0;
}
check('… each character mistyped: refused ("checksum", in the first character also "version")', $mistyped === Licence::LENGTH, (string) $mistyped);
$mistyped_any = 0;
for ($i = 0; $i < Licence::LENGTH; $i++) {
    $other = $clean;
    $other[$i] = Licence::ALPHABET[(strpos(Licence::ALPHABET, $other[$i]) + 1) % 32];
    $mistyped_any += in_array(Licence::verify($other, $name, '2026-11-03')['error'], ['checksum', 'licensee', 'version'], true) ? 1 : 0;
}
check('… … never valid', $mistyped_any === Licence::LENGTH, (string) $mistyped_any);
check('… two characters swapped: refused', in_array(Licence::verify($clean[1] . $clean[0] . substr($clean, 2), $name, '2026-11-03')['error'], ['checksum', 'licensee', 'version'], true) || $clean[0] === $clean[1]);
check('… 0, 1, I or O in it: "chars" (not mapped to other characters)', Licence::verify('O' . substr($clean, 1), $name, '2026-11-03')['error'] === 'chars'
    && Licence::verify(substr($clean, 0, Licence::LENGTH - 1) . '1', $name, '2026-11-03')['error'] === 'chars');
check('… garbage, an empty key, one character too few or too many: "format"', Licence::verify('nonsense', $name, '2026-11-03')['error'] === 'format'
    && Licence::verify('', $name, '2026-11-03')['error'] === 'format' && Licence::verify(substr($clean, 1), $name, '2026-11-03')['error'] === 'format'
    && Licence::verify($clean . 'A', $name, '2026-11-03')['error'] === 'format' && Licence::verify(str_repeat(' ', 300) . $key, $name, '2026-11-03')['error'] === 'format' && Licence::verify(MM_TEST_KEY_FORMAT5, MM_TEST_NAME, '2026-11-03')['error'] === 'format');
check('… a made-up key: refused', Licence::verify($made_up, $name, '2026-11-03')['error'] === 'checksum'
    && Licence::verify(str_repeat('2', Licence::LENGTH), $name, '2026-11-03')['error'] === 'version');
check('… every reason has a message', Licence::ERRORS === ['format', 'chars', 'checksum', 'version', 'name', 'licensee', 'expired']
    && array_filter(Licence::ERRORS, static fn(string $error): bool => Licence::message($error) === '') === []);

check('short licence key: 20 characters of the alphabet, tolerant input, normal form "XXXXX-XXXXX-XXXXX-XXXXX"', Licence::isShort('K7Q2M-9XH4T-PB3WD-6NZRA')
    && Licence::isShort('k7q2m 9xh4tpb3wd6nzra') && Licence::formatShort('k7q2m9xh4tpb3wd6nzra') === 'K7Q2M-9XH4T-PB3WD-6NZRA'
    && !Licence::isShort('K7Q2M-9XH4T-PB3WD-6NZR') && !Licence::isShort('K7Q2M-9XH4T-PB3WD-6NZRO') && !Licence::isShort('MM-K7Q2M-9XH4T-PB3WD-6NZRA')
    && !Licence::isShort(MM_TEST_KEY) && Licence::formatShort('nonsense') === '');

section('Taking over a bought licence (LicenceReturn)');
check('upgradeUrl: licensee, key and users only in the fragment "#upgrade?", encoded (spaces as %20), a fragment before replaced', LicenceReturn::upgradeUrl('https://x.example/p/?users=3#old', 'Müller & Söhne', 'AB-CD', 7)
    === 'https://x.example/p/?users=3#upgrade?name=M%C3%BCller%20%26%20S%C3%B6hne&key=AB-CD&users=7');
check('… "renewal": "#renewal?" with the same values; another kind counts as "upgrade"', LicenceReturn::upgradeUrl('https://x.example/p/', 'A B', 'K', 2, 'renewal') === 'https://x.example/p/#renewal?name=A%20B&key=K&users=2'
    && str_contains(LicenceReturn::upgradeUrl('https://x.example/p/', 'A', 'K', 2, '<x>'), '#upgrade?'));
$token = LicenceReturn::newToken();
check('tokens: 32 hexadecimal characters, random, recognised; other forms not', LicenceReturn::isToken($token) && $token !== LicenceReturn::newToken()
    && !LicenceReturn::isToken(strtoupper(str_repeat('a', 32))) && !LicenceReturn::isToken(str_repeat('a', 31)) && !LicenceReturn::isToken(str_repeat('a', 33))
    && !LicenceReturn::isToken(str_repeat('a', 32) . "\n") && !LicenceReturn::isToken(str_repeat('g', 32)) && !LicenceReturn::isToken(null) && !LicenceReturn::isToken(['x']));
check('origins: http and https with host and port, in lower case', LicenceReturn::origin('https://GLPI.Example.com') === 'https://glpi.example.com'
    && LicenceReturn::origin('http://10.10.0.5:8098') === 'http://10.10.0.5:8098' && LicenceReturn::origin('http://[::1]:8080') === 'http://[::1]:8080');
check('… no other scheme, user, path, query, fragment, line break, port 0 or above 65535', array_filter([
    'ftp://glpi.example.com', 'javascript:alert(1)', 'https://user:pass@glpi.example.com', 'https://glpi.example.com/glpi', 'https://glpi.example.com?x=1',
    'https://glpi.example.com#x', "https://glpi.example.com\n", 'https://glpi.example.com:0', 'https://glpi.example.com:65536', 'null', '', 'https://', 'https://exa mple.com',
    'https://' . str_repeat('a', 300) . '.com',
], static fn(string $origin): bool => LicenceReturn::origin($origin) !== '') === []);
check(
    'the address of this GLPI: the origin of the browser, else the one of the request, with GLPI\'s path',
    LicenceReturn::returnAddress('https://glpi.example.com', 'http://internal:8080', '/glpi') === 'https://glpi.example.com/glpi'
    && LicenceReturn::returnAddress('null', 'http://internal:8080', '') === 'http://internal:8080'
    && LicenceReturn::returnAddress('', 'https://glpi.example.com', '/glpi/') === 'https://glpi.example.com/glpi',
);
check('… none without an origin, with a path of other characters or too long', LicenceReturn::returnAddress('x', 'y', '/glpi') === ''
    && LicenceReturn::returnAddress('https://glpi.example.com', '', '/glpi?x=1') === '' && LicenceReturn::returnAddress('https://glpi.example.com', '', '/gl pi') === ''
    && LicenceReturn::returnAddress('https://glpi.example.com', '', '/' . str_repeat('a', LicenceReturn::MAX_RETURN)) === '');
$buy = LicenceReturn::buyUrl('https://developer-labs.com/de/glpi-entwicklung/?version=1.0.0', 'https://glpi.example.com/glpi', $token);
parse_str((string) parse_url($buy, PHP_URL_QUERY), $buy_query);
check('the address of "See all Pro functions": version, return and token added', str_starts_with($buy, 'https://developer-labs.com/de/glpi-entwicklung/?version=1.0.0&')
    && $buy_query === ['version' => '1.0.0', 'return' => 'https://glpi.example.com/glpi', 'token' => $token], $buy);
check('… the plain address without a return address or a token', LicenceReturn::buyUrl('https://x.example/?version=1', '', $token) === 'https://x.example/?version=1'
    && LicenceReturn::buyUrl('https://x.example/?version=1', 'https://glpi.example.com', 'abc') === 'https://x.example/?version=1'
    && str_starts_with(LicenceReturn::buyUrl('https://x.example/', 'https://glpi.example.com', $token), 'https://x.example/?return='));
$now = 1_800_000_000;
$day = 86400;
$stored = json_encode([
    ['token' => str_repeat('a', 32), 'created' => $now - 5 * $day, 'users_id' => 2, 'used' => 0],
    ['token' => str_repeat('b', 32), 'created' => $now - 31 * $day, 'users_id' => 2, 'used' => 0],
    ['token' => str_repeat('c', 32), 'created' => $now - $day, 'users_id' => 3, 'used' => $now - 10],
    ['token' => str_repeat('d', 32), 'created' => $now - 61 * $day, 'users_id' => 2, 'used' => 0],
    ['token' => 'broken', 'created' => $now, 'users_id' => 2, 'used' => 0],
    ['token' => str_repeat('e', 32)],
    'not an entry',
]);
$tokens = LicenceReturn::clean($stored, $now);
check('stored tokens: broken entries and ones older than twice the valid days left out', array_column($tokens, 'token') === [str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32)]
    && LicenceReturn::clean('{broken', $now) === [] && LicenceReturn::clean(null, $now) === [] && LicenceReturn::clean(42, $now) === [], json_encode($tokens));
$many = array_map(static fn(int $i): array => ['token' => str_pad(dechex($i), 32, '0', STR_PAD_LEFT), 'created' => $now - $i, 'users_id' => 1, 'used' => 0], range(1, LicenceReturn::MAX_TOKENS + 5));
check('… at most ' . LicenceReturn::MAX_TOKENS . ', the newest ones (last in the list)', count(LicenceReturn::clean($many, $now)) === LicenceReturn::MAX_TOKENS
    && LicenceReturn::clean($many, $now)[0]['token'] === $many[5]['token']);
check('a token: valid, used, expired after ' . LicenceReturn::VALID_DAYS . ' days, unknown', LicenceReturn::state($tokens, str_repeat('a', 32), $now) === ''
    && LicenceReturn::state($tokens, str_repeat('c', 32), $now) === 'used' && LicenceReturn::state($tokens, str_repeat('b', 32), $now) === 'outdated'
    && LicenceReturn::state($tokens, str_repeat('f', 32), $now) === 'unknown' && LicenceReturn::state($tokens, '', $now) === 'unknown'
    && LicenceReturn::state($tokens, str_repeat('A', 32), $now) === 'unknown' && LicenceReturn::state([], str_repeat('a', 32), $now) === 'unknown');
check('… the last valid moment', LicenceReturn::state([['token' => $token, 'created' => $now - 30 * $day, 'users_id' => 1, 'used' => 0]], $token, $now) === ''
    && LicenceReturn::state([['token' => $token, 'created' => $now - 30 * $day - 1, 'users_id' => 1, 'used' => 0]], $token, $now) === 'outdated');
$values = LicenceReturn::fromQuery(['token' => " $token\n", 'name' => "Example\tCorp.\x00", 'key' => [MM_TEST_KEY], 'other' => 'x']);
check('values brought back: as text, control characters as spaces, lists as nothing', $values === ['token' => $token, 'name' => 'Example Corp.', 'key' => '', 'short' => '']
    && LicenceReturn::fromQuery([]) === ['token' => '', 'name' => '', 'key' => '', 'short' => ''], json_encode($values));
check('… a short licence key sent along: kept in its normal form, anything else not', LicenceReturn::fromQuery(['short' => 'k7q2m 9xh4t pb3wd 6nzra'])['short'] === 'K7Q2M-9XH4T-PB3WD-6NZRA'
    && LicenceReturn::fromQuery(['short' => 'nonsense'])['short'] === '');
check('… invalid UTF-8 replaced, cut to the longest input', mb_check_encoding(LicenceReturn::fromQuery(['name' => "M\xFCller"])['name'], 'UTF-8')
    && mb_strlen(LicenceReturn::fromQuery(['name' => str_repeat('ä', 5000)])['name']) === LicenceKey::MAX_NAME_INPUT
    && strlen(LicenceReturn::fromQuery(['key' => str_repeat('A', 5000)])['key']) === LicenceKey::MAX_INPUT);
check('… from the session: only complete values', LicenceReturn::fromSession(['token' => $token, 'name' => 'x', 'key' => 'y']) === ['token' => $token, 'name' => 'x', 'key' => 'y', 'short' => '']
    && LicenceReturn::fromSession(['token' => $token]) === null && LicenceReturn::fromSession('x') === null && LicenceReturn::fromSession(null) === null);
$valid_values = ['token' => str_repeat('a', 32), 'name' => MM_TEST_NAME, 'key' => MM_TEST_KEY];
check('what stops taking over: the right first, then the token, then key and licensee', LicenceReturn::problem($valid_values, $tokens, true, '2026-11-04', $now) === ''
    && LicenceReturn::problem($valid_values, $tokens, false, '2026-11-04', $now) === 'right'
    && LicenceReturn::problem(['token' => str_repeat('c', 32)] + $valid_values, $tokens, true, '2026-11-04', $now) === 'used'
    && LicenceReturn::problem(['token' => str_repeat('b', 32)] + $valid_values, $tokens, true, '2026-11-04', $now) === 'outdated'
    && LicenceReturn::problem(['token' => str_repeat('f', 32)] + $valid_values, $tokens, true, '2026-11-04', $now) === 'unknown'
    && LicenceReturn::problem(['name' => 'Other Corp.'] + $valid_values, $tokens, true, '2026-11-04', $now) === 'licensee'
    && LicenceReturn::problem(['key' => 'garbage'] + $valid_values, $tokens, true, '2026-11-04', $now) === 'format'
    && LicenceReturn::problem(['key' => MM_TEST_KEY_EXPIRED] + $valid_values, $tokens, true, '2026-11-04', $now) === 'expired');
check('… every reason has a message, the own ones without a full stop, the one of an expired key from Licence', LicenceReturn::message('expired') === Licence::message('expired') && array_filter(['right', 'unknown', 'used', 'outdated', 'missing', ...Licence::ERRORS], static fn(string $problem): bool => LicenceReturn::message($problem) === '') === []
    && array_filter(['right', 'unknown', 'used', 'outdated', 'missing'], static fn(string $problem): bool => str_ends_with(LicenceReturn::message($problem), '.')) === []);


section('Why an entry is not shown (Layout::hiddenReasons())');
$reason_codes = static fn(array $reasons): array => array_column($reasons, 'code');
check('visible node: no reason', Layout::hiddenReasons(['profiles' => [4]], 4, Audience::today()) === [] && Layout::isVisibleFor(['profiles' => [4]], 4, Audience::today()));
check('other profile: "profiles" with the profiles of the node', Layout::hiddenReasons(['profiles' => [4, 7]], 5) === [['code' => 'profiles', 'value' => [4, 7]]]);
$strict = new Audience([1], [0], '2027-06-15', 'jdoe', static fn(string $right, int $bit): bool => false);
$all_limits = ['profiles' => [9], 'groups' => [2], 'entities' => [5], 'users' => ['other'], 'not_users' => ['jdoe'], 'right' => 'change:4', 'from' => '2027-07-01', 'until' => '2027-06-01'];
check(
    'every limit that is not met, in order',
    $reason_codes(Layout::hiddenReasons($all_limits, 1, $strict)) === ['profiles', 'groups', 'entities', 'users', 'not_users', 'right', 'from', 'until'],
    implode(',', $reason_codes(Layout::hiddenReasons($all_limits, 1, $strict))),
);
check('… only the first one without $all (isVisibleFor())', $reason_codes(Layout::hiddenReasons($all_limits, 1, $strict, false)) === ['profiles'] && !Layout::isVisibleFor($all_limits, 1, $strict));
check('… the first day and the last day count as visible', Layout::isVisibleFor(['from' => '2027-06-15', 'until' => '2027-06-15'], null, $strict));
check('… unknown parts of the audience are not checked', Layout::hiddenReasons(['groups' => [2], 'entities' => [5], 'users' => ['x'], 'right' => 'change:4'], null, Audience::today()) === []);

section('Who sees it? (Explain)');
$explain_layout = Layout::sanitize(['sectors' => [
    ['id' => 'assets', 'entries' => [
        ['sector' => 'assets', 'key' => 'computer'],
        ['sector' => 'assets', 'key' => 'monitor', 'hidden' => true],
        ['sector' => 'assets', 'key' => 'printer'],   // not in GLPI's menu of the profile
        ['custom' => true, 'id' => 'cform0001', 'label' => 'Order', 'url' => '/Form/Render/3'],
        ['custom' => true, 'id' => 'cpage0001', 'label' => 'Tickets', 'url' => '/front/ticket.php'],
        ['custom' => true, 'id' => 'cline0001', 'kind' => 'separator'],
    ]],
    ['id' => 'cteam0001', 'custom' => true, 'label' => 'Team', 'profiles' => [7], 'groups' => [3], 'entries' => [
        ['custom' => true, 'id' => 'cwiki0001', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'until' => '2020-01-01'],
    ]],
    ['id' => 'cempty001', 'custom' => true, 'label' => 'Empty', 'entries' => []],
    ['id' => 'tools', 'entries' => []],
], 'footer' => ['entries' => [['kind' => 'section', 'custom' => true, 'id' => 'cfsec0001', 'key' => 'tools']]]]);
$explain_audience = new Audience([1], [0], '2027-01-01', 'jdoe', static fn(string $right, int $bit): bool => true);
$explain = static fn(?array $layout, string $id, int $profile = 4, ?callable $can_open = null, ?callable $page = null): array => Explain::check(
    $layout,
    native_menu(),
    $id,
    $profile,
    $explain_audience,
    $can_open ?? static fn(string $url): bool => true,
    'en_GB',
    $page,
);
$answer = $explain($explain_layout, 'assets/computer');
check('entry of GLPI shown: visible, no reason', $answer['found'] && $answer['visible'] && $answer['reasons'] === [] && $answer['name'] === 'Computers' && $answer['section'] === 'Assets', json_encode($answer) ?: '');
check('hidden entry: "hidden"', !$explain($explain_layout, 'assets/monitor')['visible'] && $reason_codes($explain($explain_layout, 'assets/monitor')['reasons']) === ['hidden']);
check('entry GLPI does not show to the profile: "not_in_glpi"', $reason_codes($explain($explain_layout, 'assets/printer')['reasons']) === ['not_in_glpi'] && !$explain($explain_layout, 'assets/printer')['visible']);
$answer = $explain($explain_layout, 'cwiki0001');
check(
    'own link in a section for another profile and group, period over: all reasons, the section ones marked',
    !$answer['visible'] && $reason_codes($answer['reasons']) === ['profiles', 'groups', 'until'] && $answer['reasons'][0]['scope'] === 'section' && $answer['reasons'][2]['scope'] === '',
    json_encode($answer['reasons']) ?: '',
);
$answer = $explain($explain_layout, 'cform0001', 4, static fn(string $url): bool => $url !== '/Form/Render/3');
check('target the user may not open: "target" with its address', !$answer['visible'] && $answer['reasons'] === [['code' => 'target', 'scope' => '', 'value' => '/Form/Render/3']]);
$answer = $explain($explain_layout, 'cpage0001', 4, null, static fn(string $url): bool => false);
check('page of GLPI whose objects the user may not see: shown, with a note', $answer['visible'] && $reason_codes($answer['notes']) === ['page_right']);
check('separator: shown, with a note', $explain($explain_layout, 'cline0001')['visible'] && $reason_codes($explain($explain_layout, 'cline0001')['notes']) === ['separator']);
$answer = $explain($explain_layout, 'cempty001');
check('own section without entries: "section_empty"', $answer['kind'] === 'section' && !$answer['visible'] && $reason_codes($answer['reasons']) === ['section_empty']);
$answer = $explain($explain_layout, 'tools');
check('section shown in the footer: visible, with the note "elsewhere"', $answer['visible'] && ($answer['notes'][0]['code'] ?? '') === 'elsewhere' && ($answer['notes'][0]['value'] ?? []) === ['footer'], json_encode($answer) ?: '');
check('not in the layout: "not_in_layout"', !$explain($explain_layout, 'cnothere01')['found'] && $reason_codes($explain($explain_layout, 'cnothere01')['reasons']) === ['not_in_layout']);
check('without a layout: GLPI\'s menu', $explain(null, 'helpdesk/ticket')['visible'] && $reason_codes($explain(null, 'cwiki0001')['reasons']) === ['not_in_layout']);
$answer = $explain($explain_layout, 'cwiki0001', 7);
check('… the profile and group fit: only the period is left', $reason_codes($answer['reasons']) === ['groups', 'until'] || $reason_codes($answer['reasons']) === ['until'], json_encode($answer['reasons']) ?: '');

section('Clean up (Cleanup)');
$cleanup_layout = Layout::complete(Layout::sanitize(['sectors' => [
    ['id' => 'helpdesk', 'entries' => [
        ['sector' => 'helpdesk', 'key' => 'ticket'],
        ['sector' => 'helpdesk', 'key' => 'problem', 'hidden' => true],
        ['custom' => true, 'id' => 'cdupl0001', 'label' => 'Tickets again', 'url' => '/front/ticket.php/'],
        ['custom' => true, 'id' => 'cold00001', 'label' => 'Old', 'url' => 'https://old.example.com', 'until' => '2020-12-31', 'groups' => [1, 99]],
        ['custom' => true, 'id' => 'cuser0001', 'label' => 'Ghost', 'url' => 'https://x.example.com', 'users' => ['ghost']],
        ['custom' => true, 'id' => 'csrch0001', 'label' => 'Search', 'url' => '/front/savedsearch.php?action=load&id=77'],
        ['custom' => true, 'id' => 'cbad00001', 'label' => 'Bad', 'url' => '/front/nothing.php'],
    ]],
    ['id' => 'cempty001', 'custom' => true, 'label' => 'Empty', 'entries' => [['custom' => true, 'id' => 'cline0001', 'kind' => 'separator']]],
]]), native_menu());
$known = ['today' => '2027-01-01', 'groups' => [1], 'entities' => [0], 'profiles' => [4], 'missing_logins' => ['ghost'],
    'missing_targets' => ['/front/savedsearch.php?action=load&id=77'], 'bad_pages' => ['/front/nothing.php'], 'clicks' => ['helpdesk/ticket' => 3]];
$problems = Cleanup::find($cleanup_layout, $known);
$of_kind = static fn(string $kind): array => array_values(array_filter($problems, static fn(array $problem): bool => $problem['kind'] === $kind));
check('sorted by kind', array_values(array_unique(array_column($problems, 'kind'))) === ['unused', 'expired', 'unknown_limit', 'missing_target', 'bad_url', 'duplicate', 'empty_section'], implode(',', array_column($problems, 'kind')));
check('unused: never clicked, not hidden ones, not the clicked one', !in_array('helpdesk/ticket', array_column($of_kind('unused'), 'id'), true) && !in_array('helpdesk/problem', array_column($of_kind('unused'), 'id'), true)
    && in_array('cold00001', array_column($of_kind('unused'), 'id'), true));
check('… none while the clicks are not counted', array_filter(Cleanup::find($cleanup_layout, ['clicks' => null] + $known), static fn(array $problem): bool => $problem['kind'] === 'unused') === []);
check('expired: with its last day and its list', $of_kind('expired') === [['kind' => 'expired', 'id' => 'cold00001', 'list' => 'helpdesk', 'detail' => ['until' => '2020-12-31']]]);
$unknown = $of_kind('unknown_limit');
check('unknown groups: only the missing ones, "all" false', ($unknown[0]['detail'] ?? []) === ['key' => 'groups', 'values' => [99], 'all' => false], json_encode($unknown) ?: '');
check('unknown users: "all" true (the limit would end)', ($unknown[1]['detail'] ?? []) === ['key' => 'users', 'values' => ['ghost'], 'all' => true]);
check('missing target and page of GLPI that does not exist', array_column($of_kind('missing_target'), 'id') === ['csrch0001'] && array_column($of_kind('bad_url'), 'id') === ['cbad00001']);
check('duplicate: GLPI\'s own page and an own link to it (a "/" at the end does not count)', ($of_kind('duplicate')[0]['detail']['ids'] ?? []) === ['helpdesk/ticket', 'cdupl0001']);
check('empty own section (only a separator)', array_column($of_kind('empty_section'), 'id') === ['cempty001']);
check('limits of own menus are not checked without known ids', array_filter(Cleanup::find($cleanup_layout, ['today' => '2027-01-01']), static fn(array $problem): bool => $problem['kind'] === 'unknown_limit') === []);
check('nothing to report in an empty layout', Cleanup::find(['sectors' => []], $known) === []);
check('broken input is ignored', Cleanup::find(['sectors' => 'x', 'usermenu' => [1, null], 'footer' => 5], $known) === []);
$root = sys_get_temp_dir() . '/mm-cleanup-' . getmypid();
@mkdir($root . '/front', 0o777, true);
touch($root . '/front/real.php');
$active = static fn(string $plugin): bool => $plugin === 'menumanager';
$is_type = static fn(string $name): bool => $name === 'slm';
check('page: a file of GLPI exists', !Cleanup::isBadPage('/front/real.php?x=1', $root, $active, $is_type));
check('page: a type of GLPI without a file (GLPI 11: generic list) exists', !Cleanup::isBadPage('/front/slm.php', $root, $active, $is_type) && !Cleanup::isBadPage('/front/slm.form.php', $root, $active, $is_type));
check('page: neither: does not exist', Cleanup::isBadPage('/front/nothing.php', $root, $active, $is_type) && Cleanup::isBadPage('/ajax/nothing.php', $root, $active, $is_type));
check('page of a plugin: only whether it is active', !Cleanup::isBadPage('/plugins/menumanager/config', $root, $active, $is_type) && Cleanup::isBadPage('/plugins/gone/front/x.php', $root, $active, $is_type));
check('other addresses are not checked', !Cleanup::isBadPage('https://example.com/front/x.php', $root, $active, $is_type) && !Cleanup::isBadPage('/Form/Render/3', $root, $active, $is_type) && !Cleanup::isBadPage('//evil/front/x.php', $root, $active, $is_type));
@unlink($root . '/front/real.php');
@rmdir($root . '/front');
@rmdir($root);
check('page compared without "/" at its end and page options', Cleanup::normalizedPage('/front/ticket.php/') === '/front/ticket.php' && Cleanup::normalizedPage('/front/ticket.php?mm_view=collapse') === '/front/ticket.php'
    && Cleanup::normalizedPage('/') === '/' && Cleanup::normalizedPage('mailto:a@b.c') === '');

section('What a version changed (Changes)');
$before = Layout::sanitize(['sectors' => [
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer'], ['sector' => 'assets', 'key' => 'monitor'], ['custom' => true, 'id' => 'cwiki0001', 'label' => 'Wiki', 'url' => 'https://wiki']]],
    ['id' => 'helpdesk', 'entries' => [['sector' => 'helpdesk', 'key' => 'ticket']]],
]]);
check('first version: "first"', Changes::summary(null, $before) === ['first' => 1] && Changes::text(['first' => 1]) !== '');
check('nothing changed: "none"', Changes::summary($before, $before) === ['none' => 1]);
$after = $before;
$after['sectors'][0]['entries'][0]['label'] = 'PCs';                      // renamed
$after['sectors'][0]['entries'][1]['hidden'] = true;                      // hidden
$after['sectors'][0]['entries'][2]['icon'] = 'ti ti-book';                // otherwise changed
$after['sectors'][1]['entries'][] = Layout::sanitizeEntry(['custom' => true, 'id' => 'cnew00001', 'label' => 'New', 'url' => '/front/x.php']) ?? [];  // added
$after['sectors'] = array_reverse($after['sectors']);                     // order of the sections
$after['appearance'] = Appearance::sanitize(['bg' => '#112233']);
$summary = Changes::summary($before, $after);
check('counted by kind', $summary === ['added' => 1, 'order' => 1, 'renamed' => 1, 'hidden' => 1, 'changed' => 1, 'appearance' => 1], json_encode($summary) ?: '');
$moved = $before;
$moved['sectors'][1]['entries'][] = $moved['sectors'][0]['entries'][0];
array_shift($moved['sectors'][0]['entries']);
array_pop($moved['sectors'][0]['entries']);                               // own link removed
$summary = Changes::summary($before, $moved);
check('moved and removed (own ones only)', ($summary['moved'] ?? 0) === 1 && ($summary['removed'] ?? 0) === 1, json_encode($summary) ?: '');
$gone_glpi = $before;
array_pop($gone_glpi['sectors'][1]['entries']);
check('entries of GLPI that come and go are no change of the user', !isset(Changes::summary($before, $gone_glpi)['removed']) && !isset(Changes::summary($gone_glpi, $before)['added']));
check('text: the kinds with their numbers', str_contains(Changes::text(['renamed' => 3, 'hidden' => 2]), '3') && str_contains(Changes::text(['renamed' => 3, 'hidden' => 2]), '2'));
check('text: none stored (older versions): empty', Changes::text([]) === '');
check('sanitize: only known kinds with positive numbers', Changes::sanitize(['renamed' => 2, 'evil' => 5, 'hidden' => -1, 'shown' => '3', 'added' => 99999]) === ['renamed' => 2, 'added' => 9999] && Changes::sanitize('x') === []);

section('Templates');
check('templates of the standard interface', array_column(Templates::choices('central'), 'key') === ['service_desk', 'asset_management', 'tickets_only', 'administration']);
check('… of the simplified interface', array_column(Templates::choices('helpdesk'), 'key') === ['self_service']);
check('names and descriptions', array_filter(array_merge(Templates::choices('central'), Templates::choices('helpdesk')), static fn(array $choice): bool => $choice['name'] === '' || $choice['description'] === '') === []);
check('unknown template or other interface: none', Templates::build('nonsense', 'central', native_menu()) === null && Templates::build('self_service', 'central', native_menu()) === null);
foreach (['central' => native_menu(), 'helpdesk' => native_help_menu()] as $template_interface => $template_native) {
    foreach (Templates::choices($template_interface) as $choice) {
        $built = Templates::build($choice['key'], $template_interface, $template_native) ?? ['sectors' => []];
        $ids = [];
        $unknown_keys = 0;
        foreach ($built['sectors'] as $built_sector) {
            $ids[] = $built_sector['id'];
            foreach ($built_sector['entries'] as $built_entry) {
                $ids[] = $built_entry['id'];
                $unknown_keys += ($built_entry['available'] ?? true) === false || ($built_entry['isnew'] ?? false) ? 1 : 0;
            }
            $unknown_keys += ($built_sector['available'] ?? true) === false || ($built_sector['isnew'] ?? false) ? 1 : 0;
        }
        // Every entry of GLPI's menu is in it once, nothing unknown, the layout is valid as it is
        $native_ids = [];
        foreach ($template_native as $native_key => $native_sector) {
            foreach (array_keys(Layout::pageEntries(is_array($native_sector) ? $native_sector : [])) as $native_entry) {
                $native_ids[] = Layout::entryId((string) $native_key, (string) $native_entry);
            }
        }
        check('"' . $choice['key'] . '": every entry of GLPI once, no unknown key, ids unique, valid', $built['sectors'] !== [] && count($ids) === count(array_unique($ids)) && $unknown_keys === 0
            && array_diff($native_ids, $ids) === [] && Layout::sanitize($built)['sectors'] !== [], implode(',', $ids));
    }
}
$desk = Templates::build('service_desk', 'central', native_menu()) ?? ['sectors' => []];
$visible = array_values(array_map(static fn(array $sector): string => $sector['id'], array_filter($desk['sectors'], static fn(array $sector): bool => !$sector['hidden'])));
check('service desk: its sections first, the rest hidden; an own section without entries here left out', $visible === ['helpdesk', 'tools', 'assets'] && !in_array('ctplmywork', array_column($desk['sectors'], 'id'), true), implode(',', $visible));
$tools = array_values(array_filter($desk['sectors'], static fn(array $sector): bool => $sector['id'] === 'tools'))[0] ?? ['entries' => []];
check('… entries it does not name hidden in a section it shows', array_map(static fn(array $entry): string => $entry['id'] . ($entry['hidden'] ? '-' : '+'), $tools['entries']) === ['tools/knowbaseitem+', 'tools/project-']);
$admin = Templates::build('administration', 'central', native_menu()) ?? ['sectors' => []];
check('administration: nothing hidden ("rest" shown)', array_filter($admin['sectors'], static fn(array $sector): bool => $sector['hidden']) === [] && ($admin['sectors'][0]['id'] ?? '') === 'config');

finish();
