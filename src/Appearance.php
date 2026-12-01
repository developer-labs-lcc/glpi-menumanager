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

namespace GlpiPlugin\Menumanager;

use GdImage;
use Safe\Exceptions\SafeExceptionInterface;
use Transliterator;

use function Safe\base64_decode;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\filesize;
use function Safe\getimagesize;
use function Safe\glob;
use function Safe\iconv;
use function Safe\imagealphablending;
use function Safe\imagecolorat;
use function Safe\imagecopyresampled;
use function Safe\imagecreatefromjpeg;
use function Safe\imagecreatefrompng;
use function Safe\imagecreatefromstring;
use function Safe\imagecreatetruecolor;
use function Safe\imagejpeg;
use function Safe\imagepng;
use function Safe\imagesavealpha;
use function Safe\ini_get;
use function Safe\json_encode;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;
use function Safe\rename;
use function Safe\rmdir;
use function Safe\sha1_file;
use function Safe\touch;
use function Safe\unlink;

/**
 * Appearance of the menus, part of a layout (key "appearance" of the layout, see Layout::sanitize();
 * settings of the editor, tabs "GLPI menu", "User menu", "Extra menu" and "Footer"):
 *
 * - logo: GLPI's logo ("default"), none ("hidden") or an own one ("custom", a PNG file of the
 *   image store, "logo_file"),
 * - background colour of the menu ('' = the one of the user's palette); the text colour follows
 *   it (dark or light, see textColor()),
 * - background image (PNG or JPEG of the image store, "bg_image_file") with a veil
 *   of the menu colour over it (0–75 %), so the entries stay readable,
 * - font size of the menu entries ('' = GLPI's),
 * - whether GLPI's button "Find menu" is shown (the shortcut Ctrl+Alt+G works anyway),
 * - whether GLPI's button "Collapse menu" is shown (only the button: the menu keeps the state the
 *   user chose, and with "fold_sync" the button of the extra menu folds both),
 * - side of the vertical menu: left (GLPI) or right. Only for wide windows (from 992 px, where GLPI
 *   shows the menu as a column) and left-to-right languages (in right-to-left languages GLPI puts
 *   it on the right anyway); users with the menu at the top (preference "horizontal") keep it.
 *
 * Like the rest of the layout it is set for all profiles, for a profile or for the own menu of a
 * user; a layout without one takes it from the next level (own menu → profile → all profiles →
 * GLPI, see LayoutRepository::findAppearance()), so it comes with the versions, the export and
 * copying a layout too. Applied with a stylesheet built from these values (css(), served by
 * Controller\AppearanceController under the address of versionKey()), which
 * overrides GLPI's CSS variables of the menu and the logo.
 *
 * The extra menu (sections shown in an own menu, see panel.js) has the same three settings of its
 * own ("panel_logo", "panel_bg", "panel_font"; own logo "panel_logo_file"): by default everything as in GLPI's menu (logo, colour, image, font size); and its copy of
 * "Find menu" and its button "Collapse menu" can be hidden on their own ("panel_find",
 * "panel_collapse"); its background image: "panel_bg_image" ("none", "custom" = own file
 * "panel_bg_image_file" with "panel_bg_veil", "glpi" = the one of GLPI's menu with its veil). Its logo
 * can also be "glpi": whatever GLPI's menu shows (GLPI's logo, none or the own one).
 *
 * An own logo must be a PNG whose edges are transparent or have the background colour of the menu
 * (checkLogo()): a logo on a white rectangle would look wrong on a coloured menu.
 *
 * Menus shown next to the folded menu (the entries of a section, "flyouts"): "flyout" for GLPI's
 * menu, "panel_flyout" for the extra menu – "menu" (default): in the colour of the menu (its text
 * colour for the text), "glpi": as GLPI shows them (the colours of the menu swapped), "custom":
 * own colour ("flyout_color", "panel_flyout_color"). The default is in menumanager.css and
 * panel.css, so it applies without any setting too.
 *
 * The user menu (top right, GLPI's dropdown) has a background colour ("user_bg": '' = GLPI's
 * white, "glpi" = the colour of GLPI's menu, "panel" = the one of the extra menu, else an own
 * colour), a background image ("user_bg_image": "none", "custom" = own file "user_bg_image_file" with
 * "user_bg_veil", "glpi" / "panel" = the image of GLPI's menu / of the extra menu with its veil)
 * and a font size ("user_font": 0 = GLPI's, -1 = the one of GLPI's menu, -2 = the one of the
 * extra menu, else px); no logo. userLook() resolves "like GLPI's menu" and "like the extra menu".
 *
 * The footer (see Footer) has the same settings as the user menu ("footer_bg": '' = grey, the
 * default of menumanager.css; "footer_bg_image", "footer_bg_veil", "footer_font"; own file
 * "footer_bg_image_file") and its height ("footer_height", px; FOOTER_HEIGHT by default). The
 * header (see Header) likewise ("header_…"; '' = GLPI's light colour of its top bar, the default of
 * menumanager.css; HEADER_HEIGHT by default).
 *
 * Image store: the own logos and background images are files in GLPI_PLUGIN_DOC_DIR/menumanager/
 * images, named "<kind>-<name of the uploaded file>.<png|jpg>" ("logo-company.png",
 * "background-sky.jpg", "text-screenshot-2.png"; see storeImage(), fileSlug(), FILE_NAME_REGEX);
 * files of earlier versions keep their names of the SHA-1 of their content ("<40 hex digits>.png").
 * The settings refer to them by that name; the same image (the same content, whatever its name)
 * used by several layouts or versions is stored once, and files no layout or version refers to any
 * more are removed (collectGarbage()). An import places its files the same way and renames the
 * references of the layouts where a name was taken (importImages(), renameImages()).
 * The images of formatted texts of own links (see HtmlText, storeTextImage()) are files of the same
 * store: a layout refers to them by the address in its texts (layoutFileNames()), and they go with
 * the layout like the images of its appearance (versions, export, import, synchronisation).
 *
 * Own CSS ("css", settings, tab "Expert"; only users who may reset everything set it, see
 * Controller\ConfigController::keepOwnCss()): declarations per part of the menus, key of CSS_PARTS
 * => "property: value;" lines (sanitizeCss()). The selectors come from CSS_PARTS only, never from
 * the request; css() adds the rules after all others, with CSS_PREFIX in front of the selector for
 * a higher specificity. Images of the image store in url() count as used like the other images.
 *
 * Parts (PARTS, partOf()): GLPI's menu, the user menu, the extra menu, the header, the footer and
 * the own CSS each have their own switch "Own appearance for this layout" (one per tab of the
 * settings). "inherit" lists the parts of an own appearance that still come from the next level
 * (empty = all parts are own). Their stored values are the own ones they had before they were
 * switched off (kept to come back when the part is switched on again; GLPI's for layouts saved
 * before), never applied: withInherited() puts in the ones of the next level. Switching one part
 * off never changes another one. A layout with every part switched off has no own appearance at
 * all (Layout::sanitize()), so then nothing is kept.
 *
 * @phpstan-type Settings array{inherit: list<string>, logo: string, bg: string, font: int, side: string, panel_logo: string, panel_bg: string, panel_font: int, find: bool, panel_find: bool, collapse: bool, panel_collapse: bool, bg_image: bool, bg_veil: int, panel_bg_image: string, panel_bg_veil: int, flyout: string, flyout_color: string, panel_flyout: string, panel_flyout_color: string, user_bg: string, user_bg_image: string, user_bg_veil: int, user_font: int, footer_bg: string, footer_bg_image: string, footer_bg_veil: int, footer_font: int, footer_height: int, header_bg: string, header_bg_image: string, header_bg_veil: int, header_font: int, header_height: int, scroll: string, panel_scroll: string, user_scroll: string, footer_scroll: string, header_scroll: string, css: array<string, string>, logo_file: string, panel_logo_file: string, bg_image_file: string, panel_bg_image_file: string, user_bg_image_file: string, footer_bg_image_file: string, header_bg_image_file: string}
 */
final class Appearance
{
    public const LOGO_MODES = ['default', 'hidden', 'custom'];

    /** Logo of the extra menu: also "glpi" = as in GLPI's menu. */
    public const PANEL_LOGO_MODES = ['default', 'hidden', 'custom', 'glpi'];

    /** Background image of the extra menu: none, own image, the one of GLPI's menu. */
    public const PANEL_BG_IMAGE_MODES = ['none', 'custom', 'glpi'];

    /** Background image of the user menu: none, own image, the one of GLPI's menu / of the extra menu. */
    public const USER_BG_IMAGE_MODES = ['none', 'custom', 'glpi', 'panel'];

    /** Font size of the user menu "like GLPI's menu" and "like the extra menu" (user_font). */
    public const FONT_LIKE_GLPI  = -1;
    public const FONT_LIKE_PANEL = -2;

    /** Font size of the footer "like the user menu" (footer_font). */
    public const FONT_LIKE_USER = -3;

    /** Background image of the footer: also "user" = the one of the user menu. */
    public const FOOTER_BG_IMAGE_MODES = ['none', 'custom', 'glpi', 'panel', 'user'];

    /** Height of the header (px): default (about GLPI's top bar), smallest and largest. */
    public const HEADER_HEIGHT     = 48;
    public const HEADER_HEIGHT_MIN = 32;
    public const HEADER_HEIGHT_MAX = 64;

    /** Height of the footer (px): default, smallest and largest. */
    public const FOOTER_HEIGHT     = 40;
    public const FOOTER_HEIGHT_MIN = 24;
    public const FOOTER_HEIGHT_MAX = 64;

    /** Font sizes offered for the menu entries (px); '' = GLPI's. */
    public const FONT_SIZES = [12, 13, 14, 15, 16, 18];

    /** Colour of the menus shown next to the folded menu: the menu colour, as GLPI, own colour. */
    public const FLYOUT_MODES = ['menu', 'glpi', 'custom'];

    /**
     * Scrollbars per part (key prefix => the scrolling parts of it, as selectors): GLPI's menu, the
     * extra menu, the opened user menu and the menus opened from the header and the footer. Each part
     * has one setting "<prefix>scroll" (see scroll()): '' = automatic (derived from its colours in
     * menumanager.css), else "<bar>,<track>,<narrow>" – the colour of the bar ('' = automatic), of
     * the track ('' = transparent) and "1" for narrow scrollbars. One setting per part keeps the
     * settings small. Free (no Pro function).
     */
    public const SCROLL_PARTS = [
        ''        => 'aside.sidebar',
        'panel_'  => '.mm-side-panel',
        'user_'   => '.user-menu .dropdown-menu',
        'footer_' => '.mm-footer .dropdown-menu',
        'header_' => '.mm-header .dropdown-menu',
    ];

    /** Default width of the window (px) from which the extra menu is a column, as in the stylesheets. */
    public const PANEL_WIDTH = 1400;

    /**
     * The stand-in for the column of the extra menu until panel.js has built it (see panel.css): a
     * pseudo-element of GLPI's ".page" while <body> has no "mm-has-side-panel" yet. It gets the own
     * colour, background image and side of the extra menu, so the column does not change when the
     * real one replaces it.
     */
    public const PANEL_PLACEHOLDER = 'body.vertical-layout:not(.mm-has-side-panel) > .page::after';

    /**
     * A stylesheet with another width from which the extra menu is a column: media queries cannot
     * use variables, so the number in the rule "@media (min-width: 1400px)" is replaced.
     */
    public static function withPanelWidth(string $css, int $width): string
    {
        return str_replace('@media (min-width: ' . self::PANEL_WIDTH . 'px)', '@media (min-width: ' . $width . 'px)', $css);
    }

    /** Strength of the menu colour over a background image (%). */
    public const BG_VEILS = [0, 25, 50, 75];

    /** Largest file accepted as a background image (bytes). */
    public const MAX_BG_IMAGE_BYTES = 5 * 1024 * 1024;

    /** A stored background image fits into this box (px; the menu is narrow, the image covers it). */
    public const BG_IMAGE_MAX_WIDTH  = 800;
    public const BG_IMAGE_MAX_HEIGHT = 2400;

    /**
     * An image of a formatted text (see HtmlText) is at most this wide (px; larger ones are scaled
     * down) and this high (only to keep absurd strips out; the dialog scrolls).
     */
    public const TEXT_IMAGE_MAX_WIDTH  = HtmlText::MAX_IMAGE_WIDTH;
    public const TEXT_IMAGE_MAX_HEIGHT = 4800;

    /** Largest file accepted as a logo (bytes). */
    public const MAX_LOGO_BYTES = 2 * 1024 * 1024;

    /**
     * Largest stored image taken over from an imported or synchronised file (bytes). Stored images
     * are written by GD and can be larger than the uploaded file (a background of 800 × 2400 pixels
     * with transparency as PNG: up to about 7.7 MB); the pixel limit (pixelProblem()) is the real
     * guard, this one only keeps absurd files out.
     */
    public const MAX_STORED_IMAGE_BYTES = 16 * 1024 * 1024;

    /**
     * Most images taken over from one imported or synchronised file, and their largest size
     * together (bytes, decoded). Counted while the images are read, so a file with thousands of
     * small images (each one decoded, checked and compared with the store) cannot keep the
     * request busy for minutes or fill the disk; the images beyond are left out (the layouts show
     * none there). A real file has a few logos, backgrounds and images of texts per layout.
     */
    public const MAX_IMPORT_IMAGES = 500;
    public const MAX_IMPORT_IMAGE_BYTES = 48 * 1024 * 1024;

    /**
     * Largest size of the whole image store (bytes). Beyond it no image is taken (upload, import,
     * synchronisation) until unused ones are removed: users who may only arrange their own menu
     * cannot fill the disk, and the backup and exports, which hold all images, stay readable.
     * Real installations use a few MB (logos, backgrounds, images of texts). The export of all
     * layouts and the synchronisation hold all images in memory, so the limit also keeps them
     * within PHP's usual memory limit.
     */
    public const MAX_STORE_BYTES = 50 * 1024 * 1024;

    /**
     * Largest image (in pixels) that is decoded at all, whatever memory PHP has. GD keeps every
     * pixel of a decoded image in memory, so a small file with very many pixels (a "decompression
     * bomb", e.g. 140 KB for 12000 × 12000 pixels) could otherwise exhaust PHP's memory.
     */
    public const MAX_IMAGE_PIXELS = 50_000_000;

    /** Memory GD needs per pixel of a decoded true colour image (bytes, with some reserve). */
    private const BYTES_PER_PIXEL = 5;

    /** The stored logo fits into this box (px); larger images are scaled down. */
    public const LOGO_MAX_WIDTH  = 400;
    public const LOGO_MAX_HEIGHT = 200;

    /** How far (0–441, distance in RGB) an edge pixel may differ from the menu colour. */
    public const COLOR_TOLERANCE = 40;

    /** Sides of the vertical menu. */
    public const SIDES = ['left', 'right'];

    /** The menus with an own background image: GLPI's menu, the extra menu, the user menu, the footer (the first two also with an own logo). */
    public const MENUS = ['glpi', 'panel', 'user', 'footer', 'header'];

    /**
     * Parts of the appearance with their own switch "Own appearance for this layout" (see the class
     * comment): GLPI's menu (the settings without a prefix: "logo", "bg", "side", …), the user menu
     * ("user_…"), the extra menu ("panel_…"), the header ("header_…"), the footer ("footer_…") and the
     * own CSS ("css").
     */
    public const PARTS = ['glpi', 'user', 'panel', 'header', 'footer', 'css'];

    /** The menus with an own logo: GLPI's menu and the extra menu. */
    public const LOGO_MENUS = ['glpi', 'panel'];

    /** Names of the settings of earlier versions in GLPI's configuration (removed on update). */
    public const OLD_CONFIG_KEYS = [
        'appearance_logo', 'appearance_bg', 'appearance_font', 'appearance_side',
        'appearance_panel_logo', 'appearance_panel_bg', 'appearance_panel_font', 'appearance_find',
        'appearance_panel_find', 'appearance_collapse', 'appearance_panel_collapse', 'appearance_bg_image',
        'appearance_bg_veil', 'appearance_panel_bg_image', 'appearance_panel_bg_veil', 'appearance_version',
        'appearance_flyout', 'appearance_flyout_color', 'appearance_panel_flyout', 'appearance_panel_flyout_color',
        'appearance_user_bg', 'appearance_user_bg_image', 'appearance_user_bg_veil', 'appearance_user_font',
        'appearance_footer_bg', 'appearance_footer_bg_image', 'appearance_footer_bg_veil', 'appearance_footer_font', 'appearance_footer_height',
    ];

