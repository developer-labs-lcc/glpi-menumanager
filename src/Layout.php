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
use function Safe\preg_replace;
use function Safe\preg_split;

/**
 * A menu layout: the sections of the main menu in their order, each with its entries in order.
 *
 * Stored as JSON (see LayoutRepository). Structure:
 *
 *     ['sectors' => [
 *         [   // section of GLPI ("assets", "helpdesk", ...) or an own section
 *             'id'      => 'assets',        // GLPI key of the section, or "c..." for an own section
 *             'custom'  => false,           // true = own section
 *             'hidden'  => false,
 *             'label'   => '',              // own name for all languages ('' = name of GLPI)
 *             'labels'  => ['de_DE' => ''], // own name per language (wins over "label")
 *             'icon'    => '',              // own icon (Tabler classes, '' = icon of GLPI)
 *             'title'   => 'Assets',        // name and icon of GLPI when saved, shown in the editor
 *             'nicon'   => 'ti ti-package', //   if the section is not available
 *             'profiles' => [],             // own sections: only for these profiles ([] = all)
 *             'groups'   => [3],            // own sections: only for these groups (only stored
 *             'entities' => [0],            //   when set), entities (with their sub-entities)
 *             'from' => '2027-01-01', 'until' => '2027-01-31', // and dates (each optional)
 *             'users' => ['jdoe'], 'not_users' => ['guest'], // only for / not for these logins
 *             'right' => 'change:4',        // only for users with this right of GLPI (name:bit)
 *             'required' => true,           // shared layouts: added to own menus that lack it
 *             'lost_profiles' => ['Support'], // imported: it was limited to these profiles, none of
 *                                           //   them exists here (hidden; only stored without
 *                                           //   "profiles", see Transfer::adapt())
 *             'panel'   => true,           // shown in the side panel (users who switched it on;
 *                                           //   only stored when true)
 *             'entries' => [
 *                 [   // menu entry of GLPI, identified by its section and key in GLPI's menu
 *                     'id' => 'assets/computer', 'custom' => false,
 *                     'sector' => 'assets', 'key' => 'computer',
 *                     'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '',
 *                     'title' => 'Computers', 'nicon' => 'ti ti-device-laptop',
 *                     'collapse' => false,             // fold the main menu on its page
 *                     'noheader' => false,             // hide the header on its page
 *                     'hidemenus' => false,            // hide GLPI's menu and the extra menu at the
 *                                                      //   edge of the window on its page (see AutoHide)
 *                     'nofooter' => true,              // hide the footer of the plugin on its page
 *                                                      //   (only stored when set)
 *                     'url' => '',                     // other page of GLPI ('' = GLPI's page),
 *                                                      //   e.g. a saved search
 *                     'target' => 'self',              // "self" or "blank" (new tab)
 *                     'count' => false,                // show the number of results (saved
 *                                                      //   searches only)
 *                     'color' => '#aa3300',            // own text colour (only stored when set;
 *                                                      //   also for own links and headings)
 *                     'description' => 'Order hardware', // tooltip of the entry (only stored when set)
 *                     'shortcut' => 'h',               // opened with Alt+Shift+H (only stored when set)
 *                     'home' => true,                  // start page: opened after the login (one entry per layout)
 *                     'tag' => 'New', 'tag_until' => '2027-01-31', // short mark next to the name,
 *                                                      //   until a day (each only stored when set)
 *                 ],
 *                 [   // own link
 *                     'id' => 'c1a2b3c4', 'custom' => true, 'kind' => 'link', 'hidden' => false,
 *                     'label' => 'Wiki', 'labels' => [], 'icon' => 'ti ti-book',
 *                     'url' => 'https://wiki.example.com', // or "/page" of GLPI (also a target
 *                                                       //   chosen in GLPI, see LinkTargets),
 *                                                       //   "mailto:…" or "tel:…"
 *                     'target' => 'embed',              // "self", "blank" (new tab) or "embed"
 *                     'bar' => true,                    // embedded: show the line with "Open in a new
 *                                                       //   tab" and "Edit menu entry"
 *                     'icon_only' => true,              // in the header or footer: only the icon, the
 *                                                       //   name as tooltip (only stored when set; also
 *                                                       //   for sections and breadcrumbs there, see
 *                                                       //   Footer::canBeIconOnly())
 *                     'notitle' => true,                // a text link: its dialog without a title
 *                                                       //   (only stored when chosen; unset: as
 *                                                       //   "icon_only", see ViewController::text())
 *                     'qr' => true,                     // other websites, e-mail and phone links: a
 *                                                       //   button next to the link shows the QR
 *                                                       //   code of the address (only stored when
 *                                                       //   set, see QrCode)
 *                     'collapse' => false, 'noheader' => false, 'hidemenus' => false,
 *                     'profiles' => [4, 7],             // only for these profiles ([] = all)
 *                     'groups' => [], 'entities' => [], 'from' => '', 'until' => '', // as above
 *                 ],
 *                 [   // separator: a line, or a heading if it has a name
 *                     'id' => 'c5d6e7f8', 'custom' => true, 'kind' => 'separator', 'hidden' => false,
 *                     'label' => 'Software', 'labels' => [], 'profiles' => [], ...
 *                 ],
 *             ],
 *         ],
 *     ]]
 *
 * Own links open in the same tab, in a new tab, or – for other websites – embedded in a page of
 * GLPI (iframe, see Controller\ViewController). "collapse", "noheader", "hidemenus" and "nofooter" apply to the page of
 * GLPI the entry opens (also the page with the embedded website), see MenuRenderer::VIEW_PARAM.
 *
 * An entry of GLPI can also open another page of this GLPI ("url", e.g. a saved search) and open
 * in a new tab. Own links to other websites may contain placeholders for the data of the user
 * (see Placeholders).
 *
 * An entry of GLPI can be placed in any section; it is identified by the section it has in
 * GLPI's menu ("sector") and its key there. Sections and entries of GLPI that are not in the
 * layout (for example from a plugin installed later) are added at the end by complete(), which
 * marks them "isnew" (shown in the editor until the layout is saved again).
 *
 * Own sections, links and separators can be limited to some profiles ("profiles"), groups
 * ("groups"), entities ("entities", including their sub-entities) and a period ("from", "until"),
 * so one layout can still differ per profile, team or customer, and a link can show for a while
 * only. The limits combine: a user must match each one that is set (see isVisibleFor()).
 *
 * "appearance" (optional): the appearance of the menus for this layout (see Appearance).
 *
 * @phpstan-import-type Settings from Appearance as AppearanceSettings
 * @phpstan-type Labels array<string, string>
 * @phpstan-type Entry array{id: string, custom: bool, hidden: bool, label: string, labels: Labels, icon: string, collapse: bool, noheader: bool, hidemenus: bool, nofooter?: bool, count?: bool, sector?: string, key?: string, title?: string, nicon?: string, kind?: string, url?: string, text?: string, html?: bool, target?: string, bar?: bool, npage?: string, color?: string, description?: string, shortcut?: string, home?: bool, tag?: string, tag_until?: string, icon_only?: bool, notitle?: bool, qr?: bool, profiles?: list<int>, groups?: list<int>, entities?: list<int>, from?: string, until?: string, users?: list<string>, not_users?: list<string>, right?: string, required?: bool, lost_profiles?: list<string>, available?: bool, isnew?: bool}
 * @phpstan-type Sector array{id: string, custom: bool, hidden: bool, label: string, labels: Labels, icon: string, title: string, nicon: string, entries: list<Entry>, profiles?: list<int>, groups?: list<int>, entities?: list<int>, from?: string, until?: string, users?: list<string>, not_users?: list<string>, right?: string, required?: bool, lost_profiles?: list<string>, color?: string, panel?: bool, in_usermenu?: bool, available?: bool, linkonly?: bool, isnew?: bool}
 * @phpstan-type FooterData array{hidden: bool, fixed: bool, align: string, entries: list<Entry>, full?: bool}
 * @phpstan-type HeaderData array{hidden: bool, fixed: bool, align: string, entries: list<Entry>, full?: bool, hide_glpi: bool, search_expand?: bool}
 * @phpstan-type LayoutData array{sectors: list<Sector>, usermenu?: list<Entry>, footer?: FooterData, header?: HeaderData, appearance?: array<string, mixed>}
 */
