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

// Fuzz tests of the code that cleans input from outside (requests, imported files, stored JSON):
// random values of every type and random changes of layouts (see fuzz.php). Besides "no error,
// no warning" every target checks what its result promises – e.g. a cleaned layout keeps its
// limits, contains no HTML, only allowed addresses, can be stored as JSON and stays the same when
// cleaned again. Needs no database.

use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\AutoHide;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Changes;
use GlpiPlugin\Menumanager\Cleanup;
use GlpiPlugin\Menumanager\Explain;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\Footer;
use GlpiPlugin\Menumanager\Frequent;
use GlpiPlugin\Menumanager\Header;
use GlpiPlugin\Menumanager\HelpRatings;
use GlpiPlugin\Menumanager\HtmlText;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\LicenceKey;
use GlpiPlugin\Menumanager\LicenceReturn;
use GlpiPlugin\Menumanager\LinkTargets;
use GlpiPlugin\Menumanager\MenuRenderer;
use GlpiPlugin\Menumanager\Placeholders;
use GlpiPlugin\Menumanager\PluginMenu;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\QrCode;
use GlpiPlugin\Menumanager\Recent;
use GlpiPlugin\Menumanager\Templates;
use GlpiPlugin\Menumanager\Transfer;
use GlpiPlugin\Menumanager\UploadScan;

require __DIR__ . '/unit.php';
require __DIR__ . '/fuzz.php';
require __DIR__ . '/licence_keys.php';

fuzz_init();

/**
 * Problems of a cleaned name ('' = none): plain text of at most MAX_LABEL characters, without
 * angle brackets, control characters or whitespace at the ends.
 */
function label_problem(mixed $label): string
{
    if (!is_string($label)) {
        return 'name is no string';
    }
    if (mb_strlen($label) > Layout::MAX_LABEL) {
        return 'name longer than ' . Layout::MAX_LABEL;
    }
    // [<>\x00-\x1F\x7F] = angle brackets or ASCII control characters
    if (preg_match('/[<>\x00-\x1F\x7F]/', $label) === 1) {
        return 'name with "<", ">" or a control character';
    }

    return $label !== trim($label) ? 'name with whitespace at the end' : '';
}

/**
 * Problems of a cleaned address ('' = none): empty, or one of the allowed kinds without characters
 * that could leave an HTML attribute.
 */
function url_problem(mixed $url): string
{
    if (!is_string($url)) {
        return 'address is no string';
    }
    if ($url === '') {
        return '';
    }
    // [\s"'<>`\\\x00-\x1F\x7F] = whitespace, quotes, angle brackets, backtick, backslash, control characters
    if (preg_match('/[\s"\'<>`\\\\\x00-\x1F\x7F]/', $url) === 1) {
        return 'address with a forbidden character';
    }
    // Allowed: http(s)://host…, "/page" (not "//"), mailto:…, tel:…
    if (preg_match('/^(https?:\/\/[^\/?#]+|\/(?!\/)|mailto:.|tel:\+?[0-9])/i', $url) !== 1) {
        return "address of a forbidden kind: $url";
    }

    return mb_strlen($url) > Layout::MAX_URL ? 'address too long' : '';
}

/**
 * Problems of a list of ids ('' = none): unique integers in ascending order, above 0 ($min = 1)
 * or from 0 (entities).
 */
function ids_problem(mixed $ids, int $min = 1): string
{
    if (!is_array($ids) || !array_is_list($ids)) {
        return 'ids are no list';
    }
    $sorted = array_values(array_unique($ids));
    sort($sorted);
    foreach ($ids as $id) {
        if (!is_int($id) || $id < $min) {
            return 'id that is no integer ≥ ' . $min;
        }
    }

    return $sorted !== $ids ? 'ids not unique and sorted' : '';
}

/**
 * Problems of a cleaned entry or section ('' = none), the fields every node has.
 *
 * @param array<mixed> $node
 */
function node_problem(array $node): string
{
    foreach (['label' => $node['label'] ?? null, 'title' => $node['title'] ?? ''] as $field => $value) {
        $problem = label_problem($value);
        if ($problem !== '') {
            return "$field: $problem";
        }
    }
    if (Layout::sanitizeLabels($node['labels'] ?? []) !== ($node['labels'] ?? null)) {
        return 'names per language not clean';
    }
    foreach (['icon', 'nicon'] as $field) {
        // ^[a-z0-9_ -]*$ = only the characters of icon classes and spaces between them
        if (preg_match('/^[a-z0-9_ -]*$/', (string) ($node[$field] ?? '')) !== 1) {
            return "$field with a forbidden character";
        }
    }
    foreach (['profiles' => 1, 'groups' => 1, 'entities' => 0] as $field => $min) {
        if (isset($node[$field]) && ($problem = ids_problem($node[$field], $min)) !== '') {
            return "$field: $problem";
        }
    }
    foreach (['from', 'until'] as $field) {
        if (isset($node[$field]) && Layout::sanitizeDate($node[$field]) !== $node[$field]) {
            return "$field is no valid date";
        }
    }
    foreach (['description' => Layout::MAX_DESCRIPTION, 'tag' => Layout::MAX_TAG] as $field => $max) {
        if (isset($node[$field]) && (Layout::sanitizeText($node[$field], $max) !== $node[$field] || $node[$field] === '')) {
            return "$field not clean";
        }
    }
    foreach (['users', 'not_users'] as $field) {
        if (isset($node[$field]) && ($node[$field] === [] || Layout::sanitizeLogins($node[$field]) !== $node[$field])) {
            return "$field not clean";
        }
    }
    // The mark of profiles not found on import: clean names, only without profiles
    if (isset($node['lost_profiles']) && ($node['lost_profiles'] === [] || Layout::sanitizeLostProfiles($node['lost_profiles']) !== $node['lost_profiles'] || ($node['profiles'] ?? []) !== [])) {
        return 'lost_profiles not clean, or kept with profiles';
    }
    // "Show QR code": only true, only on links to other websites, e-mail and phone links
    if (isset($node['qr']) && ($node['qr'] !== true || !Layout::isRedirectUrl((string) ($node['url'] ?? '')))) {
        return 'qr not clean, or on a link without an address of another website, e-mail or phone';
    }
    // Page options of entries ("collapse", "noheader", "hidemenus", "nofooter"): booleans, never on separators
    foreach (MenuRenderer::VIEW_OPTIONS as $option) {
        if (array_key_exists($option, $node) && (!is_bool($node[$option]) || ($node[$option] && ($node['kind'] ?? '') === 'separator'))) {
            return "$option no boolean, or set on a separator";
        }
    }
    if (isset($node['shortcut']) && preg_match('/^[a-z0-9]$/', (string) $node['shortcut']) !== 1) {
        return 'shortcut not clean';
    }
    if (isset($node['right']) && Layout::sanitizeRight($node['right']) !== $node['right']) {
        return 'right not clean';
    }
    if (isset($node['tag_until']) && (!isset($node['tag']) || Layout::sanitizeDate($node['tag_until']) !== $node['tag_until'])) {
        return 'day of a mark without a mark, or no valid date';
    }
    // ^#[0-9a-f]{6}$ = "#" and six lowercase hexadecimal digits
    if (isset($node['color']) && preg_match('/^#[0-9a-f]{6}$/', (string) $node['color']) !== 1) {
        return 'colour that is no "#rrggbb"';
    }
    if (($node['custom'] ?? false) === true && preg_match(Layout::CUSTOM_ID_PATTERN, (string) $node['id']) !== 1) {
        return 'own node with an invalid id';
    }

    return '';
}

/**
 * All promises of a cleaned layout: true, or the first problem found.
 *
 * @param array<mixed> $layout
 */
function layout_problem(array $layout): true|string
{
    if (!array_is_list($layout['sectors'] ?? null) || count($layout['sectors']) > Layout::MAX_SECTORS) {
        return 'sections are no list or too many';
    }
    $ids = [];
    foreach ($layout['sectors'] as $sector) {
        if (isset($ids['s:' . $sector['id']])) {
            return 'section id twice: ' . $sector['id'];
        }
        $ids['s:' . $sector['id']] = true;
        if (($problem = node_problem($sector)) !== '') {
            return "section {$sector['id']}: $problem";
        }
        if (count($sector['entries']) > Layout::MAX_ENTRIES) {
            return 'too many entries';
        }
        foreach ($sector['entries'] as $entry) {
            if (isset($ids['e:' . $entry['id']])) {
                return 'entry id twice: ' . $entry['id'];
            }
            $ids['e:' . $entry['id']] = true;
            if (($problem = node_problem($entry)) !== '' || ($problem = url_problem($entry['url'] ?? '')) !== '') {
                return "entry {$entry['id']}: $problem";
            }
            if (!in_array($entry['target'] ?? 'self', Layout::TARGETS, true)) {
                return "entry {$entry['id']}: unknown target";
            }
            // Only other websites are embedded
            if (($entry['target'] ?? '') === 'embed' && !Layout::isExternalUrl($entry['url'] ?? '')) {
                return "entry {$entry['id']}: embedded, but no other website";
            }
            // An entry of GLPI never leads to another website or program
            if (!$entry['custom'] && (Layout::isExternalUrl($entry['url']) || Layout::isAppUrl($entry['url']))) {
                return "entry {$entry['id']} of GLPI leads outside GLPI";
            }
            if ($entry['id'] === Layout::EDITOR_ENTRY_ID && $entry['url'] !== '') {
                return 'the entry of the editor got another page';
            }
        }
    }
    foreach ($layout['usermenu'] ?? [] as $entry) {
        if (($problem = node_problem($entry)) !== '' || ($problem = url_problem($entry['url'] ?? '')) !== '') {
            return "user menu entry {$entry['id']}: $problem";
        }
    }
    if (!fuzz_json_ok($layout)) {
        return 'cannot be stored as JSON: ' . json_last_error_msg();
    }

    return true;
}

