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

namespace GlpiPlugin\Menumanager\Controller;

use Config;
use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Backup;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Frequent;
use GlpiPlugin\Menumanager\HelpRatings;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\LicenceRenewal;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Recent;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;
use GlpiPlugin\Menumanager\Sync;
use Plugin;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function Safe\preg_match;

/**
 * Settings of the editor for the logged-in user (dialog "Settings", editor.js): POST with the
 * settings (see Preferences), answers with the settings as saved. For everybody who may open the
 * editor. "max_versions" (number of versions kept per layout) applies to all layouts and users:
 * only taken with the right to change the layouts (UPDATE), else ignored; while the Pro functions are
 * switched off at most LayoutRepository::MAX_VERSIONS_FREE (more is limited to it, the answer then
 * has "max_versions_limited" with the message). "clear_recent=1" empties
 * the user's list "Recently viewed" (see Recent::clear()), "clear_frequent=1" the counts of
 * "Frequently visited" (see Frequent::clear()). "hide_pro_hints" ("on" / "off", setting "Hide Pro
 * hints" of the tab Expert, for all users): only taken from users who may reset everything (they see
 * that tab), switched on only with a licence (Pro::setHintsHidden()); the answer has it as saved.
 * "licence_renew" ("on" / "off", "Renew automatically" of the tab Info, see LicenceRenewal): the same
 * right; the answer has it as saved.
 */
final class SettingsController extends AbstractController
{
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/settings', name: 'settings')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function settings(Request $request): Response
    {
        if (!Rights::canRead() && !Rights::canPersonal()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }

        // Settings not sent keep their saved values (e.g. the extra menu saves only "panel_fold")
        $users_id = Cast::int(Session::getLoginUserID());
        if ($request->request->get('clear_recent') === '1') {
            Recent::clear($users_id);
            $request->request->remove('clear_recent');
        }
        // "Forget" of "Frequently visited": the user's counts (see Frequent::clear())
        if ($request->request->get('clear_frequent') === '1') {
            Frequent::clear($users_id);
            $request->request->remove('clear_frequent');
        }
        // The extra menu is a Pro function: after the trial without an unlocking its state is frozen
        // for every user (as the sections marked for it, see Pro::freeze()) – switched on or off and
        // its width stay as they are (the settings show them locked)
        $saved = Preferences::save($users_id, Preferences::keepFrozen($users_id, $request->request->all()) + Preferences::get($users_id));
        $limited = [];
        if (Rights::canUpdate() && $request->request->has('max_versions')) {
            $versions = $request->request->getInt('max_versions');
            // More than MAX_VERSIONS_FREE is a Pro function: limited to it while they are switched off
            if ($versions > LayoutRepository::MAX_VERSIONS_FREE && !Pro::usable()) {
                $versions = LayoutRepository::MAX_VERSIONS_FREE;
                $limited  = ['max_versions_limited' => sprintf(
                    __('Without the Pro functions at most %d versions are kept per layout: the number was set to %d.', 'menumanager'),
                    LayoutRepository::MAX_VERSIONS_FREE,
                    LayoutRepository::MAX_VERSIONS_FREE,
                )];
            }
            LayoutRepository::setMaxVersions($versions);
        }
        // "Hide Pro hints": a refused switching on (no licence) is simply not stored – the switch is
        // locked in the tab Expert then anyway
        if (self::canReset() && $request->request->has(Pro::HIDE_HINTS_KEY)) {
            Pro::setHintsHidden($request->request->get(Pro::HIDE_HINTS_KEY) === 'on');
        }
        // "Renew the licence automatically" (tab Info, see LicenceRenewal): for the whole installation
        if (self::canReset() && $request->request->has(LicenceRenewal::ENABLED_KEY)) {
            LicenceRenewal::setEnabled($request->request->get(LicenceRenewal::ENABLED_KEY) === 'on');
        }

        return JsonAnswer::of($saved + [
            'max_versions'               => LayoutRepository::maxVersions(),
            Pro::HIDE_HINTS_KEY          => Pro::hintsHiddenSetting() ? 'on' : 'off',
            LicenceRenewal::ENABLED_KEY  => LicenceRenewal::enabled() ? 'on' : 'off',
        ] + $limited);
    }