    /** The image files of the settings: setting => menu ("logo_file" … "footer_bg_image_file"). */
    public const FILE_KEYS = [
        'logo_file'            => 'glpi',
        'panel_logo_file'      => 'panel',
        'bg_image_file'        => 'glpi',
        'panel_bg_image_file'  => 'panel',
        'user_bg_image_file'   => 'user',
        'footer_bg_image_file' => 'footer',
        'header_bg_image_file' => 'header',
    ];

    /** Kinds of images in the store, the first part of their names (see storeImage()). */
    public const FILE_KINDS = ['logo', 'background', 'text'];

    /** Longest name of a file of the image store (characters, with the extension). */
    public const MAX_FILE_NAME = 100;

    /** Longest part of a name taken from the name of the uploaded file (see fileSlug()). */
    public const MAX_FILE_SLUG = 60;

    /**
     * A name of the image store, without delimiters and anchors, so the patterns that find names in
     * addresses (FILE_PATTERN, CSS_URL_PATTERN, HtmlText::IMAGE_SRC and IMAGE_NAME, their copies in
     * editor.js) can take it in. Only non-capturing groups "(?:…)": the group numbers of the
     * patterns around it stay as they are.
     *
     * - (?=[a-z0-9.-]{1,100}(?![a-z0-9.-])): a look-ahead (it matches nothing itself) – the run of
     *   name characters starting here is 1 to MAX_FILE_NAME (100) characters long and not followed
     *   by another name character, so a name is never longer than 100 characters,
     * - then either an old name: 40 hexadecimal digits (the SHA-1 of the content, as earlier
     *   versions named all files; still valid, never renamed),
     * - or a new one: the kind ("logo", "background" or "text", FILE_KINDS), "-" and words of
     *   lowercase letters and digits joined by single "-" ("logo-company-2"; no "-" at the end, no "--"),
     * - "." and the type: "png" or "jpg".
     *
     * There is no "/", "\\" and no dot but the one before the extension: a name can never point
     * outside the directory of the store ("../x" or "a/b.png" never match).
     */
    public const FILE_NAME_REGEX = '(?=[a-z0-9.-]{1,100}(?![a-z0-9.-]))(?:[0-9a-f]{40}|(?:logo|background|text)-[a-z0-9]+(?:-[a-z0-9]+)*)\.(?:png|jpg)';

    /**
     * Name of a file of the image store (see FILE_NAME_REGEX) and nothing else: "^" start, "$" end;
     * modifier "D": "$" really is the end (without it, "$" also matches before a final line break,
     * so "logo-a.png\n" would pass).
     */
    public const FILE_PATTERN = '/^' . self::FILE_NAME_REGEX . '$/D';

    /**
     * An old name of the image store: 40 hexadecimal digits – the SHA-1 of the content – and ".png"
     * or ".jpg" (modifier "D": see FILE_PATTERN). Such a name says what the file holds (see
     * importImages()).
     */
    private const HASH_NAME_PATTERN = '/^[0-9a-f]{40}\.(?:png|jpg)$/D';

    /** Files of the image store younger than this (seconds) are kept even if unused: just uploaded, not saved yet. */
    private const UNUSED_FILE_AGE = 86400;

    /**
     * Parts of the menus that can get own CSS (settings, tab "Expert"): key => selector, from the
     * markup of GLPI 11 and 12 (templates/layout/parts/page_header.html.twig, menu.html.twig,
     * user_header.html.twig) and of the plugin (menumanager.js, panel.js, favorites.js). Grouped by
     * menu in the editor (ConfigController::ownCssParts(), with the descriptions). Selectors without
     * a comma at the top level: CSS_PREFIX goes in front of the whole selector.
     */
    public const CSS_PARTS = [
        // GLPI's menu (ul.navbar-nav[id^="menu_"]: GLPI's main menu, not the user menu)
        'glpi_menu'              => '.sidebar',
        'glpi_logo'              => '.navbar-brand .glpi-logo',
        'glpi_section'           => 'ul.navbar-nav[id^="menu_"] > .nav-item > .nav-link',
        'glpi_section_icon'      => 'ul.navbar-nav[id^="menu_"] > .nav-item > .nav-link > i',
        'glpi_section_active'    => 'ul.navbar-nav[id^="menu_"] > .nav-item > .nav-link.active',
        'glpi_dropdown'          => 'ul.navbar-nav[id^="menu_"] .dropdown-menu',
        'glpi_entry'             => 'ul.navbar-nav[id^="menu_"] .dropdown-item',
        'glpi_entry_icon'        => 'ul.navbar-nav[id^="menu_"] .dropdown-item > i',
        'glpi_entry_active'      => 'ul.navbar-nav[id^="menu_"] .dropdown-item.active',
        // Separators with a name, in all menus (see menumanager.css)
        'glpi_separator_heading' => ':is(.navbar-nav, .mm-footer-menu) .dropdown-item:has(> i.mm-separator-heading)',
        'glpi_find'              => '.trigger-fuzzy:not(.mm-side-panel-find)',
        'glpi_collapse'          => '.sidebar .reduce-menu',
        // (key of the former favorites bar kept, so its own CSS stays: now the groups in the footer)
        'favbar'                 => '.mm-footer-quick',
        // The extra menu (panel.js)
        'panel_menu'             => '.mm-side-panel',
        'panel_logo'             => '.mm-side-panel .mm-side-panel-logo',
        'panel_section'          => '.mm-side-panel-menu > .nav-item > .nav-link',
        'panel_entry'            => '.mm-side-panel-menu .dropdown-item',
        'panel_entry_active'     => '.mm-side-panel-menu .dropdown-item.active',
        'panel_fold'             => '.mm-side-panel-fold',
        // The header (menumanager.js buildBar()) and GLPI's top bar
        'header_bar'             => '.mm-header',
        'header_link'            => '.mm-header .mm-footer-link',
        'header_heading'         => '.mm-header .mm-footer-heading',
        'header_menu'            => '.mm-header .mm-footer-menu',
        'glpi_topbar'            => '.page > header.navbar',
        'breadcrumbs'            => '.breadcrumb-item > a',
        // The footer (menumanager.js buildBar())
        'footer_bar'             => '.mm-footer',
        'footer_link'            => '.mm-footer .mm-footer-link',
        'footer_heading'         => '.mm-footer .mm-footer-heading',
        'footer_separator'       => '.mm-footer .mm-footer-separator',
        'footer_menu'            => '.mm-footer .mm-footer-menu',
        // The user menu (GLPI's dropdown at the top right)
        'user_button'            => '.user-menu .user-menu-dropdown-toggle',
        'user_avatar'            => '.user-menu .avatar',
        // (the list right in GLPI's dropdown, not by ".dropdown-menu-end": menumanager.js takes that
        // class away while the user menu opens to the right in the left half of the header)
        'user_menu'              => '.user-menu > .dropdown > .dropdown-menu',
        'user_heading'           => '.user-menu .dropdown-header',
        'user_entry'             => '.user-menu .dropdown-item',
    ];

    /** Longest own CSS of one part (characters of the cleaned declarations). */
    public const CSS_MAX_LENGTH = 2000;

    /** Most parts with own CSS in one appearance. */
    public const CSS_MAX_PARTS = 40;

    /**
     * Class the editor puts on <body> while it shows own CSS not saved yet (its own <style>
     * "mm-own-css-live", see editor.js): the stored rules (CSS_PREFIX) then step back.
     */
    public const CSS_LIVE_CLASS = 'mm-own-css-live';

    /**
     * In front of the selector of every own rule: "html body" makes it more specific than the rules
     * of GLPI and of the plugin for the same part (no "!important" is added: users write it where
     * they need it); ":not(.mm-own-css-live)" lets the preview of the editor replace them.
     */
    public const CSS_PREFIX = 'html body:not(.' . self::CSS_LIVE_CLASS . ') ';

    /**
     * url() of a file of the image store, the only one allowed in own CSS: "url(", an optional
     * space, an optional quote (group 1, the same one must close it: "\1"), optionally the address
     * of the store – any path of GLPI made of segments "/name" (letters, digits, "_", "~", "-", and
     * dots, but not at the start of a segment: no "/../", no "//", no scheme or host) followed by
     * "/plugins/menumanager/image/" –, then the name (group 2: an old one of 40 hexadecimal digits
     * or a new one such as "background-sky.png", see FILE_NAME_REGEX), optionally the version the
     * plugin adds to the addresses of its images ("?v=" and up to 40 lowercase hexadecimal digits,
     * see imageUrl(); not kept), the closing quote, an optional space and ")". "url" in any case ([uU][rR][lL], the rest is case-sensitive as the
     * names are lowercase). Delimiter "#", as "~" is part of the pattern.
     */
    private const CSS_URL_PATTERN = '#[uU][rR][lL]\( ?(["\']?)(?:(?:/[A-Za-z0-9_~-][A-Za-z0-9_.~-]*)*/plugins/menumanager/image/)?(' . self::FILE_NAME_REGEX . ')(?:\?v=[0-9a-f]{1,40})?\1 ?\)#';

    /**
     * Code that must never be in a declaration of own CSS (property and value, any case): old Internet
     * Explorer expressions ("expression(" with optional spaces), script addresses ("javascript:",
     * "vbscript:"), the behaviours of Internet Explorer and Firefox ("behavior" – "(?<![a-z-])": not
     * as the end of a longer name such as "scroll-behavior" –, "-moz-binding") and the end of a
     * stylesheet ("</style").
     */
    private const CSS_FORBIDDEN = '~expression *\(|javascript *:|vbscript *:|(?<![a-z-])behavior|-moz-binding|</style~i';

    /**
     * Functions that load an address (any case): url() is checked on its own (CSS_URL_PATTERN);
     * image(), image-set() (also -webkit-image-set()), cross-fade(), element(), src() and paint()
     * take addresses or other content and are never allowed.
     */
    private const CSS_LOADING = '~(?:url|image|image-set|cross-fade|element|src|paint) ?\(~i';

    /**
     * The settings of GLPI itself (nothing changed).
     *
     * @return Settings
     */
    public static function defaults(): array
    {
        return self::sanitize([]);
    }

    /**
     * The part (PARTS) a setting belongs to: "css", else the word before the first "_" if it names a
     * menu ("panel_bg" → "panel", "footer_height" → "footer"), else GLPI's menu ("bg_image",
     * "logo_file", "flyout_color", …).
     */
    public static function partOf(string $key): string
    {
        if ($key === 'css') {
            return 'css';
        }
        $prefix = strstr($key, '_', true);

        return in_array($prefix, ['user', 'panel', 'header', 'footer'], true) ? $prefix : 'glpi';
    }

    /**
     * The appearance $own (an own appearance, possibly with parts it inherits; null = none at all,
     * everything inherited) completed with the parts it inherits from $inherited – the appearance
     * of the next level, already completed (see LayoutRepository::findAppearance()); null = GLPI's.
     * The result inherits nothing ("inherit" empty).
     *
     * @param array<mixed>|null $own
     * @param array<mixed>|null $inherited
     *
     * @return Settings
     */
    public static function withInherited(?array $own, ?array $inherited): array
    {
        $base = self::sanitize($inherited ?? []);
        if ($own === null) {
            $base['inherit'] = [];

            return $base;
        }
        $settings = self::sanitize($own);
        foreach (array_keys($settings) as $key) {
            if ($key !== 'inherit' && in_array(self::partOf($key), $settings['inherit'], true)) {
                $settings[$key] = $base[$key];
            }
        }
        $settings['inherit'] = [];

        /** @var Settings $settings (the same keys, values of two cleaned settings) */
        return $settings;
    }

    /**
     * @return Settings
     */
    public static function sanitize(mixed $values): array
    {
        $values = Cast::array($values);
        $logo = in_array($values['logo'] ?? null, self::LOGO_MODES, true) ? Cast::string($values['logo']) : 'default';
        $font = Cast::int($values['font'] ?? 0);
        // Extra menu: logo and background image as in GLPI's menu by default
        $panel_logo = in_array($values['panel_logo'] ?? null, self::PANEL_LOGO_MODES, true) ? Cast::string($values['panel_logo']) : 'glpi';
        // Background image of the extra menu: one of its modes; true or 1 (on/off as for GLPI's
        // menu) means an own image, false or 0 none, anything else as in GLPI's menu
        $panel_bg_image = $values['panel_bg_image'] ?? 'glpi';
        if (!in_array($panel_bg_image, self::PANEL_BG_IMAGE_MODES, true)) {
            $panel_bg_image = match (true) {
                in_array($panel_bg_image, [true, 1, '1'], true)  => 'custom',
                in_array($panel_bg_image, [false, 0, '0'], true) => 'none',
                default                                           => 'glpi',
            };
        }
        $panel_font = Cast::int($values['panel_font'] ?? 0);

        // The parts that come from the next level: known names only (strings: array_intersect() compares
        // them as text), in the order of PARTS
        $inherit = array_values(array_intersect(self::PARTS, array_filter(Cast::array($values['inherit'] ?? null), is_string(...))));

        $settings = [
            'inherit' => $inherit,
            'logo'    => $logo,
            'bg'      => self::color($values['bg'] ?? ''),
            'font'    => in_array($font, self::FONT_SIZES, true) ? $font : 0,
            'side'    => in_array($values['side'] ?? null, self::SIDES, true) ? Cast::string($values['side']) : 'left',
            'panel_logo' => $panel_logo,
            'panel_bg'   => self::color($values['panel_bg'] ?? ''),
            'panel_font' => in_array($panel_font, self::FONT_SIZES, true) ? $panel_font : 0,
            // "Find menu" shown unless switched off (missing = shown)
            'find'       => Cast::bool($values['find'] ?? true),
            'panel_find' => Cast::bool($values['panel_find'] ?? true),
            // "Collapse menu" likewise
            'collapse'       => Cast::bool($values['collapse'] ?? true),
            'panel_collapse' => Cast::bool($values['panel_collapse'] ?? true),
            // Own background image (off by default) and the veil of the menu colour over it
            'bg_image'       => Cast::bool($values['bg_image'] ?? false),
            'bg_veil'        => self::veil($values['bg_veil'] ?? 50),
            'panel_bg_image' => Cast::string($panel_bg_image),
            'panel_bg_veil'  => self::veil($values['panel_bg_veil'] ?? 50),
            // Menus next to the folded menu: in the colour of the menu unless set otherwise; an
            // own colour without a valid colour falls back to the colour of the menu
            'flyout'             => self::flyoutMode($values['flyout'] ?? 'menu', $values['flyout_color'] ?? ''),
            'flyout_color'       => self::color($values['flyout_color'] ?? ''),
            'panel_flyout'       => self::flyoutMode($values['panel_flyout'] ?? 'menu', $values['panel_flyout_color'] ?? ''),
            'panel_flyout_color' => self::color($values['panel_flyout_color'] ?? ''),
            // "glpi" / "panel" = the colour of GLPI's menu / of the extra menu, else an own colour
            // or '' (GLPI's white)
            'user_bg'            => in_array($values['user_bg'] ?? '', ['glpi', 'panel'], true) ? Cast::string($values['user_bg']) : self::color($values['user_bg'] ?? ''),
            'user_bg_image'      => self::userBgImageMode($values['user_bg_image'] ?? 'none'),
            'user_bg_veil'       => self::veil($values['user_bg_veil'] ?? 50),
            'user_font'          => in_array(Cast::int($values['user_font'] ?? 0), [...self::FONT_SIZES, self::FONT_LIKE_GLPI, self::FONT_LIKE_PANEL], true) ? Cast::int($values['user_font']) : 0,
            // The footer: the same choices as the user menu ('' = grey, the default), its height
            // … also "user" = like the user menu (colour, image, font size -3)
            'footer_bg'          => in_array($values['footer_bg'] ?? '', ['glpi', 'panel', 'user'], true) ? Cast::string($values['footer_bg']) : self::color($values['footer_bg'] ?? ''),
            'footer_bg_image'    => ($values['footer_bg_image'] ?? null) === 'user' ? 'user' : self::userBgImageMode($values['footer_bg_image'] ?? 'none'),
            'footer_bg_veil'     => self::veil($values['footer_bg_veil'] ?? 50),
            'footer_font'        => in_array(Cast::int($values['footer_font'] ?? 0), [...self::FONT_SIZES, self::FONT_LIKE_GLPI, self::FONT_LIKE_PANEL, self::FONT_LIKE_USER], true) ? Cast::int($values['footer_font']) : 0,
            'footer_height'      => self::footerHeight($values['footer_height'] ?? self::FOOTER_HEIGHT),
            // The header: the same choices as the footer ('' = GLPI's light colour, the default)
            'header_bg'          => in_array($values['header_bg'] ?? '', ['glpi', 'panel', 'user'], true) ? Cast::string($values['header_bg']) : self::color($values['header_bg'] ?? ''),
            'header_bg_image'    => ($values['header_bg_image'] ?? null) === 'user' ? 'user' : self::userBgImageMode($values['header_bg_image'] ?? 'none'),
            'header_bg_veil'     => self::veil($values['header_bg_veil'] ?? 50),
            'header_font'        => in_array(Cast::int($values['header_font'] ?? 0), [...self::FONT_SIZES, self::FONT_LIKE_GLPI, self::FONT_LIKE_PANEL, self::FONT_LIKE_USER], true) ? Cast::int($values['header_font']) : 0,
            'header_height'      => self::footerHeight($values['header_height'] ?? self::HEADER_HEIGHT, self::HEADER_HEIGHT, self::HEADER_HEIGHT_MIN, self::HEADER_HEIGHT_MAX),
            // Scrollbars of each part (SCROLL_PARTS, see scroll())
            'scroll'        => self::scroll($values['scroll'] ?? ''),
            'panel_scroll'  => self::scroll($values['panel_scroll'] ?? ''),
            'user_scroll'   => self::scroll($values['user_scroll'] ?? ''),
            'footer_scroll' => self::scroll($values['footer_scroll'] ?? ''),
            'header_scroll' => self::scroll($values['header_scroll'] ?? ''),
            // Own CSS per part (tab "Expert"): only declarations, see sanitizeCss()
            'css'                => self::sanitizeCss($values['css'] ?? []),
        ];
        // The image files: names of the image store whose file exists; an own logo or image without
        // its file is none (e.g. a layout imported without its images)
        foreach (array_keys(self::FILE_KEYS) as $key) {
            $settings[$key] = self::fileName($values[$key] ?? '');
        }
        if ($settings['logo'] === 'custom' && $settings['logo_file'] === '') {
            $settings['logo'] = 'default';
        }
        if ($settings['panel_logo'] === 'custom' && $settings['panel_logo_file'] === '') {
            $settings['panel_logo'] = 'glpi';
        }
        if ($settings['bg_image'] && $settings['bg_image_file'] === '') {
            $settings['bg_image'] = false;
        }
        foreach (['panel', 'user', 'footer', 'header'] as $menu) {
            if ($settings[$menu . '_bg_image'] === 'custom' && $settings[$menu . '_bg_image_file'] === '') {
                $settings[$menu . '_bg_image'] = 'none';
            }
        }
        // Files of modes not chosen are not kept (they would keep unused files in the store)
        $used = [
            'logo_file'            => $settings['logo'] === 'custom',
            'panel_logo_file'      => $settings['panel_logo'] === 'custom',
            'bg_image_file'        => $settings['bg_image'],
            'panel_bg_image_file'  => $settings['panel_bg_image'] === 'custom',
            'user_bg_image_file'   => $settings['user_bg_image'] === 'custom',
            'footer_bg_image_file' => $settings['footer_bg_image'] === 'custom',
            'header_bg_image_file' => $settings['header_bg_image'] === 'custom',
        ];
        foreach ($used as $key => $in_use) {
            if (!$in_use) {
                $settings[$key] = '';
            }
        }
        // The parts that are inherited keep their own values (switched off in the editor, they come
        // back when the part is switched on again, also after saving); they are never applied:
        // withInherited() puts in the ones of the next level for every inherited part, and every
        // place that shows the appearance goes through it (LayoutRepository::findAppearance())

        /** @var Settings $settings (each value of the same key of GLPI's settings) */
        return $settings;
    }

