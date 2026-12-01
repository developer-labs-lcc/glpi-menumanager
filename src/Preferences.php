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

/**
 * Settings of the editor, per user (button "Settings" in the editor), stored in the table
 * glpi_plugin_menumanager_preferences:
 *
 * - "enter":  what the Enter key does in the edit dialog: "apply" (default: only take the change
 *             into the editor) or "apply_save" (apply and save the menu at once),
 * - "panel":  "on" shows the sections marked "Side panel" in an own panel opposite GLPI's menu
 *             (wide windows; see MenuRenderer::PANEL_CLASS, public/js/panel.js), "off" keeps
 *             them in GLPI's menu,
 * - "panel_fold": "yes" = the extra menu is folded (only its icons; button at its bottom),
 * - "autohide_glpi", "autohide_panel", "autohide_header", "autohide_footer": "on" = the menu hides
 *   at the edge of the window and slides out on the mouse (see AutoHide); "autohide_mode": over the
 *   page ("overlay") or pushing it aside ("push"); "autohide_edge": width of the strip left (px),
 * - "hiding_hint": "hide" = the hint about hiding at the top of the editor is not shown any more,
 * - "panel_width": from which width of the window (px) the extra menu is a column,
 * - "fold_sync": "yes" = GLPI's menu and the extra menu are collapsed and expanded together; the
 *   extra menu then takes the folded state of GLPI's menu (GLPI's own setting "fold_menu"),
 * - "recent": "on" shows the section "Recently viewed" in the menu (see Recent),
 * - "favorites_place": where the favorites are shown (with the group "Frequently visited", which
 *   is part of them): "glpi" (default: at the top of GLPI's menu), "panel" (at the top of the extra
 *   menu), "footer" (at the left end of the footer bar) or "usermenu" (an expandable entry in GLPI's
 *   user menu); "recent_place": the same for "Recently viewed", also "favorites" (default: where the
 *   favorites are) and "none" (not shown; still recorded while "recent" is "on"). "panel" and
 *   "footer" only while the user has them (MenuHook::personalPlaces(): the extra menu switched on
 *   and sections marked for it, a footer in the layout) – otherwise the user menu. They replace
 *   "quick_favorites", "quick_pages" and "quick_pages_list" (the first favorites and a list of
 *   pages besides the menu; taken over by sanitize(): a group set to the footer or the user menu
 *   goes there, "Recently viewed" only if it was the list chosen) and the even older "favbar" and
 *   "quick_frequent",
 * - "frequent": "on" counts the clicks of the user on menu entries and shows the pages opened most
 *   as the group "Frequently visited" below the favorites (see Frequent); "off" does neither.
 *
 * Settings not listed in CHOICES (e.g. "dialog_view" of a former test version, or "panel_narrow":
 * the extra menu of narrow windows now always lies above the page) are left out by
 * sanitize(), so old stored values do no harm and disappear when the settings are saved again.
 */
final class Preferences
{
    public const TABLE = 'glpi_plugin_menumanager_preferences';

    /** Allowed values of each setting; the first one is the default. */
    public const CHOICES = [
        // (default "apply": Enter only takes the change into the editor, saving stays a decision)
        'enter'      => ['apply', 'apply_save'],
        'panel'      => ['off', 'on'],
        'panel_fold' => ['no', 'yes'],
        'panel_width' => ['1400', '1200', '992', '1600'],
        'hiding_hint'     => ['show', 'hide'],
        'autohide_glpi'   => ['off', 'on'],
        'autohide_panel'  => ['off', 'on'],
        'autohide_header' => ['off', 'on'],
        'autohide_footer' => ['off', 'on'],
        'autohide_mode'   => ['overlay', 'push'],
        'autohide_edge'   => ['4', '2', '8'],
        'fold_sync'  => ['no', 'yes'],
        'recent'     => ['on', 'off'],
        // Where the favorites and "Recently viewed" are shown (see MenuHook::personalPlaces(),
        // favorites.js); the first value of each is the default
        'favorites_place' => ['glpi', 'panel', 'footer', 'usermenu'],
        'recent_place'    => ['favorites', 'none', 'glpi', 'panel', 'footer', 'usermenu'],
        // Group "Frequently visited" below the favorites (see Frequent)
        'frequent'   => ['on', 'off'],
    ];

    /**
     * Settings of a Pro function (the extra menu): after the trial without an unlocking they stay as
     * stored for every user (see Pro::usable(); the settings show them locked) – also when settings
     * are saved or imported.
     */
    public const PRO_SETTINGS = ['panel', 'panel_width'];

    /**
     * $wanted with the stored values of PRO_SETTINGS of the user while the Pro functions are switched
     * off (unchanged otherwise).
     *
     * @param array<mixed> $wanted
     *
     * @return array<mixed>
     */
    public static function keepFrozen(int $users_id, array $wanted): array
    {
        if (Pro::usable()) {
            return $wanted;
        }

        return array_intersect_key(self::get($users_id), array_flip(self::PRO_SETTINGS)) + $wanted;
    }

