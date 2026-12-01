<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-03
 */

namespace GlpiPlugin\Menumanager\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\QrCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /qr?data=<address>: the QR code of an address of another website, an e-mail or a phone link
 * as SVG (see QrCode) – for the dialog of the QR code button of links with "Show QR code"
 * (menumanager.js) and the preview in the editor. Logged-in users only; any other address, an empty or one longer than
 * QrCode::MAX_DATA characters is answered with 400.
 *
 * The SVG is drawn by the plugin (no text of the address in it); the Content-Security-Policy still
 * forbids anything but inline styles, should the file be opened on its own.
 */
final class QrController extends AbstractController
{
    #[Route('/qr', name: 'qr', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function qr(Request $request): Response
    {
        // all(): "data[]=…" (a list) gives an array here instead of an exception; data() refuses it
        $data = QrCode::data($request->query->all()['data'] ?? null);
        if ($data === null) {
            $response = new Response('Bad Request', 400);
            $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }
        $response = new Response(QrCode::svg($data));
        $response->headers->set('Content-Type', 'image/svg+xml');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // The same address always gives the same code: the browser may keep it for a day
        $response->headers->set('Cache-Control', 'private, max-age=86400');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");

        return $response;
    }
}