    /**
     * Own CSS (see the class comment): only keys of CSS_PARTS whose text has declarations left after
     * cleaning (sanitizeDeclarations()), at most CSS_MAX_PARTS, in the order of CSS_PARTS (so the
     * same CSS always gives the same settings, e.g. for versionKey()).
     *
     * @return array<string, string>
     */
    public static function sanitizeCss(mixed $value): array
    {
        $parts = [];
        foreach (Cast::array($value) as $key => $text) {
            if (!is_string($key) || !isset(self::CSS_PARTS[$key]) || !is_string($text)) {
                continue;
            }
            $clean = self::sanitizeDeclarations($text);
            if ($clean !== '') {
                $parts[$key] = $clean;
            }
        }
        // In the order of the catalog: its keys with the cleaned texts, the first CSS_MAX_PARTS
        $ordered = [];
        foreach (array_keys(self::CSS_PARTS) as $key) {
            if (isset($parts[$key]) && count($ordered) < self::CSS_MAX_PARTS) {
                $ordered[$key] = $parts[$key];
            }
        }

        return $ordered;
    }

    /**
     * The declarations of a text of own CSS that are allowed, one "property: value;" per line, at
     * most CSS_MAX_LENGTH characters (declarations that do not fit any more are left out). Comments
     * are removed; anything else than declarations (selectors, braces, @rules) makes the declaration
     * it is in invalid, so it is left out. The same rules are in editor.js (cleanDeclarations()), so
     * the editor shows what is saved.
     */
    public static function sanitizeDeclarations(string $text): string
    {
        // Not UTF-8: nothing (it could not be stored as JSON)
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        // Only the start of a very long text: more could never fit
        $text = mb_substr($text, 0, self::CSS_MAX_LENGTH * 4);
        // Comments: "/*", anything (also line breaks: "s"), up to the next "*/" or the end of the
        // text ("\z"); ".*?" takes as little as possible, so each comment ends at its own "*/"
        $text = Cast::string(preg_replace('~/\*.*?(?:\*/|\z)~s', '', $text));
        $lines  = [];
        $length = 0;
        foreach (explode(';', $text) as $piece) {
            $declaration = self::cssDeclaration($piece);
            if ($declaration === '') {
                continue;
            }
            // (one character more for the line break before it)
            $added = mb_strlen($declaration) + ($lines === [] ? 0 : 1);
            if ($length + $added > self::CSS_MAX_LENGTH) {
                break;
            }
            $lines[] = $declaration;
            $length += $added;
        }

        return implode("\n", $lines);
    }

    /**
     * One declaration "property: value" (without its ";") cleaned to "property: value;", or '' if
     * it is not allowed: the property a CSS name, the value without characters or code that could
     * leave the declaration, load something or run code (see cssValue()).
     */
    private static function cssDeclaration(string $piece): string
    {
        // Runs of white space (space, tab, line breaks, vertical tab \x0B, form feed \f) become one
        // space; then without spaces at the ends
        $piece = trim(Cast::string(preg_replace('/[\t\n\x0B\f\r ]+/', ' ', $piece)), ' ');
        $colon = strpos($piece, ':');
        if ($colon === false) {
            return '';
        }
        $property = strtolower(trim(substr($piece, 0, $colon), ' '));
        // Property: an optional "-" (vendor prefix such as "-webkit-…"), a letter, then letters,
        // digits and "-" – e.g. "color", "border-radius", "-webkit-line-clamp" (no custom properties "--x")
        if (preg_match('/^-?[a-z][a-z0-9-]*$/D', $property) !== 1) {
            return '';
        }
        $value = self::cssValue(trim(substr($piece, $colon + 1), ' '));
        $declaration = $property . ': ' . $value . ';';
        // Forbidden code also across property and value (e.g. the property "javascript" before ": …")
        if ($value === '' || preg_match(self::CSS_FORBIDDEN, $declaration) === 1) {
            return '';
        }

        return $declaration;
    }

    /**
     * A value of own CSS, '' if not allowed: no control characters, "{", "}", "<", ">", ";", "\"
     * (escapes could hide anything) or "@"; url() only for a file of the image store
     * (CSS_URL_PATTERN, written as url("/plugins/menumanager/image/<name>"), GLPI's path is put in
     * front for the page) and no other function loading something (CSS_LOADING); quotes only in
     * pairs (a lone quote would start a string running past the declaration). CSS_FORBIDDEN is
     * checked for the whole declaration (cssDeclaration()).
     */
    private static function cssValue(string $value): string
    {
        // [\x00-\x1F\x7F]: control characters; then the characters listed above ("\\\\" in PHP is
        // one backslash in the pattern, which matches one backslash)
        if ($value === '' || preg_match('/[\x00-\x1F\x7F{}<>;\\\\@]/', $value) === 1) {
            return '';
        }
        // The value without the allowed url(): nothing else may load anything …
        $rest = Cast::string(preg_replace(self::CSS_URL_PATTERN, 'x', $value));
        if (preg_match(self::CSS_LOADING, $rest) === 1) {
            return '';
        }
        // … and without strings ("…" or '…', no quote of the same kind inside) no quote may be left
        $unquoted = Cast::string(preg_replace('/"[^"]*"|\'[^\']*\'/', '', $rest));
        if (str_contains($unquoted, '"') || str_contains($unquoted, "'")) {
            return '';
        }

        // Every allowed url() in one form: the address of the store without GLPI's path ("$2": the name)
        return Cast::string(preg_replace(self::CSS_URL_PATTERN, 'url("' . HtmlText::IMAGE_PATH . '$2")', $value));
    }