    /**
     * Only known settings with allowed values; everything else gets the default.
     *
     * @return array<string, string>
     */
    public static function sanitize(mixed $values): array
    {
        if (is_array($values)) {
            $values = self::migrate($values);
        }
        $settings = [];
        foreach (self::CHOICES as $name => $choices) {
            $value = is_array($values) ? ($values[$name] ?? null) : null;
            $settings[$name] = in_array($value, $choices, true) ? $value : $choices[0];
        }

        return $settings;
    }

    /**
     * Takes over the settings of former versions (only while the new ones are not stored yet):
     * "quick_favorites" / "quick_pages" / "quick_pages_list" showed the first favorites and a list of
     * pages besides the menu, each group off, in the footer bar or in the user menu. A group shown in
     * the footer bar or the user menu goes there now ("favorites_place"; "recent_place" only if the
     * list was "Recently viewed" – "Frequently visited" is part of the favorites now and goes with
     * them). Before them "favbar" = "on" (a bar of its own with the first favorites and "Frequently
     * visited") put both into the footer bar, and "quick_frequent" of a test version was the place of
     * the list.
     *
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function migrate(array $values): array
    {
        $old_bar   = ($values['favbar'] ?? null) === 'on' ? 'footer' : null;
        $favorites = $values['quick_favorites'] ?? $old_bar;
        $pages     = $values['quick_pages'] ?? $values['quick_frequent'] ?? $old_bar;
        $list      = $values['quick_pages_list'] ?? 'frequent';
        if (!isset($values['favorites_place']) && in_array($favorites, ['footer', 'usermenu'], true)) {
            $values['favorites_place'] = $favorites;
        }
        if (!isset($values['recent_place']) && $list === 'recent' && in_array($pages, ['footer', 'usermenu'], true)) {
            $values['recent_place'] = $pages;
        }

        return $values;
    }

    /**
     * Stored rows of the users read in this request (users_id => row, [] = none). Every page reads
     * the row of the user several times (settings, favorites, recently viewed, appearance, …):
     * once from the database is enough.
     *
     * @var array<int, array<mixed>>
     */
    private static array $rows = [];

    /**
     * The stored row of a user as a list of no or one row (for "foreach … as $row"), read once per
     * request. Each column is read by its own class (Favorites, Recent, Frequent, Appearance, HelpRatings).
     *
     * @return list<array<mixed>>
     */
    public static function stored(int $users_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0) {
            return [];
        }
        if (!array_key_exists($users_id, self::$rows)) {
            self::$rows[$users_id] = [];
            if ($DB->tableExists(self::TABLE)) {
                foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['users_id' => $users_id], 'LIMIT' => 1]) as $row) {
                    self::$rows[$users_id] = Cast::array($row);
                }
            }
        }

        return self::$rows[$users_id] !== [] ? [self::$rows[$users_id]] : [];
    }

    /** @var array<string, bool> whether a column of the table exists (once known per request) */
    private static array $columns = [];

    /**
     * Whether a column of the table exists ("favorites", "recent", "appearance", "help_ratings", "frequent" were
     * added by later versions; until the installation has run again they are missing). Once known
     * per request; $fresh: ask the database.
     */
    public static function hasColumn(string $column, bool $fresh = false): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($fresh || !isset(self::$columns[$column])) {
            self::$columns[$column] = $DB->tableExists(self::TABLE, !$fresh) && $DB->fieldExists(self::TABLE, $column, !$fresh);
        }

        return self::$columns[$column];
    }

    /**
     * Forgets the rows read (see stored()): called after every change of the table, so the next
     * read gets the stored values.
     */
    public static function forget(): void
    {
        self::$rows = [];
    }

    /**
     * The settings of a user (defaults for settings not saved yet).
     *
     * @return array<string, string>
     */
    public static function get(int $users_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $saved = null;
        if ($users_id > 0 && $DB->tableExists(self::TABLE)) {
            foreach (self::stored($users_id) as $row) {
                try {
                    $saved = json_decode(Cast::string(Cast::array($row)['settings'] ?? ''), true);
                } catch (JsonException) {
                    $saved = null;
                }
            }
        }

        return self::sanitize($saved);
    }

    /**
     * Saves the settings of a user (unknown settings and values are replaced by the defaults).
     *
     * @return array<string, string> the saved settings
     */
    public static function save(int $users_id, mixed $values): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $settings = self::sanitize($values);
        if ($users_id > 0 && $DB->tableExists(self::TABLE)) {
            $DB->updateOrInsert(self::TABLE, [
                'settings' => json_encode($settings),
                'date_mod' => date('Y-m-d H:i:s'),
            ], ['users_id' => $users_id]);
            self::forget();
        }

        return $settings;
    }

    /**
     * The users with stored settings or favorites.
     *
     * @return list<int>
     */
    public static function userIds(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $users = [];
        if ($DB->tableExists(self::TABLE)) {
            foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => self::TABLE]) as $row) {
                $users[] = Cast::int(Cast::array($row)['users_id'] ?? 0);
            }
        }

        return $users;
    }

    /**
     * "Reset everything": removes the settings and favorites of all users.
     */
    public static function deleteAll(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['id' => ['>', 0]]);
        }
        self::forget();
    }

    /**
     * Removes the settings of a deleted user.
     */
    public static function deleteForUser(int $users_id): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id > 0 && $DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['users_id' => $users_id]);
        }
        self::forget();
    }
}
