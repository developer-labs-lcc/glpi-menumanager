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

use function Safe\filemtime;

/**
 * Addresses of the plugin's own stylesheets and scripts (public/), for the templates.
 */
final class Asset
{
    /**
     * Path of GLPI on the web server, as GLPI puts it in front of its addresses (e.g. "/glpi"; '' at
     * the root of the server).
     */
    public static function rootDoc(): string
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        return is_string($CFG_GLPI['root_doc'] ?? null) ? $CFG_GLPI['root_doc'] : '';
    }

    /**
     * Address of a file in public/, e.g. "js/editor.js" -> "/glpi/plugins/menumanager/js/editor.js?v=1a2b3c4d".
     * The "v" parameter changes whenever the file changes, so browsers load a new version right
     * away instead of a cached one (the plugin version alone stays the same during development).
     */
    public static function url(string $path): string
    {
        $root_doc = self::rootDoc();

        return $root_doc . '/plugins/menumanager/' . $path . '?v=' . self::hash($path);
    }

    /**
     * Path of a file in public/ for the hooks add_css / add_javascript, with the same changing
     * parameter ("h"), e.g. "css/menumanager.css?h=1a2b3c4d". GLPI adds its own version parameter
     * (only the plugin version) behind it.
     */
    public static function hooked(string $path): string
    {
        return $path . '?h=' . self::hash($path);
    }

    /**
     * Short hash of the plugin version and the modification time of the file.
     */
    private static function hash(string $path): string
    {
        $file     = dirname(__DIR__) . '/public/' . $path;
        $modified = is_file($file) ? (string) filemtime($file) : '';

        return substr(md5(PLUGIN_MENUMANAGER_VERSION . '-' . $modified), 0, 8);
    }
}