section('Layout');
fuzz_target('Layout::sanitize: promises of a clean layout', 'fuzz_layout', static function (mixed $input): true|string {
    return layout_problem(Layout::sanitize($input));
});
fuzz_target('Layout::sanitize: cleaning again changes nothing', 'fuzz_layout', static function (mixed $input): true|string {
    $once  = Layout::sanitize($input);
    $twice = Layout::sanitize($once);

    return $once === $twice ? true : 'differs: ' . json_encode(array_diff_assoc(array_map('json_encode', $twice['sectors']), array_map('json_encode', $once['sectors'])), JSON_INVALID_UTF8_SUBSTITUTE);
});
fuzz_target('Layout::sanitize: survives a round trip through JSON', 'fuzz_layout', static function (mixed $input): true|string {
    $clean = Layout::sanitize($input);

    return Layout::sanitize(json_decode((string) json_encode($clean), true)) === $clean ? true : 'differs after JSON';
});
fuzz_target('Layout::complete with GLPI\'s menu: clean layout, no error', 'fuzz_layout', static function (mixed $input): true|string {
    $complete = Layout::complete(Layout::sanitize($input), native_menu());

    return fuzz_json_ok($complete) ? true : 'cannot be stored as JSON';
});

section('Fields');
fuzz_target('sanitizeLabel', 'fuzz_value', static function (mixed $input): true|string {
    $label = Layout::sanitizeLabel($input);
    $problem = label_problem($label);

    return $problem === '' && fuzz_json_ok($label) && Layout::sanitizeLabel($label) === $label ? true : ($problem ?: 'not idempotent or no valid UTF-8');
});
fuzz_target('sanitizeKey', 'fuzz_value', static function (mixed $input): true|string {
    $key = Layout::sanitizeKey($input);
    // [\x00-\x1F\x7F] = control characters
    if (preg_match('/[\x00-\x1F\x7F]/', $key) === 1 || mb_strlen($key) > 255) {
        return 'control character or too long';
    }

    return fuzz_json_ok($key) && Layout::sanitizeKey($key) === $key ? true : 'not idempotent or no valid UTF-8';
});
fuzz_target('sanitizeIcon', 'fuzz_value', static function (mixed $input): true|string {
    $icon = Layout::sanitizeIcon($input);
    // Classes of letters, digits, "_" and "-" separated by single spaces, none of the plugin's ("mm-")
    if ($icon !== '' && preg_match('/^[a-z0-9_-]+( [a-z0-9_-]+)*$/', $icon) !== 1) {
        return "not a list of classes: \"$icon\"";
    }
    if (preg_match('/(^| )mm-/', $icon) === 1 || mb_strlen($icon) > 100) {
        return 'class of the plugin or too long';
    }

    return Layout::sanitizeIcon($icon) === $icon ? true : 'not idempotent';
});
fuzz_target('sanitizeUrl', 'fuzz_value', static function (mixed $input): true|string {
    $url = Layout::sanitizeUrl($input);
    $problem = url_problem($url);

    return $problem === '' && Layout::sanitizeUrl($url) === $url ? true : ($problem ?: 'not idempotent');
});
fuzz_target('sanitizeDate', 'fuzz_value', static function (mixed $input): true|string {
    $date = Layout::sanitizeDate($input);

    return $date === '' || (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $date === $input) ? true : "invalid date \"$date\"";
});
fuzz_target('sanitizeProfiles', 'fuzz_value', static function (mixed $input): true|string {
    return ids_problem(Layout::sanitizeProfiles($input)) ?: true;
});

section('Settings and other stored data');
fuzz_target('Preferences::sanitize: only known settings with allowed values', static fn() => fuzz_chance(50) ? fuzz_value(2)
    : array_map(static fn() => fuzz_chance(50) ? fuzz_string() : fuzz_scalar(), array_flip(array_keys(Preferences::CHOICES))), static function (mixed $input): true|string {
        $settings = Preferences::sanitize($input);
        foreach (Preferences::CHOICES as $name => $choices) {
            if (!in_array($settings[$name] ?? null, $choices, true)) {
                return "$name not allowed";
            }
        }

        return array_keys($settings) === array_keys(Preferences::CHOICES) ? true : 'unknown setting kept';
    });
$appearance_fields = array_keys(Appearance::sanitize([]));
fuzz_target('Appearance::sanitize: valid settings, stable when cleaned again', static fn() => fuzz_chance(20) ? fuzz_value(2)
    : array_map(static fn() => fuzz_chance(50) ? fuzz_string() : fuzz_scalar(), array_flip($appearance_fields)), static function (mixed $input) use ($appearance_fields): true|string {
        $settings = Appearance::sanitize($input);
        if (array_keys($settings) !== $appearance_fields) {
            return 'other fields';
        }
        foreach (['bg', 'panel_bg', 'flyout_color', 'panel_flyout_color'] as $field) {
            if ($settings[$field] !== '' && preg_match('/^#[0-9a-f]{6}$/', $settings[$field]) !== 1) {
                return "$field is no colour";
            }
        }
        // Files only by a name of the image store (no path)
        foreach (array_keys(Appearance::FILE_KEYS) as $field) {
            if ($settings[$field] !== '' && preg_match(Appearance::FILE_PATTERN, $settings[$field]) !== 1) {
                return "$field is no name of the image store";
            }
        }
        // Everything goes into a stylesheet: no character that could end a CSS value
        foreach ($settings as $field => $value) {
            if (is_string($value) && preg_match('/[;{}<>"\'\\\\\s]/', $value) === 1) {
                return "$field with a character that could leave the stylesheet value";
            }
        }

        return Appearance::sanitize($settings) === $settings ? true : 'not idempotent';
    });
fuzz_target('Appearance::color', 'fuzz_value', static function (mixed $input): true|string {
    $color = Appearance::color($input);

    return $color === '' || preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? true : "no colour: $color";
});

/**
 * A random text of own CSS: pieces of declarations, of other CSS and of code that must never pass
 * (selectors, braces, @rules, escapes, external addresses, script), mixed with random strings.
 */
function fuzz_css_text(): string
{
    $name = bin2hex(random_bytes(20)) . fuzz_pick(['.png', '.jpg', '.gif', '.PNG']);
    $pieces = ['color', 'background', 'border-radius', '-webkit-line-clamp', '--x', 'Behavior', '-moz-binding', ':', ': ', ';', ' ', "\n", "\t", '{', '}',
        '"', "'", '(', ')', 'red', '#fff', '8px', '!important', 'var(--tblr-primary)', 'linear-gradient(red, blue)', '"Open Sans"', '/*', '*/',
        '@import', '@media', '\\', '\\75 rl(', '<', '</style>', '>', 'expression(', 'Expression (', 'javascript:', 'JavaScript :', 'vbscript:',
        'url(', 'URL( ', 'url("', "url('", 'https://evil.example/x.png', '//evil.example', '/glpi', '/../', '/./', 'data:image/png;base64,AAAA',
        '/plugins/menumanager/image/', $name, 'image-set(', '-webkit-image-set(', 'cross-fade(', 'element(#x)', 'src(', 'paint(x)', "\x00", "\x7F"];
    $text = '';
    for ($i = mt_rand(1, 40); $i > 0; $i--) {
        $text .= fuzz_chance(90) ? fuzz_pick($pieces) : fuzz_string();
    }

    return $text;
}

fuzz_target('Appearance::sanitizeCss: only declarations of the catalog\'s parts, nothing that leaves them, loads anything or runs code', static fn() => fuzz_chance(10) ? fuzz_value(2)
    : array_map(static fn() => fuzz_chance(90) ? fuzz_css_text() : fuzz_scalar(), array_flip(array_merge(
        array_filter(array_keys(Appearance::CSS_PARTS), static fn(): bool => fuzz_chance(20)),
        fuzz_chance(20) ? [fuzz_string(), 'evil'] : [],
    ))), static function (mixed $input): true|string {
        $css = Appearance::sanitizeCss($input);
        if (array_diff_key($css, Appearance::CSS_PARTS) !== [] || count($css) > Appearance::CSS_MAX_PARTS) {
            return 'part not in the catalog, or too many';
        }
        foreach ($css as $key => $text) {
            if ($text === '' || mb_strlen($text) > Appearance::CSS_MAX_LENGTH) {
                return "$key: empty or too long";
            }
            // Characters that could leave a declaration or the stylesheet, escapes, @rules, code
            if (preg_match('/[{}<>@\\\\\x00-\x09\x0B-\x1F\x7F]/', $text) === 1 || preg_match('/expression *\(|javascript *:|vbscript *:|(?<![a-z-])behavior|-moz-binding/i', $text) === 1) {
                return "$key: forbidden character or code: " . mb_substr($text, 0, 200);
            }
            // Every url() one of the image store (in its one form), no other function loading anything
            $rest = Cast::string(preg_replace('~url\("/plugins/menumanager/image/([^"]*)"\)~', '', $text, -1, $count));
            if ($count > 0 && preg_match_all('~url\("/plugins/menumanager/image/([^"]*)"\)~', $text, $found) > 0
                && array_filter($found[1], static fn(string $name): bool => !fuzz_store_name($name)) !== []) {
                return "$key: url() with another name than one of the image store: " . mb_substr($text, 0, 200);
            }
            if (preg_match('/(?:url|image|image-set|cross-fade|element|src|paint) ?\(/i', $rest) === 1) {
                return "$key: address outside the image store: " . mb_substr($text, 0, 200);
            }
            // One declaration "property: value;" per line, the property a CSS name
            foreach (explode("\n", $text) as $line) {
                if (preg_match('/^-?[a-z][a-z0-9-]*: [^;]+;$/', $line) !== 1) {
                    return "$key: no declaration: $line";
                }
            }
        }

        return Appearance::sanitizeCss($css) === $css ? true : 'not idempotent';
    });
