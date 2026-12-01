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

use Session;

/**
 * CSRF token for the forms of the plugin.
 */
final class Csrf
{
    /**
     * Token for the hidden field "_glpi_csrf_token" of a POST form. GLPI 11 checks a token sent
     * with every form. GLPI 12 checks the origin of the request instead and no longer needs (or
     * offers) the token: '' there, the field is left out.
     */
    public static function token(): string
    {
        if (version_compare(GLPI_VERSION, '12.0.0-dev', '<')) {
            // Called by name: the method is deprecated in GLPI 12, where this line is not reached.
            return Cast::string(call_user_func([Session::class, 'getNewCSRFToken']));
        }

        return '';
    }
}
