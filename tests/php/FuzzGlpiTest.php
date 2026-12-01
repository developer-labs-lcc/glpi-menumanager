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

// Fuzz tests of the controllers with GLPI: random requests (methods, parameters of every type,
// broken JSON, random and hostile uploaded files) to every address of the plugin. A request may
// be refused (4xx), but never end in a server error (5xx), an exception GLPI turns into one, or a
// PHP warning. After each address the stored data must still be clean (layouts, settings,
// appearance) and GLPI's menu must still be built. The state of the plugin is restored at the
// end (see bootstrap.php), the files of the appearance too.
//
// Runs as the user given as argv[1] (default glpi) with the rights of their profile.

use Glpi\Exception\Http\HttpExceptionInterface;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Controller\AppearanceController;
use GlpiPlugin\Menumanager\Controller\ConfigController;
use GlpiPlugin\Menumanager\Controller\FavoriteController;
use GlpiPlugin\Menumanager\Controller\LicenceController;
use GlpiPlugin\Menumanager\Controller\LinkController;
use GlpiPlugin\Menumanager\Controller\SettingsController;
use GlpiPlugin\Menumanager\Controller\StatsController;
use GlpiPlugin\Menumanager\Controller\SyncController;
use GlpiPlugin\Menumanager\Controller\ViewController;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\LicenceReturn;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Sync;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface as SymfonyHttpException;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fuzz.php';
require __DIR__ . '/licence_keys.php';

fuzz_init();
// Requests to GLPI take longer than the cleaning of FuzzUnitTest: a quarter of the inputs
$runs = max(20, intdiv(fuzz_runs(), 4));

// The image store of the appearance is copied away and put back at the end (uploads of the fuzzing)
$doc_dir = Appearance::imageDir();
$doc_copy = sys_get_temp_dir() . '/mm-fuzz-files-' . getmypid();
$copy_tree = static function (string $from, string $to): void {
    if (!is_dir($from)) {
        return;
    }
    @mkdir($to, 0o755, true);
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($items as $item) {
        $target = $to . substr($item->getPathname(), strlen($from));
        $item->isDir() ? @mkdir($target, 0o755, true) : copy($item->getPathname(), $target);
    }
};
$remove_tree = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
};
$had_doc_dir = is_dir($doc_dir);
$copy_tree($doc_dir, $doc_copy);
on_cleanup(static function () use ($doc_dir, $doc_copy, $had_doc_dir, $copy_tree, $remove_tree): void {
    $remove_tree($doc_dir);
    if ($had_doc_dir) {
        $copy_tree($doc_copy, $doc_dir);
    }
    $remove_tree($doc_copy);
    echo "  files of the appearance restored\n";
});

/**
 * Files for uploads: valid and broken images, random bytes, and a PNG of few bytes that would
 * need far more memory than PHP has when it is decoded ("decompression bomb").
 *
 * @return array<string, string> name => path of a temporary file
 */
