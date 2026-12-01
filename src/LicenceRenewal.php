<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-26
 */

namespace GlpiPlugin\Menumanager;

use Config;
use CronTask;
use Glpi\Event;
use GlpiPlugin\Menumanager\Controller\SettingsController;
use GuzzleHttp\Client;
use Html;
use Throwable;
use UnexpectedValueException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\strtotime;

/**
 * Renewal and extension of a bought licence without typing a key. A licence bought on
 * developer-labs.com is a yearly subscription (sold with Paddle); every renewal makes a new key that
 * runs one year further, and an extension during the year (more users, "Extend licence") a new key
 * with the same last day and more users (same format, checked by LicenceKey like any key). The
 * plugin fetches such a key by itself:
 *
 * - the GLPI server asks developer-labs.com (RENEW_URL) once a day with GLPI's automatic action
 *   "licencerenew" (cronLicencerenew()), from DAYS_BEFORE days before the end of the licence until
 *   DAYS_AFTER days after it, and also while this GLPI has more users than the licence is for
 *   (Pro::OVER_SINCE_KEY: an extension may have been bought) – only for a licence unlocked with a
 *   key (not the trial, not PLUGIN_MENUMANAGER_PRO_UNTIL) and only while the option is on (enabled());
 * - if the server got no answer for more than BROWSER_AFTER_DAYS days (no internet, or GLPI's
 *   automatic actions do not run), the browser of a user who may enter licences asks instead while
 *   GLPI is open (browserData(), menumanager.js) and hands the answer to the plugin (POST
 *   /licence/renew, LicenceController::renew()), at most once a day per browser.
 *
 * Sent are only the licensee and the current key (as stored). A new key is taken only after it was
 * checked here (apply()): valid for the stored licensee (the name sent back must be the same, case
 * and extra spaces do not matter) and an update of the stored one (isUpdate(): ending later, or
 * ending the same day for more users). The state of the last checks is kept in GLPI's
 * configuration (STATE_KEY) and shown in the tab Licence.
 *
 * Answers of developer-labs.com (php/licence-renew.php):
 * "renewed" with the new key (also an extended one: same "until", more "users"), "current" (no newer
 * key yet: the subscription is not renewed or extended yet or was cancelled; asked again the next day), "unknown" (no licence with this key on the website, e.g.
 * a key made by hand: not asked again for this key).
 */
final class LicenceRenewal
{
    /**
     * Address that hands out renewed keys. Another one (e.g. a local copy of the website for tests)
     * can be set in GLPI's config/local_define.php:
     * define('PLUGIN_MENUMANAGER_RENEW_URL', 'https://localhost/developer-labs.com/php/licence-renew.php');
     */
    public const RENEW_URL = 'https://developer-labs.com/php/licence-renew.php';

    /** Asked from this many days before the last day of the licence on … */
    public const DAYS_BEFORE = 30;

    /** … until this many days after it (a subscription renewed late, or GLPI was off for a while). */
    public const DAYS_AFTER = 60;

    /** The browser asks when the server got no answer for more than this many days. */
    public const BROWSER_AFTER_DAYS = 2;

    /** Longest wait for an answer of developer-labs.com (seconds). */
    public const TIMEOUT = 8;

    /** … when only the short key is fetched after a signed key was stored (fetchShort(): the user waits for it). */
    public const SHORT_TIMEOUT = 3;

    /** Largest answer read (bytes): an answer is a few hundred bytes. */
    public const MAX_ANSWER_BYTES = 16384;

    /** Key in GLPI's configuration: "0" = switched off (option in the tab Info); anything else = on. */
    public const ENABLED_KEY = 'licence_renew';

    /** Key in GLPI's configuration: the state of the last checks (JSON, see state()). */
    public const STATE_KEY = 'licence_renew_state';

    /**
     * The 20 % loyalty discount of a renewal (developer-labs.com): a licence for 12 months is renewed with it from
     * DISCOUNT_DAYS_BEFORE days before its last day until DISCOUNT_DAYS_AFTER days after it (a subscription gets it
     * from Paddle by itself). See discount().
     */
    public const DISCOUNT_DAYS_BEFORE = 30;
    public const DISCOUNT_DAYS_AFTER  = 30;

