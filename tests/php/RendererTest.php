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

// MenuRenderer: the menu array GLPI renders, built from a layout and GLPI's menu. Needs no
// database.

use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\Footer;
use GlpiPlugin\Menumanager\Header;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\MenuRenderer;
use GlpiPlugin\Menumanager\Stats;

require __DIR__ . '/unit.php';

/**
 * Renders a raw layout (sanitized and completed as the plugin does) for the given current page.
 *
 * @param array<mixed>      $raw
 * @param array<mixed>|null $native
 *
 * @return array<mixed>
 */
function render_menu(array $raw, ?string $sector = null, ?string $item = null, ?array $native = null, string $language = 'de_DE'): array
{
    $native ??= native_menu();
    $current = $sector !== null ? ['sector' => $sector, 'item' => (string) $item] : null;

    return MenuRenderer::render(Layout::complete(Layout::sanitize($raw), $native), $native, $language, $current);
}

/**
 * Keys of the entries of a section that GLPI shows as links (those with a page).
 *
 * @param array<mixed> $menu
 */
function shown(array $menu, string $sector): string
{
    return keys(Layout::pageEntries($menu[$sector] ?? []));
}

section('Without changes');
$menu = render_menu(['sectors' => []]);
check('an empty layout gives the menu of GLPI', $menu == native_menu());
check('same order of sections', keys($menu) === keys(native_menu()));
$menu = render_menu(['sectors' => []], null, null, native_help_menu());
check('simplified interface unchanged', $menu == native_help_menu());

section('Rename and icons');
$menu = render_menu(['sectors' => [
    ['id' => 'assets', 'label' => 'Inventar', 'labels' => ['en_GB' => 'Inventory'], 'icon' => 'ti ti-box', 'entries' => [
        ['sector' => 'assets', 'key' => 'computer', 'label' => 'Rechner', 'icon' => 'ti ti-cpu'],
    ]],
]]);
check('section renamed', $menu['assets']['title'] === 'Inventar');
check('section icon replaced', $menu['assets']['icon'] === 'ti ti-box');
check('entry renamed, other data kept', $menu['assets']['content']['computer']['title'] === 'Rechner' && $menu['assets']['content']['computer']['links']['add'] === '/front/computer.form.php');
check('entry icon replaced', $menu['assets']['content']['computer']['icon'] === 'ti ti-cpu');
check('dashboard link of the section kept', ($menu['assets']['default_dashboard'] ?? '') === '/front/dashboard_assets.php');
$menu = render_menu(['sectors' => [['id' => 'assets', 'label' => 'Inventar', 'labels' => ['en_GB' => 'Inventory']]]], null, null, null, 'en_GB');
check('name for the language of the user', $menu['assets']['title'] === 'Inventory');

section('Order');
$menu = render_menu(['sectors' => [
    ['id' => 'tools', 'entries' => [['sector' => 'tools', 'key' => 'knowbaseitem'], ['sector' => 'tools', 'key' => 'project']]],
    ['id' => 'helpdesk'],
]]);
check('sections in the order of the layout, others after', keys($menu) === 'tools,helpdesk,assets,config,preference', keys($menu));
check('entries in the order of the layout', shown($menu, 'tools') === 'knowbaseitem,project');
check('entry without link stays in its section', isset($menu['tools']['content']['reminder']) && !isset($menu['tools']['content']['reminder']['page']));

section('Hide');
$layout = ['sectors' => [
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'monitor', 'hidden' => true]]],
    ['id' => 'tools', 'hidden' => true],
]];
$menu = render_menu($layout, 'helpdesk', 'ticket');
check('hidden entry left out', shown($menu, 'assets') === 'computer,allassets', shown($menu, 'assets'));
check('hidden section left out', !isset($menu['tools']));
$menu = render_menu($layout, 'assets', 'monitor');
check('hidden entry of the current page kept (breadcrumbs, buttons)', isset($menu['assets']['content']['monitor']['links']['add']));
check('… and hidden with CSS', str_contains($menu['assets']['content']['monitor']['icon'], MenuRenderer::HIDDEN_CLASS));
check('… other entries not marked', !str_contains($menu['assets']['content']['computer']['icon'], MenuRenderer::HIDDEN_CLASS));
$menu = render_menu($layout, 'tools', 'project');
check('hidden section of the current page kept', isset($menu['tools']['content']['project']));
check('… and hidden with CSS', str_contains($menu['tools']['icon'], MenuRenderer::HIDDEN_CLASS));
$menu = render_menu(['sectors' => [['id' => 'helpdesk', 'entries' => [
    ['sector' => 'helpdesk', 'key' => 'ticket', 'hidden' => true],
    ['sector' => 'helpdesk', 'key' => 'problem', 'hidden' => true],
]]]]);
check('section with only hidden entries left out', !isset($menu['helpdesk']));
$menu = render_menu(['sectors' => [['id' => 'tickets', 'hidden' => true]]], null, null, native_help_menu());
check('single-link section can be hidden', keys($menu) === 'home,faq');

section('Move');
$layout = ['sectors' => [
    ['id' => 'helpdesk', 'label' => 'Support', 'entries' => [
        ['sector' => 'helpdesk', 'key' => 'ticket'],
        ['sector' => 'tools', 'key' => 'knowbaseitem'],
        ['sector' => 'helpdesk', 'key' => 'problem'],
    ]],
]];
$menu = render_menu($layout, 'assets', 'computer');
check('moved entry in its new section', shown($menu, 'helpdesk') === 'ticket,knowbaseitem,problem');
check('… and no longer in the old one', shown($menu, 'tools') === 'project');
$menu = render_menu($layout, 'tools', 'knowbaseitem');
check('current page moved: GLPI finds the entry under the old key', ($menu['tools']['content']['knowbaseitem']['page'] ?? '') === '/front/knowbaseitem.php');
check('… which now holds the new section (highlighted, breadcrumbs)', $menu['tools']['title'] === 'Support');
check('… the old section got the other key', $menu['helpdesk']['title'] === 'Tools');
check('… order on screen unchanged', array_column($menu, 'title') === ['Support', 'Assets', 'Tools', 'Setup', 'My settings'], implode(',', array_column($menu, 'title')));

