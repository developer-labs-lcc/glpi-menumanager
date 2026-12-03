<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.1
 * @created   2026-10-23
 * @changed   2026-12-03
 */

// Renders the editor page (scope "central") as GLPI would, into the file given as argv[2]
// (argv[1] = user, argv[4] optional entry to edit), for the browser test (tests/ui/run.sh). A <base> element pointing to the GLPI
// address in argv[3] makes the browser load GLPI's styles and scripts from there, so the page
// works as a local file without a login. The editor shows GLPI's menu: stored layouts are left
// out for the test and restored afterwards.

use Glpi\Form\Form;
use GlpiPlugin\Menumanager\Backup;
use GlpiPlugin\Menumanager\Controller\ConfigController;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use Symfony\Component\HttpFoundation\Request;

/** @var DBmysql $DB */

require dirname(__DIR__) . '/php/bootstrap.php';

$target = $argv[2] ?? '';
$base   = rtrim($argv[3] ?? 'https://glpi.localhost', '/') . '/';
if ($target === '') {
    fwrite(STDERR, "usage: render_editor.php <user> <output file> [GLPI address]\n");
    exit(1);
}

// The test starts from GLPI's menu, whatever layouts are stored: they are removed here and
// restored exactly at the end by the bootstrap.
$DB->doQuery('DELETE FROM ' . $DB->quoteName(LayoutRepository::TABLE));
LayoutRepository::reset();
// Default settings of the editor for the test user (restored at the end like the layouts)
Preferences::save((int) Session::getLoginUserID(), []);
// The Pro functions in their trial (from today, no licence key), as on a new installation; the
// settings are restored at the end like the layouts
// (also the licensee entered last: the test starts with an empty field; restored at the end)
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code', 'pro_name', Licence::ENTERED_KEY]);
Pro::setTrialStart(date('Y-m-d'));

// A public saved search to choose in the dialog (removed again at the end)
$search_id = (int) (new SavedSearch())->add([
    'name'         => 'UI-Search',
    'type'         => SavedSearch::SEARCH,
    'itemtype'     => 'Ticket',
    'users_id'     => Session::getLoginUserID(),
    'is_private'   => 0,
    'entities_id'  => 0,
    'is_recursive' => 1,
    'url'          => '/front/ticket.php?is_deleted=0',
]);
on_cleanup(static function () use ($search_id): void {
    (new SavedSearch())->delete(['id' => $search_id], true);
});

// A form and an ITIL category (requests only) to choose as targets of links (removed at the end)
$form_id = (int) (new Form())->add(['name' => 'UI-Form', 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1]);
$category_id = (int) (new ITILCategory())->add(['name' => 'UI-Category', 'entities_id' => 0, 'is_recursive' => 1, 'is_request' => 1, 'is_incident' => 0]);
on_cleanup(static function () use ($form_id, $category_id): void {
    (new Form())->delete(['id' => $form_id], true);
    (new ITILCategory())->delete(['id' => $category_id], true);
});

// A backup (as after uninstalling), so the editor shows its hint; the bootstrap puts the former
// backup file back at the end
file_put_contents(Backup::path(), json_encode(['plugin' => 'menumanager', 'date' => '2026-10-01 10:00:00', 'reason' => 'uninstall', 'tables' => [LayoutRepository::TABLE => [['id' => 1]]]]));

// As on a later page of a session: GLPI's menu is in the session when the plugins are initialized,
// so the quick search gets the sub-pages of the entries (MenuHook::paletteSubPages())
Html::generateMenuSession();
plugin_init_menumanager();

// The UI test checks English texts, whatever language the user has set in GLPI. Setting the session is not enough:
// when the editor stores a value in GLPI's configuration (e.g. the counted users, see Pro::trackUsers()), GLPI loads
// the preferences of the user into the session again, with the language. So the user's language is English while
// the page is rendered, and the former one is put back at the end (also after an error).
$test_user     = (int) Session::getLoginUserID();
$test_language = $DB->request(['SELECT' => 'language', 'FROM' => User::getTable(), 'WHERE' => ['id' => $test_user]])->current()['language'] ?? null;
$DB->update(User::getTable(), ['language' => 'en_GB'], ['id' => $test_user]);
register_shutdown_function(static function () use ($test_user, $test_language): void {
    global $DB;
    $DB->update(User::getTable(), ['language' => $test_language], ['id' => $test_user]);
});
Session::loadLanguage('en_GB');
$_SESSION['glpilanguage'] = 'en_GB';
ob_start();
// argv[4] (optional): entry whose dialog the editor opens at once ("edit" parameter)
$query = 'scope=central' . (($argv[4] ?? '') !== '' ? '&edit=' . rawurlencode($argv[4]) : '');
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?' . $query, 'GET'));
$printed = (string) ob_get_clean();
// Html::header() prints directly; the template output follows in the response.
$html = $printed . $response->getContent();

// Root-relative addresses ("/css/...") are resolved against the base address.
$html = preg_replace('~<head([^>]*)>~', '<head$1><base href="' . htmlspecialchars($base) . '">', $html, 1);
file_put_contents($target, $html);
check('editor page written', is_file($target) && filesize($target) > 1000, $target);

finish();
