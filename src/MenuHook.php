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

namespace GlpiPlugin\Menumanager;

use Change;
use CommonDBTM;
use Computer;
use Dropdown;
use Glpi\Plugin\Hooks;
use Html;
use KnowbaseItem;
use Plugin;
use Problem;
use Profile;
use Project;
use Session;
use Ticket;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Callbacks registered in setup.php.
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Entry from Layout
 * @phpstan-import-type Sector from Layout
 * @phpstan-import-type FooterData from Layout
 * @phpstan-import-type HeaderData from Layout
 */
final class MenuHook
{
    /** Key of the editor's entry in the "Setup" section. */
    public const OWN_KEY  = 'menumanager';
    public const OWN_PAGE = '/plugins/menumanager/config';
    public const OWN_ICON = 'ti ti-layout-sidebar-left-expand';

    /**
     * Hook "redefine_menus": GLPI passes its menu before rendering it (standard and simplified
     * interface); the layout of the user's profile is applied to it.
     */
    public static function redefineMenus(mixed $menu): mixed
    {
        if (!is_array($menu) || Session::getLoginUserID() === false) {
            return $menu;
        }
        $menu = self::addOwnEntry($menu);
        self::applyCollapseOption();
        // Sub-pages of the entries (with the changes of other plugins, e.g. Gantt's "Global
        // GANTT"), for the quick search of the next pages (see paletteSettings())
        $_SESSION[self::SUBPAGES_KEY] = PluginMenu::subPagesByPage($menu);

        $layout = self::getEffectiveLayout();
        // "Frequently visited" counts clicks on the entries of the menu (see Frequent): the menu is
        // built by the plugin then, also without a layout (GLPI's menu as it is, with the click keys)
        $frequent = Frequent::enabled(Cast::int(Session::getLoginUserID()));
        if ($layout === null && $frequent) {
            $layout = ['sectors' => []];
        }
        if ($layout === null) {
            // GLPI's menu has no entries marked for the usage statistics: no click is counted
            Stats::rememberKeys([]);

            return $menu;
        }

        $language = Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB');

        // Own links to forms, articles, documents or a new ticket the user may not open are left out
        $rendered = MenuRenderer::render(
            Layout::complete($layout, $menu),
            $menu,
            $language,
            self::getCurrentPage(),
            // While a layout of the editor is shown: limits checked for its profile (see setView())
            self::getLimitsProfileId(),
            true,
            TargetCatalog::canOpen(...),
            self::panelEnabled(),
            self::panelFolded(),
            Audience::current(),
            // Click keys for the usage statistics and for "Frequently visited"
            Stats::enabled() || $frequent,
        );
        // Only clicks on the entries of this menu are counted (see Stats::add(), Frequent::count())
        Stats::rememberKeys($rendered);

        // The pages the user opens most, below the favorites
        if ($frequent) {
            $rendered = Frequent::addToMenu($rendered, Cast::string(Session::getCurrentInterface()));
        }

        // The favorites and "Recently viewed" where the user wants them (extra menu, footer, user menu)
        return self::placePersonalSections($rendered);
    }

    /**
     * Class on the icon of the section of the favorites or of "Recently viewed" while it is shown in
     * the footer bar or the user menu (personal settings "favorites_place" and "recent_place"): like
     * MenuRenderer::USERMENU_CLASS it stays in GLPI's menu, hidden there (menumanager.css) – so its
     * links keep their keyboard shortcuts, tooltips and click counting –, and favorites.js copies its
     * links to the place chosen, finding it by the class "mm-quick-favorites" or "mm-quick-recent".
     */
    public const QUICK_CLASS = 'mm-quick-only';

    /**
     * GLPI's menu as MenuRenderer::render() made it, with the personal sections of the user (the
     * favorites with "Frequently visited", which is part of them, and "Recently viewed") marked for
     * the place chosen (see personalPlaces()): "panel" moves the section into the extra menu (as a
     * section marked for it, MenuRenderer::PANEL_CLASS), "footer" and "usermenu" hide it in GLPI's
     * menu for favorites.js (QUICK_CLASS); "glpi" leaves it at the top of GLPI's menu.
     *
     * @param array<mixed> $menu
     *
     * @return array<mixed>
     */
    public static function placePersonalSections(array $menu): array
    {
        $places = self::personalPlaces(Asset::rootDoc());
        foreach (['favorites' => Favorites::SECTOR_ID, 'recent' => Recent::SECTOR_ID] as $group => $id) {
            $key = 'mm-' . $id;
            if (!is_array($menu[$key] ?? null)) {
                continue;
            }
            $class = match ($places[$group]) {
                'panel'              => MenuRenderer::PANEL_CLASS . (self::panelFolded() ? ' ' . MenuRenderer::PANEL_FOLDED_CLASS : ''),
                'footer', 'usermenu' => self::QUICK_CLASS . ' mm-quick-' . $group,
                default              => '',
            };
            if ($class !== '') {
                $menu[$key]['icon'] = trim(Cast::string($menu[$key]['icon'] ?? '') . ' ' . $class);
            }
        }

        return $menu;
    }

    /**
     * Where the favorites and "Recently viewed" of the logged-in user are shown (personal settings
     * "favorites_place" and "recent_place", see Preferences): "glpi", "panel", "footer" or
     * "usermenu", for "Recently viewed" also "none". "Like the favorites" is resolved. A place the user
     * does not have falls back to the user menu: the extra menu needs it switched on and a section of
     * the layout marked for it (hasPanelSections()), the footer bar a footer with something to show
     * (hasFooter()).
     *
     * @return array{favorites: string, recent: string}
     */
    public static function personalPlaces(string $root_doc): array
    {
        $settings = Preferences::get(Cast::int(Session::getLoginUserID()));
        // (the footer only asked for when it is chosen: it is rendered for that)
        $exists   = static fn(string $place): bool => match ($place) {
            'panel'  => self::panelEnabled() && self::hasPanelSections(),
            'footer' => self::hasFooter($root_doc),
            default  => true,
        };
        $favorites = $exists($settings['favorites_place']) ? $settings['favorites_place'] : 'usermenu';
        $recent    = match ($settings['recent_place']) {
            'favorites' => $favorites,
            'none'      => 'none',
            default     => $exists($settings['recent_place']) ? $settings['recent_place'] : 'usermenu',
        };

        return ['favorites' => $favorites, 'recent' => $recent];
    }

