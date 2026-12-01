<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-29
 */

namespace GlpiPlugin\Menumanager;

use JsonException;
use Safe\Exceptions\SafeExceptionInterface;
use Toolbox;

use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\fread;
use function Safe\gzuncompress;
use function Safe\json_decode;
use function Safe\preg_match;
use function Safe\stream_set_blocking;
use function Safe\unpack;

/**
 * Checks files uploaded to the plugin (logos, background images, imported layouts) for malicious
 * code before they are used:
 * - code hidden in the file: PHP, JavaScript or HTML, PHAR archives (a picture can at the same time
 *   be a valid PHP or HTML file, a "polyglot"), calls such as eval() or base64_decode(),
 * - in PNG images also the text of compressed text chunks (zTXt, iTXt), and data appended after
 *   the end of the image (e.g. a ZIP archive),
 * - with ClamAV installed on the server (clamdscan or clamscan, or the path in the constant
 *   PLUGIN_MENUMANAGER_CLAMSCAN): its scan as well.
 * Imported layouts (JSON) are checked differently: only their texts, for markup and code (see
 * jsonProblem()), as names of menu entries may well contain e.g. "system(".
 * Images are stored again by GD afterwards anyway (only the pixels are kept); the scan refuses such
 * files before, so nobody keeps a file that was meant to attack.
 */
final class UploadScan
{
    /**
     * Signs of code in a file, searched case-insensitively in its bytes (name => text). Only texts
     * long enough not to appear by chance in the compressed data of an image (5 characters and more:
     * the chance of a random match in a 10 MB file is below 1:10000).
     */
    private const SIGNATURES = [
        'PHP code'          => ['<?php', '__halt_compiler'],
        'JavaScript'        => ['<script', 'javascript:'],
        'HTML'              => ['<iframe', '<object', '<embed', '<html', '<body', 'onerror=', 'onload='],
        'a call of PHP'     => ['eval(', 'base64_decode(', 'gzinflate(', 'str_rot13(', 'shell_exec(', 'passthru(', 'proc_open(', 'popen(', 'system(', 'assert('],
    ];

    /** Short signs only searched in text files (in images they could appear by chance). */
    private const TEXT_SIGNATURES = ['<?=', '<%'];

    /** Most bytes of a compressed PNG text chunk that are unpacked for the scan. */
    private const MAX_UNPACKED = 1048576;

    /** Bytes after the end of a PNG image that are tolerated (too few for an archive). */
    private const MAX_TRAILING = 64;


    /**
     * Why an uploaded file is refused (translated), or '' if no malicious code was found.
     *
     * @param string $file path of the uploaded file
     * @param bool   $text a text file (imported layout): also the short signs of code
     */
    public static function problem(string $file, bool $text = false): string
    {
        try {
            $content = is_file($file) ? file_get_contents($file) : '';
        } catch (SafeExceptionInterface) {
            $content = '';
        }
        $found = self::find($content, $text);
        if ($found === null) {
            $found = self::clamav($file);
        }
        if ($found === null) {
            return '';
        }
        // Noted in GLPI's log (files/_log/menumanager.log) with the user, for the administrators
        Toolbox::logInFile('menumanager', sprintf("Upload refused (%s) for user %d\n", $found, Cast::int(\Session::getLoginUserID())));

        return sprintf(__('The file was refused because it may contain malicious code (%s).', 'menumanager'), $found);
    }

    /**
     * Why a text that was uploaded (e.g. the content of an imported layout) is refused, or ''.
     */
    public static function textProblem(string $content): string
    {
        $found = self::find($content, true);
        if ($found === null) {
            return '';
        }
        Toolbox::logInFile('menumanager', sprintf("Import refused (%s) for user %d\n", $found, Cast::int(\Session::getLoginUserID())));

        return sprintf(__('The file was refused because it may contain malicious code (%s).', 'menumanager'), $found);
    }

    /**
     * Why an uploaded layout (JSON: an export of one or all layouts, or the layout sent by the editor)
     * is refused (translated), or ''. Only the texts in it are checked, and only for real markup or
     * code (see findInJson()): names such as "Betriebssystem(e)" or "eval(uation)" are fine there,
     * which the signs for binary files (find()) would refuse. Content that is not valid JSON gives ''
     * (the caller refuses it as unreadable). The images in such a file are checked on their own
     * (see Appearance::importImages()).
     */
    public static function jsonProblem(string $content): string
    {
        try {
            $decoded = json_decode($content, true);
        } catch (JsonException) {
            return '';
        }
        $found = self::findInJson($decoded);
        if ($found === null) {
            return '';
        }
        Toolbox::logInFile('menumanager', sprintf("Import refused (%s) for user %d\n", $found, Cast::int(\Session::getLoginUserID())));

        return sprintf(__('The file was refused because it may contain malicious code (%s).', 'menumanager'), $found);
    }

