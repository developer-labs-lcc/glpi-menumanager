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

/**
 * Licence keys of the Pro functions: checking them – plain PHP (8.1+, with mbstring and sodium), WITHOUT
 * anything of GLPI or other libraries. Keys are made ONLY on the website of Developer Labs after an
 * order (its inc/licence-key.php has the same format plus the part that makes keys, with the secret
 * signing key); the plugin only has the PUBLIC key (PUBLIC_KEY), which can check signatures but not
 * make them. Licence (the part inside GLPI: storing key and name, messages for the user) uses this class.
 *
 * A key is bound to the name of the licensee ("name + key", as with many programs): both are entered
 * in the settings, and only the right pair is valid. Case, spaces at the ends and several spaces in a
 * row do not matter in the name (see normalizeName()).
 *
 * A key has 125 characters in 25 blocks of five, joined by "-", e.g. "K7Q2M-9XH4T-…". The characters
 * come from ALPHABET – 32 characters that cannot be mistaken for each other (the digits 2–9 and the
 * letters A–Z without I and O), so each one holds 5 bits (the highest bit first) and a key 625 bits
 * (format 6):
 *
 *     bits   0–  3  version of the format (VERSION = 6)
 *     bits   4– 19  last valid day as days since EPOCH (2026-01-01 … about 2205)
 *     bits  20– 26  reserve (RESERVE_BITS): always 0 in the keys made now, kept for a later use (e.g. a
 *                   mark of a reseller); not checked, only returned ("reserve") – it is signed, so it
 *                   cannot be changed
 *     bits  27– 38  users the licence is for (active users of the standard interface; 1 … 4095,
 *                   0 = any number)
 *     bits  39– 70  serial: 32 random bits, so two keys of the same licence differ and a key cannot be
 *                   worked out from licensee, day and users; it has no meaning ("serial" of verify())
 *     bits  71– 94  check of the name: the first 24 bits of SHA-256("name:" + bits 0–70 + ":" +
 *                   normalized name) – no secret, it only tells a wrong licensee from a mistyped key
 *     bits  95–606  signature: Ed25519 (64 bytes) of SIGN_CONTEXT + bits 0–94 + ":" + normalized name,
 *                   made by Developer Labs with its secret signing key, checked with PUBLIC_KEY
 *     bits 607–624  check against typing errors: the first 18 bits of SHA-256("key:" + bits 0–606)
 *
 * "Bits" in the texts above are the bits written as a text of "0" and "1"; hashes are turned into
 * bits the same way (byte by byte, the highest bit first) and cut after the bits needed.
 *
 * Security: only who has the secret signing key (Developer Labs) can make a valid key; the public key
 * in this (public) code cannot. The signature also covers the licensee, so a key works only with its
 * name. Keys of the earlier formats (25 characters, checksums with a secret that was part of the
 * plugin) are no longer valid: they are refused as "format". "version" is a key of 125 characters
 * with another version number (a later format). The two checks without a secret tell a mistyped key
 * ("checksum") from a wrong name ("licensee"); a key whose signature does not fit is "checksum" too.
 *
 * Input is tolerant: in the key case does not matter, and everything that is not a letter or a digit
 * (spaces, line breaks, missing or extra "-") is left out. The characters 0, 1, I and O are never
 * part of a key and are not mapped to others (it is not clear which one was meant): such a key is
 * refused with its own reason ("chars"). The name is not brought into the Unicode form NFC (the class
 * Normalizer of the extension intl is missing in some PHP installations, and website and plugin must
 * do exactly the same); names typed on a keyboard are NFC anyway.
 */
final class LicenceKey
{
    /** The 32 characters of a key, in the order of their values 0–31 (no 0, 1, I or O). */
    public const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** Characters of a key (without the "-") and characters per block. */
    public const LENGTH = 125;
    public const BLOCK  = 5;

    /** Version of the format (the first 4 bits; 6: signed with Ed25519). */
    public const VERSION = 6;

