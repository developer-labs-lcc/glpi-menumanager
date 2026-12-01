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

namespace GlpiPlugin\Menumanager;

use function Safe\preg_match;

/**
 * Builds the menu array GLPI renders from a completed layout (Layout::complete()) and GLPI's
 * own menu. Works on plain arrays only, so it can be tested without GLPI.
 *
 * What GLPI does with the menu array, and why the rules below exist:
 * - menu.html.twig shows each section in array order; a section with entries that have a
 *   "page" becomes a dropdown, a section without such entries a single link ("default").
 * - Html::header() gets the section and entry of the current page ($sector, $item) and reads
 *   $menu[$sector] for the breadcrumbs, for the highlighted section, and
 *   $menu[$sector]['content'][$item] for the buttons of the page ("Add", "Search", templates,
 *   ...). Hidden entries of other pages can be dropped, but the entry of the current page must
 *   stay where GLPI looks for it: it is kept and only hidden with CSS (class "mm-hidden").
 *   When the entry of the current page was moved to another section, the two sections swap
 *   their array keys, so GLPI finds the entry and highlights the section it is in now.
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Entry from Layout
 */
final class MenuRenderer
{
    /** CSS class on the icon of the current page's entry if it is hidden (see menumanager.css). */
    public const HIDDEN_CLASS = 'mm-hidden';

    /** CSS class on the icon of links that open in a new tab (see menumanager.js). */
    public const NEWTAB_CLASS = 'mm-newtab';

    /**
     * Classes on the icon of an entry showing the number of results of its saved search:
     * "mm-count mm-count-<id of the saved search>". menumanager.js loads the numbers after the page
     * (Controller\CountController), so the menu is not slowed down; the name stays unchanged
     * (GLPI recognizes the current entry by its name).
     */
    public const COUNT_CLASS = 'mm-count';

    /** Own links to other websites go through this route (GLPI prefixes every menu link with its path). */
    public const GO_PATH = '/plugins/menumanager/go/';

    /** Page of GLPI showing an embedded website (Controller\ViewController). */
    public const VIEW_PATH = '/plugins/menumanager/view/';

    /**
     * Page of an own link with a text instead of an address (Controller\ViewController::text());
     * menumanager.js shows the text in a dialog instead of opening it.
     */
    public const TEXT_PATH = '/plugins/menumanager/text/';

    /**
     * Parameter added to the link of an entry with page options, e.g. "?mm_view=collapse,noheader".
     * GLPI's pages ignore unknown parameters; the plugin applies the options (MenuHook::getViewOptions()).
     */
    public const VIEW_PARAM = 'mm_view';

    /**
     * Page options: fold the main menu, hide the header, hide GLPI's menu and the extra menu at
     * the edge of the window (like the personal setting, see AutoHide; it wins over "collapse"),
     * hide the footer of the plugin (not built on that page, see setup.php).
     */
    public const VIEW_OPTIONS = ['collapse', 'noheader', 'hidemenus', 'nofooter'];

    /**
     * Separators are menu entries too (GLPI shows only entries with a link), marked by these
     * classes on their icon: menumanager.css draws them as a line or a heading, menumanager.js
     * makes them not clickable.
     */
    /**
     * Class on the icon of a section shown in the side panel (layout option "panel", for users
     * who switched the panel on): panel.js shows a copy of the section in its own panel and
     * panel.css hides it in GLPI's menu where the panel is shown (see Preferences "panel").
     */
    public const PANEL_CLASS = 'mm-panel';

    /** Also on these icons while the user has folded the extra menu (panel.css keeps less room). */
    public const PANEL_FOLDED_CLASS = 'mm-panel-folded';

    /**
     * Class on the icon of a section shown in the footer (Footer): it stays in GLPI's menu (for the
     * breadcrumbs and buttons of its pages) but is hidden there by menumanager.css; menumanager.js
     * copies its entries into the footer, finding it by Footer::sectionClass().
     */
    public const FOOTER_CLASS = 'mm-footer-only';

    /**
     * Class on the icon of a section shown in the user menu (top right; option "in_usermenu"): like
     * FOOTER_CLASS it stays in GLPI's menu, hidden there; menumanager.js copies its entries into the
     * user menu, finding it by Footer::sectionClass().
     */
    public const USERMENU_CLASS = 'mm-usermenu-only';

