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

use function Safe\preg_match;

/**
 * Licence key of the Pro functions (see Pro) inside GLPI: storing the key and the name of the licensee
 * entered in the settings ("pro_code" in GLPI's configuration in its normal form, "pro_name" as
 * entered, only cleaned of extra spaces; both checked again whenever the state is needed, so a changed
 * value in the database does not unlock) and the messages for the user. The name entered last is also
 * kept on its own ("pro_name_entered", rememberName()), whether the key was accepted or not, to fill
 * in the field "Licensee" again. Checking keys is LicenceKey
 * (plain PHP without GLPI); this class passes those calls on, so the rest of the plugin only knows
 * Licence. Keys are made only by Developer Labs (on its website, after an order): the plugin has no
 * way to make them. A key is bound to the name of the licensee, not to an installation: it keeps
 * working after GLPI was installed anew.
 */
final class Licence
{
    /** The form of a key (see LicenceKey). */
    public const ALPHABET   = LicenceKey::ALPHABET;
    public const LENGTH     = LicenceKey::LENGTH;
    public const BLOCK      = LicenceKey::BLOCK;
    public const VERSION    = LicenceKey::VERSION;
    public const EPOCH      = LicenceKey::EPOCH;
    public const MAX_DAYS   = LicenceKey::MAX_DAYS;
    public const MAX_USERS  = LicenceKey::MAX_USERS;
    public const MAX_INPUT  = LicenceKey::MAX_INPUT;
    public const MAX_NAME   = LicenceKey::MAX_NAME;
    public const ERRORS     = LicenceKey::ERRORS;

    /**
     * Checks a key with the name of the licensee (see LicenceKey::verify()). Never throws.
     *
     * (Only these fields are used: the serial number of former key formats is not shown or sent anywhere.)
     *
     * @return array{error: string, until: string, users: int, key: string, name: string}
     */
    public static function verify(string $code, string $name, string $today): array
    {
        return LicenceKey::verify($code, $name, $today);
    }

    /** The key without anything but letters and digits, in capitals (see LicenceKey::normalize()). */
    public static function normalize(string $code): string
    {
        return LicenceKey::normalize($code);
    }

    /** The message for an error of verify(), for the user. */
    public static function message(string $error): string
    {
        return match ($error) {
            ''         => '',
            'chars'    => __('The licence key contains a character that keys never have: they consist of the digits 2 to 9 and the letters A to Z without I and O. Please check the key.', 'menumanager'),
            'checksum' => __('This licence key is not valid. Please check it for typing errors or copy it again completely.', 'menumanager'),
            'version'  => __('This licence key has a format this version of the Menu Manager does not know. Please update the plugin or ask Developer Labs for a current key.', 'menumanager'),
            'name'     => sprintf(__('Please enter the licensee exactly as in your licence (at most %d characters).', 'menumanager'), self::MAX_NAME),
            'licensee' => __('The licensee does not match this licence key. Please enter the name exactly as in your licence – upper and lower case and extra spaces do not matter.', 'menumanager'),
            'expired'  => __('This licence key has expired. Please renew the unlocking to get a new key.', 'menumanager'),
            default    => __('This is not a licence key: the short key looks like K7Q2M-9XH4T-PB3WD-6NZRA, the offline key has 125 letters and digits in 25 blocks of five. Please copy it again completely.', 'menumanager'),
        };
    }

    /** The key stored in the settings ('' = none). */
    public static function stored(): string
    {
        return Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code'])['pro_code'] ?? '');
    }

    /** The name of the licensee stored in the settings ('' = none). */
    public static function storedName(): string
    {
        return Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_name'])['pro_name'] ?? '');
    }

    /** Key in GLPI's configuration of the name last entered for a licence (see rememberName()). */
    public const ENTERED_KEY = 'pro_name_entered';

    /**
     * Key in GLPI's configuration: the short licence key of the stored licence (20 characters in 4 blocks, see
     * isShort()), which the customer enters and the tab Licence shows. It stays the same for a licence with all its
     * renewals and extensions and holds nothing itself: with it the plugin fetches the signed key once from
     * developer-labs.com (LicenceRenewal::activate()); only the signed key ("pro_code") is checked, offline.
     */
    public const SHORT_KEY = 'pro_short';

