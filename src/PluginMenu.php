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

use DBmysql;
use Glpi\Dropdown\DropdownDefinition;
use Glpi\Form\Category;
use Plugin;
use Session;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * What GLPI's menu tells about its entries beyond name and page:
 * - the plugin an entry or a section comes from (badge and filter in the editor),
 * - the sub-pages of an entry: the buttons GLPI shows on the pages of the entry ("links" of the
 *   menu, e.g. "Setup", "Summary", "Global Kanban" or own pages of plugins such as "Overview").
 *   The editor adds them as own links with one click; the quick search finds them.
 *
 * @phpstan-import-type LayoutData from Layout
 */
final class PluginMenu
{
    /**
     * Sections of GLPI itself (standard and simplified interface). Any other section with entries
     * of one plugin only is a section of that plugin (e.g. "GRC & Compliance").
     */
    private const CORE_SECTORS = ['assets', 'helpdesk', 'management', 'tools', 'plugins', 'admin', 'config', 'preference', 'home', 'create_ticket', 'tickets', 'reservation', 'faq', 'forms'];

    /**
     * Buttons of GLPI that are no sub-pages: the list itself, its saved searches, and "Add" (a form,
     * not a page to go to from the menu).
     */
    private const SKIPPED_LINKS = ['search', 'lists', 'add'];

    /** Most sub-pages taken from one entry (a plugin could list many). */
    private const MAX_SUBPAGES = 20;

    /**
     * Plugins of the entries and sections of GLPI's menu: "entries" = entry id (see
     * Layout::entryId()) => plugin key, "sectors" = section key => plugin key, "names" = plugin
     * key => name of the plugin (only plugins found in the menu).
     *
     * @param array<mixed> $native GLPI's menu
     *
     * @return array{entries: array<string, string>, sectors: array<string, string>, names: array<string, string>}
     */
    public static function origins(array $native): array
    {
        $names   = self::activePlugins();
        $entries = [];
        $sectors = [];
        foreach ($native as $sector_key => $sector) {
            if (!is_array($sector)) {
                continue;
            }
            $sector_key = (string) $sector_key;
            // Keys that are no valid UTF-8 could not be given to the editor (JSON): left out
            if (!mb_check_encoding($sector_key, 'UTF-8')) {
                continue;
            }
            $found = [];
            $core  = 0;
            foreach (Layout::pageEntries($sector) as $key => $item) {
                if (!mb_check_encoding($key, 'UTF-8')) {
                    continue;
                }
                $plugin = self::pluginOf($key, self::glpiPath(Cast::string($item['page'] ?? '')), $names);
                if ($plugin === null) {
                    $core++;
                    continue;
                }
                $entries[Layout::entryId($sector_key, $key)] = $plugin;
                $found[$plugin] = true;
            }
            // A section of a plugin: its key is the plugin's, or all its entries come from one
            // plugin and GLPI has no section of that name
            if (isset($names[$sector_key])) {
                $sectors[$sector_key] = $sector_key;
            } elseif ($core === 0 && count($found) === 1 && !in_array($sector_key, self::CORE_SECTORS, true)) {
                $sectors[$sector_key] = (string) array_key_first($found);
            }
        }
        $used = array_flip(array_merge(array_values($entries), array_values($sectors)));

        return ['entries' => $entries, 'sectors' => $sectors, 'names' => array_intersect_key($names, $used)];
    }

    /**
     * The plugin an entry of GLPI's menu comes from, or null for GLPI itself.
     *
     * @param string                $key   key of the entry in GLPI's menu (lowercase class name)
     * @param string                $page  page it opens
     * @param array<string, string> $names active plugins (key => name)
     */
    public static function pluginOf(string $key, string $page, array $names): ?string
    {
        // The page is in the folder of a plugin: ^/(plugins|marketplace)/<key>/ (also the routes
        // of plugins in GLPI 11 and later, which start with /plugins/<key>/)
        if (preg_match('~^/(?:plugins|marketplace)/([a-z0-9_]+)(?:/|$)~i', $page, $match) === 1) {
            $plugin = strtolower($match[1] ?? '');
            if (isset($names[$plugin])) {
                return $plugin;
            }
        }
        // Class of the plugin: ^glpiplugin\<key>\ or ^glpi\plugin\<key>\ (namespaced classes;
        // \\\\ in the pattern = one backslash)
        if (preg_match('~^(?:glpiplugin|glpi\\\\plugin)\\\\([a-z0-9_]+)\\\\~', $key, $match) === 1 && isset($names[$match[1] ?? ''])) {
            return $match[1] ?? null;
        }
        // Old class names "Plugin<Key><Class>", lowercase in the menu: the longest plugin key
        // after "plugin" (e.g. "pluginordermenu" → "order")
        if (str_starts_with($key, 'plugin')) {
            $rest = substr($key, 6);
            $best = null;
            foreach (array_keys($names) as $plugin) {
                if (str_starts_with($rest, $plugin) && ($best === null || strlen($plugin) > strlen($best))) {
                    $best = $plugin;
                }
            }

            return $best;
        }

        return null;
    }

