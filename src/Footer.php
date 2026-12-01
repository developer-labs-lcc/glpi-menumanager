<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-29
 */

namespace GlpiPlugin\Menumanager;

/**
 * The footer: a bar at the bottom of every page of GLPI with links next to each other – own links,
 * separators (with a name: a small heading) and whole sections of the main menu, which open
 * upwards there (and are then not shown in the main menu). Part of a layout ("footer", see
 * Layout) like the user menu, so it applies like the layout (all profiles, a profile, own menu).
 * In the editor a section at the bottom: not moved or deleted, but hidden ("hidden"), fixed at the
 * bottom of the window ("fixed", else at the end of the page) and with its links aligned left,
 * centred, right or spread ("align"), over the whole width of the page ("full"). Its colours, background image, font size and height are
 * settings of the appearance (Appearance, "footer_…").
 *
 * GLPI has no footer: the plugin passes it as it should be (render(), meta "menumanager-footer"
 * in setup.php) and menumanager.js builds it at the end of the page. A section of the main menu in
 * the footer stays in GLPI's menu (for the breadcrumbs and buttons of its pages, see
 * MenuRenderer::FOOTER_CLASS), hidden there by the stylesheet; menumanager.js copies its entries.
 *
 * The header (see Header) is a bar of the same kind at the top: the methods here serve both ($bar:
 * SECTOR_ID or Header::SECTOR_ID); the header also holds the parts of GLPI's top bar (WIDGETS).
 *
 * @phpstan-import-type Entry from Layout
 * @phpstan-import-type FooterData from Layout
 * @phpstan-import-type Sector from Layout
 */
final class Footer
{
    /** Id of the "section" of the footer in the editor. */
    public const SECTOR_ID = 'footer';

    /** Alignment of the links: left, centred, right, spread over the whole width. */
    public const ALIGNS = ['left', 'center', 'right', 'spread'];

    /** Kind of an entry that stands for a whole section of the main menu. */
    public const SECTION_KIND = 'section';

    /**
     * Kinds of entries that stand for a part of GLPI's top bar (only in the header, see Header):
     * the breadcrumbs, GLPI's search and the user menu, moved there by menumanager.js.
     */
    public const WIDGETS = ['breadcrumbs', 'search', 'usermenu'];

    /**
     * The stored footer, cleaned (null if there is none): own links and separators as in the
     * sections (Layout::sanitizeEntry()), sections of the menu by their id; in the header ($bar)
     * also the parts of GLPI's top bar (WIDGETS, each once). $seen: ids already used in the layout
     * (an own entry has one id in the whole layout).
     *
     * @param array<string, true> $seen
     *
     * @return FooterData|null
     */
    public static function sanitize(mixed $raw, array &$seen = [], string $bar = self::SECTOR_ID): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $entries = [];
        foreach (is_array($raw['entries'] ?? null) ? $raw['entries'] : [] as $raw_entry) {
            if (!is_array($raw_entry) || count($entries) >= Layout::MAX_ENTRIES) {
                continue;
            }
            if (($raw_entry['kind'] ?? '') === self::SECTION_KIND) {
                $entry = self::sectionEntry(Layout::sanitizeKey($raw_entry['key'] ?? ''), $bar);
            } elseif ($bar !== self::SECTOR_ID && in_array($raw_entry['kind'] ?? '', self::WIDGETS, true)) {
                $entry = self::widgetEntry(Cast::string($raw_entry['kind']), $bar);
            } elseif ((bool) ($raw_entry['custom'] ?? false)) {
                $entry = Layout::sanitizeEntry($raw_entry);
            } else {
                // Entries of GLPI stay in the sections of the menu
                $entry = null;
            }
            if ($entry === null || isset($seen[$entry['id']])) {
                continue;
            }
            $seen[$entry['id']] = true;
            if ((bool) ($raw_entry['icon_only'] ?? false) && self::canBeIconOnly($entry)) {
                $entry['icon_only'] = true;
            }
            $entries[] = $entry;
        }

