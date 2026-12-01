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

namespace GlpiPlugin\Menumanager;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * QR codes of own links to other websites, e-mail and phone links (option "Show QR code", entry
 * key "qr", see Layout::sanitizeEntry()): on a desktop computer, a small button next to such a link
 * shows the code, so the address can be opened on a phone (menumanager.js). Drawn as SVG with
 * bacon/bacon-qr-code, which GLPI 11 and 12 ship (no GD or Imagick needed); served by
 * Controller\QrController.
 */
final class QrCode
{
    /** Longest address a code is made of (characters). */
    public const MAX_DATA = 1000;

    /** Width and height of the SVG in pixels (it scales; the dialog shows it at about 240 px). */
    public const SIZE = 256;

    /** Quiet zone around the code, in modules (4 = what the QR standard asks for). */
    public const MARGIN = 4;

    /**
     * The address a code may be made of, or null: an address of another website (http, https), an
     * e-mail or a phone link as Layout::sanitizeUrl() accepts it, of at most MAX_DATA characters.
     * Pages of this GLPI ("/…") are refused (a phone cannot open them without the server's name), as
     * is everything else (javascript:, data:, …). A phone number loses its spaces, as in the layout.
     */
    public static function data(mixed $value): ?string
    {
        if (!is_string($value) || mb_strlen($value) > self::MAX_DATA) {
            return null;
        }
        $url = Layout::sanitizeUrl($value);

        return $url !== '' && Layout::isRedirectUrl($url) ? $url : null;
    }

    /**
     * The QR code of $data as SVG document ("<?xml …?><svg …>"): black modules on white with the
     * quiet zone, so it stays scannable in a dark theme too; error correction level M (about 15 %
     * of the code may be damaged or covered).
     */
    public static function svg(string $data): string
    {
        // White background, black modules (also the three "eyes" in the corners)
        $fill = Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(0, 0, 0));
        $renderer = new ImageRenderer(new RendererStyle(self::SIZE, self::MARGIN, null, null, $fill), new SvgImageBackEnd());

        return (new Writer($renderer))->writeString($data, 'UTF-8', ErrorCorrectionLevel::M());
    }

    /**
     * The address shown as QR code for an own link with "Show QR code" (an other website, an e-mail
     * or a phone link, see Layout::sanitizeEntry()), with the placeholders of the logged-in user
     * replaced as when it is opened (see Controller\LinkController) – or '' (no QR code).
     *
     * @param array{qr?: bool, url?: string} $entry
     */
    public static function address(array $entry): string
    {
        $url = $entry['url'] ?? '';
        if (!($entry['qr'] ?? false) || !Layout::isRedirectUrl($url)) {
            return '';
        }

        return Placeholders::forCurrentUser($url);
    }
}