    /**
     * Class on the icon of a section shown in the header (see Header): like FOOTER_CLASS, it stays
     * in GLPI's menu, hidden there; menumanager.js copies its entries into the header.
     */
    public const HEADER_CLASS = 'mm-header-only';

    /**
     * Prefix of the class marking an entry for the usage statistics ("mm-k-" + CRC32 of the id of
     * the entry, see clickKey()): menumanager.js reports a click on it (Controller\StatsController).
     */
    public const CLICK_CLASS = 'mm-k';

    /** Sections of the user only (favorites, recently viewed): not in the usage statistics. */
    public const PERSONAL_SECTORS = [Favorites::SECTOR_ID, Recent::SECTOR_ID];

    /**
     * Prefix of the class carrying the own text colour of an entry: "mm-fg-" + six hexadecimal
     * digits, e.g. "mm-fg-aa3300" (menumanager.js colours the link of the icon with it).
     */
    public const COLOR_CLASS = 'mm-fg';

    /**
     * Prefix of the class marking an entry with a description, a mark, a keyboard shortcut or a QR code: "mm-x-" + CRC32
     * of its id (see extraKey()). menumanager.js gives the link its tooltip, mark and QR code dialog from the
     * meta tag "menumanager-extras" (MenuHook::extras()).
     */
    public const EXTRA_CLASS = 'mm-x';

    public const SEPARATOR_CLASS = 'mm-separator';
    public const HEADING_CLASS   = 'mm-separator-heading';
    public const SEPARATOR_PAGE  = '/#mm-separator';

