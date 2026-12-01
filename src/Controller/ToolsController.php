<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-04
 */

namespace GlpiPlugin\Menumanager\Controller;

use CommonGLPI;
use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Cleanup;
use GlpiPlugin\Menumanager\Explain;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\LinkTargets;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\NativeMenu;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;
use GlpiPlugin\Menumanager\TargetCatalog;
use GlpiPlugin\Menumanager\Templates;
use GlpiPlugin\Menumanager\UserContext;
use Html;
use Plugin;
use SavedSearch;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;
use User;

use function Safe\json_decode;
use function Safe\preg_match;

/**
 * Helpers of the editor that look at a whole layout:
 *
 * - POST /whynot – "Who sees it?" (Pro function "whynot", see Explain): whether a user sees a section
 *   or entry and why not. With the right "Update" for any user (another one than oneself also needs
 *   GLPI's right to see the users); in the own menu ("Own menu" only) only for oneself.
 * - POST /cleanup – "Clean up" (Pro function "cleanup", see Cleanup): the problems of the layout sent
 *   by the editor (also with unsaved changes). Rights as for changing that layout.
 * - GET /template – a template as a layout of the main menu (free, see Templates), built against
 *   GLPI's menu of the layout. Rights as for changing that layout.
 *
 * The Pro functions are refused with 403 and the message of the Pro functions while they are
 * switched off (Pro::usable()).
 */
