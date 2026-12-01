<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-25
 */

namespace GlpiPlugin\Menumanager;

use CommonDBTM;
use Config;
use DBmysql;
use JsonException;
use Session;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * "Recently viewed": the objects (tickets, computers, …) the user opened last, as a section of the
 * menu below the favorites – without adding them first.
 *
 * When GLPI shows the main tab of an object (hook "post_show_item", see track()), or a tab of the
 * object's own class for types without a main tab (hook "post_show_tab", see trackTab(); e.g.
 * articles of the knowledge base, whose content is the tab "KnowbaseItem$1"), it is put at the
 * top of the user's list (column "recent" of glpi_plugin_menumanager_preferences, at most
 * STORED objects: type, id, name, icon). The menu shows the newest SHOWN of them that still exist
 * and whose type the user may still see (section(), MenuHook::getEffectiveLayout()). Each user can
 * switch it off in the settings of the editor ("recent") and empty the list there (clear()).
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Entry from Layout
 * @phpstan-import-type Sector from Layout
 * @phpstan-type Item array{itemtype: string, id: int, name: string, icon: string}
 */
final class Recent
{
    /** Id of the section in the menu. */
    public const SECTOR_ID = 'crecent';

    public const SECTOR_ICON = 'ti ti-history';

    /** Number of objects shown in the menu. */
    public const SHOWN = 8;

    /** Number of objects kept (more than shown: some may have been deleted in the meantime). */
    public const STORED = 15;

    /** Types that are no "object" of the user (e.g. the general configuration of GLPI). */
    private const SKIPPED_TYPES = [Config::class];


    /**
     * Hook "post_show_item": the main tab of an object was shown. Ignored for new objects, types
     * of SKIPPED_TYPES and users who switched "recently viewed" off.
     */
    public static function track(mixed $params): void
    {
        $item = is_array($params) ? ($params['item'] ?? null) : null;
        $users_id = Cast::int(Session::getLoginUserID());
        if (
            !$item instanceof CommonDBTM
            || $item->isNewItem()
            || in_array($item::class, self::SKIPPED_TYPES, true)
            || $users_id <= 0
            || !self::hasColumn()
            || Preferences::get($users_id)['recent'] !== 'on'
        ) {
            return;
        }
        $entry = [
            'itemtype' => $item::class,
            'id'       => Cast::int($item->getID()),
            'name'     => self::nameOf($item),
            'icon'     => Layout::sanitizeIcon($item::getIcon()),
        ];
        self::store($users_id, self::push(self::load($users_id), $entry));
    }

    /**
     * Hook "post_show_tab": a tab of an object was shown. Only tabs of the object's own class count
     * (options "itemtype"), so e.g. the tab "Documents" of a computer does not add the document
     * type; types with a main tab are already tracked by track() (adding them again only keeps
     * them at the top).
     */
    public static function trackTab(mixed $params): void
    {
        $item    = is_array($params) ? ($params['item'] ?? null) : null;
        $options = is_array($params) ? Cast::array($params['options'] ?? null) : [];
        if ($item instanceof CommonDBTM && ($options['itemtype'] ?? null) === $item::class) {
            self::track($params);
        }
    }

    /**
     * The list with $entry at its top (an older place of the same object removed), at most STORED.
     *
     * @param list<Item> $items
     * @param Item       $entry
     *
     * @return list<Item>
     */
    public static function push(array $items, array $entry): array
    {
        $items = array_values(array_filter($items, static fn(array $item): bool => $item['itemtype'] !== $entry['itemtype'] || $item['id'] !== $entry['id']));
        array_unshift($items, $entry);

        return array_slice($items, 0, self::STORED);
    }

    /**
     * The section "Recently viewed" for the user ($label: its name in the user's language), or null
     * if it is switched off or empty. Objects deleted in the meantime and types the user may no
     * longer see are left out.
     *
     * @return Sector|null
     */
    public static function section(int $users_id, string $label): ?array
    {
        if ($users_id <= 0 || !self::hasColumn() || Preferences::get($users_id)['recent'] !== 'on') {
            return null;
        }
        $items = self::visible(self::load($users_id), self::SHOWN);
        if ($items === []) {
            return null;
        }
        $entries = [];
        foreach ($items as $item) {
            $entries[] = [
                // "c" + 10 hexadecimal digits of the type and id: an id of an own link
                'id'     => 'c' . substr(md5($item['itemtype'] . '#' . $item['id']), 0, 10),
                'custom' => true,
                'kind'   => 'link',
                'label'  => $item['name'],
                'icon'   => $item['icon'],
                'url'    => self::formUrl($item),
                'target' => 'self',
            ];
        }
        $sector = Layout::sanitize(['sectors' => [[
            'id'      => self::SECTOR_ID,
            'custom'  => true,
            'label'   => $label,
            'icon'    => self::SECTOR_ICON,
            'entries' => $entries,
        ]]])['sectors'][0] ?? null;

        return $sector !== null && $sector['entries'] !== [] ? $sector : null;
    }