        return [
            'hidden'  => (bool) ($raw['hidden'] ?? false),
            'fixed'   => (bool) ($raw['fixed'] ?? false),
            'align'   => in_array($raw['align'] ?? null, self::ALIGNS, true) ? Cast::string($raw['align']) : 'spread',
            'entries' => $entries,
            // Over the whole width of the page (GLPI's menu and the extra menu end at the bar)
            'full'    => (bool) ($raw['full'] ?? false),
        ];
    }

    /**
     * Whether an entry of the header or the footer may show its icon only ("icon_only", the name as
     * tooltip): own links with an icon, sections of the main menu (they always have one), GLPI's
     * breadcrumbs in the header (each part has the icon of its menu entry; parts without one keep
     * their text, see menumanager.js) and GLPI's user menu there (only the picture or initials of
     * the user stay, profile and entity go into the tooltip). Not the search (it opens with a click
     * anyway), separators or links without an icon (nothing would be left).
     *
     * @param Entry $entry
     */
    public static function canBeIconOnly(array $entry): bool
    {
        $kind = $entry['kind'] ?? '';

        return $kind === self::SECTION_KIND || $kind === 'breadcrumbs' || $kind === 'usermenu' || ($entry['custom'] && $kind === 'link' && $entry['icon'] !== '');
    }

    /**
     * The entry standing for a section of the main menu (null for an empty id).
     *
     * @return Entry|null
     */
    private static function sectionEntry(string $sector, string $bar = self::SECTOR_ID): ?array
    {
        if ($sector === '') {
            return null;
        }

        return [
            'id'       => $bar . '/' . $sector,
            'custom'   => false,
            'hidden'   => false,
            'label'    => '',
            'labels'   => [],
            'icon'     => '',
            'collapse' => false,
            'noheader' => false,
            'hidemenus' => false,
            'count'    => false,
            'sector'   => $bar,
            'key'      => $sector,
            'kind'     => self::SECTION_KIND,
        ];
    }

    /**
     * The entry standing for a part of GLPI's top bar in the header ($kind of WIDGETS; one id per
     * kind, so each part is there once).
     *
     * @return Entry
     */
    private static function widgetEntry(string $kind, string $bar): array
    {
        return [
            'id'       => $bar . '/' . $kind,
            'custom'   => false,
            'hidden'   => false,
            'label'    => '',
            'labels'   => [],
            'icon'     => '',
            'collapse' => false,
            'noheader' => false,
            'hidemenus' => false,
            'count'    => false,
            'sector'   => $bar,
            'key'      => $kind,
            'kind'     => $kind,
        ];
    }

    /**
     * The footer for the editor: the stored one, else an empty one (not fixed, centred).
     *
     * @param FooterData|null $stored
     *
     * @return FooterData
     */
    public static function complete(?array $stored): array
    {
        return $stored ?? ['hidden' => false, 'fixed' => false, 'align' => 'spread', 'entries' => [], 'full' => false];
    }

    /**
     * Ids of the sections of the main menu shown in the footer (not in the main menu) – none while
     * the footer is hidden: they are back in the main menu then.
     *
     * @param FooterData|null $footer
     *
     * @return list<string>
     */
    public static function sectors(?array $footer): array
    {
        if ($footer === null || $footer['hidden']) {
            return [];
        }
        $sectors = [];
        foreach ($footer['entries'] as $entry) {
            if (($entry['kind'] ?? '') === self::SECTION_KIND && ($entry['key'] ?? '') !== '') {
                $sectors[] = $entry['key'] ?? '';
            }
        }

        return $sectors;
    }

    /**
     * "icon_only" for an item of preview() and render(): only there when set.
     *
     * @param Entry $entry
     *
     * @return array{icon_only?: true}
     */
    private static function iconOnly(array $entry): array
    {
        return ($entry['icon_only'] ?? false) ? ['icon_only' => true] : [];
    }

    /**
     * "qr" for an own link of render() with "Show QR code": the address for the QR code dialog of
     * menumanager.js (see QrCode::address()), only there when set.
     *
     * @param Entry $entry
     *
     * @return array{qr?: string}
     */
    public static function qr(array $entry): array
    {
        $address = QrCode::address($entry);

        return $address !== '' ? ['qr' => $address] : [];
    }

    /**
     * Class on the icon of a section of the main menu shown in the footer, by which
     * menumanager.js finds it: "mm-fs-" and 8 hexadecimal digits of its id (ids of GLPI's
     * sections could hold characters not allowed in a class).
     */
    public static function sectionClass(string $sector): string
    {
        return 'mm-fs-' . substr(md5($sector), 0, 8);
    }

    /**
     * The footer for the preview of the editor (as a profile sees it; null while hidden or without
     * anything to show): fixed, align and the items – own links (name, icon, new tab), separators
     * (with a name: a heading) and sections of the main menu (their id, as in
     * ConfigController::previewSectors(), name and icon). Own entries limited to other profiles or
     * the period are left out.
     *
     * @param FooterData|null $footer
     * @param list<Sector>    $sectors the sections of the completed layout
     *
     * @return array{fixed: bool, align: string, items: list<array<string, mixed>>, full: bool}|null
     */
    public static function preview(?array $footer, array $sectors, string $language, int $profiles_id): ?array
    {
        if ($footer === null || $footer['hidden']) {
            return null;
        }
        $audience = Audience::today();
        $by_id    = [];
        foreach ($sectors as $sector) {
            $by_id[$sector['id']] = $sector;
        }
        $items = [];
        foreach ($footer['entries'] as $entry) {
            if (($entry['kind'] ?? '') === self::SECTION_KIND) {
                $sector = $by_id[$entry['key'] ?? ''] ?? null;
                // (a hidden section, or one limited to other profiles or another period, is not in
                // GLPI's menu: the footer on the pages has nothing to show for it either)
                if ($sector !== null && !$sector['hidden'] && Layout::isVisibleFor($sector, $profiles_id, $audience)) {
                    $items[] = [
                        'kind'  => 'section',
                        'key'   => $sector['id'],
                        'title' => Layout::labelFor($sector, $language, $sector['title'] !== '' ? $sector['title'] : $sector['id']),
                        'icon'  => $sector['icon'] !== '' ? $sector['icon'] : ($sector['nicon'] !== '' ? $sector['nicon'] : Layout::SECTOR_ICON),
                        // Own text colours ('' = the one of the bar), shown in the preview too
                        'color' => $sector['color'] ?? '',
                    ] + self::iconOnly($entry);
                }
                continue;
            }
            if (in_array($entry['kind'] ?? '', self::WIDGETS, true)) {
                $items[] = ['kind' => $entry['kind'] ?? ''] + self::iconOnly($entry);
                continue;
            }
            if ($entry['hidden'] || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                continue;
            }
            $items[] = ($entry['kind'] ?? 'link') === 'separator'
                ? ['kind' => 'separator', 'title' => Layout::labelFor($entry, $language, ''), 'color' => $entry['color'] ?? '']
                : ['kind' => 'link', 'title' => Layout::labelFor($entry, $language, $entry['url'] ?? ''), 'icon' => $entry['icon'], 'newtab' => ($entry['target'] ?? 'self') === 'blank', 'color' => $entry['color'] ?? '',
                    // Tooltip and QR code button, as on the pages
                    'description' => $entry['description'] ?? ''] + self::iconOnly($entry) + self::qr($entry);
        }
        if (array_filter($items, static fn(array $item): bool => $item['kind'] !== 'separator') === []) {
            return null;
        }

        return ['fixed' => $footer['fixed'], 'align' => $footer['align'], 'items' => $items, 'full' => $footer['full'] ?? false];
    }

    /**
     * The footer as menumanager.js builds it, for the logged-in user (null while hidden or empty):
     * fixed, align and the items – own links (address as in the main menu, see
     * MenuRenderer::customItem()), separators (with a name: a heading) and sections of the main menu
     * (the class of their icon in the main menu). Own entries limited to others or hidden are left
     * out. Own links have their key for the usage statistics ("k", see MenuRenderer::clickHash()):
     * menumanager.js reports clicks on them like on entries of the main menu.
     *
     * @param FooterData|null $footer
     *
     * @return array{fixed: bool, align: string, items: list<array<string, mixed>>, full: bool}|null
     */
    public static function render(?array $footer, string $language, int $profiles_id, ?Audience $audience, ?callable $can_open, string $root_doc): ?array
    {
        if ($footer === null || $footer['hidden']) {
            return null;
        }
        $items = [];
        foreach ($footer['entries'] as $entry) {
            if (($entry['kind'] ?? '') === self::SECTION_KIND) {
                $items[] = ['kind' => 'section', 'class' => self::sectionClass($entry['key'] ?? '')] + self::iconOnly($entry);
                continue;
            }
            // A part of GLPI's top bar (header): moved there by menumanager.js
            if (in_array($entry['kind'] ?? '', self::WIDGETS, true)) {
                $items[] = ['kind' => $entry['kind'] ?? ''] + self::iconOnly($entry);
                continue;
            }
            if ($entry['hidden'] || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                continue;
            }
            $color = ($entry['color'] ?? '') !== '' ? ['color' => $entry['color'] ?? ''] : [];
            if (($entry['kind'] ?? 'link') === 'separator') {
                $items[] = ['kind' => 'separator', 'title' => Layout::labelFor($entry, $language, '')] + $color;
                continue;
            }
            if ($can_open !== null && !$can_open($entry['url'] ?? '')) {
                continue;
            }
            $page = MenuRenderer::pageOf($entry);
            // Other websites, e-mail and phone links: their own address (built by menumanager.js, so
            // GLPI adds no path; the browser shows the real address on the link)
            $direct = MenuRenderer::directAddress($entry);
            $items[] = [
                'kind'  => 'link',
                'title' => Layout::labelFor($entry, $language, $entry['url'] ?? ''),
                'icon'  => $entry['icon'],
                // Pages of GLPI: with GLPI's path
                'url'   => $direct !== '' ? $direct : (str_starts_with($page, '/') ? $root_doc . $page : $page),
                'blank' => ($entry['target'] ?? 'self') === 'blank',
                'description' => $entry['description'] ?? '',
                // Key for the usage statistics: menumanager.js reports a click on the link (see Stats)
                'k'     => MenuRenderer::clickHash($entry['id']),
            ] + $color + self::iconOnly($entry) + self::qr($entry);
        }
        // Only separators: nothing to show
        if (array_filter($items, static fn(array $item): bool => $item['kind'] !== 'separator') === []) {
            return null;
        }

        return ['fixed' => $footer['fixed'], 'align' => $footer['align'], 'items' => $items, 'full' => $footer['full'] ?? false];
    }
}