fuzz_target('Favorites::normalizePage: only pages of this GLPI', 'fuzz_string', static function (mixed $input): true|string {
    $page = Favorites::normalizePage((string) $input);
    if ($page === '') {
        return true;
    }
    if (url_problem($page) !== '' || !str_starts_with($page, '/') || str_starts_with($page, '/plugins/menumanager/') || str_starts_with($page, '/ajax/')) {
        return "page not allowed: $page";
    }

    return str_contains($page, 'mm_view=') ? 'menu options left in the address' : (Favorites::normalizePage($page) === $page ? true : 'not idempotent');
});
fuzz_target('Favorites::sanitizeEntries: own entries only, clean', static fn() => fuzz_chance(80) ? fuzz_entries() : fuzz_value(3), static function (mixed $input): true|string {
    foreach (Favorites::sanitizeEntries($input) as $entry) {
        if (!$entry['custom']) {
            return 'entry of GLPI among the favorites';
        }
        $problem = node_problem($entry) ?: url_problem($entry['url'] ?? '');
        if ($problem !== '') {
            return "entry not clean: $problem";
        }
    }

    return true;
});
fuzz_target('Recent::sanitize: stored list stays storable', static fn() => fuzz_chance(70)
    ? array_map(static fn() => ['itemtype' => fuzz_scalar(), 'id' => fuzz_scalar(), 'name' => fuzz_scalar(), 'icon' => fuzz_scalar()], range(0, mt_rand(0, 30)))
    : fuzz_value(3), static function (mixed $input): true|string {
        $items = Recent::sanitize($input);
        foreach ($items as $item) {
            if ($item['id'] <= 0 || $item['itemtype'] === '' || mb_strlen($item['name']) > Layout::MAX_LABEL) {
                return 'item not clean';
            }
        }

        return fuzz_json_ok($items) ? true : 'cannot be stored as JSON: ' . json_last_error_msg();
    });

fuzz_target('Frequent::sanitize and add: clean scores, at most STORED, storable', static fn() => fuzz_chance(70)
    ? array_combine(array_map(static fn() => fuzz_chance(60) ? sprintf('%08x', mt_rand(0, 0xffffff)) : fuzz_string(), range(0, 50)), array_map(static fn() => ['s' => fuzz_chance(50) ? mt_rand(-5, 100) / 3 : fuzz_scalar(), 'd' => fuzz_chance(50) ? date('Y-m-d', mt_rand(0, 2000000000)) : fuzz_scalar()], range(0, 50)))
    : fuzz_value(3), static function (mixed $input): true|string {
        $scores = Frequent::sanitize($input);
        foreach ($scores as $key => $score) {
            if (preg_match('/^[0-9a-f]{8}$/', (string) $key) !== 1 || $score['s'] <= 0 || !is_finite($score['s']) || Layout::sanitizeDate($score['d']) !== $score['d']) {
                return "score not clean: $key";
            }
        }
        $added = Frequent::add($scores, 'abcdef01', '2026-11-04');
        $ranked = Frequent::ranking($added, '2026-11-04');

        return count($scores) <= Frequent::STORED && count($added) <= Frequent::STORED && isset($added['abcdef01']) && Frequent::sanitize($scores) === $scores
            && array_diff($ranked, array_keys($added)) === [] && fuzz_json_ok($added) ? true : 'too many, not idempotent, clicked key lost or not storable';
    });
fuzz_target('Frequent::withGroup: any menu, only pages of GLPI added, never an error', static fn() => fuzz_chance(70)
    ? ['s' . mt_rand(0, 3) => ['icon' => fuzz_chance(20) ? 'mm-hidden' : 'ti', 'content' => array_map(static fn() => ['title' => fuzz_scalar(), 'page' => fuzz_chance(50) ? fuzz_pick(['/front/ticket.php', '/plugins/menumanager/go/c1', 'https://x', MenuRenderer::SEPARATOR_PAGE]) : fuzz_scalar(),
        'icon' => 'ti mm-k-' . sprintf('%08x', mt_rand(0, 3)) . (fuzz_chance(20) ? ' mm-hidden' : '')], range(0, 5))]]
    : fuzz_value(4), static function (mixed $input): true|string {
        $menu = is_array($input) ? $input : [];
        $with = Frequent::withGroup($menu, ['00000000', '00000001', '00000002', '00000003'], [], 'F', 'G');
        foreach ($with['mm-' . Favorites::SECTOR_ID]['content'] ?? [] as $key => $item) {
            if (str_starts_with((string) $key, Frequent::CONTENT_PREFIX) && $key !== Frequent::CONTENT_PREFIX . 'heading' && Favorites::normalizePage(Cast::string($item['page'] ?? '')) === '') {
                return 'a page that cannot be a favorite was added';
            }
        }

        return true;
    });

fuzz_target('HelpRatings::sanitize: keys, 1 to 5 stars, dates', static fn() => fuzz_chance(70)
    ? array_combine(array_map(static fn() => fuzz_chance(60) ? fuzz_pick(['start', 'links', 'faq-embed']) : fuzz_string(), range(0, 5)), array_map(static fn() => ['rating' => fuzz_scalar(), 'date' => fuzz_scalar(), 'sent' => fuzz_scalar()], range(0, 5)))
    : fuzz_value(3), static function (mixed $input): true|string {
        $ratings = HelpRatings::sanitize($input);
        foreach ($ratings as $key => $rating) {
            if (preg_match(HelpRatings::KEY_PATTERN, (string) $key) !== 1 || $rating['rating'] < 1 || $rating['rating'] > 5 || Layout::sanitizeDate($rating['date']) !== $rating['date']) {
                return "rating not clean: $key";
            }
        }

        return count($ratings) <= HelpRatings::MAX_RATINGS && HelpRatings::sanitize($ratings) === $ratings && fuzz_json_ok($ratings) ? true : 'too many, not idempotent or not storable';
    });

section('Import and addresses');
fuzz_target('Transfer::readReferences: ids and names of a file', static fn() => fuzz_chance(70)
    ? ['references' => ['profiles' => fuzz_value(2), 'searches' => fuzz_value(2), 'groups' => fuzz_value(2), 'entities' => fuzz_value(2), 'targets' => fuzz_value(3)]]
    : fuzz_value(4), static function (mixed $input): true|string {
        $references = Transfer::readReferences($input);
        if ($references === null) {
            return true;
        }
        foreach (['profiles', 'groups', 'entities'] as $kind) {
            foreach ($references[$kind] ?? [] as $id => $name) {
                if (!is_int($id) || !is_string($name)) {
                    return "$kind: id or name of a wrong type";
                }
            }
        }

        return true;
    });
