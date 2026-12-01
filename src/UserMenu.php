<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-27
 */

namespace GlpiPlugin\Menumanager;

/**
 * The user menu of GLPI (top right: profile and entity, debug mode, language, help, about, my
 * settings, logout), arranged like a section of the main menu: its entries of GLPI can be moved,
 * renamed, given other icons and hidden, own links and separators added. Part of a layout
 * ("usermenu", see Layout), so it applies like the layout (all profiles, a profile, own menu);
 * only stored when it was changed. Changed with the layout (rights "Update" or "Own menu"),
 * in the section "User menu" at the top of the editor.
 *
 * GLPI builds this menu in its template without a hook: the plugin passes the menu as it should
 * be (render(), meta "menumanager-usermenu" in setup.php) and menumanager.js arranges GLPI's
 * elements accordingly. The name of GLPI's own entries is kept for "profile" and "language"
 * (they are choices, not links). "Help" can open GLPI's help page (GLPI's settings "… interface help link")
 * in the same tab (default, as GLPI), in a new tab, embedded in a page of GLPI (iframe, route /help
 * of Controller\ViewController), in a dialog over the page (Bootstrap modal with an iframe, built by
 * menumanager.js) or in a pop-up window ("target", HELP_TARGETS).
 *
 * @phpstan-import-type Entry from Layout
 */
final class UserMenu
{
    /** Id of the "section" of the user menu in the editor. */
    public const SECTOR_ID = 'usermenu';

    /** Entries of GLPI's user menu (key => icon), in GLPI's order. */
    public const KEYS = [
        'profile'     => 'ti ti-user-check',
        'debug'       => 'ti ti-bug',
        'language'    => 'ti ti-language',
        'help'        => 'ti ti-help',
        'about'       => 'ti ti-info-circle',
        'preferences' => 'ti ti-user-cog',
        'logout'      => 'ti ti-logout',
    ];

    /** Separators of GLPI's user menu: before these entries. */
    private const SEPARATORS_BEFORE = ['debug', 'help', 'preferences'];

    /** How "Help" opens: same tab (GLPI), new tab, embedded in GLPI (iframe), dialog, pop-up window. */
    public const HELP_TARGETS = ['self', 'blank', 'embed', 'modal', 'popup'];

    /** Page of GLPI showing the help embedded (Controller\ViewController::help()). */
    public const HELP_PATH = '/plugins/menumanager/help';

    /** Entries whose text cannot be changed (choices, not links). */
    public const FIXED_TEXT = ['profile', 'language'];

    /** Name of an entry of GLPI's user menu (GLPI's own translations). */
    public static function title(string $key): string
    {
        return match ($key) {
            'profile'     => __('Profile') . ' / ' . __('Entity'),
            'debug'       => __('Debug mode'),
            'language'    => __('Language'),
            'help'        => __('Help'),
            'about'       => __('About'),
            'preferences' => __('My settings'),
            'logout'      => __('Logout'),
            default       => $key,
        };
    }

