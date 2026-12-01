<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-03
 */

namespace GlpiPlugin\Menumanager;

use Config;
use DBmysql;
use Profile;
use Profile_User;
use Throwable;
use User;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\strtotime;
use function Safe\unlink;

/**
 * The Pro functions: which state they are in on this installation, and what is kept while they are
 * switched off.
 *
 * The editor marks every Pro function with a badge "PRO" (see pro_badge.html.twig) – red during the
 * trial and after it, green once unlocked – and Pro buttons with a small crown; a click shows a note
 * on the state (editor.js). There is no free licence: the Pro functions can be tried for TRIAL_DAYS
 * days, after that they need a paid unlocking. The active users of the standard interface are
 * counted for licences with a number of users (see status(): "over_users").
 *
 * States, in this order:
 * - "licensed": unlocked with a licence key and the name of the licensee it is bound to (see
 *   Licence; stored as "pro_code" and "pro_name" in GLPI's configuration and both checked again each
 *   time) until its last day; for trying it out also the
 *   constant PLUGIN_MENUMANAGER_PRO_UNTIL ("YYYY-MM-DD") in GLPI's config/local_define.php,
 * - "trial": 30 days to try the Pro functions, from the day the plugin is installed or – on an
 *   installation without a stored day – first used (any page of a logged-in user, the editor, the
 *   automatic action; see ensureTrialStarted()) ("pro_trial_start", stored then – also in GLPI_PLUGIN_DOC_DIR/menumanager/.trial.json, the
 *   earlier day of both counts, see config(); not taken over by the synchronisation, kept on
 *   uninstalling and when a backup is restored),
 * - "expired": the trial is over and there is no valid licence.
 *
 * While the Pro functions are switched off ("expired", see usable()), nothing is deleted: what was
 * made with them stays and keeps working in the menu (also an own logo, the start page and the
 * numbers of results, the header and the extra menu), but its Pro settings cannot be changed – every
 * place that stores a layout takes them from the stored layout (freeze()). Only the synchronisation
 * and the counting of clicks stop; "Copy to", "Compare" and naming versions are refused, and at most
 * LayoutRepository::MAX_VERSIONS_FREE unnamed versions are kept per layout.
 *
 * @phpstan-import-type LayoutData from Layout
 */
final class Pro
{
    /** Days to try the Pro functions for free. */
    public const TRIAL_DAYS = 30;

    /** States in which the Pro functions may be used (the trial included). */
    public const USABLE = ['licensed', 'trial'];

    /**
     * The settings of the Pro state in GLPI's configuration (kept when a backup is restored, see
     * Backup, and on uninstalling): the start of the trial, the licence, and the tokens of the
     * automatic taking over of a bought licence (LicenceReturn – a purchase may be under way), the
     * state of the automatic renewal (LicenceRenewal: which key developer-labs.com did not know) and the
     * first day with more users than the licence is for (OVER_SINCE_KEY: a new installation does not
     * restart the days left).
     */
    public const CONFIG_KEYS = ['pro_trial_start', 'pro_code', 'pro_name', Licence::ENTERED_KEY, Licence::SHORT_KEY, LicenceReturn::CONFIG_KEY, LicenceRenewal::STATE_KEY, self::OVER_SINCE_KEY];

    /**
     * More users than the licence is for: the Pro functions keep working this many days (with a note and a
     * button "Extend licence"), then they are switched off until the licence is extended or the number of
     * users fits again (state "exceeded", see status()).
     */
    public const OVER_GRACE_DAYS = 10;

    /** Key in GLPI's configuration: the first day this GLPI had more users than its licence ('' = it has not). */
    public const OVER_SINCE_KEY = 'pro_over_since';

    /** Key in GLPI's configuration: the day the users were counted last for OVER_SINCE_KEY (see trackUsers()). */
    public const USERS_CHECKED_KEY = 'pro_users_checked';

    /**
     * Setting "Hide Pro hints" (tab Expert, for all users of this installation): "1" hides the badges
     * "PRO", the crowns and the hints about the Pro functions in the editor – only while they are
     * unlocked with a licence (hidesHints()); during the trial and without a licence they stay.
     */
    public const HIDE_HINTS_KEY = 'hide_pro_hints';

    /**
     * Where real bugs can be reported without a paid unlocking of the Pro functions (support
     * requests need one): the issues of the repository of the plugin on GitHub.
     */
    public const ISSUES_URL = 'https://github.com/developer-labs-lcc/glpi-menumanager/issues';

    /**
     * Limits of own sections, links and separators that are Pro functions ("limits", "period",
     * "required"; the profiles stay free).
     */
    public const LIMIT_KEYS = ['groups', 'entities', 'right', 'users', 'not_users', 'from', 'until', 'required'];