// The address of GET /qr?data=… (QrController): any text or value, also long ones around the limit
fuzz_target('QrCode::data and QrCode::svg: address of a QR code', static fn(): mixed => match (mt_rand(0, 3)) {
    0       => fuzz_value(2),
    1       => fuzz_pick(['https://', 'mailto:', 'tel:']) . str_repeat(fuzz_pick(['a', 'ä', '1', '%20']), fuzz_pick([1, 10, 500, 980, 999, 1000, 1001, 1500])),
    default => fuzz_string(),
}, static function (mixed $input): true|string {
    $data = QrCode::data($input);
    // Dangerous schemes (any case, also behind spaces) are never accepted
    // ^\s*(javascript|data|vbscript|file): = one of these schemes at the start, after optional whitespace
    if (is_string($input) && preg_match('/^\s*(javascript|data|vbscript|file):/i', $input) === 1 && $data !== null) {
        return 'dangerous scheme accepted: ' . $input;
    }
    if ($data === null) {
        return true;
    }
    // ^(https?:\/\/|mailto:|tel:) = only another website, an e-mail or a phone link
    if (preg_match('/^(https?:\/\/|mailto:|tel:)/i', $data) !== 1 || mb_strlen($data) > QrCode::MAX_DATA) {
        return 'address of a wrong kind or too long accepted: ' . $data;
    }
    $svg = QrCode::svg($data);
    // An SVG document: an XML declaration or "<svg" at the start, "</svg>" at the end
    if ((!str_starts_with($svg, '<?xml') && !str_starts_with($svg, '<svg')) || !str_contains($svg, '</svg>')) {
        return 'no SVG for ' . $data;
    }

    return true;
}, min(fuzz_runs(), 200));
fuzz_target('Transfer::adapt: an imported layout with any references', 'fuzz_layout', static function (mixed $input): true|string {
    $references = Transfer::readReferences(['references' => ['profiles' => fuzz_value(1), 'searches' => fuzz_value(2), 'targets' => fuzz_value(2)]]) ?? ['profiles' => [], 'searches' => [], 'targets' => []];
    $adapted = Transfer::adapt(Layout::sanitize($input), $references, [4 => 'Technician', 1 => 'Self-Service'], [5 => ['name' => 'Open tickets', 'itemtype' => 'Ticket']]);

    return is_array($adapted) && fuzz_json_ok($adapted) ? true : 'result cannot be stored as JSON';
});
fuzz_target('Transfer::adapt: with a list of profiles, no profile id of the file is kept unchecked', 'fuzz_layout', static function (mixed $input): true|string {
    $references = Transfer::readReferences(['references' => ['profiles' => fuzz_value(1), 'searches' => [], 'targets' => []]]) ?? ['profiles' => [], 'searches' => [], 'targets' => []];
    $adapted = Transfer::adapt(Layout::sanitize($input), $references, [4 => 'Technician', 1 => 'Self-Service'], []);
    // Every profile left in a visible section or entry must be one of this installation
    foreach ($adapted['layout']['sectors'] as $sector) {
        foreach (array_merge([$sector], $sector['entries']) as $node) {
            if (!($node['hidden'] ?? false) && array_diff($node['profiles'] ?? [], [1, 4]) !== []) {
                return 'unknown profile kept: ' . json_encode($node['profiles'] ?? []);
            }
        }
    }

    return true;
});
fuzz_target('Transfer::adapt: the mark of profiles not found only on hidden nodes without profiles', 'fuzz_layout', static function (mixed $input): true|string {
    $references = Transfer::readReferences(['references' => ['profiles' => fuzz_value(1), 'searches' => [], 'targets' => []]]) ?? ['profiles' => [], 'searches' => [], 'targets' => []];
    // (the input's own marks are taken out: only those set by the import are checked)
    $clean = Layout::sanitize($input);
    foreach ($clean['sectors'] as $s => $sector) {
        unset($clean['sectors'][$s]['lost_profiles']);
        foreach ($sector['entries'] as $e => $entry) {
            unset($clean['sectors'][$s]['entries'][$e]['lost_profiles']);
        }
    }
    $adapted = Transfer::adapt($clean, $references, [4 => 'Technician'], []);
    foreach ($adapted['layout']['sectors'] as $sector) {
        foreach (array_merge([$sector], $sector['entries']) as $node) {
            if (isset($node['lost_profiles']) && (!$node['hidden'] || ($node['profiles'] ?? []) !== [])) {
                return 'marked, but visible or still limited: ' . json_encode($node);
            }
        }
    }

    return true;
});
fuzz_target('Transfer::hideLimited: no own node limited to profiles, groups or entities stays visible', 'fuzz_layout', static function (mixed $input): true|string {
    $result = Transfer::hideLimited(Layout::sanitize($input));
    foreach ($result['layout']['sectors'] as $sector) {
        foreach (array_merge([$sector], $sector['entries']) as $node) {
            $limited = ($node['profiles'] ?? []) !== [] || ($node['groups'] ?? []) !== [] || ($node['entities'] ?? []) !== [];
            if ($node['custom'] && $limited && !$node['hidden']) {
                return 'limited node visible: ' . json_encode($node);
            }
        }
    }

    return layout_problem(Layout::sanitize($result['layout']));
});
fuzz_target('Layout::visibleOnly: only what the user sees, no logins or lost profiles left', 'fuzz_layout', static function (mixed $input): true|string {
    $audience = new Audience([3], [0], '2027-01-15', 'jdoe', static fn(string $right, int $bit): bool => $right === 'ticket');
    $seen = Layout::visibleOnly(Layout::sanitize($input), 4, $audience);
    foreach ($seen['sectors'] as $sector) {
        foreach (array_merge([$sector], $sector['entries']) as $node) {
            if (isset($node['users']) || isset($node['not_users']) || isset($node['lost_profiles'])) {
                return 'logins or profile names left: ' . json_encode($node);
            }
            if ($node['custom'] && ($node['hidden'] || !Layout::isVisibleFor($node, 4, $audience))) {
                return 'own node the user does not see: ' . json_encode($node);
            }
        }
    }

    return fuzz_json_ok($seen) ? true : 'cannot be stored as JSON';
});
fuzz_target('AutoHide::query: any settings and forced menus (page option "Hide the menus"), only known values in the query', static fn() => [fuzz_chance(70) ? [
    'autohide_glpi' => fuzz_pick(['on', 'off', fuzz_string()]), 'autohide_footer' => fuzz_pick(['on', 'off']),
    'autohide_mode' => fuzz_pick(['overlay', 'push']), 'autohide_edge' => fuzz_pick(['2', '4', '8']),
] : fuzz_value(2), fuzz_chance(50) ? ['glpi', 'panel'] : fuzz_value(1), fuzz_value(0)], static function (mixed $input): true|string {
    [$settings, $force, $side] = (array) $input + [[], [], ''];
    $force = array_values(array_filter(Cast::array($force), is_string(...)));
    $query = AutoHide::query(array_map(Cast::string(...), array_filter(Cast::array($settings), is_string(...), ARRAY_FILTER_USE_KEY)), Cast::string($side), 1400, $force);
    parse_str($query, $parsed);
    $menus = $query === '' ? [] : explode(',', Cast::string($parsed['m'] ?? ''));
    if (array_diff($menus, AutoHide::MENUS) !== []) {
        return 'unknown menu in the query: ' . $query;
    }
    // Every forced menu of MENUS is in the query (the page option must hide them in any case)
    if (array_diff(array_intersect($force, AutoHide::MENUS), $menus) !== []) {
        return 'forced menu missing: ' . $query;
    }

    return $query === '' || in_array($parsed['side'] ?? '', ['left', 'right'], true) ? true : 'unknown side: ' . $query;
});
fuzz_target('Layout::withParts: any two layouts and parts, a clean layout without footer links to missing own sections', static fn() => [fuzz_layout(), fuzz_layout(), array_values(array_filter(Layout::PARTS, static fn(): bool => fuzz_chance(50)))], static function (mixed $input): true|string {
    [$target, $source, $parts] = (array) $input + [[], [], []];
    $target = Layout::sanitize($target);
    $source = Layout::sanitize($source);
    $merged = Layout::withParts($target, $source, Cast::array($parts) === [] ? ['footer'] : array_values(array_map(Cast::string(...), Cast::array($parts))));
    if (Layout::sanitize($merged) !== $merged || !fuzz_json_ok($merged)) {
        return 'not clean or not storable';
    }
    $own = [];
    foreach (array_merge($target['sectors'], $source['sectors']) as $sector) {
        if ($sector['custom']) {
            $own[$sector['id']] = true;
        }
    }
    $have = array_column($merged['sectors'], 'id');
    foreach (array_merge($merged['footer']['entries'] ?? [], $merged['header']['entries'] ?? []) as $entry) {
        if (($entry['kind'] ?? '') === 'section' && isset($own[$entry['key'] ?? '']) && !in_array($entry['key'] ?? '', $have, true)) {
            return 'footer or header refers to a missing own section ' . ($entry['key'] ?? '');
        }
    }

    return true;
});
fuzz_target('Layout::withRequired: any own menu and shared layout, no entry id twice', static fn() => [fuzz_layout(), fuzz_layout()], static function (mixed $input): true|string {
    [$personal, $shared] = (array) $input + [[], []];
    $merged = Layout::withRequired(Layout::sanitize($personal), Layout::sanitize($shared));
    $ids = [];
    foreach ($merged['sectors'] as $sector) {
        foreach ($sector['entries'] as $entry) {
            if (isset($ids[$entry['id']])) {
                return 'entry ' . $entry['id'] . ' twice';
            }
            $ids[$entry['id']] = true;
        }
    }

    return true;
});
fuzz_target('LinkTargets::parse: ids are positive integers', 'fuzz_string', static function (mixed $input): true|string {
    $target = LinkTargets::parse((string) $input);
    if ($target === null) {
        return true;
    }
    if (!in_array($target['kind'], LinkTargets::KINDS, true) || !is_int($target['id']) || $target['id'] < 0) {
        return 'invalid target';
    }

    return true;
});
fuzz_target('Placeholders::replaceAfterHost: the host never changes', static fn() => [
    fuzz_pick(['https://example.com/{login}?m={email}', 'https://example.com{login}', 'mailto:{email}?subject={login}', 'http://a/{entity}#{language}', fuzz_string()]),
    array_combine(Placeholders::NAMES, array_map(static fn() => fuzz_string(), Placeholders::NAMES)),
], static function (mixed $input): true|string {
    [$url, $values] = $input;
    $result = Placeholders::replaceAfterHost($url, $values);
    // Protocol and host: up to the first "/", "?" or "#" ("mailto:" up to the "?")
    $host = static fn(string $u): string => preg_match('/^(https?:\/\/[^\/?#]*|mailto:[^?]*)/i', $u, $m) === 1 ? $m[1] : '';
    if ($host($result) !== $host($url)) {
        return 'host changed: ' . $host($result);
    }
    // The values are encoded: no quote, angle bracket or whitespace comes in through them
    $added = str_replace(array_map(static fn($n) => '{' . $n . '}', Placeholders::NAMES), '', $url);

    return preg_match('/[\s"\'<>]/', $result) === 1 && preg_match('/[\s"\'<>]/', $added) !== 1 ? 'a value brought in a forbidden character' : true;
});

section('Menus of plugins');
// GLPI's menu comes from the plugins: any structure, names with HTML, any addresses
$fuzz_menu_item = static fn(): mixed => fuzz_chance(85) ? [
    'title' => fuzz_chance(80) ? fuzz_string() : fuzz_value(1),
    'page'  => fuzz_chance(70) ? fuzz_pick(['/front/a.php', '/plugins/' . fuzz_pick(['order', 'escalade', 'x']) . '/front/b.php', fuzz_string()]) : fuzz_value(1),
    'links' => fuzz_chance(80) ? array_combine(
        array_map(static fn() => fuzz_pick(['search', 'add', 'config', 'summary', '<i class="' . fuzz_string() . '"></i>' . fuzz_string(), fuzz_string()]), range(1, 4)),
        array_map(static fn() => fuzz_pick(['/front/c.php', 'javascript:x', fuzz_string(), fuzz_value(1)]), range(1, 4)),
    ) : fuzz_value(2),
] : fuzz_value(2);
$fuzz_menu = static fn(): mixed => fuzz_chance(90)
    ? [fuzz_pick(['tools', 'mine', fuzz_string()]) => ['title' => 'S', 'content' => [fuzz_pick(['pluginordermenu', 'glpiplugin\\escalade\\x', fuzz_string()]) => $fuzz_menu_item(), 'b' => $fuzz_menu_item()]], 'x' => fuzz_value(2)]
    : fuzz_value(3);
fuzz_target('PluginMenu::subPages: names plain text, addresses pages of GLPI', $fuzz_menu, static function (mixed $input): true|string {
    $pages = PluginMenu::subPages(is_array($input) ? $input : []);
    foreach ($pages as $list) {
        foreach ($list as $page) {
            if (!str_starts_with($page['url'], '/') || str_starts_with($page['url'], '//') || preg_match('/[\s"\'<>]/', $page['url']) === 1) {
                return 'address not a page of GLPI: ' . $page['url'];
            }
            if ($page['name'] === '' || str_contains($page['name'], '<') || mb_strlen($page['name']) > 100) {
                return 'name with HTML, empty or too long';
            }
            if (preg_match('/^[a-z0-9 _-]*$/', $page['icon']) !== 1) {
                return 'icon with other characters';
            }
        }
    }

    return fuzz_json_ok($pages) ? true : 'cannot be given to the page as JSON';
});
fuzz_target('PluginMenu::pluginOf: only active plugins', static fn() => [fuzz_pick(['pluginordermenu', 'glpiplugin\\escalade\\x', 'glpi\\plugin\\order\\y', fuzz_string()]), fuzz_pick(['/plugins/order/', '/marketplace/escalade', fuzz_string()])], static function (mixed $input): true|string {
    $plugin = PluginMenu::pluginOf($input[0], $input[1], ['order' => 'Order', 'escalade' => 'Escalade']);

    return $plugin === null || in_array($plugin, ['order', 'escalade'], true) ? true : 'unknown plugin ' . $plugin;
});

