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
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\AutoHide;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Rights;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

use function Safe\file_get_contents;

/**
 * Appearance of the menus (see Appearance; the settings are part of the layouts):
 * - GET /appearance.css: the stylesheet of the appearance that applies to the user (added to every
 *   page by setup.php while something is customized; the address carries a key of the settings,
 *   so it can be cached),
 * - GET /image/<name>: a file of the image store (own logos, background images and images of
 *   formatted texts),
 * - POST /appearance/upload: puts an uploaded logo, background image or image of a formatted text
 *   into the image store and answers its name and address; the editor sets it in the appearance of
 *   the layout or in the text of an own link, which is saved with the layout (right "Update" for the
 *   layouts of the profiles, "Own menu" for the own).
 */
final class AppearanceController extends AbstractController
{
    #[Route('/appearance.css', name: 'appearance_css', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function stylesheet(Request $request): Response
    {
        return self::css(Appearance::stylesheet(Appearance::effective()), $request);
    }

    /** panel.css for users with another width of the extra menu (setting "panel_width", address with "w"). */
    #[Route('/panel.css', name: 'panel_css', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function panelStylesheet(Request $request): Response
    {
        return self::css(file_get_contents(dirname(__DIR__, 2) . '/public/css/panel.css'), $request);
    }

    /**
     * The rules of the menus that hide at the edge for a user (see AutoHide; address from
     * AutoHide::query(): menus "m", "mode", "edge", "side", width of the extra menu "w").
     */
    #[Route('/autohide.css', name: 'autohide_css', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function autohideStylesheet(Request $request): Response
    {
        $width = $request->query->getString('w');
        $css = AutoHide::css(
            file_get_contents(dirname(__DIR__, 2) . '/public/css/autohide.css'),
            array_values(array_intersect(AutoHide::MENUS, explode(',', $request->query->getString('m')))),
            $request->query->getString('mode'),
            $request->query->getString('edge'),
            $request->query->getString('side'),
            in_array($width, Preferences::CHOICES['panel_width'], true) ? (int) $width : Appearance::PANEL_WIDTH,
        );
        $response = new Response($css);
        $response->headers->set('Content-Type', 'text/css; charset=UTF-8');
        self::keepForGood($response);

        return $response;
    }

    /**
     * Lets the browser keep a response for good (its address changes with its content). PHP's
     * session (started by GLPI) has already queued "Cache-Control: no-store, no-cache …",
     * "Pragma: no-cache" and "Expires" headers: sent together with ours, the browser follows the
     * strictest one and fetched the file again on every page (a background image showed late) – so
     * they are removed here.
     */
    private static function keepForGood(Response $response): void
    {
        if (!headers_sent()) {
            header_remove('Cache-Control');
            header_remove('Pragma');
            header_remove('Expires');
        }
        $response->headers->set('Cache-Control', 'private, max-age=31536000, immutable');
    }

    /** A stylesheet for a user, with the width "w" if it is one of the choices. */
    private static function css(string $css, Request $request): Response
    {
        $width = $request->query->getString('w');
        if (in_array($width, Preferences::CHOICES['panel_width'], true)) {
            $css = Appearance::withPanelWidth($css, (int) $width);
        }
        $response = new Response($css);
        $response->headers->set('Content-Type', 'text/css; charset=UTF-8');
        // The address changes with every change of the settings (versionKey()): the browser may keep it
        self::keepForGood($response);

        return $response;
    }

    // <name>: a name of the image store, Appearance::FILE_PATTERN (an old one of 40 hexadecimal
    // digits, or "<kind>-<words>"). The route only takes up to 96 lowercase letters, digits and "-"
    // and ".png" or ".jpg" (no "/", so no other folder); the exact check is FILE_PATTERN below.
    #[Route('/image/{name}', name: 'image', requirements: ['name' => '[a-z0-9-]{1,96}\\.(png|jpg)'], methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function image(string $name, ?Request $request = null): Response
    {
        if (!Appearance::isFileName($name) || !is_file(Appearance::imagePath($name))) {
            throw new NotFoundHttpException();
        }
        $response = new BinaryFileResponse(Appearance::imagePath($name));
        $response->headers->set('Content-Type', Appearance::imageType($name));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if (Appearance::isHashName($name)) {
            // An old name is the SHA-1 of the content, it never shows another image: the browser may keep it
            self::keepForGood($response);

            return $response;
        }
        // Asked with the current version of the file (Appearance::imageUrl(), "?v="): the address
        // changes with the file, so the browser may keep it for good – a background image then shows
        // at once on every page
        if ($request !== null && $request->query->get('v') === Appearance::imageVersion($name)) {
            self::keepForGood($response);

            return $response;
        }
        // Without it (e.g. an image in a formatted text) a new name may later hold another image
        // (removed as unused, then uploaded again with the same name; a backup restored): the browser
        // asks each time and gets "304 Not Modified" while the file is the same (by its ETag, a hash
        // of the content, and its date)
        // (PHP's session headers removed, see keepForGood(): "no-store" would stop even the 304)
        if (!headers_sent()) {
            header_remove('Cache-Control');
            header_remove('Pragma');
            header_remove('Expires');
        }
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setAutoEtag();
        $response->setAutoLastModified();
        if ($request !== null) {
            $response->isNotModified($request);
        }

        return $response;
    }

    /**
     * POST "kind" ("logo", "bg" or "text" = an image of a formatted text, see
     * Appearance::storeTextImage()), "file" (the upload) and, for a logo, "color" (the background
     * colour of its menu, "#rrggbb", which its edges must match): the name in the image store
     * ("logo-…", "background-…" or "text-…" with the name of the uploaded file, see
     * Appearance::fileSlug()) and its address (with GLPI's path), or the reason why not (400).
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/appearance/upload', name: 'appearance_upload')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function upload(Request $request): Response
    {
        // Who may change the appearance of a layout: of the profiles ("Update") or the own ("Own menu")
        if (!Rights::canUpdate() && !Rights::canPersonal()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $upload = $request->files->get('file');
        if (!$upload instanceof UploadedFile || !$upload->isValid()) {
            return JsonAnswer::of(['error' => __('No file was uploaded.', 'menumanager')], 400);
        }
        // The image store has a limit (Appearance::MAX_STORE_BYTES)
        if (Appearance::storeFull()) {
            return JsonAnswer::of(['error' => Appearance::storeFullMessage()], 400);
        }
        // Name of the file as the browser sent it (any text: only used for the name in the store,
        // cleaned by Appearance::fileSlug())
        $original = $upload->getClientOriginalName();
        $stored = match ($request->request->get('kind')) {
            'logo'  => Appearance::storeLogo($upload->getPathname(), Appearance::color($request->request->get('color', '')), $request->request->get('on_image') === '1', $original),
            'text'  => Appearance::storeTextImage($upload->getPathname(), $original),
            default => Appearance::storeBgImage($upload->getPathname(), $original),
        };
        if ($stored['error'] !== '') {
            return JsonAnswer::of(['error' => $stored['error']], 400);
        }

        return JsonAnswer::of(['file' => $stored['file'], 'url' => Appearance::imageUrl($stored['file'])]);
    }
}
