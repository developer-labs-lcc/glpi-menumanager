<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-01
 */

namespace GlpiPlugin\Menumanager;

use CommonGLPI;
use Config;
use CronTask;
use GLPIKey;
use GlpiPlugin\Menumanager\Controller\ConfigController;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ClientException;
use Html;
use Throwable;
use UnexpectedValueException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;

/**
 * Synchronisation of the layouts between installations of GLPI, in one direction: one installation
 * is the source ("source": layouts are changed there), the others ("target") fetch its layouts with
 * a shared key from the address /plugins/menumanager/sync (see SyncController) – on request or as
 * GLPI's automatic action "sync" – and import them like "Import all layouts", only when something
 * changed (a hash of the file). Fetching instead of sending: an installation that is switched off
 * catches up by itself. Without own menus, favorites and personal settings: they belong to users.
 * Layouts with an unclear profile are left out and named, nobody can decide here. The key is at least
 * KEY_MIN_LENGTH characters long and only sent to the address entered: redirects are not followed.
 *
 * Settings in GLPI's configuration (LayoutRepository::CONFIG_CONTEXT): "sync_role", "sync_url",
 * "sync_key" (encrypted with GLPI's key), "sync_insecure" ("1": certificates of the source are not
 * checked, for self-signed ones), "sync_delete" ("1": layouts the source does not have are deleted
 * here too), "sync_hash" (of the file imported last together with the profiles here – adding or
 * renaming a profile here imports again, as layouts left out for want of it may now fit; emptied by
 * saving the settings, "Reset everything" and restoring a backup, so the next synchronisation
 * imports again), "sync_imported" (JSON list "<interface>:<profiles_id>" of the shared layouts the
 * last synchronisation brought here: one the source no longer has was reset or deleted there and is
 * deleted here too – also with "sync_delete" off, which is about layouts that never came from the
 * source), "sync_last" (the result of the last synchronisation, see remember()).
 *
 * @phpstan-type SyncResult array{status: string, message: string, date: string, imported: int, changed: bool, last_change: string}
 */
final class Sync extends CommonGLPI
{
    public const ROLES = ['off', 'source', 'target'];

    /** Header with the shared key. */
    public const KEY_HEADER = 'X-Menu-Manager-Key';

    /** Fewest characters of a key entered by hand (keys made by newKey() have 64). */
    public const KEY_MIN_LENGTH = 32;

    /** Name of GLPI's automatic action; every 15 minutes by default (administrators may change it, see cronTask()). */
    /**
     * Largest answer of the source read (bytes, as unpacked: a compressed answer is counted after
     * unpacking). Counted while it is read, so a hostile or broken source cannot stop the automatic
     * action with an answer of hundreds of megabytes (a few KB compressed would do); importing
     * takes a few times this size in memory. A real file of layouts with its images is far smaller.
     */
    public const MAX_ANSWER_BYTES = 32 * 1024 * 1024;

    private const CRON_NAME = 'sync';
    private const CRON_FREQUENCY = 900;

    /**
     * Part of the hash of the file imported last (see apply()). Raised when the import does more
     * than before, so a target whose source did not change imports once again: 2 = the layouts
     * brought here are remembered ("sync_imported") and the settings also apply without layouts.
     */
    private const HASH_FORMAT = 2;

    public static function getTypeName($nb = 0)
    {
        return __('Menu Manager', 'menumanager');
    }

    /**
     * The settings for the editor.
     *
     * @return array{role: string, url: string, key: string, insecure: bool, delete: bool, last: array<mixed>}
     */
    public static function settings(): array
    {
        $stored = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_role', 'sync_url', 'sync_key', 'sync_insecure', 'sync_delete', 'sync_last']);
        $role   = Cast::string($stored['sync_role'] ?? 'off');
        $key    = Cast::string($stored['sync_key'] ?? '');
        try {
            $last = json_decode(Cast::string($stored['sync_last'] ?? ''), true);
        } catch (Throwable) {
            $last = [];
        }

        return [
            'role' => in_array($role, self::ROLES, true) ? $role : 'off',
            'url'  => Cast::string($stored['sync_url'] ?? ''),
            'key'  => $key !== '' ? Cast::string((new GLPIKey())->decrypt($key)) : '',
            'insecure' => Cast::string($stored['sync_insecure'] ?? '') === '1',
            'delete'   => Cast::string($stored['sync_delete'] ?? '') === '1',
            'last' => Cast::array($last),
        ];
    }