    /**
     * Whether $code is a short licence key: after normalize() exactly 20 characters of ALPHABET (100 random bits),
     * e.g. "K7Q2M-9XH4T-PB3WD-6NZRA" (case, spaces and "-" do not matter, as for the signed key; the signed key has
     * 125 characters, so the two cannot be mixed up). Keys with the former prefix "MM-" are no longer accepted
     * (they existed only in the test phase).
     */
    public static function isShort(string $code): bool
    {
        // ^[2-9A-HJ-NP-Z]{20}$ = exactly 20 characters of the alphabet (2–9, A–Z without I and O), nothing else
        return strlen($code) <= self::MAX_INPUT && preg_match('/^[2-9A-HJ-NP-Z]{20}$/D', self::normalize($code)) === 1;
    }

    /** A short licence key in its normal form "XXXXX-XXXXX-XXXXX-XXXXX" ('' if $code is none, see isShort()). */
    public static function formatShort(string $code): string
    {
        return self::isShort($code) ? implode('-', str_split(self::normalize($code), self::BLOCK)) : '';
    }

    /** The short licence key of the stored licence ('' = none: an old licence, or not fetched yet). */
    public static function storedShort(): string
    {
        return self::formatShort(Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::SHORT_KEY])[self::SHORT_KEY] ?? ''));
    }

    /** Stores the short licence key of the stored licence (nothing for a $short that is none). */
    public static function storeShort(string $short): void
    {
        if (self::isShort($short)) {
            Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::SHORT_KEY => self::formatShort($short)]);
        }
    }

    /** The key for others (the links "Extend licence" / "Renew licence", support requests): the short one if known. */
    public static function shownKey(): string
    {
        return self::storedShort() !== '' ? self::storedShort() : self::stored();
    }

    /**
     * Remembers the name of the licensee entered with "Unlock" or brought back after buying – also
     * when the key is refused, so it never has to be typed again (cleaned like a stored name; a name
     * that cannot be one, e.g. too long, is not kept). Separate from "pro_name": the licensee of an
     * active licence is not changed by a refused attempt.
     */
    public static function rememberName(string $name): void
    {
        $clean = LicenceKey::cleanName($name);
        if ($clean !== '' && mb_strlen($clean, 'UTF-8') <= self::MAX_NAME) {
            Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::ENTERED_KEY => $clean]);
        }
    }

    /**
     * The name to show in the field "Licensee" (tab Info, page after buying): the one entered last,
     * else the one of the stored licence ('' = none).
     */
    public static function enteredName(): string
    {
        $values = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::ENTERED_KEY, 'pro_name']);

        return Cast::string($values[self::ENTERED_KEY] ?? '') ?: Cast::string($values['pro_name'] ?? '');
    }

    /**
     * Stores a key with the name of the licensee after checking both ('' = stored: the key in its
     * normal form, the name as entered without extra spaces; else the reason for the user). $short: the short
     * licence key of this licence, if known (stored with it); without one the short key stored so far stays only
     * for the same licensee (a renewal or extension keeps it), another licensee drops it.
     */
    public static function store(string $code, string $name, ?string $today = null, string $short = ''): string
    {
        $result = self::verify($code, $name, $today ?? date('Y-m-d'));
        if ($result['error'] !== '') {
            return self::message($result['error']);
        }
        $same = LicenceKey::normalizeName($result['name']) === LicenceKey::normalizeName(self::storedName());
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => $result['key'], 'pro_name' => $result['name'], self::ENTERED_KEY => $result['name'],
            self::SHORT_KEY => self::isShort($short) ? self::formatShort($short) : ($same ? self::storedShort() : '')]);
        // The automatic action fetching its renewed key later (also for installations from before it
        // existed; nothing happens if it exists already)
        LicenceRenewal::registerCron();
        // The users are counted again on the next page: a key for more users ends the grace days at once
        Pro::recountUsersSoon();

        return '';
    }

    /**
     * Removes the stored key and name: the Pro functions are in the state of the trial again (usually
     * over). The name entered (rememberName()) stays, so the field "Licensee" keeps it for a new key.
     */
    public static function remove(): void
    {
        $name = self::storedName();
        if ($name !== '' && Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [self::ENTERED_KEY])[self::ENTERED_KEY] ?? '') === '') {
            self::rememberName($name);
        }
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code', 'pro_name', self::SHORT_KEY]);
    }
}
