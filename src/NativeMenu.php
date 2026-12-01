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

use DBmysql;
use Glpi\Plugin\Hooks;
use Html;
use Plugin;
use Profile;
use Throwable;

/**
 * GLPI's menu (before the layout is applied) for a profile, for the editor.
 *
 * GLPI builds the menu from the rights in the session. To know what a user of another profile
 * sees, the rights of that profile are put into the session for a moment, the menu is built,
 * and the session is restored right afterwards (also on errors).
 */
final class NativeMenu
{
    /** @var array{profile: mixed, had_menu: bool, menu: mixed}|null session values of the user while build() runs */
    private static ?array $restore = null;

    private static bool $shutdown_registered = false;

    /**
     * Menu of one profile, or null if the profile does not exist.
     *
     * @return array<mixed>|null
     */
    public static function forProfile(int $profiles_id): ?array
    {
        $profile = new Profile();
        if (!$profile->getFromDB($profiles_id)) {
            return null;
        }

        return self::build($profile);
    }

    /**
     * Union of the menus of all profiles of an interface ("central" or "helpdesk"): every
     * section and entry that at least one of these profiles sees, in the order of the first
     * profile that has it.
     *
     * @return array<mixed>
     */
    public static function forInterface(string $interface): array
    {
        $union = [];
        foreach (array_keys(self::getProfiles($interface)) as $profiles_id) {
            $menu = self::forProfile($profiles_id);
            if ($menu === null) {
                continue;
            }
            foreach ($menu as $key => $sector) {
                if (!is_array($sector)) {
                    continue;
                }
                if (!isset($union[$key])) {
                    $union[$key] = $sector;
                    continue;
                }
                $content = Cast::array($union[$key]['content'] ?? null);
                foreach (Cast::array($sector['content'] ?? null) as $entry_key => $entry) {
                    if (!isset($content[$entry_key])) {
                        $content[$entry_key] = $entry;
                    }
                }
                if ($content !== []) {
                    $union[$key]['content'] = $content;
                }
            }
        }

        return $union;
    }

    /**
     * Profiles of an interface: id => name, sorted by name.
     *
     * @return array<int, string>
     */
    public static function getProfiles(string $interface): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $profiles = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Profile::getTable(), 'WHERE' => ['interface' => $interface], 'ORDER' => 'name']) as $row) {
            $row = Cast::array($row);
            $profiles[Cast::int($row['id'] ?? 0)] = Cast::string($row['name'] ?? '');
        }

        return $profiles;
    }

    /**
     * Applies the redefine_menus hooks of the other plugins, as GLPI does before calling the one
     * of this plugin (which runs last).
     *
     * @param array<mixed> $menu
     *
     * @return array<mixed>
     */
    public static function applyOtherPluginHooks(array $menu): array
    {
        /** @var array<string, array<string, mixed>> $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;

        foreach ($PLUGIN_HOOKS[Hooks::REDEFINE_MENUS] ?? [] as $plugin_key => $function) {
            if ($plugin_key === 'menumanager' || !Plugin::isPluginActive($plugin_key)) {
                continue;
            }
            Plugin::includeHook($plugin_key);
            if (is_callable($function)) {
                $result = call_user_func($function, $menu);
                if (is_array($result)) {
                    $menu = $result;
                }
            }
        }

        return $menu;
    }

    /**
     * @return array<mixed>
     */
    private static function build(Profile $profile): array
    {
        $had_menu       = array_key_exists('glpimenu', $_SESSION);
        $backup_menu    = $_SESSION['glpimenu'] ?? null;
        $backup_profile = $_SESSION['glpiactiveprofile'] ?? null;

        // The rights of the other profile are in the session only for a moment. "finally" below
        // gives them back; after a fatal error (e.g. no memory left) it does not run, but PHP still
        // stores the session at the end: the user would keep the rights of that profile. So the
        // session is also given back by a shutdown function, which PHP runs before storing it.
        self::$restore = ['profile' => $backup_profile, 'had_menu' => $had_menu, 'menu' => $backup_menu];
        if (!self::$shutdown_registered) {
            self::$shutdown_registered = true;
            register_shutdown_function([self::class, 'restoreSession']);
        }

        try {
            // Rights of the profile, prepared as Session::changeProfile() does it.
            $profile->cleanProfile();
            $data = $profile->fields;
            $data['entities'] = is_array($backup_profile) ? ($backup_profile['entities'] ?? []) : [];
            $_SESSION['glpiactiveprofile'] = $data;

            $menu = ($profile->fields['interface'] ?? 'central') === 'helpdesk'
                ? Html::generateHelpMenu()
                : Html::generateMenuSession(true);
            $menu = self::applyOtherPluginHooks($menu);

            return MenuHook::addOwnEntry($menu);
        } catch (Throwable $e) {
            // A plugin that fails for this profile should not break the editor.
            trigger_error('Menu Manager: menu of profile ' . $profile->getID() . ' could not be built: ' . $e->getMessage(), E_USER_WARNING);

            return [];
        } finally {
            self::restoreSession();
        }
    }

    /**
     * Gives the session back the profile (and menu) of the user after build(), if not done yet.
     *
     * @internal also called by PHP at shutdown (see build())
     */
    public static function restoreSession(): void
    {
        if (self::$restore === null) {
            return;
        }
        $_SESSION['glpiactiveprofile'] = self::$restore['profile'];
        if (self::$restore['had_menu']) {
            $_SESSION['glpimenu'] = self::$restore['menu'];
        } else {
            unset($_SESSION['glpimenu']);
        }
        self::$restore = null;
    }
}