    /**
     * Whether the layout that applies to the logged-in user has a section marked for the extra menu
     * (not hidden) – the extra menu exists for the user only then (if switched on, see panelEnabled()).
     */
    public static function hasPanelSections(): bool
    {
        foreach (self::appliedLayout()['sectors'] ?? [] as $sector) {
            if (($sector['panel'] ?? false) === true && !$sector['hidden']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Page options requested by the link of the current page ("?mm_view=collapse,noheader", see
     * MenuRenderer::VIEW_PARAM). Unknown values are ignored.
     *
     * @return list<string>
     */
    public static function getViewOptions(): array
    {
        $value = Cast::string($_GET[MenuRenderer::VIEW_PARAM] ?? '');

        return array_values(array_intersect(MenuRenderer::VIEW_OPTIONS, explode(',', $value)));
    }

    /** Session key of the sub-pages of the menu's entries (see redefineMenus(), paletteSettings()). */
    public const SUBPAGES_KEY = 'plugin_menumanager_subpages';

    /** Session key remembering the user's "fold_menu" preference while option "collapse" applies. */
    private const FOLD_BACKUP_KEY = 'plugin_menumanager_fold_menu';

    /** Whether applyCollapseOption() changed the preference (until restoreFoldMenu()). */
    private static bool $foldOverridden = false;

    /**
     * Session key of the "view": a layout opened in the editor that the menu shows instead of the
     * one that applies to the user (see setView()).
     */
    public const VIEW_KEY = 'plugin_menumanager_view';

    /**
     * The editor opened a layout that does not apply to the user (e.g. the one for all profiles
     * while the user has an own menu): from now on the menu shows it on every page – with the
     * user's favorites and a hint at the top (see viewHint()) –, so the user can try it out. Kept in
     * the session only: it ends with endView() ("Back to my menu", or the editor opening the layout
     * that applies) and with the next login, when GLPI starts a new session.
     *
     * @param string $scope       key of the layout as in the editor ("central", "profile-4", "personal")
     * @param int    $profiles_id profile of the layout (0 = for all profiles / own menu)
     * @param bool   $personal    the own menu (it applies only while the user has the right)
     * @param int    $limits      profile whose limits apply to own entries (the chosen profile)
     */
    public static function setView(string $interface, string $scope, int $profiles_id, bool $personal, int $limits): void
    {
        $_SESSION[self::VIEW_KEY] = [
            'interface' => $interface,
            'scope'     => $scope,
            'profiles'  => $profiles_id,
            'personal'  => $personal,
            'limits'    => $limits,
        ];
    }

    /** The menu shows the layout that applies again. */
    public static function endView(): void
    {
        unset($_SESSION[self::VIEW_KEY]);
    }

    /**
     * The view for the current interface, if set and still allowed (right "Own menu" for the own
     * menu, "Read" for the layouts of the profiles), else null. It ends by itself when its layout
     * is the one that applies to the user anyway – e.g. after switching to the profile whose
     * layout was opened, or after saving the own menu with the same content.
     *
     * @return array{interface: string, scope: string, profiles: int, personal: bool, limits: int}|null
     */
    public static function getView(): ?array
    {
        $view = $_SESSION[self::VIEW_KEY] ?? null;
        if (!is_array($view) || ($view['interface'] ?? null) !== Session::getCurrentInterface()) {
            return null;
        }
        $personal = ($view['personal'] ?? false) === true;
        if ($personal ? !Rights::canPersonal() : !Rights::canRead()) {
            return null;
        }
        // The same layout as the one that applies (stored layouts are cached per request)
        $interface = Cast::string($view['interface']);
        $users_id  = Rights::canPersonal() ? Cast::int(Session::getLoginUserID()) : 0;
        if (
            self::getViewLayout($interface, Cast::int($view['profiles'] ?? 0), $personal ? $users_id : 0)
            === LayoutRepository::findEffective($interface, self::getProfileId(), $users_id)
        ) {
            self::endView();

            return null;
        }

        return [
            'interface' => Cast::string($view['interface']),
            'scope'     => Cast::string($view['scope'] ?? ''),
            'profiles'  => Cast::int($view['profiles'] ?? 0),
            'personal'  => $personal,
            'limits'    => Cast::int($view['limits'] ?? 0),
        ];
    }

    /**
     * Profile whose limits apply to own entries: the chosen profile of the view, else the user's.
     */
    public static function getLimitsProfileId(): int
    {
        $view = self::getView();

        return $view !== null && $view['limits'] > 0 ? $view['limits'] : self::getProfileId();
    }

    /**
     * Which menu is active while a view is set, e.g. 'The menu of the profile "Observer" is active'
     * (without a full stop; the editor and the other pages add their own end, see viewHint()).
     */
    public static function viewSentence(bool $personal, int $profiles_id): string
    {
        if ($personal) {
            return __('Your own menu is active', 'menumanager');
        }
        if ($profiles_id > 0) {
            return sprintf(__('The menu of the profile "%s" is active', 'menumanager'), Cast::string(Dropdown::getDropdownName(Profile::getTable(), $profiles_id)));
        }

        return __('The menu for all profiles is active', 'menumanager');
    }

    /**
     * Hint at the top of the pages while a view is set (meta "menumanager-view" for menumanager.js;
     * the editor shows its own one): texts and addresses, or null without a view.
     *
     * @return array{text: string, back: string, edit_url: string, end_url: string}|null
     */
    public static function viewHint(string $root_doc): ?array
    {
        $view = self::getView();
        if ($view === null) {
            return null;
        }

        return [
            // "\u{1}" and "\u{2}" mark the link to the editor (menumanager.js makes it a link)
            'text'     => sprintf(__('%1$s (chosen in the %2$sMenu Manager%3$s).', 'menumanager'), self::viewSentence($view['personal'], $view['profiles']), "\u{1}", "\u{2}"),
            'back'     => __('Back to my menu', 'menumanager'),
            'edit_url' => $root_doc . self::OWN_PAGE . '?scope=' . rawurlencode($view['scope']),
            'end_url'  => $root_doc . '/plugins/menumanager/endview',
        ];
    }

    /**
     * Option "collapse": GLPI renders the main menu folded when the user preference "fold_menu"
     * is set (class "navbar-collapsed" on <body>, checked while the page header is rendered,
     * right after this hook). The preference is set for this request only, so the user's own
     * setting is not changed: it is restored at the end of the request, before PHP stores the
     * session. If the session was stored earlier (some scripts of GLPI close it), the backup kept
     * in the session is restored at the start of the next request (restoreFoldMenu()).
     */
    private static function applyCollapseOption(): void
    {
        if (self::$foldOverridden) {
            return;
        }
        if (!in_array('collapse', self::getViewOptions(), true)) {
            return;
        }
        self::$foldOverridden = true;

        $_SESSION[self::FOLD_BACKUP_KEY] = [
            'had'   => array_key_exists('glpifold_menu', $_SESSION),
            'value' => $_SESSION['glpifold_menu'] ?? null,
        ];
        $_SESSION['glpifold_menu'] = 1;
        register_shutdown_function([self::class, 'restoreFoldMenu']);
    }

    /**
     * Restores the user's "fold_menu" preference changed by applyCollapseOption(). Called at the
     * end of that request and, as a fallback, at the start of every request (setup.php).
     */
    public static function restoreFoldMenu(): void
    {
        self::$foldOverridden = false;
        $backup = $_SESSION[self::FOLD_BACKUP_KEY] ?? null;
        if (!is_array($backup)) {
            return;
        }
        if ($backup['had'] ?? false) {
            $_SESSION['glpifold_menu'] = $backup['value'] ?? null;
        } else {
            unset($_SESSION['glpifold_menu']);
        }
        unset($_SESSION[self::FOLD_BACKUP_KEY]);
    }

    /**
     * Id of the user's current profile (0 = none).
     */
    public static function getProfileId(): int
    {
        return Cast::int(Cast::array($_SESSION['glpiactiveprofile'] ?? null)['id'] ?? 0);
    }

    /**
     * Own entry of the layout for the current user: a link or separator with this id that is not
     * hidden and not limited to others (profiles, groups, entities, period), in a section that is
     * not hidden; or null. $hidden_too: also when it or its section (or the footer) is hidden – for
     * texts of own links reached from another text (hiding is no permission; the limits still apply).
     *
     * @return array{entry: Entry, sector: Sector}|null
     */
    public static function findOwnEntry(string $id, bool $hidden_too = false): ?array
    {
        $profiles_id = self::getLimitsProfileId();
        $audience    = Audience::current();
        // Also the own links of the user menu (a "section" that is never hidden) and of the footer
        // (unless it is hidden)
        $usermenu = self::getEffectiveUserMenu();
        $sectors  = self::getEffectiveLayout()['sectors'] ?? [];
        if ($usermenu !== null) {
            $sectors[] = ['id' => UserMenu::SECTOR_ID, 'custom' => true, 'hidden' => false, 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => $usermenu];
        }
        $footer = self::getEffectiveFooter();
        if ($footer !== null) {
            $sectors[] = ['id' => Footer::SECTOR_ID, 'custom' => true, 'hidden' => $footer['hidden'], 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => $footer['entries']];
        }
        // … and of the header
        $header = self::getEffectiveHeader();
        if ($header !== null) {
            $sectors[] = ['id' => Header::SECTOR_ID, 'custom' => true, 'hidden' => $header['hidden'], 'label' => '', 'labels' => [], 'icon' => '', 'title' => '', 'nicon' => '', 'entries' => $header['entries']];
        }
        foreach ($sectors as $sector) {
            if (($sector['hidden'] && !$hidden_too) || !Layout::isVisibleFor($sector, $profiles_id, $audience)) {
                continue;
            }
            foreach ($sector['entries'] as $entry) {
                if ($entry['custom'] && $entry['id'] === $id && (!$entry['hidden'] || $hidden_too) && Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                    return ['entry' => $entry, 'sector' => $sector];
                }
            }
        }

        return null;
    }

    /**
     * Layout for the user's current profile and interface (own menu, of the profile or for all
     * profiles), with the user's favorites and the recently viewed objects at its top, or null.
     *
     * @return LayoutData|null
     */
    public static function getEffectiveLayout(): ?array
    {
        $interface = Session::getCurrentInterface();
        if (!is_string($interface)) {
            return null;
        }
        // The personal menu applies only while the user may have one (right "Own menu"); while a
        // layout of the editor is shown, that one (see setView())
        $users_id = Rights::canPersonal() ? Cast::int(Session::getLoginUserID()) : 0;
        $view     = self::getView();
        if ($view !== null) {
            $layout = self::getViewLayout($interface, $view['profiles'], $view['personal'] ? $users_id : 0);
            // An own menu gets what the shared layout marks "required" (see Layout::withRequired())
            if ($layout !== null && $view['personal']) {
                $layout = Layout::withRequired($layout, LayoutRepository::findEffective($interface, self::getProfileId()));
            }
        } else {
            $layout = self::layoutFor($interface, self::getProfileId(), $users_id)['layout'];
        }

        // Favorites of the user (star next to the breadcrumbs) at the top of that menu
        if ($users_id > 0) {
            $layout = Favorites::withFavorites($layout, Favorites::load($users_id, $interface), __('Favorites', 'menumanager'));
        }

        // Objects the user opened last, below the favorites (any user; switched off in the settings,
        // or not shown anywhere: "recent_place" = "none")
        $users_id = Cast::int(Session::getLoginUserID());
        if (Preferences::get($users_id)['recent_place'] === 'none') {
            return $layout;
        }

        return Recent::withSection($layout, Recent::section($users_id, __('Recently viewed', 'menumanager')));
    }

    /**
     * The stored layout that applies to a user with this profile and where it comes from: the own
     * menu ("personal", $users_id > 0 – only passed while the user may have one, right "Own menu" –,
     * with what the shared layout marks "required", see Layout::withRequired()), else the layout of
     * the profile ("profile"), else the one for all profiles ("all"), else none ("glpi": GLPI's menu).
     * Without the favorites and the recently viewed objects (see getEffectiveLayout(), which asks
     * this for the logged-in user; "Who sees it?" asks it for another user, see Explain).
     *
     * @return array{layout: LayoutData|null, source: string}
     */
    public static function layoutFor(string $interface, int $profiles_id, int $users_id): array
    {
        $own = $users_id > 0 ? LayoutRepository::find($interface, 0, $users_id) : null;
        if ($own !== null) {
            return ['layout' => Layout::withRequired($own, LayoutRepository::findEffective($interface, $profiles_id)), 'source' => 'personal'];
        }
        $profile = $profiles_id > 0 ? LayoutRepository::find($interface, $profiles_id) : null;
        if ($profile !== null) {
            return ['layout' => $profile, 'source' => 'profile'];
        }
        $all = LayoutRepository::find($interface, 0);

        return ['layout' => $all, 'source' => $all !== null ? 'all' : 'glpi'];
    }

    /**
     * The favorites and "Recently viewed" in the footer bar or the user menu (personal settings
     * "favorites_place" and "recent_place", see personalPlaces(); favorites.js, meta
     * "menumanager-quick"): for each group "footer" (the favorites with "Frequently visited" at the
     * left end of the footer bar, "Recently viewed" at its right end) or "usermenu" (an expandable
     * entry in GLPI's user menu), or null when it is shown elsewhere (GLPI's menu, the extra menu)
     * or not at all. The links themselves are taken by favorites.js from their section in GLPI's menu,
     * hidden there (QUICK_CLASS, see placePersonalSections()). The favorites need the right
     * "Own menu", "Recently viewed" its setting "recent" on. Null for the whole when neither goes
     * there.
     *
     * @return array{favorites: string|null, recent: string|null}|null
     */
    public static function quickAccess(string $root_doc): ?array
    {
        $users_id = Cast::int(Session::getLoginUserID());
        if ($users_id <= 0 || !is_string(Session::getCurrentInterface())) {
            return null;
        }
        $places    = self::personalPlaces($root_doc);
        $quick     = static fn(string $place): ?string => in_array($place, ['footer', 'usermenu'], true) ? $place : null;
        $favorites = Rights::canPersonal() ? $quick($places['favorites']) : null;
        $recent    = Preferences::get($users_id)['recent'] === 'on' ? $quick($places['recent']) : null;

        return $favorites !== null || $recent !== null ? ['favorites' => $favorites, 'recent' => $recent] : null;
    }

    /** Whether the layout of the logged-in user shows a footer (not hidden, not empty). */
    public static function hasFooter(string $root_doc): bool
    {
        $footer = self::footerItems($root_doc);

        return $footer !== null && $footer['items'] !== [];
    }

    /**
     * Settings of the quick search (palette.js, Ctrl+K) and of the button "Create" in the header:
     * their texts, the actions the user may do (standard interface: create a ticket, problem, change,
     * computer, project, article), the sub-pages of the menu's entries (PluginMenu, e.g. "Setup" of
     * a plugin) and the address of a ticket by its number (only with the right to see tickets).
     *
     * @return array{texts: array<string, string>, actions: list<array{name: string, url: string, icon: string, section: string}>, subpages: array<string, list<array{name: string, url: string, icon: string}>>, ticket_url: string}
     */
    public static function paletteSettings(string $root_doc): array
    {
        $actions = [];
        if (Session::getCurrentInterface() === 'central') {
            $types = [
                Ticket::class        => 'ti ti-alert-circle',
                Problem::class       => 'ti ti-alert-triangle',
                Change::class        => 'ti ti-clipboard-check',
                Computer::class      => 'ti ti-device-laptop',
                Project::class       => 'ti ti-layout-kanban',
                KnowbaseItem::class  => 'ti ti-lifebuoy',
            ];
            foreach ($types as $itemtype => $icon) {
                if ($itemtype::canCreate()) {
                    $actions[] = [
                        'name'    => sprintf(__('New %s', 'menumanager'), $itemtype::getTypeName(1)),
                        'url'     => $root_doc . $itemtype::getFormURL(false),
                        'icon'    => $icon,
                        'section' => __('Action', 'menumanager'),
                    ];
                }
            }
        }

        return [
            'texts' => [
                'title'       => __('Quick search', 'menumanager'),
                'placeholder' => __('Menu entry, action or ticket number (#1234)', 'menumanager'),
                'hint'        => __('↑ ↓ choose, Enter opens, Escape closes. Ctrl+K opens this search on every page.', 'menumanager'),
                'none'        => __('Nothing found.', 'menumanager'),
                'ticket'      => __('Ticket %d', 'menumanager'),
                'create'      => __('Create', 'menumanager'),
            ],
            'actions'    => $actions,
            // Sub-pages of the entries of the menu (page of the entry => sub-pages, with the path
            // of GLPI in front): found under the name of their entry
            'subpages'   => self::paletteSubPages($root_doc),
            'ticket_url' => Ticket::canView() ? $root_doc . Ticket::getFormURL(false) . '?id=' : '',
        ];
    }

    /**
     * Sub-pages of the menu's entries as noted by redefineMenus() on an earlier page, else from
     * GLPI's menu kept in the session (without the changes of other plugins); none on the first page
     * of a session. Address of the entry => sub-pages, addresses with $root_doc.
     *
     * Called while the plugins are initialized (header tags, setup.php): the menu must not be built
     * here – plugins loaded later would be asked for their menus too early and fail, and GLPI then
     * deactivates this plugin.
     *
     * @return array<string, list<array{name: string, url: string, icon: string}>>
     */
    private static function paletteSubPages(string $root_doc): array
    {
        $noted = $_SESSION[self::SUBPAGES_KEY] ?? (is_array($_SESSION['glpimenu'] ?? null) ? PluginMenu::subPagesByPage($_SESSION['glpimenu']) : []);
        $result = [];
        foreach (Cast::array($noted) as $page => $pages) {
            $list = [];
            foreach (Cast::array($pages) as $sub) {
                $sub = Cast::array($sub);
                $list[] = ['name' => Cast::string($sub['name'] ?? ''), 'url' => $root_doc . Cast::string($sub['url'] ?? ''), 'icon' => Cast::string($sub['icon'] ?? '')];
            }
            $result[$root_doc . $page] = $list;
        }

        return $result;
    }

    /**
     * Descriptions and marks of the entries of the menu that applies (meta "menumanager-extras",
     * see MenuRenderer::EXTRA_CLASS): class key => ['d' => description, 't' => mark, 'k' => keyboard
     * shortcut, 'q' => address for the QR code dialog (option "Show QR code", with the placeholders
     * of the user replaced, see QrCode::address()), 'u' => the real address of a link to another
     * website, an e-mail or a phone link (see MenuRenderer::directAddress())]. The mark only until its
     * last day. Null if no entry has one.
     *
     * @return array<string, array{d?: string, t?: string, k?: string, q?: string, u?: string}>|null
     */
    public static function extras(): ?array
    {
        $today  = date('Y-m-d');
        $extras = [];
        // Same limits as the menu (MenuRenderer::render()): nothing of hidden entries and of sections
        // and entries limited to other profiles, groups, entities or periods
        $profiles_id = self::getLimitsProfileId();
        $audience    = Audience::current();
        foreach (self::getEffectiveLayout()['sectors'] ?? [] as $sector) {
            if ($sector['hidden'] || !Layout::isVisibleFor($sector, $profiles_id, $audience)) {
                continue;
            }
            foreach ($sector['entries'] as $entry) {
                if ($entry['hidden'] || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                    continue;
                }
                $item = [];
                if (($entry['description'] ?? '') !== '') {
                    $item['d'] = $entry['description'];
                }
                // Dates "YYYY-MM-DD" compare correctly as strings
                if (($entry['tag'] ?? '') !== '' && (($entry['tag_until'] ?? '') === '' || $today <= ($entry['tag_until'] ?? ''))) {
                    $item['t'] = $entry['tag'];
                }
                if (($entry['shortcut'] ?? '') !== '') {
                    $item['k'] = $entry['shortcut'];
                }
                $qr = QrCode::address($entry);
                if ($qr !== '') {
                    $item['q'] = $qr;
                }
                // The real address of a link to another website, an e-mail or a phone link: GLPI's
                // menu has the redirect of the plugin (GLPI puts its path in front of every menu link),
                // menumanager.js puts this one in instead (the browser shows it on the link)
                $direct = MenuRenderer::directAddress($entry);
                if ($direct !== '') {
                    $item['u'] = $direct;
                }
                if ($item !== []) {
                    $extras[MenuRenderer::extraKey($entry['id'])] = $item;
                }
            }
        }

        return $extras !== [] ? $extras : null;
    }

    /**
     * Address of the QR codes and the texts of the QR code buttons and dialog (meta
     * "menumanager-qr", see menumanager.js), or null while no link of the page has "Show QR code" (nothing added to the
     * page then).
     *
     * @param array<string, array<string, string>> $extras what extras() gave ("q": a link of the main menu)
     * @param list<array<string, mixed>>           $items  the items of the footer, header and user menu ("qr")
     *
     * @return array{url: string, texts: array<string, string>}|null
     */
    public static function qrSettings(string $root_doc, array $extras, array $items): ?array
    {
        $used = array_filter($extras, static fn(array $extra): bool => isset($extra['q'])) !== []
            || array_filter($items, static fn(array $item): bool => isset($item['qr'])) !== [];
        if (!$used) {
            return null;
        }

        return [
            'url'   => $root_doc . '/plugins/menumanager/qr',
            'texts' => [
                'show'   => __('Show QR code', 'menumanager'),
                'alt'    => __('QR code of the address', 'menumanager'),
                'address' => __('Address', 'menumanager'),
                'hint'   => __('Scan the code with your phone', 'menumanager'),
                'copy'   => __('Copy', 'menumanager'),
                'copied' => __('Copied', 'menumanager'),
                'close'  => __('Close', 'menumanager'),
                'open'   => __('Open here', 'menumanager'),
            ],
        ];
    }

    /**
     * The layout that applies to the logged-in user (also while the editor shows another one, see
     * setView()), or null.
     *
     * @return LayoutData|null
     */
    private static function appliedLayout(): ?array
    {
        $interface = Session::getCurrentInterface();
        if (!is_string($interface)) {
            return null;
        }
        $users_id = Rights::canPersonal() ? Cast::int(Session::getLoginUserID()) : 0;
        $view     = self::getView();

        return $view !== null
            ? self::getViewLayout($interface, $view['profiles'], $view['personal'] ? $users_id : 0)
            : LayoutRepository::findEffective($interface, self::getProfileId(), $users_id);
    }

    /**
     * The appearance that applies to the logged-in user (see Appearance and
     * LayoutRepository::findAppearance()): of the own menu (right "Own menu"), the profile or all
     * profiles – while a layout of the editor is shown, the one of that layout and its levels –
     * or null (GLPI's).
     *
     * @return array<string, mixed>|null
     */
    public static function getEffectiveAppearance(): ?array
    {
        $interface = Session::getCurrentInterface();
        if (!is_string($interface)) {
            return null;
        }
        $users_id = Rights::canPersonal() ? Cast::int(Session::getLoginUserID()) : 0;
        $view     = self::getView();
        if ($view !== null) {
            return $view['personal']
                ? LayoutRepository::findAppearance($interface, self::getProfileId(), $users_id)['settings']
                : LayoutRepository::findAppearance($interface, $view['profiles'])['settings'];
        }

        return LayoutRepository::findAppearance($interface, self::getProfileId(), $users_id)['settings'];
    }

    /**
     * The footer of the layout that applies to the logged-in user (see Footer), or null.
     *
     * @return FooterData|null
     */
    public static function getEffectiveFooter(): ?array
    {
        return self::appliedLayout()['footer'] ?? null;
    }

    /**
     * The footer as menumanager.js builds it (meta "menumanager-footer", see setup.php), or null
     * without one.
     *
     * @return array{fixed: bool, align: string, items: list<array<string, mixed>>}|null
     */
    public static function footerItems(string $root_doc): ?array
    {
        $language = Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB');

        return Footer::render(self::getEffectiveFooter(), $language, self::getLimitsProfileId(), Audience::current(), TargetCatalog::canOpen(...), $root_doc);
    }

    /**
     * The header of the layout that applies to the logged-in user (see Header), or null.
     *
     * @return HeaderData|null
     */
    public static function getEffectiveHeader(): ?array
    {
        return self::appliedLayout()['header'] ?? null;
    }

    /**
     * The header as menumanager.js builds it (meta "menumanager-header", see setup.php), or null
     * without one.
     *
     * @return array{fixed: bool, align: string, items: list<array<string, mixed>>, hide_glpi: bool}|null
     */
    public static function headerItems(string $root_doc): ?array
    {
        $language = Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB');

        return Header::render(self::getEffectiveHeader(), $language, self::getLimitsProfileId(), Audience::current(), TargetCatalog::canOpen(...), $root_doc);
    }

    /** Cookie in which menumanager.js keeps the room of the header (rememberHeaderRoom()). */
    public const HEADER_COOKIE = 'menumanager_header';

    /**
     * The key of a page in that cookie: the path of the address after GLPI's root folder (e.g.
     * "/front/computer.php"), other characters than letters, digits, "/", ".", "_" and "-" as "_",
     * at most 60 characters – the same as headerPageKey() in menumanager.js.
     */
    public static function headerPageKey(string $request_uri, string $root_doc): string
    {
        // The path: the address up to its query ("?…")
        $path = explode('?', $request_uri, 2)[0];
        if ($root_doc !== '' && str_starts_with($path, $root_doc)) {
            $path = substr($path, strlen($root_doc));
        }

        // "[^A-Za-z0-9/._-]": every character that is not a letter, digit, "/", ".", "_" or "-"
        return substr(preg_replace('~[^A-Za-z0-9/._-]~', '_', $path), 0, 60);
    }

    /**
     * A stylesheet (as a "data:" address, so the browser need not load anything before the first
     * paint) that gives GLPI's top bar the height the header and the top bar took together the last
     * time, until menumanager.js has built the header (body class "mm-header-built"): the page then
     * does not move down or up when the header is put above the top bar or replaces it.
     * The heights come from the cookie (HEADER_COOKIE, entries "key:wide,narrow" separated by "|";
     * key = headerPageKey() of a page or "*" for the last page seen; px, wide = from 992 px on,
     * 0 = unknown): those of this page, else those of the last page. null without a usable value.
     * Only in GLPI's vertical layout, like the cookie. The contents of the top bar may be cut off
     * for that moment ("overflow: hidden") when the header is lower than GLPI's top bar was.
     * Should the header never be built (an error in the scripts), the height is given back after
     * 10 s (the animation "mm-header-room", whose only frame sets the height back to "auto"), so the
     * top bar can never stay cut off.
     */
    public static function headerReserve(mixed $cookie, string $page_key): ?string
    {
        if (!is_string($cookie) || strlen($cookie) > 2048) {
            return null;
        }
        $page = null;
        $last = null;
        foreach (explode('|', $cookie) as $entry) {
            // "key:123,45": a key without ":" and "|" (1 to 60 characters), then two whole numbers
            // of 1 to 3 digits separated by a comma, nothing else
            if (preg_match('/^([^:|]{1,60}):(\d{1,3}),(\d{1,3})$/D', $entry, $match) === 0 || !isset($match[1], $match[2], $match[3])) {
                continue;
            }
            if ($match[1] === '*') {
                $last = [(int) $match[2], (int) $match[3]];
            } elseif ($match[1] === $page_key) {
                $page = [(int) $match[2], (int) $match[3]];
            }
        }
        $rules = [];
        foreach (['(min-width: 992px)', '(max-width: 991.98px)'] as $index => $media) {
            // The value of this page, else the one of the last page
            $height = ($page[$index] ?? 0) > 0 ? $page[$index] : ($last[$index] ?? 0);
            if ($height > 0 && $height <= 400) {
                $rules[] = '@media ' . $media . ' { body.vertical-layout:not(.mm-header-built) > .page > header.navbar { box-sizing: border-box; height: ' . $height . 'px; min-height: 0; overflow: hidden; animation: mm-header-room 0s 10s forwards; } }';
            }
        }
        if ($rules === []) {
            return null;
        }
        $rules[] = '@keyframes mm-header-room { to { height: auto; overflow: visible; } }';

        return 'data:text/css,' . rawurlencode(implode("\n", $rules));
    }

    /**
     * The user menu of the layout that applies to the user (see UserMenu; also a layout shown by
     * the editor, see setView()), or null if it was not changed (GLPI's own one).
     *
     * @return list<Entry>|null
     */
    public static function getEffectiveUserMenu(): ?array
    {
        return self::appliedLayout()['usermenu'] ?? null;
    }

    /**
     * The user menu for menumanager.js (meta "menumanager-usermenu", see UserMenu::render()), or
     * null if GLPI's own one applies.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function userMenuItems(string $root_doc): ?array
    {
        $usermenu = self::getEffectiveUserMenu();
        if ($usermenu === null) {
            return null;
        }
        $language = Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB');

        return UserMenu::render($usermenu, $language, self::getLimitsProfileId(), Audience::current(), TargetCatalog::canOpen(...), $root_doc);
    }

    /**
     * The layout the editor shows for a scope, as stored (null = GLPI's menu): the stored one, else
     * the one it starts from – for the own menu ($users_id > 0) the layout of the user's profile,
     * for a profile the layout for all profiles.
     *
     * @return LayoutData|null
     */
    public static function getViewLayout(string $interface, int $profiles_id, int $users_id): ?array
    {
        if ($users_id > 0) {
            return LayoutRepository::find($interface, 0, $users_id) ?? LayoutRepository::findEffective($interface, self::getProfileId());
        }

        return LayoutRepository::find($interface, $profiles_id) ?? ($profiles_id > 0 ? LayoutRepository::find($interface, 0) : null);
    }

    /**
     * Adds the entry of the editor to the "Setup" section, for users who may change the GLPI
     * configuration. As a normal entry, it can be moved or renamed like the others.
     *
     * @param array<mixed> $menu
     *
     * @return array<mixed>
     */
    public static function addOwnEntry(array $menu): array
    {
        if (
            Session::getCurrentInterface() !== 'central'
            || !Rights::canRead()
            || !is_array($menu['config'] ?? null)
        ) {
            return $menu;
        }
        $content = Cast::array($menu['config']['content'] ?? null);
        $content[self::OWN_KEY] = [
            'title' => __('Menu Manager', 'menumanager'),
            'page'  => self::OWN_PAGE,
            'icon'  => self::OWN_ICON,
        ];
        $menu['config']['content'] = $content;

        return $menu;
    }

    /**
     * Section and entry of the current page, as passed to Html::header() or Html::helpHeader().
     *
     * The redefine_menus hook only receives the menu, so the arguments are read from the call
     * stack (GLPI calls the hook directly from these two methods). Returns null when the menu is
     * built somewhere else.
     *
     * @return array{sector: string, item: string}|null
     */
    public static function getCurrentPage(): ?array
    {
        foreach (debug_backtrace(0, 8) as $frame) {
            if (($frame['class'] ?? '') !== Html::class) {
                continue;
            }
            $args = $frame['args'] ?? [];
            if ($frame['function'] === 'header') {
                // Html::header($title, $url, $sector, $item, ...), which lowercases both.
                $sector = strtolower(self::stringArg($args, 2, 'none'));
                $item   = strtolower(self::stringArg($args, 3, 'none'));
            } elseif ($frame['function'] === 'helpHeader') {
                // Html::helpHeader($title, $sector, $item, ...)
                $sector = self::stringArg($args, 1, 'self-service');
                $item   = self::stringArg($args, 2, 'none');
            } else {
                continue;
            }
            // Like Html::header(): of "a/b", only the last part is the key of the entry.
            $parts = explode('/', $item);

            return ['sector' => $sector, 'item' => (string) end($parts)];
        }

        return null;
    }

    /**
     * @param array<mixed> $args
     */
    private static function stringArg(array $args, int $index, string $default): string
    {
        return is_string($args[$index] ?? null) ? $args[$index] : $default;
    }

    /** Session key marking that $_SESSION['glpimenu'] holds the menu of the layout (menu search). */
    private const SEARCH_MENU_KEY = 'plugin_menumanager_search_menu';

    /**
     * Hook "post_init" (all plugins are initialised; their menu entries are registered).
     */
    public static function onPostInit(mixed $unused = null): void
    {
        self::moveHookToEnd();
        self::prepareMenuSearch();
        self::homeAfterLogin();
    }

    /** Session key: the first page after the login was handled (see homeAfterLogin()). */
    public const HOME_DONE_KEY = 'menumanager_home_done';

    /**
     * Start page: the first time after the login that the user opens GLPI's home page (the
     * dashboard of the standard interface or the home of the simplified interface), the page of the
     * entry marked "Open after the login" in the menu that applies is opened instead. Only once per
     * login – "Home" shows GLPI's home page afterwards; a login that leads to another page (e.g. a
     * link from an e-mail) is not redirected.
     */
    public static function homeAfterLogin(): void
    {
        if (Session::getLoginUserID() === false || isset($_SESSION[self::HOME_DONE_KEY])) {
            return;
        }
        // Path of the request without the query string ("?...")
        $path = explode('?', Cast::string($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
        // AJAX requests and scripts are not the first page
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest' || str_contains($path, '/ajax/') || PHP_SAPI === 'cli') {
            return;
        }
        $_SESSION[self::HOME_DONE_KEY] = true;
        // GLPI's home pages: the dashboard ("/front/central.php"), the simplified interface
        // ("/Helpdesk" in GLPI 11 and 12, "/front/helpdesk.public.php" before)
        if (!str_ends_with($path, '/front/central.php') && !str_ends_with($path, '/front/helpdesk.public.php') && !str_ends_with($path, '/Helpdesk')) {
            return;
        }
        $page = self::homePage();
        if ($page === null) {
            return;
        }
        // The browser goes there at once through a tag in the <head> of GLPI's home page. Not with a
        // redirect of the server: this runs while GLPI starts the plugins, and GLPI's redirect (an
        // exception) is not caught there, nor inside the Twig template of the page header.
        /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;
        $tags = Cast::array($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager'] ?? null);
        $tags[] = ['tag' => 'meta', 'properties' => ['http-equiv' => 'refresh', 'content' => '0;url=' . Asset::rootDoc() . $page]];
        $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['menumanager'] = $tags;
    }

    /**
     * Page of the start page of the menu that applies (without GLPI's path), or null: an own link
     * through its address (other websites through the redirect), an entry of GLPI through its other
     * page or the page GLPI's menu has for it. Only if the user may see the entry.
     */
    public static function homePage(): ?string
    {
        $profiles_id = self::getProfileId();
        $audience    = Audience::current();
        foreach (self::getEffectiveLayout()['sectors'] ?? [] as $sector) {
            foreach ($sector['entries'] as $entry) {
                if (!($entry['home'] ?? false) || $entry['hidden'] || $sector['hidden'] || !Layout::isVisibleFor($sector, $profiles_id, $audience) || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                    continue;
                }
                if ($entry['custom']) {
                    return TargetCatalog::canOpen($entry['url'] ?? '') ? MenuRenderer::pageOf($entry) : null;
                }
                // Same rules as MenuRenderer::render(): an entry of GLPI only if it is in the user's own
                // menu of GLPI (else the user lacks the right for its page), its other page only if the
                // user may open it (see TargetCatalog::canOpen()), else GLPI's own page of the entry
                $item = Layout::pageEntries(Cast::array((NativeMenu::forProfile($profiles_id) ?? [])[$entry['sector'] ?? ''] ?? null))[$entry['key'] ?? ''] ?? null;
                if (!is_array($item)) {
                    return null;
                }
                $url  = $entry['url'] ?? '';
                $page = $url !== '' && TargetCatalog::canOpen($url) ? $url : Cast::string($item['page'] ?? '');

                return $page !== '' ? MenuRenderer::withViewOptions($page, $entry) : null;
            }
        }

        return null;
    }

    /**
     * GLPI's menu search ("Find menu", Ctrl+Alt+G) lists the entries of $_SESSION['glpimenu'],
     * GLPI's menu without the redefine_menus hook, so it would show original names, hidden entries,
     * old sections and no own links. For the request of the search list only (ajax/fuzzysearch.php),
     * the session holds the menu of the layout instead (without separators). It is removed at the
     * end of the request; GLPI builds its own one again on the next page. If the session was stored
     * earlier, restoreSessionMenu() removes it at the start of the next request.
     */
    public static function prepareMenuSearch(): void
    {
        // Path of the request without the query string ("?...")
        $path = explode('?', Cast::string($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
        if (!str_ends_with($path, '/ajax/fuzzysearch.php') || Session::getLoginUserID() === false) {
            return;
        }
        $native = self::addOwnEntry(NativeMenu::applyOtherPluginHooks(Html::generateMenuSession()));
        $layout = self::getEffectiveLayout();
        $language = Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB');

        $_SESSION['glpimenu'] = $layout === null
            ? $native
            : MenuRenderer::render(Layout::complete($layout, $native), $native, $language, null, self::getLimitsProfileId(), false, TargetCatalog::canOpen(...), false, false, Audience::current());
        $_SESSION[self::SEARCH_MENU_KEY] = true;
        register_shutdown_function([self::class, 'restoreSessionMenu']);
    }

    /**
     * Whether the logged-in user shows the sections marked "panel" in the side panel (own setting
     * of the editor, see Preferences).
     */
    public static function panelEnabled(): bool
    {
        $users_id = Cast::int(Session::getLoginUserID());

        return $users_id > 0 && Preferences::get($users_id)['panel'] === 'on';
    }

    /**
     * From which width of the window (px) the extra menu of the logged-in user is a column (setting
     * "panel_width"; 0 for the default of the stylesheets).
     */
    public static function panelWidth(): int
    {
        $users_id = Cast::int(Session::getLoginUserID());
        $width    = $users_id > 0 ? Cast::int(Preferences::get($users_id)['panel_width']) : Appearance::PANEL_WIDTH;

        return $width !== Appearance::PANEL_WIDTH ? $width : 0;
    }

    /**
     * Whether the logged-in user collapses and expands GLPI's menu and the extra menu together
     * (setting "fold_sync"). Also when one of them hides its button "Collapse menu" (appearance):
     * the other button then folds both.
     */
    public static function foldSync(): bool
    {
        $users_id = Cast::int(Session::getLoginUserID());

        return $users_id > 0 && Preferences::get($users_id)['fold_sync'] === 'yes';
    }

    /**
     * Whether the extra menu of the logged-in user is folded: with "fold_sync" as GLPI's menu (GLPI's
     * preference "fold_menu", kept in the session), otherwise its own setting "panel_fold".
     */
    public static function panelFolded(): bool
    {
        $users_id = Cast::int(Session::getLoginUserID());
        if ($users_id <= 0) {
            return false;
        }
        $settings = Preferences::get($users_id);
        if (self::foldSync()) {
            return (bool) ($_SESSION['glpifold_menu'] ?? false);
        }

        return $settings['panel_fold'] === 'yes';
    }

    /**
     * Removes the menu of the layout put into the session by prepareMenuSearch(). Called at the end
     * of that request and, as a fallback, at the start of every request (setup.php).
     */
    public static function restoreSessionMenu(): void
    {
        if (!isset($_SESSION[self::SEARCH_MENU_KEY])) {
            return;
        }
        unset($_SESSION['glpimenu'], $_SESSION[self::SEARCH_MENU_KEY]);
    }

    /**
     * Moves the redefine_menus callback of this plugin to the end, so the layout is applied after
     * the menu changes of other plugins.
     */
    public static function moveHookToEnd(mixed $unused = null): void
    {
        /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;

        if (!isset($PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['menumanager'])) {
            return;
        }
        $callback = $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['menumanager'];
        unset($PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['menumanager']);
        $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['menumanager'] = $callback;
    }

    /**
     * Active plugins whose redefine_menus hook still runs after this plugin's (key => name), so
     * they can change the menu after the layout is applied. moveHookToEnd() puts this plugin last
     * in "post_init"; GLPI calls the hooks of "post_init" one after the other, and a plugin that
     * registers its menu hook only in its own "post_init", after this plugin's, comes after it all
     * the same – GLPI offers no later moment before the menu is built. The editor names them.
     *
     * @return array<string, string>
     */
    public static function laterMenuPlugins(): array
    {
        /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;

        $keys = array_keys(Cast::array($PLUGIN_HOOKS[Hooks::REDEFINE_MENUS] ?? null));
        $own  = array_search('menumanager', $keys, true);
        if ($own === false) {
            return [];
        }
        $later = [];
        foreach (array_slice($keys, $own + 1) as $key) {
            $key = (string) $key;
            if (Plugin::isPluginActive($key)) {
                $name        = Cast::string(Plugin::getInfo($key, 'name'));
                $later[$key] = $name !== '' ? $name : $key;
            }
        }

        return $later;
    }

    /**
     * Hook "item_purge" for users: removes the personal menu and the editor settings of a deleted user.
     */
    public static function onUserPurge(CommonDBTM $user): void
    {
        LayoutRepository::deleteForUser($user->getID());
        Preferences::deleteForUser($user->getID());
        // Images of the own appearance no other layout uses (it went with the own menu)
        Appearance::collectGarbage();
    }

    /**
     * Hook "item_purge" for profiles: removes the layout of a deleted profile.
     */
    public static function onProfilePurge(CommonDBTM $profile): void
    {
        LayoutRepository::deleteForProfile($profile->getID());
    }
}