$menu = render_menu(['sectors' => [
    ['id' => 'helpdesk', 'entries' => [['sector' => 'tools', 'key' => 'project'], ['sector' => 'tools', 'key' => 'knowbaseitem']]],
]], 'tools', 'project');
check('old section emptied: left out, its key goes to the new section', !in_array('Tools', array_column($menu, 'title'), true) && $menu['tools']['title'] === 'Assistance');
check('… which holds the entry', isset($menu['tools']['content']['project']) && !isset($menu['helpdesk']));
check('… and the entry without link of the old section is gone with it', !isset($menu['tools']['content']['reminder']));
$menu = render_menu(['sectors' => [
    ['id' => 'helpdesk', 'entries' => [['sector' => 'tools', 'key' => 'project'], ['sector' => 'tools', 'key' => 'knowbaseitem']]],
]], 'tools', 'reminder');
check('page of an entry without link in an emptied section: section kept for its buttons', isset($menu['tools']['content']['reminder']['links']['add']));
check('… but hidden', str_contains($menu['tools']['icon'], MenuRenderer::HIDDEN_CLASS) && $menu['tools']['title'] === 'Tools');

$native = native_menu();
$native['tools']['content']['ticket'] = ['title' => 'Ticket templates', 'page' => '/front/tickettemplate.php', 'icon' => 'ti ti-x'];
$menu = render_menu(['sectors' => [['id' => 'helpdesk', 'entries' => [['sector' => 'tools', 'key' => 'ticket'], ['sector' => 'helpdesk', 'key' => 'ticket']]]]], null, null, $native);
check('same key from two sections in one section: both kept', isset($menu['helpdesk']['content']['ticket'], $menu['helpdesk']['content']['helpdesk-ticket']), shown($menu, 'helpdesk'));

section('Own sections and links');
$menu = render_menu(['sectors' => [
    ['id' => 'cown0001', 'custom' => true, 'label' => 'Intern', 'entries' => [
        ['custom' => true, 'id' => 'clink0001', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'newtab' => true],
        ['custom' => true, 'id' => 'clink0002', 'label' => 'Offene Tickets', 'url' => '/front/ticket.php?is_deleted=0', 'icon' => 'ti ti-ticket'],
        ['custom' => true, 'id' => 'clink0003', 'label' => 'Versteckt', 'url' => '/x', 'hidden' => true],
        ['sector' => 'config', 'key' => 'commondropdown'],
    ]],
    ['id' => 'cempty01', 'custom' => true, 'label' => 'Leer'],
]]);
check('own section first, with its own key', array_key_first($menu) === 'mm-cown0001' && $menu['mm-cown0001']['title'] === 'Intern');
check('default icon of own sections', $menu['mm-cown0001']['icon'] === Layout::SECTOR_ICON);
$wiki = $menu['mm-cown0001']['content']['mm-clink0001'];
check('external link goes through the redirect', $wiki['page'] === MenuRenderer::GO_PATH . 'clink0001');
// The real address for menumanager.js (put into the link instead of the redirect); none with
// placeholders (the data of the user only go in when the link is opened), embedded, texts, GLPI pages
check('direct address: other websites, e-mail and phone links', MenuRenderer::directAddress(['url' => 'tel:+41441234567']) === 'tel:+41441234567'
    && MenuRenderer::directAddress(['url' => 'mailto:it@example.com']) === 'mailto:it@example.com' && MenuRenderer::directAddress(['url' => 'https://example.org/']) === 'https://example.org/');
check('… none with placeholders, embedded, as a text, or for pages of GLPI', MenuRenderer::directAddress(['url' => 'https://example.org/{login}']) === ''
    && MenuRenderer::directAddress(['url' => 'https://example.org/', 'target' => 'embed']) === '' && MenuRenderer::directAddress(['url' => 'https://example.org/', 'text' => 'Hi']) === ''
    && MenuRenderer::directAddress(['url' => '/front/ticket.php']) === '');
// (with the class by which menumanager.js finds it to put in its real address, see EXTRA_CLASS)
check('… marked for a new tab, default icon', $wiki['icon'] === Layout::DEFAULT_ICON . ' ' . MenuRenderer::NEWTAB_CLASS . ' ' . MenuRenderer::extraKey('clink0001'), $wiki['icon']);
check('page of GLPI linked directly', $menu['mm-cown0001']['content']['mm-clink0002']['page'] === '/front/ticket.php?is_deleted=0');
check('hidden link left out', !isset($menu['mm-cown0001']['content']['mm-clink0003']));
check('entry of GLPI in an own section', isset($menu['mm-cown0001']['content']['commondropdown']));
check('own section links to its first entry', $menu['mm-cown0001']['default'] === MenuRenderer::GO_PATH . 'clink0001');
check('empty own section left out', !isset($menu['mm-cempty01']));
check('emptied section of GLPI left out', !isset($menu['config']));

section('Page options and embedded websites');
check('options added to an address', MenuRenderer::withViewOptions('/front/ticket.php', ['collapse' => true, 'noheader' => true]) === '/front/ticket.php?mm_view=collapse,noheader');
check('… after existing parameters', MenuRenderer::withViewOptions('/front/ticket.php?is_deleted=0', ['noheader' => true]) === '/front/ticket.php?is_deleted=0&mm_view=noheader');
check('… before a fragment', MenuRenderer::withViewOptions('/front/x.php#top', ['collapse' => true]) === '/front/x.php?mm_view=collapse#top');
check('… nothing without options', MenuRenderer::withViewOptions('/front/x.php', ['collapse' => false]) === '/front/x.php');
check('… "Hide the menus" without "collapse" (they exclude each other; hidden menus win)', MenuRenderer::withViewOptions('/front/x.php', ['hidemenus' => true, 'collapse' => true]) === '/front/x.php?mm_view=hidemenus'
    && MenuRenderer::withViewOptions('/front/x.php', ['hidemenus' => true]) === '/front/x.php?mm_view=hidemenus');
$menu = render_menu(['sectors' => [
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer', 'collapse' => true]]],
    ['id' => 'cown0003', 'custom' => true, 'label' => 'Links', 'entries' => [
        ['custom' => true, 'id' => 'cembed01', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'target' => 'embed', 'noheader' => true, 'hidemenus' => true, 'nofooter' => true],
        ['custom' => true, 'id' => 'cblank01', 'label' => 'Site', 'url' => 'https://example.com', 'target' => 'blank', 'collapse' => true],
        ['custom' => true, 'id' => 'cself001', 'label' => 'Tickets', 'url' => '/front/ticket.php', 'target' => 'self', 'collapse' => true],
    ]],
]]);
check('entry of GLPI with options', $menu['assets']['content']['computer']['page'] === '/front/computer.php?mm_view=collapse', $menu['assets']['content']['computer']['page']);
check('… other entries unchanged', $menu['assets']['content']['monitor']['page'] === '/front/monitor.php');
check('… buttons of the page unchanged', $menu['assets']['content']['computer']['links']['search'] === '/front/computer.php');
$links = $menu['mm-cown0003']['content'];
check('embedded website: page of GLPI with its options', $links['mm-cembed01']['page'] === MenuRenderer::VIEW_PATH . 'cembed01?mm_view=noheader,hidemenus,nofooter', $links['mm-cembed01']['page']);
check('… not marked for a new tab', !str_contains($links['mm-cembed01']['icon'], MenuRenderer::NEWTAB_CLASS));
check('website in a new tab: redirect, options do not apply', $links['mm-cblank01']['page'] === MenuRenderer::GO_PATH . 'cblank01' && str_contains($links['mm-cblank01']['icon'], MenuRenderer::NEWTAB_CLASS));
check('page of GLPI with options', $links['mm-cself001']['page'] === '/front/ticket.php?mm_view=collapse');