    /**
     * Saves the settings; '' or the reason why they cannot be saved. An installation that fetches
     * needs the address of the source (http or https: no spaces, quotes or angle brackets) and the
     * key; for a source a key is made if there is none. A key entered must have at least
     * KEY_MIN_LENGTH characters (see keyProblem()).
     */
    public static function save(string $role, string $url, string $key, bool $insecure = false, bool $delete = false): string
    {
        $url = rtrim(trim($url), '/');
        $key = trim($key);
        if (!in_array($role, self::ROLES, true)) {
            return __('Unknown setting.', 'menumanager');
        }
        // Text that is no valid UTF-8 (broken bytes) is never stored: shown again in the settings, it
        // could not be sent as JSON
        if (!mb_check_encoding($url, 'UTF-8') || !mb_check_encoding($key, 'UTF-8')) {
            return $role === 'target' ? __('Please enter the address of the source and its key.', 'menumanager') : self::keyProblem('');
        }
        if ($role === 'target' && (preg_match('~^https?://[^\s"\'<>]+$~i', $url) !== 1 || $key === '')) {
            return __('Please enter the address of the source and its key.', 'menumanager');
        }
        if ($role === 'source' && $key === '') {
            $key = self::newKey();
        }
        // (a shorter key stored before this rule existed may be saved again unchanged, so existing
        // setups can still change their other settings; a new key must be long enough)
        if ($role !== 'off' && self::keyProblem($key) !== '' && $key !== self::settings()['key']) {
            return self::keyProblem($key);
        }
        // Another source: the layouts brought from the old one are not followed any more (deleting
        // them just because the new source lacks them would be a guess)
        if ($url !== self::settings()['url']) {
            Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_imported']);
        }
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [
            'sync_role' => $role,
            'sync_url'  => $url,
            'sync_key'  => $key !== '' ? (new GLPIKey())->encrypt($key) : '',
            'sync_insecure' => $insecure ? '1' : '0',
            'sync_delete'   => $delete ? '1' : '0',
            // Another source: the next file is imported in any case
            'sync_hash' => '',
        ]);
        // GLPI's automatic action exists from the first installation that fetches on
        if ($role === 'target') {
            self::registerCron();
        }