final class Layout
{
    public const MAX_SECTORS   = 50;
    public const MAX_ENTRIES   = 300;
    public const MAX_LABEL     = 100;
    public const MAX_URL       = 2000;
    /** Most logins in the lists of users an own section, link or separator is limited to. */
    public const MAX_USERS = 200;
    /** Most names in the marker "lost_profiles" (profiles not found on import, see Transfer::adapt()). */
    public const MAX_LOST_PROFILES = 50;

    /**
     * Levels of a right of GLPI an own section, link or separator can require ("right" =>
     * "<name of the right>:<bit>", e.g. "change:4"): READ, UPDATE, CREATE, DELETE, PURGE.
     */
    public const RIGHT_LEVELS = [1, 2, 4, 8, 16];

    public const MAX_DESCRIPTION = 200;
    public const MAX_TAG         = 20;

    /** Longest text of an own link shown in a dialog instead of opening an address (characters). */
    public const MAX_TEXT = 5000;

    /** Longest formatted text (HTML, see HtmlText) of such a link (characters of HTML). */
    public const MAX_HTML = 20000;
    public const DEFAULT_ICON  = 'ti ti-link';
    public const SECTOR_ICON   = 'ti ti-folder';

    /**
     * Entry of the editor itself (added by MenuHook::addOwnEntry() to "Setup"). It always opens the
     * editor (no other page, see sanitize()). It can be hidden like any entry: the editor stays
     * reachable through its symbol next to "Collapse menu" (menumanager.js, panel.js) and through
     * Setup > Plugins.
     */
    public const EDITOR_ENTRY_ID = 'config/menumanager';

    /** How own links open: same tab, new tab, or embedded in a page of GLPI (other websites only). */
    public const TARGETS = ['self', 'blank', 'embed'];

    /** Kinds of own entries: a link, or a separator (a line, or a heading if it has a name). */
    public const KINDS = ['link', 'separator'];

    /**
     * Ids of own sections and links: "c" followed by 4 to 20 lowercase letters or digits,
     * e.g. "c8k2m9x1" (generated by the editor).
     */
    public const CUSTOM_ID_PATTERN = '/^c[a-z0-9]{4,20}$/D';

    /** The parts of a layout that can be copied on their own (see withParts()). */
    public const PARTS = ['sectors', 'usermenu', 'header', 'footer', 'appearance'];

    /**
     * Turns any decoded JSON value into a valid layout. Unknown fields are dropped, texts are
     * cleaned and shortened, invalid entries are left out. Never throws.
     *
     * @return LayoutData
     */
    public static function sanitize(mixed $data): array
    {
        $sectors = [];
        $seen_sectors = [];
        $seen_entries = [];
        $has_home = false;
        $raw_sectors = is_array($data) && is_array($data['sectors'] ?? null) ? $data['sectors'] : [];

        foreach ($raw_sectors as $raw) {
            if (!is_array($raw) || count($sectors) >= self::MAX_SECTORS) {
                continue;
            }
            $custom = (bool) ($raw['custom'] ?? false);
            $id     = self::sanitizeKey($raw['id'] ?? '');
            if ($id === '' || ($custom && preg_match(self::CUSTOM_ID_PATTERN, $id) !== 1) || isset($seen_sectors[$id])) {
                continue;
            }
            $seen_sectors[$id] = true;

            $sector = [
                'id'      => $id,
                'custom'  => $custom,
                'hidden'  => (bool) ($raw['hidden'] ?? false),
                'label'   => self::sanitizeLabel($raw['label'] ?? ''),
                'labels'  => self::sanitizeLabels($raw['labels'] ?? []),
                'icon'    => self::sanitizeIcon($raw['icon'] ?? ''),
                'title'   => $custom ? '' : self::sanitizeLabel($raw['title'] ?? ''),
                'nicon'   => $custom ? '' : self::sanitizeIcon($raw['nicon'] ?? ''),
                'entries' => [],
            ];
            if ($custom) {
                $sector['profiles'] = self::sanitizeProfiles($raw['profiles'] ?? []);
                $sector += self::sanitizeLimits($raw);
            }
            // Own text colour of the section (its name in the menu)
            $sector += self::sanitizeColor($raw);
            // Shown in the side panel for users who switched it on (see MenuRenderer::PANEL_CLASS);
            // only stored when set, so layouts without the panel stay as they were
            if ((bool) ($raw['panel'] ?? false)) {
                $sector['panel'] = true;
            }
            // Shown in the user menu (top right) instead of the main menu (see MenuRenderer::USERMENU_CLASS)
            if ((bool) ($raw['in_usermenu'] ?? false)) {
                $sector['in_usermenu'] = true;
            }
            // An own section needs a name, otherwise it would be an empty heading.
            if ($custom && $sector['label'] === '' && array_filter($sector['labels']) === []) {
                continue;
            }

            /** @var list<Entry> $entries */
            $entries = [];
            foreach (is_array($raw['entries'] ?? null) ? $raw['entries'] : [] as $raw_entry) {
                if (count($entries) >= self::MAX_ENTRIES) {
                    break;
                }
                $entry = is_array($raw_entry) ? self::sanitizeEntry($raw_entry) : null;
                if ($entry === null || isset($seen_entries[$entry['id']])) {
                    continue;
                }
                // Only one start page per layout: the first one
                if (isset($entry['home'])) {
                    if ($has_home) {
                        unset($entry['home']);
                    }
                    $has_home = true;
                }
                $seen_entries[$entry['id']] = true;
                $entries[] = $entry;
            }
            $sector['entries'] = $entries;
            $sectors[] = self::keepEditorReachable($sector);
        }

        // The user menu (top right, see UserMenu): only stored when it was changed
        $usermenu = UserMenu::sanitize(is_array($data) ? ($data['usermenu'] ?? null) : null, $seen_entries);
        // The footer (see Footer): only stored when there is one
        $footer = Footer::sanitize(is_array($data) ? ($data['footer'] ?? null) : null, $seen_entries);
        // The header (see Header): likewise
        $header = Header::sanitize(is_array($data) ? ($data['header'] ?? null) : null, $seen_entries);

        // The appearance of the menus (see Appearance): only stored when the layout has an own one
        // for at least one part; without, it comes from the next level (see
        // LayoutRepository::findAppearance())
        $appearance = [];
        if (is_array($data) && is_array($data['appearance'] ?? null)) {
            $clean = Appearance::sanitize($data['appearance']);
            if (count($clean['inherit']) < count(Appearance::PARTS)) {
                $appearance = ['appearance' => $clean];
            }
        }

        return ['sectors' => $sectors] + ($usermenu !== [] ? ['usermenu' => $usermenu] : []) + ($footer !== null ? ['footer' => $footer] : [])
            + ($header !== null ? ['header' => $header] : []) + $appearance;
    }