    /**
     * @param LayoutData           $layout   completed layout (Layout::complete())
     * @param array<mixed>         $native   GLPI's menu
     * @param string               $language language of the user, e.g. "de_DE"
     * @param array{sector: string, item: string}|null $current section and entry key of the
     *        current page, as passed to Html::header() (null = unknown)
     * @param int|null             $profiles_id profile of the user: own sections and entries limited
     *        to other profiles are left out (null = all shown)
     * @param bool                 $separators false = leave separators out (menu search)
     * @param bool                 $panel    the user shows sections marked "panel" in the side panel
     *        (they get PANEL_CLASS on their icon)
     * @param bool                 $panel_folded the user has folded it (PANEL_FOLDED_CLASS too)
     * @param (callable(string): bool)|null $can_open whether the user may open a page of GLPI chosen
     *        as a target (form, article, document, new ticket; see TargetCatalog::canOpen()): own
     *        links the user may not open are left out, entries of GLPI keep their own page
     *        (null = all shown, e.g. the preview for another profile)
     * @param Audience|null        $audience groups, entity and date of the user: own sections and
     *        entries limited to others are left out (null = not checked)
     * @param bool                 $click_keys mark the entries for the usage statistics (CLICK_CLASS;
     *        not those of the personal sections: favorites, recently viewed)
     *
     * @return array<mixed>
     */
    public static function render(array $layout, array $native, string $language, ?array $current = null, ?int $profiles_id = null, bool $separators = true, ?callable $can_open = null, bool $panel = false, bool $panel_folded = false, ?Audience $audience = null, bool $click_keys = false): array
    {
        $current_sector = $current['sector'] ?? null;
        $current_item   = $current['item'] ?? null;

        $built  = [];   // list of [key, section array, shown, contains current page]
        $target = null; // key of the section that holds the entry of the current page
        // Sections shown in the footer instead of the main menu
        $footer_sectors = array_flip(Footer::sectors($layout['footer'] ?? null));
        $header_sectors = array_flip(Header::sectors($layout['header'] ?? null));

        foreach ($layout['sectors'] as $sector) {
            if ($sector['custom']) {
                $key  = 'mm-' . $sector['id'];
                $base = [
                    'title' => Layout::labelFor($sector, $language, $sector['id']),
                    'icon'  => self::withColorClass($sector['icon'] !== '' ? $sector['icon'] : Layout::SECTOR_ICON, ['color' => $sector['color'] ?? '']),
                    'types' => [],
                ];
                $native_has_pages = false;
            } else {
                $key = $sector['id'];
                $native_sector = is_array($native[$key] ?? null) ? $native[$key] : null;
                if ($native_sector === null) {
                    // Not in the menu of this user (e.g. no right): only shown if entries of
                    // other sections were moved into it.
                    $native_sector = [
                        'title' => $sector['title'] !== '' ? $sector['title'] : $key,
                        'icon'  => $sector['nicon'],
                        'types' => [],
                    ];
                }
                $base = $native_sector;
                unset($base['content']);
                $base['title'] = Layout::labelFor($sector, $language, is_string($base['title'] ?? null) ? $base['title'] : $key);
                if ($sector['icon'] !== '') {
                    $base['icon'] = $sector['icon'];
                }
                // Own text colour of the section
                $base['icon'] = self::withColorClass(is_string($base['icon'] ?? null) ? $base['icon'] : '', ['color' => $sector['color'] ?? '']);
                $native_has_pages = Layout::pageEntries($native_sector) !== [];
            }

            // Shown in the footer, the header and/or the user menu instead of the main menu; a section
            // marked for the extra menu is shown there as well, whatever else is set for it
            $elsewhere = array_filter([
                isset($footer_sectors[$sector['id']]) ? self::FOOTER_CLASS : '',
                isset($header_sectors[$sector['id']]) ? self::HEADER_CLASS : '',
                ($sector['in_usermenu'] ?? false) ? self::USERMENU_CLASS : '',
            ]);
            if ($elsewhere !== []) {
                $base['icon'] = trim((is_string($base['icon'] ?? null) ? $base['icon'] : '') . ' ' . implode(' ', $elsewhere) . ' ' . Footer::sectionClass($sector['id']));
            }
            if ($panel && ($sector['panel'] ?? false)) {
                $base['icon'] = trim((is_string($base['icon'] ?? null) ? $base['icon'] : '') . ' ' . self::PANEL_CLASS . ($panel_folded ? ' ' . self::PANEL_FOLDED_CLASS : ''));
            }

            // An own section limited to other profiles is treated like a hidden one.
            $sector_hidden = $sector['hidden'] || !Layout::isVisibleFor($sector, $profiles_id, $audience);
            // Personal sections are not counted in the statistics
            $count_clicks = $click_keys && !in_array($sector['id'], self::PERSONAL_SECTORS, true);

            $content  = [];
            $visible  = 0;
            $has_current = false;
            foreach ($sector['entries'] as $entry) {
                if ($entry['custom']) {
                    // In a hidden section (or one limited to others) own links are never output: the
                    // section may only stay because it holds the entry of the current page (see below)
                    if ($sector_hidden || $entry['hidden'] || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                        continue;
                    }
                    if (($entry['kind'] ?? 'link') === 'separator') {
                        if ($separators) {
                            $content['mm-' . $entry['id']] = self::separatorItem($entry, $language);
                        }
                        // A separator alone does not make a section visible.
                        continue;
                    }
                    if ($can_open !== null && !$can_open($entry['url'] ?? '')) {
                        continue;
                    }
                    $content['mm-' . $entry['id']] = self::customItem($entry, $language);
                    if ($count_clicks) {
                        $content['mm-' . $entry['id']]['icon'] .= ' ' . self::clickKey($entry['id']);
                    }
                    $visible++;
                    continue;
                }

                $entry_sector = $entry['sector'] ?? '';
                $entry_key    = $entry['key'] ?? '';
                $item = Layout::pageEntries(is_array($native[$entry_sector] ?? null) ? $native[$entry_sector] : [])[$entry_key] ?? null;
                if ($item === null) {
                    continue;
                }
                $is_current = $entry_sector === $current_sector && $entry_key === $current_item;
                // Hidden entries, and all entries of a hidden section, are left out – except the entry of
                // the current page, which GLPI needs for the breadcrumbs and buttons (hidden with CSS)
                if (($entry['hidden'] || $sector_hidden) && !$is_current) {
                    continue;
                }

                $item['title'] = Layout::labelFor($entry, $language, is_string($item['title'] ?? null) ? $item['title'] : $entry_key);
                // Other page of GLPI chosen for the entry (e.g. a saved search), else GLPI's own one
                if (($entry['url'] ?? '') !== '' && ($can_open === null || $can_open($entry['url'] ?? ''))) {
                    $item['page'] = $entry['url'];
                }
                if (is_string($item['page'] ?? null)) {
                    $item['page'] = self::withViewOptions($item['page'], $entry);
                }
                if ($entry['icon'] !== '') {
                    $item['icon'] = $entry['icon'];
                }
                if (($entry['target'] ?? 'self') === 'blank') {
                    $item['icon'] = trim((is_string($item['icon'] ?? null) ? $item['icon'] : '') . ' ' . self::NEWTAB_CLASS);
                }
                $item['icon'] = self::withCountClass(is_string($item['icon'] ?? null) ? $item['icon'] : '', $entry);
                if ($count_clicks) {
                    $item['icon'] = trim($item['icon'] . ' ' . self::clickKey($entry['id']));
                }
                if ($entry['hidden'] || $sector_hidden) {
                    // Also marked in a hidden section, so copies of the menu (quick search, side panel)
                    // leave it out like a hidden entry
                    $item['icon'] = trim((is_string($item['icon'] ?? null) ? $item['icon'] : '') . ' ' . self::HIDDEN_CLASS);
                } else {
                    $visible++;
                }

                // GLPI looks entries up by their key. Two sections of GLPI may use the same key;
                // if both entries end up in one section, the second one gets a longer key.
                $content_key = isset($content[$entry_key]) ? $entry_sector . '-' . $entry_key : $entry_key;
                $content[$content_key] = $item;
                if ($is_current && $content_key === $entry_key) {
                    $target = $key;
                    $has_current = true;
                }
            }

            // Entries without a link of their own carry the buttons of their pages; they stay
            // in their GLPI section and are not shown by GLPI.
            if (!$sector['custom']) {
                foreach (Cast::array(Cast::array($native[$key] ?? null)['content'] ?? null) as $content_key => $item) {
                    if (is_array($item) && !isset($item['page']) && !isset($content[$content_key])) {
                        $content[$content_key] = $item;
                    }
                }
            }
            if ($content !== []) {
                $base['content'] = $content;
            }

            // Link of the section (used when it has no entries, and for the breadcrumbs):
            // GLPI's own one, or the first entry for own sections.
            if (!isset($base['default'])) {
                foreach ($content as $item) {
                    if (is_array($item) && isset($item['page']) && $item['page'] !== self::SEPARATOR_PAGE) {
                        $base['default'] = $item['page'];
                        break;
                    }
                }
            }

            // A section is shown if it has visible entries. Single-link sections of GLPI
            // (e.g. "Home" in the simplified interface) have no entries and are shown as such.
            $is_link = !$sector['custom'] && !$native_has_pages && $visible === 0 && isset($base['default']);
            $shown   = !$sector_hidden && ($visible > 0 || $is_link);
            if ($is_link && !isset($native[$key])) {
                $shown = false;
            }

            $built[] = [$key, $base, $shown, $has_current];
        }

        $menu = [];
        foreach ($built as [$key, $base, $shown, $has_current]) {
            // The section GLPI uses for the current page must stay, even when hidden or empty,
            // so the breadcrumbs and buttons of the page are still found.
            $is_current_sector = $has_current || ($target === null && $key === $current_sector);
            if (!$shown) {
                if (!$is_current_sector) {
                    continue;
                }
                $base['icon'] = trim((is_string($base['icon'] ?? null) ? $base['icon'] : '') . ' ' . self::HIDDEN_CLASS);
            }
            $menu[$key] = $base;
        }

        // Sections GLPI does not show (e.g. "My settings") are kept for the breadcrumbs.
        foreach ($native as $key => $native_sector) {
            if (is_array($native_sector) && !Layout::isDisplayedSector($native_sector) && !isset($menu[$key])) {
                $menu[$key] = $native_sector;
            }
        }

        if ($target !== null && $current_sector !== null && $target !== $current_sector) {
            $menu = self::swapKeys($menu, $target, $current_sector);
        }

        return $menu;
    }

