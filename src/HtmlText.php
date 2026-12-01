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

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;

/**
 * Formatted text of an own link (shown in a dialog, see Layout::sanitizeEntry(), "html"): HTML
 * cleaned with a list of allowed elements (paragraphs, line breaks, bold, italic, underline,
 * strike-through, headings, lists, quotes, code, lines and links) – everything else is removed:
 * scripts, styles, frames, forms and their content completely, other elements keep their text.
 * Attributes are removed too, except the address of a link, which must be a page of this GLPI
 * ("/…"), another website (http, https), an e-mail or a phone link (see Layout::sanitizeUrl());
 * links to other websites open in a new tab. So an administrator can build an own help (texts
 * linking to each other and to pages of GLPI) without any way to run code in the browser.
 *
 * Images: only files of the plugin's image store (see Appearance, uploaded in the editor with kind
 * "text"), never other addresses – no tracking by other websites, no mixed content. They are kept as
 * <img src="/plugins/menumanager/image/<name>" alt="…" (width="…")>: without GLPI's path, which
 * differs between installations (added for the page by withRootDoc(), like the path of links to
 * pages of GLPI), so a layout keeps its images after an export, import or synchronisation. Images
 * whose file is not in the store are removed (as the appearance drops missing files). The names of
 * the images a text uses: imageNames() (garbage collection and export, see Appearance).
 */
final class HtmlText
{
    /** Allowed elements (lowercase). */
    private const ELEMENTS = ['p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'h3', 'h4', 'h5', 'ul', 'ol', 'li', 'blockquote', 'code', 'pre', 'hr', 'a', 'img'];

    /** Address of the image store as kept in a text (GLPI's path is added for the page, see withRootDoc()). */
    public const IMAGE_PATH = '/plugins/menumanager/image/';

    /** Longest alternative text of an image (characters). */
    public const MAX_ALT = 200;

    /** Widest image in a text (px, attribute "width"); uploaded images are scaled down to it too. */
    public const MAX_IMAGE_WIDTH = 1200;

    /**
     * Accepted address of an image (the editor sends it with GLPI's path, pasted HTML may have the
     * full address): optionally "http://" or "https://" with a host (no "/", "?", "#" or space),
     * optionally GLPI's path (any number of segments "/name" of letters, digits, "_", ".", "~", "-"),
     * then "/plugins/menumanager/image/" and the name of a file of the store (group 1: an old name of
     * 40 lowercase hexadecimal digits or a new one such as "text-screenshot.png", with ".png" or
     * ".jpg", see Appearance::FILE_NAME_REGEX), optionally the version of the file the plugin adds to
     * its addresses ("?v=" and up to 40 lowercase hexadecimal digits, see Appearance::imageUrl(); the
     * editor inserts an uploaded image with it), nothing after it (no other query, no fragment; "$"
     * with modifier "D": not even a line break). The version is not kept (only the name is). Whatever
     * host it names, the image is then taken from this installation.
     */
    private const IMAGE_SRC = '~^(?:https?://[^/?#\s]+)?(?:/[\w.\~-]+)*/plugins/menumanager/image/(' . Appearance::FILE_NAME_REGEX . ')(?:\?v=[0-9a-f]{1,40})?$~D';

    /**
     * An image of the store anywhere in a (stored) text: "/plugins/menumanager/image/" followed by a
     * file name (group 1, as in IMAGE_SRC). Used to find the files a text needs and to rename them
     * (renameLayoutImages()); deliberately loose (no check of the attribute around it), so a file is
     * rather kept than removed.
     */
    private const IMAGE_NAME = '~/plugins/menumanager/image/(' . Appearance::FILE_NAME_REGEX . ')~';

    /** Elements removed with everything in them (their content is no text to keep). */
    private const DROPPED = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base'];

    /** Headings of pasted or typed text become these (the dialog has its own title as h5). */
    private const HEADINGS = ['h1' => 'h3', 'h2' => 'h3', 'h6' => 'h5'];

    /**
     * The cleaned HTML ('' if nothing is left), at most $max characters of HTML (longer text is
     * refused as a whole: '' – cutting HTML would break it).
     */
    public static function sanitize(mixed $value, int $max): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max * 4) {
            return '';
        }
        // HTML the parser repairs (e.g. a list item outside a list) can come out arranged
        // differently when it is read again: cleaned until it stays the same (at most 4 times)
        $html = self::cleanOnce($value);
        for ($i = 0; $i < 3; $i++) {
            $again = self::cleanOnce($html);
            if ($again === $html) {
                break;
            }
            $html = $again;
        }
        // Nothing but empty paragraphs and line breaks: no text (a line or an image is content)
        if (trim(strip_tags($html)) === '' && !str_contains($html, '<hr') && !str_contains($html, '<img')) {
            return '';
        }

