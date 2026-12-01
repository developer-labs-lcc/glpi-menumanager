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

use Config;
use DBmysql;
use Glpi\DBAL\QueryExpression;
use Throwable;

use function Safe\preg_match;

/**
 * Usage statistics of the menu: how often each entry was clicked – a sum per entry for all users,
 * without who clicked or when. The editor shows it next to the entries, so admins see what nobody
 * uses (and could be hidden) and what is used most.
 *
 * The rendered menu marks each entry with MenuRenderer::clickKey() (CRC32 of its id); menumanager.js
 * reports a click to Controller\StatsController, which calls add() – counted only for keys the
 * user's menu showed (rememberKeys(), kept in the session). Stored in TABLE (key, number of
 * clicks). Switched on or off for all users in the settings (GLPI's configuration "stats"; on by
 * default); "Reset" empties the table and starts a new period ("stats_since").
 *
 * @phpstan-import-type Entry from Layout
 * @phpstan-import-type LayoutData from Layout
 */
final class Stats
{
    public const TABLE = 'glpi_plugin_menumanager_clicks';

    /** Key of an entry: exactly 8 hexadecimal digits (CRC32 of its id, see MenuRenderer::clickKey()); "D": no line break allowed after them. */
    public const KEY_PATTERN = '/^[0-9a-f]{8}$/D';

    /**
     * Most entries counted. Only keys of the user's menu are accepted, but the layouts change over
     * time, so the table must not grow without end; menus have far fewer entries (new keys beyond
     * this number are ignored).
     */
    public const MAX_KEYS = 2000;

    /**
     * Session key of the keys of the entries the user's menu showed last (see rememberKeys()):
     * add() counts only these, so a user cannot fill the table with made-up keys.
     */
    public const SESSION_KEYS = 'plugin_menumanager_click_keys';

    /**
     * Session key of the keys of the links of the header, the footer and the user menu the page
     * showed last (see rememberBarKeys()): counted like those of the menu. Kept apart, as the
     * menu and these bars are made at different moments of a page.
     */
    public const SESSION_BAR_KEYS = 'plugin_menumanager_bar_click_keys';

    private static ?bool $has_table = null;

    /**
     * Notes the keys of the entries marked in a rendered menu (MenuRenderer::render() with click keys):
     * only clicks on these are counted (see add()). Called with the menu of every page; a menu
     * without marked entries (no layout, statistics off) leaves no key.
     *
     * @param array<mixed> $menu
     */
    public static function rememberKeys(array $menu): void
    {
        $keys = [];
        foreach ($menu as $sector) {
            foreach (Cast::array(Cast::array($sector)['content'] ?? null) as $item) {
                $icon = Cast::string(Cast::array($item)['icon'] ?? '');
                // The class "mm-k-" followed by the 8 hexadecimal digits of the key, as a whole class:
                // at the start or after a space, and at the end or before a space
                if (preg_match('/(?:^|\s)' . MenuRenderer::CLICK_CLASS . '-([0-9a-f]{8})(?:\s|$)/', $icon, $match) === 1) {
                    $keys[$match[1] ?? ''] = true;
                }
            }
        }
        $_SESSION[self::SESSION_KEYS] = $keys;
    }

    /**
     * Notes the keys of the links of the header, the footer and the user menu as rendered for the
     * page ("k" of their items, see Footer::render() and UserMenu::render()): clicks on them are
     * counted too (see add()). Called with every page that shows them (setup.php); no items, no key.
     *
     * @param list<array<string, mixed>> $items
     */
    public static function rememberBarKeys(array $items): void
    {
        $keys = [];
        foreach ($items as $item) {
            $key = Cast::string($item['k'] ?? '');
            if (preg_match(self::KEY_PATTERN, $key) === 1) {
                $keys[$key] = true;
            }
        }
        $_SESSION[self::SESSION_BAR_KEYS] = $keys;
    }

    /**
     * Whether the key belongs to an entry of the menu the user was shown last (see rememberKeys())
     * or – with $bars – to a link of the header, the footer or the user menu (see rememberBarKeys()).
     */
    public static function isKnownKey(string $key, bool $bars = true): bool
    {
        return isset(Cast::array($_SESSION[self::SESSION_KEYS] ?? null)[$key])
            || ($bars && isset(Cast::array($_SESSION[self::SESSION_BAR_KEYS] ?? null)[$key]));
    }

    /**
     * Whether clicks are counted: switched on in the settings and the table exists.
     */
    public static function enabled(): bool
    {
        $value = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['stats'])['stats'] ?? '1';