    /** Day 0 of the last valid day of a key. */
    public const EPOCH = '2026-01-01';

    /** Largest day after EPOCH (16 bits), most users (12 bits). */
    public const MAX_DAYS  = 65535;
    public const MAX_USERS = 4095;

    /** Longest input of a key accepted (bytes): a key with spaces, "-" or line breaks, nothing more. */
    public const MAX_INPUT = 400;

    /** Longest name of the licensee (characters, after normalizeName()) and longest input of it (bytes). */
    public const MAX_NAME       = 100;
    public const MAX_NAME_INPUT = 1000;

    /** Reasons of verify() for a key that is not valid today. */
    public const ERRORS = ['format', 'chars', 'checksum', 'version', 'name', 'licensee', 'expired'];

    /**
     * Public key of the signatures (Ed25519, 32 bytes, base64) – the same as on the website. Only checks
     * keys; the secret part that makes them exists only at Developer Labs.
     */
    public const PUBLIC_KEY = '8kI62F5RxPG//NjoCGzBZQ/Rg77yPvIYxYEWrfwSEKQ=';

    /** What is signed starts with this text (so a signature of a key can never be taken for one of anything else). */
    public const SIGN_CONTEXT = 'menumanager-licence-6:';

    /** Bits of the parts of a key (together LENGTH × 5 = 625). */
    private const VERSION_BITS    = 4;
    private const DAYS_BITS       = 16;
    private const RESERVE_BITS    = 7;
    private const USERS_BITS      = 12;
    private const SERIAL_BITS     = 32;
    private const NAME_CHECK_BITS = 24;
    private const SIGNATURE_BITS  = 512;
    private const TYPO_CHECK_BITS = 18;

    /**
     * Checks a key with the name of the licensee $name on the day $today (YYYY-MM-DD). "error": '' if
     * it is valid that day, else why not (one of ERRORS); "until" (last valid day, YYYY-MM-DD),
     * "serial" (the random serial of the key, without meaning), "reserve" (the reserve field, 0 in all
     * keys made so far; not checked, see the description of the class), "users" (0 = any number),
     * "key" (the key in its normal form) and "name" (the name as entered, see cleanName()) are set only
     * when key and name fit ('' and 0 otherwise). Never throws.
     *
     * The order of the checks is the one of the website: form, characters, version, check against
     * typing errors, name, check of the name, signature, last day.
     *
     * @return array{error: string, until: string, serial: int, reserve: int, users: int, key: string, name: string}
     */
    public static function verify(string $code, string $name, string $today): array
    {
        $none  = ['until' => '', 'serial' => 0, 'reserve' => 0, 'users' => 0, 'key' => '', 'name' => ''];
        $clean = self::normalize($code);
        if (strlen($code) > self::MAX_INPUT || strlen($clean) !== self::LENGTH) {
            return ['error' => 'format'] + $none;
        }
        // The characters a key never has (0 and O, 1 and I look alike)
        if (strpbrk($clean, '01IO') !== false) {
            return ['error' => 'chars'] + $none;
        }
        $bits         = self::toBits($clean);
        $payload_bits = self::VERSION_BITS + self::DAYS_BITS + self::RESERVE_BITS + self::USERS_BITS + self::SERIAL_BITS;
        // (bits covered by the signature: the payload and the check of the name)
        $signed_bits  = $payload_bits + self::NAME_CHECK_BITS;
        $checked_bits = $signed_bits + self::SIGNATURE_BITS;
        $payload      = substr($bits, 0, $payload_bits);
        // Another format (a later one; this version knows only its own)
        if (self::field($payload, 0, self::VERSION_BITS) !== self::VERSION) {
            return ['error' => 'version'] + $none;
        }
        // The check against typing errors at the end, before the name: a mistyped key is no wrong licensee
        // (hash_equals: compares in constant time)
        if (!hash_equals(self::typoCheck(substr($bits, 0, $checked_bits)), substr($bits, $checked_bits))) {
            return ['error' => 'checksum'] + $none;
        }
        if (!self::nameOk($name)) {
            return ['error' => 'name'] + $none;
        }
        $normal = self::normalizeName($name);
        if (!hash_equals(self::nameCheck($payload, $normal), substr($bits, $payload_bits, self::NAME_CHECK_BITS))) {
            return ['error' => 'licensee'] + $none;
        }
        // The signature of Developer Labs (only it can make one): a key that passes the checks above
        // but was not made by Developer Labs fails here
        if (!self::signatureOk(self::bitsToBytes(substr($bits, $signed_bits, self::SIGNATURE_BITS)), self::SIGN_CONTEXT . substr($bits, 0, $signed_bits) . ':' . $normal)) {
            return ['error' => 'checksum'] + $none;
        }
        $days_at    = self::VERSION_BITS;
        $reserve_at = $days_at + self::DAYS_BITS;
        $users_at   = $reserve_at + self::RESERVE_BITS;
        $serial_at  = $users_at + self::USERS_BITS;
        $values     = [
            'until'   => self::dayToDate(self::field($payload, $days_at, self::DAYS_BITS)),
            'serial'  => self::field($payload, $serial_at, self::SERIAL_BITS),
            // (only returned: any value is accepted, see the description of the class)
            'reserve' => self::field($payload, $reserve_at, self::RESERVE_BITS),
            'users'   => self::field($payload, $users_at, self::USERS_BITS),
            'key'     => self::format($clean),
            'name'    => self::cleanName($name),
        ];

        // Dates of the form YYYY-MM-DD compare as text
        return ['error' => $values['until'] < $today ? 'expired' : ''] + $values;
    }