    /**
     * Gives the section $target the key $current (and $current the key $target, if it exists),
     * keeping the order of the array.
     *
     * @param array<mixed> $menu
     *
     * @return array<mixed>
     */
    private static function swapKeys(array $menu, string $target, string $current): array
    {
        $swapped = [];
        foreach ($menu as $key => $value) {
            if ($key === $target) {
                $key = $current;
            } elseif ($key === $current) {
                $key = $target;
            }
            $swapped[$key] = $value;
        }

        return $swapped;
    }

    /**
     * Adds the page options of an entry ("collapse", "noheader", "hidemenus", "nofooter") to the address of a page of GLPI,
     * e.g. "/front/ticket.php" -> "/front/ticket.php?mm_view=collapse,noheader". A "#fragment"
     * stays at the end.
     *
     * @param array{collapse?: bool, noheader?: bool, hidemenus?: bool, nofooter?: bool} $entry
     */
    public static function withViewOptions(string $page, array $entry): string
    {
        $options = array_values(array_filter(self::VIEW_OPTIONS, static fn(string $option): bool => (bool) ($entry[$option] ?? false)));
        // "collapse" and "hidemenus" exclude each other (layouts saved before: hidden menus win)
        if (in_array('hidemenus', $options, true)) {
            $options = array_values(array_diff($options, ['collapse']));
        }
        if ($options === []) {
            return $page;
        }
        $parts    = explode('#', $page, 2);
        $path     = $parts[0];
        $fragment = $parts[1] ?? null;
        $path .= (str_contains($path, '?') ? '&' : '?') . self::VIEW_PARAM . '=' . implode(',', $options);

        return $fragment !== null ? $path . '#' . $fragment : $path;
    }

