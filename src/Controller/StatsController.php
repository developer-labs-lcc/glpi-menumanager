<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-25
 */

namespace GlpiPlugin\Menumanager\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Frequent;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;
use Html;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Usage statistics of the menu (see Stats):
 *
 * - POST /click with "k" (key of the clicked entry): counted, for every logged-in user, if the
 *   entry was in the menu the user was shown (see Stats::rememberKeys(); menumanager.js sends it
 *   while the clicked page loads); also a point for the page in the user's own "Frequently
 *   visited" (see Frequent; "p=1": a click in that group itself, not counted in the statistics),
 * - POST /stats with "operation" = "on", "off" (count or not) or "reset" (delete all counts):
 *   with the right to change the layouts.
 */
final class StatsController extends AbstractController
{
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/click', name: 'click')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function click(Request $request): Response
    {
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $key = (string) $request->request->get('k', '');
        // "p=1": a click in the group "Frequently visited" (a copy of the entry in the user's
        // favorites, see Frequent) – counted for the user only, not in the usage statistics (which
        // leave out the personal sections)
        if ($request->request->get('p') !== '1') {
            Stats::add($key);
        }
        Frequent::count($key);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/stats', name: 'stats')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function stats(Request $request): Response
    {
        if (!Rights::canUpdate()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $operation = (string) $request->request->get('operation', '');
        // Switching the counting on or off is a Pro function (the statistics are one); deleting the
        // counts is not
        if (in_array($operation, ['on', 'off'], true) && !Pro::usable()) {
            return JsonAnswer::of(['error' => __('This is a Pro function: the trial has ended. Unlock the Pro functions to use it again.', 'menumanager'), 'enabled' => Stats::enabled(), 'since' => Stats::since() !== '' ? Html::convDateTime(Stats::since()) : ''], 403);
        }
        match ($operation) {
            'on'    => Stats::setEnabled(true),
            'off'   => Stats::setEnabled(false),
            'reset' => Stats::reset(),
            default => null,
        };
        // "since" as GLPI shows dates to the user ('' = nothing counted yet)
        return JsonAnswer::of(['enabled' => Stats::enabled(), 'since' => Stats::since() !== '' ? Html::convDateTime(Stats::since()) : '']);
    }
}