section('Other page and new tab for entries of GLPI');
$menu = render_menu(['sectors' => [
    ['id' => 'helpdesk', 'entries' => [
        ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => '/front/savedsearch.php?action=load&id=7', 'collapse' => true],
        ['sector' => 'helpdesk', 'key' => 'problem', 'target' => 'blank'],
    ]],
]], 'helpdesk', 'ticket');
$ticket = $menu['helpdesk']['content']['ticket'];
check('entry of GLPI opens the other page, with its options', $ticket['page'] === '/front/savedsearch.php?action=load&id=7&mm_view=collapse', $ticket['page']);
check('… buttons of its pages unchanged', $ticket['links']['add'] === '/front/ticket.form.php' && $ticket['links']['search'] === '/front/ticket.php');
check('… still the current entry of its page', isset($menu['helpdesk']) && $ticket['title'] === native_menu()['helpdesk']['content']['ticket']['title']);
check('entry of GLPI in a new tab: own page, marked', $menu['helpdesk']['content']['problem']['page'] === '/front/problem.php' && str_contains($menu['helpdesk']['content']['problem']['icon'], MenuRenderer::NEWTAB_CLASS));
$menu = render_menu(['sectors' => [
    ['id' => 'helpdesk', 'entries' => [['sector' => 'helpdesk', 'key' => 'ticket', 'url' => 'https://evil.example.com']]],
]]);
check('another website is never the target of an entry of GLPI', $menu['helpdesk']['content']['ticket']['page'] === '/front/ticket.php');

section('Number of results');
$menu = render_menu(['sectors' => [
    ['id' => 'helpdesk', 'entries' => [['sector' => 'helpdesk', 'key' => 'ticket', 'url' => '/front/savedsearch.php?action=load&id=7', 'count' => true]]],
    ['id' => 'ccount03', 'custom' => true, 'label' => 'Mine', 'entries' => [
        ['custom' => true, 'id' => 'ccount04', 'label' => 'Open', 'url' => '/front/savedsearch.php?action=load&id=8', 'count' => true],
        ['custom' => true, 'id' => 'ccount05', 'label' => 'Plain', 'url' => '/front/savedsearch.php?action=load&id=9'],
    ]],
]]);
check('entry of GLPI marked with its saved search', str_contains($menu['helpdesk']['content']['ticket']['icon'], MenuRenderer::COUNT_CLASS . ' ' . MenuRenderer::COUNT_CLASS . '-7'), $menu['helpdesk']['content']['ticket']['icon']);
check('… name unchanged (GLPI finds the current entry by its name)', $menu['helpdesk']['content']['ticket']['title'] === 'Tickets');
check('own link marked', str_contains($menu['mm-ccount03']['content']['mm-ccount04']['icon'], MenuRenderer::COUNT_CLASS . '-8'));
check('… not without the option', !str_contains($menu['mm-ccount03']['content']['mm-ccount05']['icon'], MenuRenderer::COUNT_CLASS));

section('Text colours');
$menu = render_menu(['sectors' => [
    ['id' => 'assets', 'entries' => [
        ['sector' => 'assets', 'key' => 'computer', 'color' => '#AA3300'],
        ['custom' => true, 'id' => 'ccol0001', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'color' => '#112233'],
        ['custom' => true, 'id' => 'ccol0002', 'kind' => 'separator', 'label' => 'Heading', 'color' => '#00ff00'],
        ['custom' => true, 'id' => 'ccol0003', 'kind' => 'separator', 'color' => '#00ff00'],
        ['sector' => 'assets', 'key' => 'monitor'],
    ]],
]]);
$classes = static fn(string $key): array => explode(' ', $menu['assets']['content'][$key]['icon']);
check('entry of GLPI: class of its colour on the icon (lowercase)', in_array(MenuRenderer::COLOR_CLASS . '-aa3300', $classes('computer'), true) && MenuRenderer::colorOfClasses($classes('computer')) === '#aa3300');
check('own link and heading coloured', MenuRenderer::colorOfClasses($classes('mm-ccol0001')) === '#112233' && MenuRenderer::colorOfClasses($classes('mm-ccol0002')) === '#00ff00'
    && in_array(MenuRenderer::HEADING_CLASS, $classes('mm-ccol0002'), true));
$coloured = render_menu(['sectors' => [['id' => 'assets', 'color' => '#123456', 'entries' => [['sector' => 'assets', 'key' => 'computer']]],
    ['id' => 'ccol0009', 'custom' => true, 'label' => 'Own', 'color' => '#654321', 'entries' => [['custom' => true, 'id' => 'ccol0010', 'label' => 'L', 'url' => '/front/x.php']]]]]);
check('sections (of GLPI and own ones): class of their colour on their icon', MenuRenderer::colorOfClasses(explode(' ', (string) $coloured['assets']['icon'])) === '#123456'
    && MenuRenderer::colorOfClasses(explode(' ', (string) $coloured['mm-ccol0009']['icon'])) === '#654321');
check('… not a line (no text), not entries without colour', $menu['assets']['content']['mm-ccol0003']['icon'] === MenuRenderer::SEPARATOR_CLASS && MenuRenderer::colorOfClasses($classes('monitor')) === '');

section('Description and mark');
$menu = render_menu(['sectors' => [['id' => 'assets', 'entries' => [
    ['sector' => 'assets', 'key' => 'computer', 'description' => 'All computers'],
    ['custom' => true, 'id' => 'cext0001', 'label' => 'Wiki', 'url' => 'https://wiki.example.com', 'tag' => 'New'],
    ['sector' => 'assets', 'key' => 'monitor'],
]]]]);
check('entries with a description or a mark: class with the key of their id', in_array(MenuRenderer::extraKey('assets/computer'), explode(' ', $menu['assets']['content']['computer']['icon']), true)
    && in_array(MenuRenderer::extraKey('cext0001'), explode(' ', $menu['assets']['content']['mm-cext0001']['icon']), true)
    && !str_contains($menu['assets']['content']['monitor']['icon'], MenuRenderer::EXTRA_CLASS . '-'));

