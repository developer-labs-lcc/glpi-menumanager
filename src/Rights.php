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

use CommonGLPI;
use Config;
use DBmysql;
use Glpi\Application\View\TemplateRenderer;
use Preference;
use Profile;
use ProfileRight;
use Session;

/**
 * Right "Menu Manager" of the profiles (Administration > Profiles > Menu Manager):
 *
 * - READ:     open the editor and see the layouts of the profiles (and export them),
 * - UPDATE:   change these layouts (save, import, versions, reset) with all they hold: main menu,
 *   user menu, footer and the appearance of the menus,
 * - PERSONAL: arrange an own menu, only for oneself (My settings > My menu, or the star next to
 *   the breadcrumbs, see Favorites), also with an own user menu, footer and appearance. It
 *   replaces the layout of the profile for this user.
 *
 * Also adds the tab "My menu" to the user's settings.
 */
final class Rights extends CommonGLPI
{
    /** Name of the right in the profiles. */
    public const NAME = 'plugin_menumanager';

    /** Bit of the right "own menu" (GLPI's standard rights use the bits up to 128). */
    public const PERSONAL = 256;

    /** Bits of the rights "Change design" and "Change user menu" of earlier versions (removed on update). */
    private const OLD_BITS = 512 | 1024;

    public static function getTypeName($nb = 0): string
    {
        return __('Menu Manager', 'menumanager');
    }

    public static function canRead(): bool
    {
        // GLPI 11 declares bool|int as return type.
        return Session::haveRight(self::NAME, READ) == true;
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight(self::NAME, UPDATE) == true;
    }

    public static function canPersonal(): bool
    {
        return Session::haveRight(self::NAME, self::PERSONAL) == true;
    }

    /**
     * Tabs: "Menu Manager" in profiles (the rights), "My menu" in the user's settings.
     *
     * @return string
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile && !$withtemplate && $item->getID() > 0 && Session::haveRight(Profile::$rightname, READ)) {
            return self::createTabEntry(__('Menu Manager', 'menumanager'), 0, null, MenuHook::OWN_ICON);
        }
        if ($item instanceof Preference && self::canPersonal()) {
            return self::createTabEntry(__('My menu', 'menumanager'), 0, null, MenuHook::OWN_ICON);
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Profile) {
            self::showProfileRights($item);
        } elseif ($item instanceof Preference) {
            self::showPreference();
        }

        return true;
    }

    /**
     * Rights of a profile: one row with the three rights, saved by GLPI's profile form.
     */
    private static function showProfileRights(Profile $item): void
    {
        $profile = new Profile();
        if (!$profile->getFromDB($item->getID())) {
            return;
        }

        TemplateRenderer::getInstance()->display('@menumanager/rights.html.twig', [
            'item'       => $profile,
            'can_edit'   => Session::haveRight(Profile::$rightname, UPDATE) == true,
            'csrf_token' => Csrf::token(),
            'rights'     => [
                [
                    'itemtype' => self::class,
                    'label'    => __('Menu Manager', 'menumanager'),
                    'field'    => self::NAME,
                    'rights'   => [
                        READ           => __('Read'),
                        UPDATE         => __('Update'),
                        self::PERSONAL => __('Own menu', 'menumanager'),
                    ],
                ],
            ],
        ]);
    }

    /**
     * Tab "My menu" in the user's settings: link to the editor of the own menu.
     */
    private static function showPreference(): void
    {
        $root_doc = Asset::rootDoc();

        TemplateRenderer::getInstance()->display('@menumanager/preference.html.twig', [
            'has_own'    => LayoutRepository::find(Cast::string(Session::getCurrentInterface()), 0, Cast::int(Session::getLoginUserID())) !== null,
            'editor_url' => $root_doc . '/plugins/menumanager/config?scope=personal',
            'icon'       => MenuHook::OWN_ICON,
        ]);
    }

    /**
     * Installation: adds the right to all profiles. When it is new, profiles that may change the
     * GLPI configuration (until now the condition to use the plugin) get all three rights, the
     * others none – nothing changes until an administrator gives it to more profiles. An update
     * removes the bits of the rights earlier versions had ("Change design", "Change user menu").
     */
    public static function install(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if (isset(ProfileRight::getAllPossibleRights()[self::NAME])) {
            self::removeOldRights();

            return;
        }
        ProfileRight::addProfileRights([self::NAME]);
        $rows = $DB->request([
            'SELECT' => ['profiles_id', 'rights'],
            'FROM'   => ProfileRight::getTable(),
            'WHERE'  => ['name' => Config::$rightname],
        ]);
        foreach ($rows as $row) {
            $row = Cast::array($row);
            if ((Cast::int($row['rights'] ?? 0) & UPDATE) !== 0) {
                ProfileRight::updateProfileRights(Cast::int($row['profiles_id'] ?? 0), [self::NAME => READ | UPDATE | self::PERSONAL]);
            }
        }
    }

    /**
     * Update from a version with the rights "Change design" and "Change user menu": their bits are
     * removed from all profiles (the appearance and the user menu belong to the layouts now), and
     * the markers of their former installation in GLPI's configuration go too.
     */
    private static function removeOldRights(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $rows = $DB->request(['SELECT' => ['profiles_id', 'rights'], 'FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => self::NAME]]);
        foreach ($rows as $row) {
            $row    = Cast::array($row);
            $rights = Cast::int($row['rights'] ?? 0);
            if (($rights & self::OLD_BITS) !== 0) {
                // "& ~OLD_BITS": the same bits without the two old ones
                $DB->update(ProfileRight::getTable(), ['rights' => $rights & ~self::OLD_BITS], ['profiles_id' => Cast::int($row['profiles_id'] ?? 0), 'name' => self::NAME]);
            }
        }
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['design_right', 'usermenu_right']);
    }

    public static function uninstall(): void
    {
        ProfileRight::deleteProfileRights([self::NAME]);
    }
}
