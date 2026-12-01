<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-28
 */

namespace GlpiPlugin\Menumanager\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Answers of the plugin's addresses called by its scripts: JSON, never stored by proxies or the
 * browser cache (the data belongs to the logged-in user and changes).
 */
final class JsonAnswer
{
    public static function of(mixed $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse(null, $status);
        // Broken UTF-8 in a value (e.g. a text stored by an older version) is replaced by "\u{FFFD}"
        // instead of making the whole answer fail
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_INVALID_UTF8_SUBSTITUTE);
        $response->setData($data);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