    /**
     * Stores the rating of a chapter or question of the help (POST: key, rating 1–5, sent = 1 if
     * the comment went to developer-labs.com, see HelpRatings). Answers with all ratings of the
     * user, or 400 for an invalid key or rating.
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/helprating', name: 'help_rating')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function helpRating(Request $request): Response
    {
        if (!Rights::canRead() && !Rights::canPersonal()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $ratings = HelpRatings::rate(
            Cast::int(Session::getLoginUserID()),
            Cast::string($request->request->all()['key'] ?? ''),
            Cast::int($request->request->all()['rating'] ?? 0),
            ($request->request->all()['sent'] ?? '') === '1',
        );
        return JsonAnswer::of($ratings === null ? ['error' => 'invalid'] : ['ratings' => (object) $ratings], $ratings === null ? 400 : 200);
    }

    /**
     * "Back to my menu" (POST, hint at the top of the pages, see MenuHook::viewHint()): the menu
     * shows the layout that applies to the user again instead of the one opened in the editor.
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    // Own name: "view" is the route of embedded websites (ViewController)
    #[Route('/endview', name: 'end_view')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function view(Request $request): Response
    {
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        MenuHook::endView();

        return JsonAnswer::of(['view' => null]);
    }

    /**
     * "Reset everything" (POST): removes all layouts, versions, own menus, favorites and settings
     * of the editor of all users, the number of versions and the appearance with the own logo – as
     * after a new installation, without uninstalling. The rights of the profiles and the settings of
     * the synchronisation stay. Only with the right to change the layouts and the GLPI configuration
     * (it concerns all users). A backup is written first; if that fails, nothing is deleted (500 with
     * "error", the reason for the user).
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/reset', name: 'reset')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function reset(Request $request): Response
    {
        if (!self::canReset()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }

        // Saved first: the editor offers to restore it (see Backup). If it could not be written,
        // nothing is deleted (with nothing stored there is nothing to lose: it goes on)
        if (Backup::write('reset') === Backup::FAILED) {
            return JsonAnswer::of(['error' => __('The backup could not be written, so nothing was deleted. Please check that GLPI may write to its folder files/_plugins/menumanager.', 'menumanager')], 500);
        }
        LayoutRepository::deleteAll();
        Preferences::deleteAll();
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['max_versions', 'stats', Pro::HIDE_HINTS_KEY]);
        Stats::reset();
        Appearance::reset();
        // The layouts of the last synchronisation are gone: the next one imports again
        Sync::forgetLastImport();
        Session::addMessageAfterRedirect(__('Everything of the Menu Manager was reset: GLPI shows its own menu again. A backup was made, which the editor offers to restore.', 'menumanager'));

        return JsonAnswer::of(['reset' => true]);
    }

    /**
     * Deactivates another plugin (button at a section of a plugin in the editor, after a question):
     * POST "plugin" = its key. Only with GLPI's right to change the configuration (as on Setup >
     * Plugins), only an active plugin, never the Menu Manager itself. GLPI's own deactivation
     * (Plugin::unactivate()): it applies at once, for all users.
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/plugin', name: 'plugin_deactivate')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function deactivatePlugin(Request $request): Response
    {
        if (!self::canDeactivatePlugins()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $key = strtolower(trim(Cast::string($request->request->get('plugin', ''))));
        $plugin = new Plugin();
        // ^[a-z0-9_]+$ = the key of a plugin (its directory): letters, digits and "_" only
        if ($key === 'menumanager' || preg_match('/^[a-z0-9_]+$/D', $key) !== 1 || !$plugin->getFromDBbyDir($key) || !Plugin::isPluginActive($key)) {
            return JsonAnswer::of(['error' => __('This plugin is not active (any more).', 'menumanager')], 400);
        }
        $plugin->unactivate(Cast::int($plugin->fields['id'] ?? 0));
        // Its state read again from the database (GLPI keeps the active plugins of the request)
        $stored = new Plugin();
        if (!$stored->getFromDBbyDir($key) || Cast::int($stored->fields['state'] ?? 0) === Plugin::ACTIVATED) {
            return JsonAnswer::of(['error' => __('The plugin could not be deactivated.', 'menumanager')], 500);
        }
        // (GLPI shows these messages as HTML: the name given by the plugin is escaped)
        Session::addMessageAfterRedirect(sprintf(__('The plugin "%s" was deactivated.', 'menumanager'), htmlspecialchars(Cast::string($plugin->fields['name'] ?? $key), ENT_QUOTES)));

        return JsonAnswer::of(['deactivated' => $key]);
    }

    /** Whether the user may deactivate plugins: GLPI's right to change the configuration. */
    public static function canDeactivatePlugins(): bool
    {
        return (bool) Session::haveRight(Config::$rightname, UPDATE);
    }

    /**
     * The backup made on uninstall or before "Reset everything" (see Backup): POST operation
     * "restore" (replaces everything stored now) or "discard". Same rights as resetting.
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/backup', name: 'backup')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function backup(Request $request): Response
    {
        if (!self::canReset()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }

        if ($request->request->get('operation') !== 'restore') {
            Backup::discard();
            Session::addMessageAfterRedirect(__('The backup was deleted.', 'menumanager'));

            return JsonAnswer::of(['done' => true]);
        }

        // The editor shows "error" as it is: it must say why nothing was restored
        $error = self::restoreError();
        if ($error !== null) {
            return JsonAnswer::of(['error' => $error[0]], $error[1]);
        }
        Session::addMessageAfterRedirect(__('The backup was restored.', 'menumanager'));

        return JsonAnswer::of(['done' => true]);
    }

    /**
     * Restores the backup; on failure the reason for the user and the HTTP status.
     *
     * @return array{0: string, 1: int}|null null if it was restored
     */
    private static function restoreError(): ?array
    {
        if (!is_file(Backup::path())) {
            return [__('There is no backup any more: it was restored or deleted in the meantime (perhaps in another tab or by another administrator). Reload the page.', 'menumanager'), 404];
        }
        if (Backup::info() === null) {
            return [__('The backup file cannot be read: it is damaged or not a backup of this plugin. Nothing was changed.', 'menumanager'), 422];
        }
        try {
            return Backup::restore() ? null : [__('The backup file cannot be read: it is damaged or not a backup of this plugin. Nothing was changed.', 'menumanager'), 422];
        } catch (Throwable $exception) {
            // (Backup::restore() rolls the tables back before it throws: they are as they were)
            return [sprintf(__('The backup could not be restored, the stored data was left as it was. Reason: %s', 'menumanager'), $exception->getMessage()), 500];
        }
    }

    /**
     * Whether the user may reset everything: right to change the layouts and the GLPI configuration.
     */
    public static function canReset(): bool
    {
        return Rights::canUpdate() && Session::haveRight(Config::$rightname, UPDATE) == true;
    }
}
