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

use Config;
use Throwable;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Taking over a licence automatically after it was bought (see Controller\LicenceController):
 *
 * 1. "See all Pro functions" (note of a badge, tab Info) of a user who may enter licences asks the
 *    server for its address first: issue() makes a one-time token (32 hexadecimal characters) and
 *    keeps it in GLPI's configuration ("pro_return"); the address gets "return" (the address of this
 *    GLPI as the browser of the user sees it, see returnAddress()) and "token" (buyUrl()).
 * 2. The website of Developer Labs passes both through the order to the payment service and back. After
 *    the payment its page php/licence-return.php sends the BROWSER of the user to
 *    "<return>/plugins/menumanager/licence/return?token=…&name=…&key=…[&short=…]" (key: the signed key; short:
 *    the short licence key, shown instead – fetched once if the website does not send it) – the GLPI server itself
 *    need not be reachable from the internet.
 * 3. That page of the plugin (logged in: GLPI's login comes first and leads back) keeps the values
 *    in the session and shows itself again without them (the key does not stay in the address bar
 *    or the browser history), checks them (problem()) and asks before storing anything: only the
 *    click on "Take over" stores the licence (Licence::store()) and uses up the token (markUsed()).
 *
 * A token is valid for VALID_DAYS days and once; the last MAX_TOKENS are kept (older ones are
 * dropped: a link of them counts as unknown). Like the licence itself the tokens belong to this
 * installation: kept when a backup is restored and on uninstalling (see Pro::CONFIG_KEYS). The
 * key is never written to a log.
 */
final class LicenceReturn
{
    /** The tokens in GLPI's configuration (JSON list of {token, created, users_id, used}). */
    public const CONFIG_KEY = 'pro_return';

    /** Days a token may be used after it was made. */
    public const VALID_DAYS = 30;

    /** Tokens kept at most (the newest ones). */
    public const MAX_TOKENS = 10;

    /** Longest address of this GLPI sent along ("return"; the website accepts up to 500 characters). */
    public const MAX_RETURN = 400;

    /** The page of the plugin the browser comes back to (after GLPI's path, see returnAddress()). */
    public const PATH = '/plugins/menumanager/licence/return';

    /** The values brought back, kept in the session until they are taken over or replaced. */
    public const SESSION_KEY = 'menumanager_licence_return';

    /** A new token: 16 random bytes as 32 hexadecimal characters. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether $token has the form of a token (exactly 32 characters 0–9 and a–f). */
    public static function isToken(mixed $token): bool
    {
        // ^[0-9a-f]{32}$ = exactly 32 lower case hexadecimal characters, nothing before or after
        return is_string($token) && preg_match('/^[0-9a-f]{32}$/D', $token) === 1;
    }

    /**
     * The origin "scheme://host[:port]" of an address as the browser sends it (window.location.origin),
     * in lower case; '' if it is none: only http and https, a host of letters, digits, "." and "-" or
     * an IPv6 address in brackets, an optional port – no user name or password, path, query or
     * fragment (the browser never sends them in an origin, so anything else is not one).
     */
    public static function origin(string $origin): string
    {
        // ^https?:// = the scheme; then the host: [a-z0-9.-]+ (name or IPv4) or \[[0-9a-f:.]+\] (IPv6
        // in brackets); (:\d{1,5})? = an optional port; $ with D: nothing after it, also no line break
        if (strlen($origin) > 255 || preg_match('~^https?://([a-z0-9.-]+|\[[0-9a-f:.]+\])(:(\d{1,5}))?$~iD', $origin, $match) !== 1) {
            return '';
        }
        // (group 3: the digits of the port, if there is one)
        $port = $match[3] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            return '';
        }

        return strtolower($origin);
    }

    /**
     * The address of this GLPI for "return": the origin the browser reports ($origin, see origin()),
     * else the one of the request ($fallback, scheme and host the server got), plus GLPI's path
     * ($root_doc, e.g. "/glpi"); '' if neither is an origin or it gets too long.
     *
     * The browser's origin comes first: behind a reverse proxy the server may see another host or
     * plain HTTP, but the browser has to find this GLPI again.
     */
    public static function returnAddress(string $origin, string $fallback, string $root_doc): string
    {
        $base = self::origin($origin);
        if ($base === '') {
            $base = self::origin($fallback);
        }
        // GLPI's path: only the characters of a path (no "?", "#", quotes, spaces or control characters –
        // the website of Developer Labs accepts the same ones)
        // ^(/[A-Za-z0-9._~%!$&()*+,;=:@-]*)*$ = "" or segments "/…" of characters allowed in a path
        if ($base === '' || preg_match('~^(/[A-Za-z0-9._\~%!$&()*+,;=:@-]*)*$~D', $root_doc) !== 1) {
            return '';
        }
        $address = $base . rtrim($root_doc, '/');

        return strlen($address) <= self::MAX_RETURN ? $address : '';
    }

    /**
     * The address of "See all Pro functions" ($prices_url, with its "?version=") with "return" and
     * "token" added (the plain address if $return is '' or $token no token).
     */
    public static function buyUrl(string $prices_url, string $return, string $token): string
    {
        if ($return === '' || !self::isToken($token)) {
            return $prices_url;
        }

        return $prices_url . (str_contains($prices_url, '?') ? '&' : '?') . http_build_query(['return' => $return, 'token' => $token]);
    }

    /**
     * The address of "Extend licence" ($kind "upgrade") or of "Renew licence (20 % loyalty discount)" ($kind
     * "renewal"): $url (the prices, see buyUrl()) with the fragment "#<kind>?name=…&key=…&users=…" – the licensee,
     * the key and the users of this GLPI, which the page of Developer Labs enters in its form ("Extend licence", or
     * the order with "Renew an existing licence" ticked) and then removes from the address. Only in the fragment:
     * the browser never sends it to a server, so licensee and key do not land in any log. A fragment $url already
     * has is replaced; another $kind counts as "upgrade".
     */
    public static function upgradeUrl(string $url, string $name, string $key, int $users, string $kind = 'upgrade'): string
    {
        $kind = $kind === 'renewal' ? 'renewal' : 'upgrade';

        // (RFC 3986: spaces as %20, as in the rest of an address)
        return explode('#', $url, 2)[0] . '#' . $kind . '?' . http_build_query(['name' => $name, 'key' => $key, 'users' => $users], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The stored tokens, checked ($stored: the JSON of GLPI's configuration or a decoded list):
     * entries without a valid token or time are left out, entries older than twice VALID_DAYS
     * (no longer worth an own message) dropped, at most the newest MAX_TOKENS kept.
     *
     * @return list<array{token: string, created: int, users_id: int, used: int}>
     */
    public static function clean(mixed $stored, int $now): array
    {
        if (is_string($stored)) {
            try {
                $stored = json_decode($stored, true);
            } catch (Throwable) {
                $stored = [];
            }
        }
        $tokens = [];
        foreach (is_array($stored) ? $stored : [] as $entry) {
            $entry = Cast::array($entry);
            $created = Cast::int($entry['created'] ?? 0);
            if (!self::isToken($entry['token'] ?? null) || $created <= 0 || $created < $now - 2 * self::VALID_DAYS * 86400) {
                continue;
            }
            $tokens[] = ['token' => Cast::string($entry['token']), 'created' => $created, 'users_id' => Cast::int($entry['users_id'] ?? 0), 'used' => Cast::int($entry['used'] ?? 0)];
        }

        return array_slice($tokens, -self::MAX_TOKENS);
    }

    /**
     * Why $token may not be used ('' = it may): "unknown" (not among $tokens, see clean()), "used"
     * (taken over already), "outdated" (older than VALID_DAYS days; not "expired", which is the reason
     * of Licence::verify() for an expired key).
     *
     * @param list<array{token: string, created: int, users_id: int, used: int}> $tokens
     */
    public static function state(array $tokens, string $token, int $now): string
    {
        foreach ($tokens as $entry) {
            // (hash_equals: compared in constant time, the time of the answer tells nothing about tokens)
            if (self::isToken($token) && hash_equals($entry['token'], $token)) {
                if ($entry['used'] > 0) {
                    return 'used';
                }

                return $entry['created'] < $now - self::VALID_DAYS * 86400 ? 'outdated' : '';
            }
        }

        return 'unknown';
    }

    /**
     * The values brought back in the address of the page ($query): the token, the licensee and the
     * key as text – lists and other types as '', invalid UTF-8 replaced, control characters as spaces,
     * cut to the lengths a licence can have (the check comes later, see problem()).
     *
     * @param array<mixed> $query
     *
     * @return array{token: string, name: string, key: string, short: string}
     */
    public static function fromQuery(array $query): array
    {
        $text = static function (mixed $value, int $max): string {
            $value = mb_scrub(is_string($value) ? $value : '', 'UTF-8');
            // [\x00-\x1F\x7F] = the ASCII control characters (also line breaks and tabs)
            // (after mb_scrub() the text is valid UTF-8, which the flag "u" needs)
            return trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value), 0, $max));
        };

        return [
            'token' => $text($query['token'] ?? null, 64),
            'name'  => $text($query['name'] ?? null, LicenceKey::MAX_NAME_INPUT),
            'key'   => $text($query['key'] ?? null, LicenceKey::MAX_INPUT),
            // the short licence key, if the website sends it along (else fetched once, see
            // Controller\LicenceController::licenceReturn()); only one of the right form is kept
            'short' => Licence::formatShort($text($query['short'] ?? null, 64)),
        ];
    }

    /**
     * The values kept in the session (see fromQuery()), null if there are none.
     *
     * @return array{token: string, name: string, key: string, short: string}|null
     */
    public static function fromSession(mixed $value): ?array
    {
        if (!is_array($value) || !isset($value['token'], $value['name'], $value['key'])) {
            return null;
        }

        return self::fromQuery($value);
    }

    /**
     * Why the values brought back cannot be taken over ('' = they can): "right" (the user may not
     * enter licences, $can_licence), a state of the token (see state()) or an error of
     * Licence::verify() for key and licensee.
     *
     * @param array{token: string, name: string, key: string, short: string}                       $values
     * @param list<array{token: string, created: int, users_id: int, used: int}> $tokens
     */
    public static function problem(array $values, array $tokens, bool $can_licence, string $today, int $now): string
    {
        if (!$can_licence) {
            return 'right';
        }
        $state = self::state($tokens, $values['token'], $now);
        if ($state !== '') {
            return $state;
        }

        return Licence::verify($values['key'], $values['name'], $today)['error'];
    }

    /** The message for a reason of problem() (short hint without a full stop, or the one of Licence). */
    public static function message(string $problem): string
    {
        return match ($problem) {
            'right'    => __('Only users who may also change GLPI\'s configuration can enter licences', 'menumanager'),
            'unknown'  => __('This link does not belong to this GLPI or was replaced by newer ones', 'menumanager'),
            'used'     => __('The licence of this link was already taken over', 'menumanager'),
            'outdated' => sprintf(__('This link is older than %d days and no longer valid', 'menumanager'), self::VALID_DAYS),
            'missing'  => __('There is no licence to take over', 'menumanager'),
            default    => Licence::message($problem),
        };
    }

    /**
     * The stored tokens (see clean()).
     *
     * @return list<array{token: string, created: int, users_id: int, used: int}>
     */
    public static function tokens(?int $now = null): array
    {
        $stored = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::CONFIG_KEY])[self::CONFIG_KEY] ?? '';

        return self::clean($stored, $now ?? time());
    }

    /** Makes a new token for the user $users_id and stores it (the oldest one beyond MAX_TOKENS goes). */
    public static function issue(int $users_id, ?int $now = null): string
    {
        $now    = $now ?? time();
        $token  = self::newToken();
        $tokens = self::tokens($now);
        $tokens[] = ['token' => $token, 'created' => $now, 'users_id' => $users_id, 'used' => 0];
        self::save(array_slice($tokens, -self::MAX_TOKENS));

        return $token;
    }

    /** Marks $token as used (nothing if it is not stored). */
    public static function markUsed(string $token, ?int $now = null): void
    {
        $now    = $now ?? time();
        $tokens = self::tokens($now);
        foreach ($tokens as $t => $entry) {
            if (hash_equals($entry['token'], $token)) {
                $tokens[$t]['used'] = $now;
            }
        }
        self::save($tokens);
    }

    /**
     * Stores the tokens in GLPI's configuration.
     *
     * @param list<array{token: string, created: int, users_id: int, used: int}> $tokens
     */
    public static function save(array $tokens): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::CONFIG_KEY => json_encode(array_values($tokens))]);
    }
}
