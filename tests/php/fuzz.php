<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-28
 */

// Helpers of the fuzz tests (FuzzUnitTest, FuzzGlpiTest): random input of every kind – wrong
// types, empty, huge, broken UTF-8, HTML, dangerous addresses – and random changes of valid
// layouts. Everything comes from one seeded random generator, so a failing run can be repeated
// exactly: the seed is printed, MENUMANAGER_FUZZ_SEED=<seed> runs the same input again.
// MENUMANAGER_FUZZ_RUNS sets the number of inputs per target (default 400).

/**
 * Seeds the random generator (once) and prints the seed.
 */
function fuzz_init(): void
{
    $seed = getenv('MENUMANAGER_FUZZ_SEED');
    $seed = is_string($seed) && ctype_digit($seed) ? (int) $seed : random_int(1, 2_000_000_000);
    mt_srand($seed);
    echo "  fuzz seed $seed (repeat with MENUMANAGER_FUZZ_SEED=$seed), " . fuzz_runs() . " inputs per target\n";
}

function fuzz_runs(): int
{
    $runs = getenv('MENUMANAGER_FUZZ_RUNS');

    return is_string($runs) && ctype_digit($runs) && (int) $runs > 0 ? (int) $runs : 400;
}

/**
 * Random element of a list.
 *
 * @template T
 * @param list<T> $list
 * @return T
 */
function fuzz_pick(array $list): mixed
{
    return $list[mt_rand(0, count($list) - 1)];
}

/**
 * True with the probability $percent %.
 */
function fuzz_chance(int $percent): bool
{
    return mt_rand(1, 100) <= $percent;
}

/**
 * A random string of one of many kinds that cause trouble in cleaning code.
 */
function fuzz_string(): string
{
    return match (mt_rand(0, 17)) {
        0  => '',
        1  => str_repeat(' ', mt_rand(1, 5)) . "\t\n",
        // Random bytes: mostly invalid UTF-8
        2  => random_bytes(mt_rand(1, 40)),
        // Valid UTF-8 of several scripts, emoji and combining marks
        3  => fuzz_pick(['Wissensdatenbank', 'Ärger über Öl', '日本語のメニュー', 'مرحبا', '😀👍🏽', "e\u{0301}\u{0301}", 'Ω≈ç√∫']),
        4  => fuzz_pick(['<script>alert(1)</script>', '"><img src=x onerror=alert(1)>', "' OR 1=1 -- ", '{{ 7*7 }}', '${7*7}', '%s%s%n', '../../etc/passwd']),
        // Addresses: allowed and dangerous ones
        5  => fuzz_pick(['https://example.com', 'http://a', 'HTTPS://EXAMPLE.COM/x?y=1#z', '/front/ticket.php', '//evil.example', 'javascript:alert(1)',
            'JaVaScRiPt:alert(1)', 'data:text/html,<b>x</b>', 'vbscript:x', 'mailto:', 'mailto:a@b.c?subject=Hi', 'mailto:a@b.c/../x', 'tel:+41 44 123',
            'tel:abc', 'TEL:+1(2)3', 'file:///etc/passwd', '/front/savedsearch.php?action=load&id=5', '/front/savedsearch.php?action=load&id=0',
            "https://exa\nmple.com", 'https://example.com/"onmouseover=x', ' /front/computer.php ', '/plugins/menumanager/config', '/ajax/x.php',
            '/front/computer.php?mm_view=collapse&a=1', 'https://example.com/{USER_LOGIN}?e={USER_EMAIL}']),
        // Numbers as strings
        6  => fuzz_pick(['0', '1', '-1', '007', '1e3', '0x1A', '1.5', ' 12 ', '99999999999999999999', 'NaN', 'INF']),
        // Ids: valid and almost valid own ids, keys of GLPI's menu
        7  => fuzz_pick(['c' . bin2hex(random_bytes(mt_rand(2, 10))), 'c123', 'C12345', 'c' . str_repeat('a', 21), 'assets', 'computer', 'helpdesk',
            'glpiplugin\\example\\item', 'config/menumanager', 'menumanager', 'favorites', 'recent']),
        8  => fuzz_pick(['#aa3300', '#AA3300', ' #abcdef ', '#abc', '#gggggg', 'red', 'rgb(1,2,3)', '#aa33001']),
        9  => fuzz_pick(['2027-01-31', '2027-02-30', '0000-00-00', '2027-1-1', '9999-12-31', '2027-01-31T00:00', 'yesterday']),
        10 => fuzz_pick(['ti ti-book', 'TI TI-BOOK', 'ti  ti-book ti-book', 'mm-count ti', 'ti ti-x" onclick="y', 'fa-solid fa-house', str_repeat('ti-a ', 40)]),
        // Long strings around the limits (100 for names, 255 for keys, 2000 for addresses)
        11 => str_repeat(fuzz_pick(['a', 'ä', ' ', 'a ', '<', "\x07"]), fuzz_pick([99, 100, 101, 254, 255, 256, 1999, 2000, 2001, 5000])),
        12 => 'https://example.com/' . str_repeat('x', mt_rand(1970, 2010)),
        // Control characters and invisible characters
        13 => "a\x00b\x1Fc\x7Fd\u{200B}e\u{FEFF}f\r\n",
        14 => fuzz_pick(['de_DE', 'en_GB', 'es_419', 'x', 'de_DE<', 'DE_de', 'zh_Hans', '__proto__', 'constructor']),
        15 => fuzz_pick(['self', 'blank', 'embed', 'newtab', 'link', 'separator', 'on', 'off', 'yes', 'no', 'apply', 'apply_save', 'overlay', 'push',
            'glpi', 'panel', 'custom', 'none', 'menu', 'left', 'right', 'hidden', 'default']),
        16 => json_encode(['sectors' => [['id' => 'x']]]) ?: '',
        default => bin2hex(random_bytes(mt_rand(1, 8))),
    };
}

