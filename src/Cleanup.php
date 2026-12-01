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

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * "Clean up" (Pro function "cleanup"): what in a layout is probably no longer needed or broken, each
 * with the id of the section or entry it is about. The editor lists the problems with direct actions
 * (hide, remove the period, remove unknown values, edit, show; see editor.js) – every fix is a change
 * of the editor, saved with "Save".
 *
 * Works on plain arrays only (tested without GLPI): what only the database knows is passed in
 * $known by the controller (see Controller\ToolsController::cleanup()).
 *
 * Kinds, in the order they are listed:
 * - unused: entries of the main menu nobody clicked since the statistics were started (only while
 *   the clicks are counted; not hidden ones, separators or the entry of the editor),
 * - expired: own sections, links and separators whose period ("until") is over,
 * - unknown_limit: limits to groups, entities, profiles or users that do not exist (any more),
 * - missing_target: links to a saved search, form, article, document or ITIL category that does not
 *   exist (any more),
 * - bad_url: own links to a page of this GLPI that does not exist (a page below /front/ that is no
 *   file and no type of GLPI, a file below /ajax/, a plugin that is not active); no other website is
 *   asked,
 * - duplicate: the same page twice in the main menu (own links, entries of GLPI with another page
 *   or their own one; hidden ones not counted),
 * - empty_section: own sections without links (none or only separators).
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Entry from Layout
 * @phpstan-type Known array{today: string, groups?: list<int>|null, entities?: list<int>|null, profiles?: list<int>|null, missing_logins?: list<string>, missing_targets?: list<string>, bad_pages?: list<string>, clicks?: array<string, int>|null}
 * @phpstan-type Problem array{kind: string, id: string, list: string, detail: array<string, mixed>}
 */
final class Cleanup
{
    public const KINDS = ['unused', 'expired', 'unknown_limit', 'missing_target', 'bad_url', 'duplicate', 'empty_section'];

    /** Limits whose values may point to something that does not exist (see unknownLimits()). */
    private const LIMIT_LISTS = ['groups', 'entities', 'profiles', 'users', 'not_users'];

    /**
     * The problems of a layout (as in the editor: completed, see Layout::complete(); also the user
     * menu, the header and the footer), sorted by KINDS.
     *
     * @param array<string, mixed> $layout
     * @param Known                $known
     *
     * @return list<Problem>
     */
    public static function find(array $layout, array $known): array
    {
        $problems = array_fill_keys(self::KINDS, []);
        $editor = Layout::EDITOR_ENTRY_ID;

        // Every list of entries: the sections of the main menu, the user menu, the header, the footer
        $lists = [];
        foreach (Cast::array($layout['sectors'] ?? null) as $sector) {
            if (!is_array($sector) || !is_string($sector['id'] ?? null) || in_array($sector['id'], MenuRenderer::PERSONAL_SECTORS, true)) {
                continue;
            }
            $lists[] = ['id' => $sector['id'], 'main' => true, 'node' => $sector, 'entries' => Cast::array($sector['entries'] ?? null)];
        }
        $lists[] = ['id' => 'usermenu', 'main' => false, 'node' => null, 'entries' => Cast::array($layout['usermenu'] ?? null)];
        foreach (['header', 'footer'] as $bar) {
            $lists[] = ['id' => $bar, 'main' => false, 'node' => null, 'entries' => Cast::array(Cast::array($layout[$bar] ?? null)['entries'] ?? null)];
        }

        $pages = [];   // page => ids of the entries opening it (duplicates)
        foreach ($lists as $list) {
            $sector = $list['node'];
            if (is_array($sector)) {
                self::checkNode($problems, $sector, '', $known);
                // An own section with no link in it (none, or only separators)
                $links = array_filter($list['entries'], static fn(mixed $entry): bool => is_array($entry) && ($entry['kind'] ?? 'link') !== 'separator');
                if (($sector['custom'] ?? false) === true && $links === []) {
                    $problems['empty_section'][] = ['kind' => 'empty_section', 'id' => (string) $sector['id'], 'list' => '', 'detail' => []];
                }
            }
            $sector_hidden = is_array($sector) && ($sector['hidden'] ?? false) === true;
            foreach ($list['entries'] as $entry) {
                if (!is_array($entry) || !is_string($entry['id'] ?? null)) {
                    continue;
                }
                // Widgets and sections of the bars ("kind" "section", "breadcrumbs", …) are no links
                if (!in_array($entry['kind'] ?? 'link', ['link', 'separator'], true) && ($entry['custom'] ?? false) !== true) {
                    continue;
                }
                self::checkNode($problems, $entry, $list['id'], $known);
                $id = $entry['id'];
                $separator = ($entry['kind'] ?? 'link') === 'separator';
                $hidden = ($entry['hidden'] ?? false) === true || $sector_hidden;
                $url = Cast::string($entry['url'] ?? '');
                if ($url !== '' && in_array($url, $known['missing_targets'] ?? [], true)) {
                    $problems['missing_target'][] = ['kind' => 'missing_target', 'id' => $id, 'list' => $list['id'], 'detail' => ['url' => $url]];
                }
                if ($url !== '' && ($entry['custom'] ?? false) === true && in_array($url, $known['bad_pages'] ?? [], true)) {
                    $problems['bad_url'][] = ['kind' => 'bad_url', 'id' => $id, 'list' => $list['id'], 'detail' => ['url' => $url]];
                }
                if (!$list['main'] || $separator || $hidden || $id === $editor || ($entry['available'] ?? true) === false) {
                    continue;
                }
                // Never clicked since the statistics were started (null: the clicks are not counted)
                $clicks = $known['clicks'] ?? null;
                if (is_array($clicks) && ($clicks[$id] ?? 0) === 0) {
                    $problems['unused'][] = ['kind' => 'unused', 'id' => $id, 'list' => $list['id'], 'detail' => []];
                }
                // The page it opens: its address, else (entries of GLPI) GLPI's own page
                $page = self::normalizedPage($url !== '' ? $url : Cast::string($entry['npage'] ?? ''));
                if ($page !== '' && Cast::string($entry['text'] ?? '') === '') {
                    $pages[$page][] = $id;
                }
            }
        }
        foreach ($pages as $page => $ids) {
            if (count($ids) > 1) {
                $problems['duplicate'][] = ['kind' => 'duplicate', 'id' => $ids[0], 'list' => '', 'detail' => ['url' => (string) $page, 'ids' => $ids]];
            }
        }

        return array_merge(...array_values($problems));
    }

