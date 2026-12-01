<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-04
 */

namespace GlpiPlugin\Menumanager;

use DBmysql;
use JsonException;
use Session;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\strtotime;

/**
 * "Frequently visited": the pages of the menu a user opens most, shown automatically as a small grey
 * group below the user's favorites (in the section "Favorites" of GLPI's menu, also when it is
 * folded), each with a star to take it into the favorites (favorites.js) – it then leaves the group.
 * It is a part of the favorites and goes where they go (personal setting "favorites_place": GLPI's
 * menu, the extra menu, the footer bar or the user menu, see MenuHook::placePersonalSections()).
 *
 * Counted per user and only for this purpose: a click on an entry of the menu (marked with its click
 * key, see MenuRenderer::clickKey(); menumanager.js reports it to Controller\StatsController) adds a
 * point to the entry's score in the user's own row of glpi_plugin_menumanager_preferences (column
 * "frequent", JSON: key => score and the day it was last updated). Nobody else sees it: it is not
 * part of the usage statistics (which count clicks of all users together, see Stats), not exported,
 * not synchronised; only the backup of the plugin holds it like the rest of the table.
 *
 * The scores decay: they are halved every HALF_LIFE_DAYS days (exponentially, day by day), so the
 * group follows what the user does now – a page opened daily for a while stays on top, one no longer
 * opened drops out after a few weeks (below DROP_SCORE it is forgotten). A page is shown from
 * MIN_SCORE points (e.g. opened twice today, or about three times in the last week), at most SHOWN
 * pages, never one that is a favorite already.
 *
 * Only for users with the right "Own menu" (the star adds to the favorites, which need it), and only
 * while their personal setting "frequent" is "on" (switched off: nothing is counted or shown; the
 * counts so far stay until "Forget" in the settings, see clear()). A free function.
 *
 * The functions on scores and menus work on plain arrays, so they can be tested without GLPI.
 *
 * @phpstan-type Score array{s: float, d: string}
 * @phpstan-type Scores array<string, Score>
 */
final class Frequent
{
    /** Most pages shown in the group. */
    public const SHOWN = 5;

    /** Most entries kept per user (the highest scores; menus have more entries, few are used often). */
    public const STORED = 40;

    /** Days after which a score is half of what it was. */
    public const HALF_LIFE_DAYS = 7;

    /** Score from which a page is shown. */
    public const MIN_SCORE = 2.0;

    /** Score below which an entry is forgotten. */
    public const DROP_SCORE = 0.1;

    /** Class on the icon of the pages of the group (menumanager.js, favorites.js and the stylesheet find them by it). */
    public const ITEM_CLASS = 'mm-frequent';

    /** Class on the icon of the heading of the group. */
    public const HEADING_CLASS = 'mm-frequent-heading';

    /** Start of the keys of the group's items in the section of the favorites (GLPI's menu array). */
    public const CONTENT_PREFIX = 'mm-frequent-';

    /**
     * Whether the group is counted and shown for the user: right "Own menu", the column exists and
     * the personal setting "frequent" is "on".
     */
    public static function enabled(int $users_id): bool
    {
        return $users_id > 0 && Rights::canPersonal() && self::hasColumn() && Preferences::get($users_id)['frequent'] === 'on';
    }

    /**
     * A click of the logged-in user on the entry with this click key (Controller\StatsController).
     * Ignored for keys of another form, keys of entries the user's menu did not show (see
     * Stats::rememberKeys(), so nobody can fill the list with made-up keys) and while it is switched off.
     */
    public static function count(string $key): void
    {
        $users_id = Cast::int(Session::getLoginUserID());
        // (only entries of the main menu: the group shows pages of the menu, so own links of the
        // header, the footer and the user menu do not count here)
        if (preg_match(Stats::KEY_PATTERN, $key) !== 1 || !Stats::isKnownKey($key, false) || !self::enabled($users_id)) {
            return;
        }
        self::store($users_id, self::add(self::load($users_id), $key, date('Y-m-d')));
    }

    /**
     * The score of an entry on $today: its stored score halved for every HALF_LIFE_DAYS days since
     * the day it was stored (0 for an invalid day).
     *
     * @param Score $score
     */
    public static function score(array $score, string $today): float
    {
        $days = self::daysBetween($score['d'], $today);
        if ($days === null) {
            return 0.0;
        }

        // 0.5 ** (days / half-life): after HALF_LIFE_DAYS days half, after twice as many a quarter, …
        return $score['s'] * (0.5 ** (max(0, $days) / self::HALF_LIFE_DAYS));
    }

