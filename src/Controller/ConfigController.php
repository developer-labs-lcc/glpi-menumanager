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

use CommonGLPI;
use Config;
use CronTask;
use DBmysql;
use DbUtils;
use Entity;
use Glpi\Controller\AbstractController;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Asset;
use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\Backup;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Changes;
use GlpiPlugin\Menumanager\Csrf;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\Footer;
use GlpiPlugin\Menumanager\Frequent;
use GlpiPlugin\Menumanager\Header;
use GlpiPlugin\Menumanager\HelpRatings;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\LicenceRenewal;
use GlpiPlugin\Menumanager\LinkTargets;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\MenuRenderer;
use GlpiPlugin\Menumanager\NativeMenu;
use GlpiPlugin\Menumanager\Placeholders;
use GlpiPlugin\Menumanager\PluginMenu;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\QrCode;
use GlpiPlugin\Menumanager\Recent;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;
use GlpiPlugin\Menumanager\SupportInfo;
use GlpiPlugin\Menumanager\Sync;
use GlpiPlugin\Menumanager\TargetCatalog;
use GlpiPlugin\Menumanager\Templates;
use GlpiPlugin\Menumanager\Transfer;
use GlpiPlugin\Menumanager\UploadScan;
use GlpiPlugin\Menumanager\UserMenu;
use Group;
use Html;
use Plugin;
use Preference;
use Profile;
use Profile_User;
use ProfileRight;
use SavedSearch;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Toolbox;
use User;
use UserEmail;

use function Safe\glob;
use function Safe\preg_match;

/**
 * The menu editor (Setup > Menu Manager, also Setup > Plugins > Menu Manager; the own menu from
 * My settings > My menu). Access by the right "Menu Manager" of the profile (see Rights):
 * READ shows the layouts of the interfaces and profiles, UPDATE changes them, PERSONAL lets the
 * user arrange an own menu.
 *
 * A "scope" says which layout is edited:
 * - "central" / "helpdesk": all profiles of the standard / simplified interface,
 * - "profile-<id>": one profile (replaces the layout for all profiles of its interface),
 * - "personal": the own menu of the logged-in user (replaces both for this user).
 *
 * @phpstan-import-type Entry from Layout
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Settings from Appearance as AppearanceSettings
 */
final class ConfigController extends AbstractController
{
    /**
     * Largest request of the editor with one layout (bytes of its JSON as sent): "Save", the
     * preview, the favorites. Checked before the JSON is read; a stored layout is limited anyway
     * (LayoutRepository::MAX_LAYOUT_BYTES), the request may hold a little more before cleaning.
     */
    public const MAX_LAYOUT_REQUEST_BYTES = 8 * 1024 * 1024;

    /**
     * Largest file imported through the editor ("Import", "Import all layouts"; bytes): the layouts
     * with their images (Base64). Checked before it is read, so a huge upload is refused at once.
     */
    public const MAX_IMPORT_REQUEST_BYTES = 64 * 1024 * 1024;

    /** The message about a request or file above $limit bytes (nothing was read or saved). */
    private static function tooLargeMessage(int $limit): string
    {
        return sprintf(__('The data is larger than %d MB, nothing was saved.', 'menumanager'), intdiv($limit, 1024 * 1024));
    }

    /**
     * Result of importAllData() when nothing was imported (also used by Sync for a source without
     * layouts): "skipped" profiles or users that do not exist here, "other_interface" profiles that
     * exist here only in the other interface, "unclear" several profiles of a name (name => ids),
     * "not_allowed" users whose own data needs the right to reset everything, "other_person" users
     * whose login exists here for a different person, "changed" / "hidden" entries adapted (see
     * Transfer::adapt()), "unnamed" entries hidden as the file does not name their profiles, groups
     * or entities, "unknown_logins" logins of "only for / not for these users" that do not exist here,
     * "pro_kept" settings of Pro functions kept as stored as they are switched off (see keepPro()),
     * "synced" layouts left out as they come from the source of the synchronisation (Sync::isLocked()),
     * "stored" the layouts for all profiles and of profiles saved here ("<interface>:<profiles_id>",
     * not own menus; Sync remembers them to follow a reset at the source).
     */
    public const IMPORT_NONE = ['error' => '', 'imported' => 0, 'skipped' => [], 'other_interface' => [], 'unclear' => [], 'not_allowed' => [], 'other_person' => [],
        'changed' => [], 'hidden' => [], 'unnamed' => [], 'unknown_logins' => [], 'pro_kept' => false, 'stored' => [], 'synced' => [], 'too_large' => []];