    /**
     * The layout with the section below the favorites (or at its top). Without section: unchanged.
     *
     * @param LayoutData|null $layout
     * @param Sector|null     $section
     *
     * @return LayoutData|null
     */
    public static function withSection(?array $layout, ?array $section): ?array
    {
        if ($section === null) {
            return $layout;
        }
        $sectors  = $layout['sectors'] ?? [];
        $position = ($sectors[0]['id'] ?? '') === Favorites::SECTOR_ID ? 1 : 0;
        array_splice($sectors, $position, 0, [$section]);

        // The other parts of the layout (user menu, footer) stay
        return ['sectors' => array_values($sectors)] + ($layout ?? []);
    }

    /**
     * The first $limit objects of the list that still exist and that the user may see now – the
     * object itself, not only its type (entity, actors of a ticket, …; the profile or entity may have
     * changed since it was opened) – with their current name.
     *
     * @param list<Item> $items
     *
     * @return list<Item>
     */
    private static function visible(array $items, int $limit): array
    {
        $visible = [];
        $type_ok = [];
        foreach ($items as $item) {
            if (count($visible) >= $limit) {
                break;
            }
            $itemtype = $item['itemtype'];
            $type_ok[$itemtype] ??= is_a($itemtype, CommonDBTM::class, true) && $itemtype::canView();
            if (!$type_ok[$itemtype]) {
                continue;
            }
            $object = getItemForItemtype($itemtype);
            if (!$object instanceof CommonDBTM || !$object->getFromDB($item['id']) || !$object->canViewItem()) {
                continue;
            }
            $item['name'] = self::nameOf($object);
            $visible[] = $item;
        }

        return $visible;
    }

    /**
     * Address of the form of an object (without GLPI's path, like the pages of the menu).
     *
     * @param Item $item
     */
    private static function formUrl(array $item): string
    {
        /** @var class-string<CommonDBTM> $itemtype */
        $itemtype = $item['itemtype'];

        return $itemtype::getFormURLWithID($item['id'], false);
    }

    /**
     * Name of an object for the menu: its name, else its type and id (e.g. "Ticket 42").
     */
    private static function nameOf(CommonDBTM $item): string
    {
        $name = trim(strip_tags(Cast::string($item->getName())));
        if ($name === '' || $name === NOT_AVAILABLE) {
            $name = $item::getTypeName(1) . ' ' . $item->getID();
        }

        return mb_substr($name, 0, Layout::MAX_LABEL);
    }

    /**
     * Empties the list of a user (button "Clear the list" in the settings); tracking goes on.
     */
    public static function clear(int $users_id): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id > 0 && self::hasColumn()) {
            $DB->update(Preferences::TABLE, ['recent' => null, 'date_mod' => date('Y-m-d H:i:s')], ['users_id' => $users_id]);
            Preferences::forget();
        }
    }

    /**
     * The stored list of a user.
     *
     * @return list<Item>
     */
    public static function load(int $users_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || !self::hasColumn()) {
            return [];
        }
        foreach (Preferences::stored($users_id) as $row) {
            try {
                $decoded = json_decode(Cast::string(Cast::array($row)['recent'] ?? '') ?: '[]', true);
            } catch (JsonException) {
                return [];
            }

            return self::sanitize($decoded);
        }

        return [];
    }

    /**
     * A stored list, cleaned: entries with a type, an id above 0, a name and an icon.
     *
     * @return list<Item>
     */
    public static function sanitize(mixed $items): array
    {
        $clean = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item) || Cast::string($item['itemtype'] ?? '') === '' || Cast::int($item['id'] ?? 0) <= 0) {
                continue;
            }
            // Invalid UTF-8 becomes "?" (the list is stored as JSON)
            $clean[] = [
                'itemtype' => mb_scrub(Cast::string($item['itemtype']), 'UTF-8'),
                'id'       => Cast::int($item['id']),
                'name'     => mb_substr(mb_scrub(Cast::string($item['name'] ?? ''), 'UTF-8'), 0, Layout::MAX_LABEL),
                'icon'     => Layout::sanitizeIcon($item['icon'] ?? ''),
            ];
        }

        return array_slice($clean, 0, self::STORED);
    }

    /**
     * Stores the list of a user.
     *
     * @param list<Item> $items
     */
    private static function store(int $users_id, array $items): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $DB->updateOrInsert(Preferences::TABLE, [
            'recent'   => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'date_mod' => date('Y-m-d H:i:s'),
        ], ['users_id' => $users_id]);
        Preferences::forget();
    }

    /** Whether the column "recent" exists (once known per request; $fresh: ask the database). */
    public static function hasColumn(bool $fresh = false): bool
    {
        return Preferences::hasColumn('recent', $fresh);
    }
}