    /** Name of GLPI's automatic action (Setup > Automatic actions). */
    public const CRON_NAME = 'licencerenew';

    /** Answers of developer-labs.com the plugin acts on (others count as no answer). */
    public const STATUSES = ['renewed', 'current', 'unknown'];

    /** The address to ask (RENEW_URL or the one of PLUGIN_MENUMANAGER_RENEW_URL). */
    public static function url(): string
    {
        $url = defined('PLUGIN_MENUMANAGER_RENEW_URL') ? constant('PLUGIN_MENUMANAGER_RENEW_URL') : null;

        return is_string($url) && $url !== '' ? $url : self::RENEW_URL;
    }

    /** Whether renewed keys are fetched (option in the tab Info, on by default). */
    public static function enabled(): bool
    {
        return Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::ENABLED_KEY])[self::ENABLED_KEY] ?? '') !== '0';
    }

    /** Switches fetching renewed keys on or off. */
    public static function setEnabled(bool $enabled): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::ENABLED_KEY => $enabled ? '1' : '0']);
    }

    /**
     * The state of the last checks:
     * - checked:  when the server asked last (date and time, '' = never),
     * - answered: when developer-labs.com answered last (server or browser),
     * - status:   its last answer (STATUSES) or "error" (no answer: the server could not reach it),
     * - error:    why there was no answer (shown to administrators),
     * - renewed:  when a key was taken over last, until: its last day, users: its users ("0" = any
     *             number), kind: "renewed" (ends later) or "extended" (same last day, more users),
     * - reason:   why it asked last: "renew" (the licence ends soon) or "extend" (more users than the
     *             licence is for, see due()),
     * - unknown:  the key (normal form) developer-labs.com did not know: not asked again for it,
     * - subscription: whether developer-labs.com said the licence is a subscription ("1"), a licence for 12
     *             months ("0"), or nothing about it ("": answers without the field "subscription").
     *
     * @return array{checked: string, answered: string, status: string, error: string, renewed: string, until: string, users: string, kind: string, reason: string, unknown: string, subscription: string}
     */
    public static function state(): array
    {
        $raw = Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::STATE_KEY])[self::STATE_KEY] ?? '');
        try {
            $stored = $raw !== '' ? Cast::array(json_decode($raw, true)) : [];
        } catch (Throwable) {
            $stored = [];
        }
        $state = [];
        foreach (['checked', 'answered', 'status', 'error', 'renewed', 'until', 'users', 'kind', 'reason', 'unknown', 'subscription'] as $key) {
            $state[$key] = mb_substr(Cast::string($stored[$key] ?? ''), 0, 300);
        }

        /** @var array{checked: string, answered: string, status: string, error: string, renewed: string, until: string, users: string, kind: string, reason: string, unknown: string, subscription: string} $state */
        return $state;
    }

    /**
     * Stores changes of the state (see state()).
     *
     * @param array<string, string> $changes
     */
    private static function remember(array $changes): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::STATE_KEY => json_encode(array_merge(self::state(), $changes), JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * The stored licence if it is one to renew or extend now, else null: a key with its licensee (also
     * an expired one: until DAYS_AFTER days after its end), the option on, not a key developer-labs.com
     * did not know, and either from DAYS_BEFORE days before its last day on ("reason" "renew") or
     * while this GLPI has more users than the licence is for ("extend": Pro::OVER_SINCE_KEY, counted
     * once a day by Pro::trackUsers(); then "since" is that first day, else the first day of the
     * renewal period).
     *
     * @return array{key: string, name: string, until: string, users: int, reason: string, since: string}|null
     */
    public static function due(?string $today = null): ?array
    {
        $today = $today ?? date('Y-m-d');
        if (!self::enabled()) {
            return null;
        }
        $code = Licence::stored();
        $name = Licence::storedName();
        if ($code === '' || $name === '') {
            return null;
        }
        $check = Licence::verify($code, $name, $today);
        // Valid or only expired (verify() gives its last day then too)
        if (!in_array($check['error'], ['', 'expired'], true) || $check['until'] === '') {
            return null;
        }
        if (self::state()['unknown'] === $check['key']) {
            return null;
        }
        $from = date('Y-m-d', strtotime($check['until'] . ' -' . self::DAYS_BEFORE . ' days'));
        $to   = date('Y-m-d', strtotime($check['until'] . ' +' . self::DAYS_AFTER . ' days'));
        $licence = ['key' => $check['key'], 'name' => $check['name'], 'until' => $check['until'], 'users' => $check['users']];
        if ($today >= $from && $today <= $to) {
            return $licence + ['reason' => 'renew', 'since' => $from];
        }
        // More users than the licence is for (the first such day, stored by Pro::trackUsers(); only for
        // a licence that is still valid: an expired one is renewed, see above)
        $over = Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [Pro::OVER_SINCE_KEY])[Pro::OVER_SINCE_KEY] ?? '');
        // ^\d{4}-\d{2}-\d{2}$ = a date "YYYY-MM-DD"
        if ($check['error'] === '' && $check['users'] > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $over) === 1 && $over <= $today) {
            return $licence + ['reason' => 'extend', 'since' => $over];
        }

        return null;
    }

    /**
     * The stored licence if its renewal with the loyalty discount can be offered now ("Renew licence (20 % loyalty
     * discount)"), else null: a key with its licensee (valid or expired), from DISCOUNT_DAYS_BEFORE days before its
     * last day until DISCOUNT_DAYS_AFTER days after it, and not known as a subscription (state "subscription"; a
     * subscription is renewed by Paddle with the discount by itself). Independent of the option "Renew automatically".
     * "days_left": days from today to the last day (negative after it).
     *
     * @return array{key: string, name: string, until: string, days_left: int}|null
     */
    public static function discount(?string $today = null): ?array
    {
        $today = $today ?? date('Y-m-d');
        $code  = Licence::stored();
        $name  = Licence::storedName();
        if ($code === '' || $name === '' || self::state()['subscription'] === '1') {
            return null;
        }
        $check = Licence::verify($code, $name, $today);
        if (!in_array($check['error'], ['', 'expired'], true) || $check['until'] === '') {
            return null;
        }
        $from = date('Y-m-d', strtotime($check['until'] . ' -' . self::DISCOUNT_DAYS_BEFORE . ' days'));
        $to   = date('Y-m-d', strtotime($check['until'] . ' +' . self::DISCOUNT_DAYS_AFTER . ' days'));
        if ($today < $from || $today > $to) {
            return null;
        }

        return ['key' => $check['key'], 'name' => $check['name'], 'until' => $check['until'],
            'days_left' => (int) round((strtotime($check['until']) - strtotime($today)) / 86400)];
    }

    /**
     * Whether a key ending on $new_until for $new_users users is an update of one ending on
     * $old_until for $old_users (users 0 = any number): it ends later (a renewal), or it ends the
     * same day and is for more users (an extension during the year). Any other key (ending earlier,
     * the same licence again, fewer users) is not.
     */
    public static function isUpdate(string $old_until, int $old_users, string $new_until, int $new_users): bool
    {
        // Dates of the form YYYY-MM-DD compare as text
        if ($new_until !== $old_until) {
            return $new_until > $old_until;
        }

        return self::isExtension($old_until, $old_users, $new_until, $new_users);
    }

    /**
     * Whether the new key is an extension of the old one: the same last day and more users (0 = any
     * number, more than every number; a licence for any number of users cannot be extended).
     */
    public static function isExtension(string $old_until, int $old_users, string $new_until, int $new_users): bool
    {
        return $new_until === $old_until && $old_users !== 0 && ($new_users === 0 || $new_users > $old_users);
    }

    /**
     * Notes a key taken over by hand or after buying (Controller\LicenceController) if it extends the
     * licence stored before ($old: "until" and "users" of the key stored before, null = none): the
     * state shows "Licence extended to …" in the tab Licence and GLPI's event log gets an entry, as for
     * an extension fetched automatically. Returns whether it was an extension.
     *
     * @param array{until: string, users: int}|null $old
     * @param array{until: string, users: int}      $new
     */
    public static function noteTaken(?array $old, array $new, string $source, ?string $now = null): bool
    {
        if ($old === null || !self::isExtension($old['until'], $old['users'], $new['until'], $new['users'])) {
            return false;
        }
        $now = $now ?? date('Y-m-d H:i:s');
        self::remember(['renewed' => $now, 'until' => $new['until'], 'users' => (string) $new['users'], 'kind' => 'extended', 'status' => 'renewed', 'error' => '']);
        Event::log(0, 'system', 3, 'setup', sprintf('Menu Manager: licence extended to %s users until %s (%s).', $new['users'] === 0 ? 'any number of' : (string) $new['users'], $new['until'], $source));

        return true;
    }

    /**
     * Whether the browser should ask (see the description of the class): the licence is due and
     * developer-labs.com did not answer the server for more than BROWSER_AFTER_DAYS days – counted
     * from its last answer, or from the first day the licence was due if it never answered.
     */
    public static function browserNeeded(?string $now = null): bool
    {
        $now     = $now ?? date('Y-m-d H:i:s');
        $licence = self::due(substr($now, 0, 10));
        if ($licence === null) {
            return false;
        }
        $state = self::state();
        // (counted from the start of the period it asks in: the renewal period, or the first day over
        // the licence)
        $start = $licence['since'] . ' 00:00:00';
        $since = $state['answered'] !== '' && $state['answered'] > $start ? $state['answered'] : $start;

        return strtotime($now) - strtotime($since) > self::BROWSER_AFTER_DAYS * 86400;
    }

    /**
     * What menumanager.js needs to ask in the browser (meta "menumanager-renew"), or null: only for
     * users who may enter licences (the same right as the tab Info: SettingsController::canReset()),
     * and only while the browser has to ask (browserNeeded()). The key
     * stays in the page (a POST body for developer-labs.com and the plugin), never in an address.
     *
     * @return array{url: string, route: string, name: string, key: string}|null
     */
    public static function browserData(string $root_doc): ?array
    {
        if (!SettingsController::canReset() || !self::browserNeeded()) {
            return null;
        }
        $licence = self::due();
        if ($licence === null) {
            return null;
        }

        return ['url' => self::url(), 'route' => $root_doc . '/plugins/menumanager/licence/renew', 'name' => $licence['name'], 'key' => $licence['key']];
    }

    /**
     * Asks developer-labs.com from the server (the automatic action): at most once a day ($force:
     * also again on the same day, e.g. "Check now"). Returns the status of the answer, "error"
     * (not reached), or '' if nothing was due or asked today already. $fetch: for the tests
     * (name, key) => decoded answer; throws when developer-labs.com cannot be reached.
     *
     * @param (callable(string, string): array<mixed>)|null $fetch
     */
    public static function check(bool $force = false, ?callable $fetch = null, ?string $now = null): string
    {
        $now     = $now ?? date('Y-m-d H:i:s');
        $licence = self::due(substr($now, 0, 10));
        $state   = self::state();
        if ($licence === null || (!$force && substr($state['checked'], 0, 10) === substr($now, 0, 10))) {
            return '';
        }
        self::remember(['checked' => $now, 'reason' => $licence['reason']]);
        try {
            $answer = ($fetch ?? self::fetch(...))($licence['name'], $licence['key']);
        } catch (Throwable $error) {
            // No answer (no internet, a proxy refusing, developer-labs.com down): the browser asks
            // after BROWSER_AFTER_DAYS days. Only the kind of error is kept (no answer text).
            self::remember(['status' => 'error', 'error' => mb_substr($error->getMessage(), 0, 200)]);

            return 'error';
        }

        return self::handle($answer, 'server', $now);
    }

    /**
     * The answer of developer-labs.com for this licensee and key (decoded JSON). Throws if it could
     * not be reached or did not answer with JSON. With GLPI's proxy; no redirect is followed (the
     * key must not go to another address); read up to MAX_ANSWER_BYTES.
     *
     * @return array<mixed>
     */
    public static function fetch(string $name, string $key, ?Client $client = null, int $timeout = self::TIMEOUT): array
    {
        $options = [
            'timeout'         => $timeout,
            'connect_timeout' => $timeout,
            'allow_redirects' => false,
            // An answer with 404 ("unknown") or 429 is an answer, not an error
            'http_errors'     => false,
            'stream'          => true,
            'json'            => ['name' => $name, 'key' => $key],
            'headers'         => ['Accept' => 'application/json'],
        ];
        $proxy = Sync::proxy();
        if ($proxy !== '') {
            $options['proxy'] = $proxy;
        }
        $response = ($client ?? new Client())->post(self::url(), $options);
        $body     = $response->getBody();
        $text     = '';
        while (!$body->eof() && strlen($text) <= self::MAX_ANSWER_BYTES) {
            $text .= $body->read(4096);
        }
        $body->close();
        $answer = json_decode($text, true);
        if (!is_array($answer)) {
            throw new UnexpectedValueException('HTTP ' . $response->getStatusCode());
        }

        return $answer;
    }

    /**
     * Acts on an answer of developer-labs.com ($source: "server" or "browser"): "renewed" stores the
     * new key if it passes apply(), "current" and "unknown" are noted. Returns the status that was
     * acted on: "renewed", "current", "unknown", "refused" (a key that did not pass apply()) or
     * "error" (no answer of developer-labs.com: e.g. 429, too many requests).
     *
     * @param array<mixed> $answer
     */
    public static function handle(array $answer, string $source, ?string $now = null): string
    {
        $now     = $now ?? date('Y-m-d H:i:s');
        $status  = Cast::string($answer['status'] ?? '');
        $licence = self::due(substr($now, 0, 10));
        if ($licence === null) {
            return '';
        }
        if (!in_array($status, self::STATUSES, true)) {
            self::remember(['status' => 'error', 'error' => mb_substr('HTTP answer: ' . $status, 0, 200)]);

            return 'error';
        }
        $changes = ['answered' => $now, 'status' => $status, 'error' => ''];
        // The short licence key of the licence, if none is stored yet (a licence from before short keys, or taken
        // over after buying with the signed key only)
        if (Licence::storedShort() === '') {
            Licence::storeShort(Cast::string($answer['short'] ?? ''));
        }
        // Whether the licence is a subscription, if developer-labs.com says so (a 12-month licence gets the button of
        // the loyalty discount, a subscription does not need it: see discount())
        if (is_bool($answer['subscription'] ?? null)) {
            $changes['subscription'] = $answer['subscription'] ? '1' : '0';
        }
        if ($status === 'unknown') {
            // Not asked again for this key (a new key, e.g. entered by hand, is asked again)
            $changes['unknown'] = $licence['key'];
        }
        if ($status === 'renewed') {
            $taken = self::apply(Cast::string($answer['key'] ?? ''), Cast::string($answer['name'] ?? ''), $licence, substr($now, 0, 10));
            if ($taken === null) {
                self::remember(['answered' => $now, 'status' => 'refused', 'error' => '']);
                Event::log(0, 'system', 3, 'setup', sprintf('Menu Manager: a renewed licence key from %s was refused (not valid for the licensee, or neither ending later nor for more users).', $source === 'browser' ? 'the browser' : 'developer-labs.com'));

                return 'refused';
            }
            $kind     = self::isExtension($licence['until'], $licence['users'], $taken['until'], $taken['users']) ? 'extended' : 'renewed';
            $changes += ['renewed' => $now, 'until' => $taken['until'], 'users' => (string) $taken['users'], 'kind' => $kind];
            $fetched  = $source === 'browser' ? 'fetched by the browser' : 'fetched by the server';
            Event::log(0, 'system', 3, 'setup', $kind === 'extended'
                ? sprintf('Menu Manager: licence extended automatically to %s users until %s (%s).', $taken['users'] === 0 ? 'any number of' : (string) $taken['users'], $taken['until'], $fetched)
                : sprintf('Menu Manager: licence renewed automatically until %s (%s).', $taken['until'], $fetched));
        }
        self::remember($changes);

        return $status;
    }

    /**
     * Stores a renewed or extended key if it is valid for the stored licensee and an update of the
     * stored key ($licence, see due() and isUpdate()); the licensee stays as stored. Returns the last
     * day and the users of the new key, or null if it was not taken.
     *
     * @param array{key: string, name: string, until: string, users: int} $licence
     *
     * @return array{until: string, users: int}|null
     */
    public static function apply(string $key, string $name, array $licence, string $today): ?array
    {
        // The name sent back must be the stored licensee (case and extra spaces do not matter):
        // a key of another licensee is never taken over
        if (LicenceKey::normalizeName($name) !== LicenceKey::normalizeName($licence['name'])) {
            return null;
        }
        // Checked here like a key entered by hand, with the stored licensee
        $check = Licence::verify($key, $licence['name'], $today);
        if ($check['error'] !== '' || !self::isUpdate($licence['until'], $licence['users'], $check['until'], $check['users'])) {
            return null;
        }

        return Licence::store($check['key'], $licence['name'], $today) === '' ? ['until' => $check['until'], 'users' => $check['users']] : null;
    }

    /**
     * Unlocks with a short licence key ("XXXXX-XXXXX-XXXXX-XXXXX", see Licence::isShort()): asks developer-labs.com (from the server,
     * like the renewal) for the signed key of the licence and stores it (takeAnswer()). "error": '' = stored, else
     * the message for the user; "browser": developer-labs.com could not be reached from the server – the browser
     * asks instead (editor.js) and hands its answer to takeAnswer(). $fetch: for the tests, see check().
     *
     * @param (callable(string, string): array<mixed>)|null $fetch
     *
     * @return array{error: string, browser: bool}
     */
    public static function activate(string $name, string $short, ?callable $fetch = null): array
    {
        try {
            $answer = ($fetch ?? self::fetch(...))($name, Licence::formatShort($short));
        } catch (Throwable) {
            return ['error' => '', 'browser' => true];
        }

        return ['error' => self::takeAnswer($answer, $short), 'browser' => false];
    }

    /**
     * Stores the signed key of an answer of developer-labs.com to a short licence key $short ('' = stored, else
     * the message for the user): "renewed" with the signed key, which is checked here offline like any key (with the
     * licensee as developer-labs.com has it – the short key and the licensee entered were checked there); "unknown":
     * key or licensee not found; anything else (e.g. too many requests): not now.
     *
     * @param array<mixed> $answer
     */
    public static function takeAnswer(array $answer, string $short): string
    {
        $status = Cast::string($answer['status'] ?? '');
        if ($status === 'unknown') {
            return __('Licence key or licensee not found. Please check both – the licensee exactly as in your licence.', 'menumanager');
        }
        if ($status !== 'renewed') {
            // (the status only as a short word: it may come from the browser, see Controller\LicenceController)
            // ^[a-z_]{1,20}$ = 1 to 20 lower case letters or "_", nothing else
            $shown = preg_match('/^[a-z_]{1,20}$/D', $status) === 1 ? $status : 'no answer';

            return sprintf(__('developer-labs.com did not hand out the licence (%s). Please try again later, or enter the offline key from the end of the licence e-mail.', 'menumanager'), $shown);
        }
        $answer_short = Cast::string($answer['short'] ?? '');

        return Licence::store(Cast::string($answer['key'] ?? ''), Cast::string($answer['name'] ?? ''), null, Licence::isShort($answer_short) ? $answer_short : $short);
    }

    /** The message when neither the server nor the browser reached developer-labs.com for a short key. */
    public static function offlineMessage(): string
    {
        return __('developer-labs.com could not be reached to activate the short licence key. Without an internet connection, enter the offline key from the end of the licence e-mail instead.', 'menumanager');
    }

    /**
     * After a signed key was stored without its short key (entered by hand, or taken over after buying): asks
     * developer-labs.com once, from the server and only briefly (SHORT_TIMEOUT), for the short key of the licence,
     * so the tab Licence can show it. Errors are ignored (no internet: the signed key stays the one shown; the
     * automatic renewal brings the short key later).
     *
     * @param (callable(string, string): array<mixed>)|null $fetch
     */
    public static function fetchShort(?callable $fetch = null): void
    {
        if (Licence::storedShort() !== '' || Licence::stored() === '') {
            return;
        }
        Licence::storeShort(self::shortFor(Licence::storedName(), Licence::stored(), $fetch));
    }

    /**
     * The short licence key of the licence of the signed key $key with the licensee $name, asked once briefly
     * (SHORT_TIMEOUT) from developer-labs.com – '' if it is not known there, not reached, or "Renew automatically"
     * is switched off (then nothing is sent). Also for the page after buying, which gets only the signed key.
     *
     * @param (callable(string, string): array<mixed>)|null $fetch
     */
    public static function shortFor(string $name, string $key, ?callable $fetch = null): string
    {
        if (!self::enabled() || $key === '' || $name === '') {
            return '';
        }
        try {
            $answer = $fetch !== null ? $fetch($name, $key) : self::fetch($name, $key, null, self::SHORT_TIMEOUT);
        } catch (Throwable) {
            return '';
        }

        return in_array(Cast::string($answer['status'] ?? ''), ['renewed', 'current'], true) ? Licence::formatShort(Cast::string($answer['short'] ?? '')) : '';
    }

    /**
     * Registers GLPI's automatic action (once a day; nothing happens if it exists already). On
     * installation and when a licence key is stored.
     */
    public static function registerCron(): void
    {
        CronTask::register(self::class, self::CRON_NAME, DAY_TIMESTAMP, ['comment' => __('Fetches the renewed key of the Menu Manager licence', 'menumanager')]);
    }

    /**
     * Description of the automatic action for GLPI.
     *
     * @return array{description: string}
     */
    public static function cronInfo(string $name): array
    {
        return ['description' => __('Fetches the renewed key of the Menu Manager licence', 'menumanager')];
    }

    /**
     * Automatic action: > 0 a key was renewed or developer-labs.com answered, 0 nothing to do, < 0
     * not reached (as GLPI expects it).
     */
    public static function cronLicencerenew(CronTask $task): int
    {
        $status = self::check();
        if ($status === '') {
            return 0;
        }
        $task->log(self::statusText(self::state()));

        return $status === 'error' ? -1 : 1;
    }

    /**
     * The state for administrators (tab Info, log of the automatic action), e.g. "Last checked:
     * 26.11.2026 08:00 – not renewed yet". '' when it never checked.
     *
     * @param array{checked: string, answered: string, status: string, error: string, renewed: string, until: string, users: string, kind: string, reason: string, unknown: string, subscription: string} $state
     */
    public static function statusText(array $state): string
    {
        $last = max($state['checked'], $state['answered']);
        if ($last === '') {
            return '';
        }
        $date = Cast::string(Html::convDateTime($last));

        $until = Cast::string(Html::convDate($state['until']));
        $users = (int) $state['users'];

        return match (true) {
            // Extended (fetched or taken over): the users the licence is for now
            $state['status'] === 'renewed' && $state['kind'] === 'extended' => sprintf(
                __('Last checked: %1$s – licence extended to %2$s (valid until %3$s).', 'menumanager'),
                $date,
                $users > 0 ? sprintf(_n('%d user', '%d users', $users, 'menumanager'), $users) : __('any number of users', 'menumanager'),
                $until,
            ),
            $state['status'] === 'renewed' => sprintf(__('Last checked: %1$s – renewed automatically until %2$s.', 'menumanager'), $date, $until),
            $state['status'] === 'current' && $state['reason'] === 'extend' => sprintf(__('Last checked: %s – no extended key yet (more users than the licence is for).', 'menumanager'), $date),
            $state['status'] === 'current' => sprintf(__('Last checked: %s – no renewed key yet (the subscription is renewed shortly before the end).', 'menumanager'), $date),
            $state['status'] === 'unknown' => sprintf(__('Last checked: %s – this key is not a subscription: please renew the unlocking and enter the new key.', 'menumanager'), $date),
            $state['status'] === 'refused' => sprintf(__('Last checked: %s – the key received was not valid for this licensee and was not taken over.', 'menumanager'), $date),
            default   => sprintf(__('Last checked: %s – developer-labs.com could not be reached; the browser of an administrator will ask instead.', 'menumanager'), $date),
        };
    }
}
