<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */

use Glpi\Form\Form;
use Glpi\Kernel\Kernel;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Backup;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Rights;

// Bootstrap of the tests with GLPI: boots the GLPI kernel and opens a session for the user given
// as argv[1] (default: glpi, needs the right to change the configuration). Tests run against the
// database of this GLPI instance. The stored layouts are saved first and restored exactly at the
// end, also if a test fails. The plugin must be installed and active.

// The test output is buffered (printed at the end): GLPI's page header sends HTTP headers, which
// is only possible while nothing has been printed yet.
// Code coverage (if asked for): started before GLPI loads the plugin
require __DIR__ . '/coverage.php';

// The tests never ask the real developer-labs.com (licence renewal, short licence keys): its address is a port on
// this machine where nothing listens, so every request fails at once (as without internet). Tests that need an
// answer pass their own $fetch. (Defined before GLPI loads config/local_define.php, which must not set it then.)
if (!defined('PLUGIN_MENUMANAGER_RENEW_URL')) {
    define('PLUGIN_MENUMANAGER_RENEW_URL', 'http://127.0.0.1:9/licence-renew.php');
}

ob_start();

$glpi_root = dirname(__DIR__, 4);
chdir($glpi_root);
require $glpi_root . '/vendor/autoload.php';
$kernel = new Kernel('production');
$kernel->boot();

require __DIR__ . '/common.php';

$login = $argv[1] ?? 'glpi';
$auth  = new Auth();
$auth->auth_succeded = true;
$auth->user = new User();
if (!$auth->user->getFromDBbyName($login)) {
    fwrite(STDERR, "user \"$login\" not found\n");
    exit(1);
}
Session::init($auth);
Session::changeActiveEntities(0, true);
// Tests check English texts, whatever the user's language setting is.
Session::loadLanguage('en_GB');
$_SESSION['glpilanguage']     = 'en_GB';
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
foreach (Plugin::getPlugins() as $key) {
    if (function_exists("plugin_init_$key")) {
        call_user_func("plugin_init_$key");
    }
}
// As GLPI does after initialising the plugins (moves the menu hook of this plugin to the end).
Plugin::doHook(Hooks::POST_INIT);
if (!Plugin::isPluginActive('menumanager')) {
    fwrite(STDERR, "plugin menumanager is not active\n");
    exit(1);
}

// The state of the plugin before the tests: rows of its tables, its values in GLPI's
// configuration, the own logos and background images, the backup file and the rights of the profiles. Restored exactly at
// the end. It is also written to a file first (var/test-state.json in the plugin directory): if a
// run dies before restoring it, the next run restores it from there before it starts.
$state_file = dirname(__DIR__, 2) . '/var/test-state.json';

/**
 * Current state of the plugin (see above).
 *
 * @return array<string, mixed>
 */
function read_plugin_state(): array
{
    global $DB;

    $tables = [];
    foreach (Backup::tables() as $table) {
        $tables[$table] = $DB->tableExists($table, false) ? iterator_to_array($DB->request(['FROM' => $table]), false) : null;
    }

    return [
        'tables' => $tables,
        'config' => Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT),
        // Files of the image store of the appearance (name => content)
        'files'  => array_map(static fn(string $path): ?string => is_file($path) ? base64_encode((string) file_get_contents($path)) : null, Appearance::files()),
        'backup' => is_file(Backup::path()) ? (string) file_get_contents(Backup::path()) : null,
        'rights' => iterator_to_array($DB->request(['FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => Rights::NAME]]), false),
    ];
}

/**
 * Puts a state of the plugin back. Missing tables (e.g. after a test of the uninstallation) are
 * created by the installation of the plugin first.
 *
 * @param array<string, mixed> $state
 */
function restore_plugin_state(array $state): void
{
    global $DB;

    foreach ($state['tables'] as $table => $rows) {
        if ($rows === null) {
            continue;
        }
        if (!$DB->tableExists($table, false)) {
            require_once dirname(__DIR__, 2) . '/hook.php';
            plugin_menumanager_install();
        }
        $DB->doQuery('DELETE FROM ' . $DB->quoteName($table));
        foreach ($rows as $row) {
            $DB->insert($table, $row);
        }
        echo "  $table restored (" . count($rows) . ")\n";
    }
    LayoutRepository::reset();
    Preferences::forget();

    $current = array_keys(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT));
    if ($current !== []) {
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, $current);
    }
    if ($state['config'] !== []) {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, $state['config']);
    }
    // The image store of the appearance as it was (name => content)
    Appearance::reset();
    foreach ($state['files'] ?? [] as $name => $content) {
        if (is_string($name) && preg_match(Appearance::FILE_PATTERN, $name) === 1 && is_string($content)) {
            if (!is_dir(Appearance::imageDir())) {
                mkdir(Appearance::imageDir(), 0o755, true);
            }
            file_put_contents(Appearance::imagePath($name), base64_decode($content));
        }
    }
    Backup::discard();
    if ($state['backup'] !== null) {
        file_put_contents(Backup::path(), $state['backup']);
    }
    echo '  settings of the plugin restored (' . count($state['config']) . (array_filter($state['files'] ?? []) !== [] ? ', own images' : '') . ")\n";

    $DB->delete(ProfileRight::getTable(), ['name' => Rights::NAME]);
    foreach ($state['rights'] as $row) {
        $DB->insert(ProfileRight::getTable(), $row);
    }
    echo '  rights of the profiles restored (' . count($state['rights']) . ")\n";
}