    /**
     * The entry of the editor (EDITOR_ENTRY_ID) always opens the editor: no other page. Applied to
     * every layout that is sanitized, so also to imported files, restored versions and changed
     * requests.
     *
     * @param Sector $sector
     *
     * @return Sector
     */
    private static function keepEditorReachable(array $sector): array
    {
        foreach ($sector['entries'] as $e => $entry) {
            if ($entry['id'] !== self::EDITOR_ENTRY_ID) {
                continue;
            }
            $sector['entries'][$e]['url'] = '';
        }

        return $sector;
    }

    /**
     * The layout $target with the parts $parts (of PARTS) of the layout $source ("Copy to …"); a part
     * $source does not have goes in $target too. An own entry has one id in the whole layout: own
     * entries of the copied parts whose id the remaining parts use get a new id, else cleaning the
     * layout would drop them.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     * @param list<string>         $parts
     *
     * @return LayoutData
     */
    public static function withParts(array $target, array $source, array $parts): array
    {
        // Own sections of both layouts (before the merge): the footer and the header may refer to
        // them ("section" entries, see Footer::SECTION_KIND)
        $own_sections = self::ownSectionIds($target['sectors'] ?? null) + self::ownSectionIds($source['sectors'] ?? null);
        $taken = [];
        foreach (array_diff(self::PARTS, $parts) as $part) {
            self::renewOwnIds($target[$part] ?? null, $taken, false);
        }
        foreach ($parts as $part) {
            if (array_key_exists($part, $source)) {
                $target[$part] = self::renewOwnIds($source[$part], $taken, true);
            } else {
                unset($target[$part]);
            }
        }
        // A footer or header entry standing for an own section the merged layout does not have (e.g.
        // only the footer was copied, its section stayed in the source) would show nothing: dropped.
        // Sections of GLPI stay, even if not stored: Layout::complete() adds them back.
        $sectors = array_flip(array_keys(self::ownSectionIds($target['sectors'] ?? null)));
        foreach (['footer', 'header'] as $bar) {
            if (!is_array($target[$bar] ?? null) || !is_array($target[$bar]['entries'] ?? null)) {
                continue;
            }
            $target[$bar]['entries'] = array_values(array_filter($target[$bar]['entries'], static function (mixed $entry) use ($own_sections, $sectors): bool {
                if (!is_array($entry) || ($entry['kind'] ?? '') !== Footer::SECTION_KIND) {
                    return true;
                }
                $key = Cast::string($entry['key'] ?? '');

                return !isset($own_sections[$key]) || isset($sectors[$key]);
            }));
        }

        return self::sanitize($target);
    }

    /**
     * Ids of the own sections in (unchecked) sections of a layout.
     *
     * @return array<string, true>
     */
    private static function ownSectionIds(mixed $sectors): array
    {
        $ids = [];
        foreach (Cast::array($sectors) as $sector) {
            if (is_array($sector) && ($sector['custom'] ?? false) === true && is_string($sector['id'] ?? null)) {
                $ids[$sector['id']] = true;
            }
        }

        return $ids;
    }

    /**
     * Goes through a part of a layout and notes the ids of its own entries in $taken; with $renew an
     * entry whose id is noted already gets a new one. Own sections (they have "entries") keep theirs:
     * the header and the footer refer to them.
     *
     * @param array<string, true> $taken
     */
    private static function renewOwnIds(mixed $value, array &$taken, bool $renew): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (($value['custom'] ?? false) === true && !isset($value['entries']) && is_string($value['id'] ?? null)) {
            while ($renew && isset($taken[$value['id']])) {
                $value['id'] = 'c' . substr(bin2hex(random_bytes(8)), 0, 10);
            }
            $taken[$value['id']] = true;

            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::renewOwnIds($item, $taken, $renew);
        }