section('Footer, header and uploads');
fuzz_target('Footer::sanitize: settings valid, ids unique, storable', static fn() => fuzz_chance(80) ? [
    'hidden'  => fuzz_value(0),
    'fixed'   => fuzz_value(0),
    'full'    => fuzz_value(0),
    'align'   => fuzz_pick(['left', 'center', 'right', 'spread', fuzz_string()]),
    'entries' => fuzz_chance(85) ? array_merge(fuzz_entries(), [['kind' => 'section', 'key' => fuzz_pick(['assets', 'tools', fuzz_string()]), 'icon_only' => fuzz_value(0)], ['kind' => 'section', 'key' => fuzz_value(1)]]) : fuzz_value(2),
] : fuzz_value(3), static function (mixed $input): true|string {
    $footer = Footer::sanitize($input);
    if ($footer === null) {
        return is_array($input) ? 'an array gave no footer' : true;
    }
    if (!in_array($footer['align'], Footer::ALIGNS, true)) {
        return 'alignment ' . $footer['align'];
    }
    $ids = array_column($footer['entries'], 'id');
    if (count($ids) !== count(array_unique($ids))) {
        return 'an id twice';
    }
    foreach ($footer['entries'] as $entry) {
        if (!$entry['custom'] && ($entry['kind'] ?? '') !== Footer::SECTION_KIND) {
            return 'an entry of GLPI in the footer';
        }
        // "Icon only" only where something is left to see, and only as true
        if (array_key_exists('icon_only', $entry) && ($entry['icon_only'] !== true || !Footer::canBeIconOnly($entry))) {
            return 'icon only on ' . ($entry['kind'] ?? 'entry of GLPI') . ' ' . json_encode($entry['icon_only']);
        }
        if (($entry['kind'] ?? '') !== Footer::SECTION_KIND && ($problem = url_problem($entry['url'] ?? '')) !== '') {
            return $problem;
        }
    }
    $rendered = Footer::render($footer, 'de_DE', 4, null, null, '/glpi');

    return fuzz_json_ok($footer) && ($rendered === null || fuzz_json_ok($rendered)) ? true : 'cannot be stored or given to the page as JSON';
});
fuzz_target('Header::sanitize: settings valid, ids unique, parts of GLPI\'s top bar once each', static fn() => fuzz_chance(80) ? [
    'hidden'    => fuzz_value(0),
    'fixed'     => fuzz_value(0),
    'hide_glpi' => fuzz_value(0),
    'search_expand' => fuzz_value(0),
    'full'      => fuzz_value(0),
    'align'     => fuzz_pick(['left', 'center', 'right', 'spread', fuzz_string()]),
    'entries'   => fuzz_chance(85) ? array_merge(fuzz_entries(), [['kind' => fuzz_pick(['usermenu', 'search', 'breadcrumbs', fuzz_string()])], ['kind' => fuzz_pick(['usermenu', 'search'])],
        ['kind' => 'section', 'key' => fuzz_pick(['assets', 'tools', fuzz_string()]), 'icon_only' => fuzz_value(0)],
        ['kind' => 'breadcrumbs', 'icon_only' => fuzz_value(0)],
        ['custom' => true, 'id' => 'cfz' . substr(md5(fuzz_string()), 0, 8), 'label' => fuzz_string(), 'icon' => fuzz_pick(['ti ti-book', '', fuzz_string()]), 'url' => 'https://example.org/', 'icon_only' => fuzz_value(0)]]) : fuzz_value(2),
] : fuzz_value(3), static function (mixed $input): true|string {
    $header = Header::sanitize($input);
    if ($header === null) {
        return is_array($input) ? 'an array gave no header' : true;
    }
    if (!in_array($header['align'], Footer::ALIGNS, true)) {
        return 'alignment ' . $header['align'];
    }
    $ids = array_column($header['entries'], 'id');
    if (count($ids) !== count(array_unique($ids))) {
        return 'an id twice';
    }
    foreach ($header['entries'] as $entry) {
        $kind = $entry['kind'] ?? '';
        if (!$entry['custom'] && $kind !== Footer::SECTION_KIND && !in_array($kind, Footer::WIDGETS, true)) {
            return 'an entry of GLPI in the header';
        }
        // "Icon only" only where something is left to see, and only as true
        if (array_key_exists('icon_only', $entry) && ($entry['icon_only'] !== true || !Footer::canBeIconOnly($entry))) {
            return 'icon only on ' . $kind . ' ' . json_encode($entry['icon_only']);
        }
    }
    // GLPI's top bar hidden only with the user menu in it
    if (Header::hidesGlpi($header) && !in_array('usermenu', array_column($header['entries'], 'kind'), true)) {
        return 'GLPI\'s top bar hidden without the user menu';
    }
    $rendered = Header::render($header, 'de_DE', 4, null, null, '/glpi');

    return fuzz_json_ok($header) && ($rendered === null || fuzz_json_ok($rendered)) ? true : 'cannot be stored or given to the page as JSON';
});
/**
 * Whether $name is a name of the image store, checked here on its own (not with the pattern of the
 * plugin): at most 100 characters; an old name (40 lowercase hexadecimal digits) or a new one
 * (kind "logo", "background" or "text" and one or more "-word" of a-z and 0-9); ".png" or ".jpg".
 */
function fuzz_store_name(string $name): bool
{
    return strlen($name) <= 100 && preg_match('/^(?:[0-9a-f]{40}|(?:logo|background|text)(?:-[a-z0-9]+)+)\.(?:png|jpg)$/D', $name) === 1;
}

fuzz_target('Appearance::fileSlug: any file name gives a part of a name of a-z, 0-9 and single "-", at most ' . Appearance::MAX_FILE_SLUG . ' characters', static fn() => fuzz_chance(70)
    ? fuzz_pick(['', '../', 'C:\\x\\', '/etc/']) . fuzz_string() . fuzz_pick(['', '.png', '.JPG', '.', '..', '.tar.gz'])
    : str_repeat(fuzz_string(), random_int(1, 30)), static function (mixed $input): true|string {
        $slug = Appearance::fileSlug((string) $input);
        if (strlen($slug) > Appearance::MAX_FILE_SLUG || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1) {
            return 'not a valid part of a name: ' . json_encode($slug);
        }
        foreach (Appearance::FILE_KINDS as $kind) {
            if (!Appearance::isFileName($kind . '-' . $slug . '.png') || !fuzz_store_name($kind . '-' . $slug . '.jpg')) {
                return 'no valid name with kind ' . $kind . ': ' . $slug;
            }
        }

        return true;
    });
fuzz_target('Appearance::isFileName: only names of the store, never a path', static fn() => fuzz_pick([
    fuzz_string(), bin2hex(random_bytes(20)) . fuzz_pick(['.png', '.jpg', '.gif', '']), fuzz_pick(Appearance::FILE_KINDS) . '-' . fuzz_string() . fuzz_pick(['.png', '.jpg']),
    fuzz_pick(['', '../', '/', '..\\', 'x/']) . fuzz_pick(Appearance::FILE_KINDS) . '-' . str_repeat(fuzz_pick(['a', 'b-', '1', '-', '.', '/']), random_int(1, 120)) . fuzz_pick(['.png', '.jpg', '.png/..', "\n"]),
]), static function (mixed $input): true|string {
    $name = (string) $input;
    $accepted = Appearance::isFileName($name);
    if ($accepted !== fuzz_store_name($name)) {
        return ($accepted ? 'accepted: ' : 'refused: ') . json_encode($name);
    }
    if ($accepted && (str_contains($name, '/') || str_contains($name, '\\') || substr_count($name, '.') !== 1)) {
        return 'accepted a path: ' . json_encode($name);
    }

    return true;
});
fuzz_target('Appearance::renameImages: any layout and names, a clean layout afterwards', static fn() => [fuzz_layout(), fuzz_chance(50) ? [fuzz_pick(['text-a.png', 'logo-b.png', fuzz_string()]) => fuzz_pick(['', 'text-a-2.png', fuzz_string()])] : []], static function (mixed $input): true|string {
    [$layout, $map] = (array) $input + [[], []];
    $renamed = Appearance::renameImages(Cast::array($layout), array_map(static fn($value): string => Cast::string($value), array_filter(Cast::array($map), static fn($key): bool => is_string($key), ARRAY_FILTER_USE_KEY)), fuzz_chance(50));

    return layout_problem(Layout::sanitize($renamed));
});
fuzz_target('UploadScan::find: any bytes, never an error', static fn() => fuzz_chance(50) ? "\x89PNG\r\n\x1a\n" . fuzz_string() . fuzz_string() : fuzz_string(), static function (mixed $input): true|string {
    $found = UploadScan::find((string) $input, fuzz_chance(50));

    return $found === null || is_string($found) ? true : 'no answer';
});
fuzz_target('UploadScan::findInJson: any decoded file, never an error; a marker in any text is found', static fn() => [fuzz_value(4), fuzz_pick(['', '<script>', '<?php ', '<img src=x onerror=y>', "java\tscript:", '<iframe'])], static function (mixed $input): true|string {
    [$value, $marker] = (array) $input + [null, ''];
    $found = UploadScan::findInJson($value);
    if ($found !== null && !in_array($found, ['PHP code', 'JavaScript', 'HTML'], true)) {
        return 'unknown kind ' . $found;
    }
    // The marker put into a text somewhere in the value (also as a key) must be found
    if ($marker !== '' && UploadScan::findInJson(['x' => [$value, fuzz_string() . Cast::string($marker) . fuzz_string()]]) === null) {
        return 'marker not found: ' . json_encode($marker);
    }

    return true;
});