    /**
     * The scores after a click on $key on $today: all scores decayed to today (those below
     * DROP_SCORE forgotten), one point more for $key; at most STORED entries (the highest, $key
     * always kept, so a new page can rise).
     *
     * @param Scores $scores
     *
     * @return Scores
     */
    public static function add(array $scores, string $key, string $today): array
    {
        $result = [];
        foreach ($scores as $other => $score) {
            $now = self::score($score, $today);
            // (keys of digits only, e.g. "12345678", are integers in PHP arrays: compared as text)
            if ((string) $other !== $key && $now >= self::DROP_SCORE) {
                $result[$other] = ['s' => round($now, 4), 'd' => $today];
            }
        }
        // The highest ones before the clicked one is added (it is always kept)
        uasort($result, static fn(array $a, array $b): int => $b['s'] <=> $a['s']);
        $result = array_slice($result, 0, self::STORED - 1, true);
        $result[$key] = ['s' => round((isset($scores[$key]) ? self::score($scores[$key], $today) : 0.0) + 1, 4), 'd' => $today];

        return $result;
    }

    /**
     * The keys of the entries that may be shown on $today (score at least MIN_SCORE), highest
     * first (the same score: the key, so the order does not jump).
     *
     * @param Scores $scores
     *
     * @return list<string>
     */
    public static function ranking(array $scores, string $today): array
    {
        $ranked = [];
        foreach ($scores as $key => $score) {
            $now = self::score($score, $today);
            if ($now >= self::MIN_SCORE) {
                $ranked[(string) $key] = $now;
            }
        }
        uksort($ranked, static fn(int|string $a, int|string $b): int => [$ranked[$b], (string) $a] <=> [$ranked[$a], (string) $b]);

        // As text again (keys of digits only became integers in the array)
        return array_map(strval(...), array_keys($ranked));
    }

    /**
     * Stored scores, cleaned: keys of 8 hexadecimal digits (see Stats::KEY_PATTERN) with a score
     * above 0 (at most 1,000,000) and a day "YYYY-MM-DD"; at most STORED (the highest).
     *
     * @return Scores
     */
    public static function sanitize(mixed $scores): array
    {
        $clean = [];
        foreach (is_array($scores) ? $scores : [] as $key => $score) {
            $key = (string) $key;
            if (!is_array($score) || preg_match(Stats::KEY_PATTERN, $key) !== 1) {
                continue;
            }
            $points = is_int($score['s'] ?? null) || is_float($score['s'] ?? null) ? (float) $score['s'] : 0.0;
            $day    = Cast::string($score['d'] ?? '');
            if (!is_finite($points) || $points <= 0 || self::daysBetween($day, $day) === null) {
                continue;
            }
            $clean[$key] = ['s' => min($points, 1000000.0), 'd' => $day];
        }
        uasort($clean, static fn(array $a, array $b): int => $b['s'] <=> $a['s']);

        return array_slice($clean, 0, self::STORED, true);
    }

    /**
     * GLPI's menu array (as MenuRenderer::render() made it) with the group "Frequently visited" at
     * the end of the section of the favorites: a heading $group_label and copies of the entries of
     * the menu whose click keys come first in $ranked (see ranking()) – at most $limit, only
     * entries shown in the menu (not hidden ones, not separators, not the personal sections), only
     * pages of this GLPI that can be favorites (not other websites, embedded websites or texts),
     * none whose page is in $favorite_pages and each page once. Without favorites the section is
     * added at the top, named $favorites_label. Nothing found: the menu unchanged.
     *
     * The copies keep the icon with its classes (also the click key: a click on them counts for the
     * same entry, reported as personal, see menumanager.js) and get ITEM_CLASS.
     *
     * @param array<mixed>  $menu
     * @param list<string>  $ranked
     * @param list<string>  $favorite_pages
     *
     * @return array<mixed>
     */
    public static function withGroup(array $menu, array $ranked, array $favorite_pages, string $favorites_label, string $group_label, int $limit = self::SHOWN): array
    {
        if ($ranked === [] || $limit <= 0) {
            return $menu;
        }
        $favorites_key = 'mm-' . Favorites::SECTOR_ID;
        $personal      = array_map(static fn(string $id): string => 'mm-' . $id, MenuRenderer::PERSONAL_SECTORS);
        $favorites     = array_flip($favorite_pages);
        // Click key => the first entry of the menu with it
        $by_key = [];
        foreach ($menu as $sector_key => $sector) {
            $sector = Cast::array($sector);
            if (in_array((string) $sector_key, $personal, true) || self::hasClass(Cast::string($sector['icon'] ?? ''), MenuRenderer::HIDDEN_CLASS)) {
                continue;
            }
            foreach (Cast::array($sector['content'] ?? null) as $item) {
                $item = Cast::array($item);
                $icon = Cast::string($item['icon'] ?? '');
                $page = Cast::string($item['page'] ?? '');
                // The class "mm-k-" followed by the 8 hexadecimal digits of the key, as a whole class
                if ($page === '' || $page === MenuRenderer::SEPARATOR_PAGE || self::hasClass($icon, MenuRenderer::HIDDEN_CLASS)
                    || preg_match('/(?:^|\s)' . MenuRenderer::CLICK_CLASS . '-([0-9a-f]{8})(?:\s|$)/', $icon, $match) !== 1) {
                    continue;
                }
                $by_key[$match[1] ?? ''] ??= ['title' => Cast::string($item['title'] ?? ''), 'page' => $page, 'icon' => $icon];
            }
        }
        $items = [];
        $pages = [];
        foreach ($ranked as $key) {
            $item = $by_key[$key] ?? null;
            // Only pages that the star can take into the favorites (see Favorites::normalizePage())
            $normal = $item !== null ? Favorites::normalizePage($item['page']) : '';
            if ($item === null || $normal === '' || isset($favorites[$normal]) || isset($pages[$normal])) {
                continue;
            }
            $pages[$normal] = true;
            $items[self::CONTENT_PREFIX . $key] = ['title' => $item['title'], 'page' => $item['page'], 'icon' => trim($item['icon'] . ' ' . self::ITEM_CLASS)];
            if (count($items) >= $limit) {
                break;
            }
        }
        if ($items === []) {
            return $menu;
        }
        $content = [self::CONTENT_PREFIX . 'heading' => [
            'title' => $group_label,
            'page'  => MenuRenderer::SEPARATOR_PAGE,
            'icon'  => MenuRenderer::SEPARATOR_CLASS . ' ' . MenuRenderer::HEADING_CLASS . ' ' . self::HEADING_CLASS,
        ]] + $items;
        if (is_array($menu[$favorites_key] ?? null)) {
            $menu[$favorites_key]['content'] = Cast::array($menu[$favorites_key]['content'] ?? null) + $content;

            return $menu;
        }

        // No favorites (or none shown): the section of the favorites with the group only, at the top
        return [$favorites_key => [
            'title'   => $favorites_label,
            'icon'    => Favorites::SECTOR_ICON,
            'types'   => [],
            'content' => $content,
            'default' => reset($items)['page'],
        ]] + $menu;
    }

