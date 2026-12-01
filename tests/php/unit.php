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

// Bootstrap of the tests that need no database: loads GLPI's Composer autoloader (for the
// Safe functions) and the classes of the plugin, without booting GLPI.

// Code coverage (if asked for), started before the classes of the plugin are loaded
require __DIR__ . '/coverage.php';
require dirname(__DIR__, 4) . '/vendor/autoload.php';
require __DIR__ . '/common.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Menumanager\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

/**
 * GLPI-like menu of the standard interface, as passed to the redefine_menus hook.
 *
 * @return array<string, mixed>
 */
function native_menu(): array
{
    $entry = static fn(string $title, string $page, string $icon, array $extra = []): array => [
        'title' => $title,
        'page'  => $page,
        'icon'  => $icon,
        'links' => ['search' => $page, 'add' => str_replace('.php', '.form.php', $page)],
    ] + $extra;

    return [
        'assets' => [
            'title'             => 'Assets',
            'types'             => ['Computer', 'Monitor'],
            'icon'              => 'ti ti-package',
            'default_dashboard' => '/front/dashboard_assets.php',
            'content'           => [
                'computer'  => $entry('Computers', '/front/computer.php', 'ti ti-device-laptop'),
                'monitor'   => $entry('Monitors', '/front/monitor.php', 'ti ti-device-desktop'),
                'allassets' => ['title' => 'Global', 'shortcut' => '', 'page' => '/front/allassets.php', 'icon' => 'ti ti-list'],
            ],
            'default'           => '/front/computer.php',
        ],
        'helpdesk' => [
            'title'   => 'Assistance',
            'types'   => ['Ticket', 'Problem'],
            'icon'    => 'ti ti-headset',
            'content' => [
                'ticket'  => $entry('Tickets', '/front/ticket.php', 'ti ti-alert-circle'),
                'problem' => $entry('Problems', '/front/problem.php', 'ti ti-alert-triangle'),
            ],
            'default' => '/front/ticket.php',
        ],
        'tools' => [
            'title'   => 'Tools',
            'types'   => ['Project', 'KnowbaseItem'],
            'icon'    => 'ti ti-briefcase',
            'content' => [
                'project'      => $entry('Projects', '/front/project.php', 'ti ti-layout-kanban'),
                'knowbaseitem' => $entry('Knowledge base', '/front/knowbaseitem.php', 'ti ti-lifebuoy'),
                // Entry without a menu link: only carries the buttons of its pages.
                'reminder'     => ['title' => 'Notes', 'links' => ['add' => '/front/reminder.form.php']],
            ],
            'default' => '/front/project.php',
        ],
        'config' => [
            'title'   => 'Setup',
            'types'   => ['CommonDropdown'],
            'icon'    => 'ti ti-settings',
            'content' => [
                'commondropdown' => $entry('Dropdowns', '/front/dropdown.php', 'ti ti-edit'),
            ],
            'default' => '/front/dropdown.php',
        ],
        'preference' => [
            'title'   => 'My settings',
            'default' => '/front/preference.php',
            'icon'    => 'ti ti-user-cog',
            'display' => false,
        ],
    ];
}

/**
 * GLPI-like menu of the simplified interface.
 *
 * @return array<string, mixed>
 */
function native_help_menu(): array
{
    return [
        'home'    => ['default' => '/Helpdesk', 'title' => 'Home', 'icon' => 'ti ti-home'],
        'tickets' => [
            'default' => '/front/ticket.php',
            'title'   => 'Tickets',
            'icon'    => 'ti ti-alert-circle',
            'content' => ['ticket' => ['links' => ['search' => '/front/ticket.php', 'lists' => '']]],
        ],
        'faq'     => ['default' => '/front/helpdesk.faq.php', 'title' => 'FAQ', 'icon' => 'ti ti-lifebuoy'],
    ];
}