    /**
     * The checks of the limits of one own section or entry: an expired period, values that do not exist.
     *
     * @param array<string, list<Problem>> $problems
     * @param array<mixed>                 $node
     * @param Known                        $known
     */
    private static function checkNode(array &$problems, array $node, string $list, array $known): void
    {
        if (($node['custom'] ?? false) !== true || !is_string($node['id'] ?? null)) {
            return;
        }
        $until = Cast::string($node['until'] ?? '');
        // Dates "YYYY-MM-DD" compare correctly as strings
        if ($until !== '' && $until < $known['today']) {
            $problems['expired'][] = ['kind' => 'expired', 'id' => $node['id'], 'list' => $list, 'detail' => ['until' => $until]];
        }
        foreach (self::LIMIT_LISTS as $key) {
            $values = Cast::array($node[$key] ?? null);
            if ($values === []) {
                continue;
            }
            $unknown = self::unknownValues($key, $values, $known);
            if ($unknown !== []) {
                // "all": every value is unknown – removing them ends the limit (more users see it)
                $problems['unknown_limit'][] = ['kind' => 'unknown_limit', 'id' => $node['id'], 'list' => $list,
                    'detail' => ['key' => $key, 'values' => $unknown, 'all' => count($unknown) === count($values)]];
            }
        }
    }

    /**
     * The values of a limit that do not exist: ids missing from the known ones (not checked while
     * they are not known, null), logins of users that do not exist.
     *
     * @param array<mixed> $values
     * @param Known        $known
     *
     * @return list<int|string>
     */
    private static function unknownValues(string $key, array $values, array $known): array
    {
        if ($key === 'users' || $key === 'not_users') {
            $missing = $known['missing_logins'] ?? [];

            return array_values(array_filter(array_map(Cast::string(...), $values), static fn(string $login): bool => in_array($login, $missing, true)));
        }
        $existing = $known[$key] ?? null;
        if (!is_array($existing)) {
            return [];
        }

        return array_values(array_filter(array_map(Cast::int(...), $values), static fn(int $id): bool => !in_array($id, $existing, true)));
    }

    /**
     * An address as compared for duplicates: without a "/" at its end (but "/" itself stays) and
     * without the page options of the plugin; '' for e-mail and phone links (the same address
     * twice is fine there, e.g. in the header and the menu).
     */
    public static function normalizedPage(string $url): string
    {
        if ($url === '' || Layout::isAppUrl($url)) {
            return '';
        }
        // [?&]mm_view=[^&#]* = the page options added by the menu ("?mm_view=collapse,…")
        $url = Cast::string(preg_replace('/[?&]' . MenuRenderer::VIEW_PARAM . '=[^&#]*/', '', $url));

        return strlen($url) > 1 ? rtrim($url, '/') : $url;
    }

    /**
     * Whether an own link points to a page of this GLPI that does not exist: a page "/front/<name>.php"
     * (or ".form.php") that is neither a file of GLPI ($root: its directory) nor the list or form of a
     * type of GLPI (GLPI 11 and 12 show those without a file, see $is_type), a file below "/ajax/" that
     * is not there, or a page of a plugin that is not active. Other addresses (routes such as
     * "/Form/Render/3", other websites) are not checked – no request is sent anywhere.
     *
     * @param callable(string): bool $plugin_active whether a plugin (its directory name) is active
     * @param callable(string): bool $is_type       whether a name is a type of GLPI with its own list
     *                                              and form (e.g. "slm", "crontask")
     */
    public static function isBadPage(string $url, string $root, callable $plugin_active, callable $is_type): bool
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return false;
        }
        // The path without parameters and fragment
        $path = explode('#', explode('?', $url, 2)[0], 2)[0];
        // ^\/(?:marketplace|plugins)\/([a-z0-9_]+)\/ = a page of a plugin; ([a-z0-9_]+) = its directory
        // (its pages are files or routes of the plugin: only whether it is active is checked)
        if (preg_match('/^\/(?:marketplace|plugins)\/([a-z0-9_]+)(?:\/|$)/', $path, $match) === 1) {
            return !$plugin_active($match[1] ?? '');
        }
        // ^\/front\/([^\/]+?)(\.form)?\.php$ = a page of GLPI: ([^\/]+?) = its name (no "/"), (\.form)? = the form
        if (preg_match('/^\/front\/([^\/]+?)(?:\.form)?\.php$/iD', $path, $match) === 1) {
            return !is_file($root . $path) && !$is_type($match[1] ?? '');
        }
        // ^\/ajax\/[^\/]+\.php$ = a script of GLPI below /ajax/
        if (preg_match('/^\/ajax\/[^\/]+\.php$/D', $path) === 1) {
            return !is_file($root . $path);
        }

        return false;
    }
}
