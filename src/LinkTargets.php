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

use function Safe\preg_match;

/**
 * Targets of GLPI a link can be chosen for in the editor (instead of typing the address), and the
 * addresses the editor fills in for them:
 *
 * | kind       | address                                                        |
 * |------------|----------------------------------------------------------------|
 * | "search"   | /front/savedsearch.php?action=load&id=12 (see Layout::savedSearchId()) |
 * | "form"     | /Form/Render/3 (a form of GLPI 11/12)                           |
 * | "ticket"   | /front/ticket.form.php?type=1&itilcategories_id=5 (new ticket, both values optional) |
 * | "kb"       | /front/knowbaseitem.form.php?id=7 (standard interface) or /front/helpdesk.faq.php?id=7 (simplified) |
 * | "document" | /front/document.send.php?docid=9 (the file of a document)       |
 *
 * The layout stores only the address (like any own link), so these links need nothing special
 * when the menu is built; parse() recognizes them again (editor, rights check of the menu, export
 * and import). Only these exact forms are recognized: an address typed by hand with other
 * parameters stays a plain link.
 *
 * Works on strings only, so it can be tested without GLPI (see TargetCatalog for the lists and
 * the rights).
 *
 * @phpstan-type Target array{kind: string, id: int, type?: int, category?: int}
 */
final class LinkTargets
{
    /** Kinds of targets, in the order of the editor's choice. */
    public const KINDS = ['search', 'form', 'ticket', 'kb', 'document'];

    /** Kinds referring to an object of GLPI by its id (mapped by name on import, see Transfer). */
    public const OBJECT_KINDS = ['form', 'kb', 'document'];

    /** Types of a new ticket (GLPI's Ticket::INCIDENT_TYPE = 1, Ticket::DEMAND_TYPE = 2). */
    public const TICKET_TYPES = [1, 2];

    /**
     * The target an address leads to, or null for any other address. "category": ITIL category
     * of a new ticket (0 = none), "type": its type (0 = none).
     *
     * @return Target|null
     */
    public static function parse(string $url): ?array
    {
        $search = Layout::savedSearchId($url);
        if ($search !== null) {
            return ['kind' => 'search', 'id' => $search];
        }
        // ^\/Form\/Render\/(\d+)$ = GLPI's page to fill in a form, (\d+) = its id
        if (preg_match('/^\/Form\/Render\/(\d+)$/D', $url, $match) === 1) {
            return self::withId('form', $match[1] ?? '');
        }
        // ^\/front\/(knowbaseitem\.form|helpdesk\.faq)\.php\?id=(\d+)$ = an article of the knowledge
        // base, in the standard or the simplified interface; (\d+) = its id
        if (preg_match('/^\/front\/(?:knowbaseitem\.form|helpdesk\.faq)\.php\?id=(\d+)$/D', $url, $match) === 1) {
            return self::withId('kb', $match[1] ?? '');
        }
        // ^\/front\/document\.send\.php\?docid=(\d+)$ = download of the file of a document, (\d+) = its id
        if (preg_match('/^\/front\/document\.send\.php\?docid=(\d+)$/D', $url, $match) === 1) {
            return self::withId('document', $match[1] ?? '');
        }
        // New ticket: ^\/front\/ticket\.form\.php = the form without id, then optionally
        //   \?type=([12])(&itilcategories_id=(\d+))? = a type, optionally followed by a category, or
        //   \?itilcategories_id=(\d+)               = only a category
        if (preg_match('/^\/front\/ticket\.form\.php(?:\?type=([12])(?:&itilcategories_id=(\d+))?|\?itilcategories_id=(\d+))?$/D', $url, $match) === 1) {
            $category = (int) (($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? 0));

            return ['kind' => 'ticket', 'id' => 0, 'type' => (int) ($match[1] ?? 0), 'category' => $category];
        }

        return null;
    }

    /**
     * Address of a target. $interface: "helpdesk" gives the article page of the simplified
     * interface (knowledge base only).
     */
    public static function url(string $kind, int $id, string $interface = 'central', int $type = 0, int $category = 0): string
    {
        return match ($kind) {
            'search'   => '/front/savedsearch.php?action=load&id=' . $id,
            'form'     => '/Form/Render/' . $id,
            'kb'       => ($interface === 'helpdesk' ? '/front/helpdesk.faq.php' : '/front/knowbaseitem.form.php') . '?id=' . $id,
            'document' => '/front/document.send.php?docid=' . $id,
            'ticket'   => self::ticketUrl($type, $category),
            default    => '',
        };
    }

    /**
     * The address with another object of the same kind (import into another installation): the
     * article keeps the page of its interface, a new ticket its type. Unchanged if the address
     * is no such target.
     */
    public static function replaceId(string $url, int $id): string
    {
        $target = self::parse($url);
        if ($target === null) {
            return $url;
        }
        if ($target['kind'] === 'ticket') {
            return self::ticketUrl($target['type'] ?? 0, $id);
        }
        $interface = str_starts_with($url, '/front/helpdesk.faq.php') ? 'helpdesk' : 'central';

        return self::url($target['kind'], $id, $interface);
    }

    /**
     * Address of a new ticket: type and category only if set (0 = none, the user chooses).
     */
    public static function ticketUrl(int $type, int $category): string
    {
        $parameters = [];
        if (in_array($type, self::TICKET_TYPES, true)) {
            $parameters[] = 'type=' . $type;
        }
        if ($category > 0) {
            $parameters[] = 'itilcategories_id=' . $category;
        }

        return '/front/ticket.form.php' . ($parameters !== [] ? '?' . implode('&', $parameters) : '');
    }

    /**
     * Whether page options (fold the menu, hide the navigation) apply: not to the download of a
     * document (no page of GLPI).
     */
    public static function hasPage(string $url): bool
    {
        return (self::parse($url)['kind'] ?? '') !== 'document';
    }

    /**
     * @return Target|null
     */
    private static function withId(string $kind, string $id): ?array
    {
        $id = (int) $id;

        return $id > 0 ? ['kind' => $kind, 'id' => $id] : null;
    }
}
