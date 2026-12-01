<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-29
 */

namespace GlpiPlugin\Menumanager;

use DBmysql;
use Plugin;
use Safe\Exceptions\SafeExceptionInterface;
use Session;
use Telemetry;
use Throwable;
use User;
use UserEmail;

use function Safe\ini_get;

/**
 * Support request (settings, tab "Info"): where it goes and the data of the server sent with it.
 * The user sees all data before sending (read-only) and must agree that it is sent; the browser
 * adds its own data (browser, screen, language) and sends the request to developer-labs.com.
 * Only users who may change the layouts (right "Update") can send one: the data names the plugins
 * and the server environment.
 */
final class SupportInfo
{
    /**
     * Receiver of support requests (php/support.php of developer-labs.com: subject, name, e-mail,
     * message, language; answers with the support ID). Another address (e.g. a local copy for
     * tests) can be set in GLPI's config/local_define.php:
     * define('PLUGIN_MENUMANAGER_SUPPORT_URL', 'https://localhost/developer-labs.com/php/support.php');
     */
    public const SUPPORT_URL = 'https://developer-labs.com/php/support.php';

    /** PHP extensions GLPI and the plugin need: listed as loaded or missing. */
    private const EXTENSIONS = ['curl', 'gd', 'intl', 'mbstring', 'mysqli', 'zlib', 'json', 'fileinfo', 'openssl', 'sodium', 'xdebug', 'opcache'];

    public static function url(): string
    {
        $url = defined('PLUGIN_MENUMANAGER_SUPPORT_URL') ? constant('PLUGIN_MENUMANAGER_SUPPORT_URL') : null;

        return is_string($url) && $url !== '' ? $url : self::SUPPORT_URL;
    }

    /**
     * Data of the server for a support request: name => value, in the order shown.
     *
     * @return array<string, string>
     */
    public static function collect(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $data = [
            'Menu Manager' => PLUGIN_MENUMANAGER_VERSION,
            'GLPI'         => GLPI_VERSION,
            // GLPI's id of this installation: tells requests of the same installation apart (a
            // licence key is not bound to it, see Licence)
            'Instance ID'  => self::instanceUuid(),
        ];
        // The Pro functions: the state of the licence, its licensee and the users it is for next to the users of
        // this installation, so it is seen at once whether the licence still fits (Pro::status())
        $pro = Pro::status();
        $data += [
            'Users (standard interface)' => (string) $pro['users'],
            'Pro functions' => match ($pro['state']) {
                // (with the licensee the key is bound to, so the licence can be found at once)
                'licensed' => 'licensed' . ($pro['licensee'] !== '' ? ' (licensee: ' . $pro['licensee'] . ')' : '') . ', valid until ' . $pro['until'] . ', for '
                    . ($pro['licensed_users'] > 0 ? $pro['licensed_users'] . ' users' : 'any number of users') . ($pro['over_users'] ? ' (EXCEEDED)' : ''),
                'trial'    => 'trial until ' . $pro['until'],
                default    => 'trial ended on ' . $pro['until'],
            },
        ];
        // The stored licence key (also an expired or wrong one: it helps to find the licence and the
        // reason why it does not apply); nothing at all when no key is stored. Only for users who may enter
        // licences (the same right as the tab Licence, which shows the key): others see this text too (the
        // support request shows it before it is sent) – the licensee above finds the licence as well
        // (the short key if known – it finds the licence as well and is what the customer has at hand)
        $code = Controller\SettingsController::canReset() ? Licence::shownKey() : '';
        if ($code !== '') {
            $data['Licence key'] = $code;
        }
        $data += [
            'PHP'          => PHP_VERSION . ' (' . PHP_SAPI . ')',
            'PHP limits'   => 'memory_limit ' . self::ini('memory_limit') . ', max_execution_time ' . self::ini('max_execution_time')
                . ', upload_max_filesize ' . self::ini('upload_max_filesize') . ', post_max_size ' . self::ini('post_max_size'),
            'PHP extensions' => implode(', ', array_map(static fn(string $name): string => $name . (extension_loaded($name) ? '' : ' (missing)'), self::EXTENSIONS)),
            'Operating system' => PHP_OS_FAMILY . ' ' . php_uname('r') . ' (' . php_uname('m') . ')',
            'Web server'   => Cast::string($_SERVER['SERVER_SOFTWARE'] ?? '') !== '' ? Cast::string($_SERVER['SERVER_SOFTWARE']) : 'unknown',
        ];
        try {
            $database = $DB->getVersionAndServer();
            $data['Database'] = ($database['server'] ?? '') . ' ' . ($database['version'] ?? '');
        } catch (Throwable) {
            $data['Database'] = 'unknown';
        }
        $data['Time zone'] = date_default_timezone_get();
        $data['Interface'] = Cast::string(Session::getCurrentInterface());
        $data['Language']  = Cast::string($_SESSION['glpilanguage'] ?? '');
        $data['Plugins']   = self::plugins();
        $data['Menu Manager settings'] = self::settings();

        return $data;
    }

