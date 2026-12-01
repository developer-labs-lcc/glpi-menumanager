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

/**
 * Templates for typical menus ("Templates …" in the editor): ready layouts of the main menu as a
 * starting point, e.g. a service desk or asset management. Loading one replaces the sections of the
 * main menu in the editor (not saved; undo and the preview work as for every change).
 *
 * A template names sections and entries of GLPI by their keys in GLPI's menu (the same in GLPI 11
 * and 12) and own sections holding entries of GLPI. It is built against GLPI's menu of the layout
 * (build()): what this GLPI does not have (another version, a plugin, no right of the profile) is
 * left out, so no unknown key gets into the layout. Sections and entries of GLPI the template does
 * not name are added at the end – hidden ("rest" = "hide") or shown ("show") –, nothing is deleted:
 * they can be shown again with the eye.
 *
 * Spec of a template: interface, rest, sectors – each ["glpi" => key of a section of GLPI] or
 * ["own" => id of an own section, "label" => its name, "icon"], with "entries": ids of entries of
 * GLPI ("<section>/<key>", in this order) or "*" for all entries of that section of GLPI in GLPI's
 * order.
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-type SectorSpec array{glpi?: string, own?: string, label?: string, icon?: string, entries: list<string>|string}
 * @phpstan-type Spec array{interface: string, rest: string, name: string, description: string, sectors: list<SectorSpec>}
 */
final class Templates
{
    /**
     * The templates: key => spec (names in the language of the user).
     *
     * @return array<string, Spec>
     */
    public static function specs(): array
    {
        return [
            'service_desk' => [
                'interface'   => 'central',
                'rest'        => 'hide',
                'name'        => __('Service desk', 'menumanager'),
                'description' => __('Tickets, problems, changes and the knowledge base first, with an own section "My work" (planning, notes, saved searches) and the assets the service desk looks up', 'menumanager'),
                'sectors'     => [
                    ['own' => 'ctplmywork', 'label' => __('My work', 'menumanager'), 'icon' => 'ti ti-briefcase', 'entries' => ['helpdesk/planning', 'tools/reminder', 'tools/savedsearch']],
                    ['glpi' => 'helpdesk', 'entries' => ['helpdesk/ticket', 'helpdesk/problem', 'helpdesk/change', 'helpdesk/ticketrecurrent', 'helpdesk/recurrentchange', 'helpdesk/stat']],
                    ['glpi' => 'tools', 'entries' => ['tools/knowbaseitem', 'tools/reservationitem']],
                    ['glpi' => 'assets', 'entries' => ['assets/computer', 'assets/monitor', 'assets/printer', 'assets/phone', 'assets/peripheral', 'assets/software']],
                ],
            ],
            'asset_management' => [
                'interface'   => 'central',
                'rest'        => 'hide',
                'name'        => __('Asset management', 'menumanager'),
                'description' => __('All assets, licences, contracts, suppliers, contacts, budgets and documents, with reservations and reports', 'menumanager'),
                'sectors'     => [
                    ['glpi' => 'assets', 'entries' => '*'],
                    ['glpi' => 'management', 'entries' => ['management/softwarelicense', 'management/contract', 'management/supplier', 'management/contact', 'management/budget', 'management/document',
                        'management/certificate', 'management/line', 'management/appliance', 'management/database', 'management/datacenter', 'management/cluster', 'management/domain']],
                    ['glpi' => 'tools', 'entries' => ['tools/reservationitem', 'tools/report', 'tools/savedsearch']],
                ],
            ],
            'tickets_only' => [
                'interface'   => 'central',
                'rest'        => 'hide',
                'name'        => __('Tickets only', 'menumanager'),
                'description' => __('A short menu for agents who only work on tickets: tickets, the planning and the knowledge base', 'menumanager'),
                'sectors'     => [
                    ['glpi' => 'helpdesk', 'entries' => ['helpdesk/ticket', 'helpdesk/planning']],
                    ['glpi' => 'tools', 'entries' => ['tools/knowbaseitem', 'tools/savedsearch']],
                ],
            ],
            'administration' => [
                'interface'   => 'central',
                'rest'        => 'show',
                'name'        => __('Administration', 'menumanager'),
                'description' => __('Administration and Setup first, then the tools; all other sections stay as they are below them', 'menumanager'),
                'sectors'     => [
                    ['glpi' => 'admin', 'entries' => '*'],
                    ['glpi' => 'config', 'entries' => '*'],
                    ['glpi' => 'tools', 'entries' => '*'],
                ],
            ],
            'self_service' => [
                'interface'   => 'helpdesk',
                'rest'        => 'hide',
                'name'        => __('Simple self-service', 'menumanager'),
                'description' => __('For the simplified interface: home, a new ticket, the own tickets and the FAQ – reservations hidden', 'menumanager'),
                'sectors'     => [
                    ['glpi' => 'home', 'entries' => '*'],
                    ['glpi' => 'create_ticket', 'entries' => '*'],
                    ['glpi' => 'tickets', 'entries' => '*'],
                    ['glpi' => 'faq', 'entries' => '*'],
                ],
            ],
        ];
    }