    /**
     * What kind of code the texts (keys and values, at any depth) of decoded JSON hold, or null.
     * Markers searched (case-insensitively):
     * - "<?php", "<?=": PHP code,
     * - "<script", "javascript:" (also with spaces or control characters between the letters, which
     *   browsers ignore in addresses): JavaScript,
     * - "<iframe", "<object", "<embed": HTML embedding other content,
     * - an event handler attribute inside a tag, e.g. <img src=x onerror=…>: HTML.
     */
    public static function findInJson(mixed $value): ?string
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $found = self::findInText((string) $key) ?? self::findInJson($item);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }

        return is_string($value) ? self::findInText($value) : null;
    }

    /**
     * See findInJson(): markup or code in one text, or null.
     */
    private static function findInText(string $text): ?string
    {
        // Quick exit for ordinary texts: every marker contains "<" or ":"
        if (!str_contains($text, '<') && !str_contains($text, ':')) {
            return null;
        }
        $lower = strtolower($text);
        if (str_contains($lower, '<?php') || str_contains($lower, '<?=')) {
            return 'PHP code';
        }
        if (str_contains($lower, '<iframe') || str_contains($lower, '<object') || str_contains($lower, '<embed')) {
            return 'HTML';
        }
        try {
            // "<script", or "javascript:" with any whitespace or control characters (\x00-\x20)
            // between its letters, e.g. "java\tscript:" (browsers drop them when reading an address)
            if (str_contains($lower, '<script') || preg_match('/j[\x00-\x20]*a[\x00-\x20]*v[\x00-\x20]*a[\x00-\x20]*s[\x00-\x20]*c[\x00-\x20]*r[\x00-\x20]*i[\x00-\x20]*p[\x00-\x20]*t[\x00-\x20]*:/', $lower) === 1) {
                return 'JavaScript';
            }
            // An event handler in a tag: "<" and a tag name, then – without leaving the tag (no "<"
            // or ">"; this also keeps the search linear) – whitespace or "/" before "on" + letters +
            // optional whitespace + "=", e.g. <img src=x onerror=alert(1)> or <svg/onload=…>.
            // "Bonus = 5" or "<b>on=</b>" do not match.
            if (preg_match('~<[a-z][^<>]*[\s/]on[a-z]+\s*=~', $lower) === 1) {
                return 'HTML';
            }
        } catch (SafeExceptionInterface) {
            // The pattern could not be checked to the end (PCRE limits): refused to be safe
            return 'HTML';
        }

        return null;
    }

    /**
     * What kind of code the content holds (e.g. "PHP code"), or null if none was found.
     */
    public static function find(string $content, bool $text = false): ?string
    {
        if ($content === '') {
            return null;
        }
        $lower = strtolower($content);
        foreach (self::SIGNATURES as $kind => $signs) {
            foreach ($signs as $sign) {
                if (str_contains($lower, $sign)) {
                    return $kind;
                }
            }
        }
        if ($text) {
            foreach (self::TEXT_SIGNATURES as $sign) {
                if (str_contains($lower, $sign)) {
                    return 'PHP code';
                }
            }
        }
        if (str_starts_with($content, "\x89PNG\r\n\x1a\n")) {
            return self::findInPng($content);
        }

        return null;
    }

    /**
     * Code hidden in a PNG image: in the unpacked text of compressed text chunks, or data after
     * the end of the image (the chunk "IEND"). A PNG is the signature (8 bytes) and chunks of: length
     * (4 bytes, big-endian), type (4 letters), data, checksum (4 bytes).
     */
    private static function findInPng(string $content): ?string
    {
        $position = 8;
        $length   = strlen($content);
        while ($position + 8 <= $length) {
            // "N" = unsigned 32-bit integer, big-endian
            try {
                $size = Cast::int(unpack('N', substr($content, $position, 4))[1] ?? 0);
            } catch (SafeExceptionInterface) {
                return null;
            }
            $type = substr($content, $position + 4, 4);
            $data = substr($content, $position + 8, $size);
            $position += 12 + $size;
            if ($type === 'zTXt' || $type === 'iTXt') {
                $unpacked = self::unpackText($type, $data);
                if ($unpacked !== '' && ($found = self::find($unpacked, true)) !== null) {
                    return $found;
                }
            }
            if ($type === 'IEND') {
                // More than a few bytes after the end: an appended file, e.g. a ZIP or PHAR archive
                // (some programs leave a few bytes there, which is harmless)
                return $length - $position > self::MAX_TRAILING ? 'data after the end of the image' : null;
            }
        }

        return null;
    }

    /**
     * Unpacked text of a compressed PNG text chunk ('' if not compressed or not readable).
     * zTXt: keyword, 0, method, compressed text. iTXt: keyword, 0, compression flag, method,
     * language, 0, translated keyword, 0, text (compressed if the flag is 1).
     */
    private static function unpackText(string $type, string $data): string
    {
        $keyword_end = strpos($data, "\0");
        if ($keyword_end === false) {
            return '';
        }
        if ($type === 'zTXt') {
            $packed = substr($data, $keyword_end + 2);
        } else {
            if (($data[$keyword_end + 1] ?? "\0") !== "\1") {
                return '';
            }
            $language_end = strpos($data, "\0", $keyword_end + 3);
            $translated_end = $language_end === false ? false : strpos($data, "\0", $language_end + 1);
            if ($translated_end === false) {
                return '';
            }
            $packed = substr($data, $translated_end + 1);
        }
        // A broken stream is not an error here, just nothing to scan ("@": no warning in GLPI's log)
        try {
            return @gzuncompress($packed, self::MAX_UNPACKED);
        } catch (SafeExceptionInterface) {
            return '';
        }
    }

    /** Longest time a scan with ClamAV may take (seconds); see clamav(). */
    private const SCAN_TIMEOUT = 60;

    /**
     * Scan with ClamAV: "a virus (<name>)" if it found one, null if not, if ClamAV is not there or
     * did not answer within SCAN_TIMEOUT seconds.
     */
    private static function clamav(string $file): ?string
    {
        $scanner = self::clamavScanner();
        if ($scanner === null || !is_file($file) || !function_exists('proc_open')) {
            return null;
        }
        // --no-summary: only the line of the file; exit code 1 = found, 0 = clean, 2 = error;
        // clamdscan: clamd runs as another user, so the file is passed to it (--fdpass), not opened by name.
        // The command as a list: PHP starts the scanner directly, without a shell (nothing to quote,
        // and stopping it after SCAN_TIMEOUT stops the scanner itself, not only a shell around it).
        $arguments = str_ends_with($scanner, 'clamdscan') ? ['--no-summary', '--fdpass', $file] : ['--no-summary', $file];
        $command   = array_merge([$scanner], $arguments);
        try {
            // Error messages go to /dev/null: a pipe nobody reads would make the scanner wait once it
            // has written more than the pipe holds (about 64 KB), and the upload would hang.
            // Its answer is read up to 64 KB (one line per file; nothing longer is needed).
            // (the native proc_open(): Safe's version takes no list; "@": no warning in GLPI's log)
            /** @phpstan-ignore theCodingMachineSafe.function (false is handled right below) */
            $process = @\proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if ($process === false) {
                return null;
            }
            // Read while it runs, at most SCAN_TIMEOUT seconds: a scanner that hangs (e.g. clamd not
            // answering) must not keep the upload waiting. Then it is stopped and the file counts
            // as not scanned (as without ClamAV; the checks of this class have run anyway).
            $output   = '';
            $deadline = microtime(true) + self::SCAN_TIMEOUT;
            $pipe     = $pipes[1] ?? null;
            if ($pipe !== null) {
                stream_set_blocking($pipe, false);
                while (!feof($pipe) && strlen($output) < 65536) {
                    $left = $deadline - microtime(true);
                    if ($left <= 0) {
                        proc_terminate($process);
                        fclose($pipe);
                        /** @phpstan-ignore theCodingMachineSafe.function (the exit code does not matter here) */
                        \proc_close($process);

                        return null;
                    }
                    // Waits until there is something to read (or the time is up)
                    $read   = [$pipe];
                    $write  = null;
                    $except = null;
                    if (@stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1_000_000)) > 0) {
                        $output .= fread($pipe, max(1, 65536 - strlen($output)));
                    }
                }
                fclose($pipe);
            }
            // (the native proc_close(): Safe's version throws for the exit code -1)
            /** @phpstan-ignore theCodingMachineSafe.function (see above) */
            $status = \proc_close($process);
        } catch (SafeExceptionInterface) {
            return null;
        }
        if ($status !== 1) {
            return null;
        }
        // "<file>: <name> FOUND" → the name of the virus
        return preg_match('/:\s*(.+?)\s+FOUND/', $output, $match) === 1 ? 'a virus (' . ($match[1] ?? '') . ')' : 'a virus';
    }

    /**
     * Program of ClamAV to use: the constant PLUGIN_MENUMANAGER_CLAMSCAN, else clamdscan or clamscan
     * in the usual places, else null.
     */
    public static function clamavScanner(): ?string
    {
        if (defined('PLUGIN_MENUMANAGER_CLAMSCAN')) {
            $path = Cast::string(constant('PLUGIN_MENUMANAGER_CLAMSCAN'));

            return $path !== '' && is_executable($path) ? $path : null;
        }
        foreach (['/usr/bin/clamdscan', '/usr/local/bin/clamdscan', '/usr/bin/clamscan', '/usr/local/bin/clamscan'] as $path) {
            if (@is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