section('Separators');
$menu = render_menu(['sectors' => [
    ['id' => 'assets', 'entries' => [
        ['sector' => 'assets', 'key' => 'computer'],
        ['custom' => true, 'id' => 'csep0001', 'kind' => 'separator'],
        ['custom' => true, 'id' => 'csep0002', 'kind' => 'separator', 'label' => 'Peripherie'],
        ['sector' => 'assets', 'key' => 'monitor'],
    ]],
    ['id' => 'cown0010', 'custom' => true, 'label' => 'Only separators', 'entries' => [['custom' => true, 'id' => 'csep0003', 'kind' => 'separator', 'label' => 'X']]],
]]);
check('separators in their place', shown($menu, 'assets') === 'computer,mm-csep0001,mm-csep0002,monitor,allassets', shown($menu, 'assets'));
$line = $menu['assets']['content']['mm-csep0001'];
check('line: no name, marked as separator', $line['title'] === '' && $line['icon'] === MenuRenderer::SEPARATOR_CLASS && $line['page'] === MenuRenderer::SEPARATOR_PAGE);
check('heading: name, marked as heading', $menu['assets']['content']['mm-csep0002']['title'] === 'Peripherie' && str_contains($menu['assets']['content']['mm-csep0002']['icon'], MenuRenderer::HEADING_CLASS));
check('a section with only separators is not shown', !isset($menu['mm-cown0010']));
$menu = render_menu(['sectors' => [['id' => 'cown0011', 'custom' => true, 'label' => 'Own', 'entries' => [
    ['custom' => true, 'id' => 'csep0004', 'kind' => 'separator', 'label' => 'Top'],
    ['custom' => true, 'id' => 'clink0011', 'label' => 'Wiki', 'url' => '/front/x.php'],
]]]]);
check('link of a section is never a separator', $menu['mm-cown0011']['default'] === '/front/x.php');
$native = native_menu();
$menu = MenuRenderer::render(Layout::complete(Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => [['custom' => true, 'id' => 'csep0005', 'kind' => 'separator', 'label' => 'H']]]]]), $native), $native, 'de_DE', null, null, false);
check('menu search: separators left out', !isset($menu['assets']['content']['mm-csep0005']));

section('Profiles');
$layout = ['sectors' => [
    ['id' => 'cown0012', 'custom' => true, 'label' => 'Team A', 'profiles' => [4], 'entries' => [
        ['custom' => true, 'id' => 'clink0012', 'label' => 'A', 'url' => '/front/a.php'],
        ['sector' => 'tools', 'key' => 'project'],
    ]],
    ['id' => 'assets', 'entries' => [
        ['custom' => true, 'id' => 'clink0013', 'label' => 'Only 7', 'url' => '/front/b.php', 'profiles' => [7]],
        ['custom' => true, 'id' => 'clink0014', 'label' => 'All', 'url' => '/front/c.php'],
    ]],
]];
$native = native_menu();
$for = static fn(?int $profile, ?array $current = null): array => MenuRenderer::render(Layout::complete(Layout::sanitize($layout), $native), $native, 'de_DE', $current, $profile);
check('own section for its profile', isset($for(4)['mm-cown0012']['content']['mm-clink0012']));
check('… hidden for other profiles, with the entries moved into it', !isset($for(5)['mm-cown0012']) && !str_contains(json_encode($for(5)) ?: '', '/front/project.php'));
check('own link only for its profile', isset($for(7)['assets']['content']['mm-clink0013']) && !isset($for(4)['assets']['content']['mm-clink0013']));
check('links without limit for everybody', isset($for(4)['assets']['content']['mm-clink0014']) && isset($for(7)['assets']['content']['mm-clink0014']));
$menu = $for(5, ['sector' => 'tools', 'item' => 'project']);
check('page of an entry in a section hidden for the profile: kept for its buttons, hidden', isset($menu['tools']['content']['project']) && str_contains($menu['tools']['icon'], MenuRenderer::HIDDEN_CLASS), keys($menu));

section('Simplified interface');
$menu = render_menu(['sectors' => [
    ['id' => 'faq', 'label' => 'Hilfe'],
    ['id' => 'cown0002', 'custom' => true, 'label' => 'Links', 'entries' => [['custom' => true, 'id' => 'clink0004', 'label' => 'Intranet', 'url' => 'https://intra']]],
]], 'tickets', 'ticket', native_help_menu());
check('single-link section renamed and moved', array_key_first($menu) === 'faq' && $menu['faq']['title'] === 'Hilfe' && $menu['faq']['default'] === '/front/helpdesk.faq.php');
check('own section with link', isset($menu['mm-cown0002']['content']['mm-clink0004']));
check('entry without link of the current page kept', isset($menu['tickets']['content']['ticket']['links']['search']));
check('order', keys($menu) === 'faq,mm-cown0002,home,tickets', keys($menu));

section('Sections of the layout not available');
$menu = render_menu(['sectors' => [
    ['id' => 'gone', 'title' => 'Old plugin', 'entries' => [['sector' => 'assets', 'key' => 'monitor']]],
    ['id' => 'gone2', 'title' => 'Other plugin'],
]]);
check('section of GLPI missing for this user: shown with moved entries', ($menu['gone']['title'] ?? '') === 'Old plugin' && shown($menu, 'gone') === 'monitor');
check('… and left out when empty', !isset($menu['gone2']));
check('"My settings" (not shown) kept for the breadcrumbs', isset($menu['preference']) && $menu['preference']['display'] === false);