    /**
     * Sub-pages of the entries of GLPI's menu: entry id => list of [name, url (a page of GLPI
     * starting with "/"), icon]. Entries without sub-pages are left out.
     *
     * @param array<mixed> $native GLPI's menu
     *
     * @return array<string, list<array{name: string, url: string, icon: string}>>
     */
    public static function subPages(array $native): array
    {
        $pages = [];
        foreach ($native as $sector_key => $sector) {
            if (!is_array($sector)) {
                continue;
            }
            foreach (Layout::pageEntries($sector) as $key => $item) {
                $found = self::subPagesOf($item);
                $id    = Layout::entryId((string) $sector_key, $key);
                // Ids that are no valid UTF-8 could not be given to the editor (JSON): left out
                if ($found !== [] && mb_check_encoding($id, 'UTF-8')) {
                    $pages[$id] = $found;
                }
            }
        }

        return $pages;
    }

    /**
     * Sub-pages of the entries of GLPI's menu by the page of the entry: page => sub-pages (for the
     * quick search, which finds the entries by their links in the menu).
     *
     * @param array<mixed> $menu GLPI's menu
     *
     * @return array<string, list<array{name: string, url: string, icon: string}>>
     */
    public static function subPagesByPage(array $menu): array
    {
        $pages = [];
        foreach ($menu as $sector) {
            if (!is_array($sector)) {
                continue;
            }
            foreach (Layout::pageEntries($sector) as $item) {
                $found = self::subPagesOf($item);
                $page  = self::glpiPath(Cast::string($item['page'] ?? ''));
                if ($found !== [] && $page !== '' && mb_check_encoding($page, 'UTF-8') && !isset($pages[$page])) {
                    $pages[$page] = $found;
                }
            }
        }

        return $pages;
    }

    /**
     * Sub-pages of one entry of GLPI's menu (its "links"), without its own page and without
     * addresses that are not pages of GLPI.
     *
     * @param array<mixed> $item entry of GLPI's menu
     *
     * @return list<array{name: string, url: string, icon: string}>
     */
    public static function subPagesOf(array $item): array
    {
        $own   = self::glpiPath(Cast::string($item['page'] ?? ''));
        $pages = [];
        $seen  = [];
        foreach (Cast::array($item['links'] ?? null) as $type => $link) {
            $type = (string) $type;
            if (in_array($type, self::SKIPPED_LINKS, true) || !is_string($link)) {
                continue;
            }
            $url = Layout::sanitizeUrl(self::glpiPath($link));
            // Only pages of this GLPI ("/…") with a valid address (UTF-8), each once, not the page
            // of the entry itself
            if (!str_starts_with($url, '/') || !mb_check_encoding($url, 'UTF-8') || $url === $own || isset($seen[$url])) {
                continue;
            }
            [$name, $icon] = self::describe($type);
            if ($name === '') {
                continue;
            }
            $seen[$url] = true;
            $pages[] = ['name' => mb_substr($name, 0, 100), 'url' => $url, 'icon' => $icon];
            if (count($pages) >= self::MAX_SUBPAGES) {
                break;
            }
        }

        return $pages;
    }