/**
 * A random scalar of any type.
 */
function fuzz_scalar(): mixed
{
    return match (mt_rand(0, 9)) {
        0 => null,
        1 => fuzz_chance(50),
        2 => fuzz_pick([0, 1, -1, 2, 7, 14, 16, 50, 75, 100, 255, 2000, PHP_INT_MAX, PHP_INT_MIN]),
        3 => mt_rand(-1000, 1000),
        4 => fuzz_pick([0.0, -0.0, 1.5, -2.5, 1e100, NAN, INF, -INF]),
        default => fuzz_string(),
    };
}

/**
 * Any random value: scalar, list or map, nested up to $depth levels.
 */
function fuzz_value(int $depth = 3): mixed
{
    if ($depth <= 0 || fuzz_chance(70)) {
        return fuzz_scalar();
    }
    $array = [];
    $count = fuzz_chance(5) ? mt_rand(50, 400) : mt_rand(0, 5);
    for ($i = 0; $i < $count; $i++) {
        if (fuzz_chance(50)) {
            $array[] = fuzz_value($depth - 1);
        } else {
            $array[fuzz_chance(50) ? fuzz_string() : mt_rand(-5, 5)] = fuzz_value($depth - 1);
        }
    }

    return $array;
}

/** Fields of sections and entries of a layout (see Layout's class comment), also unknown ones. */
const FUZZ_LAYOUT_FIELDS = ['id', 'custom', 'hidden', 'label', 'labels', 'icon', 'title', 'nicon', 'profiles', 'groups', 'entities', 'from',
    'until', 'panel', 'entries', 'sector', 'key', 'collapse', 'noheader', 'hidemenus', 'nofooter', 'url', 'text', 'html', 'in_usermenu', 'target', 'newtab', 'count', 'kind', 'bar', 'npage',
    'available', 'isnew', 'linkonly', 'color', 'description', 'tag', 'tag_until', 'users', 'not_users', 'right', 'shortcut', 'lost_profiles', 'qr', 'unknown_field'];

/**
 * A random section or entry: mostly the known fields with random values, so the cleaning code
 * goes deep instead of rejecting the input at once.
 *
 * @return array<mixed>
 */
function fuzz_node(bool $sector): array
{
    $node = [];
    foreach (FUZZ_LAYOUT_FIELDS as $field) {
        if (fuzz_chance(40)) {
            continue;
        }
        $node[$field] = match ($field) {
            'id'      => fuzz_chance(60) ? 'c' . bin2hex(random_bytes(mt_rand(2, 6))) : fuzz_scalar(),
            'custom'  => fuzz_chance(80) ? fuzz_chance(50) : fuzz_scalar(),
            'kind'    => fuzz_chance(80) ? fuzz_pick(['link', 'separator']) : fuzz_scalar(),
            'color'   => fuzz_chance(50) ? fuzz_pick(['#aa3300', '#AA3300', ' #abcdef', 'red', '#abc']) : fuzz_scalar(),
            'right'   => fuzz_chance(50) ? fuzz_pick(['change:4', 'ticket:1', 'config:3', 'x:16', 'Change:4', ':4']) : fuzz_scalar(),
            'users', 'not_users' => fuzz_chance(50) ? [fuzz_pick(['jdoe', 'JDoe', '', 'glpi']), fuzz_scalar()] : fuzz_value(2),
            // Names of profiles not found on import (see Transfer::adapt())
            'lost_profiles' => fuzz_chance(50) ? [fuzz_pick(['Support', ' Support ', '', '<b>Admin</b>']), fuzz_scalar()] : fuzz_value(2),
            'url'     => fuzz_chance(50) ? fuzz_pick(['https://example.com/a', '/front/computer.php', 'mailto:a@b.c', 'tel:+411234']) : fuzz_scalar(),
            'sector'  => fuzz_chance(70) ? fuzz_pick(['assets', 'helpdesk', 'config', 'tools']) : fuzz_scalar(),
            'key'     => fuzz_chance(70) ? fuzz_pick(['computer', 'monitor', 'ticket', 'menumanager']) : fuzz_scalar(),
            'label'   => fuzz_chance(60) ? fuzz_pick(['Wiki', 'Mein Menü', 'x']) : fuzz_scalar(),
            'labels'  => fuzz_chance(60) ? [fuzz_pick(['de_DE', 'en_GB', 'xx']) => fuzz_scalar()] : fuzz_value(2),
            'profiles', 'groups', 'entities' => fuzz_chance(60) ? [mt_rand(-2, 9), fuzz_scalar()] : fuzz_value(2),
            'entries' => $sector ? fuzz_entries() : fuzz_value(2),
            default   => fuzz_value(2),
        };
    }

    return $node;
}