    /**
     * What an embedded website ("target" = "embed") keeps while the Pro functions are off: how it
     * opens, its address, the line above it and the options of its page.
     */
    public const EMBED_KEYS = ['target', 'url', 'bar', 'collapse', 'noheader', 'hidemenus', 'nofooter'];

    /** The settings of the background images of the menus (the Pro part of the appearance). */
    public const BG_IMAGE_KEYS = [
        'bg_image', 'bg_veil', 'bg_image_file',
        'panel_bg_image', 'panel_bg_veil', 'panel_bg_image_file',
        'user_bg_image', 'user_bg_veil', 'user_bg_image_file',
        'footer_bg_image', 'footer_bg_veil', 'footer_bg_image_file',
        'header_bg_image', 'header_bg_veil', 'header_bg_image_file',
    ];

    /**
     * The own logos of GLPI's menu and the extra menu (the "logo" Pro function): setting of the mode
     * ("custom" = own logo, the Pro part; GLPI's logo, none and "like GLPI's menu" stay free) =>
     * setting of its file.
     */
    public const LOGO_KEYS = ['logo' => 'logo_file', 'panel_logo' => 'panel_logo_file'];

    /**
     * The appearance of the header (the "header" Pro function: the header as a whole is Pro): its
     * colour, background image with its veil and file, font size and height.
     */
    public const HEADER_APPEARANCE_KEYS = ['header_bg', 'header_bg_image', 'header_bg_veil', 'header_bg_image_file', 'header_font', 'header_height'];

    /**
     * The appearance of the extra menu (the "panel" Pro function: the extra menu as a whole is Pro):
     * logo, colour, font size, its buttons, background image and the colour of its flyout menus.
     */
    public const PANEL_APPEARANCE_KEYS = [
        'panel_logo', 'panel_logo_file', 'panel_bg', 'panel_font', 'panel_find', 'panel_collapse',
        'panel_bg_image', 'panel_bg_veil', 'panel_bg_image_file', 'panel_flyout', 'panel_flyout_color',
    ];

    /**
     * The Pro functions: key => name for the badges and their note (which lists some other ones).
     *
     * @return array<string, string>
     */
    public static function features(): array
    {
        return [
            'sync'       => __('Synchronise with other installations', 'menumanager'),
            'stats'      => __('Usage statistics and hiding unused entries', 'menumanager'),
            'limits'     => __('Limits by groups, entities, rights and single users', 'menumanager'),
            'period'     => __('Entries visible for a period', 'menumanager'),
            'required'   => __('Required entries in own menus', 'menumanager'),
            'copy'       => __('Copy layouts to other profiles', 'menumanager'),
            'compare'    => __('Compare and name versions', 'menumanager'),
            'whynot'     => __('"Who sees it?": why a user does not see an entry', 'menumanager'),
            'cleanup'    => __('Clean up layouts: unused, expired and broken entries', 'menumanager'),
            'header'     => __('Own header with breadcrumbs, search and user menu', 'menumanager'),
            'panel'      => __('Extra menu with own sections', 'menumanager'),
            'versions'   => sprintf(__('Up to %d versions per layout', 'menumanager'), LayoutRepository::MAX_VERSIONS_LIMIT),
            'embed'      => __('Embedded websites with page options', 'menumanager'),
            'qr'         => __('QR codes for links', 'menumanager'),
            'appearance' => __('Background images of the menus', 'menumanager'),
            'logo'       => __('Own logos of the menus', 'menumanager'),
            'home'       => __('Start page after the login', 'menumanager'),
            'count'      => __('Number of results of saved searches in the menu', 'menumanager'),
            'own_css'    => __('Own CSS', 'menumanager'),
            'support'    => __('Support requests to Developer Labs', 'menumanager'),
        ];
    }