if (is_file($state_file)) {
    // An earlier run died before it restored the state: put that state back first
    echo "  state of an interrupted earlier run found – restoring it first\n";
    restore_plugin_state(json_decode((string) file_get_contents($state_file), true, 512, JSON_THROW_ON_ERROR));
    unlink($state_file);
    // Objects the interrupted run created (their names contain "MMTEST-", see run_id())
    foreach ([Profile::class, User::class, SavedSearch::class, Form::class, KnowbaseItem::class, ITILCategory::class] as $itemtype) {
        $item = new $itemtype();
        foreach ($item->find(['name' => ['LIKE', '%MMTEST-%']]) as $row) {
            $item->delete(['id' => $row['id']], true);
            echo "  left over from that run, purged: $itemtype #{$row['id']} {$row['name']}\n";
        }
    }
    // Documents of the tests are added without a file, directly in the table
    $DB->delete('glpi_documents', ['name' => ['LIKE', '%MMTEST-%']]);
    // The session was opened with the rights of the interrupted state: opened again
    Session::init($auth);
    Session::changeActiveEntities(0, true);
    Session::loadLanguage('en_GB');
    $_SESSION['glpilanguage'] = 'en_GB';
}
$saved_state = read_plugin_state();
if (file_put_contents($state_file, json_encode($saved_state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) === false) {
    fwrite(STDERR, "state could not be written to $state_file\n");
    exit(1);
}
on_cleanup(static function () use ($saved_state, $state_file): void {
    restore_plugin_state($saved_state);
    // Restored: the file is not needed any more
    unlink($state_file);
});

/**
 * Sets the appearance of the menus (see Appearance; null: none) in the layout that applies to the
 * logged-in user now – their own menu, else the layout of their profile, else the one for all
 * profiles of the interface (made if there is none) –, so Appearance::effective() returns it.
 *
 * @param array<string, mixed>|null $settings
 */
function appearance_set(?array $settings): void
{
    $interface = Session::getCurrentInterface() === 'helpdesk' ? 'helpdesk' : 'central';
    $users_id  = Rights::canPersonal() ? (int) Session::getLoginUserID() : 0;
    $profile   = MenuHook::getProfileId();
    [$profiles_id, $owner] = match (true) {
        $users_id > 0 && LayoutRepository::find($interface, 0, $users_id) !== null => [0, $users_id],
        $profile > 0 && LayoutRepository::find($interface, $profile) !== null      => [$profile, 0],
        default                                                                    => [0, 0],
    };
    $layout = LayoutRepository::find($interface, $profiles_id, $owner) ?? ['sectors' => []];
    unset($layout['appearance']);
    if ($settings !== null) {
        $layout['appearance'] = $settings;
    }
    LayoutRepository::save($interface, $profiles_id, $layout, $owner, false);
}

/**
 * Unique marker for names of test data, e.g. "MMTEST-6512ab".
 */
function run_id(): string
{
    static $id = null;
    return $id ??= 'MMTEST-' . substr(bin2hex(random_bytes(4)), 0, 6);
}

/**
 * HTML of the page header GLPI prints for a page of the given section and entry (menu and
 * breadcrumbs), standard interface.
 */
function page_header(string $sector, string $item): string
{
    $GLOBALS['HEADER_LOADED'] = false;
    // The menu shows the layout that applies: a layout opened in the editor by an earlier test stays
    // shown in the session otherwise (see MenuHook::setView())
    MenuHook::endView();
    ob_start();
    Html::header('Test', '', $sector, $item);
    return (string) ob_get_clean();
}

/**
 * Only the main menu of a page header (the <ul class="navbar-nav"> list).
 */
function menu_html(string $html): string
{
    // <ul class="navbar-nav" ...> up to the first </ul> after it: the menu of menu.html.twig.
    return preg_match('~<ul class="navbar-nav".*?</ul>~s', $html, $m) === 1 ? $m[0] : '';
}

/**
 * Only the breadcrumbs of a page header.
 */
function breadcrumbs_html(string $html): string
{
    // <ol class="breadcrumb ..."> up to its end
    return preg_match('~<ol class="breadcrumb.*?</ol>~s', $html, $m) === 1 ? $m[0] : '';
}

/**
 * Target of the "Add" button GLPI shows next to the breadcrumbs ('' = no button).
 */
function add_button(string $html): string
{
    // <a href="..." class="btn btn-sm btn-primary me-1 pe-2" ...> of context_links.html.twig
    return preg_match('~<a href="([^"]*)" class="btn btn-sm btn-primary me-1 pe-2"~', $html, $m) === 1 ? $m[1] : '';
}