section('Targets the user may not open');
$targets_layout = Layout::sanitize(['sectors' => [
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer', 'url' => '/Form/Render/2']]],
    ['id' => 'ctgts001', 'custom' => true, 'label' => 'Targets', 'entries' => [
        ['custom' => true, 'id' => 'ctgform1', 'label' => 'Allowed form', 'url' => '/Form/Render/1'],
        ['custom' => true, 'id' => 'ctgform2', 'label' => 'Denied form', 'url' => '/Form/Render/2'],
        ['custom' => true, 'id' => 'ctgmail1', 'label' => 'Mail', 'url' => 'mailto:it@example.com'],
    ]],
]]);
$native_t = native_menu();
$can_open = static fn(string $url): bool => $url !== '/Form/Render/2';
$menu_t = MenuRenderer::render(Layout::complete($targets_layout, $native_t), $native_t, 'de_DE', null, null, true, $can_open);
$own_t = $menu_t['mm-ctgts001']['content'] ?? [];
check('own link to a target the user may not open: left out', isset($own_t['mm-ctgform1']) && !isset($own_t['mm-ctgform2']), keys($own_t));
check('entry of GLPI with such a target: its own page', ($menu_t['assets']['content']['computer']['page'] ?? '') === '/front/computer.php', $menu_t['assets']['content']['computer']['page'] ?? '');
check('e-mail link through the redirect', ($own_t['mm-ctgmail1']['page'] ?? '') === MenuRenderer::GO_PATH . 'ctgmail1');
$menu_all = MenuRenderer::render(Layout::complete($targets_layout, $native_t), $native_t, 'de_DE');
check('without a check (preview for another profile): all shown', isset($menu_all['mm-ctgts001']['content']['mm-ctgform2']) && ($menu_all['assets']['content']['computer']['page'] ?? '') === '/Form/Render/2');

section('Side panel');
$panel_raw = Layout::sanitize(['sectors' => [['id' => 'assets', 'panel' => true], ['id' => 'helpdesk']]]);
$native_p = native_menu();
$with = MenuRenderer::render(Layout::complete($panel_raw, $native_p), $native_p, 'de_DE', null, null, true, null, true);
$without = MenuRenderer::render(Layout::complete($panel_raw, $native_p), $native_p, 'de_DE');
check('user with the panel: marked section gets the class', str_contains((string) ($with['assets']['icon'] ?? ''), MenuRenderer::PANEL_CLASS) && !str_contains((string) ($with['helpdesk']['icon'] ?? ''), MenuRenderer::PANEL_CLASS), (string) ($with['assets']['icon'] ?? ''));
check('… user without: no class, the menu as before', !str_contains((string) ($without['assets']['icon'] ?? ''), MenuRenderer::PANEL_CLASS) && isset($without['assets']['content']['computer']));
check('… the section keeps its entries (GLPI needs them for breadcrumbs and buttons)', isset($with['assets']['content']['computer']));
$folded = MenuRenderer::render(Layout::complete($panel_raw, $native_p), $native_p, 'de_DE', null, null, true, null, true, true);
check('… folded by the user: also the class for the folded extra menu', str_contains((string) ($folded['assets']['icon'] ?? ''), MenuRenderer::PANEL_FOLDED_CLASS) && !str_contains((string) ($with['assets']['icon'] ?? ''), MenuRenderer::PANEL_FOLDED_CLASS));

section('Limits by group, entity and period');
$limits_raw = Layout::sanitize(['sectors' => [
    ['id' => 'assets', 'entries' => [
        ['custom' => true, 'id' => 'cteam001', 'label' => 'Team', 'url' => '/front/a.php', 'groups' => [3]],
        ['custom' => true, 'id' => 'ccust001', 'label' => 'Customer', 'url' => '/front/b.php', 'entities' => [5]],
        ['custom' => true, 'id' => 'cdate001', 'label' => 'Survey', 'url' => '/front/c.php', 'from' => '2027-01-01', 'until' => '2027-01-31'],
    ]],
    ['id' => 'ccsec001', 'custom' => true, 'label' => 'Customer B', 'entities' => [6], 'entries' => [['custom' => true, 'id' => 'clink0101', 'label' => 'Portal', 'url' => '/front/d.php']]],
]]);
$native_l = native_menu();
$render_for = static fn(?Audience $audience): array => MenuRenderer::render(Layout::complete($limits_raw, $native_l), $native_l, 'de_DE', null, 4, true, null, false, false, $audience);
$inside = $render_for(new Audience([3], [5, 0], '2027-01-10'));
$outside = $render_for(new Audience([8], [6, 0], '2027-02-10'));
check('group member, entity and date match: all shown', isset($inside['assets']['content']['mm-cteam001'], $inside['assets']['content']['mm-ccust001'], $inside['assets']['content']['mm-cdate001']) && !isset($inside['mm-ccsec001']));
check('other group, entity, after the period: left out (the section of the other entity shown)', !isset($outside['assets']['content']['mm-cteam001']) && !isset($outside['assets']['content']['mm-ccust001'])
    && !isset($outside['assets']['content']['mm-cdate001']) && isset($outside['mm-ccsec001']['content']['mm-clink0101']));
check('without audience: not checked', isset($render_for(null)['assets']['content']['mm-cteam001'], $render_for(null)['mm-ccsec001']));

section('Usage statistics');
$stats_raw = Layout::sanitize(['sectors' => [
    ['id' => 'assets', 'entries' => [['custom' => true, 'id' => 'cstat001', 'label' => 'Own', 'url' => '/front/a.php'], ['custom' => true, 'id' => 'cstat002', 'kind' => 'separator', 'label' => 'H']]],
    ['id' => Favorites::SECTOR_ID, 'custom' => true, 'label' => 'Favorites', 'entries' => [['custom' => true, 'id' => 'cstat003', 'label' => 'Fav', 'url' => '/front/b.php']]],
]]);
$native_s = native_menu();
$counted = MenuRenderer::render(Layout::complete($stats_raw, $native_s), $native_s, 'de_DE', null, null, true, null, false, false, null, true);
check('entries of GLPI and own links marked with the key of their id', str_contains((string) ($counted['assets']['content']['computer']['icon'] ?? ''), MenuRenderer::clickKey('assets/computer'))
    && str_contains((string) ($counted['assets']['content']['mm-cstat001']['icon'] ?? ''), MenuRenderer::clickKey('cstat001')), (string) ($counted['assets']['content']['computer']['icon'] ?? ''));
check('… key = 8 hexadecimal digits; separators and favorites not marked', preg_match('/^mm-k-[0-9a-f]{8}$/', MenuRenderer::clickKey('assets/computer')) === 1
    && !str_contains((string) ($counted['assets']['content']['mm-cstat002']['icon'] ?? ''), 'mm-k-') && !str_contains((string) ($counted['mm-' . Favorites::SECTOR_ID]['content']['mm-cstat003']['icon'] ?? 'mm-k-'), 'mm-k-'));
check('… not without the statistics', !str_contains((string) json_encode(MenuRenderer::render(Layout::complete($stats_raw, $native_s), $native_s, 'de_DE')), 'mm-k-'));