    /**
     * The state of this installation for the editor, see compute(); also the licensee ("licensee", '' without), the users it is for ("licensed_users", 0 = any number; "over_users":
     * this installation has more active users of the standard interface than that), GLPI's instance id ("instance": only shown as information for
     * support, a key is not bound to it), whether a key is stored ("code"), the stored name of the
     * licensee ("name"), why a stored key does
     * not apply ("code_error", e.g. it expired), whether the setting "Hide Pro hints" is on
     * ("hide_hints_set"), why it cannot apply now ("hide_hints_lock", see hintsLock(); '' = it can)
     * and whether it applies now ("hide_hints": on and not locked – the stored value stays as it is, so
     * the hints come back by themselves while the licence does not fit and go again once it does).
     * Stores the first day of the trial when it starts.
     *
     * @return array{state: string, days_left: int, until: string, users: int, features: array<string, string>, licensee: string, licensed_users: int, over_users: bool, over_until: string, over_days_left: int, instance: string, code: bool, name: string, code_error: string, issues_url: string, hide_hints_set: bool, hide_hints_lock: string, hide_hints: bool}
     */
    public static function status(?string $today = null): array
    {
        $today   = $today ?? date('Y-m-d');
        $config  = self::config();
        $licence = self::licence($config['code'], $config['name'], $today);
        $until   = $licence['until'];
        $users   = self::countUsers();
        $start   = self::startTrialIfNone($config['trial_start'], $until, $today);
        $state = self::compute($today, $start, $until, $users);
        $over_users = $state['state'] === 'licensed' && $licence['licensed_users'] > 0 && $users > $licence['licensed_users'];
        // Since when it has more users than the licence (counted just now: stored at once), and whether the
        // grace days are over – then the state is "exceeded": switched off like after the trial
        $over_since = self::trackUsers($today, true);
        $over_end   = $over_users && $over_since !== '' ? self::overEnd($over_since) : '';
        if ($over_users && self::overBlocked($over_since, $today)) {
            $state['state'] = 'exceeded';
        }
        $hints_lock = self::hintsLock($state['state'], $over_users);

        return $state + [
            'features'      => self::features(),
            // The licensee the key is bound to (as entered; '' for PLUGIN_MENUMANAGER_PRO_UNTIL)
            'licensee'      => in_array($state['state'], ['licensed', 'exceeded'], true) ? $licence['name'] : '',
            // Users the licence is for (0 = any number) and whether this installation has more
            // (shown in red in the tab Info and at the top of the editor: the licence needs an upgrade)
            'licensed_users' => in_array($state['state'], ['licensed', 'exceeded'], true) ? $licence['licensed_users'] : 0,
            'over_users'    => $over_users,
            // More users than the licence: the last day the Pro functions still work, and the days left until then
            // (0 = switched off; see OVER_GRACE_DAYS)
            'over_until'    => $over_end !== '' ? date('Y-m-d', strtotime($over_end . ' -1 day')) : '',
            'over_days_left' => $over_end !== '' ? max(0, self::daysBetween($today, $over_end)) : 0,
            'instance'      => SupportInfo::instanceUuid(),
            'code'          => $config['code'] !== '',
            // The name for the field "Licensee" in the tab Info: the one entered last (also with a
            // refused key), else the one of the stored licence
            'name'          => $config['entered'] !== '' ? $config['entered'] : $config['name'],
            'code_error'    => $config['code'] !== '' ? Licence::message($licence['error']) : '',
            'issues_url'    => self::ISSUES_URL,
            'hide_hints_set' => self::hintsHiddenSetting(),
            'hide_hints_lock' => $hints_lock,
            'hide_hints'    => $hints_lock === '' && self::hintsHiddenSetting(),
        ];
    }

    /**
     * Why "Hide Pro hints" cannot apply: '' = it can (a bought licence that is valid and is for at
     * least as many users as this GLPI has), "trial" (only the trial), "expired" (trial or licence
     * over, no valid key), "users" (the licence is for fewer users than this GLPI has).
     */
    public static function hintsLock(string $state, bool $over_users): string
    {
        return match (true) {
            $state === 'licensed' && !$over_users => '',
            $state === 'licensed', $state === 'exceeded' => 'users',
            $state === 'trial'                    => 'trial',
            default                               => 'expired',
        };
    }