        return $value !== '0' && self::hasTable();
    }

    /**
     * Switches the statistics on or off for all users.
     */
    public static function setEnabled(bool $enabled): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['stats' => $enabled ? '1' : '0']);
    }

    /**
     * Since when clicks are counted ("YYYY-MM-DD HH:MM:SS", '' = nothing counted yet).
     */
    public static function since(): string
    {
        return Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['stats_since'])['stats_since'] ?? '');
    }

    /**
     * Counts a click on the entry with this key (KEY_PATTERN). Unknown formats are ignored, and keys
     * of entries the user's menu did not show (see rememberKeys()). Nothing is counted while the Pro
     * functions are switched off (the statistics are one; the counts so far stay, see Pro).
     */
    public static function add(string $key): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if (preg_match(self::KEY_PATTERN, $key) !== 1 || !self::isKnownKey($key) || !self::enabled() || !Pro::usable()) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        if (self::since() === '') {
            Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['stats_since' => $now]);
        }
        // Counted for the profile the user works with
        $profile = Cast::int(Cast::array($_SESSION['glpiactiveprofile'] ?? null)['id'] ?? 0);
        $where = ['entry_key' => $key, 'profiles_id' => $profile];
        // Usual case: the entry has its row already – one more click. With GLPI's query builder
        // (no SQL text): "clicks" = "clicks" + 1 in one statement, so two clicks at the same time
        // both count.
        if (self::addClick($where, $now)) {
            return;
        }
        // A new entry: only while the table has room (see MAX_KEYS)
        if (Cast::int(Cast::array($DB->request(['COUNT' => 'cpt', 'FROM' => self::TABLE])->current())['cpt'] ?? 0) >= self::MAX_KEYS) {
            return;
        }
        try {
            $DB->insert(self::TABLE, $where + ['clicks' => 1, 'date_mod' => $now]);
        } catch (Throwable $e) {
            // Two first clicks at the same time: the unique key lets one insert through, the other
            // one adds its click to that row. Any other error is passed on.
            if (!self::addClick($where, $now)) {
                throw $e;
            }
        }
    }

    /**
     * Adds one click to the row of an entry and profile; false if there is no such row yet.
     * ("impure": the answer depends on the database, a second call can differ from the first)
     *
     * @param array{entry_key: string, profiles_id: int} $where
     *
     * @phpstan-impure
     */
    private static function addClick(array $where, string $now): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        $DB->update(self::TABLE, ['clicks' => new QueryExpression($DB->quoteName('clicks') . ' + 1'), 'date_mod' => $now], $where);
        // (GLPI 12 renamed affectedRows() to getAffectedRows())
        $method = method_exists($DB, 'getAffectedRows') ? 'getAffectedRows' : 'affectedRows';

        return Cast::int($DB->$method()) > 0;
    }

    /**
     * Number of clicks of each entry of a layout (entry id => clicks; entries never clicked: 0):
     * of one profile, or of all together ($profiles_id null).
     *
     * @param LayoutData $layout
     *
     * @return array<string, int>
     */
    public static function forLayout(array $layout, ?int $profiles_id = null): array
    {
        return array_map(static fn(array $stat): int => $stat['clicks'], self::ofLayout($layout, $profiles_id));
    }

    /**
     * Clicks and the day of the last click ("YYYY-MM-DD", '' = never) of each entry of a layout,
     * of one profile or of all together ($profiles_id null).
     *
     * @param LayoutData $layout
     *
     * @return array<string, array{clicks: int, last: string}>
     */
    public static function ofLayout(array $layout, ?int $profiles_id = null): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $by_key = [];
        if (self::hasTable()) {
            $query = ['SELECT' => ['entry_key', 'clicks', 'date_mod'], 'FROM' => self::TABLE];
            if ($profiles_id !== null && $DB->fieldExists(self::TABLE, 'profiles_id')) {
                $query['WHERE'] = ['profiles_id' => $profiles_id];
            }
            foreach ($DB->request($query) as $row) {
                $row  = Cast::array($row);
                $key  = Cast::string($row['entry_key'] ?? '');
                $last = substr(Cast::string($row['date_mod'] ?? ''), 0, 10);
                $by_key[$key] = [
                    'clicks' => ($by_key[$key]['clicks'] ?? 0) + Cast::int($row['clicks'] ?? 0),
                    // "YYYY-MM-DD" compare correctly as strings
                    'last'   => max($by_key[$key]['last'] ?? '', $last),
                ];
            }
        }
        $stats = [];
        foreach (self::countedEntries($layout) as $entry) {
            $stats[$entry['id']] = $by_key[MenuRenderer::clickHash($entry['id'])] ?? ['clicks' => 0, 'last' => ''];
        }

        return $stats;
    }

    /**
     * The entries of a layout whose clicks are counted: those of the sections (not separators),
     * the own links of the header and the footer (not the sections of the menu or the parts of
     * GLPI's top bar shown there) and the entries of the user menu (not separators, not the choices
     * of profile and language).
     *
     * @param LayoutData $layout
     *
     * @return list<Entry>
     */
    private static function countedEntries(array $layout): array
    {
        $entries = [];
        foreach ($layout['sectors'] as $sector) {
            foreach ($sector['entries'] as $entry) {
                if (($entry['kind'] ?? 'link') !== 'separator') {
                    $entries[] = $entry;
                }
            }
        }
        foreach ([$layout['header'] ?? null, $layout['footer'] ?? null] as $bar) {
            foreach (is_array($bar) ? $bar['entries'] : [] as $entry) {
                if (($entry['custom'] ?? false) === true && ($entry['kind'] ?? 'link') === 'link') {
                    $entries[] = $entry;
                }
            }
        }
        foreach ($layout['usermenu'] ?? [] as $entry) {
            if (($entry['kind'] ?? 'link') !== 'separator' && !in_array($entry['key'] ?? '', UserMenu::FIXED_TEXT, true)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Deletes all counted clicks; counting starts again with the next click.
     */
    public static function reset(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if (self::hasTable()) {
            $DB->delete(self::TABLE, ['id' => ['>', 0]]);
        }
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['stats_since']);
    }

    /** Whether the table exists (once known per request; $fresh: ask the database). */
    public static function hasTable(bool $fresh = false): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($fresh || self::$has_table === null) {
            self::$has_table = $DB->tableExists(self::TABLE, !$fresh);
        }

        return self::$has_table;
    }
}