    /**
     * The templates of an interface for the editor: key, name and description.
     *
     * @return list<array{key: string, name: string, description: string}>
     */
    public static function choices(string $interface): array
    {
        $choices = [];
        foreach (self::specs() as $key => $spec) {
            if ($spec['interface'] === $interface) {
                $choices[] = ['key' => $key, 'name' => $spec['name'], 'description' => $spec['description']];
            }
        }

        return $choices;
    }

    /**
     * A template as a layout of the main menu, built against GLPI's menu $native (see the class) and
     * completed like the layout of the editor (Layout::complete()); null for an unknown template or
     * one of the other interface.
     *
     * @param array<mixed> $native
     *
     * @return LayoutData|null
     */
    public static function build(string $key, string $interface, array $native): ?array
    {
        $spec = self::specs()[$key] ?? null;
        if ($spec === null || $spec['interface'] !== $interface) {
            return null;
        }
        $hide_rest = $spec['rest'] === 'hide';
        $used      = [];   // ids of the entries placed
        /** @var list<array{id: string, custom: bool, hidden: bool, label: string, labels: array<string, string>, icon: string, entries: list<array<string, mixed>>}> $sectors */
        $sectors   = [];   // the sections of the layout (position => section)
        $glpi_at   = [];   // key of a section of GLPI => its position in $sectors
        foreach ($spec['sectors'] as $sector_spec) {
            $glpi = $sector_spec['glpi'] ?? '';
            $entries = [];
            $wanted = $sector_spec['entries'] === '*'
                ? array_map(static fn(string $entry_key): string => Layout::entryId($glpi, $entry_key), array_map('strval', array_keys(Layout::pageEntries(Cast::array($native[$glpi] ?? null)))))
                : Cast::array($sector_spec['entries']);
            foreach ($wanted as $id) {
                $id = Cast::string($id);
                [$sector_key, $entry_key] = array_pad(explode('/', $id, 2), 2, '');
                // Only entries GLPI's menu has here, each once
                if (isset($used[$id]) || !isset(Layout::pageEntries(Cast::array($native[$sector_key] ?? null))[$entry_key])) {
                    continue;
                }
                $used[$id] = true;
                $entries[] = self::glpiEntry($sector_key, $entry_key, false);
            }
            if ($glpi !== '') {
                $native_sector = Cast::array($native[$glpi] ?? null);
                // A section this GLPI does not show (or does not have) is left out
                if ($native_sector === [] || !Layout::isDisplayedSector($native_sector) || (Layout::isEmptyNative($native_sector) && $entries === []) || isset($glpi_at[$glpi])) {
                    continue;
                }
                $glpi_at[$glpi] = count($sectors);
                $sectors[] = self::section($glpi, false, '', '', $entries, false);
            } elseif ($entries !== [] && preg_match(Layout::CUSTOM_ID_PATTERN, Cast::string($sector_spec['own'] ?? '')) === 1) {
                // An own section only with something in it
                $sectors[] = self::section(Cast::string($sector_spec['own'] ?? ''), true, Cast::string($sector_spec['label'] ?? ''), Cast::string($sector_spec['icon'] ?? ''), $entries, false);
            }
        }

        // The rest of GLPI's menu: sections at the end, entries at the end of their section of GLPI
        foreach ($native as $sector_key => $native_sector) {
            $sector_key = (string) $sector_key;
            if (!is_array($native_sector) || !Layout::isDisplayedSector($native_sector) || Layout::isEmptyNative($native_sector)) {
                continue;
            }
            $named = isset($glpi_at[$sector_key]);
            if (!$named) {
                $glpi_at[$sector_key] = count($sectors);
                // (a section left over is hidden as a whole, its entries stay as they are in it)
                $sectors[] = self::section($sector_key, false, '', '', [], $hide_rest);
            }
            foreach (array_keys(Layout::pageEntries($native_sector)) as $entry_key) {
                $id = Layout::entryId($sector_key, (string) $entry_key);
                if (isset($used[$id])) {
                    continue;
                }
                $used[$id] = true;
                // In a section the template shows: hidden one by one
                $sectors[$glpi_at[$sector_key]]['entries'][] = self::glpiEntry($sector_key, (string) $entry_key, $named && $hide_rest);
            }
        }

        return Layout::complete(Layout::sanitize(['sectors' => $sectors]), $native);
    }

    /**
     * An entry of GLPI for the layout.
     *
     * @return array<string, mixed>
     */
    private static function glpiEntry(string $sector, string $key, bool $hidden): array
    {
        return ['id' => Layout::entryId($sector, $key), 'custom' => false, 'sector' => $sector, 'key' => $key, 'hidden' => $hidden, 'label' => '', 'labels' => [], 'icon' => ''];
    }

    /**
     * A section for the layout.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return array{id: string, custom: bool, hidden: bool, label: string, labels: array<string, string>, icon: string, entries: list<array<string, mixed>>}
     */
    private static function section(string $id, bool $custom, string $label, string $icon, array $entries, bool $hidden): array
    {
        return ['id' => $id, 'custom' => $custom, 'hidden' => $hidden, 'label' => $label, 'labels' => [], 'icon' => $icon, 'entries' => $entries];
    }
}