final class ToolsController extends AbstractController
{
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/whynot', name: 'whynot')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function whynot(Request $request): Response
    {
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $scope = ConfigController::parseScope(Cast::string($request->request->get('scope', '')));
        if ($scope === null || ($scope[0] === 'personal' ? !Rights::canPersonal() : !Rights::canUpdate())) {
            throw new AccessDeniedHttpException();
        }
        if (!Pro::usable()) {
            return self::proRefusal();
        }
        [, $interface, $profiles_id, $users_id] = $scope;
        $node = Layout::sanitizeKey($request->request->get('node', ''));
        $self = mb_strtolower(Cast::string($_SESSION['glpiname'] ?? ''));
        // In the own menu only oneself; elsewhere any user (oneself when no login is given)
        $login = $users_id > 0 ? $self : mb_strtolower(trim(Cast::string($request->request->get('login', ''))));
        if ($login === '') {
            $login = $self;
        }
        // Another user's profiles, groups and entities are only shown to who may see the users
        if ($login !== $self && !Session::haveRight(User::$rightname, READ)) {
            throw new AccessDeniedHttpException();
        }
        $user = UserContext::findUser($login);
        // Another user only if GLPI lets the caller see that user: User::can() checks the entities
        // (a user of entities the caller has no right on is answered like an unknown login, so
        // the answer tells nothing about users outside them)
        if ($user === null || ($login !== $self && !(new User())->can($user['id'], READ))) {
            return JsonAnswer::of(['error' => __('There is no active user with this login.', 'menumanager')], 404);
        }
        $profiles = UserContext::profilesOf($user['id']);
        if ($profiles === []) {
            return JsonAnswer::of(['error' => __('This user has no profile: GLPI shows no menu to this user.', 'menumanager')], 404);
        }
        $is_self = $user['id'] === Cast::int(Session::getLoginUserID());
        // The profile and entity asked for; else for oneself the current ones, else the user's
        // default ones (if he has them), else the first ones
        $by_id = array_column($profiles, null, 'id');
        $wanted_profile = $request->request->getInt('profiles_id');
        if (!isset($by_id[$wanted_profile])) {
            $wanted_profile = $is_self && isset($by_id[MenuHook::getProfileId()]) ? MenuHook::getProfileId()
                : (isset($by_id[$user['profiles_id']]) ? $user['profiles_id'] : $profiles[0]['id']);
        }
        $profile = $by_id[$wanted_profile];
        $entity_ids = array_column($profile['entities'], 'id');
        $wanted_entity = $request->request->has('entities_id') ? $request->request->getInt('entities_id') : -1;
        if (!in_array($wanted_entity, $entity_ids, true)) {
            $current = Cast::int($_SESSION['glpiactive_entity'] ?? -1);
            $wanted_entity = $is_self && $wanted_profile === MenuHook::getProfileId() && in_array($current, $entity_ids, true) ? $current
                : (in_array($user['entities_id'], $entity_ids, true) ? $user['entities_id'] : $entity_ids[0]);
        }

        $language = Cast::string($_SESSION['glpilanguage'] ?? null, 'en_GB');
        try {
            // Everything with the session of that user (rights, groups, entities, targets)
            [$source, $answer] = UserContext::run($user, $profile, $wanted_entity, static function () use ($profile, $user, $node, $language): array {
                $applied = MenuHook::layoutFor($profile['interface'], $profile['id'], Rights::canPersonal() ? $user['id'] : 0);
                $native  = NativeMenu::forProfile($profile['id']) ?? [];

                return [$applied['source'], Explain::check($applied['layout'], $native, $node, $profile['id'], Audience::current(), TargetCatalog::canOpen(...), $language, self::pageAllowed(...))];
            });
        } catch (Throwable $e) {
            trigger_error('Menu Manager: "Who sees it?" failed: ' . $e->getMessage(), E_USER_WARNING);

            return JsonAnswer::of(['error' => __('The check could not be made.', 'menumanager')], 500);
        }

        // The layout of the editor is the one that applies to the user
        $same = $profile['interface'] === $interface && match ($source) {
            'personal' => $users_id > 0 && $is_self,
            'profile'  => $users_id === 0 && $profiles_id === $profile['id'],
            'all'      => $users_id === 0 && $profiles_id === 0,
            default    => false,
        };

        return JsonAnswer::of([
            'user'     => $user['name'] !== '' && mb_strtolower($user['name']) !== $user['login'] ? $user['name'] . ' (' . $user['login'] . ')' : $user['login'],
            'login'    => $user['login'],
            'profiles' => array_map(static fn(array $one): array => [
                'id'       => $one['id'],
                'name'     => $one['name'],
                'entities' => array_map(static fn(array $entity): array => ['id' => $entity['id'], 'name' => $entity['name'] . ($entity['recursive'] ? ' (' . __('with sub-entities', 'menumanager') . ')' : '')], $one['entities']),
            ], $profiles),
            'profile'  => $profile['id'],
            'entity'   => $wanted_entity,
            'visible'  => $answer['visible'],
            'name'     => $answer['name'],
            'applies'  => self::appliesText($source, $profile['name'], $same),
            'reasons'  => array_map(static fn(array $reason): string => self::reasonText($reason, $answer, $profile['name'], $user['login'], $wanted_entity), $answer['reasons']),
            'notes'    => array_merge(
                $profile['interface'] !== $interface ? [$profile['interface'] === 'helpdesk'
                    ? __('With this profile the user works in the simplified interface; the layout in the editor is for the standard interface.', 'menumanager')
                    : __('With this profile the user works in the standard interface; the layout in the editor is for the simplified interface.', 'menumanager')] : [],
                $source === 'personal' ? [__('The user has an own menu: the shared layouts do not apply to this user, only what they mark "Required in own menus" is added.', 'menumanager')] : [],
                array_map(static fn(array $note): string => self::reasonText($note, $answer, $profile['name'], $user['login'], $wanted_entity), $answer['notes']),
            ),
        ]);
    }

