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
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\Placeholders;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Own links to other websites, e-mail and phone links: GLPI puts the path of its installation in front of every menu
 * link, so these links point here and are redirected.
 *
 * Only links of the layout that applies to the logged-in user are followed (no open redirect).
 */
final class LinkController extends AbstractController
{
    // c[a-z0-9]{4,20} = id of an own link (see Layout::CUSTOM_ID_PATTERN)
    #[Route('/go/{id}', name: 'go', requirements: ['id' => 'c[a-z0-9]{4,20}'], methods: ['GET'])]
    // Users of the simplified interface have own links too.
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function go(string $id): Response
    {
        // Own link of the user's layout (visible for the profile), to another website or an
        // e-mail or phone link
        $url = MenuHook::findOwnEntry($id)['entry']['url'] ?? '';
        if (Layout::isRedirectUrl($url)) {
            // {login}, {email}, ... replaced with the data of the logged-in user
            return new RedirectResponse(Placeholders::forCurrentUser($url));
        }

        throw new NotFoundHttpException();
    }
}
