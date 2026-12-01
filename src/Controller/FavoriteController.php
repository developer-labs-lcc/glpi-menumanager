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

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\Rights;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The star "Add to my favorites" next to the breadcrumbs (favorites.js), for users with the right
 * "Own menu":
 * - GET  ?page=<address>: whether the page is one of the user's favorites, and the texts of the star,
 * - POST page, name, icon, operation=add|remove: adds the page to the favorites or removes it.
 *
 * The pages are stored as favorites of the user (see Favorites), apart from the menus: the menu
 * that applies is not changed, the favorites are shown at its top.
 */
final class FavoriteController extends AbstractController
{
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST; the
    // method is checked below.
    #[Route('/favorite', name: 'favorite')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function favorite(Request $request): Response
    {
        $interface = Session::getCurrentInterface();
        $users_id  = Cast::int(Session::getLoginUserID());
        if (!Rights::canPersonal() || !is_string($interface) || !in_array($interface, LayoutRepository::INTERFACES, true) || $users_id <= 0) {
            throw new AccessDeniedHttpException();
        }

        $method = $request->getMethod();
        if ($method === 'GET') {
            $page = Favorites::normalizePage((string) $request->query->get('page', ''));

            return self::json([
                // false: this page cannot be added (e.g. a page of the plugin)
                'allowed'  => $page !== '',
                'favorite' => $page !== '' && Favorites::find(Favorites::load($users_id, $interface), $page) !== null,
                // Headings in the favorites (groups): a new page can go below one of them
                'groups'   => Favorites::groups(Favorites::load($users_id, $interface)),
                'texts'    => [
                    'add'    => __('Add to my favorites', 'menumanager'),
                    'remove' => __('Remove from my favorites', 'menumanager'),
                    'name'   => __('Name in the menu:', 'menumanager'),
                    'ok'     => __('Add', 'menumanager'),
                    'group'    => __('Below the heading', 'menumanager'),
                    'no_group' => __('– at the end –', 'menumanager'),
                    'cancel' => __('Cancel', 'menumanager'),
                    'failed' => __('The menu could not be changed.', 'menumanager'),
                    'full'   => __('No more pages can be added: your favorites have reached the maximum number of entries.', 'menumanager'),
                ],
            ]);
        }
        if ($method !== 'POST') {
            throw new MethodNotAllowedHttpException(['GET', 'POST']);
        }

        $page = Favorites::normalizePage((string) $request->request->get('page', ''));
        if ($page === '') {
            return self::json(['error' => 'page'], 400);
        }
        // Only the favorites change: the menu that applies stays as it is (with its later changes)
        $favorites = Favorites::load($users_id, $interface);
        if ($request->request->get('operation') === 'remove') {
            $favorites = Favorites::remove($favorites, $page);
        } else {
            // No room for another page (the sanitizing would silently drop it)
            if (Favorites::limitReached($favorites) && Favorites::find($favorites, $page) === null) {
                return self::json(['error' => 'limit'], 400);
            }
            $favorites = Favorites::add($favorites, $page, Cast::string($request->request->all()['name'] ?? ''), Cast::string($request->request->all()['icon'] ?? ''), Cast::string($request->request->all()['group'] ?? ''));
        }
        Favorites::store($users_id, $interface, $favorites);

        return self::json(['favorite' => Favorites::find($favorites, $page) !== null]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $status = 200): JsonResponse
    {
        return JsonAnswer::of($data, $status);
    }
}