        return '';
    }

    /**
     * Registers GLPI's automatic action of the synchronisation (nothing happens if it exists already).
     * Also after restoring a backup and on installation, for an installation that fetches.
     */
    public static function registerCron(): void
    {
        CronTask::register(self::class, self::CRON_NAME, self::CRON_FREQUENCY, ['comment' => __('Fetches the layouts of the source installation', 'menumanager')]);
    }

    /**
     * Why a key cannot be used ('' = it can): at least KEY_MIN_LENGTH characters, so it cannot be
     * guessed by trying (the address of the source answers everybody who knows it).
     */
    public static function keyProblem(string $key): string
    {
        if (mb_strlen($key) >= self::KEY_MIN_LENGTH) {
            return '';
        }

        return sprintf(__('The key must have at least %d characters. Please use "New key" at the source and copy it.', 'menumanager'), self::KEY_MIN_LENGTH);
    }

    /**
     * Forgets the file imported last, so the next synchronisation imports again (after "Reset
     * everything" or restoring a backup the layouts here are no longer those of that file).
     */
    public static function forgetLastImport(): void
    {
        // Deleted, not set empty: an installation that never synchronised keeps no value at all (an
        // empty value would count as "something stored" for Backup::write())
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash']);
    }

    /** A new key: 32 random bytes as hexadecimal digits. */
    public static function newKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Whether this installation hands out its layouts to this key (compared in constant time). */
    public static function accepts(string $key): bool
    {
        $settings = self::settings();

        return $settings['role'] === 'source' && $settings['key'] !== '' && hash_equals($settings['key'], $key);
    }

    /**
     * The file for the other installations: all layouts and the settings of the plugin.
     *
     * @return array<string, mixed>
     */
    public static function export(): array
    {
        return ConfigController::exportAllData(false);
    }

    /**
     * Fetches the layouts of the source and imports them; the result is kept for the editor.
     * $fetch: gives the file for an address and a key (for the tests; default: the web request).
     *
     * @return SyncResult
     */
    public static function pull(?callable $fetch = null): array
    {
        $settings = self::settings();
        if ($settings['role'] !== 'target') {
            return self::remember('error', __('This installation does not fetch layouts.', 'menumanager'), 0);
        }
        // The synchronisation is a Pro function: it stops while the Pro functions are switched off
        if (!Pro::usable()) {
            return self::remember('error', self::proMessage(), 0);
        }
        try {
            $body = Cast::string(($fetch ?? self::fetch(...))($settings['url'], $settings['key']));
        } catch (Throwable $error) {
            // A redirect (see fetch()): its own message, which says what to do
            if ($error instanceof UnexpectedValueException) {
                return self::remember('error', $error->getMessage(), 0);
            }
            // 403: the source answered, but does not accept the key (or is no source)
            // (403 with "pro": the Pro functions are switched off at the source, see SyncController::serve())
            if ($error instanceof ClientException && $error->getResponse()->getStatusCode() === 403 && str_contains((string) $error->getResponse()->getBody(), '"pro"')) {
                return self::remember('error', __('The source hands out no layouts: the Pro functions are switched off there (trial ended, no licence).', 'menumanager'), 0);
            }
            if ($error instanceof ClientException && $error->getResponse()->getStatusCode() === 403) {
                return self::remember('error', __('The source refuses the key: please check the key, and that the other installation is set as the source.', 'menumanager'), 0);
            }

            // An error answer of the source: only its status code. Guzzle's message would quote the
            // start of the answer, which can be any page of the server (the address is entered by an
            // administrator, but may point into the own network)
            $reason = $error instanceof BadResponseException ? 'HTTP ' . $error->getResponse()->getStatusCode() : $error->getMessage();

            return self::remember('error', sprintf(__('The source could not be reached: %s', 'menumanager'), $reason), 0);
        }

        return self::apply($body);
    }

    /**
     * The file of the source. $client: for the tests (default: a new Guzzle client).
     *
     * @throws UnexpectedValueException if the source redirects (the redirect is not followed) or
     *                                   answers more than MAX_ANSWER_BYTES
     */
    public static function fetch(string $url, string $key, ?Client $client = null): string
    {
        $response = ($client ?? new Client())->get($url . '/plugins/menumanager/sync', self::requestOptions($key));
        // 3xx: the source moved (e.g. http → https, another path); followed it would get the key
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            throw new UnexpectedValueException(sprintf(
                __('The address redirects to %s. For the safety of the key no redirect is followed: please enter the final address of the source.', 'menumanager'),
                $response->getHeaderLine('Location') !== '' ? $response->getHeaderLine('Location') : __('another address', 'menumanager'),
            ));
        }

        // Read piece by piece with a running count (see MAX_ANSWER_BYTES), not at once
        $body   = $response->getBody();
        $answer = '';
        while (!$body->eof()) {
            $answer .= $body->read(1024 * 1024);
            if (strlen($answer) > self::MAX_ANSWER_BYTES) {
                $body->close();

                throw new UnexpectedValueException(sprintf(
                    __('The answer of the source is larger than %d MB and was not read to its end.', 'menumanager'),
                    intdiv(self::MAX_ANSWER_BYTES, 1024 * 1024),
                ));
            }
        }

        return $answer;
    }

    /**
     * Options of the request to the source (Guzzle).
     *
     * @return array<string, mixed>
     */
    public static function requestOptions(string $key): array
    {
        // GLPI's way of asking other servers differs between GLPI 11 and 12: Guzzle (part of both)
        // with the proxy of GLPI, if it has one (see proxy()). The address comes from an
        // administrator, who may want a port or an address of the own network.
        // "verify" false: certificates are not checked (option for self-signed ones).
        // "allow_redirects" false: the key in the header must never go to another address (another
        // server, or http instead of https); a redirect is an error, see fetch()
        // "stream" true: the answer is read while it arrives (see fetch()), not kept whole by Guzzle
        // first; a compressed answer is unpacked while it is read, so the count is of unpacked bytes
        $options = ['timeout' => 60, 'connect_timeout' => 10, 'verify' => !self::settings()['insecure'], 'allow_redirects' => false, 'stream' => true, 'headers' => [self::KEY_HEADER => $key]];
        $proxy   = self::proxy();
        if ($proxy !== '') {
            $options['proxy'] = $proxy;
        }

        return $options;
    }

    /**
     * The address of GLPI's proxy for Guzzle ('' = none): with its user and password, as GLPI's
     * Toolbox::getGuzzleClient() does it. Also used by LicenceRenewal.
     */
    public static function proxy(): string
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        $proxy = Cast::string($CFG_GLPI['proxy_name'] ?? '');
        if ($proxy === '') {
            return '';
        }
        $credentials = '';
        $proxy_user  = Cast::string($CFG_GLPI['proxy_user'] ?? '');
        if ($proxy_user !== '') {
            // The password is stored encrypted with GLPI's key; both encoded for the address
            $credentials = rawurlencode($proxy_user) . ':' . rawurlencode(Cast::string((new GLPIKey())->decrypt(Cast::string($CFG_GLPI['proxy_passwd'] ?? '')))) . '@';
        }

        return 'http://' . $credentials . $proxy . ':' . Cast::int($CFG_GLPI['proxy_port'] ?? 8080);
    }

    /**
     * Imports a file of the source, unless it is the one imported last (the time of the export does
     * not count).
     *
     * @return SyncResult
     */
    public static function apply(string $body): array
    {
        // Not while the Pro functions are switched off here (also when called without pull())
        if (!Pro::usable()) {
            return self::remember('error', self::proMessage(), 0);
        }
        try {
            $file = json_decode($body, true);
        } catch (Throwable) {
            $file = null;
        }
        if (!is_array($file) || !is_array($file['layouts'] ?? null)) {
            return self::remember('error', __('The answer of the source is not a file of layouts.', 'menumanager'), 0);
        }
        unset($file['exported']);
        // Own menus, favorites and personal settings belong to users: never synchronised, even if
        // the source sent them (its export leaves them out anyway)
        unset($file['users']);
        $file['layouts'] = array_values(array_filter($file['layouts'], static fn(mixed $entry): bool => !is_array($entry) || Cast::string($entry['user'] ?? '') === ''));
        // The file and the profiles here (id, name, interface): a profile added or renamed here
        // imports the same file again (its layout may have been left out before)
        $hash = hash('sha256', json_encode(['file' => $file, 'profiles' => ConfigController::getProfileList(), 'format' => self::HASH_FORMAT]));
        if ($hash === Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash'])['sync_hash'] ?? '')) {
            return self::remember('unchanged', __('No changes at the source.', 'menumanager'), 0);
        }
        // A source without layouts is a valid answer (importAllData() refuses a file without
        // layouts, meant for files chosen by hand; e.g. after "Reset everything" there): nothing to
        // import, but its settings apply and the layouts brought from it before are deleted
        if ($file['layouts'] === []) {
            $result = ConfigController::IMPORT_NONE;
            ConfigController::importSettings($file['settings'] ?? null);
        } else {
            $result = ConfigController::importAllData(json_encode($file));
        }
        if ($result['error'] !== '') {
            return self::remember('error', $result['error'], 0);
        }
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash' => $hash]);
        $layouts = Cast::array($file['layouts']);
        $deleted = self::settings()['delete'] ? self::deleteMissing($layouts, $result['stored']) : self::deleteReset($layouts, $result['stored']);
        // (profiles only in the other interface count as not existing here; entries limited to
        // profiles, groups or entities a file without names of them cannot tell are hidden)
        $left_out = array_merge($result['skipped'], $result['other_interface'], array_keys($result['unclear']), $result['hidden'], $result['unnamed'], $result['too_large']);
        $message  = sprintf(_n('%d layout was imported.', '%d layouts were imported.', $result['imported'], 'menumanager'), $result['imported']);
        if ($deleted > 0) {
            $message .= ' ' . sprintf(_n('%d layout was deleted.', '%d layouts were deleted.', $deleted, 'menumanager'), $deleted);
        }
        if ($left_out !== []) {
            $message .= ' ' . sprintf(__('Left out or hidden, as they do not exist here or are not unique: %s', 'menumanager'), implode(', ', array_unique($left_out)));
        }
        // Logins of "only for / not for these users" unknown here: kept in the layouts, named
        if ($result['unknown_logins'] !== []) {
            $message .= ' ' . sprintf(__('These logins of the limits "Only for these users" and "Not for these users" do not exist here. They were kept, so they apply as soon as such users exist: %s', 'menumanager'), implode(', ', $result['unknown_logins']));
        }

        return self::remember($left_out === [] && $result['unknown_logins'] === [] ? 'ok' : 'warning', $message, $result['imported']);
    }

    /**
     * Deletes the layouts for all profiles and of the profiles the file of the source does not have
     * (not own menus; their versions stay). A layout whose profile is not clear keeps every profile
     * of that name: nothing is deleted on a guess. Profiles are looked for in the layout's interface.
     *
     * @param array<mixed> $layouts the layouts of the file
     * @param list<string> $stored  the layouts imported now ("<interface>:<profiles_id>")
     *
     * @return int number of layouts deleted
     */
    private static function deleteMissing(array $layouts, array $stored): int
    {
        $keep  = self::layoutsOf($layouts);
        $local = [];
        foreach (LayoutRepository::getProfileLayouts() as $id => $interface) {
            $local[] = [$interface, $id];
        }
        foreach (LayoutRepository::INTERFACES as $interface) {
            if (LayoutRepository::find($interface, 0) !== null) {
                $local[] = [$interface, 0];
            }
        }
        $deleted = 0;
        foreach ($local as [$interface, $id]) {
            if (!isset($keep[$interface . ':' . $id])) {
                LayoutRepository::delete($interface, $id);
                $deleted++;
            }
        }
        // (of the layouts brought before, only those the source still has are left)
        self::rememberImported(array_values(array_intersect(self::imported(), array_keys($keep))), $stored);

        return $deleted;
    }

    /**
     * With "sync_delete" off: deletes the layouts an earlier synchronisation brought here
     * ("sync_imported") that the file of the source no longer has – reset to GLPI's menu or deleted
     * there, e.g. with "Reset everything" (their versions stay). Layouts that never came from the
     * source stay. Then remembers the layouts brought now ($stored) and those of before the source
     * still has (e.g. left out this time as their profile is not unique here).
     *
     * @param array<mixed> $layouts the layouts of the file
     * @param list<string> $stored  the layouts imported now ("<interface>:<profiles_id>")
     *
     * @return int number of layouts deleted
     */
    private static function deleteReset(array $layouts, array $stored): int
    {
        $keep    = self::layoutsOf($layouts);
        $deleted = 0;
        $still   = [];
        foreach (self::imported() as $key) {
            if (isset($keep[$key])) {
                $still[] = $key;
                continue;
            }
            // "<interface>:<profiles_id>", e.g. "central:4"
            [$interface, $id] = explode(':', $key, 2) + ['', ''];
            if (in_array($interface, LayoutRepository::INTERFACES, true) && LayoutRepository::find($interface, (int) $id) !== null) {
                LayoutRepository::delete($interface, (int) $id);
                $deleted++;
            }
        }
        self::rememberImported($still, $stored);

        return $deleted;
    }

    /**
     * The layouts here the layouts of the file stand for, as keys "<interface>:<profiles_id>" => true:
     * the one for all profiles, and the profiles found by Transfer::resolve() – with several profiles
     * of the name all of them (nothing is deleted on a guess). Own menus are left out.
     *
     * @param array<mixed> $layouts the layouts of the file
     *
     * @return array<string, true>
     */
    private static function layoutsOf(array $layouts): array
    {
        $keep = [];
        foreach ($layouts as $entry) {
            $entry     = Cast::array($entry);
            $name      = Cast::string($entry['profile'] ?? '');
            $interface = Cast::string($entry['interface'] ?? '');
            if (Cast::string($entry['user'] ?? '') !== '' || !in_array($interface, LayoutRepository::INTERFACES, true)) {
                continue;
            }
            $profiles = NativeMenu::getProfiles($interface);
            $found    = $name === '' ? 0 : Transfer::resolve($profiles, Cast::int($entry['profiles_id'] ?? 0), $name);
            foreach ($found !== null ? [$found] : Transfer::candidates($profiles, $name) as $id) {
                $keep[$interface . ':' . $id] = true;
            }
        }

        return $keep;
    }

    /**
     * Whether a layout here comes from the source of the synchronisation and is therefore changed
     * there only (read-only in the editor; saving, importing, restoring and resetting it refused): on
     * an installation that fetches ("target"), a shared layout (not an own menu) the synchronisation
     * brought here ("sync_imported"). Switching the synchronisation off makes them local again.
     */
    public static function isLocked(string $interface, int $profiles_id, int $users_id = 0): bool
    {
        return $users_id === 0 && self::settings()['role'] === 'target' && in_array($interface . ':' . $profiles_id, self::imported(), true);
    }

    /**
     * Why a layout from the source cannot be changed here (with the address of the source; $html:
     * escaped, for GLPI's messages, which are shown as HTML).
     */
    public static function lockMessage(bool $html = true): string
    {
        $url = self::settings()['url'];

        return sprintf(__('This layout comes from %s and is edited there. Changes here would be overwritten by the next synchronisation; to edit it here, switch the synchronisation off (settings, tab General).', 'menumanager'), $html ? htmlspecialchars($url, ENT_QUOTES) : $url);
    }

    /**
     * The layouts the synchronisation brought here so far ("sync_imported").
     *
     * @return list<string>
     */
    private static function imported(): array
    {
        try {
            $list = json_decode(Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_imported'])['sync_imported'] ?? ''), true);
        } catch (Throwable) {
            $list = [];
        }

        return array_values(array_filter(Cast::array($list), 'is_string'));
    }

    /**
     * Stores the layouts the synchronisation brought here: $kept of before and $stored of now.
     *
     * @param list<string> $kept
     * @param list<string> $stored
     */
    private static function rememberImported(array $kept, array $stored): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_imported' => json_encode(array_values(array_unique(array_merge($kept, $stored))))]);
    }

    /**
     * @return SyncResult
     */
    private static function remember(string $status, string $message, int $imported): array
    {
        $now = date('Y-m-d H:i:s');
        // "ok" and "warning": a new file of the source was taken over (layouts imported or deleted,
        // settings) – the editor reloads after "Fetch now" then; "unchanged" and "error" changed nothing
        $changed = in_array($status, ['ok', 'warning'], true);
        $last = [
            'status'   => $status,
            'message'  => $message,
            // When it was checked last, and when it last took over changes (kept from the result
            // before when nothing changed this time; '' = never). "YYYY-MM-DD HH:MM:SS"
            'date'     => $now,
            'imported' => $imported,
            'changed'  => $changed,
            'last_change' => $changed ? $now : Cast::string(self::settings()['last']['last_change'] ?? ''),
        ];
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_last' => json_encode($last)]);

        return $last;
    }

    /**
     * When this installation fetched last, for the note at the top of the editor of a fetching
     * installation ('' if it never did): the time of the last check and – if that brought no
     * changes – of the last one that did, in the user's format of dates.
     */
    public static function lastText(): string
    {
        $last  = self::settings()['last'];
        $date  = Cast::string($last['date'] ?? '');
        $change = Cast::string($last['last_change'] ?? '');
        $format = static fn(string $value): string => Cast::string(Html::convDateTime($value));
        if ($date === '') {
            return __('Not synchronised yet.', 'menumanager');
        }
        if (Cast::string($last['status'] ?? '') === 'error') {
            return sprintf(__('Last attempt %s failed (see the settings, tab General).', 'menumanager'), $format($date));
        }
        // (results stored before "changed" existed: by their status)
        if (($last['changed'] ?? in_array($last['status'] ?? '', ['ok', 'warning'], true)) === true) {
            return sprintf(__('Last synchronisation: %s (changes taken over).', 'menumanager'), $format($date));
        }

        return $change !== ''
            ? sprintf(__('Last checked: %1$s (no changes); changes last taken over: %2$s.', 'menumanager'), $format($date), $format($change))
            : sprintf(__('Last checked: %s (no changes).', 'menumanager'), $format($date));
    }

    /** Why nothing is synchronised while the Pro functions are switched off. */
    public static function proMessage(): string
    {
        return __('The synchronisation is a Pro function and stopped: the trial has ended. Unlock the Pro functions to use it again.', 'menumanager');
    }

    /**
     * The automatic action of the synchronisation as GLPI has it (glpi_crontasks; null without one,
     * e.g. on a source that never fetched): its id and its frequency in seconds, which administrators
     * can change under Setup > Automatic actions (CRON_FREQUENCY is only the default).
     *
     * @return array{id: int, frequency: int}|null
     */
    public static function cronTask(): ?array
    {
        $task = new CronTask();
        if (!$task->getFromDBbyName(self::class, self::CRON_NAME)) {
            return null;
        }

        return ['id' => Cast::int($task->fields['id'] ?? 0), 'frequency' => Cast::int($task->fields['frequency'] ?? self::CRON_FREQUENCY)];
    }

    /**
     * The interval of the synchronisation as text for the help and the settings, e.g. "15 minutes":
     * the frequency set for the automatic action, else the default.
     */
    public static function intervalText(): string
    {
        $frequency = self::cronTask()['frequency'] ?? self::CRON_FREQUENCY;

        return Cast::string(Html::timestampToString($frequency > 0 ? $frequency : self::CRON_FREQUENCY, false));
    }

    /** The name of the automatic action as GLPI lists it (Setup > Automatic actions). */
    public const CRON_LABEL = self::CRON_NAME;

    /**
     * Description of the automatic action for GLPI.
     *
     * @return array{description: string}
     */
    public static function cronInfo(string $name): array
    {
        return ['description' => __('Fetches the layouts of the source installation', 'menumanager')];
    }

    /**
     * Automatic action: > 0 done, 0 nothing to do, < 0 failed (as GLPI expects it). Does nothing while
     * the Pro functions are switched off (the synchronisation is one, see Pro).
     */
    public static function cronSync(CronTask $task): int
    {
        if (self::settings()['role'] !== 'target' || !Pro::usable()) {
            return 0;
        }
        $result = self::pull();
        $task->log($result['message']);

        return ['unchanged' => 0, 'error' => -1][$result['status']] ?? 1;
    }
}