function fuzz_files(): array
{
    static $files = null;
    if ($files !== null) {
        return $files;
    }
    $dir = sys_get_temp_dir() . '/mm-fuzz-uploads-' . getmypid();
    @mkdir($dir);
    $image = imagecreatetruecolor(20, 40);
    imagepng($image, "$dir/small.png");
    imagejpeg($image, "$dir/small.jpg");
    imagegif($image, "$dir/small.gif");
    // A logo with transparent edges (accepted for any menu colour)
    $logo = imagecreatetruecolor(30, 30);
    imagesavealpha($logo, true);
    imagefill($logo, 0, 0, (int) imagecolorallocatealpha($logo, 0, 0, 0, 127));
    imagepng($logo, "$dir/logo.png");
    file_put_contents("$dir/random.bin", random_bytes(3000));
    file_put_contents("$dir/truncated.png", substr((string) file_get_contents("$dir/small.png"), 0, 60));
    file_put_contents("$dir/empty.png", '');
    file_put_contents("$dir/html.png", "\x89PNG\r\n\x1a\n<script>alert(1)</script>");
    // PNG of 12000 × 12000 grey pixels: about 140 KB, but 576 MB as an image in GD
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
    $row = "\0" . str_repeat("\0", 12000);
    $idat = '';
    for ($y = 0; $y < 12000; $y++) {
        $idat .= deflate_add($deflate, $row, ZLIB_NO_FLUSH);
    }
    $idat .= deflate_add($deflate, '', ZLIB_FINISH);
    // IHDR: width, height, bit depth 8, colour type 0 (grey), compression, filter, interlace
    file_put_contents("$dir/bomb.png", "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 12000, 12000, 8, 0, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', ''));
    $files = [];
    foreach (scandir($dir) ?: [] as $name) {
        if ($name[0] !== '.') {
            $files[$name] = "$dir/$name";
        }
    }
    on_cleanup(static function () use ($dir, $files): void {
        array_map('unlink', $files);
        rmdir($dir);
    });

    return $files;
}

/**
 * A random parameter value as a browser or an attacker could send it: mostly strings, sometimes
 * arrays (name[]=… or name[key]=…).
 */
function fuzz_param(): mixed
{
    if (fuzz_chance(10)) {
        return fuzz_chance(50) ? [fuzz_string()] : [fuzz_string() => fuzz_string()];
    }
    $value = fuzz_scalar();

    // Request parameters are strings (null: the parameter is left out)
    return match (true) {
        $value === null => null,
        is_bool($value) => $value ? '1' : '0',
        is_float($value) => (string) $value,
        default => (string) $value,
    };
}

/**
 * Random parameters: the known ones (each left out sometimes) and an unknown one.
 *
 * @param array<string, callable(): mixed> $known name => generator of a value (null = fuzz_param)
 * @return array<string, mixed>
 */
function fuzz_params(array $known): array
{
    $params = [];
    foreach ($known as $name => $generate) {
        if (fuzz_chance(25)) {
            continue;
        }
        $value = fuzz_chance(70) ? $generate() : fuzz_param();
        if ($value !== null) {
            $params[$name] = $value;
        }
    }
    if (fuzz_chance(20)) {
        $params[fuzz_string()] = fuzz_param();
    }

    return $params;
}

/**
 * A request with a random method (mostly the expected one), query and body parameters and files.
 *
 * @param array<string, mixed> $query
 * @param array<string, mixed> $body
 * @param array<string, string> $files field => path
 */
function fuzz_request(string $path, string $method, array $query, array $body, array $files = []): Request
{
    if (fuzz_chance(10)) {
        $method = fuzz_pick(['GET', 'POST', 'PUT', 'DELETE', 'HEAD', 'PATCH']);
    }
    $uploads = [];
    foreach ($files as $field => $file) {
        $uploads[$field] = new UploadedFile($file, basename($file), null, null, true);
    }

    return Request::create('/plugins/menumanager/' . $path . ($query !== [] ? '?' . http_build_query($query) : ''), $method, $body, [], $uploads);
}

/**
 * Calls a controller: fine is a response below 500 or a refusal (4xx exception); a server error,
 * any other exception or a PHP warning is a failure (warnings: see fuzz_one()).
 *
 * @param callable(): Response $call
 */
function fuzz_http(callable $call): true|string
{
    $level = ob_get_level();
    ob_start();
    try {
        $response = $call();
        $status = $response->getStatusCode();
    } catch (HttpExceptionInterface|SymfonyHttpException $refused) {
        $status = $refused->getStatusCode();
    } catch (RequestExceptionInterface) {
        // Symfony answers 400 (e.g. an array where a text is expected)
        $status = 400;
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        // Messages for the next page are not wanted here
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    return $status < 500 ? true : "server error $status";
}

/**
 * Whether the stored data is still clean and GLPI's menu is still built: true, or the problem.
 */
function stored_state_problem(): true|string
{
    global $DB;

    foreach ($DB->request(['FROM' => LayoutRepository::TABLE]) as $row) {
        $layout = json_decode(Cast::string($row['layout'] ?? ''), true);
        if (!is_array($layout) || Layout::sanitize($layout) !== $layout) {
            return 'stored layout #' . $row['id'] . ' is not clean';
        }
    }
    foreach ($DB->request(['FROM' => Preferences::TABLE]) as $row) {
        foreach (['settings', 'favorites', 'recent', 'help_ratings'] as $column) {
            $json = $row[$column] ?? null;
            if ($json !== null && $json !== '' && json_decode(Cast::string($json)) === null && json_last_error() !== JSON_ERROR_NONE) {
                return "preferences of user {$row['users_id']}: $column is no JSON";
            }
        }
    }
    $appearance = Appearance::effective();
    if (Appearance::sanitize($appearance) !== $appearance) {
        return 'stored appearance is not clean';
    }
    $menu = menu_html(page_header('config', 'config'));

    return $menu !== '' ? true : 'GLPI\'s menu is not built any more';
}

/**
 * fuzz_target() for an address, followed by the check of the stored data.
 *
 * @param callable(): Request $generate
 * @param callable(Request): Response $call
 */
function fuzz_address(string $target, callable $generate, callable $call, int $runs): void
{
    fuzz_target($target, $generate, static fn(Request $request): true|string => fuzz_http(static fn(): Response => $call($request)), $runs);
    if (fuzz_one("$target: stored data still clean, menu still built", null, static fn(): true|string => stored_state_problem()) === 0) {
        check("$target: stored data still clean, menu still built", true);
    }
}

$scope = static fn(): string => fuzz_chance(70)
    ? fuzz_pick(['central', 'helpdesk', 'personal-central', 'personal-helpdesk', 'favorites', 'profile-' . mt_rand(-1, 8), 'profile-999999999', 'profile-'])
    : fuzz_string();
$layout_json = static fn(): string => fuzz_chance(85) ? (string) json_encode(fuzz_layout(), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : fuzz_string();

section('Editor (config)');
$config = new ConfigController();
fuzz_address('config: all operations', static fn() => fuzz_request('config', 'POST', fuzz_params(['scope' => $scope, 'edit' => fn() => fuzz_string(), 'back' => fn() => fuzz_pick(['0', '1'])]), fuzz_params([
    'operation'    => static fn() => fuzz_pick(['save', 'import', 'restore', 'rename_version', 'delete_version', 'copy_to', 'import_all', 'delete_versions', 'delete_unnamed_versions', 'reset', 'nonsense']),
    'layout'       => static fn() => match (mt_rand(0, 5)) {
        0       => (string) json_encode(['layout' => fuzz_layout(), 'references' => fuzz_value(3)], JSON_PARTIAL_OUTPUT_ON_ERROR),
        // A file of all layouts ("import_all")
        1       => (string) json_encode(['layouts' => fuzz_chance(70) ? [['interface' => fuzz_pick(['central', 'helpdesk', fuzz_string()]), 'profile' => fuzz_pick(['', 'Super-Admin', fuzz_string()]), 'user' => fuzz_pick(['', 'glpi', fuzz_string()]), 'layout' => fuzz_layout(), 'references' => fuzz_value(3)], fuzz_value(2)] : fuzz_value(2), 'users' => [['user' => fuzz_pick(['glpi', fuzz_string()]), 'users_id' => fuzz_value(0), 'settings' => fuzz_value(2), 'favorites' => fuzz_value(2)], fuzz_value(1)], 'settings' => fuzz_value(2)], JSON_PARTIAL_OUTPUT_ON_ERROR),
        default => $layout_json(),
    },
    'version'      => static fn() => (string) fuzz_pick([0, 1, -1, mt_rand(1, 500), PHP_INT_MAX]),
    'version_name' => static fn() => fuzz_string(),
    'targets'      => static fn() => array_map(static fn() => $scope(), range(0, mt_rand(0, 3))),
    'parts'        => static fn() => fuzz_chance(70) ? [fuzz_pick(['sectors', 'usermenu', 'header', 'footer', 'appearance', '', fuzz_string()]), fuzz_pick(['footer', 'appearance'])] : fuzz_value(2),
])), $config->config(...), $runs);
fuzz_address('config: pages and export', static fn() => fuzz_request('config', 'GET', fuzz_params([
    'scope' => $scope, 'from' => $scope, 'export' => fn() => fuzz_pick(['0', '1']), 'edit' => fn() => fuzz_string(), 'back' => fn() => fuzz_pick(['0', '1']),
]), []), $config->config(...), max(10, intdiv($runs, 4)));
fuzz_address('version', static fn() => fuzz_request('version', 'GET', fuzz_params(['scope' => $scope, 'id' => static fn() => (string) fuzz_pick([0, 1, -1, mt_rand(1, 500), PHP_INT_MAX])]), []), $config->version(...), max(10, intdiv($runs, 4)));
fuzz_address('users (search)', static fn() => fuzz_request('users', 'GET', fuzz_params(['q' => static fn() => fuzz_string()]), []), $config->users(...), max(10, intdiv($runs, 4)));
fuzz_address('preview', static fn() => fuzz_request('preview', 'POST', [], fuzz_params([
    'scope' => $scope, 'layout' => $layout_json, 'profiles_id' => static fn() => (string) mt_rand(-2, 10),
])), $config->preview(...), $runs);

section('Appearance');
$appearance_controller = new AppearanceController();
fuzz_address('appearance: uploads into the image store', static function (): Request {
    $files = fuzz_chance(80) ? ['file' => fuzz_pick(array_values(fuzz_files()))] : [];

    return fuzz_request('appearance/upload', fuzz_pick(['POST', 'POST', 'GET']), [], fuzz_params([
        'kind'  => static fn() => fuzz_pick(['logo', 'bg', 'other']),
        'color' => static fn() => fuzz_chance(50) ? fuzz_string() : (string) fuzz_pick(['#2f3f64', '#ffffff', '']),
    ]), $files);
}, $appearance_controller->upload(...), $runs);
foreach (['bg', 'logo'] as $kind) {
    $label = "appearance: PNG of 12000 × 12000 pixels as $kind refused without running out of memory";
    $failed = fuzz_one($label, null, static function () use ($kind, $appearance_controller): true|string {
        $request = Request::create('/plugins/menumanager/appearance/upload', 'POST', ['kind' => $kind, 'color' => '#2f3f64'], [], ['file' => new UploadedFile(fuzz_files()['bomb.png'], 'bomb.png', 'image/png', null, true)]);
        $response = $appearance_controller->upload($request);

        return $response->getStatusCode() === 400 ? true : 'answer ' . $response->getStatusCode() . ': ' . $response->getContent();
    });
    if ($failed === 0) {
        check($label, true);
    }
}
fuzz_address(
    'appearance: files of the image store',
    static fn() => fuzz_request('image/' . rawurlencode(fuzz_chance(50) ? fuzz_string() : bin2hex(random_bytes(20)) . fuzz_pick(['.png', '.jpg', '.php', ''])), 'GET', [], []),
    static fn(Request $request): Response => $appearance_controller->image(rawurldecode(basename($request->getPathInfo()))),
    max(10, intdiv($runs, 4)),
);

section('Favorites, statistics, settings');
$page = static fn() => fuzz_chance(60) ? fuzz_pick(['/front/ticket.php', '/front/computer.php?is_deleted=0&mm_view=collapse', '/plugins/menumanager/config', '/ajax/x.php']) : fuzz_string();
$favorites = new FavoriteController();
fuzz_address('favorite', static fn() => fuzz_request('favorite', fuzz_pick(['GET', 'POST']), fuzz_params(['page' => $page]), fuzz_params([
    'page' => $page, 'name' => fn() => fuzz_string(), 'icon' => fn() => fuzz_string(), 'operation' => fn() => fuzz_pick(['add', 'remove', 'x']),
])), $favorites->favorite(...), $runs);
$stats = new StatsController();
fuzz_address('click', static fn() => fuzz_request('click', 'POST', [], fuzz_params(['k' => fn() => fuzz_chance(50) ? 'mm-k-' . mt_rand() : fuzz_string()])), $stats->click(...), $runs);
fuzz_address('stats', static fn() => fuzz_request('stats', 'POST', [], fuzz_params(['operation' => fn() => fuzz_pick(['on', 'off', 'reset', 'x'])])), $stats->stats(...), max(10, intdiv($runs, 4)));
$settings = new SettingsController();
fuzz_address('settings', static fn() => fuzz_request('settings', 'POST', [], fuzz_params(array_fill_keys(array_keys(Preferences::CHOICES), static fn() => fuzz_string())
    + ['max_versions' => static fn() => (string) fuzz_pick([0, 1, 5, 50, 1000, -3, PHP_INT_MAX]), 'clear_recent' => fn() => fuzz_pick(['0', '1'])])), $settings->settings(...), $runs);
fuzz_address('helprating', static fn() => fuzz_request('helprating', 'POST', [], fuzz_params([
    'key' => static fn() => fuzz_chance(60) ? fuzz_pick(['start', 'links', 'faq', 'faq-embed', 'x-' . mt_rand()]) : fuzz_string(),
    'rating' => static fn() => (string) fuzz_pick([0, 1, 3, 5, 6, -1, PHP_INT_MAX]), 'sent' => static fn() => fuzz_pick(['0', '1']),
])), $settings->helpRating(...), $runs);
fuzz_address('endview', static fn() => fuzz_request('endview', 'POST', [], fuzz_params([])), $settings->view(...), max(10, intdiv($runs, 4)));
// The licence key of the Pro functions: random keys and licensees are refused (422), never an error (the settings
// are restored at the end, also a removed key)
$licence = new LicenceController();
fuzz_address('licence', static fn() => fuzz_request('licence', fuzz_pick(['GET', 'POST']), [], fuzz_params([
    'operation' => static fn() => fuzz_pick(['store', 'remove', 'buy_link', 'activate_answer', 'x', fuzz_string()]),
    // ("buy_link": "Extend licence" / "Renew licence"; "activate_answer": an answer to a short key as a browser
    // could post it – status, signed key (the forged one, the real one or random text), licensee and short key)
    'upgrade'   => static fn() => fuzz_pick(['1', '', fuzz_string()]),
    'renewal'   => static fn() => fuzz_pick(['1', '', fuzz_string()]),
    'status'    => static fn() => fuzz_chance(50) ? fuzz_pick(['renewed', 'unknown', 'current', 'rate']) : fuzz_string(),
    'key'       => static fn() => fuzz_pick([MM_TEST_KEY_FORGED, MM_TEST_KEY_V7, fuzz_string()]),
    'short'     => static fn() => fuzz_chance(50) ? 'K7Q2M-9XH4T-PB3WD-6NZRA' : fuzz_string(),
    // (the origin of the page for "buy_link": a real one, a broken one or random text)
    'origin'    => static fn() => fuzz_chance(50) ? fuzz_pick(['https://glpi.example.com', 'http://10.0.0.1:8080', 'javascript:x', 'null']) : fuzz_string(),
    // (random text, or 25 characters of the alphabet of the keys in five blocks: a checksum that fits is unlikely)
    // (or a short licence key of 20 characters: asked for at a port where nothing listens, see bootstrap.php)
    'code'      => static fn() => fuzz_pick([implode('-', str_split(substr(str_shuffle(str_repeat(Licence::ALPHABET, 2)), 0, 25), 5)),
        implode('-', str_split(substr(str_shuffle(str_repeat(Licence::ALPHABET, 2)), 0, 20), 5)), fuzz_string()]),
    // (the licensee of the fixed keys of the tests, or random text)
    'name'      => static fn() => fuzz_chance(50) ? 'Example Corp.' : fuzz_string(),
])), static function (Request $request) use ($licence): Response {
    $response = $licence->licence($request);
    // Never a licence stored from random or forged answers (only the fixed keys of the tests are valid at all)
    if (Licence::stored() !== '' && !array_key_exists(Licence::stored(), MM_TEST_KEYS)) {
        return new Response('another licence stored: ' . Licence::stored(), 500);
    }

    return $response;
}, max(10, intdiv($runs, 4)));
// The page the browser comes back to after buying a licence (see LicenceReturn): random tokens, licensees
// and keys, sometimes a real token with the fixed key of the tests – stored only with a real token and
// "confirm"; GET with values keeps them in the session for the following requests
$return_token = LicenceReturn::issue(Cast::int(Session::getLoginUserID()));
fuzz_address('licence/return', static fn() => fuzz_request('licence/return', fuzz_pick(['GET', 'GET', 'POST']), fuzz_chance(60) ? fuzz_params([
    'token' => static fn() => fuzz_chance(40) ? $return_token : (fuzz_chance(30) ? LicenceReturn::newToken() : fuzz_string()),
    'name'  => static fn() => fuzz_chance(50) ? 'Example Corp.' : fuzz_string(),
    'key'   => static fn() => fuzz_chance(40) ? MM_TEST_KEY : fuzz_string(),
]) : [], fuzz_params(['operation' => static fn() => fuzz_pick(['confirm', 'x', fuzz_string()])])), static function (Request $request) use ($licence): Response {
    $response = $licence->licenceReturn($request);
    // A licence is only ever stored with the fixed key of the tests (nothing else is valid)
    if (Licence::stored() !== '' && Licence::stored() !== MM_TEST_KEY) {
        return new Response('another licence stored: ' . Licence::stored(), 500);
    }

    return $response;
}, max(10, intdiv($runs, 2)));
Licence::remove();
unset($_SESSION[LicenceReturn::SESSION_KEY]);
// "Reset everything" and the backup change everything: only refused requests (not POST)
fuzz_address(
    'reset and backup: only POST',
    static fn() => fuzz_request(fuzz_pick(['reset', 'backup']), fuzz_pick(['GET', 'PUT', 'DELETE', 'HEAD']), [], fuzz_params(['operation' => fn() => fuzz_pick(['restore', 'discard'])])),
    static function (Request $request) use ($settings): Response {
        if ($request->getMethod() === 'POST') {
            return new Response('', 405);
        }

        return str_ends_with($request->getPathInfo(), '/reset') ? $settings->reset($request) : $settings->backup($request);
    },
    max(10, intdiv($runs, 4)),
);

section('Synchronisation');
$sync = new SyncController();
// (a key needs at least Sync::KEY_MIN_LENGTH characters)
$fuzz_key = 'fuzzkey-' . str_repeat('k', Sync::KEY_MIN_LENGTH);
Sync::save('source', '', $fuzz_key);
fuzz_address('sync: any key', static fn() => Request::create('/plugins/menumanager/sync', 'GET', [], [], [], ['HTTP_X_MENU_MANAGER_KEY' => fuzz_pick(['', $fuzz_key, fuzz_string()])]), $sync->serve(...), max(10, intdiv($runs, 4)));
fuzz_address('syncsettings: all operations', static fn() => fuzz_request('syncsettings', 'POST', [], fuzz_params([
    'operation' => static fn() => fuzz_pick(['save', 'key', 'pull', 'nonsense', fuzz_string()]),
    'role'      => static fn() => fuzz_pick(['off', 'source', 'target', fuzz_string()]),
    // (an address nothing answers at, or none: no request leaves this machine)
    'url'       => static fn() => fuzz_pick(['http://127.0.0.1:1', '', fuzz_string()]),
    'key'       => static fn() => fuzz_pick([fuzz_string(), str_repeat('k', Sync::KEY_MIN_LENGTH - 1), str_repeat('k', Sync::KEY_MIN_LENGTH)]),
    'insecure'  => static fn() => fuzz_pick(['0', '1', fuzz_string()]),
])), $sync->settings(...), max(10, intdiv($runs, 4)));
// (with own menus and users in the answer, and without layouts: neither may come through, see below)
$fuzz_login = 'fuzz-sync-' . run_id();
fuzz_target('Sync::apply: any answer of a source', static fn() => fuzz_chance(60) ? (string) json_encode(['layouts' => fuzz_chance(15) ? [] : [
    ['interface' => 'central', 'profile' => fuzz_pick(['', fuzz_string()]), 'layout' => fuzz_layout()] + (fuzz_chance(30) ? ['users_id' => Cast::int(Session::getLoginUserID()), 'user' => fuzz_pick([$fuzz_login, fuzz_string()])] : []),
    fuzz_value(2),
], 'users' => fuzz_chance(30) ? [['users_id' => Cast::int(Session::getLoginUserID()), 'user' => $fuzz_login, 'settings' => fuzz_value(2)]] : fuzz_value(1), 'settings' => fuzz_value(2), 'images' => fuzz_value(2)], JSON_PARTIAL_OUTPUT_ON_ERROR) : fuzz_string(), static function (mixed $input): true|string {
    return in_array(Sync::apply((string) $input)['status'], ['ok', 'warning', 'unchanged', 'error'], true) ? true : 'unknown result';
}, max(10, intdiv($runs, 4)));
fuzz_target('Appearance::importImages: any names and contents, only valid images of the right name stored', static fn() => fuzz_chance(70)
    ? [fuzz_pick([sha1('x') . '.png', str_repeat('a', 40) . '.jpg', fuzz_string(), '../' . sha1('y') . '.png', 'logo-x.png', 'text-' . fuzz_string() . '.png', '../logo-x.png', 'background-a.jpg/../x'])
        => fuzz_pick([base64_encode(fuzz_string()), fuzz_string(), base64_encode("\x89PNG\r\n\x1a\n" . fuzz_string())])]
    : fuzz_value(2), static function (mixed $input): true|string {
        $before = Appearance::files();
        $names  = Appearance::importImages($input);
        foreach (array_diff_key(Appearance::files(), $before) as $name => $path) {
            // Stored: an old name is the SHA-1 of its content, a new one has the type of its content;
            // GD can read it
            $type = @getimagesize($path)[2] ?? 0;
            if ((Appearance::isHashName($name) && sha1_file($path) . substr($name, 40) !== $name) || $type !== (str_ends_with($name, '.png') ? IMAGETYPE_PNG : IMAGETYPE_JPEG)
                || @imagecreatefromstring((string) file_get_contents($path)) === false) {
                @unlink($path);

                return 'stored a file that is not a valid image of its name: ' . $name;
            }
            @unlink($path);
        }
        // The result names only files of the store
        foreach ($names as $name) {
            if (!Appearance::isFileName($name)) {
                return 'result with another name than one of the store: ' . $name;
            }
        }

        return true;
    }, max(10, intdiv($runs, 4)));
Sync::save('off', '', '');
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash' => '', 'sync_last' => '']);
CronTask::unregister('menumanager');

section('Own links');
$id = static fn() => fuzz_chance(50) ? 'c' . bin2hex(random_bytes(mt_rand(2, 10))) : fuzz_string();
fuzz_address('go/{id}', static fn() => Request::create('/plugins/menumanager/go/x', 'GET', ['id' => $id()]), static fn(Request $request): Response => (new LinkController())->go(Cast::string($request->query->get('id'))), max(10, intdiv($runs, 4)));
fuzz_address('view/{id}', static fn() => Request::create('/plugins/menumanager/view/x', 'GET', ['id' => $id()]), static fn(Request $request): Response => (new ViewController())->view(Cast::string($request->query->get('id'))), max(10, intdiv($runs, 4)));

finish();
