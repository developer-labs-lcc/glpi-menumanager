<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-01
 */

namespace GlpiPlugin\Menumanager\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Sync;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Synchronisation of the layouts (see Sync): the file for other installations, and the settings.
 */
final class SyncController extends AbstractController
{
    /**
     * The file for another installation. Without a login: the shared key in the header is the
     * permission, so a wrong key gets the same answer as an installation that hands out nothing.
     */
    #[Route('/sync', name: 'sync', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function serve(Request $request): Response
    {
        if (!Sync::accepts(Cast::string($request->headers->get(Sync::KEY_HEADER)))) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        // The synchronisation is a Pro function: no layouts while the Pro functions are switched off
        // here ("pro": the other installation names the reason, see Sync::pull())
        if (!Pro::usable()) {
            return new JsonResponse(['error' => 'pro'], 403);
        }
        $response = new JsonResponse(Sync::export());
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The settings (POST "operation"): "save" (role, url, key, insecure, delete), "key" (a new key for a source, not
     * saved yet), "pull" (fetch now). Answers with the settings, and "error" (with "field": "key" or
     * "url", the field it belongs to) or "result". Only for
     * users who may also reset everything: the key opens all layouts.
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/syncsettings', name: 'sync_settings')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function settings(Request $request): Response
    {
        if (!SettingsController::canReset()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $post      = $request->request->all();
        $operation = Cast::string($post['operation'] ?? '');
        $answer    = [];
        // The settings of the synchronisation cannot be changed while the Pro functions are switched
        // off (the synchronisation stops then, see Sync)
        if (in_array($operation, ['save', 'key', 'pull'], true) && !Pro::usable()) {
            return JsonAnswer::of(['error' => Sync::proMessage(), 'settings' => Sync::settings()], 403);
        }
        if ($operation === 'save') {
            $key = Cast::string($post['key'] ?? '');
            $answer['error'] = Sync::save(Cast::string($post['role'] ?? ''), Cast::string($post['url'] ?? ''), $key, ($post['insecure'] ?? '') === '1', ($post['delete'] ?? '') === '1');
            // The field the error belongs to, for the editor to mark: "key" (too short) or "url"
            if ($answer['error'] !== '') {
                // (an empty key with a valid address: "enter the address and its key" concerns the key)
                $answer['field'] = $answer['error'] === Sync::keyProblem(trim($key)) || (trim($key) === '' && trim(Cast::string($post['url'] ?? '')) !== '') ? 'key' : 'url';
            }
        } elseif ($operation === 'key') {
            $answer['key'] = Sync::newKey();
        } elseif ($operation === 'pull') {
            $answer['result'] = Sync::pull();
            // The sentence about the last synchronisation of the note at the top of the editor
            $answer['last_text'] = Sync::lastText();
        }

        return JsonAnswer::of($answer + ['settings' => Sync::settings()]);
    }
}