    /**
     * The name of the licensee as it is shown and stored: invisible format characters removed (e.g. a
     * zero-width space or a soft hyphen copied along), every run of spaces, line breaks, tabs and other
     * separators made one space, without spaces at both ends; '' for text that is not valid UTF-8 or
     * longer than MAX_NAME_INPUT bytes.
     */
    public static function cleanName(string $name): string
    {
        if (strlen($name) > self::MAX_NAME_INPUT || !mb_check_encoding($name, 'UTF-8')) {
            return '';
        }
        // \p{Cf} = invisible format characters (zero-width space, soft hyphen, byte order mark, …): removed
        // (preg_replace() and not the one of the library Safe: this class has no dependencies; on an
        // error it gives null, which becomes '', a name that is refused)
        // @phpstan-ignore-next-line
        $name = (string) preg_replace('/\p{Cf}+/u', '', $name);
        // \p{Z} = every kind of space (also the no-break space), \p{Cc} = control characters (tab, line
        // break, …): each run of them becomes one space
        // @phpstan-ignore-next-line (see above)
        $name = (string) preg_replace('/[\p{Z}\p{Cc}]+/u', ' ', $name);

        return trim($name, ' ');
    }

    /**
     * The name of the licensee as it is checked: cleanName() in lower case (UTF-8, also umlauts:
     * "MÜLLER  AG" → "müller ag"). Must stay the same as on the website.
     */
    public static function normalizeName(string $name): string
    {
        return mb_strtolower(self::cleanName($name), 'UTF-8');
    }

    /** Whether $name can be the name of a licensee: not empty and at most MAX_NAME characters (normalizeName()). */
    public static function nameOk(string $name): bool
    {
        $normal = self::normalizeName($name);

        return $normal !== '' && mb_strlen($normal, 'UTF-8') <= self::MAX_NAME;
    }

    /**
     * The key without anything but letters and digits, in capitals ("k7q2m 9xh4t-…" → "K7Q2M9XH4T…").
     * Only the form: whether it is a key is checked by verify().
     */
    public static function normalize(string $code): string
    {
        $clean = '';
        // Every character that is not a capital letter or a digit (after strtoupper(), which changes
        // only a–z) is left out: spaces, line breaks, "-", other punctuation, bytes of other scripts
        foreach (str_split(strtoupper($code)) as $char) {
            if (ctype_upper($char) || ctype_digit($char)) {
                $clean .= $char;
            }
        }

        return $clean;
    }

