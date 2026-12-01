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
 * The header: a bar at the top of every page of GLPI, above GLPI's own top bar – the sister of the
 * footer (see Footer, whose methods it uses): own links, separators and whole sections of the main
 * menu (opening downwards there), and the parts of GLPI's top bar (Footer::WIDGETS: breadcrumbs,
 * GLPI's search, the user menu), which menumanager.js moves into it. Part of a layout ("header",
 * see Layout), so it applies like the layout. In the editor a section at the top: hidden
 * ("hidden"), fixed at the top of the window ("fixed"), its links aligned ("align") – and
 * "hide_glpi": GLPI's top bar below it is hidden (only while the user menu is in the header, so
 * changing the profile or the entity and logging out stay possible; hidden by itself once all
 * parts of it are in the header, nothing is left to show there; only with GLPI's menu as a
 * column, where that bar holds only the breadcrumbs, the search and the user menu). It stands
 * between GLPI's menu and the extra menu; with "full" over the whole width of the page, both menus
 * then start below it, so it never covers them. "search_expand": GLPI's search in the header shows
 * only its magnifier and opens with a click on it, to leave room for other things.
 * Its colours, background image, font size and height are settings of the appearance
 * (Appearance, "header_…").
 *
 * @phpstan-import-type FooterData from Layout
 * @phpstan-import-type HeaderData from Layout
 * @phpstan-import-type Sector from Layout
 */
final class Header
{
    /** Id of the "section" of the header in the editor. */
    public const SECTOR_ID = 'header';

    /**
     * The stored header, cleaned (null if there is none; see Footer::sanitize()), with "hide_glpi".
     *
     * @param array<string, true> $seen
     *
     * @return HeaderData|null
     */
    public static function sanitize(mixed $raw, array &$seen = []): ?array
    {
        $bar = Footer::sanitize($raw, $seen, self::SECTOR_ID);
        if ($bar === null) {
            return null;
        }

        $raw = Cast::array($raw);

        return $bar + ['hide_glpi' => (bool) ($raw['hide_glpi'] ?? false), 'search_expand' => (bool) ($raw['search_expand'] ?? false)];
    }

    /**
     * The header for the editor: the stored one, else an empty one (not fixed, links spread, between the menus).
     *
     * @param HeaderData|null $stored
     *
     * @return HeaderData
     */
    public static function complete(?array $stored): array
    {
        return $stored ?? ['hidden' => false, 'fixed' => false, 'align' => 'spread', 'entries' => [], 'full' => false, 'hide_glpi' => false, 'search_expand' => false];
    }

    /**
     * Ids of the sections of the main menu shown in the header (none while it is hidden).
     *
     * @param HeaderData|null $header
     *
     * @return list<string>
     */
    public static function sectors(?array $header): array
    {
        return Footer::sectors(self::asBar($header));
    }

    /**
     * Whether GLPI's top bar below is hidden: the header is shown and holds the user menu, and this
     * was asked for or all parts of GLPI's top bar are in the header (nothing is left in it).
     *
     * @param HeaderData|null $header
     */
    public static function hidesGlpi(?array $header): bool
    {
        if ($header === null || $header['hidden']) {
            return false;
        }
        $kinds = array_map(static fn(array $entry): string => $entry['kind'] ?? '', $header['entries']);

        return in_array('usermenu', $kinds, true) && ($header['hide_glpi'] || array_diff(Footer::WIDGETS, $kinds) === []);
    }

    /**
     * The header for the preview of the editor (see Footer::preview()), with "hide_glpi".
     *
     * @param HeaderData|null $header
     * @param list<Sector>    $sectors
     *
     * @return array{fixed: bool, align: string, items: list<array<string, mixed>>, full: bool, hide_glpi: bool, search_expand: bool}|null
     */
    public static function preview(?array $header, array $sectors, string $language, int $profiles_id): ?array
    {
        $preview = Footer::preview(self::asBar($header), $sectors, $language, $profiles_id);

        // (with "search_expand": the search shows only its magnifier until it is clicked)
        return $preview !== null ? $preview + ['hide_glpi' => self::hidesGlpi($header), 'search_expand' => $header['search_expand'] ?? false] : null;
    }

    /**
     * The header as menumanager.js builds it (see Footer::render()), with "hide_glpi" and "search_expand".
     *
     * @param HeaderData|null $header
     *
     * @return array{fixed: bool, align: string, items: list<array<string, mixed>>, full: bool, hide_glpi: bool, search_expand: bool}|null
     */
    public static function render(?array $header, string $language, int $profiles_id, ?Audience $audience, ?callable $can_open, string $root_doc): ?array
    {
        $render = Footer::render(self::asBar($header), $language, $profiles_id, $audience, $can_open, $root_doc);

        return $render !== null ? $render + ['hide_glpi' => self::hidesGlpi($header), 'search_expand' => $header['search_expand'] ?? false] : null;
    }

    /**
     * The header without its own key, as Footer takes it.
     *
     * @param HeaderData|null $header
     *
     * @return FooterData|null
     */
    private static function asBar(?array $header): ?array
    {
        if ($header === null) {
            return null;
        }

        return ['hidden' => $header['hidden'], 'fixed' => $header['fixed'], 'align' => $header['align'], 'entries' => $header['entries'], 'full' => $header['full'] ?? false];
    }
}