section('Footer');
$raw_footer = ['sectors' => [['id' => 'assets', 'panel' => true, 'entries' => []]], 'footer' => ['fixed' => true, 'align' => 'right', 'entries' => [
    ['kind' => 'section', 'key' => 'assets'],
    ['custom' => true, 'id' => 'cfoot0001', 'label' => 'Imprint', 'url' => 'https://example.org/imprint', 'target' => 'blank', 'description' => 'Legal'],
    ['custom' => true, 'id' => 'cfoot0002', 'kind' => 'separator'],
    ['custom' => true, 'id' => 'cfoot0003', 'kind' => 'separator', 'label' => 'Help'],
    ['custom' => true, 'id' => 'cfoot0004', 'label' => 'Tickets', 'url' => '/front/ticket.php', 'color' => '#aa0000'],
    ['custom' => true, 'id' => 'cfoot0005', 'label' => 'Hidden', 'url' => '/front/x.php', 'hidden' => true],
    ['custom' => true, 'id' => 'cfoot0006', 'label' => 'Other profile', 'url' => '/front/y.php', 'profiles' => [99]],
    ['key' => 'computer', 'sector' => 'assets'],
    ['kind' => 'section', 'key' => 'assets'],
]]];
$layout_footer = Layout::sanitize($raw_footer);
$footer = $layout_footer['footer'] ?? null;
check('footer stored with its settings, links, separators and sections of the menu', $footer !== null && $footer['fixed'] && $footer['align'] === 'right' && !$footer['hidden']
    && array_column($footer['entries'], 'id') === ['footer/assets', 'cfoot0001', 'cfoot0002', 'cfoot0003', 'cfoot0004', 'cfoot0005', 'cfoot0006'], json_encode(array_column($footer['entries'] ?? [], 'id')));
check('… entries of GLPI not taken (they stay in the sections), each section once', count(array_filter($footer['entries'] ?? [], static fn($entry) => ($entry['kind'] ?? '') === 'section')) === 1);
check('… unknown alignment: spread; not an array: no footer', Footer::sanitize(['align' => 'diagonal'])['align'] === 'spread' && Footer::sanitize('x') === null && !isset(Layout::sanitize(['sectors' => []])['footer']));
$seen_ids = ['cfoot0001' => true];
check('… an id already used in the layout is left out', array_column(Footer::sanitize(['entries' => [['custom' => true, 'id' => 'cfoot0001', 'label' => 'X', 'url' => '/a']]], $seen_ids)['entries'] ?? [], 'id') === []);
check('sections in the footer, none while it is hidden', Footer::sectors($footer) === ['assets'] && Footer::sectors(['hidden' => true] + (array) $footer) === [] && Footer::sectors(null) === []);
$rendered_footer = Footer::render($footer, 'de_DE', 4, null, null, '/glpi');
check('rendered for the page: fixed, alignment, items in order (hidden and other profiles left out)', $rendered_footer !== null && $rendered_footer['fixed'] && $rendered_footer['align'] === 'right'
    && array_column($rendered_footer['items'], 'kind') === ['section', 'link', 'separator', 'separator', 'link'], json_encode($rendered_footer));
check('… section by the class of its icon in the main menu', ($rendered_footer['items'][0]['class'] ?? '') === Footer::sectionClass('assets') && preg_match('/^mm-fs-[0-9a-f]{8}$/', Footer::sectionClass('assets')) === 1);
check('… other websites with their own address (shown by the browser on the link), pages of GLPI with its path, new tab, description, colour', ($rendered_footer['items'][1]['url'] ?? '') === 'https://example.org/imprint'
    && ($rendered_footer['items'][1]['blank'] ?? false) === true && ($rendered_footer['items'][1]['description'] ?? '') === 'Legal'
    && ($rendered_footer['items'][4]['url'] ?? '') === '/glpi/front/ticket.php' && ($rendered_footer['items'][4]['color'] ?? '') === '#aa0000');
check('… a separator with a name is a heading', ($rendered_footer['items'][3]['title'] ?? '') === 'Help' && ($rendered_footer['items'][2]['title'] ?? 'x') === '');
check('… own links with their key for the usage statistics (sections count in their entries)', ($rendered_footer['items'][1]['k'] ?? '') === MenuRenderer::clickHash('cfoot0001')
    && !isset($rendered_footer['items'][0]['k']) && MenuRenderer::clickKey('cfoot0001') === MenuRenderer::CLICK_CLASS . '-' . MenuRenderer::clickHash('cfoot0001'));
check('… the preview of the editor carries the own text colours (also of unsaved changes)', (array_column(Footer::preview($footer, [], 'de_DE', 4)['items'] ?? [], 'color', 'title')['Tickets'] ?? '') === '#aa0000');
$bar_session = $_SESSION ?? [];
Stats::rememberBarKeys($rendered_footer['items']);
check('… their keys noted for the session: counted in the statistics, not in "Frequently visited"', Stats::isKnownKey(MenuRenderer::clickHash('cfoot0001')) && !Stats::isKnownKey(MenuRenderer::clickHash('cfoot0001'), false)
    && !Stats::isKnownKey(MenuRenderer::clickHash('cfoot0005')));
$_SESSION = $bar_session;
check('… links the user may not open are left out', array_column(Footer::render($footer, 'de_DE', 4, null, static fn(string $url): bool => $url !== '/front/ticket.php', '/glpi')['items'] ?? [], 'title') === ['Imprint', '', 'Help']);
check('… nothing while hidden, nothing with separators only', Footer::render(['hidden' => true] + (array) $footer, 'de_DE', 4, null, null, '') === null
    && Footer::render(['hidden' => false, 'fixed' => false, 'align' => 'center', 'entries' => [Layout::sanitizeEntry(['custom' => true, 'id' => 'cfoot0009', 'kind' => 'separator'])]], 'de_DE', 4, null, null, '') === null);
$menu_footer = MenuRenderer::render(Layout::complete($layout_footer, native_menu()), native_menu(), 'de_DE', null, null, true, null, true);
$assets_icon = (string) ($menu_footer['assets']['icon'] ?? '');
check('main menu: the section of the footer stays (breadcrumbs), marked to be hidden there; marked for the extra menu too: also there', str_contains($assets_icon, MenuRenderer::FOOTER_CLASS)
    && str_contains($assets_icon, Footer::sectionClass('assets')) && str_contains($assets_icon, MenuRenderer::PANEL_CLASS), $assets_icon);
