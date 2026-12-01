<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-02
 */

namespace GlpiPlugin\Menumanager;

use function Safe\preg_replace;

/**
 * Menus that hide at the edge of the window (personal settings "autohide_…", see Preferences):
 * GLPI's menu, the extra menu, the header and the footer show only a thin strip; when the mouse
 * reaches it, the menu slides out – over the page ("overlay") or pushing it aside ("push"). Only
 * with a mouse (CSS "hover: hover" and "pointer: fine"): on touch screens the menus stay as they are.
 *
 * The rules are in public/css/autohide.css, in blocks marked "@<name>" … "@end <name>"; the
 * stylesheet of a user keeps only the blocks of the menus and the mode chosen (css()).
 */
final class AutoHide
{
    public const MENUS = ['glpi', 'panel', 'header', 'footer'];
    public const MODES = ['overlay', 'push'];

    /** Widths of the strip that stays visible (px). */
    public const EDGES = ['4', '2', '8'];

    /**
     * The stylesheet of a user from the rules of autohide.css: the blocks of $menus with the
     * blocks of $mode, the strip $edge px wide, with GLPI's menu on the right ($side "right")
     * mirrored, and the extra menu as a column from $panel_width px.
     *
     * @param list<string> $menus
     */
    public static function css(string $rules, array $menus, string $mode, string $edge, string $side, int $panel_width): string
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : self::MODES[0];
        $edge = in_array($edge, self::EDGES, true) ? $edge : self::EDGES[0];
        $drop = array_merge(
            array_diff(self::MENUS, $menus),
            array_diff(self::MODES, [$mode]),
            [$side === 'right' ? 'left' : 'right'],
        );
        foreach ($drop as $block) {
            // "/* @name */" up to "/* @end name */", across lines (s), as few characters as possible (*?)
            $rules = preg_replace('~/\* @' . preg_quote($block, '~') . ' \*/.*?/\* @end ' . preg_quote($block, '~') . ' \*/~s', '', $rules);
        }
        $rules = str_replace('--mm-edge: 4px', '--mm-edge: ' . $edge . 'px', $rules);

        return str_replace('@media (min-width: 1400px)', '@media (min-width: ' . $panel_width . 'px)', $rules);
    }

    /**
     * The query of the stylesheet for a user's settings, '' if no menu hides.
     *
     * $force: menus that hide on this page whatever the user chose – the page option "Hide the
     * menus" ("hidemenus", see MenuRenderer::VIEW_OPTIONS) passes GLPI's menu and the extra menu.
     * The user's other choices (header, footer, mode, width of the strip) still apply.
     *
     * @param array<string, string> $settings personal settings (Preferences)
     * @param list<string>          $force    menus of MENUS that hide in any case
     */
    public static function query(array $settings, string $side, int $panel_width, array $force = []): string
    {
        // A menu hides when the user switched it on or when it is forced (kept in the order of MENUS)
        $menus = array_values(array_filter(self::MENUS, static fn(string $menu): bool => ($settings['autohide_' . $menu] ?? 'off') === 'on' || in_array($menu, $force, true)));
        if ($menus === []) {
            return '';
        }

        return http_build_query([
            'm'    => implode(',', $menus),
            'mode' => $settings['autohide_mode'] ?? self::MODES[0],
            'edge' => $settings['autohide_edge'] ?? self::EDGES[0],
            'side' => $side === 'right' ? 'right' : 'left',
            'w'    => $panel_width,
        ]);
    }
}
