<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.1
 * @created   2026-10-23
 * @changed   2026-12-03
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Asset;
use GlpiPlugin\Menumanager\AutoHide;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\LicenceRenewal;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Recent;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;

use function Safe\json_encode;

/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_MENUMANAGER_VERSION', '0.9.1');

// Minimal GLPI version, inclusive. No upper bound on purpose (tested with GLPI 11 and 12).
/** @phpstan-ignore theCodingMachineSafe.function (safe to assume this isn't already defined) */
define('PLUGIN_MENUMANAGER_MIN_GLPI', '11.0.0');

function plugin_init_menumanager(): void
{
    /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    if (!Plugin::isPluginActive('menumanager')) {
        return;
    }

    // A page opened with the option "collapse" folds the menu for that page only (MenuHook):
    // restore the user's own preference if that page could not do it itself.
    MenuHook::restoreFoldMenu();
    // Same for the menu of the layout used by GLPI's menu search (MenuHook::prepareMenuSearch()).
    MenuHook::restoreSessionMenu();

    // GLPI builds the main menu (standard and simplified interface) and passes it through this
    // hook before rendering. Here the saved layout is applied.
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['menumanager'] = [MenuHook::class, 'redefineMenus'];

    // Other plugins change the menu with the same hook. The layout must be applied last, so the
    // callback is moved to the end of the list once all plugins are initialised.
    // There, the menu search of GLPI also gets the menu of the layout (MenuHook::prepareMenuSearch()).
    $PLUGIN_HOOKS[Hooks::POST_INIT]['menumanager'] = [MenuHook::class, 'onPostInit'];

    // Hides the entry of the current page if it is hidden, opens links in a new tab, loads the numbers
    // of results of saved searches.
    // Option "noheader" of the clicked menu entry: the header is hidden by a stylesheet in the
    // <head> of the page, so it does not show up for a moment.
    // Asset::hooked() adds a parameter that changes with the file, against outdated browser caches.
    $css = [Asset::hooked('css/menumanager.css')];
    if (in_array('noheader', MenuHook::getViewOptions(), true)) {
        $css[] = Asset::hooked('css/noheader.css');
    }
    // Dialogs of the plugin in the style of GLPI (instead of the browser's alert/confirm/prompt),
    // used by the editor and the star. Star "Add to my favorites" next to the breadcrumbs, for
    // users who may arrange an own menu.
    // Quick search with Ctrl+K (palette.js; its texts and actions: meta "menumanager-palette" below)
    $js = [Asset::hooked('js/menumanager.js'), Asset::hooked('js/dialogs.js'), Asset::hooked('js/palette.js')];
    // (also for users without it whose "Recently viewed" goes into the footer bar or the user menu:
    // favorites.js puts it there, see MenuHook::quickAccess())
    $places = Preferences::get(Cast::int(Session::getLoginUserID()));
    $recent_place = $places['recent_place'] === 'favorites' ? $places['favorites_place'] : $places['recent_place'];
    if (Rights::canPersonal() || in_array($recent_place, ['footer', 'usermenu'], true)) {
        $js[] = Asset::hooked('js/favorites.js');
    }
    // Side panel for users who switched it on (setting "panel", see panel.js / panel.css): its
    // script runs before menumanager.js, so the copies of the sections are completed like the menu.
    // To take the side panel out again, these lines are enough (layouts keep their "panel" flags,
    // which then do nothing).
    $header_tags = [];
    // The tags below only go into the header of a page. AJAX requests (tabs, the numbers of results,
    // clicks, …) print no header: their work is skipped there (layouts, user menu, appearance).
    // "X-Requested-With: XMLHttpRequest" is sent by jQuery and by the scripts of the plugin;
    // addresses with "/ajax/" are GLPI's AJAX scripts.
    $is_page = Session::getLoginUserID() !== false
        && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'
        && !str_contains(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '', '/ajax/');
    // The trial of the Pro functions runs from the first use: its first day is stored now if none is
    // (see Pro::ensureTrialStarted(); before, only opening the editor stored it)
    if ($is_page) {
        Pro::ensureTrialStarted();
        // More users than the licence is for: noted once a day (the Pro functions stop after
        // Pro::OVER_GRACE_DAYS days, see Pro::trackUsers())
        Pro::trackUsers();
    }
    $panel = $is_page && MenuHook::panelEnabled();
    if ($panel) {
        // With another width of the extra menu (setting "panel_width") from the plugin, with that
        // width in it; the file name carries the hash of the file for browsers keeping the old one
        $panel_width = MenuHook::panelWidth();
        if ($panel_width === 0) {
            $css[] = Asset::hooked('css/panel.css');
        } else {
            $header_tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => Asset::rootDoc() . '/plugins/menumanager/panel.css?w=' . $panel_width . '&' . substr(Asset::hooked('css/panel.css'), strlen('css/panel.css?'))]];
        }
        array_unshift($js, Asset::hooked('js/panel.js'));
        // Translated texts of the panel for panel.js
        $header_tags[] = ['tag' => 'meta', 'properties' => [
            'name'    => 'menumanager-panel',
            'content' => json_encode([
                'label' => __('Extra menu', 'menumanager'),
                'open'  => __('Open the extra menu', 'menumanager'),
                'home'  => __('Home'),
                'fold'  => __('Collapse menu', 'menumanager'),
                'unfold' => __('Expand menu', 'menumanager'),
                // GLPI's menu and the extra menu are collapsed and expanded together (setting "fold_sync")
                'sync'  => MenuHook::foldSync(),
                // Where the folded state is saved (setting "panel_fold", see Preferences)
                'url'   => Asset::rootDoc() . '/plugins/menumanager/settings',
            ], JSON_UNESCAPED_UNICODE),
        ]];
    }
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['menumanager']        = $css;
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['menumanager'] = $js;

    // Appearance of the menu (own logo or none, background colour, font size; see Appearance): a
    // stylesheet built from the settings, only while something is customized. Its address carries
    // the version of the settings, so browsers load it again after a change. Only for logged-in
    // users: the stylesheet is not served to anybody else (e.g. on the login page).
    // The settings that apply to the user: the appearance of the layout that applies to them (own
    // menu, profile, all profiles; see Appearance); the address changes with them
    $appearance = $is_page ? Appearance::effective() : null;
    if ($appearance !== null && Appearance::isCustomized($appearance)) {
        $root_doc = Asset::rootDoc();
        $header_tags[] = [
            'tag'        => 'link',
            'properties' => ['rel' => 'stylesheet', 'href' => $root_doc . '/plugins/menumanager/appearance.css?v=' . Appearance::versionKey() . (MenuHook::panelWidth() > 0 ? '&w=' . MenuHook::panelWidth() : '')],
        ];
        // The background images of GLPI's menu and the extra menu: fetched right at the start of the
        // page, not only when the browser meets them in the stylesheet (with their version in the
        // address they come from the browser's cache on later pages)
        $images = Appearance::urls($appearance);
        foreach (array_unique(array_filter([$appearance['bg_image'] ? $images['bg_image'] : '', $appearance['panel_bg_image'] === 'custom' ? $images['panel_bg_image'] : ''])) as $image) {
            $header_tags[] = ['tag' => 'link', 'properties' => ['rel' => 'preload', 'as' => 'image', 'href' => $image]];
        }
    }
    // Menus that hide at the edge of the window (personal settings, see AutoHide): after the
    // stylesheet of the appearance, whose margins they replace; the address changes with the
    // settings and the file. A page opened by an entry with "Hide the menus" (option "hidemenus")
    // hides GLPI's menu and the extra menu as if the user had chosen them (only on this page).
    $autohide_force = in_array('hidemenus', MenuHook::getViewOptions(), true) ? ['glpi', 'panel'] : [];
    $autohide = $is_page ? AutoHide::query(Preferences::get(Cast::int(Session::getLoginUserID())), Appearance::effective()['side'], MenuHook::panelWidth() ?: Appearance::PANEL_WIDTH, $autohide_force) : '';
    if ($autohide !== '') {
        $header_tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => Asset::rootDoc() . '/plugins/menumanager/autohide.css?' . $autohide . '&' . substr(Asset::hooked('css/autohide.css'), strlen('css/autohide.css?'))]];
    }
    // The editor next to "Collapse menu" (GLPI's menu: menumanager.js, extra menu: panel.js), so it
    // stays reachable when its menu entry is hidden: for users who may open it – to see the layouts
    // ("Read") or only to arrange their own menu ("Own menu", also in the simplified interface)
    if ($is_page && (Rights::canRead() || Rights::canPersonal())) {
        $header_tags[] = ['tag' => 'meta', 'properties' => [
            'name'    => 'menumanager-editor',
            'content' => json_encode([
                'url'   => Asset::rootDoc() . MenuHook::OWN_PAGE,
                'title' => __('Menu Manager', 'menumanager'),
                'icon'  => MenuHook::OWN_ICON,
            ], JSON_UNESCAPED_UNICODE),
        ]];
    }
    // User menu changed in the layout that applies (see UserMenu): arranged by menumanager.js
    $usermenu_items = $is_page ? MenuHook::userMenuItems(Asset::rootDoc()) : null;
    if ($usermenu_items !== null) {
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-usermenu', 'content' => json_encode($usermenu_items, JSON_UNESCAPED_UNICODE)]];
    }
    // The favorites (with "Frequently visited") and "Recently viewed" in the footer bar or the user
    // menu (settings "favorites_place" and "recent_place"; favorites.js takes their links from their
    // sections in GLPI's menu, hidden there)
    $quick = $is_page ? MenuHook::quickAccess(Asset::rootDoc()) : null;
    if ($quick !== null) {
        // (labels: the captions of the groups; origin: their tooltip, so it can be told where they
        // come from and where they are set)
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-quick', 'content' => json_encode($quick + [
            'labels' => ['favorites' => __('Favorites', 'menumanager'), 'frequent' => __('Frequently visited', 'menumanager'), 'recent' => __('Recently viewed', 'menumanager')],
            'origin' => __('Shown by the Menu Manager – set in its settings, tab Personal', 'menumanager'),
        ], JSON_UNESCAPED_UNICODE)]];
    }
    // Footer (see Footer): built by menumanager.js at the end of the page – not on a page opened by
    // an entry with "Hide the footer" (option "nofooter"): without its meta tag nothing of it is
    // built, so the page keeps no room for it either (the room of a fixed footer is only kept once
    // menumanager.js has built it, class "mm-has-footer-fixed")
    $footer = $is_page && !in_array('nofooter', MenuHook::getViewOptions(), true) ? MenuHook::footerItems(Asset::rootDoc()) : null;
    if ($footer !== null) {
        // data-label: name of the bar for screen readers
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-footer', 'data-label' => __('Footer', 'menumanager'), 'content' => json_encode($footer, JSON_UNESCAPED_UNICODE)]];
    }
    // Header (see Header): built by menumanager.js at the top of the page – not on a page opened by
    // an entry with "Hide the navigation" (option "noheader"): it hides the own header too, like
    // GLPI's top bar (css/noheader.css)
    $header = $is_page && !in_array('noheader', MenuHook::getViewOptions(), true) ? MenuHook::headerItems(Asset::rootDoc()) : null;
    if ($header !== null) {
        // data-label: name of the bar for screen readers
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-header', 'data-label' => __('Header', 'menumanager'), 'content' => json_encode($header, JSON_UNESCAPED_UNICODE)]];
        // Room of the header kept from the first paint (height of the last page, see
        // MenuHook::headerReserve()), so the page does not move when the header is built
        $header_reserve = MenuHook::headerReserve($_COOKIE[MenuHook::HEADER_COOKIE] ?? null, MenuHook::headerPageKey(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '', Asset::rootDoc()));
        if ($header_reserve !== null) {
            $header_tags[] = ['tag' => 'link', 'properties' => ['rel' => 'stylesheet', 'href' => $header_reserve]];
        }
    }
    // Own links of the user menu, the footer and the header: their clicks are counted like those of
    // the menu (usage statistics), so their keys are noted for this page (see Stats::add())
    if ($is_page) {
        Stats::rememberBarKeys([...($footer['items'] ?? []), ...($header['items'] ?? []), ...($usermenu_items ?? [])]);
    }
    // Quick search (palette.js): its texts, the actions the user may do and the address of tickets
    if ($is_page) {
        $header_tags[] = ['tag' => 'meta', 'properties' => [
            'name'    => 'menumanager-palette',
            'content' => json_encode(MenuHook::paletteSettings(Asset::rootDoc()), JSON_UNESCAPED_UNICODE),
        ]];
    }
    // Descriptions (tooltips) and marks ("New", …) of menu entries: given to the links by menumanager.js
    $extras = $is_page ? MenuHook::extras() : null;
    if ($extras !== null) {
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-extras', 'content' => json_encode($extras, JSON_UNESCAPED_UNICODE)]];
    }
    // Links with "Show QR code" on the page: address of the codes and texts of their dialog (menumanager.js)
    $qr = $is_page ? MenuHook::qrSettings(Asset::rootDoc(), $extras ?? [], [...($footer['items'] ?? []), ...($header['items'] ?? []), ...($usermenu_items ?? [])]) : null;
    if ($qr !== null) {
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-qr', 'content' => json_encode($qr, JSON_UNESCAPED_UNICODE)]];
    }
    // A layout opened in the editor is shown instead of the user's (see MenuHook::setView()): hint
    // at the top of the pages (menumanager.js)
    $view_hint = $is_page ? MenuHook::viewHint(Asset::rootDoc()) : null;
    if ($view_hint !== null) {
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-view', 'content' => json_encode($view_hint, JSON_UNESCAPED_UNICODE)]];
    }
    // The renewed licence key: the browser of an administrator asks developer-labs.com when the
    // server could not for some days (see LicenceRenewal; menumanager.js)
    $renew = $is_page ? LicenceRenewal::browserData(Asset::rootDoc()) : null;
    if ($renew !== null) {
        $header_tags[] = ['tag' => 'meta', 'properties' => ['name' => 'menumanager-renew', 'content' => json_encode($renew, JSON_UNESCAPED_UNICODE)]];
    }
    if ($header_tags !== []) {
        $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager'] = $header_tags;
    }

    // "Recently viewed": GLPI has shown the main tab of an object, or a tab of its own class for
    // types without a main tab such as articles of the knowledge base (see Recent)
    $PLUGIN_HOOKS[Hooks::POST_SHOW_ITEM]['menumanager'] = [Recent::class, 'track'];
    $PLUGIN_HOOKS[Hooks::POST_SHOW_TAB]['menumanager']  = [Recent::class, 'trackTab'];

    // The layouts of a deleted profile and the personal menu of a deleted user are not needed.
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['menumanager'] = [
        Profile::class => [MenuHook::class, 'onProfilePurge'],
        User::class    => [MenuHook::class, 'onUserPurge'],
    ];

    // Right "Menu Manager": tab in the profiles; tab "My menu" in the user's settings.
    Plugin::registerClass(Rights::class, ['addtabon' => [Profile::class, Preference::class]]);
    // Profiles of the simplified interface keep only the rights listed here (Profile::cleanProfile),
    // so the right "Own menu" works for them too.
    if (!in_array(Rights::NAME, Profile::$helpdesk_rights, true)) {
        Profile::$helpdesk_rights[] = Rights::NAME;
    }

    // Setup > Plugins > Menu Manager (the editor is also listed in the Setup menu).
    if (Rights::canRead()) {
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['menumanager'] = 'config';
    }
}

/**
 * @return array<string, mixed>
 */
function plugin_version_menumanager(): array
{
    return [
        'name'         => 'Menu Manager',
        'version'      => PLUGIN_MENUMANAGER_VERSION,
        'author'       => 'Developer Labs LLC & AI',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://developer-labs.com/en/glpi-development/',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_MENUMANAGER_MIN_GLPI,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_menumanager_check_prerequisites(): bool
{
    return true;
}

function plugin_menumanager_check_config(bool $verbose = false): bool
{
    return true;
}