    #[Route('/config', name: 'config')]
    // Users of the simplified interface may arrange their own menu too; rights are checked below.
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function config(Request $request): Response
    {
        $can_read     = Rights::canRead();
        $can_update   = Rights::canUpdate();
        $can_personal = Rights::canPersonal();
        if (!$can_read && !$can_personal) {
            throw new AccessDeniedHttpException();
        }
        $root_doc = Asset::rootDoc();
        $action   = $root_doc . '/plugins/menumanager/config';

        // The scope is in the address, also for the form (its action contains it). Without the
        // right to see the layouts of the profiles, only the own menu is available.
        // Without a scope in the address: the layout that applies to the user now (own menu, else
        // the layout of the own profile, else the one for all profiles), so changes show at once
        $applied = self::getAppliedScope($can_read, $can_personal);
        // "My favorites": stored apart from the layouts (see favorites())
        if ($request->query->get('scope') === 'favorites' && $can_personal) {
            return $this->favorites($request, $action, $can_read, $can_personal, $applied);
        }
        $scope = self::parseScope((string) $request->query->get('scope', $applied));
        if ($scope === null || ($scope[0] === 'personal' ? !$can_personal : !$can_read)) {
            $scope = self::parseScope($can_read ? 'central' : 'personal');
            assert($scope !== null);
        }
        [$scope_key, $interface, $profiles_id, $users_id] = $scope;
        $personal = $users_id > 0;
        // Layouts of the profiles can only be seen with READ, changed with UPDATE.
        $readonly = !$personal && !$can_update;
        $redirect = $action . '?scope=' . rawurlencode($scope_key);

        // "Edit menu entry" on the page of an embedded website: the editor opens the dialog of
        // this entry at once ("edit" = id of the entry) and, with "back", returns to that page
        // after saving.
        $edit = Layout::sanitizeKey($request->query->get('edit', ''));
        $back = $request->query->getBoolean('back');
        $query = ['scope' => $scope_key] + ($edit !== '' ? ['edit' => $edit] : []) + ($back ? ['back' => 1] : []);

        if ($request->getMethod() === 'POST') {
            if ($readonly) {
                throw new AccessDeniedHttpException();
            }

            return $this->change($request, $scope, $redirect, $root_doc, $edit, $back);
        }
        if ($request->getMethod() !== 'GET') {
            throw new MethodNotAllowedHttpException(['GET', 'POST']);
        }

        $current_profile = MenuHook::getProfileId();
        $native = match (true) {
            // Own menu: the menu of the user's current profile
            $personal        => NativeMenu::forProfile($current_profile) ?? [],
            $profiles_id > 0 => NativeMenu::forProfile($profiles_id) ?? [],
            default          => NativeMenu::forInterface($interface),
        };
        $own = LayoutRepository::find($interface, $profiles_id, $users_id);
        // Without an own layout, the editor starts from the one that applies now: for a profile
        // the layout for all profiles, for the own menu the one of the user's profile.
        $inherited = null;
        if ($own === null && $personal) {
            $inherited = LayoutRepository::findEffective($interface, $current_profile);
        } elseif ($own === null && $profiles_id > 0) {
            $inherited = LayoutRepository::find($interface, 0);
        }

        // "Take over the layout of": another stored layout of the same interface as the start,
        // shown in the editor but not saved yet (layouts of the profiles only).
        $from = self::parseScope((string) $request->query->get('from', ''));
        $copied = !$personal && $can_update && $from !== null && $from[3] === 0 && $from[1] === $interface && $from[0] !== $scope_key
            ? LayoutRepository::find($from[1], $from[2])
            : null;

        // Starting from an inherited layout: its appearance is not taken along – a layout without an
        // own appearance gets the one of the next level (see LayoutRepository::findAppearance())
        if ($copied === null && $own === null && $inherited !== null) {
            unset($inherited['appearance']);
        }
        // The own menu without an own layout yet starts from the layout of the profile, as the user
        // sees it in the menu: without the own sections and links shown to others only, and without
        // the logins of other users (see Layout::visibleOnly()). Saving then stores only that.
        // ($inherited itself stays unchanged: it is compared with the layout that applies below)
        $start = $personal && $own === null && $inherited !== null
            ? Layout::visibleOnly($inherited, $current_profile, Audience::current())
            : $inherited;
        $layout = Layout::complete($copied ?? $own ?? $start ?? ['sectors' => []], $native);

        // Export: the layout as shown in the editor, as a JSON file
        if ($request->query->getBoolean('export_all') && !$personal) {
            // Own menus only for users who may change layouts; those of other users (and their
            // favorites and personal settings) only with the right to reset everything, see
            // exportAllData(). With READ only: no names of objects the user may not open
            return self::jsonDownload(self::exportAllData($request->query->getBoolean('own') && $can_update, SettingsController::canReset(), !$can_update), 'all');
        }
        if ($request->query->getBoolean('export')) {
            // (only names of objects the user may open: in the own menu, and with READ only)
            return self::export($layout, $scope_key, $interface, $personal, $personal || $readonly);
        }

        if ($personal) {
            $state = $own !== null
                ? __('This is your own menu. It applies to you only.', 'menumanager')
                : __('You use the menu of your profile (shown below). Saving creates your own menu, which applies to you only.', 'menumanager');
        } elseif ($profiles_id > 0) {
            $state = $own !== null
                ? __('This profile has an own layout. It replaces the layout for all profiles.', 'menumanager')
                : ($inherited !== null
                    ? __('This profile uses the layout for all profiles (shown below). Saving creates an own layout for this profile.', 'menumanager')
                    : __('This profile uses the menu of GLPI. Saving creates an own layout for this profile.', 'menumanager'));
        } else {
            $state = $own !== null
                ? __('This layout applies to all profiles of this interface without an own layout.', 'menumanager')
                : __('No layout saved yet: the menu of GLPI is shown below. Saving creates the layout for all profiles of this interface.', 'menumanager');
        }
        if ($copied !== null) {
            $state = sprintf(
                __('Taken over from "%s" – not saved yet. Check it and save it to use it here.', 'menumanager'),
                self::getScopeLabel($from[0] ?? ''),
            );
        }
        if ($readonly) {
            $state .= ' ' . __('You may look at this layout, but not change it.', 'menumanager');
        }

        // The menu shows the chosen layout as stored (else the one it starts from), so saved changes
        // show at once – also when another layout applies to the user (own menu, layout of the own
        // profile). Then it stays shown on the other pages too ("view", in the session: until "Back
        // to my menu", the layout that applies is opened here, or the next login), with a hint at
        // the top; own entries limited to profiles are checked for the chosen profile.
        $shadow = null;
        if (Session::getCurrentInterface() === $interface) {
            $users_now = $can_personal ? Cast::int(Session::getLoginUserID()) : 0;
            if (($own ?? $inherited) === LayoutRepository::findEffective($interface, $current_profile, $users_now)) {
                MenuHook::endView();
            } else {
                // Limits to profiles: checked for the profile of the layout; for the layout of all
                // profiles and the own menu (0) for the profile the user has at that moment, also
                // after switching profiles (see MenuHook::getLimitsProfileId())
                MenuHook::setView($interface, $scope_key, $profiles_id, $personal, $profiles_id);
                $shadow = [
                    // As on the other pages (MenuHook::viewHint()), without "chosen in the Menu Manager"
                    'text' => MenuHook::viewSentence($personal, $profiles_id) . '.',
                    // No private preview: saved changes of a shared layout apply to its users at once
                    'warning' => $personal ? '' : __('Changes saved in it apply at once to all users of this layout.', 'menumanager'),
                    // The layout that applies to the user (own menu, layout of the own profile, …)
                    'link' => __('Edit my menu', 'menumanager'),
                    'url'  => $action . '?scope=' . rawurlencode($applied),
                ];
            }
        }

        // The appearance this layout gets without an own one: of the next levels (an own menu: the
        // profile, then all profiles; a profile: all profiles; all profiles: GLPI's)
        $inherited_appearance = match (true) {
            $personal        => LayoutRepository::findAppearance($interface, $current_profile),
            $profiles_id > 0 => LayoutRepository::findAppearance($interface, 0),
            default          => ['settings' => null, 'from' => '', 'parts' => []],
        };
        $sync = Sync::settings();
        // State of the Pro functions (badges, notes, the licence in the tab Info): for users who may
        // change the layouts; starts the trial on the first visit of such a user (see Pro::status())
        $pro = $can_update ? Pro::status() + ['can_licence' => SettingsController::canReset()] : null;
        // The automatic renewal of a bought licence (tab Info, note at the top; see LicenceRenewal):
        // switched on, the last check as text, and whether the key is known as a subscription (not
        // "unknown": a key made by hand is renewed by hand)
        if ($pro !== null && $pro['can_licence']) {
            $renew_state = LicenceRenewal::state();
            $pro['renew'] = [
                'enabled'      => LicenceRenewal::enabled(),
                'text'         => LicenceRenewal::statusText($renew_state),
                // (only when developer-labs.com said so – before, nothing is known: a licence for 12 months gets the
                // reminder with the button of the loyalty discount, see "discount")
                'subscription' => $renew_state['subscription'] === '1',
            ];
        }
        // The stored licence key in its field of the tab Licence (so it can be seen that it is stored and be copied):
        // the short key if known, else the signed one; with a short key the signed one ("offline key", for a GLPI
        // without internet) folded away below it – only for users who may enter licences, like the tab itself;
        // nowhere else on the page
        if ($pro !== null) {
            $pro['stored_key']  = $pro['can_licence'] ? Licence::shownKey() : '';
            $pro['offline_key'] = $pro['can_licence'] && Licence::storedShort() !== '' ? Licence::stored() : '';
        }
        // "Renew licence (20 % loyalty discount)" (tab Licence, note at the top): only in its period, see
        // LicenceRenewal::discount()
        if ($pro !== null) {
            $pro['discount'] = LicenceRenewal::discount() !== null;
        }
        if (!Pro::usable()) {
            // Without the Pro functions every layout keeps at most MAX_VERSIONS_FREE unnamed versions:
            // those kept during the trial (or with a higher setting) are removed now, not only when
            // each layout is saved the next time
            LayoutRepository::pruneVersions();
        }
        $editor = self::editorData($layout, [
            // (the data of editor.js: without the stored licence key, which only its field in the tab shows)
            'pro'       => $pro === null ? null : array_diff_key($pro, ['stored_key' => true, 'offline_key' => true]),
            // Synchronisation with other installations: only for users who may reset everything,
            // the key opens all layouts
            'sync'      => SettingsController::canReset() ? $sync : null,
            'sync_url'  => Asset::rootDoc() . '/plugins/menumanager/syncsettings',
            // A layout taken over from another scope is a change that is not saved yet
            'dirty'     => $copied !== null,
            // The user menu (section at the top of the editor), for users who may change the layout
            'usermenu'  => !$readonly ? UserMenu::complete($layout['usermenu'] ?? null) : null,
            // For "Reset to GLPI default" of a section: GLPI's user menu and the keys of the entries
            // of each section of GLPI in GLPI's order
            'usermenu_default' => UserMenu::complete(null),
            // Profiles per interface (interface => id => name), for "Import all layouts": which ones
            // are found, and the choice among several of the same name – only among the profiles of
            // the layout's interface (see importAllData())
            'profile_names' => $readonly || $personal ? (object) [] : array_map(static fn(string $interface): object => (object) NativeMenu::getProfiles($interface), array_combine(LayoutRepository::INTERFACES, LayoutRepository::INTERFACES)),
            // Own menus, favorites and personal settings of other users in "Export all layouts" /
            // "Import all layouts": only with the right to reset everything
            'can_own_menus' => SettingsController::canReset(),
            // The footer (section at the bottom of the editor, see Footer): the stored one or an
            // empty one
            'footer'    => Footer::complete($layout['footer'] ?? null),
            // The header (section at the top of the editor, see Header): the stored one or an empty one
            'header'    => Header::complete($layout['header'] ?? null),
            // The profile the preview shows first: the user's own one
            'current_profile'  => MenuHook::getProfileId(),
            'native_order'     => (object) self::nativeOrder($native),
            // The plugin each entry and section comes from (badge and filter), and the sub-pages of
            // the entries (buttons on their pages) to add as own links
            'plugins'   => self::pluginOrigins($native, $layout),
            'subpages'  => (object) PluginMenu::subPages($native),
            // Deactivating the plugin of a section (GLPI's right to change the configuration)
            'plugin_url' => SettingsController::canDeactivatePlugins() && !$readonly ? $root_doc . '/plugins/menumanager/plugin' : '',
            'usermenu_fixed' => UserMenu::FIXED_TEXT,
            // The own appearance of this layout (null: it takes the one of the next level, "appearance_inherited",
            // which comes from "appearance_from": "personal", "profile", "all" or '' = GLPI); its parts
            // listed in "inherit" likewise, each from the level of "appearance_from_parts" (part => level)
            'appearance' => $layout['appearance'] ?? null,
            'appearance_inherited' => Appearance::sanitize($inherited_appearance['settings'] ?? []),
            // GLPI's settings: the values a part switched off has in layouts saved before its own
            // values were kept (editor.js keptValuesOf(): such a part starts from the inherited ones)
            'appearance_defaults' => Appearance::defaults(),
            'appearance_from' => $inherited_appearance['from'],
            'appearance_from_parts' => (object) $inherited_appearance['parts'],
            'upload_url' => $root_doc . '/plugins/menumanager/appearance/upload',
            'image_url'  => $root_doc . '/plugins/menumanager/image/',
            // Own CSS of the appearance (settings, tab "Expert"): the parts and their menus, only for
            // users who may reset everything and change this layout (see keepOwnCss())
            'own_css'    => !$readonly && SettingsController::canReset() ? ['parts' => self::ownCssParts(), 'groups' => self::ownCssGroups(), 'live_class' => Appearance::CSS_LIVE_CLASS, 'max_length' => Appearance::CSS_MAX_LENGTH] : null,
            // Colours of the menus: the sections of the editor look like in the menu
            'looks'     => self::looks(Appearance::withInherited($layout['appearance'] ?? null, $inherited_appearance['settings'])),
            // Stored as shown: "Save" without changes does nothing (without a stored layout it creates one)
            'saved'     => $own !== null && $copied === null,
            'readonly'  => $readonly,
            // The layout comes from the source of the synchronisation (Sync::isLocked()): editor.js shows
            // it locked (its controls stay clickable and say why); the server refuses changes anyway
            'sync_locked' => !$readonly && Sync::isLocked($interface, $profiles_id, $users_id) ? Sync::lockMessage(false) : '',
            // Profiles an own section or link can be limited to (only in the layout for all profiles)
            'profiles'  => $profiles_id > 0 || $personal ? (object) [] : (object) NativeMenu::getProfiles($interface),
            // Groups and entities it can be limited to (shared layouts only: an own menu is one user's)
            'groups'    => $personal ? (object) [] : (object) self::getGroupNames(),
            'entities'  => $personal ? (object) [] : (object) self::getEntityNames(),
            // Rights of GLPI and users it can be limited to (shared layouts only); the search for
            // users only for those who may see the users of GLPI (logins can be typed anyway)
            'rights'       => $personal ? [] : self::getRightChoices(),
            'right_levels' => self::getRightLevels(),
            'users_url'    => !$personal && Session::haveRight(User::$rightname, READ) ? $root_doc . '/plugins/menumanager/users' : '',
            // A saved version as JSON, for "Compare" (see version())
            'version_url'  => $root_doc . '/plugins/menumanager/version',
            // "Who sees it?" and "Clean up" (Pro functions, see ToolsController): for who may change
            // this layout; templates of the main menu (free) to start from
            'whynot_url'   => !$readonly ? $root_doc . '/plugins/menumanager/whynot' : '',
            'cleanup_url'  => !$readonly ? $root_doc . '/plugins/menumanager/cleanup' : '',
            'template_url' => !$readonly ? $root_doc . '/plugins/menumanager/template' : '',
            'templates'    => !$readonly ? Templates::choices($interface) : [],
            // Another user than oneself can be checked by who may see the users of GLPI
            'whynot_others' => !$personal && Session::haveRight(User::$rightname, READ),
            // Usage statistics: clicks per entry of this layout (shared layouts only, see Stats) –
            // of the profile of a profile's layout, else of all profiles – and the day of the last
            // click (for "Hide unused entries")
            'stats'     => $personal ? null : self::statsData($layout, $profiles_id),
            'interface' => $interface,
            'scope'     => $scope_key,
            // Saved searches of GLPI to choose as the target of a link
            'searches'  => self::getSavedSearches($personal),
            // Forms, articles, documents and new tickets to choose as the target of a link
            'targets'   => TargetCatalog::choices($interface),
            // Entry whose dialog opens at once (see "edit" above)
            'edit'      => $edit,
        ]);

        // The coloured editor of the own CSS (tab "Expert"): GLPI's code editor Monaco, loaded by
        // GLPI's page header for the libraries listed for this page (sector "config", item
        // "menumanager", see Html::includeHeader()) – only for the users who get that tab
        if (!$readonly && SettingsController::canReset()) {
            /** @var array<string, mixed> $CFG_GLPI */
            global $CFG_GLPI;
            $libraries = Cast::array($CFG_GLPI['javascript'] ?? null);
            $config_libraries = Cast::array($libraries['config'] ?? null);
            $config_libraries['menumanager'] = ['monaco'];
            $libraries['config'] = $config_libraries;
            $CFG_GLPI['javascript'] = $libraries;
        }

        return $this->render('@menumanager/config.html.twig', [
            'action'      => $action,
            'form_query'  => http_build_query($query),
            'embed_help_url' => self::getEmbedHelpUrl(),
            'root_doc'    => $root_doc,
            'scope'       => $scope_key,
            'scopes'      => self::getScopes($can_read, $can_personal, $applied),
            'state'       => $state,
            'shadow'      => $shadow,
            // Profiles of GLPI (link in the hint about hiding), for users who may see them
            'profiles_url' => Session::haveRight(Profile::$rightname, READ) ? $root_doc . '/front/profile.php' : '',
            // Number of versions per layout: a setting for all, only with the right UPDATE
            'can_set_versions'   => $can_update,
            // The appearance of the layout shown (tabs of the settings): while it may be changed
            'can_appearance'     => !$readonly,
            // What the Menu Manager takes in the database (settings, tab General)
            'storage'            => $can_update ? self::getStorageText() : '',
            'font_sizes'         => Appearance::FONT_SIZES,
            // "Reset everything": only with the right to change the GLPI configuration too
            'can_reset'          => SettingsController::canReset(),
            // State of the Pro functions for their badges (see Pro; for users who may change the
            // settings for all, the ones who would buy it)
            'pro'                => $pro,
            // Places of the favorites and "Recently viewed" (settings, tab Personal): the footer bar
            // only while the layout of the user has a footer, the extra menu only while it has
            // sections marked for it (and the extra menu is switched on, checked by editor.js)
            'quick_has_footer'   => MenuHook::hasFooter($root_doc),
            'quick_has_panel'    => MenuHook::hasPanelSections(),
            // Where real bugs can be reported without Pro (hint at the support request, tab Info)
            'issues_url'         => Pro::ISSUES_URL,
            // Tab "Expert" (own CSS of the appearance): the same right, for a layout that may be changed
            'can_own_css'        => !$readonly && SettingsController::canReset(),
            // "Frequently visited" in the tab Personal: only with the right "Own menu" (see Frequent)
            'can_personal'       => $can_personal,
            // "Export all layouts with own menus": the same right (they belong to other users)
            'can_export_own'     => SettingsController::canReset(),
            // This installation fetches its layouts: what is changed here does not last (see Sync)
            'sync_source'        => $sync['role'] === 'target' ? $sync['url'] : '',
            // … and when it fetched last (shown in the same note)
            'sync_when'          => $sync['role'] === 'target' ? Sync::lastText() : '',
            // The layout shown comes from the source (Sync::isLocked()): a line of its own in the note,
            // with the editor of the source (new tab)
            'sync_locked'        => !$readonly && Sync::isLocked($interface, $profiles_id, $users_id),
            'sync_source_editor' => $sync['role'] === 'target' && $sync['url'] !== '' ? $sync['url'] . '/plugins/menumanager/config' : '',
            // Logos with a coloured background on a background image, in the appearance that applies here
            'logo_clashes'       => self::logoClashes(Appearance::withInherited($layout['appearance'] ?? null, $inherited_appearance['settings'])),
            // Backup made on uninstall or before "Reset everything", offered to restore (see Backup)
            'backup'             => self::getBackupInfo(),
            // Highest number of versions that can be set: MAX_VERSIONS_FREE while the Pro functions
            // are switched off (more is the Pro function "versions")
            'max_versions_limit' => Pro::usable() ? LayoutRepository::MAX_VERSIONS_LIMIT : LayoutRepository::MAX_VERSIONS_FREE,
            'max_versions_free'  => LayoutRepository::MAX_VERSIONS_FREE,
            'max_versions_max'   => LayoutRepository::MAX_VERSIONS_LIMIT,
            'has_own'     => $own !== null,
            // "Templates …" and "Start from a template" (see Templates): for a layout that may be changed
            'has_templates' => !$readonly && Templates::choices($interface) !== [],
            'readonly'    => $readonly,
            'personal'    => $personal,
            'favorites'   => false,
            'is_helpdesk' => Session::getCurrentInterface() === 'helpdesk',
            'versions'    => $readonly ? [] : self::getVersionChoices($interface, $profiles_id, $users_id),
            'sources'     => $personal || !$can_update ? [] : self::getCopySources($interface, $scope_key),
            // "Copy to": the other layouts of the same interface (saved layouts of the profiles only)
            'copy_targets' => $personal || !$can_update || $own === null ? [] : self::getCopyTargets($interface, $scope_key),
            'export_url'  => $action . '?' . http_build_query(['scope' => $scope_key, 'export' => 1] + ($copied !== null ? ['from' => $from[0] ?? ''] : [])),
            'export_all_url' => $action . '?' . http_build_query(['scope' => $scope_key, 'export_all' => 1]),
            'is_profile'  => $profiles_id > 0,
            // Plugins changing the menu after this one (their changes win), see MenuHook::laterMenuPlugins()
            'later_plugins' => array_values(MenuHook::laterMenuPlugins()),
            // The hint about hiding at the top, unless the user asked not to see it again
            'hiding_hint' => Preferences::get(Cast::int(Session::getLoginUserID()))['hiding_hint'] !== 'hide',
            'editor_json' => json_encode($editor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'csrf_token'  => Csrf::token(),
            'info'        => self::getInfo(),
            // "See all Pro functions" (with the version and the number of users, see pricesUrl())
            'prices_url'  => self::pricesUrl(),
            // Places in GLPI named in the settings (see glpiLinks()) and the interval of the synchronisation
            'glpi_links'  => self::glpiLinks(),
            'sync_interval' => Sync::intervalText(),
        ]);
    }

    /**
     * A message after a redirect with a link to the chapter of the help that explains it: on the
     * editor the help opens over the page (editor.js, "data-mm-help"), elsewhere the address opens
     * the editor with that chapter ("?help="). GLPI shows these messages as HTML.
     */
    private static function withHelp(string $message, string $chapter): string
    {
        $url = Asset::rootDoc() . '/plugins/menumanager/config?help=' . rawurlencode($chapter);

        return $message . ' <a href="' . htmlspecialchars($url, ENT_QUOTES) . '" data-mm-help="' . htmlspecialchars($chapter, ENT_QUOTES) . '">'
            . htmlspecialchars(__('More in the help', 'menumanager'), ENT_QUOTES) . '</a>';
    }

    /**
     * What is not stored: an empty footer and GLPI's own user menu, as the editor shows them
     * without one.
     *
     * @param LayoutData $layout cleaned layout (see Layout::sanitize())
     *
     * @return LayoutData
     */
    private static function withoutDefaults(array $layout): array
    {
        // An empty footer as the editor shows it without one (not hidden, not fixed, centred)
        if (isset($layout['footer']) && $layout['footer'] === Footer::complete(null)) {
            unset($layout['footer']);
        }
        // … and an empty header likewise
        if (isset($layout['header']) && $layout['header'] === Header::complete(null)) {
            unset($layout['header']);
        }
        // GLPI's own user menu (as the editor shows it unchanged)
        if (isset($layout['usermenu']) && json_encode($layout['usermenu'], JSON_THROW_ON_ERROR) === json_encode(UserMenu::defaults(), JSON_THROW_ON_ERROR)) {
            unset($layout['usermenu']);
        }

        return $layout;
    }

    /**
     * The own CSS of the appearance (see Appearance::sanitizeCss()) may only be set by users who may
     * reset everything (SettingsController::canReset()): for others, whatever the request holds, a
     * layout keeps the own CSS stored before ($before: the stored layout, null = none) – also on an
     * import, restoring a version or "Copy to". The CSS is a part of the appearance of its own
     * (Appearance::PARTS, switch in the tab "Expert" that only they see): for the others it stays
     * own (with the stored CSS) or inherited as it was, and a layout without an own appearance
     * before inherits it. An own menu ($personal) gets no own CSS from them at all.
     *
     * @param LayoutData      $layout cleaned layout (see Layout::sanitize())
     * @param LayoutData|null $before
     *
     * @return LayoutData
     */
    private static function keepOwnCss(array $layout, ?array $before, bool $personal): array
    {
        if (SettingsController::canReset()) {
            return $layout;
        }
        $stored  = isset($before['appearance']) ? Appearance::sanitize($before['appearance']) : null;
        $css_own = !$personal && $stored !== null && !in_array('css', $stored['inherit'], true);
        // (no appearance at all: every part inherited)
        $appearance = Appearance::sanitize($layout['appearance'] ?? ['inherit' => Appearance::PARTS]);
        $inherit    = array_values(array_diff($appearance['inherit'], ['css']));
        if (!$css_own) {
            $inherit[] = 'css';
        }
        $appearance['inherit'] = $inherit;
        $appearance['css']     = $css_own && $stored !== null ? $stored['css'] : [];
        $appearance = Appearance::sanitize($appearance);
        if (count($appearance['inherit']) === count(Appearance::PARTS)) {
            unset($layout['appearance']);
        } else {
            $layout['appearance'] = $appearance;
        }

        return $layout;
    }

    /**
     * While the Pro functions are switched off (see Pro::usable()): $layout with the Pro settings of
     * the layout stored for this scope (see Pro::freeze()) – without a stored one, of the layout it
     * starts from in the editor (an own menu: the layout of the user's profile; a profile: the layout
     * for all profiles), with the appearance it inherits. Every place that stores a layout of the
     * editor goes through here, so a changed request cannot get round it. $message: a warning when
     * something was kept (not for the synchronisation, which has no session).
     *
     * @param LayoutData $layout
     *
     * @return LayoutData
     */
    private static function keepPro(array $layout, string $interface, int $profiles_id, int $users_id, bool $message = true): array
    {
        if (Pro::usable()) {
            return $layout;
        }
        $reference = LayoutRepository::find($interface, $profiles_id, $users_id);
        $inherited = null;
        if ($users_id > 0) {
            $profile   = MenuHook::getProfileId();
            $reference = $reference ?? LayoutRepository::findEffective($interface, $profile);
            $inherited = LayoutRepository::findAppearance($interface, $profile)['settings'];
        } elseif ($profiles_id > 0) {
            $reference = $reference ?? LayoutRepository::find($interface, 0);
            $inherited = LayoutRepository::findAppearance($interface, 0)['settings'];
        }
        $frozen = Pro::freeze($reference, $layout, $inherited);
        // (loose comparison: the same keys and values, in any order of the keys)
        if ($message && $frozen != $layout) {
            Session::addMessageAfterRedirect(self::withHelp(__('The Pro functions are switched off (the trial has ended): their settings were kept as they were, new ones were not taken.', 'menumanager'), 'faq-pro-after'), false, WARNING);
        }

        return $frozen;
    }

    /**
     * The message why a Pro function is refused while the Pro functions are switched off, with a
     * link to the help.
     */
    private static function proRefusal(): string
    {
        return self::withHelp(__('This is a Pro function: the trial has ended. Unlock the Pro functions to use it again.', 'menumanager'), 'faq-pro-after');
    }

    /**
     * The parts that can get own CSS, for the tab "Expert" of the settings (editor.js): key, menu
     * ("group", see ownCssGroups()), what it changes ("label") and the selector (Appearance::CSS_PARTS).
     *
     * @return list<array{key: string, group: string, label: string, selector: string}>
     */
    private static function ownCssParts(): array
    {
        $labels = [
            'glpi_menu'              => ['glpi', __('Background of GLPI\'s menu', 'menumanager')],
            'glpi_logo'              => ['glpi', __('Logo', 'menumanager')],
            'glpi_section'           => ['glpi', __('Section names', 'menumanager')],
            'glpi_section_icon'      => ['glpi', __('Icons of the sections', 'menumanager')],
            'glpi_section_active'    => ['glpi', __('Section of the current page', 'menumanager')],
            'glpi_dropdown'          => ['glpi', __('Box with the entries of a section', 'menumanager')],
            'glpi_entry'             => ['glpi', __('Entries of a section', 'menumanager')],
            'glpi_entry_icon'        => ['glpi', __('Icons of the entries', 'menumanager')],
            'glpi_entry_active'      => ['glpi', __('Entry of the current page', 'menumanager')],
            'glpi_separator_heading' => ['glpi', __('Separators with a name (all menus)', 'menumanager')],
            'glpi_find'              => ['glpi', __('Button "Find menu"', 'menumanager')],
            'glpi_collapse'          => ['glpi', __('Button "Collapse menu"', 'menumanager')],
            'favbar'                 => ['footer', __('Favorites and "Frequently visited" in the footer', 'menumanager')],
            'panel_menu'             => ['panel', __('Background of the extra menu', 'menumanager')],
            'panel_logo'             => ['panel', __('Logo', 'menumanager')],
            'panel_section'          => ['panel', __('Section names', 'menumanager')],
            'panel_entry'            => ['panel', __('Entries of a section', 'menumanager')],
            'panel_entry_active'     => ['panel', __('Entry of the current page', 'menumanager')],
            'panel_fold'             => ['panel', __('Button "Collapse menu"', 'menumanager')],
            'header_bar'             => ['header', __('Header bar', 'menumanager')],
            'header_link'            => ['header', __('Links in the header', 'menumanager')],
            'header_heading'         => ['header', __('Headings', 'menumanager')],
            'header_menu'            => ['header', __('Menus of the sections', 'menumanager')],
            'glpi_topbar'            => ['header', __('GLPI\'s top bar', 'menumanager')],
            'breadcrumbs'            => ['header', __('Links of the breadcrumbs', 'menumanager')],
            'footer_bar'             => ['footer', __('Footer bar', 'menumanager')],
            'footer_link'            => ['footer', __('Links in the footer', 'menumanager')],
            'footer_heading'         => ['footer', __('Headings', 'menumanager')],
            'footer_separator'       => ['footer', __('Separator lines', 'menumanager')],
            'footer_menu'            => ['footer', __('Menus of the sections', 'menumanager')],
            'user_button'            => ['user', __('Button with the name of the user', 'menumanager')],
            'user_avatar'            => ['user', __('Picture of the user', 'menumanager')],
            'user_menu'              => ['user', __('Background of the user menu', 'menumanager')],
            'user_heading'           => ['user', __('Headings', 'menumanager')],
            'user_entry'             => ['user', __('Entries', 'menumanager')],
        ];
        $parts = [];
        foreach (Appearance::CSS_PARTS as $key => $selector) {
            [$group, $label] = $labels[$key];
            $parts[] = ['key' => $key, 'group' => $group, 'label' => $label, 'selector' => $selector];
        }

        return $parts;
    }

    /**
     * Names of the menus the parts of the own CSS are grouped by (see ownCssParts()).
     *
     * @return array<string, string>
     */
    private static function ownCssGroups(): array
    {
        return [
            'glpi'   => __('GLPI menu', 'menumanager'),
            'panel'  => __('Extra menu', 'menumanager'),
            'header' => __('Header', 'menumanager'),
            'footer' => __('Footer', 'menumanager'),
            'user'   => __('User menu', 'menumanager'),
        ];
    }

    /**
     * Whether users of a profile may open the editor (right "Read" or "Own menu").
     */
    private static function profileOpensEditor(int $profiles_id): bool
    {
        $rights = Cast::int(ProfileRight::getProfileRights($profiles_id, [Rights::NAME])[Rights::NAME] ?? 0);

        return ($rights & (READ | Rights::PERSONAL)) !== 0;
    }

    /**
     * Keys of the entries of each section of GLPI's menu, in GLPI's order (section id => keys).
     *
     * @param array<mixed> $native
     *
     * @return array<string, list<string>>
     */
    private static function nativeOrder(array $native): array
    {
        $order = [];
        foreach ($native as $key => $sector) {
            if (is_array($sector)) {
                $order[(string) $key] = array_map('strval', array_keys(Layout::pageEntries($sector)));
            }
        }

        return $order;
    }

    /**
     * Plugins of the entries and sections of GLPI's menu (see PluginMenu::origins()), and the
     * entries of the layout missing because their plugin is deactivated ("inactive", see
     * PluginMenu::inactiveEntries()), as objects for the editor (also when empty).
     *
     * @param array<mixed> $native
     * @param LayoutData   $layout completed layout
     *
     * @return array{entries: object, sectors: object, names: object, inactive: object, inactive_names: object}
     */
    private static function pluginOrigins(array $native, array $layout): array
    {
        $origins  = PluginMenu::origins($native);
        $inactive = PluginMenu::inactiveEntries($layout);

        return ['entries' => (object) $origins['entries'], 'sectors' => (object) $origins['sectors'], 'names' => (object) $origins['names'],
            'inactive' => (object) $inactive['entries'], 'inactive_names' => (object) $inactive['names']];
    }

    /**
     * Whether two layouts are the same once cleaned (the stored one and the one sent by the editor).
     *
     * @param array<mixed> $stored
     * @param array<mixed> $sent
     */
    private static function sameLayout(array $stored, array $sent): bool
    {
        return json_encode(Layout::sanitize($stored), JSON_THROW_ON_ERROR) === json_encode(Layout::sanitize($sent), JSON_THROW_ON_ERROR);
    }

    /**
     * Data of the editor (editor.js) common to all layouts, with the layout and what differs ($data).
     *
     * @param array<string, mixed> $layout
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function editorData(array $layout, array $data): array
    {
        $root_doc = Asset::rootDoc();

        return ['layout' => $layout] + $data + [
            'dirty'       => false,
            'saved'       => false,
            'readonly'    => false,
            'favorites'   => false,
            'edit'        => '',
            // (see config(); none for the favorites)
            'whynot_url'  => '',
            'cleanup_url' => '',
            'template_url' => '',
            'templates'   => [],
            'whynot_others' => false,
            'groups'      => (object) [],
            'entities'    => (object) [],
            // Own data of other users in "Import all layouts" (see config())
            'can_own_menus' => false,
            'stats'       => null,
            'plugins'     => ['entries' => (object) [], 'sectors' => (object) [], 'names' => (object) [], 'inactive' => (object) [], 'inactive_names' => (object) []],
            'subpages'    => (object) [],
            'footer'      => null,
            'header'      => null,
            'stats_url'   => $root_doc . '/plugins/menumanager/stats',
            // Statistics switched on, since when (settings, tab General)
            'stats_state' => ['enabled' => Stats::enabled(), 'since' => Stats::since() !== '' ? Html::convDateTime(Stats::since()) : ''],
            // For the preview "View as profile" (see preview())
            'preview_url' => $root_doc . '/plugins/menumanager/preview',
            // Entry of the editor itself: always opens the editor (see Layout::EDITOR_ENTRY_ID)
            'editor_entry' => Layout::EDITOR_ENTRY_ID,
            // Path of GLPI, to recognize its pages in links dropped into the editor
            'root_doc'    => $root_doc,
            // Settings of the editor for this user (dialog "Settings", see Preferences)
            // (with "Hide Pro hints" of the tab Expert, for all users: see Pro::setHintsHidden())
            'settings'     => Preferences::get(Cast::int(Session::getLoginUserID())) + ['max_versions' => LayoutRepository::maxVersions(), Pro::HIDE_HINTS_KEY => Pro::hintsHiddenSetting() ? 'on' : 'off'],
            'settings_url' => $root_doc . '/plugins/menumanager/settings',
            // Appearance of the layout (settings dialog; see Appearance): set by the layouts, the
            // favorites have none
            'appearance'           => null,
            'appearance_inherited' => Appearance::defaults(),
            'appearance_from'      => '',
            'appearance_from_parts' => (object) [],
            'upload_url'     => $root_doc . '/plugins/menumanager/appearance/upload',
            'image_url'      => $root_doc . '/plugins/menumanager/image/',
            // QR code of an address (preview of "Show QR code" in the dialog, see QrController)
            'qr_url'         => $root_doc . '/plugins/menumanager/qr',
            // Own CSS (tab "Expert", see config()): none for the favorites
            'own_css'        => null,
            'reset_url'      => $root_doc . '/plugins/menumanager/reset',
            'backup_url'     => $root_doc . '/plugins/menumanager/backup',
            'editor_url'     => $root_doc . '/plugins/menumanager/config',
            // Where the images of the appearance are on the server (tooltip of an image in the settings)
            'image_dir'      => Appearance::imageDir(),
            // Placeholders for the data of the user in links to other websites
            'placeholders' => array_map(static fn(string $name): string => '{' . $name . '}', Placeholders::NAMES),
            'languages' => self::getLanguages(),
            'language'  => is_string($_SESSION['glpilanguage'] ?? null) ? $_SESSION['glpilanguage'] : 'en_GB',
            // Date format the user chose in GLPI (see Html::convDate()), for the periods of entries
            'date_format' => Cast::int($_SESSION['glpidate_format'] ?? 0),
            // The same for GLPI's date picker (flatpickr: "Y-m-d", "d-m-Y" or "m-d-Y")
            'date_format_js' => Toolbox::getDateFormat('js'),
            // Ratings of the help (stars below chapters and questions, see HelpRatings): the ones of
            // the user, where they are stored, and where comments on ratings below 5 stars go
            'help_ratings'    => (object) HelpRatings::load(Cast::int(Session::getLoginUserID())),
            'help_rating_url' => HelpRatings::hasColumn() ? $root_doc . '/plugins/menumanager/helprating' : '',
            'feedback_url'    => HelpRatings::feedbackUrl(),
            // State of the Pro functions for the note of the badges "PRO" (editor.js; set by config(),
            // see Pro): none for the favorites
            'pro'             => null,
            // The Pro functions are switched off (trial over, no licence): their settings are shown
            // but locked, their buttons show the note instead (for all users; the server keeps the
            // Pro settings anyway, see keepPro())
            'pro_frozen'      => !Pro::usable(),
            // Entering and removing the licence key (settings, tab Info; see LicenceController)
            'licence_url'     => $root_doc . '/plugins/menumanager/licence',
            // The page of the prices
            // (with the version of the Menu Manager, for the website, e.g. to show what is new)
            // (users who may enter licences get it with a token instead, see LicenceController: a
            // bought licence then comes back by itself)
            'pro_prices_url'  => self::pricesUrl(),
            // Places in GLPI the help links to ("[[glpi:<key>|…]]", editor.js linkHelpReferences())
            'glpi_links'      => self::glpiLinks(),
            // Support request (settings, tab Info): only for users who may change the layouts, as
            // the data names the plugins and the server environment
            'support'         => Rights::canUpdate() ? ['url' => SupportInfo::url(), 'server' => SupportInfo::text(SupportInfo::collect())] + SupportInfo::sender() : null,
            // Sent with a comment, so the developer knows the versions it is about
            'plugin_version'  => PLUGIN_MENUMANAGER_VERSION,
            'glpi_version'    => GLPI_VERSION,
            'i18n'      => self::getEditorTexts(),
        ];
    }

    /**
     * Addresses of places in GLPI the help and the settings name (key => address; '' where the user
     * may not open it, so only the words are shown). Built with GLPI's own helpers, so they fit GLPI
     * 11 and 12 and installations in a sub-folder; opened in a new tab (the editor may have unsaved
     * changes). Keys: config (Setup > General), crontasks (Setup > Automatic actions), synccron (the
     * automatic action of the synchronisation, once it exists), plugins, profiles, users, groups,
     * entities, savedsearches, preferences (the user's own settings, always) – and prices (the page of
     * the prices on the website, see pricesUrl(); the help marks it for the way back of a licence).
     *
     * @return array<string, string>
     */
    public static function glpiLinks(): array
    {
        $cron = Sync::cronTask();

        return [
            'config'        => Config::canView() ? Config::getFormURL() : '',
            'crontasks'     => CronTask::canView() ? CronTask::getSearchURL() : '',
            'synccron'      => CronTask::canView() && $cron !== null ? CronTask::getFormURLWithID($cron['id']) : '',
            'plugins'       => Config::canView() ? Plugin::getSearchURL() : '',
            'profiles'      => Profile::canView() ? Profile::getSearchURL() : '',
            'users'         => User::canView() ? User::getSearchURL() : '',
            'groups'        => Group::canView() ? Group::getSearchURL() : '',
            'entities'      => Entity::canView() ? Entity::getSearchURL() : '',
            'savedsearches' => SavedSearch::canView() ? SavedSearch::getSearchURL() : '',
            'preferences'   => Preference::getSearchURL(),
            // (not in GLPI: the prices on the website of Developer Labs, with the version and the users)
            'prices'        => self::pricesUrl(),
        ];
    }

    /**
     * The page of the prices ("See all Pro functions"): the page of the GLPI development of Developer
     * Labs in the language of the user, with the version of the Menu Manager ("?version=") and the
     * number of users the licence must cover ("&users=", Pro::countUsers()). Every link to it is built
     * here (the tab Info, the notes of the badges, the hint at the top of the editor, LicenceController).
     */
    public static function pricesUrl(?int $users = null): string
    {
        // With the version of the plugin and the number of users the licence must cover (Pro::countUsers():
        // only a number, or $users – see LicenceController::buyUrl() for "Extend licence"), so the website can
        // suggest the right licence
        return self::getInfo()['order_url'] . '?' . http_build_query(['version' => PLUGIN_MENUMANAGER_VERSION, 'users' => $users ?? Pro::countUsers()]);
    }

    /**
     * Tab "Info" of the settings: versions of the plugin and of GLPI, the languages the plugin is
     * translated into, its license, and the pages of the developer in the language of the user
     * (German for German, else English; also the logo, see public/img).
     *
     * License: the English original of the GPL v3 at gnu.org; for German users also the unofficial
     * German translation of gnu.de (only the English text is legally binding, the page says so).
     *
     * @return array{plugin_version: string, glpi_version: string, lang: string, website_url: string, development_url: string, order_url: string, languages: list<string>, license_url: string, license_translation_url: string, translation_url: string, translation_url_user: string}
     */
    private static function getInfo(): array
    {
        $german = str_starts_with(is_string($_SESSION['glpilanguage'] ?? null) ? $_SESSION['glpilanguage'] : '', 'de');

        return [
            'plugin_version'  => PLUGIN_MENUMANAGER_VERSION,
            'glpi_version'    => GLPI_VERSION,
            'lang'            => $german ? 'de' : 'en',
            'website_url'     => $german ? 'https://developer-labs.com/de/' : 'https://developer-labs.com/en/',
            'development_url' => $german ? 'https://developer-labs.com/de/glpi-entwicklung/' : 'https://developer-labs.com/en/glpi-development/',
            // product page of the Menu Manager: Pro functions, licences with prices and the order form, which suggests
            // the licence for the number of users and passes "return" and "token" on (see pricesUrl(), LicenceReturn)
            'order_url'       => $german ? 'https://developer-labs.com/de/glpi-menue-manager/' : 'https://developer-labs.com/en/glpi-menu-manager/',
            'languages'       => self::translatedLanguages(),
            // Free request for a translation on the contact page of Developer Labs: with the data of
            // the logged-in user (full name, e-mail address) or without; both with the language of GLPI
            'translation_url'      => self::translationUrl($german, false),
            'translation_url_user' => self::translationUrl($german, true),
            'license_url'     => 'https://www.gnu.org/licenses/gpl-3.0.html',
            'license_translation_url' => $german ? 'https://www.gnu.de/documents/gpl-3.0.de.html' : '',
        ];
    }

    /**
     * Address of the contact page of Developer Labs for a request to translate the Menu Manager:
     * "topic=translation", the plugin and its version and GLPI's language of the user
     * ("lang", e.g. "fr_FR"); with $user also the full name and the e-mail address of the logged-in
     * user, so the form is filled in. The contact page reads these values and checks by the referrer
     * that the request comes from a GLPI.
     */
    private static function translationUrl(bool $german, bool $user): string
    {
        $query = [
            'topic'   => 'translation',
            'plugin'  => 'menumanager',
            'version' => PLUGIN_MENUMANAGER_VERSION,
            'lang'    => Cast::string($_SESSION['glpilanguage'] ?? ''),
        ];
        if ($user) {
            $users_id = Cast::int(Session::getLoginUserID());
            $query['name']  = Cast::string(getUserName($users_id));
            $query['email'] = Cast::string(UserEmail::getDefaultForUser($users_id));
        }

        return ($german ? 'https://developer-labs.com/de/kontakt/' : 'https://developer-labs.com/en/contact/') . '?' . http_build_query($query);
    }

    /**
     * Names of the languages the plugin is translated into, as GLPI names them in its own list of
     * languages (e.g. "Deutsch", "English (UK)"), sorted: one per compiled file locales/<code>.mo.
     *
     * @return list<string>
     */
    private static function translatedLanguages(): array
    {
        global $CFG_GLPI;

        $names = [];
        $languages = Cast::array($CFG_GLPI['languages'] ?? []);
        foreach (glob(dirname(__DIR__, 2) . '/locales/*.mo') as $file) {
            // "de_DE.mo" -> "de_DE"
            $code = basename(Cast::string($file), '.mo');
            // GLPI's list: code => [name, …]; the first value is the name of the language
            $name = Cast::array($languages[$code] ?? [])[0] ?? $code;
            $names[] = is_string($name) && $name !== '' ? $name : $code;
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * The look of GLPI's menu, the extra menu, the user menu and the footer for these settings
     * (logo, colours, background image with its veil, font size, buttons; see Appearance::look()
     * and userLook()). For the preview and for the sections of the editor, which show the colours
     * of their menu.
     *
     * @param AppearanceSettings $appearance
     *
     * @return array{glpi: array<string, mixed>, panel: array<string, mixed>, user: array<string, mixed>, footer: array<string, mixed>, header: array<string, mixed>}
     */
    private static function looks(array $appearance): array
    {
        $urls = Appearance::urls($appearance);
        $menu = [$urls['logo'], $urls['panel_logo'], $urls['bg_image'], $urls['panel_bg_image']];

        return [
            'glpi'  => Appearance::look($appearance, 'glpi', ...$menu),
            'panel' => Appearance::look($appearance, 'panel', ...$menu) + [
                // The extra menu is on the other side of GLPI's menu
                'side' => $appearance['side'] === 'right' ? 'left' : 'right',
            ],
            'user'   => Appearance::userLook($appearance, $urls['user_bg_image'], $urls['bg_image'], $urls['panel_bg_image']),
            'footer' => Appearance::footerLook($appearance, $urls['footer_bg_image'], $urls['bg_image'], $urls['panel_bg_image'], $urls['user_bg_image']),
            'header' => Appearance::footerLook($appearance, $urls['header_bg_image'], $urls['bg_image'], $urls['panel_bg_image'], $urls['user_bg_image'], 'header'),
        ];
    }

    /**
     * Usage statistics of a layout for the editor (see Stats::ofLayout()).
     *
     * @param LayoutData $layout
     *
     * @return array{enabled: bool, since: string, since_day: string, of_profile: bool, clicks: object, last: object}
     */
    private static function statsData(array $layout, int $profiles_id): array
    {
        $stats = Stats::enabled() ? Stats::ofLayout($layout, $profiles_id > 0 ? $profiles_id : null) : [];

        return [
            'enabled'    => Stats::enabled(),
            'since'      => Stats::since() !== '' ? Cast::string(Html::convDateTime(Stats::since())) : '',
            // "YYYY-MM-DD" of the start of the counting (the default of "not used since")
            'since_day'  => substr(Stats::since(), 0, 10),
            // Counted for the profile of the layout only (else for all profiles together)
            'of_profile' => $profiles_id > 0,
            'clicks'     => (object) array_map(static fn(array $stat): int => $stat['clicks'], $stats),
            'last'       => (object) array_map(static fn(array $stat): string => $stat['last'], $stats),
        ];
    }

    /**
     * Text about the space the Menu Manager takes in the database, for the settings (tab General):
     * HTML, the values in bold (all parts escaped, the template prints it as it is).
     */
    private static function getStorageText(): string
    {
        $info = LayoutRepository::storage(Backup::tables());
        // A value in bold: the text escaped, then wrapped
        $bold = static fn(string $value): string => '<strong>' . htmlspecialchars($value, ENT_QUOTES) . '</strong>';
        // A sentence with its placeholders: escaped before the (already escaped) values are put in
        $sentence = static fn(string $format, string ...$values): string => sprintf(htmlspecialchars($format, ENT_QUOTES), ...$values);
        // Singular or plural after the number ("1 version", "2 versions")
        $text = $sentence(
            __('Stored now: %1$s (shared ones and own menus) and %2$s, which take %3$s (compressed).', 'menumanager'),
            $bold(sprintf(_n('%d layout', '%d layouts', $info['layouts'], 'menumanager'), $info['layouts'])),
            $bold(sprintf(_n('%d version', '%d versions', $info['versions'], 'menumanager'), $info['versions'])),
            $bold(self::sizeText($info['versions_bytes'])),
        );
        if ($info['total_bytes'] !== null) {
            $text .= ' ' . $sentence(__('All tables of the Menu Manager take %s in the database.', 'menumanager'), $bold(self::sizeText($info['total_bytes'])));
        }
        // Logos and background images on the server (image store, see Appearance)
        $files = Appearance::fileStorage();
        $text .= ' ' . $sentence(
            __('Logos and background images: %1$s with %2$s on the server.', 'menumanager'),
            $bold(sprintf(_n('%d file', '%d files', $files['files'], 'menumanager'), $files['files'])),
            $bold(self::sizeText($files['bytes'])),
        );

        return $text;
    }

    /**
     * A size in bytes as GLPI shows it (Toolbox::getSize(): B, KiB, MiB, … with GLPI's units), but
     * the number with the decimal separator of the user's language (German "77,6 KiB").
     */
    private static function sizeText(int $bytes): string
    {
        $units = [_x('size', 'B'), _x('size', 'KiB'), _x('size', 'MiB'), _x('size', 'GiB'), _x('size', 'TiB')];
        $size = (float) $bytes;
        $unit = 0;
        while ($size > 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }
        $language = is_string($_SESSION['glpilanguage'] ?? null) ? $_SESSION['glpilanguage'] : 'en_GB';
        // intl is required by GLPI; at most two decimals, as GLPI rounds
        $formatter = new \NumberFormatter($language, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $number = $formatter->format(round($size, 2));

        return sprintf(__('%1$s %2$s'), $number !== false ? $number : (string) round($size, 2), $units[$unit]);
    }

    /**
     * Groups of GLPI an own section or entry can be limited to: id => full name (groups that can
     * hold users), sorted by name.
     *
     * @return array<int, string>
     */
    public static function getGroupNames(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $groups = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => Group::getTable(), 'WHERE' => ['is_usergroup' => 1], 'ORDER' => 'completename']) as $row) {
            $row = Cast::array($row);
            $groups[Cast::int($row['id'] ?? 0)] = Cast::string($row['completename'] ?? '');
        }

        return $groups;
    }

    /**
     * Entities of GLPI an own section or entry can be limited to: id => full name ("Root entity >
     * Customer A"), sorted by name.
     *
     * @return array<int, string>
     */
    public static function getEntityNames(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $entities = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => Entity::getTable(), 'ORDER' => 'completename']) as $row) {
            $row = Cast::array($row);
            $entities[Cast::int($row['id'] ?? 0)] = Cast::string($row['completename'] ?? '');
        }

        return $entities;
    }

    /**
     * The changes sent by the editor (POST "operation"): save, import, restore / rename / delete a
     * version, copy to other layouts, delete versions, reset. Every one goes back to the editor
     * (or, with "back", to the page of the embedded website of the entry "edit").
     *
     * @param array{0: string, 1: string, 2: int, 3: int} $scope key, interface, profile, owner (see parseScope())
     */
    private function change(Request $request, array $scope, string $redirect, string $root_doc, string $edit, bool $back): RedirectResponse
    {
        [$scope_key, $interface, $profiles_id, $users_id] = $scope;
        $personal = $users_id > 0;
        $operation = (string) $request->request->get('operation', '');
        // A layout that comes from the source of the synchronisation is changed there only: saving,
        // importing, restoring a version and resetting it are refused here (the synchronisation
        // itself stores it without this controller); see Sync::isLocked()
        if (in_array($operation, ['save', 'import', 'restore', 'reset'], true) && Sync::isLocked($interface, $profiles_id, $users_id)) {
            Session::addMessageAfterRedirect(self::withHelp(Sync::lockMessage(), 'settings-sync'), false, ERROR);

            return new RedirectResponse($redirect);
        }
        if ($operation === 'save') {
            // Plain json_decode(): invalid input gives null and is handled right below.
            $content = (string) $request->request->get('layout', '');
            // Size first: nothing larger is read at all
            if (strlen($content) > self::MAX_LAYOUT_REQUEST_BYTES) {
                Session::addMessageAfterRedirect(self::tooLargeMessage(self::MAX_LAYOUT_REQUEST_BYTES), false, ERROR);

                return new RedirectResponse($redirect);
            }
            // Malicious code in the file (see UploadScan): refused as a whole
            $problem = UploadScan::jsonProblem($content);
            if ($problem !== '') {
                Session::addMessageAfterRedirect($problem, false, ERROR);

                return new RedirectResponse($redirect);
            }
            /** @phpstan-ignore theCodingMachineSafe.function */
            $decoded = json_decode($content, true);
            if (!is_array($decoded)) {
                Session::addMessageAfterRedirect(self::withHelp(__('The layout could not be read, nothing was saved.', 'menumanager'), 'versions'), false, ERROR);

                return new RedirectResponse($redirect);
            }
            $layout = Layout::sanitize($decoded);
            $before = LayoutRepository::find($interface, $profiles_id, $users_id);
            // (own CSS only with the right to reset everything, else the stored one stays; the
            // settings of the Pro functions as stored while they are switched off)
            $layout = self::keepPro(self::keepOwnCss(self::withoutDefaults($layout), $before, $personal), $interface, $profiles_id, $users_id);
            // Unchanged (e.g. "Save" sent twice): no new version (editor.js does not even send it)
            if ($before !== null && self::sameLayout($before, $layout)) {
                Session::addMessageAfterRedirect(__('Nothing was changed, so nothing was saved.', 'menumanager'), false, INFO);

                return new RedirectResponse($redirect);
            }
            if (!LayoutRepository::save($interface, $profiles_id, $layout, $users_id)) {
                Session::addMessageAfterRedirect(self::tooLargeMessage(LayoutRepository::MAX_LAYOUT_BYTES), false, ERROR);

                return new RedirectResponse($redirect);
            }
            Session::addMessageAfterRedirect(__('The menu was saved.', 'menumanager'));
            // A section newly marked for the extra menu switches it on for the user who marked
            // it (done here, as the page is loaded again right after saving)
            if (self::enablePanelForNewMarks($before, $layout)) {
                Session::addMessageAfterRedirect(self::withHelp(__('The extra menu was switched on in your settings.', 'menumanager'), 'appearance-personal'));
            }
            if ($back && ($page = self::getEmbeddedPage($layout, $edit)) !== null) {
                return new RedirectResponse($root_doc . $page);
            }
        } elseif ($operation === 'import') {
            // Content of a file exported by the editor (see export below), read by editor.js.
            $content = (string) $request->request->get('layout', '');
            // Size first: nothing larger is read at all
            if (strlen($content) > self::MAX_IMPORT_REQUEST_BYTES) {
                Session::addMessageAfterRedirect(self::withHelp(self::tooLargeMessage(self::MAX_IMPORT_REQUEST_BYTES), 'versions'), false, ERROR);

                return new RedirectResponse($redirect);
            }
            // Malicious code in the file (see UploadScan): refused as a whole
            $problem = UploadScan::jsonProblem($content);
            if ($problem !== '') {
                Session::addMessageAfterRedirect(self::withHelp($problem, 'versions'), false, ERROR);

                return new RedirectResponse($redirect);
            }
            /** @phpstan-ignore theCodingMachineSafe.function */
            $decoded = json_decode($content, true);
            // A layout of the other interface (files name theirs; older ones do not): refused, its
            // entries of GLPI and profiles belong to that interface
            $file_interface = is_array($decoded) ? Cast::string($decoded['interface'] ?? '') : '';
            if (in_array($file_interface, LayoutRepository::INTERFACES, true) && $file_interface !== $interface) {
                $names = Profile::getInterfaces();
                Session::addMessageAfterRedirect(self::withHelp(sprintf(
                    __('This file holds a layout of the interface "%1$s", but the layout shown here belongs to the interface "%2$s". Nothing was imported – please import it into a layout of "%1$s".', 'menumanager'),
                    htmlspecialchars($names[$file_interface] ?? $file_interface, ENT_QUOTES),
                    htmlspecialchars($names[$interface] ?? $interface, ENT_QUOTES),
                ), 'versions'), false, ERROR);

                return new RedirectResponse($redirect);
            }
            // The logos and background images of its appearance and the images of its texts first:
            // the layout keeps only images that are in the image store. An image may get another
            // name here (the name taken by another image): the layout is renamed before it is cleaned
            $images  = is_array($decoded) ? Appearance::importImages($decoded['images'] ?? null) : [];
            $raw     = is_array($decoded) && is_array($decoded['layout'] ?? null) ? $decoded['layout'] : $decoded;
            $layout  = Layout::sanitize(is_array($raw) ? Appearance::renameImages($raw, $images, true) : $raw);
            if ($layout['sectors'] === []) {
                Session::addMessageAfterRedirect(self::withHelp(__('The file does not contain a layout of the Menu Manager, nothing was imported.', 'menumanager'), 'versions'), false, ERROR);
            } else {
                // Profiles, saved searches and other objects of GLPI (forms, articles,
                // documents, ticket categories) are referred to by ids, which differ between
                // installations: checked by their names (see Transfer)
                $references = Transfer::readReferences($decoded);
                $adapted = null;
                if ($references !== null) {
                    // Own menu: only objects the user may see are found again (as in the editor:
                    // no groups or entities). Profiles only among those of this interface
                    $adapted = Transfer::adapt(
                        $layout,
                        $references,
                        NativeMenu::getProfiles($interface),
                        self::usableSearches($personal ? Cast::int(Session::getLoginUserID()) : 0),
                        self::getTargetNames($references['targets'], $personal),
                        $personal ? [] : self::getGroupNames(),
                        $personal ? [] : self::getEntityNames(),
                    );
                    $layout  = $adapted['layout'];
                }
                // (own CSS of the file only with the right to reset everything, else the stored one stays)
                // (and the settings of the Pro functions as stored while they are switched off)
                $layout = self::keepPro(self::keepOwnCss(self::withoutDefaults($layout), LayoutRepository::find($interface, $profiles_id, $users_id), $personal), $interface, $profiles_id, $users_id);
                if (!LayoutRepository::save($interface, $profiles_id, $layout, $users_id)) {
                    Session::addMessageAfterRedirect(self::withHelp(self::tooLargeMessage(LayoutRepository::MAX_LAYOUT_BYTES), 'versions'), false, ERROR);

                    return new RedirectResponse($redirect);
                }
                Session::addMessageAfterRedirect(__('The layout was imported and saved.', 'menumanager'));
                self::adaptationMessages($adapted['changed'] ?? [], $adapted['hidden'] ?? []);
                $ids = Transfer::referencedIds($layout);
                if ($references === null && ($ids['profiles'] !== [] || $ids['searches'] !== [])) {
                    Session::addMessageAfterRedirect(self::withHelp(__('The file does not name the profiles and saved searches it refers to (exported by an older version). If it comes from another GLPI, please check the entries limited to profiles and the links to saved searches.', 'menumanager'), 'versions'), false, WARNING);
                }
                self::unknownLoginsMessage(self::missingLogins(Transfer::referencedLogins($layout)));
            }
        } elseif ($operation === 'import_all') {
            if (!$personal) {
                /** @phpstan-ignore theCodingMachineSafe.function (invalid input gives null, handled here) */
                $choices = json_decode((string) $request->request->get('import_choices', ''), true);
                self::importAll((string) $request->request->get('layout', ''), is_array($choices) ? $choices : []);
            }
        } elseif ($operation === 'restore') {
            $version = LayoutRepository::getVersion($interface, $profiles_id, $request->request->getInt('version'), $users_id);
            if ($version === null) {
                Session::addMessageAfterRedirect(self::withHelp(__('This version does not exist (any more).', 'menumanager'), 'versions'), false, ERROR);
            } else {
                // (the own CSS of the version only with the right to reset everything, else the stored
                // one stays; the settings of the Pro functions as stored while they are switched off)
                LayoutRepository::save($interface, $profiles_id, self::keepPro(self::keepOwnCss($version, LayoutRepository::find($interface, $profiles_id, $users_id), $personal), $interface, $profiles_id, $users_id), $users_id);
                Session::addMessageAfterRedirect(__('The version was restored.', 'menumanager'));
            }
        } elseif ($operation === 'rename_version' && trim((string) $request->request->get('version_name', '')) !== '' && !Pro::usable()) {
            // Naming a version is a Pro function (removing a name is not)
            Session::addMessageAfterRedirect(self::proRefusal(), false, ERROR);
        } elseif ($operation === 'rename_version') {
            $named_before = LayoutRepository::countNamedVersions($interface, $profiles_id, $users_id);
            $renamed = LayoutRepository::renameVersion($interface, $profiles_id, $request->request->getInt('version'), (string) $request->request->get('version_name', ''), $users_id);
            // Not renamed although the version exists: the limit of named versions
            $limit = !$renamed && $named_before >= LayoutRepository::MAX_NAMED_VERSIONS && LayoutRepository::getVersion($interface, $profiles_id, $request->request->getInt('version'), $users_id) !== null;
            Session::addMessageAfterRedirect(
                match (true) {
                    $renamed => __('The name of the version was saved.', 'menumanager'),
                    $limit   => sprintf(__('This layout has %d named versions already: please delete one or remove its name first.', 'menumanager'), LayoutRepository::MAX_NAMED_VERSIONS),
                    default  => __('This version does not exist (any more).', 'menumanager'),
                },
                false,
                $renamed ? INFO : ERROR,
            );
        } elseif ($operation === 'delete_version') {
            $deleted = LayoutRepository::deleteVersion($interface, $profiles_id, $request->request->getInt('version'), $users_id);
            Session::addMessageAfterRedirect(
                $deleted ? __('The version was deleted.', 'menumanager') : __('This version does not exist (any more).', 'menumanager'),
                false,
                $deleted ? INFO : ERROR,
            );
        } elseif ($operation === 'copy_to' && !Pro::usable()) {
            // "Copy to" is a Pro function: nothing is copied while the Pro functions are switched off
            Session::addMessageAfterRedirect(self::proRefusal(), false, ERROR);
        } elseif ($operation === 'copy_to') {
            // The saved layout of this scope copied to other layouts of the same interface
            // (profiles or "all profiles"); they are replaced, their former state stays in
            // their versions. Not for the own menu. Only the parts chosen ("parts[]", without it
            // all): the others stay as they are in the target; a target without an own layout
            // starts from the one that applies to it (it keeps inheriting the appearance).
            $source = LayoutRepository::find($interface, $profiles_id, $users_id);
            $chosen = $request->request->all()['parts'] ?? null;
            // (in the order of PARTS, so the comparison below sees "all"; anything else in the request is ignored)
            $parts  = is_array($chosen) ? array_values(array_filter(Layout::PARTS, static fn(string $part): bool => in_array($part, $chosen, true))) : Layout::PARTS;
            $copied = [];
            $locked = [];
            if ($source !== null && !$personal && $parts !== []) {
                foreach (Cast::array($request->request->all()['targets'] ?? null) as $target_key) {
                    $target = self::parseScope(Cast::string($target_key));
                    if ($target === null || $target[3] !== 0 || $target[1] !== $interface || $target[0] === $scope_key) {
                        continue;
                    }
                    // (layouts that come from the source of the synchronisation are changed there only)
                    if (Sync::isLocked($target[1], $target[2])) {
                        $locked[] = self::getScopeLabel($target[0]);
                        continue;
                    }
                    // (the own CSS of the target stays without the right to reset everything)
                    $stored = LayoutRepository::find($target[1], $target[2]);
                    if ($parts === Layout::PARTS) {
                        LayoutRepository::save($target[1], $target[2], self::keepOwnCss($source, $stored, false));
                    } else {
                        $base = $stored;
                        if ($base === null) {
                            $base = LayoutRepository::findEffective($target[1], $target[2]) ?? ['sectors' => []];
                            unset($base['appearance']);
                        }
                        LayoutRepository::save($target[1], $target[2], self::keepOwnCss(Layout::withParts($base, $source, $parts), $stored, false));
                    }
                    $copied[] = self::getScopeLabel($target[0]);
                }
            }
            Session::addMessageAfterRedirect(
                $copied !== []
                    ? sprintf(__('The layout was copied to: %s', 'menumanager'), self::escapedList($copied))
                    : __('Nothing was copied (no target or part chosen, or the layout is not saved yet).', 'menumanager'),
                false,
                $copied !== [] ? INFO : WARNING,
            );
            if ($locked !== []) {
                Session::addMessageAfterRedirect(sprintf(__('Not copied, as these layouts come from the source of the synchronisation and are changed there: %s', 'menumanager'), self::escapedList($locked)), false, WARNING);
            }
        } elseif ($operation === 'delete_versions' || $operation === 'delete_unnamed_versions') {
            // All versions of this layout, or only the unnamed ones (named ones were kept on purpose)
            $deleted = LayoutRepository::deleteVersions($interface, $profiles_id, $users_id, $operation === 'delete_unnamed_versions');
            Session::addMessageAfterRedirect(sprintf(_n('%d version was deleted.', '%d versions were deleted.', $deleted, 'menumanager'), $deleted));
        } elseif ($operation === 'reset') {
            LayoutRepository::delete($interface, $profiles_id, $users_id);
            Session::addMessageAfterRedirect(
                $personal
                    ? __('Your own menu was deleted, the menu of your profile applies again.', 'menumanager')
                    : ($profiles_id > 0
                        ? __('The own layout of the profile was deleted, the layout for all profiles applies again.', 'menumanager')
                        : __('The layout was deleted, the menu of GLPI applies again.', 'menumanager')),
            );
        }

        return new RedirectResponse($redirect);
    }

    /**
     * "My favorites" in the editor: the pages added with the star, in one section (see Favorites).
     * They are stored apart from the menus, so only this section is edited (renamed, sorted,
     * deleted, links added) and saved – without versions, export or import.
     */
    private function favorites(Request $request, string $action, bool $can_read, bool $can_personal, string $applied): Response
    {
        $interface = Session::getCurrentInterface();
        $interface = is_string($interface) && in_array($interface, LayoutRepository::INTERFACES, true) ? $interface : 'central';
        $users_id  = Cast::int(Session::getLoginUserID());
        $redirect  = $action . '?scope=favorites';

        if ($request->getMethod() === 'POST') {
            $operation = (string) $request->request->get('operation', '');
            if ($operation === 'save') {
                $content = (string) $request->request->get('layout', '');
                /** @phpstan-ignore theCodingMachineSafe.function (invalid input gives null, handled below) */
                $decoded = strlen($content) > self::MAX_LAYOUT_REQUEST_BYTES ? null : json_decode($content, true);
                // Too large or not readable (e.g. a request cut off): nothing is changed – stored as
                // they are, the favorites would all be deleted
                if (!is_array($decoded)) {
                    Session::addMessageAfterRedirect(__('The layout could not be read, nothing was saved.', 'menumanager'), false, ERROR);

                    return new RedirectResponse($redirect);
                }
                $layout  = Layout::sanitize($decoded);
                $entries = [];
                foreach ($layout['sectors'] as $sector) {
                    if ($sector['id'] === Favorites::SECTOR_ID) {
                        $entries = $sector['entries'];
                    }
                }
                $entries = Favorites::sanitizeEntries($entries);
                // While the Pro functions are switched off, the favorites keep their Pro settings
                // (embedded websites, QR codes, periods) as stored, see Pro::freeze()
                if (!Pro::usable()) {
                    $stored = [];
                    foreach (Favorites::load($users_id, $interface) as $favorite) {
                        $stored[$favorite['id']] = $favorite;
                    }
                    $entries = array_values(Pro::freezeEntries($entries, $stored));
                }
                Favorites::store($users_id, $interface, $entries);
                Session::addMessageAfterRedirect(__('Your favorites were saved.', 'menumanager'));
            } elseif ($operation === 'reset') {
                Favorites::store($users_id, $interface, []);
                Session::addMessageAfterRedirect(__('All your favorites were deleted.', 'menumanager'));
            }

            return new RedirectResponse($redirect);
        }
        if ($request->getMethod() !== 'GET') {
            throw new MethodNotAllowedHttpException(['GET', 'POST']);
        }

        $favorites = Favorites::load($users_id, $interface);
        $editor = self::editorData(['sectors' => [Favorites::section($favorites, __('Favorites', 'menumanager'))]], [
            'favorites' => true,
            'saved'     => true,
            // The favorites are shown in the menu of the layout that applies to the user
            'looks'     => self::looks(Appearance::effective()),
            'profiles'  => (object) [],
            'interface' => $interface,
            'scope'     => 'favorites',
            'searches'  => self::getSavedSearches(true),
            'targets'   => TargetCatalog::choices($interface),
        ]);

        return $this->render('@menumanager/config.html.twig', [
            'action'      => $action,
            'form_query'  => http_build_query(['scope' => 'favorites']),
            'embed_help_url' => self::getEmbedHelpUrl(),
            'root_doc'    => Cast::string($editor['root_doc']),
            'scope'       => 'favorites',
            'scopes'      => self::getScopes($can_read, $can_personal, $applied),
            'state'       => __('The pages you added with the star next to the breadcrumbs. They are shown at the top of the menu that applies to you; that menu itself is not changed. Here you can rename, sort and delete them, or add links.', 'menumanager'),
            'shadow'      => null,
            'profiles_url' => '',
            'can_set_versions'   => false,
            // The appearance belongs to the layouts, not to the favorites
            'can_appearance'     => false,
            'can_personal'       => $can_personal,
            'max_versions_limit' => LayoutRepository::MAX_VERSIONS_LIMIT,
            'has_own'     => $favorites !== [],
            'readonly'    => false,
            'personal'    => true,
            'favorites'   => true,
            'is_helpdesk' => $interface === 'helpdesk',
            'versions'    => [],
            'sources'     => [],
            'copy_targets' => [],
            'export_url'  => '',
            'export_all_url' => '',
            'is_profile'  => false,
            'editor_json' => json_encode($editor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'csrf_token'  => Csrf::token(),
            'info'        => self::getInfo(),
            // "See all Pro functions" (with the version and the number of users, see pricesUrl())
            'prices_url'  => self::pricesUrl(),
            // Places in GLPI named in the settings (see glpiLinks()) and the interval of the synchronisation
            'glpi_links'  => self::glpiLinks(),
            'sync_interval' => Sync::intervalText(),
        ]);
    }

    /**
     * Preview "View as profile": the menu a profile would see with the layout of the editor (also
     * unsaved changes), as GLPI's menu array rendered by the plugin, reduced to what the preview
     * shows. POST: scope, layout (JSON), profiles_id (layouts for all profiles: the profile to show).
     * The layout of a profile is shown for this profile, the own menu for the user's current one.
     * Sections marked for the extra menu are flagged ("panel"), with the colours of the extra menu
     * (appearance), so the preview can show it next to GLPI's menu, on its side.
     */
    /**
     * A saved version of a layout as JSON ({"layout": …}), for "Compare" in the editor (GET "scope",
     * "id"); with the rights of the editor for that layout (own menu: only the user's own versions).
     */
    #[Route('/version', name: 'version', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function version(Request $request): Response
    {
        $scope = self::parseScope(Cast::string($request->query->all()['scope'] ?? ''));
        if ($scope === null || ($scope[0] === 'personal' ? !Rights::canPersonal() : !Rights::canRead())) {
            throw new AccessDeniedHttpException();
        }
        // "Compare" is a Pro function: refused while the Pro functions are switched off
        if (!Pro::usable()) {
            return JsonAnswer::of(['error' => __('This is a Pro function: the trial has ended. Unlock the Pro functions to use it again.', 'menumanager')], 403);
        }
        [$scope_key, $interface, $profiles_id, $users_id] = $scope;
        $layout = LayoutRepository::getVersion($interface, $profiles_id, Cast::int($request->query->all()['id'] ?? 0), $users_id);
        if ($layout === null) {
            return JsonAnswer::of(['error' => 'not found'], 404);
        }
        // Completed with GLPI's menu as the editor completes the layout it shows (config()): the
        // sections and entries GLPI adds, their names and icons – else every one of them would
        // count as a difference, also right after saving
        $native = match (true) {
            $scope_key === 'personal' => NativeMenu::forProfile(MenuHook::getProfileId()) ?? [],
            $profiles_id > 0          => NativeMenu::forProfile($profiles_id) ?? [],
            default                   => NativeMenu::forInterface($interface),
        };

        $completed = Layout::complete($layout, $native);
        // The user menu, header and footer as the editor shows them too (GLPI's entries of the user
        // menu with their names and icons, an empty bar instead of none)
        $completed['usermenu'] = UserMenu::complete($layout['usermenu'] ?? null);
        $completed['footer']   = Footer::complete($layout['footer'] ?? null);
        $completed['header']   = Header::complete($layout['header'] ?? null);

        return JsonAnswer::of(['layout' => $completed]);
    }

    /**
     * Users of GLPI whose login or name contains the text "q" (at least 2 characters): their login and
     * full name, at most 15, for the limit "only for these users" of the editor. Only for users who
     * may change the shared layouts and see the users of GLPI.
     */
    #[Route('/users', name: 'users', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function users(Request $request): Response
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!Rights::canUpdate() || !Session::haveRight(User::$rightname, READ)) {
            throw new AccessDeniedHttpException();
        }
        $text = trim(Cast::string($request->query->all()['q'] ?? ''));
        $found = [];
        if (mb_strlen($text) >= 2) {
            // LIKE with the text escaped: "%" and "_" of the text are no wildcards
            $like = '%' . addcslashes($text, '%_\\') . '%';
            $rows = $DB->request([
                'SELECT' => ['name', 'realname', 'firstname'],
                'FROM'   => User::getTable(),
                'WHERE'  => [
                    'is_deleted' => 0,
                    'is_active'  => 1,
                    'OR'         => [['name' => ['LIKE', $like]], ['realname' => ['LIKE', $like]], ['firstname' => ['LIKE', $like]]],
                    // Only users with a profile in the entities the caller works in (with their
                    // sub-entities where the profile is recursive), as GLPI's own choice of users
                    'id'         => new QuerySubQuery([
                        'SELECT' => 'users_id',
                        'FROM'   => Profile_User::getTable(),
                        'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria(Profile_User::getTable(), '', '', true),
                    ]),
                ],
                'ORDER'  => 'name',
                'LIMIT'  => 15,
            ]);
            $names = new DbUtils();
            foreach ($rows as $row) {
                $row   = Cast::array($row);
                $login = mb_strtolower(Cast::string($row['name'] ?? ''));
                // The name as GLPI writes it everywhere (order of the user's preferences, e.g.
                // "Doe John"), as "Who sees it?" names the user checked; empty when GLPI has only
                // the login (then the suggestion shows the login alone)
                $name = trim($names->formatUserName(0, Cast::string($row['name'] ?? ''), Cast::string($row['realname'] ?? ''), Cast::string($row['firstname'] ?? '')));
                $found[] = [
                    'login' => $login,
                    'name'  => mb_strtolower($name) === $login ? '' : $name,
                ];
            }
        }
        return JsonAnswer::of($found);
    }

    /**
     * Rights of GLPI an own section, link or separator can require: name of the right => name of
     * its objects (e.g. "change" => "Changes"), sorted by that name. The usual types of GLPI; those
     * this GLPI does not have are left out.
     *
     * @return list<array{name: string, label: string}>
     */
    private static function getRightChoices(): array
    {
        $types = ['Ticket', 'Problem', 'Change', 'Computer', 'Monitor', 'Software', 'NetworkEquipment', 'Peripheral', 'Printer', 'Phone',
            'CartridgeItem', 'ConsumableItem', 'Rack', 'Enclosure', 'PDU', 'PassiveDCEquipment', 'Cable', 'Certificate', 'Datacenter', 'Appliance',
            'Contract', 'Supplier', 'Contact', 'Budget', 'Document', 'Line', 'KnowbaseItem', 'Reminder', 'RSSFeed', 'Project', 'Reservation',
            'User', 'Group', 'Entity', 'Profile', 'Config', 'Rule', 'Notification', 'Glpi\\Form\\Form'];
        $choices = [];
        foreach ($types as $type) {
            if (!class_exists($type) || !property_exists($type, 'rightname')) {
                continue;
            }
            $right = Cast::string($type::$rightname);
            if ($right === '' || isset($choices[$right])) {
                continue;
            }
            $choices[$right] = ['name' => $right, 'label' => Cast::string($type::getTypeName(Session::getPluralNumber()))];
        }
        usort($choices, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $choices;
    }

    /**
     * A required right "<name>:<bit>" as text, e.g. "Changes – Create" (as editor.js rightText()).
     */
    public static function rightText(string $value): string
    {
        [$name, $bit] = array_pad(explode(':', $value, 2), 2, '');
        $right = array_column(self::getRightChoices(), 'label', 'name')[$name] ?? $name;
        $level = array_column(self::getRightLevels(), 'label', 'value')[(int) $bit] ?? $bit;

        return $right . ' – ' . $level;
    }

    /**
     * Levels of a required right (Layout::RIGHT_LEVELS) with GLPI's names.
     *
     * @return list<array{value: int, label: string}>
     */
    private static function getRightLevels(): array
    {
        return [
            ['value' => READ, 'label' => __('Read')],
            ['value' => UPDATE, 'label' => __('Update')],
            ['value' => CREATE, 'label' => __('Create')],
            ['value' => DELETE, 'label' => __('Delete')],
            ['value' => PURGE, 'label' => __('Purge')],
        ];
    }

    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/preview', name: 'preview')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function preview(Request $request): Response
    {
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $scope = self::parseScope((string) $request->request->get('scope', ''));
        if ($scope === null || ($scope[0] === 'personal' ? !Rights::canPersonal() : !Rights::canRead())) {
            throw new AccessDeniedHttpException();
        }
        [, $interface, $profiles_id, $users_id] = $scope;

        if ($users_id > 0) {
            $shown = MenuHook::getProfileId();
        } elseif ($profiles_id > 0) {
            $shown = $profiles_id;
        } else {
            // Any profile of the interface; the first one if none (or another) was asked for
            $profiles = NativeMenu::getProfiles($interface);
            $shown = $request->request->getInt('profiles_id');
            if (!isset($profiles[$shown])) {
                $shown = (int) array_key_first($profiles);
            }
        }

        $content  = (string) $request->request->get('layout', '');
        /** @phpstan-ignore theCodingMachineSafe.function (invalid input gives null, handled below) */
        $decoded  = strlen($content) > self::MAX_LAYOUT_REQUEST_BYTES ? null : json_decode($content, true);
        $layout   = Layout::sanitize(is_array($decoded) ? $decoded : []);
        // The user menu as sent (the favorites and recently viewed objects below rebuild the layout)
        $sent_usermenu = $layout['usermenu'] ?? null;
        // The whole menu as the user sees it: with their favorites and recently viewed objects at
        // the top – only for their own profile (or own menu), as these are personal
        $personal = $shown === MenuHook::getProfileId();
        $viewer   = Cast::int(Session::getLoginUserID());
        if ($personal) {
            if (Rights::canPersonal()) {
                $layout = Favorites::withFavorites($layout, Favorites::load($viewer, $interface), __('Favorites', 'menumanager')) ?? $layout;
            }
            // (not when the user shows "Recently viewed" nowhere, as in the menu, see MenuHook)
            if (Preferences::get($viewer)['recent_place'] !== 'none') {
                $layout = Recent::withSection($layout, Recent::section($viewer, __('Recently viewed', 'menumanager'))) ?? $layout;
            }
        }
        $native   = NativeMenu::forProfile($shown) ?? [];
        $language = is_string($_SESSION['glpilanguage'] ?? null) ? $_SESSION['glpilanguage'] : 'en_GB';
        // Rendered as for a user with the extra menu switched on: its sections get PANEL_CLASS
        // The period of own entries applies (today); groups and entities are not about a profile
        $completed = Layout::complete($layout, $native);
        // (with the click keys while "Frequently visited" is added below: it finds its pages by them)
        $frequent = $personal && Frequent::enabled($viewer);
        $menu     = MenuRenderer::render($completed, $native, $language, null, $shown, true, null, true, false, Audience::today(), $frequent);
        if ($personal) {
            // As in the menu (MenuHook): the pages the user opens most below the favorites, and the
            // favorites and "Recently viewed" at the place the user chose for them
            if ($frequent) {
                $menu = Frequent::addToMenu($menu, $interface);
            }
            $menu = self::placePersonalForPreview($menu);
        }

        // The appearance of the layout as sent (also not saved yet), with the parts it inherits (or all
        // of it) from the next level
        $looks = self::looks(Appearance::withInherited($layout['appearance'] ?? null, match (true) {
            $users_id > 0    => LayoutRepository::findAppearance($interface, MenuHook::getProfileId())['settings'],
            $profiles_id > 0 => LayoutRepository::findAppearance($interface, 0)['settings'],
            default          => null,
        }));

        $response = new JsonResponse([
            'profiles_id' => $shown,
            'sectors'     => self::previewSectors($menu, $completed, $language, $shown),
            // The symbol of the editor next to "Collapse menu" (setup.php): for profiles that may
            // open the editor ("Read" or "Own menu"; for the own menu the user's own rights)
            'editor_icon' => ($users_id > 0 ? (Rights::canRead() || Rights::canPersonal()) : self::profileOpensEditor($shown)) ? MenuHook::OWN_ICON : '',
            // The user menu (top right): as in the editor
            // Its look: colour, background image with its veil, font size ("like GLPI's menu" and
            // "like the extra menu" resolved, see Appearance::userLook())
            'usermenu_look' => $looks['user'],
            'usermenu'    => UserMenu::preview(
                $sent_usermenu,
                $language,
                $shown,
            ),
            'glpi'        => $looks['glpi'],
            'panel'       => $looks['panel'],
            // The footer (see Footer::preview()) and its look (colour, image, font size, height)
            'footer'      => Footer::preview($completed['footer'] ?? null, $completed['sectors'], $language, $shown),
            'footer_look' => $looks['footer'],
            // The header likewise (see Header::preview()), with "hide_glpi"
            'header'      => Header::preview($completed['header'] ?? null, $completed['sectors'], $language, $shown),
            'header_look' => $looks['header'],
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The favorites and "Recently viewed" of the preview at the place the user chose for them
     * (personal settings, see MenuHook::personalPlaces() and placePersonalSections()): marked for the
     * extra menu, the footer or the user menu with the classes previewSectors() reads ("glpi": they
     * stay at the top of GLPI's menu).
     *
     * @param array<mixed> $menu
     *
     * @return array<mixed>
     */
    private static function placePersonalForPreview(array $menu): array
    {
        $places = MenuHook::personalPlaces(Asset::rootDoc());
        foreach (['favorites' => Favorites::SECTOR_ID, 'recent' => Recent::SECTOR_ID] as $group => $id) {
            $key = 'mm-' . $id;
            if (!is_array($menu[$key] ?? null)) {
                continue;
            }
            $class = match ($places[$group]) {
                'panel'    => MenuRenderer::PANEL_CLASS,
                'footer'   => MenuRenderer::FOOTER_CLASS,
                'usermenu' => MenuRenderer::USERMENU_CLASS,
                default    => '',
            };
            if ($class !== '') {
                $menu[$key]['icon'] = trim(Cast::string($menu[$key]['icon'] ?? '') . ' ' . $class);
                // (the footer has no item for it: the preview puts it at the start of the footer)
                $menu[$key]['mm_quick'] = $places[$group];
            }
        }

        return $menu;
    }

    /**
     * The extras of the entries of a layout for the preview, by the class that marks them in the menu
     * (MenuRenderer::extraKey()): description (tooltip), mark (only while its period lasts, as in
     * MenuHook::extras()), keyboard shortcut and whether it has a QR code.
     *
     * @param list<Entry> $entries
     *
     * @return array<string, array{description: string, tag: string, shortcut: string, qr: bool}>
     */
    private static function previewExtras(array $entries): array
    {
        $today  = date('Y-m-d');
        $extras = [];
        foreach ($entries as $entry) {
            $tag   = $entry['tag'] ?? '';
            $until = $entry['tag_until'] ?? '';
            $extras[MenuRenderer::extraKey($entry['id'])] = [
                'description' => $entry['description'] ?? '',
                // Dates "YYYY-MM-DD" compare correctly as strings
                'tag'         => $tag !== '' && ($until === '' || $today <= $until) ? $tag : '',
                'shortcut'    => $entry['shortcut'] ?? '',
                'qr'          => QrCode::address($entry) !== '',
            ];
        }

        return $extras;
    }

    /**
     * The shown sections and entries of a menu array for the preview: names, icons (without the
     * plugin's own classes) and what the classes of the plugin mean. Own sections without entries
     * (e.g. just added) are not in GLPI's menu; they are listed at their place with "empty", so the
     * editor can show them with a hint.
     *
     * @param array<mixed> $menu
     * @param LayoutData   $layout the completed layout the menu was rendered from
     *
     * @return list<array{key: string, title: string, icon: string, color: string, panel: bool, footer: bool, header: bool, usermenu: bool, quick: string, empty: bool, entries: list<array{title: string, icon: string, separator: bool, heading: bool, newtab: bool, count: bool, color: string, description?: string, tag?: string, shortcut?: string, qr?: bool}>}>
     */
    private static function previewSectors(array $menu, array $layout, string $language, int $profiles_id): array
    {
        // Description, mark, shortcut and QR code of the entries (the menu only has a class for them)
        $all_entries = [];
        foreach ($layout['sectors'] as $layout_sector) {
            array_push($all_entries, ...$layout_sector['entries']);
        }
        $extras = self::previewExtras($all_entries);
        // Rendered sections by their key in the menu ("mm-<id>" for own ones)
        $rendered = [];
        foreach ($menu as $key => $sector) {
            if (!is_array($sector) || !Layout::isDisplayedSector($sector)) {
                continue;
            }
            $entries = [];
            foreach (Layout::pageEntries($sector) as $item) {
                $classes = explode(' ', Cast::string($item['icon'] ?? ''));
                // The extras of the entry: through its class "mm-x-<crc32 of its id>", if it has one
                $extra = [];
                foreach ($classes as $class) {
                    if (isset($extras[$class])) {
                        $extra = $extras[$class];
                        break;
                    }
                }
                $entries[] = $extra + [
                    'title'     => strip_tags(Cast::string($item['title'] ?? '')),
                    'icon'      => self::withoutOwnClasses($classes),
                    'separator' => in_array(MenuRenderer::SEPARATOR_CLASS, $classes, true),
                    'heading'   => in_array(MenuRenderer::HEADING_CLASS, $classes, true),
                    'newtab'    => in_array(MenuRenderer::NEWTAB_CLASS, $classes, true),
                    'count'     => in_array(MenuRenderer::COUNT_CLASS, $classes, true),
                    // Own text colour ('' = the one of the menu)
                    'color'     => MenuRenderer::colorOfClasses($classes),
                ];
            }
            $sector_classes = explode(' ', Cast::string($sector['icon'] ?? ''));
            $rendered[(string) $key] = [
                'title'   => strip_tags(Cast::string($sector['title'] ?? '')),
                'icon'    => self::withoutOwnClasses($sector_classes),
                // Own text colour of the section ('' = the one of the menu), also unsaved
                'color'   => MenuRenderer::colorOfClasses($sector_classes),
                // Id of the section in the layout (own sections are "mm-<id>" in the menu); the
                // sections of the footer refer to it
                'key'     => str_starts_with((string) $key, 'mm-') ? substr((string) $key, 3) : (string) $key,
                // Shown in the extra menu (for users who switched it on)
                'panel'   => in_array(MenuRenderer::PANEL_CLASS, $sector_classes, true),
                // Shown in the footer or the user menu instead of the main menu
                'footer'  => in_array(MenuRenderer::FOOTER_CLASS, $sector_classes, true),
                'header'  => in_array(MenuRenderer::HEADER_CLASS, $sector_classes, true),
                'usermenu' => in_array(MenuRenderer::USERMENU_CLASS, $sector_classes, true),
                // Favorites or "Recently viewed" at another place than GLPI's menu (see placePersonalForPreview())
                'quick'   => Cast::string($sector['mm_quick'] ?? ''),
                'empty'   => false,
                'entries' => $entries,
            ];
        }

        // In the order of the layout, with the empty own sections the profile would see
        $audience = Audience::today();
        $sectors  = [];
        foreach ($layout['sectors'] as $sector) {
            $key = $sector['custom'] ? 'mm-' . $sector['id'] : $sector['id'];
            if (isset($rendered[$key])) {
                $sectors[] = $rendered[$key];
                unset($rendered[$key]);
            } elseif ($sector['custom'] && !$sector['hidden'] && Layout::isVisibleFor($sector, $profiles_id, $audience)) {
                $sectors[] = [
                    'key'     => $sector['id'],
                    'title'   => Layout::labelFor($sector, $language, $sector['id']),
                    'icon'    => $sector['icon'] !== '' ? $sector['icon'] : Layout::SECTOR_ICON,
                    'color'   => $sector['color'] ?? '',
                    'panel'   => (bool) ($sector['panel'] ?? false),
                    'footer'  => in_array($sector['id'], Footer::sectors($layout['footer'] ?? null), true),
                    'header'  => in_array($sector['id'], Header::sectors($layout['header'] ?? null), true),
                    'usermenu' => (bool) ($sector['in_usermenu'] ?? false),
                    'quick'   => '',
                    'empty'   => true,
                    'entries' => [],
                ];
            }
        }

        // Sections of the menu that are not in the layout (none, as it is completed) at the end
        return array_merge($sectors, array_values($rendered));
    }

    /**
     * Icon classes without the markers of the plugin ("mm-...").
     *
     * @param list<string> $classes
     */
    private static function withoutOwnClasses(array $classes): string
    {
        return implode(' ', array_filter($classes, static fn(string $class): bool => $class !== '' && !str_starts_with($class, 'mm-')));
    }

    /**
     * Download of a layout as a JSON file. The file can be imported into the same or another GLPI;
     * entries that do not exist there are kept in the layout and shown again when available.
     * The names of what the layout refers to are only those the user may see: never names of other
     * users' private saved searches; with $only_visible (own menu, or a user who may only look at
     * the layouts) no names of forms, articles or documents the user may not open; in an own menu
     * ($personal) none of groups and entities (the editor does not show them there either).
     *
     * @param array{sectors: list<array<string, mixed>>} $layout
     */
    private static function export(array $layout, string $scope_key, string $interface, bool $personal, bool $only_visible): Response
    {
        $content = self::exportContent($layout, $personal, $only_visible);

        return self::jsonDownload([
            'plugin'         => 'menumanager',
            'plugin_version' => PLUGIN_MENUMANAGER_VERSION,
            'glpi_version'   => GLPI_VERSION,
            'interface'      => $interface,
            'exported'       => date('c'),
            'layout'         => $content['layout'],
            'references'     => $content['references'],
            'images'         => (object) $content['images'],
        ], $scope_key);
    }

    /**
     * What an export holds of a layout: the layout, the names of the profiles, saved searches and
     * other objects of GLPI it refers to by id, so another installation can check them on import
     * (see Transfer), and the logos and background images of its appearance and the images of its
     * formatted texts (name => base64).
     *
     * $personal: an own menu (no groups and entities named); $only_visible: only names of forms,
     * articles and documents the logged-in user may open; $owner: the user whose private saved
     * searches are named (0 = the logged-in user; others' private searches never).
     *
     * @param array<string, mixed> $layout
     *
     * @return array{layout: LayoutData, references: array<string, mixed>, images: array<string, string>}
     */
    private static function exportContent(array $layout, bool $personal, bool $only_visible = false, int $owner = 0): array
    {
        $clean = Layout::sanitize($layout);
        $ids   = Transfer::referencedIds($clean);

        return [
            'layout'     => $clean,
            'references' => Transfer::describe(
                $clean,
                self::getProfileNames(),
                self::describeSearches($ids['searches'], $owner > 0 ? $owner : Cast::int(Session::getLoginUserID())),
                self::getTargetNames(array_map(static fn(array $target_ids): array => array_fill_keys($target_ids, ''), $ids['targets']), $only_visible),
                // (personal exports do not name groups and entities: no list at all, see Transfer::describe())
                $personal ? null : self::getGroupNames(),
                $personal ? null : self::getEntityNames(),
            ),
            'images'     => Appearance::exportLayoutImages($clean),
        ];
    }

    /**
     * An export as a file to download ("menumanager-<name>-<date>.json").
     *
     * @param array<string, mixed> $data
     */
    private static function jsonDownload(array $data, string $name): Response
    {
        $response = new Response(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $response->headers->set('Content-Type', 'application/json; charset=UTF-8');
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="menumanager-%s-%s.json"', $name, date('Y-m-d')));

        return $response;
    }

    /**
     * The messages after an import: names of the entries found again under another id ($changed) and
     * of those hidden because their object does not exist here ($hidden).
     *
     * @param list<string> $changed
     * @param list<string> $hidden
     */
    private static function adaptationMessages(array $changed, array $hidden): void
    {
        // (the names come from the imported file; GLPI shows these messages as HTML)
        if ($changed !== []) {
            Session::addMessageAfterRedirect(self::withHelp(sprintf(
                __('Profiles, groups, entities, saved searches or other objects of GLPI (forms, articles, documents, ticket categories) of these entries were found here under another number and changed: %s', 'menumanager'),
                self::escapedList($changed),
            ), 'versions'), false, WARNING);
        }
        if ($hidden !== []) {
            Session::addMessageAfterRedirect(self::withHelp(sprintf(
                __('Profiles, groups, entities, saved searches or other objects of GLPI (forms, articles, documents) of these entries do not exist here, so they were hidden – please check them: %s', 'menumanager'),
                self::escapedList($hidden),
            ), 'versions'), false, WARNING);
        }
    }

    /**
     * Names joined by commas for a message after a redirect, each escaped for HTML (GLPI shows these
     * messages as HTML; names of a file or of profiles could hold "<").
     *
     * @param list<string> $names
     */
    private static function escapedList(array $names): string
    {
        return implode(', ', array_map(static fn(string $name): string => htmlspecialchars($name, ENT_QUOTES), $names));
    }

    /**
     * "Export all layouts": the layouts for all profiles and of the profiles, of all interfaces, and
     * the settings of the plugin, in one file, to carry them to another installation; with $own also
     * the own menus of the users with their personal settings and favorites. Without layouts of
     * profiles or users that do not exist any more. Profiles and users are given with id and name,
     * as ids can differ between installations (see importAllData()). Also used by Sync.
     *
     * Own menus, favorites and personal settings of other users belong to them: only with
     * $other_users (the right to reset everything, see SettingsController::canReset()); without, only
     * those of the logged-in user. Users are named with login, first name, last name and e-mail
     * address, so the import can tell a different person with the same login. Each own menu names the
     * saved searches of its owner (also the private ones). $only_visible: only names of forms,
     * articles and documents the logged-in user may open (users who may only look at the layouts).
     *
     * @return array<string, mixed>
     */
    public static function exportAllData(bool $own, bool $other_users = false, bool $only_visible = false): array
    {
        $viewer = Cast::int(Session::getLoginUserID());
        $profiles = self::getProfileNames();
        $stored = [];
        foreach (LayoutRepository::INTERFACES as $interface) {
            $stored[] = [$interface, 0];
        }
        foreach (LayoutRepository::getProfileLayouts() as $id => $interface) {
            if (isset($profiles[$id])) {
                $stored[] = [$interface, $id];
            }
        }
        $layouts = [];
        $images  = [];
        foreach ($stored as [$interface, $id]) {
            $layout = LayoutRepository::find($interface, $id);
            if ($layout === null) {
                continue;
            }
            $content = self::exportContent($layout, false, $only_visible);
            $layouts[] = ['interface' => $interface, 'profiles_id' => $id, 'profile' => $profiles[$id] ?? '', 'layout' => $content['layout'], 'references' => $content['references']];
            $images += $content['images'];
        }
        foreach ($own ? LayoutRepository::getOwnLayouts() : [] as $menu) {
            if (!$other_users && $menu['users_id'] !== $viewer) {
                continue;
            }
            $user   = new User();
            $layout = LayoutRepository::find($menu['interface'], $menu['profiles_id'], $menu['users_id']);
            if ($layout === null || !$user->getFromDB($menu['users_id'])) {
                continue;
            }
            // The saved searches of the owner (also the private ones), not of the exporting user
            $content = self::exportContent($layout, false, $only_visible, $menu['users_id']);
            $layouts[] = ['interface' => $menu['interface'], 'profiles_id' => $menu['profiles_id'], 'profile' => $profiles[$menu['profiles_id']] ?? '',
                'users_id' => $menu['users_id']] + self::userIdentity($user) + ['layout' => $content['layout'], 'references' => $content['references']];
            $images += $content['images'];
        }
        // Personal settings and favorites go with the own menus
        $users = [];
        foreach ($own ? Preferences::userIds() : [] as $users_id) {
            if (!$other_users && $users_id !== $viewer) {
                continue;
            }
            $user = new User();
            if ($user->getFromDB($users_id)) {
                $favorites = [];
                foreach (LayoutRepository::INTERFACES as $interface) {
                    $favorites[$interface] = Favorites::load($users_id, $interface);
                }
                $users[] = ['users_id' => $users_id] + self::userIdentity($user) + ['settings' => Preferences::get($users_id), 'favorites' => $favorites];
            }
        }

        return [
            'plugin'         => 'menumanager',
            'plugin_version' => PLUGIN_MENUMANAGER_VERSION,
            'glpi_version'   => GLPI_VERSION,
            'exported'       => date('c'),
            'layouts'        => $layouts,
            'users'          => $users,
            // The settings of the plugin that are the same for everybody
            // (the number of versions as set, also while the Pro functions are switched off)
            'settings'       => ['max_versions' => LayoutRepository::storedMaxVersions(), 'stats' => Stats::enabled()],
            'images'         => (object) $images,
        ];
    }

    /**
     * "Import all layouts": each layout of the file replaces the one of its interface and profile,
     * an own menu the one of its user, found by Transfer::resolve() (the same id with the same name,
     * else the only one with this name) among the profiles of its interface. With several profiles of
     * that name the user decides in the editor: $choices = position in the file => id of the profile;
     * without a choice the layout is left out and named with the ids. Others stay, and a layout whose
     * profile or user does not exist here is left out and named. Their former state stays in their
     * versions. The settings of the plugin and the personal settings and favorites of the users in
     * the file are taken over (those of other users only with the right to reset everything).
     *
     * @param array<mixed> $choices
     */
    private static function importAll(string $content, array $choices = []): void
    {
        $result = self::importAllData($content, $choices, true);
        if ($result['error'] !== '') {
            Session::addMessageAfterRedirect(self::withHelp($result['error'], 'versions'), false, ERROR);

            return;
        }
        $imported = $result['imported'];
        Session::addMessageAfterRedirect(sprintf(_n('%d layout was imported.', '%d layouts were imported.', $imported, 'menumanager'), $imported), false, $imported > 0 ? INFO : WARNING);
        // Names of profiles and users come from the file: escaped, as GLPI shows these messages as HTML
        foreach ($result['unclear'] as $name => $candidates) {
            Session::addMessageAfterRedirect(self::withHelp(sprintf(__('"%1$s" was not imported: several profiles have this name (IDs %2$s). Please choose one of them when importing.', 'menumanager'), htmlspecialchars((string) $name, ENT_QUOTES), implode(', ', $candidates)), 'versions'), false, WARNING);
        }
        $lists = [
            'skipped'         => __('Not imported, as these profiles or users do not exist here: %s', 'menumanager'),
            'other_interface' => __('Not imported, as these profiles exist here only in the other interface (standard or simplified): %s', 'menumanager'),
            'not_allowed'     => __('Not imported: own menus, favorites and personal settings of other users need the right to change the configuration of GLPI too. Users concerned: %s', 'menumanager'),
            'other_person'    => __('Not imported, as these users exist here but seem to be different persons (first name, last name and e-mail address differ): %s', 'menumanager'),
            'unnamed'         => __('The file does not name the profiles, groups and entities these entries are limited to (exported by an older version), so they were hidden – please check them: %s', 'menumanager'),
            'synced'          => __('Not imported, as these layouts come from the source of the synchronisation and are changed there: %s', 'menumanager'),
            'too_large'       => __('Not imported, as these layouts are larger than any real layout: %s', 'menumanager'),
        ];
        foreach ($lists as $key => $message) {
            if ($result[$key] !== []) {
                Session::addMessageAfterRedirect(self::withHelp(sprintf($message, self::escapedList(array_values(array_unique($result[$key])))), 'versions'), false, WARNING);
            }
        }
        self::adaptationMessages(array_values(array_unique($result['changed'])), array_values(array_unique($result['hidden'])));
        self::unknownLoginsMessage($result['unknown_logins']);
        if ($result['pro_kept']) {
            Session::addMessageAfterRedirect(self::withHelp(__('The Pro functions are switched off (the trial has ended): their settings were kept as they were, new ones were not taken.', 'menumanager'), 'faq-pro-after'), false, WARNING);
        }
    }

    /**
     * Imports a file of all layouts, see importAll(); without messages, also without a session
     * (automatic action, see Sync). "error": why nothing was imported ('' = imported); the other
     * keys see IMPORT_NONE. $by_user: imported by the logged-in user in the editor (not by the
     * synchronisation, which takes everything of the source) – the own CSS of the file then only with
     * the right to reset everything (see keepOwnCss()).
     *
     * @param array<mixed> $choices
     *
     * @return array{error: string, imported: int, skipped: list<string>, other_interface: list<string>, unclear: array<string, list<int>>, not_allowed: list<string>, other_person: list<string>, changed: list<string>, hidden: list<string>, unnamed: list<string>, unknown_logins: list<string>, pro_kept: bool, stored: list<string>, synced: list<string>, too_large: list<string>}
     */
    public static function importAllData(string $content, array $choices = [], bool $by_user = false): array
    {
        $none = self::IMPORT_NONE;
        // Size first: nothing larger is read at all (the synchronisation reads at most
        // Sync::MAX_ANSWER_BYTES, which is less)
        if (strlen($content) > self::MAX_IMPORT_REQUEST_BYTES) {
            return ['error' => self::tooLargeMessage(self::MAX_IMPORT_REQUEST_BYTES)] + $none;
        }
        // Malicious code in the file (see UploadScan): refused as a whole
        $problem = UploadScan::jsonProblem($content);
        if ($problem !== '') {
            return ['error' => $problem] + $none;
        }
        /** @phpstan-ignore theCodingMachineSafe.function */
        $decoded = json_decode($content, true);
        $layouts = is_array($decoded) ? ($decoded['layouts'] ?? null) : null;
        if (!is_array($decoded) || !is_array($layouts) || $layouts === []) {
            return ['error' => __('The file does not contain all layouts of the Menu Manager, nothing was imported.', 'menumanager')] + $none;
        }
        // The images of all layouts first (name in the file => name here, see Appearance::importImages()):
        // each layout is renamed with it before it is cleaned
        $images = Appearance::importImages($decoded['images'] ?? null);
        // Profiles per interface: a layout's profiles are only looked for in its own interface
        $profiles = [];
        foreach (LayoutRepository::INTERFACES as $interface) {
            $profiles[$interface] = NativeMenu::getProfiles($interface);
        }
        // Own data of other users only with the right to reset everything (none without a session)
        $viewer    = Cast::int(Session::getLoginUserID());
        $can_reset = SettingsController::canReset();
        $result    = $none;
        $logins    = [];
        foreach ($layouts as $position => $entry) {
            $entry     = Cast::array($entry);
            $interface = Cast::string($entry['interface'] ?? '');
            $raw       = $entry['layout'] ?? null;
            $layout    = Layout::sanitize(is_array($raw) ? Appearance::renameImages($raw, $images, true) : $raw);
            if (!in_array($interface, LayoutRepository::INTERFACES, true) || $layout['sectors'] === []) {
                continue;
            }
            $here      = $profiles[$interface];
            $name      = Cast::string($entry['profile'] ?? '');
            $id        = $name === '' ? 0 : Cast::int(Transfer::resolve($here, Cast::int($entry['profiles_id'] ?? 0), $name));
            $login     = Cast::string($entry['user'] ?? '');
            if ($name !== '' && $id === 0) {
                // Several profiles of this name: the choice of the user (only one of them), or left out
                $candidates = Transfer::candidates($here, $name);
                $chosen     = Cast::int($choices[$position] ?? 0);
                if (in_array($chosen, $candidates, true)) {
                    $id = $chosen;
                } elseif (count($candidates) > 1) {
                    $result['unclear'][$name] = $candidates;
                    continue;
                } elseif (in_array($name, $profiles[$interface === 'central' ? 'helpdesk' : 'central'], true)) {
                    // Only a profile of the other interface has this name: not the one meant
                    $result['other_interface'][] = $name;
                    continue;
                } else {
                    $result['skipped'][] = $name;
                    continue;
                }
            }
            // A layout that comes from the source of the synchronisation is changed there only (not by
            // an import of the user; the synchronisation itself imports it, $by_user false)
            if ($by_user && $login === '' && Sync::isLocked($interface, $id)) {
                $result['synced'][] = $name !== '' ? $name : __('All profiles', 'menumanager');
                continue;
            }
            $owner = 0;
            if ($login !== '') {
                $refusal = self::ownDataRefusal($entry, $viewer, $can_reset);
                if (is_string($refusal)) {
                    $result[$refusal][] = $login;
                    continue;
                }
                $owner = $refusal;
            }
            $references = Transfer::readReferences($entry);
            if ($references !== null) {
                // An own menu: the saved searches of its owner here (private ones too)
                $adapted = Transfer::adapt($layout, $references, $here, self::usableSearches($owner), self::getTargetNames($references['targets'], false), self::getGroupNames(), self::getEntityNames());
                $layout  = $adapted['layout'];
                $result['changed'] = array_merge($result['changed'], $adapted['changed']);
                $result['hidden']  = array_merge($result['hidden'], $adapted['hidden']);
            } else {
                // A file without names of what its ids stand for (older versions): limits to
                // profiles, groups and entities cannot be checked, those sections and entries hidden
                $unchecked = Transfer::hideLimited($layout);
                $layout    = $unchecked['layout'];
                $result['unnamed'] = array_merge($result['unnamed'], $unchecked['hidden']);
            }
            $logins = array_merge($logins, Transfer::referencedLogins($layout));
            $layout = self::withoutDefaults($layout);
            if ($by_user) {
                $layout = self::keepOwnCss($layout, LayoutRepository::find($interface, $id, $owner), $owner > 0);
            }
            // The settings of the Pro functions as stored while they are switched off (one message
            // for the whole file, see below)
            $kept   = self::keepPro($layout, $interface, $id, $owner, false);
            $result['pro_kept'] = $result['pro_kept'] || $kept != $layout;
            // (a layout larger than LayoutRepository::MAX_LAYOUT_BYTES is not stored: left out)
            if (!LayoutRepository::save($interface, $id, $kept, $owner)) {
                $result['too_large'][] = $login !== '' ? $login : ($name !== '' ? $name : __('All profiles', 'menumanager'));
                continue;
            }
            $result['imported']++;
            if ($owner === 0) {
                $result['stored'][] = $interface . ':' . $id;
            }
        }
        foreach (Cast::array($decoded['users'] ?? null) as $entry) {
            $entry   = Cast::array($entry);
            $login   = Cast::string($entry['user'] ?? '');
            $refusal = self::ownDataRefusal($entry, $viewer, $can_reset);
            if (is_string($refusal)) {
                $result[$refusal][] = $login;
                continue;
            }
            // (the settings of the extra menu stay as they are while the Pro functions are frozen)
            Preferences::save($refusal, Preferences::keepFrozen($refusal, Cast::array($entry['settings'] ?? null)));
            foreach (Cast::array($entry['favorites'] ?? null) as $interface => $favorites) {
                Favorites::store($refusal, Cast::string($interface), Favorites::sanitizeEntries($favorites));
            }
        }
        self::importSettings($decoded['settings'] ?? null);
        // Logins of the limits that do not exist here: kept (the user may be created later), named
        $result['unknown_logins'] = self::missingLogins(array_values(array_unique($logins)));

        return $result;
    }

    /**
     * Takes over the settings of the plugin of an export file ("settings" of exportAllData(): number
     * of versions, usage statistics; anything else is ignored). Also used by Sync for a source
     * without layouts, whose settings must apply all the same.
     */
    public static function importSettings(mixed $settings): void
    {
        if (!is_array($settings)) {
            return;
        }
        if (isset($settings['max_versions'])) {
            LayoutRepository::setMaxVersions(Cast::int($settings['max_versions']));
        }
        // (the usage statistics are a Pro function: their switch stays while they are switched off)
        if (isset($settings['stats']) && Pro::usable()) {
            Stats::setEnabled((bool) $settings['stats']);
        }
    }

    /**
     * The user here an own menu or the personal data of a user of the file ($entry: "users_id",
     * "user", and "firstname", "realname", "email" where the file has them) belongs to – or why it
     * is not imported, as the key of the list in the result of importAllData(): "skipped" (no such
     * login here, or deleted), "not_allowed" (another user than the logged-in one $viewer, without
     * $can_reset), "other_person" (the login exists, but first name, last name and e-mail address
     * all differ, see samePerson()).
     *
     * @param array<mixed> $entry
     *
     * @return int|'skipped'|'not_allowed'|'other_person'
     */
    private static function ownDataRefusal(array $entry, int $viewer, bool $can_reset): int|string
    {
        $owner = self::findUser(Cast::int($entry['users_id'] ?? 0), Cast::string($entry['user'] ?? ''));
        if ($owner === 0) {
            return 'skipped';
        }
        if ($owner !== $viewer && !$can_reset) {
            return 'not_allowed';
        }

        return self::samePerson($owner, $entry) ? $owner : 'other_person';
    }

    /**
     * Names of a user for an export file: login ("user"), first name, last name and default e-mail
     * address (see samePerson()).
     *
     * @return array{user: string, firstname: string, realname: string, email: string}
     */
    private static function userIdentity(User $user): array
    {
        return [
            'user'      => Cast::string($user->fields['name'] ?? ''),
            'firstname' => Cast::string($user->fields['firstname'] ?? ''),
            'realname'  => Cast::string($user->fields['realname'] ?? ''),
            'email'     => Cast::string(UserEmail::getDefaultForUser(Cast::int($user->fields['id'] ?? 0))),
        ];
    }

    /**
     * Whether the user here is the person of the file with the same login: of first name, last name
     * and e-mail address, those the file and this installation both have (not empty) are compared
     * (ignoring case and spaces around them); at least one of them must be the same. Without any
     * pair to compare (files of older versions, users without names) it counts as the same person.
     *
     * @param array<mixed> $entry the user of the file
     */
    private static function samePerson(int $users_id, array $entry): bool
    {
        $user = new User();
        if (!$user->getFromDB($users_id)) {
            return false;
        }
        $here = self::userIdentity($user);
        $compared = false;
        foreach (['firstname', 'realname', 'email'] as $field) {
            $there = mb_strtolower(trim(Cast::string($entry[$field] ?? '')));
            $mine  = mb_strtolower(trim($here[$field]));
            if ($there === '' || $mine === '') {
                continue;
            }
            if ($there === $mine) {
                return true;
            }
            $compared = true;
        }

        return !$compared;
    }

    /**
     * Logins of the list that no user here has (deleted users count as missing), as given.
     *
     * @param list<string> $logins lowercase (see Layout::sanitizeLogins())
     *
     * @return list<string>
     */
    public static function missingLogins(array $logins): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($logins === []) {
            return [];
        }
        $found = [];
        foreach ($DB->request(['SELECT' => ['name'], 'FROM' => User::getTable(), 'WHERE' => ['name' => $logins, 'is_deleted' => 0]]) as $row) {
            $found[mb_strtolower(Cast::string(Cast::array($row)['name'] ?? ''))] = true;
        }

        return array_values(array_filter($logins, static fn(string $login): bool => !isset($found[$login])));
    }

    /**
     * The message after an import naming the logins of "only for / not for these users" that do not
     * exist here (see missingLogins()); nothing without them.
     *
     * @param list<string> $logins
     */
    private static function unknownLoginsMessage(array $logins): void
    {
        if ($logins === []) {
            return;
        }
        Session::addMessageAfterRedirect(self::withHelp(sprintf(
            __('These logins of the limits "Only for these users" and "Not for these users" do not exist here. They were kept, so they apply as soon as such users exist: %s', 'menumanager'),
            self::escapedList($logins),
        ), 'versions'), false, WARNING);
    }

    /**
     * Names of the menus for the hint about logos on background images (see Appearance::logosOnImages()).
     *
     * @param array<string, mixed> $settings
     *
     * @return list<string>
     */
    private static function logoClashes(array $settings): array
    {
        return array_map(static fn(string $menu): string => $menu === 'panel' ? __('Extra menu', 'menumanager') : __('GLPI menu', 'menumanager'), Appearance::logosOnImages(Appearance::sanitize($settings)));
    }

    /**
     * The user of a file here: the same id with the same login, else the one with this login (like
     * Transfer::resolve()); 0 = none, or only a deleted one.
     */
    private static function findUser(int $users_id, string $login): int
    {
        $user = new User();
        if ($login === '') {
            return 0;
        }
        // (a user moved to GLPI's trash counts as not there: an own menu would wait for nobody)
        if ($users_id > 0 && $user->getFromDB($users_id) && Cast::string($user->fields['name'] ?? '') === $login && !(bool) ($user->fields['is_deleted'] ?? false)) {
            return $users_id;
        }

        return $user->getFromDBbyName($login) && !(bool) ($user->fields['is_deleted'] ?? false) ? Cast::int($user->fields['id'] ?? 0) : 0;
    }

    /**
     * Saved states of the layout for the version choice: id => [label "date – profile – name – user", name; the date first, as narrow windows cut off the end;
     * who saved it ("user") and what it changed compared to the version before ("summary", see Changes; '' for versions saved before it was recorded)].
     *
     * @return array<int, array{label: string, name: string, user: string, summary: string}>
     */
    private static function getVersionChoices(string $interface, int $profiles_id, int $users_id = 0): array
    {
        // Whose version it is, first in the label: the profile, or "All profiles" (own menu: nothing)
        $owner = $users_id > 0 ? '' : ($profiles_id > 0 ? (self::getProfileNames()[$profiles_id] ?? '') : __('All profiles', 'menumanager'));
        $choices = [];
        foreach (LayoutRepository::getVersions($interface, $profiles_id, $users_id) as $id => $version) {
            $user  = $version['users_id'] > 0 ? User::getFriendlyNameById($version['users_id']) : '';
            $parts = array_filter([Html::convDateTime($version['date']), $owner, $version['name'], $user], static fn(?string $part): bool => (string) $part !== '');
            $choices[$id] = ['label' => implode(' – ', $parts), 'name' => $version['name'], 'user' => (string) $user, 'summary' => Changes::text($version['summary'])];
        }

        return $choices;
    }

    /**
     * Other stored layouts of the same interface, for "Take over the layout of": scope key => label.
     *
     * @return array<string, string>
     */
    private static function getCopySources(string $interface, string $scope_key): array
    {
        $sources = [];
        if ($scope_key !== $interface && LayoutRepository::find($interface, 0) !== null) {
            $sources[$interface] = self::getScopeLabel($interface);
        }
        foreach (LayoutRepository::getProfileLayouts() as $id => $profile_interface) {
            if ($profile_interface === $interface && 'profile-' . $id !== $scope_key) {
                $sources['profile-' . $id] = self::getScopeLabel('profile-' . $id);
            }
        }

        return $sources;
    }

    /**
     * Layouts a layout can be copied to: "all profiles" and every profile of the same interface,
     * except the layout itself. scope key => name.
     *
     * @return array<string, string>
     */
    private static function getCopyTargets(string $interface, string $scope_key): array
    {
        $targets = [];
        if ($scope_key !== $interface) {
            $targets[$interface] = self::getScopeLabel($interface);
        }
        foreach (NativeMenu::getProfiles($interface) as $id => $name) {
            if ('profile-' . $id !== $scope_key) {
                $targets['profile-' . $id] = self::getScopeLabel('profile-' . $id);
            }
        }

        return $targets;
    }

    /**
     * Choices of the scope select for getScopeLabel(), read once per request.
     *
     * @var list<array{label: string, options: array<string, string>}>|null
     */
    private static ?array $scope_labels = null;

    /**
     * Name of a scope as in the scope select, e.g. "Standard interface – all profiles" or the name
     * of the profile.
     */
    private static function getScopeLabel(string $scope_key): string
    {
        // The choices are read once per request: the lists "Take over from" and "Copy to" ask for
        // the label of every profile (otherwise three queries each)
        self::$scope_labels ??= self::getScopes();
        foreach (self::$scope_labels as $group) {
            if (isset($group['options'][$scope_key])) {
                return $group['options'][$scope_key];
            }
        }

        return $scope_key;
    }

    /**
     * Official documentation of how a website allows being embedded (HTTP header
     * Content-Security-Policy "frame-ancestors", MDN Web Docs by Mozilla), in the user's language
     * if MDN has a translation of it, else in English.
     */
    private static function getEmbedHelpUrl(): string
    {
        // Languages in which MDN has this page (checked 2026-10-23); others get the English one
        $mdn_languages = ['de' => 'de', 'fr' => 'fr', 'ja' => 'ja', 'zh' => 'zh-CN'];
        $language = substr(Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB'), 0, 2);

        return 'https://developer.mozilla.org/' . ($mdn_languages[$language] ?? 'en-US')
            . '/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/frame-ancestors';
    }

    /**
     * Address (without the path of GLPI) of the page showing the embedded website of the own link
     * $id, with its page options, or null if the link is not (or no longer) an embedded, visible
     * one. Only this page is a target of the redirect after saving – never an address from the
     * request.
     *
     * The link may be in a section, the user menu, the header or the footer.
     *
     * @param array{sectors: list<array{hidden: bool, entries: list<array<string, mixed>>}>, usermenu?: mixed, header?: mixed, footer?: mixed} $layout
     */
    private static function getEmbeddedPage(array $layout, string $id): ?string
    {
        // Lists of entries, each with whether the whole list is hidden: the sections, then the
        // user menu, the header and the footer
        $lists = array_map(static fn(array $sector): array => [$sector['hidden'], $sector['entries']], $layout['sectors']);
        $lists[] = [false, Cast::array($layout['usermenu'] ?? [])];
        foreach (['header', 'footer'] as $bar) {
            $data = Cast::array($layout[$bar] ?? []);
            $lists[] = [Cast::bool($data['hidden'] ?? false), Cast::array($data['entries'] ?? [])];
        }
        foreach ($lists as [$list_hidden, $entries]) {
            foreach ($entries as $entry) {
                if (!is_array($entry) || ($entry['id'] ?? '') !== $id) {
                    continue;
                }
                if ($list_hidden || ($entry['hidden'] ?? false) || ($entry['target'] ?? '') !== 'embed') {
                    return null;
                }

                return MenuRenderer::withViewOptions(MenuRenderer::VIEW_PATH . $id, [
                    'collapse' => (bool) ($entry['collapse'] ?? false),
                    'noheader' => (bool) ($entry['noheader'] ?? false),
                    'hidemenus' => (bool) ($entry['hidemenus'] ?? false),
                    'nofooter' => (bool) ($entry['nofooter'] ?? false),
                ]);
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: int}|null scope key, interface, profile id
     *         (0 = all), owner (0 = not personal)
     */
    public static function parseScope(string $scope): ?array
    {
        if (in_array($scope, LayoutRepository::INTERFACES, true)) {
            return [$scope, $scope, 0, 0];
        }
        // Own menu of the logged-in user, in the interface of the current profile
        if ($scope === 'personal') {
            $interface = Session::getCurrentInterface();
            $users_id  = Cast::int(Session::getLoginUserID());

            return is_string($interface) && in_array($interface, LayoutRepository::INTERFACES, true) && $users_id > 0
                ? [$scope, $interface, 0, $users_id]
                : null;
        }
        // "profile-" followed by the id of the profile, e.g. "profile-4"
        if (preg_match('/^profile-(\d+)$/D', $scope, $matches) === 1 && isset($matches[1])) {
            foreach (LayoutRepository::INTERFACES as $interface) {
                if (isset(NativeMenu::getProfiles($interface)[(int) $matches[1]])) {
                    return [$scope, $interface, (int) $matches[1], 0];
                }
            }
        }

        return null;
    }

    /**
     * Choices of the scope select: groups of [scope key => label]. The layouts of the profiles
     * with the right READ, the own menu with the right PERSONAL; the one that applies to the user
     * ($applied, see getAppliedScope()) is marked.
     *
     * @return list<array{label: string, options: array<string, string>}>
     */
    private static function getScopes(bool $can_read = true, bool $can_personal = false, string $applied = ''): array
    {
        $scopes = self::listScopes($can_read, $can_personal);
        // The one that applies to the user: marked, so it is clear which changes show in the own menu
        foreach ($scopes as $g => $group) {
            if (isset($group['options'][$applied])) {
                $scopes[$g]['options'][$applied] = sprintf(__('%s – applies to you', 'menumanager'), $group['options'][$applied]);
            }
        }

        return $scopes;
    }

    /**
     * Key of the layout that applies to the logged-in user now: "personal" (own menu, with the right
     * "Own menu"), else "profile-<id>" (own layout of the current profile, if the user may see the
     * layouts of the profiles), else the interface ("central" / "helpdesk"; also when only GLPI's
     * menu applies yet). Users who may only arrange an own menu get "personal".
     */
    private static function getAppliedScope(bool $can_read, bool $can_personal): string
    {
        $interface = Session::getCurrentInterface();
        $interface = is_string($interface) && in_array($interface, LayoutRepository::INTERFACES, true) ? $interface : 'central';
        if ($can_personal && LayoutRepository::find($interface, 0, Cast::int(Session::getLoginUserID())) !== null) {
            return 'personal';
        }
        if (!$can_read) {
            return 'personal';
        }
        $profiles_id = MenuHook::getProfileId();

        return $profiles_id > 0 && LayoutRepository::find($interface, $profiles_id) !== null ? 'profile-' . $profiles_id : $interface;
    }

    /**
     * Choices of the scope select without the mark of the applied one (see getScopes()).
     *
     * @return list<array{label: string, options: array<string, string>}>
     */
    private static function listScopes(bool $can_read, bool $can_personal): array
    {
        $personal = $can_personal ? [[
            'label'   => __('Personal', 'menumanager'),
            'options' => ['personal' => __('My own menu', 'menumanager'), 'favorites' => __('My favorites', 'menumanager')],
        ]] : [];
        if (!$can_read) {
            return $personal;
        }
        $own = LayoutRepository::getProfileLayouts();
        $groups = [
            [
                'label'   => __('All profiles', 'menumanager'),
                'options' => [
                    'central'  => __('Standard interface – all profiles', 'menumanager'),
                    'helpdesk' => __('Simplified interface – all profiles', 'menumanager'),
                ],
            ],
        ];
        $titles = [
            'central'  => __('Standard interface – single profile', 'menumanager'),
            'helpdesk' => __('Simplified interface – single profile', 'menumanager'),
        ];
        foreach (LayoutRepository::INTERFACES as $interface) {
            $options = [];
            foreach (NativeMenu::getProfiles($interface) as $id => $name) {
                $options['profile-' . $id] = ($own[$id] ?? null) === $interface
                    ? sprintf(__('%s (own layout)', 'menumanager'), $name)
                    : $name;
            }
            if ($options !== []) {
                $groups[] = ['label' => $titles[$interface], 'options' => $options];
            }
        }

        return array_merge($personal, $groups);
    }

    /**
     * Saved searches of GLPI a link can open: in the layouts of the profiles the public ones (a
     * private search can only be loaded by its owner), in the own menu also the private ones of
     * the user and only public ones of the user's entities. Sorted by type and name.
     *
     * @return list<array{url: string, name: string, type: string, private: bool}>
     */
    private static function getSavedSearches(bool $personal): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = SavedSearch::getTable();
        $where = [$table . '.type' => SavedSearch::SEARCH];
        if ($personal) {
            $where[] = ['OR' => [
                [$table . '.is_private' => 1, $table . '.users_id' => Cast::int(Session::getLoginUserID())],
                [$table . '.is_private' => 0] + getEntitiesRestrictCriteria($table, '', '', true),
            ]];
        } else {
            $where[$table . '.is_private'] = 0;
        }

        $searches = [];
        $rows = $DB->request([
            'SELECT' => ['id', 'name', 'itemtype', 'is_private'],
            'FROM'   => $table,
            'WHERE'  => $where,
            'LIMIT'  => 1000,
        ]);
        foreach ($rows as $row) {
            $row      = Cast::array($row);
            $itemtype = Cast::string($row['itemtype'] ?? '');
            $searches[] = [
                // GLPI's own link to a saved search: loads its criteria and opens the list
                'url'     => '/front/savedsearch.php?action=load&id=' . Cast::int($row['id'] ?? 0),
                'name'    => Cast::string($row['name'] ?? ''),
                'type'    => is_a($itemtype, CommonGLPI::class, true) ? $itemtype::getTypeName(Session::getPluralNumber()) : $itemtype,
                'private' => (bool) ($row['is_private'] ?? false),
            ];
        }
        usort($searches, static fn(array $a, array $b): int => [$a['type'], $a['name']] <=> [$b['type'], $b['name']]);

        return $searches;
    }

    /**
     * All profiles of this GLPI: id => name.
     *
     * @return array<int, string>
     */
    public static function getProfileNames(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $profiles = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Profile::getTable()]) as $row) {
            $row = Cast::array($row);
            $profiles[Cast::int($row['id'] ?? 0)] = Cast::string($row['name'] ?? '');
        }

        return $profiles;
    }

    /**
     * Name and type of the saved searches a layout refers to, for an export file: id => [name,
     * itemtype, "private" for private ones]. Public ones and the private ones of $owner (the owner
     * of an own menu, else the exporting user) – never the names of other users' private searches.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{name: string, itemtype: string, private?: bool}>
     */
    private static function describeSearches(array $ids, int $owner): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($ids === []) {
            return [];
        }
        $table = SavedSearch::getTable();
        $where = [$table . '.id' => $ids, ['OR' => [[$table . '.is_private' => 0], [$table . '.users_id' => $owner]]]];
        $searches = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'itemtype', 'is_private'], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => 'id']) as $row) {
            $row = Cast::array($row);
            $searches[Cast::int($row['id'] ?? 0)] = ['name' => Cast::string($row['name'] ?? ''), 'itemtype' => Cast::string($row['itemtype'] ?? '')]
                + ((bool) ($row['is_private'] ?? false) ? ['private' => true] : []);
        }

        return $searches;
    }

    /**
     * Saved searches an imported layout may use here: id => [name, itemtype, "mine"]. The public
     * ones, and for an own menu ($owner > 0, its user) also the owner's private ones; "mine" marks
     * those of the owner (private or public), the only ones that can stand for a private search of
     * the file (see Transfer::adapt()).
     *
     * @return array<int, array{name: string, itemtype: string, mine?: bool}>
     */
    private static function usableSearches(int $owner): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = SavedSearch::getTable();
        $where = [$table . '.type' => SavedSearch::SEARCH];
        $where[] = $owner > 0
            ? ['OR' => [[$table . '.is_private' => 0], [$table . '.is_private' => 1, $table . '.users_id' => $owner]]]
            : [$table . '.is_private' => 0];
        $searches = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'itemtype', 'users_id'], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => 'id']) as $row) {
            $row = Cast::array($row);
            $searches[Cast::int($row['id'] ?? 0)] = ['name' => Cast::string($row['name'] ?? ''), 'itemtype' => Cast::string($row['itemtype'] ?? '')]
                + ($owner > 0 && Cast::int($row['users_id'] ?? 0) === $owner ? ['mine' => true] : []);
        }

        return $searches;
    }

    /**
     * All profiles of this GLPI with their interface: id => [name, interface], by id. Part of what
     * decides whether a synchronisation imports again (see Sync::apply()).
     *
     * @return array<int, array{name: string, interface: string}>
     */
    public static function getProfileList(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $profiles = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'interface'], 'FROM' => Profile::getTable(), 'ORDER' => 'id']) as $row) {
            $row = Cast::array($row);
            $profiles[Cast::int($row['id'] ?? 0)] = ['name' => Cast::string($row['name'] ?? ''), 'interface' => Cast::string($row['interface'] ?? '')];
        }

        return $profiles;
    }

    /**
     * Switches the extra menu on in the settings of the logged-in user if the saved layout marks a
     * section for it that was not marked before (and it is off). Returns whether it was switched on.
     *
     * @param LayoutData|null $before
     * @param LayoutData      $after
     */
    private static function enablePanelForNewMarks(?array $before, array $after): bool
    {
        $users_id = Cast::int(Session::getLoginUserID());
        if ($users_id <= 0 || array_diff(self::panelSectors($after), self::panelSectors($before)) === []) {
            return false;
        }
        $settings = Preferences::get($users_id);
        if ($settings['panel'] === 'on') {
            return false;
        }
        Preferences::save($users_id, ['panel' => 'on'] + $settings);

        return true;
    }

    /**
     * Ids of the sections of a layout marked for the extra menu.
     *
     * @param LayoutData|null $layout
     *
     * @return list<string>
     */
    private static function panelSectors(?array $layout): array
    {
        $ids = [];
        foreach ($layout['sectors'] ?? [] as $sector) {
            if ($sector['panel'] ?? false) {
                $ids[] = $sector['id'];
            }
        }

        return $ids;
    }

    /**
     * The backup for the hint in the editor (date formatted for the user), or null if there is
     * none or the user may not restore it.
     *
     * @return array{date: string, reason: string, layouts: int, versions: int, users: int}|null
     */
    private static function getBackupInfo(): ?array
    {
        $info = SettingsController::canReset() ? Backup::info() : null;
        if ($info !== null) {
            $info['date'] = Cast::string(Html::convDateTime($info['date']));
        }

        return $info;
    }

    /**
     * Names of the objects of this GLPI with the ids or names given (kind => id => name, as in the
     * references of an export file; see Transfer::TARGET_KINDS and TargetCatalog::names()).
     *
     * $only_visible: only forms, articles and documents the user may open (own menus).
     *
     * @param array<string, array<int, string>> $wanted
     *
     * @return array<string, array<int, string>>
     */
    private static function getTargetNames(array $wanted, bool $only_visible = false): array
    {
        $names = [];
        foreach (Transfer::TARGET_KINDS as $kind) {
            $ids = array_keys($wanted[$kind] ?? []);
            $searched = array_values(array_filter($wanted[$kind] ?? [], static fn(string $name): bool => $name !== ''));
            $names[$kind] = TargetCatalog::names($kind, $ids, $searched);
            if ($only_visible && in_array($kind, LinkTargets::OBJECT_KINDS, true)) {
                $names[$kind] = array_filter($names[$kind], static fn(int $id): bool => TargetCatalog::canOpen(LinkTargets::url($kind, $id)), ARRAY_FILTER_USE_KEY);
            }
        }

        return $names;
    }

    /**
     * Languages enabled in GLPI: code => name.
     *
     * @return array<string, string>
     */
    private static function getLanguages(): array
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        $languages = [];
        // GLPI 12: language registry (reading $CFG_GLPI['languages'] is deprecated there).
        // The class is named as a string, as GLPI 11 does not have it.
        $registry = 'Glpi\\Locale\\LanguageRegistry';
        /** @var callable(): mixed $all */
        $all = [$registry, 'all'];
        if (class_exists($registry)) {
            foreach (Cast::array($all()) as $language) {
                if (is_object($language) && isset($language->code, $language->native_name)) {
                    $languages[Cast::string($language->code)] = Cast::string($language->native_name);
                }
            }
        } else {
            // GLPI 11: code => [native name, ...]
            foreach (is_array($CFG_GLPI['languages'] ?? null) ? $CFG_GLPI['languages'] : [] as $code => $info) {
                if (is_array($info) && is_string($info[0] ?? null)) {
                    $languages[(string) $code] = $info[0];
                }
            }
        }
        asort($languages);

        return $languages;
    }

    /**
     * Texts of the editor (public/js/editor.js).
     *
     * @return array<string, string>
     */
    private static function getEditorTexts(): array
    {
        return [
            'add_link'        => __('Add link', 'menumanager'),
            'add_separator'   => __('Add separator or heading', 'menumanager'),
            'all_categories'  => __('All categories', 'menumanager'),
            'badge_collapse'  => __('Menu collapsed', 'menumanager'),
            'badge_count'     => __('Number of results', 'menumanager'),
            'back_to_glpi'    => __('Remove from this section (back to its section of GLPI)', 'menumanager'),
            'settings_failed' => __('The settings could not be saved.', 'menumanager'),
            'reset_title'     => __('Reset everything', 'menumanager'),
            // The word to type in, in the user's language
            'reset_word'      => __('RESET', 'menumanager'),
            'reset_prompt'    => __('This deletes all layouts, own menus, favorites and settings of the Menu Manager for all users and cannot be undone. Type %s to confirm:', 'menumanager'),
            'reset_wrong'     => __('The word was not typed correctly: nothing was reset.', 'menumanager'),
            // Button of the question of "Reset everything" (not the one of other resets, see reset_ok)
            'reset_all_ok'    => __('Reset everything', 'menumanager'),
            'copy_no_target'  => __('Please choose at least one layout to copy to.', 'menumanager'),
            'import_all_found' => __('Replaced: %s.', 'menumanager'),
            'import_all_missing' => __('Left out, as these profiles do not exist here: %s.', 'menumanager'),
            'import_all_own' => __('Own menus of users: %d (those of users who do not exist here are left out).', 'menumanager'),
            'logo_on_image'  => __('The menu has a background image: the logo needs a transparent background.', 'menumanager'),
            'sync_status_ok' => __('Last run %1$s: %2$s', 'menumanager'),
            'sync_never' => __('Not run yet.', 'menumanager'),
            'sync_key_in_clipboard' => __('The key was copied.', 'menumanager'),
            'sync_saved' => __('The settings of the synchronisation were saved.', 'menumanager'),
            'sync_key_replace' => __('There is a key already. The new key replaces it as soon as the settings are saved; the other installations can then no longer fetch until the new key is entered there.', 'menumanager'),
            'sync_key_replace_ok' => __('Make a new key', 'menumanager'),
            'sync_key_copied' => __('A new key was made. Save it, and enter it in the other installations.', 'menumanager'),
            'import_all_leave_out' => __('Leave out', 'menumanager'),
            'import_all_id' => __('ID %d', 'menumanager'),
            'import_all_users' => __('Personal settings and favorites of users: %d.', 'menumanager'),
            'import_all_settings' => __('The settings of the plugin (number of versions, usage statistics) are taken over too.', 'menumanager'),
            'import_all_central' => __('All profiles (standard interface)', 'menumanager'),
            'import_all_helpdesk' => __('All profiles (simplified interface)', 'menumanager'),
            'import_all_none' => __('The file does not contain all layouts of the Menu Manager, nothing was imported.', 'menumanager'),
            'import_all_own_denied' => __('Own menus, favorites and personal settings of other users are left out: they need the right to change the configuration of GLPI too.', 'menumanager'),
            // Marker of sections and entries whose profiles were not found on import (see Transfer::adapt())
            'badge_lost_profiles' => __('Limited to profiles not found here: %s', 'menumanager'),
            'badge_lost_profiles_hint' => __('Hidden on import, as none of its profiles exists here. Choose its profiles again, or show it to all profiles.', 'menumanager'),
            'lost_profiles_show' => __('Shown again, it is visible to all profiles, as the profiles it was limited to do not exist here: %s. Show it anyway?', 'menumanager'),
            'copy_no_part'    => __('Please choose at least one part of the layout to copy.', 'menumanager'),
            'appearance_later' => __('The settings were saved. The menu changes when the page is loaded again (save the menu first).', 'menumanager'),
            'badge_embed'     => __('Embedded', 'menumanager'),
            'badge_nobar'     => __('Without the line above', 'menumanager'),
            'badge_qr'        => __('QR code', 'menumanager'),
            'badge_qr_hint'   => __('On desktop computers a button next to the link shows the QR code of the address.', 'menumanager'),
            'badge_new'       => __('New', 'menumanager'),
            'text_required'   => __('Please enter the text shown in the dialog.', 'menumanager'),
            // Images in the formatted text (editor.js richText, see HtmlText)
            'rte_image'        => __('Insert image', 'menumanager'),
            'rte_image_alt'    => __('Alternative text (describes the image for people who cannot see it; leave it empty for an image that only decorates):', 'menumanager'),
            'rte_image_type'   => __('Only PNG, JPEG, GIF and WebP files can be used as an image in a text.', 'menumanager'),
            'rte_image_failed' => __('The image could not be stored.', 'menumanager'),
            'badge_text'      => __('Text', 'menumanager'),
            'badge_text_hint' => __('Shows a text in a dialog instead of opening an address.', 'menumanager'),
            'more_description' => __('description', 'menumanager'),
            'footer'          => __('Footer', 'menumanager'),
            // The header (see Header): texts of its own; the others are the ones of the footer
            'header'          => __('Header', 'menumanager'),
            'header_fix'      => __('Fix at the top of the window', 'menumanager'),
            'header_unfix'    => __('Do not fix (scrolls with the page)', 'menumanager'),
            'header_fixed_hint' => __('Always visible at the top of the window; GLPI\'s top bar stays below it.', 'menumanager'),
            'header_empty'    => __('Add own links here (+), the breadcrumbs, the search or the user menu of GLPI\'s top bar (buttons above), or drag menu entries from GLPI\'s menu or sections here in the Menu Manager into the header. Alternatively choose the option "Show in the header" in the settings of a section, tab "Display".', 'menumanager'),
            'header_entry_copied' => __('A link to "%s" was added to the header; the entry stays in its section.', 'menumanager'),
            'header_section_hint' => __('Opens downwards with the entries of the section, arranged in the section below.', 'menumanager'),
            'header_section_added' => __('Section "%s" added to the header.', 'menumanager'),
            'header_section_present' => __('This section is in the header already.', 'menumanager'),
            'header_widget_breadcrumbs' => __('Breadcrumbs', 'menumanager'),
            'header_widget_search' => __('Search', 'menumanager'),
            'header_widget_usermenu' => __('User menu', 'menumanager'),
            'header_widget_add' => __('Add to the header: %s', 'menumanager'),
            'header_widget_added' => __('"%s" moved from GLPI\'s top bar into the header.', 'menumanager'),
            'header_widget_badge' => __('From GLPI\'s top bar', 'menumanager'),
            'header_widget_hint' => __('This part of GLPI\'s top bar is shown here instead (in wide windows).', 'menumanager'),
            'header_widget_remove' => __('Back to GLPI\'s top bar', 'menumanager'),
            'header_widget_removed' => __('"%s" is in GLPI\'s top bar again.', 'menumanager'),
            'header_hide_glpi' => __('Hide GLPI\'s top bar below', 'menumanager'),
            'header_show_glpi' => __('Show GLPI\'s top bar below again', 'menumanager'),
            'header_hide_needs_usermenu' => __('Add the user menu to the header first: without GLPI\'s top bar it is the only way to change the profile or the entity and to log out.', 'menumanager'),
            'header_full'     => __('Whole width', 'menumanager'),
            'header_full_on'  => __('Over the whole width of the page (GLPI\'s menu and the extra menu start below it)', 'menumanager'),
            'footer_full_on'  => __('Over the whole width of the page (GLPI\'s menu and the extra menu end above it)', 'menumanager'),
            'footer_full_hint' => __('The footer goes over the whole width of the page, for many links; GLPI\'s menu and the extra menu end above it.', 'menumanager'),
            'header_search_expand' => __('Search field: opens with a click on the magnifier', 'menumanager'),
            'header_search_open' => __('Search field: always open', 'menumanager'),
            'header_search_badge' => __('Opens with a click', 'menumanager'),
            // Option "Icon only" of own links, sections and the breadcrumbs in the header and footer
            'help_topic'       => __('Help: %s', 'menumanager'),
            'css_reset_all'         => __('Remove all own CSS', 'menumanager'),
            // In the views "GLPI default" / "Menu Manager": a declaration using a variable not usable in own CSS
            'css_variable_undefined' => __('not taken, variable not usable here – not defined, or an image with a relative address (%s)', 'menumanager'),
            'css_reset_all_confirm' => __('Remove the own CSS of all parts of this layout? It is gone once you save the settings ("Cancel" keeps it).', 'menumanager'),
            'css_reset_all_done'    => __('All own CSS removed. Save the settings to keep it so.', 'menumanager'),
            // The button next to the icon of the edit dialog: "Default icon", right after it "Undo"
            'default_icon_button'    => __('Default icon', 'menumanager'),
            'icon_undo_default'      => __('Undo', 'menumanager'),
            'icon_undo_default_hint' => __('Back to the icon chosen before: %s', 'menumanager'),
            'icon_only_on'     => __('Hide the name, show the icon only (the name as tooltip)', 'menumanager'),
            'icon_only_off'    => __('Show the name again', 'menumanager'),
            'icon_only_badge'  => __('Icon only', 'menumanager'),
            'icon_only_hint'   => __('Only the icon is shown; the name appears as tooltip and is read by screen readers.', 'menumanager'),
            'icon_only_done'   => __('Only the icon is shown now.', 'menumanager'),
            'icon_only_undone' => __('The name is shown again.', 'menumanager'),
            'header_search_hint' => __('Only the magnifier is shown, which leaves room for other things; a click on it opens the field.', 'menumanager'),
            'height_limited'  => __('The height can be from %1$s to %2$s pixels; the value was adjusted.', 'menumanager'),
            'header_full_off' => __('Between the menus', 'menumanager'),
            'header_full_hint' => __('The header goes over the whole width of the page, for many links; GLPI\'s menu and the extra menu start below it.', 'menumanager'),
            'edit_appearance' => __('Change the appearance', 'menumanager'),
            'header_glpi_hidden' => __('GLPI\'s top bar hidden', 'menumanager'),
            'header_glpi_hidden_hint' => __('GLPI\'s top bar with the breadcrumbs, the search and the user menu is not shown; the header takes its place.', 'menumanager'),
            'badge_in_header' => __('In the header', 'menumanager'),
            'badge_in_header_hint' => __('Shown in the header instead of the main menu.', 'menumanager'),
            'footer_align'    => __('Alignment of the links', 'menumanager'),
            'footer_align_left'   => __('Links on the left', 'menumanager'),
            'footer_align_center' => __('Links in the middle', 'menumanager'),
            'footer_align_right'  => __('Links on the right', 'menumanager'),
            'footer_align_spread' => __('Links spread over the whole width', 'menumanager'),
            'footer_fix'      => __('Fix at the bottom of the window', 'menumanager'),
            'footer_unfix'    => __('Do not fix (at the end of the page)', 'menumanager'),
            'footer_fixed'    => __('Fixed', 'menumanager'),
            'footer_fixed_hint' => __('Always visible at the bottom of the window; the page ends above it, so nothing is covered.', 'menumanager'),
            'footer_empty'    => __('Add own links here (+) or drag menu entries from GLPI\'s menu or sections here in the Menu Manager into the footer. Alternatively choose the option "Show in the footer" in the settings of a section, tab "Display".', 'menumanager'),
            'tab_previous'    => __('Move the tabs to the right (earlier tabs)', 'menumanager'),
            'tab_next'        => __('Move the tabs to the left (later tabs)', 'menumanager'),
            'footer_entry_copied' => __('A link to "%s" was added to the footer; the entry stays in its section.', 'menumanager'),
            'footer_section_missing' => __('Section not available', 'menumanager'),
            'footer_section_badge' => __('Section of the menu', 'menumanager'),
            'footer_section_hint' => __('Opens upwards with the entries of the section, arranged in the section above.', 'menumanager'),
            'footer_section_remove' => __('Back to the main menu', 'menumanager'),
            'footer_section_removed' => __('Section "%s" is in the main menu again.', 'menumanager'),
            'footer_section_added' => __('Section "%s" added to the footer.', 'menumanager'),
            'footer_section_present' => __('This section is in the footer already.', 'menumanager'),
            'plugin_deactivate' => __('Deactivate the plugin', 'menumanager'),
            'plugin_deactivate_confirm' => __('Deactivate the plugin "%s"? This applies at once, for all users: its pages, menus and functions are gone until it is activated again (Setup > Plugins).', 'menumanager'),
            'plugin_deactivate_unsaved' => __('The unsaved changes of the menu are lost.', 'menumanager'),
            'plugin_deactivate_ok' => __('Deactivate', 'menumanager'),
            'plugin_deactivate_failed' => __('The plugin could not be deactivated.', 'menumanager'),
            'badge_in_footer' => __('In the footer', 'menumanager'),
            'badge_in_usermenu' => __('In the user menu', 'menumanager'),
            'badge_in_usermenu_hint' => __('Shown at the end of the user menu instead of the main menu.', 'menumanager'),
            'badge_in_footer_hint' => __('Shown in the footer instead of the main menu.', 'menumanager'),
            'add'             => __('Add', 'menumanager'),
            'support_title'   => __('Support request', 'menumanager'),
            'support_intro'   => __('Describe the problem or question as exactly as you can: what you did, what you expected and what happened instead.', 'menumanager'),
            'support_problem' => __('Your problem or question', 'menumanager'),
            'support_name'    => __('Name', 'menumanager'),
            'support_email'   => __('E-mail address (for the answer)', 'menumanager'),
            'support_data'    => __('Data sent with the request (cannot be changed)', 'menumanager'),
            'support_consent' => __('I agree that the data above is sent with my request to Developer Labs to handle the support request.', 'menumanager'),
            'support_note'    => __('The request goes to developer-labs.com. Name and e-mail address are only used to answer it.', 'menumanager'),
            'support_send'    => __('Send request', 'menumanager'),
            'support_sending' => __('Sending the support request …', 'menumanager'),
            'support_sent'    => __("Your support request was sent.\nSupport ID: %s\nPlease quote it in all questions about this request.", 'menumanager'),
            'support_confirmation' => __('You will receive an automatic confirmation of receipt by e-mail.', 'menumanager'),
            'support_timeout' => __('The support server did not answer within 5 seconds. The request may not have arrived.', 'menumanager'),
            'support_failed'  => __('The support request could not be sent.', 'menumanager'),
            'support_retry'   => __('Do you want to send it again? What you entered is kept.', 'menumanager'),
            'support_retry_ok' => __('Try again', 'menumanager'),
            'close'           => __('Close', 'menumanager'),
            'badge_plugin'    => __('Plugin: %s', 'menumanager'),
            'badge_plugin_hint' => __('Added to the menu by the plugin "%s". Without the plugin (deactivated or uninstalled) it is not shown.', 'menumanager'),
            'filter_all'      => __('All entries', 'menumanager'),
            'filter_plugins'  => __('Entries of all plugins', 'menumanager'),
            // Filter by properties (editor.js, PROPERTIES): the button, the line above the list and
            // the names of the properties ("prop_" and the key of the property)
            'filter_props'    => __('Filter by properties', 'menumanager'),
            'filter_props_active' => __('Filter by properties (%d chosen)', 'menumanager'),
            'filter_with_list' => __('With: %s', 'menumanager'),
            'filter_without_list' => __('Without: %s', 'menumanager'),
            'filter_no_property' => __('No matching property', 'menumanager'),
            'filter_added'    => __('Property "%s" added to the filter', 'menumanager'),
            'prop_link'       => __('Own link', 'menumanager'),
            'prop_section'    => __('Own section', 'menumanager'),
            'prop_separator'  => __('Separator', 'menumanager'),
            'prop_heading'    => __('Heading', 'menumanager'),
            'prop_text'       => __('Text in a dialog', 'menumanager'),
            'prop_renamed'    => __('Renamed', 'menumanager'),
            'prop_moved'      => __('Moved from its section', 'menumanager'),
            'prop_other_page' => __('Opens another page', 'menumanager'),
            'prop_hidden'     => __('Hidden', 'menumanager'),
            'prop_embed'      => __('Embedded website', 'menumanager'),
            'prop_newtab'     => __('Opens in a new tab', 'menumanager'),
            'prop_qr'         => __('QR code', 'menumanager'),
            'prop_home'       => __('Start page', 'menumanager'),
            'prop_panel'      => __('In the extra menu', 'menumanager'),
            'prop_header'     => __('In the header', 'menumanager'),
            'prop_footer'     => __('In the footer', 'menumanager'),
            'prop_usermenu'   => __('In the user menu', 'menumanager'),
            'prop_fixed'      => __('Fixed (header or footer)', 'menumanager'),
            'prop_widget'     => __('From GLPI\'s top bar', 'menumanager'),
            'prop_icon_only'  => __('Icon only', 'menumanager'),
            'prop_description' => __('Description (tooltip)', 'menumanager'),
            'prop_shortcut'   => __('Keyboard shortcut', 'menumanager'),
            'prop_tag'        => __('Mark', 'menumanager'),
            'prop_color'      => __('Own text colour', 'menumanager'),
            'prop_count'      => __('Number of results', 'menumanager'),
            'prop_collapse'   => __('Menu collapsed', 'menumanager'),
            'prop_noheader'   => __('Without navigation', 'menumanager'),
            'prop_hidemenus'  => __('Menus hidden', 'menumanager'),
            'prop_nofooter'   => __('Footer hidden', 'menumanager'),
            'prop_profiles'   => __('Limited to profiles', 'menumanager'),
            'prop_groups'     => __('Limited to groups', 'menumanager'),
            'prop_entities'   => __('Limited to entities', 'menumanager'),
            'prop_right'      => __('Limited to a right', 'menumanager'),
            'prop_users'      => __('Limited to single users', 'menumanager'),
            'prop_period'     => __('Visible for a period', 'menumanager'),
            'prop_expired'    => __('Period over', 'menumanager'),
            'prop_required'   => __('Required in own menus', 'menumanager'),
            'prop_pro'        => __('Uses a Pro function', 'menumanager'),
            'prop_plugin'     => __('From a plugin', 'menumanager'),
            'prop_unavailable' => __('Not in GLPI\'s menu', 'menumanager'),
            'prop_plugin_inactive' => __('Plugin deactivated', 'menumanager'),
            'prop_isnew'      => __('New', 'menumanager'),
            'subpages'        => __('Sub-pages (%d): add as a link', 'menumanager'),
            'subpages_header' => __('Add as a link below', 'menumanager'),
            'subpage_present' => __('Already in the menu', 'menumanager'),
            'subpage_added'   => __('Link "%s" added below.', 'menumanager'),
            'badge_newtab'    => __('New tab', 'menumanager'),
            'badge_profiles'  => __('Only for: %s', 'menumanager'),
            'badge_groups'    => __('Groups: %s', 'menumanager'),
            'badge_entities'  => __('Entities: %s', 'menumanager'),
            // Period of an own entry: from – until, or only one end
            'badge_period'    => __('%1$s – %2$s', 'menumanager'),
            'badge_from'      => __('From %s', 'menumanager'),
            'badge_until'     => __('Until %s', 'menumanager'),
            'badge_expired'   => __('Expired', 'menumanager'),
            // More than one option of the page an entry opens: one badge, the options in its tooltip
            'badge_options'   => __('Options (%d)', 'menumanager'),
            'period_invalid'  => __('The end of the period is before its beginning.', 'menumanager'),
            // The options in use of the tabs "Display" and "Rights" of the dialog (tooltip of their count)
            'more_panel'      => __('extra menu', 'menumanager'),
            'more_profiles'   => __('profiles: %d', 'menumanager'),
            'more_groups'     => __('groups: %d', 'menumanager'),
            'more_entities'   => __('entities: %d', 'menumanager'),
            'more_period'     => __('period', 'menumanager'),
            'more_tag'        => __('mark', 'menumanager'),
            'shortcut_badge'  => __('Keyboard shortcut of the entry', 'menumanager'),
            'badge_home'      => __('Start page', 'menumanager'),
            'badge_home_hint' => __('Opened after the login instead of GLPI\'s home page', 'menumanager'),
            'more_users'      => __('users', 'menumanager'),
            'more_right'      => __('right', 'menumanager'),
            'right_none'      => __('– any right –', 'menumanager'),
            'remove_user'     => __('Remove %s', 'menumanager'),
            'badge_users'     => __('Users: %s', 'menumanager'),
            'badge_not_users' => __('Not for: %s', 'menumanager'),
            'badge_right'     => __('Right: %s', 'menumanager'),
            'badge_required'  => __('Required', 'menumanager'),
            'badge_required_hint' => __('Also in the own menus of the users it applies to', 'menumanager'),
            // Mark of an entry in the editor: tooltip with its last day
            'tag_until'       => __('Mark shown until %s', 'menumanager'),
            // Usage statistics: clicks next to an entry, since when
            'clicks'          => __('%d×', 'menumanager'),
            'stats_since'     => __('Clicks counted since %s', 'menumanager'),
            'stats_none'      => __('Nothing counted yet', 'menumanager'),
            'stats_reset_confirm' => __('Delete all counted clicks? Counting starts again.', 'menumanager'),
            'stats_reset_done'    => __('The counts were reset.', 'menumanager'),
            'badge_panel'     => __('Extra menu', 'menumanager'),
            'panel_enabled'   => __('The extra menu was switched on in your settings. It shows when the page is loaded again, e.g. after saving the menu.', 'menumanager'),
            'badge_noheader'  => __('Without navigation', 'menumanager'),
            'badge_hidemenus' => __('Menus hidden', 'menumanager'),
            'badge_nofooter'  => __('Footer hidden', 'menumanager'),
            'badge_other_page' => __('Other page', 'menumanager'),
            'add_translation' => __('Add translation', 'menumanager'),
            'cancel'          => __('Cancel', 'menumanager'),
            'choose_search'   => __('— choose a saved search —', 'menumanager'),
            'choose_target'   => __('— choose —', 'menumanager'),
            'kind_document'   => __('Document (download)', 'menumanager'),
            'kind_form'       => __('Form', 'menumanager'),
            'kind_kb'         => __('Article of the knowledge base', 'menumanager'),
            'kind_search'     => __('Saved search', 'menumanager'),
            'kind_ticket'     => __('New ticket', 'menumanager'),
            'target_document' => __('Document: %s', 'menumanager'),
            'target_form'     => __('Form: %s', 'menumanager'),
            'target_kb'       => __('Article: %s', 'menumanager'),
            'target_ticket'   => __('New ticket', 'menumanager'),
            'ticket_any_type' => __('Type: as GLPI proposes', 'menumanager'),
            'ticket_no_category' => __('Category: none (the user chooses)', 'menumanager'),
            'collapse_all'    => __('Collapse all sections', 'menumanager'),
            // Shorter names next to the icon of that button (the tooltip keeps the long one)
            'collapse_all_short' => __('Collapse all', 'menumanager'),
            'expand_all_short'   => __('Expand all', 'menumanager'),
            'collapse_section' => __('Collapse or expand the section', 'menumanager'),
            'confirm_delete'  => __('Delete this entry?', 'menumanager'),
            'confirm_ok'      => __('OK', 'menumanager'),
            'confirm_title'   => __('Please confirm', 'menumanager'),
            'paste_failed'    => __('The clipboard could not be read (the browser did not allow it). Please paste with Ctrl+V.', 'menumanager'),
            // (short hint without a full stop)
            'paste_refused'   => __('Pasting not allowed, please use Ctrl+V', 'menumanager'),
            'backup_discard'  => __('Delete the backup? It cannot be restored afterwards.', 'menumanager'),
            'backup_restore'  => __('Restore the backup? It replaces all layouts, own menus, favorites and settings stored now.', 'menumanager'),
            'backup_failed'   => __('The backup could not be restored: the server gave no usable answer (connection or login lost?). Reload the page and try again.', 'menumanager'),
            'restore'         => __('Restore', 'menumanager'),
            'discard_ok'      => __('Discard changes', 'menumanager'),
            'nothing_changed' => __('Nothing was changed, so nothing was saved.', 'menumanager'),
            // "Hide Pro hints" without a fitting licence (fallback: the switch carries the reason)
            'pro_hints_locked' => __('The Pro hints can only be hidden with a bought licence – during the trial they show what stops working after it.', 'menumanager'),
            'user_menu'       => __('User menu', 'menumanager'),
            // The layout has an own appearance: what applies when it is switched off, by the level it
            // would take it from (data.appearance_from, see editor.js showAppearanceSource())
            'appearance_own_none'      => __('This layout has an own appearance. Switched off, it looks like GLPI', 'menumanager'),
            'appearance_own_all'       => __('This layout has an own appearance. Switched off, the appearance of the layout for all profiles applies', 'menumanager'),
            'appearance_own_profile'   => __('This layout has an own appearance. Switched off, the appearance of the layout of your profile applies', 'menumanager'),
            'appearance_own_personal'  => __('This layout has an own appearance. Switched off, the appearance of your own menu applies', 'menumanager'),
            'appearance_from_none'     => __('Without an own appearance this layout looks like GLPI.', 'menumanager'),
            'appearance_from_all'      => __('Without an own appearance this layout takes the one of the layout for all profiles.', 'menumanager'),
            'appearance_from_profile'  => __('Without an own appearance this layout takes the one of the layout of your profile.', 'menumanager'),
            'appearance_from_personal' => __('Without an own appearance this layout takes the one of your own menu.', 'menumanager'),
            'appearance_logo_missing'  => __('Please choose a PNG file for the own logo.', 'menumanager'),
            'appearance_image_missing' => __('Please choose a PNG or JPEG file for the background image.', 'menumanager'),
            // "Fetch now" took over changes while the editor has unsaved ones (editor.js)
            'sync_reload_unsaved'      => __('The synchronisation took over changes of the source. Load the page again to see them? Your unsaved changes in the editor are lost then.', 'menumanager'),
            'sync_reload_ok'           => __('Load again', 'menumanager'),
            'sync_reload_later'        => __('Changes of the source were taken over: the editor and the menus show them once the page is loaded again', 'menumanager'),
            'panel_off_warning'        => __('These sections are marked for the extra menu: %s. Switched off, they are shown in GLPI\'s menu again (for you; the marks stay in the layout).', 'menumanager'),
            // The favorites and "Recently viewed" placed in the extra menu (settings below): named too
            'panel_off_personal'       => __('Also placed in the extra menu: %s. Switched off, they are shown in the user menu instead (another place can be chosen below).', 'menumanager'),
            'panel_off_favorites'      => __('Favorites (with "Frequently visited")', 'menumanager'),
            'panel_off_recent'         => __('Recently viewed', 'menumanager'),
            'help_more'                => __('More in the help', 'menumanager'),
            'appearance_with_layout'   => __('The appearance is part of the layout: the preview shows it at once, GLPI after the menu is saved.', 'menumanager'),
            // Own CSS (settings, tab "Expert")
            'css_not_here'   => __('This part is not on this page (e.g. no footer here), so no rules can be shown.', 'menumanager'),
            'css_no_rules'   => __('No rules of these stylesheets apply to this part here.', 'menumanager'),
            'css_own_empty'  => __('No own CSS for this part yet. Type declarations here, e.g. "border-radius: 8px;".', 'menumanager'),
            'css_dropped'    => __('Not taken (not allowed): %s', 'menumanager'),
            'css_too_long'   => __('Too long: only the first %d characters of declarations are taken.', 'menumanager'),
            'css_inline'     => __('inline', 'menumanager'),
            'recent_cleared'  => __('The list "Recently viewed" was cleared.', 'menumanager'),
            'recent_cleared_later' => __('The list "Recently viewed" was cleared. The menu shows it after saving.', 'menumanager'),
            'frequent_cleared' => __('"Frequently visited" was forgotten.', 'menumanager'),
            'frequent_cleared_later' => __('"Frequently visited" was forgotten. The menu shows it after saving.', 'menumanager'),
            'rename_version'  => __('Rename version', 'menumanager'),
            'confirm_delete_sector' => __('Delete this section? Own links in it are deleted, entries of GLPI go back to their section.', 'menumanager'),
            'reset_section'         => __('Reset to GLPI default', 'menumanager'),
            'menu_manager'          => __('Menu Manager', 'menumanager'),
            'reset_nothing'         => __('This section is as in GLPI already: nothing to reset.', 'menumanager'),
            'reset_default_nothing' => __('Name, icon and options are GLPI\'s already: nothing to reset.', 'menumanager'),
            'reset_default_done'    => __('Name, icon and options reset to GLPI\'s. "Apply" keeps it.', 'menumanager'),
            'reset_usermenu_confirm' => __('Reset the user menu to GLPI\'s default? Its entries are as in GLPI again (order, names, icons, shown, how "Help" opens); own links and separators in it are deleted, sections shown in it go back to the main menu. It applies when the menu is saved.', 'menumanager'),
            'reset_section_confirm' => __('Reset this section to GLPI\'s default? Its name, icon and entries are as in GLPI again (also those moved into other sections); entries of other sections go back to their section, own links and separators in it are deleted. It applies when the menu is saved.', 'menumanager'),
            'custom_link'     => __('Own link', 'menumanager'),
            'custom_sector'   => __('Own section', 'menumanager'),
            'default_icon'    => __('Default icon', 'menumanager'),
            'delete'          => __('Delete', 'menumanager'),
            // Buttons of questions that reset or remove (not "Delete")
            'reset_ok'        => __('Reset', 'menumanager'),
            // Usage statistics: of which profiles, last click, hiding unused entries
            'stats_of_profile'   => __('clicks of this profile', 'menumanager'),
            'stats_all_profiles' => __('clicks of all profiles', 'menumanager'),
            'stats_last'         => __('last click on %s', 'menumanager'),
            // Comparing a version with the layout in the editor
            'compare_title'     => __('Changes since the version %s', 'menumanager'),
            'compare_none'      => __('No difference: the layout in the editor is the same as this version.', 'menumanager'),
            'compare_added'     => __('New since then', 'menumanager'),
            'compare_removed'   => __('Not there any more (back with "Restore")', 'menumanager'),
            'compare_moved'     => __('Moved to another section', 'menumanager'),
            'compare_order'     => __('Order changed', 'menumanager'),
            'compare_renamed'   => __('Renamed', 'menumanager'),
            'compare_hidden'    => __('Hidden since then', 'menumanager'),
            'compare_shown'     => __('Shown again since then', 'menumanager'),
            'compare_changed'   => __('Other settings changed (icon, address, options, limits, …)', 'menumanager'),
            'compare_failed'    => __('The version could not be loaded.', 'menumanager'),
            'compare_section'   => __('Section "%s"', 'menumanager'),
            'compare_sections_order' => __('Order of the sections', 'menumanager'),
            'compare_in'        => __('%1$s (in "%2$s")', 'menumanager'),
            'compare_from_to'   => __('%1$s: "%2$s" → "%3$s"', 'menumanager'),
            // Choosing several entries
            'select_entry'        => __('Choose %s', 'menumanager'),
            'selected_count'      => __('%d chosen', 'menumanager'),
            'move_to_section'     => __('Move to section …', 'menumanager'),
            'bulk_delete_none'    => __('Only own links and separators can be deleted; entries of GLPI can be hidden.', 'menumanager'),
            'bulk_delete_confirm' => ['one' => _n('Delete %d own link or separator? Entries of GLPI among the chosen ones stay.', 'Delete %d own links and separators? Entries of GLPI among the chosen ones stay.', 1, 'menumanager'), 'other' => _n('Delete %d own link or separator? Entries of GLPI among the chosen ones stay.', 'Delete %d own links and separators? Entries of GLPI among the chosen ones stay.', 2, 'menumanager')],
            'bulk_done'           => ['one' => _n('Done for %d entry.', 'Done for %d entries.', 1, 'menumanager'), 'other' => _n('Done for %d entry.', 'Done for %d entries.', 2, 'menumanager')],
            // "Set properties…" of the multiple selection (editor.js bulkProperties())
            'bulk_props_intro'    => ['one' => _n('For the %d chosen entry. Only what you choose is changed, and only where it applies – as in the dialog of an entry', 'For the %d chosen entries. Only what you choose is changed, and only where it applies – as in the dialog of an entry', 1, 'menumanager'), 'other' => _n('For the %d chosen entry. Only what you choose is changed, and only where it applies – as in the dialog of an entry', 'For the %d chosen entries. Only what you choose is changed, and only where it applies – as in the dialog of an entry', 2, 'menumanager')],
            'bulk_props_nothing'  => __('Choose at least one property to change', 'menumanager'),
            'bulk_props_choose'   => __('Choose the profiles or groups to add or remove', 'menumanager'),
            'bulk_props_tag_required' => __('Enter the text of the mark', 'menumanager'),
            'bulk_props_changed'  => __('Changed entries: %d', 'menumanager'),
            'bulk_props_unchanged' => __('already so: %d', 'menumanager'),
            'bulk_props_skipped'  => __('skipped: %1$d (%2$s)', 'menumanager'),
            'bulk_skip_glpi'      => __('not possible for entries of GLPI', 'menumanager'),
            'bulk_skip_separator' => __('not possible for separators', 'menumanager'),
            'bulk_skip_other'     => __('not possible for these entries', 'menumanager'),
            // Undo / redo, for screen readers
            'undone'          => __('Change undone', 'menumanager'),
            'redone'          => __('Change redone', 'menumanager'),
            // Copy of an own link or separator
            'duplicate'       => __('Duplicate', 'menumanager'),
            'copy_of'         => __('%s (copy)', 'menumanager'),
            'duplicated'      => __('Copy added: %s', 'menumanager'),
            // Search: number of hits for screen readers
            'search_hits'     => ['one' => _n('%d hit', '%d hits', 1, 'menumanager'), 'other' => _n('%d hit', '%d hits', 2, 'menumanager')],
            'search_none'     => __('No section or entry matches the search.', 'menumanager'),
            // For screen readers after ↑ / ↓: "Tickets: position 3 of 8"
            'moved_position'  => __('%1$s: position %2$d of %3$d', 'menumanager'),
            // Moved into another section with Alt+Shift+arrow: "Tickets → Daily work: position 1 of 4"
            'moved_section'   => __('%1$s → %2$s: position %3$d of %4$d', 'menumanager'),
            // Note of the badge "PRO" at the Pro functions (see Pro): one per state, for one function
            // (its badge) and for all of them (the badge at the top of the editor, the button "Pro")
            'pro_title'       => __('Pro function', 'menumanager'),
            'pro_title_all'   => __('Pro functions', 'menumanager'),
            'pro_trial'       => ['one' => _n('You can try this Pro function for free for %1$d more day (until %2$s). After that it is only available with a paid unlocking.', 'You can try this Pro function for free for %1$d more days (until %2$s). After that it is only available with a paid unlocking.', 1, 'menumanager'), 'other' => _n('You can try this Pro function for free for %1$d more day (until %2$s). After that it is only available with a paid unlocking.', 'You can try this Pro function for free for %1$d more days (until %2$s). After that it is only available with a paid unlocking.', 2, 'menumanager')],
            'pro_trial_all'   => ['one' => _n('You can try the Pro functions for free for %1$d more day (until %2$s). After that they are only available with a paid unlocking.', 'You can try the Pro functions for free for %1$d more days (until %2$s). After that they are only available with a paid unlocking.', 1, 'menumanager'), 'other' => _n('You can try the Pro functions for free for %1$d more day (until %2$s). After that they are only available with a paid unlocking.', 'You can try the Pro functions for free for %1$d more days (until %2$s). After that they are only available with a paid unlocking.', 2, 'menumanager')],
            'pro_expired'     => __('The free trial ended on %s. With a paid unlocking you can keep using this function.', 'menumanager'),
            // More users than the licence is for (see Pro::OVER_GRACE_DAYS): switched off, or the days left
            'pro_exceeded'     => __('Switched off: this GLPI has more users than its licence is for. Extend the licence to use this function again.', 'menumanager'),
            'pro_exceeded_all' => __('The Pro functions are switched off: this GLPI has more users than its licence is for. Extend the licence to use them again.', 'menumanager'),
            'pro_over_grace'   => ['one' => _n('This GLPI has more users than its licence is for: without an extension the Pro functions are switched off in %d day.', 'This GLPI has more users than its licence is for: without an extension the Pro functions are switched off in %d days.', 1, 'menumanager'), 'other' => _n('This GLPI has more users than its licence is for: without an extension the Pro functions are switched off in %d day.', 'This GLPI has more users than its licence is for: without an extension the Pro functions are switched off in %d days.', 2, 'menumanager')],
            'pro_extend'       => __('Extend licence', 'menumanager'),
            'pro_expired_all' => __('The free trial ended on %s. With a paid unlocking you can keep using the Pro functions.', 'menumanager'),
            'pro_licensed'    => ['one' => _n('This Pro function is unlocked until %1$s (%2$d more day). Without a renewal it is no longer available after that.', 'This Pro function is unlocked until %1$s (%2$d more days). Without a renewal it is no longer available after that.', 1, 'menumanager'), 'other' => _n('This Pro function is unlocked until %1$s (%2$d more day). Without a renewal it is no longer available after that.', 'This Pro function is unlocked until %1$s (%2$d more days). Without a renewal it is no longer available after that.', 2, 'menumanager')],
            'pro_licensed_all' => ['one' => _n('The Pro functions are unlocked until %1$s (%2$d more day). Without a renewal they are no longer available after that.', 'The Pro functions are unlocked until %1$s (%2$d more days). Without a renewal they are no longer available after that.', 1, 'menumanager'), 'other' => _n('The Pro functions are unlocked until %1$s (%2$d more day). Without a renewal they are no longer available after that.', 'The Pro functions are unlocked until %1$s (%2$d more days). Without a renewal they are no longer available after that.', 2, 'menumanager')],
            // "Pro also has: synchronisation, usage statistics, … and more."
            'pro_more'        => __('Pro also has: %s and more.', 'menumanager'),
            'pro_more_all'    => __('Pro has for example: %s and more.', 'menumanager'),
            'pro_all'         => __('See all Pro functions', 'menumanager'),
            // Name of a badge for screen readers: "Pro function: Own CSS"
            'pro_feature'     => __('Pro function: %s', 'menumanager'),
            'pro_enter_code'  => __('Enter licence key', 'menumanager'),
            // Locked settings of Pro functions while they are switched off (short hints without a full stop)
            'pro_locked'      => __('Pro function – the trial has ended: shown as it is, but cannot be changed', 'menumanager'),
            'pro_locked_embed' => __('Embedded website (Pro function) – the trial has ended: it stays as it is and cannot be changed', 'menumanager'),
            'pro_locked_logo' => __('Own logo (Pro function) – the trial has ended: an own logo stays as it is, a new one cannot be chosen', 'menumanager'),
            'pro_locked_badge' => __('Locked', 'menumanager'),
            // The header as a whole is a Pro function: nothing dragged into or out of it, no section added
            'usermenu_entry_stays' => __('Entries of GLPI\'s user menu stay in the user menu; own links and separators can be dragged anywhere', 'menumanager'),
            'usermenu_no_section' => __('Sections and the parts of GLPI\'s top bar cannot go into the user menu – a section is shown there with "Show in the user menu" in its dialog', 'menumanager'),
            'usermenu_entry_copied' => __('A link to "%s" was added to the user menu; the entry stays in its section.', 'menumanager'),
            'pro_locked_header' => __('The header is a Pro function – the trial has ended: it stays as it is and cannot be changed', 'menumanager'),
            'pro_locked_note' => __('This is a Pro function: the trial has ended. Unlock the Pro functions to use it again.', 'menumanager'),
            'pro_code_missing' => __('Please enter the licence key.', 'menumanager'),
            'pro_name_missing' => __('Please enter the licensee.', 'menumanager'),
            'pro_remove_confirm' => __('Remove the licence key? The Pro functions are switched off then, unless the trial is still running.', 'menumanager'),
            'pro_remove_ok'   => __('Remove licence', 'menumanager'),
            // Support request without a paid unlocking of the Pro functions
            'support_pro_only' => __('Support is always paid: support requests need a paid unlocking of the Pro functions, also during the trial. Real bugs can be reported as an issue on GitHub (link below the button).', 'menumanager'),
            // Note of the PRO badge at the support request: support is not part of the trial
            'pro_support'     => __('Support is always paid: it needs a paid unlocking of the Pro functions, also during the trial', 'menumanager'),
            // Ratings of the help (stars below chapters and questions, see HelpRatings)
            'rate_yours'      => __('Your rating: %1$d of 5 (%2$s)', 'menumanager'),
            'rate_sent'       => __('Your rating: %1$d of 5 was sent to the developer (%2$s)', 'menumanager'),
            'rate_not_sent'   => __('Your rating: %1$d of 5 was not sent (%2$s)', 'menumanager'),
            'rate_title'      => __('Feedback: %s', 'menumanager'),
            'rate_ask'        => __('You gave %d of 5 stars. What was missing, unclear or wrong? Tick what applies or write a comment – it helps to improve the Menu Manager.', 'menumanager'),
            'rate_reasons'    => __('What was the problem? (several possible)', 'menumanager'),
            'rate_unclear'    => __('Hard to understand', 'menumanager'),
            'rate_too_long'   => __('Too long', 'menumanager'),
            'rate_too_short'  => __('Too short, details are missing', 'menumanager'),
            'rate_mistakes'   => __('Contains mistakes', 'menumanager'),
            'rate_outdated'   => __('Does not match the plugin (any more)', 'menumanager'),
            'rate_not_doable' => __('Cannot be carried out', 'menumanager'),
            'rate_not_working' => __('Does not work', 'menumanager'),
            'rate_need_one'   => __('Please tick at least one point or write a comment.', 'menumanager'),
            'rate_message'    => __('Your comment (optional)', 'menumanager'),
            'rate_chosen'     => __('Chosen:', 'menumanager'),
            'rate_help_part'  => __('Part of the help', 'menumanager'),
            'rate_name'       => __('Name (optional)', 'menumanager'),
            'rate_email'      => __('E-mail address (optional, for an answer)', 'menumanager'),
            'rate_note'       => __('Sent to developer-labs.com, the developer of the Menu Manager, with the versions of the plugin and of GLPI. Name and e-mail address only if you would like an answer.', 'menumanager'),
            'rate_send'       => __('Send', 'menumanager'),
            'rate_thanks'     => __('Thank you for your rating!', 'menumanager'),
            'rate_failed'     => __('The feedback could not be sent to developer-labs.com. Your rating was saved here.', 'menumanager'),
            'rate_save_failed' => __('The rating could not be saved.', 'menumanager'),
            // Tooltip of a background image in the settings
            'bgimg_stored'    => __('Stored at: %s', 'menumanager'),
            'bgimg_pick'      => __('Click to choose another image.', 'menumanager'),
            'remove_ok'       => __('Remove', 'menumanager'),
            'version_name'    => __('Name of this version (empty = no name; named versions are kept for good):', 'menumanager'),
            'direct_link'     => __('Single link without entries', 'menumanager'),
            'discard'         => __('The menu has unsaved changes. Discard them?', 'menumanager'),
            'drag'            => __('Drag to move', 'menumanager'),
            'edit'            => __('Edit', 'menumanager'),
            'edit_entry'      => __('Edit entry', 'menumanager'),
            'edit_sector'     => __('Edit section', 'menumanager'),
            'edit_separator'  => __('Edit separator', 'menumanager'),
            'expand_all'      => __('Expand all sections', 'menumanager'),
            'export_unsaved'  => __('The export contains the saved layout, not the unsaved changes. Export anyway?', 'menumanager'),
            'heading'         => __('Heading', 'menumanager'),
            'import_invalid'  => __('This file is not a layout exported by the Menu Manager.', 'menumanager'),
            'empty_sector'    => __('No entries – drag menu entries here or add own links with +', 'menumanager'),
            'hidden'          => __('Hidden', 'menumanager'),
            'hide'            => __('Hide', 'menumanager'),
            'label'           => __('Name (all languages)', 'menumanager'),
            'label_hint'      => __('Empty = name of GLPI.', 'menumanager'),
            'label_required'  => __('Please enter a name.', 'menumanager'),
            'language'        => __('Language', 'menumanager'),
            'move_down'       => __('Move down', 'menumanager'),
            'move_up'         => __('Move up', 'menumanager'),
            'new_link'        => __('New link', 'menumanager'),
            'new_sector'      => __('New section', 'menumanager'),
            // Where a new section is added
            'position_start'  => __('At the top of the menu', 'menumanager'),
            'position_after'  => __('After "%s"', 'menumanager'),
            'position_end'    => __('At the end of the menu', 'menumanager'),
            'new_separator'   => __('New separator', 'menumanager'),
            'no_icons'        => __('No icons found.', 'menumanager'),
            'not_available'   => __('Not in GLPI\'s menu', 'menumanager'),
            'plugin_inactive' => __('Deactivated', 'menumanager'),
            'plugin_inactive_hint' => __('The plugin "%s" is deactivated (Setup > Plugins): its entry is not in GLPI\'s menu until the plugin is activated again.', 'menumanager'),
            'not_available_hint' => __('GLPI does not show this entry in the menu for the chosen profile (a problem with rights or the database, or an incompatibility with another plugin).', 'menumanager'),
            'remove_missing'  => __('Remove from the layout (not in GLPI\'s menu)', 'menumanager'),
            'remove_missing_confirm' => __('Remove this entry from the layout? GLPI\'s menu does not have it for this profile. If GLPI offers it again (e.g. after an update or with the right), it is added again at the end of its section.', 'menumanager'),
            'original'        => __('GLPI: %s', 'menumanager'),
            'private_search'  => __('private', 'menumanager'),
            'preview_personal' => __('Your own menu as you see it with your current profile, including changes not saved yet.', 'menumanager'),
            'preview_profile' => __('The menu of this profile, including changes not saved yet.', 'menumanager'),
            'preview_shared'  => __('The menu as users of the chosen profile see it, including changes not saved yet. Entries the profile has no right to are left out. For your own profile with your favorites and recently viewed objects.', 'menumanager'),
            'preview_glpi'    => __('GLPI menu', 'menumanager'),
            'preview_empty'   => __('Empty – shown in the menu once it has entries', 'menumanager'),
            // Buttons of the menus in the preview (GLPI's own text for "Find menu")
            'find_menu'       => __('Find menu'),
            'collapse_menu'   => __('Collapse menu', 'menumanager'),
            'preview_panel'   => __('Extra menu', 'menumanager'),
            'ok'              => __('Apply', 'menumanager'),
            'renamed'         => __('Renamed', 'menumanager'),
            'saved_search'    => __('Saved search: %s', 'menumanager'),
            'section'         => __('Section', 'menumanager'),
            'separator'       => __('Separator', 'menumanager'),
            'separator_hint'  => __('Empty = a line; with a name = a small heading.', 'menumanager'),
            'separator_line'  => __('— line —', 'menumanager'),
            'show'            => __('Show', 'menumanager'),
            'translations'    => __('Names per language', 'menumanager'),
            'translations_hint' => __('Replace the name for single languages.', 'menumanager'),
            'unsaved'         => __('The menu has unsaved changes.', 'menumanager'),
            'url'             => __('Address', 'menumanager'),
            'url_hint'        => __('A page of this GLPI starting with "/" (e.g. /front/ticket.php), an address starting with https://, or an e-mail (mailto:) or phone (tel:) link.', 'menumanager'),
            'url_invalid'     => __('Please enter an address starting with "/", "http://", "https://", "mailto:" or "tel:".', 'menumanager'),
            'url_invalid_chars' => __('The address must not contain spaces, quotes, angle brackets or backslashes.', 'menumanager'),
            'url_invalid_mailto' => __('After "mailto:" an e-mail address must follow, e.g. mailto:it@example.com (optionally with ?subject=…). "/" and "#" are not allowed there – for a web address use https:// instead.', 'menumanager'),
            'url_invalid_tel' => __('After "tel:" only a phone number may follow: digits, a "+" at the start, spaces and ( ) . / -, e.g. tel:+41 44 123 45 67.', 'menumanager'),
            'url_invalid_web' => __('After "http://" or "https://" the name of the server must follow, e.g. https://example.com/page.', 'menumanager'),
            'url_internal'    => __('Please enter a page of this GLPI starting with "/", or leave the field empty.', 'menumanager'),
            // "Who sees it?" (see ToolsController::whynot())
            'whynot_visible'  => __('%1$s sees "%2$s" in the menu.', 'menumanager'),
            'whynot_hidden'   => __('%1$s does not see "%2$s" in the menu.', 'menumanager'),
            'whynot_failed'   => __('The check could not be made.', 'menumanager'),
            // "Clean up" (see Cleanup): the kinds, what each problem says, the actions
            'cleanup_unused'  => __('Never clicked', 'menumanager'),
            'cleanup_expired' => __('Period over', 'menumanager'),
            'cleanup_unknown_limit' => __('Limits to what does not exist', 'menumanager'),
            'cleanup_missing_target' => __('Targets that do not exist', 'menumanager'),
            'cleanup_bad_url' => __('Pages of GLPI that do not exist', 'menumanager'),
            'cleanup_duplicate' => __('The same page twice', 'menumanager'),
            'cleanup_empty_section' => __('Empty own sections', 'menumanager'),
            'cleanup_unused_text' => __('Nobody clicked it since the usage statistics were started.', 'menumanager'),
            // Unused entries in the dialog "Clean up": the day they were not clicked since (from the start
            // of the counting to today; editor.js finds them again for a later day)
            'cleanup_unused_title'      => __('Not clicked', 'menumanager'),
            'cleanup_unused_since'      => __('Not clicked since', 'menumanager'),
            'cleanup_unused_since_text' => __('Nobody clicked it since %s.', 'menumanager'),
            'cleanup_unused_none'       => __('Every entry was clicked since that day', 'menumanager'),
            'cleanup_expired_text' => __('Visible only until %s – nobody sees it any more.', 'menumanager'),
            'cleanup_unknown_groups' => __('Limited to groups that do not exist: %s.', 'menumanager'),
            'cleanup_unknown_entities' => __('Limited to entities that do not exist: %s.', 'menumanager'),
            'cleanup_unknown_profiles' => __('Limited to profiles that do not exist: %s.', 'menumanager'),
            'cleanup_unknown_users' => __('Only for users that do not exist: %s.', 'menumanager'),
            'cleanup_unknown_not_users' => __('Not for users that do not exist: %s.', 'menumanager'),
            'cleanup_unknown_all' => __('Without them the limit ends.', 'menumanager'),
            'cleanup_missing_target_text' => __('Its target does not exist any more (%s).', 'menumanager'),
            'cleanup_bad_url_text' => __('This page does not exist in this GLPI (%s).', 'menumanager'),
            'cleanup_duplicate_text' => __('%1$s is in the menu %2$d times.', 'menumanager'),
            'cleanup_empty_section_text' => __('It has no link, so it is not shown in the menu.', 'menumanager'),
            'cleanup_remove_period' => __('Remove the period', 'menumanager'),
            'cleanup_remove_values' => __('Remove them', 'menumanager'),
            'cleanup_remove_all_confirm' => __('Without these values the limit ends, and more users see the entry. Remove them anyway? "Hide" keeps it from everybody instead.', 'menumanager'),
            'cleanup_show'    => __('Show in the list', 'menumanager'),
            'cleanup_fix_all' => __('%s: all', 'menumanager'),
            'cleanup_none'    => __('No problems found.', 'menumanager'),
            'cleanup_checking' => __('Checking …', 'menumanager'),
            'cleanup_failed'  => __('The layout could not be checked.', 'menumanager'),
            'cleanup_done'    => __('Changed: %d. Not saved yet.', 'menumanager'),
            // Templates (see Templates)
            // (%2$s: the word "preview" as a link that opens the preview, template_preview)
            'template_loaded' => __('The template "%1$s" was loaded. It is not saved yet: check it with the %2$s and then click "Save".', 'menumanager'),
            'template_preview' => __('preview', 'menumanager'),
            'template_failed' => __('The template could not be loaded.', 'menumanager'),
            // What a version changed (see Changes)
            'version_saved_by' => __('Saved by %s', 'menumanager'),
            'version_changes' => __('Changes: %s', 'menumanager'),
        ];
    }
}
