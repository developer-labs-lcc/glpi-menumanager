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

use Closure;
use Entity;
use Session;

/**
 * Who sees the menu, for the limits of own sections, links and separators besides the profile
 * (see Layout::isVisibleFor()):
 *
 * - groups: ids of the groups of the user ("Only for these groups"),
 * - entities: the active entity and the entities above it ("Only for these entities": an own entry
 *   limited to an entity is also shown in its sub-entities),
 * - today: the date ("Visible from … until …").
 *
 * null for groups or entities = unknown: such limits are not checked (e.g. the preview of a
 * profile, which is not about a user).
 */
final class Audience
{
    /**
     * @param list<int>|null $groups
     * @param list<int>|null $entities
     * @param string         $today  "YYYY-MM-DD"
     * @param string|null    $login  login of the user, lowercase (null = unknown: not checked)
     * @param (Closure(string, int): bool)|null $has_right whether the user has a right of GLPI
     *        (name, bit; null = unknown: not checked)
     */
    public function __construct(
        public readonly ?array $groups,
        public readonly ?array $entities,
        public readonly string $today,
        public readonly ?string $login = null,
        public readonly ?Closure $has_right = null,
    ) {}

    /**
     * The logged-in user: groups and active entity from the session, today's date.
     */
    public static function current(): self
    {
        $groups = array_values(array_map(Cast::int(...), Cast::array($_SESSION['glpigroups'] ?? null)));
        $active = Cast::int($_SESSION['glpiactive_entity'] ?? 0);
        // The active entity and all entities above it (getAncestorsOf: id => id, without itself)
        $entities = [$active];
        foreach (Cast::array(getAncestorsOf(Entity::getTable(), $active)) as $ancestor) {
            $entities[] = Cast::int($ancestor);
        }

        return new self(
            $groups,
            array_values(array_unique($entities)),
            date('Y-m-d'),
            mb_strtolower(Cast::string($_SESSION['glpiname'] ?? '')),
            static fn(string $right, int $bit): bool => (bool) Session::haveRight($right, $bit),
        );
    }

    /**
     * Only the date (groups, entities, user and rights unknown), e.g. for the preview of a profile.
     */
    public static function today(): self
    {
        return new self(null, null, date('Y-m-d'));
    }
}