    // No method constraint (see whynot())
    #[Route('/cleanup', name: 'cleanup')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function cleanup(Request $request): Response
    {
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $scope = ConfigController::parseScope(Cast::string($request->request->get('scope', '')));
        if ($scope === null || ($scope[0] === 'personal' ? !Rights::canPersonal() : !Rights::canUpdate())) {
            throw new AccessDeniedHttpException();
        }
        if (!Pro::usable()) {
            return self::proRefusal();
        }
        [, , $profiles_id, $users_id] = $scope;
        $personal = $users_id > 0;
        try {
            $content = Cast::string($request->request->get('layout', ''));
            // (larger than the editor ever sends: not read, see ConfigController::MAX_LAYOUT_REQUEST_BYTES)
            $decoded = strlen($content) > ConfigController::MAX_LAYOUT_REQUEST_BYTES ? null : json_decode($content, true);
        } catch (Throwable) {
            $decoded = null;
        }
        $raw    = is_array($decoded) ? $decoded : [];
        $clean  = Layout::sanitize($raw);
        $layout = self::withEditorFields($clean, $raw);

        // What only the database knows: which limits, logins, targets and pages exist
        $logins = [];
        $urls   = [];
        $bad    = [];
        array_walk_recursive($layout, static function (mixed $value, mixed $key) use (&$urls): void {
            if (($key === 'url') && is_string($value) && $value !== '') {
                $urls[$value] = true;
            }
        });
        foreach (self::nodes($layout) as $node) {
            foreach (['users', 'not_users'] as $kind) {
                foreach (Cast::array($node[$kind] ?? null) as $login) {
                    $logins[Cast::string($login)] = true;
                }
            }
            $url = Cast::string($node['url'] ?? '');
            if (($node['custom'] ?? false) === true && $url !== '' && Cleanup::isBadPage($url, GLPI_ROOT, static fn(string $plugin): bool => Plugin::isPluginActive($plugin), static fn(string $name): bool => self::pageType($name) !== null)) {
                $bad[] = $url;
            }
        }
        $problems = Cleanup::find($layout, [
            'today'           => date('Y-m-d'),
            // (an own menu has no limits to groups, entities and profiles)
            'groups'          => $personal ? null : array_keys(ConfigController::getGroupNames()),
            'entities'        => $personal ? null : array_keys(ConfigController::getEntityNames()),
            'profiles'        => $personal ? null : array_keys(ConfigController::getProfileNames()),
            'missing_logins'  => ConfigController::missingLogins(array_map('strval', array_keys($logins))),
            'missing_targets' => self::missingTargets(array_map('strval', array_keys($urls))),
            'bad_pages'       => array_values(array_unique($bad)),
            // Clicks counted for the layouts of the profiles only (not for own menus)
            'clicks'          => !$personal && Stats::enabled() ? Stats::forLayout($clean, $profiles_id > 0 ? $profiles_id : null) : null,
        ]);

        return JsonAnswer::of(['problems' => $problems]);
    }

    #[Route('/template', name: 'template', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function template(Request $request): Response
    {
        $scope = ConfigController::parseScope(Cast::string($request->query->get('scope', '')));
        if ($scope === null || ($scope[0] === 'personal' ? !Rights::canPersonal() : !Rights::canUpdate())) {
            throw new AccessDeniedHttpException();
        }
        [$scope_key, $interface, $profiles_id] = $scope;
        // GLPI's menu of the layout, as the editor completes it (see ConfigController::config())
        $native = match (true) {
            $scope_key === 'personal' => NativeMenu::forProfile(MenuHook::getProfileId()) ?? [],
            $profiles_id > 0          => NativeMenu::forProfile($profiles_id) ?? [],
            default                   => NativeMenu::forInterface($interface),
        };
        $layout = Templates::build(Cast::string($request->query->get('key', '')), $interface, $native);
        if ($layout === null) {
            return JsonAnswer::of(['error' => 'not found'], 404);
        }

        return JsonAnswer::of(['sectors' => $layout['sectors']]);
    }

    /** 403 with the message of the Pro functions (as ConfigController::version()). */
    private static function proRefusal(): Response
    {
        return JsonAnswer::of(['error' => __('This is a Pro function: the trial has ended. Unlock the Pro functions to use it again.', 'menumanager')], 403);
    }

    /**
     * The cleaned layout with what the editor knows of GLPI's menu and the cleaning drops: the page of
     * GLPI of each entry ("npage") and whether GLPI's menu has it ("available") – for the duplicates
     * and to leave out entries GLPI does not have.
     *
     * @param array<string, mixed> $layout
     * @param array<mixed>         $raw
     *
     * @return array<string, mixed>
     */
    private static function withEditorFields(array $layout, array $raw): array
    {
        $known = [];
        foreach (Cast::array($raw['sectors'] ?? null) as $sector) {
            foreach (Cast::array(Cast::array($sector)['entries'] ?? null) as $entry) {
                $entry = Cast::array($entry);
                if (is_string($entry['id'] ?? null)) {
                    $known[$entry['id']] = ['npage' => Layout::sanitizeUrl($entry['npage'] ?? ''), 'available' => ($entry['available'] ?? true) !== false];
                }
            }
        }
        $sectors = [];
        foreach (Cast::array($layout['sectors'] ?? null) as $sector) {
            $sector  = Cast::array($sector);
            $entries = [];
            foreach (Cast::array($sector['entries'] ?? null) as $entry) {
                $entry = Cast::array($entry);
                $entries[] = $entry + ($known[Cast::string($entry['id'] ?? '')] ?? []);
            }
            $sectors[] = ['entries' => $entries] + $sector;
        }

        return ['sectors' => $sectors] + $layout;
    }