        return mb_strlen($html) <= $max ? $html : '';
    }

    /** One pass of cleaning (see sanitize()). */
    private static function cleanOnce(string $value): string
    {
        $document = new DOMDocument();
        // The text as the content of a <div> in a UTF-8 page (without the declaration, libxml reads
        // it as ISO-8859-1); errors of broken HTML are not reported, the parser repairs what it can
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div id="mm-root">' . mb_scrub($value, 'UTF-8') . '</div>', LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $loaded ? $document->getElementById('mm-root') : null;
        if ($root === null) {
            return '';
        }
        self::cleanChildren($root, $document);
        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= (string) $document->saveHTML($child);
        }

        return trim($html);
    }

    /** Cleans the children of $parent (see the class comment). */
    private static function cleanChildren(DOMNode $parent, DOMDocument $document): void
    {
        // A copy of the list: nodes are removed and replaced while walking
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof DOMText) {
                continue;
            }
            if (!$node instanceof DOMElement) {
                // Comments, processing instructions, CDATA: removed
                $parent->removeChild($node);
                continue;
            }
            $name = strtolower($node->nodeName);
            if (in_array($name, self::DROPPED, true)) {
                $parent->removeChild($node);
                continue;
            }
            self::cleanChildren($node, $document);
            $name = self::HEADINGS[$name] ?? $name;
            if (!in_array($name, self::ELEMENTS, true)) {
                // Not allowed (div, span, font, table, …): its content stays in its place; a block
                // (div, p-like) keeps a line break after it
                while ($node->firstChild !== null) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                if (in_array($name, ['div', 'tr', 'table', 'section', 'article', 'header', 'footer', 'center'], true)) {
                    $parent->insertBefore($document->createElement('br'), $node);
                }
                $parent->removeChild($node);
                continue;
            }
            $clean = $name === 'img' ? self::cleanImage($node, $document) : self::cleanElement($node, $name, $document);
            if ($clean === null) {
                $parent->removeChild($node);
                continue;
            }
            $parent->replaceChild($clean, $node);
        }
    }

    /**
     * An image of the image store (see the class comment) with its alternative text and optionally
     * its width; null (removed) for any other address or a file that is not in the store.
     */
    private static function cleanImage(DOMElement $node, DOMDocument $document): ?DOMElement
    {
        $matches = [];
        if (preg_match(self::IMAGE_SRC, trim($node->getAttribute('src')), $matches) !== 1) {
            return null;
        }
        $file = $matches[1] ?? '';
        // (without GLPI, e.g. in unit tests, there is no store to look into: the name is enough)
        if (Appearance::imageDir() !== '' && !is_file(Appearance::imagePath($file))) {
            return null;
        }
        $clean = $document->createElement('img');
        $clean->setAttribute('src', self::IMAGE_PATH . $file);
        // Plain text (no angle brackets, no control characters), always present: alt="" marks an
        // image that only decorates
        $clean->setAttribute('alt', Layout::sanitizeText($node->getAttribute('alt'), self::MAX_ALT));
        // Width in pixels: 1 to 4 digits without a leading zero, at most MAX_IMAGE_WIDTH (the dialog
        // scales it down further to its own width)
        $width = trim($node->getAttribute('width'));
        if (preg_match('/^[1-9][0-9]{0,3}$/D', $width) === 1 && (int) $width <= self::MAX_IMAGE_WIDTH) {
            $clean->setAttribute('width', $width);
        }

        return $clean;
    }

    /**
     * Names of the files of the image store a text refers to (see IMAGE_NAME; any text, also one
     * not cleaned).
     *
     * @return list<string>
     */
    public static function imageNames(string $text): array
    {
        if (!str_contains($text, self::IMAGE_PATH)) {
            return [];
        }
        $matches = [];
        preg_match_all(self::IMAGE_NAME, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Names of the files of the image store the formatted texts of a layout refer to: the "text" of
     * every own link at any depth (sections, user menu, footer, header), read as stored (not cleaned).
     *
     * @return list<string>
     */
    public static function layoutImageNames(mixed $layout): array
    {
        if (!is_array($layout)) {
            return [];
        }
        $names = is_string($layout['text'] ?? null) ? self::imageNames($layout['text']) : [];
        foreach ($layout as $value) {
            if (is_array($value)) {
                array_push($names, ...self::layoutImageNames($value));
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * A raw layout with the images of the formatted texts of its own links renamed: in the "text"
     * of every entry at any depth (as layoutImageNames() finds them), each address of the image
     * store gets the name $rename returns for its name ('' = no name: the image is removed when the
     * text is cleaned, see cleanImage()). See Appearance::renameImages().
     *
     * @param array<mixed>             $layout
     * @param Closure(string): string $rename
     *
     * @return array<mixed>
     */
    public static function renameLayoutImages(array $layout, Closure $rename): array
    {
        if (is_string($layout['text'] ?? null) && str_contains($layout['text'], self::IMAGE_PATH)) {
            $layout['text'] = Cast::string(preg_replace_callback(
                self::IMAGE_NAME,
                static fn(array $match): string => self::IMAGE_PATH . $rename(Cast::string($match[1] ?? '')),
                $layout['text'],
            ));
        }
        foreach ($layout as $key => $value) {
            if (is_array($value)) {
                $layout[$key] = self::renameLayoutImages($value, $rename);
            }
        }

        return $layout;
    }

    /** An allowed element without attributes (a link with its checked address only). */
    private static function cleanElement(DOMElement $node, string $name, DOMDocument $document): DOMElement
    {
        $clean = $document->createElement($name);
        while ($node->firstChild !== null) {
            $clean->appendChild($node->firstChild);
        }
        if ($name === 'a') {
            $url = Layout::sanitizeUrl(trim($node->getAttribute('href')));
            if ($url !== '') {
                $clean->setAttribute('href', $url);
                // Other websites in a new tab, without access to this window
                if (Layout::isExternalUrl($url)) {
                    $clean->setAttribute('target', '_blank');
                    $clean->setAttribute('rel', 'noopener noreferrer');
                }
            }
        }

        return $clean;
    }

    /**
     * The cleaned HTML for the page: links to pages of this GLPI and images of the store ("/…") with
     * GLPI's path in front (GLPI may be installed in a folder, e.g. "/glpi"). (href|src)="/(?!/) =
     * the attribute href or src (group 1) with an address starting with a single "/" (the cleaned
     * HTML has its attributes in double quotes).
     */
    public static function withRootDoc(string $html, string $root_doc): string
    {
        if ($root_doc === '') {
            return $html;
        }

        return Cast::string(preg_replace('~(href|src)="/(?!/)~', '$1="' . str_replace(['\\', '$'], ['\\\\', '\\$'], $root_doc) . '/', $html));
    }
}