    /**
     * Name and icon of a button of GLPI's menu, as GLPI shows it (templates/layout/parts/
     * context_links.html.twig): the known types with GLPI's texts, other ones (plugins) are the
     * HTML of the button itself – its text and the icon in it.
     *
     * @return array{0: string, 1: string}
     */
    private static function describe(string $type): array
    {
        $known = [
            'template'       => [__('Templates'), 'ti ti-template'],
            'showall'        => [__('Show all'), 'ti ti-eye-check'],
            'summary'        => [__('Summary'), 'ti ti-notes'],
            'summary_kanban' => [__('Global Kanban'), 'ti ti-layout-columns'],
            'transfer_list'  => [__('Transfer list'), 'ti ti-list-check'],
            'config'         => [__('Setup'), 'ti ti-tool'],
            'import_forms'   => [__('Import forms'), 'ti ti-file-arrow-left'],
        ];
        if (isset($known[$type])) {
            return $known[$type];
        }
        if ($type === 'view_form_categories' && class_exists(Category::class)) {
            return [Category::getTypeName(Session::getPluralNumber()), 'ti ti-folder'];
        }
        if ($type === DropdownDefinition::class && class_exists(DropdownDefinition::class)) {
            return [DropdownDefinition::getTypeName(1), self::iconOf(DropdownDefinition::getIcon())];
        }
        // HTML of a plugin's button, e.g. '<i class="ti ti-chart"></i> Overview': its text (tags
        // removed, entities such as "&nbsp;" decoded, spaces collapsed) and the classes of the
        // first <i> (class="([^"]*)" = the value of its class attribute)
        // Invalid UTF-8 replaced first: the patterns with "u" would fail on it
        $type = mb_scrub($type, 'UTF-8');
        $text = html_entity_decode(strip_tags($type), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // (decoding can give back "<" and ">" from "&lt;" and "&gt;": the name stays plain text)
        $text = str_replace(['<', '>'], ' ', $text);
        $text = trim(Cast::string(preg_replace('/[\s\x{00A0}]+/u', ' ', $text)));
        $icon = preg_match('~<i\b[^>]*\bclass="([^"]*)"~i', $type, $match) === 1 ? self::iconOf($match[1] ?? '') : '';

        return [$text, $icon !== '' ? $icon : 'ti ti-file'];
    }

    /**
     * Address of a page of GLPI as GLPI's menu gives it, as GLPI reads it: GLPI puts its path in
     * front of every link (Html::getPrefixedUrl()), so "plugins/x/front/a.php" is the page
     * "/plugins/x/front/a.php". Addresses with a scheme (^[a-z][a-z0-9+.-]*: = e.g. "https:",
     * "javascript:") stay as they are.
     */
    public static function glpiPath(string $link): string
    {
        $link = trim($link);
        if ($link !== '' && !str_starts_with($link, '/') && preg_match('~^[a-z][a-z0-9+.-]*:~i', $link) !== 1) {
            return '/' . $link;
        }

        return $link;
    }

    private static function iconOf(string $classes): string
    {
        return Layout::sanitizeIcon($classes);
    }

    /**
     * Entries of a layout GLPI's menu does not have because their plugin is deactivated (installed,
     * but not active): "entries" = entry id => plugin key, "names" = plugin key => name. The editor
     * marks them "Deactivated" instead of "Not in GLPI's menu". The plugin is found by the key of the
     * entry (its class, see pluginOf()) or by its section, when that is the plugin's own one.
     *
     * @param LayoutData $layout completed layout (see Layout::complete())
     *
     * @return array{entries: array<string, string>, names: array<string, string>}
     */
    public static function inactiveEntries(array $layout): array
    {
        $inactive = self::plugins(false);
        $entries  = [];
        if ($inactive !== []) {
            foreach ($layout['sectors'] as $sector) {
                foreach ($sector['entries'] as $entry) {
                    if ($entry['custom'] || ($entry['available'] ?? true)) {
                        continue;
                    }
                    $key    = $entry['key'] ?? '';
                    $plugin = self::pluginOf($key, '', $inactive);
                    $home   = $entry['sector'] ?? '';
                    if ($plugin === null && isset($inactive[$home])) {
                        $plugin = $home;
                    }
                    if ($plugin !== null) {
                        $entries[$entry['id']] = $plugin;
                    }
                }
            }
        }

        return ['entries' => $entries, 'names' => array_intersect_key($inactive, array_flip($entries))];
    }

    /**
     * Active plugins: key => name (without tags, the key if the plugin has no name).
     *
     * @return array<string, string>
     */
    private static function activePlugins(): array
    {
        return self::plugins(true);
    }

    /**
     * Plugins known to GLPI, active ones ($active) or the others (installed or not, but not
     * active): key => name (without tags, the key if the plugin has no name).
     *
     * @return array<string, string>
     */
    private static function plugins(bool $active): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $names = [];
        $where = $active ? ['state' => Plugin::ACTIVATED] : ['NOT' => ['state' => Plugin::ACTIVATED]];
        foreach ($DB->request(['SELECT' => ['directory', 'name'], 'FROM' => Plugin::getTable(), 'WHERE' => $where]) as $row) {
            $row = Cast::array($row);
            $key = strtolower(Cast::string($row['directory'] ?? ''));
            if ($key === '') {
                continue;
            }
            $name = trim(html_entity_decode(strip_tags(Cast::string($row['name'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $names[$key] = $name !== '' ? $name : $key;
        }

        return $names;
    }
}
