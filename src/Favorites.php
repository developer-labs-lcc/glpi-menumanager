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

use DBmysql;
use JsonException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_replace;

/**
 * Favorites of a user: pages of GLPI added with the star "Add to my favorites" next to the
 * breadcrumbs (favorites.js, Controller\FavoriteController) – with their filters and the icon of
 * their menu entry.
 *
 * They are stored on their own (column "favorites" of glpi_plugin_menumanager_preferences, one list
 * per interface), not in a layout: the user keeps the menu that applies (for all profiles, of the
 * profile or the own one) and its later changes; the favorites are shown in the section SECTOR_ID
 * at the top of it (see withFavorites(), MenuHook::getEffectiveLayout()). They are edited in the
 * editor under "My favorites".
 *
 * The functions on lists work on plain arrays, so they can be tested without GLPI.
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Entry from Layout
 * @phpstan-import-type Sector from Layout
 */
final class Favorites
{
    /** Id of the section holding the favorites at the top of the menu. */
    public const SECTOR_ID = 'cfavorites';

    public const SECTOR_ICON = 'ti ti-star';


    /**
     * Address of a page of GLPI as stored in the favorites, or '' if it cannot be added: a page of
     * this GLPI starting with "/" (without the path of the installation), not a page of the plugin
     * itself and not an AJAX address. The page options of the menu ("mm_view") are removed.
     */
    public static function normalizePage(string $page): string
    {
        // ([?&])mm_view=[^&#]*&? = the parameter "mm_view" with its value (and a following "&")
        $page = Cast::string(preg_replace('/([?&])mm_view=[^&#]*&?/', '$1', trim($page)));
        // [?&]+(#|$) = "?" or "&" left over at the end (or before a fragment)
        $page = Cast::string(preg_replace('/[?&]+(#|$)/', '$1', $page));
        $page = Layout::sanitizeUrl($page);
        if ($page === '' || Layout::isExternalUrl($page) || Layout::isAppUrl($page) || str_starts_with($page, '/plugins/menumanager/') || str_starts_with($page, '/ajax/')) {
            return '';
        }

        return $page;
    }

    /**
     * Favorites as entries of a layout (own links and separators), cleaned like a layout.
     *
     * @return list<Entry>
     */
    public static function sanitizeEntries(mixed $entries): array
    {
        $layout = Layout::sanitize(['sectors' => [[
            'id'      => self::SECTOR_ID,
            'custom'  => true,
            'label'   => 'Favorites',
            'entries' => is_array($entries) ? array_values($entries) : [],
        ]]]);
        $sector = $layout['sectors'][0] ?? null;

        return $sector === null ? [] : array_values(array_filter($sector['entries'], static fn(array $entry): bool => $entry['custom']));
    }

    /**
     * Position of the favorite that opens this page, or null.
     *
     * @param list<Entry> $favorites
     */
    public static function find(array $favorites, string $page): ?int
    {
        foreach ($favorites as $i => $entry) {
            if (($entry['kind'] ?? 'link') === 'link' && ($entry['url'] ?? '') === $page) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Adds a page at the end, or at the end of the group of the heading $group (nothing changes if it is
     * a favorite already). $icon: icon of the
     * page's menu entry ('' = default icon).
     *
     * @param list<Entry> $favorites
     *
     * @return list<Entry>
     */
    public static function add(array $favorites, string $page, string $label, string $icon = '', string $group = ''): array
    {
        if (self::find($favorites, $page) !== null) {
            return $favorites;
        }
        $label = Layout::sanitizeLabel($label);
        // Below a heading ($group = its id): at the end of its group, i.e. before the next separator
        // or heading after it; without (or an unknown one): at the end
        $position = count($favorites);
        foreach ($favorites as $index => $entry) {
            if ($entry['id'] !== $group || ($entry['kind'] ?? '') !== 'separator') {
                continue;
            }
            $position = count($favorites);
            for ($next = $index + 1; $next < count($favorites); $next++) {
                if (($favorites[$next]['kind'] ?? '') === 'separator') {
                    $position = $next;
                    break;
                }
            }
            break;
        }
        array_splice($favorites, $position, 0, [[
            'id'     => self::newId($favorites),
            'custom' => true,
            'kind'   => 'link',
            'hidden' => false,
            'label'  => $label !== '' ? $label : $page,
            'labels' => [],
            // Icon of the menu entry of the page (sanitized: Tabler classes only, '' = default icon)
            'icon'   => Layout::sanitizeIcon($icon),
            'url'    => $page,
            'target' => 'self',
        ]]);

        return self::sanitizeEntries($favorites);
    }

    /**
     * The headings among the favorites (separators with a name): the groups a new page can go into.
     *
     * @param list<Entry> $favorites
     *
     * @return list<array{id: string, name: string}>
     */
    public static function groups(array $favorites): array
    {
        $groups = [];
        foreach ($favorites as $entry) {
            if (($entry['kind'] ?? '') === 'separator' && $entry['label'] !== '') {
                $groups[] = ['id' => $entry['id'], 'name' => $entry['label']];
            }
        }

        return $groups;
    }

    /**
     * Removes the favorite that opens this page.
     *
     * @param list<Entry> $favorites
     *
     * @return list<Entry>
     */
    public static function remove(array $favorites, string $page): array
    {
        $position = self::find($favorites, $page);
        if ($position === null) {
            return $favorites;
        }
        array_splice($favorites, $position, 1);

        return array_values($favorites);
    }

    /**
     * Whether no more favorites fit (the section holds at most Layout::MAX_ENTRIES entries; the
     * sanitizing would silently drop more).
     *
     * @param list<Entry> $favorites
     */
    public static function limitReached(array $favorites): bool
    {
        return count($favorites) >= Layout::MAX_ENTRIES;
    }

    /**
     * The section of the favorites ($label: its name in the user's language).
     *
     * @param list<Entry> $favorites
     *
     * @return Sector
     */
    public static function section(array $favorites, string $label): array
    {
        return [
            'id'       => self::SECTOR_ID,
            'custom'   => true,
            'hidden'   => false,
            'label'    => $label,
            'labels'   => [],
            'icon'     => self::SECTOR_ICON,
            'title'    => '',
            'nicon'    => '',
            'entries'  => $favorites,
            'profiles' => [],
        ];
    }

    /**
     * The layout that applies with the favorites at its top (none: the layout unchanged). A section
     * SECTOR_ID of the layout itself (from the time favorites were stored in it) is replaced.
     *
     * @param LayoutData|null $layout
     * @param list<Entry>     $favorites
     *
     * @return LayoutData|null
     */
    public static function withFavorites(?array $layout, array $favorites, string $label): ?array
    {
        if ($favorites === []) {
            return $layout;
        }
        $sectors = array_values(array_filter($layout['sectors'] ?? [], static fn(array $sector): bool => $sector['id'] !== self::SECTOR_ID));
        array_unshift($sectors, self::section($favorites, $label));

        // The other parts of the layout (user menu, footer) stay
        return ['sectors' => $sectors] + ($layout ?? []);
    }

    /**
     * Favorites of a user in an interface ("central" or "helpdesk").
     *
     * @return list<Entry>
     */
    public static function load(int $users_id, string $interface): array
    {
        return self::sanitizeEntries(self::loadAll($users_id)[$interface] ?? []);
    }

    /**
     * Stores the favorites of a user in an interface.
     *
     * @param list<Entry> $favorites
     */
    public static function store(int $users_id, string $interface, array $favorites): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || !in_array($interface, LayoutRepository::INTERFACES, true) || !self::hasColumn()) {
            return;
        }
        $all = self::loadAll($users_id);
        $all[$interface] = self::sanitizeEntries($favorites);
        $DB->updateOrInsert(Preferences::TABLE, [
            'favorites' => json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'date_mod'  => date('Y-m-d H:i:s'),
        ], ['users_id' => $users_id]);
        Preferences::forget();
    }