$layout_hidden_footer = Layout::sanitize(['footer' => ['hidden' => true] + $raw_footer['footer']] + $raw_footer);
$menu_hidden_footer = MenuRenderer::render(Layout::complete($layout_hidden_footer, native_menu()), native_menu(), 'de_DE', null, null, true, null, true);
check('… footer hidden: the section is in the main menu again', !str_contains((string) ($menu_hidden_footer['assets']['icon'] ?? ''), MenuRenderer::FOOTER_CLASS));
$menu_um = MenuRenderer::render(Layout::complete(Layout::sanitize(['sectors' => [['id' => 'assets', 'panel' => true, 'in_usermenu' => true, 'entries' => []]]]), native_menu()), native_menu(), 'de_DE', null, null, true, null, true);
$um_icon = (string) ($menu_um['assets']['icon'] ?? '');
check('section in the user menu: stays in the menu, marked to be hidden there; marked for the extra menu too: also there', str_contains($um_icon, MenuRenderer::USERMENU_CLASS) && str_contains($um_icon, Footer::sectionClass('assets'))
    && str_contains($um_icon, MenuRenderer::PANEL_CLASS) && !str_contains($um_icon, MenuRenderer::FOOTER_CLASS), $um_icon);
check('editor: an empty footer without one stored', Footer::complete(null) === ['hidden' => false, 'fixed' => false, 'align' => 'spread', 'entries' => [], 'full' => false]);

// Header: like the footer, also with the parts of GLPI's top bar and "hide_glpi"
$raw_header = ['sectors' => [['id' => 'assets', 'entries' => []], ['id' => 'tools', 'entries' => []]], 'header' => ['fixed' => true, 'hide_glpi' => true, 'entries' => [
    ['custom' => true, 'id' => 'chead0001', 'label' => 'Intranet', 'url' => 'https://intranet.example.org/', 'target' => 'blank'],
    ['kind' => 'usermenu'],
    ['kind' => 'usermenu'],
    ['kind' => 'search'],
    ['kind' => 'section', 'key' => 'tools'],
    ['kind' => 'weather'],
]], 'footer' => ['entries' => [['kind' => 'breadcrumbs'], ['kind' => 'section', 'key' => 'assets']]]];
$layout_header = Layout::sanitize($raw_header);
$header = $layout_header['header'] ?? null;
check('header stored: settings, own link, parts of GLPI\'s top bar once each, section; unknown kinds left out', $header !== null && $header['fixed'] && $header['hide_glpi'] && !$header['full'] && $header['align'] === 'spread'
    && array_column($header['entries'], 'id') === ['chead0001', 'header/usermenu', 'header/search', 'header/tools'], json_encode(array_column($header['entries'] ?? [], 'id')));
check('… the parts of GLPI\'s top bar only in the header, not in the footer', array_column($layout_header['footer']['entries'] ?? [], 'id') === ['footer/assets'], json_encode($layout_header['footer'] ?? null));
check('… not an array: no header; "hide_glpi" a boolean', Header::sanitize('x') === null && Header::sanitize(['hide_glpi' => 'yes'])['hide_glpi'] === true && !isset(Layout::sanitize(['sectors' => []])['header']));
check('… GLPI\'s top bar hidden only with the user menu in the header, not while it is hidden', Header::hidesGlpi($header)
    && !Header::hidesGlpi(['entries' => array_values(array_filter($header['entries'], static fn($entry) => ($entry['kind'] ?? '') !== 'usermenu'))] + $header)
    && !Header::hidesGlpi(['hidden' => true] + $header) && !Header::hidesGlpi(['hide_glpi' => false] + $header) && !Header::hidesGlpi(null));
check('… all parts of GLPI\'s top bar in the header: hidden by itself, without being asked for', Header::hidesGlpi(['hide_glpi' => false, 'entries' => array_map(static fn(string $kind): array => ['kind' => $kind], Footer::WIDGETS)] + $header));
check('sections in the header, none while it is hidden', Header::sectors($header) === ['tools'] && Header::sectors(['hidden' => true] + $header) === [] && Header::sectors(null) === []);
$rendered_header = Header::render($header, 'de_DE', 4, null, null, '/glpi');
check('rendered for the page: items in order (the parts by their kind), "hide_glpi"', $rendered_header !== null && $rendered_header['fixed'] && $rendered_header['hide_glpi']
    && array_column($rendered_header['items'], 'kind') === ['link', 'usermenu', 'search', 'section'] && ($rendered_header['items'][1] ?? []) === ['kind' => 'usermenu'], json_encode($rendered_header));
check('… only parts of GLPI\'s top bar: still a header; hidden: none', Header::render(['hidden' => false, 'fixed' => false, 'align' => 'right', 'hide_glpi' => false, 'full' => false, 'entries' => [$header['entries'][2]]], 'de_DE', 4, null, null, '') !== null
    && Header::render(['hidden' => true] + $header, 'de_DE', 4, null, null, '') === null);
$preview_header = Header::preview($header, Layout::complete($layout_header, native_menu())['sectors'], 'de_DE', 4);
check('… preview of the editor with "hide_glpi"', ($preview_header['hide_glpi'] ?? false) === true && Header::preview(null, [], 'de_DE', 4) === null);
$menu_header = MenuRenderer::render(Layout::complete($layout_header, native_menu()), native_menu(), 'de_DE', null, null, true, null, true);
$tools_icon = (string) ($menu_header['tools']['icon'] ?? '');
check('main menu: the section of the header marked to be hidden there, with its class', str_contains($tools_icon, MenuRenderer::HEADER_CLASS) && str_contains($tools_icon, Footer::sectionClass('tools'))
    && !str_contains($tools_icon, MenuRenderer::FOOTER_CLASS), $tools_icon);
check('editor: an empty header without one stored', Header::complete(null) === ['hidden' => false, 'fixed' => false, 'align' => 'spread', 'entries' => [], 'full' => false, 'hide_glpi' => false, 'search_expand' => false]);
check('… search opening with a click only if asked for, given to the page', Header::sanitize(['search_expand' => 1])['search_expand'] === true && ($rendered_header['search_expand'] ?? true) === false
    && (Header::render(['search_expand' => true] + $header, 'de_DE', 4, null, null, '')['search_expand'] ?? false) === true);
check('footer over the whole width only if asked for, kept and given to the page', Footer::sanitize(['full' => true])['full'] === true && $footer['full'] === false
    && (Footer::render(['full' => true] + $footer, 'de_DE', 4, null, null, '')['full'] ?? false) === true);
check('… over the whole width only if asked for, kept and given to the page', Header::sanitize(['full' => true])['full'] === true
    && (Header::render(['full' => true] + $header, 'de_DE', 4, null, null, '')['full'] ?? false) === true && ($rendered_header['full'] ?? true) === false);