    /**
     * Names of the files of the image store in own CSS ("css" of raw settings, not cleaned).
     *
     * @return list<string>
     */
    public static function cssFileNames(mixed $css): array
    {
        $names = [];
        foreach (Cast::array($css) as $text) {
            if (is_string($text) && preg_match_all(self::CSS_URL_PATTERN, $text, $matches) > 0) {
                array_push($names, ...$matches[2]);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The rules of the own CSS (see the class comment): CSS_PREFIX and the selector of the part,
     * its declarations, with GLPI's path ($root_doc) in front of the addresses of the image store
     * and the version of each file after them (as imageUrl(), so a file replaced under the same
     * name is loaded again).
     *
     * @param array<string, string> $css cleaned (sanitizeCss())
     *
     * @return list<string>
     */
    public static function ownCssRules(array $css, string $root_doc = ''): array
    {
        $rules = [];
        foreach ($css as $key => $declarations) {
            $selector = self::CSS_PARTS[$key] ?? '';
            if ($selector === '' || $declarations === '') {
                continue;
            }
            // Each url("/plugins/menumanager/image/<name>") as sanitizeCss() writes it (group 1: the
            // name, see FILE_NAME_REGEX): GLPI's path in front, escaped for a CSS string (only
            // characters of a URL path are in it anyway), and "?v=<version>" behind it if the file exists
            $body = Cast::string(preg_replace_callback(
                '~url\("' . preg_quote(HtmlText::IMAGE_PATH, '~') . '(' . self::FILE_NAME_REGEX . ')"\)~',
                static function (array $match) use ($root_doc): string {
                    $name    = Cast::string($match[1] ?? '');
                    $version = self::isHashName($name) ? '' : self::imageVersion($name);

                    return 'url("' . addcslashes($root_doc, '"\\') . HtmlText::IMAGE_PATH . $name . ($version !== '' ? '?v=' . $version : '') . '")';
                },
                $declarations,
            ));
            $rules[] = self::CSS_PREFIX . $selector . " {\n    " . str_replace("\n", "\n    ", $body) . "\n}";
        }

        return $rules;
    }

    /** A name of the image store whose file exists, else ''. */
    private static function fileName(mixed $value): string
    {
        $name = is_string($value) ? $value : '';

        return preg_match(self::FILE_PATTERN, $name) === 1 && self::imageDir() !== '' && is_file(self::imagePath($name)) ? $name : '';
    }

    /**
     * Height of the footer (px) between FOOTER_HEIGHT_MIN and FOOTER_HEIGHT_MAX (of the header:
     * the limits given); anything that is not a number gives the default.
     */
    private static function footerHeight(mixed $value, int $default = self::FOOTER_HEIGHT, int $min = self::FOOTER_HEIGHT_MIN, int $max = self::FOOTER_HEIGHT_MAX): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    /**
     * Mode of the background image of the user menu and the footer; also the switch stored before
     * ("1" = own image, "0" = none).
     */
    private static function userBgImageMode(mixed $value): string
    {
        if (in_array($value, self::USER_BG_IMAGE_MODES, true)) {
            return Cast::string($value);
        }

        return in_array($value, [true, 1, '1'], true) ? 'custom' : 'none';
    }

    /** A mode of FLYOUT_MODES ("custom" only with a colour), else "menu". */
    private static function flyoutMode(mixed $mode, mixed $color): string
    {
        if (!in_array($mode, self::FLYOUT_MODES, true) || ($mode === 'custom' && self::color($color) === '')) {
            return 'menu';
        }

        return Cast::string($mode);
    }

    /**
     * The settings that apply to the logged-in user: the appearance of the layout that applies to
     * them (own menu, profile, all profiles; while a layout of the editor is shown, that one), else
     * GLPI's (see MenuHook::getEffectiveAppearance()).
     *
     * @return Settings
     */
    public static function effective(): array
    {
        return self::sanitize(MenuHook::getEffectiveAppearance() ?? []);
    }

    /**
     * Key of the settings for the address of the stylesheet: it changes with every change of the
     * settings that apply (the browsers keep the stylesheet for a year under its address).
     */
    public static function versionKey(): string
    {
        // (with the addresses of its images, also those in the own CSS: they carry the versions of
        // the files, so an image replaced under the same name also gives the stylesheet a new address)
        $effective = self::effective();

        return substr(md5(json_encode($effective) . json_encode(self::urls($effective)) . json_encode(self::ownCssRules($effective['css']))), 0, 16);
    }

    /**
     * Addresses of the image files of the settings ('' without): "logo", "panel_logo", "bg_image",
     * "panel_bg_image", "user_bg_image", "footer_bg_image", "header_bg_image".
     *
     * @param Settings $settings
     *
     * @return array{logo: string, panel_logo: string, bg_image: string, panel_bg_image: string, user_bg_image: string, footer_bg_image: string, header_bg_image: string}
     */
    public static function urls(array $settings): array
    {
        $url = static fn(string $name): string => $name !== '' ? self::imageUrl($name) : '';

        return [
            'logo'            => $url($settings['logo_file']),
            'panel_logo'      => $url($settings['panel_logo_file']),
            'bg_image'        => $url($settings['bg_image_file']),
            'panel_bg_image'  => $url($settings['panel_bg_image_file']),
            'user_bg_image'   => $url($settings['user_bg_image_file']),
            'footer_bg_image' => $url($settings['footer_bg_image_file']),
            'header_bg_image' => $url($settings['header_bg_image_file']),
        ];
    }

    /**
     * Address of a file of the image store. A readable name ("logo-…") may later hold another image,
     * so it gets the version of its file ("?v=", imageVersion()): with it the browser keeps the
     * image for good (see Controller\AppearanceController::image()) and shows a background image at
     * once on the next page instead of asking the server again; another image gets another address.
     * An old name (the SHA-1 of the content) needs none.
     */
    public static function imageUrl(string $name): string
    {
        $url     = Asset::rootDoc() . '/plugins/menumanager/image/' . rawurlencode($name);
        $version = self::isHashName($name) ? '' : self::imageVersion($name);

        return $version !== '' ? $url . '?v=' . $version : $url;
    }

    /**
     * Version of a file of the image store: 10 hexadecimal digits from its time and size (cheap, no
     * reading of the file; a new upload or a restored backup changes them) – '' if it does not exist.
     */
    public static function imageVersion(string $name): string
    {
        $path = self::imagePath($name);
        if (!self::isFileName($name) || !is_file($path)) {
            return '';
        }
        clearstatcache(true, $path);

        return substr(md5(filemtime($path) . '-' . filesize($path)), 0, 10);
    }

    /**
     * The stylesheet of these settings (with the addresses of their images).
     *
     * @param Settings $settings
     */
    public static function stylesheet(array $settings): string
    {
        $urls = self::urls($settings);

        return self::css($settings, $urls['logo'], $urls['panel_logo'], $urls['bg_image'], $urls['panel_bg_image'], $urls['user_bg_image'], $urls['footer_bg_image'], $urls['header_bg_image'], Asset::rootDoc());
    }

    /**
     * Whether anything differs from GLPI (otherwise no stylesheet is added).
     *
     * @param Settings $settings
     */
    public static function isCustomized(array $settings): bool
    {
        return $settings['logo'] !== 'default' || $settings['bg'] !== '' || $settings['font'] > 0 || $settings['side'] === 'right'
            || $settings['panel_logo'] !== 'glpi' || $settings['panel_bg'] !== '' || $settings['panel_font'] > 0
            || !$settings['find'] || !$settings['panel_find'] || !$settings['collapse'] || !$settings['panel_collapse']
            || $settings['bg_image'] || !in_array($settings['panel_bg_image'], ['glpi', 'none'], true)
            || $settings['flyout'] !== 'menu' || $settings['panel_flyout'] !== 'menu'
            || $settings['user_bg'] !== '' || $settings['user_bg_image'] !== 'none' || $settings['user_font'] !== 0
            || $settings['footer_bg'] !== '' || $settings['footer_bg_image'] !== 'none' || $settings['footer_font'] !== 0 || $settings['footer_height'] !== self::FOOTER_HEIGHT
            || $settings['header_bg'] !== '' || $settings['header_bg_image'] !== 'none' || $settings['header_font'] !== 0 || $settings['header_height'] !== self::HEADER_HEIGHT
            || $settings['css'] !== [] || self::hasOwnScrollbars($settings);
    }

    /**
     * The scrollbars of a part as stored (see SCROLL_PARTS): '' for automatic ones, else
     * "<bar>,<track>,<narrow>" with valid colours only ("#rrggbb" or '') and "1" or "0"; a track
     * colour without a bar colour is dropped (automatic bar on a transparent track).
     */
    private static function scroll(mixed $value): string
    {
        [$thumb, $track, $thin] = self::parseScroll(Cast::string($value));
        if ($thumb === '' && !$thin) {
            return '';
        }

        return $thumb . ',' . ($thumb !== '' ? $track : '') . ',' . ($thin ? '1' : '0');
    }

    /**
     * The parts of a stored scrollbar setting (see scroll()): colour of the bar ('' = automatic),
     * colour of the track ('' = transparent), narrow.
     *
     * @return array{string, string, bool}
     */
    public static function parseScroll(string $value): array
    {
        $parts = explode(',', $value) + ['', '', ''];

        return [self::color($parts[0]), self::color($parts[1]), $parts[2] === '1'];
    }

    /**
     * Whether a part has own scrollbars (own colours or narrow ones; automatic ones come from
     * menumanager.css for everybody).
     *
     * @param Settings $settings
     */
    private static function hasOwnScrollbars(array $settings): bool
    {
        return $settings['scroll'] !== '' || $settings['panel_scroll'] !== '' || $settings['user_scroll'] !== ''
            || $settings['footer_scroll'] !== '' || $settings['header_scroll'] !== '';
    }

    /**
     * Rules for the scrollbars with own colours or narrow ones (see SCROLL_PARTS): "scrollbar-color"
     * and "scrollbar-width" (Firefox, Chromium 121+; "scrollbar-color" is inherited, so it reaches every
     * scrolling element inside the part, "scrollbar-width" is not and is set on them too), and the
     * "::-webkit-scrollbar" pseudo-elements for Safari and older Chromium (newer ones ignore them once
     * "scrollbar-color" is set). Automatic colours of a narrow part: as in menumanager.css.
     *
     * @param Settings $settings
     *
     * @return list<string>
     */
    private static function scrollbarCss(array $settings): array
    {
        $rules = [];
        $stored = ['' => $settings['scroll'], 'panel_' => $settings['panel_scroll'], 'user_' => $settings['user_scroll'], 'footer_' => $settings['footer_scroll'], 'header_' => $settings['header_scroll']];
        foreach (self::SCROLL_PARTS as $prefix => $selector) {
            [$own_thumb, $own_track, $thin] = self::parseScroll($stored[$prefix]);
            if ($own_thumb === '' && !$thin) {
                continue;
            }
            // (automatic: the text colour of the part, faded – lighter on dark, darker on light colours)
            $thumb = $own_thumb !== '' ? $own_thumb : 'color-mix(in srgb, currentColor 35%, transparent)';
            $track = $own_track !== '' ? $own_track : 'transparent';
            $both  = $selector . ', ' . $selector . ' *';
            $rules[] = $selector . " {
    scrollbar-color: " . $thumb . ' ' . $track . " !important;
}";
            if ($thin) {
                $rules[] = $both . " {
    scrollbar-width: thin !important;
}";
            }
            $rules[] = $selector . '::-webkit-scrollbar, ' . $selector . " ::-webkit-scrollbar {
    width: " . ($thin ? '6px' : '10px') . ";
    height: " . ($thin ? '6px' : '10px') . ";
}";
            $rules[] = $selector . '::-webkit-scrollbar-thumb, ' . $selector . " ::-webkit-scrollbar-thumb {
    background-color: " . $thumb . ";
    border-radius: 999px;
}";
            $rules[] = $selector . '::-webkit-scrollbar-track, ' . $selector . " ::-webkit-scrollbar-track {
    background-color: " . $track . ";
}";
        }

        return $rules;
    }

    /**
     * A veil strength of BG_VEILS (the nearest allowed value is not guessed: unknown = 50).
     */
    private static function veil(mixed $value): int
    {
        $veil = Cast::int($value);

        return in_array($veil, self::BG_VEILS, true) ? $veil : 50;
    }

    /**
     * A colour "#rrggbb" (lowercase), or ''.
     */
    public static function color(mixed $value): string
    {
        $value = strtolower(trim(Cast::string($value)));

        // ^#[0-9a-f]{6}$ = "#" and six hexadecimal digits
        return preg_match('/^#[0-9a-f]{6}$/D', $value) === 1 ? $value : '';
    }

    /**
     * Address of GLPI's logo file that fits a background (white or black; $reduced: the "G" of the
     * folded menu). Absolute: GLPI's variables with these logos hold addresses relative to GLPI's
     * stylesheets, which would be wrong in the stylesheet of the plugin.
     */
    public static function glpiLogoUrl(string $background, bool $reduced = false): string
    {
        $root_doc = Asset::rootDoc();

        return $root_doc . '/pics/logos/logo-' . ($reduced ? 'G' : 'GLPI') . '-100-' . (self::logoVariant($background) === 'dark' ? 'black' : 'white') . '.png';
    }

    /**
     * Variant of GLPI's logo for a background: "dark" (black logo) on light backgrounds, else
     * "light" (white logo) – GLPI's variables --glpi-logo-dark / --glpi-logo-light.
     */
    public static function logoVariant(string $background): string
    {
        return self::textColor($background) === '#1f2937' ? 'dark' : 'light';
    }

    /**
     * Text colour for a background: dark on light backgrounds, light on dark ones (relative
     * luminance after WCAG, threshold where both give the same contrast).
     */
    public static function textColor(string $background): string
    {
        return self::luminance($background) > 0.179 ? '#1f2937' : '#f4f6fa';
    }

    /**
     * How a menu looks with the settings, for the preview of the editor ("glpi" or "panel"; the
     * extra menu with what it takes from GLPI's menu):
     *
     * - bg / fg: own background and text colour ('' = the colours of the user's palette),
     * - logo: address of the logo, '' = none, "palette" = GLPI's logo in the variant that fits the
     *   colour of the palette (only the browser knows it),
     * - image / veil: address of the background image ('' = none) and the share of the menu colour
     *   over it (%),
     * - font: font size of the entries (px, 0 = GLPI's), find / collapse: buttons shown.
     *
     * @param Settings $settings
     *
     * - scroll: "scrollbar-color" with own colours ('' = automatic), thin: narrow scrollbars.
     *
     * @return array{bg: string, fg: string, logo: string, image: string, veil: int, font: int, find: bool, collapse: bool, scroll: string, thin: bool}
     */
    public static function look(array $settings, string $menu, string $logo_url, string $panel_logo_url, string $bg_image_url, string $panel_bg_image_url): array
    {
        $panel = $menu === 'panel';
        $scroll = self::parseScroll($panel ? $settings['panel_scroll'] : $settings['scroll']);
        // The extra menu with the image of GLPI's menu looks like GLPI's menu (see panelCss())
        $glpi_image = $panel && $settings['panel_bg_image'] === 'glpi' && $settings['bg_image'];
        $bg    = $panel && $settings['panel_bg'] !== '' && !$glpi_image ? $settings['panel_bg'] : $settings['bg'];
        // Logo: the mode of this menu ("glpi" = the one of GLPI's menu) and its own file
        $mode     = $panel ? ($settings['panel_logo'] === 'glpi' ? $settings['logo'] : $settings['panel_logo']) : $settings['logo'];
        $own_logo = $panel && $settings['panel_logo'] !== 'glpi' ? $panel_logo_url : $logo_url;
        $logo = match ($mode) {
            'hidden' => '',
            'custom' => $own_logo,
            default  => $bg !== '' ? self::glpiLogoUrl($bg) : 'palette',
        };
        // Background image: own one, the one of GLPI's menu, or none
        [$image, $veil] = match (true) {
            !$panel && $settings['bg_image']                                    => [$bg_image_url, $settings['bg_veil']],
            $panel && $settings['panel_bg_image'] === 'custom'                  => [$panel_bg_image_url, $settings['panel_bg_veil']],
            $panel && $settings['panel_bg_image'] === 'glpi' && $settings['bg_image'] => [$bg_image_url, $settings['bg_veil']],
            default                                                             => ['', 0],
        };

        return [
            'bg'       => $bg,
            'fg'       => $bg !== '' ? self::textColor($bg) : '',
            'logo'     => $logo,
            'image'    => $image,
            'veil'     => $veil,
            'font'     => $panel && $settings['panel_font'] > 0 ? $settings['panel_font'] : $settings['font'],
            'find'     => $panel ? $settings['panel_find'] : $settings['find'],
            'collapse' => $panel ? $settings['panel_collapse'] : $settings['collapse'],
            // (scrollbars: see scrollbarCss())
            'scroll'   => $scroll[0] !== '' ? $scroll[0] . ' ' . ($scroll[1] !== '' ? $scroll[1] : 'transparent') : '',
            'thin'     => $scroll[2],
        ];
    }

    /**
     * The stylesheet for the settings (empty if nothing is customized). $logo_url and
     * $panel_logo_url: addresses of the own logos of GLPI's menu and of the extra menu;
     * $bg_image_url and $panel_bg_image_url: addresses of their background images; $root_doc: GLPI's
     * path, for the images of the store in the own CSS.
     *
     * @param Settings $settings
     */
    public static function css(array $settings, string $logo_url, string $panel_logo_url = '', string $bg_image_url = '', string $panel_bg_image_url = '', string $user_bg_image_url = '', string $footer_bg_image_url = '', string $header_bg_image_url = '', string $root_doc = ''): string
    {
        $rules = [];
        // GLPI's variables are set on :root, by the palettes on :root[data-glpi-theme="…"];
        // "!important" makes these values win over both.
        $variables = [];
        if ($settings['bg'] !== '') {
            $text = self::textColor($settings['bg']);
            $variables[] = '--glpi-mainmenu-bg: ' . $settings['bg'] . ' !important;';
            $variables[] = '--glpi-mainmenu-fg: ' . $text . ' !important;';
            $variables[] = '--glpi-mainmenu-fg-muted: ' . $text . '99 !important;';
            $variables[] = '--glpi-mainmenu-active-bg: color-mix(in srgb, ' . $settings['bg'] . ', ' . ($text === '#1f2937' ? 'black 12%' : 'white 45%') . ') !important;';
        }
        if ($variables !== []) {
            $rules[] = ':root, :root[data-glpi-theme] {' . "\n    " . implode("\n    ", $variables) . "\n}";
        }
        if ($settings['bg'] !== '') {
            // GLPI marks the current entry and the entry under the mouse with the accent colour of
            // the user's palette (--tblr-primary), which may be unreadable on the own background:
            // inside the main menu the text colour is the accent instead. Tabler's stripe at the
            // current section takes --tblr-primary already on the whole navigation bar, so it is
            // set again here.
            $text = self::textColor($settings['bg']);
            $rules[] = 'ul.navbar-nav[id^="menu_"],' . "\n" . '.mm-side-panel-menu {' . "\n    --tblr-primary: " . $text . ";\n    --tblr-primary-rgb: " . implode(', ', self::rgb($text))
                . ";\n    --tblr-navbar-active-border-color: " . $text . ";\n}";
        }
        if ($settings['logo'] === 'custom') {
            // Only GLPI's logo element gets the own logo (also when the menu is folded); GLPI's
            // variable --glpi-logo keeps the logo of the palette, which the extra menu can show.
            // The logo keeps its proportions inside GLPI's box. Address escaped for CSS (only
            // characters of a URL path are in it anyway).
            $rules[] = '.navbar-brand .glpi-logo {' . "\n    background-image: url(\"" . addcslashes($logo_url, '"\\') . "\") !important;"
                . "\n    background-size: contain !important;\n    background-position: center !important;\n}";
        }
        if ($settings['logo'] === 'default' && $settings['bg'] !== '') {
            // GLPI's logo in the variant that fits the own colour (white or black, as GLPI has both)
            $rules[] = '.navbar-brand .glpi-logo {' . "\n    background-image: url(\"" . self::glpiLogoUrl($settings['bg']) . "\") !important;\n}";
            $rules[] = 'body.navbar-collapsed .navbar-brand .glpi-logo {' . "\n    background-image: url(\"" . self::glpiLogoUrl($settings['bg'], true) . "\") !important;\n}";
        }
        if ($settings['logo'] === 'hidden') {
            $rules[] = '.navbar-brand:has(> .glpi-logo) {' . "\n    display: none !important;\n}";
            // Without the logo the vertical menu would start right at the top edge
            $rules[] = 'aside.sidebar > .container-fluid {' . "\n    padding-top: 0.75rem !important;\n}";
        }
        if ($settings['font'] > 0) {
            // ul.navbar-nav[id^="menu_"] = GLPI's main menu (not the user menu, also a "navbar-nav")
            $rules[] = 'ul.navbar-nav[id^="menu_"] .nav-link,' . "\n" . 'ul.navbar-nav[id^="menu_"] .dropdown-item,' . "\n" . '.mm-side-panel-menu .nav-link,' . "\n" . '.mm-side-panel-menu .dropdown-item {' . "\n    font-size: " . $settings['font'] . "px !important;\n}";
        }

        if ($settings['bg_image']) {
            // GLPI's menu (".sidebar", also the bar at the top in narrow windows)
            $rules[] = self::bgImageRule('aside.sidebar', 'var(--glpi-mainmenu-bg)', $bg_image_url, $settings['bg_veil']);
        }
        if (!$settings['find']) {
            // GLPI's button "Find menu" (class "trigger-fuzzy"; in the vertical menu, the narrow
            // header and the horizontal menu), not its copy in the extra menu, which has its own
            // setting. Ctrl+Alt+G still opens the menu search.
            $rules[] = '.trigger-fuzzy:not(.mm-side-panel-find) {' . "\n    display: none !important;\n}";
        }
        if (!$settings['collapse']) {
            // GLPI's button "Collapse menu" (class "reduce-menu"); the paragraph around it only
            // without the symbol of the editor next to it (users who may not open the editor)
            // (two rules: if a browser does not take the selector of the paragraph, the button is
            // still hidden; more specific than GLPI's "d-md-block", which is "!important" too)
            $rules[] = 'aside.sidebar .reduce-menu {' . "\n    display: none !important;\n}";
            $rules[] = 'aside.sidebar p:has(> .reduce-menu):not(:has(.mm-editor-link)) {' . "\n    display: none !important;\n}";
            // The symbol alone over the whole row of the grid (menumanager.css: three columns with
            // the button in the middle), so it is centred as before
            $rules[] = 'aside.sidebar p:has(> .reduce-menu) > .mm-editor-link {' . "\n    grid-column: 1 / -1 !important;\n    justify-self: center !important;\n}";
        }

        $rules = array_merge($rules, self::panelCss($settings, $panel_logo_url, $panel_bg_image_url, $logo_url, $bg_image_url));
        $rules = array_merge($rules, self::flyoutCss($settings));
        $rules = array_merge($rules, self::userMenuCss($settings, $bg_image_url, $user_bg_image_url, $panel_bg_image_url));
        $rules = array_merge($rules, self::footerCss($settings, $bg_image_url, $footer_bg_image_url, $panel_bg_image_url, $user_bg_image_url));
        $rules = array_merge($rules, self::footerCss($settings, $bg_image_url, $header_bg_image_url, $panel_bg_image_url, $user_bg_image_url, 'header'));

        $rules = array_merge($rules, self::scrollbarCss($settings));

        if ($settings['side'] === 'right') {
            $rules[] = self::rightSideCss();
        }
        // The own CSS last: with the same specificity it would win anyway, CSS_PREFIX makes it win
        // over more specific rules too
        $own = self::ownCssRules($settings['css'], $root_doc);
        if ($own !== []) {
            $rules[] = "/* Own CSS of the layout (settings, tab \"Expert\") */\n" . implode("\n\n", $own);
        }

        return $rules === [] ? '' : "/* Menu Manager: appearance of the main menu */\n" . implode("\n\n", $rules) . "\n";
    }

    /**
     * Rules for the extra menu (see panel.css, which uses --mm-panel-bg and --mm-panel-fg): own
     * background colour with the matching text and accent colour, own font size, logo (none by
     * default; GLPI's logo of the palette, or the own logo) at the top of the column – not in the
     * menu that opens from the bottom in narrow windows.
     *
     * @param Settings $settings
     *
     * @return list<string>
     */
    private static function panelCss(array $settings, string $panel_logo_url, string $panel_bg_image_url = '', string $logo_url = '', string $bg_image_url = ''): array
    {
        $rules = [];
        // Background image: the own one with its veil in the colour of the extra menu, or "as GLPI's
        // menu" – the image of GLPI's menu with its veil in the colour of GLPI's menu, so it looks
        // the same (the own colour of the extra menu then only shows where the image is transparent)
        $glpi_image = $settings['panel_bg_image'] === 'glpi' && $settings['bg_image'];
        // (each also for the stand-in of the column shown until panel.js has built it)
        if ($settings['panel_bg_image'] === 'custom') {
            $rules[] = self::bgImageRule('.mm-side-panel', 'var(--mm-panel-bg, var(--glpi-mainmenu-bg))', $panel_bg_image_url, $settings['panel_bg_veil']);
            $rules[] = self::bgImageRule(self::PANEL_PLACEHOLDER, 'var(--mm-panel-bg, var(--glpi-mainmenu-bg))', $panel_bg_image_url, $settings['panel_bg_veil']);
        } elseif ($glpi_image) {
            $rules[] = self::bgImageRule('.mm-side-panel', 'var(--glpi-mainmenu-bg)', $bg_image_url, $settings['bg_veil']);
            $rules[] = self::bgImageRule(self::PANEL_PLACEHOLDER, 'var(--glpi-mainmenu-bg)', $bg_image_url, $settings['bg_veil']);
        }
        if ($settings['panel_bg'] !== '') {
            $text = self::textColor($settings['panel_bg']);
            $rules[] = '.mm-side-panel {' . "\n    --mm-panel-bg: " . $settings['panel_bg'] . ";\n" . ($glpi_image ? '' : "    --mm-panel-fg: " . $text . ";\n") . '}';
            $rules[] = self::PANEL_PLACEHOLDER . ' {' . "\n    --mm-panel-bg: " . $settings['panel_bg'] . ";\n}";
            // With the image of GLPI's menu the text (and accent) colours of GLPI's menu, which
            // fit its veil
            if (!$glpi_image) {
                $rules[] = '.mm-side-panel .mm-side-panel-menu {' . "\n    --tblr-primary: " . $text . ";\n    --tblr-primary-rgb: " . implode(', ', self::rgb($text)) . ";\n}";
            }
        }
        if ($settings['panel_font'] > 0) {
            $rules[] = '.mm-side-panel .mm-side-panel-menu .nav-link,' . "\n" . '.mm-side-panel .mm-side-panel-menu .dropdown-item {' . "\n    font-size: " . $settings['panel_font'] . "px !important;\n}";
        }
        if (!$settings['panel_find']) {
            $rules[] = '.mm-side-panel .mm-side-panel-find {' . "\n    display: none !important;\n}";
        }
        if (!$settings['panel_collapse']) {
            $rules[] = '.mm-side-panel .mm-side-panel-fold {' . "\n    display: none !important;\n}";
        }
        // "As in GLPI's menu": the mode of GLPI's menu, its own logo file
        $logo_mode = $settings['panel_logo'] === 'glpi' ? $settings['logo'] : $settings['panel_logo'];
        $own_logo  = $settings['panel_logo'] === 'glpi' ? $logo_url : $panel_logo_url;
        if ($logo_mode === 'hidden') {
            // The logo element is shown by panel.css (column only)
            $rules[] = '.mm-side-panel .mm-side-panel-brand {' . "\n    display: none !important;\n}";
        } else {
            // Its image: the own logo, GLPI's logo in the variant that fits the colour of the extra
            // menu (its own one, else the own one of GLPI's menu), or – without own colours –
            // GLPI's logo of the palette (GLPI's class "glpi-logo", no rule needed)
            $colour = $settings['panel_bg'] !== '' && !$glpi_image ? $settings['panel_bg'] : $settings['bg'];
            $image  = match (true) {
                $logo_mode === 'custom' => $own_logo,
                $colour !== ''          => self::glpiLogoUrl($colour),
                default                 => '',
            };
            if ($image !== '') {
                $rules[] = '.mm-side-panel .mm-side-panel-logo {' . "\n    background-image: url(\"" . addcslashes($image, '"\\') . "\") !important;\n}";
            }
            // Folded: GLPI's logo as its "G" in the variant of the colour (an own logo stays, scaled
            // down by panel.css)
            if ($logo_mode !== 'custom' && $colour !== '') {
                $rules[] = '.mm-side-panel.mm-folded .mm-side-panel-logo {' . "\n    background-image: url(\"" . self::glpiLogoUrl($colour, true) . "\") !important;\n}";
            }
        }

        return $rules;
    }

    /**
     * Rules for the user menu (GLPI's dropdown at the top right), from userLook(): its colour
     * (the text colour follows), background image with a veil, font size.
     *
     * @param Settings $settings
     *
     * @return list<string>
     */
    private static function userMenuCss(array $settings, string $bg_image_url, string $user_bg_image_url, string $panel_bg_image_url): array
    {
        $rules = [];
        // The list of the user menu (not by ".dropdown-menu-end", see CSS_PARTS "user_menu")
        $menu  = self::CSS_PARTS['user_menu'];
        $look  = self::userLook($settings, $user_bg_image_url, $bg_image_url, $panel_bg_image_url);
        if ($look['bg'] !== '') {
            $rules[] = $menu . " {\n    background-color: " . $look['bg'] . " !important;\n    color: " . $look['fg'] . " !important;\n}";
            $rules[] = $menu . ' .dropdown-item,' . "\n" . $menu . ' .dropdown-header,' . "\n" . $menu . " .dropdown-item .form-select {\n    color: " . $look['fg'] . " !important;\n}";
            $rules[] = $menu . " .dropdown-divider {\n    border-color: color-mix(in srgb, " . $look['fg'] . ", transparent 75%) !important;\n}";
            array_push($rules, ...self::userMenuControlsCss($menu, $look['bg'], $look['fg']));
        }
        if ($look['image'] !== '') {
            $rules[] = self::bgImageRule($menu, $look['veil_bg'], $look['image'], $look['veil']);
        }
        if ($look['font'] > 0) {
            $rules[] = $menu . ' .dropdown-item,' . "\n" . $menu . " .dropdown-header {\n    font-size: " . $look['font'] . "px !important;\n}";
        }

        return $rules;
    }

    /**
     * Rules for what is inside the coloured user menu ($menu: its selector; $bg, $fg: its colour and
     * text colour), so nothing stays white in it: the menus opened from it (profiles, entities), the
     * language choice of GLPI (a select2 field – its opened list is put inside the user menu, so
     * "$menu" reaches it too) and other fields, with their opened lists, the highlighted and chosen
     * options, and the hover and focus states. Shades are mixed from the two colours of the menu
     * (color-mix()), so the text stays readable on light and dark colours alike. The options of a
     * plain <select> take the colours where the browser allows it.
     *
     * @return list<string>
     */
    private static function userMenuControlsCss(string $menu, string $bg, string $fg): array
    {
        // A light shade of the text colour over the menu colour (fields, chosen option), a stronger
        // one for the highlighted option and hovered entries
        $field  = 'color-mix(in srgb, ' . $fg . ' 10%, ' . $bg . ')';
        $strong = 'color-mix(in srgb, ' . $fg . ' 25%, ' . $bg . ')';
        $border = 'color-mix(in srgb, ' . $fg . ', transparent 60%)';

        return [
            // Menus opened from the user menu: the profiles, the tree of the entities
            $menu . " .dropdown-menu {\n    background-color: " . $bg . " !important;\n    color: " . $fg . " !important;\n}",
            // Entries pointed at, focused or active (GLPI: light grey or its primary colour)
            $menu . ' .dropdown-item:hover,' . "\n" . $menu . ' .dropdown-item:focus,' . "\n" . $menu . " .dropdown-item.active {\n    background-color: " . $strong . " !important;\n    color: " . $fg . " !important;\n}",
            // Fields: the language choice (select2), plain choices and text fields, the search field of an opened list
            $menu . ' .select2-selection,' . "\n" . $menu . ' .select2-dropdown,' . "\n" . $menu . ' .select2-search__field,' . "\n" . $menu . ' .form-select,' . "\n" . $menu
                . " .form-control {\n    background-color: " . $field . " !important;\n    color: " . $fg . " !important;\n    border-color: " . $border . " !important;\n}",
            $menu . ' .select2-selection__rendered,' . "\n" . $menu . ' .select2-selection__placeholder,' . "\n" . $menu . " .select2-results__option {\n    color: " . $fg . " !important;\n}",
            // The arrow of select2 is drawn with borders (down: top border, open: bottom border)
            $menu . " .select2-selection__arrow b {\n    border-top-color: " . $fg . " !important;\n    border-bottom-color: " . $fg . " !important;\n}",
            // The chosen option, the highlighted one (keyboard or mouse; GLPI: yellow)
            $menu . ' .select2-results__option--selected,' . "\n" . $menu . " .select2-results__option[aria-selected=\"true\"] {\n    background-color: " . $field . " !important;\n}",
            $menu . ' .select2-results__option--highlighted,' . "\n" . $menu . " .select2-results__option--highlighted[aria-selected] {\n    background-color: " . $strong . " !important;\n    color: " . $fg . " !important;\n}",
            // Focus: a ring in the text colour instead of GLPI's blue one
            $menu . ' .select2-container--focus .select2-selection,' . "\n" . $menu . ' .select2-container--open .select2-selection,' . "\n" . $menu . ' .form-select:focus,' . "\n" . $menu
                . " .form-control:focus {\n    border-color: " . $fg . " !important;\n    box-shadow: 0 0 0 0.2rem color-mix(in srgb, " . $fg . ", transparent 75%) !important;\n}",
            // The options of a plain <select> (the browser may draw its own list)
            $menu . " .form-select option {\n    background-color: " . $bg . ";\n    color: " . $fg . ";\n}",
        ];
    }

    /**
     * Rules for the footer (see Footer, menumanager.css), from footerLook(): its colour (the text
     * colour follows; without one the grey of menumanager.css), background image with a veil, font
     * size and height (CSS variable --mm-footer-height, which menumanager.js also uses for the room
     * kept below the page).
     *
     * @param Settings $settings
     *
     * @return list<string>
     */
    private static function footerCss(array $settings, string $bg_image_url, string $footer_bg_image_url, string $panel_bg_image_url, string $user_bg_image_url = '', string $bar = 'footer'): array
    {
        $rules  = [];
        // The footer (".mm-footer", variables --mm-footer-…) or the header (".mm-header", --mm-header-…).
        // "body" in front: this stylesheet is linked in the head before menumanager.css, whose rule
        // ".mm-footer" sets the default grey – with the same specificity the later default won, and
        // the chosen colour and font size never showed (body .mm-footer = one element more, so it wins)
        $footer = 'body .mm-' . $bar;
        $look   = self::footerLook($settings, $footer_bg_image_url, $bg_image_url, $panel_bg_image_url, $user_bg_image_url, $bar);
        if ($look['bg'] !== '') {
            $rules[] = $footer . " {\n    --mm-" . $bar . "-bg: " . $look['bg'] . ";\n    --mm-" . $bar . "-fg: " . $look['fg'] . ";\n}";
        }
        if ($look['image'] !== '') {
            $rules[] = self::bgImageRule($footer, $look['veil_bg'], $look['image'], $look['veil']);
        }
        if ($look['font'] > 0) {
            $rules[] = $footer . " {\n    font-size: " . $look['font'] . "px;\n}";
        }
        if ($look['height'] !== ($bar === 'header' ? self::HEADER_HEIGHT : self::FOOTER_HEIGHT)) {
            $rules[] = ":root {\n    --mm-" . $bar . "-height: " . $look['height'] . "px;\n}";
        }

        return $rules;
    }

    /**
     * How the footer looks: like the user menu (see userLook()), with its own settings; '' as colour
     * = the grey of menumanager.css.
     *
     * @param Settings $settings
     *
     * @return array{bg: string, fg: string, image: string, veil: int, veil_bg: string, font: int, height: int}
     */
    public static function footerLook(array $settings, string $footer_bg_image_url, string $bg_image_url, string $panel_bg_image_url = '', string $user_bg_image_url = '', string $bar = 'footer'): array
    {
        // The header: the same, with its own settings ("header_…")
        if ($bar === 'header') {
            $settings = array_merge($settings, [
                'footer_bg'       => $settings['header_bg'],
                'footer_bg_image' => $settings['header_bg_image'],
                'footer_bg_veil'  => $settings['header_bg_veil'],
                'footer_font'     => $settings['header_font'],
                'footer_height'   => $settings['header_height'],
            ]);
        }
        // "Like the user menu" ("user"): what the user menu shows, else as for the user menu
        $user = self::userLook($settings, $user_bg_image_url, $bg_image_url, $panel_bg_image_url);
        $look = self::userLook(array_merge($settings, [
            'user_bg'       => $settings['footer_bg'] === 'user' ? '' : $settings['footer_bg'],
            'user_bg_image' => $settings['footer_bg_image'] === 'user' ? 'none' : $settings['footer_bg_image'],
            'user_bg_veil'  => $settings['footer_bg_veil'],
            'user_font'     => $settings['footer_font'] === self::FONT_LIKE_USER ? 0 : $settings['footer_font'],
        ]), $footer_bg_image_url, $bg_image_url, $panel_bg_image_url);
        if ($settings['footer_bg'] === 'user') {
            // The user menu without an own colour is GLPI's white (dark text)
            [$look['bg'], $look['fg']] = $user['bg'] !== '' ? [$user['bg'], $user['fg']] : ['var(--tblr-bg-surface, #ffffff)', 'var(--tblr-body-color, #1f2937)'];
            $look['veil_bg'] = $look['bg'];
        }
        if ($settings['footer_bg_image'] === 'user' && $user['image'] !== '') {
            // Its image with its veil and colours, so it looks the same
            $look['image']   = $user['image'];
            $look['veil']    = $user['veil'];
            $look['veil_bg'] = $user['veil_bg'];
            if ($user['bg'] !== '') {
                [$look['bg'], $look['fg']] = [$user['bg'], $user['fg']];
            }
        }
        if ($settings['footer_font'] === self::FONT_LIKE_USER) {
            $look['font'] = $user['font'];
        }
        if ($look['bg'] === '') {
            // The grey of menumanager.css under the image
            $look['veil_bg'] = 'var(--mm-' . $bar . '-bg)';
        }

        return $look + ['height' => $settings['footer_height']];
    }

    /**
     * How the user menu looks, with "like GLPI's menu" and "like the extra menu" resolved (for the
     * stylesheet and the preview of the editor):
     *
     * - bg / fg: background and text colour ('' = GLPI's: white, dark text); the colour of GLPI's
     *   menu without an own one is the colour of the user's palette (CSS variables of GLPI); the
     *   extra menu's as it shows (look()),
     * - image / veil / veil_bg: address of the background image ('' = none), share of the colour
     *   over it (%) and that colour. The image of GLPI's menu or of the extra menu comes with the
     *   veil and the colours of that menu (as in the extra menu), so it looks the same,
     * - font: font size of the entries (px, 0 = GLPI's).
     *
     * @param Settings $settings
     *
     * @return array{bg: string, fg: string, image: string, veil: int, veil_bg: string, font: int}
     */
    public static function userLook(array $settings, string $user_bg_image_url, string $bg_image_url, string $panel_bg_image_url = ''): array
    {
        // Colours of GLPI's menu: its own one, else the palette's (variables set by GLPI)
        $glpi_bg = $settings['bg'] !== '' ? $settings['bg'] : 'var(--glpi-mainmenu-bg)';
        $glpi_fg = $settings['bg'] !== '' ? self::textColor($settings['bg']) : 'var(--glpi-mainmenu-fg)';
        // The extra menu as it shows (its own colour, else GLPI's menu's; its image or GLPI's)
        $panel    = self::look($settings, 'panel', '', '', $bg_image_url, $panel_bg_image_url);
        $panel_bg = $panel['bg'] !== '' ? $panel['bg'] : 'var(--glpi-mainmenu-bg)';
        $panel_fg = $panel['bg'] !== '' ? $panel['fg'] : 'var(--glpi-mainmenu-fg)';
        [$bg, $fg] = match ($settings['user_bg']) {
            ''      => ['', ''],
            'glpi'  => [$glpi_bg, $glpi_fg],
            'panel' => [$panel_bg, $panel_fg],
            default => [$settings['user_bg'], self::textColor($settings['user_bg'])],
        };
        $image = '';
        $veil = 0;
        $veil_bg = $bg !== '' ? $bg : 'var(--tblr-bg-surface, #ffffff)';
        if ($settings['user_bg_image'] === 'custom') {
            [$image, $veil] = [$user_bg_image_url, $settings['user_bg_veil']];
        } elseif ($settings['user_bg_image'] === 'glpi' && $settings['bg_image']) {
            // The image of GLPI's menu: with its veil and colours, so the entries stay readable
            [$image, $veil, $veil_bg, $bg, $fg] = [$bg_image_url, $settings['bg_veil'], $glpi_bg, $glpi_bg, $glpi_fg];
        } elseif ($settings['user_bg_image'] === 'panel' && $panel['image'] !== '') {
            // The image of the extra menu, likewise with its veil and colours
            [$image, $veil, $veil_bg, $bg, $fg] = [$panel['image'], $panel['veil'], $panel_bg, $panel_bg, $panel_fg];
        }

        return [
            'bg'      => $bg,
            'fg'      => $fg,
            'image'   => $image,
            'veil'    => $veil,
            'veil_bg' => $veil_bg,
            'font'    => match ($settings['user_font']) {
                self::FONT_LIKE_GLPI  => $settings['font'],
                self::FONT_LIKE_PANEL => $panel['font'],
                default               => max(0, $settings['user_font']),
            },
        ];
    }

    /**
     * Colours of the menus shown next to the folded menus (see the class comment): CSS variables
     * read by menumanager.css (GLPI's menu) and panel.css (extra menu); without a rule both use the
     * colours of their menu.
     *
     * @param Settings $settings
     *
     * @return list<string>
     */
    private static function flyoutCss(array $settings): array
    {
        $rules = [];
        // GLPI's menu: its variables are on :root; the extra menu: on .mm-side-panel (where
        // --mm-panel-bg / --mm-panel-fg, its own colours, are set)
        $menus = [
            'flyout'       => [':root', '--mm-flyout', 'var(--glpi-mainmenu-bg)', 'var(--glpi-mainmenu-fg)'],
            'panel_flyout' => ['.mm-side-panel', '--mm-panel-flyout', 'var(--mm-panel-bg, var(--glpi-mainmenu-bg))', 'var(--mm-panel-fg, var(--glpi-mainmenu-fg))'],
        ];
        foreach ($menus as $key => [$selector, $name, $menu_bg, $menu_fg]) {
            $color = $settings[$key . '_color'];
            [$bg, $fg] = match (true) {
                // As GLPI shows them: the colours of the menu swapped
                $settings[$key] === 'glpi'                      => [$menu_fg, $menu_bg],
                $settings[$key] === 'custom' && $color !== ''   => [$color, self::textColor($color)],
                default                                         => ['', ''],
            };
            if ($bg !== '') {
                $rules[] = $selector . " {\n    " . $name . '-bg: ' . $bg . ";\n    " . $name . '-fg: ' . $fg . ";\n}";
            }
        }

        return $rules;
    }

    /**
     * Rule for a background image of a menu: the image covers the menu (centred, cut to its size),
     * with a veil of the menu colour over it ($veil % opaque; color-mix() with "transparent" makes
     * the colour of the CSS variable that much opaque), so the text colour stays readable.
     */
    private static function bgImageRule(string $selector, string $colour, string $url, int $veil): string
    {
        $image = 'url("' . addcslashes($url, '"\\') . '")';
        if ($veil > 0) {
            $layer = 'color-mix(in srgb, ' . $colour . ' ' . $veil . '%, transparent)';
            // A gradient from one colour to the same colour = a plain layer above the image
            $image = 'linear-gradient(' . $layer . ', ' . $layer . '), ' . $image;
        }

        return $selector . " {\n    background-image: " . $image . " !important;\n    background-size: cover !important;\n    background-position: center !important;\n}";
    }

    /**
     * Rules for the vertical menu on the right: GLPI places it with "position: fixed; left: 0"
     * and moves the page and its header aside with margin-inline-start (15rem, folded 70 px); here
     * the menu is fixed on the right and the margin is on the other side. The flyouts of the
     * folded menu open to the left. Only for wide windows (below 992 px the menu is a bar at the
     * top) and left-to-right languages ([dir="rtl"]: GLPI puts the menu on the right anyway).
     */
    private static function rightSideCss(): string
    {
        // html:not([dir="rtl"]) body.vertical-layout = left-to-right page with the vertical menu
        $page = 'html:not([dir="rtl"]) body.vertical-layout';

        return <<<CSS
            @media (min-width: 992px) {
                {$page} .sidebar {
                    left: auto !important;
                    right: 0 !important;
                    /* The thin border line on the side of the page */
                    box-shadow: inset calc(1 * var(--tblr-navbar-border-width)) 0 0 0 var(--tblr-navbar-border-color) !important;
                }
                {$page} .sidebar ~ .page-wrapper,
                {$page} .sidebar ~ .navbar,
                {$page} .sidebar ~ .mm-header:not(.mm-header-full) {
                    margin-inline-start: 0 !important;
                    /* "!important": the rules of the side panel (panel.css) are for GLPI's menu on the left */
                    margin-inline-end: 15rem !important;
                    /* Both margins: the side panel of the plugin may be on the other side */
                    transition: margin-inline-start var(--animate-duration), margin-inline-end var(--animate-duration);
                }
                {$page}.navbar-collapsed .sidebar ~ .page-wrapper,
                {$page}.navbar-collapsed .sidebar ~ .navbar,
                {$page}.navbar-collapsed .sidebar ~ .mm-header:not(.mm-header-full) {
                    margin-inline-end: 70px !important;
                }
                /* The arrows of the button folding the menu point the other way, the symbol of the
                   editor stands before it (mirror image) */
                {$page} .sidebar .reduce-menu::before {
                    transform: scaleX(-1);
                }
                {$page} .sidebar .mm-collapse-row {
                    flex-direction: row-reverse;
                }
                {$page}.navbar-collapsed .sidebar .mm-collapse-row {
                    flex-direction: column-reverse;
                }
                /* The same in the grid that keeps room for the symbol from the start (menumanager.css):
                   the symbol in the left column, before the centred button; folded above it */
                {$page} .sidebar p:has(> .reduce-menu) > .mm-editor-link {
                    grid-column: 1 !important;
                    justify-self: end !important;
                }
                {$page}.navbar-collapsed .sidebar p:has(> .reduce-menu) > .mm-editor-link {
                    justify-self: center !important;
                }
                /* Folded menu: the entries of a section open next to it, on its left */
                {$page}.navbar-collapsed .sidebar #navbar-menu .nav-item .nav-link + .dropdown-menu {
                    left: auto !important;
                    right: calc(100% + 1px) !important;
                }
                {$page}.navbar-collapsed .sidebar #navbar-menu .nav-item .nav-link + .dropdown-menu::before {
                    left: auto !important;
                    right: -2px;
                }
                /* Side panel (users who switched it on, see panel.css): on the left, opposite GLPI's menu
                   (also its stand-in until panel.js has built it, see PANEL_PLACEHOLDER);
                   folded, the entries open to its right, and the arrows of its button point the other way */
                {$page} .mm-side-panel,
                {$page}:not(.mm-has-side-panel) > .page::after {
                    inset-inline-end: auto !important;
                    inset-inline-start: 0 !important;
                    box-shadow: inset calc(-1 * var(--tblr-navbar-border-width, 1px)) 0 0 0 var(--tblr-navbar-border-color, rgba(0, 0, 0, 0.1)) !important;
                }
                {$page} .mm-side-panel.mm-folded .mm-side-panel-menu .dropdown-menu {
                    right: auto !important;
                    left: 100% !important;
                }
                {$page} .mm-side-panel-fold > i {
                    transform: scaleX(-1);
                }
                /* … and the arrow before the text again, as in GLPI's button; the symbol of the editor
                   after it */
                {$page} .mm-side-panel-fold {
                    flex-direction: row !important;
                }
                {$page} .mm-side-panel-foot {
                    flex-direction: row-reverse !important;
                }
                {$page} .mm-side-panel.mm-folded .mm-side-panel-foot {
                    flex-direction: column !important;
                }
                /* (in the grid of panel.css: the symbol in the right column, after the centred button) */
                {$page} .mm-side-panel-foot > .mm-editor-link {
                    grid-column: 3 !important;
                    justify-self: start !important;
                }
                {$page} .mm-side-panel.mm-folded .mm-side-panel-foot > .mm-editor-link {
                    grid-column: 1 !important;
                    justify-self: center !important;
                }
                {$page} .mm-side-panel-fold-icon {
                    padding-left: 0 !important;
                    padding-right: 3px !important;
                }
            }
            @media (min-width: 1400px) {
                /* Room for the side panel on the left (:has = the menu has sections for the panel) */
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel) .sidebar ~ .page-wrapper,
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel) .sidebar ~ .navbar,
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel) .sidebar ~ .mm-header:not(.mm-header-full) {
                    margin-inline-start: 15rem !important;
                }
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel-folded) .sidebar ~ .page-wrapper,
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel-folded) .sidebar ~ .navbar,
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel-folded) .sidebar ~ .mm-header:not(.mm-header-full) {
                    margin-inline-start: 70px !important;
                }
            }
            /* Narrow windows (GLPI's menu behind its button): the button of the menu on the right,
               the user menu on the left (the button of the side panel stays left of it, see panel.css) */
            @media (max-width: 991.98px) {
                {$page} .sidebar > .container-fluid > .navbar-toggler {
                    order: 3;
                }
                {$page} .sidebar > .container-fluid > .d-lg-none {
                    order: -1;
                }
                /* The user menu on the left: it opens to the right of its button (GLPI aligns it to
                   the right edge, which would put it outside the window), with its little arrow on
                   the left, and slides in from the left instead of from the right */
                {$page} .sidebar > .container-fluid > .d-lg-none .dropdown-menu-end[data-bs-popper] {
                    right: auto !important;
                    left: 0 !important;
                }
                {$page} .sidebar > .container-fluid > .d-lg-none .dropdown-menu-arrow.dropdown-menu-end::before {
                    right: auto;
                    left: 0.75rem;
                }
                {$page} .sidebar > .container-fluid > .d-lg-none .dropdown-menu.animate__fadeInRight {
                    animation-name: fadeInLeft;
                }
                /* Its submenus (profile, entity) open to the right instead of to the left, with the
                   arrow of their button pointing that way */
                {$page} .sidebar > .container-fluid > .d-lg-none .dropstart > .dropdown-menu[data-bs-popper] {
                    right: auto !important;
                    left: 100% !important;
                    margin-right: 0 !important;
                    margin-left: var(--tblr-dropdown-spacer, 0.125rem) !important;
                }
                {$page} .sidebar > .container-fluid > .d-lg-none .dropstart > .dropdown-toggle::after {
                    transform: rotate(-135deg);
                }
                {$page} .sidebar > .container-fluid > .navbar-collapse {
                    order: 10;
                }
                /* The button of the side panel right of the user menu (the room kept for it before
                   panel.js has added it is on that side too) */
                {$page} .sidebar .mm-side-panel-toggle {
                    order: 1 !important;
                }
                {$page}:has(ul.navbar-nav[id^="menu_"] i.mm-panel) .sidebar > .container-fluid > .d-lg-none:not(:has(> .mm-side-panel-toggle)) {
                    padding-inline-start: 0 !important;
                    padding-inline-end: calc(2rem + 0.25rem) !important;
                }
            }
            CSS;
    }

    /** Directory of the image store (see the class comment; '' while GLPI is not loaded, e.g. in unit tests). */
    public static function imageDir(): string
    {
        return defined('GLPI_PLUGIN_DOC_DIR') ? GLPI_PLUGIN_DOC_DIR . '/menumanager/images' : '';
    }

    /** Path of a file of the image store ($name: see FILE_PATTERN; checked by the callers). */
    public static function imagePath(string $name): string
    {
        return self::imageDir() . '/' . $name;
    }

    /** Whether $name is a name of the image store (FILE_PATTERN: an old SHA-1 name or a new one). */
    public static function isFileName(string $name): bool
    {
        return preg_match(self::FILE_PATTERN, $name) === 1;
    }

    /** Whether $name is an old name of the image store: the SHA-1 of the content (HASH_NAME_PATTERN). */
    public static function isHashName(string $name): bool
    {
        return preg_match(self::HASH_NAME_PATTERN, $name) === 1;
    }

    /**
     * The part of a new name of the image store taken from the name of the uploaded file
     * ($original, as the browser sent it; see storeImage()): without folders and extension, in
     * ASCII ("ä" → "ae", "ö" → "oe", "ü" → "ue", "ß" → "ss", other accents without them: "é" → "e"),
     * lowercase, every run of other characters than a–z and 0–9 as one "-", without "-" at the
     * ends, at most MAX_FILE_SLUG characters (cut at a "-" where possible); "image" if nothing is
     * left. "Firmen Logo (neu).PNG" → "firmen-logo-neu", "../../x.png" → "x", "Übersicht.png" →
     * "uebersicht".
     */
    public static function fileSlug(string $original): string
    {
        // Only the last part of a path ("C:\x\a.png", "../a.png"): browsers send the bare name, other
        // clients may not. ^.*[/\\] = everything up to the last "/" or "\" (modifier "s": also over
        // line breaks)
        $base = Cast::string(preg_replace('~^.*[/\\\\]~s', '', mb_scrub($original, 'UTF-8')));
        // Without the extension: from the last "." on ("a.b.png" → "a.b"; ".png" → '')
        $dot = strrpos($base, '.');
        if ($dot !== false) {
            $base = substr($base, 0, $dot);
        }
        // German letters as usual in names (lowercase first, so "Ä" becomes "ae" too), then the rest
        $text = strtr(mb_strtolower($base, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $text = strtolower(self::toAscii($text));
        // [^a-z0-9]+ = a run of characters other than lowercase letters and digits: one "-" each
        $slug = trim(Cast::string(preg_replace('/[^a-z0-9]+/', '-', $text)), '-');
        if (strlen($slug) > self::MAX_FILE_SLUG) {
            $cut = substr($slug, 0, self::MAX_FILE_SLUG);
            // In the middle of a word (the next character is no "-"): back to the last "-", if any
            $last = strrpos($cut, '-');
            if ($slug[self::MAX_FILE_SLUG] !== '-' && $last !== false) {
                $cut = substr($cut, 0, $last);
            }
            $slug = rtrim($cut, '-');
        }

        return $slug !== '' ? $slug : 'image';
    }

    /**
     * $text in ASCII: letters with accents without them, letters of other scripts in Latin where
     * possible (intl's transliterator, which GLPI requires; else iconv); what is left is removed.
     */
    private static function toAscii(string $text): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            return $text;
        }
        $transliterator = class_exists(Transliterator::class) ? Transliterator::create('Any-Latin; Latin-ASCII') : null;
        $ascii = $transliterator !== null ? $transliterator->transliterate($text) : false;
        if (!is_string($ascii)) {
            try {
                // "//TRANSLIT": with similar characters, "//IGNORE": others left out ("@": no notice
                // about characters left out in GLPI's log)
                $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            } catch (SafeExceptionInterface) {
                $ascii = '';
            }
        }

        // Whatever is still not ASCII: a "-" (a word boundary, as in fileSlug())
        return Cast::string(preg_replace('/[^\x00-\x7F]+/', '-', $ascii));
    }

    /**
     * Checks an uploaded file and puts it into the image store as a background image: a PNG or JPEG
     * file of at most MAX_BG_IMAGE_BYTES, scaled down to BG_IMAGE_MAX_WIDTH × BG_IMAGE_MAX_HEIGHT and
     * stored again by GD (PNG stays PNG, for its transparency; JPEG stays JPEG).
     *
     * $original: name of the uploaded file as the browser sent it (for the name in the store,
     * "background-<…>", see storeImage()).
     *
     * @return array{file: string, error: string} the name in the store, or the reason (translated) why not
     */
    public static function storeBgImage(string $file, string $original = ''): array
    {
        $size = is_file($file) ? filesize($file) : 0;
        if ($size === 0) {
            return ['file' => '', 'error' => __('No file was uploaded.', 'menumanager')];
        }
        if ($size > self::MAX_BG_IMAGE_BYTES) {
            return ['file' => '', 'error' => sprintf(__('The file is too large (at most %d MB).', 'menumanager'), self::MAX_BG_IMAGE_BYTES / 1024 / 1024)];
        }
        // Malicious code hidden in the file (see UploadScan)
        $problem = UploadScan::problem($file);
        if ($problem !== '') {
            return ['file' => '', 'error' => $problem];
        }
        // Index 2 of getimagesize() = type of the image (one of the IMAGETYPE_* constants)
        try {
            $info = @getimagesize($file);
        } catch (SafeExceptionInterface) {
            $info = null;
        }
        $type = $info[2] ?? null;
        if ($type !== IMAGETYPE_PNG && $type !== IMAGETYPE_JPEG) {
            return ['file' => '', 'error' => __('Only PNG and JPEG files can be used as the background image.', 'menumanager')];
        }
        $problem = self::pixelProblem(Cast::int($info[0] ?? 0), Cast::int($info[1] ?? 0));
        if ($problem !== '') {
            return ['file' => '', 'error' => $problem];
        }
        try {
            $image = self::fit($type === IMAGETYPE_PNG ? @imagecreatefrompng($file) : @imagecreatefromjpeg($file), self::BG_IMAGE_MAX_WIDTH, self::BG_IMAGE_MAX_HEIGHT);
        } catch (SafeExceptionInterface) {
            return ['file' => '', 'error' => __('The file is not a valid image.', 'menumanager')];
        }
        $name = self::storeImage($image, $type === IMAGETYPE_PNG, 'background', $original);

        return $name !== '' ? ['file' => $name, 'error' => ''] : ['file' => '', 'error' => __('The background image could not be stored.', 'menumanager')];
    }

    /**
     * Checks an uploaded file and puts it into the image store as an image of a formatted text (see
     * HtmlText): a PNG, JPEG, GIF or WebP file of at most MAX_BG_IMAGE_BYTES, with the same checks
     * as a background image (UploadScan, pixel limit), scaled down to TEXT_IMAGE_MAX_WIDTH ×
     * TEXT_IMAGE_MAX_HEIGHT and stored again by GD: JPEG stays JPEG, the others become PNG (keeps
     * their transparency; an animated GIF keeps its first picture only).
     *
     * $original: name of the uploaded file ("text-<…>", see storeImage(); a pasted image often
     * comes as "image.png" or without a name).
     *
     * @return array{file: string, error: string} the name in the store, or the reason (translated) why not
     */
    public static function storeTextImage(string $file, string $original = ''): array
    {
        $size = is_file($file) ? filesize($file) : 0;
        if ($size === 0) {
            return ['file' => '', 'error' => __('No file was uploaded.', 'menumanager')];
        }
        if ($size > self::MAX_BG_IMAGE_BYTES) {
            return ['file' => '', 'error' => sprintf(__('The file is too large (at most %d MB).', 'menumanager'), self::MAX_BG_IMAGE_BYTES / 1024 / 1024)];
        }
        // Malicious code hidden in the file (see UploadScan)
        $problem = UploadScan::problem($file);
        if ($problem !== '') {
            return ['file' => '', 'error' => $problem];
        }
        // Index 0, 1: width and height; index 2: type of the image (one of the IMAGETYPE_* constants)
        try {
            $info = @getimagesize($file);
        } catch (SafeExceptionInterface) {
            $info = null;
        }
        $type = $info[2] ?? null;
        if (!in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return ['file' => '', 'error' => __('Only PNG, JPEG, GIF and WebP files can be used as an image in a text.', 'menumanager')];
        }
        $problem = self::pixelProblem(Cast::int($info[0] ?? 0), Cast::int($info[1] ?? 0));
        if ($problem !== '') {
            return ['file' => '', 'error' => $problem];
        }
        // GD reads any of these types from the content ("@": no warnings about broken files in
        // GLPI's log; a GD without WebP support throws, answered as not valid)
        try {
            $image = self::fit(@imagecreatefromstring(file_get_contents($file)), self::TEXT_IMAGE_MAX_WIDTH, self::TEXT_IMAGE_MAX_HEIGHT);
        } catch (SafeExceptionInterface) {
            return ['file' => '', 'error' => __('The file is not a valid image.', 'menumanager')];
        }
        $name = self::storeImage($image, $type !== IMAGETYPE_JPEG, 'text', $original);

        return $name !== '' ? ['file' => $name, 'error' => ''] : ['file' => '', 'error' => __('The image could not be stored.', 'menumanager')];
    }

    /**
     * Checks an uploaded file and puts it into the image store as a logo. $menu_color: background
     * colour of the menu the logo must match ("#rrggbb": the own one, else the one the browser shows);
     * $on_image: the menu has a background image, see checkLogo(). $original: name of the uploaded
     * file ("logo-<…>", see storeImage()).
     *
     * @return array{file: string, error: string} the name in the store, or the reason (translated) why not
     */
    public static function storeLogo(string $file, string $menu_color, bool $on_image = false, string $original = ''): array
    {
        // Its size first (a larger file is not read at all), then malicious code hidden in the file
        // (see UploadScan), then whether it fits as a logo
        $size = is_file($file) ? filesize($file) : 0;
        $problem = match (true) {
            $size === 0                  => __('No file was uploaded.', 'menumanager'),
            $size > self::MAX_LOGO_BYTES => sprintf(__('The file is too large (at most %d MB).', 'menumanager'), self::MAX_LOGO_BYTES / 1024 / 1024),
            default                      => UploadScan::problem($file),
        };
        if ($problem === '') {
            $problem = self::checkLogo($file, $menu_color, $on_image);
        }
        if ($problem !== '') {
            return ['file' => '', 'error' => $problem];
        }
        // The Safe functions throw an exception instead of returning false; "@" keeps GD's warnings
        // about broken files out of GLPI's log (the file was checked above anyway)
        try {
            $image = self::fit(@imagecreatefrompng($file));
        } catch (SafeExceptionInterface) {
            return ['file' => '', 'error' => __('The file is not a valid PNG image.', 'menumanager')];
        }
        $name = self::storeImage($image, true, 'logo', $original);

        return $name !== '' ? ['file' => $name, 'error' => ''] : ['file' => '', 'error' => __('The logo could not be stored.', 'menumanager')];
    }

    /**
     * Writes an image into the store (stored again by GD: only the image itself, no other data of
     * the uploaded file) as "<kind>-<slug>.<png|jpg>" ($kind: one of FILE_KINDS; slug: fileSlug() of
     * the name of the uploaded file $original), see placeFile(): the same content already in the
     * store keeps its file (whatever its name), a name taken by another content gets a number. The
     * name, or '' if it could not be written.
     */
    private static function storeImage(GdImage $image, bool $png, string $kind, string $original): string
    {
        $temporary = '';
        try {
            if (!is_dir(self::imageDir())) {
                mkdir(self::imageDir(), 0o755, true);
            }
            $temporary = self::imageDir() . '/upload-' . bin2hex(random_bytes(8)) . '.tmp';
            if ($png) {
                imagesavealpha($image, true);
                imagepng($image, $temporary);
            } else {
                imagejpeg($image, $temporary, 85);
            }
            // (the kind only from FILE_KINDS: the name must match FILE_PATTERN)
            $kind = in_array($kind, self::FILE_KINDS, true) ? $kind : 'text';

            return self::placeFile($temporary, $kind . '-' . self::fileSlug($original) . ($png ? '.png' : '.jpg'));
        } catch (SafeExceptionInterface) {
            try {
                if ($temporary !== '' && is_file($temporary)) {
                    unlink($temporary);
                }
            } catch (SafeExceptionInterface) {
                // Left behind: a ".tmp" file is no name of the store, nothing refers to it
            }

            return '';
        }
    }

    /**
     * Puts the file $temporary (in the directory of the store) into the store under the name
     * $wanted (see FILE_PATTERN) and returns the name it has there:
     *
     * - a file of the store with the same content (same SHA-1; any name, also an old SHA-1 name):
     *   that one is used, $temporary removed (the same image is stored once),
     * - else $wanted if it is free, else $wanted with a number before the extension ("-2", "-3", …,
     *   see freeName()).
     *
     * '' if no name was free ($temporary removed then). Throws on errors of the file system.
     */
    private static function placeFile(string $temporary, string $wanted): string
    {
        $same = self::nameWithContent(sha1_file($temporary), filesize($temporary));
        if ($same !== '') {
            unlink($temporary);
            // Used again just now: the garbage collection must not remove it as old and unused
            // before the layout is saved (see collectGarbage())
            touch(self::imagePath($same));

            return $same;
        }
        $name = self::freeName($wanted);
        if ($name === '') {
            unlink($temporary);

            return '';
        }
        $size = filesize($temporary);
        rename($temporary, self::imagePath($name));
        // The name now holds another content than a file cached under it before
        unset(self::$hashes[$name]);
        if (self::$sizes !== null && !self::isHashName($name)) {
            self::$sizes[$size][] = $name;
        }

        return $name;
    }

    /**
     * SHA-1 of the files of the store with a new name, read in this request: name => [size,
     * modification time, SHA-1] (a file changed since then is read again).
     *
     * @var array<string, array{int, int, string}>
     */
    private static array $hashes = [];

    /**
     * The name of a file of the store with the content of SHA-1 $hash and $size bytes, or ''. An
     * old name is the SHA-1 itself (found without reading); other files are compared by size first
     * and only read (sha1_file()) if the size is the same – the store is small.
     */
    private static function nameWithContent(string $hash, int $size): string
    {
        foreach (['.png', '.jpg'] as $extension) {
            if (is_file(self::imagePath($hash . $extension))) {
                return $hash . $extension;
            }
        }
        foreach (self::namesOfSize($size) as $name) {
            $path = self::imagePath($name);
            try {
                $file_size = filesize($path);
                if ($file_size !== $size) {
                    continue;
                }
                $time   = filemtime($path);
                $cached = self::$hashes[$name] ?? null;
                if ($cached === null || $cached[0] !== $file_size || $cached[1] !== $time) {
                    $cached = [$file_size, $time, sha1_file($path)];
                    self::$hashes[$name] = $cached;
                }
                if ($cached[2] === $hash) {
                    return $name;
                }
            } catch (SafeExceptionInterface) {
                // Gone or not readable meanwhile: not the same file
            }
        }

        return '';
    }

    /**
     * Files of the store with a new name (not a SHA-1), by size: size => names. Read once per
     * request (files() lists the whole directory); files placed later are added by placeFile().
     * A file removed meanwhile is skipped by nameWithContent() (its size cannot be read).
     *
     * @var array<int, list<string>>|null
     */
    private static ?array $sizes = null;

    /**
     * Names of the files of the store with a new name and $size bytes (see $sizes).
     *
     * @return list<string>
     */
    private static function namesOfSize(int $size): array
    {
        if (self::$sizes === null) {
            self::$sizes = [];
            foreach (self::files() as $name => $path) {
                if (self::isHashName($name)) {
                    continue;
                }
                try {
                    self::$sizes[filesize($path)][] = $name;
                } catch (SafeExceptionInterface) {
                    // Gone meanwhile
                }
            }
        }

        return self::$sizes[$size] ?? [];
    }

    /**
     * $wanted (a name of FILE_PATTERN) if no file of the store has it, else the first free one of
     * "<name>-2.<ext>", "<name>-3.<ext>", … (the name shortened where needed, so it stays within
     * MAX_FILE_NAME); '' if none is free (not to be expected).
     */
    private static function freeName(string $wanted): string
    {
        if (!is_file(self::imagePath($wanted))) {
            return $wanted;
        }
        // An old SHA-1 name stands for its content: it cannot get a number
        if (self::isHashName($wanted)) {
            return '';
        }
        // "logo-company.png" → stem "logo-company", extension ".png" (the only dot of a name)
        $dot       = (int) strrpos($wanted, '.');
        $stem      = substr($wanted, 0, $dot);
        $extension = substr($wanted, $dot);
        for ($number = 2; $number < 10000; $number++) {
            $suffix = '-' . $number;
            // (shortened from the end: the kind at the start stays; no "-" left before the number)
            $name = rtrim(substr($stem, 0, self::MAX_FILE_NAME - strlen($extension) - strlen($suffix)), '-') . $suffix . $extension;
            if (self::isFileName($name) && !is_file(self::imagePath($name))) {
                return $name;
            }
        }

        return '';
    }

    /**
     * Media type of a file of the image store: "image/png" or "image/jpeg" (by its name).
     */
    public static function imageType(string $name): string
    {
        return str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg';
    }

    /**
     * The files of the image store: name => path (for the backup and the space taken).
     *
     * @return array<string, string>
     */
    public static function files(): array
    {
        $files = [];
        try {
            $paths = is_dir(self::imageDir()) ? glob(self::imageDir() . '/*') : [];
        } catch (SafeExceptionInterface) {
            $paths = [];
        }
        foreach ($paths as $path) {
            $name = basename(Cast::string($path));
            if (preg_match(self::FILE_PATTERN, $name) === 1) {
                $files[$name] = Cast::string($path);
            }
        }

        return $files;
    }

    /**
     * Space taken by the image store: number of files and their size (bytes).
     *
     * @return array{files: int, bytes: int}
     */
    public static function fileStorage(): array
    {
        $result = ['files' => 0, 'bytes' => 0];
        foreach (self::files() as $path) {
            $result['files']++;
            $result['bytes'] += filesize($path);
        }

        return $result;
    }

    /**
     * Whether the image store has reached MAX_STORE_BYTES. When it has, the files no layout uses any
     * more are removed first (see collectGarbage()) and it is checked again.
     */
    public static function storeFull(): bool
    {
        if (self::fileStorage()['bytes'] < self::MAX_STORE_BYTES) {
            return false;
        }
        self::collectGarbage();

        return self::fileStorage()['bytes'] >= self::MAX_STORE_BYTES;
    }

    /** The message when the image store is full (see storeFull()). */
    public static function storeFullMessage(): string
    {
        return sprintf(__('The image store is full (%d MB): please remove images no longer used, or delete old versions.', 'menumanager'), intdiv(self::MAX_STORE_BYTES, 1024 * 1024));
    }

    /**
     * Names of the image files settings refer to (raw settings: not cleaned, the files may be gone):
     * the files of the settings and the images in the own CSS.
     *
     * @return list<string>
     */
    public static function fileNamesOf(mixed $settings): array
    {
        $names = [];
        foreach (array_keys(self::FILE_KEYS) as $key) {
            $name = Cast::array($settings)[$key] ?? '';
            if (is_string($name) && preg_match(self::FILE_PATTERN, $name) === 1) {
                $names[] = $name;
            }
        }

        return array_values(array_unique(array_merge($names, self::cssFileNames(Cast::array($settings)['css'] ?? []))));
    }

    /**
     * Names of the image files a layout refers to (raw layout: not cleaned, the files may be gone):
     * the ones of its appearance and the images in the formatted texts of its own links (HtmlText).
     *
     * @return list<string>
     */
    public static function layoutFileNames(mixed $layout): array
    {
        $layout = Cast::array($layout);

        return array_values(array_unique(array_merge(
            is_array($layout['appearance'] ?? null) ? self::fileNamesOf($layout['appearance']) : [],
            HtmlText::layoutImageNames($layout),
        )));
    }

    /**
     * The image files of a layout for an export (its appearance and its texts, see
     * layoutFileNames()): name => content, base64-encoded.
     *
     * @return array<string, string>
     */
    public static function exportLayoutImages(mixed $layout): array
    {
        return self::imageContents(self::layoutFileNames($layout));
    }

    /**
     * Files of the image store by name ($names: see FILE_PATTERN): name => content, base64-encoded;
     * missing ones are left out.
     *
     * @param list<string> $names
     *
     * @return array<string, string>
     */
    private static function imageContents(array $names): array
    {
        $images = [];
        foreach ($names as $name) {
            if (preg_match(self::FILE_PATTERN, $name) === 1 && is_file(self::imagePath($name))) {
                $images[$name] = base64_encode(file_get_contents(self::imagePath($name)));
            }
        }

        return $images;
    }

    /**
     * Puts the images of an imported file into the image store (name => content, base64-encoded) and
     * returns the names they have there: name in the file => name in the store. Taken are only
     * names of FILE_PATTERN whose content is an image of the type of the name, within the limits of
     * a stored image (bytes: MAX_STORED_IMAGE_BYTES, as GD wrote it, which can be more than the
     * uploaded file; pixels: see pixelProblem()), can be decoded by GD and holds no hidden code (see
     * UploadScan); an old name (40 hexadecimal digits) must moreover be the SHA-1 of the content. Others
     * are left out (not in the result: the layout then shows none, see renameImages()).
     *
     * Where an image goes (placeFile()): the same content already in the store (under this or
     * any other name) – that file; else its name, if free; else its name with a number ("-2", …).
     * So a name taken here by another image never shows the wrong image: the layouts of the file
     * must be passed through renameImages() with the result before they are saved.
     *
     * Unlike an upload the file is not stored again by GD (the content stays as exported, so an old
     * name stays its SHA-1). The files were written by GD in the installation they come from (see
     * storeImage()); here they are checked.
     *
     * @return array<string, string>
     */
    public static function importImages(mixed $images): array
    {
        $names = [];
        // Running limits (see MAX_IMPORT_IMAGES): every entry of the file counts, also one that is
        // left out, so a file of refused entries is not read to its end either
        $count = 0;
        $bytes = 0;
        // A full store takes no new images (images already there by their SHA-1 name are still found)
        $full = self::storeFull();
        foreach (Cast::array($images) as $name => $content) {
            if (++$count > self::MAX_IMPORT_IMAGES) {
                break;
            }
            if (!is_string($name) || !self::isFileName($name)) {
                continue;
            }
            // An old name is the SHA-1 of its content: a file of this name holds this very content
            if (self::isHashName($name) && is_file(self::imagePath($name))) {
                $names[$name] = $name;
                continue;
            }
            // Base64 needs 4 characters for 3 bytes: a longer text cannot be within the limit
            if ($full || strlen(Cast::string($content)) > intdiv(self::MAX_STORED_IMAGE_BYTES * 4, 3) + 4) {
                continue;
            }
            try {
                $binary = base64_decode(Cast::string($content), true);
                if ($binary === '' || strlen($binary) > self::MAX_STORED_IMAGE_BYTES) {
                    continue;
                }
                $bytes += strlen($binary);
                if ($bytes > self::MAX_IMPORT_IMAGE_BYTES) {
                    break;
                }
                // An old name is the SHA-1 of the content (the first 40 characters); a new name
                // says nothing about the content
                if (self::isHashName($name) && sha1($binary) !== substr($name, 0, 40)) {
                    continue;
                }
                // (index 0, 1: width and height; index 2: the type of the image, one of the
                // IMAGETYPE_* constants; false if none)
                $info = @getimagesizefromstring($binary);
                $type = str_ends_with($name, '.png') ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
                if (!is_array($info) || $info[2] !== $type || self::pixelProblem($info[0], $info[1]) !== '') {
                    continue;
                }
                // Decoded once by GD: a file it cannot read would show no image anyway (throws then,
                // caught below; "@": no warning about broken files in GLPI's log)
                @imagecreatefromstring($binary);
                if (!is_dir(self::imageDir())) {
                    mkdir(self::imageDir(), 0o755, true);
                }
                $temporary = self::imageDir() . '/import-' . bin2hex(random_bytes(8)) . '.tmp';
                file_put_contents($temporary, $binary);
                if (UploadScan::problem($temporary) !== '') {
                    unlink($temporary);
                    continue;
                }
                $placed = self::placeFile($temporary, $name);
                if ($placed !== '') {
                    $names[$name] = $placed;
                }
            } catch (SafeExceptionInterface) {
                // Left out: the layout shows no own image there
            }
        }

        return $names;
    }

    /**
     * A raw layout (as in a file, not cleaned yet) with the names of the image store replaced as
     * $map says (name in the file => name in the store, see importImages(); '' = the image is left
     * out): the files of its appearance (FILE_KEYS), the url() of its own CSS and the images of the
     * formatted texts of its own links at any depth (sections, user menu, header, footer).
     *
     * $drop_unknown (import, synchronisation): a new name that is not in $map is left out too – the
     * file did not bring that image (or it was refused), and a file of that name here may be
     * another image. Old names (the SHA-1 of the content) stay: a file of that name here is the same
     * image. Cleaning the layout afterwards (Layout::sanitize()) removes images whose name is ''.
     *
     * @param array<mixed>          $layout
     * @param array<string, string> $map
     *
     * @return array<mixed>
     */
    public static function renameImages(array $layout, array $map, bool $drop_unknown = false): array
    {
        $rename = static function (string $name) use ($map, $drop_unknown): string {
            if (isset($map[$name])) {
                return $map[$name];
            }

            return $drop_unknown && !self::isHashName($name) ? '' : $name;
        };
        $appearance = $layout['appearance'] ?? null;
        if (is_array($appearance)) {
            foreach (array_keys(self::FILE_KEYS) as $key) {
                if (is_string($appearance[$key] ?? null) && self::isFileName($appearance[$key])) {
                    $appearance[$key] = $rename($appearance[$key]);
                }
            }
            if (is_array($appearance['css'] ?? null)) {
                foreach ($appearance['css'] as $part => $text) {
                    if (is_string($text)) {
                        // Each url() of the store whose name changes: in its one form (as
                        // sanitizeCss() writes it) with the new name (group 2 of CSS_URL_PATTERN);
                        // url("…/image/") without a name is refused by the cleaning, so the
                        // declaration is left out. Others stay as they are
                        $appearance['css'][$part] = Cast::string(preg_replace_callback(
                            self::CSS_URL_PATTERN,
                            static function (array $match) use ($rename): string {
                                $name = $rename(Cast::string($match[2] ?? ''));

                                return $name === ($match[2] ?? '') ? Cast::string($match[0] ?? '') : 'url("' . HtmlText::IMAGE_PATH . $name . '")';
                            },
                            $text,
                        ));
                    }
                }
            }
            $layout['appearance'] = $appearance;
        }

        return HtmlText::renameLayoutImages($layout, $rename);
    }

    /**
     * Removes the files of the image store no layout and no version refers to any more (by its
     * appearance or by an image in a formatted text, see LayoutRepository::appearanceFiles()) – except
     * ones younger than UNUSED_FILE_AGE (uploaded in the editor, not saved yet). Called after a
     * layout or its versions changed. Returns the number of removed files.
     */
    public static function collectGarbage(): int
    {
        $files = self::files();
        if ($files === []) {
            return 0;
        }
        $used = array_flip(LayoutRepository::appearanceFiles());
        $removed = 0;
        foreach ($files as $name => $path) {
            try {
                if (!isset($used[$name]) && filemtime($path) < time() - self::UNUSED_FILE_AGE) {
                    unlink($path);
                    $removed++;
                }
            } catch (SafeExceptionInterface) {
                // Not removed (rights): tried again next time
            }
        }

        return $removed;
    }

    /**
     * Whether a stored logo has a colour at its edges (corners and the middles of the sides, as
     * checkLogo()). False for a file that is missing or cannot be read.
     */
    private static function hasColouredEdges(string $file): bool
    {
        $path = self::imagePath($file);
        // (an image too large to decode here counts as without colour: nothing is reported)
        if ($file === '' || !is_file($path) || !self::canDecode($path)) {
            return false;
        }
        try {
            $image = @imagecreatefrompng($path);
        } catch (SafeExceptionInterface) {
            return false;
        }
        foreach (self::edgePixels($image) as [$x, $y]) {
            // GD: alpha 0 = opaque … 127 = fully transparent
            if (imagecolorsforindex($image, imagecolorat($image, $x, $y))['alpha'] < 120) {
                return true;
            }
        }

        return false;
    }

    /**
     * The menus whose own logo has a coloured background on a background image ("glpi", "panel"): it
     * stands out as a box. For settings stored before this was refused, or inherited by a layout. The
     * extra menu takes logo and image of GLPI's menu with the modes "glpi".
     *
     * @param Settings $settings
     *
     * @return list<string>
     */
    public static function logosOnImages(array $settings): array
    {
        $menus = [];
        $glpi_logo = $settings['logo'] === 'custom' ? $settings['logo_file'] : '';
        if ($settings['bg_image'] && self::hasColouredEdges($glpi_logo)) {
            $menus[] = 'glpi';
        }
        $panel_logo  = $settings['panel_logo'] === 'custom' ? $settings['panel_logo_file'] : ($settings['panel_logo'] === 'glpi' ? $glpi_logo : '');
        $panel_image = $settings['panel_bg_image'] === 'custom' || ($settings['panel_bg_image'] === 'glpi' && $settings['bg_image']);
        if ($panel_image && self::hasColouredEdges($panel_logo)) {
            $menus[] = 'panel';
        }

        return $menus;
    }

    /**
     * Why a file cannot be the logo (translated), or '' if it can: a PNG file of at most
     * MAX_LOGO_BYTES whose edges (corners and the middles of the sides) are transparent or have the
     * colour of the menu. With a background image in the menu ($on_image) only transparent ones: a
     * colour would stand out on the image as a box.
     */
    public static function checkLogo(string $file, string $menu_color, bool $on_image = false): string
    {
        $size = is_file($file) ? filesize($file) : 0;
        if ($size === 0) {
            return __('No file was uploaded.', 'menumanager');
        }
        if ($size > self::MAX_LOGO_BYTES) {
            return sprintf(__('The file is too large (at most %d MB).', 'menumanager'), self::MAX_LOGO_BYTES / 1024 / 1024);
        }
        // Index 2 of getimagesize() = type of the image (one of the IMAGETYPE_* constants)
        try {
            $info = @getimagesize($file);
        } catch (SafeExceptionInterface) {
            $info = null;
        }
        if ($info === null || $info[2] !== IMAGETYPE_PNG) {
            return __('Only PNG files can be used as the logo (no JPEG: it cannot have a transparent background).', 'menumanager');
        }
        $problem = self::pixelProblem($info[0], $info[1]);
        if ($problem !== '') {
            return $problem;
        }
        try {
            $image = @imagecreatefrompng($file);
        } catch (SafeExceptionInterface) {
            return __('The file is not a valid PNG image.', 'menumanager');
        }
        $menu = self::color($menu_color);
        foreach (self::edgePixels($image) as [$x, $y]) {
            $rgba = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            // GD: alpha 0 = opaque … 127 = fully transparent
            if ($rgba['alpha'] >= 120) {
                continue;
            }
            if ($on_image) {
                return __('The menu has a background image: the logo needs a transparent background.', 'menumanager');
            }
            if ($menu !== '' && self::distance([$rgba['red'], $rgba['green'], $rgba['blue']], self::rgb($menu)) <= self::COLOR_TOLERANCE) {
                continue;
            }

            return sprintf(
                __('The logo has a background that does not match the menu. Please use a PNG with a transparent background or with the background colour of the menu (%s).', 'menumanager'),
                $menu !== '' ? $menu : __('unknown', 'menumanager'),
            );
        }

        return '';
    }

    /**
     * Why an image of $width × $height pixels is not decoded ('' = it can be): more than
     * MAX_IMAGE_PIXELS, or more than PHP's free memory allows (GD needs BYTES_PER_PIXEL per pixel;
     * at most 80 % of the free memory is used, the rest is left for GLPI).
     */
    private static function pixelProblem(int $width, int $height): string
    {
        $pixels = $width * $height;
        $free   = self::memoryLimit() - memory_get_usage();
        if ($pixels <= self::MAX_IMAGE_PIXELS && $pixels * self::BYTES_PER_PIXEL <= $free * 0.8) {
            return '';
        }

        return sprintf(__('The image has too many pixels (%1$d × %2$d) to be processed here. Please use a smaller image.', 'menumanager'), $width, $height);
    }

    /**
     * Whether a stored image can be decoded by GD without exceeding the limits of pixelProblem()
     * (the store may hold files of older versions or imported ones). False if its size cannot be read.
     */
    private static function canDecode(string $path): bool
    {
        // Index 0 and 1 of getimagesize(): width and height (read from the header, nothing decoded)
        try {
            $info = @getimagesize($path);
        } catch (SafeExceptionInterface) {
            return false;
        }

        return $info !== null && self::pixelProblem($info[0], $info[1]) === '';
    }

    /**
     * PHP's memory limit in bytes (PHP_INT_MAX without a limit). The setting may have a unit:
     * "256M", "1G", "512K" or plain bytes; "-1" means no limit.
     */
    private static function memoryLimit(): int
    {
        $setting = trim(ini_get('memory_limit'));
        if ($setting === '' || $setting === '-1') {
            return PHP_INT_MAX;
        }
        // Last character: the unit (K, M or G, any case), each step a factor of 1024
        $unit = strtoupper(substr($setting, -1));
        $factor = match ($unit) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };

        return (int) $setting * $factor;
    }

    /**
     * Whether a logo of the image store has transparent edges (then it fits any background colour).
     */
    public static function logoIsTransparent(string $name): bool
    {
        // (an image too large to decode here counts as transparent, like a missing one)
        if (preg_match(self::FILE_PATTERN, $name) !== 1 || !is_file(self::imagePath($name)) || !self::canDecode(self::imagePath($name))) {
            return true;
        }
        try {
            $image = @imagecreatefrompng(self::imagePath($name));
        } catch (SafeExceptionInterface) {
            return true;
        }
        foreach (self::edgePixels($image) as [$x, $y]) {
            if (imagecolorsforindex($image, imagecolorat($image, $x, $y))['alpha'] < 120) {
                return false;
            }
        }

        return true;
    }

    /**
     * "Reset everything" and uninstallation: the image store is emptied (the settings go with the
     * layouts). Files of older versions of the plugin (logos and background images for all users
     * and personal ones) go too.
     */
    public static function reset(): void
    {
        foreach (self::files() as $path) {
            try {
                unlink($path);
            } catch (SafeExceptionInterface) {
            }
        }
        self::removeOldFiles();
    }

    /**
     * Files of the appearance of older versions of the plugin (one set for all users in
     * GLPI_PLUGIN_DOC_DIR/menumanager, personal ones in its folder users/<id>): removed.
     */
    public static function removeOldFiles(): void
    {
        $base = GLPI_PLUGIN_DOC_DIR . '/menumanager';
        try {
            // logo.png, panel-logo.png, bg-image(.png|.jpg), panel-/user-/footer-bg-image(.png|.jpg)
            $old = glob($base . '/{,users/*/}{logo.png,panel-logo.png,bg-image*,panel-bg-image*,user-bg-image*,footer-bg-image*}', GLOB_BRACE);
            foreach ($old as $path) {
                if (is_file(Cast::string($path))) {
                    unlink(Cast::string($path));
                }
            }
            foreach (glob($base . '/users/*', GLOB_ONLYDIR) as $directory) {
                @rmdir(Cast::string($directory));
            }
            if (is_dir($base . '/users')) {
                @rmdir($base . '/users');
            }
        } catch (SafeExceptionInterface) {
            // Not removed (rights): they do no harm
        }
    }

    /**
     * Corners and middles of the sides of an image.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function edgePixels(GdImage $image): array
    {
        $right  = max(0, imagesx($image) - 1);
        $bottom = max(0, imagesy($image) - 1);
        $mid_x  = intdiv($right, 2);
        $mid_y  = intdiv($bottom, 2);

        return [[0, 0], [$right, 0], [0, $bottom], [$right, $bottom], [$mid_x, 0], [$mid_x, $bottom], [0, $mid_y], [$right, $mid_y]];
    }

    /**
     * The image scaled down to fit $max_width × $max_height (default: the box of a logo;
     * transparency kept).
     */
    private static function fit(GdImage $image, int $max_width = self::LOGO_MAX_WIDTH, int $max_height = self::LOGO_MAX_HEIGHT): GdImage
    {
        $width  = imagesx($image);
        $height = imagesy($image);
        $scale  = min(1, $max_width / max(1, $width), $max_height / max(1, $height));
        if ($scale >= 1) {
            return $image;
        }
        $new_width  = max(1, (int) round($width * $scale));
        $new_height = max(1, (int) round($height * $scale));
        try {
            $scaled = imagecreatetruecolor($new_width, $new_height);
        } catch (SafeExceptionInterface) {
            return $image;
        }
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);

        return $scaled;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function rgb(string $color): array
    {
        return [(int) hexdec(substr($color, 1, 2)), (int) hexdec(substr($color, 3, 2)), (int) hexdec(substr($color, 5, 2))];
    }

    /**
     * Distance of two colours in RGB.
     *
     * @param array{0: int, 1: int, 2: int} $a
     * @param array{0: int, 1: int, 2: int} $b
     */
    private static function distance(array $a, array $b): float
    {
        return sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);
    }

    /**
     * Relative luminance (WCAG 2) of a colour "#rrggbb".
     */
    private static function luminance(string $color): float
    {
        $channels = array_map(static function (int $value): float {
            $channel = $value / 255;

            // sRGB to linear light
            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, self::rgb(self::color($color) !== '' ? $color : '#000000'));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