    /** GLPI's id of this installation (made by GLPI when it is missing; also shown in the tab Info). */
    public static function instanceUuid(): string
    {
        return Cast::string(Telemetry::getInstanceUuid());
    }

    /** A setting of PHP ('' if PHP does not know it). */
    private static function ini(string $name): string
    {
        try {
            return ini_get($name);
        } catch (SafeExceptionInterface) {
            return '';
        }
    }

    /**
     * The plugins of GLPI: "key version (state)", the active ones first; e.g. "fields 1.21.0".
     */
    private static function plugins(): string
    {
        /** @var DBmysql $DB */
        global $DB;

        $active   = [];
        $inactive = [];
        foreach ($DB->request(['SELECT' => ['directory', 'version', 'state'], 'FROM' => Plugin::getTable(), 'ORDER' => 'directory']) as $row) {
            $row  = Cast::array($row);
            $text = Cast::string($row['directory'] ?? '') . ' ' . Cast::string($row['version'] ?? '');
            if (Cast::int($row['state'] ?? 0) === Plugin::ACTIVATED) {
                $active[] = $text;
            } else {
                $inactive[] = $text . ' (' . self::stateName(Cast::int($row['state'] ?? 0)) . ')';
            }
        }

        return implode(', ', array_merge($active, $inactive));
    }

    private static function stateName(int $state): string
    {
        return match ($state) {
            Plugin::NOTINSTALLED   => 'not installed',
            Plugin::TOBECONFIGURED => 'to be configured',
            Plugin::NOTACTIVATED   => 'not active',
            Plugin::TOBECLEANED    => 'to be cleaned',
            Plugin::NOTUPDATED     => 'not updated',
            default                => 'state ' . $state,
        };
    }

    /**
     * Settings of the plugin that matter for support: stored layouts, own menus, statistics, the
     * extra menu, the position of the menu and the antivirus scan of uploads.
     */
    private static function settings(): string
    {
        /** @var DBmysql $DB */
        global $DB;

        $layouts = 0;
        $own     = 0;
        try {
            foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => LayoutRepository::TABLE]) as $row) {
                $row = Cast::array($row);
                if (Cast::int($row['users_id'] ?? 0) > 0) {
                    $own++;
                } else {
                    $layouts++;
                }
            }
        } catch (Throwable) {
            // Table missing (plugin not updated): counted as none
        }
        // The appearance that applies to the user sending the request (part of the layouts)
        $appearance = Appearance::effective();

        return sprintf(
            'layouts %d, own menus %d, statistics %s, menu side %s, appearance %s, versions kept %d, ClamAV %s',
            $layouts,
            $own,
            Stats::enabled() ? 'on' : 'off',
            $appearance['side'],
            Appearance::isCustomized($appearance) ? 'changed' : 'as GLPI',
            LayoutRepository::maxVersions(),
            UploadScan::clamavScanner() !== null ? 'yes' : 'no',
        );
    }

    /**
     * Name and e-mail address of the logged-in user, proposed in the form (can be changed there).
     *
     * @return array{name: string, email: string}
     */
    public static function sender(): array
    {
        $users_id = Cast::int(Session::getLoginUserID());
        $user     = new User();
        $name     = $users_id > 0 && $user->getFromDB($users_id) ? Cast::string($user->getFriendlyName()) : '';

        return ['name' => $name, 'email' => $users_id > 0 ? Cast::string(UserEmail::getDefaultForUser($users_id)) : ''];
    }

    /**
     * The data as text lines "Name: value" (as shown to the user and sent).
     *
     * @param array<string, string> $data
     */
    public static function text(array $data): string
    {
        $lines = [];
        foreach ($data as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return implode("\n", $lines);
    }
}