        return $value;
    }

    /**
     * @param array<mixed> $raw
     *
     * @return Entry|null
     */
    public static function sanitizeEntry(array $raw): ?array
    {
        $entry = self::sanitizeEntryAll($raw);
        // "nofooter" (hide the footer on the page the entry opens) is only stored when set: layouts
        // saved before it existed stay the same
        if ($entry !== null && !($entry['nofooter'] ?? false)) {
            unset($entry['nofooter']);
        }

        return $entry;
    }

    /**
     * sanitizeEntry() with "nofooter" in every entry (true or false).
     *
     * @param array<mixed> $raw
     *
     * @return Entry|null
     */
    private static function sanitizeEntryAll(array $raw): ?array
    {
        $common = [
            'hidden' => (bool) ($raw['hidden'] ?? false),
            'label'  => self::sanitizeLabel($raw['label'] ?? ''),
            'labels' => self::sanitizeLabels($raw['labels'] ?? []),
            'icon'   => self::sanitizeIcon($raw['icon'] ?? ''),
            // Options for the page of GLPI the entry opens: fold the main menu, hide the header,
            // hide GLPI's menu and the extra menu at the edge of the window (see AutoHide), hide
            // the footer of the plugin ("collapse" and "hidemenus" exclude each other: hidden menus win)
            'collapse' => (bool) ($raw['collapse'] ?? false) && !(bool) ($raw['hidemenus'] ?? false),
            'noheader' => (bool) ($raw['noheader'] ?? false),
            'hidemenus' => (bool) ($raw['hidemenus'] ?? false),
            'nofooter' => (bool) ($raw['nofooter'] ?? false),
            // Number of results of the saved search the entry opens, shown next to its name
            // (only kept for links to a saved search, see below)
            'count'    => (bool) ($raw['count'] ?? false),
        ];

        if ((bool) ($raw['custom'] ?? false)) {
            $id   = self::sanitizeKey($raw['id'] ?? '');
            $kind = in_array($raw['kind'] ?? 'link', self::KINDS, true) ? (string) ($raw['kind'] ?? 'link') : 'link';
            if (preg_match(self::CUSTOM_ID_PATTERN, $id) !== 1) {
                return null;
            }
            $profiles = self::sanitizeProfiles($raw['profiles'] ?? []);

            // Separator: no address, icon or page options; the name is optional (line without).
            if ($kind === 'separator') {
                return ['id' => $id, 'custom' => true, 'kind' => 'separator'] + array_merge($common, [
                    'icon'     => '',
                    'collapse' => false,
                    'noheader' => false,
                    'hidemenus' => false,
                    'nofooter' => false,
                    'count'    => false,
                ]) + ['profiles' => $profiles] + self::sanitizeLimits($raw) + self::sanitizeColor($raw);
            }

            $url = self::sanitizeUrl($raw['url'] ?? '');
            $has_label = $common['label'] !== '' || array_filter($common['labels']) !== [];
            // Instead of an address: a text shown in a dialog (see Controller\ViewController::text()),
            // plain or formatted (HTML, cleaned by HtmlText)
            $html = (bool) ($raw['html'] ?? false);
            $text = $html ? HtmlText::sanitize($raw['text'] ?? '', self::MAX_HTML) : self::sanitizeMultilineText($raw['text'] ?? '', self::MAX_TEXT);
            if ($text !== '' && $has_label) {
                // No page is opened: no page options, no number of results
                $common['collapse'] = false;
                $common['noheader'] = false;
                $common['hidemenus'] = false;
                $common['nofooter'] = false;
                $common['count']    = false;

                return ['id' => $id, 'custom' => true, 'kind' => 'link'] + $common + [
                    'url'      => '',
                    'text'     => $text,
                ] + ($html ? ['html' => true] : [])
                // Dialog without a title: only stored when chosen in the editor (true or false); without
                // it the dialog follows "icon only" of the link (see ViewController::text())
                + (array_key_exists('notitle', $raw) ? ['notitle' => (bool) $raw['notitle']] : []) + [
                    'target'   => 'self',
                    'bar'      => true,
                    'profiles' => $profiles,
                ] + self::sanitizeLimits($raw) + self::sanitizeColor($raw) + self::sanitizeExtras($raw);
            }
            if ($url === '' || !$has_label) {
                return null;
            }

            // Layouts of the first test builds had "newtab" (true = new tab) instead of "target".
            $target = is_string($raw['target'] ?? null) ? $raw['target'] : ((bool) ($raw['newtab'] ?? false) ? 'blank' : 'self');
            if (!in_array($target, self::TARGETS, true)) {
                $target = 'self';
            }
            // Only other websites are embedded; pages of GLPI open in GLPI anyway. E-mail and
            // phone links open another program: always "same tab" (a new tab would stay empty).
            if (($target === 'embed' && !self::isExternalUrl($url)) || self::isAppUrl($url)) {
                $target = 'self';
            }
            // Page options only apply to a page shown in GLPI (not to e-mail, phone or a download)
            if (self::isAppUrl($url) || !LinkTargets::hasPage($url)) {
                $common['collapse'] = false;
                $common['noheader'] = false;
                $common['hidemenus'] = false;
                $common['nofooter'] = false;
            }

            $common['count'] = $common['count'] && self::savedSearchId($url) !== null;

            return ['id' => $id, 'custom' => true, 'kind' => 'link'] + $common + [
                'url'      => $url,
                'target'   => $target,
                // Embedded websites: the line above them with "Open in a new tab" and "Edit menu
                // entry" (see templates/view.html.twig); shown unless switched off
                'bar'      => (bool) ($raw['bar'] ?? true),
            ]
            // "Show QR code": a button next to the link shows the QR code of the address (see
            // QrCode, menumanager.js); only for other websites, e-mail and phone links (a page of
            // GLPI cannot be opened on a phone this way), only stored when switched on
            + ((bool) ($raw['qr'] ?? false) && self::isRedirectUrl($url) ? ['qr' => true] : []) + [
                'profiles' => $profiles,
            ] + self::sanitizeLimits($raw) + self::sanitizeColor($raw) + self::sanitizeExtras($raw);
        }

        $sector = self::sanitizeKey($raw['sector'] ?? '');
        $key    = self::sanitizeKey($raw['key'] ?? '');
        if ($sector === '' || $key === '') {
            return null;
        }

        // Other target of an entry of GLPI: only a page of this GLPI (e.g. a saved search or a
        // filtered list), never another website – the entry keeps its place in GLPI's menu, and
        // its pages their breadcrumbs and buttons.
        $url = self::sanitizeUrl($raw['url'] ?? '');
        if (self::isExternalUrl($url) || self::isAppUrl($url)) {
            $url = '';
        }
        if (!LinkTargets::hasPage($url)) {
            $common['collapse'] = false;
            $common['noheader'] = false;
            $common['hidemenus'] = false;
            $common['nofooter'] = false;
        }
        $target = ($raw['target'] ?? 'self') === 'blank' ? 'blank' : 'self';
        $common['count'] = $common['count'] && self::savedSearchId($url) !== null;

        return ['id' => self::entryId($sector, $key), 'custom' => false] + $common + [
            'sector' => $sector,
            'key'    => $key,
            'title'  => self::sanitizeLabel($raw['title'] ?? ''),
            'nicon'  => self::sanitizeIcon($raw['nicon'] ?? ''),
            'url'    => $url,
            'target' => $target,
        ] + self::sanitizeColor($raw) + self::sanitizeExtras($raw);
    }

    /**
     * Description (tooltip) and mark of an entry ("New", "Beta", …, optionally until a day): plain
     * text like names, each only returned when set.
     *
     * @param array<mixed> $raw
     *
     * @return array{description?: string, shortcut?: string, home?: bool, tag?: string, tag_until?: string}
     */
    private static function sanitizeExtras(array $raw): array
    {
        $extras = [];
        $description = self::sanitizeText($raw['description'] ?? '', self::MAX_DESCRIPTION);
        if ($description !== '') {
            $extras['description'] = $description;
        }
        // Start page: opened after the login (see MenuHook::homeAfterLogin(); one per layout, see sanitize())
        if ((bool) ($raw['home'] ?? false)) {
            $extras['home'] = true;
        }
        // Keyboard shortcut: one letter or digit, opened with Alt+Shift+it (menumanager.js)
        $shortcut = is_string($raw['shortcut'] ?? null) ? strtolower(trim($raw['shortcut'])) : '';
        // ^[a-z0-9]$ = exactly one lowercase letter or digit
        if (preg_match('/^[a-z0-9]$/D', $shortcut) === 1) {
            $extras['shortcut'] = $shortcut;
        }
        $tag = self::sanitizeText($raw['tag'] ?? '', self::MAX_TAG);
        if ($tag !== '') {
            $extras['tag'] = $tag;
            // The last day it is shown (a mark without text has no end)
            $until = self::sanitizeDate($raw['tag_until'] ?? '');
            if ($until !== '') {
                $extras['tag_until'] = $until;
            }
        }

        return $extras;
    }

    /**
     * Own text colour of an entry ("#rrggbb", lowercase; see Appearance::color()). Only returned when
     * set, so layouts without colours stay as they were.
     *
     * @param array<mixed> $raw
     *
     * @return array{color?: string}
     */
    private static function sanitizeColor(array $raw): array
    {
        $color = Appearance::color($raw['color'] ?? '');

        return $color !== '' ? ['color' => $color] : [];
    }

    /**
     * Profiles an own section, link or separator is limited to: ids of profiles, unique and
     * sorted. Empty = all profiles.
     *
     * @return list<int>
     */
    public static function sanitizeProfiles(mixed $value): array
    {
        $profiles = [];
        foreach (is_array($value) ? $value : [] as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $profiles[(int) $id] = (int) $id;
            }
        }
        ksort($profiles);

        return array_values($profiles);
    }

    /**
     * The other limits of an own section, link or separator: groups, entities (ids; the root
     * entity has id 0) and the period ("YYYY-MM-DD", each end optional). Only set ones are
     * returned, so layouts without them stay as they were.
     *
     * @param array<mixed> $raw
     *
     * Also the users (logins, lowercase, unique and sorted; "users": only for them, "not_users": not
     * for them) and a right of GLPI the user must have ("right": "<name>:<bit>").
     *
     * @return array{groups?: list<int>, entities?: list<int>, from?: string, until?: string, users?: list<string>, not_users?: list<string>, right?: string, required?: bool, lost_profiles?: list<string>}
     */
    private static function sanitizeLimits(array $raw): array
    {
        $limits = [];
        $groups = self::sanitizeProfiles($raw['groups'] ?? []);
        if ($groups !== []) {
            $limits['groups'] = $groups;
        }
        $entities = [];
        foreach (is_array($raw['entities'] ?? null) ? $raw['entities'] : [] as $id) {
            if (is_numeric($id) && (int) $id >= 0) {
                $entities[(int) $id] = (int) $id;
            }
        }
        if ($entities !== []) {
            ksort($entities);
            $limits['entities'] = array_values($entities);
        }
        foreach (['from', 'until'] as $end) {
            $date = self::sanitizeDate($raw[$end] ?? '');
            if ($date !== '') {
                $limits[$end] = $date;
            }
        }
        foreach (['users', 'not_users'] as $kind) {
            $logins = self::sanitizeLogins($raw[$kind] ?? []);
            if ($logins !== []) {
                $limits[$kind] = $logins;
            }
        }
        $right = self::sanitizeRight($raw['right'] ?? '');
        if ($right !== '') {
            $limits['right'] = $right;
        }
        // Required in own menus: added to the own menus of the users it applies to (see withRequired())
        if ((bool) ($raw['required'] ?? false)) {
            $limits['required'] = true;
        }
        // Names of the profiles it was limited to before an import found none of them (see
        // Transfer::adapt()). Only kept while it is limited to no profile: choosing profiles again
        // ends the marker (the editor removes it too)
        $lost = self::sanitizeProfiles($raw['profiles'] ?? []) === [] ? self::sanitizeLostProfiles($raw['lost_profiles'] ?? []) : [];
        if ($lost !== []) {
            $limits['lost_profiles'] = $lost;
        }

        return $limits;
    }

    /**
     * Names of profiles in the marker "lost_profiles": plain names (see sanitizeLabel()), unique, in
     * their order, without empty ones; at most MAX_LOST_PROFILES.
     *
     * @return list<string>
     */
    public static function sanitizeLostProfiles(mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [] as $name) {
            $name = self::sanitizeLabel($name);
            if ($name !== '') {
                $names[$name] = $name;
            }
        }

        return array_slice(array_values($names), 0, self::MAX_LOST_PROFILES);
    }

    /**
     * Logins of GLPI: lowercase (GLPI does not tell them apart by case), unique, sorted, without
     * control characters or empty ones; at most MAX_USERS.
     *
     * @return list<string>
     */
    public static function sanitizeLogins(mixed $value): array
    {
        $logins = [];
        foreach (is_array($value) ? $value : [] as $login) {
            $login = mb_strtolower(self::sanitizeKey($login));
            if ($login !== '') {
                $logins[$login] = $login;
            }
        }
        ksort($logins, SORT_STRING);

        return array_slice(array_values($logins), 0, self::MAX_USERS);
    }

    /**
     * A right of GLPI with its level, "<name>:<bit>" (name: lowercase letters, digits and "_", as
     * the rights of GLPI and its plugins, e.g. "change", "plugin_example"; bit: one of
     * RIGHT_LEVELS), or ''.
     */
    public static function sanitizeRight(mixed $value): string
    {
        // ^([a-z0-9_]{1,100}) = the name of the right, ":", (\d+) = the bit
        if (!is_string($value) || preg_match('/^([a-z0-9_]{1,100}):(\d+)$/D', $value, $match) !== 1) {
            return '';
        }

        return in_array((int) ($match[2] ?? 0), self::RIGHT_LEVELS, true) ? $value : '';
    }

    /**
     * A date "YYYY-MM-DD" that exists, or ''.
     */
    public static function sanitizeDate(mixed $value): string
    {
        // Four digits, dash, two digits, dash, two digits, e.g. "2027-01-31"
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return '';
        }
        [$year, $month, $day] = array_map(intval(...), explode('-', $value));

        return checkdate($month, $day, $year) ? $value : '';
    }

    /**
     * Whether a section or entry is shown to a user of the profile: own ones only if they are not
     * limited to other profiles (null = no profile known, everything is shown). With $audience
     * also the other limits (see Audience): one of the user's groups, the active entity or one
     * above it, the user's login in "users" and not in "not_users", the right of GLPI ("right"),
     * today within the period. Without it (or for what it does not know) they are not checked.
     *
     * @param array{profiles?: list<int>, groups?: list<int>, entities?: list<int>, from?: string, until?: string, users?: list<string>, not_users?: list<string>, right?: string} $node
     */
    public static function isVisibleFor(array $node, ?int $profiles_id, ?Audience $audience = null): bool
    {
        return self::hiddenReasons($node, $profiles_id, $audience, false) === [];
    }

    /**
     * Why a section or entry is not shown to a user (the rules of isVisibleFor(), which asks this
     * function – one copy of the rules for the menu and for "Who sees it?", see Explain): a list of
     * reasons, empty when it is visible. Each reason: "code" (the limit: "profiles", "groups",
     * "entities", "users", "not_users", "right", "from", "until") and "value" (what the limit holds:
     * the ids or logins, the right "<name>:<bit>" or the day). With $all false only the first reason
     * is returned (enough for isVisibleFor(), and cheaper).
     *
     * @param array{profiles?: list<int>, groups?: list<int>, entities?: list<int>, from?: string, until?: string, users?: list<string>, not_users?: list<string>, right?: string} $node
     *
     * @return list<array{code: string, value: list<int>|list<string>|string}>
     */
    public static function hiddenReasons(array $node, ?int $profiles_id, ?Audience $audience = null, bool $all = true): array
    {
        $reasons = [];
        $profiles = $node['profiles'] ?? [];
        if ($profiles_id !== null && $profiles !== [] && !in_array($profiles_id, $profiles, true)) {
            $reasons[] = ['code' => 'profiles', 'value' => $profiles];
            if (!$all) {
                return $reasons;
            }
        }
        if ($audience === null) {
            return $reasons;
        }
        $groups = $node['groups'] ?? [];
        if ($audience->groups !== null && $groups !== [] && array_intersect($groups, $audience->groups) === []) {
            $reasons[] = ['code' => 'groups', 'value' => $groups];
        }
        $entities = $node['entities'] ?? [];
        if ($audience->entities !== null && $entities !== [] && array_intersect($entities, $audience->entities) === []) {
            $reasons[] = ['code' => 'entities', 'value' => $entities];
        }
        // Only for some users, or not for some (logins, lowercase)
        if ($audience->login !== null) {
            if (($node['users'] ?? []) !== [] && !in_array($audience->login, $node['users'] ?? [], true)) {
                $reasons[] = ['code' => 'users', 'value' => $node['users'] ?? []];
            }
            if (in_array($audience->login, $node['not_users'] ?? [], true)) {
                $reasons[] = ['code' => 'not_users', 'value' => [$audience->login]];
            }
        }
        // A right of GLPI the user must have ("<name>:<bit>")
        if ($audience->has_right !== null && ($node['right'] ?? '') !== '') {
            [$right, $bit] = explode(':', $node['right'] ?? '');
            if (!($audience->has_right)($right, (int) $bit)) {
                $reasons[] = ['code' => 'right', 'value' => $node['right'] ?? ''];
            }
        }
        // Dates "YYYY-MM-DD" compare correctly as strings
        if (($node['from'] ?? '') !== '' && $audience->today < $node['from']) {
            $reasons[] = ['code' => 'from', 'value' => $node['from'] ?? ''];
        }
        if (($node['until'] ?? '') !== '' && $audience->today > $node['until']) {
            $reasons[] = ['code' => 'until', 'value' => $node['until'] ?? ''];
        }

        // (the checks above are cheap; without $all only the first one is kept)
        return $all ? $reasons : array_slice($reasons, 0, 1);
    }

    /**
     * A shared layout as one user sees it, as the start of the user's own menu (the editor shows the
     * layout of the profile until the user saves an own menu, also for its export): own sections,
     * links and separators the user does not see in the menu (hidden, or limited to others, see
     * isVisibleFor()) are left out, so their names and addresses are not shown to the user, and
     * the lists of logins ("users", "not_users") and the marker "lost_profiles" of the remaining
     * ones are removed – they name other users and profiles. Entries and sections of GLPI stay.
     * Entries of the footer and the header standing for an own section left out go with it.
     *
     * @param LayoutData $layout
     *
     * @return LayoutData
     */
    public static function visibleOnly(array $layout, ?int $profiles_id, ?Audience $audience): array
    {
        $dropped = [];
        $sectors = [];
        foreach ($layout['sectors'] as $sector) {
            if (!self::seenBy($sector, $profiles_id, $audience)) {
                $dropped[$sector['id']] = true;
                continue;
            }
            $sector['entries'] = self::seenEntries($sector['entries'], $profiles_id, $audience, []);
            unset($sector['users'], $sector['not_users'], $sector['lost_profiles']);
            $sectors[] = $sector;
        }
        $layout['sectors'] = $sectors;
        if (isset($layout['usermenu'])) {
            $layout['usermenu'] = self::seenEntries($layout['usermenu'], $profiles_id, $audience, []);
        }
        if (isset($layout['footer'])) {
            $layout['footer']['entries'] = self::seenEntries($layout['footer']['entries'], $profiles_id, $audience, $dropped);
        }
        if (isset($layout['header'])) {
            $layout['header']['entries'] = self::seenEntries($layout['header']['entries'], $profiles_id, $audience, $dropped);
        }

        return $layout;
    }

    /**
     * Whether the user sees a section or entry in the menu: always one of GLPI (whether it is
     * hidden is the user's own choice later), an own one only when not hidden and visible to the user.
     *
     * @param array{custom: bool, hidden: bool, profiles?: list<int>, groups?: list<int>, entities?: list<int>, from?: string, until?: string, users?: list<string>, not_users?: list<string>, right?: string} $node
     */
    private static function seenBy(array $node, ?int $profiles_id, ?Audience $audience): bool
    {
        return !$node['custom'] || (!$node['hidden'] && self::isVisibleFor($node, $profiles_id, $audience));
    }

    /**
     * The entries the user sees (see seenBy()), without the names of other users and profiles; also
     * without the entries of the footer or header standing for an own section left out ($dropped:
     * ids of these sections).
     *
     * @param list<Entry>         $entries
     * @param array<string, true> $dropped
     *
     * @return list<Entry>
     */
    private static function seenEntries(array $entries, ?int $profiles_id, ?Audience $audience, array $dropped): array
    {
        $seen = [];
        foreach ($entries as $entry) {
            $stands_for_dropped = ($entry['kind'] ?? '') === Footer::SECTION_KIND && isset($dropped[$entry['key'] ?? '']);
            if (self::seenBy($entry, $profiles_id, $audience) && !$stands_for_dropped) {
                unset($entry['users'], $entry['not_users'], $entry['lost_profiles']);
                $seen[] = $entry;
            }
        }

        return $seen;
    }

    /**
     * Id of an entry of GLPI's menu, e.g. "assets/computer".
     */
    public static function entryId(string $sector, string $key): string
    {
        return $sector . '/' . $key;
    }

    /**
     * An own menu with what the shared layout marks "required" (own sections, links and separators):
     * a required own section the own menu does not have is added at its end (with its entries, except
     * those the own menu already has in another section);
     * a required entry missing from the own menu is added at the end of the same section, or – if the
     * own menu does not have that section – of a copy of the section holding only the required
     * entries. The limits of each (profiles, groups, period, …) apply as everywhere.
     *
     * @param LayoutData      $personal
     * @param LayoutData|null $shared   the layout that applies without the own menu
     *
     * @return LayoutData
     */
    public static function withRequired(array $personal, ?array $shared): array
    {
        if ($shared === null) {
            return $personal;
        }
        $have = [];
        foreach ($personal['sectors'] as $sector) {
            $have[$sector['id']] = true;
            foreach ($sector['entries'] as $entry) {
                $have[$entry['id']] = true;
            }
        }
        foreach ($shared['sectors'] as $sector) {
            if (($sector['required'] ?? false) && !isset($have[$sector['id']])) {
                // Without the entries the own menu already has elsewhere (moved to another
                // section there): an entry id may occur only once in a layout
                $sector['entries'] = array_values(array_filter($sector['entries'], static fn(array $entry): bool => !isset($have[$entry['id']])));
                $personal['sectors'][] = $sector;
                $have[$sector['id']] = true;
                foreach ($sector['entries'] as $entry) {
                    $have[$entry['id']] = true;
                }
                continue;
            }
            $missing = array_values(array_filter($sector['entries'], static fn(array $entry): bool => ($entry['required'] ?? false) && !isset($have[$entry['id']])));
            if ($missing === []) {
                continue;
            }
            $found = false;
            foreach ($personal['sectors'] as $s => $own) {
                if ($own['id'] === $sector['id']) {
                    $personal['sectors'][$s]['entries'] = array_merge($own['entries'], $missing);
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $personal['sectors'][] = ['entries' => $missing] + $sector;
            }
            foreach ($missing as $entry) {
                $have[$entry['id']] = true;
            }
        }

        return $personal;
    }

    /**
     * Keys of GLPI's menu are lowercase class names (with backslashes for namespaced classes,
     * e.g. "glpiplugin\example\item") or short words. Control characters are removed.
     */
    public static function sanitizeKey(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        // [\x00-\x1F\x7F] = ASCII control characters (line breaks, tabs, NUL, DEL, ...)
        $value = Cast::string(preg_replace('/[\x00-\x1F\x7F]/', '', $value));

        return mb_substr(trim($value), 0, 255);
    }

    /**
     * Names are plain text. GLPI prints the names of menu entries without escaping them (they
     * normally come from its translations), so "<" and ">" are removed: no HTML tag can be built.
     */
    public static function sanitizeLabel(mixed $value): string
    {
        return self::sanitizeText($value, self::MAX_LABEL);
    }

    /**
     * Plain text of several lines (the text of an own link, shown in a dialog): line ends kept,
     * other control characters removed, at most $max characters. Angle brackets stay – the text is
     * always shown as text, never as HTML.
     */
    public static function sanitizeMultilineText(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        // Invalid UTF-8 becomes "?" (it could not be stored as JSON); line ends as "\n"
        $value = str_replace(["\r\n", "\r"], "\n", mb_scrub($value, 'UTF-8'));
        // [\x00-\x08\x0B-\x1F\x7F] = ASCII control characters except tab (\x09) and line feed (\x0A)
        $value = Cast::string(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value));
        // \n{3,} = more than one empty line in a row: one empty line is enough
        $value = Cast::string(preg_replace('/\n{3,}/', "\n\n", $value));

        return rtrim(mb_substr(trim($value), 0, $max));
    }

    /**
     * Plain text of at most $max characters, cleaned like names (see sanitizeLabel()).
     */
    public static function sanitizeText(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        // Invalid UTF-8 (possible in request parameters) becomes "?" – the "u" pattern below
        // would fail on it, and such a name could not be stored as JSON
        $value = mb_scrub($value, 'UTF-8');
        // [<>] = angle brackets; [\x00-\x1F\x7F] = ASCII control characters
        $value = Cast::string(preg_replace(['/[<>]/', '/[\x00-\x1F\x7F]/'], ['', ' '], $value));
        // \s+ = runs of whitespace, reduced to one space
        $value = Cast::string(preg_replace('/\s+/u', ' ', $value));

        // Trimmed again after cutting: the cut may end at a space
        return rtrim(mb_substr(trim($value), 0, $max));
    }

    /**
     * Names per language: language code (e.g. "de_DE") => name. Empty names are dropped.
     *
     * @return Labels
     */
    public static function sanitizeLabels(mixed $value): array
    {
        $labels = [];
        if (!is_array($value)) {
            return $labels;
        }
        foreach ($value as $lang => $label) {
            // Language codes of GLPI: two or three letters, optionally "_" and a region,
            // e.g. "de_DE", "pt_BR", "es_419" ([a-z]{2,3} = language, [A-Za-z0-9]{2,4} = region).
            if (!is_string($lang) || preg_match('/^[a-z]{2,3}(_[A-Za-z0-9]{2,4})?$/D', $lang) !== 1) {
                continue;
            }
            $label = self::sanitizeLabel($label);
            if ($label !== '') {
                $labels[$lang] = $label;
            }
        }
        ksort($labels);

        return $labels;
    }

    /**
     * Icons are CSS classes of the Tabler icon font, e.g. "ti ti-book". Only lowercase letters,
     * digits, "-" and "_" are kept, so the value cannot leave the class attribute. The classes
     * the plugin uses internally ("mm-...") are removed.
     */
    public static function sanitizeIcon(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $classes = [];
        // \s+ = whitespace between the classes
        foreach (preg_split('/\s+/', strtolower(trim($value))) as $class) {
            $class = Cast::string($class);
            // ^[a-z0-9_-]+$ = a class name made of lowercase letters, digits, "_" and "-" only
            if ($class !== '' && preg_match('/^[a-z0-9_-]+$/D', $class) === 1 && !str_starts_with($class, 'mm-')) {
                $classes[$class] = $class;
            }
        }

        return mb_substr(implode(' ', $classes), 0, 100);
    }

    /**
     * Allowed targets of own links:
     * - addresses of other websites starting with "http://" or "https://",
     * - pages of this GLPI starting with "/" (e.g. "/front/ticket.php?is_deleted=0"); GLPI adds
     *   the path of its installation in front (no "." or ".." parts, which would lead out of it),
     * - e-mail ("mailto:it@example.com?subject=Help") and phone ("tel:+41441234567") links; spaces
     *   in a phone number are removed.
     * Anything else (javascript:, data:, "//host" without protocol, ...) gives ''.
     */
    public static function sanitizeUrl(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $url = trim($value);
        // ^tel: = phone link (any case): spaces of the number removed, "tel:" lowercase
        if (preg_match('/^tel:/i', $url) === 1) {
            $url = 'tel:' . Cast::string(preg_replace('/\s+/', '', substr($url, 4)));
        }
        if ($url === '' || mb_strlen($url) > self::MAX_URL) {
            return '';
        }
        // No whitespace, control characters, quotes or angle brackets anywhere in the address:
        // [\s\x00-\x1F\x7F"'<>`\\] = whitespace, control characters, ", ', <, >, ` and backslash
        if (preg_match('/[\s\x00-\x1F\x7F"\'<>`\\\\]/', $url) === 1) {
            return '';
        }
        // ^https?:\/\/ = "http://" or "https://", then [^\/?#]+ = at least one character of the host
        if (preg_match('/^https?:\/\/[^\/?#]+/i', $url) === 1) {
            return $url;
        }
        // ^\/(?!\/) = a single "/" at the start (not "//", which browsers read as another host)
        if (preg_match('/^\/(?!\/)/', $url) === 1) {
            // No "." or ".." as a part of the path (also written "%2e", which browsers read the same):
            // GLPI's folder is put in front, and "/../" would lead out of it to another application on
            // the same server. (^|\/) = start or "/", (\.|%2e){1,2} = one or two dots, (\/|$) = "/" or
            // the end of the path (the part before "?" and "#")
            $path = Cast::string(preg_replace('/[?#].*$/sD', '', $url));
            if (preg_match('/(^|\/)(\.|%2e){1,2}(\/|$)/iD', $path) === 1) {
                return '';
            }

            return $url;
        }
        // E-mail: ^mailto: then [^\/?#]* = the recipients (no "/", "?" or "#"), then optionally
        // (\?[^#]*) = parameters such as "?subject=…&body=…" (no fragment); something must follow
        // "mailto:" ((?=.) = at least one more character)
        if (preg_match('/^mailto:(?=.)[^\/?#]*(\?[^#]*)?$/iD', $url) === 1) {
            return 'mailto:' . substr($url, 7);
        }
        // Phone: ^tel: then \+? = an optional "+", [0-9] = a digit, [0-9().\/-]* = more digits
        // and the separators "(", ")", ".", "/" and "-"
        if (preg_match('/^tel:\+?[0-9][0-9().\/-]*$/D', $url) === 1) {
            return $url;
        }

        return '';
    }

    /**
     * Whether the address is opened by another program: an e-mail ("mailto:") or phone ("tel:")
     * link (as cleaned by sanitizeUrl()).
     */
    public static function isAppUrl(string $url): bool
    {
        return str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:');
    }

    /**
     * Whether an own link goes through the redirect /plugins/menumanager/go/<id> (GLPI puts its
     * own path in front of every menu link): other websites, e-mail and phone links.
     */
    public static function isRedirectUrl(string $url): bool
    {
        return self::isExternalUrl($url) || self::isAppUrl($url);
    }

    /**
     * Id of the saved search of GLPI a link loads ("/front/savedsearch.php?action=load&id=12",
     * the address the editor fills in), or null for any other address.
     */
    public static function savedSearchId(string $url): ?int
    {
        // ^\/front\/savedsearch\.php\?action=load&id=(\d+)$ = exactly GLPI's link to load a saved
        // search, (\d+) = its id
        if (preg_match('/^\/front\/savedsearch\.php\?action=load&id=(\d+)$/D', $url, $match) === 1) {
            $id = (int) ($match[1] ?? 0);

            return $id > 0 ? $id : null;
        }

        return null;
    }

    public static function isExternalUrl(string $url): bool
    {
        // ^https?:\/\/ = starts with "http://" or "https://" (case-insensitive)
        return preg_match('/^https?:\/\//i', $url) === 1;
    }

    /**
     * Name to show: the one for the language, else the one for all languages, else $fallback.
     *
     * @param array{label: string, labels: Labels} $node
     */
    public static function labelFor(array $node, string $language, string $fallback): string
    {
        $label = self::sanitizeLabel($node['labels'][$language] ?? '');
        if ($label === '') {
            $label = self::sanitizeLabel($node['label']);
        }

        return $label !== '' ? $label : $fallback;
    }

    /**
     * Whether GLPI shows the section in the menu ("My settings" is in the menu data only for the
     * breadcrumbs and has "display" => false).
     *
     * @param array<mixed> $sector
     */
    public static function isDisplayedSector(array $sector): bool
    {
        return ($sector['display'] ?? true) !== false;
    }

    /**
     * Whether a section of GLPI is a single link: no entries, but a page of its own ("default", e.g.
     * "Home" in the simplified interface).
     *
     * @param array<mixed> $sector
     */
    public static function isSingleLink(array $sector): bool
    {
        return self::pageEntries($sector) === [] && is_string($sector['default'] ?? null) && $sector['default'] !== '';
    }

    /**
     * Whether a section of GLPI has neither entries nor a page of its own: GLPI does not show it.
     *
     * @param array<mixed> $sector
     */
    public static function isEmptyNative(array $sector): bool
    {
        return self::pageEntries($sector) === [] && !self::isSingleLink($sector);
    }

    /**
     * Entries of a GLPI section that are shown as links in the menu (those with a "page").
     * Entries without a page only carry the buttons shown on the pages of the entry.
     *
     * @param array<mixed> $sector
     *
     * @return array<string, array<mixed>>
     */
    public static function pageEntries(array $sector): array
    {
        $entries = [];
        if (!is_array($sector['content'] ?? null)) {
            return $entries;
        }
        foreach ($sector['content'] as $key => $item) {
            if (is_array($item) && isset($item['page']) && is_string($item['page'])) {
                $entries[(string) $key] = $item;
            }
        }

        return $entries;
    }

    /**
     * Adds what GLPI's menu has but the layout does not know yet: whole sections at the end,
     * entries at the end of the section they have in GLPI. Also refreshes the names and icons of
     * GLPI and marks what is not available in $native (e.g. no right for this profile).
     *
     * The result is what the menu will show, in the same structure as the layout, plus
     * "available" (entry or section exists in $native), "npage" (page of an entry in GLPI's menu)
     * and, for sections of GLPI without
     * entries (single links such as "Home" in the simplified interface), "linkonly".
     * Sections of GLPI with neither entries nor a page of their own (e.g. "Plugins" while no plugin
     * adds entries to it) are not in GLPI's menu: left out, unless entries were moved into them.
     *
     * @param LayoutData            $layout
     * @param array<mixed>          $native menu of GLPI (as passed to the redefine_menus hook)
     *
     * @return LayoutData
     */
    public static function complete(array $layout, array $native): array
    {
        $known_sectors = [];
        $known_entries = [];
        foreach ($layout['sectors'] as $sector) {
            if (!$sector['custom']) {
                $known_sectors[$sector['id']] = true;
            }
            foreach ($sector['entries'] as $entry) {
                $known_entries[$entry['id']] = true;
            }
        }

        // Sections and entries GLPI added since the layout was saved (none without a layout)
        $mark_new = $layout['sectors'] !== [];

        $sectors = [];
        $index   = []; // GLPI key of a section => position in $sectors
        foreach ($layout['sectors'] as $sector) {
            if (!$sector['custom']) {
                $native_sector = is_array($native[$sector['id']] ?? null) ? $native[$sector['id']] : null;
                $sector['available'] = $native_sector !== null && self::isDisplayedSector($native_sector);
                if ($native_sector !== null) {
                    // Nothing to show in GLPI's menu and nothing moved into it: left out
                    if (self::isEmptyNative($native_sector) && $sector['entries'] === []) {
                        continue;
                    }
                    $sector['title']    = self::nativeTitle($native_sector, $sector['id']);
                    $sector['nicon']    = self::nativeIcon($native_sector);
                    $sector['linkonly'] = self::isSingleLink($native_sector);
                }
                $index[$sector['id']] = count($sectors);
            }
            $entries = [];
            foreach ($sector['entries'] as $entry) {
                if ($entry['custom']) {
                    $entries[] = $entry;
                    continue;
                }
                $item = self::pageEntries(is_array($native[$entry['sector'] ?? ''] ?? null) ? $native[$entry['sector'] ?? ''] : [])[$entry['key'] ?? ''] ?? null;
                $entry['available'] = $item !== null;
                if ($item !== null) {
                    $entry['title'] = self::nativeTitle($item, (string) ($entry['key'] ?? ''));
                    $entry['nicon'] = self::nativeIcon($item);
                    $entry['npage'] = self::nativePage($item);
                }
                $entries[] = $entry;
            }
            $sector['entries'] = $entries;
            $sectors[] = $sector;
        }

        // Entries of GLPI not in the layout, per GLPI section (added at the end of that section).
        $new_entries = [];
        foreach ($native as $key => $native_sector) {
            $key = (string) $key;
            if (!is_array($native_sector) || !self::isDisplayedSector($native_sector) || self::isEmptyNative($native_sector)) {
                continue;
            }
            if (!isset($known_sectors[$key])) {
                $index[$key] = count($sectors);
                $sectors[] = [
                    'id'        => $key,
                    'custom'    => false,
                    'hidden'    => false,
                    'label'     => '',
                    'labels'    => [],
                    'icon'      => '',
                    'title'     => self::nativeTitle($native_sector, $key),
                    'nicon'     => self::nativeIcon($native_sector),
                    'entries'   => [],
                    'available' => true,
                    'linkonly'  => self::isSingleLink($native_sector),
                    'isnew'     => $mark_new,
                ];
            }
            foreach (self::pageEntries($native_sector) as $entry_key => $item) {
                $id = self::entryId($key, $entry_key);
                if (isset($known_entries[$id])) {
                    continue;
                }
                $new_entries[$index[$key]][] = [
                    'id'        => $id,
                    'custom'    => false,
                    'hidden'    => false,
                    'label'     => '',
                    'labels'    => [],
                    'icon'      => '',
                    'collapse'  => false,
                    'noheader'  => false,
                    'hidemenus' => false,
                    'count'     => false,
                    'sector'    => $key,
                    'key'       => $entry_key,
                    'title'     => self::nativeTitle($item, $entry_key),
                    'nicon'     => self::nativeIcon($item),
                    'url'       => '',
                    'target'    => 'self',
                    'npage'     => self::nativePage($item),
                    'available' => true,
                    'isnew'     => $mark_new,
                ];
            }
        }

        $result = [];
        foreach ($sectors as $position => $sector) {
            if (isset($new_entries[$position])) {
                $sector['entries'] = array_merge($sector['entries'], $new_entries[$position]);
            }
            $result[] = $sector;
        }

        // The user menu and the footer are kept as they are (completed by UserMenu::complete() and
        // Footer::complete() where needed)
        return ['sectors' => $result] + (isset($layout['usermenu']) ? ['usermenu' => $layout['usermenu']] : []) + (isset($layout['footer']) ? ['footer' => $layout['footer']] : [])
            + (isset($layout['header']) ? ['header' => $layout['header']] : []) + (isset($layout['appearance']) ? ['appearance' => $layout['appearance']] : []);
    }

    /**
     * @param array<mixed> $item section or entry of GLPI's menu
     */
    private static function nativeTitle(array $item, string $fallback): string
    {
        $title = is_string($item['title'] ?? null) ? trim(strip_tags($item['title'])) : '';

        return $title !== '' ? $title : $fallback;
    }

    /**
     * Page GLPI's menu opens for an entry, e.g. "/front/computer.php" (shown in the editor when the
     * entry gets another target; not stored).
     *
     * @param array<mixed> $item entry of GLPI's menu
     */
    private static function nativePage(array $item): string
    {
        return is_string($item['page'] ?? null) ? $item['page'] : '';
    }

    /**
     * @param array<mixed> $item section or entry of GLPI's menu
     */
    private static function nativeIcon(array $item): string
    {
        return self::sanitizeIcon($item['icon'] ?? '');
    }
}
