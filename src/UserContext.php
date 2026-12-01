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
use Entity;
use Profile;
use Profile_User;
use Session;
use User;

/**
 * Another user of GLPI, for "Who sees it?" (see Explain): the profiles the user has (with their
 * entities), and the session of that user with one of them for a moment.
 *
 * GLPI decides about rights, groups, entities, forms, articles and documents by the session. To
 * answer for another user, his values are put into the session for the time of one function
 * (run()): user id and login, the profile with its rights, the entity with its sub-entities and the
 * groups (as GLPI loads them at the login, Session::loadGroups()). The whole session is given back
 * right afterwards, also on errors – and by a shutdown function after a fatal error, which PHP runs
 * before it stores the session (as NativeMenu does for the menus of other profiles). Nothing is
 * stored; the user is not logged in.
 */
final class UserContext
{
    /** @var array<mixed>|null the session of the logged-in user while run() runs */
    private static ?array $restore = null;

    private static bool $shutdown_registered = false;

    /**
     * The active user with this login (any case), or null: id, login, name and default profile and
     * entity.
     *
     * @return array{id: int, login: string, name: string, profiles_id: int, entities_id: int}|null
     */
    public static function findUser(string $login): ?array
    {
        $login = trim($login);
        $user = new User();
        if ($login === '' || !$user->getFromDBbyName($login) || (bool) ($user->fields['is_deleted'] ?? false) || !(bool) ($user->fields['is_active'] ?? true)) {
            return null;
        }

        return [
            'id'          => Cast::int($user->fields['id'] ?? 0),
            'login'       => mb_strtolower(Cast::string($user->fields['name'] ?? '')),
            'name'        => Cast::string(User::getFriendlyNameById(Cast::int($user->fields['id'] ?? 0))),
            'profiles_id' => Cast::int($user->fields['profiles_id'] ?? 0),
            'entities_id' => Cast::int($user->fields['entities_id'] ?? 0),
        ];
    }

    /**
     * The profiles of a user with the entities each is given for (GLPI's authorizations, table
     * glpi_profiles_users), sorted by the name of the profile: id, name, interface, entities (id,
     * full name, with sub-entities).
     *
     * @return list<array{id: int, name: string, interface: string, entities: list<array{id: int, name: string, recursive: bool}>}>
     */
    public static function profilesOf(int $users_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $profiles = [];
        $rows = $DB->request([
            'SELECT'    => [
                Profile_User::getTable() . '.profiles_id', Profile_User::getTable() . '.entities_id', Profile_User::getTable() . '.is_recursive',
                Profile::getTable() . '.name AS profile', Profile::getTable() . '.interface', Entity::getTable() . '.completename AS entity',
            ],
            'FROM'      => Profile_User::getTable(),
            'INNER JOIN' => [
                Profile::getTable() => ['ON' => [Profile_User::getTable() => 'profiles_id', Profile::getTable() => 'id']],
                Entity::getTable()  => ['ON' => [Profile_User::getTable() => 'entities_id', Entity::getTable() => 'id']],
            ],
            'WHERE'     => [Profile_User::getTable() . '.users_id' => $users_id],
            'ORDER'     => [Profile::getTable() . '.name', Entity::getTable() . '.completename'],
        ]);
        foreach ($rows as $row) {
            $row = Cast::array($row);
            $id  = Cast::int($row['profiles_id'] ?? 0);
            $profiles[$id] ??= [
                'id'        => $id,
                'name'      => Cast::string($row['profile'] ?? ''),
                'interface' => Cast::string($row['interface'] ?? 'central'),
                'entities'  => [],
            ];
            $profiles[$id]['entities'][] = [
                'id'        => Cast::int($row['entities_id'] ?? 0),
                'name'      => Cast::string($row['entity'] ?? ''),
                'recursive' => Cast::bool($row['is_recursive'] ?? false),
            ];
        }

        return array_values($profiles);
    }

    /**
     * Runs $function with the session of the user ($user, see findUser()) with this profile and
     * active entity – both must be among his authorizations ($profiles, see profilesOf()); the entity
     * comes with its sub-entities when the profile is given for them – and returns its result. The
     * session of the logged-in user is given back afterwards in any case.
     *
     * @template T
     *
     * @param array{id: int, login: string, name: string, profiles_id: int, entities_id: int} $user
     * @param array{id: int, name: string, interface: string, entities: list<array{id: int, name: string, recursive: bool}>} $profile
     * @param callable(): T $function
     *
     * @return T
     */
    public static function run(array $user, array $profile, int $entities_id, callable $function): mixed
    {
        $profile_item = new Profile();
        if (!$profile_item->getFromDB($profile['id'])) {
            throw new \InvalidArgumentException('Unknown profile');
        }
        // The entities of the authorizations as GLPI keeps them in the session (Session::initEntityProfiles())
        $authorized = [];
        $active = [];
        foreach ($profile['entities'] as $entity) {
            $authorized[$entity['id']] = ['id' => $entity['id'], 'name' => $entity['name'], 'is_recursive' => $entity['recursive'] ? 1 : 0];
            // The chosen entity is given directly, or below an entity given with its sub-entities
            if ($entity['id'] === $entities_id || ($entity['recursive'] && in_array($entities_id, array_map(Cast::int(...), Cast::array(getSonsOf(Entity::getTable(), $entity['id']))), true))) {
                $active = $entity['recursive'] ? array_values(array_map(Cast::int(...), Cast::array(getSonsOf(Entity::getTable(), $entities_id)))) : [$entities_id];
            }
        }
        if ($active === []) {
            throw new \InvalidArgumentException('Entity not given for this profile');
        }

        self::$restore = $_SESSION;
        if (!self::$shutdown_registered) {
            self::$shutdown_registered = true;
            register_shutdown_function([self::class, 'restoreSession']);
        }
        // The answers of TargetCatalog::canOpen() kept for this request are about the logged-in user
        TargetCatalog::reset();
        try {
            // Rights of the profile, prepared as Session::changeProfile() does it
            $profile_item->cleanProfile();
            $_SESSION['glpiID']                       = $user['id'];
            $_SESSION['glpiname']                     = $user['login'];
            $_SESSION['glpiactiveprofile']            = $profile_item->fields + ['entities' => $authorized];
            $_SESSION['glpiactive_entity']            = $entities_id;
            $_SESSION['glpiactive_entity_recursive']  = count($active) > 1;
            $_SESSION['glpiactiveentities']           = $active;
            // (the list as SQL text, as GLPI keeps it next to the list: "'1', '2'")
            $_SESSION['glpiactiveentities_string']    = "'" . implode("', '", $active) . "'";
            unset($_SESSION['glpimenu']);
            // The groups of the user in these entities, as at the login
            Session::loadGroups();

            return $function();
        } finally {
            self::restoreSession();
        }
    }

    /**
     * Gives the session back to the logged-in user after run(), if not done yet.
     *
     * @internal also called by PHP at shutdown (see run())
     */
    public static function restoreSession(): void
    {
        if (self::$restore === null) {
            return;
        }
        $_SESSION = self::$restore;
        self::$restore = null;
        TargetCatalog::reset();
    }
}
