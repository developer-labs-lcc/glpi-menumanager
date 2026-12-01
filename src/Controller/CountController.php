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
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Audience;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\MenuHook;
use Psr\SimpleCache\CacheInterface;
use SavedSearch;
use Session;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function Safe\json_encode;
use function Safe\session_write_close;

/**
 * Numbers of results of the saved searches shown next to menu entries (option "count"), loaded by
 * menumanager.js after the page, so the menu is not slowed down.
 *
 * Only the saved searches of entries in the layout that applies to the logged-in user are
 * counted, as GLPI counts them for this user (rights, active entities). The numbers are kept for
 * CACHE_SECONDS per user, profile and entities.
 */
final class CountController extends AbstractController
{
    /** How long a number is reused before the search is run again. */
    public const CACHE_SECONDS = 60;

    /** At most this many saved searches are counted per request. */
    public const MAX_SEARCHES = 20;

    #[Route('/counts', name: 'counts', methods: ['GET'])]
    // Users of the simplified interface have menus with saved searches too.
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function counts(): Response
    {
        /** @var CacheInterface $GLPI_CACHE */
        global $GLPI_CACHE;

        $ids = array_slice(self::getSearchIds(), 0, self::MAX_SEARCHES);
        // The searches can take a moment: the session is released first, so other pages of the
        // user opened meanwhile do not wait for it (nothing is written to the session here).
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Numbers depend on the user, the profile and the active entities
        // Also the layout of the editor shown instead of the user's (see MenuHook::setView())
        $context = md5(Cast::int(Session::getLoginUserID()) . '|' . MenuHook::getProfileId() . '|' . json_encode($_SESSION['glpiactiveentities'] ?? []) . '|' . (MenuHook::getView()['scope'] ?? ''));
        $counts  = [];
        foreach ($ids as $id) {
            $key = 'plugin_menumanager_count_' . $context . '_' . $id;
            $count = $GLPI_CACHE->get($key);
            if (!is_int($count)) {
                $count = self::count($id);
                if ($count === null) {
                    continue;
                }
                $GLPI_CACHE->set($key, $count, self::CACHE_SECONDS);
            }
            $counts[(string) $id] = $count;
        }

        return JsonAnswer::of($counts);
    }

    /**
     * Ids of the saved searches whose number is shown in the user's menu: entries with the option
     * "count" that are shown (not hidden, not limited to other profiles).
     *
     * @return list<int>
     */
    public static function getSearchIds(): array
    {
        $profiles_id = MenuHook::getLimitsProfileId();
        $audience    = Audience::current();
        $ids = [];
        foreach (MenuHook::getEffectiveLayout()['sectors'] ?? [] as $sector) {
            if ($sector['hidden'] || !Layout::isVisibleFor($sector, $profiles_id, $audience)) {
                continue;
            }
            foreach ($sector['entries'] as $entry) {
                if (!($entry['count'] ?? false) || $entry['hidden'] || !Layout::isVisibleFor($entry, $profiles_id, $audience)) {
                    continue;
                }
                $id = Layout::savedSearchId($entry['url'] ?? '');
                if ($id !== null) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * Number of results of a saved search for the logged-in user, or null if the user may not
     * use it, it is not a search, counting is switched off for it ("Count: No"), GLPI finds it too
     * slow to count ("Count: Auto", see below) or it fails.
     */
    public static function count(int $id): ?int
    {
        $search = new SavedSearch();
        if (
            !$search->getFromDB($id)
            || !$search->canViewItem()
            || Cast::int($search->fields['type'] ?? 0) !== SavedSearch::SEARCH
            || Cast::int($search->fields['do_count'] ?? 0) === SavedSearch::COUNT_NO
        ) {
            return null;
        }
        // GLPI's rule for counting ("Count: Auto"): only searches that ran faster than
        // max_time_for_count of GLPI's configuration; "Count: Yes" always. Only a search whose time
        // GLPI has not measured yet is run once anyway – that run measures it (Search stores the
        // time of saved searches), so a slow one is not counted again on later pages.
        $unmeasured = Cast::int($search->fields['do_count'] ?? 0) === SavedSearch::COUNT_AUTO
            && Cast::string($search->fields['last_execution_time'] ?? '') === '';
        try {
            $data = $search->execute($unmeasured);
        } catch (Throwable) {
            return null;
        }
        if ($data === null) {
            // Too slow to be counted (see above)
            return null;
        }
        $total = Cast::array(Cast::array($data)['data'] ?? null)['totalcount'] ?? null;

        return is_numeric($total) ? (int) $total : null;
    }
}