section('Formatted text');
/** Random HTML: allowed and forbidden elements, attributes and addresses, nested and broken. */
function fuzz_html(int $depth = 3): string
{
    $html = '';
    $count = random_int(0, 4);
    for ($i = 0; $i < $count; $i++) {
        $tag = fuzz_pick(['p', 'b', 'i', 'u', 's', 'h1', 'h4', 'ul', 'ol', 'li', 'a', 'div', 'span', 'script', 'style', 'iframe', 'img', 'svg', 'table', 'td', 'br', 'hr', 'blockquote', 'pre', 'code', 'x-y']);
        $attributes = fuzz_pick(['', ' onclick="alert(1)"', ' style="color:red"', ' href="javascript:alert(1)"', ' href="/front/a.php"', ' href="https://e.org"', ' href="' . fuzz_string() . '"', ' src=x onerror=alert(1)', ' ' . fuzz_string(), fuzz_image_attributes()]);
        $inner = $depth > 0 && fuzz_chance(60) ? fuzz_html($depth - 1) : htmlspecialchars(fuzz_string(), ENT_QUOTES | ENT_SUBSTITUTE);
        $html .= fuzz_chance(90) ? "<$tag$attributes>$inner</$tag>" : "<$tag$attributes>$inner";
    }

    return $html . (fuzz_chance(20) ? fuzz_string() : '');
}
/**
 * Attributes of an image in a formatted text: addresses of the plugin's image store (with and
 * without GLPI's path or host) and of anything else, random alternative texts and widths, events.
 */
function fuzz_image_attributes(): string
{
    $name = fuzz_pick([bin2hex(random_bytes(20)), 'text-' . Appearance::fileSlug(fuzz_string()), 'logo-x', 'background-a-2', 'text--x', 'icon-x', '../text-x', 'text-' . str_repeat('a', 96)])
        . fuzz_pick(['.png', '.jpg', '.gif', '.svg', '', '.png/../x']);
    $src  = fuzz_pick([
        '/plugins/menumanager/image/' . $name,
        '/glpi/plugins/menumanager/image/' . $name,
        'https://glpi.example/plugins/menumanager/image/' . $name,
        '//e.org/plugins/menumanager/image/' . $name,
        '/plugins/menumanager/image/' . $name . '?x=' . rawurlencode(fuzz_string()),
        'https://tracker.example/pixel.png',
        'javascript:alert(1)',
        'data:image/png;base64,iVBORw0KGgo=',
        fuzz_string(),
    ]);

    return ' src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE) . '"'
        . (fuzz_chance(70) ? ' alt="' . htmlspecialchars(fuzz_chance(10) ? str_repeat(fuzz_string(), 50) : fuzz_string(), ENT_QUOTES | ENT_SUBSTITUTE) . '"' : '')
        . (fuzz_chance(50) ? ' width="' . htmlspecialchars(fuzz_pick([(string) random_int(-5, 5000), '50%', '0', '012', fuzz_string()]), ENT_QUOTES | ENT_SUBSTITUTE) . '"' : '')
        . (fuzz_chance(30) ? ' onerror="alert(1)" style="x" title="t"' : '');
}

/**
 * Whether an attribute of a cleaned element is allowed: the checked address of a link (with its
 * target and rel), or an image of the store (src without GLPI's path), its plain alt (at most
 * HtmlText::MAX_ALT characters) and its width (1 to HtmlText::MAX_IMAGE_WIDTH).
 */
function fuzz_allowed_attribute(string $element, string $name, string $value): bool
{
    if ($element === 'a') {
        return in_array($name, ['target', 'rel'], true)
            // An address of GLPI (one "/"), another website, an e-mail or a phone link
            || ($name === 'href' && preg_match('/^(\/(?!\/)|https?:\/\/|mailto:|tel:)/i', $value) === 1);
    }
    if ($element !== 'img') {
        return false;
    }

    return match ($name) {
        // Exactly the address of the image store and a file name of it (see fuzz_store_name())
        'src'   => str_starts_with($value, '/plugins/menumanager/image/') && fuzz_store_name(substr($value, strlen('/plugins/menumanager/image/'))),
        'alt'   => !str_contains($value, '<') && !str_contains($value, '>') && mb_strlen($value) <= HtmlText::MAX_ALT,
        // 1 to 4 digits without a leading zero, at most the widest image
        'width' => preg_match('/^[1-9][0-9]{0,3}$/', $value) === 1 && (int) $value <= HtmlText::MAX_IMAGE_WIDTH,
        default => false,
    };
}