    /**
     * All own and GLPI sections and entries of a layout (main menu, user menu, header, footer).
     *
     * @param array<string, mixed> $layout
     *
     * @return list<array<mixed>>
     */
    private static function nodes(array $layout): array
    {
        $nodes = [];
        foreach (Cast::array($layout['sectors'] ?? null) as $sector) {
            $nodes[] = Cast::array($sector);
            array_push($nodes, ...array_map(Cast::array(...), Cast::array(Cast::array($sector)['entries'] ?? null)));
        }
        array_push($nodes, ...array_map(Cast::array(...), Cast::array($layout['usermenu'] ?? null)));
        foreach (['header', 'footer'] as $bar) {
            array_push($nodes, ...array_map(Cast::array(...), Cast::array(Cast::array($layout[$bar] ?? null)['entries'] ?? null)));
        }

        return $nodes;
    }

    /**
     * The addresses of targets chosen in GLPI (see LinkTargets) whose object does not exist (any
     * more): a saved search, form, article or document, or the ITIL category of a new ticket.
     *
     * @param list<string> $urls
     *
     * @return list<string>
     */
    private static function missingTargets(array $urls): array
    {
        $missing = [];
        foreach ($urls as $url) {
            $target = LinkTargets::parse($url);
            if ($target === null) {
                continue;
            }
            $exists = match ($target['kind']) {
                'search' => (new SavedSearch())->getFromDB($target['id']),
                'ticket' => ($target['category'] ?? 0) === 0 || TargetCatalog::names('category', [$target['category'] ?? 0]) !== [],
                default  => TargetCatalog::names($target['kind'], [$target['id']]) !== [],
            };
            if (!$exists) {
                $missing[] = $url;
            }
        }

        return $missing;
    }

    /**
     * The type of GLPI a page "/front/<name>.php" shows, found as GLPI finds it for pages without a
     * file (its class, also in the namespace "Glpi\", see GLPI's LegacyItemtypeRouteListener), or null.
     *
     * @return class-string<CommonGLPI>|null
     */
    private static function pageType(string $name): ?string
    {
        foreach ([$name, 'Glpi\\' . $name] as $candidate) {
            try {
                $item = getItemForItemtype($candidate);
            } catch (Throwable) {
                $item = false;
            }
            if ($item instanceof CommonGLPI) {
                return $item::class;
            }
        }

        return null;
    }

    /**
     * Whether the user of the session may see the objects of a page of GLPI an own link opens, e.g.
     * "/front/computer.php" (the computers, see pageType()). Unknown pages: true (GLPI checks them).
     */
    private static function pageAllowed(string $url): bool
    {
        // ^\/front\/([a-z0-9_]+) = a page of GLPI, ([a-z0-9_]+) = its name; (?:\.form)? = its form;
        // \.php(?:[?#]|$) = the end of the file name
        if (preg_match('/^\/front\/([a-z0-9_]+)(?:\.form)?\.php(?:[?#]|$)/', $url, $match) !== 1) {
            return true;
        }
        $type = self::pageType(Cast::string($match[1] ?? ''));
        if ($type === null) {
            return true;
        }
        try {
            return (bool) $type::canView();
        } catch (Throwable) {
            return true;
        }
    }