    /** A key of LENGTH characters in blocks of BLOCK joined by "-". */
    private static function format(string $clean): string
    {
        return implode('-', str_split($clean, self::BLOCK));
    }

    /** The characters of a (checked) key as a text of "0" and "1", 5 per character. */
    private static function toBits(string $clean): string
    {
        $bits = '';
        foreach (str_split($clean) as $char) {
            $bits .= self::bits((int) strpos(self::ALPHABET, $char), 5);
        }

        return $bits;
    }

    /** The number in $length bits of $bits from $start. */
    private static function field(string $bits, int $start, int $length): int
    {
        return (int) bindec(substr($bits, $start, $length));
    }

    /** $value as $length binary digits ("0"/"1"), with leading zeros. */
    private static function bits(int $value, int $length): string
    {
        return str_pad(decbin($value), $length, '0', STR_PAD_LEFT);
    }

    /** Bytes as binary digits, 8 per byte (the first bit of the first byte first). */
    private static function bytesToBits(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= self::bits(ord($byte), 8);
        }

        return $bits;
    }

    /** Binary digits as bytes, 8 per byte (the reverse of bytesToBits()). */
    private static function bitsToBytes(string $bits): string
    {
        $bytes = '';
        foreach (str_split($bits, 8) as $eight) {
            $bytes .= chr((int) bindec($eight));
        }

        return $bytes;
    }

    /** The check against typing errors: the first 18 bits of SHA-256("key:" + all bits before it). */
    private static function typoCheck(string $bits): string
    {
        return substr(self::bytesToBits(hash('sha256', 'key:' . $bits, true)), 0, self::TYPO_CHECK_BITS);
    }

    /**
     * The check of the name: the first 24 bits of SHA-256("name:" + payload bits + ":" + normalized
     * name).
     */
    private static function nameCheck(string $payload, string $normal_name): string
    {
        return substr(self::bytesToBits(hash('sha256', 'name:' . $payload . ':' . $normal_name, true)), 0, self::NAME_CHECK_BITS);
    }

    /**
     * Whether $signature (64 bytes) is the Ed25519 signature of $message made with the secret key that
     * belongs to PUBLIC_KEY. False also without the extension sodium (part of PHP since 7.2, required
     * by GLPI) – never throws.
     */
    private static function signatureOk(string $signature, string $message): bool
    {
        // (base64_decode() and not the one of the library Safe: this class has no dependencies; false is
        // handled below)
        // @phpstan-ignore-next-line
        $public = base64_decode(self::PUBLIC_KEY, true);
        if (!function_exists('sodium_crypto_sign_verify_detached') || !is_string($public)
            || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, $message, $public);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The day $days after EPOCH (YYYY-MM-DD), counted in UTC (no daylight saving). */
    private static function dayToDate(int $days): string
    {
        return gmdate('Y-m-d', (self::unixDay(self::EPOCH) + $days) * 86400);
    }

    /**
     * Days from 1970-01-01 to a checked day "YYYY-MM-DD" in the Gregorian calendar, computed
     * without any date function (the algorithm "days from civil" of Howard Hinnant): the year is
     * counted from March, so the leap day is the last day of a year; an era is 400 years.
     */
    private static function unixDay(string $date): int
    {
        $year  = (int) substr($date, 0, 4);
        $month = (int) substr($date, 5, 2);
        $day   = (int) substr($date, 8, 2);
        // January and February belong to the year before (the year starts in March)
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year, 400);
        // Year of the era (0–399), day of the year from March 1 (0–365), day of the era (0–146096)
        $year_of_era = $year - $era * 400;
        $day_of_year = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $day_of_era  = $year_of_era * 365 + intdiv($year_of_era, 4) - intdiv($year_of_era, 100) + $day_of_year;

        // 719468: days from 0000-03-01 to 1970-01-01
        return $era * 146097 + $day_of_era - 719468;
    }
}
