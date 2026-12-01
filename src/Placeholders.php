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

use DbUtils;
use Session;
use UserEmail;

use function Safe\preg_match;
use function Safe\preg_replace_callback;

/**
 * Placeholders in the addresses of own links to other websites (and in the subject or text of
 * e-mail links), e.g.
 * "https://wiki.example.com/user/{login}": replaced with the data of the logged-in user when the
 * link is followed (Controller\LinkController, Controller\ViewController), so the menu itself never
 * contains them. Only for other websites: pages of GLPI know the user anyway.
 *
 * The values are URL-encoded (a login "a/b" becomes "a%2Fb"), so they cannot change the structure
 * of the address (path, parameters); placeholders in the host are not replaced (see
 * replaceAfterHost()). Unknown placeholders stay as they are.
 */
final class Placeholders
{
    /** Names of the placeholders, written as {name} in the address. */
    public const NAMES = ['login', 'user_id', 'email', 'firstname', 'lastname', 'entity_id', 'entity', 'language'];

    /**
     * Replaces the placeholders with the given values (name => value, e.g. from current()).
     *
     * @param array<string, string> $values
     */
    public static function replace(string $url, array $values): string
    {
        // \{([a-z_]+)\} = a name of lowercase letters and "_" in braces, e.g. "{user_id}"
        return Cast::string(preg_replace_callback('/\{([a-z_]+)\}/', static function (array $match) use ($values): string {
            $name = Cast::string($match[1] ?? '');

            return in_array($name, self::NAMES, true) ? rawurlencode($values[$name] ?? '') : Cast::string($match[0] ?? '');
        }, $url));
    }

    /**
     * Whether the address uses at least one placeholder.
     */
    public static function has(string $url): bool
    {
        foreach (self::NAMES as $name) {
            if (str_contains($url, '{' . $name . '}')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Values for the logged-in user: login, id, default e-mail address, first and last name, the
     * active entity (id and name) and the language of the user (e.g. "de_DE").
     *
     * @return array<string, string>
     */
    public static function current(): array
    {
        $users_id  = Cast::int(Session::getLoginUserID());
        $entity_id = Cast::int($_SESSION['glpiactive_entity'] ?? 0);

        return [
            'login'     => Cast::string($_SESSION['glpiname'] ?? ''),
            'user_id'   => (string) $users_id,
            'email'     => $users_id > 0 ? Cast::string(UserEmail::getDefaultForUser($users_id)) : '',
            'firstname' => Cast::string($_SESSION['glpifirstname'] ?? ''),
            'lastname'  => Cast::string($_SESSION['glpirealname'] ?? ''),
            'entity_id' => (string) $entity_id,
            // Name of the entity itself, without its parents ("Branch" instead of "Root > Branch")
            'entity'    => Cast::string((new DbUtils())->getTreeLeafValueName('glpi_entities', $entity_id)),
            'language'  => Cast::string($_SESSION['glpilanguage'] ?? ''),
        ];
    }

    /**
     * Address of an own link to another website with the placeholders of the logged-in user.
     */
    public static function forCurrentUser(string $url): string
    {
        return self::has($url) ? self::replaceAfterHost($url, self::current()) : $url;
    }

    /**
     * Like replace(), but only in path, parameters and fragment: the website the link leads to
     * (protocol and host) is the one the administrator entered, whatever the user data is. In an
     * e-mail link only in the parameters (subject, body): the recipients stay as entered. Phone
     * links have none.
     *
     * @param array<string, string> $values
     */
    public static function replaceAfterHost(string $url, array $values): string
    {
        // Either ^(https?:\/\/[^\/?#]*) = protocol and host (up to the first "/", "?" or "#"),
        // or ^(mailto:[^?]*) = "mailto:" with the recipients (up to the "?"); (.*) = the rest
        if (preg_match('/^(https?:\/\/[^\/?#]*|mailto:[^?]*)(.*)$/is', $url, $match) !== 1) {
            return $url;
        }

        return ($match[1] ?? '') . self::replace($match[2] ?? '', $values);
    }
}