    /**
     * The menu with the group for the logged-in user (see withGroup(); MenuHook::redefineMenus()),
     * unchanged while it is switched off for the user.
     *
     * @param array<mixed> $menu
     *
     * @return array<mixed>
     */
    public static function addToMenu(array $menu, string $interface): array
    {
        $users_id = Cast::int(Session::getLoginUserID());
        if (!self::enabled($users_id)) {
            return $menu;
        }
        $ranked = self::ranking(self::load($users_id), date('Y-m-d'));
        if ($ranked === []) {
            return $menu;
        }
        $favorite_pages = [];
        foreach (Favorites::load($users_id, $interface) as $entry) {
            if (($entry['kind'] ?? 'link') === 'link' && ($entry['url'] ?? '') !== '') {
                $favorite_pages[] = Favorites::normalizePage($entry['url'] ?? '');
            }
        }

        return self::withGroup($menu, $ranked, $favorite_pages, __('Favorites', 'menumanager'), __('Frequently visited', 'menumanager'));
    }

    /** Whether a list of classes ("a b c") holds $class as a whole class. */
    private static function hasClass(string $classes, string $class): bool
    {
        return in_array($class, explode(' ', $classes), true);
    }

    /**
     * Whole days from $from to $to (both "YYYY-MM-DD"), or null if one of them is no valid day.
     */
    private static function daysBetween(string $from, string $to): ?int
    {
        // ^\d{4}-\d{2}-\d{2}$ = a day "YYYY-MM-DD"; checkdate() refuses e.g. 2026-02-30
        foreach ([$from, $to] as $day) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1 || !checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))) {
                return null;
            }
        }

        // At noon: no day is lost or counted twice when the clock changes for summer time
        return (int) round((strtotime($to . ' 12:00') - strtotime($from . ' 12:00')) / 86400);
    }

    /**
     * The stored scores of a user.
     *
     * @return Scores
     */
    public static function load(int $users_id): array
    {
        if ($users_id <= 0 || !self::hasColumn()) {
            return [];
        }
        foreach (Preferences::stored($users_id) as $row) {
            try {
                return self::sanitize(json_decode(Cast::string(Cast::array($row)['frequent'] ?? '') ?: '[]', true));
            } catch (JsonException) {
                return [];
            }
        }

        return [];
    }

    /**
     * Stores the scores of a user.
     *
     * @param Scores $scores
     */
    private static function store(int $users_id, array $scores): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $DB->updateOrInsert(Preferences::TABLE, [
            // (an object also when empty, so the column always holds the same kind of JSON)
            'frequent' => json_encode((object) $scores),
            'date_mod' => date('Y-m-d H:i:s'),
        ], ['users_id' => $users_id]);
        Preferences::forget();
    }

    /**
     * "Forget" (settings, tab Personal): deletes the counts of a user; counting goes on while the
     * setting is on.
     */
    public static function clear(int $users_id): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id > 0 && self::hasColumn()) {
            $DB->update(Preferences::TABLE, ['frequent' => null, 'date_mod' => date('Y-m-d H:i:s')], ['users_id' => $users_id]);
            Preferences::forget();
        }
    }

    /** Whether the column "frequent" exists (once known per request; $fresh: ask the database). */
    public static function hasColumn(bool $fresh = false): bool
    {
        return Preferences::hasColumn('frequent', $fresh);
    }
}