    /** Whether the setting "Hide Pro hints" is on (whatever the state of the licence). */
    public static function hintsHiddenSetting(): bool
    {
        return Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::HIDE_HINTS_KEY])[self::HIDE_HINTS_KEY] ?? '') === '1';
    }

    /**
     * Stores the setting "Hide Pro hints". Switching it on needs a fitting licence (hintsLock() empty:
     * not the trial, not expired, not for fewer users than this GLPI has): false when refused, nothing
     * is changed then. Switching it off always works.
     */
    public static function setHintsHidden(bool $hidden, ?string $today = null): bool
    {
        if ($hidden && self::status($today)['hide_hints_lock'] !== '') {
            return false;
        }
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::HIDE_HINTS_KEY => $hidden ? '1' : '0']);

        return true;
    }

    /**
     * Whether the Pro functions may be used now (trial or licence). Cheap: no users are counted and
     * nothing is stored (a trial not started yet counts as starting today).
     */
    public static function usable(?string $today = null): bool
    {
        $today  = $today ?? date('Y-m-d');
        $config = self::config();
        $until  = self::licence($config['code'], $config['name'], $today)['until'];
        $state  = self::compute($today, self::startTrialIfNone($config['trial_start'], $until, $today), $until, 0)['state'];
        // A licence for fewer users than this GLPI has: switched off once the grace days are over (the users
        // are counted once a day, see trackUsers(); the first day over the licence is stored)
        if ($state === 'licensed' && self::overBlocked($config['over_since'], $today)) {
            return false;
        }

        return in_array($state, self::USABLE, true);
    }

    /**
     * Stores the first day of the trial (today) if neither GLPI's configuration nor the trial file has
     * one and no licence is valid – called on every page of a logged-in user (setup.php) and on
     * installation, so the 30 days run from the first use. Before, only opening the editor with the
     * right "Update" stored it; everything else counted a missing day as "starts today", so an
     * installation whose editor nobody opened (e.g. one that only fetches its layouts) had a trial
     * without end. Cheap when the day is stored: GLPI's cached configuration and one small file.
     */
    public static function ensureTrialStarted(?string $today = null): void
    {
        $today  = $today ?? date('Y-m-d');
        $config = self::config();
        if ($config['trial_start'] === '') {
            self::startTrialIfNone('', self::licence($config['code'], $config['name'], $today)['until'], $today);
        }
    }

    /**
     * The first day of the trial: $start if one is stored, else – without a valid licence ($until) –
     * today, stored at once in both places (configuration and trial file; see config()). With a
     * valid licence nothing is stored ('' stays: the trial starts once the licence has ended).
     */
    private static function startTrialIfNone(string $start, string $until, string $today): string
    {
        if ($start !== '' || self::isValidUntil($until, $today)) {
            return $start;
        }
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start' => $today]);
        self::writeTrialFile($today);

        return $today;
    }

    /**
     * Notes whether this GLPI has more users than its licence (a valid licence key for a number of users)
     * and returns since when ('' = it has not, or no such licence): the first such day is stored and stays
     * while it is over, a day that fits clears it. Counted at most once a day (setup.php on every page; the
     * editor with $force, as it counts the users anyway).
     */
    public static function trackUsers(?string $today = null, bool $force = false): string
    {
        $today  = $today ?? date('Y-m-d');
        $values = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::OVER_SINCE_KEY, self::USERS_CHECKED_KEY]);
        $since  = Cast::string($values[self::OVER_SINCE_KEY] ?? '');
        if (!$force && Cast::string($values[self::USERS_CHECKED_KEY] ?? '') === $today) {
            return $since;
        }
        $config  = self::config();
        $licence = self::licence($config['code'], $config['name'], $today);
        $over    = self::isValidUntil($licence['until'], $today) && $licence['licensed_users'] > 0 && self::countUsers() > $licence['licensed_users'];
        // ^\d{4}-\d{2}-\d{2}$ = a date "YYYY-MM-DD"
        $new = $over ? (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since) === 1 && $since <= $today ? $since : $today) : '';
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::OVER_SINCE_KEY => $new, self::USERS_CHECKED_KEY => $today]);

        return $new;
    }

    /** The day the Pro functions are switched off when it has had more users than the licence since $since. */
    public static function overEnd(string $since): string
    {
        return date('Y-m-d', strtotime($since . ' +' . self::OVER_GRACE_DAYS . ' days'));
    }

    /** Whether the grace days of OVER_GRACE_DAYS are over ($since: the first day over the licence, '' = none). */
    public static function overBlocked(string $since, string $today): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since) === 1 && $today >= self::overEnd($since);
    }

    /** The users are counted again on the next page (e.g. after a new licence key was stored). */
    public static function recountUsersSoon(): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::USERS_CHECKED_KEY => '']);
    }

    /**
     * The state from the dates and the number of users (no database: tested on its own).
     * days_left: days of the trial or the licence left (today counts), until: its last day.
     *
     * @return array{state: string, days_left: int, until: string, users: int}
     */
    public static function compute(string $today, string $trial_start, string $until, int $users): array
    {
        // users: active users of the standard interface (compared with the users of a licence)
        $result = ['users' => $users];
        if (self::isValidUntil($until, $today)) {
            return ['state' => 'licensed', 'days_left' => self::daysBetween($today, $until) + 1, 'until' => $until] + $result;
        }
        // ^\d{4}-\d{2}-\d{2}$ = a date "YYYY-MM-DD"; without one the trial starts today
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $trial_start) === 1 ? $trial_start : $today;
        $end   = date('Y-m-d', strtotime($start . ' +' . (self::TRIAL_DAYS - 1) . ' days'));
        if ($today <= $end) {
            return ['state' => 'trial', 'days_left' => self::daysBetween($today, $end) + 1, 'until' => $end] + $result;
        }

        return ['state' => 'expired', 'days_left' => 0, 'until' => $end] + $result;
    }

    /**
     * The layout $new with the Pro settings of $reference (the stored layout, or the one this layout
     * starts from; null = none), for storing it while the Pro functions are switched off. Nothing of
     * the free version is changed:
     *
     * - own sections, links and separators (matched by their id, wherever they are now) keep the
     *   limits of LIMIT_KEYS they have in $reference – new ones get none,
     * - an own link keeps "Show QR code" as it was (new ones: none) and, if it is an embedded website,
     *   how it opens with its address and page options (EMBED_KEYS); no other link becomes embedded
     *   (it opens in a new tab instead),
     * - every entry (own ones and the ones of GLPI) keeps "start page" ("home") and "number of
     *   results" ("count") as it was – new entries get neither,
     * - every section (own ones and the ones of GLPI) is marked for the extra menu ("panel") as in
     *   $reference – new sections are not (the extra menu as a whole is a Pro function),
     * - the header stays as it is in $reference (none if it has none), and so does its appearance
     *   (HEADER_APPEARANCE_KEYS) – the header as a whole is a Pro function; likewise the appearance of
     *   the extra menu (PANEL_APPEARANCE_KEYS),
     * - the background images of the appearance stay as they are in $reference (else in
     *   $inherited_appearance, the appearance the layout showed without an own one), the own CSS as in
     *   $reference; an own logo (LOGO_KEYS) stays as it is, and no menu gets a new one (the other
     *   choices of the logo stay free); an own appearance with background images, an own logo, own
     *   CSS, or an own look of the header or the extra menu that is in use stays even if it was
     *   switched off (part by part: each part of the appearance has its own switch, see
     *   freezeAppearance()).
     *
     * Works on cleaned layouts (Layout::sanitize()); the result is cleaned again when it is stored.
     *
     * @param array<string, mixed>|null $reference
     * @param LayoutData                $new
     * @param array<string, mixed>|null $inherited_appearance
     *
     * @return LayoutData
     */
    public static function freeze(?array $reference, array $new, ?array $inherited_appearance = null): array
    {
        $reference = $reference ?? [];
        [$old_sectors, $old_entries] = self::nodesOf($reference);
        $sectors = [];
        foreach ($new['sectors'] as $sector) {
            $id = $sector['id'];
            if ($sector['custom']) {
                $sector = self::keepLimits($sector, $old_sectors[$id] ?? []);
            }
            // Marked for the extra menu as it was (also sections of GLPI): new sections are not
            unset($sector['panel']);
            if ((($old_sectors[$id] ?? [])['panel'] ?? false) === true) {
                $sector['panel'] = true;
            }
            $sector['entries'] = self::freezeEntries(array_map(Cast::array(...), Cast::array($sector['entries'] ?? null)), $old_entries);
            $sectors[] = $sector;
        }
        $result = ['sectors' => $sectors] + $new;
        if (isset($new['usermenu'])) {
            $result['usermenu'] = self::freezeEntries($new['usermenu'], $old_entries);
        }
        if (isset($new['footer'])) {
            $result['footer']['entries'] = self::freezeEntries($new['footer']['entries'], $old_entries);
        }
        // The header as it was (an own header is a Pro function as a whole)
        $old_header = $reference['header'] ?? null;
        if (is_array($old_header)) {
            $result['header'] = $old_header;
        } else {
            unset($result['header']);
        }
        // The look of the header and the extra menu only counts where they are shown: a stored header,
        // sections marked for the extra menu
        $used_parts = [];
        if (is_array($old_header)) {
            $used_parts = self::HEADER_APPEARANCE_KEYS;
        }
        if (array_filter($old_sectors, static fn(array $sector): bool => ($sector['panel'] ?? false) === true) !== []) {
            $used_parts = [...$used_parts, ...self::PANEL_APPEARANCE_KEYS];
        }
        $result = self::freezeAppearance($result, Cast::array($reference['appearance'] ?? null), isset($reference['appearance']), $inherited_appearance, $used_parts);

        /** @var LayoutData $result (made of the parts of two cleaned layouts) */
        return $result;
    }

    /**
     * Entries ($new) with the Pro settings of the entries of the same id in $old (id => entry;
     * see freeze()): own ones with all of them, the ones of GLPI with "start page" and "number of
     * results". Also for lists of entries outside of layouts, e.g. the favorites.
     *
     * @template T of array<mixed>
     *
     * @param array<T>                   $new
     * @param array<string, array<mixed>> $old
     *
     * @return array<T>
     */
    public static function freezeEntries(array $new, array $old): array
    {
        foreach ($new as $e => $entry) {
            $before = $old[Cast::string($entry['id'] ?? '')] ?? null;
            // Start page and number of results (also entries of GLPI) as they were: new ones get neither
            unset($entry['home']);
            if (($before['home'] ?? false) === true) {
                $entry['home'] = true;
            }
            if (array_key_exists('count', $entry)) {
                $entry['count'] = ($before['count'] ?? false) === true;
            }
            if (($entry['custom'] ?? false) === true) {
                $entry = self::keepLimits($entry, $before ?? []);
            }
            if (($entry['custom'] ?? false) === true && ($entry['kind'] ?? 'link') === 'link') {
                // "Show QR code" as it was
                unset($entry['qr']);
                if (($before['qr'] ?? false) === true) {
                    $entry['qr'] = true;
                }
                if (($before['target'] ?? '') === 'embed') {
                    // An embedded website stays one, with its address and options: not a text either
                    foreach (self::EMBED_KEYS as $key) {
                        if (array_key_exists($key, $before)) {
                            $entry[$key] = $before[$key];
                        } else {
                            // (keys only stored when set, e.g. "nofooter": not set before)
                            unset($entry[$key]);
                        }
                    }
                    unset($entry['text'], $entry['html'], $entry['notitle']);
                } elseif (($entry['target'] ?? '') === 'embed') {
                    // Newly embedded: opens in a new tab instead (embedding needs Pro)
                    $entry['target'] = 'blank';
                }
            }
            /** @var T $entry (the same entry with values of the same entry before) */
            $new[$e] = $entry;
        }

        return $new;
    }

    /**
     * A node ($node: section or entry) with the limits of LIMIT_KEYS of $before (none if it has none).
     *
     * @param array<mixed> $node
     * @param array<mixed> $before
     *
     * @return array<mixed>
     */
    private static function keepLimits(array $node, array $before): array
    {
        foreach (self::LIMIT_KEYS as $key) {
            unset($node[$key]);
            if (array_key_exists($key, $before)) {
                $node[$key] = $before[$key];
            }
        }

        return $node;
    }

    /**
     * The own sections and the entries (of the sections, the user menu, the footer and the header) of
     * an unchecked layout by their ids.
     *
     * @param array<string, mixed> $layout
     *
     * @return array{0: array<string, array<mixed>>, 1: array<string, array<mixed>>}
     */
    private static function nodesOf(array $layout): array
    {
        $sectors = [];
        $entries = [];
        $lists   = [Cast::array($layout['usermenu'] ?? null), Cast::array(Cast::array($layout['footer'] ?? null)['entries'] ?? null),
            Cast::array(Cast::array($layout['header'] ?? null)['entries'] ?? null)];
        foreach (Cast::array($layout['sectors'] ?? null) as $sector) {
            $sector = Cast::array($sector);
            if (is_string($sector['id'] ?? null)) {
                $sectors[$sector['id']] = $sector;
            }
            $lists[] = Cast::array($sector['entries'] ?? null);
        }
        foreach ($lists as $list) {
            foreach ($list as $entry) {
                $entry = Cast::array($entry);
                if (is_string($entry['id'] ?? null)) {
                    $entries[$entry['id']] = $entry;
                }
            }
        }

        return [$sectors, $entries];
    }

    /**
     * The appearance of $new with the background images, the own logos, the own CSS and the look of
     * the header and the extra menu kept (see freeze()). $old: the own appearance of the reference
     * ($has_old: it has one); $used_parts: the settings of the header and the extra menu the reference
     * shows (see freeze()). Part by part (Appearance::PARTS, each with its own switch): a part with
     * background images, an own logo, own CSS or – header and extra menu – an own look in use stays
     * own when it is switched off (with the settings of the reference); a part that is own takes the
     * Pro settings from the reference if it was own there, else from $inherited (what it showed).
     *
     * @param array<string, mixed>      $new
     * @param array<mixed>              $old
     * @param array<string, mixed>|null $inherited
     * @param list<string>              $used_parts
     *
     * @return array<string, mixed>
     */
    private static function freezeAppearance(array $new, array $old, bool $has_old, ?array $inherited, array $used_parts = []): array
    {
        // (no appearance: every part inherited)
        $old_clean  = Appearance::sanitize($has_old ? $old : ['inherit' => Appearance::PARTS]);
        $appearance = Appearance::sanitize($new['appearance'] ?? ['inherit' => Appearance::PARTS]);
        $inherited  = Appearance::sanitize($inherited ?? []);
        $requested  = $appearance['inherit'];
        // (the checks below read the settings as sent and as stored, unchecked: an own logo whose
        // file is missing here still counts as an own logo, as before cleaning)
        $raw_new    = Cast::array($new['appearance'] ?? null);
        $inherit    = [];
        foreach (Appearance::PARTS as $part) {
            $was_own = !in_array($part, $old_clean['inherit'], true);
            // The settings of this part in the reference (only those keys; cleaned and as stored)
            $in_part  = static fn(int|string $key): bool => $key !== 'inherit' && Appearance::partOf((string) $key) === $part;
            $old_part = array_filter($old_clean, $in_part, ARRAY_FILTER_USE_KEY);
            $old_raw  = $has_old ? array_filter($old, $in_part, ARRAY_FILTER_USE_KEY) : [];
            $keeps = $was_own && (self::hasBgImage($old_raw) || self::hasOwnLogo($old_raw) || ($part === 'css' && $old_clean['css'] !== [])
                || self::hasOwnParts($old_part, array_values(array_intersect($used_parts, array_keys($old_part)))));
            if (in_array($part, $requested, true) && !$keeps) {
                // Switched off (or never own): inherited, its stored values do not count
                $inherit[] = $part;
                continue;
            }
            if (in_array($part, $requested, true)) {
                // Switched off but it has Pro settings: it stays as it was
                foreach ($old_part as $key => $value) {
                    $appearance[$key] = $value;
                }
                continue;
            }
            // Own: the Pro settings of the reference if this part was own there, else the inherited
            // ones (what the menus showed until now); the own CSS only of the reference
            $base = $was_own ? $old_clean : $inherited;
            // (the header and the extra menu as a whole: also their colours, fonts, heights and buttons)
            foreach ([...self::BG_IMAGE_KEYS, ...self::HEADER_APPEARANCE_KEYS, ...self::PANEL_APPEARANCE_KEYS] as $key) {
                if (Appearance::partOf($key) === $part) {
                    $appearance[$key] = $base[$key];
                }
            }
            // An own logo stays, no new one: where the base or the request has an own logo, the logo
            // of the base applies (GLPI's logo, none or "like GLPI's menu" may be chosen freely)
            foreach (self::LOGO_KEYS as $mode => $file) {
                if (Appearance::partOf($mode) === $part && ($base[$mode] === 'custom' || ($raw_new[$mode] ?? '') === 'custom')) {
                    $appearance[$mode] = $base[$mode];
                    $appearance[$file] = $base[$file];
                }
            }
            if ($part === 'css') {
                $appearance['css'] = $was_own ? $old_clean['css'] : [];
            }
        }
        $appearance['inherit'] = $inherit;
        if (count($inherit) === count(Appearance::PARTS)) {
            unset($new['appearance']);
        } else {
            $new['appearance'] = Appearance::sanitize($appearance);
        }

        return $new;
    }

    /**
     * Whether unchecked settings of an appearance differ from GLPI's own ones in any of $keys (the
     * look of the header or the extra menu; compared after cleaning, so missing keys count as unset).
     *
     * @param array<mixed> $settings
     * @param list<string> $keys
     */
    private static function hasOwnParts(array $settings, array $keys): bool
    {
        if ($keys === []) {
            return false;
        }
        $clean    = Appearance::sanitize($settings);
        $defaults = Appearance::defaults();
        foreach ($keys as $key) {
            if ($clean[$key] !== $defaults[$key]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether unchecked settings of an appearance have an own logo in GLPI's menu or the extra menu.
     *
     * @param array<mixed> $settings
     */
    private static function hasOwnLogo(array $settings): bool
    {
        foreach (array_keys(self::LOGO_KEYS) as $mode) {
            if (($settings[$mode] ?? '') === 'custom') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether unchecked settings of an appearance show a background image in any menu.
     *
     * @param array<mixed> $settings
     */
    private static function hasBgImage(array $settings): bool
    {
        if (Cast::bool($settings['bg_image'] ?? false)) {
            return true;
        }
        foreach (['panel', 'user', 'footer', 'header'] as $menu) {
            // "none" is no image; the default of the extra menu ("glpi", the image of GLPI's menu)
            // shows one only if GLPI's menu has one, which is checked above
            if (!in_array($settings[$menu . '_bg_image'] ?? 'none', ['none', 'glpi'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The settings of the Pro state in GLPI's configuration.
     *
     * @return array{trial_start: string, code: string, name: string, entered: string, over_since: string}
     */
    private static function config(): array
    {
        $config = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, self::CONFIG_KEYS);
        $stored = Cast::string($config['pro_trial_start'] ?? '');
        // The first day of the trial is kept in two places: GLPI's configuration and a small file in
        // GLPI's folder of the plugin's data (trialFile()). The earlier day counts, and a place where
        // it is missing or later gets it again – so deleting one of them does not start a new trial
        $file  = self::readTrialFile();
        $start = self::earlierDay($stored, $file);
        if ($start !== '' && $stored !== $start) {
            Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start' => $start]);
        }
        if ($start !== '' && $file !== $start) {
            self::writeTrialFile($start);
        }

        return ['trial_start' => $start, 'code' => Cast::string($config['pro_code'] ?? ''), 'name' => Cast::string($config['pro_name'] ?? ''), 'entered' => Cast::string($config[Licence::ENTERED_KEY] ?? ''),
            'over_since' => Cast::string($config[self::OVER_SINCE_KEY] ?? '')];
    }

    /**
     * Sets the first day of the trial in both places (GLPI's configuration and trialFile()) exactly to
     * $start, also to a later day – for the tests, which switch between the trial and its end.
     */
    public static function setTrialStart(string $start): void
    {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start' => $start]);
        self::writeTrialFile($start);
    }

    /**
     * The earlier of two days "YYYY-MM-DD" ('' or anything else that is not such a day is left out;
     * '' if neither is one). Dates of this form compare as text.
     */
    public static function earlierDay(string $a, string $b): string
    {
        // ^\d{4}-\d{2}-\d{2}$ = a date "YYYY-MM-DD"
        $days = array_filter([$a, $b], static fn(string $day): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) === 1);

        return $days === [] ? '' : min($days);
    }

    /**
     * The file with the first day of the trial: GLPI_PLUGIN_DOC_DIR/menumanager/.trial.json, a hidden
     * file ("." in front; '' without GLPI). $old: its name before ("trial.json", read once and removed).
     */
    private static function trialFile(bool $old = false): string
    {
        return defined('GLPI_PLUGIN_DOC_DIR') ? GLPI_PLUGIN_DOC_DIR . '/menumanager/' . ($old ? 'trial.json' : '.trial.json') : '';
    }

    /**
     * The first day of the trial in trialFile() ('' if there is none or it cannot be read). A file of
     * the old name is taken into account too (the earlier day) and removed – writeTrialFile() then
     * writes the hidden one.
     */
    private static function readTrialFile(): string
    {
        $day = self::readTrialDay(self::trialFile());
        $old = self::trialFile(true);
        if ($old !== '' && is_file($old)) {
            $day = self::earlierDay($day, self::readTrialDay($old));
            if ($day !== '') {
                self::writeTrialFile($day);
            }
            try {
                unlink($old);
            } catch (Throwable) {
                // (cannot be removed: read again next time, which does no harm)
            }
        }

        return $day;
    }

    /** The day "start" in a trial file ('' if it does not exist or cannot be read). */
    private static function readTrialDay(string $path): string
    {
        if ($path === '' || !is_file($path)) {
            return '';
        }
        try {
            $data = json_decode(file_get_contents($path), true);
        } catch (Throwable) {
            return '';
        }

        return Cast::string(Cast::array($data)['start'] ?? '');
    }

    /** Writes the first day of the trial to trialFile() (quietly nothing where the folder cannot be written). */
    private static function writeTrialFile(string $start): void
    {
        $path = self::trialFile();
        if ($path === '') {
            return;
        }
        try {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }
            file_put_contents($path, json_encode(['start' => $start]), LOCK_EX);
        } catch (Throwable) {
            // (a folder without write access: the day stays in GLPI's configuration only)
        }
    }

    /**
     * The licence of this installation: the key checked with the name of the licensee (until '' =
     * none valid today, "error" why) or, for trying it out, PLUGIN_MENUMANAGER_PRO_UNTIL.
     *
     * "licensed_users": the users the licence is for (0 = any number); "name": the licensee.
     *
     * @return array{until: string, licensed_users: int, name: string, error: string}
     */
    private static function licence(string $code, string $name, string $today): array
    {
        if (defined('PLUGIN_MENUMANAGER_PRO_UNTIL')) {
            return ['until' => Cast::string(constant('PLUGIN_MENUMANAGER_PRO_UNTIL')), 'licensed_users' => 0, 'name' => '', 'error' => ''];
        }
        if ($code === '') {
            return ['until' => '', 'licensed_users' => 0, 'name' => '', 'error' => ''];
        }
        $checked = Licence::verify($code, $name, $today);

        return ['until' => $checked['error'] === '' ? $checked['until'] : '', 'licensed_users' => $checked['users'], 'name' => $checked['name'], 'error' => $checked['error']];
    }

    /** Whether $until is a date "YYYY-MM-DD" not before $today (dates of this form compare as text). */
    private static function isValidUntil(string $until, string $today): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) === 1 && $until >= $today;
    }

    /** Whole days from $from to $to (both "YYYY-MM-DD"; negative if $to is before $from). */
    private static function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' 12:00') - strtotime($from . ' 12:00')) / 86400);
    }

    /** The number of countUsers(), counted once per request (null: not yet). */
    private static ?int $userCount = null;

    /**
     * Active users (not deleted) with at least one profile of the standard interface – the people
     * who work with GLPI (technicians, administrators), not the ones who only open tickets. Counted
     * once per request (the state, the tab Info and every "See all Pro functions" link need it).
     */
    public static function countUsers(): int
    {
        return self::$userCount ??= self::queryUsers();
    }

    /** Counts the users again on the next countUsers() (after users were added or removed). */
    public static function forgetUserCount(): void
    {
        self::$userCount = null;
    }

    /** The query of countUsers(). */
    private static function queryUsers(): int
    {
        global $DB;
        /** @var DBmysql $DB */
        $row = $DB->request([
            // (each user once, also with several profiles of the standard interface)
            'SELECT'     => ['COUNT DISTINCT' => User::getTable() . '.id AS cpt'],
            'FROM'       => User::getTable(),
            'INNER JOIN' => [
                Profile_User::getTable() => ['ON' => [Profile_User::getTable() => 'users_id', User::getTable() => 'id']],
                Profile::getTable()      => ['ON' => [Profile::getTable() => 'id', Profile_User::getTable() => 'profiles_id']],
            ],
            'WHERE'      => [User::getTable() . '.is_active' => 1, User::getTable() . '.is_deleted' => 0, Profile::getTable() . '.interface' => 'central'],
        ])->current();

        return Cast::int(Cast::array($row)['cpt'] ?? 0);
    }
}