    /** Which layout applies to the user, and whether it is the one shown in the editor. */
    private static function appliesText(string $source, string $profile, bool $same): string
    {
        $text = match ($source) {
            'personal' => __('The own menu of this user applies.', 'menumanager'),
            'profile'  => sprintf(__('The layout of the profile "%s" applies to this user.', 'menumanager'), $profile),
            'all'      => __('The layout for all profiles applies to this user.', 'menumanager'),
            default    => __('No layout is saved for this user: GLPI\'s menu applies.', 'menumanager'),
        };

        return $text . ' ' . ($same
            ? __('It is the layout shown in the editor (as saved).', 'menumanager')
            : __('It is not the layout shown in the editor.', 'menumanager'));
    }

    /**
     * The text of a reason or a note (see Explain).
     *
     * @param array{code: string, scope: string, value: mixed} $reason
     * @param array{name: string, section: string}             $answer
     * @param int                                              $entity the active entity of the user
     */
    private static function reasonText(array $reason, array $answer, string $profile, string $login, int $entity): string
    {
        $value = $reason['value'];
        $names = static fn(array $all, mixed $ids): string => implode(', ', array_map(static fn(mixed $id): string => '"' . Cast::string($all[Cast::int($id)] ?? '#' . Cast::int($id)) . '"', Cast::array($ids)));
        $text = match ($reason['code']) {
            'not_in_layout' => __('It is not in the layout that applies to this user.', 'menumanager'),
            'not_in_glpi'   => __('GLPI does not show it to this profile (a right of GLPI is missing, or its plugin is not active).', 'menumanager'),
            'hidden'        => __('It is hidden.', 'menumanager'),
            'profiles'      => sprintf(__('It is only for the profiles %1$s – the user has the profile "%2$s".', 'menumanager'), $names(ConfigController::getProfileNames(), $value), $profile),
            'groups'        => sprintf(__('It is only for the groups %s – the user is in none of them (in the active entity).', 'menumanager'), $names(ConfigController::getGroupNames(), $value)),
            'entities'      => sprintf(__('It is only for the entities %1$s (with their sub-entities) – the active entity of the user is "%2$s".', 'menumanager'), $names(ConfigController::getEntityNames(), $value), ConfigController::getEntityNames()[$entity] ?? '#' . $entity),
            'users'         => sprintf(__('It is only for the users %s.', 'menumanager'), implode(', ', array_map(Cast::string(...), Cast::array($value)))),
            'not_users'     => sprintf(__('It is not for the user %s ("Not for these users").', 'menumanager'), $login),
            'right'         => sprintf(__('It needs the right "%s" – the profile does not have it.', 'menumanager'), ConfigController::rightText(Cast::string($value))),
            'from'          => sprintf(__('It is visible only from %s.', 'menumanager'), Cast::string(Html::convDate(Cast::string($value)))),
            'until'         => sprintf(__('It was visible only until %s.', 'menumanager'), Cast::string(Html::convDate(Cast::string($value)))),
            'target'        => sprintf(__('The user may not open its target (%s): the menu leaves it out.', 'menumanager'), Cast::string($value)),
            'section_empty' => __('None of its entries is shown to the user, so the section is not shown either.', 'menumanager'),
            'separator'     => __('It is a separator or heading: shown, but it opens nothing.', 'menumanager'),
            'target_glpi'   => sprintf(__('The user may not open its other page (%s): the menu opens GLPI\'s own page instead.', 'menumanager'), Cast::string($value)),
            'page_right'    => sprintf(__('The user may not see what the page %s shows: the entry is shown, but GLPI refuses the page.', 'menumanager'), Cast::string($value)),
            'elsewhere'     => sprintf(__('It is shown in %s instead of the main menu.', 'menumanager'), implode(', ', array_map(static fn(mixed $place): string => match ($place) {
                'footer' => __('the footer', 'menumanager'),
                'header' => __('the header', 'menumanager'),
                default  => __('the user menu', 'menumanager'),
            }, Cast::array($value)))),
            'panel'         => __('It is also shown in the extra menu, for users who switched it on.', 'menumanager'),
            default         => __('It is not shown for a reason the check does not know (e.g. another plugin changes the menu).', 'menumanager'),
        };

        // About the section holding the entry
        return $reason['scope'] === 'section' ? sprintf(__('Its section "%1$s": %2$s', 'menumanager'), $answer['section'], $text) : $text;
    }
}
