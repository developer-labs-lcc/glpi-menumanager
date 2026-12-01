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

// Tests with GLPI: storage, menus of profiles, the hook in GLPI's real page header (menu,
// breadcrumbs, buttons), the editor and the redirect of own links. Uses the database of this
// instance; stored layouts are restored at the end, the test profile is purged.

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Form\Form;
use Glpi\Http\Firewall;
use Glpi\Plugin\Hooks;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Asset;
use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\Backup;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Controller\AppearanceController;
use GlpiPlugin\Menumanager\Controller\ConfigController;
use GlpiPlugin\Menumanager\Controller\CountController;
use GlpiPlugin\Menumanager\Controller\FavoriteController;
use GlpiPlugin\Menumanager\Controller\LicenceController;
use GlpiPlugin\Menumanager\Controller\LinkController;
use GlpiPlugin\Menumanager\Controller\QrController;
use GlpiPlugin\Menumanager\Controller\SettingsController;
use GlpiPlugin\Menumanager\Controller\StatsController;
use GlpiPlugin\Menumanager\Controller\SyncController;
use GlpiPlugin\Menumanager\Controller\ToolsController;
use GlpiPlugin\Menumanager\Controller\ViewController;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\Footer;
use GlpiPlugin\Menumanager\Frequent;
use GlpiPlugin\Menumanager\Header;
use GlpiPlugin\Menumanager\HelpRatings;
use GlpiPlugin\Menumanager\HtmlText;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\LicenceKey;
use GlpiPlugin\Menumanager\LicenceRenewal;
use GlpiPlugin\Menumanager\LicenceReturn;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\MenuRenderer;
use GlpiPlugin\Menumanager\NativeMenu;
use GlpiPlugin\Menumanager\PluginMenu;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Recent;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;
use GlpiPlugin\Menumanager\SupportInfo;
use GlpiPlugin\Menumanager\Sync;
use GlpiPlugin\Menumanager\TargetCatalog;
use GlpiPlugin\Menumanager\UploadScan;
use GlpiPlugin\Menumanager\UserMenu;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/licence_keys.php';

// The tests of the features run with the Pro functions usable (trial from today, no licence key);
// the state of the plugin's settings, these included, is restored at the end (see bootstrap.php).
// The section "Pro functions" at the end tests the state after the trial
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code', 'pro_name', Licence::ENTERED_KEY]);
Pro::setTrialStart(date('Y-m-d'));

$profile_id = (int) $_SESSION['glpiactiveprofile']['id'];
$helpdesk_profiles = NativeMenu::getProfiles('helpdesk');

section('Installation and hooks');
check('table exists', $DB->tableExists(LayoutRepository::TABLE));
check('user has all rights of the Menu Manager', Rights::canRead() && Rights::canUpdate() && Rights::canPersonal());
check('right kept for profiles of the simplified interface', in_array(Rights::NAME, Profile::$helpdesk_rights, true));
check('menu hook is the last one (after other plugins)', array_key_last($PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]) === 'menumanager', keys($PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]));
check('… so no plugin changes the menu after it', MenuHook::laterMenuPlugins() === []);

section('Menus of profiles');
$session_profile = $_SESSION['glpiactiveprofile'];
$session_menu    = $_SESSION['glpimenu'] ?? null;
$central = NativeMenu::forProfile($profile_id);
check('menu of the own profile', is_array($central) && isset($central['assets'], $central['helpdesk'], $central['config']), keys($central ?? []));
check('editor entry in "Setup"', ($central['config']['content']['menumanager']['page'] ?? '') === MenuHook::OWN_PAGE);
check('session profile restored', $_SESSION['glpiactiveprofile'] === $session_profile);
check('session menu restored', ($_SESSION['glpimenu'] ?? null) === $session_menu);
check('unknown profile', NativeMenu::forProfile(999999999) === null);
// After a fatal error in the middle of build(), "finally" does not run: the shutdown function gives
// the session back (simulated: values of the user stored, session changed, then the function called)
$restore = new ReflectionProperty(NativeMenu::class, 'restore');
$restore->setValue(null, ['profile' => $session_profile, 'had_menu' => array_key_exists('glpimenu', $_SESSION), 'menu' => $session_menu]);
$_SESSION['glpiactiveprofile'] = ['id' => -1, 'name' => 'borrowed'];
NativeMenu::restoreSession();
check('… also after a fatal error (shutdown function)', $_SESSION['glpiactiveprofile'] === $session_profile && $restore->getValue() === null);
if ($helpdesk_profiles !== []) {
    $help = NativeMenu::forProfile(array_key_first($helpdesk_profiles));
    check('menu of a simplified-interface profile', is_array($help) && isset($help['home']) && !isset($help['assets']), keys($help ?? []));
    check('… without the editor entry', !isset($help['config']));
    check('session profile restored again', $_SESSION['glpiactiveprofile'] === $session_profile);
}
$union = NativeMenu::forInterface('central');
check('menu of all profiles contains the own one', array_diff(array_keys($central ?? []), array_keys($union)) === []);

section('Storage');
LayoutRepository::delete('central', 0);
LayoutRepository::delete('central', $profile_id);
check('nothing stored: GLPI menu', LayoutRepository::findEffective('central', $profile_id) === null);
$all = ['sectors' => [['id' => 'assets', 'label' => 'All-' . run_id()]]];
LayoutRepository::save('central', 0, $all);
check('layout for all profiles applies', (LayoutRepository::findEffective('central', $profile_id)['sectors'][0]['label'] ?? '') === 'All-' . run_id());
// The cleaned layout is kept in GLPI's cache under a key made of the stored text: a row changed in
// the database (by hand, or by another server) is read again at once
$DB->update(LayoutRepository::TABLE, ['layout' => json_encode(['sectors' => [['id' => 'assets', 'label' => 'Changed-' . run_id()]]])], ['interface' => 'central', 'profiles_id' => 0, 'users_id' => 0]);
LayoutRepository::reset();
check('cache of cleaned layouts: a changed row is read again at once', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Changed-' . run_id());
LayoutRepository::save('central', 0, $all);
LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'assets', 'label' => 'Own-' . run_id()]]]);
check('own layout of the profile wins', (LayoutRepository::findEffective('central', $profile_id)['sectors'][0]['label'] ?? '') === 'Own-' . run_id());
check('listed as own layout', (LayoutRepository::getProfileLayouts()[$profile_id] ?? '') === 'central');
LayoutRepository::delete('central', $profile_id);
check('after deleting it, the layout for all profiles applies again', (LayoutRepository::findEffective('central', $profile_id)['sectors'][0]['label'] ?? '') === 'All-' . run_id());
check('other interface not affected', LayoutRepository::find('helpdesk', 0) === null || LayoutRepository::find('helpdesk', 0) !== LayoutRepository::find('central', 0));
check('unknown interface is not stored', (static function (): bool {
    LayoutRepository::save('nonsense', 0, ['sectors' => []]);
    return LayoutRepository::find('nonsense', 0) === null;
})());
$DB->update(LayoutRepository::TABLE, ['layout' => '{broken'], ['interface' => 'central', 'profiles_id' => 0]);
LayoutRepository::reset();
check('broken JSON in the table is ignored', LayoutRepository::find('central', 0) === null);

section('Hook in the page header of GLPI');
LayoutRepository::delete('central', 0);
$plain = page_header('assets', 'computer');
$plain_monitor = page_header('assets', 'monitor');
check('page header rendered', menu_html($plain) !== '', strlen($plain) . ' bytes');
check('without layout: editor entry in the menu', str_contains(menu_html($plain), '/plugins/menumanager/config'));

$name = 'Support-' . run_id();
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'helpdesk', 'label' => $name, 'entries' => [
        ['sector' => 'helpdesk', 'key' => 'ticket'],
        ['sector' => 'tools', 'key' => 'knowbaseitem'],
    ]],
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'monitor', 'hidden' => true]]],
    ['id' => 'cown' . substr(md5(run_id()), 0, 8), 'custom' => true, 'label' => 'Own-' . run_id(), 'entries' => [
        ['custom' => true, 'id' => 'clnk' . substr(md5(run_id()), 0, 8), 'label' => 'Wiki-' . run_id(), 'url' => 'https://wiki.example.com/' . run_id(), 'newtab' => true],
    ]],
]]);

$html = page_header('assets', 'computer');
$menu = menu_html($html);
check('renamed section in the menu', str_contains($menu, $name));
check('section moved to the top', strpos($menu, $name) < strpos($menu, '/front/computer.php'));
check('hidden entry not in the menu', !str_contains($menu, '/front/monitor.php'));
check('moved entry under the new section', strpos($menu, '/front/knowbaseitem.php') > strpos($menu, $name) && strpos($menu, '/front/knowbaseitem.php') < strpos($menu, '/front/computer.php'));
check('own section and link', str_contains($menu, 'Own-' . run_id()) && str_contains($menu, '/plugins/menumanager/go/clnk'));
check('own link marked for a new tab', str_contains($menu, 'mm-newtab'));
check('breadcrumbs of the page unchanged', str_contains(breadcrumbs_html($html), '/front/computer.php'));

// The entry of the editor can be hidden: the editor stays reachable through its symbol next to
// "Collapse menu" (meta "menumanager-editor" for menumanager.js and panel.js)
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'config', 'entries' => [['sector' => 'config', 'key' => 'menumanager', 'hidden' => true]]],
]]);
check('editor entry saved hidden, not in the menu', (LayoutRepository::find('central', 0)['sectors'][0]['entries'][0]['hidden'] ?? false) === true
    && !str_contains(menu_html(page_header('assets', 'computer')), MenuHook::OWN_PAGE . '"'));
unset($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager']);
plugin_init_menumanager();
$editor_meta = null;
foreach ((array) ($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager'] ?? []) as $tag) {
    if (($tag['properties']['name'] ?? '') === 'menumanager-editor') {
        $editor_meta = json_decode((string) $tag['properties']['content'], true);
    }
}
check('… the page gets the editor for the symbol next to "Collapse menu"', str_ends_with((string) ($editor_meta['url'] ?? ''), MenuHook::OWN_PAGE) && ($editor_meta['icon'] ?? '') === MenuHook::OWN_ICON, (string) json_encode($editor_meta));
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'helpdesk', 'label' => $name, 'entries' => [['sector' => 'helpdesk', 'key' => 'ticket'], ['sector' => 'tools', 'key' => 'knowbaseitem']]],
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'monitor', 'hidden' => true]]],
    ['id' => 'cown' . substr(md5(run_id()), 0, 8), 'custom' => true, 'label' => 'Own-' . run_id(), 'entries' => [
        ['custom' => true, 'id' => 'clnk' . substr(md5(run_id()), 0, 8), 'label' => 'Wiki-' . run_id(), 'url' => 'https://wiki.example.com/' . run_id(), 'newtab' => true],
    ]],
]]);

$html = page_header('assets', 'monitor');
check('hidden entry on its own page: kept for the breadcrumbs', str_contains(breadcrumbs_html($html), '/front/monitor.php'));
check('… and hidden with CSS', str_contains(menu_html($html), 'mm-hidden'));
check('… the buttons of the page are still there ("Add")', add_button($html) !== '' && add_button($html) === add_button($plain_monitor), add_button($html));

$html = page_header('tools', 'knowbaseitem');
check('moved entry on its own page: breadcrumbs show the new section', str_contains(breadcrumbs_html($html), $name));
check('… and the entry', str_contains(breadcrumbs_html($html), '/front/knowbaseitem.php'));
check('… the new section is the highlighted one', preg_match('~nav-item dropdown active"[^>]*>\s*<button[^>]*>\s*<i[^>]*></i>\s*<span class="menu-label">' . preg_quote($name, '~') . '~', menu_html($html)) === 1);

section('Editor');
$controller = new ConfigController();
// From the default settings of the user (e.g. the hint about hiding switched off by the user of an
// instance copied for the tests; the settings are restored at the end)
Preferences::save((int) Session::getLoginUserID(), []);
ob_start();
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
$content = (string) $response->getContent();
check('editor page rendered', $response->getStatusCode() === 200 && str_contains($content, 'id="mm-data"'));
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', $content, $m);
$editor = json_decode($m[1] ?? '', true);
check('editor data readable', is_array($editor) && isset($editor['layout']['sectors'], $editor['i18n'], $editor['languages']));
$expected_languages = class_exists('Glpi\\Locale\\LanguageRegistry') ? count(call_user_func(['Glpi\\Locale\\LanguageRegistry', 'all'])) : count($CFG_GLPI['languages']);
check('editor offers all languages of GLPI', count($editor['languages'] ?? []) === $expected_languages && isset($editor['languages']['de_DE']), count($editor['languages'] ?? []) . ' of ' . $expected_languages);
check('editor shows the saved layout first', ($editor['layout']['sectors'][0]['label'] ?? '') === $name);
check('editor data without dangerous characters', !str_contains($m[1] ?? '', '</') && !str_contains($m[1] ?? '', '<script'));
check('hint about hiding links to the profiles of GLPI (new tab)', str_contains($content, '<a href="' . $CFG_GLPI['root_doc'] . '/front/profile.php" target="_blank" rel="noopener">profile</a>'));
check('hints escaped once (no "&amp;quot;")', !str_contains($content, '&amp;quot;'));
check('hint about unsaved changes at the top has its own button "Save" (not the one right above "Save")', str_contains($content, 'id="mm-save-top"')
    && preg_match('~id="mm-unsaved-bottom"[^>]*>\s*<i[^>]*></i><span>[^<]*</span>~', $content) === 1 && str_contains($content, 'id="mm-save"'));

$saved = ['sectors' => [['id' => 'tools', 'label' => 'Posted-' . run_id()]]];
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode($saved)]));
check('save redirects back to the scope', $response instanceof RedirectResponse && str_ends_with($response->getTargetUrl(), '?scope=central'));
check('saved', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Posted-' . run_id());
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => '{nonsense']));
check('invalid JSON does not overwrite', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Posted-' . run_id());
$controller->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'POST', ['operation' => 'save', 'layout' => json_encode($saved)]));
check('save for a profile', LayoutRepository::find('central', $profile_id) !== null);
$controller->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'POST', ['operation' => 'reset']));
check('reset of the profile layout', LayoutRepository::find('central', $profile_id) === null && LayoutRepository::find('central', 0) !== null);
$controller->config(Request::create('/plugins/menumanager/config?scope=profile-999999999', 'POST', ['operation' => 'save', 'layout' => json_encode($saved)]));
check('unknown profile falls back to the scope "central"', LayoutRepository::find('central', 999999999) === null);

$rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = 0;
try {
    $controller->config(Request::create('/plugins/menumanager/config', 'GET'));
    check('without the right "Menu Manager": denied', false);
} catch (AccessDeniedHttpException) {
    check('without the right "Menu Manager": denied', true);
}
check('… and no editor entry in the menu', !isset(MenuHook::addOwnEntry(['config' => ['content' => []]])['config']['content']['menumanager']));

// READ only: the layouts can be seen, not changed
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
ob_start();
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
check('right "read": editor shown read-only', (json_decode($m[1] ?? '', true)['readonly'] ?? false) === true && !str_contains((string) $response->getContent(), 'value="save"'));
check('… editor entry in the menu', isset(MenuHook::addOwnEntry(['config' => ['content' => []]])['config']['content']['menumanager']));
$before = LayoutRepository::find('central', 0);
try {
    $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode($saved)]));
    check('… saving denied', false);
} catch (AccessDeniedHttpException) {
    check('… saving denied', LayoutRepository::find('central', 0) === $before);
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;

section('Redirect of own links');
$link_id = 'clnk' . substr(md5(run_id()), 0, 8);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00001', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => $link_id, 'label' => 'Wiki', 'url' => 'https://wiki.example.com/' . run_id()],
    ['custom' => true, 'id' => 'chidden01', 'label' => 'Hidden', 'url' => 'https://hidden.example.com', 'hidden' => true],
    ['custom' => true, 'id' => 'cinternal1', 'label' => 'Internal', 'url' => '/front/ticket.php'],
]]]]);
$links = new LinkController();
$response = $links->go($link_id);
check('link of the layout redirected', $response instanceof RedirectResponse && $response->getTargetUrl() === 'https://wiki.example.com/' . run_id());
foreach (['chidden01' => 'hidden link', 'cinternal1' => 'page of GLPI (linked directly)', 'cunknown01' => 'unknown id'] as $id => $label) {
    try {
        $links->go($id);
        check("not redirected: $label", false);
    } catch (NotFoundHttpException) {
        check("not redirected: $label", true);
    }
}

section('QR code of own links');
$qr_controller = new QrController();
foreach (['https://wiki.example.com/a?b=1', 'mailto:it@example.com?subject=Help', 'tel:+41 44 123 45 67'] as $qr_data) {
    $qr_answer = $qr_controller->qr(Request::create('/x?data=' . rawurlencode($qr_data)));
    check('QR code: 200 SVG for ' . $qr_data, $qr_answer->getStatusCode() === 200 && $qr_answer->headers->get('Content-Type') === 'image/svg+xml'
        && str_starts_with((string) $qr_answer->getContent(), '<?xml') && str_contains((string) $qr_answer->getContent(), '</svg>'), substr((string) $qr_answer->getContent(), 0, 200));
}
check('… headers: nosniff, kept a day privately, no scripts', $qr_answer->headers->get('X-Content-Type-Options') === 'nosniff'
    && str_contains((string) $qr_answer->headers->get('Cache-Control'), 'private') && str_contains((string) $qr_answer->headers->get('Cache-Control'), 'max-age=86400')
    && $qr_answer->headers->get('Content-Security-Policy') === "default-src 'none'; style-src 'unsafe-inline'", json_encode($qr_answer->headers->all()));
foreach (['javascript:alert(1)' => 'javascript:', 'data:text/html,<b>x</b>' => 'data:', 'https://example.com/' . str_repeat('a', 1000) => 'too long', '' => 'empty', '/front/ticket.php' => 'page of GLPI'] as $qr_data => $qr_label) {
    check('… 400 for ' . $qr_label, $qr_controller->qr(Request::create('/x?data=' . rawurlencode($qr_data)))->getStatusCode() === 400);
}
check('… 400 without data or with a list', $qr_controller->qr(Request::create('/x'))->getStatusCode() === 400 && $qr_controller->qr(Request::create('/x?data[]=https://example.com'))->getStatusCode() === 400);
$qr_route = (new ReflectionMethod(QrController::class, 'qr'))->getAttributes(SecurityStrategy::class)[0] ?? null;
check('… for logged-in users only', $qr_route !== null && ($qr_route->getArguments()[0] ?? null) === Firewall::STRATEGY_AUTHENTICATED);
// The links carry their address (placeholders replaced) for menumanager.js, the page the texts of the dialog
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00001', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'cqrlink01', 'label' => 'Wiki QR', 'url' => 'https://wiki.example.com/{login}', 'qr' => true],
    ['custom' => true, 'id' => 'cqrlink02', 'label' => 'Internal', 'url' => '/front/ticket.php', 'qr' => true],
]]], 'footer' => ['entries' => [['custom' => true, 'id' => 'cqrlink03', 'label' => 'Phone', 'url' => 'tel:+41 44 123', 'qr' => true]]]]);
$qr_extras = MenuHook::extras() ?? [];
check('QR code: address of the main menu link in the extras, with the placeholders replaced', ($qr_extras[MenuRenderer::extraKey('cqrlink01')]['q'] ?? '') === 'https://wiki.example.com/' . rawurlencode(Cast::string($_SESSION['glpiname'] ?? ''))
    && !isset($qr_extras[MenuRenderer::extraKey('cqrlink02')]), json_encode($qr_extras));
check('… real address for the link only without placeholders (the data of the user go in only when it is opened)', !isset($qr_extras[MenuRenderer::extraKey('cqrlink01')]['u']));
$qr_footer = MenuHook::footerItems('/glpi');
check('… the footer link with its real address, not the redirect (the browser shows it on the link)', ($qr_footer['items'][0]['url'] ?? '') === 'tel:+4144123', json_encode($qr_footer));
check('… footer link with its address', ($qr_footer['items'][0]['qr'] ?? '') === 'tel:+4144123', json_encode($qr_footer));
$qr_settings = MenuHook::qrSettings('/glpi', $qr_extras, $qr_footer['items'] ?? []);
check('… the page gets the address of the codes and the texts of the dialog', ($qr_settings['url'] ?? '') === '/glpi/plugins/menumanager/qr' && ($qr_settings['texts']['open'] ?? '') !== '');
check('… not without such a link', MenuHook::qrSettings('/glpi', [], []) === null);

section('Embedded website');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00002', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'cview0001', 'label' => 'Wiki-' . run_id(), 'url' => 'https://wiki.example.com/' . run_id(), 'target' => 'embed'],
    ['custom' => true, 'id' => 'cview0002', 'label' => 'Tab', 'url' => 'https://tab.example.com', 'target' => 'blank'],
    ['custom' => true, 'id' => 'cview0003', 'label' => 'Hidden', 'url' => 'https://hidden.example.com', 'target' => 'embed', 'hidden' => true],
]]]]);
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
ob_start();
$response = (new ViewController())->view('cview0001');
$html = ob_get_clean() . $response->getContent();
check('page rendered', $response->getStatusCode() === 200);
check('website in an iframe', str_contains($html, '<iframe src="https://wiki.example.com/' . run_id() . '"'));
check('link marked as the current page in the menu', preg_match('~class="dropdown-item active"\s+href="[^"]*/plugins/menumanager/view/cview0001"~', menu_html($html)) === 1);
check('breadcrumbs show the section and the link', str_contains(breadcrumbs_html($html), 'Links') && str_contains(breadcrumbs_html($html), 'Wiki-' . run_id()));
check('offers to open the website in a new tab', str_contains($html, 'href="https://wiki.example.com/' . run_id() . '" target="_blank"'));
check('"Edit menu entry" opens the editor with this entry', str_contains($html, '/plugins/menumanager/config?scope=central&amp;edit=cview0001&amp;back=1'));
// Own link with a text instead of an address: JSON for the dialog, else a page of GLPI with the text
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00002', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'ctext0101', 'label' => 'Hours-' . run_id(), 'text' => "Mo–Fr 8–17\n<b>Phone</b> 1234"],
    ['custom' => true, 'id' => 'ctext0102', 'label' => 'Not for me', 'text' => 'Secret', 'profiles' => [999999]],
]]], 'footer' => ['entries' => [['custom' => true, 'id' => 'ctext0103', 'label' => 'Footer text', 'text' => 'In the footer']]]]);
$text_answer = (new ViewController())->text(Request::create('/plugins/menumanager/text/ctext0101', 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), 'ctext0101');
$text_json = json_decode((string) $text_answer->getContent(), true);
check('text link: name and text as JSON for the dialog (never cached)', ($text_json['title'] ?? '') === 'Hours-' . run_id() && ($text_json['text'] ?? '') === "Mo–Fr 8–17\n<b>Phone</b> 1234"
    && str_contains((string) $text_answer->headers->get('Cache-Control'), 'no-store'), (string) $text_answer->getContent());
check('… with its title (no option, name shown)', ($text_json['notitle'] ?? null) === false);
// Option "Without title": stored only when chosen; unset it follows "icon only" of the link
$notitle_layout = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$notitle_layout['sectors'][] = ['id' => 'cown00003', 'custom' => true, 'label' => 'Texts', 'entries' => [
    ['custom' => true, 'id' => 'ctext0203', 'label' => 'Chosen', 'text' => 'Without title', 'notitle' => true],
    ['custom' => true, 'id' => 'ctext0204', 'label' => 'Address', 'url' => 'https://example.org/', 'notitle' => true],
]];
$notitle_layout['header'] = ['entries' => [
    ['custom' => true, 'id' => 'ctext0201', 'label' => 'Icon only', 'icon' => 'ti ti-clock', 'text' => 'Hours', 'icon_only' => true],
    ['custom' => true, 'id' => 'ctext0202', 'label' => 'Icon, title wanted', 'icon' => 'ti ti-clock', 'text' => 'Hours', 'icon_only' => true, 'notitle' => false],
]];
LayoutRepository::save('central', 0, $notitle_layout);
LayoutRepository::reset();
$notitle_of = static fn(string $id): mixed => json_decode((string) (new ViewController())->text(Request::create('/x?format=json'), $id)->getContent(), true)['notitle'] ?? null;
$notitle_values = [$notitle_of('ctext0203'), $notitle_of('ctext0201'), $notitle_of('ctext0202')];
check('without title: chosen for the link; unset and the name hidden ("icon only"): too; chosen against it: with title', $notitle_values === [true, true, false], (string) json_encode($notitle_values));
$stored_notitle = LayoutRepository::find('central', 0);
$stored_header = array_column($stored_notitle['header']['entries'] ?? [], null, 'id');
check('… stored only when chosen, and only for text links', !array_key_exists('notitle', $stored_header['ctext0201'] ?? ['notitle' => 1]) && ($stored_header['ctext0202']['notitle'] ?? null) === false
    && !array_key_exists('notitle', array_column(end($stored_notitle['sectors'])['entries'] ?? [], null, 'id')['ctext0204'] ?? ['notitle' => 1]), (string) json_encode($stored_header));
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
ob_start();
$text_page = (new ViewController())->text(Request::create('/plugins/menumanager/text/ctext0101'), 'ctext0101');
$text_html = ob_get_clean() . $text_page->getContent();
check('… opened as a page (new tab): the text escaped, with its line breaks kept', $text_page->getStatusCode() === 200 && str_contains($text_html, '&lt;b&gt;Phone&lt;/b&gt; 1234') && str_contains($text_html, 'white-space: pre-line'));
check('… in the menu: the link leads to its text', str_contains(menu_html(page_header('assets', 'computer')), '/plugins/menumanager/text/ctext0101'));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00002', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'ctext0104', 'label' => 'Help page', 'html' => true, 'text' => '<p>See <a href="/front/ticket.php">tickets</a></p>'],
    ['custom' => true, 'id' => 'ctext0105', 'label' => 'Hidden help', 'hidden' => true, 'text' => 'Only linked from another text'],
    ['custom' => true, 'id' => 'ctext0106', 'label' => 'Hidden, not mine', 'hidden' => true, 'text' => 'Secret', 'profiles' => [999999]],
]], ['id' => 'cown00003', 'custom' => true, 'hidden' => true, 'label' => 'Hidden section', 'entries' => [
    ['custom' => true, 'id' => 'ctext0107', 'label' => 'In a hidden section', 'text' => 'Also reachable'],
]]], 'footer' => ['entries' => [['custom' => true, 'id' => 'ctext0103', 'label' => 'Footer text', 'text' => 'In the footer']]]]);
$html_json = json_decode((string) (new ViewController())->text(Request::create('/x?format=json'), 'ctext0104')->getContent(), true);
check('… formatted text: as HTML, links to pages of GLPI with its path', ($html_json['html'] ?? false) === true
    && ($html_json['text'] ?? '') === '<p>See <a href="' . Asset::rootDoc() . '/front/ticket.php">tickets</a></p>', (string) json_encode($html_json));
check('… hidden (or in a hidden section): still shown when another text links to it, but not in the menu', (json_decode((string) (new ViewController())->text(Request::create('/x?format=json'), 'ctext0105')->getContent(), true)['text'] ?? '') === 'Only linked from another text'
    && (json_decode((string) (new ViewController())->text(Request::create('/x?format=json'), 'ctext0107')->getContent(), true)['text'] ?? '') === 'Also reachable'
    && MenuHook::findOwnEntry('ctext0105') === null && !str_contains(menu_html(page_header('assets', 'computer')), 'Hidden help'));
check('… also a text of the footer', (json_decode((string) (new ViewController())->text(Request::create('/x?format=json'), 'ctext0103')->getContent(), true)['text'] ?? '') === 'In the footer');
foreach (['ctext0102' => 'limited to another profile', 'ctext0106' => 'hidden and limited to another profile', 'ctext9999' => 'unknown', 'cown00002' => 'a section'] as $text_id => $why) {
    try {
        (new ViewController())->text(Request::create('/x?format=json'), $text_id);
        check('… not found: ' . $why, false);
    } catch (NotFoundHttpException) {
        check('… not found: ' . $why, true);
    }
}
// The layout of the embedded website again (for the checks below)
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00002', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'cview0001', 'label' => 'Wiki-' . run_id(), 'url' => 'https://wiki.example.com/' . run_id(), 'target' => 'embed'],
    ['custom' => true, 'id' => 'cview0002', 'label' => 'Tab', 'url' => 'https://tab.example.com', 'target' => 'blank'],
    ['custom' => true, 'id' => 'cview0003', 'label' => 'Hidden', 'url' => 'https://hidden.example.com', 'target' => 'embed', 'hidden' => true],
]]]]);

// GLPI's help embedded ("Help" of the user menu set to "embedded"): GLPI's help link of the interface
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
$help_url_before = $GLOBALS['CFG_GLPI']['central_doc_url'] ?? '';
$GLOBALS['CFG_GLPI']['central_doc_url'] = 'https://help.example.com/' . run_id();
ob_start();
$help_response = (new ViewController())->help();
$help_html = ob_get_clean() . $help_response->getContent();
$GLOBALS['CFG_GLPI']['central_doc_url'] = $help_url_before;
check('help page: GLPI\'s help link of the interface in an iframe, with "Open in a new tab", no "Edit menu entry"', $help_response->getStatusCode() === 200
    && str_contains($help_html, '<iframe src="https://help.example.com/' . run_id() . '"') && str_contains($help_html, 'target="_blank"') && !str_contains($help_html, 'edit='));
$rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
ob_start();
$html_reader = ob_get_clean() . (new ViewController())->view('cview0001')->getContent();
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
ob_start();
$html_personal = ob_get_clean() . (new ViewController())->view('cview0001')->getContent();
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;
check('… not for users who may only look at the menus', !str_contains($html_reader, 'edit=cview0001'));
check('… users with an own menu edit it there', str_contains($html_personal, 'config?scope=personal&amp;edit=cview0001'));

ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&edit=cview0001&back=1', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
check('editor told which entry to open', (json_decode($m[1] ?? '', true)['edit'] ?? '') === 'cview0001');
check('… and keeps it in the form address', str_contains((string) $response->getContent(), '?scope=central&amp;edit=cview0001&amp;back=1"'));
$stored = LayoutRepository::find('central', 0);
$stored['sectors'][0]['entries'][0]['collapse'] = true;
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&edit=cview0001&back=1', 'POST', ['operation' => 'save', 'layout' => json_encode($stored)]));
check('after saving back to the embedded website, with its options', $response instanceof RedirectResponse && str_ends_with($response->getTargetUrl(), '/plugins/menumanager/view/cview0001?mm_view=collapse'), $response instanceof RedirectResponse ? $response->getTargetUrl() : '');
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&edit=cview0002&back=1', 'POST', ['operation' => 'save', 'layout' => json_encode($stored)]));
check('… not for a link that is not embedded (stays in the editor)', $response instanceof RedirectResponse && str_contains($response->getTargetUrl(), '/plugins/menumanager/config?scope=central'));
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&edit=https://evil.example&back=1', 'POST', ['operation' => 'save', 'layout' => json_encode($stored)]));
check('… never to an address from the request', $response instanceof RedirectResponse && !str_contains($response->getTargetUrl(), 'evil'));

$stored = LayoutRepository::find('central', 0);
$stored['sectors'][0]['entries'][0]['bar'] = false;
LayoutRepository::save('central', 0, $stored);
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
ob_start();
$html_nobar = ob_get_clean() . (new ViewController())->view('cview0001')->getContent();
check('line above the website switched off for the link: not shown', !str_contains($html_nobar, 'mm-view-bar') && str_contains($html_nobar, '<iframe src="https://wiki.example.com/' . run_id() . '"'));
check('… shown otherwise', str_contains($html, 'class="mm-view-bar"'));

foreach (['cview0002' => 'link not set to "embedded"', 'cview0003' => 'hidden link', 'cunknown2' => 'unknown id'] as $id => $label) {
    try {
        (new ViewController())->view($id);
        check("not shown: $label", false);
    } catch (NotFoundHttpException) {
        check("not shown: $label", true);
    }
}

section('Saved searches and other pages');
$searches = [];
foreach (['public' => 0, 'private' => 1] as $kind => $is_private) {
    $search = new SavedSearch();
    $searches[$kind] = (int) $search->add([
        'name'         => 'Search-' . $kind . '-' . run_id(),
        'type'         => SavedSearch::SEARCH,
        'itemtype'     => 'Ticket',
        'users_id'     => Session::getLoginUserID(),
        'is_private'   => $is_private,
        'entities_id'  => 0,
        'is_recursive' => 1,
        'url'          => '/front/ticket.php?is_deleted=0',
    ]);
}
on_cleanup(static function () use ($searches): void {
    foreach ($searches as $id) {
        (new SavedSearch())->delete(['id' => $id], true);
    }
});
check('test searches created', $searches['public'] > 0 && $searches['private'] > 0, implode(',', $searches));
$search_names = static function (string $scope): array {
    ob_start();
    $response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'GET'));
    ob_end_clean();
    preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);

    return array_column(json_decode($m[1] ?? '', true)['searches'] ?? [], 'url', 'name');
};
$shared = $search_names('central');
check('layout of the profiles: public saved searches to choose', ($shared['Search-public-' . run_id()] ?? '') === '/front/savedsearch.php?action=load&id=' . $searches['public']);
check('… not the private ones (only their owner could load them)', !isset($shared['Search-private-' . run_id()]));
$personal = $search_names('personal');
check('own menu: also the own private saved searches', isset($personal['Search-public-' . run_id()], $personal['Search-private-' . run_id()]));

$search_url = '/front/savedsearch.php?action=load&id=' . $searches['public'];
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'helpdesk', 'entries' => [
    ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => $search_url, 'target' => 'blank'],
]]]]);
$html = page_header('helpdesk', 'ticket');
$menu = menu_html($html);
check('entry of GLPI opens the saved search', str_contains($menu, 'href="' . $CFG_GLPI['root_doc'] . htmlescape($search_url) . '"'), $search_url);
check('… in a new tab', preg_match('~mm-newtab~', $menu) === 1);
check('… still highlighted on its page', preg_match('~class="dropdown-item active"\s+href="[^"]*savedsearch\.php~', $menu) === 1);
check('… buttons of the page kept', add_button($html) !== '' && str_contains(add_button($html), 'ticket.form.php'), add_button($html));

section('Placeholders in links to other websites');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00003', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'cplace001', 'label' => 'Wiki', 'url' => 'https://{login}.example.com/u/{login}?id={user_id}&lang={language}'],
    ['custom' => true, 'id' => 'cplace002', 'label' => 'Embedded', 'url' => 'https://wiki.example.com/{user_id}', 'target' => 'embed'],
]]]]);
$login = (string) $_SESSION['glpiname'];
$response = (new LinkController())->go('cplace001');
check('redirect with the data of the user (not in the host)', $response instanceof RedirectResponse
    && $response->getTargetUrl() === 'https://{login}.example.com/u/' . rawurlencode($login) . '?id=' . Session::getLoginUserID() . '&lang=' . $_SESSION['glpilanguage'], $response instanceof RedirectResponse ? $response->getTargetUrl() : '');
$html = page_header('helpdesk', 'ticket');
check('… the menu itself has no user data', str_contains(menu_html($html), '/plugins/menumanager/go/cplace001') && !str_contains(menu_html($html), 'example.com'));
$GLOBALS['HEADER_LOADED'] = false;
$GLOBALS['FOOTER_LOADED'] = false;
ob_start();
$html = ob_get_clean() . (new ViewController())->view('cplace002')->getContent();
check('embedded website with the data of the user', str_contains($html, '<iframe src="https://wiki.example.com/' . Session::getLoginUserID() . '"'));

section('Number of results');
$count_search = new SavedSearch();
$count_id = (int) $count_search->add([
    'name' => 'Count-' . run_id(), 'type' => SavedSearch::SEARCH, 'itemtype' => 'Profile', 'users_id' => Session::getLoginUserID(),
    'is_private' => 0, 'entities_id' => 0, 'is_recursive' => 1, 'url' => '/front/profile.php?is_deleted=0',
]);
on_cleanup(static function () use ($count_id): void {
    (new SavedSearch())->delete(['id' => $count_id], true);
});
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [
    ['sector' => 'admin', 'key' => 'profile', 'url' => '/front/savedsearch.php?action=load&id=' . $count_id, 'count' => true],
]]]]);
check('entry with the number in the menu (marked for the script)', str_contains(menu_html(page_header('admin', 'profile')), 'mm-count-' . $count_id));
$profiles_total = countElementsInTable(Profile::getTable());
check('number counted as GLPI does', CountController::count($count_id) === $profiles_total, CountController::count($count_id) . ' / ' . $profiles_total);
check('only searches of the user\'s menu are counted', CountController::getSearchIds() === [$count_id]);
$GLPI_CACHE->delete('plugin_menumanager_count_' . md5(Session::getLoginUserID() . '|' . MenuHook::getProfileId() . '|' . json_encode($_SESSION['glpiactiveentities'] ?? [])) . '_' . $count_id);
$response = (new CountController())->counts();
check('numbers as JSON, not cached by the browser', json_decode((string) $response->getContent(), true) === [(string) $count_id => $profiles_total]
    && str_contains((string) $response->headers->get('Cache-Control'), 'no-store'), (string) $response->getContent());
if (session_status() !== PHP_SESSION_ACTIVE) {
    // The controller releases the session lock; the tests go on with the same data
    @session_start();
}
$count_search->update(['id' => $count_id, 'do_count' => SavedSearch::COUNT_NO]);
check('no number if counting is switched off for the search', CountController::count($count_id) === null);
check('no number for unknown searches', CountController::count(999999999) === null);

section('Add to my favorites (star)');
$favorites = new FavoriteController();
$user_id = (int) Session::getLoginUserID();
LayoutRepository::delete('central', 0, $user_id);
Favorites::store($user_id, 'central', []);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Shared-' . run_id()]]]);
$state = json_decode((string) $favorites->favorite(Request::create('/plugins/menumanager/favorite?page=' . rawurlencode('/front/ticket.php?is_deleted=0&mm_view=collapse'), 'GET'))->getContent(), true);
check('state of a page: may be added, not a favorite yet, with texts', ($state['allowed'] ?? null) === true && ($state['favorite'] ?? null) === false && isset($state['texts']['add'], $state['texts']['ok']));
$state = json_decode((string) $favorites->favorite(Request::create('/plugins/menumanager/favorite?page=' . rawurlencode('/plugins/menumanager/config'), 'GET'))->getContent(), true);
check('… pages of the plugin cannot be added', ($state['allowed'] ?? null) === false);
$response = $favorites->favorite(Request::create('/plugins/menumanager/favorite', 'POST', ['page' => '/front/ticket.php?is_deleted=0&mm_view=collapse', 'name' => 'Star-' . run_id(), 'icon' => 'ti ti-alert-circle', 'operation' => 'add']));
$stored = Favorites::load($user_id, 'central');
check('added as a favorite (page options removed, icon of the menu entry)', count($stored) === 1 && $stored[0]['label'] === 'Star-' . run_id()
    && $stored[0]['url'] === '/front/ticket.php?is_deleted=0' && $stored[0]['icon'] === 'ti ti-alert-circle', json_encode($stored));
check('… no own menu created (the menu that applies stays)', LayoutRepository::find('central', 0, $user_id) === null);
check('… answer: now a favorite', (json_decode((string) $response->getContent(), true)['favorite'] ?? null) === true);
$state = json_decode((string) $favorites->favorite(Request::create('/plugins/menumanager/favorite?page=' . rawurlencode('/front/ticket.php?is_deleted=0'), 'GET'))->getContent(), true);
check('… star shown as set', ($state['favorite'] ?? null) === true);
$menu = menu_html(page_header('helpdesk', 'ticket'));
check('… shown at the top of the menu that applies (for all profiles)', str_contains($menu, 'Star-' . run_id()) && str_contains($menu, 'Shared-' . run_id())
    && strpos($menu, 'Star-' . run_id()) < strpos($menu, 'Shared-' . run_id()));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Changed-' . run_id()]]]);
$menu = menu_html(page_header('helpdesk', 'ticket'));
check('later changes of that menu show too (no frozen copy)', str_contains($menu, 'Changed-' . run_id()) && str_contains($menu, 'Star-' . run_id()));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Mine-' . run_id()]]], $user_id);
check('… also on top of an own menu', str_contains(menu_html(page_header('helpdesk', 'ticket')), 'Star-' . run_id()) && str_contains(menu_html(page_header('helpdesk', 'ticket')), 'Mine-' . run_id()));
LayoutRepository::delete('central', 0, $user_id);
$favorites->favorite(Request::create('/plugins/menumanager/favorite', 'POST', ['page' => '/front/ticket.php?is_deleted=0', 'operation' => 'remove']));
check('removed again, no own menu created', Favorites::load($user_id, 'central') === [] && LayoutRepository::find('central', 0, $user_id) === null
    && !str_contains(menu_html(page_header('helpdesk', 'ticket')), 'Star-' . run_id()));
$response = $favorites->favorite(Request::create('/plugins/menumanager/favorite', 'POST', ['page' => 'https://evil.example.com', 'operation' => 'add']));
check('other websites refused', $response->getStatusCode() === 400);
$rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE;
try {
    $favorites->favorite(Request::create('/plugins/menumanager/favorite?page=%2Ffront%2Fticket.php', 'GET'));
    check('without the right "Own menu": denied', false);
} catch (AccessDeniedHttpException) {
    check('without the right "Own menu": denied', true);
}
check('… and no favorites shown', !str_contains(menu_html(page_header('helpdesk', 'ticket')), Favorites::SECTOR_ID));
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;

section('Places of the favorites and "Recently viewed"');
$prefs_quick = Preferences::get($user_id);
Preferences::save($user_id, ['favorites_place' => 'glpi', 'recent_place' => 'favorites', 'recent' => 'on'] + $prefs_quick);
check('places: by default the favorites and "Recently viewed" in GLPI\'s menu, nothing for favorites.js', Preferences::sanitize(null)['favorites_place'] === 'glpi'
    && Preferences::sanitize(null)['recent_place'] === 'favorites' && MenuHook::personalPlaces('/glpi') === ['favorites' => 'glpi', 'recent' => 'glpi'] && MenuHook::quickAccess('/glpi') === null);
check(
    '… former settings taken over: a group in the footer bar or the user menu goes there, "Recently viewed" only if it was the list chosen',
    Preferences::sanitize(['quick_favorites' => 'footer'])['favorites_place'] === 'footer' && Preferences::sanitize(['quick_favorites' => 'off'])['favorites_place'] === 'glpi'
    && Preferences::sanitize(['quick_pages' => 'usermenu', 'quick_pages_list' => 'recent'])['recent_place'] === 'usermenu'
    && Preferences::sanitize(['quick_pages' => 'usermenu', 'quick_pages_list' => 'frequent'])['recent_place'] === 'favorites'
    && Preferences::sanitize(['favbar' => 'on'])['favorites_place'] === 'footer' && Preferences::sanitize(['favbar' => 'on', 'favorites_place' => 'glpi'])['favorites_place'] === 'glpi'
    && !array_key_exists('quick_favorites', Preferences::sanitize(['quick_favorites' => 'footer'])),
);
Preferences::save($user_id, ['favorites_place' => 'usermenu', 'recent_place' => 'panel', 'panel' => 'off', 'recent' => 'on', 'frequent' => 'on'] + $prefs_quick);
check('… in the user menu: told to favorites.js; a place the user does not have (the extra menu switched off) is the user menu', MenuHook::personalPlaces('/glpi') === ['favorites' => 'usermenu', 'recent' => 'usermenu']
    && MenuHook::quickAccess('/glpi') === ['favorites' => 'usermenu', 'recent' => 'usermenu'], json_encode(MenuHook::quickAccess('/glpi')));
// One favorite of this test (the user's favorites are put back right after)
$favorites_quick = Favorites::load($user_id, 'central');
Favorites::store($user_id, 'central', Favorites::add($favorites_quick, '/front/computer.php?quick=' . run_id(), 'PCs', 'ti ti-device-laptop'));
$quick_menu = menu_html(page_header('assets', 'computer'));
Preferences::save($user_id, ['favorites_place' => 'glpi'] + Preferences::get($user_id));
$glpi_menu = menu_html(page_header('assets', 'computer'));
Favorites::store($user_id, 'central', $favorites_quick);
check('… the section of the favorites stays in GLPI\'s menu, marked for favorites.js (hidden there by the stylesheet)', str_contains($quick_menu, 'quick=' . run_id())
    && str_contains($quick_menu, MenuHook::QUICK_CLASS . ' mm-quick-favorites') && str_contains($glpi_menu, 'quick=' . run_id()) && !str_contains($glpi_menu, 'mm-quick-favorites'));
Preferences::save($user_id, ['recent_place' => 'none'] + Preferences::get($user_id));
check('… "Recently viewed" set to "None": not in the menu', !in_array(Recent::SECTOR_ID, array_column(MenuHook::getEffectiveLayout()['sectors'] ?? [], 'id'), true));
Preferences::save($user_id, $prefs_quick);

section('My favorites in the editor');
Favorites::store($user_id, 'central', Favorites::add([], '/front/ticket.php', 'Fav-' . run_id()));
ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=favorites', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
$editor = json_decode($m[1] ?? '', true);
check('"My favorites": only the section of the favorites, marked for the editor', ($editor['favorites'] ?? false) === true && count($editor['layout']['sectors'] ?? []) === 1
    && ($editor['layout']['sectors'][0]['entries'][0]['label'] ?? '') === 'Fav-' . run_id());
check('… no export, import, preview or new sections', !str_contains((string) $response->getContent(), 'id="mm-export"') && !str_contains((string) $response->getContent(), 'id="mm-preview-open"')
    && !str_contains((string) $response->getContent(), 'id="mm-add-sector"'));
$layout = $editor['layout'];
$layout['sectors'][0]['entries'][0]['label'] = 'Renamed-' . run_id();
$layout['sectors'][] = ['id' => 'assets', 'label' => 'Sneaked in'];
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=favorites', 'POST', ['operation' => 'save', 'layout' => json_encode($layout)]));
check('saved: only the favorites, nothing else, no menu changed', $response instanceof RedirectResponse && (Favorites::load($user_id, 'central')[0]['label'] ?? '') === 'Renamed-' . run_id()
    && LayoutRepository::find('central', 0, $user_id) === null);
// A request that cannot be read (cut off, or too large): nothing changed, not all favorites deleted
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=favorites', 'POST', ['operation' => 'save', 'layout' => '{"sectors":[{"id"']));
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=favorites', 'POST', ['operation' => 'save', 'layout' => str_repeat(' ', ConfigController::MAX_LAYOUT_REQUEST_BYTES + 1)]));
check('… a request that cannot be read changes nothing', (Favorites::load($user_id, 'central')[0]['label'] ?? '') === 'Renamed-' . run_id());
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=favorites', 'POST', ['operation' => 'reset']));
check('"Delete all favorites"', Favorites::load($user_id, 'central') === []);

section('Favorites stored in own menus before: moved out on installation');
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => Favorites::SECTOR_ID, 'custom' => true, 'label' => 'Old', 'entries' => [['custom' => true, 'id' => 'cold00001', 'label' => 'Old-' . run_id(), 'url' => '/front/old.php']]],
    ['id' => 'tools', 'label' => 'Kept-' . run_id()],
]], $user_id);
Favorites::moveOutOfLayouts();
check('favorite moved to the favorites', (Favorites::load($user_id, 'central')[0]['label'] ?? '') === 'Old-' . run_id());
check('… section removed from the own menu, the rest kept', array_column(LayoutRepository::find('central', 0, $user_id)['sectors'] ?? [], 'id') === ['tools']);
LayoutRepository::delete('central', 0, $user_id);
Favorites::store($user_id, 'central', []);

section('Hint: the edited layout does not apply to me');
$editor_html = static function (string $scope): string {
    ob_start();
    $response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'GET'));
    ob_end_clean();

    return (string) $response->getContent();
};
check('editor: no warning about plugins changing the menu later while there are none', !str_contains($editor_html('central'), 'id="mm-later-plugins"'));
// A plugin that registers its menu hook late (in its own "post_init", after this one): named, an
// inactive one not (made active for the test through GLPI's list of active plugins)
$active_plugins = new ReflectionProperty(Plugin::class, 'activated_plugins');
$active_before  = $active_plugins->getValue();
$active_plugins->setValue(null, array_merge((array) $active_before, ['mmlatetest']));
$hooks_before = $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS];
$PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['mmlatetest']     = static fn(array $menu): array => $menu;
$PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['mmlateinactive'] = static fn(array $menu): array => $menu;
$later_html = $editor_html('central');
check('… a plugin whose menu hook runs later: named (an inactive one not), the editor warns', MenuHook::laterMenuPlugins() === ['mmlatetest' => 'mmlatetest']
    && str_contains($later_html, 'id="mm-later-plugins"') && str_contains($later_html, 'mmlatetest') && !str_contains($later_html, 'mmlateinactive'), (string) json_encode(MenuHook::laterMenuPlugins()));
$PLUGIN_HOOKS[Hooks::REDEFINE_MENUS] = $hooks_before;
$active_plugins->setValue(null, $active_before);
LayoutRepository::save('central', 0, ['sectors' => []], $user_id);
check('own menu: hint in the layout for all profiles, with a link to the own menu', str_contains($editor_html('central'), 'id="mm-shadow"') && str_contains($editor_html('central'), 'config?scope=personal'));
check('… not in the own menu itself', !str_contains($editor_html('personal'), 'id="mm-shadow"'));
LayoutRepository::delete('central', 0, $user_id);
check('… no hint without an own menu', !str_contains($editor_html('central'), 'id="mm-shadow"'));

section('Ratings of the help');
check('column of the ratings exists', HelpRatings::hasColumn(true));
check('cleaning: valid keys, 1 to 5 stars, dates', HelpRatings::sanitize(['links' => ['rating' => 4, 'date' => '2026-10-28', 'sent' => true], 'Bad Key' => ['rating' => 3],
    'faq-embed' => ['rating' => 9], 'start' => ['rating' => '2', 'date' => 'x']]) === ['links' => ['rating' => 4, 'date' => '2026-10-28', 'sent' => true], 'start' => ['rating' => 2, 'date' => '', 'sent' => false]]);
$prefs_before = Preferences::get($user_id);
$rated = HelpRatings::rate($user_id, 'links', 5, false);
check('5 stars stored with the date, not sent', ($rated['links'] ?? null) === ['rating' => 5, 'date' => date('Y-m-d'), 'sent' => false]);
HelpRatings::rate($user_id, 'faq-embed', 2, true);
check('… a second one kept next to it, "sent" stored', HelpRatings::load($user_id)['faq-embed'] === ['rating' => 2, 'date' => date('Y-m-d'), 'sent' => true] && isset(HelpRatings::load($user_id)['links']));
check('… invalid key or rating refused', HelpRatings::rate($user_id, '<x>', 3, false) === null && HelpRatings::rate($user_id, 'links', 6, false) === null && HelpRatings::rate($user_id, 'links', 0, false) === null);
check('… settings of the editor kept, other users have none', Preferences::get($user_id) === $prefs_before && HelpRatings::load(999999999) === []);
$settings = new SettingsController();
$response = $settings->helpRating(Request::create('/plugins/menumanager/helprating', 'POST', ['key' => 'links', 'rating' => '3', 'sent' => '1']));
$answer = json_decode((string) $response->getContent(), true);
check('address: rating stored, answer = all ratings', $response->getStatusCode() === 200 && ($answer['ratings']['links']['rating'] ?? 0) === 3 && ($answer['ratings']['links']['sent'] ?? false) === true
    && isset($answer['ratings']['faq-embed']));
$ratings_before = HelpRatings::load($user_id);
$response = $settings->helpRating(Request::create('/plugins/menumanager/helprating', 'POST', ['key' => ['x'], 'rating' => 'five']));
check('… invalid input: 400, nothing stored', $response->getStatusCode() === 400 && HelpRatings::load($user_id) === $ratings_before);
try {
    $settings->helpRating(Request::create('/plugins/menumanager/helprating', 'GET'));
    check('… only POST', false);
} catch (MethodNotAllowedHttpException) {
    check('… only POST', true);
}
ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
$html = (string) $response->getContent();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', $html, $m);
$editor_data = json_decode($m[1] ?? '', true);
check('editor: ratings of the user, where they are stored and where feedback goes', ($editor_data['help_ratings']['links']['rating'] ?? 0) === 3
    && str_ends_with((string) ($editor_data['help_rating_url'] ?? ''), '/plugins/menumanager/helprating') && ($editor_data['feedback_url'] ?? '') === HelpRatings::feedbackUrl()
    && ($editor_data['plugin_version'] ?? '') === PLUGIN_MENUMANAGER_VERSION && ($editor_data['glpi_version'] ?? '') === GLPI_VERSION);
check('feedback goes to developer-labs.com (unless set otherwise)', defined('PLUGIN_MENUMANAGER_FEEDBACK_URL') || HelpRatings::feedbackUrl() === 'https://developer-labs.com/php/feedback.php');
// Stars below every chapter and every question of the FAQ, each with its own key
preg_match_all('~data-mm-rate="([^"]+)"~', $html, $rate_keys);
$expected_keys = ['start', 'arrange', 'links', 'layouts', 'favorites', 'versions', 'faq', 'faq-not-shown', 'faq-extra-menu', 'faq-extra-menu-empty', 'faq-missing', 'faq-embed', 'faq-rights', 'faq-versions', 'faq-hide-editor'];
check(
    'help: stars below the chapters and below each question, keys unique',
    array_diff($expected_keys, $rate_keys[1]) === [] && count($rate_keys[1]) === count(array_unique($rate_keys[1])),
    implode(',', $rate_keys[1]),
);
// … and below every section shown (e.g. "limits-users", "settings-own-css"), with its own key
preg_match_all('~<section class="mm-help-section" id="mm-help-([^"]+)">(.*?)</section>~s', $html, $help_sections, PREG_SET_ORDER);
check(
    'help: stars below every section, rating that section',
    $help_sections !== [] && array_filter($help_sections, static fn($s) => !str_contains($s[2], 'data-mm-rate="' . $s[1] . '"')) === [],
    (string) count($help_sections),
);
check('… all ratings fit into the storage', count($rate_keys[1]) <= HelpRatings::MAX_RATINGS);
check('… 5 stars each', substr_count($html, 'class="mm-rate-star"') === 5 * count($rate_keys[1]));
// The badge "PRO" right after the heading of a section about a Pro function: a button with the
// state, the same look without a note for users without it (pro null)
check('help: the badge "PRO" with its note after the heading of a Pro section', preg_match('~<section class="mm-help-section" id="mm-help-limits-whynot">\s*<h4[^>]*>[^<]*<button type="button" class="mm-pro-badge [^"]*" data-mm-pro="whynot"~', $html) === 1
    && preg_match('~<section class="mm-help-section" id="mm-help-limits-profiles">\s*<h4[^>]*>[^<]*</h4>~', $html) === 1);
$help_static = TemplateRenderer::getInstance()->render('@menumanager/help.html.twig', ['pro' => null, 'can_set_versions' => true]);
check('… without the state: the same badge, red, not clickable, with its label', preg_match('~id="mm-help-display-home">\s*<h4[^>]*>[^<]*<span class="mm-pro-badge mm-pro-off mm-pro-static" role="img" title="([^"]+)" aria-label="\1">~', $help_static) === 1
    && !str_contains($help_static, 'data-mm-pro='));

section('Quick search (Ctrl+K)');
$palette = MenuHook::paletteSettings('/glpi');
check('actions the user may do, with their address', in_array('/glpi' . Ticket::getFormURL(false), array_column($palette['actions'], 'url'), true) === Ticket::canCreate()
    && count($palette['actions']) === count(array_filter([Ticket::canCreate(), Problem::canCreate(), Change::canCreate(), Computer::canCreate(), Project::canCreate(), KnowbaseItem::canCreate()])));
check('… tickets by their number only with the right to see them', $palette['ticket_url'] === (Ticket::canView() ? '/glpi' . Ticket::getFormURL(false) . '?id=' : ''));
check('… given to the page (meta tag)', str_contains(page_header('assets', 'computer'), 'menumanager-palette'));
// The page header ran the menu hook: the sub-pages of the entries are noted for the next pages
$palette = MenuHook::paletteSettings('/glpi');
check('… sub-pages of the entries, by the address of the entry (with the path of GLPI)', $palette['subpages'] !== [] && array_filter(array_keys($palette['subpages']), static fn($page) => !str_starts_with((string) $page, '/glpi/')) === []
    && array_filter(array_merge(...array_values($palette['subpages'])), static fn($page) => !str_starts_with($page['url'], '/glpi/')) === [], json_encode(array_slice($palette['subpages'], 0, 2)));

// Called while the plugins are initialized: never builds GLPI's menu (plugins loaded later would
// fail, and GLPI would deactivate this plugin) – without a menu in the session no sub-pages
$session_menu = $_SESSION['glpimenu'] ?? null;
$session_subpages = $_SESSION[MenuHook::SUBPAGES_KEY] ?? null;
unset($_SESSION['glpimenu'], $_SESSION[MenuHook::SUBPAGES_KEY]);
$palette = MenuHook::paletteSettings('/glpi');
check('… first page of a session: none, and GLPI\'s menu not built', $palette['subpages'] === [] && !isset($_SESSION['glpimenu']));
$_SESSION['glpimenu'] = $session_menu;
$palette = MenuHook::paletteSettings('/glpi');
check('… GLPI\'s menu in the session: its sub-pages', $palette['subpages'] !== []);
$_SESSION[MenuHook::SUBPAGES_KEY] = $session_subpages;

section('Footer on the pages');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => []]], 'footer' => ['fixed' => true, 'align' => 'right', 'entries' => [
    ['custom' => true, 'id' => 'cfoot0101', 'label' => 'Imprint', 'url' => 'https://example.org/imprint'],
    ['custom' => true, 'id' => 'cfoot0102', 'kind' => 'separator'],
    ['kind' => 'section', 'key' => 'admin'],
]]]);
$footer_items = MenuHook::footerItems('/glpi');
check('footer of the layout that applies: fixed, alignment, link, separator, section', ($footer_items['fixed'] ?? false) === true && ($footer_items['align'] ?? '') === 'right'
    && array_column($footer_items['items'] ?? [], 'kind') === ['link', 'separator', 'section'], json_encode($footer_items));
// The header tags are made when the plugin is initialized (as on the next page)
plugin_init_menumanager();
$footer_page = page_header('assets', 'computer');
check('… given to the page (meta tag with its name for screen readers)', str_contains($footer_page, 'name="menumanager-footer"') && str_contains($footer_page, 'data-label='));
check('… its section stays in the menu, marked to be hidden there', str_contains(menu_html($footer_page), MenuRenderer::FOOTER_CLASS . ' ' . Footer::sectionClass('admin')));
check('… own link of the footer found by the redirect', (MenuHook::findOwnEntry('cfoot0101')['entry']['url'] ?? '') === 'https://example.org/imprint');
// Page option "Hide the footer" (?mm_view=nofooter): the footer is not given to that page
$_GET[MenuRenderer::VIEW_PARAM] = 'nofooter';
plugin_init_menumanager();
check('… not on a page opened with "Hide the footer"', !str_contains(page_header('assets', 'computer'), 'name="menumanager-footer"'));
unset($_GET[MenuRenderer::VIEW_PARAM]);
plugin_init_menumanager();
$footer_layout = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$footer_layout['footer']['hidden'] = true;
LayoutRepository::save('central', 0, $footer_layout);
check('… hidden: not on the pages, its links not found, the section in the menu again', MenuHook::footerItems('/glpi') === null && MenuHook::findOwnEntry('cfoot0101') === null
    && !str_contains(menu_html(page_header('assets', 'computer')), MenuRenderer::FOOTER_CLASS));
// Saved from the editor: an empty footer as the editor shows it is not stored
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'admin', 'entries' => []]], 'footer' => Footer::complete(null)])]));
check('… an empty footer from the editor is not stored', !isset(LayoutRepository::find('central', 0)['footer']));
LayoutRepository::delete('central', 0);

section('Header on the pages');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => []]], 'header' => ['align' => 'right', 'hide_glpi' => true, 'entries' => [
    ['custom' => true, 'id' => 'chead0101', 'label' => 'Intranet', 'url' => 'https://intranet.example.org/'],
    ['kind' => 'section', 'key' => 'admin'],
    ['kind' => 'usermenu'],
]]]);
$header_items = MenuHook::headerItems('/glpi');
check('header of the layout that applies: alignment, link, section, user menu, GLPI\'s top bar hidden', ($header_items['align'] ?? '') === 'right' && ($header_items['hide_glpi'] ?? false) === true
    && array_column($header_items['items'] ?? [], 'kind') === ['link', 'section', 'usermenu'], json_encode($header_items));
plugin_init_menumanager();
$header_page = page_header('assets', 'computer');
check('… given to the page (meta tag with its name for screen readers)', str_contains($header_page, 'name="menumanager-header"') && str_contains($header_page, 'data-label='));
// Page option "Hide the navigation": the own header is not built either (only GLPI's top bar was hidden before)
$_GET[MenuRenderer::VIEW_PARAM] = 'noheader';
plugin_init_menumanager();
check('… not on a page opened with "Hide the navigation"', !str_contains(page_header('assets', 'computer'), 'name="menumanager-header"'));
unset($_GET[MenuRenderer::VIEW_PARAM]);
plugin_init_menumanager();
check('… its section stays in the menu, marked to be hidden there', str_contains(menu_html($header_page), MenuRenderer::HEADER_CLASS . ' ' . Footer::sectionClass('admin')));
check('… own link of the header found by the redirect', (MenuHook::findOwnEntry('chead0101')['entry']['url'] ?? '') === 'https://intranet.example.org/');
$header_layout = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$header_layout['header']['hidden'] = true;
LayoutRepository::save('central', 0, $header_layout);
check('… hidden: not on the pages, its links not found, the section in the menu again', MenuHook::headerItems('/glpi') === null && MenuHook::findOwnEntry('chead0101') === null
    && !str_contains(menu_html(page_header('assets', 'computer')), MenuRenderer::HEADER_CLASS));
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'admin', 'entries' => []]], 'header' => Header::complete(null)])]));
check('… an empty header from the editor is not stored', !isset(LayoutRepository::find('central', 0)['header']));
LayoutRepository::delete('central', 0);

section('Deactivating another plugin');
$deactivate = static function (array $post): array {
    $response = (new SettingsController())->deactivatePlugin(Request::create('/plugins/menumanager/plugin', 'POST', $post));

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
};
[$status_mm] = $deactivate(['plugin' => 'menumanager']);
[$status_unknown] = $deactivate(['plugin' => 'no_such_plugin_' . run_id()]);
[$status_bad] = $deactivate(['plugin' => '../config']);
check('deactivating a plugin: never the Menu Manager, unknown or invalid keys refused', $status_mm === 400 && $status_unknown === 400 && $status_bad === 400 && Plugin::isPluginActive('menumanager'));
check(
    '… only with GLPI\'s right to change the configuration, in the editor data accordingly',
    SettingsController::canDeactivatePlugins() === (bool) Session::haveRight('config', UPDATE)
    && ($editor_data['plugin_url'] ?? '') === (SettingsController::canDeactivatePlugins() ? Asset::rootDoc() . '/plugins/menumanager/plugin' : ''),
    json_encode([SettingsController::canDeactivatePlugins(), Session::haveRight('config', UPDATE), $editor_data['plugin_url'] ?? null]),
);
try {
    (new SettingsController())->deactivatePlugin(Request::create('/plugins/menumanager/plugin', 'GET'));
    check('… only POST', false);
} catch (MethodNotAllowedHttpException) {
    check('… only POST', true);
}

section('Support request');
$support = SupportInfo::collect();
check('data of the server: versions, PHP, database, plugins, settings', ($support['GLPI'] ?? '') === GLPI_VERSION && ($support['Menu Manager'] ?? '') === PLUGIN_MENUMANAGER_VERSION
    && str_starts_with($support['PHP'] ?? '', PHP_VERSION) && ($support['Database'] ?? '') !== '' && str_contains($support['Plugins'] ?? '', 'menumanager ' . PLUGIN_MENUMANAGER_VERSION)
    && str_contains($support['Menu Manager settings'] ?? '', 'layouts '), json_encode($support));
check('… as text lines, without the password of the database', str_contains(SupportInfo::text($support), "GLPI: " . GLPI_VERSION) && !str_contains(SupportInfo::text($support), (string) ($GLOBALS['DB']->dbpassword ?? 'no-password-set')));
check('editor: the request with its receiver and the data, the name and e-mail of the user proposed', ($editor_data['support']['url'] ?? '') === SupportInfo::url()
    && str_contains($editor_data['support']['server'] ?? '', 'GLPI: ' . GLPI_VERSION) && array_key_exists('email', $editor_data['support'] ?? []) && ($editor_data['support']['name'] ?? '') !== '');
check('… button in the tab Info', str_contains($html, 'id="mm-support-open"'));

section('Plugins of entries, sub-pages in the editor');
check('editor: the entry of the Menu Manager comes from the plugin', ($editor_data['plugins']['entries']['config/menumanager'] ?? '') === 'menumanager'
    && ($editor_data['plugins']['names']['menumanager'] ?? '') !== '', json_encode($editor_data['plugins'] ?? null));
check('… entries of GLPI have none', !isset($editor_data['plugins']['entries']['assets/computer']));
check('… sub-pages of entries by their id, pages of GLPI only', is_array($editor_data['subpages'] ?? null) && $editor_data['subpages'] !== []
    && array_filter(array_merge(...array_values($editor_data['subpages'])), static fn($page) => !str_starts_with($page['url'], '/')) === []);
check('… field of the filter by plugin', str_contains($html, 'id="mm-plugin-filter"'));
$origins = PluginMenu::origins(['mmplugin' => ['title' => 'Own section', 'content' => [
    'a' => ['title' => 'A', 'page' => '/plugins/menumanager/a'],
    'b' => ['title' => 'B', 'page' => '/plugins/menumanager/b'],
]], 'tools' => ['title' => 'Tools', 'content' => ['c' => ['title' => 'C', 'page' => '/plugins/menumanager/c']]], 'mixed' => ['title' => 'Mixed', 'content' => [
    'd' => ['title' => 'D', 'page' => '/plugins/menumanager/d'],
    'e' => ['title' => 'E', 'page' => '/front/computer.php'],
]]]);
check('section with entries of one plugin only: of the plugin; GLPI\'s sections and mixed ones not', $origins['sectors'] === ['mmplugin' => 'menumanager']
    && count($origins['entries']) === 4 && array_keys($origins['names']) === ['menumanager'], json_encode($origins));

section('Start page after the login');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [['sector' => 'admin', 'key' => 'profile', 'home' => true]]]]]);
check('start page: the page of the entry of GLPI', MenuHook::homePage() === '/front/profile.php', (string) MenuHook::homePage());
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00006', 'custom' => true, 'label' => 'Start', 'entries' => [
    ['custom' => true, 'id' => 'chome0001', 'label' => 'Queue', 'url' => '/front/ticket.php?is_deleted=0', 'home' => true],
]]]]);
check('… of an own link: its address', MenuHook::homePage() === '/front/ticket.php?is_deleted=0', (string) MenuHook::homePage());
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00006', 'custom' => true, 'label' => 'Start', 'entries' => [
    ['custom' => true, 'id' => 'chome0001', 'label' => 'Queue', 'url' => '/front/ticket.php', 'home' => true, 'users' => ['nobody-' . run_id()]],
]]]]);
check('… none if the user may not see the entry', MenuHook::homePage() === null);

section('Description and mark of entries');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [
    ['sector' => 'admin', 'key' => 'profile', 'description' => 'Profiles of GLPI', 'tag' => 'New'],
    ['sector' => 'admin', 'key' => 'user', 'tag' => 'Old', 'tag_until' => '2020-01-01'],
    ['sector' => 'admin', 'key' => 'group', 'tag' => 'Soon gone', 'tag_until' => '2099-12-31'],
]]]]);
$extras = MenuHook::extras() ?? [];
check('extras of the menu: description and mark by the key of the entry', ($extras[MenuRenderer::extraKey('admin/profile')] ?? null) === ['d' => 'Profiles of GLPI', 't' => 'New'], json_encode($extras));
check('… a mark only until its last day', !isset($extras[MenuRenderer::extraKey('admin/user')]) && ($extras[MenuRenderer::extraKey('admin/group')]['t'] ?? '') === 'Soon gone');
check('… the entry carries the key in its icon classes', str_contains(menu_html(page_header('admin', 'profile')), MenuRenderer::extraKey('admin/profile')));
// (no plain link to the page of GLPI development any more: no offer of plugins made to order, see CHANGELOG)
check('settings: tab "Info" with the versions and the logo from the plugin', str_contains($html, 'id="mm-settings-tab-info"')
    && str_contains($html, '<dd id="mm-info-plugin">' . PLUGIN_MENUMANAGER_VERSION . ' <span') && str_contains($html, '<dd id="mm-info-glpi">' . GLPI_VERSION . '</dd>')
    && preg_match('~<img src="[^"]*/plugins/menumanager/img/developer-labs-(de|en)\.png\?v=~', $html) === 1
    && preg_match('~href="https://developer-labs\.com/(de/glpi-entwicklung|en/glpi-development)/"~', $html) === 0);
check('… the languages of the plugin (one per compiled translation) and the license linked', str_contains($html, '<dd id="mm-info-languages">')
    && str_contains($html, 'href="https://www.gnu.org/licenses/gpl-3.0.html"') && substr_count(Cast::string(preg_replace('~^.*<dd id="mm-info-languages">([^<]*)<.*$~s', '$1', $html)), ',') === count(glob(dirname(__DIR__, 2) . '/locales/*.mo') ?: []) - 1);
check('… the attribution "The original by Developer Labs LLC" (to be kept, see NOTICE) with its link', preg_match('~<span[^>]*id="mm-info-origin">\([^<]*<a href="https://developer-labs\.com/(de|en)/"[^>]*>Developer Labs LLC</a>\)~', $html) === 1
    // a free request for a translation: with the data of the user and without, both with GLPI's language, the referrer kept
    && preg_match('~id="mm-info-translate-user"~', $html) === 1 && str_contains($html, 'topic=translation&amp;plugin=menumanager')
    && !str_contains((string) preg_replace('~^.*(<a[^>]*id="mm-info-translate"[^>]*>).*$~s', '$1', $html), 'noreferrer')
    && is_file(dirname(__DIR__, 2) . '/NOTICE'));
check('… logos in the plugin: German and English', is_file(dirname(__DIR__, 2) . '/public/img/developer-labs-de.png') && is_file(dirname(__DIR__, 2) . '/public/img/developer-labs-en.png'));

section('Settings of the editor');
check('defaults: Enter only applies', Preferences::sanitize(null) === ['enter' => 'apply', 'panel' => 'off', 'panel_fold' => 'no', 'panel_width' => '1400', 'hiding_hint' => 'show', 'autohide_glpi' => 'off', 'autohide_panel' => 'off', 'autohide_header' => 'off', 'autohide_footer' => 'off', 'autohide_mode' => 'overlay', 'autohide_edge' => '4', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
check('unknown values and settings ignored (also "dialog_view" of a former version)', Preferences::sanitize(['enter' => 'nonsense', 'panel' => 'maybe', 'evil' => 'x', 'dialog_view' => 'simple']) === ['enter' => 'apply', 'panel' => 'off', 'panel_fold' => 'no', 'panel_width' => '1400', 'hiding_hint' => 'show', 'autohide_glpi' => 'off', 'autohide_panel' => 'off', 'autohide_header' => 'off', 'autohide_footer' => 'off', 'autohide_mode' => 'overlay', 'autohide_edge' => '4', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
$settings = new SettingsController();
// From the defaults (settings not sent keep their saved values; the state is restored at the end)
Preferences::save($user_id, []);
$response = $settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['enter' => 'apply_save']));
check('saved for the user, answer = saved settings', array_intersect_key(json_decode((string) $response->getContent(), true), ['enter' => 1]) === ['enter' => 'apply_save']
    && Preferences::get($user_id) === ['enter' => 'apply_save', 'panel' => 'off', 'panel_fold' => 'no', 'panel_width' => '1400', 'hiding_hint' => 'show', 'autohide_glpi' => 'off', 'autohide_panel' => 'off', 'autohide_header' => 'off', 'autohide_footer' => 'off', 'autohide_mode' => 'overlay', 'autohide_edge' => '4', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
check('… given to the editor, with the number of versions', (json_decode($m[1] ?? '', true)['settings'] ?? null) === ['enter' => 'apply_save', 'panel' => 'off', 'panel_fold' => 'no', 'panel_width' => '1400', 'hiding_hint' => 'show', 'autohide_glpi' => 'off', 'autohide_panel' => 'off', 'autohide_header' => 'off', 'autohide_footer' => 'off', 'autohide_mode' => 'overlay', 'autohide_edge' => '4', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on', 'max_versions' => LayoutRepository::maxVersions(), 'hide_pro_hints' => Pro::hintsHiddenSetting() ? 'on' : 'off']);
$settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['panel_fold' => 'yes', 'panel_narrow' => 'overlay']));
check('saving one setting keeps the others (the extra menu saves only whether it is folded)', Preferences::get($user_id) === ['enter' => 'apply_save', 'panel' => 'off', 'panel_fold' => 'yes', 'panel_width' => '1400', 'hiding_hint' => 'show', 'autohide_glpi' => 'off', 'autohide_panel' => 'off', 'autohide_header' => 'off', 'autohide_footer' => 'off', 'autohide_mode' => 'overlay', 'autohide_edge' => '4', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
$settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['panel_fold' => 'no', 'panel_narrow' => 'overlay']));
check('… other users keep the defaults', Preferences::get(999999999) === ['enter' => 'apply', 'panel' => 'off', 'panel_fold' => 'no', 'panel_width' => '1400', 'hiding_hint' => 'show', 'autohide_glpi' => 'off', 'autohide_panel' => 'off', 'autohide_header' => 'off', 'autohide_footer' => 'off', 'autohide_mode' => 'overlay', 'autohide_edge' => '4', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
// As the button "Do not show again" does it (only this setting sent)
$settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['hiding_hint' => 'hide']));
check('hint about hiding: gone for the user who hid it, not for others', !str_contains($editor_html('central'), 'id="mm-hiding-hint"') && Preferences::get(999999999)['hiding_hint'] === 'show', (string) json_encode(Preferences::get($user_id)));
// The dialog of the settings sends its fields only (not "hiding_hint"): the hint stays hidden
$settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['enter' => 'apply', 'panel' => 'off', 'autohide_glpi' => 'off', 'max_versions' => (string) LayoutRepository::maxVersions()]));
Preferences::forget();
check('… stays hidden after saving the settings and on the next pages', Preferences::get($user_id)['hiding_hint'] === 'hide' && !str_contains($editor_html('central'), 'id="mm-hiding-hint"'));
Preferences::save($user_id, ['hiding_hint' => 'show'] + Preferences::get($user_id));
check('… shown again after "show"', str_contains($editor_html('central'), 'id="mm-hiding-hint"'));
try {
    $settings->settings(Request::create('/plugins/menumanager/settings', 'GET'));
    check('only POST', false);
} catch (MethodNotAllowedHttpException) {
    check('only POST', true);
}
// Number of versions per layout: a setting of the plugin for all layouts (restored at the end)
$versions_before = Config::getConfigurationValue(LayoutRepository::CONFIG_CONTEXT, 'max_versions');
on_cleanup(static function () use ($versions_before): void {
    if ($versions_before === null) {
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['max_versions']);
    } else {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['max_versions' => $versions_before]);
    }
});
$response = $settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['enter' => 'apply_save', 'max_versions' => '3']));
check('number of versions set (right "Update"), in the answer', LayoutRepository::maxVersions() === 3 && (json_decode((string) $response->getContent(), true)['max_versions'] ?? 0) === 3);
LayoutRepository::delete('central', $profile_id);
for ($i = 1; $i <= 5; $i++) {
    LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'tools', 'label' => 'V' . $i . '-' . run_id()]]]);
}
check('… only that many unnamed versions kept', count(LayoutRepository::getVersions('central', $profile_id)) === 3, (string) count(LayoutRepository::getVersions('central', $profile_id)));
LayoutRepository::delete('central', $profile_id);
check('… limited to 1 … ' . LayoutRepository::MAX_VERSIONS_LIMIT, LayoutRepository::setMaxVersions(0) === 1 && LayoutRepository::setMaxVersions(999) === LayoutRepository::MAX_VERSIONS_LIMIT);
LayoutRepository::setMaxVersions(7);
$rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
$settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['max_versions' => '2']));
check('… not changed by users with only "Own menu"', LayoutRepository::maxVersions() === 7);
$_SESSION['glpiactiveprofile'][Rights::NAME] = 0;
try {
    $settings->settings(Request::create('/plugins/menumanager/settings', 'POST', ['enter' => 'apply']));
    check('without a right of the Menu Manager: denied', false);
} catch (AccessDeniedHttpException) {
    check('without a right of the Menu Manager: denied', true);
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;


section('Side panel');
LayoutRepository::delete('central', $profile_id);
LayoutRepository::delete('central', 0, $user_id);
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'tools', 'panel' => true],
    ['id' => 'cpanel001', 'custom' => true, 'label' => 'Panel-' . run_id(), 'panel' => true, 'entries' => [['custom' => true, 'id' => 'cpanlnk01', 'label' => 'Wiki', 'url' => '/front/ticket.php']]],
    ['id' => 'assets'],
]]);
check('layout: sections marked for the side panel (only stored when set)', (LayoutRepository::find('central', 0)['sectors'][0]['panel'] ?? false) === true
    && !array_key_exists('panel', LayoutRepository::find('central', 0)['sectors'][2] ?? ['panel' => 1]));
Preferences::save($user_id, ['panel' => 'off', 'panel_fold' => 'no', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
$init_assets = static function (): array {
    global $PLUGIN_HOOKS;

    unset($PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['menumanager'], $PLUGIN_HOOKS[Hooks::ADD_CSS]['menumanager'], $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager']);
    plugin_init_menumanager();

    return [implode(' ', (array) $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['menumanager']), implode(' ', (array) $PLUGIN_HOOKS[Hooks::ADD_CSS]['menumanager']), json_encode($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager'] ?? [])];
};
[$scripts, $styles] = $init_assets();
$menu = menu_html(page_header('assets', 'computer'));
check('panel off: no class, no panel script', !str_contains($menu, 'mm-panel') && !str_contains($scripts, 'panel.js') && !str_contains($styles, 'panel.css'));
Preferences::save($user_id, ['panel' => 'on']);
[$scripts, $styles, $tags] = $init_assets();
$menu = menu_html(page_header('assets', 'computer'));
check('panel on: the marked sections get the class (GLPI\'s and own ones), the others not', substr_count($menu, 'mm-panel') === 2, (string) substr_count($menu, 'mm-panel'));
check('… panel script before menumanager.js, its stylesheet, its texts', strpos($scripts, 'panel.js') !== false && strpos($scripts, 'panel.js') < strpos($scripts, 'menumanager.js')
    && str_contains($styles, 'panel.css') && str_contains($tags, 'menumanager-panel'));
check('… the sections stay in GLPI\'s menu (breadcrumbs and buttons)', str_contains($menu, 'Panel-' . run_id()) && str_contains($menu, '/front/ticket.php'));
// Setting "fold_sync": the extra menu takes the folded state of GLPI's menu (session "glpifold_menu")
$fold_menu = $_SESSION['glpifold_menu'] ?? null;
Preferences::save($user_id, ['panel' => 'on', 'panel_fold' => 'yes']);
$_SESSION['glpifold_menu'] = 0;
check('without fold_sync: the extra menu keeps its own folded state', MenuHook::panelFolded() && !MenuHook::foldSync()
    && json_decode((string) json_decode($init_assets()[2], true)[0]['properties']['content'], true)['sync'] === false);
Preferences::save($user_id, ['panel' => 'on', 'panel_fold' => 'yes', 'fold_sync' => 'yes']);
check('… with fold_sync: as GLPI\'s menu (unfolded), told to panel.js', !MenuHook::panelFolded() && MenuHook::foldSync()
    && json_decode((string) json_decode($init_assets()[2], true)[0]['properties']['content'], true)['sync'] === true);
$_SESSION['glpifold_menu'] = 1;
check('… GLPI\'s menu folded: the extra menu too (class on its sections)', MenuHook::panelFolded() && substr_count(menu_html(page_header('assets', 'computer')), 'mm-panel-folded') === 2);
MenuHook::restoreFoldMenu();
$appearance_before = Appearance::effective();
appearance_set(['panel_collapse' => 0] + $appearance_before);
// GLPI 12 loads the user's preferences into the session again (page header, saved configuration)
$_SESSION['glpifold_menu'] = 1;
check('… "Collapse menu" of the extra menu hidden: still in step with GLPI\'s menu (folded)', MenuHook::panelFolded() && MenuHook::foldSync());
appearance_set(['collapse' => 0, 'panel_collapse' => 1] + $appearance_before);
$_SESSION['glpifold_menu'] = 1;
check('… GLPI\'s button hidden: still in step', MenuHook::panelFolded() && MenuHook::foldSync());
appearance_set($appearance_before);
if ($fold_menu === null) {
    unset($_SESSION['glpifold_menu']);
} else {
    $_SESSION['glpifold_menu'] = $fold_menu;
}
// Saving a layout with a section newly marked for the extra menu switches it on for the user
Preferences::save($user_id, ['enter' => 'apply_save', 'panel' => 'off', 'panel_fold' => 'no', 'fold_sync' => 'no', 'recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on']);
$save_layout = static function (array $sectors): void {
    (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => $sectors])]));
};
$save_layout([['id' => 'tools', 'panel' => true], ['id' => 'assets']]);
check('saving the menu with the same marks: the extra menu stays off (switched off on purpose)', Preferences::get($user_id)['panel'] === 'off');
$save_layout([['id' => 'tools', 'panel' => true], ['id' => 'assets', 'panel' => true]]);
check('… a section newly marked: switched on for the user who saved', Preferences::get($user_id)['panel'] === 'on' && Preferences::get($user_id)['enter'] === 'apply_save');
Preferences::save($user_id, []);
$init_assets();
LayoutRepository::delete('central', 0);

section('The editor opens the menu that applies to me');
$opened = static function (): string {
    ob_start();
    $response = (new ConfigController())->config(Request::create('/plugins/menumanager/config', 'GET'));
    ob_end_clean();
    $html = (string) $response->getContent();

    // <option value="…" selected>label</option> in the scope select
    return preg_match('~<option value="([^"]+)" selected>([^<]*)</option>~', $html, $m) === 1 ? $m[1] . ' = ' . trim($m[2]) : '?';
};
LayoutRepository::save('central', 0, ['sectors' => []], $user_id);
$choice = $opened();
check('own menu: opened, marked "applies to you"', str_starts_with($choice, 'personal = ') && str_contains($choice, 'applies to you'), $choice);
LayoutRepository::delete('central', 0, $user_id);
LayoutRepository::save('central', $profile_id, ['sectors' => []]);
$choice = $opened();
check('… else the own layout of the profile', str_starts_with($choice, 'profile-' . $profile_id . ' = ') && str_contains($choice, 'applies to you'), $choice);
LayoutRepository::delete('central', $profile_id);
$choice = $opened();
check('… else the layout for all profiles', str_starts_with($choice, 'central = ') && str_contains($choice, 'applies to you'), $choice);

section('Preview "View as profile"');
$preview = static function (array $post): array {
    $response = (new ConfigController())->preview(Request::create('/plugins/menumanager/preview', 'POST', $post));

    return json_decode((string) $response->getContent(), true) ?? [];
};
$unsaved = json_encode(['sectors' => [
    ['id' => 'helpdesk', 'label' => 'Unsaved-' . run_id(), 'entries' => [['sector' => 'helpdesk', 'key' => 'ticket', 'target' => 'blank']]],
    ['id' => 'assets', 'hidden' => true],
    ['id' => 'cprev0001', 'custom' => true, 'label' => 'Group', 'entries' => [['custom' => true, 'id' => 'cprev0002', 'kind' => 'separator', 'label' => 'Head']]],
]]);
$result = $preview(['scope' => 'central', 'layout' => $unsaved, 'profiles_id' => $profile_id]);
// The preview of the own profile has the user's favorites and recently viewed objects at the top
// (checked below); here only the sections of the layout
$without_personal = static fn(array $sectors): array => array_values(array_filter($sectors, static fn(array $sector): bool => !in_array($sector['title'] ?? '', [__('Favorites', 'menumanager'), __('Recently viewed', 'menumanager')], true)));
$result['sectors'] = $without_personal($result['sectors'] ?? []);
$titles = array_column($result['sectors'], 'title');
check('menu of the chosen profile with the unsaved layout', ($result['profiles_id'] ?? 0) === $profile_id && ($titles[0] ?? '') === 'Unsaved-' . run_id(), implode(', ', $titles));
check('… hidden sections left out', !in_array(NativeMenu::forProfile($profile_id)['assets']['title'] ?? 'x', $titles, true));
check('… new tab and separators marked, own classes removed', ($result['sectors'][0]['entries'][0]['newtab'] ?? false) === true
    && !str_contains((string) json_encode([$result['sectors'] ?? [], $result['usermenu'] ?? []]), 'mm-'));
// The footer: below the menus, its sections not in them
$with_footer = $preview(['scope' => 'central', 'profiles_id' => $profile_id, 'layout' => json_encode(['sectors' => [['id' => 'helpdesk'], ['id' => 'tools']], 'footer' => ['fixed' => true, 'align' => 'right', 'entries' => [
    ['custom' => true, 'id' => 'cpvfoot01', 'label' => 'Imprint', 'url' => 'https://example.org', 'target' => 'blank'],
    ['custom' => true, 'id' => 'cpvfoot02', 'label' => 'Other profile', 'url' => '/front/x.php', 'profiles' => [999999]],
    ['kind' => 'section', 'key' => 'tools'],
]]])]);
$footer_flags = array_column($with_footer['sectors'] ?? [], 'footer', 'key');
check('preview: the footer with its links (limits of the profile applied) and sections, its look', ($with_footer['footer']['align'] ?? '') === 'right' && ($with_footer['footer']['fixed'] ?? false) === true
    && array_column($with_footer['footer']['items'] ?? [], 'title') === ['Imprint', $with_footer['footer']['items'][1]['title'] ?? 'x'] && ($with_footer['footer']['items'][1]['key'] ?? '') === 'tools'
    && ($with_footer['footer']['items'][0]['newtab'] ?? false) === true && isset($with_footer['footer_look']['height']), (string) json_encode($with_footer['footer'] ?? null));
check('… its section flagged (not shown in the menus of the preview)', ($footer_flags['tools'] ?? false) === true && ($footer_flags['helpdesk'] ?? true) === false, (string) json_encode($footer_flags));
check('… none without a footer', array_key_exists('footer', $result) && $result['footer'] === null);
$with_panel = $preview(['scope' => 'central', 'profiles_id' => $profile_id, 'layout' => json_encode(['sectors' => [['id' => 'helpdesk', 'panel' => true], ['id' => 'tools']]])]);
$panel_flags = array_column($with_panel['sectors'] ?? [], 'panel', 'title');
check('looks of both menus for the preview (logo, colours, image, font, buttons)', count(array_intersect(['bg', 'fg', 'logo', 'image', 'veil', 'font', 'find', 'collapse'], array_keys($with_panel['glpi'] ?? []))) === 8
    && count(array_intersect(['bg', 'logo', 'find', 'collapse', 'side'], array_keys($with_panel['panel'] ?? []))) === 5);
check('extra menu: its sections flagged, the others not, side opposite GLPI\'s menu', in_array(true, $panel_flags, true) && in_array(false, $panel_flags, true)
    && count(array_filter($panel_flags)) === 1 && ($with_panel['panel']['side'] ?? '') === (Appearance::effective()['side'] === 'right' ? 'left' : 'right'), (string) json_encode($panel_flags));
$with_empty = $preview(['scope' => 'central', 'profiles_id' => $profile_id, 'layout' => json_encode(['sectors' => [
    ['id' => 'assets'],
    ['id' => 'cempty001', 'custom' => true, 'label' => 'Empty-' . run_id()],
    ['id' => 'cempty002', 'custom' => true, 'label' => 'Hidden-' . run_id(), 'hidden' => true],
]])]);
$empty_titles = array_column($without_personal($with_empty['sectors'] ?? []), 'empty', 'title');
check('own section without entries (just added): at its place, marked empty; hidden ones not', ($empty_titles['Empty-' . run_id()] ?? null) === true
    && !array_key_exists('Hidden-' . run_id(), $empty_titles) && array_search('Empty-' . run_id(), array_keys($empty_titles), true) === 1, (string) json_encode($empty_titles));
$limited = $preview(['scope' => 'central', 'layout' => $unsaved, 'profiles_id' => 999999999]);
check('unknown profile: the first one of the interface', isset(NativeMenu::getProfiles('central')[$limited['profiles_id'] ?? 0]));
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
try {
    $preview(['scope' => 'central', 'layout' => $unsaved]);
    check('layouts of the profiles: preview only with "Read"', false);
} catch (AccessDeniedHttpException) {
    check('layouts of the profiles: preview only with "Read"', true);
}
check('own menu: preview with the user\'s profile', ($preview(['scope' => 'personal', 'layout' => $unsaved, 'profiles_id' => $profile_id])['profiles_id'] ?? 0) === MenuHook::getProfileId());
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;
// The whole menu for the own profile: with the user's favorites (personal, so not for others)
$preview_user = (int) Session::getLoginUserID();
$favorites_before = Favorites::load($preview_user, 'central');
Favorites::store($preview_user, 'central', Favorites::add([], '/front/computer.php', 'Preview-Fav-' . run_id()));
$own_titles = array_merge(...array_map(static fn(array $sector): array => array_column($sector['entries'] ?? [], 'title'), $preview(['scope' => 'central', 'layout' => $unsaved, 'profiles_id' => MenuHook::getProfileId()])['sectors'] ?? []));
check('preview of the own profile: with the user\'s favorites', in_array('Preview-Fav-' . run_id(), $own_titles, true));
$other_profile = (int) array_key_first(array_diff_key(NativeMenu::getProfiles('central'), [MenuHook::getProfileId() => true]));
if ($other_profile > 0) {
    $other_titles = array_merge([], ...array_map(static fn(array $sector): array => array_column($sector['entries'] ?? [], 'title'), $preview(['scope' => 'central', 'layout' => $unsaved, 'profiles_id' => $other_profile])['sectors'] ?? []));
    check('… not for another profile', !in_array('Preview-Fav-' . run_id(), $other_titles, true));
}
Favorites::store($preview_user, 'central', $favorites_before);
// The user menu in the preview: as in the editor (unsaved), else GLPI's own one
$um_preview_rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE | Rights::PERSONAL;
$um_preview = $preview(['scope' => 'central', 'profiles_id' => MenuHook::getProfileId(), 'layout' => json_encode(['sectors' => [], 'usermenu' => [
    ['key' => 'logout', 'label' => 'Preview-Sign-off'],
    ['key' => 'help', 'hidden' => true],
    ['custom' => true, 'kind' => 'separator', 'id' => 'cpvsep01', 'label' => 'Links'],
]])])['usermenu'] ?? [];
check('preview with the user menu (unsaved changes, hidden entries left out, headings)', ($um_preview[0]['title'] ?? '') === 'Preview-Sign-off'
    && ($um_preview[1] ?? []) === ['kind' => 'separator', 'title' => 'Links', 'icon' => '', 'newtab' => false, 'color' => '', 'description' => '']
    && !in_array(UserMenu::title('help'), array_column($um_preview, 'title'), true), (string) json_encode($um_preview));
check('… GLPI\'s own user menu without one', count($preview(['scope' => 'central', 'profiles_id' => MenuHook::getProfileId(), 'layout' => json_encode(['sectors' => []])])['usermenu'] ?? []) === count(UserMenu::KEYS) + 3);
$_SESSION['glpiactiveprofile'][Rights::NAME] = $um_preview_rights;

section('Page options');
LayoutRepository::delete('central', 0);
$_GET[MenuRenderer::VIEW_PARAM] = 'hidemenus,unknown';
check('"Hide the menus" read from the address', MenuHook::getViewOptions() === ['hidemenus'], implode(',', MenuHook::getViewOptions()));
// The stylesheet of the menus hiding at the edge, as if the user had ticked GLPI's menu and the
// extra menu (AutoHide::query() with forced menus; the user's own settings are all "off" here)
$hidemenus_tags = $init_assets()[2];
check('"hidemenus": stylesheet hiding GLPI\'s menu and the extra menu at the edge loaded', str_contains($hidemenus_tags, 'autohide.css?m=glpi%2Cpanel&mode=overlay&edge=4'), $hidemenus_tags);
check('… the user\'s settings unchanged', (Preferences::get((int) Session::getLoginUserID())['autohide_glpi'] ?? '') === 'off');
unset($_GET[MenuRenderer::VIEW_PARAM]);
check('… not without the option', !str_contains($init_assets()[2], 'autohide.css?m=glpi%2Cpanel'));
$_GET[MenuRenderer::VIEW_PARAM] = 'noheader,unknown,collapse';
check('options read from the address', MenuHook::getViewOptions() === ['collapse', 'noheader'], implode(',', MenuHook::getViewOptions()));
plugin_init_menumanager();
check('"noheader": stylesheet hiding the header loaded', str_contains(implode(' ', (array) $PLUGIN_HOOKS[Hooks::ADD_CSS]['menumanager']), 'css/noheader.css'));
$fold = $_SESSION['glpifold_menu'] ?? null;
$_SESSION['glpifold_menu'] = 0;
$html = page_header('assets', 'computer');
check('"collapse": menu rendered folded', preg_match('~<body class="[^"]*navbar-collapsed~', $html) === 1);
MenuHook::restoreFoldMenu();
check('… the user\'s own setting is restored', $_SESSION['glpifold_menu'] === 0);
unset($_GET[MenuRenderer::VIEW_PARAM]);
plugin_init_menumanager();
check('without options: no extra stylesheet', !str_contains(implode(' ', (array) $PLUGIN_HOOKS[Hooks::ADD_CSS]['menumanager']), 'css/noheader.css'));
$html = page_header('assets', 'computer');
check('without options: menu as set by the user', preg_match('~<body class="[^"]*navbar-collapsed~', $html) === 0);
// GLPI's button "Collapse menu" hidden (appearance): only the button, the menu keeps its state
$appearance_before = Appearance::effective();
appearance_set(['collapse' => 0] + $appearance_before);
$_SESSION['glpifold_menu'] = 1;
$html = page_header('assets', 'computer');
check('"Collapse menu" hidden: a folded menu stays folded', preg_match('~<body class="[^"]*navbar-collapsed~', $html) === 1);
MenuHook::restoreFoldMenu();
appearance_set($appearance_before);
$_SESSION['glpifold_menu'] = $fold;

section('Menu search of GLPI');
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'assets', 'label' => 'Inventory-' . run_id(), 'entries' => [
        ['sector' => 'assets', 'key' => 'computer', 'label' => 'PCs-' . run_id()],
        ['sector' => 'assets', 'key' => 'monitor', 'hidden' => true],
        ['custom' => true, 'id' => 'csrch0001', 'kind' => 'separator', 'label' => 'Heading-' . run_id()],
        ['custom' => true, 'id' => 'csrch0002', 'label' => 'Wiki-' . run_id(), 'url' => '/front/ticket.php'],
        ['custom' => true, 'id' => 'csrch0003', 'label' => 'Other-' . run_id(), 'url' => '/front/ticket.php', 'profiles' => [999999]],
    ]],
]]);
$session_menu = $_SESSION['glpimenu'] ?? null;
$_SERVER['REQUEST_URI'] = '/ajax/fuzzysearch.php';
MenuHook::prepareMenuSearch();
$found = array_column(Html::getMenuFuzzySearchList(), 'url', 'title');
$titles = implode(' | ', array_keys($found));
check('renamed entry found under its name and section', isset($found['Inventory-' . run_id() . ' > PCs-' . run_id()]), count($found) . ' entries');
check('hidden entry not found', !in_array(Html::getPrefixedUrl('/front/monitor.php'), $found, true));
check('own link found', isset($found['Inventory-' . run_id() . ' > Wiki-' . run_id()]));
check('separator not found', !str_contains($titles, 'Heading-' . run_id()));
check('link of another profile not found', !str_contains($titles, 'Other-' . run_id()));
MenuHook::restoreSessionMenu();
check('menu of the session given back to GLPI afterwards', !isset($_SESSION['glpimenu']));
$_SERVER['REQUEST_URI'] = '/front/central.php';
MenuHook::prepareMenuSearch();
check('other requests do not change the menu of the session', !isset($_SESSION['glpimenu']));
if ($session_menu !== null) {
    $_SESSION['glpimenu'] = $session_menu;
}

section('Versions, export, import, take over');
LayoutRepository::delete('central', 0);
$DB->delete(LayoutRepository::VERSIONS_TABLE, ['interface' => 'central', 'profiles_id' => 0]);
for ($i = 1; $i <= LayoutRepository::maxVersions() + 2; $i++) {
    LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => "V$i-" . run_id()]]]);
}
$versions = LayoutRepository::getVersions('central', 0);
check('every save stored as a version, at most ' . LayoutRepository::maxVersions(), count($versions) === LayoutRepository::maxVersions(), (string) count($versions));
check('… with user and date', reset($versions)['users_id'] === Session::getLoginUserID() && reset($versions)['date'] !== '');
$oldest = array_key_last($versions);
check('oldest kept version is number 3', (LayoutRepository::getVersion('central', 0, $oldest)['sectors'][0]['label'] ?? '') === 'V3-' . run_id());
check('version of another layout not returned', LayoutRepository::getVersion('central', 5, $oldest) === null);
$controller = new ConfigController();
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'restore', 'version' => $oldest]));
check('restore: the version is the layout again', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'V3-' . run_id());

$versions = LayoutRepository::getVersions('central', 0);
$named = array_key_last($versions);
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'rename_version', 'version' => $named, 'version_name' => ' Before <b>rework</b> ']));
check('version renamed (name cleaned)', (LayoutRepository::getVersions('central', 0)[$named]['name'] ?? '') === 'Before brework/b', LayoutRepository::getVersions('central', 0)[$named]['name'] ?? '');
for ($i = 1; $i <= LayoutRepository::maxVersions(); $i++) {
    LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => "W$i-" . run_id()]]]);
}
$versions = LayoutRepository::getVersions('central', 0);
check('named version kept when newer ones are saved', isset($versions[$named]));
check('… and the newest ' . LayoutRepository::maxVersions() . ' unnamed ones', count(array_filter($versions, static fn(array $v): bool => $v['name'] === '')) === LayoutRepository::maxVersions());
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'rename_version', 'version' => $named, 'version_name' => '']));
check('name removed again', (LayoutRepository::getVersions('central', 0)[$named]['name'] ?? 'x') === '' || !isset(LayoutRepository::getVersions('central', 0)[$named]));
$delete = array_key_first(LayoutRepository::getVersions('central', 0));
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'delete_version', 'version' => $delete]));
// "Compare": a saved version as JSON (with the rights of the editor)
$compare_id = (int) array_key_first(LayoutRepository::getVersions('central', 0));
$answer = json_decode((string) $controller->version(Request::create('/plugins/menumanager/version', 'GET', ['scope' => 'central', 'id' => $compare_id]))->getContent(), true);
check('version as JSON for "Compare"', is_array($answer['layout']['sectors'] ?? null) && count($answer['layout']['sectors']) >= count(LayoutRepository::getVersion('central', 0, $compare_id)['sectors'] ?? []));
// Right after saving, the newest version must not differ from what the editor shows: "Compare"
// (editor.js compareLayouts()) compares every section and entry, apart from the data only the
// editor has – the version is completed with GLPI's menu, user menu, header and footer like the editor
$compare_layout = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$compare_layout['usermenu'] = [['id' => 'usermenu/language', 'custom' => false, 'key' => 'language', 'hidden' => true, 'label' => '', 'labels' => [], 'icon' => '']];
LayoutRepository::save('central', 0, $compare_layout);
$newest = (int) array_key_first(LayoutRepository::getVersions('central', 0));
$compare_answer = json_decode((string) $controller->version(Request::create('/plugins/menumanager/version', 'GET', ['scope' => 'central', 'id' => $newest]))->getContent(), true);
ob_start();
$compare_page = $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $compare_page->getContent(), $m);
$compare_editor = json_decode($m[1] ?? '', true);
// (like editor.js indexLayout() and otherSettings())
$compare_nodes = static function (array $layout): array {
    $nodes = [];
    $lists = array_map(static fn(array $sector): array => $sector['entries'] ?? [], $layout['sectors'] ?? []);
    foreach ($layout['sectors'] ?? [] as $sector) {
        $nodes['s:' . $sector['id']] = $sector;
    }
    $lists[] = $layout['usermenu'] ?? [];
    $lists[] = $layout['header']['entries'] ?? [];
    $lists[] = $layout['footer']['entries'] ?? [];
    foreach ($lists as $entries) {
        foreach ($entries as $entry) {
            $nodes['e:' . $entry['id']] = $entry;
        }
    }
    foreach ($nodes as $id => $node) {
        unset($node['entries'], $node['title'], $node['nicon'], $node['npage'], $node['available'], $node['isnew'], $node['linkonly']);
        ksort($node);
        $nodes[$id] = $node;
    }

    return $nodes;
};
$before_nodes = $compare_nodes($compare_answer['layout'] ?? []);
$now_nodes = $compare_nodes(['sectors' => $compare_editor['layout']['sectors'] ?? [], 'usermenu' => $compare_editor['usermenu'] ?? [], 'header' => $compare_editor['header'] ?? null, 'footer' => $compare_editor['footer'] ?? null]);
$compare_diff = array_keys(array_filter($now_nodes, static fn(array $node, string $id): bool => ($before_nodes[$id] ?? null) != $node, ARRAY_FILTER_USE_BOTH));
check(
    '"Compare" right after saving: no section or entry differs (also not the user menu)',
    $compare_diff === [] && count($before_nodes) === count($now_nodes) && $now_nodes !== [],
    (string) json_encode(array_slice($compare_diff, 0, 12)),
);
check('… an unknown version: 404', $controller->version(Request::create('/plugins/menumanager/version', 'GET', ['scope' => 'central', 'id' => 999999999]))->getStatusCode() === 404);
check('version deleted', !isset(LayoutRepository::getVersions('central', 0)[$delete]) && LayoutRepository::getVersion('central', 0, $delete) === null);
$other = array_key_first(LayoutRepository::getVersions('central', 0));
check('version of another layout neither renamed nor deleted', !LayoutRepository::renameVersion('central', 5, $other, 'x') && !LayoutRepository::deleteVersion('helpdesk', 0, $other) && isset(LayoutRepository::getVersions('central', 0)[$other]));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'V3-' . run_id()]]]);

ob_start();
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=central&export=1', 'GET'));
ob_end_clean();
$export = json_decode((string) $response->getContent(), true);
check('export: JSON file for download', str_contains((string) $response->headers->get('Content-Disposition'), 'attachment; filename="menumanager-central-'));
check('… with the layout and its origin', ($export['plugin'] ?? '') === 'menumanager' && ($export['layout']['sectors'][0]['label'] ?? '') === 'V3-' . run_id());

$export['layout']['sectors'][0]['label'] = 'Imported-' . run_id();
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode($export)]));
check('import of an exported file', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Imported-' . run_id());
// A file with code in it (see UploadScan): refused as a whole, the layout stays
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$evil_export = $export;
$evil_export['layout']['sectors'][0]['label'] = '<?php phpinfo(); ?>';
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode($evil_export)]));
check('import of a file with PHP code refused, the layout stays', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Imported-' . run_id()
    && str_contains(json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []), 'malicious code'), json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []));
$import_message = implode(' ', array_merge([], ...array_values($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [])));
check('… the message links to the chapter of the help (opened on the editor, or the editor with it)', str_contains($import_message, 'data-mm-help="versions"')
    && str_contains($import_message, 'href="' . Asset::rootDoc() . '/plugins/menumanager/config?help=versions"'), $import_message);
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
// Profiles and saved searches named in the file: a file "from another installation" whose profile
// has a name unknown here and whose search does not exist here
$test_profile_name = (string) Profile::getFriendlyNameById($profile_id);
$limited = ['sectors' => [['id' => 'cxfer0001', 'custom' => true, 'label' => 'Xfer-' . run_id(), 'profiles' => [$profile_id], 'entries' => [
    ['custom' => true, 'id' => 'cxfer0002', 'label' => 'Search-link', 'url' => '/front/savedsearch.php?action=load&id=999999'],
]]]];
LayoutRepository::save('central', 0, $limited);
ob_start();
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=central&export=1', 'GET'));
ob_end_clean();
$export = json_decode((string) $response->getContent(), true);
check('export names the profiles it refers to', ($export['references']['profiles'][$profile_id] ?? '') === $test_profile_name, json_encode($export['references'] ?? null));
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode($export)]));
$imported = LayoutRepository::find('central', 0);
check('… same installation: imported unchanged', ($imported['sectors'][0]['profiles'] ?? []) === [$profile_id] && ($imported['sectors'][0]['hidden'] ?? true) === false);
$export['references']['profiles'][$profile_id] = 'No such profile ' . run_id();
$export['references']['searches'][999999] = ['name' => 'No such search', 'itemtype' => 'Ticket'];
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode($export)]));
$imported = LayoutRepository::find('central', 0);
check('… other installation, profile unknown: section hidden (not opened to everybody)', ($imported['sectors'][0]['hidden'] ?? false) === true && ($imported['sectors'][0]['profiles'] ?? null) === []);
check('… saved search unknown: link hidden', ($imported['sectors'][0]['entries'][0]['hidden'] ?? false) === true);
check('… reported to the user', str_contains(json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []), 'Xfer-' . run_id()), json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Imported-' . run_id()]]]);

$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => '{"something": "else"}']));
check('import of another file: nothing changed', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Imported-' . run_id());

ob_start();
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id . '&from=central', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
$editor = json_decode($m[1] ?? '', true);
check('take over: layout of "all profiles" shown for the profile', ($editor['layout']['sectors'][0]['label'] ?? '') === 'Imported-' . run_id());
check('… marked as not saved', ($editor['dirty'] ?? false) === true && LayoutRepository::find('central', $profile_id) === null);
check('… profile choice not offered in the layout of one profile', ($editor['profiles'] ?? null) === []);

section('Versions stored compressed, space in the settings');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Packed-' . run_id()]]]);
$newest = array_key_first(LayoutRepository::getVersions('central', 0));
$raw = Cast::string(Cast::array($DB->request(['SELECT' => ['layout'], 'FROM' => LayoutRepository::VERSIONS_TABLE, 'WHERE' => ['id' => $newest]])->current())['layout'] ?? '');
check('new version stored compressed', str_starts_with($raw, LayoutRepository::COMPRESSED_PREFIX));
check('… restored as saved', (LayoutRepository::getVersion('central', 0, (int) $newest)['sectors'][0]['label'] ?? '') === 'Packed-' . run_id());
$DB->update(LayoutRepository::VERSIONS_TABLE, ['layout' => LayoutRepository::uncompress($raw)], ['id' => $newest]);
check('a version stored before (plain JSON) still restored', (LayoutRepository::getVersion('central', 0, (int) $newest)['sectors'][0]['label'] ?? '') === 'Packed-' . run_id());
LayoutRepository::compressVersions();
$raw = Cast::string(Cast::array($DB->request(['SELECT' => ['layout'], 'FROM' => LayoutRepository::VERSIONS_TABLE, 'WHERE' => ['id' => $newest]])->current())['layout'] ?? '');
check('… compressed by the installation', str_starts_with($raw, LayoutRepository::COMPRESSED_PREFIX));
LayoutRepository::setMaxVersions(80);
check('more than 30 versions: 30', LayoutRepository::maxVersions() === 30);
LayoutRepository::setMaxVersions(LayoutRepository::MAX_VERSIONS);
$storage = LayoutRepository::storage(Backup::tables());
check('space: layouts, versions and their size counted', $storage['layouts'] >= 1 && $storage['versions'] >= 1 && $storage['versions_bytes'] > 0, (string) json_encode($storage));
$settings_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'))->getContent();
check('… shown in the settings (tab General), the values in bold', str_contains($settings_page, 'id="mm-storage"') && preg_match('~id="mm-storage">.*?<strong>\d+ [^<]+</strong>~s', $settings_page) === 1);
check('… with singular and plural after the number', (str_contains($settings_page, '1 layout ') || str_contains($settings_page, ' layouts ')) && !str_contains($settings_page, '1 layouts'));

section('Delete all versions at once');
$scope = 'profile-' . $profile_id;
LayoutRepository::delete('central', $profile_id);
LayoutRepository::deleteVersions('central', $profile_id);
LayoutRepository::setMaxVersions(10);
for ($i = 1; $i <= 4; $i++) {
    LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'tools', 'label' => 'All-' . $i . '-' . run_id()]]]);
}
$named = array_key_first(LayoutRepository::getVersions('central', $profile_id));
LayoutRepository::renameVersion('central', $profile_id, (int) $named, 'Keep-' . run_id());
// Fewer versions allowed now: the older unnamed ones stay in the table until the next save
LayoutRepository::setMaxVersions(1);
check('test versions: one named, three unnamed (only one of them listed)', count(LayoutRepository::getVersions('central', $profile_id)) === 2);
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'POST', ['operation' => 'delete_unnamed_versions']));
$left = LayoutRepository::getVersions('central', $profile_id);
check('"all unnamed versions": also those not listed, the named one kept', $response instanceof RedirectResponse && count($left) === 1 && reset($left)['name'] === 'Keep-' . run_id()
    && countElementsInTable(LayoutRepository::VERSIONS_TABLE, ['profiles_id' => $profile_id]) === 1);
LayoutRepository::save('central', $profile_id, ['sectors' => []]);
// A version of another layout (all profiles), which must stay
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Other-' . run_id()]]]);
$others = countElementsInTable(LayoutRepository::VERSIONS_TABLE, ['NOT' => ['profiles_id' => $profile_id]]);
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'POST', ['operation' => 'delete_versions']));
check('"all versions": also the named ones', countElementsInTable(LayoutRepository::VERSIONS_TABLE, ['profiles_id' => $profile_id]) === 0);
check('… the layout itself stays', LayoutRepository::find('central', $profile_id) !== null);
check('… versions of other layouts untouched', $others > 0 && countElementsInTable(LayoutRepository::VERSIONS_TABLE, ['NOT' => ['profiles_id' => $profile_id]]) === $others, (string) $others);
// At most LayoutRepository::MAX_NAMED_VERSIONS named versions per layout: one more is refused
// with a message; renaming a named one and removing a name still work
LayoutRepository::setMaxVersions(LayoutRepository::MAX_VERSIONS);
for ($i = 0; $i <= LayoutRepository::MAX_NAMED_VERSIONS; $i++) {
    LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'tools', 'label' => 'Named-' . $i . '-' . run_id()]]]);
    $newest = (int) array_key_first(LayoutRepository::getVersions('central', $profile_id));
    $named_ok = LayoutRepository::renameVersion('central', $profile_id, $newest, 'N' . $i);
}
check('named versions: at most ' . LayoutRepository::MAX_NAMED_VERSIONS . ', one more refused', !$named_ok && LayoutRepository::countNamedVersions('central', $profile_id) === LayoutRepository::MAX_NAMED_VERSIONS);
$some_named = (int) array_key_first(array_filter(LayoutRepository::getVersions('central', $profile_id), static fn(array $version): bool => $version['name'] !== ''));
check('… a named one can still be renamed, and its name removed', LayoutRepository::renameVersion('central', $profile_id, $some_named, 'Other')
    && LayoutRepository::renameVersion('central', $profile_id, $some_named, '') && LayoutRepository::countNamedVersions('central', $profile_id) === LayoutRepository::MAX_NAMED_VERSIONS - 1);
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'POST', ['operation' => 'delete_versions']));
// A layout larger than LayoutRepository::MAX_LAYOUT_BYTES: not stored, the one before stays
LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'tools', 'label' => 'Small-' . run_id()]]]);
$huge_entries = [];
for ($i = 0; $i < 300; $i++) {
    $huge_entries[] = ['id' => 'c' . sprintf('%07d', $i), 'custom' => true, 'label' => 'L' . $i, 'url' => '', 'text' => str_repeat('&', Layout::MAX_TEXT)];
}
$huge_sectors = [];
for ($i = 0; $i < 5; $i++) {
    $huge_sectors[] = ['id' => 'chuge' . $i, 'custom' => true, 'label' => 'S' . $i, 'entries' => array_map(static fn(array $entry): array => ['id' => $entry['id'] . $i] + $entry, $huge_entries)];
}
check('a layout larger than ' . intdiv(LayoutRepository::MAX_LAYOUT_BYTES, 1048576) . ' MB: not stored, the one before stays', !LayoutRepository::save('central', $profile_id, ['sectors' => $huge_sectors])
    && (LayoutRepository::find('central', $profile_id)['sectors'][0]['label'] ?? '') === 'Small-' . run_id());
// … and a request larger than ConfigController::MAX_LAYOUT_REQUEST_BYTES is refused before it is read
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'POST', ['operation' => 'save', 'layout' => str_repeat(' ', ConfigController::MAX_LAYOUT_REQUEST_BYTES + 1)]));
check('… a request larger than ' . intdiv(ConfigController::MAX_LAYOUT_REQUEST_BYTES, 1048576) . ' MB: refused with a message', str_contains((string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT']), (string) intdiv(ConfigController::MAX_LAYOUT_REQUEST_BYTES, 1048576)));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
LayoutRepository::delete('central', $profile_id);
LayoutRepository::deleteVersions('central', $profile_id);
$rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
try {
    (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'delete_versions']));
    check('… not with the right "Read" only', false);
} catch (AccessDeniedHttpException) {
    check('… not with the right "Read" only', true);
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;

section('Own links limited to profiles');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00003', 'custom' => true, 'label' => 'Links', 'entries' => [
    ['custom' => true, 'id' => 'cprof0001', 'label' => 'Mine', 'url' => 'https://mine.example.com', 'target' => 'embed', 'profiles' => [$profile_id]],
    ['custom' => true, 'id' => 'cprof0002', 'label' => 'Other', 'url' => 'https://other.example.com', 'profiles' => [999999]],
]]]]);
check('link for the own profile shown', MenuHook::findOwnEntry('cprof0001') !== null);
try {
    (new LinkController())->go('cprof0002');
    check('link of another profile not redirected', false);
} catch (NotFoundHttpException) {
    check('link of another profile not redirected', true);
}

section('Own links limited to groups, entities and a period');
$groups_before   = $_SESSION['glpigroups'] ?? null;
$entity_before   = $_SESSION['glpiactive_entity'] ?? null;
$_SESSION['glpigroups'] = [999001];
$_SESSION['glpiactive_entity'] = 0;
$audience = Audience::current();
check('audience of the user: groups and the active entity (root has none above it), today', $audience->groups === [999001] && $audience->entities === [0] && $audience->today === date('Y-m-d'));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00004', 'custom' => true, 'label' => 'Limited', 'entries' => [
    ['custom' => true, 'id' => 'cgrp00001', 'label' => 'My group', 'url' => 'https://group.example.com', 'groups' => [999001]],
    ['custom' => true, 'id' => 'cgrp00002', 'label' => 'Other group', 'url' => 'https://other.example.com', 'groups' => [999002]],
    ['custom' => true, 'id' => 'cent00001', 'label' => 'Root entity', 'url' => 'https://root.example.com', 'entities' => [0]],
    ['custom' => true, 'id' => 'cent00002', 'label' => 'Other entity', 'url' => 'https://ent.example.com', 'entities' => [999003]],
    ['custom' => true, 'id' => 'cdat00001', 'label' => 'Expired', 'url' => 'https://old.example.com', 'until' => '2000-01-01'],
    ['custom' => true, 'id' => 'cdat00002', 'label' => 'Current', 'url' => 'https://now.example.com', 'from' => '2000-01-01', 'until' => '2999-12-31'],
]]]]);
check('shown: own group, own entity, within the period', MenuHook::findOwnEntry('cgrp00001') !== null && MenuHook::findOwnEntry('cent00001') !== null && MenuHook::findOwnEntry('cdat00002') !== null);
check('… not: other group, other entity, expired', MenuHook::findOwnEntry('cgrp00002') === null && MenuHook::findOwnEntry('cent00002') === null && MenuHook::findOwnEntry('cdat00001') === null);
$menu = menu_html(page_header('assets', 'computer'));
check('… likewise in the rendered menu', str_contains($menu, 'My group') && !str_contains($menu, 'Other group') && !str_contains($menu, 'Expired') && str_contains($menu, 'Current'));
$limits_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'))->getContent();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', $limits_page, $m);
$editor_data = json_decode($m[1] ?? '', true) ?? [];
check('editor: groups and entities to choose (with their full names)', is_array($editor_data['groups'] ?? null) && is_array($editor_data['entities'] ?? null) && isset($editor_data['entities']['0']));
// Users (by login) and a right of GLPI
check('audience: the login of the user (lowercase) and its rights', $audience->login === mb_strtolower((string) $_SESSION['glpiname']) && $audience->has_right !== null
    && ($audience->has_right)('config', UPDATE) === (bool) Session::haveRight('config', UPDATE));
$login = mb_strtolower((string) $_SESSION['glpiname']);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'cown00005', 'custom' => true, 'label' => 'Users', 'entries' => [
    ['custom' => true, 'id' => 'cusr00001', 'label' => 'Only me', 'url' => 'https://me.example.com', 'users' => [$login]],
    ['custom' => true, 'id' => 'cusr00002', 'label' => 'Only others', 'url' => 'https://others.example.com', 'users' => ['nobody-' . run_id()]],
    ['custom' => true, 'id' => 'cusr00003', 'label' => 'Not me', 'url' => 'https://notme.example.com', 'not_users' => [$login]],
    ['custom' => true, 'id' => 'cusr00004', 'label' => 'With the right', 'url' => 'https://right.example.com', 'right' => 'config:' . READ],
    ['custom' => true, 'id' => 'cusr00005', 'label' => 'Unknown right', 'url' => 'https://noright.example.com', 'right' => 'no_such_right_' . substr(md5(run_id()), 0, 6) . ':' . READ],
]]]]);
check('users and rights: shown for the listed user and with the right', MenuHook::findOwnEntry('cusr00001') !== null && MenuHook::findOwnEntry('cusr00004') !== null);
check('… not for other users, not for an excluded user, not without the right', MenuHook::findOwnEntry('cusr00002') === null && MenuHook::findOwnEntry('cusr00003') === null
    && MenuHook::findOwnEntry('cusr00005') === null);
$limits_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'))->getContent();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', $limits_page, $m);
$editor_data = json_decode($m[1] ?? '', true) ?? [];
check('editor: rights of GLPI with their names, the levels, the search for users', in_array(['name' => 'change', 'label' => Change::getTypeName(Session::getPluralNumber())], $editor_data['rights'] ?? [], true)
    && count($editor_data['right_levels'] ?? []) === 5 && str_ends_with((string) ($editor_data['users_url'] ?? ''), '/plugins/menumanager/users'));
$found = json_decode((string) (new ConfigController())->users(Request::create('/plugins/menumanager/users', 'GET', ['q' => substr($login, 0, 3)]))->getContent(), true);
check('search for users: login and name, at least 2 characters', in_array($login, array_column($found ?? [], 'login'), true)
    && json_decode((string) (new ConfigController())->users(Request::create('/plugins/menumanager/users', 'GET', ['q' => 'g']))->getContent(), true) === []);
$_SESSION['glpigroups'] = $groups_before;
$_SESSION['glpiactive_entity'] = $entity_before;

section('Recently viewed');
$recent_item = new Computer();
$recent_id = (int) $recent_item->add(['name' => 'Recent-PC-' . run_id(), 'entities_id' => 0]);
on_cleanup(static function () use ($recent_id): void {
    (new Computer())->delete(['id' => $recent_id], true);
});
$recent_item->getFromDB($recent_id);
// The user's list as it was, back afterwards (the tests empty it at the end)
$recent_before = Recent::load($user_id);
on_cleanup(static function () use ($user_id, $recent_before): void {
    global $DB;
    $DB->update(Preferences::TABLE, ['recent' => json_encode($recent_before)], ['users_id' => $user_id]);
    Preferences::forget();
});
Preferences::save($user_id, ['recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on'] + Preferences::get($user_id));
check('column for the list exists', Recent::hasColumn(true));
Recent::track(['item' => $recent_item, 'options' => []]);
$recent_section = Recent::section($user_id, 'Recently viewed');
check('viewed object at the top of the section, with its form and icon', ($recent_section['entries'][0]['label'] ?? '') === 'Recent-PC-' . run_id()
    && ($recent_section['entries'][0]['url'] ?? '') === Computer::getFormURLWithID($recent_id, false) && ($recent_section['entries'][0]['icon'] ?? '') === Computer::getIcon(), (string) json_encode($recent_section['entries'][0] ?? null));
check('… in the menu that applies (below the favorites, if any)', in_array(Recent::SECTOR_ID, array_column(MenuHook::getEffectiveLayout()['sectors'] ?? [], 'id'), true));
check('… not counted in the statistics', in_array(Recent::SECTOR_ID, MenuRenderer::PERSONAL_SECTORS, true));
// Types without a main tab (e.g. articles of the knowledge base): tracked by a tab of their own class
$tab_item = new KnowbaseItem();
$tab_id = (int) $tab_item->add(['name' => 'Recent-KB-' . run_id(), 'answer' => 'Test', 'entities_id' => 0]);
on_cleanup(static function () use ($tab_id): void {
    (new KnowbaseItem())->delete(['id' => $tab_id], true);
});
$tab_item->getFromDB($tab_id);
Recent::trackTab(['item' => $tab_item, 'options' => ['itemtype' => Document_Item::class, 'tabnum' => 1]]);
check('tab of another class (e.g. "Documents"): not added', (Recent::load($user_id)[0]['itemtype'] ?? '') !== KnowbaseItem::class);
Recent::trackTab(['item' => $tab_item, 'options' => ['itemtype' => KnowbaseItem::class, 'tabnum' => 1]]);
check('tab of its own class (article of the knowledge base): at the top', (Recent::load($user_id)[0]['itemtype'] ?? '') === KnowbaseItem::class && (Recent::load($user_id)[0]['id'] ?? 0) === $tab_id);
Recent::track(['item' => $recent_item, 'options' => []]);
Recent::track(['item' => new Computer(), 'options' => []]);
Recent::track(['item' => new Config(), 'options' => []]);
check('new objects and the configuration of GLPI are not added', count(Recent::load($user_id)) >= 1 && Recent::load($user_id)[0]['id'] === $recent_id);
Preferences::save($user_id, ['recent' => 'off'] + Preferences::get($user_id));
check('switched off: no section, nothing added', Recent::section($user_id, 'R') === null);
Preferences::save($user_id, ['recent' => 'on', 'favorites_place' => 'glpi', 'recent_place' => 'favorites', 'frequent' => 'on'] + Preferences::get($user_id));
(new Computer())->delete(['id' => $recent_id], true);
check('deleted object: left out', !in_array($recent_id, array_column(Recent::section($user_id, 'R')['entries'] ?? [], 'id'), true)
    && !str_contains((string) json_encode(Recent::section($user_id, 'R')), 'Recent-PC-' . run_id()));
// "Clear the list" in the settings (also so the later tests see the menu without this section)
$settings_controller = new SettingsController();
$settings_controller->settings(Request::create('/plugins/menumanager/settings', 'POST', ['clear_recent' => '1']));
check('cleared in the settings: empty list, no section, still switched on', Recent::load($user_id) === [] && Recent::section($user_id, 'R') === null
    && Preferences::get($user_id)['recent'] === 'on');

section('Usage statistics');
// (without "Frequently visited", which marks the entries of the menu too; checked below)
Preferences::save($user_id, ['frequent' => 'off'] + Preferences::get($user_id));
Stats::reset();
Stats::setEnabled(true);
check('on by default, table exists, nothing counted yet', Stats::enabled() && Stats::since() === '');
$stats_layout = ['sectors' => [['id' => 'assets', 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => [
    ['id' => 'assets/computer', 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'collapse' => false, 'noheader' => false, 'sector' => 'assets', 'key' => 'computer'],
    ['id' => 'assets/monitor', 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'collapse' => false, 'noheader' => false, 'sector' => 'assets', 'key' => 'monitor'],
]]]];
$click_key = substr(MenuRenderer::clickKey('assets/computer'), strlen(MenuRenderer::CLICK_CLASS) + 1);
$stats = new StatsController();
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key]));
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key]));
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => 'not-a-key']));
check('clicks counted per entry, invalid keys ignored, period started', Stats::forLayout($stats_layout) === ['assets/computer' => 2, 'assets/monitor' => 0] && Stats::since() !== '');
check('rendered menu marks the entries', str_contains(menu_html(page_header('assets', 'computer')), MenuRenderer::CLICK_CLASS . '-'));
// Per profile: a click with another profile is counted for that one; the day of the last click
$profile_now = (int) $_SESSION['glpiactiveprofile']['id'];
$_SESSION['glpiactiveprofile']['id'] = 999999;
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key]));
$_SESSION['glpiactiveprofile']['id'] = $profile_now;
check('per profile: counted for the profile the user works with, all profiles together', Stats::forLayout($stats_layout, $profile_now) === ['assets/computer' => 2, 'assets/monitor' => 0]
    && Stats::forLayout($stats_layout, 999999) === ['assets/computer' => 1, 'assets/monitor' => 0] && Stats::forLayout($stats_layout) === ['assets/computer' => 3, 'assets/monitor' => 0]);
check('… with the day of the last click (never: empty)', Stats::ofLayout($stats_layout)['assets/computer']['last'] === date('Y-m-d') && Stats::ofLayout($stats_layout)['assets/monitor']['last'] === '');
$answer = json_decode((string) $stats->stats(Request::create('/plugins/menumanager/stats', 'POST', ['operation' => 'off']))->getContent(), true);
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key]));
check('switched off: not counted, the menu not marked', ($answer['enabled'] ?? true) === false && !Stats::enabled() && !str_contains(menu_html(page_header('assets', 'computer')), MenuRenderer::CLICK_CLASS . '-'));
$stats->stats(Request::create('/plugins/menumanager/stats', 'POST', ['operation' => 'on']));
$stats->stats(Request::create('/plugins/menumanager/stats', 'POST', ['operation' => 'reset']));
check('reset: all counts deleted, new period', Stats::forLayout($stats_layout) === ['assets/computer' => 0, 'assets/monitor' => 0] && Stats::since() === '');
$rights_stats = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
try {
    $stats->stats(Request::create('/plugins/menumanager/stats', 'POST', ['operation' => 'reset']));
    check('switching and resetting only with the right "Update"', false);
} catch (AccessDeniedHttpException) {
    check('switching and resetting only with the right "Update"', true);
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights_stats;

section('Frequently visited');
// The user's counts and setting as they were, back afterwards
$frequent_before = Frequent::load($user_id);
$frequent_prefs = Preferences::get($user_id);
on_cleanup(static function () use ($user_id, $frequent_before, $frequent_prefs): void {
    global $DB;
    $DB->update(Preferences::TABLE, ['frequent' => $frequent_before === [] ? null : json_encode((object) $frequent_before)], ['users_id' => $user_id]);
    Preferences::forget();
    Preferences::save($user_id, $frequent_prefs);
});
check('column exists (installation/update), on by default for users with the right "Own menu"', Frequent::hasColumn(true) && Preferences::sanitize(null)['frequent'] === 'on');
Stats::setEnabled(false);
Preferences::save($user_id, ['frequent' => 'on'] + Preferences::get($user_id));
Frequent::clear($user_id);
check('… switched on: the menu marked with click keys, also with the statistics off', Frequent::enabled($user_id)
    && str_contains(menu_html(page_header('assets', 'computer')), MenuRenderer::CLICK_CLASS . '-'));
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key]));
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key, 'p' => '1']));
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => 'deadbeef']));
$frequent_now = Frequent::load($user_id);
check('clicks counted for the user (also in the group itself), unknown keys ignored, not in the usage statistics', array_keys($frequent_now) === [$click_key]
    && $frequent_now[$click_key]['s'] === 2.0 && Stats::forLayout($stats_layout) === ['assets/computer' => 0, 'assets/monitor' => 0], (string) json_encode($frequent_now));
$frequent_menu = menu_html(page_header('assets', 'computer'));
check('… the page shown below the favorites: heading and a copy marked "mm-frequent"', str_contains($frequent_menu, Frequent::HEADING_CLASS)
    && str_contains($frequent_menu, Frequent::ITEM_CLASS) && str_contains($frequent_menu, 'Frequently visited'));
// A favorite of the same page: no longer in the group
$frequent_favorites = Favorites::load($user_id, 'central');
Favorites::store($user_id, 'central', Favorites::add($frequent_favorites, '/front/computer.php', 'PCs'));
check('… a page that is a favorite already is left out', !str_contains(menu_html(page_header('assets', 'computer')), Frequent::ITEM_CLASS));
Favorites::store($user_id, 'central', $frequent_favorites);
// Statistics on again: a click in the group counts for the user only
Stats::setEnabled(true);
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key, 'p' => '1']));
check('… a click in the group with the statistics on: not in the statistics', Stats::forLayout($stats_layout) === ['assets/computer' => 0, 'assets/monitor' => 0]
    && Frequent::load($user_id)[$click_key]['s'] === 3.0);
Preferences::save($user_id, ['frequent' => 'off'] + Preferences::get($user_id));
$stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $click_key, 'p' => '1']));
check('switched off: nothing counted, no group; the counts so far kept', !Frequent::enabled($user_id) && Frequent::load($user_id)[$click_key]['s'] === 3.0
    && !str_contains(menu_html(page_header('assets', 'computer')), Frequent::ITEM_CLASS));
Preferences::save($user_id, ['frequent' => 'on'] + Preferences::get($user_id));
$rights_frequent = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE;
check('without the right "Own menu": not counted, no group', !Frequent::enabled($user_id) && !str_contains(menu_html(page_header('assets', 'computer')), Frequent::ITEM_CLASS));
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights_frequent;
(new SettingsController())->settings(Request::create('/plugins/menumanager/settings', 'POST', ['clear_frequent' => '1']));
check('"Forget" in the settings: the counts deleted, still switched on', Frequent::load($user_id) === [] && Preferences::get($user_id)['frequent'] === 'on');
Stats::reset();
Preferences::save($user_id, ['frequent' => 'off'] + Preferences::get($user_id));

section('Own menus');
$user_id = (int) Session::getLoginUserID();
LayoutRepository::delete('central', 0, $user_id);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Shared-' . run_id()]]]);
check('without an own menu: the shared layout', (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Shared-' . run_id());
$controller->config(Request::create('/plugins/menumanager/config?scope=personal', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets', 'label' => 'Mine-' . run_id()]]])]));
check('own menu saved for the user only', (LayoutRepository::find('central', 0, $user_id)['sectors'][0]['label'] ?? '') === 'Mine-' . run_id()
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Shared-' . run_id());
check('own menu applies to the user', (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Mine-' . run_id());
// What the shared layout marks "required" is added to the own menu
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Shared-' . run_id()], ['id' => 'creq09001', 'custom' => true, 'label' => 'Required-' . run_id(), 'required' => true, 'entries' => [
    ['custom' => true, 'id' => 'creq09002', 'label' => 'Report', 'url' => '/front/ticket.form.php'],
]]]]);
check('own menu: a required section of the shared layout is added', in_array('Required-' . run_id(), array_column(MenuHook::getEffectiveLayout()['sectors'] ?? [], 'label'), true)
    && (LayoutRepository::find('central', 0, $user_id)['sectors'][0]['label'] ?? '') === 'Mine-' . run_id());
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Shared-' . run_id()]]]);
check('… with its own versions', count(LayoutRepository::getVersions('central', 0, $user_id)) === 1);
// Export of an own menu: no names of what the user may not see (another user's private saved
// search, groups and entities – the editor does not offer them in an own menu either)
$foreign_search = new SavedSearch();
$foreign_id = (int) $foreign_search->add([
    'name' => 'Foreign-' . run_id(), 'type' => SavedSearch::SEARCH, 'itemtype' => 'Ticket', 'users_id' => 999999,
    'is_private' => 1, 'entities_id' => 0, 'is_recursive' => 1, 'url' => '/front/ticket.php',
]);
on_cleanup(static function () use ($foreign_id): void {
    (new SavedSearch())->delete(['id' => $foreign_id], true);
});
$controller->config(Request::create('/plugins/menumanager/config?scope=personal', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [
    ['id' => 'assets', 'label' => 'Mine-' . run_id()],
    ['id' => 'cleak0001', 'custom' => true, 'label' => 'Leak', 'entities' => [0], 'entries' => [
        ['custom' => true, 'id' => 'cleak0002', 'label' => 'Foreign search', 'url' => '/front/savedsearch.php?action=load&id=' . $foreign_id],
    ]],
]])]));
ob_start();
$personal_export = json_decode((string) $controller->config(Request::create('/plugins/menumanager/config?scope=personal&export=1', 'GET'))->getContent(), true);
ob_end_clean();
check('export of the own menu: no name of another user\'s private search, no entities or groups', !isset($personal_export['references']['searches'][$foreign_id])
    && ($personal_export['references']['entities'] ?? []) === [] && ($personal_export['references']['groups'] ?? []) === [], json_encode($personal_export['references'] ?? null));
TargetCatalog::reset();
// (GLPI lets users who may change the configuration see private searches of others: as GLPI)
check('… a link to a deleted saved search is not shown, to a private one of another user as GLPI allows it', !TargetCatalog::canOpen('/front/savedsearch.php?action=load&id=999999999')
    && TargetCatalog::canOpen('/front/savedsearch.php?action=load&id=' . $foreign_id) === $foreign_search->canViewItem()
    && str_contains(menu_html(page_header('assets', 'computer')), 'Foreign search') === $foreign_search->canViewItem());
$controller->config(Request::create('/plugins/menumanager/config?scope=personal', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets', 'label' => 'Mine-' . run_id()]]])]));
// The editor opens a layout that does not apply to the user (own menu): the menu shows it, also on
// the other pages ("view", session), with a hint; "Back to my menu" or opening the layout that
// applies ends it
ob_start();
$shadow_page = (string) $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'))->getContent();
ob_end_clean();
check('editor of the shared layout: the menu shows it, hint with the way to the own menu', (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Shared-' . run_id()
    && str_contains($shadow_page, 'id="mm-shadow"') && str_contains($shadow_page, 'scope=personal') && str_contains($shadow_page, __('Edit my menu', 'menumanager')));
check('… kept for the other pages, with the hint for them', (MenuHook::getView()['scope'] ?? '') === 'central'
    && str_contains((string) (MenuHook::viewHint('')['edit_url'] ?? ''), 'scope=central') && (MenuHook::viewHint('')['end_url'] ?? '') === '/plugins/menumanager/endview'
    && !isset(MenuHook::viewHint('')['warning']) && str_contains($shadow_page, 'mm-view-warning')
    && str_contains((string) (MenuHook::viewHint('')['text'] ?? ''), "\u{1}Menu Manager\u{2}")
    && str_contains((string) (MenuHook::viewHint('')['text'] ?? ''), __('The menu for all profiles is active', 'menumanager'))
    && str_contains($shadow_page, htmlspecialchars(__('The menu for all profiles is active', 'menumanager') . '.')));
// Another profile: its layout, limits checked for it
LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'assets', 'label' => 'Chosen-' . run_id()]]], 0, false);
ob_start();
$controller->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'GET'));
ob_end_clean();
check('… editor of a profile: its layout, the hint names the profile', (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Chosen-' . run_id() && MenuHook::getLimitsProfileId() === $profile_id
    && str_contains((string) (MenuHook::viewHint('')['text'] ?? ''), sprintf(__('The menu of the profile "%s" is active', 'menumanager'), Dropdown::getDropdownName(Profile::getTable(), $profile_id))));
// Switched to that profile (simulated: its layout now applies to the user, the own menu taken
// away): the view ends by itself, no hint
$rights_switch = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE;
LayoutRepository::reset();
check('… ends by itself when its layout applies anyway (e.g. after switching to that profile)', MenuHook::getView() === null && MenuHook::viewHint('') === null
    && !isset($_SESSION[MenuHook::VIEW_KEY]));
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights_switch;
LayoutRepository::reset();
ob_start();
$controller->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'GET'));
ob_end_clean();
LayoutRepository::delete('central', $profile_id);
(new SettingsController())->view(Request::create('/plugins/menumanager/endview', 'POST'));
check('… "Back to my menu": the own menu again, no hint', MenuHook::getView() === null && MenuHook::viewHint('') === null
    && (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Mine-' . run_id());
ob_start();
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
$own_page = (string) $controller->config(Request::create('/plugins/menumanager/config?scope=personal', 'GET'))->getContent();
ob_end_clean();
check('… opening the own menu in the editor ends it too, no hint', MenuHook::getView() === null && !str_contains($own_page, 'id="mm-shadow"')
    && (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Mine-' . run_id());
$rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE;
LayoutRepository::reset();
check('without the right "own menu": the shared layout again', (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Shared-' . run_id());

// Only the right "own menu": the editor shows the own menu, whatever scope is asked for
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
ob_start();
$response = $controller->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
$editor = json_decode($m[1] ?? '', true);
check('only "own menu": editor of the own menu', ($editor['layout']['sectors'][0]['label'] ?? '') === 'Mine-' . run_id() && ($editor['readonly'] ?? true) === false);
check('… no choice of the layouts of the profiles', !str_contains((string) $response->getContent(), 'value="central"'));
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets', 'label' => 'Mine2-' . run_id()]]])]));
check('… saving changes the own menu, not the shared layout', (LayoutRepository::find('central', 0, $user_id)['sectors'][0]['label'] ?? '') === 'Mine2-' . run_id()
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Shared-' . run_id());
check('… no editor entry in "Setup" (only "My settings > My menu")', !isset(MenuHook::addOwnEntry(['config' => ['content' => []]])['config']['content']['menumanager'])
    && (new Rights())->getTabNameForItem(new Preference()) !== '');
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;
$controller->config(Request::create('/plugins/menumanager/config?scope=personal', 'POST', ['operation' => 'reset']));
check('own menu deleted: the shared layout again', LayoutRepository::find('central', 0, $user_id) === null && (MenuHook::getEffectiveLayout()['sectors'][0]['label'] ?? '') === 'Shared-' . run_id());

$profile = new Profile();
$profile->getFromDB($profile_id);
ob_start();
Rights::displayTabContentForItem($profile);
$tab = (string) ob_get_clean();
check('tab "Menu Manager" in the profile with the three rights', str_contains($tab, Rights::NAME) && str_contains($tab, 'name="update"'), strlen($tab) . ' bytes');
check('… form posted to GLPI\'s profile form with the profile id', str_contains($tab, 'action="' . Profile::getFormURL() . '"') && str_contains($tab, 'name="id" value="' . $profile_id . '"'));
check('… CSRF token only for GLPI 11', str_contains($tab, '_glpi_csrf_token') === version_compare(GLPI_VERSION, '12.0.0-dev', '<'));
check('… the three rights in the matrix ("Read", "Update", "Own menu"; no "Change design" or "Change user menu" any more)', substr_count($tab, '_' . Rights::NAME . '[') >= 3 && str_contains($tab, __('Own menu', 'menumanager'))
    && !str_contains($tab, 'Change design') && !str_contains($tab, 'Change user menu'), (string) substr_count($tab, '_' . Rights::NAME . '['));
// Update from a version with "Change design" (512) and "Change user menu" (1024): the two bits go
$old_rights = (int) ($DB->request(['SELECT' => ['rights'], 'FROM' => ProfileRight::getTable(), 'WHERE' => ['profiles_id' => $profile_id, 'name' => Rights::NAME]])->current()['rights'] ?? 0);
$DB->update(ProfileRight::getTable(), ['rights' => READ | Rights::PERSONAL | 512 | 1024], ['profiles_id' => $profile_id, 'name' => Rights::NAME]);
Rights::install();
check('update: the rights "Change design" and "Change user menu" of earlier versions removed, the others kept', (int) ($DB->request(['SELECT' => ['rights'], 'FROM' => ProfileRight::getTable(), 'WHERE' => ['profiles_id' => $profile_id, 'name' => Rights::NAME]])->current()['rights'] ?? 0) === (READ | Rights::PERSONAL));
$DB->update(ProfileRight::getTable(), ['rights' => $old_rights], ['profiles_id' => $profile_id, 'name' => Rights::NAME]);
// Saving the matrix as GLPI's profile form does (check box "<right>_<column>" => 1), also for a
// profile of the simplified interface (GLPI keeps only the rights listed for it there)
$helpdesk = new Profile();
$helpdesk_id = (int) $helpdesk->add(['name' => run_id() . '-helpdesk', 'interface' => 'helpdesk']);
on_cleanup(static function () use ($helpdesk_id): void {
    $profile = new Profile();
    if ($profile->getFromDB($helpdesk_id)) {
        $profile->delete(['id' => $helpdesk_id], true);
    }
});
$helpdesk->update(['id' => $helpdesk_id, '_' . Rights::NAME => [Rights::PERSONAL . '_0' => 1, READ . '_0' => 0]]);
$stored = $DB->request(['SELECT' => ['rights'], 'FROM' => ProfileRight::getTable(), 'WHERE' => ['profiles_id' => $helpdesk_id, 'name' => Rights::NAME]])->current();
check('right "Own menu" saved by the profile form (simplified interface)', (int) ($stored['rights'] ?? -1) === Rights::PERSONAL, var_export($stored, true));
$helpdesk->delete(['id' => $helpdesk_id], true);

ob_start();
Rights::displayTabContentForItem(new Preference());
$tab = (string) ob_get_clean();
check('tab "My menu" links to the editor of the own menu', str_contains($tab, '/plugins/menumanager/config?scope=personal') && str_contains($tab, 'Arrange my menu'));

$test_user = new User();
$test_user_id = (int) $test_user->add(['name' => run_id() . '-user', '_profiles_id' => 0]);
on_cleanup(static function () use ($test_user_id): void {
    $user = new User();
    if ($user->getFromDB($test_user_id)) {
        $user->delete(['id' => $test_user_id], true);
    }
});
LayoutRepository::save('central', 0, ['sectors' => []], $test_user_id);
Preferences::save($test_user_id, ['enter' => 'apply_save']);
check('own menu and settings of a test user stored', LayoutRepository::find('central', 0, $test_user_id) !== null && Preferences::get($test_user_id)['enter'] === 'apply_save');
$test_user->delete(['id' => $test_user_id], true);
LayoutRepository::reset();
check('own menu and settings removed together with the user', LayoutRepository::find('central', 0, $test_user_id) === null && LayoutRepository::getVersions('central', 0, $test_user_id) === []
    && Preferences::get($test_user_id)['enter'] === 'apply');

section('Targets of GLPI: forms, new tickets, articles, documents');
// Test objects (removed at the end): an active and an inactive form, an article, a document with
// a file and an ITIL category
$form_active = new Form();
$form_active_id = (int) $form_active->add(['name' => 'Form-' . run_id(), 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1]);
$form_inactive = new Form();
$form_inactive_id = (int) $form_inactive->add(['name' => 'Inactive-' . run_id(), 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 0]);
$article = new KnowbaseItem();
$article_id = (int) $article->add(['name' => 'Article-' . run_id(), 'answer' => 'Text', 'is_faq' => 1, 'entities_id' => 0, 'is_recursive' => 1]);
$DB->insert('glpi_documents', ['name' => 'Manual-' . run_id(), 'filename' => 'manual.pdf', 'filepath' => 'PDF/xx/manual-' . run_id() . '.pdf', 'mime' => 'application/pdf', 'entities_id' => 0, 'is_recursive' => 1, 'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
$document_id = (int) $DB->insertId();
$category = new ITILCategory();
$category_id = (int) $category->add(['name' => 'Category-' . run_id(), 'entities_id' => 0, 'is_recursive' => 1, 'is_request' => 1, 'is_incident' => 0]);
on_cleanup(static function () use ($form_active_id, $form_inactive_id, $article_id, $document_id, $category_id): void {
    global $DB;

    foreach ([$form_active_id, $form_inactive_id] as $id) {
        (new Form())->delete(['id' => $id], true);
    }
    (new KnowbaseItem())->delete(['id' => $article_id], true);
    $DB->delete('glpi_documents', ['id' => $document_id]);
    (new ITILCategory())->delete(['id' => $category_id], true);
    echo "  test form, article, document and category removed\n";
});
check('test objects created', $form_active_id > 0 && $form_inactive_id > 0 && $article_id > 0 && $document_id > 0 && $category_id > 0);
$choices = TargetCatalog::choices('central');
$urls_of = static fn(array $list): array => array_column($list, 'name', 'url');
check('choices of the editor: forms (inactive ones marked)', ($urls_of($choices['form'])['/Form/Render/' . $form_active_id] ?? '') === 'Form-' . run_id()
    && str_contains($urls_of($choices['form'])['/Form/Render/' . $form_inactive_id] ?? '', '(inactive)'));
check('… articles, documents (with the file name)', isset($urls_of($choices['kb'])['/front/knowbaseitem.form.php?id=' . $article_id])
    && ($urls_of($choices['document'])['/front/document.send.php?docid=' . $document_id] ?? '') === 'Manual-' . run_id() . ' (manual.pdf)');
check('… new ticket: types and categories with the types they allow', count($choices['ticket']['types']) === 2
    && in_array(['id' => $category_id, 'name' => 'Category-' . run_id(), 'request' => true, 'incident' => false], $choices['ticket']['categories'], true));
$helpdesk_choices = TargetCatalog::choices('helpdesk');
check('simplified interface: articles open in the FAQ, no new ticket form', isset($urls_of($helpdesk_choices['kb'])['/front/helpdesk.faq.php?id=' . $article_id]) && $helpdesk_choices['ticket']['types'] === []);
ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'));
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', (string) $response->getContent(), $m);
check('… given to the editor', isset(json_decode($m[1] ?? '', true)['targets']['form']) && str_contains((string) $response->getContent(), 'id="mm-f-kind"'));

TargetCatalog::reset();
check('may open: active form, article, document, new ticket', TargetCatalog::canOpen('/Form/Render/' . $form_active_id) && TargetCatalog::canOpen('/front/knowbaseitem.form.php?id=' . $article_id)
    && TargetCatalog::canOpen('/front/document.send.php?docid=' . $document_id) && TargetCatalog::canOpen('/front/ticket.form.php?type=2&itilcategories_id=' . $category_id));
check('… not: inactive or unknown form, unknown article and document', !TargetCatalog::canOpen('/Form/Render/' . $form_inactive_id) && !TargetCatalog::canOpen('/Form/Render/999999999')
    && !TargetCatalog::canOpen('/front/helpdesk.faq.php?id=999999999') && !TargetCatalog::canOpen('/front/document.send.php?docid=999999999'));
check('… other addresses are not checked', TargetCatalog::canOpen('/front/computer.php') && TargetCatalog::canOpen('https://example.com'));
$ticket_right = $_SESSION['glpiactiveprofile']['ticket'];
$_SESSION['glpiactiveprofile']['ticket'] = READ;
TargetCatalog::reset();
check('… new ticket not without the right to create tickets', !TargetCatalog::canOpen('/front/ticket.form.php'));
$_SESSION['glpiactiveprofile']['ticket'] = $ticket_right;
TargetCatalog::reset();

LayoutRepository::delete('central', $profile_id);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'ctarget01', 'custom' => true, 'label' => 'Targets-' . run_id(), 'entries' => [
    ['custom' => true, 'id' => 'ctform001', 'label' => 'Form', 'url' => '/Form/Render/' . $form_active_id],
    ['custom' => true, 'id' => 'ctform002', 'label' => 'Inactive', 'url' => '/Form/Render/' . $form_inactive_id],
    ['custom' => true, 'id' => 'ctticket1', 'label' => 'Ticket', 'url' => '/front/ticket.form.php?type=2&itilcategories_id=' . $category_id],
    ['custom' => true, 'id' => 'ctmail001', 'label' => 'Mail', 'url' => 'mailto:it@example.com?subject=Help%20for%20{login}'],
    ['custom' => true, 'id' => 'ctphone01', 'label' => 'Phone', 'url' => 'tel:+41 44 123 45 67'],
]]]]);
$menu = menu_html(page_header('assets', 'computer'));
check('menu: links to the form and a new ticket, not to the inactive form', str_contains($menu, '/Form/Render/' . $form_active_id) && !str_contains($menu, '/Form/Render/' . $form_inactive_id)
    && str_contains($menu, '/front/ticket.form.php?type=2&amp;itilcategories_id=' . $category_id));
check('… e-mail and phone links through the redirect', str_contains($menu, '/plugins/menumanager/go/ctmail001') && str_contains($menu, '/plugins/menumanager/go/ctphone01'));
$response = (new LinkController())->go('ctmail001');
check('e-mail link: redirected, the login put into the subject', $response instanceof RedirectResponse && $response->getTargetUrl() === 'mailto:it@example.com?subject=Help%20for%20' . rawurlencode((string) $_SESSION['glpiname']), $response->getTargetUrl());
$response = (new LinkController())->go('ctphone01');
check('phone link: redirected (spaces removed)', $response instanceof RedirectResponse && $response->getTargetUrl() === 'tel:+41441234567');

ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&export=1', 'GET'));
ob_end_clean();
$export = json_decode((string) $response->getContent(), true);
check('export names the form and the category', ($export['references']['targets']['form'][$form_active_id] ?? '') === 'Form-' . run_id()
    && ($export['references']['targets']['category'][$category_id] ?? '') === 'Category-' . run_id(), json_encode($export['references']['targets'] ?? null));
// As from another installation: the form had another id there, the category is unknown here
$export['layout']['sectors'][0]['entries'][0]['url'] = '/Form/Render/888888';
$export['references']['targets']['form'] = [888888 => 'Form-' . run_id()];
$export['references']['targets']['category'] = [$category_id => 'Unknown category ' . run_id()];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode($export)]));
$imported = LayoutRepository::find('central', 0)['sectors'][0]['entries'] ?? [];
check('import: form found by its name, category not found (new ticket without it)', ($imported[0]['url'] ?? '') === '/Form/Render/' . $form_active_id
    && ($imported[2]['url'] ?? '') === '/front/ticket.form.php?type=2' && !($imported[2]['hidden'] ?? true), json_encode(array_column($imported, 'url')));
LayoutRepository::delete('central', 0);

section('Appearance of the menu');
/**
 * Test image in the scratch directory: $background = null (transparent), "#rrggbb" or "jpeg".
 * In the middle a dark square, as the logo itself.
 */
$image_file = static function (?string $background, int $width = 120, int $height = 40): string {
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    if ($background === null) {
        $fill = imagecolorallocatealpha($image, 0, 0, 0, 127);
    } else {
        $rgb  = sscanf($background === 'jpeg' ? '#ffffff' : $background, '#%02x%02x%02x');
        $fill = imagecolorallocate($image, (int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
    }
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) $fill);
    imagefilledrectangle($image, intdiv($width, 3), intdiv($height, 3), intdiv($width * 2, 3), intdiv($height * 2, 3), (int) imagecolorallocate($image, 20, 20, 20));
    $file = tempnam(sys_get_temp_dir(), 'mmlogo');
    $background === 'jpeg' ? imagejpeg($image, $file) : imagepng($image, $file);
    on_cleanup(static function () use ($file): void {
        @unlink($file);
    });

    return $file;
};
$appearance = new AppearanceController();
// An image put into the image store as the editor does it ($client: the name of the file the
// browser sends): [status, answer]
$upload = static function (string $kind, string $file, string $color = '', string $client = 'upload') use ($appearance): array {
    $response = $appearance->upload(Request::create('/plugins/menumanager/appearance/upload', 'POST', ['kind' => $kind, 'color' => $color], [], ['file' => new UploadedFile($file, $client, null, null, true)]));

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
};
// The stylesheet is added to the page head by the initialisation of the plugin (setup.php)
$init_plugin = static function (): void {
    global $PLUGIN_HOOKS;

    unset($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager']);
    plugin_init_menumanager();
};
$appearance_rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE | Rights::PERSONAL;
$appearance_profile = MenuHook::getProfileId();
$appearance_user = (int) Session::getLoginUserID();
foreach ([[0, 0], [$appearance_profile, 0], [0, $appearance_user]] as [$layout_profile, $layout_user]) {
    LayoutRepository::delete('central', $layout_profile, $layout_user);
}
Appearance::reset();
$init_plugin();
$no_files = ['logo_file' => '', 'panel_logo_file' => '', 'bg_image_file' => '', 'panel_bg_image_file' => '', 'user_bg_image_file' => '', 'footer_bg_image_file' => '', 'header_bg_image_file' => ''];
$glpi_look = ['inherit' => [], 'logo' => 'default', 'bg' => '', 'font' => 0, 'side' => 'left', 'panel_logo' => 'glpi', 'panel_bg' => '', 'panel_font' => 0, 'find' => true, 'panel_find' => true, 'collapse' => true, 'panel_collapse' => true, 'bg_image' => false, 'bg_veil' => 50, 'panel_bg_image' => 'glpi', 'panel_bg_veil' => 50, 'flyout' => 'menu', 'flyout_color' => '', 'panel_flyout' => 'menu', 'panel_flyout_color' => '', 'user_bg' => '', 'user_bg_image' => 'none', 'user_bg_veil' => 50, 'user_font' => 0, 'footer_bg' => '', 'footer_bg_image' => 'none', 'footer_bg_veil' => 50, 'footer_font' => 0, 'footer_height' => 40, 'header_bg' => '', 'header_bg_image' => 'none', 'header_bg_veil' => 50, 'header_font' => 0, 'header_height' => 48, 'scroll' => '', 'panel_scroll' => '', 'user_scroll' => '', 'footer_scroll' => '', 'header_scroll' => '', 'css' => []] + $no_files;
check('without layouts: GLPI\'s logo, colour and font size, nothing customized', Appearance::effective() === $glpi_look && Appearance::defaults() === $glpi_look && !Appearance::isCustomized(Appearance::effective()));
check('values cleaned (unknown mode, colour, font size, file name)', Appearance::sanitize(['logo' => 'evil', 'bg' => 'red;}', 'font' => 99, 'panel_logo' => 'evil', 'panel_font' => 7, 'logo_file' => '../../config/config_db.php']) === $glpi_look
    && Appearance::sanitize(['logo' => 'hidden', 'bg' => ' #A1B2C3 ', 'font' => '15'])['bg'] === '#a1b2c3');
check('text colour: dark on light, light on dark backgrounds', Appearance::textColor('#ffffff') === '#1f2937' && Appearance::textColor('#1e293b') === '#f4f6fa' && Appearance::textColor('#45a113') === '#1f2937');
check('width of the extra menu: only the rule of the column changes', str_contains(Appearance::withPanelWidth((string) file_get_contents(dirname(__DIR__, 2) . '/public/css/panel.css'), 1200), '@media (min-width: 1200px)')
    && !str_contains(Appearance::withPanelWidth((string) file_get_contents(dirname(__DIR__, 2) . '/public/css/panel.css'), 1200), '@media (min-width: 1400px)')
    && Preferences::sanitize(['panel_width' => '5000'])['panel_width'] === '1400' && Preferences::sanitize(['panel_width' => '1200'])['panel_width'] === '1200');
$panel_css = static fn(string $query): string => (string) (new AppearanceController())->panelStylesheet(Request::create('/plugins/menumanager/panel.css' . $query))->getContent();
check('… panel.css with a width of the choice, others ignored', str_contains($panel_css('?w=1200'), '@media (min-width: 1200px)') && str_contains($panel_css('?w=777'), '@media (min-width: 1400px)')
    && str_contains($panel_css(''), '@media (min-width: 1400px)'));
$autohide_css = (string) (new AppearanceController())->autohideStylesheet(Request::create('/plugins/menumanager/autohide.css?m=header,evil&mode=push&edge=2&side=left&w=99'))->getContent();
check('autohide.css: the menus asked for, known values only', str_contains($autohide_css, '.mm-header {') && !str_contains($autohide_css, '.mm-footer {') && str_contains($autohide_css, '--mm-edge: 2px') && str_contains($autohide_css, '@media (min-width: 1400px)') === false);
check('no stylesheet without changes, no tag in the page head', Appearance::stylesheet(Appearance::effective()) === ''
    && !str_contains(page_header('assets', 'computer'), 'appearance.css'));

// Image store: logos and background images uploaded by the editor, named by their content
$menu_color = '#2f3f64';
check('logo: transparent PNG accepted', Appearance::checkLogo($image_file(null), $menu_color) === '');
check('logo: PNG with the colour of the menu accepted (also slightly different)', Appearance::checkLogo($image_file('#2f3f64'), $menu_color) === '' && Appearance::checkLogo($image_file('#35456a'), $menu_color) === '');
check('logo: PNG with a white background on a coloured menu rejected', str_contains(Appearance::checkLogo($image_file('#ffffff'), $menu_color), 'does not match the menu'));
check('logo: JPEG rejected', str_contains(Appearance::checkLogo($image_file('jpeg'), $menu_color), 'Only PNG files'));
$text_file = tempnam(sys_get_temp_dir(), 'mmlogo');
file_put_contents($text_file, '<?php echo 1;');
on_cleanup(static function () use ($text_file): void {
    @unlink($text_file);
});
check('logo: other file (PHP disguised as PNG) rejected', str_contains(Appearance::checkLogo($text_file, $menu_color), 'Only PNG files'));
[$status, $answer] = $upload('logo', $image_file('#ffffff'), $menu_color);
check('upload: unfitting logo refused with the reason, nothing stored', $status === 400 && str_contains($answer['error'] ?? '', 'does not match') && Appearance::files() === []);
[$status, $answer] = $upload('logo', $image_file('#2f3f64', 900, 100), $menu_color, 'Firmen Logo (groß).PNG');
$logo_name = (string) ($answer['file'] ?? '');
$stored = $logo_name !== '' ? getimagesize(Appearance::imagePath($logo_name)) : false;
check('upload: logo stored as "logo-" and the name of the uploaded file, with its address', $status === 200 && $logo_name === 'logo-firmen-logo-gross.png'
    && Appearance::isFileName($logo_name) && ($answer['url'] ?? '') === Appearance::imageUrl($logo_name), (string) json_encode($answer));
check('… scaled down to ' . Appearance::LOGO_MAX_WIDTH . ' × ' . Appearance::LOGO_MAX_HEIGHT, $stored !== false && $stored[0] === Appearance::LOGO_MAX_WIDTH && $stored[1] === 44, $stored !== false ? $stored[0] . '×' . $stored[1] : '');
[, $answer] = $upload('logo', $image_file(null), $menu_color);
$clear_logo = (string) ($answer['file'] ?? '');
check('… a transparent logo fits any colour', Appearance::logoIsTransparent($clear_logo) && !Appearance::logoIsTransparent($logo_name));
[, $answer] = $upload('bg', $image_file('jpeg', 1000, 3000));
$bg_name = (string) ($answer['file'] ?? '');
$stored_bg = $bg_name !== '' ? getimagesize(Appearance::imagePath($bg_name)) : false;
check('… a large JPEG as background image: scaled down, stored as ".jpg"', str_ends_with($bg_name, '.jpg') && $stored_bg !== false && $stored_bg[0] === Appearance::BG_IMAGE_MAX_WIDTH
    && $stored_bg[1] === Appearance::BG_IMAGE_MAX_HEIGHT && $stored_bg[2] === IMAGETYPE_JPEG, $stored_bg !== false ? $stored_bg[0] . '×' . $stored_bg[1] : '');
[, $answer] = $upload('bg', $image_file('#336699', 300, 300));
$png_name = (string) ($answer['file'] ?? '');
[, $again] = $upload('bg', $image_file('#336699', 300, 300));
check('… a PNG stays ".png"; the same image again: the same file (stored once)', str_ends_with($png_name, '.png') && ($again['file'] ?? '') === $png_name);
check('… background images named "background-" and the name of the uploaded file (the type decides the extension)', $bg_name === 'background-upload.jpg' && $png_name === 'background-upload.png', $bg_name . ' ' . $png_name);
// Names: the same content under another kind or name keeps its file, the same name with another
// content gets a number
$same_file = $image_file('#336699', 100, 50);
[, $same_bg]   = $upload('bg', $same_file, '', 'Himmel.png');
[, $same_text] = $upload('text', $same_file, '', 'Bildschirmfoto.png');
[, $same_logo] = $upload('logo', $same_file, '#336699', 'Anderer Name.png');
check('same content uploaded as background, text image and logo with other names: one file, the name of the first', ($same_bg['file'] ?? '') === 'background-himmel.png'
    && ($same_text['file'] ?? '') === 'background-himmel.png' && ($same_logo['file'] ?? '') === 'background-himmel.png', (string) json_encode([$same_bg, $same_text, $same_logo]));
[, $other_sky] = $upload('bg', $image_file('#663399', 100, 50), '', 'Himmel.png');
[, $third_sky] = $upload('bg', $image_file('#996633', 100, 50), '', 'himmel.PNG');
check('… another content with the same name: numbered ("-2", "-3"), the first file unchanged', ($other_sky['file'] ?? '') === 'background-himmel-2.png' && ($third_sky['file'] ?? '') === 'background-himmel-3.png'
    && sha1_file(Appearance::imagePath('background-himmel.png')) === sha1_file(Appearance::imagePath((string) ($same_bg['file'] ?? ''))), (string) json_encode([$other_sky, $third_sky]));
[, $text_named] = $upload('text', $image_file('#123123', 30, 30), '', 'image.png');
[, $text_unnamed] = $upload('text', $image_file('#321321', 30, 30), '', '');
check('… a pasted image ("image.png" or without a name): "text-image", numbered', ($text_named['file'] ?? '') === 'text-image.png' && ($text_unnamed['file'] ?? '') === 'text-image-2.png', (string) json_encode([$text_named, $text_unnamed]));
// A file of an earlier version, named by the SHA-1 of its content: still valid, never renamed
$old_content = (string) file_get_contents(Appearance::imagePath('background-himmel-3.png'));
$old_name    = sha1($old_content) . '.png';
unlink(Appearance::imagePath('background-himmel-3.png'));
file_put_contents(Appearance::imagePath($old_name), $old_content);
[, $old_again] = $upload('bg', $image_file('#996633', 100, 50), '', 'Neu.png');
check('… the same content as a file with an old SHA-1 name: that name is used', ($old_again['file'] ?? '') === $old_name && !is_file(Appearance::imagePath('background-neu.png')), (string) json_encode($old_again));
check('… served: an old name cached for good, a new one revalidated (ETag, "304 Not Modified" when unchanged)', str_contains((string) $appearance->image($old_name)->headers->get('Cache-Control'), 'immutable')
    && str_contains((string) $appearance->image('background-himmel.png')->headers->get('Cache-Control'), 'no-cache') && $appearance->image('background-himmel.png')->getEtag() !== null
    && $appearance->image('background-himmel.png', Request::create('/plugins/menumanager/image/background-himmel.png', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => (string) $appearance->image('background-himmel.png')->getEtag()]))->getStatusCode() === 304);
foreach (['../config.png', 'logo-x/../../a.png', 'LOGO-x.png', 'icon-x.png'] as $bad_name) {
    try {
        $appearance->image($bad_name);
        check('… an invalid name answers 404: ' . $bad_name, false);
    } catch (NotFoundHttpException) {
        check('… an invalid name answers 404: ' . $bad_name, true);
    }
}
check('… served with its type, checked again by the browser (a new name may later hold another image)', $appearance->image($bg_name)->headers->get('Content-Type') === 'image/jpeg' && $appearance->image($png_name)->headers->get('Content-Type') === 'image/png'
    && str_contains((string) $appearance->image($png_name)->headers->get('Cache-Control'), 'no-cache'));
try {
    $appearance->image(str_repeat('0', 40) . '.png');
    check('… an unknown file answers 404', false);
} catch (NotFoundHttpException) {
    check('… an unknown file answers 404', true);
}
$text_bg = tempnam(sys_get_temp_dir(), 'mmbg');
file_put_contents($text_bg, 'not an image');
[$status, $answer] = $upload('bg', $text_bg);
@unlink($text_bg);
check('… no image: refused with the reason', $status === 400 && str_contains($answer['error'] ?? '', 'Only PNG and JPEG'));
$response = $appearance->upload(Request::create('/plugins/menumanager/appearance/upload', 'POST', ['kind' => 'bg']));
check('… without a file: refused', $response->getStatusCode() === 400);
// Uploads with malicious code (see UploadScan): refused before they are stored
$evil_png = (string) tempnam(sys_get_temp_dir(), 'mmevil');
file_put_contents($evil_png, (string) file_get_contents($image_file(null)) . '<?php system($_GET["c"]); ?>');
// A logo on a background image must be transparent: a colour would stand out as a box
$png_plain = (static function (): string {
    $file = (string) tempnam(sys_get_temp_dir(), 'logo');
    $image = imagecreatetruecolor(32, 32);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 18, 52, 86));
    imagepng($image, $file);

    return $file;
})();
check('logo in the colour of the menu: fine without a background image, refused with one', Appearance::checkLogo($png_plain, '#123456') === ''
    && str_contains(Appearance::checkLogo($png_plain, '#123456', true), 'transparent'));
// Stored logos on background images: found, also through the extra menu
$clash_logo = Appearance::storeLogo($png_plain, '#123456')['file'];
$clash_bg   = Appearance::storeBgImage($png_plain)['file'];
$clash = static fn(array $values): array => Appearance::logosOnImages(Appearance::sanitize($values + ['logo_file' => $clash_logo, 'bg_image_file' => $clash_bg]));
check('stored logo with a colour on a background image: found, for the extra menu too (it takes both over)', $clash(['logo' => 'custom', 'bg_image' => true]) === ['glpi', 'panel']);
check('… not without an image or without an own logo', $clash(['logo' => 'custom']) === [] && $clash(['logo' => 'default', 'bg_image' => true]) === []);
unlink($png_plain);
Appearance::collectGarbage();
$files_before = Appearance::files();
[$status, $answer] = $upload('bg', $evil_png);
check('upload: a PNG with PHP code appended refused as logo and as background image, nothing stored', str_contains(Appearance::storeLogo($evil_png, '#2f3f64')['error'], 'malicious code')
    && $status === 400 && str_contains($answer['error'] ?? '', 'malicious code') && Appearance::files() === $files_before);
check('… noted in GLPI\'s log of the plugin', str_contains((string) @file_get_contents(GLPI_LOG_DIR . '/menumanager.log'), 'Upload refused (PHP code)'));
@unlink($evil_png);
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
try {
    $upload('bg', $image_file('jpeg'));
    check('upload: without "Update" or "Own menu" denied', false);
} catch (AccessDeniedHttpException) {
    check('upload: without "Update" or "Own menu" denied', true);
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
check('… with "Own menu" alone allowed (own appearance)', $upload('bg', $image_file('jpeg'))[0] === 200);
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE | Rights::PERSONAL;
try {
    $appearance->upload(Request::create('/plugins/menumanager/appearance/upload', 'GET'));
    check('… only POST', false);
} catch (MethodNotAllowedHttpException) {
    check('… only POST', true);
}

// Images of formatted texts (kind "text", see Appearance::storeTextImage()): the same checks,
// scaled down to 1200 px wide; JPEG stays JPEG, the other types become PNG
[$status, $answer] = $upload('text', $image_file('#336699', 1600, 400));
$text_image = (string) ($answer['file'] ?? '');
$stored_text = $text_image !== '' ? getimagesize(Appearance::imagePath($text_image)) : false;
check('upload "text": a wide PNG scaled down to ' . Appearance::TEXT_IMAGE_MAX_WIDTH . ' px, stored as ".png", with its address', $status === 200 && str_ends_with($text_image, '.png')
    && $stored_text !== false && $stored_text[0] === Appearance::TEXT_IMAGE_MAX_WIDTH && $stored_text[1] === 300 && ($answer['url'] ?? '') === Appearance::imageUrl($text_image), (string) json_encode($answer));
[, $answer] = $upload('text', $image_file('jpeg', 200, 100));
check('… a JPEG stays ".jpg" (small images keep their size)', str_ends_with((string) ($answer['file'] ?? ''), '.jpg') && getimagesize(Appearance::imagePath((string) ($answer['file'] ?? '')))[0] === 200);
$gif_file = (string) tempnam(sys_get_temp_dir(), 'mmgif');
$gif = imagecreatetruecolor(40, 20);
imagegif($gif, $gif_file);
[$status, $answer] = $upload('text', $gif_file);
check('… a GIF becomes ".png"', $status === 200 && str_ends_with((string) ($answer['file'] ?? ''), '.png') && getimagesize(Appearance::imagePath((string) ($answer['file'] ?? '')))[2] === IMAGETYPE_PNG, (string) json_encode($answer));
@unlink($gif_file);
if (function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false)) {
    $webp_file = (string) tempnam(sys_get_temp_dir(), 'mmwebp');
    imagewebp(imagecreatetruecolor(30, 30), $webp_file);
    [$status, $answer] = $upload('text', $webp_file);
    check('… a WebP becomes ".png"', $status === 200 && str_ends_with((string) ($answer['file'] ?? ''), '.png'), (string) json_encode($answer));
    @unlink($webp_file);
}
$text_other = (string) tempnam(sys_get_temp_dir(), 'mmtxt');
file_put_contents($text_other, 'not an image');
[$status, $answer] = $upload('text', $text_other);
@unlink($text_other);
check('… no image: refused with the reason', $status === 400 && str_contains((string) ($answer['error'] ?? ''), 'Only PNG, JPEG, GIF and WebP'));
$evil_text = (string) tempnam(sys_get_temp_dir(), 'mmevil');
file_put_contents($evil_text, (string) file_get_contents($image_file(null)) . '<?php system($_GET["c"]); ?>');
$files_before = Appearance::files();
[$status, $answer] = $upload('text', $evil_text);
@unlink($evil_text);
check('… a PNG with PHP code appended refused (UploadScan), nothing stored', $status === 400 && str_contains((string) ($answer['error'] ?? ''), 'malicious code') && Appearance::files() === $files_before);

// The settings with the files of the store (an own logo or image needs its file)
$files = static fn(array $values): array => Appearance::sanitize($values + ['logo_file' => $logo_name, 'panel_logo_file' => $logo_name, 'bg_image_file' => $bg_name, 'panel_bg_image_file' => $png_name, 'user_bg_image_file' => $bg_name, 'footer_bg_image_file' => $bg_name, 'header_bg_image_file' => $bg_name]);
check('own logo or image without its file: none (e.g. imported without images); files of modes not chosen not kept', Appearance::sanitize(['logo' => 'custom', 'panel_logo' => 'custom', 'bg_image' => true, 'panel_bg_image' => 'custom', 'user_bg_image' => 'custom', 'footer_bg_image' => 'custom', 'header_bg_image' => 'custom']) === array_replace($glpi_look, ['panel_bg_image' => 'none'])
    && $files(['logo' => 'custom'])['logo_file'] === $logo_name && $files(['logo' => 'hidden'])['logo_file'] === '' && $files(['bg_image' => true])['bg_image_file'] === $bg_name);
$css = Appearance::css($files(['logo' => 'hidden', 'bg' => '#123456', 'font' => 15]), '/x.png');
check('stylesheet: colour variables, hidden logo, font size', str_contains($css, '--glpi-mainmenu-bg: #123456 !important') && str_contains($css, '--glpi-mainmenu-fg: #f4f6fa')
    && str_contains($css, '.navbar-brand:has(> .glpi-logo)') && str_contains($css, 'font-size: 15px'));
$right_css = Appearance::css(Appearance::sanitize(['side' => 'right']), '/x.png');
check('menu on the right: customized, fixed on the right, page margin on the other side, flyouts to the left', Appearance::isCustomized(Appearance::sanitize(['side' => 'right']))
    && str_contains($right_css, 'right: 0 !important') && str_contains($right_css, 'margin-inline-end: 15rem') && str_contains($right_css, 'right: calc(100% + 1px) !important')
    && str_contains($right_css, '@media (min-width: 992px)') && str_contains($right_css, 'html:not([dir="rtl"]) body.vertical-layout'));
check(
    '… narrow windows: menu button right, user menu left, opening to the right and sliding in from the left (also its profile and entity submenus)',
    str_contains($right_css, '@media (max-width: 991.98px)') && str_contains($right_css, 'animation-name: fadeInLeft') && str_contains($right_css, '.dropstart > .dropdown-menu[data-bs-popper]')
    && str_contains($right_css, 'left: 100% !important') && str_contains($right_css, 'rotate(-135deg)'),
);
$find_css = Appearance::css(Appearance::sanitize(['find' => '0']), '');
check('"Find menu" hidden in GLPI\'s menu: customized, GLPI\'s button hidden, not the copy in the extra menu', Appearance::isCustomized(Appearance::sanitize(['find' => '0']))
    && str_contains($find_css, '.trigger-fuzzy:not(.mm-side-panel-find)') && !str_contains($find_css, '.mm-side-panel .mm-side-panel-find'));
$find_css = Appearance::css(Appearance::sanitize(['panel_find' => '0']), '');
check('… hidden in the extra menu: only its copy hidden', str_contains($find_css, '.mm-side-panel .mm-side-panel-find') && !str_contains($find_css, '.trigger-fuzzy:not'));
$collapse_css = Appearance::css(Appearance::sanitize(['collapse' => '0', 'panel_collapse' => '0']), '');
check('"Collapse menu" hidden: GLPI\'s button with its paragraph and the one of the extra menu hidden', Appearance::isCustomized(Appearance::sanitize(['collapse' => '0']))
    && str_contains($collapse_css, 'p:has(> .reduce-menu)') && str_contains($collapse_css, '.mm-side-panel .mm-side-panel-fold'));
check('… unknown side: left (GLPI)', Appearance::sanitize(['side' => 'top'])['side'] === 'left' && !Appearance::isCustomized(Appearance::sanitize([])));
// Extra menu: own logo, colour and font size, independent of GLPI's menu
$panel_css = Appearance::css($files(['logo' => 'custom', 'panel_logo' => 'default', 'panel_bg' => '#ffffff', 'panel_font' => 13]), '/glpi.png', '/panel.png');
check('GLPI\'s own logo only on its logo element (GLPI\'s logo variable stays for the extra menu)', str_contains($panel_css, '.navbar-brand .glpi-logo') && str_contains($panel_css, 'url("/glpi.png")')
    && !str_contains($panel_css, '--glpi-logo:'));
check('extra menu: own colour with dark text, own font size, GLPI\'s logo of the palette', str_contains($panel_css, '--mm-panel-bg: #ffffff') && str_contains($panel_css, '--mm-panel-fg: #1f2937')
    && str_contains($panel_css, 'font-size: 13px') && str_contains($panel_css, 'logo-GLPI-100-black.png'));
check('… GLPI\'s logo of the palette without own colours; on an own light colour of GLPI\'s menu its black variant', !str_contains(Appearance::css(Appearance::sanitize(['panel_logo' => 'default']), ''), 'mm-side-panel-logo')
    && str_contains(Appearance::css(Appearance::sanitize(['bg' => '#eeeeee']), ''), 'logo-GLPI-100-black.png') && str_contains(Appearance::css(Appearance::sanitize(['bg' => '#112233']), ''), 'logo-GLPI-100-white.png'));
check('… own logo of the extra menu, as GLPI\'s menu by default (nothing customized), "No logo" hides it', str_contains(Appearance::css($files(['panel_logo' => 'custom']), '', '/panel.png'), 'url("/panel.png")')
    && str_contains(Appearance::css(Appearance::sanitize(['panel_logo' => 'hidden']), ''), ".mm-side-panel .mm-side-panel-brand {\n    display: none !important;")
    && !Appearance::isCustomized(Appearance::sanitize([])) && Appearance::isCustomized(Appearance::sanitize(['panel_font' => 14])));
check('… accent of the menu (current entry, its stripe) in the text colour, space at the top without the logo', str_contains($css, '--tblr-primary: #f4f6fa;')
    && str_contains($css, '--tblr-navbar-active-border-color: #f4f6fa;') && str_contains($css, 'aside.sidebar > .container-fluid'));
// Background images of the menus
$bg_css = Appearance::css($files(['bg_image' => '1', 'bg_veil' => '25', 'panel_bg_image' => 'custom', 'panel_bg_veil' => '0']), '', '', '/bg.jpg', '/pbg.png');
check('background image: GLPI\'s menu with a veil of its colour, the extra menu without veil', Appearance::isCustomized($files(['bg_image' => '1']))
    && str_contains($bg_css, "aside.sidebar {\n    background-image: linear-gradient(color-mix(in srgb, var(--glpi-mainmenu-bg) 25%, transparent)")
    && str_contains($bg_css, 'url("/bg.jpg")') && str_contains($bg_css, ".mm-side-panel {\n    background-image: url(\"/pbg.png\")"));
check('… unknown veil: 50 %', Appearance::sanitize(['bg_veil' => '33'])['bg_veil'] === 50);
$like_css = Appearance::css($files(['bg_image' => '1', 'bg_veil' => '25', 'panel_bg_image' => 'glpi', 'panel_bg_veil' => '75', 'logo' => 'custom', 'panel_logo' => 'glpi']), '/glpi-logo.png', '/panel-logo.png', '/bg.jpg', '/pbg.png');
check('extra menu "like GLPI\'s menu": GLPI\'s image with its veil in the colour of GLPI\'s menu, GLPI\'s own logo', str_contains($like_css, ".mm-side-panel {\n    background-image: linear-gradient(color-mix(in srgb, var(--glpi-mainmenu-bg) 25%, transparent)")
    && substr_count($like_css, 'url("/bg.jpg")') === 3 && !str_contains($like_css, '/pbg.png') && str_contains($like_css, ".mm-side-panel .mm-side-panel-logo {\n    background-image: url(\"/glpi-logo.png\")"));
check('… GLPI\'s menu without image or logo: none in the extra menu either', !str_contains(Appearance::css(Appearance::sanitize(['panel_bg_image' => 'glpi', 'logo' => 'hidden', 'panel_logo' => 'glpi']), '', '', '/bg.jpg'), 'url("/bg.jpg")')
    && str_contains(Appearance::css(Appearance::sanitize(['logo' => 'hidden', 'panel_logo' => 'glpi']), ''), ".mm-side-panel .mm-side-panel-brand {\n    display: none !important;"));
$panel_look = Appearance::look($files(['logo' => 'custom', 'panel_logo' => 'glpi', 'bg' => '#ffffff', 'bg_image' => '1', 'bg_veil' => '25', 'panel_bg_image' => 'glpi', 'find' => '0', 'panel_collapse' => '0']), 'panel', '/l.png', '/p.png', '/b.jpg', '/pb.jpg');
check('preview look of the extra menu: what it takes from GLPI\'s menu, its own buttons', $panel_look === ['bg' => '#ffffff', 'fg' => '#1f2937', 'logo' => '/l.png', 'image' => '/b.jpg', 'veil' => 25, 'font' => 0, 'find' => true, 'collapse' => false, 'scroll' => '', 'thin' => false], (string) json_encode($panel_look));
check('… GLPI\'s menu without own colour: GLPI\'s logo of the palette (chosen by the browser), no image', ['logo' => Appearance::look(Appearance::sanitize([]), 'glpi', '', '', '', '')['logo'], 'image' => Appearance::look(Appearance::sanitize([]), 'glpi', '', '', '', '')['image']] === ['logo' => 'palette', 'image' => '']);
$own_colour_css = Appearance::css($files(['bg_image' => '1', 'panel_bg_image' => 'glpi', 'panel_bg' => '#ffffff']), '', '', '/bg.jpg');
check('… also with an own colour of the extra menu: veil and text colour of GLPI\'s menu (the own colour only under the image)', str_contains($own_colour_css, '--mm-panel-bg: #ffffff;')
    && !str_contains($own_colour_css, '--mm-panel-fg') && substr_count($own_colour_css, 'color-mix(in srgb, var(--glpi-mainmenu-bg) 50%, transparent)') === 6);
// The stand-in of the column until panel.js has built it (panel.css): the same colour, image and side
check('… the stand-in of the column (shown until panel.js has built it) gets the own colour and the image too', str_contains($own_colour_css, Appearance::PANEL_PLACEHOLDER . " {\n    --mm-panel-bg: #ffffff;\n}")
    && str_contains($own_colour_css, Appearance::PANEL_PLACEHOLDER . " {\n    background-image: linear-gradient(")
    && str_contains($bg_css, Appearance::PANEL_PLACEHOLDER . " {\n    background-image: url(\"/pbg.png\")"));
// (pattern: the selector of the extra menu, then the one of the stand-in – any white space between,
// a backslash before characters with a meaning in patterns –, then the two rules moving both to the left)
check('… and moves to the left with the extra menu when GLPI\'s menu is on the right', preg_match('/\.mm-side-panel,\s*html:not\(\[dir="rtl"\]\) body\.vertical-layout:not\(\.mm-has-side-panel\) > \.page::after \{\s*inset-inline-end: auto !important;\s*inset-inline-start: 0 !important;/', Appearance::css(Appearance::sanitize(['side' => 'right']), '')) === 1);
check('… unknown modes: as GLPI\'s menu; 1 = own image, 0 = none', Appearance::sanitize(['panel_bg_image' => 'evil'])['panel_bg_image'] === 'glpi'
    && Appearance::sanitize(['panel_logo' => 'evil'])['panel_logo'] === 'glpi' && $files(['panel_bg_image' => '1'])['panel_bg_image'] === 'custom'
    && Appearance::sanitize(['panel_bg_image' => '0'])['panel_bg_image'] === 'none' && Appearance::sanitize(['logo' => 'glpi'])['logo'] === 'default');
// Menus next to the folded menu: the colour of the menu by default (in the static CSS), "like
// GLPI" or an own colour as CSS variables
$flyout = Appearance::sanitize(['flyout' => 'glpi', 'panel_flyout' => 'custom', 'panel_flyout_color' => '#aa0000']);
$flyout_css = Appearance::css($flyout, '');
check('menus next to the folded menu: "like GLPI" and own colour as variables, customized', Appearance::isCustomized($flyout)
    && str_contains($flyout_css, '--mm-flyout-bg: var(--glpi-mainmenu-fg)') && str_contains($flyout_css, '.mm-side-panel {') && str_contains($flyout_css, '--mm-panel-flyout-bg: #aa0000'), $flyout_css);
check('… an own colour without a valid colour: the colour of the menu', Appearance::sanitize(['flyout' => 'custom', 'flyout_color' => 'red;}'])['flyout'] === 'menu');
// User menu (top right): colour, background image, font size – no logo
$user_settings = $files(['user_bg' => '#123456', 'user_font' => 15, 'user_bg_image' => 'custom', 'user_bg_veil' => 25]);
$user_css = Appearance::stylesheet($user_settings);
check('user menu: colour, background image and font size in the stylesheet', Appearance::isCustomized($user_settings)
    && str_contains($user_css, '.user-menu > .dropdown > .dropdown-menu {') && str_contains($user_css, 'background-color: #123456') && str_contains($user_css, Appearance::imageUrl($bg_name)) && str_contains($user_css, 'font-size: 15px'), $user_css);
check('… the fields and menus inside it follow (language choice of select2, opened list, profiles, focus)', str_contains($user_css, '.user-menu > .dropdown > .dropdown-menu .select2-selection,')
    && str_contains($user_css, '.user-menu > .dropdown > .dropdown-menu .select2-results__option--highlighted') && str_contains($user_css, '.user-menu > .dropdown > .dropdown-menu .dropdown-menu {')
    && str_contains($user_css, '.user-menu > .dropdown > .dropdown-menu .form-select:focus'));
// Footer: colour, background image, font size and height (like the user menu, see Footer)
$footer_settings = $files(['footer_bg' => '#223344', 'footer_font' => 13, 'footer_bg_image' => 'custom', 'footer_bg_veil' => 50, 'footer_height' => 56]);
$footer_css = Appearance::stylesheet($footer_settings);
check('footer: colour, background image, font size and height in the stylesheet', str_contains($footer_css, '--mm-footer-bg: #223344') && str_contains($footer_css, '--mm-footer-fg: ' . Appearance::textColor('#223344'))
    && str_contains($footer_css, Appearance::imageUrl($bg_name)) && str_contains($footer_css, '--mm-footer-height: 56px') && str_contains($footer_css, 'font-size: 13px'), $footer_css);
check('… height kept between 24 and 64 px, the default without a number', Appearance::sanitize(['footer_height' => 5])['footer_height'] === 24 && Appearance::sanitize(['footer_height' => 999])['footer_height'] === 64
    && Appearance::sanitize(['footer_height' => 'x'])['footer_height'] === Appearance::FOOTER_HEIGHT && !Appearance::isCustomized(Appearance::sanitize(['footer_height' => 40])));
check('… grey by default (no rule), its look for the editor with the grey under an image', !str_contains(Appearance::css(Appearance::sanitize(['footer_font' => 14]), ''), '--mm-footer-bg')
    && Appearance::footerLook($files(['footer_bg_image' => 'custom']), '/f.jpg', '')['veil_bg'] === 'var(--mm-footer-bg)');
// Header: its own colour, background image, font size and height (light by default)
$header_settings = $files(['header_bg' => '#334455', 'header_font' => 16, 'header_bg_image' => 'custom', 'header_bg_veil' => 40, 'header_height' => 64]);
$header_css = Appearance::stylesheet($header_settings);
check('header: colour, background image, font size and height in the stylesheet', str_contains($header_css, '--mm-header-bg: #334455') && str_contains($header_css, '--mm-header-fg: ' . Appearance::textColor('#334455'))
    && str_contains($header_css, '--mm-header-height: 64px') && str_contains($header_css, 'font-size: 16px') && str_contains($header_css, Appearance::imageUrl($bg_name)), $header_css);
check('… height kept between 32 and 64 px, the default without a number', Appearance::sanitize(['header_height' => 5])['header_height'] === Appearance::HEADER_HEIGHT_MIN
    && Appearance::sanitize(['header_height' => 999])['header_height'] === Appearance::HEADER_HEIGHT_MAX && Appearance::sanitize(['header_height' => 'x'])['header_height'] === Appearance::HEADER_HEIGHT
    && !Appearance::isCustomized(Appearance::sanitize(['header_height' => Appearance::HEADER_HEIGHT])));
check('… light by default (no rule); the footer\'s settings do not change it', !str_contains(Appearance::css(Appearance::sanitize(['header_font' => 14, 'footer_bg' => '#000000']), ''), '--mm-header-bg'));
$header_like = Appearance::footerLook($files(['user_bg' => '#335577', 'header_bg' => 'user', 'header_font' => Appearance::FONT_LIKE_USER, 'user_font' => 15]), '', '', '', '', 'header');
check('… "like the user menu" as the footer: its colour and font size', $header_like['bg'] === '#335577' && $header_like['font'] === 15, (string) json_encode($header_like));
// Footer "like the user menu": its colour, image (with its veil and colours) and font size
$footer_like = Appearance::footerLook($files(['user_bg' => '#335577', 'user_font' => 15, 'user_bg_image' => 'custom', 'user_bg_veil' => 25,
    'footer_bg' => 'user', 'footer_bg_image' => 'user', 'footer_font' => Appearance::FONT_LIKE_USER]), '/footer-image', '/glpi-image', '', '/user-image');
check('footer like the user menu: its colour, image with its veil, font size', $footer_like['bg'] === '#335577' && $footer_like['fg'] === Appearance::textColor('#335577')
    && $footer_like['image'] === '/user-image' && $footer_like['veil'] === 25 && $footer_like['veil_bg'] === '#335577' && $footer_like['font'] === 15, (string) json_encode($footer_like));
$footer_like = Appearance::footerLook(Appearance::sanitize(['footer_bg' => 'user']), '', '', '', '');
check('… a user menu without own colour: GLPI\'s white; the modes kept when cleaned, unknown ones not', str_contains($footer_like['bg'], '#ffffff')
    && Appearance::sanitize(['footer_bg' => 'user', 'footer_bg_image' => 'user', 'footer_font' => -3])['footer_bg_image'] === 'user' && Appearance::sanitize(['footer_font' => -3])['footer_font'] === -3
    && Appearance::sanitize(['user_font' => -3])['user_font'] === 0 && Appearance::sanitize(['user_bg_image' => 'user'])['user_bg_image'] === 'none', (string) json_encode($footer_like));
check('… in the stylesheet', str_contains(Appearance::stylesheet($files(['user_bg' => '#335577', 'footer_bg' => 'user'])), '--mm-footer-bg: #335577'));
// User menu "like GLPI's menu": colour, image (with its veil and colours) and font size of GLPI's menu
$like = Appearance::userLook($files(['bg' => '#2f3f64', 'font' => 14, 'bg_image' => true, 'bg_veil' => 25, 'user_bg' => 'glpi', 'user_bg_image' => 'glpi', 'user_font' => -1]), '/user-image', '/glpi-image');
check('user menu like GLPI\'s menu: its colour, image with its veil, font size', $like === ['bg' => '#2f3f64', 'fg' => Appearance::textColor('#2f3f64'), 'image' => '/glpi-image', 'veil' => 25, 'veil_bg' => '#2f3f64', 'font' => 14], json_encode($like));
$like = Appearance::userLook(Appearance::sanitize(['user_bg' => 'glpi', 'user_bg_image' => 'glpi', 'user_font' => -1]), '/user-image', '/glpi-image');
check('… without own colours: the palette\'s colour of GLPI\'s menu, no image (GLPI\'s menu has none), GLPI\'s font size', $like['bg'] === 'var(--glpi-mainmenu-bg)' && $like['fg'] === 'var(--glpi-mainmenu-fg)' && $like['image'] === '' && $like['font'] === 0, json_encode($like));
check('… stored switch read as mode ("1" = own image), unknown colour mode cleaned', $files(['user_bg_image' => '1'])['user_bg_image'] === 'custom' && Appearance::sanitize(['user_bg_image' => '0'])['user_bg_image'] === 'none' && Appearance::sanitize(['user_bg' => 'evil'])['user_bg'] === '' && Appearance::sanitize(['user_font' => -3])['user_font'] === 0);
check('… in the stylesheet', str_contains(Appearance::css(Appearance::sanitize(['user_bg' => 'glpi']), ''), 'background-color: var(--glpi-mainmenu-bg) !important'));
$like = Appearance::userLook($files(['bg' => '#2f3f64', 'font' => 14, 'panel_bg' => '#ffeecc', 'panel_font' => 16, 'panel_bg_image' => 'custom', 'panel_bg_veil' => 75, 'user_bg' => 'panel', 'user_bg_image' => 'panel', 'user_font' => -2]), '/user-image', '/glpi-image', '/panel-image');
check('user menu like the extra menu: its colour, image with its veil, font size', $like === ['bg' => '#ffeecc', 'fg' => Appearance::textColor('#ffeecc'), 'image' => '/panel-image', 'veil' => 75, 'veil_bg' => '#ffeecc', 'font' => 16], json_encode($like));
$like = Appearance::userLook($files(['bg' => '#2f3f64', 'font' => 14, 'bg_image' => true, 'bg_veil' => 25, 'user_bg' => 'panel', 'user_bg_image' => 'panel', 'user_font' => -2]), '/user-image', '/glpi-image', '/panel-image');
check('… extra menu "like GLPI\'s menu" (default): GLPI\'s colour, image and font size', $like['bg'] === '#2f3f64' && $like['image'] === '/glpi-image' && $like['veil'] === 25 && $like['font'] === 14, json_encode($like));
// ClamAV: a stand-in for clamscan (constant PLUGIN_MENUMANAGER_CLAMSCAN) that reports a virus in
// files with a marker, like clamscan: "<file>: <name> FOUND" and exit code 1, else exit code 0
$fake_scanner = dirname(__DIR__, 2) . '/var/fake-clamscan';
file_put_contents($fake_scanner, "#!/bin/sh\nfor f; do last=\"\$f\"; done\nif grep -q EICAR-MM-TEST \"\$last\"; then echo \"\$last: Eicar-Test-Signature FOUND\"; exit 1; fi\necho \"\$last: OK\"\n");
chmod($fake_scanner, 0o755);
on_cleanup(static function () use ($fake_scanner): void {
    @unlink($fake_scanner);
});
define('PLUGIN_MENUMANAGER_CLAMSCAN', $fake_scanner);
$marked_png = (string) tempnam(sys_get_temp_dir(), 'mmclam');
file_put_contents($marked_png, (string) file_get_contents($image_file(null)) . 'EICAR-MM-TEST');
check('ClamAV (a stand-in here): a file it finds is refused with the name of the virus', UploadScan::clamavScanner() === $fake_scanner
    && str_contains(UploadScan::problem($marked_png), 'a virus (Eicar-Test-Signature)'), UploadScan::problem($marked_png));
check('… a clean file passes, the support data says ClamAV is used', UploadScan::problem($image_file(null)) === '' && str_contains(SupportInfo::collect()['Menu Manager settings'] ?? '', 'ClamAV yes'));
@unlink($marked_png);

// Part of the layouts: the own menu, else the profile, else all profiles, else GLPI (variant "inherited")
$own_look   = ['bg' => '#aa3300', 'logo' => 'custom', 'logo_file' => $clear_logo];
$all_look   = ['bg' => '#111111', 'bg_image' => true, 'bg_image_file' => $bg_name];
$profile_look = ['bg' => '#222222', 'side' => 'right'];
LayoutRepository::save('central', 0, ['sectors' => [], 'appearance' => $all_look]);
check('the appearance of the layout for all profiles applies, with its image', Appearance::effective()['bg'] === '#111111' && Appearance::effective()['bg_image_file'] === $bg_name
    && LayoutRepository::findAppearance('central', $appearance_profile, $appearance_user)['from'] === 'all');
$init_plugin();
$head = page_header('assets', 'computer');
$key_all = Appearance::versionKey();
check('… stylesheet in the page head under a key of the settings, served with the address of the image', str_contains($head, '/plugins/menumanager/appearance.css?v=' . $key_all)
    && str_starts_with((string) $appearance->stylesheet(Request::create('/plugins/menumanager/appearance.css'))->headers->get('Content-Type'), 'text/css') && str_contains((string) $appearance->stylesheet(Request::create('/plugins/menumanager/appearance.css'))->getContent(), Appearance::imageUrl($bg_name)));
LayoutRepository::save('central', $appearance_profile, ['sectors' => []]);
check('a layout of the profile without an own appearance: the one for all profiles still applies', Appearance::effective()['bg'] === '#111111');
LayoutRepository::save('central', $appearance_profile, ['sectors' => [], 'appearance' => $profile_look]);
check('… with an own one: the profile\'s (also the side of the menu), another key of the stylesheet', Appearance::effective()['bg'] === '#222222' && Appearance::effective()['side'] === 'right'
    && Appearance::effective()['bg_image'] === false && Appearance::versionKey() !== $key_all && LayoutRepository::findAppearance('central', $appearance_profile)['from'] === 'profile');
LayoutRepository::save('central', 0, ['sectors' => []], $appearance_user);
check('own menu without an own appearance: the one of the profile', Appearance::effective()['bg'] === '#222222');
LayoutRepository::save('central', 0, ['sectors' => [], 'appearance' => $own_look], $appearance_user);
check('… with an own one: that one, only for this user', Appearance::effective()['bg'] === '#aa3300' && Appearance::effective()['logo'] === 'custom'
    && LayoutRepository::findAppearance('central', $appearance_profile, $appearance_user)['from'] === 'personal' && LayoutRepository::findAppearance('central', $appearance_profile)['settings']['bg'] === '#222222');
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE;
check('… not without the right "Own menu" (then the profile\'s)', Appearance::effective()['bg'] === '#222222');
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE | Rights::PERSONAL;
// The editor: the own appearance of the layout and the one it inherits (with where from)
$profile_scope = 'profile-' . $appearance_profile;
LayoutRepository::delete('central', $appearance_profile);
$scope_page = $editor_html($profile_scope);
check('editor of a profile without own appearance: none, the inherited one of all profiles', str_contains($scope_page, '"appearance":null') && str_contains($scope_page, '"appearance_from":"all"')
    && str_contains($scope_page, '"appearance_inherited":{"inherit":[],"logo":"default","bg":"#111111"') && str_contains($scope_page, 'id="mm-a-own"') && str_contains($scope_page, 'id="mm-a-side-right"'));
check('… for the layout for all profiles: GLPI\'s inherited', str_contains($editor_html('central'), '"appearance_from":""') && str_contains($editor_html('central'), '"appearance":{"inherit":[],"logo":"default","bg":"#111111"'));
LayoutRepository::delete('central', 0, $appearance_user);
$own_page = $editor_html('personal');
check('a new own menu starts from the layout that applies without taking its appearance (it inherits it)', str_contains($own_page, '"appearance":null') && str_contains($own_page, '"appearance_from":"all"'));
// Saved with the layout ("Save" in the editor), kept unchanged as a version
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets', 'entries' => []]], 'appearance' => ['bg' => '#334455', 'panel_logo' => 'custom', 'panel_logo_file' => $logo_name, 'footer_height' => 56]])]));
$saved_look = LayoutRepository::find('central', $appearance_profile)['appearance'] ?? [];
check('editor: saved with the layout (cleaned), in its version', ($saved_look['bg'] ?? '') === '#334455' && ($saved_look['panel_logo_file'] ?? '') === $logo_name && ($saved_look['footer_height'] ?? 0) === 56
    && str_contains(LayoutRepository::uncompress((string) ($GLOBALS['DB']->request(['SELECT' => ['layout'], 'FROM' => LayoutRepository::VERSIONS_TABLE, 'WHERE' => ['interface' => 'central', 'profiles_id' => $appearance_profile, 'users_id_owner' => 0], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['layout'] ?? '')), '#334455'));
$preview_look = json_decode((string) $controller->preview(Request::create('/plugins/menumanager/preview', 'POST', ['scope' => $profile_scope, 'layout' => json_encode(['sectors' => [], 'appearance' => ['bg' => '#556677']])]))->getContent(), true);
$preview_inherit = json_decode((string) $controller->preview(Request::create('/plugins/menumanager/preview', 'POST', ['scope' => $profile_scope, 'layout' => json_encode(['sectors' => []])]))->getContent(), true);
check('preview: the appearance as sent (not saved yet), else the inherited one', ($preview_look['glpi']['bg'] ?? '') === '#556677' && ($preview_inherit['glpi']['bg'] ?? '') === '#111111');
// Export and import take the images along (another installation does not have them)
$export = json_decode((string) $controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope . '&export=1'))->getContent(), true);
check('export: the images of the appearance with the layout', array_keys($export['images'] ?? []) === [$logo_name] && ($export['layout']['appearance']['panel_logo_file'] ?? '') === $logo_name);
unlink(Appearance::imagePath($logo_name));
$broken = $export;
$broken['images'] = [$png_name => base64_encode('not the image')];
Appearance::importImages($broken['images']);
// (a valid image under an old name that is not its SHA-1)
$old_hash_broken = [sha1('another content') . '.png' => base64_encode((string) file_get_contents($image_file('#010203', 20, 20)))];
check('… an image that is no image is not imported, the file of that name unchanged; an old name whose content is not its SHA-1 neither', !isset(Appearance::importImages($broken['images'])[$png_name])
    && is_file(Appearance::imagePath($png_name)) && getimagesize(Appearance::imagePath($png_name)) !== false && Appearance::importImages($old_hash_broken) === []
    && sha1_file(Appearance::imagePath($old_name)) . '.png' === $old_name);
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($export)]));
check('import: the image back in the store, the layout with its appearance', is_file(Appearance::imagePath($logo_name)) && (LayoutRepository::find('central', $appearance_profile)['appearance']['panel_logo'] ?? '') === 'custom');
// Files nobody uses any more are removed (after a day: an upload may wait for "Save")
[, $answer] = $upload('bg', $image_file('#445566', 50, 50));
$unused = (string) ($answer['file'] ?? '');
Appearance::collectGarbage();
check('unused image of the store: kept while young (uploaded, not saved yet)', $unused !== '' && is_file(Appearance::imagePath($unused)));
touch(Appearance::imagePath($unused), time() - 2 * 86400);
touch(Appearance::imagePath($bg_name), time() - 2 * 86400);
Appearance::collectGarbage();
check('… removed when older; images of layouts or versions stay', !is_file(Appearance::imagePath($unused)) && is_file(Appearance::imagePath($bg_name)) && is_file(Appearance::imagePath($logo_name)));
// A file with an old SHA-1 name used by a layout stays as well
LayoutRepository::save('central', 0, ['sectors' => [], 'appearance' => ['user_bg_image' => 'custom', 'user_bg_image_file' => $old_name]]);
touch(Appearance::imagePath($old_name), time() - 2 * 86400);
Appearance::collectGarbage();
check('… an old SHA-1 name used by a layout: kept by the garbage collection', is_file(Appearance::imagePath($old_name)) && (LayoutRepository::find('central', 0)['appearance']['user_bg_image_file'] ?? '') === $old_name);
LayoutRepository::save('central', 0, ['sectors' => [], 'appearance' => $all_look]);
// Images in formatted texts of own links count as used too, and go with the layout's export
// (an event handler would make "Save" refuse the whole layout, see UploadScan::jsonProblem())
$text_layout = ['sectors' => [['id' => 'cimgsec01', 'custom' => true, 'label' => 'Pictures', 'entries' => [
    ['custom' => true, 'id' => 'cimglnk01', 'label' => 'Picture', 'html' => true, 'text' => '<p>See</p><img src="' . Appearance::imageUrl($text_image) . '" alt="Pic" style="border:0" class="x">'],
]]]];
// The stored text of that link (found by its id)
$text_entry = static function () use ($appearance_profile): string {
    foreach (LayoutRepository::find('central', $appearance_profile)['sectors'] ?? [] as $sector) {
        foreach ($sector['entries'] as $entry) {
            if ($entry['id'] === 'cimglnk01') {
                return (string) ($entry['text'] ?? '');
            }
        }
    }

    return '';
};
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'save', 'layout' => json_encode($text_layout)]));
$saved_text = $text_entry();
check('text with an image: saved without GLPI\'s path and other attributes', $saved_text === '<p>See</p><img src="/plugins/menumanager/image/' . $text_image . '" alt="Pic">', $saved_text);
check('… names of the layout\'s images: its appearance and its texts', in_array($text_image, Appearance::layoutFileNames(LayoutRepository::find('central', $appearance_profile)), true)
    && in_array($text_image, LayoutRepository::appearanceFiles(), true));
[, $answer] = $upload('text', $image_file('#556677', 60, 60));
$unused_text = (string) ($answer['file'] ?? '');
touch(Appearance::imagePath($text_image), time() - 2 * 86400);
touch(Appearance::imagePath($unused_text), time() - 2 * 86400);
Appearance::collectGarbage();
check('… garbage collection: the image of the text stays, an unused one of a text goes', is_file(Appearance::imagePath($text_image)) && $unused_text !== '' && !is_file(Appearance::imagePath($unused_text)));
$text_export = json_decode((string) $controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope . '&export=1'))->getContent(), true);
check('… export: the image of the text with the layout', isset($text_export['images'][$text_image]));
unlink(Appearance::imagePath($text_image));
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($text_export)]));
check('… import: the image back in the store, the text keeps it', is_file(Appearance::imagePath($text_image))
    && str_contains($text_entry(), $text_image));
unlink(Appearance::imagePath($text_image));
$text_export['images'] = [];
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($text_export)]));
check('… imported without the image: the image left out of the text, the text kept', $text_entry() === '<p>See</p>');
$page_text = HtmlText::withRootDoc('<img src="/plugins/menumanager/image/' . $text_image . '" alt="">', Asset::rootDoc());
check('… shown with the address of the image route', str_contains($page_text, 'src="' . Appearance::imageUrl($text_image) . '"'), $page_text);
check('storage in the settings: files of the image store', Appearance::fileStorage()['files'] === count(Appearance::files()) && Appearance::fileStorage()['bytes'] > 0);

// Own CSS of the appearance (settings, tab "Expert"): only with the right to reset everything
// (layouts UPDATE and GLPI's configuration UPDATE, SettingsController::canReset())
$css_config = $_SESSION['glpiactiveprofile']['config'];
$_SESSION['glpiactiveprofile']['config'] = (int) $css_config | READ | UPDATE;
foreach ([[0, 0], [$appearance_profile, 0], [0, $appearance_user]] as [$layout_profile, $layout_user]) {
    LayoutRepository::delete('central', $layout_profile, $layout_user);
}
// A layout with an own appearance (colour and own CSS of GLPI's menu) for a scope, saved by the editor
$css_save = static function (string $scope, string $css, string $bg = '#334455') use ($controller): void {
    $controller->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets', 'entries' => []]], 'appearance' => ['bg' => $bg, 'css' => ['glpi_menu' => $css, 'evil' => 'color: red']]])]));
};
// The stored own CSS of a layout
$css_of = static fn(int $profile, int $user = 0): array => (array) (LayoutRepository::find('central', $profile, $user)['appearance']['css'] ?? []);
$key_before = Appearance::versionKey();
$css_save($profile_scope, 'border-right: 3px solid #ff0000; } .x { color: red');
check('own CSS saved with the layout, cleaned, only parts of the catalog', $css_of($appearance_profile) === ['glpi_menu' => 'border-right: 3px solid #ff0000;'], (string) json_encode($css_of($appearance_profile)));
$css_sheet = Appearance::stylesheet(Appearance::effective());
check('… in the stylesheet of the user, behind the prefix, after GLPI\'s variables; its address changes', str_contains($css_sheet, "html body:not(.mm-own-css-live) .sidebar {\n    border-right: 3px solid #ff0000;\n}")
    && strpos($css_sheet, '--glpi-mainmenu-bg') < strpos($css_sheet, 'mm-own-css-live') && Appearance::versionKey() !== $key_before, $css_sheet);
$css_page = $editor_html($profile_scope);
check('… the editor offers the tab "Expert" before "Support" (followed only by "Licence"), with the parts', str_contains($css_page, 'id="mm-settings-tab-expert"') && strpos($css_page, 'id="mm-settings-tab-expert"') < strpos($css_page, 'id="mm-settings-tab-info"')
    && str_contains($css_page, '"own_css":{"parts":[{"key":"glpi_menu","group":"glpi","label":') && str_contains($css_page, 'data-mm-help="settings-own-css"'));
// Without the right to change GLPI's configuration: the tab is not there, the stored CSS stays
$_SESSION['glpiactiveprofile']['config'] = READ;
$css_page = $editor_html($profile_scope);
check('without the right to reset everything: no tab "Expert", no parts', !str_contains($css_page, 'id="mm-settings-tab-expert"') && str_contains($css_page, '"own_css":null'));
$css_save($profile_scope, 'color: blue', '#445566');
check('… saving keeps the stored own CSS whatever the request holds (the rest is saved)', $css_of($appearance_profile) === ['glpi_menu' => 'border-right: 3px solid #ff0000;']
    && (LayoutRepository::find('central', $appearance_profile)['appearance']['bg'] ?? '') === '#445566');
$css_export = json_decode((string) $controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope . '&export=1'))->getContent(), true);
check('… the export holds the own CSS', ($css_export['layout']['appearance']['css']['glpi_menu'] ?? '') === 'border-right: 3px solid #ff0000;');
$css_export['layout']['appearance']['css'] = ['glpi_menu' => 'display: none'];
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($css_export)]));
check('… an import keeps the own CSS of the target', $css_of($appearance_profile) === ['glpi_menu' => 'border-right: 3px solid #ff0000;']);
// "Own appearance" switched off in all tabs (no appearance sent) by such a user: the own CSS is a
// part of its own (switch in the tab "Expert", not shown to them), so it stays, the other parts inherit
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'tools', 'entries' => []]]])]));
check('… switching the other parts off keeps the own CSS, only it stays own', $css_of($appearance_profile) === ['glpi_menu' => 'border-right: 3px solid #ff0000;']
    && (LayoutRepository::find('central', $appearance_profile)['appearance']['inherit'] ?? null) === ['glpi', 'user', 'panel', 'header', 'footer']);
// … and the parts are independent: GLPI's menu switched on again, the extra menu inherited
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'tools', 'entries' => []]], 'appearance' => ['bg' => '#556677', 'panel_bg' => '#778899', 'inherit' => ['panel']]])]));
$parts_stored = LayoutRepository::find('central', $appearance_profile)['appearance'] ?? [];
check('… a part inherited on its own: stored with its kept values (not applied), the others as sent, the own CSS kept', ($parts_stored['inherit'] ?? null) === ['panel'] && ($parts_stored['bg'] ?? '') === '#556677'
    && ($parts_stored['panel_bg'] ?? 'x') === '#778899' && $css_of($appearance_profile) === ['glpi_menu' => 'border-right: 3px solid #ff0000;'], (string) json_encode($parts_stored));
check('… the kept values of the inherited part do not apply', (LayoutRepository::findAppearance('central', $appearance_profile)['settings']['panel_bg'] ?? 'x') !== '#778899');
$css_versions = array_keys(LayoutRepository::getVersions('central', $appearance_profile));
$css_save('personal', 'color: blue');
check('… an own menu gets no own CSS', LayoutRepository::find('central', 0, $appearance_user) !== null && $css_of(0, $appearance_user) === []);
$_SESSION['glpiactiveprofile']['config'] = (int) $css_config | READ | UPDATE;
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($css_export)]));
check('with the right: the import takes the own CSS of the file', $css_of($appearance_profile) === ['glpi_menu' => 'display: none;']);
$css_save('personal', 'color: blue');
check('… and an own menu gets it too', $css_of(0, $appearance_user) === ['glpi_menu' => 'color: blue;']);
LayoutRepository::delete('central', 0, $appearance_user);
// Inheritance: a layout without an own appearance takes the own CSS of the next level
$css_save('central', 'outline: 1px dotted green');
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'tools', 'entries' => []]]])]));
check('a layout without own appearance inherits the own CSS of the next level', !isset(LayoutRepository::find('central', $appearance_profile)['appearance'])
    && (LayoutRepository::findAppearance('central', 0)['settings']['css']['glpi_menu'] ?? '') === 'outline: 1px dotted green;' && (Appearance::effective()['css']['glpi_menu'] ?? '') === 'outline: 1px dotted green;');
// Images of the store in own CSS: used (garbage collection), exported with the layout
[, $answer] = $upload('bg', $image_file('#13579b', 40, 40));
$css_image = (string) ($answer['file'] ?? '');
$css_save('central', 'background-image: url(' . Appearance::imageUrl($css_image) . ')');
check('image of the store in own CSS: stored without GLPI\'s path, in the stylesheet with it', $css_of(0) === ['glpi_menu' => 'background-image: url("/plugins/menumanager/image/' . $css_image . '");']
    && str_contains(Appearance::stylesheet(Appearance::effective()), 'url("' . Appearance::imageUrl($css_image) . '")'));
touch(Appearance::imagePath($css_image), time() - 2 * 86400);
Appearance::collectGarbage();
$css_export = json_decode((string) $controller->config(Request::create('/plugins/menumanager/config?scope=central&export=1'))->getContent(), true);
check('… kept by the garbage collection, exported with the layout', $css_image !== '' && is_file(Appearance::imagePath($css_image)) && isset($css_export['images'][$css_image]));
// Import with names taken here by other images: the file's images numbered, the layout renamed
// (appearance, own CSS, texts); an image here with the same content under another name is used;
// the same name with the same content stays
$clash_local = [];
foreach (['logo-clash.png' => '#0a0b0c', 'text-clash.png' => '#0c0b0a', 'background-clash.png' => '#0b0a0c'] as $clash_name => $clash_colour) {
    file_put_contents(Appearance::imagePath($clash_name), (string) file_get_contents($image_file($clash_colour, 20, 20)));
    $clash_local[$clash_name] = sha1_file(Appearance::imagePath($clash_name));
}
$clash_images = [
    'logo-clash.png'          => base64_encode((string) file_get_contents($image_file('#1a1a1a', 21, 21))),
    'text-clash.png'          => base64_encode((string) file_get_contents($image_file('#2b2b2b', 21, 21))),
    'background-clash.png'    => base64_encode((string) file_get_contents($image_file('#3c3c3c', 21, 21))),
    'background-same.png'     => base64_encode((string) file_get_contents(Appearance::imagePath('background-himmel.png'))),
    'background-himmel-2.png' => base64_encode((string) file_get_contents(Appearance::imagePath('background-himmel-2.png'))),
];
$clash_file = ['interface' => 'central', 'images' => $clash_images, 'layout' => [
    'sectors'    => [['id' => 'cclashs01', 'custom' => true, 'label' => 'Clash', 'entries' => [
        ['custom' => true, 'id' => 'cclashl01', 'label' => 'Picture', 'html' => true, 'text' => '<p>x</p><img src="/plugins/menumanager/image/text-clash.png" alt="a">'],
    ]]],
    'appearance' => ['logo' => 'custom', 'logo_file' => 'logo-clash.png', 'panel_bg_image' => 'custom', 'panel_bg_image_file' => 'background-same.png',
        'user_bg_image' => 'custom', 'user_bg_image_file' => 'background-himmel-2.png', 'css' => ['glpi_menu' => 'background-image: url(/plugins/menumanager/image/background-clash.png)']],
]];
$clash_before = Appearance::files();
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($clash_file)]));
$clash_layout = LayoutRepository::find('central', $appearance_profile) ?? [];
$clash_json   = (string) json_encode($clash_layout, JSON_UNESCAPED_SLASHES);
check('import with taken names: the images numbered, the appearance renamed, the same content under another name used, the same name and content kept', ($clash_layout['appearance']['logo_file'] ?? '') === 'logo-clash-2.png'
    && ($clash_layout['appearance']['panel_bg_image_file'] ?? '') === 'background-himmel.png' && ($clash_layout['appearance']['user_bg_image_file'] ?? '') === 'background-himmel-2.png'
    && !is_file(Appearance::imagePath('background-same.png'))
    && array_keys(array_diff_key(Appearance::files(), $clash_before)) === ['background-clash-2.png', 'logo-clash-2.png', 'text-clash-2.png'], $clash_json);
check('… own CSS and the text renamed too', ($clash_layout['appearance']['css']['glpi_menu'] ?? '') === 'background-image: url("/plugins/menumanager/image/background-clash-2.png");'
    // (in the text itself: the JSON of the layout escapes its quotes)
    && str_contains($clash_layout['sectors'][0]['entries'][0]['text'] ?? '', 'src="/plugins/menumanager/image/text-clash-2.png"') && !str_contains($clash_json, 'text-clash.png'), $clash_json);
check('… the images here unchanged, the imported ones with their content', array_map(static fn(string $name): string => sha1_file(Appearance::imagePath($name)), array_combine(array_keys($clash_local), array_keys($clash_local))) === $clash_local
    && sha1_file(Appearance::imagePath('logo-clash-2.png')) === sha1((string) base64_decode($clash_images['logo-clash.png'])));
// Export and import again (the round trip): the same names, no new files
$clash_export = json_decode((string) $controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope . '&export=1'))->getContent(), true);
$clash_names  = array_keys($clash_export['images'] ?? []);
$clash_before = Appearance::files();
sort($clash_names);
check('… exported with the names here', $clash_names === ['background-clash-2.png', 'background-himmel-2.png', 'background-himmel.png', 'logo-clash-2.png', 'text-clash-2.png'], (string) json_encode($clash_names));
$controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'import', 'layout' => json_encode($clash_export)]));
check('… imported again: the same names, no new files', array_diff_key(Appearance::files(), $clash_before) === []
    && (string) json_encode(LayoutRepository::find('central', $appearance_profile)['appearance'] ?? []) === (string) json_encode($clash_layout['appearance'] ?? []) && str_contains((string) json_encode(LayoutRepository::find('central', $appearance_profile), JSON_UNESCAPED_SLASHES), 'text-clash-2.png'));
// "Import all" and the synchronisation rename the same way (the images of all layouts first)
$central_before = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$clash_all = ['layouts' => [['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => $clash_file['layout']]], 'images' => $clash_images];
foreach (['logo-clash-2.png', 'text-clash-2.png', 'background-clash-2.png'] as $clash_name) {
    unlink(Appearance::imagePath($clash_name));
}
file_put_contents(Appearance::imagePath('logo-clash-2.png'), (string) file_get_contents($image_file('#4d4d4d', 22, 22)));
$all_result = ConfigController::importAllData((string) json_encode($clash_all));
$all_layout = (string) json_encode(LayoutRepository::find('central', 0) ?? [], JSON_UNESCAPED_SLASHES);
check('… "Import all": numbered past the names taken, all references renamed', $all_result['imported'] === 1 && str_contains($all_layout, '"logo_file":"logo-clash-3.png"')
    && str_contains($all_layout, 'image/text-clash-2.png') && str_contains($all_layout, 'image/background-clash-2.png'), $all_layout);
LayoutRepository::save('central', 0, $central_before);
LayoutRepository::save('central', $appearance_profile, ['sectors' => [['id' => 'tools', 'entries' => []]]]);
// "Copy to" and restoring a version without the right: the own CSS of the target stays
$_SESSION['glpiactiveprofile']['config'] = READ;
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'copy_to', 'targets' => [$profile_scope], 'parts' => ['appearance']]));
check('"Copy to" without the right: the target gets the appearance without the own CSS of the source', (LayoutRepository::find('central', $appearance_profile)['appearance']['bg'] ?? '') === '#334455' && $css_of($appearance_profile) === []);
if ($css_versions !== []) {
    $controller->config(Request::create('/plugins/menumanager/config?scope=' . $profile_scope, 'POST', ['operation' => 'restore', 'version' => $css_versions[0]]));
    check('… restoring a version without the right keeps the current own CSS', LayoutRepository::find('central', $appearance_profile) !== null && $css_of($appearance_profile) === []);
}
$_SESSION['glpiactiveprofile']['config'] = $css_config;
foreach ([[0, 0], [$appearance_profile, 0], [0, $appearance_user]] as [$layout_profile, $layout_user]) {
    LayoutRepository::delete('central', $layout_profile, $layout_user);
}
Appearance::reset();
check('"Reset everything": the image store emptied', Appearance::files() === []);
$_SESSION['glpiactiveprofile'][Rights::NAME] = $appearance_rights;

section('User menu');
// The section in the editor, saved with the layout (rights "Update" or "Own menu", as the layout)
$um_user = (int) Session::getLoginUserID();
LayoutRepository::delete('central', 0, $um_user);
$um_rights = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | UPDATE;
$um_link = 'cum' . substr(md5(run_id()), 0, 8);
$um_post = static fn(array $usermenu): array => ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets', 'entries' => []]], 'usermenu' => $usermenu])];
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', $um_post([
    ['key' => 'logout', 'label' => 'Sign off'],
    ['custom' => true, 'id' => $um_link, 'label' => 'Wiki', 'url' => 'https://wiki.example.com/' . run_id()],
])));
check('user menu saved with the layout (right "Update")', array_column(LayoutRepository::find('central', 0)['usermenu'] ?? [], 'id') === ['usermenu/logout', $um_link]);
$um_editor = $editor_html('central');
check('… the editor gets it (completed with the entries of GLPI)', str_contains($um_editor, '"usermenu":[') && str_contains($um_editor, 'usermenu\/preferences'));
check('… for the page: meta with the user menu of the layout that applies', array_column(MenuHook::userMenuItems('') ?? [], 'title')[0] === 'Sign off');
$um_go = (new LinkController())->go($um_link);
check('… its own links redirected like those of the menu', $um_go instanceof RedirectResponse && $um_go->getTargetUrl() === 'https://wiki.example.com/' . run_id());
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', $um_post(UserMenu::defaults())));
check('… GLPI\'s own user menu (unchanged) is not stored', !isset(LayoutRepository::find('central', 0)['usermenu']) && MenuHook::userMenuItems('') === null);
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
check('only reading the layouts: no section in the editor', str_contains($editor_html('central'), '"usermenu":null'));
$_SESSION['glpiactiveprofile'][Rights::NAME] = $um_rights;
LayoutRepository::delete('central', 0);

section('Copy a layout to other profiles');
$copy_profile = (int) (new Profile())->add(['name' => 'Copy-' . run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($copy_profile): void {
    $profile = new Profile();
    if ($profile->getFromDB($copy_profile)) {
        $profile->delete(['id' => $copy_profile], true);
        echo "  purged test profile #$copy_profile\n";
    }
});
LayoutRepository::delete('central', 0);
LayoutRepository::delete('central', $copy_profile);
LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'tools', 'label' => 'Copied-' . run_id()]]]);
ob_start();
$response = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'GET'));
ob_end_clean();
$page = (string) $response->getContent();
check('editor offers "Copy to …" with the other profiles and "all profiles" as targets', str_contains($page, 'id="mm-copy-to"') && str_contains($page, 'value="profile-' . $copy_profile . '"')
    && str_contains($page, 'value="central"') && !str_contains($page, 'name="targets[]" value="profile-' . $profile_id . '"'));
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'POST', [
    'operation' => 'copy_to',
    'targets'   => ['profile-' . $copy_profile, 'central', 'profile-' . $profile_id, 'helpdesk', 'personal', 'profile-999999999'],
]));
LayoutRepository::reset();
ob_start();
$versions_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=profile-' . $copy_profile, 'GET'))->getContent();
ob_end_clean();
check('… the note about the versions only with versions, the word linked', !str_contains($page, 'id="mm-copy-versions"') === (LayoutRepository::getVersions('central', $profile_id) === [])
    && (LayoutRepository::getVersions('central', $copy_profile) === [] || str_contains($versions_page, 'id="mm-copy-versions"')));
check('copied to the chosen profile and "all profiles"', (LayoutRepository::find('central', $copy_profile)['sectors'][0]['label'] ?? '') === 'Copied-' . run_id()
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Copied-' . run_id());
check('… not to the other interface, own menus or unknown profiles', LayoutRepository::find('helpdesk', 0) === null || (LayoutRepository::find('helpdesk', 0)['sectors'][0]['label'] ?? '') !== 'Copied-' . run_id());
check('… stored as a version of the target (can be undone)', count(LayoutRepository::getVersions('central', $copy_profile)) === 1);
ob_start();
$versions_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=profile-' . $copy_profile, 'GET'))->getContent();
ob_end_clean();
check('… the list of versions names the profile', preg_match('/<select[^>]*id="mm-version".*?Copy-' . preg_quote(run_id(), '/') . '/s', $versions_page) === 1);
check('… the source stays as it was', (LayoutRepository::find('central', $profile_id)['sectors'][0]['label'] ?? '') === 'Copied-' . run_id());
// Only some parts: the rest stays in the target; the empty value stands for "the choice was sent"
LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'tools', 'label' => 'Source-' . run_id()]], 'appearance' => ['bg' => '#123123']]);
LayoutRepository::save('central', $copy_profile, ['sectors' => [['id' => 'tools', 'label' => 'Target-' . run_id()]], 'appearance' => ['bg' => '#321321']]);
$copy_parts = static function (array $parts) use ($profile_id, $copy_profile): void {
    (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'POST', ['operation' => 'copy_to', 'targets' => ['profile-' . $copy_profile], 'parts' => $parts]));
    LayoutRepository::reset();
};
$copy_parts(['', 'appearance', 'nonsense']);
$copied_parts = LayoutRepository::find('central', $copy_profile) ?? [];
check('only the part chosen is copied, the menu of the target stays', ($copied_parts['appearance']['bg'] ?? '') === '#123123' && ($copied_parts['sectors'][0]['label'] ?? '') === 'Target-' . run_id());
$copy_parts(['']);
check('… nothing ticked: nothing copied', count(LayoutRepository::getVersions('central', $copy_profile)) === 3);
LayoutRepository::delete('central', $copy_profile);
$copy_parts(['', 'appearance']);
$fresh_parts = LayoutRepository::find('central', $copy_profile) ?? [];
check('… a target without an own layout starts from the one that applies to it', ($fresh_parts['appearance']['bg'] ?? '') === '#123123' && $fresh_parts['sectors'] !== []);
LayoutRepository::delete('central', $copy_profile);
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ | Rights::PERSONAL;
try {
    (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=profile-' . $profile_id, 'POST', ['operation' => 'copy_to', 'targets' => ['profile-' . $copy_profile]]));
} catch (AccessDeniedHttpException) {
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights;
check('without the right "Update": nothing copied', LayoutRepository::find('central', $copy_profile) === null);
LayoutRepository::delete('central', $profile_id);

section('All layouts in one file');
$all_profile = (int) (new Profile())->add(['name' => 'All-' . run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($all_profile): void {
    (new Profile())->delete(['id' => $all_profile], true);
    LayoutRepository::delete('central', $all_profile);
});
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'AllForAll-' . run_id()]]]);
LayoutRepository::save('central', $all_profile, ['sectors' => [['id' => 'tools', 'label' => 'AllForProfile-' . run_id()]]]);
LayoutRepository::save('central', $all_profile, ['sectors' => [['id' => 'tools', 'label' => 'Own-' . run_id()]]], Cast::int(Session::getLoginUserID()));
ob_start();
$all_file = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&export_all=1', 'GET'))->getContent();
ob_end_clean();
$all_data = json_decode($all_file, true);
check('… with the settings of the plugin', ($all_data['settings']['max_versions'] ?? 0) === LayoutRepository::maxVersions() && ($all_data['settings']['stats'] ?? null) === Stats::enabled());
ob_start();
$own_file = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&export_all=1&own=1', 'GET'))->getContent();
ob_end_clean();
$own_data = json_decode($own_file, true);
$login = Cast::string($_SESSION['glpiname'] ?? '');
check('… with "own": personal settings and favorites of the users', in_array($login, array_column((array) ($own_data['users'] ?? []), 'user'), true) && ($all_data['users'] ?? null) === []);
check('… with "own": also the own menus, with the login of the user', in_array($login, array_column((array) ($own_data['layouts'] ?? []), 'user'), true) && str_contains($own_file, 'Own-' . run_id()));
$rights_before = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
ob_start();
$read_file = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&export_all=1&own=1', 'GET'))->getContent();
ob_end_clean();
$_SESSION['glpiactiveprofile'][Rights::NAME] = $rights_before;
check('… not with the right "Read" alone', !str_contains($read_file, 'Own-' . run_id()));
$by_profile = array_column((array) ($all_data['layouts'] ?? []), null, 'profile');
check('export of all: the layouts for all profiles and of the profiles, profiles by name, no own menus', isset($by_profile[''], $by_profile['All-' . run_id()]) && !str_contains($all_file, 'Own-' . run_id())
    && ($by_profile['All-' . run_id()]['layout']['sectors'][0]['label'] ?? '') === 'AllForProfile-' . run_id());
LayoutRepository::delete('central', $all_profile);
LayoutRepository::delete('central', $all_profile, Cast::int(Session::getLoginUserID()));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Changed-' . run_id()]]]);
$all_data = $own_data;
$all_data['settings']['max_versions'] = 7;
// A profile with an id that means something else here, and personal data of the user
foreach ($all_data['layouts'] as $l => $entry) {
    if (($entry['profile'] ?? '') === 'All-' . run_id() && !isset($entry['user'])) {
        $all_data['layouts'][$l]['profiles_id'] = 999999;
    }
}
$all_viewer = Cast::int(Session::getLoginUserID());
$fav_before = Favorites::load($all_viewer, 'central');
$pref_before = Preferences::get($all_viewer);
foreach ($all_data['users'] as $u => $entry) {
    if (($entry['user'] ?? '') === $login) {
        $all_data['users'][$u]['settings'] = ['favorites_place' => 'usermenu'] + (array) $entry['settings'];
        $all_data['users'][$u]['favorites']['central'] = [['custom' => true, 'id' => 'cfav00001', 'label' => 'Fav-' . run_id(), 'url' => '/front/ticket.php']];
    }
}
$all_data['layouts'][] = ['interface' => 'central', 'profile' => '', 'user' => 'Nobody-' . run_id(), 'layout' => ['sectors' => [['id' => 'tools']]]];
$versions_before = LayoutRepository::maxVersions();
$all_data['layouts'][] = ['interface' => 'central', 'profile' => 'Not-here-' . run_id(), 'layout' => ['sectors' => [['id' => 'tools']]]];
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$import_all = static fn(string $content) => (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import_all', 'layout' => $content]));
$import_all((string) json_encode($all_data));
LayoutRepository::reset();
check('import of all: each layout back at its profile (found by name), the one for all profiles too', (LayoutRepository::find('central', $all_profile)['sectors'][0]['label'] ?? '') === 'AllForProfile-' . run_id()
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'AllForAll-' . run_id());
$import_messages = (string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE);
check('… a profile or user that does not exist here is left out and named', str_contains($import_messages, 'Not-here-' . run_id()) && str_contains($import_messages, 'Nobody-' . run_id()), $import_messages);
check('… own menus back at their user, settings taken over', (LayoutRepository::find('central', $all_profile, Cast::int(Session::getLoginUserID()))['sectors'][0]['label'] ?? '') === 'Own-' . run_id() && LayoutRepository::maxVersions() === 7);
check('… personal settings and favorites back at their user', Preferences::get($all_viewer)['favorites_place'] === 'usermenu' && in_array('Fav-' . run_id(), array_column(Favorites::load($all_viewer, 'central'), 'label'), true));
Preferences::save($all_viewer, $pref_before);
Favorites::store($all_viewer, 'central', $fav_before);
LayoutRepository::setMaxVersions($versions_before);
LayoutRepository::delete('central', $all_profile, Cast::int(Session::getLoginUserID()));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$import_all('{"layout":{"sectors":[]}}');
check('… a file of one layout is refused, nothing changed', str_contains((string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT']), 'nothing was imported') || str_contains((string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT']), 'importiert')
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'AllForAll-' . run_id());
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
// Several profiles of the same name: not guessed; imported with the choice of the user
$twin = (int) (new Profile())->add(['name' => 'All-' . run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($twin): void {
    (new Profile())->delete(['id' => $twin], true);
    LayoutRepository::delete('central', $twin);
});
LayoutRepository::delete('central', $all_profile);
$twin_file = ['layouts' => [['interface' => 'central', 'profiles_id' => 999999, 'profile' => 'All-' . run_id(), 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Twin-' . run_id()]]]]]];
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$import_all((string) json_encode($twin_file));
LayoutRepository::reset();
$twin_messages = (string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE);
check('several profiles of the same name: not imported, named with their ids', LayoutRepository::find('central', $all_profile) === null && LayoutRepository::find('central', $twin) === null
    && str_contains($twin_messages, (string) $all_profile) && str_contains($twin_messages, (string) $twin), $twin_messages);
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$choose = static fn(array $choices) => (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import_all', 'layout' => json_encode($twin_file), 'import_choices' => json_encode($choices)]));
$choose([0 => 123456789]);
LayoutRepository::reset();
check('… a choice that is not one of them does not count', LayoutRepository::find('central', 123456789) === null && LayoutRepository::find('central', $twin) === null);
$choose([0 => $twin]);
LayoutRepository::reset();
check('… imported into the profile chosen', (LayoutRepository::find('central', $twin)['sectors'][0]['label'] ?? '') === 'Twin-' . run_id() && LayoutRepository::find('central', $all_profile) === null);
// Names from the file go into the messages escaped (GLPI shows them as HTML)
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$import_all((string) json_encode(['layouts' => [['interface' => 'central', 'profile' => '<b>Markup-' . run_id() . '</b>', 'layout' => ['sectors' => [['id' => 'tools']]]],
    ['interface' => 'central', 'profile' => '', 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Betriebssystem(e) eval(uation)']]]]]]));
LayoutRepository::reset();
$markup_messages = (string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE);
check('… names of the file in the messages escaped', str_contains($markup_messages, '&lt;b&gt;Markup-' . run_id()) && !str_contains($markup_messages, '<b>Markup-'), $markup_messages);
check('… harmless names with "system(" or "eval(" are no code: imported', (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Betriebssystem(e) eval(uation)', $markup_messages);
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$import_all((string) json_encode(['layouts' => [['interface' => 'central', 'profile' => '', 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'x<script>alert(1)</script>']]]]]]));
LayoutRepository::reset();
check('… markup with code in a text: refused as a whole', str_contains((string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT']), 'JavaScript')
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Betriebssystem(e) eval(uation)');
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
LayoutRepository::delete('central', 0);
LayoutRepository::delete('central', $all_profile);

section('Synchronisation between installations');
$sync_before = Sync::settings();
$sync_hash   = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash'])['sync_hash'] ?? '';
check('off by default: hands out nothing, with any key', !Sync::accepts('') && !Sync::accepts('abc') || $sync_before['role'] !== 'off');
check('saved: fetching needs an address and a key', Sync::save('target', 'not an address', 'k') !== '' && Sync::save('target', 'https://glpi.example.org/', '') !== '' && Sync::save('nonsense', '', '') !== '');
check('source: a key is made, stored encrypted', Sync::save('source', '', '') === '' && strlen(Sync::settings()['key']) === 64
    && !str_contains((string) json_encode(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_key'])), Sync::settings()['key']));
$sync_key = Sync::settings()['key'];
check('… hands out only with this key', Sync::accepts($sync_key) && !Sync::accepts('') && !Sync::accepts($sync_key . 'x'));
$serve = static fn(string $key) => (new SyncController())->serve(Request::create('/plugins/menumanager/sync', 'GET', [], [], [], ['HTTP_X_MENU_MANAGER_KEY' => $key]));
check('address: 403 with a wrong key, no layouts in the answer', $serve('wrong')->getStatusCode() === 403 && !str_contains((string) $serve('wrong')->getContent(), 'layouts'));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Sync-' . run_id()]]]);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Sync-Own-' . run_id()]]], Cast::int(Session::getLoginUserID()));
$sync_body = (string) $serve($sync_key)->getContent();
check('… with the key: the layouts and settings, no own menus', str_contains($sync_body, 'Sync-' . run_id()) && str_contains($sync_body, 'max_versions') && !str_contains($sync_body, 'Sync-Own-' . run_id()));
LayoutRepository::delete('central', 0, Cast::int(Session::getLoginUserID()));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Local-' . run_id()]]]);
Sync::save('target', 'https://glpi.example.org/', $sync_key);
check('fetching: the address without its last slash', Sync::settings()['url'] === 'https://glpi.example.org');
$sync_session = $_SESSION;
$_SESSION = [];
$sync_first = Sync::pull(static fn(string $url, string $key): string => $url === 'https://glpi.example.org' && $key === $sync_key ? $sync_body : '');
$_SESSION = $sync_session;
LayoutRepository::reset();
check('… imported without a session (automatic action)', $sync_first['status'] === 'ok' && $sync_first['imported'] >= 1 && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Sync-' . run_id(), (string) json_encode($sync_first));
$versions_now = count(LayoutRepository::getVersions('central', 0));
$later = (string) json_encode(['exported' => 'later'] + (array) json_decode($sync_body, true));
check('… the same file again: nothing done, no new version (the time of the export does not count)', Sync::pull(static fn(): string => $later)['status'] === 'unchanged' && count(LayoutRepository::getVersions('central', 0)) === $versions_now);
check('… unreachable source: an error, kept for the editor', Sync::pull(static function (): string {
    throw new RuntimeException('no route');
})['status'] === 'error' && str_contains((string) json_encode(Sync::settings()['last']), 'no route'));
$refused = Sync::pull(static function (): string {
    throw new ClientException('forbidden', new GuzzleHttp\Psr7\Request('GET', '/'), new Response(403));
});
check('… a refused key: says so, not "not reachable"', $refused['status'] === 'error' && !str_contains($refused['message'], 'reached') && !str_contains($refused['message'], 'erreichbar'), $refused['message']);
check('… an answer that is no file: an error', Sync::pull(static fn(): string => '<html>')['status'] === 'error');
// Keys entered by hand: at least Sync::KEY_MIN_LENGTH characters, the editor marks the key field
$short_key = str_repeat('k', Sync::KEY_MIN_LENGTH - 1);
check('… a key shorter than ' . Sync::KEY_MIN_LENGTH . ' characters refused (source and target), nothing saved', str_contains(Sync::save('source', '', $short_key), (string) Sync::KEY_MIN_LENGTH)
    && Sync::save('target', 'https://glpi.example.org', $short_key) !== '' && Sync::settings()['key'] === $sync_key && Sync::save('target', 'https://glpi.example.org', $short_key . 'k') === '');
$short_answer = json_decode((string) (new SyncController())->settings(Request::create('/plugins/menumanager/syncsettings', 'POST', ['operation' => 'save', 'role' => 'source', 'key' => $short_key]))->getContent(), true);
check('… the answer names the field of the error', ($short_answer['field'] ?? '') === 'key' && ($short_answer['error'] ?? '') !== '', (string) json_encode($short_answer));
Sync::save('target', 'https://glpi.example.org', $sync_key);
// Redirects are not followed (the key would go along); GLPI's proxy with its user and password
$sync_requests = [];
$mock_client = static function (array $answers) use (&$sync_requests): Client {
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($sync_requests));

    return new Client(['handler' => $stack]);
};
try {
    Sync::fetch('https://glpi.example.org', $sync_key, $mock_client([new Response(301, ['Location' => 'http://other.example.org/x']), new Response(200, [], '{"layouts":[]}')]));
    $redirect_error = '';
} catch (UnexpectedValueException $error) {
    $redirect_error = $error->getMessage();
}
check('… a redirect: not followed (one request only), an error naming the new address', count($sync_requests) === 1 && str_contains($redirect_error, 'http://other.example.org/x'), $redirect_error);
// An answer larger than Sync::MAX_ANSWER_BYTES: refused while it is read (a stream that keeps
// sending, so the test itself never holds more than the limit plus one piece)
$sent = 0;
$endless = new PumpStream(static function (int $length) use (&$sent): string {
    $sent += $length;

    return str_repeat(' ', $length);
});
try {
    Sync::fetch('https://glpi.example.org', $sync_key, $mock_client([new Response(200, [], $endless)]));
    $large_error = '';
} catch (UnexpectedValueException $error) {
    $large_error = $error->getMessage();
}
check('… an answer larger than ' . intdiv(Sync::MAX_ANSWER_BYTES, 1048576) . ' MB: refused while it is read', $large_error !== '' && $sent <= Sync::MAX_ANSWER_BYTES + 2 * 1048576, $large_error . ' / ' . $sent);
check('… an error answer of the source: only its status, not the start of the page', !str_contains(Sync::pull(static function (): string {
    throw new ServerException('Server error: secret-internal-page', new GuzzleHttp\Psr7\Request('GET', '/'), new Response(500, [], 'secret-internal-page'));
})['message'], 'secret-internal-page'));
$proxy_before = [$CFG_GLPI['proxy_name'] ?? '', $CFG_GLPI['proxy_port'] ?? '', $CFG_GLPI['proxy_user'] ?? '', $CFG_GLPI['proxy_passwd'] ?? ''];
[$CFG_GLPI['proxy_name'], $CFG_GLPI['proxy_port'], $CFG_GLPI['proxy_user'], $CFG_GLPI['proxy_passwd']] = ['proxy.example.org', 3128, 'pr oxy', (new GLPIKey())->encrypt('p@ss')];
$proxy_options = Sync::requestOptions($sync_key);
[$CFG_GLPI['proxy_name'], $CFG_GLPI['proxy_port'], $CFG_GLPI['proxy_user'], $CFG_GLPI['proxy_passwd']] = $proxy_before;
check('… GLPI\'s proxy with its user and password (decrypted, encoded), no redirects', ($proxy_options['proxy'] ?? '') === 'http://pr%20oxy:p%40ss@proxy.example.org:3128'
    && ($proxy_options['allow_redirects'] ?? true) === false, (string) json_encode($proxy_options));
// Own menus, favorites and personal settings are never synchronised, even if the source sends them
$sync_login  = Cast::string($_SESSION['glpiname'] ?? '');
$sync_viewer = Cast::int(Session::getLoginUserID());
$sync_prefs  = Preferences::get($sync_viewer);
$personal_file = (string) json_encode(['layouts' => [
    ['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Shared-' . run_id()]]]],
    ['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'users_id' => $sync_viewer, 'user' => $sync_login, 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Personal-' . run_id()]]]],
], 'users' => [['users_id' => $sync_viewer, 'user' => $sync_login, 'settings' => ['favorites_place' => $sync_prefs['favorites_place'] === 'footer' ? 'glpi' : 'footer'] + $sync_prefs, 'favorites' => []]]]);
$personal_result = Sync::apply($personal_file);
LayoutRepository::reset();
check('… own menus and personal settings in the answer of the source are left out', $personal_result['imported'] === 1 && LayoutRepository::find('central', 0, $sync_viewer) === null
    && Preferences::get($sync_viewer)['favorites_place'] === $sync_prefs['favorites_place'] && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Shared-' . run_id(), (string) json_encode($personal_result));
// Layouts that came from the source are read-only here (Sync::isLocked()): saving refused by the
// server with the reason, the editor gets the reason; own menus and other layouts stay free
$locked_before = LayoutRepository::find('central', 0);
$controller->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'tools', 'label' => 'Changed-' . run_id()]]])]));
LayoutRepository::reset();
check('synchronised layout: locked, saving it here refused, own menus not locked', Sync::isLocked('central', 0) && !Sync::isLocked('central', 0, $sync_viewer)
    && LayoutRepository::find('central', 0) == $locked_before && str_contains(Sync::lockMessage(), 'glpi.example.org'));
check('… the editor gets the reason (shown locked)', str_contains($editor_html('central'), '"sync_locked":"') && str_contains($editor_html('central'), 'id="mm-sync-locked"'));
// Deleted at the source: only with the option, not own menus, not with an unclear profile
$delete_profile = (int) (new Profile())->add(['name' => 'Delete-' . run_id(), 'interface' => 'central']);
LayoutRepository::save('central', $delete_profile, ['sectors' => [['id' => 'tools', 'label' => 'Gone-' . run_id()]]]);
$delete_own = Cast::int(Session::getLoginUserID());
LayoutRepository::save('central', $delete_profile, ['sectors' => [['id' => 'tools', 'label' => 'Own-' . run_id()]]], $delete_own);
$delete_file = static fn(string $label): string => (string) json_encode(['layouts' => [['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => ['sectors' => [['id' => 'tools', 'label' => $label]]]]]]);
Sync::apply($delete_file('Keep-' . run_id()));
LayoutRepository::reset();
check('without the option: layouts deleted at the source stay', LayoutRepository::find('central', $delete_profile) !== null);
// … but a layout the synchronisation brought here and the source reset (deleted) since: deleted
// here too, also without the option (remembered in "sync_imported"); the own menu stays
$reset_file = static fn(bool $with_profile): string => (string) json_encode(['layouts' => array_merge(
    [['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Kept-' . run_id()]]]]],
    $with_profile ? [['interface' => 'central', 'profiles_id' => $delete_profile, 'profile' => 'Delete-' . run_id(), 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Synced-' . run_id()]]]]] : [],
)]);
Sync::apply($reset_file(true));
LayoutRepository::reset();
$reset_synced = (LayoutRepository::find('central', $delete_profile)['sectors'][0]['label'] ?? '') === 'Synced-' . run_id();
$reset_result = Sync::apply($reset_file(false));
LayoutRepository::reset();
check('… but one brought by the synchronisation and reset at the source since: deleted here too, the own menu stays', $reset_synced && LayoutRepository::find('central', $delete_profile) === null
    && LayoutRepository::find('central', $delete_profile, $delete_own) !== null && str_contains($reset_result['message'], '1 '), (string) json_encode($reset_result));
LayoutRepository::save('central', $delete_profile, ['sectors' => [['id' => 'tools', 'label' => 'Gone-' . run_id()]]]);
Sync::save('target', 'https://glpi.example.org', $sync_key, false, true);
$deleting = Sync::apply($delete_file('Delete-' . run_id()));
LayoutRepository::reset();
check('with the option: deleted, named, the own menu and the versions stay', LayoutRepository::find('central', $delete_profile) === null && str_contains($deleting['message'], '1 ')
    && LayoutRepository::find('central', $delete_profile, $delete_own) !== null && LayoutRepository::find('central', 0) !== null, (string) json_encode($deleting));
LayoutRepository::delete('central', $delete_profile, $delete_own);
(new Profile())->delete(['id' => $delete_profile], true);
check('… the automatic action registered', (new CronTask())->getFromDBbyName(Sync::class, 'sync'));
// A source without layouts: a valid answer, mirrored with the option "delete"
$empty_source = Sync::apply((string) json_encode(['layouts' => [], 'settings' => ['max_versions' => LayoutRepository::maxVersions()]]));
LayoutRepository::reset();
check('… a source without layouts: no error, the layouts here deleted with the option', $empty_source['status'] === 'ok' && LayoutRepository::find('central', 0) === null, (string) json_encode($empty_source));
// The settings in the editor: only with the right to reset everything
$sync_post = static fn(array $post) => json_decode((string) (new SyncController())->settings(Request::create('/plugins/menumanager/syncsettings', 'POST', $post))->getContent(), true);
check('settings: a new key (not saved yet), 64 characters', strlen((string) ($sync_post(['operation' => 'key'])['key'] ?? '')) === 64 && Sync::settings()['key'] === $sync_key);
check('… saved, or the reason why not', ($sync_post(['operation' => 'save', 'role' => 'target', 'url' => 'nothing', 'key' => 'k'])['error'] ?? '') !== ''
    && ($sync_post(['operation' => 'save', 'role' => 'target', 'url' => 'https://other.example.org', 'key' => $sync_key])['settings']['url'] ?? '') === 'https://other.example.org');
check('… self-signed certificates only if asked for', Sync::settings()['insecure'] === false
    && ($sync_post(['operation' => 'save', 'role' => 'target', 'url' => 'https://other.example.org', 'key' => $sync_key, 'insecure' => '1'])['settings']['insecure'] ?? false) === true);
check('… "Fetch now" gives the result (here: not reachable)', ($sync_post(['operation' => 'pull', 'x' => '1'])['result']['status'] ?? '') === 'error');
try {
    (new SyncController())->settings(Request::create('/plugins/menumanager/syncsettings', 'GET'));
    $sync_get = false;
} catch (MethodNotAllowedHttpException) {
    $sync_get = true;
}
check('… only by POST', $sync_get);
$sync_right = $_SESSION['glpiactiveprofile'][Rights::NAME];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
try {
    (new SyncController())->settings(Request::create('/plugins/menumanager/syncsettings', 'POST', ['operation' => 'key']));
    $sync_denied = false;
} catch (AccessDeniedHttpException) {
    $sync_denied = true;
}
$_SESSION['glpiactiveprofile'][Rights::NAME] = $sync_right;
check('… not without the right', $sync_denied);
Sync::save($sync_before['role'], $sync_before['url'], $sync_before['key']);
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash' => $sync_hash, 'sync_last' => '']);
CronTask::unregister('menumanager');
LayoutRepository::delete('central', 0);

section('Rights and profiles in export, import and synchronisation');
$rp_viewer = Cast::int(Session::getLoginUserID());
$rp_login  = Cast::string($_SESSION['glpiname'] ?? '');
$rp_name   = run_id() . '-rp';
// Another user with an own menu and personal settings, and a private saved search of theirs; a
// public search of the logged-in user with another name (it must never stand for a private one)
$rp_other = (int) (new User())->add(['name' => $rp_name, 'firstname' => 'Ann', 'realname' => 'Other-' . run_id(), '_profiles_id' => 0]);
$rp_search = (int) (new SavedSearch())->add(['name' => 'Private-' . run_id(), 'type' => SavedSearch::SEARCH, 'itemtype' => 'Ticket', 'users_id' => $rp_other,
    'is_private' => 1, 'entities_id' => 0, 'is_recursive' => 1, 'url' => '/front/ticket.php']);
$rp_public = (int) (new SavedSearch())->add(['name' => 'Shared-' . run_id(), 'type' => SavedSearch::SEARCH, 'itemtype' => 'Ticket', 'users_id' => $rp_viewer,
    'is_private' => 0, 'entities_id' => 0, 'is_recursive' => 1, 'url' => '/front/ticket.php']);
on_cleanup(static function () use ($rp_other, $rp_search, $rp_public): void {
    (new SavedSearch())->delete(['id' => $rp_search], true);
    (new SavedSearch())->delete(['id' => $rp_public], true);
    $user = new User();
    if ($user->getFromDB($rp_other)) {
        $user->delete(['id' => $rp_other], true);
    }
});
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'crp00001', 'custom' => true, 'label' => 'Other-' . run_id(), 'entries' => [
    ['custom' => true, 'id' => 'crp00002', 'label' => 'Private search', 'url' => '/front/savedsearch.php?action=load&id=' . $rp_search],
]]]], $rp_other);
Preferences::save($rp_other, ['enter' => 'apply_save']);
$rp_export = static function (bool $own): array {
    ob_start();
    $content = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central&export_all=1' . ($own ? '&own=1' : ''), 'GET'))->getContent();
    ob_end_clean();

    return (array) json_decode($content, true);
};
$rp_with  = $rp_export(true);
$rp_entry = array_values(array_filter((array) ($rp_with['layouts'] ?? []), static fn(mixed $entry): bool => is_array($entry) && ($entry['user'] ?? '') === $rp_name))[0] ?? null;
check('export with own menus (right to reset everything): also those of other users, named with first and last name', is_array($rp_entry) && ($rp_entry['firstname'] ?? '') === 'Ann'
    && ($rp_entry['realname'] ?? '') === 'Other-' . run_id() && in_array($rp_name, array_column((array) ($rp_with['users'] ?? []), 'user'), true), (string) json_encode($rp_entry));
check('… the private saved search of the owner named and marked private', ($rp_entry['references']['searches'][$rp_search]['private'] ?? false) === true
    && ($rp_entry['references']['searches'][$rp_search]['name'] ?? '') === 'Private-' . run_id(), (string) json_encode($rp_entry['references'] ?? null));
$rp_config = $_SESSION['glpiactiveprofile']['config'];
$_SESSION['glpiactiveprofile']['config'] = READ;
$rp_without = $rp_export(true);
$rp_html = $editor_html('central');
$_SESSION['glpiactiveprofile']['config'] = $rp_config;
check('… without the right to change GLPI\'s configuration: own menus and settings of other users left out', !str_contains((string) json_encode($rp_without), $rp_name));
check('… and the editor does not offer "with own menus" then', !str_contains($rp_html, 'id="mm-export-own"') && str_contains($rp_html, '"can_own_menus":false')
    && str_contains($editor_html('central'), 'id="mm-export-own"') && str_contains($editor_html('central'), '"can_own_menus":true'));
check('the editor gets the profiles per interface (for the choice among several of a name)', str_contains($editor_html('central'), '"profile_names":{"central":{'));

// Import of another user's own menu and settings: only with the same right
$rp_users = array_values(array_filter((array) ($rp_with['users'] ?? []), static fn(mixed $entry): bool => is_array($entry) && ($entry['user'] ?? '') === $rp_name));
$rp_file  = ['layouts' => [$rp_entry], 'users' => $rp_users];
LayoutRepository::delete('central', 0, $rp_other);
Preferences::save($rp_other, []);
$_SESSION['glpiactiveprofile']['config'] = READ;
$rp_denied = ConfigController::importAllData((string) json_encode($rp_file));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import_all', 'layout' => json_encode($rp_file)]));
$_SESSION['glpiactiveprofile']['config'] = $rp_config;
LayoutRepository::reset();
check('import without the right to change GLPI\'s configuration: another user\'s own menu and settings not taken over, reported', LayoutRepository::find('central', 0, $rp_other) === null
    && Preferences::get($rp_other)['enter'] === 'apply' && $rp_denied['not_allowed'] === [$rp_name, $rp_name]
    && str_contains((string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE), $rp_name), (string) json_encode($rp_denied));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$rp_allowed = ConfigController::importAllData((string) json_encode($rp_file));
LayoutRepository::reset();
$rp_imported = LayoutRepository::find('central', 0, $rp_other);
check('… with it: taken over', $rp_allowed['imported'] === 1 && $rp_imported !== null && Preferences::get($rp_other)['enter'] === 'apply_save', (string) json_encode($rp_allowed));
check('… the owner\'s private saved search found again', ($rp_imported['sectors'][0]['entries'][0]['url'] ?? '') === '/front/savedsearch.php?action=load&id=' . $rp_search
    && !($rp_imported['sectors'][0]['entries'][0]['hidden'] ?? true), (string) json_encode($rp_imported));
// A private search of the file only somebody else's public search here has the name of: hidden
$rp_moved = $rp_entry;
$rp_moved['layout']['sectors'][0]['entries'][0]['url'] = '/front/savedsearch.php?action=load&id=999999999';
$rp_moved['references']['searches'] = [999999999 => ['name' => 'Shared-' . run_id(), 'itemtype' => 'Ticket', 'private' => true]];
$rp_hidden = ConfigController::importAllData((string) json_encode(['layouts' => [$rp_moved]]));
LayoutRepository::reset();
check('… a private search only another user\'s public search has the name of here: hidden and reported, not taken', (LayoutRepository::find('central', 0, $rp_other)['sectors'][0]['entries'][0]['hidden'] ?? false) === true
    && !str_contains((string) json_encode(LayoutRepository::find('central', 0, $rp_other)), 'id=' . $rp_public) && in_array('Private search', $rp_hidden['hidden'], true), (string) json_encode($rp_hidden));
// The login exists here for a different person, or the user is in GLPI's trash: not taken over
$rp_person = ['firstname' => 'Bob', 'realname' => 'Someone else', 'email' => 'bob@example.org'] + $rp_entry;
LayoutRepository::delete('central', 0, $rp_other);
$rp_different = ConfigController::importAllData((string) json_encode(['layouts' => [$rp_person]]));
LayoutRepository::reset();
check('a login of a different person here (first name, last name and e-mail differ): not imported, reported', LayoutRepository::find('central', 0, $rp_other) === null
    && $rp_different['other_person'] === [$rp_name], (string) json_encode($rp_different));
$rp_anonymous = $rp_entry;
unset($rp_anonymous['firstname'], $rp_anonymous['realname'], $rp_anonymous['email']);
$rp_same = ConfigController::importAllData((string) json_encode(['layouts' => [['realname' => ' other-' . run_id() . ' ', 'firstname' => 'Bob'] + $rp_entry, $rp_anonymous]]));
check('… one of them the same (case and spaces ignored), or a file without names: imported', $rp_same['imported'] === 2 && $rp_same['other_person'] === [], (string) json_encode($rp_same));
$DB->update(User::getTable(), ['is_deleted' => 1], ['id' => $rp_other]);
LayoutRepository::delete('central', 0, $rp_other);
$rp_trashed = ConfigController::importAllData((string) json_encode(['layouts' => [$rp_entry]]));
$DB->update(User::getTable(), ['is_deleted' => 0], ['id' => $rp_other]);
LayoutRepository::reset();
check('… a user in GLPI\'s trash: not imported, reported as missing', LayoutRepository::find('central', 0, $rp_other) === null && $rp_trashed['skipped'] === [$rp_name], (string) json_encode($rp_trashed));

// Profiles only among those of the layout's interface; a section limited to a profile not found
// is hidden and keeps its name
$rp_help = (int) (new Profile())->add(['name' => 'Iface-' . run_id(), 'interface' => 'helpdesk']);
on_cleanup(static function () use ($rp_help): void {
    (new Profile())->delete(['id' => $rp_help], true);
    LayoutRepository::delete('helpdesk', $rp_help);
});
$rp_none = ['profiles' => [], 'searches' => [], 'targets' => []];
$rp_iface = ConfigController::importAllData((string) json_encode(['layouts' => [
    ['interface' => 'central', 'profiles_id' => $rp_help, 'profile' => 'Iface-' . run_id(), 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Iface-' . run_id()]]], 'references' => $rp_none],
    ['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => ['sectors' => [['id' => 'crp00003', 'custom' => true, 'label' => 'Limited-' . run_id(), 'profiles' => [$rp_help]]]],
        'references' => ['profiles' => [$rp_help => 'Iface-' . run_id()]] + $rp_none],
]]));
LayoutRepository::reset();
$rp_all = LayoutRepository::find('central', 0);
check('import of all: a profile of that name only in the other interface – not imported, reported', LayoutRepository::find('central', $rp_help) === null
    && $rp_iface['other_interface'] === ['Iface-' . run_id()] && $rp_iface['skipped'] === [], (string) json_encode($rp_iface));
check('… a section limited to it in a layout of the standard interface: hidden, its profile named in the mark', ($rp_all['sectors'][0]['hidden'] ?? false) === true
    && ($rp_all['sectors'][0]['profiles'] ?? null) === [] && ($rp_all['sectors'][0]['lost_profiles'] ?? null) === ['Iface-' . run_id()], (string) json_encode($rp_all));
// A file of older versions without names of profiles: sections limited to profiles hidden
$rp_unnamed = ConfigController::importAllData((string) json_encode(['layouts' => [['interface' => 'central', 'profiles_id' => 0, 'profile' => '',
    'layout' => ['sectors' => [['id' => 'crp00004', 'custom' => true, 'label' => 'Old-' . run_id(), 'profiles' => [$profile_id]]]]]]]));
LayoutRepository::reset();
check('… a file without names of profiles: a section limited to profiles hidden (its id kept), reported', (LayoutRepository::find('central', 0)['sectors'][0]['hidden'] ?? false) === true
    && (LayoutRepository::find('central', 0)['sectors'][0]['profiles'] ?? null) === [$profile_id] && $rp_unnamed['unnamed'] === ['Old-' . run_id()], (string) json_encode($rp_unnamed));
// One layout of the other interface: refused
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode(['interface' => 'helpdesk', 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Wrong-' . run_id()]]]])]));
LayoutRepository::reset();
$rp_messages = (string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE);
check('import of one layout of the other interface: refused, the interfaces named', !str_contains((string) json_encode(LayoutRepository::find('central', 0)), 'Wrong-' . run_id())
    && str_contains($rp_messages, htmlspecialchars(Profile::getInterfaces()['helpdesk'], ENT_QUOTES)), $rp_messages);
// Logins of "only for / not for these users" that do not exist here: kept, named
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$rp_ghost = mb_strtolower('ghost-' . run_id());
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import_all', 'layout' => json_encode(['layouts' => [
    ['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => ['sectors' => [['id' => 'crp00005', 'custom' => true, 'label' => 'Logins-' . run_id(), 'users' => [$rp_ghost, $rp_login]]]], 'references' => $rp_none],
]])]));
LayoutRepository::reset();
$rp_messages = (string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'], JSON_UNESCAPED_UNICODE);
// (the logins are listed sorted: the existing one would follow the unknown one after a comma)
check('logins of the limits unknown here: named after the import (not the existing one), kept in the layout', str_contains($rp_messages, $rp_ghost) && !str_contains($rp_messages, $rp_ghost . ', ')
    && in_array($rp_ghost, LayoutRepository::find('central', 0)['sectors'][0]['users'] ?? [], true), $rp_messages);
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

// The own menu without an own layout yet: the layout of the profile as the user sees it
LayoutRepository::delete('central', 0, $rp_viewer);
LayoutRepository::delete('central', $profile_id);
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'crpvis01', 'custom' => true, 'label' => 'Others-' . run_id(), 'users' => ['nobody-x'], 'entries' => [['custom' => true, 'id' => 'crpvis02', 'label' => 'Secret-' . run_id(), 'url' => 'https://example.org/secret']]],
    ['id' => 'crpvis03', 'custom' => true, 'label' => 'Seen-' . run_id(), 'users' => [mb_strtolower($rp_login), mb_strtolower('colleague-' . run_id())]],
]]);
$rp_personal = $editor_html('personal');
ob_start();
$rp_personal_export = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=personal&export=1', 'GET'))->getContent();
ob_end_clean();
foreach (['editor' => $rp_personal, 'export' => $rp_personal_export] as $rp_where => $rp_text) {
    check("own menu not saved yet ($rp_where): the shared layout without what only others see, without other logins", str_contains($rp_text, 'Seen-' . run_id())
        && !str_contains($rp_text, 'Others-' . run_id()) && !str_contains($rp_text, 'Secret-' . run_id()) && !str_contains($rp_text, mb_strtolower('colleague-' . run_id())));
}

// Synchronisation: a profile added here imports the same file again (sync_hash)
$rp_sync = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash', 'sync_last', 'sync_delete']);
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_delete' => '0', 'sync_hash' => '']);
$rp_body = (string) json_encode(['layouts' => [['interface' => 'central', 'profiles_id' => 999999, 'profile' => 'Later-' . run_id(), 'layout' => ['sectors' => [['id' => 'tools', 'label' => 'Later-' . run_id()]]], 'references' => $rp_none]]]);
$rp_first = Sync::apply($rp_body);
check('synchronisation: a layout of a profile not here left out, named', $rp_first['status'] === 'warning' && str_contains($rp_first['message'], 'Later-' . run_id()), (string) json_encode($rp_first));
check('… the same file again: unchanged', Sync::apply($rp_body)['status'] === 'unchanged');
$rp_later = (int) (new Profile())->add(['name' => 'Later-' . run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($rp_later): void {
    (new Profile())->delete(['id' => $rp_later], true);
    LayoutRepository::delete('central', $rp_later);
});
$rp_again = Sync::apply($rp_body);
LayoutRepository::reset();
check('… the profile added here: the same file imported again, the layout now at it', $rp_again['status'] === 'ok' && (LayoutRepository::find('central', $rp_later)['sectors'][0]['label'] ?? '') === 'Later-' . run_id(), (string) json_encode($rp_again));
$rp_logins = Sync::apply((string) json_encode(['layouts' => [['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => ['sectors' => [['id' => 'crp00006', 'custom' => true, 'label' => 'L', 'users' => [$rp_ghost]]]], 'references' => $rp_none]]]));
check('… logins of the limits unknown here: named in the result', $rp_logins['status'] === 'warning' && str_contains($rp_logins['message'], $rp_ghost), (string) json_encode($rp_logins));
// (values that were not stored before are deleted again, not left empty)
foreach (['sync_hash', 'sync_last', 'sync_delete'] as $rp_key) {
    if (array_key_exists($rp_key, $rp_sync)) {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [$rp_key => $rp_sync[$rp_key]]);
    } else {
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [$rp_key]);
    }
}
LayoutRepository::delete('central', 0);
LayoutRepository::delete('central', 0, $rp_other);

section('Deleted profile');
$profile = new Profile();
$new_profile = (int) $profile->add(['name' => run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($new_profile): void {
    $profile = new Profile();
    if ($profile->getFromDB($new_profile)) {
        $profile->delete(['id' => $new_profile], true);
        echo "  purged test profile #$new_profile\n";
    }
});
check('test profile created', $new_profile > 0);
LayoutRepository::save('central', $new_profile, ['sectors' => []]);
check('layout of the test profile stored', LayoutRepository::find('central', $new_profile) !== null);
// The layout for all profiles limits own sections to the profile (only to it, and to it and another)
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'cdelprof1', 'custom' => true, 'label' => 'Only deleted', 'profiles' => [$new_profile]],
    ['id' => 'cdelprof2', 'custom' => true, 'label' => 'Also other', 'profiles' => [$new_profile, $profile_id]],
]]);
$deleted_versions = count(LayoutRepository::getVersions('central', 0));
$profile->delete(['id' => $new_profile], true);
LayoutRepository::reset();
check('layout removed together with the profile', LayoutRepository::find('central', $new_profile) === null);
$after_purge = LayoutRepository::find('central', 0)['sectors'] ?? [];
check(
    '… removed from the limits of the other layouts (a section only for it hidden, not shown to all), no new version',
    ($after_purge[0]['profiles'] ?? null) === [] && ($after_purge[0]['hidden'] ?? false) === true && ($after_purge[1]['profiles'] ?? null) === [$profile_id]
    && !($after_purge[1]['hidden'] ?? true) && count(LayoutRepository::getVersions('central', 0)) === $deleted_versions,
    (string) json_encode($after_purge),
);
LayoutRepository::delete('central', 0);

section('Reset everything');
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Reset-' . run_id()]]]);
LayoutRepository::save('central', $profile_id, ['sectors' => [['id' => 'assets', 'label' => 'Reset-' . run_id()]]]);
LayoutRepository::save('central', 0, ['sectors' => []], $user_id);
Favorites::store($user_id, 'central', Favorites::add([], '/front/computer.php', 'Computers'));
Preferences::save($user_id, ['enter' => 'apply', 'hiding_hint' => 'hide']);
LayoutRepository::setMaxVersions(9);
appearance_set(['logo' => 'hidden', 'bg' => '#123456', 'font' => 16]);
check('editor offers "Reset everything" (rights to change layouts and the configuration)', SettingsController::canReset() && str_contains($editor_html('central'), 'id="mm-reset-all"'));
$config_right = $_SESSION['glpiactiveprofile']['config'];
$_SESSION['glpiactiveprofile']['config'] = READ;
check('… not without the right to change GLPI\'s configuration', !SettingsController::canReset() && !str_contains($editor_html('central'), 'id="mm-reset-all"'));
try {
    $settings->reset(Request::create('/plugins/menumanager/reset', 'POST'));
    check('… and denied', false);
} catch (AccessDeniedHttpException) {
    check('… and denied', true);
}
$_SESSION['glpiactiveprofile']['config'] = $config_right;
// (the editor shows the layout for all profiles in GLPI meanwhile: the appearance is looked up in the own menu)
check('… nothing changed then', LayoutRepository::find('central', 0) !== null && (LayoutRepository::findAppearance('central', $profile_id, $user_id)['settings']['bg'] ?? '') === '#123456');
try {
    $settings->reset(Request::create('/plugins/menumanager/reset', 'GET'));
    check('only POST', false);
} catch (MethodNotAllowedHttpException) {
    check('only POST', true);
}
// The backup cannot be written (a folder in the place of the file): nothing is deleted, the reason is given
Backup::discard();
@mkdir(Backup::path(), 0o755, true);
$failed_reset = $settings->reset(Request::create('/plugins/menumanager/reset', 'POST'));
@rmdir(Backup::path());
LayoutRepository::reset();
check('… the backup cannot be written: 500 with the reason, nothing deleted', $failed_reset->getStatusCode() === 500
    && str_contains((string) (json_decode((string) $failed_reset->getContent(), true)['error'] ?? ''), 'nothing was deleted') && LayoutRepository::find('central', 0) !== null
    && LayoutRepository::maxVersions() === 9, (string) $failed_reset->getContent());
// An older backup is kept as the previous one; the last synchronised file is forgotten
file_put_contents(Backup::path(), '{"plugin":"menumanager","tables":{},"date":"2026-01-02 00:00:00"}');
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash' => 'before-reset']);
$response = $settings->reset(Request::create('/plugins/menumanager/reset', 'POST'));
LayoutRepository::reset();
$init_plugin();
check('… the backup before kept as backup-previous.json, the synchronisation imports again', str_contains((string) @file_get_contents(Backup::previousPath()), '2026-01-02 00:00:00')
    && (Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash'])['sync_hash'] ?? '') === '');
@unlink(Backup::previousPath());
check('reset: answered', (json_decode((string) $response->getContent(), true)['reset'] ?? false) === true);
check('… all layouts, own menus and versions deleted', (int) $DB->request(['COUNT' => 'c', 'FROM' => LayoutRepository::TABLE])->current()['c'] === 0
    && (int) $DB->request(['COUNT' => 'c', 'FROM' => LayoutRepository::VERSIONS_TABLE])->current()['c'] === 0);
check('… favorites and settings of all users deleted', Favorites::load($user_id, 'central') === [] && Preferences::get($user_id) === Preferences::sanitize(null));
check('… the hint about hiding shown again (it had been hidden)', str_contains($editor_html('central'), 'id="mm-hiding-hint"'));
check('… number of versions and appearance back to the defaults', LayoutRepository::maxVersions() === LayoutRepository::MAX_VERSIONS
    && Appearance::effective() === Appearance::defaults());
check('… the plugin and the rights of the profiles stay', Plugin::isPluginActive('menumanager') && Rights::canUpdate());
check('… GLPI\'s menu again', LayoutRepository::findEffective('central', $profile_id) === null && !str_contains(page_header('assets', 'computer'), 'appearance.css'));
check('… a backup was made before (reason "reset")', (Backup::info()['reason'] ?? '') === 'reset' && (Backup::info()['layouts'] ?? 0) >= 3, json_encode(Backup::info()));
// Written piece by piece: still one valid JSON file; what it holds also in backup-info.json, which
// the editor reads instead of the backup
$backup_file = json_decode((string) @file_get_contents(Backup::path()), true);
$backup_info = json_decode((string) @file_get_contents(Backup::infoPath()), true);
check('… the backup is valid JSON (tables, settings, rights, images), its summary in a small file of its own', is_array($backup_file) && ($backup_file['plugin'] ?? '') === 'menumanager'
    && count($backup_file['tables'][LayoutRepository::TABLE] ?? []) === (Backup::info()['layouts'] ?? -1) && is_array($backup_file['config'] ?? null) && is_array($backup_file['images'] ?? null)
    && is_array($backup_info) && ($backup_info['size'] ?? 0) === filesize(Backup::path()) && ($backup_info['reason'] ?? '') === 'reset');

section('Images of imported files: the limits of uploads');
// A PNG whose header claims 20000 × 20000 pixels (too many to decode), and a valid small one
$png_chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$huge_png  = "\x89PNG\r\n\x1a\n" . $png_chunk('IHDR', pack('NNCCCCC', 20000, 20000, 8, 6, 0, 0, 0)) . $png_chunk('IDAT', (string) gzcompress('x')) . $png_chunk('IEND', '');
$small_png = (string) file_get_contents($image_file(null));
Appearance::importImages([sha1($huge_png) . '.png' => base64_encode($huge_png), sha1($small_png) . '.png' => base64_encode($small_png), sha1('x') . '.png' => base64_encode(str_repeat('x', Appearance::MAX_STORED_IMAGE_BYTES + 1))]);
check('too many pixels or too large: not stored; a valid image: stored', !is_file(Appearance::imagePath(sha1($huge_png) . '.png')) && is_file(Appearance::imagePath(sha1($small_png) . '.png'))
    && !is_file(Appearance::imagePath(sha1('x') . '.png')));
// Such a file in the store (e.g. of an older version): not decoded, counts as transparent
file_put_contents(Appearance::imagePath(sha1($huge_png) . '.png'), $huge_png);
check('… a stored logo too large to decode counts as transparent (no error)', Appearance::logoIsTransparent(sha1($huge_png) . '.png'));
@unlink(Appearance::imagePath(sha1($huge_png) . '.png'));
@unlink(Appearance::imagePath(sha1($small_png) . '.png'));
// More images than Appearance::MAX_IMPORT_IMAGES in one file: only that many are taken, quickly
// (every entry counts, also refused ones; tiny PNGs of different colours, so none is the same)
$many = [];
for ($i = 0; $i < Appearance::MAX_IMPORT_IMAGES + 50; $i++) {
    $pixel = imagecreatetruecolor(1, 1);
    imagesetpixel($pixel, 0, 0, $i);
    ob_start();
    imagepng($pixel);
    // (names of the store: lowercase only, see Appearance::FILE_NAME_REGEX)
    $many['text-' . strtolower(run_id()) . '-' . $i . '.png'] = base64_encode((string) ob_get_clean());
}
$many_start = microtime(true);
$many_map   = Appearance::importImages($many);
$many_time  = microtime(true) - $many_start;
check('… at most ' . Appearance::MAX_IMPORT_IMAGES . ' images per file, in a few seconds', count($many_map) === Appearance::MAX_IMPORT_IMAGES && $many_time < 20, count($many_map) . ' in ' . round($many_time, 1) . ' s');
foreach ($many_map as $many_name) {
    @unlink(Appearance::imagePath($many_name));
}

section('Backup on uninstall, restore after a new installation');
Backup::discard();
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Backup-' . run_id()]]]);
LayoutRepository::save('central', 0, ['sectors' => []], $user_id);
Favorites::store($user_id, 'central', Favorites::add([], '/front/computer.php', 'Computers'));
Preferences::save($user_id, ['enter' => 'apply_save']);
LayoutRepository::setMaxVersions(12);
// The appearance of the own menu with an own logo and background image (files of the image store)
$backup_logo = Appearance::storeLogo($image_file(null), '#2f3f64', false, 'Backup Logo.png')['file'];
$backup_logo_hash = $backup_logo !== '' ? sha1_file(Appearance::imagePath($backup_logo)) : '';
$backup_bg   = Appearance::storeBgImage($image_file('jpeg'))['file'];
appearance_set(['logo' => 'custom', 'logo_file' => $backup_logo, 'bg' => '#123456', 'font' => 16, 'side' => 'right', 'panel_bg_image' => 'custom', 'panel_bg_image_file' => $backup_bg]);
// A profile without the right "Update" gets "Own menu" (not a default of the installation)
$own_profile = (int) (new Profile())->add(['name' => 'Backup-' . run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($own_profile): void {
    (new Profile())->delete(['id' => $own_profile], true);
});
$DB->update(ProfileRight::getTable(), ['rights' => Rights::PERSONAL], ['profiles_id' => $own_profile, 'name' => Rights::NAME]);

if (getenv('MENUMANAGER_UNINSTALL_TEST') === '1') {
    // Really uninstall and install the plugin (only on request: it drops the tables of this
    // instance; the bootstrap restores everything, also after a crash – see var/test-state.json)
    require_once dirname(__DIR__, 2) . '/hook.php';
    plugin_menumanager_uninstall();
    check('uninstall: tables dropped, backup file kept', !$DB->tableExists(LayoutRepository::TABLE, false) && is_file(Backup::path()));
    $info = Backup::info();
    check('… backup with layouts, versions and users', ($info['reason'] ?? '') === 'uninstall' && ($info['layouts'] ?? 0) === 2 && ($info['versions'] ?? 0) >= 2 && ($info['users'] ?? 0) >= 1, json_encode($info));
    // The settings of the synchronisation (with the encrypted key) are in the backup, no longer in GLPI's configuration
    check('… settings of the synchronisation removed, kept in the backup', array_filter(array_keys(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT)), static fn(string $key): bool => str_starts_with($key, 'sync_')) === []
        && array_key_exists('sync_role', (array) (json_decode((string) file_get_contents(Backup::path()), true)['config'] ?? [])));
    plugin_menumanager_install();
} else {
    // What uninstalling and installing again do to the data, without dropping the tables
    check('backup made', Backup::create('uninstall'));
    $info = Backup::info();
    check('… with layouts, versions and users', ($info['reason'] ?? '') === 'uninstall' && ($info['layouts'] ?? 0) === 2 && ($info['versions'] ?? 0) >= 2 && ($info['users'] ?? 0) >= 1, json_encode($info));
    LayoutRepository::deleteAll();
    Preferences::deleteAll();
    Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, array_keys(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT)));
    Appearance::reset();
    $DB->update(ProfileRight::getTable(), ['rights' => 0], ['profiles_id' => $own_profile, 'name' => Rights::NAME]);
}
LayoutRepository::reset();
check('new installation: nothing restored by itself (GLPI cannot ask during the installation)', LayoutRepository::find('central', 0) === null && is_file(Backup::path()));
check('… the editor offers the backup', str_contains($editor_html('central'), 'id="mm-backup"') && str_contains($editor_html('central'), 'data-mm-backup="restore"'));
try {
    $settings->backup(Request::create('/plugins/menumanager/backup', 'GET'));
    check('… only POST', false);
} catch (MethodNotAllowedHttpException) {
    check('… only POST', true);
}
$config_right = $_SESSION['glpiactiveprofile']['config'];
$_SESSION['glpiactiveprofile']['config'] = READ;
try {
    $settings->backup(Request::create('/plugins/menumanager/backup', 'POST', ['operation' => 'restore']));
    check('… not without the right to change GLPI\'s configuration', false);
} catch (AccessDeniedHttpException) {
    check('… not without the right to change GLPI\'s configuration', true);
}
check('… and no hint for such users', !str_contains($editor_html('central'), 'id="mm-backup"'));
$_SESSION['glpiactiveprofile']['config'] = $config_right;

$response = $settings->backup(Request::create('/plugins/menumanager/backup', 'POST', ['operation' => 'restore']));
LayoutRepository::reset();
check('restored: layouts and own menu', $response->getStatusCode() === 200 && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Backup-' . run_id() && LayoutRepository::find('central', 0, $user_id) !== null);
check('… favorites and settings of the users', count(Favorites::load($user_id, 'central')) === 1 && Preferences::get($user_id)['enter'] === 'apply_save');
check('… number of versions, appearance with its own logo and background image (image store)', LayoutRepository::maxVersions() === 12 && Appearance::effective()['side'] === 'right' && Appearance::effective()['bg'] === '#123456'
    && Appearance::effective()['logo_file'] === $backup_logo && Appearance::effective()['panel_bg_image_file'] === $backup_bg
    && is_file(Appearance::imagePath($backup_logo)) && sha1_file(Appearance::imagePath($backup_logo)) === $backup_logo_hash && str_starts_with($backup_logo, 'logo-backup-logo'), (string) json_encode(Appearance::effective()));
$right = $DB->request(['SELECT' => ['rights'], 'FROM' => ProfileRight::getTable(), 'WHERE' => ['profiles_id' => $own_profile, 'name' => Rights::NAME]])->current();
check('… rights of the profiles (not the defaults of the installation)', (int) ($right['rights'] ?? 0) === Rights::PERSONAL);
check('… backup file deleted, no hint any more', !is_file(Backup::path()) && !str_contains($editor_html('central'), 'id="mm-backup"'));

// Rows of a profile deleted while the plugin was uninstalled are left out
Backup::create('uninstall');
$backup = json_decode((string) file_get_contents(Backup::path()), true);
$backup['tables'][LayoutRepository::TABLE][] = ['interface' => 'central', 'profiles_id' => 999999999, 'users_id' => 0, 'layout' => '{"sectors":[]}', 'date_mod' => null, 'unknown_column' => 'x'];
// An installation that fetched from a source: its automatic action comes back, the last import is forgotten
$backup['config'] = ['sync_role' => 'target', 'sync_hash' => 'old-hash'] + (array) ($backup['config'] ?? []);
file_put_contents(Backup::path(), json_encode($backup));
CronTask::unregister('menumanager');
Backup::restore();
LayoutRepository::reset();
check('rows of deleted profiles and unknown columns left out', LayoutRepository::find('central', 999999999) === null && LayoutRepository::find('central', 0) !== null);
check('… fetching from a source: the automatic action registered again, the next synchronisation imports again', (new CronTask())->getFromDBbyName(Sync::class, 'sync')
    && (Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash'])['sync_hash'] ?? '') === '');
CronTask::unregister('menumanager');

LayoutRepository::deleteAll();
Preferences::deleteAll();
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, array_keys(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT)));
Appearance::reset();
file_put_contents(Backup::path(), '{"plugin":"menumanager","tables":{},"date":"2026-01-01 00:00:00"}');
check('nothing stored: no backup written, the existing one stays', !Backup::create('uninstall') && (Backup::info()['date'] ?? '') === '2026-01-01 00:00:00');
$settings->backup(Request::create('/plugins/menumanager/backup', 'POST', ['operation' => 'discard']));
check('discarded', !is_file(Backup::path()) && Backup::info() === null);
$response = $settings->backup(Request::create('/plugins/menumanager/backup', 'POST', ['operation' => 'restore']));
check('restore without a backup: 404 with the reason for the user', $response->getStatusCode() === 404
    && str_contains((string) (json_decode((string) $response->getContent(), true)['error'] ?? ''), 'no backup any more'), (string) $response->getContent());
file_put_contents(Backup::path(), '{broken');
check('broken file: no backup', Backup::info() === null && !Backup::restore());
$response = $settings->backup(Request::create('/plugins/menumanager/backup', 'POST', ['operation' => 'restore']));
check('… restoring it: 422, says it cannot be read, the file is kept', $response->getStatusCode() === 422
    && str_contains((string) (json_decode((string) $response->getContent(), true)['error'] ?? ''), 'cannot be read') && is_file(Backup::path()), (string) $response->getContent());
// A row the database refuses (the first row twice: the same id): the reason from the database, nothing changed
Backup::discard();
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Kept-' . run_id()]]]);
Backup::create('uninstall');
$backup = json_decode((string) file_get_contents(Backup::path()), true);
$backup['tables'][LayoutRepository::TABLE][] = $backup['tables'][LayoutRepository::TABLE][0];
file_put_contents(Backup::path(), json_encode($backup));
$response = $settings->backup(Request::create('/plugins/menumanager/backup', 'POST', ['operation' => 'restore']));
LayoutRepository::reset();
check('… a database error: 500 with its reason, the stored data left as it was, the file kept', $response->getStatusCode() === 500
    && str_contains((string) (json_decode((string) $response->getContent(), true)['error'] ?? ''), 'Reason:')
    && (LayoutRepository::find('central', 0)['sectors'][0]['label'] ?? '') === 'Kept-' . run_id() && is_file(Backup::path()), (string) $response->getContent());
check('… the reason names the part that failed', str_contains((string) (json_decode((string) $response->getContent(), true)['error'] ?? ''), LayoutRepository::TABLE), (string) $response->getContent());
Backup::discard();
LayoutRepository::deleteAll();



section('Entries of deactivated plugins');
// A plugin known to GLPI but not active (a row of glpi_plugins made for the test, removed again):
// its entries kept in a layout are marked "Deactivated" in the editor instead of "Not in GLPI's menu"
$fake_plugin = 'mmtestinactive';
$GLOBALS['DB']->delete(Plugin::getTable(), ['directory' => $fake_plugin]);
$GLOBALS['DB']->insert(Plugin::getTable(), ['directory' => $fake_plugin, 'name' => 'Inactive test plugin', 'version' => '1.0.0', 'state' => Plugin::NOTACTIVATED]);
$missing = static fn(string $sector, string $key, bool $available = false): array => ['id' => $sector . '/' . $key, 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [],
    'icon' => '', 'collapse' => false, 'noheader' => false, 'sector' => $sector, 'key' => $key, 'available' => $available];
$inactive = PluginMenu::inactiveEntries(['sectors' => [['id' => 'tools', 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => [
    $missing('tools', 'glpiplugin\\' . $fake_plugin . '\\thing'),
    $missing($fake_plugin, 'anything'),
    $missing('tools', 'plugin' . $fake_plugin . 'oldclass'),
    $missing('tools', 'reminder'),
    $missing('tools', 'glpiplugin\\' . $fake_plugin . '\\shown', true),
]]]]);
$GLOBALS['DB']->delete(Plugin::getTable(), ['directory' => $fake_plugin]);
check(
    'entries missing from GLPI\'s menu of a deactivated plugin (by class, old class name or section) marked, not others or shown ones',
    $inactive['entries'] === ['tools/glpiplugin\\' . $fake_plugin . '\\thing' => $fake_plugin, $fake_plugin . '/anything' => $fake_plugin, 'tools/plugin' . $fake_plugin . 'oldclass' => $fake_plugin]
    && $inactive['names'] === [$fake_plugin => 'Inactive test plugin'],
    json_encode($inactive),
);
check('… the plugin row of the test removed again, nothing marked then', PluginMenu::inactiveEntries(['sectors' => [['id' => 'tools', 'custom' => false, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '',
    'entries' => [$missing('tools', 'glpiplugin\\' . $fake_plugin . '\\thing')]]]])['entries'] === []);
// In the data of the editor
$editor_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'))->getContent();
check('… the editor gets the lists (also empty) and the texts', str_contains($editor_page, '"inactive":{') && str_contains($editor_page, '"inactive_names":{') && str_contains($editor_page, '"plugin_inactive":'));

section('Deactivating another plugin for real');
// At the end: activating a plugin again in the same request leaves GLPI's state of the plugins
// changed for the checks after it
// A real deactivation (and activation again) with another active plugin, if this GLPI has one
$other_plugin = null;
foreach (Plugin::getPlugins() as $plugin_key) {
    if ($plugin_key !== 'menumanager') {
        $other_plugin = $plugin_key;
        break;
    }
}
if ($other_plugin !== null) {
    // The state as stored (GLPI keeps the active plugins of the request in memory)
    $plugin_state = static function (string $key): int {
        $row = new Plugin();

        return $row->getFromDBbyDir($key) ? Cast::int($row->fields['state'] ?? 0) : -1;
    };
    [$status_other, $answer_other] = $deactivate(['plugin' => $other_plugin]);
    $deactivated = $plugin_state($other_plugin) === Plugin::NOTACTIVATED;
    $plugin_row = new Plugin();
    $plugin_row->getFromDBbyDir($other_plugin);
    $plugin_row->activate(Cast::int($plugin_row->fields['id'] ?? 0));
    check('… another plugin (' . $other_plugin . '): deactivated at once (activated again by the test)', $status_other === 200 && ($answer_other['deactivated'] ?? '') === $other_plugin && $deactivated
        && $plugin_state($other_plugin) === Plugin::ACTIVATED, json_encode([$status_other, $answer_other, $deactivated, $plugin_state($other_plugin)]));
}

section('Frontend review fixes');
$front_rights = $_SESSION['glpiactiveprofile'];
// Start page: an entry of GLPI with another page – that page only if the user may open it, the entry
// only if it is in the user's own menu of GLPI
TargetCatalog::reset();
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [['sector' => 'admin', 'key' => 'profile', 'home' => true, 'url' => '/Form/Render/999999999']]]]]);
check('start page: other page of an entry of GLPI the user may not open – GLPI\'s page of the entry instead', MenuHook::homePage() === '/front/profile.php', (string) MenuHook::homePage());
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [['sector' => 'admin', 'key' => 'nosuchentry' . substr(md5(run_id()), 0, 6), 'home' => true, 'url' => '/front/computer.php']]]]]);
check('… an entry not in the user\'s menu of GLPI: no start page, also not its other page', MenuHook::homePage() === null, (string) MenuHook::homePage());

// Descriptions, marks and shortcuts in the page: only of entries the user sees
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'admin', 'entries' => [
        ['sector' => 'admin', 'key' => 'profile', 'description' => 'Shown-' . run_id()],
        ['sector' => 'admin', 'key' => 'user', 'description' => 'Hidden-' . run_id(), 'hidden' => true],
    ]],
    ['id' => 'cfrnt0001', 'custom' => true, 'label' => 'Other profile', 'profiles' => [999999], 'entries' => [
        ['custom' => true, 'id' => 'cfrnt0002', 'label' => 'A', 'url' => '/front/computer.php', 'description' => 'Other profile-' . run_id(), 'shortcut' => 'q'],
    ]],
    ['id' => 'cfrnt0003', 'custom' => true, 'label' => 'Mixed', 'entries' => [
        ['custom' => true, 'id' => 'cfrnt0004', 'label' => 'B', 'url' => '/front/monitor.php', 'tag' => 'Others-' . run_id(), 'users' => ['nobody-' . run_id()]],
        ['custom' => true, 'id' => 'cfrnt0005', 'label' => 'C', 'url' => '/front/printer.php', 'tag' => 'Mine-' . run_id()],
    ]],
    ['id' => 'cfrnt0006', 'custom' => true, 'label' => 'Hidden', 'hidden' => true, 'entries' => [
        ['custom' => true, 'id' => 'cfrnt0007', 'label' => 'D', 'url' => '/front/phone.php', 'description' => 'In a hidden section-' . run_id()],
    ]],
]]);
$front_extras = MenuHook::extras() ?? [];
check('extras: of the entries the user sees', isset($front_extras[MenuRenderer::extraKey('admin/profile')], $front_extras[MenuRenderer::extraKey('cfrnt0005')]), json_encode($front_extras));
check('… not of hidden entries, of sections and entries for others, of hidden sections', !isset($front_extras[MenuRenderer::extraKey('admin/user')])
    && !isset($front_extras[MenuRenderer::extraKey('cfrnt0002')]) && !isset($front_extras[MenuRenderer::extraKey('cfrnt0004')]) && !isset($front_extras[MenuRenderer::extraKey('cfrnt0007')]), json_encode($front_extras));

// Usage statistics: only keys of entries of the menu the user was shown
$front_stats_on = Stats::enabled();
Stats::setEnabled(true);
Stats::reset();
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [['sector' => 'admin', 'key' => 'profile']]]]]);
page_header('admin', 'profile');
$front_key = substr(MenuRenderer::clickKey('admin/profile'), strlen(MenuRenderer::CLICK_CLASS) + 1);
$front_stats = new StatsController();
$front_stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $front_key]));
$front_stats->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => '0badc0de']));
$front_rows = static fn(string $key): int => count($DB->request(['FROM' => Stats::TABLE, 'WHERE' => ['entry_key' => $key]]));
check('statistics: a click on an entry of the menu counted, a made-up key (right format) not stored', $front_rows($front_key) === 1 && $front_rows('0badc0de') === 0
    && Stats::isKnownKey($front_key) && !Stats::isKnownKey('0badc0de'), $front_rows($front_key) . ' / ' . $front_rows('0badc0de'));
Stats::reset();
Stats::setEnabled($front_stats_on);
LayoutRepository::delete('central', 0);

// Choices of the editor: only articles, documents and forms the user may open
$front_kb_visible = new KnowbaseItem();
$front_kb_visible_id = (int) $front_kb_visible->add(['name' => 'Front-KB-visible-' . run_id(), 'answer' => 'Text', 'is_faq' => 0]);
$front_kb_hidden = new KnowbaseItem();
$front_kb_hidden_id = (int) $front_kb_hidden->add(['name' => 'Front-KB-hidden-' . run_id(), 'answer' => 'Text', 'is_faq' => 0]);
// Written by nobody (not the author); the first one published for the root entity and below, the other one for nobody
$DB->update(KnowbaseItem::getTable(), ['users_id' => 0], ['id' => [$front_kb_visible_id, $front_kb_hidden_id]]);
foreach ([Entity_KnowbaseItem::class, KnowbaseItem_User::class, Group_KnowbaseItem::class, KnowbaseItem_Profile::class] as $front_target) {
    $DB->delete($front_target::getTable(), ['knowbaseitems_id' => [$front_kb_visible_id, $front_kb_hidden_id]]);
}
$DB->insert(Entity_KnowbaseItem::getTable(), ['knowbaseitems_id' => $front_kb_visible_id, 'entities_id' => 0, 'is_recursive' => 1]);
$front_now = date('Y-m-d H:i:s');
$DB->insert('glpi_documents', ['name' => 'Front-own-' . run_id(), 'filename' => 'own.pdf', 'filepath' => 'PDF/xx/own-' . run_id() . '.pdf', 'mime' => 'application/pdf', 'entities_id' => 0, 'is_recursive' => 1,
    'users_id' => (int) Session::getLoginUserID(), 'date_creation' => $front_now, 'date_mod' => $front_now]);
$front_doc_own = (int) $DB->insertId();
$DB->insert('glpi_documents', ['name' => 'Front-other-' . run_id(), 'filename' => 'other.pdf', 'filepath' => 'PDF/xx/other-' . run_id() . '.pdf', 'mime' => 'application/pdf', 'entities_id' => 0, 'is_recursive' => 1,
    'users_id' => 0, 'date_creation' => $front_now, 'date_mod' => $front_now]);
$front_doc_other = (int) $DB->insertId();
// A form without access policies: only users with the right to read forms may open it
$front_form = new Form();
$front_form_id = (int) $front_form->add(['name' => 'Front-form-' . run_id(), 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1, '_init_access_policies' => false]);
on_cleanup(static function () use ($front_kb_visible_id, $front_kb_hidden_id, $front_doc_own, $front_doc_other, $front_form_id): void {
    global $DB;

    (new KnowbaseItem())->delete(['id' => $front_kb_visible_id], true);
    (new KnowbaseItem())->delete(['id' => $front_kb_hidden_id], true);
    $DB->delete('glpi_documents', ['id' => [$front_doc_own, $front_doc_other]]);
    (new Form())->delete(['id' => $front_form_id], true);
});
$front_urls = static fn(array $list): array => array_column($list, 'name', 'url');
$kb_url = static fn(int $id): string => '/front/knowbaseitem.form.php?id=' . $id;
$doc_url = static fn(int $id): string => '/front/document.send.php?docid=' . $id;
$front_all = TargetCatalog::choices('central');
check('choices with all rights: the articles, documents and the form', isset($front_urls($front_all['kb'])[$kb_url($front_kb_visible_id)], $front_urls($front_all['kb'])[$kb_url($front_kb_hidden_id)])
    && isset($front_urls($front_all['document'])[$doc_url($front_doc_own)], $front_urls($front_all['document'])[$doc_url($front_doc_other)])
    && isset($front_urls($front_all['form'])['/Form/Render/' . $front_form_id]));
// Rights of a user who may read the knowledge base (not administer it), not read documents nor forms,
// and only arranges an own menu (the right to change the shared layouts shows all articles)
$_SESSION['glpiactiveprofile'][KnowbaseItem::$rightname] = READ;
$_SESSION['glpiactiveprofile'][Document::$rightname] = 0;
$_SESSION['glpiactiveprofile'][Form::$rightname] = 0;
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
$front_limited = TargetCatalog::choices('central');
$_SESSION['glpiactiveprofile'][Rights::NAME] = UPDATE | Rights::PERSONAL;
$front_layout_admin = TargetCatalog::choices('central');
$_SESSION['glpiactiveprofile'] = $front_rights;
check('… with the right to change the shared layouts: all articles (they arrange menus for other profiles)', isset($front_urls($front_layout_admin['kb'])[$kb_url($front_kb_hidden_id)]));
check('… with fewer rights: only the articles published for the user', isset($front_urls($front_limited['kb'])[$kb_url($front_kb_visible_id)])
    && !isset($front_urls($front_limited['kb'])[$kb_url($front_kb_hidden_id)]), json_encode(array_keys($front_urls($front_limited['kb']))));
check('… only the own documents', isset($front_urls($front_limited['document'])[$doc_url($front_doc_own)])
    && !isset($front_urls($front_limited['document'])[$doc_url($front_doc_other)]), json_encode(array_keys($front_urls($front_limited['document']))));
check('… only forms the user may answer', !isset($front_urls($front_limited['form'])['/Form/Render/' . $front_form_id]));
TargetCatalog::reset();

section('Who sees it?, clean up, templates, what a version changed');
$tools = new ToolsController();
$tools_post = static fn(string $method, array $values): Symfony\Component\HttpFoundation\Response => $tools->{$method}(Request::create('/plugins/menumanager/' . $method, 'POST', $values));
// What a version changed: stored with it, shown next to the choice
check('versions have the column "summary"', $DB->fieldExists(LayoutRepository::VERSIONS_TABLE, 'summary', false));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Sum-1-' . run_id()]]]);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Sum-2-' . run_id(), 'hidden' => true]]]);
$sum_versions = LayoutRepository::getVersions('central', 0);
check('a version stores what it changed', (reset($sum_versions)['summary'] ?? []) === ['renamed' => 1, 'hidden' => 1], json_encode(reset($sum_versions)));
LayoutRepository::delete('central', 0);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'label' => 'Sum-3-' . run_id()]]]);
$sum_versions = LayoutRepository::getVersions('central', 0);
check('… the first one after a reset: "first"', (reset($sum_versions)['summary'] ?? []) === ['first' => 1]);
$DB->update(LayoutRepository::VERSIONS_TABLE, ['summary' => null], ['id' => array_key_first($sum_versions)]);
check('… versions without one (saved before): none', (LayoutRepository::getVersions('central', 0)[array_key_first($sum_versions)]['summary'] ?? ['x']) === []);
$DB->update(LayoutRepository::VERSIONS_TABLE, ['summary' => '{broken'], ['id' => array_key_first($sum_versions)]);
check('… a broken one: none', (LayoutRepository::getVersions('central', 0)[array_key_first($sum_versions)]['summary'] ?? ['x']) === []);
ob_start();
$tools_page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'GET'))->getContent();
ob_end_clean();
preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', $tools_page, $tools_found);
$tools_data = json_decode($tools_found[1] ?? '', true) ?? [];
check('editor: the versions carry who saved them and what changed', str_contains($tools_page, 'data-summary=') && str_contains($tools_page, 'id="mm-version-summary"'));
check('editor: "Who sees it?", "Clean up" and the templates', str_contains($tools_page, 'id="mm-f-whynot"') && str_contains($tools_page, 'id="mm-cleanup-open"') && str_contains($tools_page, 'id="mm-templates-open"')
    && ($tools_data['whynot_url'] ?? '') !== '' && count($tools_data['templates'] ?? []) === 4 && ($tools_data['whynot_others'] ?? false) === true);

// "Who sees it?": a user with the profile of the test, a link for a group he is not in
LayoutRepository::save('central', 0, ['sectors' => [
    ['id' => 'assets', 'entries' => [['sector' => 'assets', 'key' => 'computer']]],
    ['id' => 'cwhy00001', 'custom' => true, 'label' => 'Why-' . run_id(), 'entries' => [
        ['id' => 'cwhy00002', 'custom' => true, 'kind' => 'link', 'label' => 'Group link', 'url' => 'https://why.example.com/', 'groups' => [999999]],
        ['id' => 'cwhy00003', 'custom' => true, 'kind' => 'link', 'label' => 'Old link', 'url' => 'https://old.example.com/', 'until' => '2020-01-01'],
        ['id' => 'cwhy00004', 'custom' => true, 'kind' => 'link', 'label' => 'All', 'url' => '/front/ticket.php'],
    ]],
]]);
$why_login = strtolower(run_id()) . '-why';
$why_user = (int) (new User())->add(['name' => $why_login, 'realname' => 'Why', '_profiles_id' => $profile_id, '_entities_id' => 0, '_is_recursive' => 1]);
Pro::forgetUserCount();
on_cleanup(static function () use ($why_user): void {
    (new User())->delete(['id' => $why_user], true);
    Pro::forgetUserCount();
});
$why_session = $_SESSION;
$why = static fn(array $values): array => [($response = $tools_post('whynot', $values + ['scope' => 'central']))->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
[$why_status, $why_answer] = $why(['node' => 'cwhy00002', 'login' => $why_login]);
check('another user, a link for a group he is not in: not visible, the reason named', $why_status === 200 && ($why_answer['visible'] ?? true) === false && ($why_answer['login'] ?? '') === $why_login
    && count($why_answer['reasons'] ?? []) === 1 && str_contains($why_answer['reasons'][0] ?? '', '#999999'), json_encode($why_answer));
check('… his profile and entity offered, the layout that applies named', ($why_answer['profile'] ?? 0) === $profile_id && ($why_answer['entity'] ?? -1) === 0 && ($why_answer['applies'] ?? '') !== ''
    && count($why_answer['profiles'] ?? []) === 1);
check('… the session of the logged-in user is given back', $_SESSION['glpiID'] === $why_session['glpiID'] && $_SESSION['glpiactiveprofile'] === $why_session['glpiactiveprofile']
    && ($_SESSION['glpigroups'] ?? null) === ($why_session['glpigroups'] ?? null) && $_SESSION['glpiactiveentities'] === $why_session['glpiactiveentities']);
[, $why_answer] = $why(['node' => 'cwhy00003', 'login' => $why_login]);
check('period over: named', ($why_answer['visible'] ?? true) === false && count($why_answer['reasons'] ?? []) === 1);
[, $why_answer] = $why(['node' => 'cwhy00004', 'login' => $why_login]);
check('a link without limits: visible', ($why_answer['visible'] ?? false) === true && ($why_answer['reasons'] ?? ['x']) === []);
[, $why_answer] = $why(['node' => 'assets/computer']);
check('without a login: oneself', ($why_answer['visible'] ?? false) === true && ($why_answer['login'] ?? '') === strtolower((string) $_SESSION['glpiname']));
[, $why_answer] = $why(['node' => 'cnothere001', 'login' => $why_login]);
check('not in the layout: said so', ($why_answer['visible'] ?? true) === false && count($why_answer['reasons'] ?? []) === 1);
check('unknown login: 404 with a message', $why(['node' => 'cwhy00002', 'login' => 'nobody-' . run_id()])[0] === 404);
check('… a profile or entity he does not have: his own one instead', $why(['node' => 'cwhy00002', 'login' => $why_login, 'profiles_id' => 999999, 'entities_id' => 999999])[1]['profile'] === $profile_id);
$why_rights = $_SESSION['glpiactiveprofile'];
$_SESSION['glpiactiveprofile'][User::$rightname] = 0;
check('another user without the right to see the users: refused', (static function () use ($why, $why_login): bool {
    try {
        $why(['node' => 'cwhy00002', 'login' => $why_login]);
    } catch (AccessDeniedHttpException) {
        return true;
    }
    return false;
})());
$_SESSION['glpiactiveprofile'][Rights::NAME] = Rights::PERSONAL;
check('own menu: only oneself (the login is ignored), not the layouts of the profiles', (static function () use ($why, $why_login): bool {
    [$status, $answer] = $why(['node' => 'assets/computer', 'login' => $why_login, 'scope' => 'personal']);
    try {
        $why(['node' => 'assets/computer']);
    } catch (AccessDeniedHttpException) {
        return $status === 200 && ($answer['login'] ?? '') === strtolower((string) $_SESSION['glpiname']);
    }
    return false;
})());
$_SESSION['glpiactiveprofile'] = $why_rights;
check('GET: not allowed', (static function () use ($tools): bool {
    try {
        $tools->whynot(Request::create('/plugins/menumanager/whynot', 'GET'));
    } catch (MethodNotAllowedHttpException) {
        return true;
    }
    return false;
})());

// "Clean up": the layout of the editor (also unsaved) with what only the database knows
$clean_answer = json_decode((string) $tools_post('cleanup', ['scope' => 'central', 'layout' => json_encode(['sectors' => [
    ['id' => 'cclean001', 'custom' => true, 'label' => 'Clean', 'entries' => [
        ['id' => 'cclean002', 'custom' => true, 'label' => 'Old', 'url' => 'https://old.example.com/', 'until' => '2020-01-01', 'groups' => [999999], 'users' => ['nobody-' . strtolower(run_id())]],
        ['id' => 'cclean003', 'custom' => true, 'label' => 'Search', 'url' => '/front/savedsearch.php?action=load&id=999999'],
        ['id' => 'cclean004', 'custom' => true, 'label' => 'Bad page', 'url' => '/front/nothing' . strtolower(run_id()) . '.php'],
        ['id' => 'cclean005', 'custom' => true, 'label' => 'Generic page', 'url' => '/front/slm.php'],
        ['id' => 'cclean006', 'custom' => true, 'label' => 'Ticket', 'url' => '/front/ticket.php'],
        ['id' => 'cclean007', 'custom' => true, 'label' => 'Ticket again', 'url' => '/front/ticket.php'],
    ]],
    ['id' => 'cclean008', 'custom' => true, 'label' => 'Empty', 'entries' => []],
]])])->getContent(), true) ?? [];
$clean_kinds = [];
foreach ($clean_answer['problems'] ?? [] as $problem) {
    $clean_kinds[$problem['kind'] . ':' . $problem['id']] = $problem['detail'];
}
check(
    'clean up: expired, unknown group and user, missing saved search, page that does not exist, duplicate, empty section',
    isset($clean_kinds['expired:cclean002'], $clean_kinds['missing_target:cclean003'],
        $clean_kinds['bad_url:cclean004'], $clean_kinds['duplicate:cclean006'], $clean_kinds['empty_section:cclean008']) && count(array_filter(array_keys($clean_kinds), static fn(string $key): bool => $key === 'unknown_limit:cclean002')) === 1,
    json_encode($clean_answer),
);
check('… a page GLPI shows without a file (generic list) is fine', !isset($clean_kinds['bad_url:cclean005']));
check('… broken input: no problem, no error', $tools_post('cleanup', ['scope' => 'central', 'layout' => '{broken'])->getStatusCode() === 200);

// Templates: built against GLPI's menu of the layout
$tpl = $tools->template(Request::create('/plugins/menumanager/template', 'GET', ['scope' => 'central', 'key' => 'service_desk']));
$tpl_sectors = json_decode((string) $tpl->getContent(), true)['sectors'] ?? [];
$tpl_unknown = 0;
foreach ($tpl_sectors as $tpl_sector) {
    foreach ($tpl_sector['entries'] as $tpl_entry) {
        $tpl_unknown += ($tpl_entry['available'] ?? true) === false ? 1 : 0;
    }
}
check(
    'template "Service desk": its sections first, no unknown entry',
    $tpl->getStatusCode() === 200 && ($tpl_sectors[0]['id'] ?? '') === 'ctplmywork' && ($tpl_sectors[1]['id'] ?? '') === 'helpdesk' && $tpl_unknown === 0,
    implode(',', array_column($tpl_sectors, 'id')),
);
check('… unknown template or one of the other interface: 404', $tools->template(Request::create('/plugins/menumanager/template', 'GET', ['scope' => 'central', 'key' => 'self_service']))->getStatusCode() === 404);
if ($helpdesk_profiles !== []) {
    $tpl = $tools->template(Request::create('/plugins/menumanager/template', 'GET', ['scope' => 'helpdesk', 'key' => 'self_service']));
    check('template of the simplified interface', $tpl->getStatusCode() === 200 && (json_decode((string) $tpl->getContent(), true)['sectors'] ?? []) !== []);
}
$tpl_rights = $_SESSION['glpiactiveprofile'];
$_SESSION['glpiactiveprofile'][Rights::NAME] = READ;
check('templates, clean up, who sees it: not with "Read" only', (static function () use ($tools, $tools_post): bool {
    $refused = 0;
    foreach ([static fn() => $tools->template(Request::create('/plugins/menumanager/template', 'GET', ['scope' => 'central', 'key' => 'service_desk'])),
        static fn() => $tools_post('cleanup', ['scope' => 'central', 'layout' => '{}']), static fn() => $tools_post('whynot', ['scope' => 'central', 'node' => 'assets/computer'])] as $call) {
        try {
            $call();
        } catch (AccessDeniedHttpException) {
            $refused++;
        }
    }
    return $refused === 3;
})());
$_SESSION['glpiactiveprofile'] = $tpl_rights;

section('Pro functions');
// (users were added and removed above: counted anew, see Pro::countUsers())
Pro::forgetUserCount();
$pro_render = static function (string $scope = 'central'): array {
    ob_start();
    $page = (string) (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=' . $scope, 'GET'))->getContent();
    ob_end_clean();
    preg_match('~<script type="application/json" id="mm-data">(.*?)</script>~s', $page, $found);

    return [$page, json_decode($found[1] ?? '', true) ?? []];
};
// During the trial (set at the start of the test): everything usable, marked in red
Pro::setTrialStart(date('Y-m-d'));
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Pro-' . run_id()]]]);
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'Pro-2-' . run_id()]]]);
[$pro_page, $pro_data] = $pro_render();
check('trial: usable, the state in the editor data, not frozen', Pro::usable() && ($pro_data['pro']['state'] ?? '') === 'trial' && ($pro_data['pro_frozen'] ?? true) === false
    && ($pro_data['pro']['can_licence'] ?? false) === true, json_encode($pro_data['pro'] ?? null));
$pro_badges = [];
preg_match_all('~class="mm-pro-badge mm-pro-off" data-mm-pro="([a-z_]*)"~', $pro_page, $pro_found);
foreach ($pro_found[1] as $feature) {
    $pro_badges[$feature] = true;
}
check('… badges (red) at the Pro options: limits, period, required, embed, QR code, header, extra menu, versions, statistics, sync, background images, own logo, start page, number of results, own CSS, support', count(array_intersect_key(array_flip(['limits', 'period', 'required', 'embed', 'qr', 'header', 'panel', 'versions', 'stats', 'sync', 'appearance', 'logo', 'home', 'count', 'own_css', 'support']), $pro_badges)) === 16, json_encode(array_keys($pro_badges)));
check('… the tabs Header and Extra menu are Pro as a whole, "Show in the extra menu" a Pro part, the versions with their hint', str_contains($pro_page, 'id="mm-appearance-header" data-mm-pro-part="header" data-mm-pro-whole="1"')
    && str_contains($pro_page, 'id="mm-appearance-panel" data-mm-pro-part="panel" data-mm-pro-whole="1"') && str_contains($pro_page, 'id="mm-f-panel-part" data-mm-pro-part="panel"')
    && str_contains($pro_page, 'id="mm-s-max_versions-pro"') && preg_match('~id="mm-s-max_versions" min="1" max="' . LayoutRepository::MAX_VERSIONS_LIMIT . '"~', $pro_page) === 1);
check('… every Pro function has a badge or a crown', array_diff(array_keys(Pro::features()), array_keys($pro_badges), ['copy', 'compare']) === [], json_encode(array_diff(array_keys(Pro::features()), array_keys($pro_badges))));
check('… the logo, the start page and the number of results are locked parts while switched off', str_contains($pro_page, 'data-mm-pro-part="logo"') && str_contains($pro_page, 'data-mm-pro-part="home"')
    && str_contains($pro_page, 'data-mm-pro-part="count"'));
check('… crowns at the Pro buttons (Compare, Rename) and their labels', substr_count($pro_page, 'class="mm-pro-mark mm-pro-off"') >= 2 && str_contains($pro_page, 'data-mm-pro-button="compare"')
    && str_contains($pro_page, sprintf(__('%s (Pro function)', 'menumanager'), __('Compare with the editor', 'menumanager'))));
check('… no button "Pro" any more, and no crown at "Settings" (most settings are free)', !str_contains($pro_page, 'id="mm-pro-open"') && preg_match('~id="mm-settings-open"[^>]*>.*?</button>~s', $pro_page, $pro_settings_button) === 1
    && !str_contains($pro_settings_button[0], 'mm-pro-mark'));
check('… tab Licence (after the tab Support): the block "Pro functions" in it, its fields with the X and the paste button inside', strpos($pro_page, 'id="mm-settings-tab-info"') < strpos($pro_page, 'id="mm-settings-tab-licence"')
    && preg_match('~id="mm-settings-licence".*id="mm-info-pro"~s', $pro_page) === 1 && substr_count($pro_page, 'mm-input-clear') === 2 && str_contains($pro_page, 'mm-input-paste'));
check('… tab Licence: the block "Pro functions" with the field of the licence key, the instance ID only as information (no copy button)', str_contains($pro_page, 'id="mm-info-pro"') && str_contains($pro_page, 'id="mm-pro-code"')
    && str_contains($pro_page, 'placeholder="XXXXX-XXXXX-XXXXX-XXXXX"') && str_contains($pro_page, '>' . SupportInfo::instanceUuid() . '</code>') && SupportInfo::instanceUuid() !== ''
    && !str_contains($pro_page, 'mm-pro-instance-copy') && !str_contains($pro_page, 'Menu Manager Pro'));
check('… the instance ID is sent with support requests, not with "See all Pro functions"', str_contains($pro_data['support']['server'] ?? '', 'Instance ID: ' . SupportInfo::instanceUuid())
    && !str_contains((string) ($pro_data['pro_prices_url'] ?? ''), SupportInfo::instanceUuid()) && str_contains((string) ($pro_data['pro_prices_url'] ?? ''), '?version=')
    && preg_match('~id="mm-pro-buy" href="[^"]*\?version=[^"&]*&(?:amp;)?users=\d+"~', $pro_page) === 1);
// Places in GLPI the help links to (new tab): addresses only where the user may open them
check('editor data: the places in GLPI for the help, the own preferences always, the automatic actions with the right "config"', str_contains((string) ($pro_data['glpi_links']['preferences'] ?? ''), '/front/preference.php')
    && (($pro_data['glpi_links']['crontasks'] ?? '') !== '') === CronTask::canView() && array_key_exists('synccron', $pro_data['glpi_links'] ?? []));
// The number of users the licence must cover goes with every link to the prices (only a number)
check('… "See all Pro functions" with the number of users', str_ends_with((string) ($pro_data['pro_prices_url'] ?? ''), '&users=' . Pro::countUsers()));
check('… support only with a licence: the button locked (still clickable), the issues on GitHub linked', preg_match('~id="mm-support-open" aria-disabled="true"~', $pro_page) === 1
    && str_contains($pro_page, 'href="' . Pro::ISSUES_URL . '"'));
// Without the right to change GLPI's configuration: no licence block
$pro_rights = $_SESSION['glpiactiveprofile'];
$_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
[$pro_page_tech] = $pro_render();
$_SESSION['glpiactiveprofile'] = $pro_rights;
check('… users who may not change GLPI\'s configuration: no licence block, no tab "Licence"', !str_contains($pro_page_tech, 'id="mm-info-pro"') && !str_contains($pro_page_tech, 'id="mm-settings-tab-licence"') && str_contains($pro_page_tech, 'data-mm-pro="'));

// After the trial: frozen
Pro::setTrialStart(date('Y-m-d', strtotime('-' . (Pro::TRIAL_DAYS + 5) . ' days')));
// The first day is kept in two places: deleting it in GLPI's configuration does not start a new trial
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start']);
check(
    'trial start kept in two places: deleted in the configuration, the file still knows it (trial over), and the configuration gets it again',
    !Pro::usable() && Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start'])['pro_trial_start'] === date('Y-m-d', strtotime('-' . (Pro::TRIAL_DAYS + 5) . ' days')),
);
// The file is hidden (".trial.json"); one of the old name ("trial.json") is taken over and removed
$trial_dir = GLPI_PLUGIN_DOC_DIR . '/menumanager';
file_put_contents($trial_dir . '/trial.json', json_encode(['start' => '2026-01-02']));
Pro::usable();
check(
    '… kept in the hidden file .trial.json; a file of the old name taken over (its earlier day) and removed',
    !is_file($trial_dir . '/trial.json') && str_contains((string) file_get_contents($trial_dir . '/.trial.json'), '2026-01-02')
        && Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start'])['pro_trial_start'] === '2026-01-02',
);
// No day in either place: stored at once on the first evaluation (also outside the editor), so the
// 30 days run from then – not a trial "starting today" again every day
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start']);
unlink($trial_dir . '/.trial.json');
Pro::ensureTrialStarted();
check(
    '… none stored: today stored in both places at once (first page of a user, installation)',
    Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_trial_start'])['pro_trial_start'] === date('Y-m-d')
        && str_contains((string) file_get_contents($trial_dir . '/.trial.json'), date('Y-m-d')),
);
Pro::setTrialStart(date('Y-m-d', strtotime('-' . (Pro::TRIAL_DAYS + 5) . ' days')));
check('expired: not usable', !Pro::usable() && Pro::status()['state'] === 'expired');
[$pro_page, $pro_data] = $pro_render();
check('… the editor knows it (locked settings, buttons show the note)', ($pro_data['pro_frozen'] ?? false) === true && ($pro_data['pro']['state'] ?? '') === 'expired');
$pro_stored = ['sectors' => [
    ['id' => 'cprotst01', 'custom' => true, 'label' => 'Pro section', 'groups' => [1], 'entries' => [
        ['id' => 'cprotst02', 'custom' => true, 'kind' => 'link', 'label' => 'Embedded', 'url' => 'https://embed.example.com/', 'target' => 'embed', 'qr' => true, 'until' => '2099-01-01'],
        ['id' => 'cprotst03', 'custom' => true, 'kind' => 'link', 'label' => 'Plain', 'url' => 'https://plain.example.com/', 'target' => 'self'],
    ]],
], 'header' => ['entries' => [['id' => 'cprotst04', 'custom' => true, 'kind' => 'link', 'label' => 'Head', 'url' => 'https://head.example.com/']]]];
LayoutRepository::save('central', 0, $pro_stored);
$pro_try = $pro_stored;
$pro_try['sectors'][0]['groups'] = [];
$pro_try['sectors'][0]['label'] = 'Renamed-' . run_id();
$pro_try['sectors'][0]['entries'][0]['target'] = 'self';
unset($pro_try['sectors'][0]['entries'][0]['qr'], $pro_try['header']);
$pro_try['sectors'][0]['entries'][1]['target'] = 'embed';
$pro_try['sectors'][0]['entries'][1]['entities'] = [0];
$pro_try['sectors'][0]['entries'][] = ['id' => 'cprotst05', 'custom' => true, 'kind' => 'link', 'label' => 'New', 'url' => 'https://new.example.com/', 'target' => 'embed', 'qr' => true, 'groups' => [1]];
$pro_try['appearance'] = ['bg_image' => true, 'bg_image_file' => 'nothing.png', 'css' => ['glpi_menu' => 'color: red;']];
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode($pro_try)]));
LayoutRepository::reset();
$pro_saved = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$pro_entries = array_column($pro_saved['sectors'][0]['entries'] ?? [], null, 'id');
check('save: the free changes are taken (name), the Pro settings stay as stored (groups, embedded with QR code and period)', ($pro_saved['sectors'][0]['label'] ?? '') === 'Renamed-' . run_id()
    && ($pro_saved['sectors'][0]['groups'] ?? []) === [1] && ($pro_entries['cprotst02']['target'] ?? '') === 'embed' && ($pro_entries['cprotst02']['qr'] ?? false) === true
    && ($pro_entries['cprotst02']['until'] ?? '') === '2099-01-01', json_encode($pro_saved));
check('… no new embedded website (new tab instead), no new limits or QR codes', ($pro_entries['cprotst03']['target'] ?? '') === 'blank' && !isset($pro_entries['cprotst03']['entities'])
    && ($pro_entries['cprotst05']['target'] ?? '') === 'blank' && !isset($pro_entries['cprotst05']['qr']) && !isset($pro_entries['cprotst05']['groups']));
check('… the header stays, no background image or own CSS of the request', count($pro_saved['header']['entries'] ?? []) === 1 && !($pro_saved['appearance']['bg_image'] ?? false)
    && ($pro_saved['appearance']['css'] ?? []) === []);
check('… a warning says so', str_contains((string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []), 'Pro'), json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []));
// Import of a file and restoring a version: the same
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'import', 'layout' => json_encode(['layout' => $pro_try])]));
LayoutRepository::reset();
check('import: the Pro settings stay as stored', (LayoutRepository::find('central', 0)['sectors'][0]['groups'] ?? []) === [1]
    && (array_column(LayoutRepository::find('central', 0)['sectors'][0]['entries'] ?? [], null, 'id')['cprotst05']['target'] ?? '') === 'blank');
LayoutRepository::save('central', 0, $pro_try);
$pro_version = array_key_first(LayoutRepository::getVersions('central', 0));
LayoutRepository::save('central', 0, $pro_stored);
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'restore', 'version' => $pro_version]));
LayoutRepository::reset();
check('restore a version: the Pro settings stay as stored', (LayoutRepository::find('central', 0)['sectors'][0]['groups'] ?? []) === [1] && isset(LayoutRepository::find('central', 0)['header']));
$pro_stats_before = Stats::enabled();
$pro_all = ConfigController::importAllData((string) json_encode(['layouts' => [['interface' => 'central', 'profiles_id' => 0, 'profile' => '', 'layout' => $pro_try]], 'settings' => ['stats' => !$pro_stats_before]]), [], true);
LayoutRepository::reset();
check('import of all layouts: the Pro settings stay as stored, the switch of the statistics too', $pro_all['imported'] === 1 && $pro_all['pro_kept'] === true
    && (LayoutRepository::find('central', 0)['sectors'][0]['groups'] ?? []) === [1] && Stats::enabled() === $pro_stats_before, json_encode($pro_all));
// Refused: copy to, compare, naming a version
$pro_copy_profile = (int) (new Profile())->add(['name' => 'ProCopy-' . run_id(), 'interface' => 'central']);
on_cleanup(static function () use ($pro_copy_profile): void {
    (new Profile())->delete(['id' => $pro_copy_profile], true);
});
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'copy_to', 'targets' => ['profile-' . $pro_copy_profile]]));
LayoutRepository::reset();
check('"Copy to …": refused, nothing copied', LayoutRepository::find('central', $pro_copy_profile) === null);
$pro_compare = (new ConfigController())->version(Request::create('/plugins/menumanager/version', 'GET', ['scope' => 'central', 'id' => $pro_version]));
check('"Compare": 403 with the reason', $pro_compare->getStatusCode() === 403 && str_contains((string) $pro_compare->getContent(), 'Pro'));
$pro_why = (new ToolsController())->whynot(Request::create('/plugins/menumanager/whynot', 'POST', ['scope' => 'central', 'node' => 'assets/computer']));
$pro_clean = (new ToolsController())->cleanup(Request::create('/plugins/menumanager/cleanup', 'POST', ['scope' => 'central', 'layout' => '{}']));
check('"Who sees it?" and "Clean up": 403 with the reason', $pro_why->getStatusCode() === 403 && str_contains((string) $pro_why->getContent(), 'Pro')
    && $pro_clean->getStatusCode() === 403 && str_contains((string) $pro_clean->getContent(), 'Pro'));
check('… the templates stay free', (new ToolsController())->template(Request::create('/plugins/menumanager/template', 'GET', ['scope' => 'central', 'key' => 'tickets_only']))->getStatusCode() === 200);
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'rename_version', 'version' => $pro_version, 'version_name' => 'Named-' . run_id()]));
check('naming a version: refused', (LayoutRepository::getVersions('central', 0)[$pro_version]['name'] ?? 'missing') === '');
// Statistics: nothing counted, the switch locked
$pro_stats_on = Stats::enabled();
Stats::setEnabled(true);
Stats::reset();
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'admin', 'entries' => [['sector' => 'admin', 'key' => 'profile']]]]]);
page_header('admin', 'profile');
$pro_key = substr(MenuRenderer::clickKey('admin/profile'), strlen(MenuRenderer::CLICK_CLASS) + 1);
(new StatsController())->click(Request::create('/plugins/menumanager/click', 'POST', ['k' => $pro_key]));
check('statistics: no click counted', count($DB->request(['FROM' => Stats::TABLE, 'WHERE' => ['entry_key' => $pro_key]])) === 0);
$pro_switch = (new StatsController())->stats(Request::create('/plugins/menumanager/stats', 'POST', ['operation' => 'off']));
check('… switching them off (or on): 403, unchanged; deleting the counts is free', $pro_switch->getStatusCode() === 403 && Stats::enabled()
    && (new StatsController())->stats(Request::create('/plugins/menumanager/stats', 'POST', ['operation' => 'reset']))->getStatusCode() === 200);
Stats::setEnabled($pro_stats_on);
// Synchronisation: stops on both sides, its settings locked
$pro_sync_before = Sync::settings();
Sync::save('source', '', '');
$pro_sync_key = Sync::settings()['key'];
$pro_serve = (new SyncController())->serve(Request::create('/plugins/menumanager/sync', 'GET', [], [], [], ['HTTP_X_MENU_MANAGER_KEY' => $pro_sync_key]));
check('synchronisation: a source hands out nothing (403 "pro")', $pro_serve->getStatusCode() === 403 && str_contains((string) $pro_serve->getContent(), '"pro"'));
check('… a target imports nothing', Sync::apply((string) json_encode(['layouts' => []]))['status'] === 'error');
$pro_sync_answer = (new SyncController())->settings(Request::create('/plugins/menumanager/syncsettings', 'POST', ['operation' => 'save', 'role' => 'off']));
check('… its settings cannot be changed (403)', $pro_sync_answer->getStatusCode() === 403 && Sync::settings()['role'] === 'source');
Sync::save($pro_sync_before['role'], $pro_sync_before['url'], $pro_sync_before['key'], $pro_sync_before['insecure'], $pro_sync_before['delete']);
// Favorites: no new embedded website
$pro_fav = (new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=favorites', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => Favorites::SECTOR_ID, 'custom' => true, 'label' => 'F',
    'entries' => [['id' => 'cprofav01', 'custom' => true, 'kind' => 'link', 'label' => 'Fav', 'url' => 'https://fav.example.com/', 'target' => 'embed']]]]])]));
check('favorites: a new embedded favorite opens in a new tab', (Favorites::load(Cast::int(Session::getLoginUserID()), 'central')[0]['target'] ?? '') === 'blank');
Favorites::store(Cast::int(Session::getLoginUserID()), 'central', []);
// Start page, number of results and own logo: as stored, none new
$pro_logo = 'logo-protest' . strtolower(run_id()) . '.png';
if (!is_dir(Appearance::imageDir())) {
    mkdir(Appearance::imageDir(), 0o755, true);
}
// (a small PNG: the image store only checks that the file exists here)
$pro_png = imagecreatetruecolor(2, 2);
imagepng($pro_png, Appearance::imagePath($pro_logo));
on_cleanup(static function () use ($pro_logo): void {
    if (is_file(Appearance::imagePath($pro_logo))) {
        unlink(Appearance::imagePath($pro_logo));
    }
});
$pro_search = '/front/savedsearch.php?action=load&id=';
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'helpdesk', 'entries' => [
    ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => $pro_search . '1', 'count' => true, 'home' => true],
    ['sector' => 'helpdesk', 'key' => 'problem', 'url' => $pro_search . '2'],
]]], 'appearance' => ['logo' => 'custom', 'logo_file' => $pro_logo, 'panel_logo' => 'hidden']]);
$pro_try_home = ['sectors' => [['id' => 'helpdesk', 'entries' => [
    ['sector' => 'helpdesk', 'key' => 'ticket', 'url' => $pro_search . '1', 'count' => false],
    ['sector' => 'helpdesk', 'key' => 'problem', 'url' => $pro_search . '2', 'count' => true, 'home' => true],
]]], 'appearance' => ['logo' => 'default', 'panel_logo' => 'custom', 'panel_logo_file' => $pro_logo]];
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode($pro_try_home)]));
LayoutRepository::reset();
$pro_home_saved = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$pro_home_entries = array_column($pro_home_saved['sectors'][0]['entries'] ?? [], null, 'id');
check('start page and number of results (entries of GLPI too): as stored, not moved or added', ($pro_home_entries['helpdesk/ticket']['home'] ?? false) === true
    && ($pro_home_entries['helpdesk/ticket']['count'] ?? false) === true && !isset($pro_home_entries['helpdesk/problem']['home'])
    && ($pro_home_entries['helpdesk/problem']['count'] ?? true) === false, json_encode($pro_home_saved['sectors'][0]['entries'] ?? null));
check('own logo: the stored one stays (mode and file), the extra menu gets no new one', ($pro_home_saved['appearance']['logo'] ?? '') === 'custom'
    && ($pro_home_saved['appearance']['logo_file'] ?? '') === $pro_logo && ($pro_home_saved['appearance']['panel_logo'] ?? '') === 'hidden', json_encode($pro_home_saved['appearance'] ?? null));
LayoutRepository::save('central', 0, ['sectors' => [], 'appearance' => ['logo' => 'hidden']]);
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [], 'appearance' => ['logo' => 'default', 'panel_logo' => 'glpi']])]));
LayoutRepository::reset();
check('… GLPI\'s logo stays free', (LayoutRepository::find('central', 0)['appearance']['logo'] ?? '') === 'default');
// The extra menu and the header (both Pro as a whole): marks and appearance as stored, no new header
LayoutRepository::save('central', 0, ['sectors' => [['id' => 'assets', 'panel' => true], ['id' => 'helpdesk']], 'appearance' => ['header_bg' => '#aabbcc', 'header_height' => 40, 'panel_bg' => '#334455']]);
(new ConfigController())->config(Request::create('/plugins/menumanager/config?scope=central', 'POST', ['operation' => 'save', 'layout' => json_encode(['sectors' => [['id' => 'assets'], ['id' => 'helpdesk', 'panel' => true]],
    'header' => ['entries' => [['id' => 'cprohead1', 'custom' => true, 'kind' => 'link', 'label' => 'Head', 'url' => 'https://head.example.com/']]],
    'appearance' => ['bg' => '#556677', 'header_bg' => '#000000', 'header_height' => 60, 'panel_bg' => '#ffffff']])]));
LayoutRepository::reset();
$pro_panel_saved = LayoutRepository::find('central', 0) ?? ['sectors' => []];
$pro_panel_marks = array_column(array_map(static fn(array $sector): array => ['id' => $sector['id'], 'panel' => $sector['panel'] ?? false], $pro_panel_saved['sectors']), 'panel', 'id');
check('extra menu: the marks of the sections stay as stored, no new one', ($pro_panel_marks['assets'] ?? false) === true && ($pro_panel_marks['helpdesk'] ?? true) === false, json_encode($pro_panel_marks));
check('header: a layout without one gets none; the look of the header and the extra menu as stored, GLPI\'s menu free', !isset($pro_panel_saved['header'])
    && ($pro_panel_saved['appearance']['header_bg'] ?? '') === '#aabbcc' && ($pro_panel_saved['appearance']['header_height'] ?? 0) === 40
    && ($pro_panel_saved['appearance']['panel_bg'] ?? '') === '#334455' && ($pro_panel_saved['appearance']['bg'] ?? '') === '#556677', json_encode($pro_panel_saved['appearance'] ?? null));
// Versions: at most 5 unnamed ones per layout; the setting stays, a higher one cannot be saved
$pro_versions_before = Config::getConfigurationValue(LayoutRepository::CONFIG_CONTEXT, 'max_versions');
LayoutRepository::setMaxVersions(10);
check('versions: the setting stays (10), at most ' . LayoutRepository::MAX_VERSIONS_FREE . ' kept now', LayoutRepository::storedMaxVersions() === 10 && LayoutRepository::maxVersions() === LayoutRepository::MAX_VERSIONS_FREE);
for ($i = 1; $i <= LayoutRepository::MAX_VERSIONS_FREE + 2; $i++) {
    LayoutRepository::save('central', 0, ['sectors' => [['id' => 'tools', 'label' => 'ProV-' . $i . '-' . run_id()]]]);
}
check('… only the newest 5 unnamed versions are kept', count(array_filter(LayoutRepository::getVersions('central', 0), static fn(array $v): bool => $v['name'] === '')) === LayoutRepository::MAX_VERSIONS_FREE);
$pro_versions_answer = (new SettingsController())->settings(Request::create('/plugins/menumanager/settings', 'POST', ['max_versions' => '12']));
check('… 12 in the settings: limited to 5, the answer says so', LayoutRepository::storedMaxVersions() === LayoutRepository::MAX_VERSIONS_FREE
    && is_string(json_decode((string) $pro_versions_answer->getContent(), true)['max_versions_limited'] ?? null), (string) $pro_versions_answer->getContent());
(new SettingsController())->settings(Request::create('/plugins/menumanager/settings', 'POST', ['max_versions' => '3']));
check('… 3 is taken', LayoutRepository::storedMaxVersions() === 3 && LayoutRepository::maxVersions() === 3);
// (counted in the table itself: getVersions() lists no more than the number anyway)
$pro_versions_rows = count($GLOBALS['DB']->request(['SELECT' => ['id'], 'FROM' => LayoutRepository::VERSIONS_TABLE, 'WHERE' => ['interface' => 'central', 'profiles_id' => 0, 'users_id_owner' => 0, ['OR' => [['name' => null], ['name' => '']]]]]));
check('… a lower number removes the versions beyond it from the database at once, in all layouts', $pro_versions_rows === 3 && LayoutRepository::pruneVersions() === 0, (string) $pro_versions_rows);
[$pro_page_versions] = $pro_render();
check('… the field allows at most 5 in the editor', preg_match('~id="mm-s-max_versions" min="1" max="' . LayoutRepository::MAX_VERSIONS_FREE . '"~', $pro_page_versions) === 1);
if (is_numeric($pro_versions_before)) {
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['max_versions' => $pro_versions_before]);
} else {
    Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['max_versions']);
}
LayoutRepository::delete('central', 0);


// Licence keys (see Licence): fixed keys made by Developer Labs (tests/php/licence_keys.php – the
// plugin cannot make keys), checked with the licensee, stored, checked again each time
$pro_licence = static fn(array $post) => (new LicenceController())->licence(Request::create('/plugins/menumanager/licence', 'POST', $post));
$pro_until = MM_TEST_KEYS[MM_TEST_KEY][1];
$pro_key = MM_TEST_KEY;
$pro_answer = static fn($response): array => Cast::array(json_decode((string) $response->getContent(), true));
check('licence: an expired key, a mistyped key and garbage refused with the reason (422), the field of the key marked', $pro_licence(['operation' => 'store', 'code' => MM_TEST_KEY_EXPIRED, 'name' => MM_TEST_NAME])->getStatusCode() === 422
    && ($pro_answer($pro_licence(['operation' => 'store', 'code' => substr($pro_key, 0, -1) . ($pro_key[-1] === 'A' ? 'B' : 'A'), 'name' => MM_TEST_NAME]))['field'] ?? '') === 'code'
    && str_contains((string) $pro_licence(['operation' => 'store', 'code' => 'garbage', 'name' => MM_TEST_NAME])->getContent(), 'error') && Licence::stored() === '');
check('… an empty key or an empty licensee: asked for', $pro_licence(['operation' => 'store', 'code' => ' ', 'name' => MM_TEST_NAME])->getStatusCode() === 422
    && ($pro_answer($pro_licence(['operation' => 'store', 'code' => $pro_key, 'name' => ' ']))['field'] ?? '') === 'name'
    && ($pro_answer($pro_licence(['operation' => 'store', 'code' => $pro_key]))['field'] ?? '') === 'name' && Licence::stored() === '' && Licence::storedName() === '');
$pro_wrong_name = $pro_licence(['operation' => 'store', 'code' => $pro_key, 'name' => 'Other Corp.']);
check('… the right key with another licensee: refused with its own message, the field of the licensee marked, nothing stored', $pro_wrong_name->getStatusCode() === 422
    && ($pro_answer($pro_wrong_name)['error'] ?? '') === Licence::message('licensee') && ($pro_answer($pro_wrong_name)['field'] ?? '') === 'name' && Licence::stored() === '' && Licence::storedName() === '');
// The name entered is kept although the key was refused (the field "Licensee" shows it again)
check('… the licensee entered is kept although refused (not as licensee of a licence), the field filled in with it', Licence::enteredName() === 'Other Corp.' && Licence::storedName() === ''
    && Pro::status()['name'] === 'Other Corp.' && preg_match('~id="mm-pro-name"[^>]*value="Other Corp\."~', $pro_render()[0]) === 1);
check('… keys with other version numbers (5, the later 7): refused as "version", nothing stored', ($pro_answer($pro_licence(['operation' => 'store', 'code' => MM_TEST_KEY_V5, 'name' => MM_TEST_NAME]))['error'] ?? '') === Licence::message('version')
    && ($pro_answer($pro_licence(['operation' => 'store', 'code' => MM_TEST_KEY_V7, 'name' => MM_TEST_NAME]))['error'] ?? '') === Licence::message('version') && Licence::stored() === '');
check('… a key of the earlier format 5 and a forged key: refused, nothing stored', ($pro_answer($pro_licence(['operation' => 'store', 'code' => MM_TEST_KEY_FORMAT5, 'name' => MM_TEST_NAME]))['error'] ?? '') === Licence::message('format')
    && ($pro_answer($pro_licence(['operation' => 'store', 'code' => MM_TEST_KEY_FORGED, 'name' => MM_TEST_NAME]))['error'] ?? '') === Licence::message('checksum') && Licence::stored() === '');
$pro_valid = $pro_licence(['operation' => 'store', 'code' => ' ' . strtolower(str_replace('-', ' ', $pro_key)) . "\n", 'name' => "  Example \t Corp.  "]);
check('… a valid key (lower case, with spaces) with its licensee (extra spaces): the key in its normal form, the name as entered without them, licensed until its day', $pro_valid->getStatusCode() === 200 && Licence::stored() === $pro_key
    && Licence::storedName() === 'Example Corp.' && Pro::usable() && Pro::status()['state'] === 'licensed' && Pro::status()['until'] === $pro_until
    && Pro::status()['licensee'] === 'Example Corp.', (string) $pro_valid->getContent());
[$pro_page, $pro_data] = $pro_render();
// The stored key in full in its field (tab Licence), once on the page: not in the data of editor.js
check('… the field of the key shows the stored key in full (no short key known: the signed one); besides only in the support text, not in the data of editor.js', preg_match('~id="mm-pro-code"[^>]*value="' . preg_quote($pro_key, '~') . '"~', $pro_page) === 1
    && substr_count($pro_page, $pro_key) === 2 && !array_key_exists('stored_key', Cast::array($pro_data['pro'] ?? [])));
// (twice: the field and the text of a support request, which carries the key for users who may enter licences)
// Without the right to change GLPI's configuration: the key is not on the page at all
$pro_rights = $_SESSION['glpiactiveprofile'];
$_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
[$pro_page_tech] = $pro_render();
$_SESSION['glpiactiveprofile'] = $pro_rights;
check('… users who may not enter licences: the key nowhere on the page (also not in the support text)', !str_contains($pro_page_tech, $pro_key) && !str_contains($pro_page_tech, substr($pro_key, 0, 29)));
check('… the editor: green badges, no serial number, support open', str_contains($pro_page, 'class="mm-pro-badge mm-pro-on"') && !str_contains($pro_page, 'class="mm-pro-badge mm-pro-off"')
    && !str_contains($pro_page, '4242') && preg_match('~id="mm-support-open"\s*>~', $pro_page) === 1 && str_contains($pro_page, 'id="mm-pro-remove"'));
check('… tab Info: the state names the licensee, the field of the licensee filled in', str_contains($pro_page, sprintf(__('Unlocked until %1$s for %2$s', 'menumanager'), Html::convDate($pro_until), 'Example Corp.'))
    && preg_match('~id="mm-pro-name"[^>]*value="Example Corp\."~', $pro_page) === 1);
check('… any number of users: not exceeded, the users set up and "any number" in the tab Info', Pro::status()['licensed_users'] === 0 && !Pro::status()['over_users']
    && str_contains($pro_page, 'id="mm-pro-users"') && !str_contains($pro_page, 'text-danger fw-bold'));
check('… the support request names the users, the licence and the licensee, and carries the stored key', str_contains(Cast::string(SupportInfo::collect()['Pro functions'] ?? ''), 'licensed (licensee: Example Corp.)') && (SupportInfo::collect()['Licence key'] ?? '') === Licence::stored()
    && (SupportInfo::collect()['Users (standard interface)'] ?? '') === (string) Pro::countUsers());
// A licence for fewer users than this GLPI has (at least one active user of the standard interface:
// the test user): exceeded – in red in the tab Info and at the top of the editor
$pro_small_key = MM_TEST_KEY_ONE_USER;
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => $pro_small_key]);
$pro_over = Pro::status();
[$pro_over_page] = $pro_render();
check('… a licence for fewer users: still licensed, but exceeded – red in the tab Info and a hint at the top of the editor', Pro::countUsers() <= 1
    || ($pro_over['state'] === 'licensed' && $pro_over['licensed_users'] === 1 && $pro_over['over_users']
    && str_contains($pro_over_page, 'text-danger fw-bold') && str_contains($pro_over_page, 'id="mm-pro-trial"')
    && str_contains(Cast::string(SupportInfo::collect()['Pro functions'] ?? ''), 'EXCEEDED')), json_encode($pro_over));
if (Pro::countUsers() > 1) {
    // The grace days: today counted as the first day over the licence – still usable, the days left shown,
    // "Extend licence" in the tab Licence and at the top of the editor
    check('… the first day over the licence stored, still usable with ' . Pro::OVER_GRACE_DAYS . ' days left, "Extend licence" offered', Pro::usable()
        && Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [Pro::OVER_SINCE_KEY])[Pro::OVER_SINCE_KEY] ?? '') === date('Y-m-d')
        && $pro_over['over_days_left'] === Pro::OVER_GRACE_DAYS && str_contains($pro_over_page, 'id="mm-pro-extend"') && str_contains($pro_over_page, 'id="mm-pro-extend-top"')
        && preg_match('~id="mm-pro-extend" href="[^"]*users=\d+~', $pro_over_page) === 1, json_encode($pro_over));
    // Over the licence since more than the grace days: switched off ("exceeded"), the badges red
    $pro_long_ago = date('Y-m-d', strtotime('-' . Pro::OVER_GRACE_DAYS . ' days'));
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [Pro::OVER_SINCE_KEY => $pro_long_ago]);
    $pro_exceeded = Pro::status();
    [$pro_exceeded_page] = $pro_render();
    check('… ' . Pro::OVER_GRACE_DAYS . ' days later: switched off ("exceeded"), said at the top and in the tab Licence, "Extend licence" still offered', !Pro::usable() && $pro_exceeded['state'] === 'exceeded'
        && $pro_exceeded['over_days_left'] === 0 && $pro_exceeded['hide_hints_lock'] === 'users' && str_contains($pro_exceeded_page, 'id="mm-pro-extend"')
        && str_contains($pro_exceeded_page, 'class="mm-pro-badge mm-pro-off"') && Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [Pro::OVER_SINCE_KEY])[Pro::OVER_SINCE_KEY] ?? '') === $pro_long_ago, json_encode($pro_exceeded));
    // A key for enough users: usable again at once, the day over the licence forgotten
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => $pro_key]);
    check('… a key for enough users: usable again, the day over the licence forgotten', Pro::status()['state'] === 'licensed' && Pro::usable()
        && Cast::string(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [Pro::OVER_SINCE_KEY])[Pro::OVER_SINCE_KEY] ?? '') === '' && in_array(Pro::OVER_SINCE_KEY, Pro::CONFIG_KEYS, true));
    // Counted once a day on pages (not on every page): a stored day stays until the next count
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [Pro::OVER_SINCE_KEY => '2026-01-01', Pro::USERS_CHECKED_KEY => date('Y-m-d')]);
    check('… counted at most once a day (pages): the day over the licence read as stored', Pro::trackUsers() === '2026-01-01' && Pro::trackUsers(null, true) === '');
}
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => $pro_key]);
// A stored key or name changed in the database: not valid
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => substr($pro_key, 0, -1) . ($pro_key[-1] === 'A' ? 'B' : 'A')]);
check('… a stored key changed in the database: not licensed, the reason shown', !Pro::usable() && Pro::status()['code_error'] !== '');
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => $pro_key, 'pro_name' => 'Other Corp.']);
check('… a stored licensee changed in the database: not licensed, the reason shown', !Pro::usable() && Pro::status()['code_error'] === Licence::message('licensee') && Pro::status()['licensee'] === '');
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_name' => 'EXAMPLE CORP.']);
check('… the licensee in another case: still licensed', Pro::usable() && Pro::status()['state'] === 'licensed');
check('… key and licensee kept like the start of the trial (backup, uninstalling)', in_array('pro_code', Pro::CONFIG_KEYS, true) && in_array('pro_name', Pro::CONFIG_KEYS, true));
check('… removed: expired again, key and licensee gone, the name entered kept for the field', $pro_licence(['operation' => 'remove'])->getStatusCode() === 200 && Licence::stored() === '' && Licence::storedName() === '' && !Pro::usable()
    && Licence::enteredName() === 'Example Corp.' && in_array(Licence::ENTERED_KEY, Pro::CONFIG_KEYS, true));
try {
    $pro_rights = $_SESSION['glpiactiveprofile'];
    $_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
    $pro_licence(['operation' => 'remove']);
    check('… only with the right to change GLPI\'s configuration', false);
} catch (AccessDeniedHttpException) {
    check('… only with the right to change GLPI\'s configuration', true);
} finally {
    $_SESSION['glpiactiveprofile'] = $pro_rights;
}
// Taking over a bought licence automatically (see LicenceReturn): "See all Pro functions" gets a
// one-time token and the address of this GLPI, the browser comes back with name and key, the plugin
// asks before storing anything
Licence::remove();
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [LicenceReturn::CONFIG_KEY]);
$ret_root = Asset::rootDoc();
$ret_buy = $pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'https://GLPI.example.com']));
$ret_url = Cast::string($ret_buy['url'] ?? '');
parse_str((string) parse_url($ret_url, PHP_URL_QUERY), $ret_query);
$ret_token = Cast::string($ret_query['token'] ?? '');
$ret_tokens = LicenceReturn::tokens();
check('licence return: "See all Pro functions" with version, the address of this GLPI as the browser sees it and a new token, stored with the user', str_starts_with($ret_url, ConfigController::pricesUrl() . '&')
    && ($ret_query['version'] ?? '') === PLUGIN_MENUMANAGER_VERSION && ($ret_query['return'] ?? '') === 'https://glpi.example.com' . rtrim($ret_root, '/')
    && LicenceReturn::isToken($ret_token) && count($ret_tokens) === 1 && $ret_tokens[0]['token'] === $ret_token
    && $ret_tokens[0]['users_id'] === Cast::int(Session::getLoginUserID()) && $ret_tokens[0]['used'] === 0, $ret_url);
// (the request of the test has no origin of a browser: the scheme and host the server got)
$ret_fallback = $pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'javascript:alert(1)']));
parse_str((string) parse_url(Cast::string($ret_fallback['url'] ?? ''), PHP_URL_QUERY), $ret_fallback_query);
check('… a broken origin: the address the server got, another token', ($ret_fallback_query['return'] ?? '') === 'http://localhost' . rtrim($ret_root, '/')
    && ($ret_fallback_query['token'] ?? '') !== $ret_token && count(LicenceReturn::tokens()) === 2, json_encode($ret_fallback));
for ($i = 0; $i < LicenceReturn::MAX_TOKENS; $i++) {
    $pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com']);
}
check('… at most ' . LicenceReturn::MAX_TOKENS . ' tokens kept, the oldest go', count(LicenceReturn::tokens()) === LicenceReturn::MAX_TOKENS
    && LicenceReturn::state(LicenceReturn::tokens(), $ret_token, time()) === 'unknown');
check('… kept like the licence (backup, uninstalling)', in_array(LicenceReturn::CONFIG_KEY, Pro::CONFIG_KEYS, true));
$ret_rights = $_SESSION['glpiactiveprofile'];
$_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
[$ret_page_tech, $ret_data_tech] = $pro_render();
try {
    $pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com']);
    $ret_refused = false;
} catch (AccessDeniedHttpException) {
    $ret_refused = true;
} finally {
    $_SESSION['glpiactiveprofile'] = $ret_rights;
}
check('… users who may not enter licences: no token (refused), the plain address in the editor', $ret_refused && ($ret_data_tech['pro']['can_licence'] ?? null) === false
    && !str_contains((string) ($ret_data_tech['pro_prices_url'] ?? ''), 'token='));
[$ret_page] = $pro_render();
check('… the editor: the links "See all Pro functions" marked for the token, the plain address in the page', preg_match('~id="mm-pro-buy" href="[^"]*\?version=[^"&]*&(?:amp;)?users=\d+"[^>]*data-mm-pro-buy=""~', $ret_page) === 1
    && !str_contains($ret_page, 'token='));

// The page the browser comes back to (as GLPI calls it: rendered, Html::header() prints directly)
$ret_call = static function (string $method, array $values = []): array {
    ob_start();
    $response = (new LicenceController())->licenceReturn(Request::create(LicenceReturn::PATH, $method, $values));
    $printed  = (string) ob_get_clean();

    return [$response, $printed . (string) $response->getContent()];
};
$ret_new = static function (): string {
    $token = LicenceReturn::issue(Cast::int(Session::getLoginUserID()));
    unset($_SESSION[LicenceReturn::SESSION_KEY]);

    return $token;
};
$ret_back = static fn(string $token, string $name = MM_TEST_NAME, string $key = MM_TEST_KEY): array => $ret_call('GET', ['token' => $token, 'name' => $name, 'key' => $key]);
// (no request to developer-labs.com for the short key in these tests: "Renew automatically" off, see LicenceRenewal::shortFor())
LicenceRenewal::setEnabled(false);
$ret_token = $ret_new();
[$ret_redirect] = $ret_back($ret_token, 'Example  Corp.', strtolower(MM_TEST_KEY));
check('return: the values in the session, the page again without them (303)', $ret_redirect instanceof RedirectResponse && $ret_redirect->getStatusCode() === 303
    && $ret_redirect->getTargetUrl() === $ret_root . LicenceReturn::PATH
    && ($_SESSION[LicenceReturn::SESSION_KEY] ?? null) === ['token' => $ret_token, 'name' => 'Example  Corp.', 'key' => strtolower(MM_TEST_KEY), 'short' => ''] && Licence::stored() === '');
[$ret_confirm_response, $ret_confirm] = $ret_call('GET');
check('… asks: licensee, last day and users, the key, "Take over" (a form with POST) and "Cancel"; nothing stored yet', $ret_confirm_response->getStatusCode() === 200
    && str_contains($ret_confirm, htmlspecialchars(sprintf(__('Take over the licence for %1$s until %2$s (%3$s)?', 'menumanager'), 'Example Corp.', Html::convDate(MM_TEST_KEYS[MM_TEST_KEY][1]), __('any number of users', 'menumanager'))))
    && str_contains($ret_confirm, '>' . MM_TEST_KEY . '</code>') && preg_match('~<form method="post" action="' . preg_quote($ret_root . LicenceReturn::PATH, '~') . '"~', $ret_confirm) === 1
    && str_contains($ret_confirm, 'name="operation" value="confirm"') && str_contains($ret_confirm, 'id="mm-return-confirm"') && str_contains($ret_confirm, 'id="mm-return-cancel"')
    && !str_contains($ret_confirm, 'id="mm-return-error"') && !str_contains($ret_confirm, 'id="mm-return-replaces"') && Licence::stored() === '');
[$ret_no_op] = $ret_call('POST', []);
check('… a POST without "confirm": the question again, nothing stored', $ret_no_op->getStatusCode() === 200 && Licence::stored() === '');
[$ret_stored] = $ret_call('POST', ['operation' => 'confirm']);
check('… "Take over": stored (key in its normal form, the name without extra spaces), the token used up, to the editor', $ret_stored instanceof RedirectResponse
    && $ret_stored->getTargetUrl() === $ret_root . '/plugins/menumanager/config' && Licence::stored() === MM_TEST_KEY && Licence::storedName() === 'Example Corp.'
    && Pro::status()['state'] === 'licensed' && LicenceReturn::state(LicenceReturn::tokens(), $ret_token, time()) === 'used' && !isset($_SESSION[LicenceReturn::SESSION_KEY]));
$ret_back($ret_token);
[, $ret_used] = $ret_call('GET');
check('… the same link again: "already taken over", name and key to enter by hand, the way to the editor', str_contains($ret_used, htmlspecialchars(LicenceReturn::message('used')))
    && preg_match('~id="mm-return-code"[^>]*>' . preg_quote(MM_TEST_KEY, '~') . '</textarea>~', $ret_used) === 1 && preg_match('~id="mm-return-name" value="Example Corp\."~', $ret_used) === 1
    && str_contains($ret_used, 'id="mm-return-editor"') && !str_contains($ret_used, 'id="mm-return-confirm"'));
// The short licence key sent along by the website: shown instead of the signed key (question and fields to copy)
$ret_call('GET', ['token' => $ret_token, 'name' => MM_TEST_NAME, 'key' => MM_TEST_KEY, 'short' => 'K7Q2M-9XH4T-PB3WD-6NZRA']);
[, $ret_short] = $ret_call('GET');
check('… with the short key sent along: it is shown, not the long signed one', preg_match('~id="mm-return-code" value="K7Q2M-9XH4T-PB3WD-6NZRA"~', $ret_short) === 1
    && !str_contains($ret_short, MM_TEST_KEY));
LicenceRenewal::setEnabled(true);
$ret_back($ret_new(), MM_TEST_NAME, MM_TEST_KEY_ONE_USER);
[, $ret_replace] = $ret_call('GET');
check('… a licence stored already: the question says it is replaced', str_contains($ret_replace, 'id="mm-return-replaces"') && str_contains($ret_replace, sprintf(_n('%d user', '%d users', 1, 'menumanager'), 1)));
$ret_call('POST', ['operation' => 'confirm']);
check('… taken over: the new licence replaces the stored one', Licence::stored() === MM_TEST_KEY_ONE_USER && Pro::status()['licensed_users'] === 1);
Licence::remove();
// Errors: each with the reason, name and key to enter by hand, nothing stored
$ret_error = static function (string $problem, string $page): bool {
    return str_contains($page, 'id="mm-return-error"') && str_contains($page, htmlspecialchars(LicenceReturn::message($problem))) && !str_contains($page, 'id="mm-return-confirm"')
        && Licence::stored() === '';
};
$ret_back(str_repeat('0', 32));
[, $ret_unknown] = $ret_call('GET');
[, $ret_unknown_post] = $ret_call('POST', ['operation' => 'confirm']);
check('… an unknown token: refused (also when sent), name and key shown', $ret_error('unknown', $ret_unknown) && $ret_error('unknown', $ret_unknown_post) && str_contains($ret_unknown, 'id="mm-return-code"'));
$ret_back('<script>alert(1)</script>', '<b>Name</b>', "K\0EY");
[, $ret_garbage] = $ret_call('GET');
check('… garbage: refused, escaped', $ret_error('unknown', $ret_garbage) && !str_contains($ret_garbage, '<b>Name</b>') && str_contains($ret_garbage, '&lt;b&gt;Name&lt;/b&gt;'));
$ret_old = $ret_new();
LicenceReturn::save(array_map(static fn(array $entry): array => $entry['token'] === $ret_old ? ['created' => time() - (LicenceReturn::VALID_DAYS * 86400 + 60)] + $entry : $entry, LicenceReturn::tokens()));
$ret_back($ret_old);
[, $ret_expired] = $ret_call('GET');
[, $ret_expired_post] = $ret_call('POST', ['operation' => 'confirm']);
check('… a token older than ' . LicenceReturn::VALID_DAYS . ' days: refused', $ret_error('outdated', $ret_expired) && $ret_error('outdated', $ret_expired_post));
$ret_back($ret_new(), 'Other Corp.');
[, $ret_wrong_name] = $ret_call('GET');
[, $ret_wrong_name_post] = $ret_call('POST', ['operation' => 'confirm']);
check('… another licensee: refused with the reason of the key', $ret_error('licensee', $ret_wrong_name) && $ret_error('licensee', $ret_wrong_name_post)
    && preg_match('~id="mm-return-name" value="Other Corp\."~', $ret_wrong_name) === 1);
$ret_back($ret_new(), MM_TEST_NAME, substr(MM_TEST_KEY, 0, -1) . (MM_TEST_KEY[-1] === 'A' ? 'B' : 'A'));
[, $ret_wrong_key] = $ret_call('GET');
check('… a mistyped key: refused', $ret_error('checksum', $ret_wrong_key));
$ret_back($ret_new(), MM_TEST_NAME, MM_TEST_KEY_EXPIRED);
[, $ret_expired_key] = $ret_call('GET');
check('… an expired key: refused', $ret_error('expired', $ret_expired_key) && str_contains($ret_expired_key, htmlspecialchars(Licence::message('expired'))));
$ret_valid = $ret_new();
$ret_back($ret_valid);
$_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
try {
    [, $ret_no_right] = $ret_call('GET');
    [, $ret_no_right_post] = $ret_call('POST', ['operation' => 'confirm']);
} finally {
    $_SESSION['glpiactiveprofile'] = $ret_rights;
}
check('… users who may not change GLPI\'s configuration: refused (also when sent), name and key for an administrator', $ret_error('right', $ret_no_right) && $ret_error('right', $ret_no_right_post)
    && str_contains($ret_no_right, 'id="mm-return-code"') && LicenceReturn::state(LicenceReturn::tokens(), $ret_valid, time()) === '');
unset($_SESSION[LicenceReturn::SESSION_KEY]);
[, $ret_missing] = $ret_call('GET');
[, $ret_missing_post] = $ret_call('POST', ['operation' => 'confirm']);
check('… nothing brought back: "no licence", no fields', $ret_error('missing', $ret_missing) && $ret_error('missing', $ret_missing_post) && !str_contains($ret_missing, 'id="mm-return-code"'));
check('… the route: logged-in users only, GET and POST', (static function (): bool {
    $method = new ReflectionMethod(LicenceController::class, 'licenceReturn');
    $route  = $method->getAttributes(Route::class)[0]->newInstance();
    $strategy = $method->getAttributes(SecurityStrategy::class)[0]->newInstance();

    // (getters: the properties are private in the Symfony of GLPI 11, public in GLPI 12)
    return $route->getPath() === '/licence/return' && $route->getMethods() === [] && $strategy->strategy === Firewall::STRATEGY_AUTHENTICATED;
})());
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [LicenceReturn::CONFIG_KEY]);

section('Automatic renewal of the licence');
// The stored key: "Example Corp." ending on 2026-01-01 (stored directly: Licence::store() refuses
// an expired key); a renewed key of the same licensee ends on 2205-06-07 (see licence_keys.php)
$renew_old = MM_TEST_KEY_EXPIRED;
$renew_new = MM_TEST_KEY;
$renew_set = static function () use ($renew_old): void {
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize($renew_old), 'pro_name' => 'Example Corp.', LicenceRenewal::STATE_KEY => '']);
    LicenceRenewal::setEnabled(true);
};
$renew_set();
check('due from 30 days before until 60 days after the end, not before or after', LicenceRenewal::due('2025-12-02') !== null && LicenceRenewal::due('2026-01-15') !== null
    && LicenceRenewal::due('2026-03-02') !== null && LicenceRenewal::due('2025-12-01') === null && LicenceRenewal::due('2026-03-03') === null);
LicenceRenewal::setEnabled(false);
check('… not while switched off', LicenceRenewal::due('2026-01-15') === null && LicenceRenewal::check(false, static fn(): array => ['status' => 'current'], '2026-01-15 08:00:00') === '');
LicenceRenewal::setEnabled(true);
$renew_sent = [];
$renew_current = static function (string $name, string $key) use (&$renew_sent): array {
    $renew_sent[] = [$name, $key];

    return ['ok' => true, 'status' => 'current', 'until' => '2026-01-01'];
};
check('"current": noted, the licensee and the key were sent', LicenceRenewal::check(false, $renew_current, '2026-01-15 08:00:00') === 'current'
    && count($renew_sent) === 1 && $renew_sent[0][0] === 'Example Corp.' && Licence::normalize($renew_sent[0][1]) === Licence::normalize($renew_old)
    && LicenceRenewal::state()['answered'] === '2026-01-15 08:00:00', (string) json_encode($renew_sent));
check('… at most once a day, again with "Check now"', LicenceRenewal::check(false, $renew_current, '2026-01-15 18:00:00') === '' && count($renew_sent) === 1
    && LicenceRenewal::check(true, $renew_current, '2026-01-15 18:00:00') === 'current' && count($renew_sent) === 2);
check('… the browser does not ask while the server gets answers', !LicenceRenewal::browserNeeded('2026-01-16 08:00:00'));
check('not reached: "error", the browser asks after 2 days without an answer', LicenceRenewal::check(false, static function (): array {
    throw new RuntimeException('Could not resolve host');
}, '2026-01-16 08:00:00') === 'error' && LicenceRenewal::state()['status'] === 'error' && !LicenceRenewal::browserNeeded('2026-01-17 12:00:00')
    && LicenceRenewal::browserNeeded('2026-01-17 18:00:01'));
// (browserData() for the meta tag: only now, with the rights of the test user)
$renew_meta = LicenceRenewal::browserNeeded() ? LicenceRenewal::browserData('/glpi') : ['route' => '/glpi/plugins/menumanager/licence/renew'];
check('… the data of the browser: both addresses, licensee and key (none in an address)', ($renew_meta['route'] ?? '') === '/glpi/plugins/menumanager/licence/renew');
check('a renewed key of another licensee: refused, the stored key stays', LicenceRenewal::handle(['status' => 'renewed', 'key' => MM_TEST_KEY_UMLAUT, 'name' => 'Müller & Söhne GmbH'], 'server', '2026-01-18 08:00:00') === 'refused'
    && Licence::normalize(Licence::stored()) === Licence::normalize($renew_old));
check('… the right licensee with another key (not valid for it): refused', LicenceRenewal::handle(['status' => 'renewed', 'key' => MM_TEST_KEY_UMLAUT, 'name' => 'Example Corp.'], 'server', '2026-01-18 08:00:00') === 'refused'
    && Licence::normalize(Licence::stored()) === Licence::normalize($renew_old));
check('… the same key again (not ending later): refused', LicenceRenewal::handle(['status' => 'renewed', 'key' => $renew_old, 'name' => 'Example Corp.'], 'server', '2026-01-18 08:00:00') === 'refused');
check('a valid later key of the same licensee (case and spaces differ): taken, the licensee as stored, the state shows it', LicenceRenewal::handle(['status' => 'renewed', 'key' => strtolower($renew_new), 'name' => '  example   CORP. '], 'browser', '2026-01-18 08:00:00') === 'renewed'
    && Licence::normalize(Licence::stored()) === Licence::normalize($renew_new) && Licence::storedName() === 'Example Corp.' && LicenceRenewal::state()['until'] === '2205-06-07'
    && str_contains(LicenceRenewal::statusText(LicenceRenewal::state()), (string) Html::convDate('2205-06-07')));
check('… then nothing is due any more (the new key ends far later)', LicenceRenewal::due('2026-01-18') === null);
$renew_set();
check('"unknown": not asked again for this key', LicenceRenewal::handle(['status' => 'unknown'], 'server', '2026-01-15 08:00:00') === 'unknown' && LicenceRenewal::due('2026-01-15') === null
    && LicenceRenewal::check(true, $renew_current, '2026-01-16 08:00:00') === '');
$renew_set();
// The answer of developer-labs.com through Guzzle: 404 "unknown" is an answer, a page without JSON an error
$renew_mock = static fn(array $answers): Client => new Client(['handler' => HandlerStack::create(new MockHandler($answers))]);
check('fetch(): a 404 with JSON is an answer, a page without JSON an error', (LicenceRenewal::fetch('A', 'B', $renew_mock([new Response(404, [], '{"ok":false,"status":"unknown"}')]))['status'] ?? '') === 'unknown'
    && (static function () use ($renew_mock): bool {
        try {
            LicenceRenewal::fetch('A', 'B', $renew_mock([new Response(502, [], '<html>Bad gateway</html>')]));
        } catch (Throwable) {
            return true;
        }

        return false;
    })());
// The route of the browser: administrators only, POST only, the answer checked like the server's
$renew_route = static fn(string $method, array $values = []) => (new LicenceController())->renew(Request::create('/plugins/menumanager/licence/renew', $method, $values));
// (the route works with today's date: the test key ended long ago, so nothing is due and nothing
// is taken – a browser cannot hand in a key while no renewal is due)
check('route: nothing due today: an answer of the browser changes nothing, not even a valid later key', json_decode((string) $renew_route('POST', ['status' => 'current'])->getContent(), true) === ['status' => '']
    && (json_decode((string) $renew_route('POST', ['status' => 'renewed', 'key' => $renew_new, 'name' => 'Example Corp.'])->getContent(), true)['status'] ?? 'x') === ''
    && Licence::normalize(Licence::stored()) === Licence::normalize($renew_old));
$renew_rights = $_SESSION['glpiactiveprofile'];
$_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
try {
    $renew_route('POST', ['status' => 'current']);
    $renew_denied = false;
} catch (AccessDeniedHttpException) {
    $renew_denied = true;
} finally {
    $_SESSION['glpiactiveprofile'] = $renew_rights;
}
try {
    $renew_route('GET');
    $renew_get = false;
} catch (MethodNotAllowedHttpException) {
    $renew_get = true;
}
check('… only for users who may enter licences, only POST', $renew_denied && $renew_get);
check('the automatic action is registered with a stored key', Licence::store($renew_new, 'Example Corp.') === '' && (new CronTask())->getFromDBbyName(LicenceRenewal::class, LicenceRenewal::CRON_NAME));
check('the setting: switched off and on with the settings of the editor', (static function (): bool {
    (new SettingsController())->settings(Request::create('/plugins/menumanager/settings', 'POST', [LicenceRenewal::ENABLED_KEY => 'off']));
    $off = !LicenceRenewal::enabled();
    (new SettingsController())->settings(Request::create('/plugins/menumanager/settings', 'POST', [LicenceRenewal::ENABLED_KEY => 'on']));

    return $off && LicenceRenewal::enabled();
})());
Licence::remove();
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [LicenceRenewal::STATE_KEY, LicenceRenewal::ENABLED_KEY]);

section('Extending the licence during the year');
check('isUpdate: later is an update; the same day only with more users (0 = any number)', LicenceRenewal::isUpdate('2027-01-01', 25, '2027-06-01', 5)
    && LicenceRenewal::isUpdate('2027-01-01', 25, '2027-01-01', 30) && LicenceRenewal::isUpdate('2027-01-01', 25, '2027-01-01', 0)
    && !LicenceRenewal::isUpdate('2027-01-01', 25, '2027-01-01', 25) && !LicenceRenewal::isUpdate('2027-01-01', 25, '2027-01-01', 10)
    && !LicenceRenewal::isUpdate('2027-01-01', 0, '2027-01-01', 4095) && !LicenceRenewal::isUpdate('2027-01-01', 5, '2026-12-31', 50));
// The stored licence: Example Corp. for 1 user until 2205-06-07 (far from its end), this GLPI over it since 2026-11-20
$extend_set = static function (string $over): void {
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY_ONE_USER), 'pro_name' => MM_TEST_NAME,
        LicenceRenewal::STATE_KEY => '', Pro::OVER_SINCE_KEY => $over, Pro::USERS_CHECKED_KEY => '2026-11-27']);
    LicenceRenewal::setEnabled(true);
};
$extend_set('');
check('not due far from the end while the users fit', LicenceRenewal::due('2026-11-27') === null);
$extend_set('2026-11-20');
$extend_due = LicenceRenewal::due('2026-11-27');
check('due while there are more users than the licence ("extend", since the first day over it), with the users of the key', ($extend_due['reason'] ?? '') === 'extend'
    && ($extend_due['since'] ?? '') === '2026-11-20' && ($extend_due['users'] ?? -1) === 1, (string) json_encode($extend_due));
check('… the browser asks after 2 days without an answer, counted from that day', !LicenceRenewal::browserNeeded('2026-11-21 12:00:00') && LicenceRenewal::browserNeeded('2026-11-22 00:00:01'));
check('"current": noted with the reason, the text says no extended key yet', LicenceRenewal::check(false, $renew_current, '2026-11-27 08:00:00') === 'current'
    && LicenceRenewal::state()['reason'] === 'extend' && LicenceRenewal::statusText(LicenceRenewal::state()) === sprintf(__('Last checked: %s – no extended key yet (more users than the licence is for).', 'menumanager'), Html::convDateTime('2026-11-27 08:00:00')));
check('a key of the same licence for fewer users (any number → 1): not taken; a licence for any number of users is never due for an extension', (static function () use ($extend_set): bool {
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY)]);
    $due   = LicenceRenewal::due('2026-11-27');
    $taken = LicenceRenewal::apply(MM_TEST_KEY_ONE_USER, MM_TEST_NAME, ['key' => MM_TEST_KEY, 'name' => MM_TEST_NAME, 'until' => '2205-06-07', 'users' => 0], '2026-11-27');
    $kept  = Licence::normalize(Licence::stored()) === Licence::normalize(MM_TEST_KEY);
    $extend_set('2026-11-20');

    return $due === null && $taken === null && $kept;
})());
check('an extended key (same last day, any number of users instead of 1): taken, noted as "extended" with its users', LicenceRenewal::handle(['status' => 'renewed', 'key' => MM_TEST_KEY, 'name' => MM_TEST_NAME], 'server', '2026-11-27 09:00:00') === 'renewed'
    && Licence::normalize(Licence::stored()) === Licence::normalize(MM_TEST_KEY) && LicenceRenewal::state()['kind'] === 'extended' && LicenceRenewal::state()['users'] === '0'
    && LicenceRenewal::statusText(LicenceRenewal::state()) === sprintf(__('Last checked: %1$s – licence extended to %2$s (valid until %3$s).', 'menumanager'), Html::convDateTime('2026-11-27 09:00:00'), __('any number of users', 'menumanager'), Html::convDate('2205-06-07')));
check('… the same key again: refused (no update)', (static function () use ($extend_set): bool {
    $extend_set('2026-11-20');
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY_ONE_USER)]);

    return LicenceRenewal::handle(['status' => 'renewed', 'key' => MM_TEST_KEY_ONE_USER, 'name' => MM_TEST_NAME], 'server', '2026-11-27 10:00:00') === 'refused';
})());
check('an extension taken over by hand or after buying is noted; a new or later licence is not', LicenceRenewal::noteTaken(['until' => '2205-06-07', 'users' => 1], ['until' => '2205-06-07', 'users' => 0], 'test', '2026-11-27 11:00:00')
    && LicenceRenewal::state()['kind'] === 'extended' && !LicenceRenewal::noteTaken(null, ['until' => '2205-06-07', 'users' => 0], 'test')
    && !LicenceRenewal::noteTaken(['until' => '2027-01-01', 'users' => 1], ['until' => '2205-06-07', 'users' => 1], 'test'));
// "Extend licence": the address of the extension with licensee, key and users only in the fragment
$extend_url = Cast::string($pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com', 'upgrade' => '1']))['url'] ?? '');
[$extend_page, $extend_fragment] = explode('#', $extend_url, 2) + ['', ''];
parse_str(substr($extend_fragment, strlen('upgrade?')), $extend_values);
check('"Extend licence": the prices with return and token, licensee, key and users only after "#upgrade?"', str_contains($extend_page, 'token=') && str_contains($extend_page, 'return=')
    && str_starts_with($extend_fragment, 'upgrade?') && ($extend_values['name'] ?? '') === MM_TEST_NAME && Licence::normalize(Cast::string($extend_values['key'] ?? '')) === Licence::normalize(MM_TEST_KEY_ONE_USER)
    && ($extend_values['users'] ?? '') === (string) Pro::countUsers() && !str_contains($extend_page, Licence::normalize(MM_TEST_KEY_ONE_USER)), $extend_url);
// A licence for more users than are active (Müller & Söhne GmbH, 25 users): its users are sent, not the active ones
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY_UMLAUT), 'pro_name' => 'Müller & Söhne GmbH']);
$extend_more = Cast::string($pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com', 'upgrade' => '1']))['url'] ?? '');
parse_str(substr(explode('#', $extend_more, 2)[1] ?? '', strlen('upgrade?')), $extend_more_values);
check('… a licence for more users than are active: its users (25) in the fragment and the query', Pro::countUsers() < 25 && ($extend_more_values['users'] ?? '') === '25'
    && str_contains(explode('#', $extend_more, 2)[0], 'users=25'), $extend_more);
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY_ONE_USER), 'pro_name' => MM_TEST_NAME]);
check('… "See all Pro functions" (no upgrade) has no fragment', !str_contains(Cast::string($pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com']))['url'] ?? '#'), '#'));

section('Short licence key');
$short_key = 'K7Q2M-9XH4T-PB3WD-6NZRA';
Licence::remove();
// developer-labs.com as the tests answer for it: the signed key of Example Corp. with its short key
$short_fetch = static fn(string $name, string $key): array => Licence::normalize($key) === Licence::normalize($short_key) && LicenceKey::normalizeName($name) === LicenceKey::normalizeName(MM_TEST_NAME)
    ? ['ok' => true, 'status' => 'renewed', 'key' => MM_TEST_KEY, 'short' => $short_key, 'name' => MM_TEST_NAME, 'until' => '2205-06-07', 'users' => 0, 'subscription' => false]
    : ['ok' => false, 'status' => 'unknown'];
check('activate: a short key with its licensee fetches and stores the signed key and the short key', LicenceRenewal::activate('example corp.', strtolower(str_replace('-', ' ', $short_key)), $short_fetch) === ['error' => '', 'browser' => false]
    && Licence::stored() === MM_TEST_KEY && Licence::storedShort() === $short_key && Licence::shownKey() === $short_key && Pro::status()['state'] === 'licensed');
check('… a wrong licensee or key: "not found", nothing changed', LicenceRenewal::activate('Other Corp.', $short_key, $short_fetch)['error'] !== '' && Licence::storedShort() === $short_key);
check('… not reached: the browser asks', LicenceRenewal::activate(MM_TEST_NAME, $short_key, static function (): array {
    throw new RuntimeException('Could not resolve host');
}) === ['error' => '', 'browser' => true]);
check('… an answer with a forged signed key is refused (checked offline)', LicenceRenewal::takeAnswer(['status' => 'renewed', 'key' => MM_TEST_KEY_FORGED, 'name' => MM_TEST_NAME, 'short' => $short_key], $short_key) !== '');
check('… the page: the short key in the field, the signed one folded away as offline key', (static function () use ($pro_render, $short_key): bool {
    [$page] = $pro_render();

    return preg_match('~id="mm-pro-code"[^>]*value="' . preg_quote($short_key, '~') . '"~', $page) === 1 && str_contains($page, 'id="mm-pro-offline"') && str_contains($page, MM_TEST_KEY);
})());
check('… a signed key of another licensee drops the short key; a renewal of the same keeps it', Licence::store(MM_TEST_KEY_ONE_USER, MM_TEST_NAME) === '' && Licence::storedShort() === $short_key
    && Licence::store(MM_TEST_KEY_UMLAUT, 'Müller & Söhne GmbH') === '' && Licence::storedShort() === '');
check('… a renewal answer brings the short key when none is stored', (static function () use ($short_key): bool {
    LicenceRenewal::fetchShort(static fn(): array => ['status' => 'current', 'short' => $short_key]);

    return Licence::storedShort() === $short_key;
})());
Licence::remove();
check('… removing the licence removes the short key', Licence::storedShort() === '');

section('Renewal with the loyalty discount');
// The stored licence: Example Corp. ending on 2026-01-01 (MM_TEST_KEY_EXPIRED), no answer about a subscription yet
Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY_EXPIRED), 'pro_name' => MM_TEST_NAME, LicenceRenewal::STATE_KEY => '']);
check('discount: offered from 30 days before until 30 days after the end, not before or after', LicenceRenewal::discount('2025-12-02') !== null
    && (LicenceRenewal::discount('2025-12-02')['days_left'] ?? 0) === 30 && LicenceRenewal::discount('2026-01-31') !== null
    && (LicenceRenewal::discount('2026-01-31')['days_left'] ?? 0) === -30 && LicenceRenewal::discount('2025-12-01') === null && LicenceRenewal::discount('2026-02-01') === null);
check('… also with "Renew automatically" switched off', (static function (): bool {
    LicenceRenewal::setEnabled(false);
    $offered = LicenceRenewal::discount('2026-01-10') !== null;
    LicenceRenewal::setEnabled(true);

    return $offered;
})());
check('an answer "subscription": true is kept and hides the offer; false shows it', LicenceRenewal::handle(['status' => 'current', 'subscription' => true], 'server', '2026-01-10 08:00:00') === 'current'
    && LicenceRenewal::state()['subscription'] === '1' && LicenceRenewal::discount('2026-01-10') === null
    && LicenceRenewal::handle(['status' => 'current', 'subscription' => false], 'server', '2026-01-11 08:00:00') === 'current'
    && LicenceRenewal::state()['subscription'] === '0' && LicenceRenewal::discount('2026-01-10') !== null);
check('… an answer without the field changes nothing', LicenceRenewal::handle(['status' => 'current'], 'server', '2026-01-12 08:00:00') === 'current' && LicenceRenewal::state()['subscription'] === '0');
check('… no offer without a stored key, or far from the end (MM_TEST_KEY ends 2205-06-07)', (static function (): bool {
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY)]);
    $far = LicenceRenewal::discount('2026-11-29') === null;
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => '']);
    $none = LicenceRenewal::discount('2026-01-10') === null;
    Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['pro_code' => Licence::normalize(MM_TEST_KEY_EXPIRED)]);

    return $far && $none;
})());
// (the route works with today's date: the test key ended on 2026-01-01, so today is outside the period – the
// renewal link is then the plain one; inside it, the fragment "#renewal?" with licensee, key and users)
$renewal_url = Cast::string($pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com', 'renewal' => '1']))['url'] ?? '');
check('"Renew licence" outside the period: no fragment (the plain prices with return and token)', !str_contains($renewal_url, '#') && str_contains($renewal_url, 'token='), $renewal_url);
Licence::remove();
check('… without a stored key: the plain prices, no fragment', !str_contains(Cast::string($pro_answer($pro_licence(['operation' => 'buy_link', 'origin' => 'https://glpi.example.com', 'upgrade' => '1']))['url'] ?? '#'), '#'));
Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, [LicenceRenewal::STATE_KEY, LicenceRenewal::ENABLED_KEY, Pro::OVER_SINCE_KEY, Pro::USERS_CHECKED_KEY]);

// Back to the trial for the rest (the settings are restored at the end anyway)
Pro::setTrialStart(date('Y-m-d'));
LayoutRepository::delete('central', 0);

finish();