    /**
     * Class marking an entry for the usage statistics: CLICK_CLASS, "-" and the CRC32 of its id
     * (8 hexadecimal digits; ids of GLPI's entries may contain characters a class cannot have).
     */
    public static function clickKey(string $entry_id): string
    {
        return self::CLICK_CLASS . '-' . self::clickHash($entry_id);
    }

    /**
     * The key of an entry for the usage statistics without the class prefix: the CRC32 of its id
     * (8 hexadecimal digits). The header, the footer and the user menu give it to menumanager.js
     * as "k" of their links (see Footer::render(), UserMenu::render()).
     */
    public static function clickHash(string $entry_id): string
    {
        return hash('crc32b', $entry_id);
    }

    /**
     * Adds the classes for the number of results (COUNT_CLASS) to the icon of an entry that shows it,
     * and the one of its own text colour (see withColorClass()).
     *
     * @param array{id?: string, count?: bool, url?: string, color?: string, description?: string, tag?: string, shortcut?: string, qr?: bool} $entry
     */
    private static function withCountClass(string $icon, array $entry): string
    {
        $search = ($entry['count'] ?? false) ? Layout::savedSearchId($entry['url'] ?? '') : null;

        return self::withColorClass($search !== null ? trim($icon . ' ' . self::COUNT_CLASS . ' ' . self::COUNT_CLASS . '-' . $search) : $icon, $entry);
    }

    /**
     * Icon classes with the class of the own text colour of the entry (COLOR_CLASS), if it has one.
     *
     * @param array{id?: string, color?: string, description?: string, tag?: string, shortcut?: string, qr?: bool, url?: string, text?: string, target?: string} $entry
     */
    private static function withColorClass(string $icon, array $entry): string
    {
        $color = $entry['color'] ?? '';
        $icon  = $color !== '' ? trim($icon . ' ' . self::COLOR_CLASS . '-' . ltrim($color, '#')) : $icon;
        // Description, mark, shortcut, QR code or the real address of another website, an e-mail or
        // a phone link (see directAddress()): found by menumanager.js through this class (see EXTRA_CLASS)
        $direct = self::directAddress($entry) !== '';
        if (($entry['description'] ?? '') !== '' || ($entry['tag'] ?? '') !== '' || ($entry['shortcut'] ?? '') !== '' || ($entry['qr'] ?? false) || $direct) {
            $icon = trim($icon . ' ' . self::extraKey(Cast::string($entry['id'] ?? '')));
        }

        return $icon;
    }