/**
 * @return list<mixed>
 */
function fuzz_entries(): array
{
    $entries = [];
    for ($i = mt_rand(0, 6); $i > 0; $i--) {
        $entries[] = fuzz_chance(90) ? fuzz_node(false) : fuzz_value(2);
    }

    return $entries;
}

/**
 * A random layout as decoded from JSON: mostly layout-shaped, sometimes any value.
 */
function fuzz_layout(): mixed
{
    if (fuzz_chance(10)) {
        return fuzz_value(4);
    }
    $sectors = [];
    for ($i = mt_rand(0, 5); $i > 0; $i--) {
        $sectors[] = fuzz_chance(90) ? fuzz_node(true) : fuzz_value(2);
    }
    // Duplicates of ids are a classic: one section twice
    if ($sectors !== [] && fuzz_chance(20)) {
        $sectors[] = $sectors[0];
    }
    $layout = ['sectors' => fuzz_chance(95) ? $sectors : fuzz_value(2)];
    if (fuzz_chance(30)) {
        $layout['usermenu'] = fuzz_chance(70) ? fuzz_entries() : fuzz_value(2);
    }
    // The appearance of the layout (see Appearance): known settings with odd values, file names
    // that may point anywhere
    if (fuzz_chance(30)) {
        $layout['appearance'] = fuzz_chance(80) ? array_map(static fn() => fuzz_chance(50) ? fuzz_string() : fuzz_scalar(), array_flip(['logo', 'bg', 'font', 'side', 'panel_logo', 'bg_image', 'panel_bg_image', 'user_bg_image', 'footer_height']))
            + ['logo_file' => fuzz_pick(['../../config/config_db.php', str_repeat('a', 40) . '.png', fuzz_string()]), 'bg_image_file' => fuzz_string()] : fuzz_value(2);
    }

    return $layout;
}

/**
 * Runs $test for one input and reports a failure with the input (shortened). PHP warnings,
 * notices and deprecations count as failures too (not those of expressions silenced with "@").
 * Returns the number of failures (0 or 1), so a target stops reporting after a few.
 *
 * @param callable(mixed): (true|string) $test true if fine, else the reason
 */
function fuzz_one(string $target, mixed $input, callable $test): int
{
    $errors = [];
    set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$errors): bool {
        // error_reporting() is reduced inside "@": then the message was expected
        if ((error_reporting() & $level) !== 0) {
            $errors[] = "$message at " . basename($file) . ":$line";
        }

        return true;
    });
    try {
        $result = $test($input);
    } catch (Throwable $error) {
        $result = get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine();
    } finally {
        restore_error_handler();
    }
    if ($result === true && $errors === []) {
        return 0;
    }
    $reason = $result === true ? '' : $result;
    $shown  = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: var_export($input, true);
    check("fuzz $target", false, trim($reason . ' ' . implode('; ', $errors)) . ' | input: ' . mb_substr($shown, 0, 300));

    return 1;
}

/**
 * Feeds fuzz_runs() inputs from $generate to $test; one check per target in the output
 * (failures of single inputs are listed, at most 5 per target).
 *
 * @param callable(): mixed $generate
 * @param callable(mixed): (true|string) $test
 */
function fuzz_target(string $target, callable $generate, callable $test, ?int $runs = null): void
{
    $failures = 0;
    $runs ??= fuzz_runs();
    for ($i = 0; $i < $runs && $failures < 5; $i++) {
        $failures += fuzz_one($target, $generate(), $test);
    }
    if ($failures === 0) {
        check("fuzz $target ($runs inputs)", true);
    }
}

/**
 * Whether a value can be stored as JSON (the plugin stores layouts and settings so): only valid
 * UTF-8 and finite numbers.
 */
function fuzz_json_ok(mixed $value): bool
{
    return json_encode($value) !== false;
}