// Option "Icon only": own links with an icon, sections, the breadcrumbs and the user menu, in the
// header and the footer; not the search, separators or links without an icon
$icon_only = Layout::sanitize(['sectors' => [['id' => 'assets', 'entries' => []], ['id' => 'tools', 'entries' => []]], 'header' => ['entries' => [
    ['custom' => true, 'id' => 'chead0011', 'label' => 'Wiki', 'icon' => 'ti ti-book', 'url' => 'https://wiki.example.org/', 'icon_only' => true, 'description' => 'Our wiki'],
    ['custom' => true, 'id' => 'chead0012', 'label' => 'No icon', 'url' => 'https://example.org/', 'icon_only' => true],
    ['custom' => true, 'id' => 'chead0013', 'kind' => 'separator', 'label' => 'Head', 'icon_only' => true],
    ['kind' => 'section', 'key' => 'tools', 'icon_only' => 1],
    ['kind' => 'search', 'icon_only' => true],
    ['kind' => 'usermenu', 'icon_only' => true],
    ['custom' => true, 'id' => 'chead0014', 'label' => 'Plain', 'icon' => 'ti ti-home', 'url' => 'https://example.org/plain'],
    ['kind' => 'breadcrumbs', 'icon_only' => true],
]], 'footer' => ['entries' => [
    ['custom' => true, 'id' => 'cfoot0011', 'label' => 'Imprint', 'icon' => 'ti ti-info-circle', 'url' => 'https://example.org/imprint', 'icon_only' => true],
    ['kind' => 'section', 'key' => 'assets', 'icon_only' => true],
]]]);
check('icon only: kept for a link with an icon, a section, the user menu and the breadcrumbs, also in the footer; nowhere else', array_map(static fn(array $entry): bool => $entry['icon_only'] ?? false, $icon_only['header']['entries'] ?? [])
    === [true, false, false, true, false, true, false, true] && array_column($icon_only['footer']['entries'] ?? [], 'icon_only') === [true, true], json_encode($icon_only));
$rendered_icon_only = Header::render($icon_only['header'] ?? null, 'de_DE', 4, null, null, '/glpi');
check('… given to the page (only where set; the name and description stay for the tooltip)', array_map(static fn(array $item): bool => $item['icon_only'] ?? false, $rendered_icon_only['items'] ?? [])
    === [true, false, false, true, false, true, false, true] && ($rendered_icon_only['items'][0]['title'] ?? '') === 'Wiki' && ($rendered_icon_only['items'][0]['description'] ?? '') === 'Our wiki'
    && !array_key_exists('icon_only', $rendered_icon_only['items'][6] ?? ['icon_only' => 1]), json_encode($rendered_icon_only));
$preview_icon_only = Header::preview($icon_only['header'] ?? null, Layout::complete($icon_only, native_menu())['sectors'], 'de_DE', 4);
check('… and to the preview of the editor', array_column(array_filter($preview_icon_only['items'] ?? [], static fn(array $item): bool => $item['icon_only'] ?? false), 'kind') === ['link', 'section', 'usermenu', 'breadcrumbs'], json_encode($preview_icon_only));
check('… the footer too: its link and section given to the page', array_column(Footer::render($icon_only['footer'] ?? null, 'de_DE', 4, null, null, '')['items'] ?? [], 'icon_only') === [true, true]);

section('Hidden sections kept for the current page');
// A section limited to profile 4 with an own link and two entries of GLPI; the user (profile 5) is on
// the page of one of them: GLPI needs that entry (breadcrumbs, buttons), nothing else of the section
$kept_raw = Layout::sanitize(['sectors' => [
    ['id' => 'chid0001', 'custom' => true, 'label' => 'Team A', 'profiles' => [4], 'entries' => [
        ['custom' => true, 'id' => 'chid0002', 'label' => 'Team wiki', 'url' => '/front/teamwiki.php', 'description' => 'Only team A'],
        ['custom' => true, 'id' => 'chid0003', 'kind' => 'separator', 'label' => 'Team heading'],
        ['sector' => 'tools', 'key' => 'project'],
        ['sector' => 'tools', 'key' => 'knowbaseitem'],
    ]],
]]);
$native_k = native_menu();
$kept = MenuRenderer::render(Layout::complete($kept_raw, $native_k), $native_k, 'de_DE', ['sector' => 'tools', 'item' => 'project'], 5);
$kept_json = (string) json_encode($kept);
check('section hidden for the profile: only the entry of the current page is output', isset($kept['tools']['content']['project'])
    && !isset($kept['tools']['content']['knowbaseitem']) && !str_contains($kept_json, '/front/knowbaseitem.php'), keys($kept['tools']['content'] ?? []));
check('… its own links and separators are not', !str_contains($kept_json, 'teamwiki') && !str_contains($kept_json, 'Team heading') && !str_contains($kept_json, 'mm-chid0002'));
check('… the entry and the section marked hidden (copies of the menu leave them out)', str_contains((string) ($kept['tools']['content']['project']['icon'] ?? ''), MenuRenderer::HIDDEN_CLASS)
    && str_contains((string) ($kept['tools']['icon'] ?? ''), MenuRenderer::HIDDEN_CLASS), (string) ($kept['tools']['content']['project']['icon'] ?? ''));
$kept_own = MenuRenderer::render(Layout::complete($kept_raw, $native_k), $native_k, 'de_DE', ['sector' => 'tools', 'item' => 'project'], 4);
check('… for its profile all of it, not marked hidden', isset($kept_own['tools']['content']['mm-chid0002'], $kept_own['tools']['content']['knowbaseitem'])
    && !str_contains((string) ($kept_own['tools']['content']['project']['icon'] ?? ''), MenuRenderer::HIDDEN_CLASS), keys($kept_own['tools']['content'] ?? []));

section('Keys of the usage statistics the menu showed');
$stats_menu = MenuRenderer::render(Layout::complete($stats_raw, $native_s), $native_s, 'de_DE', null, null, true, null, false, false, null, true);
Stats::rememberKeys($stats_menu);
$key_of = static fn(string $id): string => substr(MenuRenderer::clickKey($id), strlen(MenuRenderer::CLICK_CLASS) + 1);
check('keys of the entries of the rendered menu remembered (clicks on them are counted)', Stats::isKnownKey($key_of('assets/computer')) && Stats::isKnownKey($key_of('cstat001')));
check('… not other keys, nor those of separators and favorites', !Stats::isKnownKey('0badc0de') && !Stats::isKnownKey($key_of('cstat002')) && !Stats::isKnownKey($key_of('cstat003')));
Stats::rememberKeys(MenuRenderer::render(Layout::complete($stats_raw, $native_s), $native_s, 'de_DE'));
check('… a menu without marks (statistics off): no key at all', !Stats::isKnownKey($key_of('assets/computer')));
unset($_SESSION[Stats::SESSION_KEYS]);

finish();