fuzz_target('HtmlText::sanitize: no code, allowed elements only, cleaning again changes nothing', static fn() => fuzz_chance(90) ? fuzz_html() : fuzz_value(1), static function (mixed $input): true|string {
    $html = HtmlText::sanitize($input, 20000);
    // Read back as HTML: only allowed elements, no attribute but the checked address of links
    // (text such as "onclick=" inside an element is only text, no problem)
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
    libxml_clear_errors();
    foreach ($document->getElementsByTagName('*') as $element) {
        $name = strtolower($element->nodeName);
        if (!in_array($name, ['html', 'body', 'div', 'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'h3', 'h4', 'h5', 'ul', 'ol', 'li', 'blockquote', 'code', 'pre', 'hr', 'a', 'img'], true)) {
            return 'forbidden element ' . $name . ': ' . mb_substr($html, 0, 200);
        }
        foreach ($element->attributes ?? [] as $attribute) {
            if (!fuzz_allowed_attribute($name, $attribute->name, $attribute->value)) {
                return 'forbidden attribute ' . $attribute->name . '="' . $attribute->value . '"';
            }
        }
        // An image always has its address
        if ($name === 'img' && !$element->hasAttribute('src')) {
            return 'image without address: ' . mb_substr($html, 0, 200);
        }
    }
    if (!fuzz_json_ok($html)) {
        return 'cannot be stored as JSON';
    }

    return HtmlText::sanitize($html, 20000) === $html ? true : 'cleaning again changes it: ' . mb_substr($html, 0, 200);
});

fuzz_target('HtmlText images: only the store, found again by imageNames(), the page address with GLPI\'s path', static fn() => '<p>' . htmlspecialchars(fuzz_string(), ENT_QUOTES | ENT_SUBSTITUTE) . '<img' . fuzz_image_attributes() . '></p>', static function (mixed $input): true|string {
    $html = HtmlText::sanitize($input, 20000);
    $names = HtmlText::imageNames($html);
    // Every image kept is one of the store (no other address can be in the result at all)
    if (substr_count($html, '<img') !== count($names) || substr_count($html, 'src="' . HtmlText::IMAGE_PATH) !== count($names)) {
        return 'image not of the store kept: ' . mb_substr($html, 0, 200);
    }
    // For the page: GLPI's path in front of the store's address of every image, nothing else changed
    $page = HtmlText::withRootDoc($html, '/glpi');

    return $page === str_replace('src="' . HtmlText::IMAGE_PATH, 'src="/glpi' . HtmlText::IMAGE_PATH, $html) ? true : 'unexpected address for the page: ' . mb_substr($page, 0, 200);
});

section('Who sees it?, clean up, what a version changed, templates');
// "Clean up" gets the layout of the editor from the request (cleaned first, but completed fields of
// the editor stay raw, see ToolsController::withEditorFields()): never an error, only known kinds,
// ids of the layout, details that can be sent as JSON
fuzz_target('Cleanup::find: known kinds, ids of the layout, JSON', static fn(): array => [fuzz_layout(), fuzz_value()], static function (mixed $input): true|string {
    [$raw, $extra] = Cast::array($input) + [null, null];
    // (as the controller passes it: cleaned, completed or not)
    $layout = fuzz_chance(50) ? Layout::complete(Layout::sanitize($raw), native_menu()) : Layout::sanitize($raw);
    $known = ['today' => '2027-01-01', 'groups' => [1], 'entities' => [0], 'profiles' => [4], 'missing_logins' => ['jdoe'],
        'missing_targets' => ['/front/savedsearch.php?action=load&id=12'], 'bad_pages' => ['/front/x.php'], 'clicks' => fuzz_chance(50) ? ['assets/computer' => 2] : null];
    $problems = Cleanup::find($layout, $known);
    // (also with a random, broken "known": no error)
    Cleanup::find(Cast::array($raw), ['today' => '2027-01-01'] + Cast::array($extra));
    if (!fuzz_json_ok($problems)) {
        return 'not JSON';
    }
    $ids = [];
    array_walk_recursive($layout, static function (mixed $value, mixed $key) use (&$ids): void {
        if ($key === 'id' && is_string($value)) {
            $ids[$value] = true;
        }
    });
    foreach ($problems as $problem) {
        if (!in_array($problem['kind'], Cleanup::KINDS, true) || !isset($ids[$problem['id']])) {
            return 'unknown kind or id ' . $problem['kind'] . ' ' . $problem['id'];
        }
    }

    return true;
});
fuzz_target('Cleanup::isBadPage and normalizedPage: never throw', static fn(): mixed => fuzz_chance(50) ? '/' . fuzz_pick(['front/', 'ajax/', 'plugins/', 'marketplace/', '']) . fuzz_string() : fuzz_string(), static function (mixed $input): true|string {
    $url = Cast::string($input);
    Cleanup::isBadPage($url, sys_get_temp_dir(), static fn(string $plugin): bool => $plugin === 'menumanager', static fn(string $name): bool => $name === 'slm');
    $page = Cleanup::normalizedPage($url);

    return Cleanup::normalizedPage($page) === $page || $page === '' ? true : 'not stable: ' . $page;
});
// What a version changed: from two stored (cleaned) layouts, or from a stored summary (JSON of the
// database, also broken or changed by hand)
fuzz_target('Changes::summary: known kinds with positive numbers, a text', static fn(): array => [fuzz_layout(), fuzz_layout()], static function (mixed $input): true|string {
    [$before, $after] = Cast::array($input) + [null, null];
    $summary = Changes::summary(fuzz_chance(10) ? null : Layout::sanitize($before), Layout::sanitize($after));
    if ($summary === [] || Changes::sanitize($summary) !== $summary) {
        return 'summary not clean: ' . json_encode($summary);
    }
    if (Changes::summary(Layout::sanitize($after), Layout::sanitize($after)) !== ['none' => 1]) {
        return 'the same layout is a change';
    }

    return Changes::text($summary) !== '' ? true : 'no text';
});
fuzz_target('Changes::sanitize: only known kinds, numbers 1–9999', static fn(): mixed => fuzz_value(), static function (mixed $input): true|string {
    $clean = Changes::sanitize($input);
    foreach ($clean as $kind => $count) {
        if (!in_array($kind, [...Changes::KINDS, 'first', 'none'], true) || $count < 1 || $count > 9999) {
            return 'not clean: ' . json_encode($clean);
        }
    }
    Changes::text($clean);

    return true;
});
// "Who sees it?": the id of the node comes from the request, the layout from the database
fuzz_target(
    'Explain::check: never an error, visible only without a reason',
    static fn(): array => [fuzz_layout(), fuzz_pick(['assets/computer', 'helpdesk/ticket', 'cabc1234', 'tools', '']) . (fuzz_chance(30) ? fuzz_string() : '')],
    static function (mixed $input): true|string {
        [$raw, $id] = Cast::array($input) + [null, ''];
        $layout = fuzz_chance(20) ? null : Layout::sanitize($raw);
        $answer = Explain::check(
            $layout,
            native_menu(),
            Layout::sanitizeKey($id),
            mt_rand(0, 8),
            new Audience([1], [0], '2027-01-01', 'jdoe', static fn(string $right, int $bit): bool => $bit === 1),
            static fn(string $url): bool => !str_contains($url, 'Form'),
            'en_GB',
            static fn(string $url): bool => true,
        );
        if (!fuzz_json_ok($answer)) {
            return 'not JSON';
        }
        if ($answer['visible'] && $answer['reasons'] !== []) {
            return 'visible with reasons: ' . json_encode($answer['reasons']);
        }

        return !$answer['visible'] && $answer['reasons'] === [] ? 'hidden without a reason' : true;
    },
);
fuzz_target('Templates::build: valid layouts for any menu of GLPI', static fn(): array => [fuzz_pick(['service_desk', 'asset_management', 'tickets_only', 'administration', 'self_service', fuzz_string()]),
    fuzz_chance(70) ? native_menu() : (fuzz_chance(50) ? native_help_menu() : fuzz_value())], static function (mixed $input): true|string {
        [$key, $native] = Cast::array($input) + ['', []];
        foreach (['central', 'helpdesk'] as $interface) {
            $built = Templates::build(Cast::string($key), $interface, Cast::array($native));
            if ($built !== null && (!fuzz_json_ok($built) || Layout::sanitize($built)['sectors'] === [] && $built['sectors'] !== [])) {
                return 'invalid layout';
            }
        }

        return true;
    });

section('Pro functions');
// Fixed valid keys (made by Developer Labs, tests/php/licence_keys.php – the plugin cannot make keys)
// and changes of them: a character replaced, inserted or removed, blocks swapped, case and separators
// changed, odd characters (0, 1, I, O, umlauts, control characters), random text; each checked with
// its own licensee, a changed one or a random name
$fuzz_valid = MM_TEST_KEY_FUZZ;
$fuzz_code_variant = static function () use ($fuzz_valid): mixed {
    $code = fuzz_chance(70) ? $fuzz_valid : fuzz_pick(array_keys(MM_TEST_KEYS));
    $at   = mt_rand(0, strlen($code) - 1);

    return match (mt_rand(0, 8)) {
        0       => substr_replace($code, fuzz_pick(['A', '2', '-', ' ', "\n", 'é', 'O', '0', '1', 'I', '+']), $at, 1),
        1       => substr_replace($code, fuzz_pick(['A', '-', '--', "\0", '<script>', ' ']), $at, 0),
        2       => substr($code, 0, $at),
        3       => $code . fuzz_pick(['', '-', 'A', '-AAAAA']),
        4       => implode('-', array_reverse(explode('-', $code))),
        5       => fuzz_chance(50) ? strtolower($code) : str_replace('-', fuzz_pick(['', ' ', '--', "\t", '.']), $code),
        // (another fixed key, unchanged, a key with another version number, a real key of format 5 or a forged one)
        6       => fuzz_pick([...array_keys(MM_TEST_KEYS), MM_TEST_KEY_V5, MM_TEST_KEY_V7, MM_TEST_KEY_FORMAT5, MM_TEST_KEY_FORGED]),
        7       => str_repeat($code, mt_rand(2, 9)),
        default => fuzz_chance(50) ? fuzz_string() : fuzz_scalar(),
    };
};
// The name to a key: its own licensee (also in another case and with extra spaces), a changed one,
// another licensee, nothing or random text
$fuzz_name_for = static function (string $code): string {
    // (the fixed key with the same characters: its licensee; else the one of the fuzz key)
    $own = MM_TEST_KEYS[implode('-', str_split(Licence::normalize($code), 5))][0] ?? 'Fuzz Test Ltd';

    return match (mt_rand(0, 6)) {
        0, 1    => $own,
        2       => " \t" . mb_strtoupper($own, 'UTF-8') . "\n ",
        3       => str_replace(' ', "  \u{00A0}", mb_strtolower($own, 'UTF-8')),
        4       => $own . fuzz_pick(['.', 'x', ' Ltd', "\u{0308}"]),
        5       => fuzz_pick(['', ' ', MM_TEST_NAME, 'Other Ltd', str_repeat('x', 101)]),
        default => Cast::string(fuzz_chance(50) ? fuzz_string() : fuzz_scalar()),
    };
};
fuzz_target('Licence::verify: never throws, a known reason, valid only with a right checksum and the right licensee', $fuzz_code_variant, static function (mixed $input) use ($fuzz_name_for): true|string {
    $code   = Cast::string($input);
    $name   = $fuzz_name_for($code);
    $result = Licence::verify($code, $name, '2026-11-03');
    if (!in_array($result['error'], Licence::ERRORS, true) && $result['error'] !== '') {
        return 'unknown reason ' . $result['error'];
    }
    if (!in_array($result['error'], ['', 'expired'], true)) {
        // Refused: nothing of the licence is returned
        return $result['until'] === '' && $result['serial'] === 0 && $result['reserve'] === 0 && $result['key'] === '' && $result['name'] === '' && Licence::message($result['error']) !== '' ? true : 'refused with values or without a message: ' . json_encode($result);
    }
    // Valid or expired: only a fixed key, only with its own licensee (normalized), its values, the
    // name as entered without the extra spaces
    $fixed = MM_TEST_KEYS[$result['key']] ?? null;
    if ($fixed === null) {
        return 'a key valid that was never made: ' . json_encode($result);
    }
    if (LicenceKey::normalizeName($name) !== LicenceKey::normalizeName($fixed[0])) {
        return 'valid with another licensee: ' . json_encode([$name, $fixed[0]]);
    }
    // (the reserve of all fixed keys is 0)
    if ([$result['until'], $result['serial'], $result['reserve'], $result['users']] !== [$fixed[1], $fixed[2], 0, $fixed[3]] || $result['name'] !== LicenceKey::cleanName($name)) {
        return 'valid with other values: ' . json_encode($result);
    }
    // Only the characters of the key count: the same characters in another case or with other separators
    if (Licence::normalize($code) !== str_replace('-', '', $result['key'])) {
        return 'valid, but other characters than the key';
    }

    return true;
});
// Random names with a fixed key: never throws, never valid with another normalized name
fuzz_target('Licence::verify: random licensees never match another name', static fn(): mixed => fuzz_chance(50) ? fuzz_string() : fuzz_pick(['Fuzz Test Ltd ', 'FUZZ  TEST LTD', 'Fuzz Test Ltd.', 'Fuzz-Test Ltd', "Fuzz\u{200B} Test Ltd"]), static function (mixed $input) use ($fuzz_valid): true|string {
    $name   = Cast::string($input);
    $result = Licence::verify($fuzz_valid, $name, '2026-11-03');
    $same   = LicenceKey::normalizeName($name) === 'fuzz test ltd';

    return ($result['error'] === '') === $same && ($same || in_array($result['error'], ['name', 'licensee'], true)) ? true : 'unexpected ' . json_encode([$name, $result]);
});

// Taking over a bought licence (LicenceReturn): the origin the browser sends and GLPI's path become the
// address the website sends the browser back to – never anything but "http(s)://host[:port]/path"
$fuzz_origin = static fn(): mixed => match (mt_rand(0, 5)) {
    0       => fuzz_pick(['https://glpi.example.com', 'http://10.10.0.5:8098', 'http://[::1]:8080', 'HTTPS://GLPI.EXAMPLE.COM:443']),
    1       => fuzz_pick(['https://glpi.example.com', 'http://x']) . fuzz_pick(['/', '/glpi', '?a=1', '#x', "\n", '@evil.example', ':99999', ':0', ' ', "\0", '%0a']),
    2       => fuzz_pick(['javascript:alert(1)', 'data:text/html,x', '//evil.example', 'https://user:pass@glpi.example.com', 'null', '']),
    3       => 'https://' . fuzz_string(),
    default => fuzz_chance(50) ? fuzz_string() : fuzz_scalar(),
};
fuzz_target('LicenceReturn::returnAddress: only an http(s) origin with a clean path, or nothing', static fn(): mixed => [$fuzz_origin(), $fuzz_origin(),
    fuzz_chance(60) ? fuzz_pick(['', '/glpi', '/a/b', '/glpi/']) : (fuzz_chance(50) ? '/' . fuzz_string() : fuzz_scalar())], static function (mixed $input): true|string {
        [$origin, $fallback, $root_doc] = array_map(Cast::string(...), Cast::array($input) + ['', '', '']);
        $address = LicenceReturn::returnAddress($origin, $fallback, $root_doc);
        if ($address === '') {
            return true;
        }
        // ^https?://host(:port)?(/path)*$ – no user, query, fragment, space or control character
        if (preg_match('~^https?://([a-z0-9.-]+|\[[0-9a-f:.]+\])(:\d{1,5})?(/[A-Za-z0-9._\~%!$&()*+,;=:@-]*)*$~D', $address) !== 1 || strlen($address) > LicenceReturn::MAX_RETURN) {
            return 'unexpected address ' . json_encode($address);
        }
        // (the website accepts it: an address PHP can take apart, without user and password)
        $parts = parse_url($address);

        return is_array($parts) && !isset($parts['user'], $parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']) ? true : 'address the website refuses ' . json_encode($address);
    });
fuzz_target('LicenceReturn::buyUrl: the plain address or exactly version, return and token added', static fn(): mixed => [fuzz_chance(70) ? 'https://glpi.example.com/glpi' : $fuzz_origin(),
    fuzz_chance(70) ? LicenceReturn::newToken() : (fuzz_chance(50) ? fuzz_string() : fuzz_scalar())], static function (mixed $input): true|string {
        [$return, $token] = array_map(Cast::string(...), Cast::array($input) + ['', '']);
        $plain = 'https://developer-labs.com/en/glpi-menu-manager/?version=1.0.0';
        $url   = LicenceReturn::buyUrl($plain, $return, $token);
        if (!LicenceReturn::isToken($token) || $return === '') {
            return $url === $plain ? true : 'not the plain address ' . $url;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return str_starts_with($url, $plain . '&') && $query === ['version' => '1.0.0', 'return' => $return, 'token' => $token] ? true : 'unexpected address ' . $url;
    });
fuzz_target('LicenceReturn::fromQuery and problem(): text of limited length, valid UTF-8, never taken over with a wrong token', static fn(): mixed => fuzz_chance(30)
    ? ['token' => fuzz_pick([str_repeat('a', 32), LicenceReturn::newToken(), '']), 'name' => fuzz_pick([MM_TEST_NAME, fuzz_string()]), 'key' => fuzz_pick([MM_TEST_KEY, fuzz_string()])]
    : fuzz_value(), static function (mixed $input): true|string {
        $values = LicenceReturn::fromQuery(Cast::array($input));
        foreach ($values as $field => $value) {
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || $value !== trim($value)) {
                return 'unclean ' . $field . ': ' . json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        if (mb_strlen($values['name']) > LicenceKey::MAX_NAME_INPUT || mb_strlen($values['key']) > LicenceKey::MAX_INPUT || mb_strlen($values['token']) > 64) {
            return 'too long';
        }
        $tokens  = [['token' => str_repeat('a', 32), 'created' => time(), 'users_id' => 1, 'used' => 0]];
        $problem = LicenceReturn::problem($values, $tokens, true, '2026-11-04', time());
        // Taken over only with the stored token and a valid key of its licensee
        if ($problem === '' && ($values['token'] !== str_repeat('a', 32) || Licence::verify($values['key'], $values['name'], '2026-11-04')['error'] !== '')) {
            return 'would be taken over: ' . json_encode($values);
        }

        return LicenceReturn::message($problem) !== '' || $problem === '' ? true : 'no message for ' . $problem;
    });

/**
 * A layout and a changed copy of it for Pro::freeze(): the copy gets random Pro settings (limits,
 * embedding, QR codes, a header, background images, marks for the extra menu, the look of the header
 * and the extra menu) on random own nodes, new nodes and a new header.
 *
 * @return array{0: mixed, 1: mixed, 2: mixed}
 */
function fuzz_freeze_input(): array
{
    $reference = fuzz_layout();
    $changed   = is_array($reference) ? $reference : [];
    $pro = static function (mixed $node): mixed {
        if (!is_array($node) || fuzz_chance(40)) {
            return $node;
        }
        foreach (Pro::LIMIT_KEYS as $key) {
            if (fuzz_chance(30)) {
                $node[$key] = match ($key) {
                    'groups', 'entities' => [mt_rand(0, 5)],
                    'users', 'not_users' => [fuzz_pick(['jdoe', 'glpi'])],
                    'right'              => 'change:4',
                    'from', 'until'      => fuzz_pick(['2027-01-01', '2020-05-05']),
                    default              => true,
                };
            }
        }
        if (fuzz_chance(30)) {
            $node['target'] = fuzz_pick(['embed', 'blank', 'self']);
            $node['url'] = fuzz_pick(['https://example.org/x', '/front/ticket.php', 'mailto:a@b.c']);
        }
        if (fuzz_chance(30)) {
            $node['qr'] = true;
        }
        if (fuzz_chance(20)) {
            $node['home'] = true;
        }
        if (fuzz_chance(30)) {
            $node['count'] = true;
            $node['url'] = '/front/savedsearch.php?action=load&id=' . mt_rand(1, 9);
        }

        return $node;
    };
    foreach (Cast::array($changed['sectors'] ?? null) as $s => $sector) {
        $sector = $pro($sector);
        // Marked for the extra menu, or not any more
        if (is_array($sector) && fuzz_chance(30)) {
            $sector['panel'] = fuzz_pick([true, false, 'yes', 1]);
        }
        if (is_array($sector) && is_array($sector['entries'] ?? null)) {
            $sector['entries'] = array_map($pro, $sector['entries']);
        }
        $changed['sectors'][$s] = $sector;
    }
    if (fuzz_chance(30)) {
        $changed['header'] = ['entries' => [['id' => 'c' . bin2hex(random_bytes(3)), 'custom' => true, 'kind' => 'link', 'label' => 'New', 'url' => 'https://example.org/']]];
    }
    if (fuzz_chance(30)) {
        $changed['appearance'] = ['bg_image' => true, 'bg_image_file' => 'x.png', 'user_bg_image' => 'glpi', 'css' => ['glpi_menu' => 'color: red;'],
            'logo' => fuzz_pick(['custom', 'hidden', 'default']), 'logo_file' => 'logo-x.png', 'panel_logo' => fuzz_pick(['custom', 'glpi', 'hidden']),
            'header_bg' => fuzz_pick(['#123456', 'glpi', 'user', '']), 'header_height' => mt_rand(20, 80), 'header_font' => fuzz_pick([0, 12, 18, 99]),
            'panel_bg' => fuzz_pick(['#654321', '']), 'panel_find' => fuzz_pick([true, false]), 'panel_font' => fuzz_pick([0, 13, 16])];
    }

    return [$reference, fuzz_chance(70) ? $changed : fuzz_layout(), fuzz_chance(20) ? fuzz_value(2) : null];
}

fuzz_target('Pro::freeze: clean and storable, every Pro setting as in the reference, no new embedded website or header', 'fuzz_freeze_input', static function (mixed $input): true|string {
    [$reference, $new, $inherited] = (array) $input + [null, null, null];
    $reference = Layout::sanitize($reference);
    $frozen = Pro::freeze($reference, Layout::sanitize($new), is_array($inherited) ? $inherited : null);
    $clean  = Layout::sanitize($frozen);
    if (!fuzz_json_ok($clean)) {
        return 'not storable';
    }
    // Every own node of the stored result has the limits, the QR code and the embedding of the node
    // of the same id in the reference (none without)
    $old = [];
    $collect = static function (array $nodes) use (&$old): void {
        foreach ($nodes as $node) {
            $old[$node['id']] = $node;
            foreach ($node['entries'] ?? [] as $entry) {
                $old[$entry['id']] = $entry;
            }
        }
    };
    $collect($reference['sectors']);
    $collect($reference['usermenu'] ?? []);
    $collect($reference['footer']['entries'] ?? []);
    $collect($reference['header']['entries'] ?? []);
    $nodes = [];
    foreach ($clean['sectors'] as $sector) {
        $nodes[] = $sector;
        array_push($nodes, ...$sector['entries']);
    }
    array_push($nodes, ...($clean['usermenu'] ?? []), ...($clean['footer']['entries'] ?? []));
    // (entries of GLPI too: start page and number of results)
    foreach ($nodes as $node) {
        $before = $old[$node['id']] ?? [];
        if (($node['home'] ?? false) && !($before['home'] ?? false)) {
            return 'new start page at ' . $node['id'];
        }
        if (($node['count'] ?? false) && !($before['count'] ?? false)) {
            return 'new number of results at ' . $node['id'];
        }
        if (!$node['custom']) {
            continue;
        }
        foreach (Pro::LIMIT_KEYS as $key) {
            if (($node[$key] ?? null) !== ($before[$key] ?? null)) {
                return 'limit "' . $key . '" of ' . $node['id'] . ' changed: ' . json_encode($node[$key] ?? null) . ' instead of ' . json_encode($before[$key] ?? null);
            }
        }
        if (($node['qr'] ?? false) && !($before['qr'] ?? false)) {
            return 'new QR code at ' . $node['id'];
        }
        if (($node['target'] ?? '') === 'embed' && ($before['target'] ?? '') !== 'embed') {
            return 'new embedded website ' . $node['id'];
        }
    }
    // No new own logo: an own logo only where the reference or what it inherits has one (only in
    // parts that are own: a part switched off keeps its values only to bring them back, unused)
    foreach (Pro::LOGO_KEYS as $mode => $file) {
        if (in_array(Appearance::partOf($mode), $clean['appearance']['inherit'] ?? [], true)) {
            continue;
        }
        if (($clean['appearance'][$mode] ?? '') === 'custom' && ($reference['appearance'][$mode] ?? '') !== 'custom' && (Cast::array($inherited)[$mode] ?? '') !== 'custom') {
            return 'new own logo ' . $mode;
        }
    }
    // (the header as stored, completed by cleaning; none if the reference has none)
    if (isset($clean['header']) !== isset($reference['header'])) {
        return 'header added or removed';
    }
    // The marks for the extra menu as in the reference (sections of the same id), none new
    $old_panel = [];
    foreach ($reference['sectors'] as $sector) {
        $old_panel[$sector['id']] = $sector['panel'] ?? false;
    }
    foreach ($clean['sectors'] as $sector) {
        if (($sector['panel'] ?? false) !== ($old_panel[$sector['id']] ?? false)) {
            return 'mark for the extra menu of ' . $sector['id'] . ' changed';
        }
    }
    // The look of the header and the extra menu as in the reference's own appearance (where both have
    // one and the part is own in both: each part of the appearance has its own switch)
    if (isset($clean['appearance'], $reference['appearance'])) {
        foreach ([...Pro::HEADER_APPEARANCE_KEYS, ...Pro::PANEL_APPEARANCE_KEYS] as $key) {
            $part = Appearance::partOf($key);
            if (in_array($part, $clean['appearance']['inherit'], true) || in_array($part, $reference['appearance']['inherit'], true)) {
                continue;
            }
            if ($clean['appearance'][$key] !== $reference['appearance'][$key]) {
                return 'appearance "' . $key . '" changed: ' . json_encode($clean['appearance'][$key]) . ' instead of ' . json_encode($reference['appearance'][$key]);
            }
        }
    }

    return Layout::sanitize($clean) === $clean ? true : 'cleaning again changes it';
});

finish();