    /**
     * Installation: favorites that were stored as a section SECTOR_ID in own menus (before they
     * were stored on their own) are moved to the favorites of their user; the section is removed
     * from the own menu (saved without a version).
     */
    public static function moveOutOfLayouts(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        // Without GLPI's cache of the table columns: the column was just added by the installation
        if (!self::hasColumn(true) || !$DB->fieldExists(LayoutRepository::TABLE, 'users_id', false)) {
            return;
        }
        $rows = $DB->request(['SELECT' => ['interface', 'users_id'], 'FROM' => LayoutRepository::TABLE, 'WHERE' => ['users_id' => ['>', 0]]]);
        foreach ($rows as $row) {
            $row       = Cast::array($row);
            $interface = Cast::string($row['interface'] ?? '');
            $users_id  = Cast::int($row['users_id'] ?? 0);
            $layout    = LayoutRepository::find($interface, 0, $users_id);
            if ($layout === null) {
                continue;
            }
            $favorites = self::load($users_id, $interface);
            $found = false;
            foreach ($layout['sectors'] as $sector) {
                if ($sector['id'] !== self::SECTOR_ID) {
                    continue;
                }
                $found = true;
                foreach ($sector['entries'] as $entry) {
                    if ($entry['custom'] && self::find($favorites, $entry['url'] ?? '') === null) {
                        $favorites[] = $entry;
                    }
                }
            }
            if (!$found) {
                continue;
            }
            self::store($users_id, $interface, $favorites);
            $layout['sectors'] = array_values(array_filter($layout['sectors'], static fn(array $sector): bool => $sector['id'] !== self::SECTOR_ID));
            LayoutRepository::save($interface, 0, $layout, $users_id, false);
        }
    }

    /**
     * @return array<mixed> interface => favorites (raw)
     */
    private static function loadAll(int $users_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || !self::hasColumn()) {
            return [];
        }
        foreach (Preferences::stored($users_id) as $row) {
            $json = Cast::string(Cast::array($row)['favorites'] ?? '');
            if ($json === '') {
                return [];
            }
            try {
                return Cast::array(json_decode($json, true));
            } catch (JsonException) {
                return [];
            }
        }

        return [];
    }

    /** Whether the column "favorites" exists (once known per request; $fresh: ask the database). */
    private static function hasColumn(bool $fresh = false): bool
    {
        return Preferences::hasColumn('favorites', $fresh);
    }

    /**
     * New id of a favorite, not used yet: "c" + 10 random lowercase letters or digits (see
     * Layout::CUSTOM_ID_PATTERN).
     *
     * @param list<Entry> $favorites
     */
    private static function newId(array $favorites): string
    {
        $used = array_flip(array_column($favorites, 'id'));
        do {
            $id = 'c' . substr(bin2hex(random_bytes(8)), 0, 10);
        } while (isset($used[$id]));

        return $id;
    }
}