    /**
     * The entries of a stored user menu, cleaned: entries of GLPI (by their key) with name, icon,
     * hidden; own links and separators as in the sections (Layout::sanitizeEntry()). $seen: ids
     * already used in the layout (an own entry has one id in the whole layout).
     *
     * @param array<string, true> $seen
     *
     * @return list<Entry>
     */
    public static function sanitize(mixed $raw, array &$seen = []): array
    {
        $entries = [];
        foreach (is_array($raw) ? $raw : [] as $raw_entry) {
            if (!is_array($raw_entry) || count($entries) >= Layout::MAX_ENTRIES) {
                continue;
            }
            if ((bool) ($raw_entry['custom'] ?? false)) {
                $entry = Layout::sanitizeEntry($raw_entry);
            } else {
                $key = Layout::sanitizeKey($raw_entry['key'] ?? '');
                $entry = isset(self::KEYS[$key]) ? [
                    'id'       => self::SECTOR_ID . '/' . $key,
                    'custom'   => false,
                    'hidden'   => (bool) ($raw_entry['hidden'] ?? false),
                    'label'    => in_array($key, self::FIXED_TEXT, true) ? '' : Layout::sanitizeLabel($raw_entry['label'] ?? ''),
                    'labels'   => in_array($key, self::FIXED_TEXT, true) ? [] : Layout::sanitizeLabels($raw_entry['labels'] ?? []),
                    'icon'     => Layout::sanitizeIcon($raw_entry['icon'] ?? ''),
                    'collapse' => false,
                    'noheader' => false,
                    'hidemenus' => false,
                    'count'    => false,
                    'sector'   => self::SECTOR_ID,
                    'key'      => $key,
                ] : null;
                // Own text colour (only stored when set)
                $color = Appearance::color($raw_entry['color'] ?? '');
                if ($entry !== null && $color !== '') {
                    $entry['color'] = $color;
                }
                // "Help": how it opens (only stored when not as in GLPI)
                $target = $raw_entry['target'] ?? 'self';
                if ($entry !== null && $key === 'help' && $target !== 'self' && in_array($target, self::HELP_TARGETS, true)) {
                    $entry['target'] = $target;
                    // Embedded: the page options of the embedding page and the line above the
                    // website, as for embedded own links (Layout::sanitizeEntry(); "collapse" and
                    // "hidemenus" exclude each other: hidden menus win)
                    if ($target === 'embed') {
                        $entry['collapse']  = (bool) ($raw_entry['collapse'] ?? false) && !(bool) ($raw_entry['hidemenus'] ?? false);
                        $entry['noheader']  = (bool) ($raw_entry['noheader'] ?? false);
                        $entry['hidemenus'] = (bool) ($raw_entry['hidemenus'] ?? false);
                        // (only stored when set, as for own links)
                        if ((bool) ($raw_entry['nofooter'] ?? false)) {
                            $entry['nofooter'] = true;
                        }
                        $entry['bar']       = (bool) ($raw_entry['bar'] ?? true);
                    }
                }
            }
            if ($entry === null || isset($seen[$entry['id']])) {
                continue;
            }
            $seen[$entry['id']] = true;
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * The user menu for the editor: the stored one (else GLPI's own one, with its separators),
     * entries of GLPI missing in it added at the end, each with GLPI's name and icon ("title",
     * "nicon").
     *
     * @param list<Entry>|null $stored
     *
     * @return list<Entry>
     */
    public static function complete(?array $stored): array
    {
        $entries = $stored ?? self::defaults();
        $known = [];
        foreach ($entries as $entry) {
            if (!$entry['custom']) {
                $known[$entry['key'] ?? ''] = true;
            }
        }
        foreach (array_keys(self::KEYS) as $key) {
            if (!isset($known[$key])) {
                $entries[] = self::sanitize([['key' => $key]])[0];
            }
        }
        foreach ($entries as $e => $entry) {
            if (!$entry['custom']) {
                $entries[$e]['title'] = self::title($entry['key'] ?? '');
                $entries[$e]['nicon'] = self::KEYS[$entry['key'] ?? ''] ?? '';
            }
        }

        return $entries;
    }

    /**
     * GLPI's own user menu: its entries in GLPI's order, with its separators.
     *
     * @return list<Entry>
     */
    public static function defaults(): array
    {
        $raw = [];
        foreach (array_keys(self::KEYS) as $number => $key) {
            if (in_array($key, self::SEPARATORS_BEFORE, true)) {
                // Fixed ids, so the default is the same every time ("c" + 4–20 letters/digits)
                $raw[] = ['custom' => true, 'kind' => 'separator', 'id' => 'cusep' . $number];
            }
            $raw[] = ['key' => $key];
        }

        return self::sanitize($raw);
    }

    /**
     * The user menu for the preview of the editor (as a profile sees it): names and icons of the
     * entries shown, separators (with a name: a heading) – GLPI's own one without a stored user
     * menu. Own entries limited to other profiles or the period are left out.
     *
     * @param list<Entry>|null $entries
     *
     * @return list<array{kind: string, title: string, icon: string, newtab: bool, color: string, description: string}>
     */
    public static function preview(?array $entries, string $language, int $profiles_id): array
    {
        $items = [];
        $audience = Audience::today();
        foreach (self::complete($entries) as $entry) {
            if ($entry['hidden'] || ($entry['custom'] && !Layout::isVisibleFor($entry, $profiles_id, $audience))) {
                continue;
            }
            $separator = ($entry['kind'] ?? 'link') === 'separator';
            $items[] = [
                'kind'   => $separator ? 'separator' : 'entry',
                'title'  => Layout::labelFor($entry, $language, Cast::string($entry['title'] ?? ($entry['url'] ?? ''))),
                'icon'   => $separator ? '' : ($entry['icon'] !== '' ? $entry['icon'] : Cast::string($entry['nicon'] ?? Layout::DEFAULT_ICON)),
                'newtab' => ($entry['target'] ?? 'self') === 'blank',
                // Own text colour ('' = the one of the user menu), shown in the preview too
                'color'  => $entry['color'] ?? '',
                // Tooltip of own links, as on the pages
                'description' => $entry['description'] ?? '',
            ];
        }

        return $items;
    }

    /**
     * The user menu as menumanager.js applies it, for the logged-in user: entries of GLPI (key,
     * hidden, own name and icon or ''; "Help" also how it opens: target, url when embedded, texts of the dialog), own links (address as in the main menu, see
     * MenuRenderer::customItem()) and separators (with a name: a heading). Own entries limited to
     * others or hidden are left out.
     *
     * @param list<Entry> $entries
     *
     * @return list<array<string, mixed>>
     */
    public static function render(array $entries, string $language, int $profiles_id, ?Audience $audience, ?callable $can_open, string $root_doc): array
    {
        $items = [];
        foreach ($entries as $entry) {
            if (!$entry['custom']) {
                $key = $entry['key'] ?? '';
                $item = [
                    'key'    => $key,
                    'hidden' => $entry['hidden'],
                    'title'  => in_array($key, self::FIXED_TEXT, true) ? '' : Layout::labelFor($entry, $language, ''),
                    'icon'   => $entry['icon'],
                ] + self::colorOf($entry)
                    // Key for the usage statistics (not for the choices of profile and language,
                    // which open no page): menumanager.js reports a click on the entry (see Stats)
                    + (in_array($key, self::FIXED_TEXT, true) ? [] : ['k' => MenuRenderer::clickHash($entry['id'])]);
                // "Help" not opening as in GLPI: menumanager.js sets the target, the address of
                // the embedding page or opens a pop-up window
                $target = $entry['target'] ?? 'self';
                if ($key === 'help' && $target !== 'self') {
                    $item['target'] = $target;
                    if ($target === 'embed') {
                        // (with its page options, "?mm_view=…", see MenuHook::getViewOptions())
                        $item['url'] = MenuRenderer::withViewOptions($root_doc . self::HELP_PATH, $entry);
                    }
                    // Texts of the dialog menumanager.js builds
                    if ($target === 'modal') {
                        $item['texts'] = [
                            'open_tab' => __('Open in a new tab', 'menumanager'),
                            'close'    => __('Close', 'menumanager'),
                        ];
                    }
                }
                $items[] = $item;
                continue;
            }
            if ($entry['hidden'] || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                continue;
            }
            if (($entry['kind'] ?? 'link') === 'separator') {
                $items[] = ['kind' => 'separator', 'title' => Layout::labelFor($entry, $language, '')] + self::colorOf($entry);
                continue;
            }
            if ($can_open !== null && !$can_open($entry['url'] ?? '')) {
                continue;
            }
            $page = MenuRenderer::pageOf($entry);
            // Other websites, e-mail and phone links: their own address (see Footer::items())
            $direct = MenuRenderer::directAddress($entry);
            $items[] = [
                'kind'  => 'link',
                'title' => Layout::labelFor($entry, $language, $entry['url'] ?? ''),
                'icon'  => $entry['icon'] !== '' ? $entry['icon'] : Layout::DEFAULT_ICON,
                // Pages of GLPI: with GLPI's path
                'url'   => $direct !== '' ? $direct : (str_starts_with($page, '/') ? $root_doc . $page : $page),
                'blank' => ($entry['target'] ?? 'self') === 'blank',
                'k'     => MenuRenderer::clickHash($entry['id']),
            ] + self::colorOf($entry) + Footer::qr($entry);
        }

        return $items;
    }

    /**
     * The own text colour of an entry for menumanager.js (only when set).
     *
     * @param array{color?: string} $entry
     *
     * @return array{color?: string}
     */
    private static function colorOf(array $entry): array
    {
        return ($entry['color'] ?? '') !== '' ? ['color' => $entry['color'] ?? ''] : [];
    }
}
