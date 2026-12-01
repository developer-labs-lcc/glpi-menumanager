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
use GlpiPlugin\Menumanager\Asset;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\HtmlText;
use GlpiPlugin\Menumanager\Layout;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\MenuHook;
use GlpiPlugin\Menumanager\Placeholders;
use GlpiPlugin\Menumanager\Rights;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Own links with the target "embed": a page of GLPI (header and menu) showing the other website
 * in an iframe. Whether the website can be shown depends on the website: many forbid being
 * embedded (headers X-Frame-Options or Content-Security-Policy "frame-ancestors"); the page
 * then offers to open it in a new tab.
 *
 * Only links of the layout that applies to the logged-in user are shown. Also GLPI's help page
 * (help(), "Help" of the user menu set to "embedded").
 */
final class ViewController extends AbstractController
{
    // c[a-z0-9]{4,20} = id of an own link (see Layout::CUSTOM_ID_PATTERN)
    #[Route('/view/{id}', name: 'view', requirements: ['id' => 'c[a-z0-9]{4,20}'], methods: ['GET'])]
    // Users of the simplified interface have own links too.
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function view(string $id): Response
    {
        // Own link of the user's layout (visible for the profile), set to "embedded"
        $found = MenuHook::findOwnEntry($id);
        $entry = $found['entry'] ?? null;
        $url   = $entry['url'] ?? '';
        if ($found !== null && $entry !== null && ($entry['target'] ?? '') === 'embed' && Layout::isExternalUrl($url)) {
            $sector   = $found['sector'];
            $language = is_string($_SESSION['glpilanguage'] ?? null) ? $_SESSION['glpilanguage'] : 'en_GB';

            return $this->render('@menumanager/view.html.twig', [
                'title'       => Layout::labelFor($entry, $language, $url),
                // {login}, {email}, ... replaced with the data of the logged-in user
                'url'         => Placeholders::forCurrentUser($url),
                // Keys under which the menu holds the link (see MenuRenderer): GLPI marks it as
                // the current page and shows it in the breadcrumbs.
                'sector'      => $sector['custom'] ? 'mm-' . $sector['id'] : $sector['id'],
                'item'        => 'mm-' . $entry['id'],
                'is_helpdesk' => Session::getCurrentInterface() === 'helpdesk',
                // Line with "Open in a new tab" and "Edit menu entry" (option of the link)
                'show_bar'    => ($entry['bar'] ?? true) !== false,
                'edit_url'    => self::getEditUrl($id),
            ]);
        }

        throw new NotFoundHttpException();
    }

    /**
     * Own link with a text instead of an address (see Layout::sanitizeEntry()): its name and text as
     * JSON for the dialog of menumanager.js (request with "X-Requested-With" or ?format=json), else a
     * page of GLPI showing the text (opened in a new tab, or without JavaScript). Only links of the
     * layout that applies to the user (also of the user menu and the footer) and not limited to
     * others – also hidden ones, which another text may link to.
     */
    // c[a-z0-9]{4,20} = id of an own link (see Layout::CUSTOM_ID_PATTERN)
    #[Route('/text/{id}', name: 'text', requirements: ['id' => 'c[a-z0-9]{4,20}'], methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function text(Request $request, string $id): Response
    {
        // Also a hidden one: another text may link to it (an own help with pages not in the menu);
        // limited to others it is still not found
        $entry = MenuHook::findOwnEntry($id, true)['entry'] ?? null;
        $text  = $entry['text'] ?? '';
        if ($entry === null || $text === '') {
            throw new NotFoundHttpException();
        }
        $language = is_string($_SESSION['glpilanguage'] ?? null) ? $_SESSION['glpilanguage'] : 'en_GB';
        $title    = Layout::labelFor($entry, $language, '');
        // Without a title: as chosen for the link, else when its name is hidden in the menu ("icon
        // only" in the header or footer) – the name would show up only in the dialog otherwise
        $notitle = (bool) ($entry['notitle'] ?? ($entry['icon_only'] ?? false));
        // Formatted text: cleaned HTML (HtmlText), links to pages of GLPI with GLPI's path
        $html = (bool) ($entry['html'] ?? false);
        if ($html) {
            $text = HtmlText::withRootDoc($text, Asset::rootDoc());
        }
        if ($request->headers->get('X-Requested-With') === 'XMLHttpRequest' || $request->query->get('format') === 'json') {
            return JsonAnswer::of(['title' => $title, 'text' => $text, 'html' => $html, 'notitle' => $notitle, 'close' => __('Close', 'menumanager')]);
        }

        return $this->render('@menumanager/text.html.twig', [
            'title'       => $title,
            'text'        => $text,
            'html'        => $html,
            'notitle'     => $notitle,
            'is_helpdesk' => Session::getCurrentInterface() === 'helpdesk',
            'edit_url'    => self::getEditUrl($id),
        ]);
    }

    /**
     * GLPI's help page (setting "help link" of the interface, else GLPI's documentation, as GLPI's
     * user menu) embedded in a page of GLPI: "Help" of the user menu set to "embedded" (UserMenu),
     * with its page options and the line above the website as chosen for it.
     */
    #[Route('/help', name: 'help', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function help(): Response
    {
        global $CFG_GLPI;

        $helpdesk = Session::getCurrentInterface() === 'helpdesk';
        // The same setting GLPI's user menu links to (Html::getPageHeaderTplVars())
        $url = Cast::string($CFG_GLPI[$helpdesk ? 'helpdesk_doc_url' : 'central_doc_url'] ?? '');
        // "Help" of the user menu that applies: whether the line above the website is shown (an
        // option of the entry like for embedded own links; its page options come with the address,
        // "?mm_view=…")
        $entry = [];
        foreach (MenuHook::getEffectiveUserMenu() ?? [] as $candidate) {
            if (!$candidate['custom'] && ($candidate['key'] ?? '') === 'help') {
                $entry = $candidate;
            }
        }

        return $this->render('@menumanager/view.html.twig', [
            'title'       => __('Help'),
            'url'         => $url !== '' ? $url : 'https://glpi-project.org/documentation',
            // Not an entry of the main menu: nothing marked as the current page
            'sector'      => '',
            'item'        => '',
            'is_helpdesk' => $helpdesk,
            'show_bar'    => ($entry['bar'] ?? true) !== false,
            'edit_url'    => '',
        ]);
    }

    /**
     * Address of the editor opening this link at once ("Edit menu entry"), or '' if the user may
     * not change the menu it comes from. That is the user's own menu if there is one, else the
     * layout of the profile (or of all profiles); after "Apply and save" the editor comes back here.
     */
    private static function getEditUrl(string $id): string
    {
        $interface = Session::getCurrentInterface();
        if (!is_string($interface)) {
            return '';
        }
        $users_id    = Cast::int(Session::getLoginUserID());
        $profiles_id = MenuHook::getProfileId();

        if (Rights::canPersonal() && LayoutRepository::find($interface, 0, $users_id) !== null) {
            $scope = 'personal';
        } elseif (Rights::canRead() && Rights::canUpdate()) {
            $scope = LayoutRepository::find($interface, $profiles_id) !== null ? 'profile-' . $profiles_id : $interface;
        } elseif (Rights::canPersonal()) {
            // No own menu yet: editing creates it, starting from the menu of the profile
            $scope = 'personal';
        } else {
            return '';
        }

        return Asset::rootDoc() . '/plugins/menumanager/config?' . http_build_query(['scope' => $scope, 'edit' => $id, 'back' => 1]);
    }
}