    /**
     * Class marking an entry with a description or a mark: EXTRA_CLASS, "-" and the CRC32 of its id.
     */
    public static function extraKey(string $entry_id): string
    {
        return self::EXTRA_CLASS . '-' . hash('crc32b', $entry_id);
    }

    /**
     * The own text colour carried by icon classes ("#rrggbb"), or ''.
     *
     * @param list<string> $classes
     */
    public static function colorOfClasses(array $classes): string
    {
        foreach ($classes as $class) {
            // "mm-fg-" followed by exactly six hexadecimal digits
            if (preg_match('/^' . self::COLOR_CLASS . '-([0-9a-f]{6})$/', $class, $match) === 1) {
                return '#' . ($match[1] ?? '');
            }
        }

        return '';
    }

    /**
     * Menu entry of a separator: a line, or a heading if it has a name.
     *
     * @param Entry $entry
     *
     * @return array{title: string, page: string, icon: string}
     */
    private static function separatorItem(array $entry, string $language): array
    {
        $title = Layout::labelFor($entry, $language, '');

        return [
            'title' => $title,
            'page'  => self::SEPARATOR_PAGE,
            // A heading can have an own colour (a line has no text to colour)
            'icon'  => $title !== '' ? self::withColorClass(self::SEPARATOR_CLASS . ' ' . self::HEADING_CLASS, $entry) : self::SEPARATOR_CLASS,
        ];
    }

    /**
     * Menu entry of an own link.
     *
     * @param Entry $entry
     *
     * @return array{title: string, page: string, icon: string}
     */
    private static function customItem(array $entry, string $language): array
    {
        $url    = $entry['url'] ?? '';
        $target = $entry['target'] ?? 'self';
        $icon   = $entry['icon'] !== '' ? $entry['icon'] : Layout::DEFAULT_ICON;
        if ($target === 'blank') {
            $icon .= ' ' . self::NEWTAB_CLASS;
        }

        return [
            'title' => Layout::labelFor($entry, $language, $url),
            'page'  => self::pageOf($entry),
            'icon'  => self::withCountClass($icon, $entry),
        ];
    }

    /**
     * The address an own link to another website, an e-mail or a phone link really opens – or ''
     * for every other entry (pages of GLPI, embedded websites, texts) and for addresses with
     * placeholders ({login}, {email}, …): those keep the redirect /go/<id>, which puts the data of the
     * user in only when the link is opened (see Controller\LinkController), so the page never holds
     * them. menumanager.js puts it into the link instead of the redirect, so the browser shows it
     * when the mouse is on the link (e.g. "tel:+41 44 …", not ".../plugins/menumanager/go/c…").
     *
     * @param array{url?: string, text?: string, target?: string} $entry
     */
    public static function directAddress(array $entry): string
    {
        $url = $entry['url'] ?? '';
        if (($entry['text'] ?? '') !== '' || ($entry['target'] ?? 'self') === 'embed' || !Layout::isRedirectUrl($url) || Placeholders::has($url)) {
            return '';
        }

        return $url;
    }

    /**
     * Page an own link opens (without GLPI's path): the page of GLPI with the website embedded,
     * the redirect for other websites, e-mail and phone links, else the page of GLPI with the page
     * options. Also used for the own links of the user menu (see UserMenu).
     *
     * @param Entry $entry
     */
    public static function pageOf(array $entry): string
    {
        $url = $entry['url'] ?? '';
        // A text instead of an address: shown in a dialog (or on its own page)
        if (($entry['text'] ?? '') !== '') {
            return self::TEXT_PATH . $entry['id'];
        }
        if (($entry['target'] ?? 'self') === 'embed') {
            // Page of GLPI with the website in an iframe; the page options apply to it.
            return self::withViewOptions(self::VIEW_PATH . $entry['id'], $entry);
        }
        if (Layout::isRedirectUrl($url)) {
            // Other websites, e-mail and phone links through the redirect (GLPI adds its path to
            // every menu link).
            return self::GO_PATH . $entry['id'];
        }

        // Pages of GLPI directly, with the page options.
        return self::withViewOptions($url, $entry);
    }
}
