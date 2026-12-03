/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Editor of a menu layout (templates/config.html.twig). The layout comes as JSON in
 * #mm-data (see ConfigController), is edited here and sent back as JSON in the hidden field
 * "layout" when the form is saved. Structure: see src/Layout.php.
 *
 * Order is changed by drag and drop (own implementation with the HTML5 drag events, so nested
 * lists – entries inside sections – work) or with the arrow buttons.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.1
 * @created   2026-10-23
 * @changed   2026-12-03
 */
(function () {
    'use strict';

    const dataElement = document.getElementById('mm-data');
    const editor = document.getElementById('mm-editor');
    if (!dataElement || !editor) {
        return;
    }

    const data = JSON.parse(dataElement.textContent);
    const t = data.i18n;

    /**
     * The form of a text for the number $count: texts with a number come from the server as
     * {one, other} (GLPI's _n(), see ConfigController::getEditorTexts()); the plural rules of the
     * page's language choose ("one" for 1 in German and English). A plain text is returned as it is.
     */
    function plural(text, count) {
        if (!text || typeof text === 'string') {
            return text || '';
        }
        let form = count === 1 ? 'one' : 'other';
        try {
            form = new Intl.PluralRules(document.documentElement.lang || undefined).select(count) === 'one' ? 'one' : 'other';
        } catch (error) {
            // (no or unknown language: 1 is singular)
        }
        return text[form] || text.other || '';
    }
    // A layout that came from the source of the synchronisation (data.sync_locked: why, see
    // Sync::isLocked()) is shown like a read-only one: no tools at the sections and entries, no
    // dragging, no edit dialog; the buttons that would change it stay clickable and say why (see
    // lockSyncedLayout() below). The server refuses changes anyway.
    if (data.sync_locked) {
        data.readonly = true;
    }
    // The Pro functions are switched off (trial over, no licence; see Pro): their settings are shown
    // but locked, their buttons show the note on Pro instead of acting (the server keeps the Pro
    // settings anyway, see ConfigController::keepPro())
    const proFrozen = !!data.pro_frozen;
    let sectors = data.layout.sectors;
    // Own appearance of the layout (see Appearance; settings dialog, tabs of the menus), or null:
    // it takes the one of the next level (data.appearance_inherited). Its parts listed in "inherit"
    // (Appearance::PARTS) likewise, each on its own. Saved with the layout.
    let appearance = data.appearance || null;
    // Choosing several entries ("Select several", see bulk()): on/off and the chosen entries
    let selectMode = false;
    const selected = new Set();
    // A layout taken over from another profile is shown unsaved
    let dirty = !!data.dirty;

    // Profiles an own section, link or separator can be limited to: id => name (empty in the
    // layout of a single profile)
    const profiles = data.profiles || {};
    // Groups and entities it can be limited to: id => full name (empty in own menus)
    const groups = data.groups || {};
    const entities = data.entities || {};
    // Today as "YYYY-MM-DD" (local date), for the period of own entries
    const today = (() => {
        const now = new Date();
        return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
    })();

    // Collapsed sections (ids), kept per interface in the browser
    const collapsedKey = 'menumanager.collapsed.' + data.interface;
    const collapsed = new Set(readStorage(collapsedKey));
    let searchTerm = '';
    // Filter by plugin (field next to the search, see updatePluginFilter()): "" = all entries
    let pluginFilter = '';
    // Filter by properties (button "Filter" next to the search, see PROPERTIES): keys of the
    // properties the entries must have ("with") and must not have ("without"). Kept in the browser
    // as one list, "+key" for "with" and "-key" for "without" (keys not known any more are dropped).
    const propertyFilterKey = 'menumanager.propertyfilter';
    const propertyFilter = {with: [], without: []};

    // DOM element of a section or entry => its object in "sectors".
    const nodes = new WeakMap();

    // ---------------------------------------------------------------- helpers

    /**
     * Creates an element. attrs: attributes ("class", "title", data-..., aria-...),
     * except "text" (text content) and "on" ({event: handler}).
     */
    function el(tag, attrs, children) {
        const element = document.createElement(tag);
        for (const [name, value] of Object.entries(attrs || {})) {
            if (value === null || value === undefined || value === false) {
                continue;
            }
            if (name === 'text') {
                element.textContent = value;
            } else if (name === 'on') {
                for (const [event, handler] of Object.entries(value)) {
                    element.addEventListener(event, handler);
                }
            } else {
                element.setAttribute(name, value === true ? '' : value);
            }
        }
        for (const child of children || []) {
            if (child) {
                element.append(child);
            }
        }
        return element;
    }

    /**
     * Small icon button of the toolbar of a section or entry. options: {disabled, danger}.
     * "data-mm-action" names what it does (from its icon, e.g. "arrow-up", "eye"), so the focus can
     * be put back on it after the editor is drawn again (see render()).
     */
    function button(icon, title, handler, options) {
        return el('button', {
            type: 'button',
            class: 'btn btn-sm btn-ghost-secondary' + (options && options.danger ? ' text-danger' : ''),
            title: title,
            'aria-label': title,
            // "ti ti-eye-off" and "ti ti-eye" are the same button (hide / show)
            'data-mm-action': icon.replace(/^ti ti-/, '').replace(/-off$/, ''),
            disabled: !!(options && options.disabled),
            on: {click: handler},
        }, [el('i', {class: icon, 'aria-hidden': 'true'})]);
    }

    function badge(text, kind, title) {
        return el('span', {class: 'badge bg-' + kind + '-lt', text: text, title: title || null});
    }

    // Plugins the entries and sections of GLPI come from (PluginMenu::origins()): entry id or
    // section key => plugin key, plugin key => name
    const plugins = data.plugins || {entries: {}, sectors: {}, names: {}};

    /** Key of the plugin an entry (or, with isSector, a section) of GLPI comes from, or ''. */
    function pluginOf(node, isSector) {
        if (!node || node.custom || node.usermenu) {
            return '';
        }
        return (isSector ? plugins.sectors[node.id] : plugins.entries[node.id]) || '';
    }

    /** Badge "Plugin: <name>" of an entry or section of a plugin, or null. */
    function pluginBadge(node, isSector) {
        const key = pluginOf(node, isSector);
        if (key === '') {
            return null;
        }
        const name = plugins.names[key] || key;
        return badge(t.badge_plugin.replace('%s', name), 'indigo', t.badge_plugin_hint.replace('%s', name));
    }

    /** Id of an own section or link: "c" and 10 random lowercase letters/digits (see Layout::CUSTOM_ID_PATTERN). */
    function newId() {
        const random = new Uint8Array(10);
        window.crypto.getRandomValues(random);
        return 'c' + Array.from(random, (value) => (value % 36).toString(36)).join('');
    }

    /** Value stored in the browser (localStorage), or [] if not available (private mode, ...). */
    function readStorage(key) {
        try {
            const value = JSON.parse(window.localStorage.getItem(key) || '[]');
            return Array.isArray(value) ? value : [];
        } catch (error) {
            return [];
        }
    }

    function writeStorage(key, value) {
        try {
            window.localStorage.setItem(key, JSON.stringify(value));
        } catch (error) {
            // Not stored: the sections are expanded again next time.
        }
    }

    /**
     * Keeps the place a dialog was scrolled to ($modal: the edit dialog or the settings), per tab
     * ($activeTab() names the tab shown), for the session of the browser tab (sessionStorage): when
     * the dialog opens again, or a tab is chosen again, its content is scrolled back to where it was.
     * Bootstrap scrolls the content to the top each time it shows a dialog: the place is set right
     * after that (when the dialog gets its class "show", before it is painted), so nothing jumps.
     * While the dialog opens or changes its tab, the scrolling it does itself is not recorded (the
     * content may shrink then and the browser moves it). Returns {restore()} for tabs changed without
     * Bootstrap's events.
     */
    function rememberDialogScroll(modal, activeTab) {
        const body = modal ? modal.querySelector(':scope > .modal-dialog > .modal-content > .modal-body') : null;
        if (!body) {
            return {restore: () => {}};
        }
        const key = 'menumanager.scroll.' + modal.id;
        let positions = {};
        try {
            positions = JSON.parse(window.sessionStorage.getItem(key) || '{}') || {};
        } catch (error) {
            positions = {};
        }
        const store = () => {
            try {
                window.sessionStorage.setItem(key, JSON.stringify(positions));
            } catch (error) {
                // Not stored (storage blocked): the dialog opens at the top next time
            }
        };
        // No recording while the dialog is hidden, opening or changing its tab
        let quiet = true;
        let timer = 0;
        body.addEventListener('scroll', () => {
            const tab = activeTab();
            if (quiet || !tab) {
                return;
            }
            positions[tab] = Math.round(body.scrollTop);
            window.clearTimeout(timer);
            timer = window.setTimeout(store, 200);
        }, {passive: true});
        const restore = () => {
            quiet = true;
            const tab = activeTab();
            body.scrollTop = tab && positions[tab] > 0 ? positions[tab] : 0;
            // (the scroll event of this change comes with the next frames: recorded again after them)
            window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
                quiet = !modal.classList.contains('show');
            }));
        };
        let opening = false;
        modal.addEventListener('show.bs.modal', (event) => {
            if (event.target === modal) {
                quiet = true;
                opening = true;
            }
        });
        // Bootstrap: display, scrolled to the top, then the class "show" – the observer runs after that
        // (before the browser paints)
        if (window.MutationObserver) {
            new MutationObserver(() => {
                if (opening && modal.classList.contains('show')) {
                    opening = false;
                    restore();
                }
            }).observe(modal, {attributes: true, attributeFilter: ['class']});
        }
        modal.addEventListener('shown.bs.modal', (event) => {
            if (event.target === modal) {
                opening = false;
                restore();
            }
        });
        modal.addEventListener('hide.bs.modal', (event) => {
            if (event.target === modal) {
                window.clearTimeout(timer);
                store();
                quiet = true;
            }
        });
        modal.addEventListener('show.bs.tab', () => {
            quiet = true;
        });
        modal.addEventListener('shown.bs.tab', restore);
        return {restore: restore};
    }

    function isSeparator(node) {
        return node.custom && node.kind === 'separator';
    }

    /** Name shown for a section or entry: own one for the user's language, own one, or GLPI's. */
    function nameOf(node) {
        const own = (node.labels && node.labels[data.language]) || node.label;
        if (isSeparator(node)) {
            return own || t.separator_line;
        }
        return own || node.title || node.id;
    }

    /** Names of the profiles a node is limited to, or '' (all profiles). */
    function profileNames(node) {
        return (node.profiles || []).map((id) => profiles[id] || '#' + id).join(', ');
    }

    /**
     * A date "YYYY-MM-DD" in the date format the user chose in GLPI, as GLPI shows dates
     * (Html::convDate(); data.date_format: 0 = YYYY-MM-DD, 1 = DD-MM-YYYY, 2 = MM-DD-YYYY).
     */
    function formatDate(date) {
        const [year, month, day] = date.split('-');
        if (data.date_format === 1) {
            return day + '-' + month + '-' + year;
        }
        return data.date_format === 2 ? month + '-' + day + '-' + year : date;
    }

    /** "Changes – Create" for a required right "change:4" (see Layout::sanitizeRight()). */
    function rightText(value) {
        const [name, bit] = String(value).split(':');
        const right = (data.rights || []).find((choice) => choice.name === name);
        const level = (data.right_levels || []).find((choice) => String(choice.value) === bit);
        return (right ? right.label : name) + ' – ' + (level ? level.label : bit);
    }

    /**
     * Badges of the limits of a node: profiles, groups, entities, users, right, period (marked when
     * it is over or has not begun yet).
     */
    function limitBadges(node) {
        const badges = [];
        if (property('profiles', node)) {
            badges.push(badge(t.badge_profiles.replace('%s', profileNames(node)), 'cyan'));
        }
        const names = (ids, choices) => ids.map((id) => choices[id] || '#' + id).join(', ');
        if (property('groups', node)) {
            badges.push(badge(t.badge_groups.replace('%s', names(node.groups, groups)), 'cyan'));
        }
        if (property('entities', node)) {
            badges.push(badge(t.badge_entities.replace('%s', names(node.entities, entities)), 'cyan'));
        }
        if ((node.users || []).length > 0) {
            badges.push(badge(t.badge_users.replace('%s', node.users.join(', ')), 'cyan'));
        }
        if ((node.not_users || []).length > 0) {
            badges.push(badge(t.badge_not_users.replace('%s', node.not_users.join(', ')), 'cyan'));
        }
        if (property('right', node)) {
            badges.push(badge(t.badge_right.replace('%s', rightText(node.right)), 'cyan'));
        }
        if (property('required', node)) {
            badges.push(badge(t.badge_required, 'red', t.badge_required_hint));
        }
        // Imported: limited to profiles none of which exists here (hidden, see Transfer::adapt())
        if ((node.lost_profiles || []).length > 0) {
            badges.push(badge(t.badge_lost_profiles.replace('%s', node.lost_profiles.join(', ')), 'warning', t.badge_lost_profiles_hint));
        }
        if (property('period', node)) {
            let text = node.from && node.until
                ? t.badge_period.replace('%1$s', formatDate(node.from)).replace('%2$s', formatDate(node.until))
                : (node.from ? t.badge_from.replace('%s', formatDate(node.from)) : t.badge_until.replace('%s', formatDate(node.until)));
            let colour = 'teal';
            if (property('expired', node)) {
                text = t.badge_expired + ' (' + text + ')';
                colour = 'secondary';
            } else if (node.from && node.from > today) {
                colour = 'orange';
            }
            badges.push(badge(text, colour));
        }
        return badges;
    }

    /**
     * Badge with the number of clicks of an entry (usage statistics, shared layouts only). In the
     * header and the footer only own links have one (a section of the main menu there counts in
     * its entries, the parts of GLPI's top bar not at all), in the user menu not the choices of
     * profile and language (see Stats::countedEntries()).
     */
    function clicksBadge(entry, sector) {
        if (!data.stats || !data.stats.enabled || isSeparator(entry)) {
            return null;
        }
        if ((isBar(sector) && !entry.custom) || (sector && sector.usermenu && ['profile', 'language'].includes(entry.key))) {
            return null;
        }
        const clicks = Number((data.stats.clicks || {})[entry.id] || 0);
        const last = (data.stats.last || {})[entry.id] || '';
        // Since when, of which profiles, and the day of the last click
        const title = (data.stats.since ? t.stats_since.replace('%s', data.stats.since) : t.stats_none)
            + ' – ' + (data.stats.of_profile ? t.stats_of_profile : t.stats_all_profiles)
            + (last ? ' – ' + t.stats_last.replace('%s', formatDate(last)) : '');
        return el('span', {class: 'badge bg-transparent text-secondary border mm-clicks' + (clicks === 0 ? ' mm-clicks-none' : ''), title: title, text: t.clicks.replace('%d', String(clicks))});
    }

    function isRenamed(node) {
        return !node.custom && (node.label !== '' || Object.keys(node.labels || {}).length > 0);
    }

    // ---------------------------------------------------------------- properties of sections and entries

    /** Whether a node has a name of its own (a separator with one is a heading). */
    function hasOwnName(node) {
        return !!node.label || Object.keys(node.labels || {}).length > 0;
    }

    /**
     * The properties of sections and entries: what the badges of their rows say (renderSector(),
     * renderEntry(), renderBar(), limitBadges() ask property()) and what the filter by properties
     * offers (button "Filter" next to the search, see applySearch()) – one table, so both agree.
     * In the order the filter suggests them. Each: key => [name in the filter (key of the texts),
     * test(node, list)]; $list is the section, bar or user menu the entry is in, or null when $node
     * is a section itself (also the user menu, the header and the footer).
     */
    const PROPERTIES = {
        link: ['prop_link', (node, list) => !!list && !!node.custom && !isSeparator(node) && !node.text],
        section: ['prop_section', (node, list) => !list && !!node.custom && !isBar(node) && !node.usermenu],
        separator: ['prop_separator', (node, list) => !!list && isSeparator(node) && !hasOwnName(node)],
        heading: ['prop_heading', (node, list) => !!list && isSeparator(node) && hasOwnName(node)],
        text: ['prop_text', (node, list) => !!list && !!node.custom && !!node.text],
        renamed: ['prop_renamed', (node) => isRenamed(node) && !isBar(node) && !node.usermenu],
        // An entry of GLPI moved into another section (or into the user menu, a bar)
        moved: ['prop_moved', (node, list) => !!list && !node.custom && !!node.sector && node.sector !== list.id && !WIDGETS[node.kind] && node.kind !== 'section'],
        other_page: ['prop_other_page', (node, list) => !!list && !node.custom && !!node.url],
        hidden: ['prop_hidden', (node) => !!node.hidden],
        embed: ['prop_embed', (node, list) => !!list && !!node.custom && node.target === 'embed'],
        newtab: ['prop_newtab', (node, list) => !!list && node.target === 'blank'],
        qr: ['prop_qr', (node, list) => !!list && !!node.custom && !!node.qr],
        home: ['prop_home', (node) => !!node.home],
        panel: ['prop_panel', (node, list) => !list && !!node.panel],
        // In a bar or the user menu: the entries in it, and the sections of the main menu shown there
        header: ['prop_header', (node, list) => (list ? !!list.header : headerSectorIds().includes(node.id))],
        footer: ['prop_footer', (node, list) => (list ? !!list.footer : footerSectorIds().includes(node.id))],
        usermenu: ['prop_usermenu', (node, list) => (list ? !!list.usermenu : !!node.in_usermenu)],
        // Fixed at the edge of the window: the bar, and so everything in it
        fixed: ['prop_fixed', (node, list) => (list ? isBar(list) && !!list.fixed : isBar(node) && !!node.fixed)],
        widget: ['prop_widget', (node, list) => !!list && isBar(list) && !!WIDGETS[node.kind]],
        icon_only: ['prop_icon_only', (node, list) => !!list && canBeIconOnly(list, node) && !!node.icon_only],
        description: ['prop_description', (node) => !!node.description],
        shortcut: ['prop_shortcut', (node) => !!node.shortcut],
        tag: ['prop_tag', (node) => !!node.tag],
        color: ['prop_color', (node) => !!node.color],
        count: ['prop_count', (node) => !!node.count],
        collapse: ['prop_collapse', (node) => !!node.collapse],
        noheader: ['prop_noheader', (node) => !!node.noheader],
        hidemenus: ['prop_hidemenus', (node) => !!node.hidemenus],
        nofooter: ['prop_nofooter', (node) => !!node.nofooter],
        profiles: ['prop_profiles', (node) => (node.profiles || []).length > 0],
        groups: ['prop_groups', (node) => (node.groups || []).length > 0],
        entities: ['prop_entities', (node) => (node.entities || []).length > 0],
        right: ['prop_right', (node) => !!node.right],
        users: ['prop_users', (node) => (node.users || []).length > 0 || (node.not_users || []).length > 0],
        period: ['prop_period', (node) => !!(node.from || node.until)],
        // (its last day is over)
        expired: ['prop_expired', (node) => !!node.until && node.until < today],
        required: ['prop_required', (node) => !!node.required],
        // Uses a Pro function (Pro::features()): limits other than profiles, period, required, start
        // page, number of results, embedded website, QR code, or in the header (a Pro function as a whole)
        pro: ['prop_pro', (node, list) => ['groups', 'entities', 'right', 'users', 'period', 'required', 'home', 'count', 'embed', 'qr', 'header'].some((key) => property(key, node, list))
            || (!list && !!node.header)],
        plugin: ['prop_plugin', (node, list) => pluginOf(node, !list) !== ''],
        // Not in GLPI's menu (any more), also because its plugin is deactivated
        unavailable: ['prop_unavailable', (node) => node.available === false],
        plugin_inactive: ['prop_plugin_inactive', (node, list) => !!list && node.available === false && !node.custom && !!(plugins.inactive || {})[node.id]],
        isnew: ['prop_isnew', (node) => !!node.isnew],
    };

    /** Whether a node (section, or entry in $list) has a property of PROPERTIES. */
    function property(key, node, list) {
        return !!PROPERTIES[key] && PROPERTIES[key][1](node, list || null);
    }

    function iconOf(node) {
        if (isSeparator(node)) {
            return 'ti ti-separator-horizontal';
        }
        // Without an own icon: own sections a folder, own links a link (Layout::SECTOR_ICON, DEFAULT_ICON)
        return node.icon || node.nicon || (node.custom ? (node.entries ? 'ti ti-folder' : 'ti ti-link') : '');
    }

    /**
     * Same rules as Layout::sanitizeUrl(): "/page" of this GLPI, http(s):// address, e-mail
     * (mailto:) or phone (tel:) link.
     */
    function isValidUrl(url) {
        // Phone numbers may be typed with spaces (removed when saved, see Layout::sanitizeUrl())
        if (/^tel:/i.test(url)) {
            url = 'tel:' + url.substring(4).replace(/\s+/g, '');
        }
        // [\s"'<>`\\] = whitespace, quotes, angle brackets, backtick, backslash: not allowed
        if (url === '' || /[\s"'<>`\\]/.test(url)) {
            return false;
        }
        // ^https?:\/\/[^\/?#]+ = "http://" or "https://" and a host; ^\/(?!\/) = "/" but not "//";
        // ^mailto:(?=.)[^\/?#]*(\?[^#]*)?$ = "mailto:", recipients, optional "?subject=…" (no fragment);
        // ^tel:\+?[0-9][0-9().\/-]*$ = "tel:", optional "+", digits and the separators ( ) . / -
        return /^https?:\/\/[^/?#]+/i.test(url) || /^\/(?!\/)/.test(url)
            || /^mailto:(?=.)[^/?#]*(\?[^#]*)?$/i.test(url) || /^tel:\+?[0-9][0-9()./-]*$/i.test(url);
    }

    /**
     * Why an address is not valid (the matching message), or '' if it is valid (see isValidUrl()).
     * The message names the actual problem of the kind of address the input starts with.
     */
    function urlProblem(url) {
        if (isValidUrl(url)) {
            return '';
        }
        // ^mailto: / ^tel: / ^https?: = the kind of address the input starts with (any case)
        if (/^mailto:/i.test(url)) {
            return t.url_invalid_mailto;
        }
        if (/^tel:/i.test(url)) {
            return t.url_invalid_tel;
        }
        // [\s"'<>`\\] = whitespace, quotes, angle brackets, backtick, backslash
        if ((/^https?:/i.test(url) || url.startsWith('/')) && /[\s"'<>`\\]/.test(url)) {
            return t.url_invalid_chars;
        }
        // "//host" (without protocol) or "http:" without "//" and a host
        if (/^https?:/i.test(url) || url.startsWith('//')) {
            return t.url_invalid_web;
        }
        return t.url_invalid;
    }

    /** Whether the address is an e-mail or phone link (opened by another program, see Layout::isAppUrl()). */
    function isAppUrl(url) {
        // ^(mailto|tel): = starts with "mailto:" or "tel:" (any case)
        return /^(mailto|tel):/i.test(url);
    }

    /** Saved search of GLPI the address opens, or null (see ConfigController::getSavedSearches()). */
    function searchFor(url) {
        return (data.searches || []).find((search) => search.url === url) || null;
    }

    /**
     * Target of GLPI an address leads to (same rules as LinkTargets::parse()), or null:
     * {kind: "search"|"form"|"kb"|"document", id} or {kind: "ticket", type, category}.
     */
    function parseTarget(url) {
        let match;
        if (isSavedSearchUrl(url)) {
            return {kind: 'search', id: Number(url.split('=').pop())};
        }
        // ^\/Form\/Render\/(\d+)$ = GLPI's page to fill in a form
        if ((match = /^\/Form\/Render\/(\d+)$/.exec(url))) {
            return {kind: 'form', id: Number(match[1])};
        }
        // Article of the knowledge base in the standard (knowbaseitem.form) or simplified (helpdesk.faq) interface
        if ((match = /^\/front\/(?:knowbaseitem\.form|helpdesk\.faq)\.php\?id=(\d+)$/.exec(url))) {
            return {kind: 'kb', id: Number(match[1])};
        }
        // Download of the file of a document
        if ((match = /^\/front\/document\.send\.php\?docid=(\d+)$/.exec(url))) {
            return {kind: 'document', id: Number(match[1])};
        }
        // New ticket: optionally "?type=1|2", optionally followed by "&itilcategories_id=…", or only "?itilcategories_id=…"
        if ((match = /^\/front\/ticket\.form\.php(?:\?type=([12])(?:&itilcategories_id=(\d+))?|\?itilcategories_id=(\d+))?$/.exec(url))) {
            return {kind: 'ticket', type: Number(match[1] || 0), category: Number(match[2] || match[3] || 0)};
        }
        return null;
    }

    /** Address of a new ticket (same as LinkTargets::ticketUrl()): type and category only if set. */
    function ticketUrl(type, category) {
        const parameters = [];
        if (type === 1 || type === 2) {
            parameters.push('type=' + type);
        }
        if (category > 0) {
            parameters.push('itilcategories_id=' + category);
        }
        return '/front/ticket.form.php' + (parameters.length > 0 ? '?' + parameters.join('&') : '');
    }

    const targets = data.targets || {};
    const ticketTargets = targets.ticket || {types: [], categories: []};

    /** Choices of a kind of target: {url, name, group} (saved searches grouped by their type). */
    function choicesOf(kind) {
        if (kind === 'search') {
            return (data.searches || []).map((search) => ({url: search.url, name: search.name + (search.private ? ' (' + t.private_search + ')' : ''), group: search.type}));
        }
        return targets[kind] || [];
    }

    /** Kinds offered in the dialog: those with choices; a new ticket only in the standard interface. */
    function availableKinds() {
        return ['search', 'form', 'ticket', 'kb', 'document'].filter((kind) => (kind === 'ticket' ? ticketTargets.types.length > 0 : choicesOf(kind).length > 0));
    }

    /** Whether the address loads a saved search of GLPI (same rule as Layout::savedSearchId()). */
    function isSavedSearchUrl(url) {
        // ^\/front\/savedsearch\.php\?action=load&id=\d+$ = exactly GLPI's link to load a saved search
        return /^\/front\/savedsearch\.php\?action=load&id=\d+$/.test(url);
    }

    /** Text shown for the address of a link: the name of its target of GLPI, or the address. */
    function urlText(url) {
        const search = searchFor(url);
        if (search) {
            return t.saved_search.replace('%s', search.name);
        }
        const target = parseTarget(url);
        if (target && target.kind === 'ticket') {
            const type = ticketTargets.types.find((item) => item.value === target.type);
            const category = ticketTargets.categories.find((item) => item.id === target.category);
            return [t.target_ticket, type ? type.name : '', category ? category.name : ''].filter((part) => part !== '').join(' – ');
        }
        if (target && t['target_' + target.kind]) {
            const choice = choicesOf(target.kind).find((item) => item.url === url);
            if (choice) {
                return t['target_' + target.kind].replace('%s', choice.name);
            }
        }
        return url;
    }

    function markDirty() {
        setDirty(true);
        remember();
    }

    // ---------------------------------------------------------------- undo / redo
    // Every change (markDirty()) is kept as a snapshot of the menu; "Undo" and "Redo" (buttons,
    // Ctrl+Z / Ctrl+Y) go back and forth between them. Only in the browser, until the page is left.
    const HISTORY_LIMIT = 100;
    let history = [];
    let historyIndex = -1;
    // The menu as it is saved (snapshot() of the opened state), or null when the editor opened with
    // unsaved changes already (e.g. a layout taken over). A step equal to it is "saved"; this is kept
    // apart from history[0], as the oldest steps are dropped after HISTORY_LIMIT changes.
    let savedSnapshot = null;

    /** The menu as text: the sections, the user menu, the footer and the appearance (all that "Save" sends). */
    function snapshot() {
        return JSON.stringify({sectors: sectors, usermenu: userMenu ? userMenu.entries : null, footer: footerState(), header: headerState(), appearance: appearance});
    }

    /** Keeps the current state as a step (a newer step after an undo is dropped). */
    function remember() {
        const current = snapshot();
        if (history[historyIndex] === current) {
            return;
        }
        history = history.slice(0, historyIndex + 1);
        history.push(current);
        if (history.length > HISTORY_LIMIT) {
            history.shift();
        }
        historyIndex = history.length - 1;
        updateUndoButtons();
    }

    /** Goes to a kept step: the menu as it was then (unsaved unless it is the opened state). */
    function restoreStep(index) {
        if (index < 0 || index >= history.length || index === historyIndex) {
            return;
        }
        const state = JSON.parse(history[index]);
        historyIndex = index;
        // The entries are new objects now: the choice of several entries starts again
        selected.clear();
        sectors = state.sectors;
        if (userMenu && Array.isArray(state.usermenu)) {
            userMenu.entries = state.usermenu;
        }
        if (footer && state.footer) {
            Object.assign(footer, state.footer);
        }
        if (header && state.header) {
            Object.assign(header, state.header);
        }
        appearance = state.appearance || null;
        // The own CSS shown on the page follows (only while the editor previews it)
        refreshOwnCssPreview();
        render();
        // Unsaved unless the step is exactly the saved state (not just "the oldest kept step")
        setDirty(savedSnapshot === null || history[index] !== savedSnapshot);
        updateBulkBar();
        updateUndoButtons();
    }

    function undo() {
        restoreStep(historyIndex - 1);
        announce(t.undone);
    }

    function redo() {
        restoreStep(historyIndex + 1);
        announce(t.redone);
    }

    /** Undo / redo only while there is a step to go to. */
    function updateUndoButtons() {
        const undoButton = document.getElementById('mm-undo');
        const redoButton = document.getElementById('mm-redo');
        if (undoButton) {
            undoButton.disabled = historyIndex <= 0;
        }
        if (redoButton) {
            redoButton.disabled = historyIndex >= history.length - 1;
        }
    }

    /** Remembers whether there are unsaved changes and shows or hides the hints about them (top and bottom). */
    function setDirty(value) {
        dirty = value;
        document.querySelectorAll('.mm-unsaved').forEach((hint) => smoothToggle(hint, !dirty || !!data.readonly));
    }

    // ---------------------------------------------------------------- rendering

    /** The entry of the editor itself (Layout::EDITOR_ENTRY_ID): it always opens the editor. */
    function isEditorEntry(entry) {
        return !entry.custom && entry.id === data.editor_entry;
    }

    /**
     * Message as GLPI's toast, bottom right (dialogs.js): level "error" for something that failed or
     * is not possible, "info" for neutral news (e.g. "nothing was changed"), else a warning.
     */
    function notify(message, level) {
        if (window.MenuManagerDialogs) {
            const chapter = helpFor(message);
            window.MenuManagerDialogs.notify(message, level, chapter ? {key: chapter, label: t.help_more} : null);
        }
    }

    // Messages explained in the help: key of the text (data.i18n) => chapter of the help
    const MESSAGE_HELP = {
        // (a section of a chapter where one explains it, see help.html.twig)
        url_invalid: 'links-address', url_invalid_mailto: 'links-address', url_invalid_tel: 'links-address', url_invalid_chars: 'links-address', url_invalid_web: 'links-address',
        url_internal: 'links-address', text_required: 'links-content', paste_failed: 'links',
        label_required: 'arrange', bulk_delete_none: 'arrange', footer_section_present: 'footer-bar', header_hide_needs_usermenu: 'header-bar',
        period_invalid: 'limits-period', copy_no_target: 'layouts-copy',
        import_invalid: 'versions', compare_failed: 'versions', pro_locked: 'faq-pro-after', pro_locked_note: 'faq-pro-after',
        support_pro_only: 'faq-pro-unlock',
        appearance_later: 'appearance-personal', appearance_with_layout: 'appearance',
        appearance_logo_missing: 'appearance-glpi', appearance_image_missing: 'appearance-glpi', reset_wrong: 'appearance-general', reset_nothing: 'appearance-general',
    };

    /** Chapter of the help that explains a message ('' if none, or if the help does not have it for this user). */
    function helpFor(message) {
        const key = Object.keys(MESSAGE_HELP).find((name) => t[name] && t[name] === message);
        const chapter = key ? MESSAGE_HELP[key] : '';
        return chapter && document.getElementById('mm-help-' + chapter) ? chapter : '';
    }

    /**
     * A "?" opening the help at a chapter or section (as the macro of help_button.html.twig; null if
     * the help does not have it for this user).
     */
    function helpButton(key, topic) {
        if (!document.getElementById('mm-help-' + key)) {
            return null;
        }
        const label = t.help_topic.replace('%s', topic);
        return el('button', {type: 'button', class: 'btn btn-link btn-sm p-0 ms-1 align-baseline mm-help-button', 'data-mm-help': key, title: label, 'aria-label': label},
            [el('i', {class: 'ti ti-help-circle', 'aria-hidden': 'true'})]);
    }

    /** Link "More in the help" to a chapter (opened by the click handler of "[data-mm-help]"). */
    function helpLink(chapter) {
        return el('a', {href: '#', class: 'ms-1 mm-message-help', 'data-mm-help': chapter, text: t.help_more});
    }

    /**
     * Shows ($hidden false) or hides nodes (sections or entries). Showing one hidden on import because
     * none of its profiles exists here ("lost_profiles", see Transfer::adapt()) asks first: without
     * profiles it would be visible to all profiles. $done runs after they were changed – at once
     * without a question (the editor is drawn again right away, as for every other change), else
     * only when the question was confirmed.
     */
    function setHidden(list, hidden, done) {
        const apply = () => {
            list.forEach((node) => {
                node.hidden = hidden;
            });
            done();
        };
        const lost = hidden ? [] : list.filter((node) => node.hidden && (node.lost_profiles || []).length > 0);
        if (lost.length === 0) {
            apply();
            return;
        }
        ask(t.lost_profiles_show.replace('%s', lost.map((node) => nameOf(node) + ' (' + node.lost_profiles.join(', ') + ')').join(', ')), {ok: t.show})
            .then((confirmed) => {
                if (confirmed) {
                    apply();
                }
            });
    }

    /**
     * Asks a question in a dialog of the plugin (dialogs.js, in the style of GLPI; not the browser's
     * confirm()). danger: the button to confirm in red, for deleting and discarding.
     * Resolves with true (confirmed) or false.
     */
    function ask(message, options) {
        const settings = options || {};
        if (!window.MenuManagerDialogs) {
            return Promise.resolve(false);
        }
        return window.MenuManagerDialogs.confirm({
            title: t.confirm_title,
            message: message,
            ok: settings.ok || (settings.danger ? t.delete : t.confirm_ok),
            cancel: t.cancel,
            danger: !!settings.danger,
        });
    }

    // The user menu (top right, see UserMenu): a "section" at the top of the editor, with the
    // users who may change the layout. Not moved with the sections; its entries stay in it.
    const userMenu = Array.isArray(data.usermenu) ? {id: 'usermenu', custom: false, usermenu: true, hidden: false, label: '', labels: {}, icon: '', title: t.user_menu, nicon: 'ti ti-user-circle', entries: data.usermenu} : null;
    // The footer (see Footer): a "section" at the bottom of the editor, with links next to each
    // other on the pages; hidden, fixed at the bottom of the window and aligned (its own settings);
    // also sections of the main menu ("kind" "section": shown there instead of in the main menu)
    const footer = data.footer ? {id: 'footer', custom: false, footer: true, hidden: !!data.footer.hidden, fixed: !!data.footer.fixed,
        full: !!data.footer.full, align: data.footer.align || 'spread', label: '', labels: {}, icon: '', title: t.footer, nicon: 'ti ti-layout-bottombar', entries: data.footer.entries || []} : null;
    // The header (see Header): the same kind of "section" at the top of the editor (below the user
    // menu), also with the parts of GLPI's top bar (WIDGETS) and "hide_glpi" (GLPI's top bar hidden)
    const header = data.header ? {id: 'header', custom: false, header: true, hidden: !!data.header.hidden, fixed: !!data.header.fixed, hide_glpi: !!data.header.hide_glpi, full: !!data.header.full, search_expand: !!data.header.search_expand,
        align: data.header.align || 'spread', label: '', labels: {}, icon: '', title: t.header, nicon: 'ti ti-layout-navbar', entries: data.header.entries || []} : null;
    const FOOTER_ALIGNS = {left: 'ti ti-align-left', center: 'ti ti-align-center', right: 'ti ti-align-right', spread: 'ti ti-align-justified'};
    // Parts of GLPI's top bar the header can hold (Footer::WIDGETS) and their icons
    const WIDGETS = {breadcrumbs: 'ti ti-route', search: 'ti ti-search', usermenu: 'ti ti-user-circle'};

    /**
     * Whether $list is the header while it is locked: the header as a whole is a Pro function, so
     * while the Pro functions are switched off nothing of it can be changed (nothing added, moved,
     * edited or removed; the server keeps it as stored anyway, see Pro::freeze()).
     */
    function lockedHeader(list) {
        return proFrozen && !!list && !!list.header;
    }

    /** Whether a section of the main menu ($id) is shown in the header. */
    function sectionInHeader(id) {
        return !!header && header.entries.some((entry) => entry.kind === 'section' && entry.key === id);
    }

    /** Whether a "section" is one of the two bars (footer or header). */
    function isBar(node) {
        return !!node && (!!node.footer || !!node.header);
    }

    /** Text of a bar: the one of the header if it has one, else the one of the footer ("footer_<key>"). */
    function barText(bar, key) {
        return (bar.header && t['header_' + key]) || t['footer_' + key];
    }

    /** What is stored of the footer (null without one, e.g. "My favorites"). */
    function footerState() {
        return footer ? {hidden: footer.hidden, fixed: footer.fixed, align: footer.align, full: footer.full, entries: footer.entries} : null;
    }

    /** What is stored of the header (null without one). */
    function headerState() {
        return header ? {hidden: header.hidden, fixed: header.fixed, align: header.align, hide_glpi: header.hide_glpi, full: header.full, search_expand: header.search_expand, entries: header.entries} : null;
    }

    /** The layout as "Save" and the preview send it: sections, user menu, footer and appearance. */
    function layoutJson() {
        const layout = {sectors: sectors};
        if (userMenu) {
            layout.usermenu = userMenu.entries;
        }
        if (footer) {
            layout.footer = footerState();
        }
        if (header) {
            layout.header = headerState();
        }
        if (appearance) {
            layout.appearance = appearance;
        }
        return JSON.stringify(layout);
    }

    /** Ids of the sections of the main menu in the footer (none while it is hidden). */
    function footerSectorIds() {
        return footer && !footer.hidden ? footer.entries.filter((entry) => entry.kind === 'section').map((entry) => entry.key) : [];
    }

    /** Ids of the sections of the main menu in the header (none while it is hidden). */
    function headerSectorIds() {
        return header && !header.hidden ? header.entries.filter((entry) => entry.kind === 'section').map((entry) => entry.key) : [];
    }

    // The dialog edits an entry of a menu of its own: the user menu or the footer (see openDialog(),
    // applySector()); dialogOwnMenu is that menu
    let dialogUserMenu = false;
    let dialogOwnMenu = null;
    // The dialog edits "Help" of GLPI's user menu (its own choice of how it opens, "mm-f-help-part")
    let dialogHelpEntry = false;

    function render() {
        // The editor is drawn anew: the focus goes back to the same button afterwards (otherwise
        // it would fall to the start of the page after every click on ↑, ↓, the eye, …)
        const focus = focusedPlace();
        panelWidthHint();
        editor.replaceChildren();
        // The header first (the top of the page), then the user menu and the sections, the footer last
        if (header) {
            editor.append(renderBar(header));
        }
        if (userMenu) {
            editor.append(renderUserMenu());
        }
        const list = el('ul', {class: 'mm-sectors list-unstyled mb-0', id: 'mm-sectors'});
        sectors.forEach((sector, index) => list.append(renderSector(sector, index)));
        editor.append(list);
        if (footer) {
            editor.append(renderBar(footer));
        }
        updatePluginFilter();
        applySearch();
        // Badges on sections in the colours of their menu: readable on that background
        editor.querySelectorAll('.mm-sector.mm-look').forEach(adaptBadges);
        restoreFocus(focus);
    }

    // ---------------------------------------------------------------- badges on coloured sections
    // On a section in the colours of its menu, the light badges ("Own link", "Embedded", …) are
    // shown in solid colours. A colour too close to the background (e.g. a blue badge on a blue
    // menu) is replaced by the colour of the list that stands out most from it.
    const BADGE_COLOURS = ['blue', 'azure', 'indigo', 'purple', 'pink', 'red', 'orange', 'yellow', 'lime', 'green', 'teal', 'cyan', 'dark', 'light'];

    /**
     * A colour as the browser gives it – "rgb(…)", "rgba(…)" (0–255) or "color(srgb r g b / a)"
     * (0–1, for colours of Tabler made with color-mix()) – as [r, g, b, alpha] with r, g, b from 0 to 255.
     */
    function parseRgb(text) {
        const value = String(text);
        const parts = (value.match(/[\d.]+/g) || []).map(Number);
        if (parts.length < 3) {
            return null;
        }
        const scale = value.startsWith('color(') ? 255 : 1;
        return [parts[0] * scale, parts[1] * scale, parts[2] * scale, parts.length > 3 ? parts[3] : 1];
    }

    /** Relative luminance of a colour (WCAG): 0 = black … 1 = white. */
    function luminance([r, g, b]) {
        const linear = (value) => {
            const c = value / 255;
            return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
    }

    /**
     * How well two colours can be told apart: their contrast ratio (WCAG, 1 = the same … 21 =
     * black on white) together with their distance in RGB (two colours of the same lightness but
     * another hue are also different).
     */
    function difference(a, b) {
        const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);
        const contrast = (light + 0.05) / (dark + 0.05);
        const distance = Math.sqrt((a[0] - b[0]) ** 2 + (a[1] - b[1]) ** 2 + (a[2] - b[2]) ** 2);
        return {contrast: contrast, distance: distance};
    }

    /** Whether a badge colour stands out enough from the background. */
    function standsOut(colour, background) {
        const diff = difference(colour, background);
        // Contrast ratio from 2 (clearly lighter or darker) or another hue far enough away in RGB
        return diff.contrast >= 2 || diff.distance >= 150;
    }

    /** Solid colour of a badge class of Tabler ("blue" → the computed colour of "bg-blue"). */
    const colourCache = new Map();
    function badgeColour(kind) {
        if (!colourCache.has(kind)) {
            const probe = el('span', {class: 'badge bg-' + kind, style: 'position:absolute;visibility:hidden'});
            document.body.append(probe);
            const colour = parseRgb(getComputedStyle(probe).backgroundColor);
            // A class this version of Tabler does not have (transparent): not a choice
            colourCache.set(kind, colour && colour[3] > 0 ? colour : null);
            probe.remove();
        }
        return colourCache.get(kind);
    }

    /**
     * The badges of a section in the colours of its menu: solid colours that stand out from its
     * background; a colour too close to it is replaced by the one of BADGE_COLOURS that differs most.
     */
    function adaptBadges(item) {
        const background = parseRgb(getComputedStyle(item).backgroundColor);
        if (!background || background[3] === 0) {
            return;
        }
        item.querySelectorAll('.badge').forEach((badgeElement) => {
            // "bg-blue-lt" → "blue"; badges without a colour of their own (e.g. the number of clicks) stay
            const match = Array.from(badgeElement.classList).map((name) => /^bg-([a-z]+)-lt$/.exec(name)).find(Boolean);
            if (!match) {
                return;
            }
            let kind = match[1] === 'secondary' ? 'dark' : match[1];
            const own = badgeColour(kind);
            // Without the colours of Tabler (stylesheet not loaded): the badge stays as it is
            if (!own) {
                return;
            }
            if (!standsOut(own, background)) {
                // The next colour of the list after the own one that stands out (so different badges
                // keep different colours); without any, the one that differs most
                const start = Math.max(0, BADGE_COLOURS.indexOf(kind));
                const candidates = BADGE_COLOURS.slice(start + 1).concat(BADGE_COLOURS.slice(0, start))
                    .map((candidate) => ({kind: candidate, colour: badgeColour(candidate)}))
                    .filter((candidate) => candidate.colour);
                const fitting = candidates.find((candidate) => standsOut(candidate.colour, background));
                if (!fitting && candidates.length === 0) {
                    return;
                }
                kind = fitting ? fitting.kind : candidates.sort((x, y) => {
                    const dx = difference(x.colour, background);
                    const dy = difference(y.colour, background);
                    return (dy.contrast + dy.distance / 100) - (dx.contrast + dx.distance / 100);
                })[0].kind;
            }
            badgeElement.classList.remove(match[0]);
            badgeElement.classList.add('bg-' + kind, 'text-' + kind + '-fg', 'mm-badge-solid');
            badgeElement.dataset.mmBadge = kind;
        });
    }
    // For the browser test (tests/ui): a section with any background can be checked
    window.MenuManagerBadges = {adapt: adaptBadges, colour: badgeColour, standsOut: standsOut, parse: parseRgb};
    // For the browser test (tests/ui): the node (section or entry) of a row of the editor, and
    // drawing the editor again – e.g. to give a node a mark only an import sets ("lost_profiles")
    // (also the state of the Pro functions in the browser, to test what only applies with a licence –
    // e.g. the support request; the server checks the state anyway)
    window.MenuManagerEditorTest = {nodeOf: (item) => nodes.get(item), render: () => render(), proState: (state) => {
        if (data.pro) {
            data.pro.state = state;
        }
    }};

    /**
     * Where the focus is in the editor: the section or entry (its data) and which of its buttons
     * ("name", "collapse" or the action of a tool button), or null.
     */
    function focusedPlace() {
        const active = document.activeElement;
        if (!(active instanceof Element) || !editor.contains(active)) {
            return null;
        }
        const item = active.closest('.mm-entry, .mm-sector');
        const node = item ? nodes.get(item) : null;
        if (!node) {
            return null;
        }
        const action = active.classList.contains('mm-name-link') ? 'name'
            : (active.classList.contains('mm-collapse') ? 'collapse' : active.dataset.mmAction || 'name');
        return {node: node, action: action};
    }

    /**
     * Puts the focus on a button of a section or entry (see focusedPlace()): the same one, or – if
     * it is disabled now (↑ at the top) – the opposite arrow, else the name.
     */
    function restoreFocus(place) {
        if (!place) {
            return;
        }
        const item = Array.from(editor.querySelectorAll('.mm-entry, .mm-sector')).find((element) => nodes.get(element) === place.node);
        if (!item) {
            return;
        }
        // Only the item's own buttons, not those of the entries of a section
        const own = (selector) => Array.from(item.querySelectorAll(selector)).filter((element) => element.closest('.mm-entry, .mm-sector') === item);
        const byAction = (action) => own('[data-mm-action="' + action + '"]').find((element) => !element.disabled);
        const opposite = {'arrow-up': 'arrow-down', 'arrow-down': 'arrow-up'};
        const target = (place.action === 'collapse' ? own('.mm-collapse')[0] : null)
            || (place.action !== 'name' && place.action !== 'collapse' ? byAction(place.action) || byAction(opposite[place.action] || '') : null)
            || own('.mm-name-link')[0] || own('.mm-collapse')[0];
        if (target) {
            target.focus({preventScroll: false});
        }
    }

    /** Short message for screen readers (e.g. after moving an entry), in a hidden live region. */
    function announce(text) {
        const region = document.getElementById('mm-live');
        if (region) {
            // Emptied first, so the same message is read again
            region.textContent = '';
            window.setTimeout(() => {
                region.textContent = text;
            }, 50);
        }
    }

    /**
     * The section "User menu": highlighted, not movable, not hidden or renamed itself; its entries
     * like those of a section (move, edit, hide, own links and separators).
     */
    function renderUserMenu() {
        const head = el('div', {class: 'card-header mm-sector-head mm-toggle-head'}, [
            el('button', {
                type: 'button',
                class: 'btn btn-sm btn-ghost-secondary mm-collapse',
                title: t.collapse_section,
                'aria-label': t.collapse_section,
                on: {click: () => setCollapsed(userMenu, !isCollapsed(userMenu))},
            }, [el('i', {class: 'ti ti-chevron-down', 'aria-hidden': 'true'})]),
            el('i', {class: 'mm-icon ti ti-user-circle', 'aria-hidden': 'true'}),
            el('strong', {class: 'mm-name', text: t.user_menu}),
            el('div', {class: 'mm-tools ms-auto d-flex flex-wrap'}, [
                button('ti ti-plus', t.add_link, () => editLink(null, userMenu)),
                button('ti ti-separator-horizontal', t.add_separator, () => editSeparator(null, userMenu)),
                button('ti ti-restore', t.reset_section, () => resetSector(userMenu)),
                appearanceButton('mm-settings-tab-user'),
            ]),
        ]);
        const entries = el('ul', {class: 'mm-entries list-group list-group-flush'});
        userMenu.entries.forEach((entry, index) => entries.append(renderEntry(userMenu, entry, index)));
        const item = el('div', {class: 'mm-sector mm-usermenu card mb-3', id: 'mm-usermenu'}, [head, entries]);
        // In the colours of the user menu (GLPI's light dropdown without own ones)
        applyLook(item, (data.looks || {}).user, {bg: 'var(--tblr-bg-surface, #fff)', fg: 'var(--tblr-body-color)'});
        // A click on the header (not on its buttons) collapses or expands it, like the arrow
        head.addEventListener('click', (event) => {
            if (event.target.closest('button, input, a')) {
                return;
            }
            setCollapsed(userMenu, !isCollapsed(userMenu));
        });
        nodes.set(item, userMenu);
        return item;
    }

    /**
     * The footer at the bottom of the editor, or the header at the top ($bar): not moved or deleted,
     * but hidden (eye), fixed at the edge of the window (pin) and aligned (four buttons); own links,
     * separators and sections of the main menu (a section dragged onto it, or "Show in the footer /
     * header" in its dialog); the header also the parts of GLPI's top bar (button "+ part") and
     * "Hide GLPI's top bar" (only with the user menu in it).
     */
    function renderBar(bar) {
        // (the header is a Pro function: without its tools while the Pro functions are switched off –
        // the server keeps it as stored anyway, see Pro::freeze())
        const headerLocked = !!bar.header && proFrozen;
        const readonly = !!data.readonly || headerLocked;
        const kind = bar.header ? 'header' : 'footer';
        const alignButtons = Object.entries(FOOTER_ALIGNS).map(([align, icon]) => {
            const alignButton = button(icon, t['footer_align_' + align], () => {
                bar.align = align;
                markDirty();
                render();
            });
            alignButton.setAttribute('aria-pressed', bar.align === align ? 'true' : 'false');
            alignButton.classList.toggle('active', bar.align === align);
            return alignButton;
        });
        const pin = button(bar.fixed ? 'ti ti-pinned' : 'ti ti-pin', bar.fixed ? barText(bar, 'unfix') : barText(bar, 'fix'), () => {
            bar.fixed = !bar.fixed;
            markDirty();
            render();
        });
        pin.setAttribute('aria-pressed', bar.fixed ? 'true' : 'false');
        // Between the menus (default) or over the whole width of the page
        const fullWidth = button('ti ti-arrows-horizontal', bar.full ? t.header_full_off : barText(bar, 'full_on'), () => {
            bar.full = !bar.full;
            markDirty();
            render();
        });
        fullWidth.setAttribute('aria-pressed', bar.full ? 'true' : 'false');
        // Header: parts of GLPI's top bar not in it yet, and GLPI's top bar below hidden or shown
        const missingWidgets = bar.header ? Object.keys(WIDGETS).filter((widget) => !bar.entries.some((entry) => entry.kind === widget)) : [];
        let widgetTools = [];
        if (bar.header && !readonly) {
            widgetTools = missingWidgets.map((widget) => button(WIDGETS[widget], t.header_widget_add.replace('%s', t['header_widget_' + widget]), () => {
                bar.entries.push({id: 'header/' + widget, custom: false, kind: widget, key: widget, sector: 'header', hidden: false, label: '', labels: {}, icon: ''});
                markDirty();
                render();
                announce(t.header_widget_added.replace('%s', t['header_widget_' + widget]));
            }));
            const hideGlpi = button(bar.hide_glpi ? 'ti ti-layout-navbar-inactive' : 'ti ti-layout-navbar', bar.hide_glpi ? t.header_show_glpi : t.header_hide_glpi, () => {
                // Hidden only with the user menu in the header (profile, entity, logout stay reachable)
                if (!bar.hide_glpi && !bar.entries.some((entry) => entry.kind === 'usermenu')) {
                    notify(t.header_hide_needs_usermenu, 'warning');
                    return;
                }
                bar.hide_glpi = !bar.hide_glpi;
                markDirty();
                render();
            });
            hideGlpi.setAttribute('aria-pressed', bar.hide_glpi ? 'true' : 'false');
            // With all its parts in the header GLPI's top bar goes by itself (Header::hidesGlpi())
            if (missingWidgets.length > 0) {
                widgetTools.push(hideGlpi);
            }
        }
        const hidesGlpi = bar.header && (bar.hide_glpi || missingWidgets.length === 0) && bar.entries.some((entry) => entry.kind === 'usermenu');
        const head = el('div', {class: 'card-header mm-sector-head mm-toggle-head'}, [
            el('button', {
                type: 'button',
                class: 'btn btn-sm btn-ghost-secondary mm-collapse',
                title: t.collapse_section,
                'aria-label': t.collapse_section,
                on: {click: () => setCollapsed(bar, !isCollapsed(bar))},
            }, [el('i', {class: 'ti ti-chevron-down', 'aria-hidden': 'true'})]),
            el('i', {class: 'mm-icon ' + bar.nicon, 'aria-hidden': 'true'}),
            el('strong', {class: 'mm-name', text: bar.title}),
            helpButton(kind + '-bar', bar.title),
            bar.header ? proBadge('header') : null,
            headerLocked ? badge(t.pro_locked_badge, 'red', t.pro_locked) : null,
            property('hidden', bar) ? badge(t.hidden, 'secondary') : null,
            property('fixed', bar) ? badge(t.footer_fixed, 'azure', barText(bar, 'fixed_hint')) : null,
            hidesGlpi ? badge(t.header_glpi_hidden, 'purple', t.header_glpi_hidden_hint) : null,
            bar.full ? badge(t.header_full, 'azure', barText(bar, 'full_hint')) : null,
            readonly ? null : el('div', {class: 'mm-tools ms-auto d-flex flex-wrap'}, [
                button('ti ti-plus', t.add_link, () => editLink(null, bar)),
                button('ti ti-separator-horizontal', t.add_separator, () => editSeparator(null, bar)),
                ...widgetTools,
                el('span', {class: 'mm-footer-align d-inline-flex', role: 'group', 'aria-label': t.footer_align}, alignButtons),
                pin,
                fullWidth,
                appearanceButton('mm-settings-tab-' + kind),
                button(bar.hidden ? 'ti ti-eye-off' : 'ti ti-eye', bar.hidden ? t.show : t.hide, () => {
                    bar.hidden = !bar.hidden;
                    markDirty();
                    render();
                }),
            ]),
        ]);
        const entries = el('ul', {class: 'mm-entries list-group list-group-flush'});
        bar.entries.forEach((entry, index) => entries.append(entry.kind === 'section' ? renderFooterSection(entry, index, bar)
            : (WIDGETS[entry.kind] ? renderWidget(entry, index, bar) : renderEntry(bar, entry, index))));
        if (bar.entries.length === 0) {
            entries.append(el('li', {class: 'mm-empty list-group-item small text-muted', text: barText(bar, 'empty')}));
        }
        // (locked header: "mm-readonly" hides the tools and grips of its entries too, see editor.css)
        const item = el('div', {class: 'mm-sector mm-footer-sector mm-bar-sector card mb-3' + (bar.hidden ? ' mm-is-hidden' : '') + (headerLocked ? ' mm-readonly' : ''), id: 'mm-' + kind}, [head, entries]);
        // In the colours of the bar (the footer grey, the header light without own ones, as in menumanager.css)
        applyLook(item, (data.looks || {})[kind], bar.header ? {bg: 'var(--tblr-bg-surface, #fff)', fg: 'var(--tblr-body-color)'}
            : {bg: 'color-mix(in srgb, var(--tblr-body-color, #1f2937) 8%, var(--tblr-bg-surface, #fff))', fg: 'var(--tblr-body-color)'});
        head.addEventListener('click', (event) => {
            if (event.target.closest('button, input, a')) {
                return;
            }
            setCollapsed(bar, !isCollapsed(bar));
        });
        nodes.set(item, bar);
        return item;
    }

    /**
     * Pencil of the user menu, the header and the footer: opens the settings on the tab of their
     * appearance (null where that tab is not there, e.g. read-only).
     */
    function appearanceButton(tab) {
        return field(tab) && !data.readonly ? button('ti ti-pencil', t.edit_appearance, () => {
            settingsStartTab = tab;
            field('mm-settings-open').click();
        }) : null;
    }

    /** A part of GLPI's top bar in the header: its name and icon, moved up and down, removed. */
    function renderWidget(entry, index, bar) {
        const name = t['header_widget_' + entry.kind];
        const item = el('li', {class: 'mm-entry list-group-item'}, [
            el('span', {class: 'mm-handle', title: t.drag, 'aria-hidden': 'true'}, [el('i', {class: 'ti ti-grip-vertical'})]),
            el('i', {class: 'mm-icon ' + WIDGETS[entry.kind], 'aria-hidden': 'true'}),
            el('span', {class: 'mm-name', text: name}),
            badge(t.header_widget_badge, 'purple', t.header_widget_hint),
            entry.kind === 'search' && bar.search_expand ? badge(t.header_search_badge, 'azure', t.header_search_hint) : null,
            // The breadcrumbs and the user menu: their icons only (option "icon_only")
            iconOnlyBadge(bar, entry),
            data.readonly ? null : el('div', {class: 'mm-tools ms-auto d-flex flex-wrap'}, [
                iconOnlyButton(bar, entry),
                // The search: always open or only its magnifier (option of the header)
                entry.kind === 'search' ? button('ti ti-arrow-autofit-width', bar.search_expand ? t.header_search_open : t.header_search_expand, () => {
                    bar.search_expand = !bar.search_expand;
                    markDirty();
                    render();
                }) : null,
                button('ti ti-arrow-up', t.move_up, () => moveEntry(bar, index, -1), {disabled: index === 0}),
                button('ti ti-arrow-down', t.move_down, () => moveEntry(bar, index, 1), {disabled: index === bar.entries.length - 1}),
                button('ti ti-trash', t.header_widget_remove, () => {
                    bar.entries.splice(bar.entries.indexOf(entry), 1);
                    // Without the user menu GLPI's top bar is shown again
                    if (entry.kind === 'usermenu') {
                        bar.hide_glpi = false;
                    }
                    markDirty();
                    render();
                    announce(t.header_widget_removed.replace('%s', name));
                }, {danger: true}),
            ]),
        ]);
        nodes.set(item, entry);
        return item;
    }

    /** A section of the main menu in the footer or the header ($bar): its name and icon, moved up and down, removed. */
    function renderFooterSection(entry, index, bar = footer) {
        const sector = sectors.find((candidate) => candidate.id === entry.key);
        const name = sector ? nameOf(sector) : t.footer_section_missing;
        const item = el('li', {class: 'mm-entry list-group-item' + (sector ? '' : ' mm-is-unavailable')}, [
            el('span', {class: 'mm-handle', title: t.drag, 'aria-hidden': 'true'}, [el('i', {class: 'ti ti-grip-vertical'})]),
            el('i', {class: 'mm-icon ' + (sector ? iconOf(sector) : 'ti ti-layout-navbar-expand'), 'aria-hidden': 'true'}),
            el('span', {class: 'mm-name', text: name}),
            badge(t.footer_section_badge, 'purple', barText(bar, 'section_hint')),
            iconOnlyBadge(bar, entry),
            data.readonly ? null : el('div', {class: 'mm-tools ms-auto d-flex flex-wrap'}, [
                iconOnlyButton(bar, entry),
                button('ti ti-arrow-up', t.move_up, () => moveEntry(bar, index, -1), {disabled: index === 0}),
                button('ti ti-arrow-down', t.move_down, () => moveEntry(bar, index, 1), {disabled: index === bar.entries.length - 1}),
                button('ti ti-trash', t.footer_section_remove, () => {
                    bar.entries.splice(bar.entries.indexOf(entry), 1);
                    markDirty();
                    render();
                    announce(t.footer_section_removed.replace('%s', name));
                }, {danger: true}),
            ]),
        ]);
        nodes.set(item, entry);
        return item;
    }

    /**
     * Whether an entry of the header or the footer ($bar) can show its icon only (option
     * "icon_only", as Footer::canBeIconOnly()): sections of the main menu, own links with an icon,
     * GLPI's breadcrumbs and user menu (only the picture or initials of the user stay). Not the
     * search or separators.
     */
    function canBeIconOnly(bar, entry) {
        return !!bar && isBar(bar) && (['section', 'breadcrumbs', 'usermenu'].includes(entry.kind) || (entry.custom && !isSeparator(entry) && !!entry.icon));
    }

    /** Badge "Icon only" in the row of an entry of the header that shows its icon only. */
    function iconOnlyBadge(bar, entry) {
        return property('icon_only', entry, bar) ? badge(t.icon_only_badge, 'azure', t.icon_only_hint) : null;
    }

    /** Button switching "Icon only" of an entry of the header (null where it does not apply). */
    function iconOnlyButton(bar, entry) {
        if (data.readonly || !canBeIconOnly(bar, entry)) {
            return null;
        }
        // Like the eye of an entry: the icon shows the current state (crossed out = name hidden)
        return button(entry.icon_only ? 'ti ti-typography-off' : 'ti ti-typography', entry.icon_only ? t.icon_only_off : t.icon_only_on, () => {
            if (entry.icon_only) {
                delete entry.icon_only;
            } else {
                entry.icon_only = true;
            }
            markDirty();
            render();
            announce(entry.icon_only ? t.icon_only_done : t.icon_only_undone);
        });
    }

    /**
     * Adds a section of the main menu to the footer or the header ($bar, at its end); none twice, and
     * not in both bars (it moves from the other one).
     */
    function addFooterSection(sector, bar = footer) {
        if (!bar || bar.entries.some((entry) => entry.kind === 'section' && entry.key === sector.id)) {
            return false;
        }
        // The locked header (Pro): nothing added to it, and nothing taken out of it into the footer
        if (lockedHeader(bar) || (proFrozen && sectionInHeader(sector.id))) {
            notify(t.pro_locked_header, 'warning');
            return true;
        }
        const kind = bar.header ? 'header' : 'footer';
        [footer, header].filter((other) => other && other !== bar).forEach((other) => {
            other.entries = other.entries.filter((entry) => !(entry.kind === 'section' && entry.key === sector.id));
        });
        bar.entries.push({id: kind + '/' + sector.id, custom: false, kind: 'section', key: sector.id, sector: kind, hidden: false, label: '', labels: {}, icon: ''});
        markDirty();
        render();
        announce(barText(bar, 'section_added').replace('%s', nameOf(sector)));
        return true;
    }

    /**
     * Search: shows only entries whose name (own or of GLPI) or address contains the search text,
     * and the sections holding them; a section whose name matches shows all its entries. Collapsed
     * sections open while searching.
     */
    function applySearch(animate = false) {
        const term = searchTerm.trim().toLowerCase();
        const matches = (node) => [nameOf(node), node.title || '', node.url || ''].some((text) => text.toLowerCase().includes(term));
        // Filter by plugin ("" = all, "*" = entries of any plugin, else the key of one plugin)
        const filter = pluginFilter;
        const fromPlugin = (node, isSector) => {
            const key = pluginOf(node, isSector);
            return key !== '' && (filter === '*' || key === filter);
        };
        // Filter by properties (see PROPERTIES): all of "with", none of "without". What applies to
        // a section applies to its entries too (e.g. hidden, limited to profiles, in the extra menu):
        // an entry has a property when it has it itself or its section has it
        const withKeys = propertyFilter.with;
        const withoutKeys = propertyFilter.without;
        const byProperties = withKeys.length > 0 || withoutKeys.length > 0;
        const has = (key, node, list) => property(key, node, list) || (!!list && property(key, list, null));
        const fitsProperties = (node, list) => withKeys.every((key) => has(key, node, list)) && !withoutKeys.some((key) => has(key, node, list));
        // Filtered by the plugin or the properties of the sections and entries
        const narrowed = filter !== '' || byProperties;
        const active = term !== '' || narrowed;
        // Number of hits: sections and entries whose name, original name or address contains the
        // term (with a filter only: the entries shown)
        let hits = 0;
        editor.querySelectorAll('#mm-usermenu, #mm-header, #mm-sectors > .mm-sector, #mm-footer').forEach((item) => {
            const sector = nodes.get(item);
            const sectorMatches = term === '' || matches(sector);
            // A section of the chosen plugin (or with the chosen properties) counts as a hit itself
            // (shown even without entries)
            const sectorShown = !narrowed ? term !== '' && sectorMatches
                : sectorMatches && (filter === '' || fromPlugin(sector, true)) && (!byProperties || fitsProperties(sector, null));
            hits += sectorShown ? 1 : 0;
            let found = 0;
            item.querySelectorAll('.mm-entry').forEach((entryItem) => {
                const entry = nodes.get(entryItem);
                const own = term !== '' && matches(entry);
                const show = (sectorMatches || own) && (filter === '' || fromPlugin(entry, false))
                    && (!byProperties || fitsProperties(entry, sector));
                entryItem.classList.toggle('d-none', !show);
                found += show ? 1 : 0;
                hits += (!narrowed ? own : show) ? 1 : 0;
            });
            item.classList.toggle('d-none', !narrowed ? !sectorMatches && found === 0 : !sectorShown && found === 0);
            const isClosed = !active && isCollapsed(sector);
            // Closed as shown: the goal of a running fold, else the class
            const shownClosed = item.dataset.mmFold ? item.dataset.mmFold === 'closed' : item.classList.contains('mm-is-collapsed');
            if (animate && shownClosed !== isClosed) {
                foldAnimated(item, isClosed);
            } else if (shownClosed !== isClosed || !item.dataset.mmFold) {
                // Without animation (search, filter, a new drawing): a running fold ends at once
                stopFold(item);
                item.classList.toggle('mm-is-collapsed', isClosed);
            }
            // The collapse button says whether the section is open (screen readers)
            const toggle = item.querySelector(':scope > .mm-sector-head .mm-collapse, :scope > .card-header .mm-collapse');
            if (toggle) {
                toggle.setAttribute('aria-expanded', isClosed ? 'false' : 'true');
            }
        });
        // Searching or filtering: a message when nothing is found (with a button to clear the
        // search), the number of hits for screen readers
        const empty = document.getElementById('mm-search-empty');
        if (empty) {
            smoothToggle(empty, !active || hits > 0);
        }
        if (active) {
            announce(hits === 0 ? t.search_none : plural(t.search_hits, hits).replace('%d', String(hits)));
        }
        updateToggleAll();
        showPropertyFilter();
    }

    /**
     * Choices of the filter by plugin: all entries, those of any plugin, then each plugin with
     * entries or a section in the layout (by name). The field is hidden without such entries.
     */
    function updatePluginFilter() {
        const select = document.getElementById('mm-plugin-filter');
        if (!select) {
            return;
        }
        const keys = new Set();
        sectors.forEach((sector) => {
            [pluginOf(sector, true), ...sector.entries.map((entry) => pluginOf(entry, false))].forEach((key) => key !== '' && keys.add(key));
        });
        const names = [...keys].map((key) => ({key: key, name: plugins.names[key] || key})).sort((a, b) => a.name.localeCompare(b.name));
        if (pluginFilter !== '' && pluginFilter !== '*' && !keys.has(pluginFilter)) {
            pluginFilter = '';
        }
        select.replaceChildren(
            el('option', {value: '', text: t.filter_all}),
            el('option', {value: '*', text: t.filter_plugins}),
            ...names.map((plugin) => el('option', {value: plugin.key, text: plugin.name})),
        );
        select.value = pluginFilter;
        select.classList.toggle('d-none', keys.size === 0);
    }

    /** Sections that can be collapsed (those with entries; also the user menu). */
    function collapsibleSectors() {
        return (userMenu ? [userMenu] : []).concat(header ? [header] : [], sectors.filter((sector) => !sector.linkonly), footer ? [footer] : []);
    }

    // The user menu is collapsed unless the user opened it (it is changed less often): the set
    // holds this mark instead of its id
    const userMenuOpenMark = 'usermenu:open';

    /** Whether a section is collapsed (remembered in the browser). */
    function isCollapsed(sector) {
        return sector.usermenu ? !collapsed.has(userMenuOpenMark) : collapsed.has(sector.id);
    }

    /** One button for all sections: collapse them while one is open, else expand them. */
    function updateToggleAll() {
        const toggle = document.getElementById('mm-toggle-all');
        if (!toggle) {
            return;
        }
        const anyOpen = collapsibleSectors().some((sector) => !isCollapsed(sector));
        const label = anyOpen ? t.collapse_all : t.expand_all;
        toggle.title = label;
        toggle.setAttribute('aria-label', label);
        toggle.querySelector('i').className = anyOpen ? 'ti ti-fold' : 'ti ti-fold-down';
        // Its name next to the icon (shown in wide windows, see config.html.twig)
        const name = toggle.querySelector('.mm-tool-name');
        if (name) {
            name.textContent = anyOpen ? t.collapse_all_short : t.expand_all_short;
        }
    }

    /**
     * Opens or closes a section of the editor ($item) with its entries gliding open or shut: the
     * height of its list animated, with the duration and curve of the menus that slide in at the
     * edge (--mm-autohide-slide, --mm-autohide-ease in autohide.css). Without animation where the
     * system asks for less motion or the browser has no Web Animations. While it moves, the item
     * carries its goal in "data-mm-fold" ("closed" or "open"): applySearch() compares with that, so
     * a second click turns it around at once and other sections leave it alone.
     */
    function foldAnimated(item, close) {
        const body = item.querySelector(':scope > .mm-entries, :scope > .card-body');
        const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!body || reduced || typeof body.animate !== 'function') {
            item.classList.toggle('mm-is-collapsed', close);
            return;
        }
        // Turned around while moving: it starts from the height it has now (no jump)
        const moving = !!item.dataset.mmFold;
        const from = moving ? body.getBoundingClientRect().height : (close ? body.offsetHeight : 0);
        stopFold(item);
        item.dataset.mmFold = close ? 'closed' : 'open';
        const duration = 350;
        const timing = {duration: duration, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)'};
        body.style.overflow = 'hidden';
        // ("min-height" too: lists keep 2.5rem as a drop target, which would stop the height there)
        if (close) {
            // Shrunk to nothing (kept there), the class (display: none) set at the end
            body.animate([{height: from + 'px', minHeight: '0px', opacity: moving ? 0.5 : 1}, {height: '0px', minHeight: '0px', opacity: 0}], Object.assign({fill: 'forwards'}, timing));
        } else {
            // Shown first (to know its full height), then grown to it
            item.classList.remove('mm-is-collapsed');
            body.animate([{height: from + 'px', minHeight: '0px', opacity: moving ? 0.5 : 0}, {height: body.scrollHeight + 'px', minHeight: '0px', opacity: 1}], timing);
        }
        // Ended by a timer, not by the animation's "finish" event: that one is not reliable in every
        // browser (e.g. headless ones); a newer fold of the item replaces this timer (stopFold())
        body.dataset.mmFoldTimer = String(window.setTimeout(() => {
            stopFold(item);
            if (close) {
                item.classList.add('mm-is-collapsed');
            }
        }, duration));
    }

    /** Ends a running fold of a section at once (its timer, animation, clipping and goal). */
    function stopFold(item) {
        const body = item.querySelector(':scope > .mm-entries, :scope > .card-body');
        delete item.dataset.mmFold;
        if (!body) {
            return;
        }
        window.clearTimeout(Number(body.dataset.mmFoldTimer || 0));
        delete body.dataset.mmFoldTimer;
        (body.getAnimations ? body.getAnimations() : []).forEach((running) => running.cancel());
        body.style.overflow = '';
    }

    // ---- Showing and hiding parts gently (class "d-none"), instead of them popping in and out ----
    const SMOOTH_MS = 250;

    /** Whether parts may move: not where the system asks for less motion (nor in the UI tests, class "mm-no-motion"). */
    function smoothMotion() {
        const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        return !reduced && !document.documentElement.classList.contains('mm-no-motion');
    }

    /**
     * Hides ($hide true) or shows an element gently: a block glides shut or open (height, its inner
     * and outer spacing, opacity), an inline element or one placed on its own (position fixed or
     * absolute) fades. At once while it cannot be seen anyway (e.g. a dialog filled before it opens,
     * a tab that is not shown), where the system asks for less motion, or without Web Animations.
     * While it glides shut it keeps "data-mm-smooth" = "hide" until "d-none" is set at the end
     * (isHidden() counts it as hidden already); turned around on the way, it starts from where it is.
     */
    function smoothToggle(element, hide) {
        if (!element) {
            return;
        }
        const goal = hide ? 'hide' : 'show';
        if (goal === (element.dataset.mmSmooth || (element.classList.contains('d-none') ? 'hide' : 'show'))) {
            return;
        }
        const parent = element.parentElement;
        // (an element with no box on the page: its parent or a parent of that is hidden)
        if (!smoothMotion() || !parent || parent.getClientRects().length === 0 || typeof element.animate !== 'function') {
            stopSmooth(element);
            element.classList.toggle('d-none', hide);
            return;
        }
        // Turned around while moving: the height and opacity it has now are the start
        const moving = !!element.dataset.mmSmooth;
        const now = moving ? {height: element.getBoundingClientRect().height + 'px', opacity: window.getComputedStyle(element).opacity} : null;
        stopSmooth(element);
        // Shown, to measure its full size (when hiding it is shown anyway)
        element.classList.remove('d-none');
        const style = window.getComputedStyle(element);
        const fadeOnly = style.display.startsWith('inline') || style.position === 'fixed' || style.position === 'absolute';
        const full = fadeOnly ? {opacity: 1} : {height: element.offsetHeight + 'px', minHeight: '0px', paddingTop: style.paddingTop, paddingBottom: style.paddingBottom,
            marginTop: style.marginTop, marginBottom: style.marginBottom, opacity: 1};
        const none = fadeOnly ? {opacity: 0} : {height: '0px', minHeight: '0px', paddingTop: '0px', paddingBottom: '0px', marginTop: '0px', marginBottom: '0px', opacity: 0};
        const from = Object.assign({}, hide ? full : none, now && !fadeOnly ? now : (now ? {opacity: now.opacity} : {}));
        if (!fadeOnly) {
            element.style.overflow = 'hidden';
        }
        element.dataset.mmSmooth = goal;
        // (kept at the end of hiding until "d-none" takes over, so it does not flash up in between)
        element.animate([from, hide ? none : full], {duration: SMOOTH_MS, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)', fill: hide ? 'forwards' : 'none'});
        // Ended by a timer, as foldAnimated(): the "finish" event is not reliable in every browser
        element.dataset.mmSmoothTimer = String(window.setTimeout(() => {
            stopSmooth(element);
            element.classList.toggle('d-none', hide);
        }, SMOOTH_MS));
    }

    /** Ends a running smoothToggle() of an element at once (timer, animation, clipping, goal). */
    function stopSmooth(element) {
        if (!element.dataset.mmSmooth) {
            return;
        }
        window.clearTimeout(Number(element.dataset.mmSmoothTimer || 0));
        delete element.dataset.mmSmoothTimer;
        delete element.dataset.mmSmooth;
        (element.getAnimations ? element.getAnimations() : []).forEach((running) => running.cancel());
        element.style.overflow = '';
    }

    /**
     * One of two parts in the place of the other (e.g. the HTML source in place of the text editor):
     * the one going away at once, the other one glides in – both together would make the dialog
     * twice as high for a moment.
     */
    function smoothSwap(away, come) {
        stopSmooth(away);
        away.classList.add('d-none');
        smoothToggle(come, false);
    }

    /** Hidden, or gliding shut (smoothToggle()): what the user cannot use any more. */
    function isHidden(element) {
        return element.classList.contains('d-none') || element.dataset.mmSmooth === 'hide';
    }

    function setCollapsed(sector, collapse) {
        if (sector.usermenu) {
            if (collapse) {
                collapsed.delete(userMenuOpenMark);
            } else {
                collapsed.add(userMenuOpenMark);
            }
        } else if (collapse) {
            collapsed.add(sector.id);
        } else {
            collapsed.delete(sector.id);
        }
        writeStorage(collapsedKey, [...collapsed]);
        applySearch(true);
    }

    function renderSector(sector, index) {
        const classes = ['mm-sector', 'card', 'mb-3'];
        if (sector.hidden) {
            classes.push('mm-is-hidden');
        }
        if (sector.available === false) {
            classes.push('mm-is-unavailable');
        }

        const badges = [];
        // Not in "My favorites" (its only section)
        if (property('section', sector) && !data.favorites) {
            badges.push(badge(t.custom_sector, 'blue'));
        }
        if (property('renamed', sector)) {
            badges.push(badge(t.renamed, 'azure'));
        }
        if (property('hidden', sector)) {
            badges.push(badge(t.hidden, 'secondary'));
        }
        if (property('unavailable', sector)) {
            badges.push(badge(t.not_available, 'warning', t.not_available_hint));
        }
        if (property('isnew', sector)) {
            badges.push(badge(t.badge_new, 'green'));
        }
        badges.push(pluginBadge(sector, true));
        // Shown in the footer or the header instead of the main menu
        if (property('header', sector)) {
            badges.push(badge(t.badge_in_header, 'purple', t.badge_in_header_hint));
        }
        if (property('footer', sector)) {
            badges.push(badge(t.badge_in_footer, 'purple', t.badge_in_footer_hint));
        }
        if (property('usermenu', sector)) {
            badges.push(badge(t.badge_in_usermenu, 'purple', t.badge_in_usermenu_hint));
        }
        badges.push(...limitBadges(sector));
        if (property('panel', sector)) {
            badges.push(badge(t.badge_panel, 'purple'));
        }

        // "My favorites": one section only, which is not moved, renamed, hidden or deleted here
        const single = !!data.favorites;
        const tools = el('div', {class: 'mm-tools ms-auto d-flex flex-wrap'}, single ? [
            button('ti ti-plus', t.add_link, () => editLink(null, sector)),
            button('ti ti-separator-horizontal', t.add_separator, () => editSeparator(null, sector)),
        ] : [
            sector.linkonly ? null : button('ti ti-plus', t.add_link, () => editLink(null, sector)),
            sector.linkonly ? null : button('ti ti-separator-horizontal', t.add_separator, () => editSeparator(null, sector)),
            button('ti ti-arrow-up', t.move_up, () => moveSector(index, -1), {disabled: index === 0}),
            button('ti ti-arrow-down', t.move_down, () => moveSector(index, 1), {disabled: index === sectors.length - 1}),
            button('ti ti-pencil', t.edit, () => editNode(sector, null)),
            button(sector.hidden ? 'ti ti-eye-off' : 'ti ti-eye', sector.hidden ? t.show : t.hide, () => setHidden([sector], !sector.hidden, () => {
                markDirty();
                render();
            })),
            // Sections of GLPI: back to GLPI's default (own sections have none)
            sector.custom ? null : button('ti ti-restore', t.reset_section, () => resetSector(sector)),
            sector.custom ? button('ti ti-trash', t.delete, () => deleteSector(index), {danger: true}) : null,
            // A section of another plugin: deactivate that plugin (GLPI's right to change the configuration)
            data.plugin_url && pluginOf(sector, true) !== '' && pluginOf(sector, true) !== 'menumanager'
                ? button('ti ti-plug-off', t.plugin_deactivate + ': ' + (plugins.names[pluginOf(sector, true)] || pluginOf(sector, true)), () => deactivatePlugin(pluginOf(sector, true)), {danger: true}) : null,
        ]);

        const head = el('div', {class: 'card-header mm-sector-head'}, [
            single ? null : el('span', {class: 'mm-handle', title: t.drag, 'aria-hidden': 'true'}, [el('i', {class: 'ti ti-grip-vertical'})]),
            sector.linkonly ? null : el('button', {
                type: 'button',
                class: 'btn btn-sm btn-ghost-secondary mm-collapse',
                title: t.collapse_section,
                'aria-label': t.collapse_section,
                on: {click: () => setCollapsed(sector, !collapsed.has(sector.id))},
            }, [el('i', {class: 'ti ti-chevron-down', 'aria-hidden': 'true'})]),
            el('i', {class: 'mm-icon ' + iconOf(sector), 'aria-hidden': 'true'}),
            el('strong', {class: 'mm-name', text: nameOf(sector), style: sector.color ? 'color: ' + sector.color : null}),
            isRenamed(sector) ? el('span', {class: 'text-muted small', text: t.original.replace('%s', sector.title)}) : null,
            ...badges,
            tools,
        ]);

        // A click on the header (not on its buttons or the drag handle) collapses or expands it,
        // like the arrow.
        if (!sector.linkonly) {
            head.classList.add('mm-toggle-head');
            // Quick clicks to collapse and expand would select the name (double click): prevented
            // here instead of with CSS (see editor.css). Single clicks keep working, also dragging.
            head.addEventListener('mousedown', (event) => {
                if (event.detail > 1 && !event.target.closest?.('input')) {
                    event.preventDefault();
                }
            });
            head.addEventListener('click', (event) => {
                if (event.target.closest('button, .mm-handle, input, a')) {
                    return;
                }
                setCollapsed(sector, !collapsed.has(sector.id));
            });
        }

        const item = el('li', {class: classes.join(' ')}, [head]);
        if (sector.linkonly) {
            item.append(el('div', {class: 'card-body py-2 small text-muted', text: t.direct_link}));
        } else {
            const entries = el('ul', {class: 'mm-entries list-group list-group-flush'});
            sector.entries.forEach((entry, entryIndex) => entries.append(renderEntry(sector, entry, entryIndex)));
            if (sector.entries.length === 0) {
                entries.append(el('li', {class: 'mm-empty list-group-item small text-muted', text: t.empty_sector}));
            }
            item.append(entries);
        }
        // In the colours of its menu: the extra menu for sections shown there, else GLPI's menu
        // (GLPI's colours of the palette without own ones)
        applyLook(item, (data.looks || {})[sector.panel ? 'panel' : 'glpi'], {bg: 'var(--glpi-mainmenu-bg)', fg: 'var(--glpi-mainmenu-fg)'});
        nodes.set(item, sector);
        return item;
    }

    /**
     * Gives a section of the editor the look of its menu (see Appearance::look()): background colour,
     * text colour, background image with the veil of the menu colour over it – so own text colours
     * show as in the menu. $fallback: GLPI's own colours when the menu has none set.
     */
    function applyLook(item, look, fallback) {
        if (!look) {
            return;
        }
        const bg = look.bg || fallback.bg;
        item.classList.add('mm-look');
        item.style.backgroundColor = bg;
        item.style.color = look.fg || fallback.fg;
        if (look.image) {
            // The share of the menu colour over the image, as in the menu
            const layer = 'color-mix(in srgb, ' + (look.veil_bg || bg) + ' ' + Number(look.veil || 0) + '%, transparent)';
            item.style.backgroundImage = 'linear-gradient(' + layer + ', ' + layer + '), url("' + String(look.image).replace(/["\\]/g, '\\$&') + '")';
            item.style.backgroundSize = 'cover';
            item.style.backgroundPosition = 'center';
        }
    }

    function renderEntry(sector, entry, index) {
        const classes = ['mm-entry', 'list-group-item'];
        if (entry.hidden) {
            classes.push('mm-is-hidden');
        }
        if (entry.available === false) {
            classes.push('mm-is-unavailable');
        }

        const details = [];
        if (isSeparator(entry)) {
            details.push(badge(property('heading', entry, sector) ? t.heading : t.separator, 'blue'));
        } else if (property('text', entry, sector)) {
            // A text shown in a dialog: its beginning instead of an address
            details.push(badge(t.badge_text, 'blue', t.badge_text_hint));
            // (formatted text: without its HTML)
            let plain = entry.text;
            if (entry.html) {
                const parsed = new DOMParser().parseFromString(entry.text, 'text/html').body;
                // Line breaks and the ends of paragraphs, headings and list items as spaces
                parsed.querySelectorAll('br, p, li, h3, h4, h5, blockquote, pre').forEach((node) => node.after(' '));
                plain = parsed.textContent;
            }
            details.push(el('span', {class: 'text-muted small text-truncate mm-url', text: plain.replace(/\s+/g, ' ').trim().substring(0, 80)}));
        } else if (property('link', entry, sector)) {
            details.push(badge(t.custom_link, 'blue'));
            details.push(el('span', {class: 'text-muted small text-truncate mm-url', text: urlText(entry.url)}));
        } else {
            if (property('renamed', entry, sector)) {
                details.push(el('span', {class: 'text-muted small', text: t.original.replace('%s', entry.title)}));
            }
            // An entry moved into another section: name of its GLPI section.
            if (property('moved', entry, sector)) {
                const origin = sectors.find((candidate) => !candidate.custom && candidate.id === entry.sector);
                details.push(el('span', {class: 'text-muted small', text: '← ' + (origin ? origin.title || origin.id : entry.sector)}));
            }
            // Opens another page of GLPI than its own one
            if (property('other_page', entry, sector)) {
                details.push(badge(t.badge_other_page, 'blue'));
                details.push(el('span', {class: 'text-muted small text-truncate mm-url', text: urlText(entry.url)}));
            }
        }
        if (property('shortcut', entry, sector)) {
            details.push(badge('Alt+Shift+' + entry.shortcut.toUpperCase(), 'secondary', t.shortcut_badge));
        }
        if (property('home', entry, sector)) {
            details.push(badge(t.badge_home, 'green', t.badge_home_hint));
        }
        // Mark shown next to the name in the menu ("New", …), with its last day; after it greyed
        if (property('tag', entry, sector)) {
            const today = new Date().toISOString().slice(0, 10);
            const expired = !!entry.tag_until && entry.tag_until < today;
            details.push(badge(entry.tag, expired ? 'secondary' : 'green',
                (entry.tag_until ? t.tag_until.replace('%s', formatDate(entry.tag_until)) : t.more_tag) + (expired ? ' – ' + t.badge_expired : '')));
        }
        if (property('newtab', entry, sector)) {
            details.push(badge(t.badge_newtab, 'azure'));
        }
        if (property('embed', entry, sector)) {
            details.push(badge(t.badge_embed, 'azure'));
            if (entry.bar === false) {
                details.push(badge(t.badge_nobar, 'azure'));
            }
        }
        // "Show QR code" (other websites, e-mail and phone links)
        if (property('qr', entry, sector)) {
            details.push(badge(t.badge_qr, 'azure', t.badge_qr_hint));
        }
        // Options of the page the entry opens: one badge each, or – with more than one – a single
        // "Options (2)" badge naming them in its tooltip (keeps the row short)
        const pageOptions = [['count', t.badge_count], ['collapse', t.badge_collapse], ['noheader', t.badge_noheader], ['hidemenus', t.badge_hidemenus], ['nofooter', t.badge_nofooter]]
            .filter(([key]) => property(key, entry, sector)).map(([, text]) => text);
        if (pageOptions.length === 1) {
            details.push(badge(pageOptions[0], 'purple'));
        } else if (pageOptions.length > 1) {
            details.push(badge(t.badge_options.replace('%d', String(pageOptions.length)), 'purple', pageOptions.join(', ')));
        }
        if (property('hidden', entry, sector)) {
            details.push(badge(t.hidden, 'secondary'));
        }
        // Missing because its plugin is deactivated: says so instead of "Not in GLPI's menu"
        if (property('plugin_inactive', entry, sector)) {
            const inactivePlugin = plugins.inactive[entry.id];
            const pluginName = (plugins.inactive_names || {})[inactivePlugin] || inactivePlugin;
            details.push(badge(t.plugin_inactive, 'secondary', t.plugin_inactive_hint.replace('%s', pluginName)));
        } else if (property('unavailable', entry, sector)) {
            details.push(badge(t.not_available, 'warning', t.not_available_hint));
        }
        if (property('isnew', entry, sector)) {
            details.push(badge(t.badge_new, 'green'));
        }
        details.push(iconOnlyBadge(sector, entry));
        details.push(pluginBadge(entry, false));
        details.push(...limitBadges(entry));
        // Clicks are counted in the main menu, and of the own links of the header and the footer and
        // the entries of the user menu (see clicksBadge())
        details.push(clicksBadge(entry, sector));

        if (selected.has(entry)) {
            classes.push('mm-selected');
        }
        const item = el('li', {class: classes.join(' ')}, [
            // Choosing several entries (button "Select several"): a box in front of each
            selectMode ? el('input', {type: 'checkbox', class: 'form-check-input mm-select m-0', 'aria-label': t.select_entry.replace('%s', nameOf(entry)), checked: selected.has(entry), on: {change: (event) => {
                if (event.target.checked) {
                    selected.add(entry);
                } else {
                    selected.delete(entry);
                }
                event.target.closest('.mm-entry').classList.toggle('mm-selected', event.target.checked);
                updateBulkBar();
            }}}) : null,
            el('span', {class: 'mm-handle', title: t.drag, 'aria-hidden': 'true'}, [el('i', {class: 'ti ti-grip-vertical'})]),
            el('i', {class: 'mm-icon ' + iconOf(entry), 'aria-hidden': 'true'}),
            // The name opens the edit dialog (like the pencil); just text in read-only mode and in
            // the locked header (Pro)
            // The name in the own text colour of the entry, as in the menu; its description as tooltip
            data.readonly || lockedHeader(sector)
                ? el('span', {class: 'mm-name', text: nameOf(entry), title: entry.description || null, style: entry.color ? 'color: ' + entry.color : null})
                : el('button', {type: 'button', class: 'mm-name mm-name-link', title: entry.description ? t.edit + ' – ' + entry.description : t.edit, text: nameOf(entry), style: entry.color ? 'color: ' + entry.color : null, on: {click: () => editEntry(entry, sector)}}),
            ...details,
            el('div', {class: 'mm-tools ms-auto d-flex flex-wrap'}, [
                button('ti ti-arrow-up', t.move_up, () => moveEntry(sector, index, -1), {disabled: index === 0}),
                button('ti ti-arrow-down', t.move_down, () => moveEntry(sector, index, 1), {disabled: index === sector.entries.length - 1}),
                button('ti ti-pencil', t.edit, () => editEntry(entry, sector)),
                // Header: only the icon, the name as tooltip
                iconOnlyButton(sector, entry),
                subPagesButton(sector, entry),
                // Also the entry of the editor (it stays reachable through its symbol next to
                // "Collapse menu")
                button(entry.hidden ? 'ti ti-eye-off' : 'ti ti-eye', entry.hidden ? t.show : t.hide, () => setHidden([entry], !entry.hidden, () => {
                    markDirty();
                    render();
                })),
                // Own links and separators: a copy right below (new id; not in "My favorites", whose
                // entries are pages added with the star)
                entry.custom && !data.readonly ? button('ti ti-copy', t.duplicate, () => duplicateEntry(sector, entry)) : null,
                entry.custom ? button('ti ti-trash', t.delete, () => {
                    ask(t.confirm_delete, {danger: true}).then((confirmed) => {
                        const position = sector.entries.indexOf(entry);
                        if (confirmed && position >= 0) {
                            sector.entries.splice(position, 1);
                            markDirty();
                            render();
                        }
                    });
                }, {danger: true}) : null,
                // An entry of another plugin: deactivate that plugin (as for its sections)
                data.plugin_url && pluginOf(entry, false) !== '' && pluginOf(entry, false) !== 'menumanager'
                    ? button('ti ti-plug-off', t.plugin_deactivate + ': ' + (plugins.names[pluginOf(entry, false)] || pluginOf(entry, false)), () => deactivatePlugin(pluginOf(entry, false)), {danger: true}) : null,
                // Entries of GLPI cannot be deleted (GLPI would add them again), but one moved into
                // another section can be taken out of it: it goes back to its section of GLPI.
                // One GLPI's menu does not have (any more) can be removed from the layout.
                !entry.custom && entry.available === false ? button('ti ti-trash', t.remove_missing, () => {
                    ask(t.remove_missing_confirm, {danger: true, ok: t.remove_ok}).then((confirmed) => {
                        const position = sector.entries.indexOf(entry);
                        if (confirmed && position >= 0) {
                            sector.entries.splice(position, 1);
                            markDirty();
                            render();
                        }
                    });
                }, {danger: true}) : null,
                !entry.custom && entry.available !== false && entry.sector !== sector.id ? button('ti ti-trash', t.back_to_glpi, () => backToGlpiSection(sector, index), {danger: true}) : null,
            ]),
        ]);
        nodes.set(item, entry);
        return item;
    }

    // ---------------------------------------------------------------- changes

    function moveSector(index, direction) {
        const target = index + direction;
        if (target < 0 || target >= sectors.length) {
            return;
        }
        [sectors[index], sectors[target]] = [sectors[target], sectors[index]];
        markDirty();
        render();
        announce(t.moved_position.replace('%1$s', nameOf(sectors[target])).replace('%2$d', String(target + 1)).replace('%3$d', String(sectors.length)));
    }

    function moveEntry(sector, index, direction) {
        const target = index + direction;
        if (target < 0 || target >= sector.entries.length) {
            return;
        }
        [sector.entries[index], sector.entries[target]] = [sector.entries[target], sector.entries[index]];
        markDirty();
        render();
        announce(t.moved_position.replace('%1$s', nameOf(sector.entries[target])).replace('%2$d', String(target + 1)).replace('%3$d', String(sector.entries.length)));
    }

    /**
     * A copy of an own link or separator right below it, with a new id and "(copy)" behind its
     * name; the focus goes to the name of the copy (to open its dialog with Enter).
     */
    function duplicateEntry(sector, entry) {
        const position = sector.entries.indexOf(entry);
        if (position < 0) {
            return;
        }
        const copy = JSON.parse(JSON.stringify(entry));
        copy.id = newId();
        // "(copy)" behind the name, also behind the names per language (they win over the name)
        if (copy.label) {
            copy.label = t.copy_of.replace('%s', copy.label);
        }
        for (const language of Object.keys(copy.labels || {})) {
            copy.labels[language] = t.copy_of.replace('%s', copy.labels[language]);
        }
        sector.entries.splice(position + 1, 0, copy);
        markDirty();
        render();
        restoreFocus({node: copy, action: 'name'});
        announce(t.duplicated.replace('%s', nameOf(copy)));
    }

    /**
     * Button with the sub-pages of an entry of GLPI (the buttons GLPI shows on its pages, e.g.
     * "Setup" or "Overview" of a plugin; PluginMenu::subPages()): a list to add one of them as an own
     * link right below the entry. Pages already in the menu are marked and cannot be added again.
     * Null for entries without sub-pages, own links and in read-only mode.
     */
    function subPagesButton(sector, entry) {
        const pages = entry.custom || data.readonly || sector.usermenu || isBar(sector) ? [] : ((data.subpages || {})[entry.id] || []);
        if (pages.length === 0 || !window.bootstrap || !window.bootstrap.Dropdown) {
            return null;
        }
        const title = t.subpages.replace('%d', String(pages.length));
        const toggle = el('button', {
            type: 'button',
            class: 'btn btn-sm btn-ghost-secondary',
            title: title,
            'aria-label': title,
            'aria-haspopup': 'true',
            'aria-expanded': 'false',
            'data-bs-toggle': 'dropdown',
            'data-mm-action': 'subtask',
        }, [el('i', {class: 'ti ti-subtask', 'aria-hidden': 'true'})]);
        const menu = el('ul', {class: 'dropdown-menu dropdown-menu-end mm-subpages'}, [
            el('li', {}, [el('h6', {class: 'dropdown-header', text: t.subpages_header})]),
            ...pages.map((page) => {
                const present = entryForUrl(page.url) !== null;
                return el('li', {}, [el('button', {
                    type: 'button',
                    class: 'dropdown-item',
                    title: present ? t.subpage_present : page.url,
                    disabled: present,
                    on: {click: () => addSubPage(sector, entry, page)},
                }, [
                    el('i', {class: page.icon + ' me-2', 'aria-hidden': 'true'}),
                    el('span', {text: page.name}),
                    present ? el('i', {class: 'ti ti-check ms-auto ps-2 text-success', 'aria-hidden': 'true'}) : null,
                ])]);
            }),
        ]);
        const wrapper = el('div', {class: 'dropdown d-inline-block'}, [toggle, menu]);
        // Placed with "fixed": the list is not cut off by the section (card) or the editor
        window.bootstrap.Dropdown.getOrCreateInstance(toggle, {popperConfig: {strategy: 'fixed'}});
        return wrapper;
    }

    /**
     * A sub-page of an entry of GLPI as an own link right below it, named "<entry> – <sub-page>"
     * (e.g. "Escalade – Setup"), with the icon of the sub-page; the focus goes to its name.
     */
    function addSubPage(sector, entry, page) {
        const position = sector.entries.indexOf(entry);
        if (position < 0 || entryForUrl(page.url) !== null) {
            return;
        }
        const link = {
            id: newId(), custom: true, kind: 'link', hidden: false,
            label: (nameOf(entry) + ' – ' + page.name).substring(0, 100), labels: {}, icon: page.icon,
            url: page.url, target: 'self', collapse: false, noheader: false, hidemenus: false, count: false, profiles: [],
        };
        sector.entries.splice(position + 1, 0, link);
        markDirty();
        render();
        restoreFocus({node: link, action: 'name'});
        announce(t.subpage_added.replace('%s', nameOf(link)));
    }

    /**
     * Takes an entry of GLPI out of the section it was moved into: back to the end of its section
     * of GLPI. Without that section in the layout it is left out, and the editor adds it there
     * again when the menu is loaded (Layout::complete()).
     */
    function backToGlpiSection(sector, index) {
        const [entry] = sector.entries.splice(index, 1);
        const home = sectors.find((candidate) => !candidate.custom && candidate.id === entry.sector);
        if (home && home !== sector) {
            home.entries.push(entry);
        }
        markDirty();
        render();
    }

    /** Deletes an own section: its own links go with it, entries of GLPI go back to their section. */
    function deleteSector(index) {
        const sector = sectors[index];
        ask(t.confirm_delete_sector, {danger: true}).then((confirmed) => {
            // The position may have changed while the dialog was open
            const position = sectors.indexOf(sector);
            if (confirmed && position >= 0) {
                removeSector(position);
            }
        });
    }

    /** An entry of GLPI with GLPI's name, icon, page and options again (its place stays). */
    function resetEntry(entry) {
        return Object.assign(entry, {label: '', labels: {}, icon: '', hidden: false, url: '', target: 'self', collapse: false, noheader: false, hidemenus: false, count: false});
    }

    /**
     * Applies "Reset to GLPI default" of $sector to the list of sections $list (the editor's own,
     * or a copy to find out whether anything would change): its name and icon, its entries in
     * GLPI's order with GLPI's settings (also those moved into other sections); entries of other
     * sections go back to theirs, own links and separators in it are deleted. The user menu: GLPI's
     * user menu again, without the sections shown in it (they are in the main menu again).
     */
    function applyReset(list, sector) {
        if (sector.usermenu) {
            // A copy: the default stays as it is for a second reset
            sector.entries = JSON.parse(JSON.stringify(data.usermenu_default || []));
            list.forEach((other) => delete other.in_usermenu);
            return;
        }
        // Its entries of GLPI, wherever they are now
        const own = [];
        list.forEach((other) => {
            other.entries = other.entries.filter((entry) => {
                if (!entry.custom && entry.sector === sector.id) {
                    own.push(entry);
                    return false;
                }
                return true;
            });
        });
        // Entries of other sections of GLPI go back to theirs; own links and separators go
        sector.entries.filter((entry) => !entry.custom).forEach((entry) => {
            const home = list.find((candidate) => !candidate.custom && candidate.id === entry.sector);
            if (home) {
                home.entries.push(entry);
            }
        });
        const order = (data.native_order || {})[sector.id] || [];
        // Unknown to GLPI's menu of this scope (e.g. no right): at the end
        const position = (entry) => (order.indexOf(entry.key) < 0 ? order.length : order.indexOf(entry.key));
        sector.entries = own.map(resetEntry).sort((a, b) => position(a) - position(b));
        Object.assign(sector, {label: '', labels: {}, icon: '', hidden: false});
        // (the extra menu is a Pro function: its mark stays while they are switched off, as on the server)
        if (!proFrozen) {
            delete sector.panel;
        }
    }

    /**
     * What a reset compares: the sections with their names, icons, marks and entries (each with
     * the settings a reset changes; missing values as their defaults).
     */
    function resetState(list) {
        return JSON.stringify(list.map((sector) => [sector.id, sector.label || '', sector.labels || {}, sector.icon || '', !!sector.hidden, !!sector.panel,
            sector.entries.map((entry) => [entry.id, entry.label || '', entry.labels || {}, entry.icon || '', !!entry.hidden, entry.url || '',
                entry.target || 'self', !!entry.collapse, !!entry.noheader, !!entry.hidemenus, !!entry.count, entry.kind || '', !!entry.nofooter])]));
    }

    /**
     * "Reset to GLPI default" of a section of GLPI or of the user menu (button in its header): if
     * it would change nothing, only a short message; else after a question (see applyReset()).
     */
    function resetSector(sector) {
        // Tried on a copy first
        const list = sector.usermenu ? [sector] : sectors;
        const copy = JSON.parse(JSON.stringify(list));
        applyReset(copy, copy[sector.usermenu ? 0 : list.indexOf(sector)]);
        // (the sections shown in the user menu are not part of its copy)
        const sectionsInIt = !!sector.usermenu && sectors.some((other) => other.in_usermenu);
        if (resetState(copy) === resetState(list) && !sectionsInIt) {
            notify(t.reset_nothing, 'info');
            return;
        }
        ask(sector.usermenu ? t.reset_usermenu_confirm : t.reset_section_confirm, {danger: true, ok: t.reset_ok}).then((confirmed) => {
            if (!confirmed) {
                return;
            }
            applyReset(sectors, sector);
            markDirty();
            render();
        });
    }

    /**
     * Deactivates a plugin after a question (it applies at once, for all users, see
     * SettingsController::deactivatePlugin()); the page is loaded again, as the menu changes.
     */
    function deactivatePlugin(key) {
        const name = plugins.names[key] || key;
        ask(t.plugin_deactivate_confirm.replace('%s', name) + (dirty ? ' ' + t.plugin_deactivate_unsaved : ''), {danger: true, ok: t.plugin_deactivate_ok}).then((confirmed) => {
            if (!confirmed) {
                return;
            }
            window.fetch(data.plugin_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({plugin: key})})
                .then((response) => response.json().catch(() => ({})).then((answer) => (response.ok ? answer : Promise.reject(new Error(answer.error || String(response.status))))))
                .then(() => {
                    // GLPI shows its message about it on the page loaded again
                    setDirty(false);
                    window.location.reload();
                })
                .catch((error) => notify(error && error.message && !/^\d+$/.test(error.message) ? error.message : t.plugin_deactivate_failed, 'error'));
        });
    }

    /** Removes a section; entries of GLPI in it go back to their section of GLPI. */
    function removeSector(index) {
        const [removed] = sectors.splice(index, 1);
        for (const entry of removed.entries) {
            if (entry.custom) {
                continue;
            }
            const home = sectors.find((candidate) => !candidate.custom && candidate.id === entry.sector)
                || sectors.find((candidate) => !candidate.linkonly);
            if (home) {
                home.entries.push(entry);
            }
        }
        markDirty();
        render();
    }

    /** Reads the order of sections and entries from the DOM after drag and drop. */
    function syncFromDom() {
        const userList = document.querySelector('#mm-usermenu .mm-entries');
        if (userMenu && userList) {
            userMenu.entries = Array.from(userList.children).filter((child) => nodes.has(child)).map((child) => nodes.get(child));
        }
        const footerList = document.querySelector('#mm-footer .mm-entries');
        if (footer && footerList) {
            footer.entries = Array.from(footerList.children).filter((child) => nodes.has(child)).map((child) => nodes.get(child));
        }
        const headerList = document.querySelector('#mm-header .mm-entries');
        if (header && headerList) {
            header.entries = Array.from(headerList.children).filter((child) => nodes.has(child)).map((child) => nodes.get(child));
        }
        const list = document.getElementById('mm-sectors');
        sectors = Array.from(list.children).filter((item) => nodes.has(item)).map((item) => {
            const sector = nodes.get(item);
            const entryList = item.querySelector('.mm-entries');
            if (entryList) {
                sector.entries = Array.from(entryList.children).filter((child) => nodes.has(child)).map((child) => nodes.get(child));
            }
            return sector;
        });
    }

    // ---------------------------------------------------------------- moving with the keyboard
    // Alt+↑ / Alt+↓ on an entry (any of its buttons): one place up or down; at the first or last
    // place it goes on into the section before or after it (at its end or start). Alt+Shift+↑ / ↓:
    // straight into the section before or after. On a section: the section moves. Entries of the user
    // menu stay in it. The focus stays on the same button, the new place is announced.
    editor.addEventListener('keydown', (event) => {
        if (!event.altKey || event.ctrlKey || event.metaKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') || data.readonly) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        const item = target ? target.closest('.mm-entry, .mm-sector') : null;
        const node = item ? nodes.get(item) : null;
        if (!node) {
            return;
        }
        event.preventDefault();
        const direction = event.key === 'ArrowUp' ? -1 : 1;
        const place = focusedPlace();
        if (item.classList.contains('mm-sector')) {
            const index = sectors.indexOf(node);
            if (index >= 0) {
                moveSector(index, direction);
            }
            return;
        }
        const sectorItem = item.parentElement ? item.parentElement.closest('.mm-sector') : null;
        const sector = sectorItem ? nodes.get(sectorItem) : null;
        if (!sector) {
            return;
        }
        if (lockedHeader(sector)) {
            notify(t.pro_locked_header, 'warning');
            return;
        }
        const index = sector.entries.indexOf(node);
        const inside = index + direction >= 0 && index + direction < sector.entries.length;
        if (!event.shiftKey && inside) {
            moveEntry(sector, index, direction);
            restoreFocus(place);
            return;
        }
        // Into the section before / after (only sections that hold entries; not out of the user menu
        // or the footer)
        if (sector.usermenu || isBar(sector)) {
            return;
        }
        const holders = sectors.filter((candidate) => !candidate.linkonly);
        const next = holders[holders.indexOf(sector) + direction];
        if (!next) {
            return;
        }
        sector.entries.splice(index, 1);
        if (direction < 0) {
            next.entries.push(node);
        } else {
            next.entries.unshift(node);
        }
        // A collapsed section is opened, so the entry stays visible with the focus on it
        if (collapsed.has(next.id)) {
            setCollapsed(next, false);
        }
        markDirty();
        render();
        restoreFocus(place);
        announce(t.moved_section.replace('%1$s', nameOf(node)).replace('%2$s', nameOf(next))
            .replace('%3$d', String(next.entries.indexOf(node) + 1)).replace('%4$d', String(next.entries.length)));
    });

    // ---------------------------------------------------------------- drag and drop

    let dragged = null;
    // Place of the dragged item when the drag started (parent, next sibling, order of all items)
    let dragOrigin = null;

    /**
     * Element an event happened on. Firefox sends drag events also to text nodes (e.g. the hint
     * text of an empty section), which have no closest(): then their parent element is used.
     */
    function targetElement(event) {
        const target = event.target;
        return target instanceof Element ? target : (target && target.parentElement) || editor;
    }

    // Items become draggable only while the mouse is pressed on their handle, so text in the
    // editor can still be selected and buttons work normally.
    editor.addEventListener('mousedown', (event) => {
        const handle = targetElement(event).closest('.mm-handle');
        if (handle) {
            handle.closest('.mm-entry, .mm-sector').draggable = true;
        }
    });
    editor.addEventListener('mouseup', () => {
        editor.querySelectorAll('[draggable="true"]').forEach((item) => {
            item.draggable = false;
        });
    });

    editor.addEventListener('dragstart', (event) => {
        const item = targetElement(event).closest('.mm-entry, .mm-sector');
        if (!item || !item.draggable) {
            return;
        }
        // Only the innermost item is dragged (an entry, not the section around it).
        event.stopPropagation();
        dragged = item;
        // Where it was: put back there if the drag is cancelled (Escape, dropped outside)
        dragOrigin = {parent: item.parentElement, next: item.nextElementSibling, order: dragOrder(), dropped: false};
        item.classList.add('mm-dragging');
        event.dataTransfer.effectAllowed = 'move';
        // Firefox starts dragging only with some data.
        event.dataTransfer.setData('text/plain', '');
        // A section is dragged with its header as the picture under the pointer: browsers do not
        // start dragging an element that is too large for its picture (an open section with many
        // entries), so nothing would happen at all
        const head = item.classList.contains('mm-sector') ? item.querySelector(':scope > .mm-sector-head') : null;
        if (head && typeof event.dataTransfer.setDragImage === 'function') {
            const box = head.getBoundingClientRect();
            event.dataTransfer.setDragImage(head, Math.max(0, Math.min(box.width, event.clientX - box.left)), Math.max(0, Math.min(box.height, event.clientY - box.top)));
        }
    });

    // Firefox (as the HTML standard says) only sends "dragover" to the editor and allows dropping
    // if "dragenter" is cancelled too; without this, nothing can be dragged there.
    editor.addEventListener('dragenter', (event) => {
        if (dragged) {
            event.preventDefault();
        }
    });

    // Scrolling while dragging: Firefox on Linux does not scroll with the mouse wheel during a drag,
    // and a new section is added at the end of the list. Near the top or bottom edge of the window
    // (EDGE pixels), the page scrolls by itself ("dragover" repeats while the pointer rests there).
    const EDGE = 80;

    /** The element that scrolls the editor: GLPI scrolls an inner container, not always the page. */
    function scrollContainer() {
        for (let node = editor.parentElement; node && node !== document.body; node = node.parentElement) {
            const overflow = window.getComputedStyle(node).overflowY;
            if ((overflow === 'auto' || overflow === 'scroll') && node.scrollHeight > node.clientHeight) {
                return node;
            }
        }
        return document.scrollingElement || document.documentElement;
    }

    /**
     * "Back to the top" (#mm-to-top): shown at the bottom right once the page is scrolled down more
     * than one screen half, above a fixed footer of the Menu Manager; scrolls back to the top and puts
     * the cursor into the search (without scrolling again).
     */
    (function toTop() {
        const topButton = document.getElementById('mm-to-top');
        if (!topButton) {
            return;
        }
        const update = () => {
            const scroller = scrollContainer();
            smoothToggle(topButton, scroller.scrollTop < window.innerHeight / 2);
            // A fixed footer (menumanager.js buildFooter()) stays visible below the button
            const bar = document.querySelector('.mm-footer.mm-footer-fixed');
            topButton.style.bottom = bar ? (bar.offsetHeight + 16) + 'px' : '';
        };
        // "scroll" does not bubble: caught on its way down, for the page and inner containers alike
        document.addEventListener('scroll', update, {capture: true, passive: true});
        window.addEventListener('resize', update);
        topButton.addEventListener('click', () => {
            const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            scrollContainer().scrollTo({top: 0, behavior: reduced ? 'auto' : 'smooth'});
            const search = document.getElementById('mm-search');
            if (search) {
                search.focus({preventScroll: true});
            }
        });
        update();
    })();

    /**
     * "To the start of the editor" (#mm-editor-top, in the row of "Save"): shown once the row "Find
     * entries" (the start of the editor itself, not of the page) is scrolled out of view above; scrolls
     * back so that the row is fully visible below the parts that stay at the top of the window (GLPI's
     * sticky top bar, a fixed header of the Menu Manager), smoothly unless the system asks for reduced
     * motion, and puts the cursor into the search.
     */
    (function editorTop() {
        const button = document.getElementById('mm-editor-top');
        const search = document.getElementById('mm-search');
        const row = search ? search.closest('.card-header') || search : null;
        if (!button || !row) {
            return;
        }
        // Height of what covers the top of the window: sticky or fixed bars at the top edge
        const covered = () => Array.from(document.querySelectorAll('.page > header.navbar, .mm-header')).reduce((sum, bar) => {
            const style = window.getComputedStyle(bar);
            const box = bar.getBoundingClientRect();
            return (style.position === 'sticky' || style.position === 'fixed') && box.height > 0 && box.top <= 1 && style.display !== 'none' ? sum + box.height : sum;
        }, 0);
        const update = () => {
            const shown = row.getBoundingClientRect().bottom < covered();
            button.classList.toggle('mm-shown', shown);
            // (keyboard and screen readers only while it can be seen)
            button.tabIndex = shown ? 0 : -1;
            button.setAttribute('aria-hidden', shown ? 'false' : 'true');
        };
        document.addEventListener('scroll', update, {capture: true, passive: true});
        window.addEventListener('resize', update);
        button.addEventListener('click', () => {
            const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const scroller = scrollContainer();
            const top = row.getBoundingClientRect().top - (scroller === document.scrollingElement || scroller === document.documentElement ? 0 : scroller.getBoundingClientRect().top)
                + scroller.scrollTop - covered() - 8;
            scroller.scrollTo({top: Math.max(0, top), behavior: reduced ? 'auto' : 'smooth'});
            if (search) {
                search.focus({preventScroll: true});
            }
        });
        update();
    })();

    function autoScroll(clientY) {
        let step = 0;
        if (clientY < EDGE) {
            step = -Math.ceil((EDGE - clientY) / 4);
        } else if (clientY > window.innerHeight - EDGE) {
            step = Math.ceil((clientY - (window.innerHeight - EDGE)) / 4);
        }
        if (step !== 0) {
            // "instant": Bootstrap makes the page scroll smoothly, which would lag behind the
            // small steps repeated while dragging
            scrollContainer().scrollBy({top: step, behavior: 'instant'});
        }
    }

    /** Marks the list the dragged item would be dropped into (and only that one). */
    function markDropTarget(list, section) {
        editor.querySelectorAll('.mm-drop-target').forEach((other) => {
            if (other !== list) {
                other.classList.remove('mm-drop-target');
            }
        });
        // An entry into a list, or (section) a section onto the footer
        if (list && dragged && (section || dragged.classList.contains('mm-entry'))) {
            list.classList.add('mm-drop-target');
        }
    }

    /**
     * Moves the dragged item (mouse or finger) live to the place under the pointer: an entry into
     * the list under it (or of the section whose header is under it), a section between the
     * sections; before the first item whose middle is below the pointer. Returns false if there is no
     * place there (e.g. between the user menu and the main menu).
     */
    function placeDragged(target, clientY) {
        const isEntry = dragged.classList.contains('mm-entry');
        // (set again below while the pointer is over the locked header: the last state counts)
        if (dragOrigin) {
            dragOrigin.proRefused = false;
        }
        let list = document.getElementById('mm-sectors');
        // The menu an element is in: user menu, footer, header or main menu
        const menuOf = (element) => (element.closest('#mm-usermenu') ? 'user' : (element.closest('#mm-footer') ? 'footer' : (element.closest('#mm-header') ? 'header' : 'main')));
        if (isEntry) {
            const section = target ? target.closest('.mm-sector') : null;
            list = target ? target.closest('.mm-entries') || (section ? section.querySelector('.mm-entries') : null) : null;
            // Between the main menu, the user menu and the bars entries may be dragged: own links and
            // separators move; an entry of GLPI's main menu dropped into the user menu or a bar is
            // copied there as an own link (see finishDrag()). They stay where they are: the entries of
            // GLPI's user menu (profile, language, …: only GLPI's user menu has them), the sections in
            // a bar and the parts of GLPI's top bar in the header – there the drop is refused, and
            // said once the drag ends (dragOrigin.refused, the last place counts)
            const node = nodes.get(dragged);
            const from = menuOf(dragged);
            const to = list ? menuOf(list) : '';
            if (dragOrigin) {
                dragOrigin.refused = '';
            }
            if (list && from !== to && node) {
                let refused = '';
                if (from === 'user' && !node.custom) {
                    refused = t.usermenu_entry_stays;
                } else if (node.kind === 'section' || WIDGETS[node.kind]) {
                    refused = to === 'user' ? t.usermenu_no_section : 'silent';
                }
                if (refused) {
                    list = null;
                    if (dragOrigin && refused !== 'silent') {
                        dragOrigin.refused = refused;
                    }
                }
            }
            // The locked header (Pro): nothing dragged into it or out of it (said once the drag ends)
            if (list && proFrozen && (from === 'header' || to === 'header')) {
                list = null;
                if (dragOrigin) {
                    dragOrigin.proRefused = true;
                }
            }
        } else if (dragOrigin) {
            // A section over the user menu: not taken ("Show in the user menu" in its dialog does
            // that), said once the drag ends
            dragOrigin.refused = '';
            if (target && target.closest('#mm-usermenu')) {
                dragOrigin.refused = t.usermenu_no_section;
                markDropTarget(null);
                return false;
            }
            // A section over the footer or the header: it is added there when dropped, and stays in
            // the main menu list meanwhile (back at its place)
            let onFooter = target ? target.closest('#mm-footer, #mm-header') : null;
            // The locked header (Pro) takes no section (said once the drag ends)
            if (onFooter && proFrozen && onFooter.id === 'mm-header') {
                onFooter = null;
                dragOrigin.proRefused = true;
            }
            dragOrigin.toFooter = onFooter ? nodes.get(onFooter) || null : null;
            if (onFooter) {
                if (dragged.parentElement !== dragOrigin.parent || dragged.nextElementSibling !== dragOrigin.next) {
                    dragOrigin.parent.insertBefore(dragged, dragOrigin.next && dragOrigin.next.parentElement === dragOrigin.parent ? dragOrigin.next : null);
                }
                markDropTarget(onFooter.querySelector('.mm-entries'), true);
                return true;
            }
        }
        if (!list) {
            return false;
        }
        markDropTarget(list);
        const selector = isEntry ? '.mm-entry' : '.mm-sector';
        const siblings = Array.from(list.children).filter((child) => child !== dragged && child.matches(selector));
        const next = siblings.find((child) => {
            const box = child.getBoundingClientRect();
            return clientY < box.top + box.height / 2;
        });
        if (next) {
            if (next.previousElementSibling !== dragged) {
                list.insertBefore(dragged, next);
            }
        } else if (list.lastElementChild !== dragged) {
            list.append(dragged);
        }
        return true;
    }

    /**
     * Whether the position of a drag event fits its target. Firefox sends some "dragover" events in
     * between with the list of sections as target and the position in the page instead of the window
     * (moved by how far the page is scrolled); placing by them, a dragged section jumped to the end
     * and back all the time and ended anywhere. On the bare list (the gap between two sections) the
     * element at the position must be the list itself.
     */
    function positionFits(event) {
        const target = targetElement(event);
        return target.id !== 'mm-sectors' || document.elementFromPoint(event.clientX, event.clientY) === target;
    }

    editor.addEventListener('dragover', (event) => {
        if (!dragged) {
            return;
        }
        if (!positionFits(event)) {
            // Not used for placing; dropping stays allowed
            event.preventDefault();
            return;
        }
        autoScroll(event.clientY);
        if (placeDragged(targetElement(event), event.clientY)) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        }
    });

    editor.addEventListener('drop', (event) => {
        if (dragged) {
            event.preventDefault();
            // Dropped in the editor: the new place stays (see "dragend")
            if (dragOrigin) {
                dragOrigin.dropped = true;
            }
        }
    });

    /** Order of all sections and entries in the editor (ids), to see whether a drag changed it. */
    function dragOrder() {
        return Array.from(editor.querySelectorAll('.mm-sector, .mm-entry')).map((item) => (nodes.get(item) || {}).id || '').join('|');
    }

    /**
     * End of a drag (mouse: "dragend", finger: lifted or cancelled): the item stays at its new place
     * if it was dropped in the editor ($dropped, or a "drop" event), else it goes back. A change only
     * if the order is another one.
     */
    function finishDrag(dropped) {
        if (!dragged) {
            return;
        }
        const item = dragged;
        item.classList.remove('mm-dragging');
        item.draggable = false;
        dragged = null;
        markDropTarget(null);
        // Dropped over the locked header (Pro): why it did not go in
        if (dragOrigin && dragOrigin.proRefused) {
            notify(t.pro_locked_header, 'warning');
        } else if (dragOrigin && dragOrigin.refused) {
            // Over a list that does not take it (e.g. an entry of GLPI's user menu over the main menu)
            notify(dragOrigin.refused, 'warning');
        }
        // A section dropped onto the footer or the header: added there (it stayed at its place in
        // the main menu)
        if (dragOrigin && dragOrigin.toFooter && (dropped || dragOrigin.dropped)) {
            const sector = nodes.get(item);
            const bar = dragOrigin.toFooter;
            dragOrigin = null;
            if (sector && !addFooterSection(sector, bar)) {
                notify(barText(bar, 'section_present'), 'info');
            }
            return;
        }
        // Cancelled (Escape, or dropped outside the editor: no "drop" in it): back to its place.
        // The items are moved while dragging, so they would otherwise stay at the last position.
        if (dragOrigin && !(dropped || dragOrigin.dropped)) {
            dragOrigin.parent.insertBefore(item, dragOrigin.next && dragOrigin.next.parentElement === dragOrigin.parent ? dragOrigin.next : null);
        }
        // An entry of GLPI's main menu dropped into the footer, the header or the user menu: it stays
        // in its section (these hold own links only, apart from GLPI's own entries of the user menu);
        // an own link to its page takes the place it was dropped at
        const droppedNode = nodes.get(item);
        const barElement = item.closest('#mm-footer, #mm-header, #mm-usermenu');
        const droppedBar = barElement ? nodes.get(barElement) : null;
        if (droppedBar && droppedNode && !droppedNode.custom && droppedNode.kind !== 'section' && !WIDGETS[droppedNode.kind] && dragOrigin
            && !dragOrigin.parent.closest('#mm-footer, #mm-header, #mm-usermenu')) {
            const position = Array.from(item.parentElement.children).filter((child) => nodes.has(child)).indexOf(item);
            dragOrigin.parent.insertBefore(item, dragOrigin.next && dragOrigin.next.parentElement === dragOrigin.parent ? dragOrigin.next : null);
            dragOrigin = null;
            syncFromDom();
            droppedBar.entries.splice(Math.max(0, position), 0, {
                id: newId(), custom: true, kind: 'link', hidden: false, label: nameOf(droppedNode), labels: {},
                icon: droppedNode.icon || droppedNode.nicon || '', url: droppedNode.url || droppedNode.npage || '',
                target: droppedNode.target === 'blank' ? 'blank' : 'self', collapse: false, noheader: false, hidemenus: false, count: false, profiles: [],
            });
            markDirty();
            render();
            announce((droppedBar.usermenu ? t.usermenu_entry_copied : barText(droppedBar, 'entry_copied')).replace('%s', nameOf(droppedNode)));
            return;
        }
        // Nothing moved (e.g. a short drag back to the same place): no unsaved change
        const changed = !dragOrigin || dragOrder() !== dragOrigin.order;
        dragOrigin = null;
        if (!changed) {
            return;
        }
        syncFromDom();
        markDirty();
        render();
    }

    editor.addEventListener('dragend', () => finishDrag(false));

    // Touch screens (and pens): HTML5 drag and drop does not start with a finger. The grip is
    // dragged with Pointer Events instead, with the same placing as above; lifting the finger drops.
    editor.addEventListener('pointerdown', (event) => {
        const handle = event.pointerType === 'mouse' ? null : targetElement(event).closest('.mm-handle');
        const item = handle ? handle.closest('.mm-entry, .mm-sector') : null;
        if (!item || data.readonly || dragged) {
            return;
        }
        event.preventDefault();
        dragged = item;
        dragOrigin = {parent: item.parentElement, next: item.nextElementSibling, order: dragOrder(), dropped: false};
        item.classList.add('mm-dragging');
        try {
            // The moves of the finger come to the grip, also outside it
            handle.setPointerCapture(event.pointerId);
        } catch (error) {
            // Not an active pointer (e.g. a simulated one): the moves still come while over the grip
        }
        const move = (moveEvent) => {
            autoScroll(moveEvent.clientY);
            // The element under the finger (not the captured grip)
            placeDragged(document.elementFromPoint(moveEvent.clientX, moveEvent.clientY), moveEvent.clientY);
        };
        const end = (endEvent) => {
            handle.removeEventListener('pointermove', move);
            handle.removeEventListener('pointerup', end);
            handle.removeEventListener('pointercancel', end);
            finishDrag(endEvent.type === 'pointerup');
        };
        handle.addEventListener('pointermove', move);
        handle.addEventListener('pointerup', end);
        handle.addEventListener('pointercancel', end);
    });


    const field = (id) => document.getElementById(id);

    /** Adds an event handler to the element with this id, if the page has it. */
    function onElement(id, event, handler) {
        const element = field(id);
        if (element) {
            element.addEventListener(event, handler);
        }
    }

    // ---------------------------------------------------------------- comparing a version
    // "Compare" next to the versions: what is different between the chosen saved version and the
    // layout in the editor (with unsaved changes), as a list by kind of change.

    /** The sections and entries of a layout by their ids, with their section and position. */
    function indexLayout(layout) {
        const sectorsById = new Map();
        const entriesById = new Map();
        const lists = (layout.sectors || []).map((sector) => ({sector: sector, entries: sector.entries || []}));
        if (Array.isArray(layout.usermenu)) {
            lists.push({sector: {id: 'usermenu', usermenu: true, title: t.user_menu, label: '', labels: {}}, entries: layout.usermenu});
        }
        if (layout.header && Array.isArray(layout.header.entries)) {
            lists.push({sector: {id: 'header', header: true, title: t.header, label: '', labels: {}}, entries: layout.header.entries});
        }
        if (layout.footer && Array.isArray(layout.footer.entries)) {
            lists.push({sector: {id: 'footer', footer: true, title: t.footer, label: '', labels: {}}, entries: layout.footer.entries});
        }
        lists.forEach(({sector, entries}, index) => {
            sectorsById.set(sector.id, {node: sector, index: index});
            entries.forEach((entry, position) => entriesById.set(entry.id, {node: entry, sector: sector, index: position}));
        });
        return {sectors: sectorsById, entries: entriesById};
    }

    /** The settings of a node apart from its name, visibility, entries and the data of the editor. */
    function otherSettings(node) {
        const copy = Object.assign({}, node);
        ['label', 'labels', 'hidden', 'entries', 'title', 'nicon', 'npage', 'available', 'isnew', 'linkonly'].forEach((key) => delete copy[key]);
        return JSON.stringify(Object.keys(copy).sort().map((key) => [key, copy[key]]));
    }

    /** The differences between a saved version and the layout in the editor, by kind. */
    function compareLayouts(saved, current) {
        const before = indexLayout(saved);
        const now = indexLayout(current);
        const groups = {added: [], removed: [], moved: [], order: [], renamed: [], hidden: [], shown: [], changed: []};
        const label = (item) => (item.sector ? t.compare_in.replace('%1$s', nameOf(item.node)).replace('%2$s', nameOf(item.sector)) : t.compare_section.replace('%s', nameOf(item.node)));
        const compareCommon = (old, item) => {
            if (nameOf(old.node) !== nameOf(item.node)) {
                groups.renamed.push(t.compare_from_to.replace('%1$s', item.sector ? nameOf(item.sector) : t.section).replace('%2$s', nameOf(old.node)).replace('%3$s', nameOf(item.node)));
            }
            if (!old.node.hidden && item.node.hidden) {
                groups.hidden.push(label(item));
            } else if (old.node.hidden && !item.node.hidden) {
                groups.shown.push(label(item));
            }
            if (otherSettings(old.node) !== otherSettings(item.node)) {
                groups.changed.push(label(item));
            }
        };
        now.sectors.forEach((item, id) => {
            const old = before.sectors.get(id);
            if (!old) {
                groups.added.push(label(item));
                return;
            }
            compareCommon(old, item);
        });
        before.sectors.forEach((item, id) => {
            if (!now.sectors.has(id)) {
                groups.removed.push(label(item));
            }
        });
        // Order of the sections: those in both, compared in their order
        const commonSectors = (list) => Array.from(list.keys()).filter((id) => before.sectors.has(id) && now.sectors.has(id));
        if (commonSectors(before.sectors).join('|') !== commonSectors(now.sectors).join('|')) {
            groups.order.push(t.compare_sections_order);
        }
        now.entries.forEach((item, id) => {
            const old = before.entries.get(id);
            if (!old) {
                groups.added.push(label(item));
                return;
            }
            if (old.sector.id !== item.sector.id) {
                groups.moved.push(t.compare_from_to.replace('%1$s', nameOf(item.node)).replace('%2$s', nameOf(old.sector)).replace('%3$s', nameOf(item.sector)));
            }
            compareCommon(old, item);
        });
        before.entries.forEach((item, id) => {
            if (!now.entries.has(id)) {
                groups.removed.push(label(item));
            }
        });
        // Order within a section: the entries that were there before and are there now
        now.sectors.forEach((item, id) => {
            const old = before.sectors.get(id);
            if (!old) {
                return;
            }
            const inSector = (index, sectorId) => Array.from(index.entries.entries()).filter(([, entry]) => entry.sector.id === sectorId).sort((a, b) => a[1].index - b[1].index).map(([entryId]) => entryId);
            const common = (list) => list.filter((entryId) => before.entries.has(entryId) && now.entries.has(entryId) && before.entries.get(entryId).sector.id === id && now.entries.get(entryId).sector.id === id);
            if (common(inSector(before, id)).join('|') !== common(inSector(now, id)).join('|')) {
                groups.order.push(t.compare_section.replace('%s', nameOf(item.node)));
            }
        });
        return groups;
    }

    /** Shows the differences in the dialog "Compare". */
    function showComparison(versionLabel, groups) {
        field('mm-compare-title').textContent = t.compare_title.replace('%s', versionLabel);
        const body = field('mm-compare-body');
        body.replaceChildren();
        const kinds = [['added', t.compare_added], ['removed', t.compare_removed], ['moved', t.compare_moved], ['order', t.compare_order],
            ['renamed', t.compare_renamed], ['hidden', t.compare_hidden], ['shown', t.compare_shown], ['changed', t.compare_changed]];
        let any = false;
        kinds.forEach(([kind, title]) => {
            if (groups[kind].length === 0) {
                return;
            }
            any = true;
            body.append(el('h3', {class: 'h4 mt-2 mb-1', text: title + ' (' + groups[kind].length + ')'}),
                el('ul', {class: 'mb-2', 'data-mm-compare': kind}, groups[kind].map((text) => el('li', {text: text}))));
        });
        if (!any) {
            body.append(el('p', {class: 'mb-0', text: t.compare_none}));
        }
        window.bootstrap.Modal.getOrCreateInstance(field('mm-compare')).show();
    }

    /**
     * While something loads (e.g. "Preview", "Compare"): a spinner on the button instead of its icon
     * (the gaps of the icon kept), the button locked unless $lock is false. Returns the function that
     * puts the button back. Called again while it is busy, the icon of the button is still the one
     * put back at the end (kept in "data-mm-icon").
     */
    function busyButton(button, lock = true) {
        button.disabled = button.disabled || lock;
        button.setAttribute('aria-busy', 'true');
        const icon = button.querySelector('i');
        if (icon) {
            if (button.dataset.mmIcon === undefined) {
                button.dataset.mmIcon = icon.className;
            }
            // (classes "me-1", "me-sm-1", "ms-2", …: the gap to the text of the button)
            icon.className = ['spinner-border', 'spinner-border-sm', ...button.dataset.mmIcon.split(/\s+/).filter((name) => /^m[se]-/.test(name))].join(' ');
        }
        return () => {
            if (lock) {
                button.disabled = false;
            }
            button.removeAttribute('aria-busy');
            if (icon && button.dataset.mmIcon !== undefined) {
                icon.className = button.dataset.mmIcon;
                delete button.dataset.mmIcon;
            }
        };
    }

    // Number of the newest "Compare" request: an older answer arriving later is ignored (it would
    // else show the differences of a version chosen before)
    let compareRequest = 0;

    onElement('mm-version-compare', 'click', () => {
        const option = field('mm-version') ? field('mm-version').selectedOptions[0] : null;
        if (!option || !data.version_url || !window.bootstrap) {
            return;
        }
        const request = ++compareRequest;
        const url = data.version_url + '?' + new URLSearchParams({scope: data.scope, id: option.value});
        // Loading can take a few seconds: a spinner on the button meanwhile (not locked: another
        // version can be chosen and compared at once; the spinner goes with the newest answer)
        const done = busyButton(field('mm-version-compare'), false);
        window.fetch(url, {credentials: 'same-origin', headers: ajaxHeaders()})
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then((answer) => {
                if (request !== compareRequest) {
                    return;
                }
                showComparison(option.textContent.trim(), compareLayouts(answer.layout || {sectors: []},
                    {sectors: sectors, usermenu: userMenu ? userMenu.entries : (answer.layout || {}).usermenu, footer: footerState() || (answer.layout || {}).footer,
                        header: headerState() || (answer.layout || {}).header}));
            })
            .catch(() => {
                if (request === compareRequest) {
                    notify(t.compare_failed, 'error');
                }
            })
            .finally(() => {
                if (request === compareRequest) {
                    done();
                }
            });
    });

    // ---------------------------------------------------------------- choosing several entries
    // "Select several" shows a box in front of every entry; the bar above the list then hides, shows,
    // moves (into a section) or deletes (own links and separators) all chosen ones at once.

    /** The chosen entries that still exist, each with its section. */
    function selectedEntries() {
        const found = [];
        (userMenu ? [userMenu] : []).concat(header ? [header] : [], sectors, footer ? [footer] : []).forEach((sector) => sector.entries.forEach((entry) => {
            if (selected.has(entry)) {
                found.push({sector: sector, entry: entry});
            }
        }));
        return found;
    }

    /** Shows the bar while choosing: the number chosen, the actions only with something chosen. */
    function updateBulkBar() {
        const bar = field('mm-bulk');
        if (!bar) {
            return;
        }
        const count = selectedEntries().length;
        smoothToggle(bar, !selectMode);
        field('mm-bulk-count').textContent = t.selected_count.replace('%d', String(count));
        bar.querySelectorAll('[data-mm-bulk]').forEach((button) => {
            button.disabled = count === 0;
        });
        // The sections an entry can be moved into (not the user menu, not sections without entries)
        const target = field('mm-bulk-target');
        const before = target.value;
        target.replaceChildren(el('option', {value: '', text: t.move_to_section}), ...sectors.filter((sector) => !sector.linkonly).map((sector) => el('option', {value: sector.id, text: nameOf(sector)})));
        target.value = before;
        target.disabled = count === 0;
        // (the tick box "Multiple selection" also follows changes made elsewhere, e.g. Escape)
        field('mm-select-mode').checked = selectMode;
    }

    function setSelectMode(on) {
        selectMode = on;
        if (!on) {
            selected.clear();
        }
        render();
        updateBulkBar();
    }

    /** Runs an action on every chosen entry; afterwards a change like any other (undo, save). */
    function bulk(action) {
        const chosen = selectedEntries();
        if (chosen.length === 0) {
            return;
        }
        if (action === 'hide' || action === 'show') {
            // (showing entries limited to profiles not found here asks first, see setHidden())
            setHidden(chosen.map(({entry}) => entry), action === 'hide', () => {
                markDirty();
                render();
                updateBulkBar();
                announce(plural(t.bulk_done, chosen.length).replace('%d', String(chosen.length)));
            });
            return;
        } else if (action === 'properties') {
            // A dialog first; applied as one change (see applyBulkProperties())
            bulkProperties();
            return;
        } else if (action === 'move') {
            const target = sectors.find((sector) => sector.id === field('mm-bulk-target').value);
            if (!target) {
                return;
            }
            // Entries of the user menu and the footer stay there
            chosen.filter(({sector}) => !sector.usermenu && !isBar(sector) && sector !== target).forEach(({sector, entry}) => {
                sector.entries.splice(sector.entries.indexOf(entry), 1);
                target.entries.push(entry);
            });
            field('mm-bulk-target').value = '';
        } else if (action === 'delete') {
            // Only own links and separators can be deleted (entries of GLPI would come back)
            const own = chosen.filter(({entry}) => entry.custom);
            if (own.length === 0) {
                notify(t.bulk_delete_none, 'info');
                return;
            }
            ask(plural(t.bulk_delete_confirm, own.length).replace('%d', String(own.length)), {danger: true}).then((confirmed) => {
                if (!confirmed) {
                    return;
                }
                own.forEach(({sector, entry}) => {
                    sector.entries.splice(sector.entries.indexOf(entry), 1);
                    selected.delete(entry);
                });
                markDirty();
                render();
                updateBulkBar();
                announce(plural(t.bulk_done, own.length).replace('%d', String(own.length)));
            });
            return;
        }
        markDirty();
        render();
        updateBulkBar();
        announce(plural(t.bulk_done, chosen.length).replace('%d', String(chosen.length)));
    }

    onElement('mm-select-mode', 'change', () => setSelectMode(field('mm-select-mode').checked));
    document.querySelectorAll('[data-mm-bulk]').forEach((button) => button.addEventListener('click', () => bulk(button.dataset.mmBulk)));
    onElement('mm-bulk-all', 'click', () => {
        // All entries shown now (the search may have hidden some)
        editor.querySelectorAll('.mm-entry:not(.d-none)').forEach((item) => {
            const entry = nodes.get(item);
            if (entry) {
                selected.add(entry);
            }
        });
        render();
        updateBulkBar();
    });
    onElement('mm-bulk-none', 'click', () => {
        selected.clear();
        render();
        updateBulkBar();
    });
    onElement('mm-bulk-close', 'click', () => setSelectMode(false));


    // ---------------------------------------------------------------- drop links from the menu

    // A link dragged from GLPI's menu on the left (or from another tab, the bookmarks, ...) and
    // dropped on a section of the editor: an entry of the menu that is in the layout already is
    // moved there; any other page of GLPI or other website becomes an own link (named after the
    // text of the link). This uses the browser's drag and drop, the only way to take a link from
    // outside the editor; the entries of the editor itself are dragged by their grip (see above).

    /** Whether something dragged over the editor is a link. */
    function isLinkDrag(event) {
        const types = Array.from((event.dataTransfer && event.dataTransfer.types) || []);
        // Not an item of the editor itself
        return !data.readonly && !dragged && (types.includes('text/uri-list') || types.includes('text/x-moz-url'));
    }

    /** List of entries a link would be dropped into: the one under the pointer, or of the section whose header is there. */
    function dropList(event) {
        const target = targetElement(event);
        const section = target.closest('.mm-sector');
        const list = target.closest('.mm-entries') || (section ? section.querySelector('.mm-entries') : null);
        // (not into the locked header: a Pro function while they are switched off)
        return list && editor.contains(list) && !lockedHeader(nodes.get(list.closest('.mm-sector'))) ? list : null;
    }

    /**
     * Icon of a link (its <i> element, e.g. in the user menu or the breadcrumbs) as the layout stores
     * it: only the classes of the icon fonts – "ti", "ti-<name>" (Tabler, GLPI's icons) and "fa",
     * "fas"/"far"/"fab", "fa-<name>" (Font Awesome, older plugins) –, not those for spacing or size
     * ("me-1", "fa-fw", …). '' without an icon.
     */
    function iconOfLink(anchor) {
        const element = anchor ? anchor.querySelector('i[class]') : null;
        if (!element) {
            return '';
        }
        // ^(?:ti|fa[srb]?)$ = the font class itself; ^(?:ti|fa)-[a-z0-9-]+$ = the name of an icon
        const classes = Array.from(element.classList).filter((name) => /^(?:ti|fa[srb]?)$/.test(name) || (/^(?:ti|fa)-[a-z0-9-]+$/.test(name) && name !== 'fa-fw'));
        // An icon needs its name, not only the font class
        return classes.some((name) => name.includes('-')) ? classes.join(' ') : '';
    }

    /**
     * Address, name and icon of the dropped link (Firefox: "text/x-moz-url" = address and name on
     * two lines). The icon comes from the dragged HTML, else from the same link on this page (e.g.
     * in the user menu: the browser does not always pass the HTML of the link).
     */
    function droppedLink(transfer) {
        const mozUrl = (transfer.getData('text/x-moz-url') || '').split(/\r?\n/);
        // "text/uri-list": one address per line, lines starting with "#" are comments
        const uriList = (transfer.getData('text/uri-list') || '').split(/\r?\n/).filter((line) => line.trim() !== '' && !line.startsWith('#'));
        const url = (mozUrl[0] || uriList[0] || '').trim();
        let name = (mozUrl[1] || '').trim();
        // The link from "text/html" (parsed in an inactive document: no scripts, no requests)
        const html = transfer.getData('text/html');
        const anchor = html ? new DOMParser().parseFromString(html, 'text/html').querySelector('a') : null;
        if (name === '' && anchor) {
            name = anchor.textContent.replace(/\s+/g, ' ').trim();
        }
        let icon = iconOfLink(anchor);
        if (icon === '' && url !== '') {
            let address = '';
            try {
                address = new URL(url, document.baseURI).href;
            } catch (error) {
                address = '';
            }
            // The same link elsewhere on this page (not in the editor itself)
            const same = Array.from(document.querySelectorAll('a[href]')).find((link) => link.href === address && !editor.contains(link) && iconOfLink(link) !== '');
            icon = same ? iconOfLink(same) : '';
        }
        return {url: url, name: name, icon: icon};
    }

    /**
     * Address as the layout stores it: pages of this GLPI as "/front/..." (without the address of
     * GLPI and without the page options of the menu), other websites as they are, '' if neither.
     */
    function layoutUrl(address) {
        let url;
        try {
            url = new URL(address, document.baseURI);
        } catch (error) {
            return '';
        }
        const glpi = new URL((data.root_doc || '') + '/', document.baseURI);
        if (url.origin === glpi.origin && (url.pathname + '/').startsWith(glpi.pathname)) {
            // Only the page options of the menu are removed; the rest of the query stays as it is
            // (searchParams would encode it anew, e.g. "[" as "%5B", and the entry of the menu
            // would no longer be recognized). ([?&])mm_view=[^&#]*&? = the parameter with its value
            // and a following "&"; [?&]$ = a "?" or "&" left over at the end.
            const search = url.search.replace(/([?&])mm_view=[^&#]*&?/, '$1').replace(/[?&]$/, '');
            const path = url.pathname.substring(glpi.pathname.length - 1) + search + url.hash;
            return path.startsWith('/') ? path : '/' + path;
        }
        return /^https?:$/.test(url.protocol) ? url.href : '';
    }

    /** The entry of the layout a link of the menu stands for (by its page or own link), or null. */
    function entryForUrl(url) {
        // Own links: the menu links them through /plugins/menumanager/go/<id> or /view/<id>
        const own = /^\/plugins\/menumanager\/(?:go|view)\/(c[a-z0-9]{4,20})(?:[?#]|$)/.exec(url);
        for (const sector of sectors) {
            for (const entry of sector.entries) {
                if (own ? entry.id === own[1] : (!isSeparator(entry) && (entry.url || entry.npage) === url)) {
                    return {entry: entry, sector: sector};
                }
            }
        }
        return null;
    }

    editor.addEventListener('dragenter', (event) => {
        // Cancelled, so the browser allows the drop (Firefox needs this as well as "dragover")
        if (isLinkDrag(event) && dropList(event)) {
            event.preventDefault();
        }
    });

    editor.addEventListener('dragover', (event) => {
        if (!isLinkDrag(event)) {
            return;
        }
        const list = dropList(event);
        autoScroll(event.clientY);
        editor.querySelectorAll('.mm-drop-target').forEach((other) => other !== list && other.classList.remove('mm-drop-target'));
        if (!list) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = event.dataTransfer.effectAllowed === 'move' ? 'move' : 'copy';
        list.classList.add('mm-drop-target');
    });

    editor.addEventListener('dragleave', (event) => {
        // Left the editor: no mark
        if (!editor.contains(event.relatedTarget)) {
            editor.querySelectorAll('.mm-drop-target').forEach((list) => list.classList.remove('mm-drop-target'));
        }
    });

    editor.addEventListener('drop', (event) => {
        if (!isLinkDrag(event)) {
            return;
        }
        const list = dropList(event);
        editor.querySelectorAll('.mm-drop-target').forEach((other) => other.classList.remove('mm-drop-target'));
        const target = list ? nodes.get(list.closest('.mm-sector')) : null;
        // Never let the browser open the link instead
        event.preventDefault();
        if (!target) {
            return;
        }
        const link = droppedLink(event.dataTransfer);
        const url = layoutUrl(link.url);
        if (url === '' || !isValidUrl(url)) {
            return;
        }
        // Position: before the first entry whose middle is below the pointer
        const items = Array.from(list.children).filter((child) => child.matches('.mm-entry'));
        let index = items.findIndex((child) => {
            const box = child.getBoundingClientRect();
            return event.clientY < box.top + box.height / 2;
        });
        if (index < 0) {
            index = target.entries.length;
        }

        // On the user menu and the footer: always an own link (entries of the main menu stay there;
        // these menus hold own links only)
        const found = target.usermenu || isBar(target) ? null : entryForUrl(url);
        if (found) {
            // Already in the layout (an entry of the menu): moved to the new place
            const from = found.sector.entries.indexOf(found.entry);
            found.sector.entries.splice(from, 1);
            if (found.sector === target && from < index) {
                index--;
            }
            target.entries.splice(index, 0, found.entry);
        } else {
            target.entries.splice(index, 0, {
                id: newId(), custom: true, kind: 'link', hidden: false,
                label: (link.name || url).substring(0, 100), labels: {}, icon: link.icon,
                url: url, target: 'self', collapse: false, noheader: false, hidemenus: false, count: false, profiles: [],
            });
        }
        markDirty();
        render();
    });

    // Read-only (right READ without UPDATE): the layout is shown without the controls to change it.
    if (data.readonly) {
        editor.classList.add('mm-readonly');
    }

    // ---------------------------------------------------------------- icon choice

    // Icons are chosen from GLPI's catalog of the Tabler icons (lib/tablericons-definitions.js,
    // window.tablericons_definitions: name => {category, tags}), by category, without typing.
    const ICON_PAGE_SIZE = 160;
    let iconCatalog = null;
    let iconDefault = '';
    let iconShown = 0;

    /** Icons of the catalog, sorted by name: [{name, category, tags}]. */
    function getIconCatalog() {
        if (iconCatalog !== null) {
            return iconCatalog;
        }
        iconCatalog = [];
        for (const [name, definition] of Object.entries(window.tablericons_definitions || {})) {
            iconCatalog.push({name: name, category: definition.category || 'Other', tags: (definition.tags || []).join(' ')});
        }
        // Fallback without the catalog: the icon classes defined in GLPI's stylesheets.
        if (iconCatalog.length === 0) {
            for (const sheet of Array.from(document.styleSheets)) {
                let rules = [];
                try {
                    rules = Array.from(sheet.cssRules);
                } catch (error) {
                    continue; // stylesheet of another origin
                }
                for (const rule of rules) {
                    // ".ti-name:before" or ".ti-name::before": an icon of the Tabler icon font
                    const match = /^\.ti-([a-z0-9-]+)::?before$/.exec(rule.selectorText || '');
                    if (match) {
                        iconCatalog.push({name: match[1], category: 'Other', tags: ''});
                    }
                }
            }
        }
        iconCatalog.sort((a, b) => a.name.localeCompare(b.name));
        return iconCatalog;
    }

    /** Name of a category in the user's language (GLPI translates them in the context "icons"). */
    function categoryLabel(category) {
        return typeof window._x === 'function' ? window._x('icons', category) : category;
    }

    function fillIconCategories() {
        const select = field('mm-icon-category');
        if (select.options.length > 0) {
            return;
        }
        select.append(el('option', {value: '', text: t.all_categories}));
        const categories = [...new Set(getIconCatalog().map((icon) => icon.category))];
        categories.sort((a, b) => categoryLabel(a).localeCompare(categoryLabel(b)));
        for (const category of categories) {
            select.append(el('option', {value: category, text: categoryLabel(category)}));
        }
    }

    /** Icons matching the chosen category and the optional name filter. */
    function filteredIcons() {
        const category = field('mm-icon-category').value;
        const words = field('mm-icon-search').value.trim().toLowerCase().split(/\s+/).filter((word) => word !== '');
        return getIconCatalog().filter((icon) => (category === '' || icon.category === category)
            && words.every((word) => icon.name.includes(word) || icon.tags.includes(word)));
    }

    /**
     * Shows the matching icons, one page at a time. "more" adds the next page (when the end of the
     * scrollable list is reached) instead of starting again at the top.
     */
    function renderIconGrid(more) {
        const grid = field('mm-icon-grid');
        const icons = filteredIcons();
        if (!more) {
            grid.replaceChildren();
            grid.scrollTop = 0;
            iconShown = 0;
        } else if (iconShown >= icons.length) {
            return;
        }
        const current = field('mm-f-icon').value;
        for (const icon of icons.slice(iconShown, iconShown + ICON_PAGE_SIZE)) {
            const value = 'ti ti-' + icon.name;
            grid.append(el('button', {
                type: 'button',
                class: 'mm-icon-option' + (value === current ? ' active' : ''),
                title: icon.name,
                'aria-label': icon.name,
                role: 'option',
                'aria-selected': value === current ? 'true' : 'false',
                // One tab stop for the whole grid (the chosen icon, else the first); arrows move in it
                tabindex: '-1',
                on: {click: () => {
                    iconBeforeDefault = '';
                    setIcon(value);
                    toggleIconPicker(false);
                    // The grid is hidden now: the focus goes to the button that opens it
                    field('mm-f-icon-toggle').focus();
                }},
            }, [el('i', {class: value, 'aria-hidden': 'true'})]));
        }
        iconShown = Math.min(icons.length, iconShown + ICON_PAGE_SIZE);
        const options = grid.querySelectorAll('.mm-icon-option');
        if (options.length > 0 && !grid.querySelector('.mm-icon-option[tabindex="0"]')) {
            (grid.querySelector('.mm-icon-option.active') || options[0]).tabIndex = 0;
        }
        if (icons.length === 0) {
            grid.append(el('div', {class: 'text-muted small p-2', text: t.no_icons}));
        }
    }

    // Arrow keys in the icon grid: left/right to the neighbour, up/down one row (the number of icons
    // in a row is read from their positions), Home/End to the first/last icon
    field('mm-icon-grid').addEventListener('keydown', (event) => {
        const options = Array.from(field('mm-icon-grid').querySelectorAll('.mm-icon-option'));
        const index = event.target instanceof Element ? options.indexOf(event.target.closest('.mm-icon-option')) : -1;
        if (index < 0) {
            return;
        }
        const perRow = Math.max(1, options.filter((option) => option.offsetTop === options[0].offsetTop).length);
        const moves = {ArrowLeft: -1, ArrowRight: 1, ArrowUp: -perRow, ArrowDown: perRow, Home: -index, End: options.length - 1 - index};
        if (!(event.key in moves)) {
            return;
        }
        event.preventDefault();
        const next = options[Math.min(options.length - 1, Math.max(0, index + moves[event.key]))];
        options.forEach((option) => {
            option.tabIndex = option === next ? 0 : -1;
        });
        next.focus();
    });

    // The icon chosen before "Default icon" was clicked: the button then offers to take it back
    // ('' = nothing to take back; forgotten when another icon is chosen or another dialog opens)
    let iconBeforeDefault = '';

    /**
     * Sets the chosen icon ('' = icon of GLPI or the default one) and updates the preview. The button
     * next to it: "Default icon" while an own icon is chosen, "Undo" right after it was clicked (back
     * to the icon before), hidden while the default icon is shown and there is nothing to take back.
     */
    function setIcon(value) {
        field('mm-f-icon').value = value;
        field('mm-f-icon-preview').className = value || iconDefault;
        field('mm-f-icon-name').textContent = value ? value.replace(/^ti ti-/, '') : t.default_icon;
        const reset = field('mm-f-icon-reset');
        const undo = value === '' && iconBeforeDefault !== '';
        smoothToggle(reset, value === '' && !undo);
        // (its icon and name: back to the icon chosen before, or to the default one)
        reset.replaceChildren(el('i', {class: (undo ? 'ti ti-arrow-back-up' : 'ti ti-restore') + ' me-1', 'aria-hidden': 'true'}), undo ? t.icon_undo_default : t.default_icon_button);
        reset.title = undo ? t.icon_undo_default_hint.replace('%s', iconBeforeDefault.replace(/^ti ti-/, '')) : '';
    }

    function toggleIconPicker(show) {
        const picker = field('mm-icon-picker');
        smoothToggle(picker, !show);
        field('mm-f-icon-toggle').setAttribute('aria-expanded', show ? 'true' : 'false');
        if (show) {
            fillIconCategories();
            // Start in the category of the current icon, so it is in view.
            const current = getIconCatalog().find((icon) => 'ti ti-' + icon.name === field('mm-f-icon').value);
            field('mm-icon-category').value = current ? current.category : '';
            field('mm-icon-search').value = '';
            renderIconGrid(false);
            // Cursor in the name filter, so typing filters at once
            field('mm-icon-search').focus();
        }
    }

    field('mm-f-icon-toggle').addEventListener('click', () => toggleIconPicker(isHidden(field('mm-icon-picker'))));
    // "Default icon", and right after it "Undo" back to the icon before
    field('mm-f-icon-reset').addEventListener('click', () => {
        if (field('mm-f-icon').value === '' && iconBeforeDefault !== '') {
            const before = iconBeforeDefault;
            iconBeforeDefault = '';
            setIcon(before);
            return;
        }
        iconBeforeDefault = field('mm-f-icon').value;
        setIcon('');
    });
    field('mm-icon-category').addEventListener('change', () => renderIconGrid(false));
    field('mm-icon-search').addEventListener('input', () => renderIconGrid(false));
    // Next page of icons when the list is scrolled close to its end (less than 3 rows left).
    field('mm-icon-grid').addEventListener('scroll', () => {
        const grid = field('mm-icon-grid');
        if (grid.scrollTop + grid.clientHeight >= grid.scrollHeight - 120) {
            renderIconGrid(true);
        }
    });

    // ---------------------------------------------------------------- dialog

    const dialogElement = document.getElementById('mm-dialog');
    const dialog = window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(dialogElement) : null;
    // The place the dialog was scrolled to, per tab (DIALOG_TABS, see below), shown again when it opens
    const dialogScroll = rememberDialogScroll(dialogElement, () => (DIALOG_TABS.find(([tab]) => field(tab).classList.contains('active')) || [''])[0]);
    let onApply = null;
    // What the dialog edits: {isLink, isEntry} (a section has neither)
    let dialogMode = {isLink: false, isEntry: false};
    // The section or entry of the main menu the dialog is about, for "Who sees it?" (null: something
    // else, or a new one not in the layout yet)
    let dialogWhyNotNode = null;
    // The link in the dialog was an embedded website when the dialog opened: while the Pro functions
    // are switched off it stays one, unchanged (see lockProDialog())
    let dialogProEmbed = false;

    field('mm-f-add-translation').addEventListener('click', () => {
        addTranslationRow('', '');
        // The cursor in the name of the new row
        const rows = field('mm-f-translations').querySelectorAll('.mm-t-label');
        rows[rows.length - 1].focus();
    });
    // Bootstrap ignores hide() while the dialog is still fading in: a fast click on "Apply"
    // closes it right after the animation instead.
    let dialogOpening = false;
    dialogElement.addEventListener('show.bs.modal', () => {
        dialogOpening = true;
    });
    dialogElement.addEventListener('shown.bs.modal', () => {
        dialogOpening = false;
        // Cursor in the name field (on the tab "General"). Only now: when the dialog is shown,
        // Bootstrap moves the focus to the dialog itself, which would take it away from a field
        // focused earlier.
        // (without scrolling to it: the dialog keeps the place it was scrolled to, see dialogScroll)
        if (field('mm-f-main').classList.contains('active')) {
            field('mm-f-label').focus({preventScroll: true});
        }
    });

    function hideDialog() {
        if (dialogOpening) {
            dialogElement.addEventListener('shown.bs.modal', () => dialog.hide(), {once: true});
        } else {
            dialog.hide();
        }
    }

    /**
     * Lets the browser remember what was typed into the free-text fields of the edit dialog (name,
     * address, tooltip, mark, …: the fields with a "name" in the form #mm-f-form) and suggest it the
     * next time, as in any form of a website. Browsers only do this when a form is submitted: the form
     * is submitted here, and the listener below cancels the submission, so the page stays (nothing is
     * sent – the change goes into the menu as before). Firefox records each submission; Chrome only
     * the first one of a form element per page, so the fields are first moved into a new, identical
     * form element (the same fields: what the user typed stays theirs, which Chrome requires).
     */
    function rememberDialogInput() {
        const form = field('mm-f-form');
        if (!form || typeof form.requestSubmit !== 'function') {
            return;
        }
        // The field with the cursor loses it first: its "blur" / "change" handlers look up other fields
        // of the dialog by id, which must not happen while the fields are being moved. The new form
        // is put into the page first (next to the old one), so the fields never leave the page.
        if (form.contains(document.activeElement)) {
            document.activeElement.blur();
        }
        const fresh = document.createElement('form');
        Array.from(form.attributes).forEach((attribute) => {
            if (attribute.name !== 'id') {
                fresh.setAttribute(attribute.name, attribute.value);
            }
        });
        form.before(fresh);
        fresh.append(...Array.from(form.childNodes));
        form.remove();
        fresh.id = 'mm-f-form';
        try {
            fresh.requestSubmit();
        } catch (error) {
            // Not remembered then; the dialog works as before
        }
    }

    // The form of the edit dialog is never really sent: neither by rememberDialogInput() nor by the
    // browser on Enter in one of its fields (on the document, in the capture phase: the form element
    // is replaced each time, see above)
    document.addEventListener('submit', (event) => {
        if (event.target instanceof HTMLFormElement && event.target.id === 'mm-f-form') {
            event.preventDefault();
        }
    }, true);

    /** Applies the dialog to the layout; false if the input is not valid (the dialog stays open). */
    function applyDialog() {
        if (!dialog || !onApply || onApply() === false) {
            return false;
        }
        rememberDialogInput();
        // Applied once only: a second click (or Enter) while the dialog fades out must not apply the
        // change again (a moved entry would be moved twice). The next dialog sets its own onApply.
        onApply = null;
        hideDialog();
        markDirty();
        render();
        return true;
    }

    field('mm-f-apply').addEventListener('click', applyDialog);

    // Enter in a text field of the dialog: "Apply and save" or only "Apply" (settings of the
    // editor). Not in the filter / search fields (name filter of the icons, filters of the groups
    // and entities: there Enter only filters), and not while an input method composes text.
    dialogElement.addEventListener('keydown', (event) => {
        const target = event.target;
        if (event.key !== 'Enter' || event.isComposing || event.shiftKey || event.ctrlKey || event.altKey || event.metaKey
            || !(target instanceof HTMLInputElement) || !['text', 'search', 'url', ''].includes(target.type)) {
            return;
        }
        // Never send the page's form with Enter (the browser would submit it from any text field)
        event.preventDefault();
        // Filter fields: all are type="search" (mm-icon-search, data-mm-filter); they filter as typed
        if (target.type === 'search' || target.id === 'mm-icon-search' || target.hasAttribute('data-mm-filter')) {
            return;
        }
        field((data.settings || {}).enter === 'apply_save' ? 'mm-f-apply-save' : 'mm-f-apply').click();
    });
    // Ctrl+S (Cmd+S on a Mac) saves the menu like "Save", instead of the browser saving the page.
    // Not while a dialog is open: there "Apply and save" (Enter) does it.
    document.addEventListener('keydown', (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.altKey || event.key.toLowerCase() !== 's') {
            return;
        }
        const save = field('mm-save');
        event.preventDefault();
        if (save && !save.disabled && !document.querySelector('.modal.show')) {
            document.getElementById('mm-form').requestSubmit(save);
        }
    });

    // "Apply and save": also submits the form with the save button, like a click on "Save".
    field('mm-f-apply-save').addEventListener('click', () => {
        if (applyDialog()) {
            const form = document.getElementById('mm-form');
            form.requestSubmit(form.querySelector('button[name="operation"][value="save"]'));
        }
    });

    function addTranslationRow(language, label) {
        // Narrow language choice, so the name gets the room (see editor.css)
        const select = el('select', {class: 'form-select mm-t-lang', 'aria-label': t.language});
        for (const [code, name] of Object.entries(data.languages)) {
            select.append(el('option', {value: code, text: name, selected: code === language}));
        }
        if (language === '') {
            select.value = data.language in data.languages ? data.language : select.value;
        }
        const row = el('div', {class: 'input-group mb-2 mm-t-row'}, [
            select,
            // (name: the browser suggests names typed before, see rememberDialogInput())
            el('input', {type: 'text', class: 'form-control mm-t-label', name: 'menumanager_label_translation', autocomplete: 'on', maxlength: '100', value: label, 'aria-label': t.label}),
            el('button', {type: 'button', class: 'btn btn-outline-secondary', title: t.delete, 'aria-label': t.delete, on: {click: () => row.remove()}}, [
                el('i', {class: 'ti ti-x', 'aria-hidden': 'true'}),
            ]),
        ]);
        field('mm-f-translations').append(row);
    }

    function readTranslations() {
        const labels = {};
        field('mm-f-translations').querySelectorAll('.mm-t-row').forEach((row) => {
            const label = row.querySelector('.mm-t-label').value.trim();
            if (label !== '') {
                labels[row.querySelector('.mm-t-lang').value] = label;
            }
        });
        return labels;
    }

    /**
     * A message right below the field it is about (with an input group: below the group, whose
     * buttons belong to the field), until the field is changed; $chapter: link to the help ('' = none).
     * Removes the one shown before in $root.
     */
    function fieldError(root, target, message, chapter) {
        root.querySelectorAll('.mm-field-error').forEach((shown) => shown.remove());
        const box = el('div', {class: 'invalid-feedback d-block mm-field-error', role: 'alert', text: message});
        if (chapter) {
            box.append(' ', helpLink(chapter));
        }
        (target.closest('.input-group') || target).after(box);
        ['input', 'change'].forEach((type) => target.addEventListener(type, () => box.remove(), {once: true}));
        box.scrollIntoView({block: 'nearest'});
    }

    /**
     * Shows a message ('' = none) right below the field it is about; without a field at the top of the
     * dialog. $fields: the fields it is about – the tab holding them is shown, they are marked red
     * (Bootstrap's "is-invalid", until they are changed) and the first one gets the cursor.
     */
    function showError(message, fields = []) {
        const box = field('mm-f-error');
        smoothToggle(box, true);
        dialogElement.querySelectorAll('.mm-field-error').forEach((shown) => shown.remove());
        dialogElement.querySelectorAll('.is-invalid').forEach((marked) => marked.classList.remove('is-invalid'));
        // The field the user sees: for a date with GLPI's date picker the one it shows
        const visible = fields.filter(Boolean).map((input) => (input._flatpickr && input._flatpickr.altInput) || input);
        if (visible.length > 0) {
            // The tab holding the first field
            const holder = DIALOG_TABS.find(([, pane]) => visible[0].closest('#' + pane));
            showDialogTab(holder ? holder[0] : 'mm-f-tab-main');
            visible.forEach((input) => {
                input.classList.add('is-invalid');
                input.addEventListener('input', () => input.classList.remove('is-invalid'), {once: true});
                input.addEventListener('change', () => input.classList.remove('is-invalid'), {once: true});
            });
            visible[0].focus();
            if (message !== '') {
                fieldError(dialogElement, visible[0], message, helpFor(message));
                return;
            }
        }
        // No field: at the top of the dialog, scrolled there, also when the user was further down
        box.textContent = message;
        // Explained in the help: a link to its chapter after the message
        if (helpFor(message)) {
            box.append(' ', helpLink(helpFor(message)));
        }
        smoothToggle(box, message === '');
        if (message !== '') {
            const body = box.closest('.modal-body');
            if (body) {
                body.scrollTop = 0;
            }
            box.scrollIntoView({block: 'nearest'});
        }
    }

    function selectedTarget() {
        const checked = dialogElement.querySelector('input[name="mm-f-target"]:checked');
        return checked ? checked.value : 'self';
    }

    function isExternal(url) {
        // ^https?:\/\/ = "http://" or "https://" at the start
        return /^https?:\/\//i.test(url);
    }

    /** Fills the choice of a kind of target, grouped (optgroup) where the choices have a group. */
    function fillChoices(kind) {
        const select = field('mm-f-search');
        select.replaceChildren(el('option', {value: '', text: kind === 'search' ? t.choose_search : t.choose_target}));
        let group = null;
        for (const choice of choicesOf(kind)) {
            if (choice.group === '') {
                group = null;
                select.append(el('option', {value: choice.url, text: choice.name}));
                continue;
            }
            if (!group || group.label !== choice.group) {
                group = el('optgroup', {label: choice.group});
                select.append(group);
            }
            group.append(el('option', {value: choice.url, text: choice.name}));
        }
        select.dataset.kind = kind;
    }

    /** Fills the categories of a new ticket: those allowed for the chosen type (all without a type). */
    function fillTicketCategories(type, selected) {
        const select = field('mm-f-ticket-category');
        select.replaceChildren(el('option', {value: '0', text: t.ticket_no_category}));
        for (const category of ticketTargets.categories) {
            if ((type === 1 && !category.incident) || (type === 2 && !category.request)) {
                continue;
            }
            select.append(el('option', {value: String(category.id), text: category.name, selected: category.id === selected}));
        }
        // A category not allowed for the type (or not in the list) is not kept
        if (Number(select.value) !== selected) {
            select.value = '0';
        }
    }

    /** Shows the choice for the kind: the list of targets, or type and category of a new ticket. */
    function showKind(kind) {
        // (a ticket has its own fields in the place of the choice of an object)
        smoothSwap(field(kind === 'ticket' ? 'mm-f-choice-part' : 'mm-f-ticket-part'), field(kind === 'ticket' ? 'mm-f-ticket-part' : 'mm-f-choice-part'));
        if (kind !== 'ticket' && field('mm-f-search').dataset.kind !== kind) {
            fillChoices(kind);
        }
    }

    /** Shows the target of GLPI the address leads to in the choice (or nothing chosen). */
    function syncTargetChoice(url) {
        const kinds = availableKinds();
        if (kinds.length === 0) {
            return;
        }
        const target = parseTarget(url);
        const kindSelect = field('mm-f-kind');
        if (target && kinds.includes(target.kind)) {
            kindSelect.value = target.kind;
        } else if (!kinds.includes(kindSelect.value)) {
            kindSelect.value = kinds[0];
        }
        showKind(kindSelect.value);
        if (kindSelect.value === 'ticket') {
            const type = target && target.kind === 'ticket' ? target.type : 0;
            field('mm-f-ticket-type').value = String(type);
            fillTicketCategories(type, target && target.kind === 'ticket' ? target.category : 0);
        } else {
            const select = field('mm-f-search');
            select.value = url;
            if (select.value !== url) {
                select.value = '';
            }
        }
    }

    /**
     * Shows what applies to the current input: only other websites can be embedded; the page
     * options apply to pages of GLPI (entries of GLPI, own links to GLPI pages, embedded websites).
     */
    /** Whether an own link shows a text in a dialog instead of opening an address. */
    function isTextLink() {
        return !!dialogMode.isLink && field('mm-f-content-text').checked;
    }

    /**
     * The parts about the address (address, "Choose in GLPI", how it opens): own links with an
     * address and entries of GLPI; for an own link with a text its text field instead.
     */
    function showLinkParts() {
        const text = isTextLink();
        const address = (dialogMode.isLink || dialogMode.isNative) && !text;
        dialogElement.querySelectorAll('.mm-f-link').forEach((part) => smoothToggle(part, !address));
        dialogElement.querySelectorAll('.mm-f-custom-only').forEach((part) => smoothToggle(part, dialogMode.isNative));
        dialogElement.querySelectorAll('.mm-f-native-only').forEach((part) => smoothToggle(part, !dialogMode.isNative));
        // "Choose in GLPI": for entries of GLPI always, for own links only with "A target in GLPI"
        // ("The link opens"; that choice only exists while there are targets to choose)
        const kinds = availableKinds().length > 0;
        smoothToggle(field('mm-f-content-glpi').closest('.form-check'), !kinds || !dialogMode.isLink);
        smoothToggle(field('mm-f-search-part'), !kinds || !address || (dialogMode.isLink && !field('mm-f-content-glpi').checked));
        smoothToggle(field('mm-f-text-part'), !text);
        smoothToggle(field('mm-f-notitle-part'), !text);
    }

    /**
     * The editor of the formatted text of an own link (#mm-f-text, contenteditable, see
     * config.html.twig): the buttons format the selection (document.execCommand – still the only
     * way that keeps the browser's undo), pasted HTML is reduced to the elements HtmlText allows,
     * a link can lead to an address or to the text of another own link (an own help).
     */
    const richText = (() => {
        const area = field('mm-f-text');
        // The HTML of the text, for professionals (button "HTML"): shown instead of the editor
        const source = field('mm-f-text-source');
        const sourceButton = dialogElement.querySelector('[data-mm-rte="source"]');
        // Allowed elements, as in HtmlText::ELEMENTS (headings h1/h2 become h3, h6 h5)
        const ALLOWED = ['P', 'BR', 'B', 'STRONG', 'I', 'EM', 'U', 'S', 'H3', 'H4', 'H5', 'UL', 'OL', 'LI', 'BLOCKQUOTE', 'CODE', 'PRE', 'HR', 'A', 'IMG'];
        const DROPPED = ['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'FORM', 'INPUT', 'BUTTON', 'SELECT', 'TEXTAREA', 'SVG', 'TEMPLATE', 'NOSCRIPT', 'HEAD', 'TITLE', 'META', 'LINK'];
        // Image files that can be uploaded into a text (Appearance::storeTextImage())
        const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
        // Address of an image of the plugin's store, as HtmlText::IMAGE_SRC: optionally "http(s)://host",
        // optionally GLPI's path (segments "/name"), then "/plugins/menumanager/image/" and the file
        // name (group 1, as Appearance::FILE_NAME_REGEX: the look-ahead "(?=…)" limits the name to
        // 100 characters; then an old name of 40 hexadecimal digits or a new one "<kind>-<words>" –
        // kind "logo", "background" or "text", words of a–z and 0–9 joined by single "-" –, and
        // ".png" or ".jpg"; no "/" or other dots), optionally the version the plugin adds to the
        // address of an upload ("?v=" and hexadecimal digits, Appearance::imageUrl(); dropped), nothing after it
        const IMAGE_SRC = /^(?:https?:\/\/[^/?#\s]+)?(?:\/[\w.~-]+)*\/plugins\/menumanager\/image\/((?=[a-z0-9.-]{1,100}(?![a-z0-9.-]))(?:[0-9a-f]{40}|(?:logo|background|text)-[a-z0-9]+(?:-[a-z0-9]+)*)\.(?:png|jpg))(?:\?v=[0-9a-f]{1,40})?$/;
        const imageInput = field('mm-f-rte-image-file');
        let savedRange = null;

        /**
         * The address an image of the store is shown with in the editor (with GLPI's path); null for
         * any other address (other websites, data: URLs, …), whose images are left out. The server
         * keeps it without GLPI's path (HtmlText).
         */
        function imageSrc(src) {
            const match = IMAGE_SRC.exec((src || '').trim());
            return match ? (data.root_doc || '') + '/plugins/menumanager/image/' + match[1] : null;
        }

        /**
         * The address of a link if the server would keep it (the rules of Layout::sanitizeUrl()), else
         * null: so a pasted "javascript:" link never stands in the editor, not even until it is saved.
         */
        function safeHref(href) {
            let url = (href || '').trim();
            // A phone number: its spaces removed first (as the server does)
            if (/^tel:/i.test(url)) {
                url = 'tel:' + url.slice(4).replace(/\s+/g, '');
            }
            // Whitespace, control characters, quotes, angle brackets, backtick or backslash anywhere
            if (url === '' || /[\s\x00-\x1F\x7F"'<>`\\]/.test(url)) {
                return null;
            }
            // A page of GLPI: one "/" at the start (not "//"), no "." or ".." part in the path (also as "%2e")
            if (/^\/(?!\/)/.test(url)) {
                return /(^|\/)(\.|%2e){1,2}(\/|$)/i.test(url.replace(/[?#].*$/s, '')) ? null : url;
            }
            // Another website ("http://" or "https://" and a host), e-mail or phone
            return /^https?:\/\/[^\/?#]+/i.test(url) || /^mailto:(?=.)[^\/?#]*(\?[^#]*)?$/i.test(url) || /^tel:\+?[0-9][0-9().\/-]*$/.test(url) ? url : null;
        }

        /** A copy of $html with the allowed elements only (no attributes but the address of links and images). */
        function clean(html) {
            const source = new DOMParser().parseFromString(html, 'text/html').body;
            const target = document.createElement('div');
            const copy = (from, to) => Array.from(from.childNodes).forEach((node) => {
                if (node.nodeType === Node.TEXT_NODE) {
                    to.append(document.createTextNode(node.textContent));
                    return;
                }
                if (node.nodeType !== Node.ELEMENT_NODE || DROPPED.includes(node.nodeName)) {
                    return;
                }
                const name = {H1: 'H3', H2: 'H3', H6: 'H5'}[node.nodeName] || node.nodeName;
                if (!ALLOWED.includes(name)) {
                    // Not allowed (span, div, font, …): its content in its place
                    copy(node, to);
                    if (node.nodeName === 'DIV') {
                        to.append(document.createElement('br'));
                    }
                    return;
                }
                const element = document.createElement(name);
                if (name === 'A' && safeHref(node.getAttribute('href'))) {
                    element.setAttribute('href', safeHref(node.getAttribute('href')));
                }
                if (name === 'IMG') {
                    // Images of the plugin's store only, with their alternative text and width
                    const src = imageSrc(node.getAttribute('src'));
                    if (!src) {
                        return;
                    }
                    element.setAttribute('src', src);
                    element.setAttribute('alt', node.getAttribute('alt') || '');
                    // 1 to 4 digits without a leading zero (the server also limits it to 1200)
                    if (/^[1-9][0-9]{0,3}$/.test(node.getAttribute('width') || '')) {
                        element.setAttribute('width', node.getAttribute('width'));
                    }
                }
                copy(node, element);
                to.append(element);
            });
            copy(source, target);
            return target.innerHTML;
        }

        /** Plain text as HTML: escaped, line breaks as <br>. */
        function fromPlain(text) {
            const box = document.createElement('div');
            box.textContent = text;
            return box.innerHTML.replace(/\n/g, '<br>');
        }

        function keepSelection() {
            const selection = window.getSelection();
            savedRange = selection && selection.rangeCount > 0 && area.contains(selection.getRangeAt(0).commonAncestorContainer) ? selection.getRangeAt(0).cloneRange() : null;
        }

        function restoreSelection() {
            area.focus();
            if (savedRange) {
                const selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(savedRange);
            }
        }

        /** The own links with a text in the menu being edited (targets of links in the text). */
        function textLinks() {
            const found = [];
            const lists = sectors.map((sector) => sector.entries).concat(userMenu ? [userMenu.entries] : [], footer ? [footer.entries] : [], header ? [header.entries] : []);
            lists.forEach((entries) => entries.forEach((entry) => {
                if (entry.custom && entry.text) {
                    found.push({value: '/plugins/menumanager/text/' + entry.id, label: nameOf(entry)});
                }
            }));
            return found;
        }

        /** "Link": the line below the toolbar (an address, or one of the texts of the menu). */
        function insertLink() {
            keepSelection();
            const texts = textLinks();
            field('mm-f-rte-texts').replaceChildren(el('option', {value: '', text: '—'}), ...texts.map((text) => el('option', {value: text.value, text: text.label})));
            smoothToggle(field('mm-f-rte-texts-part'), texts.length === 0);
            // The address of a link the selection is in, to change it
            const current = savedRange ? (savedRange.commonAncestorContainer.nodeType === Node.ELEMENT_NODE ? savedRange.commonAncestorContainer : savedRange.commonAncestorContainer.parentElement).closest('a') : null;
            field('mm-f-rte-url').value = current ? current.getAttribute('href') || '' : '';
            smoothToggle(field('mm-f-rte-linkbar'), false);
            field('mm-f-rte-url').focus();
        }

        function closeLinkbar() {
            smoothToggle(field('mm-f-rte-linkbar'), true);
        }

        /** The first image file of a list of files (file field, clipboard, drop), or null. */
        function imageFileOf(files) {
            return Array.from(files || []).find((file) => IMAGE_TYPES.includes(file.type)) || null;
        }

        /** Puts an element in at the kept cursor position (else at the end) and the cursor after it. */
        function insertNodeAtSelection(node) {
            restoreSelection();
            const selection = window.getSelection();
            let range = selection && selection.rangeCount > 0 && area.contains(selection.getRangeAt(0).commonAncestorContainer) ? selection.getRangeAt(0) : null;
            if (!range) {
                range = document.createRange();
                range.selectNodeContents(area);
                range.collapse(false);
            }
            range.deleteContents();
            range.insertNode(node);
            range.setStartAfter(node);
            range.collapse(true);
            if (selection) {
                selection.removeAllRanges();
                selection.addRange(range);
            }
            area.dispatchEvent(new Event('input', {bubbles: true}));
        }

        /**
         * "Insert image" (button, pasting, dropping): uploads $file into the plugin's image store
         * (kind "text": checked and scaled down to 1200 px by the server, see
         * Appearance::storeTextImage()), asks for its alternative text (own dialog, dialogs.js) and
         * puts it in where the cursor was (keepSelection() before). A refusal is shown as a message;
         * cancelling the question leaves the image out (the stored file is removed later, see
         * Appearance::collectGarbage()). Returns the promise (for the tests).
         */
        function insertImageFile(file) {
            if (!file || !IMAGE_TYPES.includes(file.type)) {
                notify(t.rte_image_type, 'error');
                return Promise.resolve();
            }
            const button = dialogElement.querySelector('[data-mm-rte="image"]');
            button.disabled = true;
            const body = new FormData();
            body.set('kind', 'text');
            body.set('file', file);
            return window.fetch(data.upload_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: body})
                .then((response) => response.json().catch(() => ({})).then((answer) => {
                    if (!response.ok || !answer.file) {
                        throw new Error(answer.error || t.rte_image_failed);
                    }
                    return answer;
                }))
                .then((answer) => window.MenuManagerDialogs.prompt({title: t.rte_image, message: t.rte_image_alt, value: '', ok: t.confirm_ok, cancel: t.cancel})
                    .then((alt) => {
                        if (alt === null) {
                            return;
                        }
                        // (only an address of the plugin's image store: anything else is not inserted)
                        const src = imageSrc(answer.url);
                        if (!src) {
                            return;
                        }
                        const image = document.createElement('img');
                        image.setAttribute('src', src);
                        image.setAttribute('alt', alt.trim());
                        insertNodeAtSelection(image);
                    }))
                .catch((error) => notify(error.message || t.rte_image_failed, 'error'))
                .finally(() => {
                    button.disabled = inSource();
                });
        }

        imageInput.addEventListener('change', () => {
            const file = imageInput.files ? imageInput.files[0] : null;
            // Emptied, so choosing the same file again fires "change" again
            imageInput.value = '';
            if (file) {
                insertImageFile(file);
            }
        });
        // Dropped files: an image is uploaded and put in where it was dropped; other files are not
        // opened by the browser (it would leave the editor)
        area.addEventListener('dragover', (event) => {
            if (event.dataTransfer && Array.from(event.dataTransfer.types || []).includes('Files')) {
                event.preventDefault();
            }
        });
        area.addEventListener('drop', (event) => {
            const files = event.dataTransfer ? event.dataTransfer.files : null;
            if (!files || files.length === 0) {
                return;
            }
            event.preventDefault();
            // The cursor where the image was dropped (Chromium: caretRangeFromPoint, Firefox:
            // caretPositionFromPoint)
            let range = null;
            if (document.caretRangeFromPoint) {
                range = document.caretRangeFromPoint(event.clientX, event.clientY);
            } else if (document.caretPositionFromPoint) {
                const position = document.caretPositionFromPoint(event.clientX, event.clientY);
                if (position) {
                    range = document.createRange();
                    range.setStart(position.offsetNode, position.offset);
                    range.collapse(true);
                }
            }
            savedRange = range && area.contains(range.commonAncestorContainer) ? range : null;
            insertImageFile(imageFileOf(files));
        });

        // A click on an image selects it as a whole (browsers set no selection there), so "Link"
        // can make the image a link, as the hint below the address says
        area.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLImageElement) || !area.contains(event.target)) {
                return;
            }
            const range = document.createRange();
            range.selectNode(event.target);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        });

        function inSource() {
            return !isHidden(source);
        }

        /**
         * The cleaned HTML for the source view, one block per line: a line break after the end of
         * a block (</p>, </li>, …), after <br> and <hr> and after the start of a list or quote.
         */
        function readable(html) {
            return html
                // the end tag of a block element, a line break or a line
                .replace(/(<\/(?:p|h3|h4|h5|li|ul|ol|blockquote|pre)>|<br>|<hr>)/g, '$1\n')
                // the start tag of a list or quote (its items follow on their own lines)
                .replace(/(<(?:ul|ol|blockquote)>)/g, '$1\n')
                .trim();
        }

        /** Switches between the editor and the HTML code; going back, the code is cleaned. */
        function toggleSource(on) {
            if (on === inSource()) {
                return;
            }
            closeLinkbar();
            if (on) {
                source.value = readable(clean(area.innerHTML));
            } else {
                // Line breaks of the source stay as they are: in the dialog (as in a page) only <br>
                // and blocks break a line, but text in <pre> keeps them
                area.innerHTML = clean(source.value);
            }
            smoothSwap(on ? area : source, on ? source : area);
            source.classList.remove('is-invalid');
            area.classList.remove('is-invalid');
            sourceButton.setAttribute('aria-pressed', on ? 'true' : 'false');
            sourceButton.classList.toggle('active', on);
            // The format buttons work on the editor only
            dialogElement.querySelectorAll('[data-mm-rte]').forEach((button) => {
                if (button !== sourceButton) {
                    button.disabled = on;
                }
            });
            (on ? source : area).focus();
        }

        field('mm-f-rte-link-ok').addEventListener('click', () => {
            const url = (field('mm-f-rte-texts').value || field('mm-f-rte-url').value).trim();
            closeLinkbar();
            restoreSelection();
            if (url !== '') {
                document.execCommand('createLink', false, url);
            }
        });
        field('mm-f-rte-link-cancel').addEventListener('click', () => {
            closeLinkbar();
            restoreSelection();
        });
        // Enter in the address sets the link (the dialog is not applied)
        field('mm-f-rte-url').addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                event.stopPropagation();
                field('mm-f-rte-link-ok').click();
            }
        });

        dialogElement.querySelectorAll('[data-mm-rte]').forEach((button) => {
            // The selection stays in the text while a button is pressed
            button.addEventListener('mousedown', (event) => event.preventDefault());
            button.addEventListener('click', () => {
                const command = button.dataset.mmRte;
                if (command === 'source') {
                    toggleSource(!inSource());
                    return;
                }
                area.focus();
                if (command === 'link') {
                    insertLink();
                } else if (command === 'image') {
                    // The cursor position is kept while the file is chosen and uploaded
                    keepSelection();
                    imageInput.click();
                } else if (['h4', 'p', 'blockquote'].includes(command)) {
                    document.execCommand('formatBlock', false, command);
                } else {
                    document.execCommand(command, false, null);
                }
                area.classList.remove('is-invalid');
            });
        });
        // Pasted text keeps its formatting, reduced to what is allowed; put in at the cursor directly
        // (the browser's "insertHTML" would add style attributes of its own)
        area.addEventListener('paste', (event) => {
            const html = event.clipboardData ? event.clipboardData.getData('text/html') : '';
            const text = event.clipboardData ? event.clipboardData.getData('text/plain') : '';
            event.preventDefault();
            // An image (e.g. a screenshot, or "Copy image" in a browser, which also gives HTML with the
            // image's address on its website): uploaded into the plugin's image store, unless the
            // clipboard holds text as well
            const imageFile = event.clipboardData ? imageFileOf(event.clipboardData.files) : null;
            if (imageFile) {
                const probe = document.createElement('div');
                probe.innerHTML = html ? clean(html) : '';
                if (probe.textContent.trim() === '' && !probe.querySelector('img')) {
                    keepSelection();
                    insertImageFile(imageFile);
                    return;
                }
            }
            const selection = window.getSelection();
            if (!selection || selection.rangeCount === 0 || !area.contains(selection.getRangeAt(0).commonAncestorContainer)) {
                return;
            }
            const range = selection.getRangeAt(0);
            range.deleteContents();
            const fragment = range.createContextualFragment(html ? clean(html) : fromPlain(text));
            const lastNode = fragment.lastChild;
            range.insertNode(fragment);
            // The cursor after what was pasted
            if (lastNode) {
                range.setStartAfter(lastNode);
                range.collapse(true);
                selection.removeAllRanges();
                selection.addRange(range);
            }
            area.dispatchEvent(new Event('input', {bubbles: true}));
        });
        area.addEventListener('input', () => area.classList.remove('is-invalid'));
        source.addEventListener('input', () => source.classList.remove('is-invalid'));

        return {
            /** Fills the editor: formatted text (HTML cleaned by the server) or plain text. */
            set(text, isHtml) {
                toggleSource(false);
                area.innerHTML = isHtml ? clean(text) : fromPlain(text);
                closeLinkbar();
            },
            /** The cleaned HTML (also of the source view, which is taken over first). */
            html() {
                if (inSource()) {
                    toggleSource(false);
                }
                return clean(area.innerHTML).trim();
            },
            isEmpty() {
                if (inSource()) {
                    const probe = document.createElement('div');
                    probe.innerHTML = clean(source.value);
                    return probe.textContent.trim() === '' && !probe.querySelector('hr, img');
                }
                // (a line or an image is content too, as in HtmlText::sanitize())
                return area.textContent.trim() === '' && !area.querySelector('hr, img');
            },
            /** The field shown (editor or HTML code), to be marked as missing. */
            field() {
                return inSource() ? source : area;
            },
        };
    })();

    // "Without title": set by the user from now on (not following "icon only" any more)
    field('mm-f-notitle').addEventListener('change', () => {
        field('mm-f-notitle').dataset.mmChosen = '1';
    });

    ['mm-f-content-url', 'mm-f-content-glpi', 'mm-f-content-text'].forEach((id) => field(id).addEventListener('change', () => {
        // A target in GLPI: the choice shows the one the address already leads to, if any
        if (field('mm-f-content-glpi').checked) {
            syncTargetChoice(field('mm-f-url').value.trim());
        }
        showLinkParts();
        updateDialogParts();
        if (isTextLink()) {
            field('mm-f-text').focus();
        }
    }));

    /** How "Help" of the user menu opens as chosen in the dialog (UserMenu::HELP_TARGETS). */
    function selectedHelpTarget() {
        const checked = dialogElement.querySelector('input[name="mm-f-help-target"]:checked');
        return checked ? checked.value : 'self';
    }

    function updateDialogParts() {
        const url = field('mm-f-url').value.trim();
        const external = dialogMode.isLink && isExternal(url);
        // How it may open (see targetChoices(), the same rules as "Set properties…")
        const choices = targetChoices(dialogMode, url, isTextLink());
        if (dialogMode.isLink || dialogMode.isNative) {
            // Embedding: own links to other websites only
            const embed = field('mm-f-target-embed');
            embed.disabled = !choices.includes('embed');
            if (embed.disabled && embed.checked) {
                field('mm-f-target-self').checked = true;
            }
        }
        // Line above an embedded website: only for "embedded"
        smoothToggle(field('mm-f-bar-part'), !dialogMode.isLink || isTextLink() || selectedTarget() !== 'embed');
        // E-mail and phone links open another program: same tab only, no page options
        const app = dialogMode.isLink && !choices.includes('blank') && !isTextLink();
        field('mm-f-target-blank').disabled = app;
        if (app) {
            field('mm-f-target-self').checked = true;
        }
        // "Help" of the user menu embedded: the line above the website and the page options of the
        // embedding page, as for embedded own links
        const helpEmbed = dialogHelpEntry && selectedHelpTarget() === 'embed';
        smoothToggle(field('mm-f-help-bar-part'), !helpEmbed);
        const pageOptions = helpEmbed || pageOptionsApply(dialogMode, url, selectedTarget(), isTextLink());
        // Placeholders for the data of the user: links to other websites and e-mail links only
        smoothToggle(field('mm-f-placeholder-hint'), isTextLink() || (!external && !(dialogMode.isLink && /^mailto:/i.test(url))));
        // The target of GLPI matching the address (or none)
        syncTargetChoice(url);
        // Number of results: links to a saved search only
        smoothToggle(field('mm-f-count-part'), !(dialogMode.isLink || dialogMode.isNative) || isTextLink() || !isSavedSearchUrl(url));
        updateQrPart(url);
        dialogElement.querySelectorAll('.mm-f-pageopts').forEach((part) => smoothToggle(part, !pageOptions));
        lockProDialog();
        updateMoreOptions(false);
        return pageOptions;
    }

    // ---- What applies to an entry: the rules of the edit dialog, also used by "Set properties…" of
    // the multiple selection (bulkProperties()), so both allow exactly the same ----

    /**
     * Which options of the dialog apply to a node (section or entry): $entrySector is the section,
     * user menu or bar the entry is in (null for a section), $isLink: an own link (not a separator).
     * isEntry: an entry (not one of GLPI in the user menu), isNative: an entry of GLPI that may open
     * another page (not the editor's own entry, not in the user menu or a bar), ownMenu: in the user
     * menu, the header or the footer, hasExtras: tooltip, shortcut, mark, start page (entries in a
     * section, not separators), profiles / groups / entities / period: the limits of own nodes (the
     * profiles in the layout for all profiles, groups and entities where the editor has them, the
     * period not in the favorites).
     */
    function nodeRules(node, entrySector, isLink) {
        const ownMenu = !!entrySector && (!!entrySector.usermenu || isBar(entrySector));
        const userMenuGlpi = ownMenu && !node.custom;
        const rules = {
            isLink: !!isLink,
            isEntry: !!entrySector && !userMenuGlpi,
            isSeparator: isSeparator(node),
            isNative: !node.custom && !!entrySector && node.id !== data.editor_entry && !ownMenu,
            ownMenu: ownMenu,
            userMenuGlpi: userMenuGlpi,
            // Own text colour: every section and entry, also of the user menu (a line has no text,
            // but keeps the colour should it get a name)
            hasColor: true,
        };
        rules.hasExtras = rules.isEntry && !ownMenu && !rules.isSeparator;
        rules.profiles = !!node.custom && Object.keys(profiles).length > 0;
        rules.groups = !!node.custom && Object.keys(groups).length > 0;
        rules.entities = !!node.custom && Object.keys(entities).length > 0;
        rules.period = !!node.custom && !data.favorites;
        return rules;
    }

    /**
     * How an entry may open ("self", "blank", "embed"; [] = not at all chosen there): own links with
     * an address and entries of GLPI; e-mail and phone links only in the same tab (they open another
     * program), embedded only own links to other websites. $text: an own link with a text instead.
     */
    function targetChoices(rules, url, text) {
        if (text || !(rules.isLink || rules.isNative)) {
            return [];
        }
        if (rules.isLink && isAppUrl(url)) {
            return ['self'];
        }
        return rules.isLink && isExternal(url) ? ['self', 'blank', 'embed'] : ['self', 'blank'];
    }

    /**
     * Whether the page options (collapse, hide the navigation, hide the menus) apply: entries that
     * open a page of GLPI – entries of GLPI, own links to pages of GLPI, embedded websites; not texts,
     * e-mail and phone links or documents (a download).
     */
    function pageOptionsApply(rules, url, target, text) {
        if (!rules.isEntry || rules.isSeparator || text) {
            return false;
        }
        if (rules.isLink && (isAppUrl(url) || (isExternal(url) && target !== 'embed'))) {
            return false;
        }
        const goal = parseTarget(url);
        return !(goal && goal.kind === 'document');
    }

    /**
     * Checks a period of an own entry ("YYYY-MM-DD" or ''): {from, until} as stored – only an end
     * still to come: visible from today (an end already past leaves the beginning empty, the entry is
     * simply expired) – or {error} if it begins after its end.
     */
    function checkPeriod(from, until) {
        if (until && !from && until >= today) {
            from = today;
        }
        if (from && until && from > until) {
            return {error: t.period_invalid};
        }
        return {from: from, until: until};
    }

    /** Whether "Show QR code" applies to an own link with the address $url: other websites, e-mail and phone links. */
    function qrApplies(url) {
        return !!dialogMode.isLink && !dialogMode.isSeparator && !isTextLink() && (isExternal(url) || isAppUrl(url));
    }

    // Timer of the delayed preview of the QR code (see updateQrPart())
    let qrPreviewTimer = 0;

    /**
     * "Show QR code": shown for own links to other websites, e-mail and phone links only (not for
     * pages of GLPI "/…", texts, an empty address or separators). While it is switched on, a small
     * preview of the code (QrController) follows the address – loaded 400 ms after the last change,
     * so typing does not ask the server for every letter.
     */
    function updateQrPart(url) {
        const applies = qrApplies(url);
        smoothToggle(field('mm-f-qr-part'), !applies);
        const preview = field('mm-f-qr-preview');
        window.clearTimeout(qrPreviewTimer);
        if (!applies || !field('mm-f-qr').checked || !data.qr_url) {
            preview.classList.add('d-none');
            preview.removeAttribute('src');
            return;
        }
        // Phone numbers without spaces, as they are stored (see editLink())
        const address = /^tel:/i.test(url) ? 'tel:' + url.substring(4).replace(/\s+/g, '') : url;
        qrPreviewTimer = window.setTimeout(() => {
            const src = data.qr_url + '?data=' + encodeURIComponent(address);
            if (preview.getAttribute('src') !== src) {
                preview.src = src;
            }
            preview.classList.remove('d-none');
        }, 400);
    }

    // An address the server refuses (e.g. not complete yet): no broken image
    field('mm-f-qr-preview').addEventListener('error', () => field('mm-f-qr-preview').classList.add('d-none'));
    field('mm-f-qr').addEventListener('change', () => updateQrPart(field('mm-f-url').value.trim()));

    // The tabs of the dialog: "General" always; "Target", "Display" and "Rights" left out when none
    // of their options applies (see config.html.twig)
    const DIALOG_TABS = [['mm-f-tab-main', 'mm-f-main'], ['mm-f-tab-goal', 'mm-f-goal'], ['mm-f-tab-display', 'mm-f-display'], ['mm-f-tab-rights', 'mm-f-rights']];

    /**
     * The tabs of the dialog: each but "General" left out if none of its options applies (the row of
     * tabs too if only "General" is left); "Display" and "Rights" show how many of their options are
     * in use (the badge, its tooltip lists them). $atOpening (dialog just filled): the tab chosen
     * last is shown.
     */
    function updateMoreOptions(atOpening) {
        // "applies" = the option belongs to this node (its part is shown)
        const applies = (element) => !!element && !isHidden(element);
        const anyShown = (pane) => Array.from(field(pane).querySelector('.row').children).some(applies);
        const available = {'mm-f-tab-main': true};
        DIALOG_TABS.slice(1).forEach(([tab, pane]) => {
            available[tab] = anyShown(pane);
            smoothToggle(field(tab + '-item'), !available[tab]);
        });
        smoothToggle(field('mm-f-tabs'), DIALOG_TABS.slice(1).every(([tab]) => !available[tab]));

        // Who sees it
        const rights = [];
        [['profiles', t.more_profiles], ['groups', t.more_groups], ['entities', t.more_entities]].forEach(([name, text]) => {
            const count = checkedChoices(field('mm-f-' + name)).length;
            if (applies(dialogElement.querySelector('.mm-f-' + name + '-part')) && count > 0) {
                rights.push(text.replace('%d', String(count)));
            }
        });
        if (applies(dialogElement.querySelector('.mm-f-users-part')) && userChips('mm-f-users').length + userChips('mm-f-not-users').length > 0) {
            rights.push(t.more_users);
        }
        if (applies(dialogElement.querySelector('.mm-f-right-part')) && field('mm-f-right').value) {
            rights.push(t.more_right);
        }

        if (applies(dialogElement.querySelector('.mm-f-required-part')) && field('mm-f-required').checked) {
            rights.push(t.badge_required);
        }
        // How it shows
        const display = [];
        if (applies(field('mm-f-description-part')) && field('mm-f-description').value.trim() !== '') {
            display.push(t.more_description);
        }
        if (applies(field('mm-f-shortcut-part')) && field('mm-f-shortcut').value.trim() !== '') {
            display.push(t.shortcut_badge);
        }
        if (applies(field('mm-f-panel-part')) && field('mm-f-panel').checked) {
            display.push(t.more_panel);
        }
        if (applies(field('mm-f-in-usermenu-part')) && field('mm-f-in-usermenu').checked) {
            display.push(t.badge_in_usermenu);
        }
        if (applies(field('mm-f-in-header-part')) && field('mm-f-in-header').checked) {
            display.push(t.badge_in_header);
        }
        if (applies(field('mm-f-in-footer-part')) && field('mm-f-in-footer').checked) {
            display.push(t.badge_in_footer);
        }
        if (applies(field('mm-f-home-part')) && field('mm-f-home').checked) {
            display.push(t.badge_home);
        }
        if (applies(field('mm-f-tag-part')) && field('mm-f-tag').value.trim() !== '') {
            display.push(t.more_tag);
        }
        if (applies(dialogElement.querySelector('.mm-f-period-part')) && (field('mm-f-from').value || field('mm-f-until').value)) {
            display.push(t.more_period);
        }
        [['mm-f-rights-count', rights], ['mm-f-display-count', display]].forEach(([id, list]) => {
            const badge = field(id);
            badge.textContent = String(list.length);
            badge.title = list.join(', ');
            smoothToggle(badge, list.length === 0);
        });

        const active = DIALOG_TABS.map(([tab]) => tab).find((tab) => field(tab).classList.contains('active'));
        if (atOpening) {
            // The tab chosen last (for all sections and entries, in the browser), if it is shown now
            const last = readStorage(dialogTabKey)[0];
            showDialogTab(available[last] ? last : 'mm-f-tab-main');
        } else if (!available[active]) {
            // The tab shown has nothing left (e.g. a text instead of an address): back to "General"
            showDialogTab('mm-f-tab-main');
        }
    }

    // Tab of the dialog the user chose last (one of DIALOG_TABS)
    const dialogTabKey = 'menumanager.dialogTab';
    DIALOG_TABS.forEach(([id]) => field(id).addEventListener('click', () => writeStorage(dialogTabKey, [id])));

    /** Shows a tab of the dialog at once (without the fading of Bootstrap). */
    function showDialogTab(id) {
        DIALOG_TABS.forEach(([tab, pane]) => {
            const active = tab === id;
            field(tab).classList.toggle('active', active);
            field(tab).setAttribute('aria-selected', active ? 'true' : 'false');
            field(pane).classList.toggle('active', active);
            field(pane).classList.toggle('show', active);
        });
        if (field('mm-f-tabs').mmUpdateArrows) {
            field('mm-f-tabs').mmUpdateArrows();
        }
        // (changed without Bootstrap's events: the place of the tab shown now)
        if (dialogElement.classList.contains('show')) {
            dialogScroll.restore();
        }
    }

    /**
     * Arrows left and right of a row of tabs ($list, ul.nav-tabs) for narrow windows, where not all
     * tabs fit next to each other: the row scrolls sideways, each click on an arrow moves it by one
     * tab (the tab chosen stays chosen – so the last tabs are reached quickly). The chosen tab is
     * brought into view when it changes. Shown only while the row does not fit; an arrow is locked at
     * the start or end of the row.
     */
    function addTabArrows(list) {
        const nav = el('div', {class: 'mm-tabs-nav'});
        // Left edge of a tab in the scrolling row (the scroll position that puts it first)
        const leftOf = (tab) => tab.offsetLeft - list.offsetLeft;
        const arrow = (step, icon, label) => {
            const button = el('button', {type: 'button', class: 'btn btn-sm btn-ghost-secondary btn-icon mm-tabs-arrow d-none', title: label, 'aria-label': label});
            button.append(el('i', {class: 'ti ' + icon, 'aria-hidden': 'true'}));
            button.addEventListener('click', () => {
                const tabs = visibleTabs();
                // The first tab that starts in the visible part ("+ 1": rounding of the browser), then
                // the one before or after it goes to the left edge
                const first = tabs.findIndex((tab) => leftOf(tab) + 1 >= list.scrollLeft);
                const target = tabs[Math.max(0, Math.min(tabs.length - 1, (first === -1 ? tabs.length - 1 : first) + step))];
                if (target) {
                    list.scrollTo({left: leftOf(target), behavior: smoothMotion() ? 'smooth' : 'auto'});
                }
            });
            return button;
        };
        // The tabs that can be chosen (not left out with d-none, see updateMoreOptions())
        const visibleTabs = () => Array.from(list.querySelectorAll('.nav-link')).filter((tab) => tab.getClientRects().length > 0);
        const previous = arrow(-1, 'ti-chevron-left', t.tab_previous);
        const next = arrow(1, 'ti-chevron-right', t.tab_next);
        list.before(nav);
        nav.append(previous, list, next);

        // The chosen tab scrolled into the visible part of the row (only sideways: scrollIntoView()
        // would move the dialog too)
        function reveal() {
            const active = list.querySelector('.nav-link.active');
            if (!active) {
                return;
            }
            const left = leftOf(active);
            if (left < list.scrollLeft) {
                list.scrollLeft = left;
            } else if (left + active.offsetWidth > list.scrollLeft + list.clientWidth) {
                list.scrollLeft = left + active.offsetWidth - list.clientWidth;
            }
        }

        // Arrows shown while the row does not fit, locked at its start or end
        function update() {
            // "+ 1": rounding of the browser, a row that fits exactly has no arrows
            const overflows = list.scrollWidth > list.clientWidth + 1;
            [previous, next].forEach((button) => button.classList.toggle('d-none', !overflows));
            if (!overflows) {
                return;
            }
            previous.disabled = list.scrollLeft <= 1;
            next.disabled = list.scrollLeft + list.clientWidth >= list.scrollWidth - 1;
        }

        // A tab chosen (by click, keyboard or the editor): brought into view
        list.mmUpdateArrows = () => {
            reveal();
            update();
        };
        list.addEventListener('shown.bs.tab', list.mmUpdateArrows);
        list.addEventListener('scroll', update, {passive: true});
        if (window.ResizeObserver) {
            new ResizeObserver(update).observe(list);
        }
        window.addEventListener('resize', update);
        update();
    }

    document.querySelectorAll('#mm-f-tabs, #mm-settings .mm-settings-tabs').forEach(addTabArrows);

    // A change on the tab updates its badge
    ['input', 'change'].forEach((type) => ['mm-f-rights', 'mm-f-display', 'mm-f-goal'].forEach((pane) => field(pane).addEventListener(type, () => updateMoreOptions(false))));

    // Choosing a target of GLPI fills in the address
    field('mm-f-search').addEventListener('change', () => {
        if (field('mm-f-search').value !== '') {
            field('mm-f-url').value = field('mm-f-search').value;
        }
        updateDialogParts();
    });
    // Another kind: its list (nothing chosen yet); "New ticket" fills in its address at once
    field('mm-f-kind').addEventListener('change', () => {
        const kind = field('mm-f-kind').value;
        showKind(kind);
        if (kind === 'ticket') {
            field('mm-f-ticket-type').value = '0';
            fillTicketCategories(0, 0);
            field('mm-f-url').value = ticketUrl(0, 0);
            updateDialogParts();
        } else {
            field('mm-f-search').value = '';
        }
    });
    // Type or category of a new ticket: the address changes with them
    const ticketChanged = () => {
        const type = Number(field('mm-f-ticket-type').value);
        fillTicketCategories(type, Number(field('mm-f-ticket-category').value));
        field('mm-f-url').value = ticketUrl(type, Number(field('mm-f-ticket-category').value));
        updateDialogParts();
    };
    field('mm-f-ticket-type').addEventListener('change', ticketChanged);
    field('mm-f-ticket-category').addEventListener('change', ticketChanged);

    /** Fills the kinds of targets and the types of a new ticket (once; the lists do not change). */
    function fillTargetKinds() {
        const select = field('mm-f-kind');
        if (select.options.length > 0) {
            return;
        }
        for (const kind of availableKinds()) {
            select.append(el('option', {value: kind, text: t['kind_' + kind]}));
        }
        const types = field('mm-f-ticket-type');
        types.append(el('option', {value: '0', text: t.ticket_any_type}));
        for (const type of ticketTargets.types) {
            types.append(el('option', {value: String(type.value), text: type.name}));
        }
    }

    field('mm-f-url').addEventListener('input', updateDialogParts);

    /**
     * Address for a text from the clipboard: kept if it already is one (http(s)://, mailto:, tel:
     * or a page of GLPI starting with "/"), else the protocol is put in front:
     * an e-mail address gets "mailto:", a phone number "tel:" (spaces removed), a web address
     * ("www.example.com", "example.com/page") "https://". Anything else stays as it is.
     */
    function addressFromText(text) {
        const value = text.trim();
        // ^(https?:\/\/|mailto:|tel:|\/) = already an address: protocol, or a page of GLPI
        if (value === '' || /^(https?:\/\/|mailto:|tel:|\/)/i.test(value)) {
            return value;
        }
        // E-mail: [^\s@<>"]+ = name, "@", then a domain with at least one dot, nothing else
        if (/^[^\s@<>"]+@[^\s@<>"]+\.[^\s@<>"]+$/.test(value)) {
            return 'mailto:' + value;
        }
        // Phone: an optional "+", then digits and the separators space ( ) . / - only, at least
        // 5 digits in all
        if (/^\+?[\d\s().\/-]+$/.test(value) && value.replace(/\D/g, '').length >= 5) {
            return 'tel:' + value.replace(/\s+/g, '');
        }
        // Web address: ([a-z0-9-]+\.)+[a-z]{2,} = host with at least one dot and a top-level
        // domain, (:\d+)? = port, ([\/?#]\S*)? = path, parameters, fragment (no spaces)
        if (/^([a-z0-9-]+\.)+[a-z]{2,}(:\d+)?([/?#]\S*)?$/i.test(value)) {
            return 'https://' + value;
        }
        return value;
    }

    /** Sets the address field, puts the cursor at its end and updates the dialog. */
    function setAddress(value) {
        const input = field('mm-f-url');
        input.value = value;
        input.focus();
        input.setSelectionRange(value.length, value.length);
        input.dispatchEvent(new Event('input'));
    }

    /**
     * Puts "tel:" or "mailto:" in front of the address (another of the two is replaced; nothing
     * happens if it is there already).
     */
    function setScheme(scheme) {
        // ^(mailto|tel): = an e-mail or phone protocol already in front
        const rest = field('mm-f-url').value.trim().replace(/^(mailto|tel):/i, '');
        setAddress(scheme + rest);
    }

    onElement('mm-f-url-paste', 'click', () => {
        // Reading the clipboard needs the permission of the browser (and HTTPS); without it, the
        // user pastes with Ctrl+V
        if (!navigator.clipboard || !navigator.clipboard.readText) {
            showError(t.paste_failed, [field('mm-f-url')]);
            return;
        }
        navigator.clipboard.readText()
            .then((text) => setAddress(addressFromText(text)))
            .catch(() => showError(t.paste_failed, [field('mm-f-url')]));
    });
    onElement('mm-f-url-tel', 'click', () => setScheme('tel:'));
    onElement('mm-f-url-mailto', 'click', () => setScheme('mailto:'));
    onElement('mm-f-url-clear', 'click', () => setAddress(''));
    dialogElement.querySelectorAll('input[name="mm-f-target"], input[name="mm-f-help-target"]').forEach((radio) => radio.addEventListener('change', updateDialogParts));

    /**
     * Opens the dialog for a node (section or entry).
     * options: title, entrySector (the section of an entry, enables "Section"), isLink.
     */
    // Where the focus was when the dialog opened (see focusedPlace()): the button that opened it is
    // drawn anew after "Apply", so Bootstrap cannot give the focus back to it – done here
    let dialogReturn = null;
    dialogElement.addEventListener('hidden.bs.modal', () => {
        if (dialogReturn && (!document.activeElement || document.activeElement === document.body || !document.contains(document.activeElement))) {
            restoreFocus(dialogReturn);
        }
        dialogReturn = null;
    });

    function openDialog(node, options) {
        dialogReturn = focusedPlace();
        // Choice of the position: new sections only
        smoothToggle(field('mm-f-position-part'), !options.newSector);
        if (options.newSector) {
            fillPositions();
        }
        // What applies to the node (see nodeRules()). An entry of the user menu: entries of GLPI
        // there only get a name and an icon. Entry of GLPI: may open another page of GLPI, in the
        // same or a new tab (not the editor itself: it always opens the editor)
        dialogMode = nodeRules(node, options.entrySector || null, !!options.isLink);
        dialogOwnMenu = dialogMode.ownMenu ? options.entrySector : null;
        dialogUserMenu = dialogMode.ownMenu;
        const userMenuGlpi = dialogMode.userMenuGlpi;
        // Entries of GLPI's user menu that are choices (profile, language): their text stays
        field('mm-f-label').readOnly = userMenuGlpi && (data.usermenu_fixed || []).includes(node.key);
        showError('');
        field('mm-dialog-title').textContent = options.title;
        // Editing an existing section or entry: its name after the title, in brackets and not bold
        // ("Edit entry (Tickets)"), so it is clear which one the dialog is about
        if (options.name) {
            field('mm-dialog-title').append(' ', el('span', {class: 'fw-normal', text: '(' + options.name + ')'}));
        }
        field('mm-f-label').value = node.label;
        field('mm-f-label').placeholder = node.custom ? '' : node.title || '';
        field('mm-f-label-hint').textContent = dialogMode.isSeparator ? t.separator_hint : (node.custom ? '' : t.label_hint);
        // Separators have no icon; "Reset to GLPI default" only for sections and entries of GLPI
        dialogElement.querySelectorAll('.mm-f-icon-part').forEach((part) => smoothToggle(part, dialogMode.isSeparator));
        smoothToggle(field('mm-f-reset-default'), node.custom);
        // "Who sees it?": sections and entries of the main menu that are in the layout already (not
        // the user menu, the header, the footer or "My favorites")
        const inMainMenu = options.entrySector ? sectors.includes(options.entrySector) && options.entrySector.entries.includes(node) : sectors.includes(node);
        dialogWhyNotNode = data.whynot_url && !data.favorites && inMainMenu ? node : null;
        smoothToggle(field('mm-f-whynot'), !dialogWhyNotNode);
        // Own text colour (see nodeRules())
        smoothToggle(field('mm-f-color-part'), !dialogMode.hasColor);
        field('mm-f-color-on').checked = !!node.color;
        field('mm-f-color').value = node.color || '#206bc4';
        field('mm-f-color').classList.toggle('mm-inactive', !node.color);
        // Description (tooltip) and mark: links and entries of GLPI (not separators, sections or the
        // user menu; see nodeRules())
        smoothToggle(field('mm-f-description-part'), !dialogMode.hasExtras);
        smoothToggle(field('mm-f-tag-part'), !dialogMode.hasExtras);
        field('mm-f-description').value = node.description || '';
        smoothToggle(field('mm-f-shortcut-part'), !dialogMode.hasExtras);
        // Start page: entries that open a page (not e-mail or phone links)
        smoothToggle(field('mm-f-home-part'), !dialogMode.hasExtras || (!!node.url && /^(mailto|tel):/.test(node.url)));
        field('mm-f-home').checked = !!node.home;
        field('mm-f-shortcut').value = (node.shortcut || '').toUpperCase();
        field('mm-f-tag').value = node.tag || '';
        // Extra menu: sections only (not in "My favorites", which is always at the top of the menu)
        smoothToggle(field('mm-f-panel-part'), !!options.entrySector || dialogMode.isSeparator || !node.entries || !!data.favorites);
        field('mm-f-panel').checked = !!node.panel;
        // Sections: shown in the user menu or in the footer instead of the main menu
        const sectionDialog = !options.entrySector && !dialogMode.isSeparator && !!node.entries && !data.favorites;
        smoothToggle(field('mm-f-in-usermenu-part'), !sectionDialog);
        field('mm-f-in-usermenu').checked = !!node.in_usermenu;
        smoothToggle(field('mm-f-in-footer-part'), !sectionDialog || !footer);
        field('mm-f-in-footer').checked = !!footer && footer.entries.some((entry) => entry.kind === 'section' && entry.key === node.id);
        smoothToggle(field('mm-f-in-header-part'), !sectionDialog || !header);
        field('mm-f-in-header').checked = !!header && header.entries.some((entry) => entry.kind === 'section' && entry.key === node.id);

        // Profiles: own sections, links and separators, in the layout for all profiles
        const profileList = field('mm-f-profiles');
        profileList.replaceChildren();
        dialogElement.querySelectorAll('.mm-f-profiles-part').forEach((part) => smoothToggle(part, !dialogMode.profiles));
        fillCheckboxes(profileList, profiles, node.profiles, 'mm-f-profile-');
        // Groups and entities (shared layouts), period (also own menus; not the favorites)
        const limitable = node.custom;
        dialogElement.querySelectorAll('.mm-f-groups-part').forEach((part) => smoothToggle(part, !dialogMode.groups));
        dialogElement.querySelectorAll('.mm-f-entities-part').forEach((part) => smoothToggle(part, !dialogMode.entities));
        dialogElement.querySelectorAll('.mm-f-period-part').forEach((part) => smoothToggle(part, !dialogMode.period));
        fillCheckboxes(field('mm-f-groups'), groups, node.groups, 'mm-f-group-');
        fillCheckboxes(field('mm-f-entities'), entities, node.entities, 'mm-f-entity-');
        // Right of GLPI and single users: own nodes of the shared layouts (the editor gets the
        // rights only there)
        const sharedLimits = limitable && (data.rights || []).length > 0 && !data.favorites;
        dialogElement.querySelectorAll('.mm-f-right-part, .mm-f-users-part, .mm-f-required-part').forEach((part) => smoothToggle(part, !sharedLimits));
        field('mm-f-required').checked = !!node.required;
        fillRightChoices(node.right || '');
        setUserChips('mm-f-users', node.users || []);
        setUserChips('mm-f-not-users', node.not_users || []);
        dialogElement.querySelectorAll('.mm-user-input').forEach((input) => {
            input.value = '';
        });
        initDatePickers();
        setDateField(field('mm-f-from'), node.from || '');
        setDateField(field('mm-f-tag-until'), node.tag_until || '');
        setDateField(field('mm-f-until'), node.until || '');
        iconDefault = node.custom ? (options.isLink ? 'ti ti-link' : 'ti ti-folder') : node.nicon || '';
        iconBeforeDefault = '';
        setIcon(node.icon || '');
        toggleIconPicker(false);
        field('mm-f-translations').replaceChildren();
        for (const [language, label] of Object.entries(node.labels || {})) {
            addTranslationRow(language, label);
        }

        // Own links: an address or a text shown in a dialog
        smoothToggle(field('mm-f-content-part'), !dialogMode.isLink);
        fillTargetKinds();
        // A text; a target in GLPI (an address that is a saved search, form, new ticket, article or
        // document this GLPI offers, see parseTarget()); else an address
        const glpiTarget = node.url ? parseTarget(node.url) : null;
        field(dialogMode.isLink && node.text ? 'mm-f-content-text'
            : (dialogMode.isLink && glpiTarget && availableKinds().includes(glpiTarget.kind) ? 'mm-f-content-glpi' : 'mm-f-content-url')).checked = true;
        richText.set(node.text || '', !!node.html);
        // The dialog of the text without a title: as chosen, else ticked while the name of the link is
        // hidden ("icon only" in the header or footer, see ViewController::text())
        field('mm-f-notitle').checked = typeof node.notitle === 'boolean' ? node.notitle : !!node.icon_only;
        delete field('mm-f-notitle').dataset.mmChosen;
        fillTargetKinds();
        showLinkParts();
        field('mm-f-placeholders').textContent = (data.placeholders || []).join(' ');
        field('mm-f-url').value = node.url || '';
        // Entries of GLPI: their own page in gray (used while the field is empty)
        field('mm-f-url').placeholder = dialogMode.isNative ? node.npage || '' : 'https://';
        const target = field('mm-f-target-' + (node.target || 'self'));
        (target || field('mm-f-target-self')).checked = true;
        dialogProEmbed = !!node.custom && node.target === 'embed';
        // (collapsed or hidden menus, not both: hidden ones win, as in Layout::sanitizeEntry())
        field('mm-f-collapse').checked = !!node.collapse && !node.hidemenus;
        field('mm-f-noheader').checked = !!node.noheader;
        field('mm-f-hidemenus').checked = !!node.hidemenus;
        field('mm-f-nofooter').checked = !!node.nofooter;
        field('mm-f-count').checked = !!node.count;
        field('mm-f-bar').checked = node.bar !== false;
        field('mm-f-qr').checked = !!node.qr;
        // "Help" of the user menu: how it opens (embedded also with the line above the website)
        const helpEntry = userMenuGlpi && node.key === 'help';
        dialogHelpEntry = helpEntry;
        smoothToggle(field('mm-f-help-part'), !helpEntry);
        (field('mm-f-help-target-' + (helpEntry && node.target ? node.target : 'self')) || field('mm-f-help-target-self')).checked = true;
        field('mm-f-help-bar').checked = node.bar !== false;

        // Section select for entries: every section that can hold entries.
        const sectorSelect = field('mm-f-sector');
        sectorSelect.replaceChildren();
        // Not for the user menu: its entries stay in it
        dialogElement.querySelectorAll('.mm-f-entry').forEach((part) => smoothToggle(part, !options.entrySector || dialogUserMenu));
        if (options.entrySector) {
            sectors.filter((sector) => !sector.linkonly).forEach((sector) => {
                sectorSelect.append(el('option', {value: sectors.indexOf(sector), text: nameOf(sector), selected: sector === options.entrySector}));
            });
        }
        updateDialogParts();
        updateMoreOptions(true);
        // "Add section": always on the tab "General", not the tab chosen last – a new section first
        // needs its name (the cursor goes into the name field when the dialog is shown, see
        // "shown.bs.modal" above). The tab remembered for editing stays as it is.
        if (options.newSector) {
            showDialogTab('mm-f-tab-main');
        }

        if (dialog) {
            // The name field gets the focus when the dialog is shown (see "shown.bs.modal" above)
            dialog.show();
        } else {
            field('mm-f-label').focus();
        }
    }

    /**
     * Applies the common fields of the dialog. Returns false if a name is required but missing or
     * the period is invalid. All checks come first: on false nothing of the node has been changed.
     */
    function applyCommon(node, nameRequired) {
        const label = field('mm-f-label').value.trim();
        const labels = readTranslations();
        if (nameRequired && label === '' && Object.keys(labels).length === 0) {
            showError(t.label_required, [field('mm-f-label')]);
            return false;
        }
        // The period (own entries only), checked before anything is written
        let from = '';
        let until = '';
        if (node.custom) {
            const period = checkPeriod(field('mm-f-from').value, field('mm-f-until').value);
            if (period.error) {
                // The period is on the tab "Display" (shown by showError())
                showError(period.error, [field('mm-f-until'), field('mm-f-from')]);
                return false;
            }
            if (period.from !== field('mm-f-from').value) {
                setDateField(field('mm-f-from'), period.from);
            }
            from = period.from;
            until = period.until;
        }
        // From here on the checks have passed: write the fields to the node
        node.label = label;
        node.labels = labels;
        node.icon = dialogMode.isSeparator ? '' : field('mm-f-icon').value;
        if (dialogMode.hasColor) {
            setLimit(node, 'color', field('mm-f-color-on').checked ? field('mm-f-color').value.toLowerCase() : '');
        }
        if (dialogMode.hasExtras) {
            setLimit(node, 'description', field('mm-f-description').value.trim());
            // One start page per layout: chosen here, it is taken from any other entry
            if (field('mm-f-home').checked && !isHidden(field('mm-f-home-part'))) {
                sectors.forEach((sector) => sector.entries.forEach((other) => {
                    if (other !== node) {
                        delete other.home;
                    }
                }));
                node.home = true;
            } else {
                delete node.home;
            }
            // One letter or digit, stored lowercase (see Layout::sanitizeExtras())
            const key = field('mm-f-shortcut').value.trim().toLowerCase();
            setLimit(node, 'shortcut', /^[a-z0-9]$/.test(key) ? key : '');
            const tag = field('mm-f-tag').value.trim();
            setLimit(node, 'tag', tag);
            // The day only with a mark
            setLimit(node, 'tag_until', tag !== '' ? field('mm-f-tag-until').value : '');
        }
        if (node.custom && Object.keys(profiles).length > 0) {
            node.profiles = checkedChoices(field('mm-f-profiles'));
            // Profiles chosen again: the mark of profiles not found on import has done its job
            if (node.profiles.length > 0) {
                delete node.lost_profiles;
            }
        }
        if (node.custom) {
            setLimit(node, 'groups', Object.keys(groups).length > 0 ? checkedChoices(field('mm-f-groups')) : node.groups);
            setLimit(node, 'entities', Object.keys(entities).length > 0 ? checkedChoices(field('mm-f-entities')) : node.entities);
            setLimit(node, 'from', data.favorites ? '' : from);
            setLimit(node, 'until', data.favorites ? '' : until);
            if (!isHidden(field('mm-f-right').closest('.mm-f-right-part'))) {
                // A login still typed in the field counts too
                dialogElement.querySelectorAll('.mm-user-add').forEach((button) => addTypedUser(button.dataset.mmUsers));
                setLimit(node, 'users', userChips('mm-f-users'));
                setLimit(node, 'not_users', userChips('mm-f-not-users'));
                setLimit(node, 'right', field('mm-f-right').value ? field('mm-f-right').value + ':' + field('mm-f-right-level').value : '');
                setLimit(node, 'required', field('mm-f-required').checked);
            }
        }
        return true;
    }

    /**
     * Fills a list of checkboxes (profiles, groups, entities) with the choices (id => name), those
     * of $selected checked. The filter field above it (if any) is emptied.
     */
    function fillCheckboxes(list, choices, selected, idPrefix) {
        list.replaceChildren();
        for (const [id, name] of Object.entries(choices)) {
            const checkboxId = idPrefix + id;
            list.append(el('div', {class: 'form-check', 'data-mm-name': name.toLowerCase()}, [
                el('input', {class: 'form-check-input', type: 'checkbox', id: checkboxId, value: id, checked: (selected || []).includes(Number(id))}),
                el('label', {class: 'form-check-label', for: checkboxId, text: name}),
            ]));
        }
        const filter = dialogElement.querySelector('[data-mm-filter="' + list.id + '"]');
        if (filter) {
            filter.value = '';
            // The filter only helps with longer lists
            filter.classList.toggle('d-none', Object.keys(choices).length <= 8);
        }
    }

    /**
     * Fields of the period with GLPI's date picker (flatpickr, as GLPI's own date fields): shown in
     * the date format and language the user chose in GLPI, the field itself keeps "YYYY-MM-DD".
     * Without flatpickr they stay date fields of the browser. Called when the dialog is filled:
     * GLPI loads flatpickr after this script.
     */
    function initDatePickers() {
        ['mm-f-from', 'mm-f-until', 'mm-f-tag-until'].forEach(initDatePicker);
    }

    function initDatePicker(id) {
        const input = field(id);
        if (!input || input._flatpickr || typeof window.flatpickr !== 'function') {
            return;
        }
        input.type = 'text';
        // "de_DE" => language "de", region "DE" (GLPI's getFlatPickerLocale(): English (GB) starts weeks on Monday)
        const [language, region] = (data.language || 'en_GB').split('_');
        window.flatpickr(input, {
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: data.date_format_js || 'Y-m-d',
            allowInput: true,
            weekNumbers: true,

            locale: typeof window.getFlatPickerLocale === 'function' ? window.getFlatPickerLocale(language, region) : language,
            // A date typed in the shown field is taken when the picker closes
            onClose: (dates, text, picker) => picker.setDate(picker.altInput.value, true, picker.config.altFormat),
        });
        // The calendar lies outside the dialog (above it): Bootstrap's dialog takes back the focus
        // that moves outside it ("focusin" on the document), which would make e.g. the year field
        // of the calendar unusable. Focus moving inside the calendar does not reach the dialog.
        input._flatpickr.calendarContainer.addEventListener('focusin', (event) => event.stopPropagation());
    }

    /** Sets a field of the period ("YYYY-MM-DD" or '' = empty), with or without the date picker. */
    function setDateField(input, value) {
        if (input._flatpickr) {
            if (value) {
                input._flatpickr.setDate(value, false, 'Y-m-d');
            } else {
                input._flatpickr.clear(false);
            }
            return;
        }
        input.value = value;
    }

    /** Fills the choice of the right ("– none –" and the rights of GLPI) and its level. */
    function fillRightChoices(value) {
        const [name, bit] = value ? value.split(':') : ['', '1'];
        const select = field('mm-f-right');
        select.replaceChildren(el('option', {value: '', text: t.right_none}));
        (data.rights || []).forEach((right) => select.append(el('option', {value: right.name, text: right.label})));
        // A right this GLPI does not list (e.g. of a plugin, from an imported file): kept
        if (name && !(data.rights || []).some((right) => right.name === name)) {
            select.append(el('option', {value: name, text: name}));
        }
        select.value = name;
        const levels = field('mm-f-right-level');
        levels.replaceChildren(...(data.right_levels || []).map((level) => el('option', {value: String(level.value), text: level.label})));
        levels.value = bit || '1';
        levels.disabled = !name;
    }

    /** Logins shown as chips in a list of users (see setUserChips()). */
    function userChips(listId) {
        return Array.from(field(listId).querySelectorAll('[data-mm-login]'), (chip) => chip.dataset.mmLogin);
    }

    /** Shows logins as chips with a button to remove each; sorted, without duplicates. */
    function setUserChips(listId, logins) {
        const unique = Array.from(new Set(logins.map((login) => String(login).trim().toLowerCase()).filter((login) => login !== ''))).sort();
        field(listId).replaceChildren(...unique.map((login) => el('span', {class: 'badge bg-cyan-lt mm-chip', 'data-mm-login': login}, [
            el('span', {text: login}),
            el('button', {type: 'button', class: 'btn-close ms-1', title: t.remove_user.replace('%s', login), 'aria-label': t.remove_user.replace('%s', login), on: {click: () => {
                setUserChips(listId, userChips(listId).filter((other) => other !== login));
                updateMoreOptions(false);
            }}}),
        ])));
    }

    /** Adds the login typed into the field of a list of users (see the template). */
    function addTypedUser(listId) {
        const input = dialogElement.querySelector('.mm-user-input[data-mm-users="' + listId + '"]');
        const login = input ? input.value.trim().toLowerCase() : '';
        if (login === '') {
            return;
        }
        setUserChips(listId, userChips(listId).concat([login]));
        input.value = '';
        updateMoreOptions(false);
    }

    dialogElement.querySelectorAll('.mm-user-add').forEach((button) => button.addEventListener('click', () => {
        addTypedUser(button.dataset.mmUsers);
        const input = dialogElement.querySelector('.mm-user-input[data-mm-users="' + button.dataset.mmUsers + '"]');
        if (input) {
            input.focus();
        }
    }));
    // In the field: Enter adds the login; typing searches the users of GLPI (suggestions below the
    // field, at least 2 characters, only with the right to see the users)
    let userSearch = 0;
    dialogElement.querySelectorAll('.mm-user-input').forEach((input) => {
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                event.stopPropagation();
                addTypedUser(input.dataset.mmUsers);
            }
        });
        input.addEventListener('input', () => {
            const text = input.value.trim();
            const request = ++userSearch;
            if (!data.users_url || text.length < 2) {
                return;
            }
            window.fetch(data.users_url + '?q=' + encodeURIComponent(text), {credentials: 'same-origin', headers: ajaxHeaders()})
                .then((response) => (response.ok ? response.json() : []))
                .then((users) => {
                    // Only the answer to the last text typed
                    if (request === userSearch) {
                        field('mm-f-users-found').replaceChildren(...users.map((user) => el('option', {value: user.login, label: user.name ? user.name + ' (' + user.login + ')' : user.login})));
                    }
                })
                .catch(() => {});
        });
    });
    field('mm-f-right').addEventListener('change', () => {
        field('mm-f-right-level').disabled = !field('mm-f-right').value;
        updateMoreOptions(false);
    });

    /** Ids of the checked boxes of a list. */
    function checkedChoices(list) {
        return Array.from(list.querySelectorAll('input:checked'), (input) => Number(input.value));
    }

    /** Sets a limit of a node, or removes it when empty (as the server stores them). */
    function setLimit(node, key, value) {
        if (Array.isArray(value) ? value.length > 0 : !!value) {
            node[key] = value;
        } else {
            delete node[key];
        }
    }

    // Filter fields above long lists: only the choices whose name contains the text stay visible
    dialogElement.querySelectorAll('[data-mm-filter]').forEach((filter) => filter.addEventListener('input', () => {
        const text = filter.value.trim().toLowerCase();
        field(filter.dataset.mmFilter).querySelectorAll('.form-check').forEach((choice) => {
            choice.classList.toggle('d-none', text !== '' && !choice.dataset.mmName.includes(text));
        });
    }));

    /** Applies the page options of entries (switched off where they do not apply). */
    function applyPageOptions(node) {
        const applies = updateDialogParts();
        // (collapsed or hidden menus, not both: hidden ones win)
        node.collapse = applies && field('mm-f-collapse').checked && !field('mm-f-hidemenus').checked;
        node.noheader = applies && field('mm-f-noheader').checked;
        node.hidemenus = applies && field('mm-f-hidemenus').checked;
        setNoFooter(node, applies && field('mm-f-nofooter').checked);
        node.count = isSavedSearchUrl(node.url || '') && field('mm-f-count').checked;
    }

    /**
     * Page option "Hide the footer": only kept in the entry when switched on (as the server stores
     * it, see Layout::sanitizeEntry()), so entries saved before it existed stay unchanged.
     */
    function setNoFooter(node, on) {
        if (on) {
            node.nofooter = true;
        } else {
            delete node.nofooter;
        }
    }

    /** Moves an entry to the section chosen in the dialog (at its end). */
    function applySector(entry, currentSector) {
        // The user menu or the footer: a new entry at its end, the others stay where they are
        if (dialogOwnMenu) {
            if (!currentSector && !dialogOwnMenu.entries.includes(entry)) {
                dialogOwnMenu.entries.push(entry);
            }
            return;
        }
        const target = sectors[Number(field('mm-f-sector').value)];
        if (!target || target === currentSector) {
            return;
        }
        if (currentSector) {
            const index = currentSector.entries.indexOf(entry);
            // Not (any more) in that section: nothing to move (splice(-1) would remove its last entry)
            if (index < 0) {
                return;
            }
            currentSector.entries.splice(index, 1);
        }
        target.entries.push(entry);
    }

    /**
     * The switches of a section on the tab "Display" (only stored when set, as in Layout::sanitize()):
     * extra menu, user menu, footer (a section in the footer is an entry of the footer, see Footer).
     */
    function applySectorDisplay(node) {
        if (field('mm-f-panel').checked) {
            // Marked for the extra menu: switched on for the user when the menu is saved
            if (!node.panel) {
                markPanelOn();
            }
            node.panel = true;
        } else {
            delete node.panel;
        }
        if (field('mm-f-in-usermenu').checked) {
            node.in_usermenu = true;
        } else {
            delete node.in_usermenu;
        }
        // In the header: likewise (a section is in one bar only: the header wins over the footer)
        if (header && !isHidden(field('mm-f-in-header-part'))) {
            const inHeader = header.entries.some((entry) => entry.kind === 'section' && entry.key === node.id);
            if (field('mm-f-in-header').checked && !inHeader) {
                header.entries.push({id: 'header/' + node.id, custom: false, kind: 'section', key: node.id, sector: 'header', hidden: false, label: '', labels: {}, icon: ''});
                field('mm-f-in-footer').checked = false;
            } else if (!field('mm-f-in-header').checked && inHeader) {
                header.entries = header.entries.filter((entry) => !(entry.kind === 'section' && entry.key === node.id));
            }
        }
        if (footer && !isHidden(field('mm-f-in-footer-part'))) {
            const inFooter = footer.entries.some((entry) => entry.kind === 'section' && entry.key === node.id);
            if (field('mm-f-in-footer').checked && !inFooter && proFrozen && sectionInHeader(node.id)) {
                // In the locked header (Pro): it stays there
                notify(t.pro_locked_header, 'warning');
            } else if (field('mm-f-in-footer').checked && !inFooter) {
                footer.entries.push({id: 'footer/' + node.id, custom: false, kind: 'section', key: node.id, sector: 'footer', hidden: false, label: '', labels: {}, icon: ''});
            } else if (!field('mm-f-in-footer').checked && inFooter) {
                footer.entries = footer.entries.filter((entry) => !(entry.kind === 'section' && entry.key === node.id));
            }
        }
    }

    /** Edits a section (entrySector null) or an entry of GLPI. */
    function editNode(node, entrySector) {
        onApply = () => {
            // Entries of GLPI: another page of this GLPI ('' = GLPI's own page), never another website
            const url = field('mm-f-url').value.trim();
            if (entrySector && !node.custom && url !== '' && (!isValidUrl(url) || isExternal(url) || isAppUrl(url))) {
                showError(t.url_internal, [field('mm-f-url')]);
                return false;
            }
            if (!applyCommon(node, node.custom)) {
                return false;
            }
            if (!entrySector && !data.favorites) {
                applySectorDisplay(node);
            }
            // (Entries of GLPI's user menu: only name and icon; "Help" also how it opens, stored
            // only when not as in GLPI, see UserMenu::sanitize())
            if (entrySector && entrySector.usermenu && !node.custom && node.key === 'help') {
                const target = selectedHelpTarget();
                if (target !== 'self') {
                    node.target = target;
                } else {
                    delete node.target;
                }
                // Embedded: the page options of the embedding page and the line above the website
                // (UserMenu::sanitize() keeps them only for "embedded")
                const embedded = target === 'embed';
                node.collapse = embedded && field('mm-f-collapse').checked && !field('mm-f-hidemenus').checked;
                node.noheader = embedded && field('mm-f-noheader').checked;
                node.hidemenus = embedded && field('mm-f-hidemenus').checked;
                setNoFooter(node, embedded && field('mm-f-nofooter').checked);
                if (embedded) {
                    node.bar = field('mm-f-help-bar').checked;
                } else {
                    delete node.bar;
                }
            }
            if (entrySector && !entrySector.usermenu) {
                if (!node.custom) {
                    node.url = url;
                    node.target = selectedTarget() === 'blank' ? 'blank' : 'self';
                }
                applyPageOptions(node);
                applySector(node, entrySector);
            }
            return true;
        };
        openDialog(node, {title: entrySector ? t.edit_entry : t.edit_sector, name: nameOf(node), entrySector: entrySector, isLink: false});
    }

    /** Edits an own link, or creates one in "sector" (link null). */
    function editLink(link, sector) {
        const node = link || {id: newId(), custom: true, kind: 'link', hidden: false, label: '', labels: {}, icon: '', url: '', target: 'blank', collapse: false, noheader: false, hidemenus: false, profiles: []};
        onApply = () => {
            // A text shown in a dialog instead of an address (Layout::sanitizeEntry(), "text")
            if (isTextLink()) {
                if (richText.isEmpty()) {
                    showError(t.text_required, [richText.field()]);
                    return false;
                }
                if (!applyCommon(node, true)) {
                    return false;
                }
                // Formatted text (HTML): cleaned again by the server (HtmlText)
                node.text = richText.html();
                node.html = true;
                // Only a choice of the user is stored; otherwise it keeps following "icon only"
                if (field('mm-f-notitle').dataset.mmChosen === '1') {
                    node.notitle = field('mm-f-notitle').checked;
                }
                node.url = '';
                node.target = 'self';
                delete node.bar;
                delete node.qr;
                applyPageOptions(node);
                applySector(node, link ? sector : null);
                return true;
            }
            const url = field('mm-f-url').value.trim();
            const problem = urlProblem(url);
            if (problem !== '') {
                showError(problem, [field('mm-f-url')]);
                return false;
            }
            if (!applyCommon(node, true)) {
                return false;
            }
            delete node.text;
            delete node.notitle;
            // Phone numbers without spaces (as Layout::sanitizeUrl() stores them)
            node.url = /^tel:/i.test(url) ? 'tel:' + url.substring(4).replace(/\s+/g, '') : url;
            node.target = selectedTarget();
            node.bar = field('mm-f-bar').checked;
            // "Show QR code": only stored when switched on, and only where it applies (as Layout::sanitizeEntry())
            if (qrApplies(url) && field('mm-f-qr').checked) {
                node.qr = true;
            } else {
                delete node.qr;
            }
            applyPageOptions(node);
            applySector(node, link ? sector : null);
            return true;
        };
        // (a new link has no name yet)
        openDialog(node, {title: link ? t.edit_entry : t.new_link, name: link ? nameOf(node) : '', entrySector: sector, isLink: true});
    }

    /** Edits a separator, or creates one at the end of "sector" (separator null). */
    function editSeparator(separator, sector) {
        const node = separator || {id: newId(), custom: true, kind: 'separator', hidden: false, label: '', labels: {}, icon: '', collapse: false, noheader: false, hidemenus: false, profiles: []};
        onApply = () => {
            // Refused (e.g. an invalid period): the dialog stays open with its message
            if (!applyCommon(node, false)) {
                return false;
            }
            applySector(node, separator ? sector : null);
            return true;
        };
        openDialog(node, {title: separator ? t.edit_separator : t.new_separator, entrySector: sector, isLink: false});
    }

    /** Edits any entry with the matching dialog. */
    function editEntry(entry, sector) {
        if (isSeparator(entry)) {
            editSeparator(entry, sector);
        } else if (entry.custom) {
            editLink(entry, sector);
        } else {
            editNode(entry, sector);
        }
    }

    // "Reset to GLPI default": the dialog fields of a section or entry of GLPI back to GLPI's name,
    // icon and options (applied with "Apply"; the position does not change).
    field('mm-f-reset-default').addEventListener('click', () => {
        // Already GLPI's: a short message (else the button would seem to do nothing)
        const isDefault = field('mm-f-label').value === '' && field('mm-f-translations').children.length === 0 && field('mm-f-icon').value === ''
            && !field('mm-f-collapse').checked && !field('mm-f-noheader').checked && !field('mm-f-hidemenus').checked && !field('mm-f-nofooter').checked && field('mm-f-url').value === ''
            && field('mm-f-target-self').checked && !field('mm-f-count').checked && field('mm-f-help-target-self').checked && !field('mm-f-color-on').checked;
        notify(isDefault ? t.reset_default_nothing : t.reset_default_done, 'info');
        if (isDefault) {
            return;
        }
        field('mm-f-label').value = '';
        field('mm-f-translations').replaceChildren();
        iconBeforeDefault = '';
        setIcon('');
        field('mm-f-collapse').checked = false;
        field('mm-f-noheader').checked = false;
        field('mm-f-hidemenus').checked = false;
        field('mm-f-nofooter').checked = false;
        field('mm-f-url').value = '';
        field('mm-f-target-self').checked = true;
        field('mm-f-count').checked = false;
        field('mm-f-help-target-self').checked = true;
        field('mm-f-help-bar').checked = true;
        field('mm-f-color-on').checked = false;
        field('mm-f-color').classList.add('mm-inactive');
        updateDialogParts();
    });

    // The colour field: choosing a colour switches the own colour on, the switch greys it out
    field('mm-f-color').addEventListener('input', () => {
        field('mm-f-color-on').checked = true;
        field('mm-f-color').classList.remove('mm-inactive');
    });
    field('mm-f-color-on').addEventListener('change', () => field('mm-f-color').classList.toggle('mm-inactive', !field('mm-f-color-on').checked));

    // ---------------------------------------------------------------- "Set properties…"
    // Multiple selection: a few common properties for all chosen entries at once – how they open,
    // profiles, groups (Pro), the period (Pro), the mark, the text colour, removing keyboard
    // shortcuts. Each is "Leave as is" until it is chosen, and is applied only to the entries it
    // applies to, by the rules of the edit dialog (nodeRules(), targetChoices(), pageOptionsApply(),
    // checkPeriod()); the others are skipped and counted. One change for undo and saving. While the
    // Pro functions are switched off their parts are locked (the server keeps them anyway).
    const bulkDialogElement = document.getElementById('mm-bulk-dialog');
    const bulkDialog = bulkDialogElement && window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(bulkDialogElement) : null;
    // The modes of the properties ("" = leave as is) and the parts each one shows while chosen
    const BULK_MODE_PARTS = {
        'mm-b-color-mode': ['mm-b-color'],
        'mm-b-profiles-mode': ['mm-b-profiles'],
        'mm-b-groups-mode': ['mm-b-groups', 'mm-b-groups-filter'],
        'mm-b-period-mode': ['mm-b-from', 'mm-b-until'],
        'mm-b-tag-mode': ['mm-b-tag', 'mm-b-tag-until'],
    };

    /** The rules of the edit dialog for an entry in $sector (see nodeRules()). */
    function entryRules(entry, sector) {
        return nodeRules(entry, sector, !!entry.custom && !isSeparator(entry));
    }

    /**
     * A list of ids (profiles, groups) changed by $mode: "add" the chosen ones, "remove" them, or
     * "replace" the list by them; sorted, each once.
     */
    function combineChoices(list, chosen, mode) {
        let result = list || [];
        if (mode === 'add') {
            result = result.concat(chosen);
        } else if (mode === 'remove') {
            result = result.filter((id) => !chosen.includes(id));
        } else if (mode === 'replace') {
            result = chosen;
        }
        return Array.from(new Set(result)).sort((a, b) => a - b);
    }

    /** The fields of a property shown and usable only while it is not "Leave as is". */
    function updateBulkParts() {
        Object.entries(BULK_MODE_PARTS).forEach(([mode, parts]) => {
            const active = field(mode).value !== '' && !field(mode).disabled;
            parts.forEach((id) => {
                const part = field(id);
                if (part.matches('input')) {
                    part.disabled = !active;
                    // (with GLPI's date picker the field shown is another one)
                    if (part._flatpickr && part._flatpickr.altInput) {
                        part._flatpickr.altInput.disabled = !active;
                    }
                } else {
                    smoothToggle(part, !active);
                }
            });
        });
    }

    /** Fills and opens the dialog for the chosen entries. */
    function bulkProperties() {
        const chosen = selectedEntries();
        if (chosen.length === 0 || !bulkDialogElement) {
            return;
        }
        const rules = chosen.map(({sector, entry}) => entryRules(entry, sector));
        // Whether at least one chosen entry can take a property (else its part is not shown)
        const any = (test) => chosen.some(({entry}, index) => test(rules[index], entry));
        field('mm-b-intro').textContent = plural(t.bulk_props_intro, chosen.length).replace('%d', String(chosen.length));
        smoothToggle(field('mm-b-error'), true);
        Object.keys(BULK_MODE_PARTS).forEach((mode) => {
            field(mode).value = '';
        });
        field('mm-b-target').value = '';
        field('mm-b-shortcut-clear').checked = false;
        field('mm-b-tag').value = '';
        field('mm-b-color').value = '#206bc4';
        initDatePicker('mm-b-from');
        initDatePicker('mm-b-until');
        initDatePicker('mm-b-tag-until');
        ['mm-b-from', 'mm-b-until', 'mm-b-tag-until'].forEach((id) => setDateField(field(id), ''));
        fillCheckboxes(field('mm-b-profiles'), profiles, [], 'mm-b-profile-');
        fillCheckboxes(field('mm-b-groups'), groups, [], 'mm-b-group-');
        field('mm-b-groups-filter').value = '';
        field('mm-b-groups-filter').classList.toggle('d-none', Object.keys(groups).length <= 8);
        const canEmbed = any((rule, entry) => targetChoices(rule, entry.url || '', !!entry.text).includes('embed'));
        smoothToggle(field('mm-b-target-part'), !any((rule, entry) => targetChoices(rule, entry.url || '', !!entry.text).length > 0));
        // Embedding: only if a chosen entry can be embedded, never while the Pro functions are off
        const embed = field('mm-b-target').querySelector('option[value="embed"]');
        embed.disabled = !canEmbed || proFrozen;
        smoothToggle(field('mm-b-profiles-part'), !any((rule) => rule.profiles));
        smoothToggle(field('mm-b-groups-part'), !any((rule) => rule.groups));
        smoothToggle(field('mm-b-period-part'), !any((rule) => rule.period));
        smoothToggle(field('mm-b-tag-part'), !any((rule) => rule.hasExtras));
        // Removing shortcuts only if a chosen entry has one
        smoothToggle(field('mm-b-shortcut-part'), !any((rule, entry) => rule.hasExtras && !!entry.shortcut));
        lockProParts(bulkDialogElement);
        updateBulkParts();
        if (bulkDialog) {
            bulkDialog.show();
        }
    }

    /** Shows a message in the dialog (and marks the field). */
    function bulkError(message, input) {
        const box = field('mm-b-error');
        box.textContent = message;
        smoothToggle(box, message === '');
        if (input) {
            const shown = (input._flatpickr && input._flatpickr.altInput) || input;
            shown.classList.add('is-invalid');
            shown.addEventListener('input', () => shown.classList.remove('is-invalid'), {once: true});
            shown.addEventListener('change', () => shown.classList.remove('is-invalid'), {once: true});
            shown.focus();
        }
    }

    /**
     * Applies the chosen properties to the chosen entries (checked first: nothing is changed on an
     * error) and says how many entries were changed, were so already, or were skipped and why.
     */
    function applyBulkProperties() {
        const chosen = selectedEntries();
        const mode = (id) => (field(id).disabled || isHidden(field(id).closest('[id$="-part"]')) ? '' : field(id).value);
        const target = mode('mm-b-target');
        const colorMode = mode('mm-b-color-mode');
        const profilesMode = mode('mm-b-profiles-mode');
        const groupsMode = proFrozen ? '' : mode('mm-b-groups-mode');
        const periodMode = proFrozen ? '' : mode('mm-b-period-mode');
        const tagMode = mode('mm-b-tag-mode');
        const clearShortcut = field('mm-b-shortcut-clear').checked && !isHidden(field('mm-b-shortcut-part'));
        if (!target && !colorMode && !profilesMode && !groupsMode && !periodMode && !tagMode && !clearShortcut) {
            bulkError(t.bulk_props_nothing);
            return false;
        }
        // The checks of the edit dialog (see checkPeriod()), before anything is changed
        let period = {from: '', until: ''};
        if (periodMode === 'set') {
            period = checkPeriod(field('mm-b-from').value, field('mm-b-until').value);
            if (period.error) {
                bulkError(period.error, field('mm-b-until'));
                return false;
            }
        }
        const tag = field('mm-b-tag').value.trim();
        if (tagMode === 'set' && tag === '') {
            bulkError(t.bulk_props_tag_required, field('mm-b-tag'));
            return false;
        }
        const chosenProfiles = checkedChoices(field('mm-b-profiles'));
        const chosenGroups = checkedChoices(field('mm-b-groups'));
        if ((profilesMode && profilesMode !== 'replace' && chosenProfiles.length === 0) || (groupsMode && groupsMode !== 'replace' && chosenGroups.length === 0)) {
            bulkError(t.bulk_props_choose);
            return false;
        }

        let changed = 0;
        let unchanged = 0;
        // Reason => number of entries skipped for it
        const skipped = new Map();
        chosen.forEach(({sector, entry}) => {
            const rules = entryRules(entry, sector);
            const before = JSON.stringify(entry);
            let possible = false;
            const choices = targetChoices(rules, entry.url || '', !!entry.text);
            // (an embedded website stays one while the Pro functions are switched off)
            if (target && choices.includes(target) && !(proFrozen && entry.custom && entry.target === 'embed')) {
                possible = true;
                entry.target = target;
                // Page options only where they apply (as applyPageOptions() of the dialog)
                if (!pageOptionsApply(rules, entry.url || '', target, !!entry.text)) {
                    entry.collapse = false;
                    entry.noheader = false;
                    entry.hidemenus = false;
                    delete entry.nofooter;
                }
            }
            if (colorMode && rules.hasColor) {
                possible = true;
                setLimit(entry, 'color', colorMode === 'set' ? field('mm-b-color').value.toLowerCase() : '');
            }
            if (profilesMode && rules.profiles) {
                possible = true;
                entry.profiles = combineChoices(entry.profiles, chosenProfiles, profilesMode);
                // Profiles chosen again: the mark of profiles not found on import has done its job
                if (entry.profiles.length > 0) {
                    delete entry.lost_profiles;
                }
            }
            if (groupsMode && rules.groups) {
                possible = true;
                setLimit(entry, 'groups', combineChoices(entry.groups, chosenGroups, groupsMode));
            }
            if (periodMode && rules.period) {
                possible = true;
                setLimit(entry, 'from', period.from);
                setLimit(entry, 'until', period.until);
            }
            if (tagMode && rules.hasExtras) {
                possible = true;
                setLimit(entry, 'tag', tagMode === 'set' ? tag : '');
                // The day only with a mark
                setLimit(entry, 'tag_until', tagMode === 'set' ? field('mm-b-tag-until').value : '');
            }
            if (clearShortcut && rules.hasExtras) {
                possible = true;
                setLimit(entry, 'shortcut', '');
            }
            if (!possible) {
                const reason = !entry.custom ? t.bulk_skip_glpi : (isSeparator(entry) ? t.bulk_skip_separator : t.bulk_skip_other);
                skipped.set(reason, (skipped.get(reason) || 0) + 1);
            } else if (JSON.stringify(entry) !== before) {
                changed++;
            } else {
                unchanged++;
            }
        });
        let message = t.bulk_props_changed.replace('%d', String(changed));
        if (unchanged > 0) {
            message += ', ' + t.bulk_props_unchanged.replace('%d', String(unchanged));
        }
        const skippedCount = Array.from(skipped.values()).reduce((sum, count) => sum + count, 0);
        if (skippedCount > 0) {
            message += ', ' + t.bulk_props_skipped.replace('%1$d', String(skippedCount)).replace('%2$s', Array.from(skipped.keys()).join('; '));
        }
        if (bulkDialog) {
            bulkDialog.hide();
        }
        if (changed > 0) {
            markDirty();
            render();
            updateBulkBar();
        }
        notify(message, 'info');
        announce(message);
        return true;
    }

    if (bulkDialogElement) {
        Object.keys(BULK_MODE_PARTS).forEach((mode) => field(mode).addEventListener('change', () => {
            updateBulkParts();
            smoothToggle(field('mm-b-error'), true);
        }));
        field('mm-b-apply').addEventListener('click', applyBulkProperties);
        // The filter above a long list of groups (as in the edit dialog)
        field('mm-b-groups-filter').addEventListener('input', () => {
            const text = field('mm-b-groups-filter').value.trim().toLowerCase();
            field('mm-b-groups').querySelectorAll('.form-check').forEach((choice) => {
                choice.classList.toggle('d-none', text !== '' && !choice.dataset.mmName.includes(text));
            });
        });
    }

    // Position of a new section chosen last ("start", "end" or "after:<id of a section>"), in the browser
    const positionKey = 'menumanager.newSectorPosition';

    /**
     * Fills the choice where a new section is added: at the top, after each section of the menu,
     * at the end. The choice made last is selected again (if that section is still there).
     */
    function fillPositions() {
        const select = field('mm-f-position');
        select.replaceChildren(el('option', {value: 'start', text: t.position_start}));
        sectors.forEach((sector) => select.append(el('option', {value: 'after:' + sector.id, text: t.position_after.replace('%s', nameOf(sector))})));
        select.append(el('option', {value: 'end', text: t.position_end}));
        const last = readStorage(positionKey)[0];
        select.value = typeof last === 'string' && Array.from(select.options).some((option) => option.value === last) ? last : 'end';
    }

    // Not there in read-only mode
    onElement('mm-add-sector', 'click', () => {
        const sector = {id: newId(), custom: true, hidden: false, label: '', labels: {}, icon: '', title: '', nicon: '', entries: [], profiles: []};
        onApply = () => {
            if (!applyCommon(sector, true)) {
                return false;
            }
            applySectorDisplay(sector);
            // Where it was chosen: at the top, after a section ("after:<id>"), else at the end
            const position = field('mm-f-position').value;
            const after = position.startsWith('after:') ? sectors.findIndex((other) => other.id === position.substring(6)) : -1;
            if (position === 'start') {
                sectors.unshift(sector);
            } else if (after >= 0) {
                sectors.splice(after + 1, 0, sector);
            } else {
                sectors.push(sector);
            }
            writeStorage(positionKey, [position]);
            return true;
        };
        openDialog(sector, {title: t.new_sector, entrySector: null, isLink: false, newSector: true});
    });

    // ---------------------------------------------------------------- preview

    // "Preview": the menu as a profile sees it with the layout of the editor, also unsaved changes
    // (rendered by the server with the menu of that profile, see ConfigController::preview()).
    const previewElement = document.getElementById('mm-preview');
    const preview = previewElement && window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(previewElement) : null;
    const previewProfile = field('mm-preview-profile');

    /** Headers of GLPI's AJAX requests: GLPI 11 checks the CSRF token of the page (GLPI 12 the origin). */
    function ajaxHeaders() {
        const headers = {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'};
        const token = document.querySelector('meta[property="glpi:csrf_token"]');
        if (token && token.content) {
            headers['X-Glpi-Csrf-Token'] = token.content;
        }
        return headers;
    }

    /**
     * Shows the menu of the preview as it looks (result.glpi / result.panel, see
     * Appearance::look()). Sections marked for the extra menu ("panel") are shown in a second
     * column on the side of the extra menu.
     */
    function renderPreview(result) {
        const allSectors = result.sectors || [];
        // The favorites or "Recently viewed" placed in the footer by the user (personal settings): at
        // the start of the footer, as favorites.js puts them there; without a footer in the preview
        // they stay in GLPI's menu
        const quickFooter = allSectors.filter((sector) => sector.quick === 'footer');
        if (quickFooter.length > 0 && result.footer && Array.isArray(result.footer.items)) {
            result.footer.items = quickFooter.map((sector) => ({kind: 'section', key: sector.key, title: sector.title, icon: sector.icon, color: sector.color})).concat(result.footer.items);
        } else {
            quickFooter.forEach((sector) => {
                sector.footer = false;
            });
        }
        const footerBox = previewFooter(result.footer, result.footer_look || {}, allSectors);
        // Sections of the footer, the header and the user menu are shown there, not in the menus
        const sectorList = allSectors.filter((sector) => !sector.footer && !sector.header && !sector.usermenu);
        const headerBox = previewFooter(result.header, result.header_look || {}, allSectors, true);
        // The extra menu shows its sections also if they are in one of those as well
        const panelSectors = allSectors.filter((sector) => sector.panel);
        const target = field('mm-preview-menu');
        smoothToggle(field('mm-preview-panel-hint'), panelSectors.length === 0);
        // Wide: the menus and the user menu side by side
        field('mm-preview').querySelector('.modal-dialog').classList.add('modal-xl');
        const panel = result.panel || {};
        // Side of GLPI's menu: the arrow of "Collapse menu" points to it, the extra menu is opposite
        const glpiSide = panel.side === 'left' ? 'right' : 'left';
        // The user menu between the two menus; with GLPI's menu only, on its right
        const userBox = previewUserMenu(result.usermenu || [], result.usermenu_look || {}, allSectors.filter((sector) => sector.usermenu));
        const editorIcon = result.editor_icon || '';
        target.className = 'mm-preview-menus';
        if (panelSectors.length === 0) {
            // GLPI's menu on its side of the window ("Position of the menu" in the appearance): on the
            // right, the user menu comes first
            const glpiBox = previewBox(result.glpi || {}, sectorList, t.preview_glpi, glpiSide, editorIcon);
            target.replaceChildren(...(glpiSide === 'right' ? [userBox, glpiBox] : [glpiBox, userBox]));
        } else {
            const glpiBox = previewBox(result.glpi || {}, sectorList.filter((sector) => !sector.panel), t.preview_glpi, glpiSide, editorIcon);
            const panelBox = previewBox(panel, panelSectors, t.preview_panel, panel.side || 'right', editorIcon);
            panelBox.classList.add('mm-preview-panel');
            target.replaceChildren(...(panel.side === 'left' ? [panelBox, userBox, glpiBox] : [glpiBox, userBox, panelBox]));
        }
        target.style.setProperty('--mm-pv-columns', panelSectors.length === 0 ? '2' : '3');
        // The header above the menus, the footer below them (the whole width)
        if (headerBox) {
            target.prepend(headerBox);
        }
        if (footerBox) {
            target.append(footerBox);
        }
    }

    /**
     * The footer in the preview (see Footer::preview()): a bar in its look (colour, image, font size,
     * height) with the links next to each other, aligned as set; a section of the menu as a button
     * listing its entries in its tooltip. Null without a footer. $header: the header (see
     * Header::preview()) – its sections open downwards, the parts of GLPI's top bar as named boxes,
     * and the note that GLPI's top bar is hidden.
     */
    function previewFooter(footer, look, sectorList, header = false) {
        if (!footer || !Array.isArray(footer.items)) {
            return null;
        }
        const list = el('ul', {class: 'list-unstyled mb-0 mm-pv-footer-list mm-pv-footer-' + (footer.align || 'spread')});
        footer.items.forEach((item) => {
            if (item.kind === 'separator') {
                list.append(el('li', {class: item.title ? 'mm-pv-footer-heading' : 'mm-pv-footer-line', text: item.title || '', style: item.color ? 'color: ' + item.color : null}));
                return;
            }
            if (WIDGETS[item.kind]) {
                // (breadcrumbs with "icon only": the name of the part as tooltip instead of its text; the
                // search with "opens with a click" (header): only its magnifier, as on the pages)
                const iconOnlyWidget = item.icon_only || (header && item.kind === 'search' && footer.search_expand);
                list.append(el('li', {class: 'mm-pv-footer-item mm-pv-widget' + (iconOnlyWidget ? ' mm-pv-icon-only' : ''), title: iconOnlyWidget ? t['header_widget_' + item.kind] : null}, [
                    el('i', {class: 'mm-pv-icon ' + WIDGETS[item.kind], 'aria-hidden': 'true'}),
                    iconOnlyWidget ? null : el('span', {text: t['header_widget_' + item.kind]}),
                ]));
                return;
            }
            const section = item.kind === 'section' ? sectorList.find((sector) => sector.key === item.key) : null;
            const entryNames = section ? section.entries.filter((entry) => !entry.separator).map((entry) => entry.title).join(', ') : '';
            // Option "Icon only" (header and footer): the name moves into the tooltip
            const iconOnly = item.icon_only && item.icon;
            list.append(el('li', {
                class: 'mm-pv-footer-item' + (iconOnly ? ' mm-pv-icon-only' : ''),
                // Own text colour of the link or section (also unsaved)
                style: item.color ? 'color: ' + item.color : null,
                // A section: its entries as the tooltip (they open upwards on the pages); a link: its
                // description (tooltip on the pages)
                title: iconOnly ? item.title + (entryNames ? ': ' + entryNames : '') + (item.description ? ' – ' + item.description : '') : (entryNames || item.description || null),
            }, [
                item.icon ? el('i', {class: 'mm-pv-icon ' + item.icon, 'aria-hidden': 'true'}) : null,
                iconOnly ? null : el('span', {text: item.title}),
                item.newtab ? el('i', {class: 'ti ti-external-link mm-pv-newtab', title: t.badge_newtab}) : null,
                item.qr ? el('i', {class: 'ti ti-qrcode mm-pv-newtab', title: t.prop_qr || ''}) : null,
                section ? el('i', {class: header ? 'ti ti-chevron-down' : 'ti ti-chevron-up', 'aria-hidden': 'true'}) : null,
            ]));
        });
        const caption = (header ? t.header : t.footer) + (footer.fixed ? ' – ' + t.footer_fixed : '') + (header && footer.hide_glpi ? ' – ' + t.header_glpi_hidden : '') + (footer.full ? ' – ' + t.header_full : '')
            // Its height (set in the appearance; the bar grows when its links wrap)
            + ' (' + (look.height || (header ? 48 : 40)) + ' px)';
        const box = el('div', {class: 'mm-preview-footer' + (header ? ' mm-preview-header' : '')}, [
            el('div', {class: 'mm-pv-caption', text: caption}),
            list,
        ]);
        if (look.bg) {
            box.style.backgroundColor = look.bg;
            box.style.color = look.fg;
        }
        if (look.image) {
            const layer = 'color-mix(in srgb, ' + (look.veil_bg && !/^var\(--mm-(footer|header)-bg\)$/.test(look.veil_bg) ? look.veil_bg : (look.bg || (header ? '#ffffff' : '#e9ecef'))) + ' ' + Number(look.veil || 0) + '%, transparent)';
            box.style.backgroundImage = 'linear-gradient(' + layer + ', ' + layer + '), url("' + look.image.replace(/["\\]/g, '\\$&') + '")';
            box.style.backgroundSize = 'cover';
            box.style.backgroundPosition = 'center';
        }
        if (look.font) {
            list.style.fontSize = look.font + 'px';
        }
        list.style.minHeight = (look.height || (header ? 48 : 40)) + 'px';
        return box;
    }

    /**
     * The user menu in the preview (top right of GLPI): a light box like GLPI's dropdown, with the
     * entries shown, separators and headings.
     */
    function previewUserMenu(items, look, sections) {
        const list = el('ul', {class: 'list-unstyled mb-0'});
        // Sections of the main menu shown in the user menu: at its end, with their name as heading
        (sections || []).forEach((section) => {
            items = items.concat([{kind: 'separator', title: ''}, {kind: 'separator', title: section.title}],
                section.entries.filter((entry) => !entry.separator).map((entry) => ({kind: 'entry', title: entry.title, icon: entry.icon, newtab: entry.newtab, color: entry.color})));
        });
        items.forEach((item) => {
            // (own text colour of the entry or heading, also unsaved)
            const style = item.color ? 'color: ' + item.color : null;
            if (item.kind === 'separator') {
                list.append(el('li', {class: item.title ? 'mm-pv-um-heading' : 'mm-pv-um-line', text: item.title || '', style: style}));
                return;
            }
            list.append(el('li', {class: 'mm-pv-um-entry', style: style, title: item.description || null}, [
                el('i', {class: 'mm-pv-icon ' + item.icon, 'aria-hidden': 'true'}),
                el('span', {text: item.title}),
                item.newtab ? el('i', {class: 'ti ti-external-link mm-pv-newtab', title: t.badge_newtab}) : null,
            ]));
        });
        const box = el('div', {class: 'mm-preview-usermenu'}, [el('div', {class: 'mm-pv-caption', text: t.user_menu}), list]);
        // Its look (Appearance::userLook(), "like GLPI's menu" resolved): colour (text colour
        // following), background image under the share of its veil colour, font size
        const colour = look.bg || '';
        if (colour) {
            box.style.backgroundColor = colour;
            box.style.color = look.fg;
        }
        if (look.image) {
            const layer = 'color-mix(in srgb, ' + (look.veil_bg || colour || 'var(--tblr-bg-surface, #fff)') + ' ' + Number(look.veil || 0) + '%, transparent)';
            box.style.backgroundImage = 'linear-gradient(' + layer + ', ' + layer + '), url("' + look.image.replace(/["\\]/g, '\\$&') + '")';
            box.style.backgroundSize = 'cover';
            box.style.backgroundPosition = 'center';
        }
        if (look.font) {
            list.style.fontSize = look.font + 'px';
        }
        return box;
    }

    /**
     * One menu of the preview: caption, logo, "Find menu", the sections, "Collapse menu" – in its
     * colours, with its background image and font size ($look). $side: side of the window the
     * menu is on (the arrow of "Collapse menu" points there and stands on that side of the text).
     */
    function previewBox(look, sectorList, caption, side, editorIcon) {
        const colour = look.bg || shownMenuColor();
        const box = el('div', {class: 'mm-preview-menu'}, [
            caption ? el('div', {class: 'mm-pv-caption', text: caption}) : null,
            look.logo ? el('div', {class: 'mm-pv-logo'}, [el('img', {src: look.logo === 'palette' ? glpiLogo(colour) : look.logo, alt: ''})]) : null,
            look.find ? el('div', {class: 'mm-pv-find'}, [el('i', {class: 'ti ti-arrow-big-right', 'aria-hidden': 'true'}), el('span', {text: t.find_menu})]) : null,
            previewList(sectorList),
            // "Collapse menu" with the symbol of the editor behind its text (mirrored on the right, as
            // in the menu); the symbol also when the button is hidden
            look.collapse || editorIcon ? el('div', {class: 'mm-pv-collapse' + (side === 'right' ? ' mm-pv-collapse-end' : '')}, [
                look.collapse ? el('i', {class: 'fa-solid ' + (side === 'right' ? 'fa-angles-right' : 'fa-angles-left'), 'aria-hidden': 'true'}) : null,
                look.collapse ? el('span', {text: t.collapse_menu}) : null,
                editorIcon ? el('i', {class: editorIcon + ' mm-pv-editor', title: t.menu_manager || '', 'aria-hidden': 'true'}) : null,
            ]) : null,
        ]);
        if (look.bg) {
            box.style.backgroundColor = look.bg;
            box.style.color = look.fg;
        }
        // Scrollbars of the menu (own colours, narrow; else the automatic ones of menumanager.css)
        if (look.scroll) {
            box.style.scrollbarColor = look.scroll;
        }
        if (look.thin) {
            box.style.scrollbarWidth = 'thin';
        }
        if (look.image) {
            // The image under the share of the menu colour, as in the menu
            const layer = 'color-mix(in srgb, ' + (look.bg || 'var(--glpi-mainmenu-bg, #2f3f64)') + ' ' + Number(look.veil || 0) + '%, transparent)';
            box.style.backgroundImage = 'linear-gradient(' + layer + ', ' + layer + '), url("' + look.image.replace(/["\\]/g, '\\$&') + '")';
        }
        if (look.font) {
            box.style.setProperty('--mm-pv-font', look.font + 'px');
        }
        return box;
    }

    /**
     * GLPI's logo for a background colour: black on light colours, else white (as
     * Appearance::glpiLogoUrl(): relative luminance above 0.179).
     */
    function glpiLogo(colour) {
        const rgb = (colour.match(/[0-9a-f]{2}/gi) || ['2f', '3f', '64']).slice(0, 3).map((part) => parseInt(part, 16) / 255);
        // sRGB to linear light, then the luminance
        const [r, g, b] = rgb.map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
        const light = 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.179;
        return (data.root_doc || '') + '/pics/logos/logo-GLPI-100-' + (light ? 'black' : 'white') + '.png';
    }

    /** List of sections with their entries for the preview. */
    function previewList(sectorList) {
        const list = el('ul', {class: 'mm-pv-sectors list-unstyled mb-0'});
        for (const sector of sectorList) {
            const entries = el('ul', {class: 'list-unstyled mb-0'});
            for (const entry of sector.entries) {
                const kind = entry.separator ? (entry.heading ? 'mm-pv-heading' : 'mm-pv-line') : 'mm-pv-entry';
                // Own text colour of the entry ('' = the colour of the menu)
                // Its description as the tooltip, its mark (e.g. "New", while its period lasts) as a small
                // badge, its keyboard shortcut and a QR code symbol – as menumanager.js adds them on the pages
                entries.append(el('li', {class: kind, style: entry.color ? 'color: ' + entry.color : null, title: entry.description || null}, entry.separator ? [entry.title] : [
                    el('i', {class: 'mm-pv-icon ' + entry.icon, 'aria-hidden': 'true'}),
                    el('span', {text: entry.title}),
                    entry.tag ? el('span', {class: 'badge bg-red-lt mm-pv-badge mm-pv-tag', text: entry.tag}) : null,
                    entry.count ? el('span', {class: 'badge mm-pv-badge', title: t.badge_count, text: '#'}) : null,
                    entry.shortcut ? el('kbd', {class: 'mm-pv-shortcut', title: t.prop_shortcut || '', text: 'Alt+Shift+' + entry.shortcut.toUpperCase()}) : null,
                    entry.qr ? el('i', {class: 'ti ti-qrcode mm-pv-newtab', title: t.prop_qr || ''}) : null,
                    entry.newtab ? el('i', {class: 'ti ti-external-link mm-pv-newtab', title: t.badge_newtab}) : null,
                ]));
            }
            list.append(el('li', {class: 'mm-pv-sector' + (sector.empty ? ' mm-pv-empty' : '')}, [
                el('div', {class: 'mm-pv-head', style: sector.color ? 'color: ' + sector.color : null}, [
                    el('i', {class: 'mm-pv-icon ' + sector.icon, 'aria-hidden': 'true'}),
                    el('span', {text: sector.title}),
                ]),
                sector.entries.length > 0 ? entries : null,
                // Own section without entries: not in GLPI's menu until it has some
                sector.empty ? el('div', {class: 'mm-pv-hint', text: t.preview_empty}) : null,
            ]));
        }
        return list;
    }

    // Number of the last request of the preview: an older answer arriving later (profile changed
    // quickly) is ignored, so the preview never shows the menu of another profile
    let previewRequest = 0;

    function loadPreview() {
        const request = ++previewRequest;
        smoothToggle(field('mm-preview-error'), true);
        const body = new URLSearchParams({
            scope: data.scope,
            // With the user menu, if the user may change it
            layout: layoutJson(),
            profiles_id: previewProfile.value || '0',
        });
        return window.fetch(data.preview_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: body})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                return response.json();
            })
            .then((result) => {
                if (request === previewRequest) {
                    renderPreview(result);
                }
            })
            .catch(() => {
                if (request === previewRequest) {
                    field('mm-preview-menu').replaceChildren();
                    smoothToggle(field('mm-preview-error'), false);
                }
            });
    }

    onElement('mm-preview-open', 'click', () => {
        const openButton = field('mm-preview-open');
        // Clicked again while loading: nothing more (one request, one dialog)
        if (openButton.disabled) {
            return;
        }
        // Choice of the profile: in the layouts for all profiles (the profiles of the interface)
        const choices = Object.entries(profiles);
        if (previewProfile.options.length === 0) {
            choices.forEach(([id, name]) => previewProfile.append(el('option', {value: id, text: name})));
            // First the user's own profile (the whole menu as they see it, with their favorites)
            if (profiles[data.current_profile]) {
                previewProfile.value = String(data.current_profile);
            }
        }
        smoothToggle(field('mm-preview-profile-part'), choices.length === 0);
        field('mm-preview-hint').textContent = data.scope === 'personal' ? t.preview_personal
            : (choices.length === 0 ? t.preview_profile : t.preview_shared);
        const done = busyButton(openButton);
        loadPreview().then(() => {
            if (preview) {
                preview.show();
            }
        }).finally(done);
    });
    previewProfile.addEventListener('change', loadPreview);

    // ---------------------------------------------------------------- settings

    // Settings of the editor for the logged-in user (Controller\SettingsController): what Enter
    // does in the dialog, where new sections go. Saved on the server, so they apply in every browser.
    const settingsElement = document.getElementById('mm-settings');
    const settingsDialog = settingsElement && window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(settingsElement) : null;
    // The place the settings were scrolled to, per tab, shown again when they open
    rememberDialogScroll(settingsElement, () => {
        const tab = settingsElement.querySelector('.mm-settings-tabs .nav-link.active');
        return tab ? tab.id : '';
    });

    /**
     * A section was marked for the extra menu: the settings shown in the editor say it is on (the
     * server switches it on when the layout is saved, see ConfigController::enablePanelForNewMarks()).
     */
    function markPanelOn() {
        if ((data.settings || {}).panel !== 'on') {
            data.settings = Object.assign({}, data.settings, {panel: 'on'});
        }
    }

    // Tab of the settings chosen last, shown again when the dialog is opened
    const settingsTabKey = 'menumanager.settingsTab';
    document.querySelectorAll('#mm-settings [data-bs-toggle="tab"]').forEach((tab) => tab.addEventListener('shown.bs.tab', () => writeStorage(settingsTabKey, [tab.id])));

    /**
     * The places of the favorites and "Recently viewed" (tab Personal) as far as the other settings
     * chosen now allow them: "Extra menu" is locked while the extra menu is switched off (a choice
     * of it stays, with the hint that the user menu takes its place then, as on the pages); the
     * place of "Recently viewed" is locked as a whole while nothing is recorded ("Record recently
     * viewed objects" off), with a hint why.
     */
    function updatePlaces() {
        const panelOff = !!field('mm-s-panel-off') && field('mm-s-panel-off').checked;
        ['favorites_place', 'recent_place'].forEach((name) => {
            const choice = field('mm-s-' + name + '-panel');
            if (choice) {
                choice.disabled = panelOff;
            }
            const hint = field('mm-s-' + name + '-panel-off');
            if (hint) {
                smoothToggle(hint, !(panelOff && !!choice && choice.checked));
            }
        });
        const recentOff = !!field('mm-s-recent-off') && field('mm-s-recent-off').checked;
        const part = field('mm-s-recent_place-part');
        if (part) {
            // (a disabled fieldset keeps the "?" in its legend usable)
            part.disabled = recentOff;
            smoothToggle(field('mm-s-recent_place-locked'), !recentOff);
        }
    }

    document.querySelectorAll('input[name="mm-s-panel"], input[name="mm-s-recent"], input[name="mm-s-favorites_place"], input[name="mm-s-recent_place"]').forEach((radio) => radio.addEventListener('change', updatePlaces));

    /** The extra menu is switched on in the personal settings (radio "On", as chosen now). */
    function panelOn() {
        return !!field('mm-s-panel-on') && field('mm-s-panel-on').checked;
    }

    /**
     * While the extra menu is off: its tab of the settings shows only "The extra menu is switched
     * off." with the button "Switch it on now" instead of its settings, and the user menu does not offer "Like the extra
     * menu" – except a choice stored already, so it is not lost.
     */
    function updatePanelAvailability() {
        const on = panelOn();
        if (field('mm-panel-off')) {
            // d-flex: message and button in one row (Bootstrap's d-none wins otherwise)
            smoothSwap(field(on ? 'mm-panel-off' : 'mm-appearance-panel'), field(on ? 'mm-appearance-panel' : 'mm-panel-off'));
            field('mm-panel-off').classList.toggle('d-flex', !on);
        }
        document.querySelectorAll('.mm-u-panel-only').forEach((element) => {
            const chosen = element.matches('option') ? element.selected : !!element.querySelector('input:checked');
            element.hidden = !on && !chosen;
        });
    }

    // "Switch it on now": the setting of the tab Personal (saved with the settings); the settings
    // of the extra menu show at once
    // Names of tabs in the texts of the settings (e.g. "Personal"): links showing that tab
    document.querySelectorAll('#mm-settings a[data-mm-tab]').forEach((link) => link.addEventListener('click', (event) => {
        event.preventDefault();
        const tab = field(link.dataset.mmTab);
        if (tab && window.bootstrap) {
            window.bootstrap.Tab.getOrCreateInstance(tab).show();
        }
    }));

    onElement('mm-panel-on-now', 'click', (event) => {
        event.preventDefault();
        field('mm-s-panel-on').checked = true;
        field('mm-s-panel-on').dispatchEvent(new Event('change'));
    });
    document.querySelectorAll('input[name="mm-s-panel"]').forEach((radio) => radio.addEventListener('change', updatePanelAvailability));

    // Switching the extra menu off while sections of this layout are marked for it: a warning that
    // they go back into GLPI's menu, to be confirmed ("Switch off") or cancelled (the extra menu
    // stays on). Unanswered, the settings are not saved.
    let panelOffPending = false;
    // Tab the settings open with once (pencil of a bar), instead of the tab chosen last
    let settingsStartTab = '';

    /**
     * Names of the sections of the layout shown in the extra menu: marked and not hidden (also those
     * shown in the user menu, the header or the footer as well, see MenuRenderer).
     */
    function panelSectionNames() {
        return sectors.filter((sector) => sector.panel && !sector.hidden).map(nameOf);
    }

    /**
     * Hint in the editor for windows from 992 px up to the width set for the extra menu, where it is
     * no column (see panel.css): shown while it is switched on and sections are marked for it. With
     * the help docked, the room left of it counts (see fitPanelColumn()), with a text of its own.
     */
    function panelWidthHint() {
        const hint = field('mm-panel-width-hint');
        if (hint) {
            const width = Number((data.settings || {}).panel_width) || 1400;
            const help = dockedHelpWidth();
            const medium = window.innerWidth >= 992 && window.innerWidth - help < width;
            const text = field('mm-panel-width-text');
            text.textContent = (help > 0 ? text.dataset.textDocked : text.dataset.text).replace('%d', width);
            smoothToggle(hint, !medium || (data.settings || {}).panel !== 'on' || panelSectionNames().length === 0);
        }
    }

    window.addEventListener('resize', panelWidthHint);

    function hidePanelOffWarning() {
        panelOffPending = false;
        if (field('mm-panel-off-warning')) {
            smoothToggle(field('mm-panel-off-warning'), true);
        }
    }

    /**
     * The favorites and "Recently viewed" placed in the extra menu as chosen in the form (tab
     * Personal, also not saved yet): their names for the warning when it is switched off. "Like the
     * favorites" follows the favorites; "Recently viewed" only while it is recorded.
     */
    function panelPersonalNames() {
        const checked = (id) => !!field(id) && field(id).checked;
        const favorites = checked('mm-s-favorites_place-panel');
        const recent = !checked('mm-s-recent-off')
            && (checked('mm-s-recent_place-panel') || (favorites && checked('mm-s-recent_place-favorites')));
        return [favorites ? t.panel_off_favorites : '', recent ? t.panel_off_recent : ''].filter(Boolean);
    }

    onElement('mm-s-panel-off', 'change', () => {
        const names = panelSectionNames();
        const personal = panelPersonalNames();
        if (!field('mm-s-panel-off').checked || (data.settings || {}).panel !== 'on' || (names.length === 0 && personal.length === 0) || !field('mm-panel-off-warning')) {
            return;
        }
        // The sections marked for the extra menu go back into GLPI's menu, the favorites and
        // "Recently viewed" placed there into the user menu (MenuHook::personalPlaces())
        field('mm-panel-off-text').textContent = [
            names.length > 0 ? t.panel_off_warning.replace('%s', names.join(', ')) : '',
            personal.length > 0 ? t.panel_off_personal.replace('%s', personal.join(', ')) : '',
        ].filter(Boolean).join(' ');
        smoothToggle(field('mm-panel-off-warning'), false);
        panelOffPending = true;
        field('mm-panel-off-ok').focus();
    });
    onElement('mm-panel-off-ok', 'click', hidePanelOffWarning);
    onElement('mm-panel-off-cancel', 'click', () => {
        hidePanelOffWarning();
        field('mm-s-panel-on').checked = true;
        field('mm-s-panel-on').dispatchEvent(new Event('change'));
    });

    // "Do not show again" at the hint about hiding: gone, also on the next pages (setting of the user)
    onElement('mm-hiding-hint-off', 'click', () => {
        window.fetch(data.settings_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({hiding_hint: 'hide'})})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                field('mm-hiding-hint').remove();
                // (the switch "Show hidden hints again" of the tab Expert is off now)
                data.settings = Object.assign(data.settings || {}, {hiding_hint: 'hide'});
            })
            .catch(() => notify(t.settings_failed, 'error'));
    });

    // "Hide Pro hints" (tab Expert) without a licence: locked, but a click says why (the switch does
    // not change; aria-disabled instead of disabled, so it can be clicked and focused)
    onElement('mm-s-hide_pro_hints', 'click', (event) => {
        if (event.currentTarget.classList.contains('mm-locked')) {
            event.preventDefault();
            // The reason (trial, ended, too many users) comes with the switch (Pro::hintsLock())
            notify(event.currentTarget.dataset.mmLockedReason || t.pro_hints_locked, 'info');
        }
    });

    onElement('mm-settings-open', 'click', () => {
        smoothToggle(field('mm-settings-error'), true);
        settingsElement.querySelectorAll('.mm-field-error').forEach((shown) => shown.remove());
        settingsElement.querySelectorAll('.is-invalid').forEach((marked) => marked.classList.remove('is-invalid'));
        for (const [name, value] of Object.entries(data.settings || {})) {
            const radio = field('mm-s-' + name + '-' + value);
            if (radio) {
                radio.checked = true;
            }
            // Switches ("on" / "off"), e.g. the menus hiding at the edge
            const box = field('mm-s-' + name);
            // (a locked switch keeps what the page shows: "Hide Pro hints" off while it cannot apply)
            if (box && box.type === 'checkbox' && !box.classList.contains('mm-locked')) {
                box.checked = value === 'on';
            }
        }
        // Places of the favorites and "Recently viewed" the user does not have (no footer, or no
        // sections marked for the extra menu: those choices are not offered then): shown in the user
        // menu, so that is what the choice shows (MenuHook::personalPlaces())
        ['favorites_place', 'recent_place'].forEach((name) => {
            if (!settingsElement.querySelector('input[name="mm-s-' + name + '"]:checked') && field('mm-s-' + name + '-usermenu')) {
                field('mm-s-' + name + '-usermenu').checked = true;
            }
        });
        updatePlaces();
        // "Show hidden hints again" (tab Expert): on while no hint is closed for good
        if (field('mm-s-hints-shown')) {
            field('mm-s-hints-shown').checked = (data.settings || {}).hiding_hint !== 'hide';
        }
        // Number of versions per layout (only shown with the right to change the layouts)
        if (field('mm-s-max_versions')) {
            field('mm-s-max_versions').value = (data.settings || {}).max_versions || '';
        }
        // Usage statistics (tab General, right to change the layouts)
        if (field('mm-s-stats')) {
            field('mm-s-stats').checked = !!data.stats_state.enabled;
            showStatsSince();
        }
        hidePanelOffWarning();
        pruneKeptAppearance();
        fillAppearance();
        // (every switch as stored: {} names no part)
        showAppearanceSource({});
        // The own CSS on the page again, now that the switch "Own appearance" is set (fillAppearance()
        // ran before it, and right after loading the page took the switch as off: its own CSS was gone
        // from the page until something was typed)
        if (ownCss) {
            showOwnCssLive(chosenOwnCss());
        }
        updatePanelAvailability();
        // The tab chosen last ("Options" or "Appearance", remembered in the browser)
        const lastTab = field(settingsStartTab || String(readStorage(settingsTabKey)[0] || ''));
        settingsStartTab = '';
        if (lastTab && lastTab.matches('[data-bs-toggle="tab"]') && window.bootstrap) {
            window.bootstrap.Tab.getOrCreateInstance(lastTab).show();
        }
        if (settingsDialog) {
            settingsDialog.show();
        }
    });

    // ---- Appearance of the layout (part of the settings dialog; see Appearance): put into the
    // layout and saved with it

    /** Background colour of the menu as the browser shows it now ("#rrggbb"). */
    function shownMenuColor() {
        const probe = el('div', {style: 'display:none;color:var(--glpi-mainmenu-bg)'});
        document.body.append(probe);
        const color = window.getComputedStyle(probe).color;
        probe.remove();
        // "rgb(47, 63, 100)" or "rgba(…)": the three numbers as a hexadecimal colour
        const parts = (color.match(/\d+(\.\d+)?/g) || []).slice(0, 3).map((value) => Math.round(Number(value)));
        return parts.length === 3 ? '#' + parts.map((value) => value.toString(16).padStart(2, '0')).join('') : '';
    }

    /**
     * The two menus in the settings: GLPI's menu (fields "mm-a-…") and the extra menu ("mm-p-…").
     * keys: names of the settings (see Appearance), url: address of the stored own logo,
     * bgImageUrl: address of the stored background image, bgFile: name of its upload,
     * bgModes: the background image is a mode ("none", "glpi", "custom") instead of on/off,
     * logoDefault: logo mode without a setting.
     */
    const appearanceMenus = [
        {prefix: 'a', part: 'glpi', logo: 'logo', bg: 'bg', font: 'font', find: 'find', collapse: 'collapse', file: 'logo', url: 'logo_url', logoDefault: 'default',
            bgImage: 'bg_image', bgVeil: 'bg_veil', bgImageUrl: 'bg_image_url', bgFile: 'bg_image_file', flyout: 'flyout'},
        {prefix: 'p', part: 'panel', logo: 'panel_logo', bg: 'panel_bg', font: 'panel_font', find: 'panel_find', collapse: 'panel_collapse', file: 'panel_logo', url: 'panel_logo_url', logoDefault: 'glpi',
            bgImage: 'panel_bg_image', bgVeil: 'panel_bg_veil', bgImageUrl: 'panel_bg_image_url', bgFile: 'panel_bg_image_file', bgModes: true, flyout: 'panel_flyout'},
    ];
    const menuField = (menu, name) => field('mm-' + menu.prefix + '-' + name);

    /** Parts of the appearance with their own switch "Own appearance for this layout" (as Appearance::PARTS). */
    const APPEARANCE_PARTS = ['glpi', 'user', 'panel', 'header', 'footer', 'css'];

    /**
     * The part a setting belongs to (as Appearance::partOf()): "css", else the word before the
     * first "_" if it names a menu ("panel_bg" → "panel"), else GLPI's menu ("bg_image", "logo", …).
     */
    function appearancePartOf(key) {
        if (key === 'css') {
            return 'css';
        }
        const prefix = key.split('_')[0];
        return ['user', 'panel', 'header', 'footer'].includes(prefix) ? prefix : 'glpi';
    }

    /** The parts the stored appearance of the layout ($settings) takes from the next level (all without one). */
    function inheritedPartsOf(settings) {
        return settings ? (Array.isArray(settings.inherit) ? settings.inherit : []) : APPEARANCE_PARTS.slice();
    }

    /**
     * The settings shown: the own appearance of the layout, its inherited parts (or all of it)
     * from the one of the next level.
     */
    function shownAppearance() {
        const inherited = data.appearance_inherited || {};
        if (!appearance) {
            return inherited;
        }
        const inheritedParts = inheritedPartsOf(appearance);
        const shown = Object.assign({}, inherited);
        Object.keys(appearance).forEach((key) => {
            if (key !== 'inherit' && !inheritedParts.includes(appearancePartOf(key))) {
                shown[key] = appearance[key];
            }
        });
        return shown;
    }

    /** Address of a file of the image store ('' without a name). */
    function imageSrc(name) {
        return name ? data.image_url + encodeURIComponent(name) : '';
    }

    /** The switch "Own appearance for this layout" of a part (null if its tab is not shown). */
    function ownSwitch(part) {
        return document.querySelector('.mm-own-appearance[data-mm-appearance-part="' + part + '"]');
    }

    /**
     * Whether a part of the appearance is own: its switch is on – a part without a switch (the own
     * CSS without the tab "Expert") as stored (the server keeps it so, see
     * ConfigController::keepOwnCss()).
     */
    function ownPartChosen(part) {
        const own = ownSwitch(part);
        return own ? own.checked : !inheritedPartsOf(appearance).includes(part);
    }

    /**
     * The switches "Own appearance" of the parts ($own: part => on; missing ones as stored) and what
     * they mean: on, the fields of the part are shown and can be changed; off, they are hidden –
     * below the switch only where the appearance of this part comes from. One part never changes
     * another.
     */
    function showAppearanceSource(own) {
        const stored = inheritedPartsOf(appearance);
        document.querySelectorAll('.mm-own-appearance').forEach((switcher) => {
            const part = switcher.dataset.mmAppearancePart;
            if (own) {
                switcher.checked = part in own ? !!own[part] : !stored.includes(part);
            }
        });
        // Off: the settings of the part are not shown at all (and stay locked: nothing of them is taken)
        document.querySelectorAll('.mm-appearance-fields').forEach((fields) => {
            const on = ownPartChosen(fields.dataset.mmAppearancePart);
            fields.disabled = !on;
            smoothToggle(fields, !on);
        });
        // The level each part comes from without an own one: '' (GLPI), "all", "profile", "personal"
        const levels = data.appearance_from_parts || {};
        document.querySelectorAll('.mm-appearance-source').forEach((hint) => {
            const part = hint.dataset.mmAppearancePart;
            const level = (part in levels ? levels[part] : data.appearance_from) || 'none';
            hint.textContent = ownPartChosen(part) ? (t['appearance_own_' + level] || t.appearance_own_none) : (t['appearance_from_' + level] || t.appearance_from_none);
        });
    }

    // Own values of the parts switched off in the dialog (part => its settings), to bring them back
    // when the part is switched on again (until the page is loaded again; saved ones come back from
    // the stored appearance, see keptValuesOf())
    const keptAppearance = {};

    /** The settings of one part of the appearance ($part, Appearance::PARTS) out of $settings. */
    function partValues(settings, part) {
        const values = {};
        Object.keys(settings || {}).forEach((key) => {
            if (key !== 'inherit' && appearancePartOf(key) === part) {
                values[key] = settings[key];
            }
        });
        return values;
    }

    /**
     * The own values of a part that is switched off, to bring back: the ones kept in this dialog,
     * else the stored ones of the layout (the server keeps them, see Appearance::sanitize()). Null
     * without: no own appearance, or a layout saved before they were kept (its values are all GLPI's,
     * data.appearance_defaults) – the part then starts from the inherited appearance, as before.
     */
    function keptValuesOf(part) {
        if (keptAppearance[part]) {
            return keptAppearance[part];
        }
        if (!appearance || !inheritedPartsOf(appearance).includes(part)) {
            return null;
        }
        const stored = partValues(appearance, part);
        const defaults = data.appearance_defaults || {};
        // (compared as JSON: the own CSS is an object, an empty one comes as [] from the server)
        const onlyDefaults = Object.keys(stored).every((key) => JSON.stringify(stored[key]) === JSON.stringify(defaults[key]));
        return onlyDefaults ? null : stored;
    }

    /**
     * When the dialog opens: values kept in an earlier opening count only where the stored layout
     * has none of its own for that part (e.g. every part switched off: no own appearance is stored,
     * so nothing is kept there). A part that is own, or stored with kept values, starts from those.
     */
    function pruneKeptAppearance() {
        Object.keys(keptAppearance).forEach((part) => {
            const kept = keptAppearance[part];
            delete keptAppearance[part];
            if (!keptValuesOf(part) && !(appearance && !inheritedPartsOf(appearance).includes(part))) {
                keptAppearance[part] = kept;
            }
        });
    }

    // Switched off: the own values of the part are kept (and saved with the layout, not applied), the
    // inherited appearance of this part only is shown. Switched on: its own values come back; without
    // kept ones the fields keep what they show (the inherited appearance) as the start of its own one
    document.querySelectorAll('.mm-own-appearance').forEach((switcher) => switcher.addEventListener('change', () => {
        const part = switcher.dataset.mmAppearancePart;
        if (!switcher.checked) {
            keptAppearance[part] = partValues(collectAppearance(), part);
            fillAppearance(data.appearance_inherited || {}, [part]);
        } else {
            const kept = keptValuesOf(part);
            if (kept) {
                fillAppearance(Object.assign({}, shownAppearance(), kept), [part]);
            }
            delete keptAppearance[part];
        }
        showAppearanceSource();
    }));

    /** Colour of the menus next to the folded menu chosen: "menu", "glpi" or "custom". */
    function selectedFlyoutMode(menu) {
        const checked = document.querySelector('input[name="mm-' + menu.prefix + '-flyout"]:checked');
        return checked ? checked.value : 'menu';
    }

    /**
     * Background image chosen for a menu: "none", "custom" (own image) or – extra menu only –
     * "glpi" (the one of GLPI's menu).
     */
    function selectedBgImageMode(menu) {
        const glpi = menuField(menu, 'bgimg-glpi');
        if (glpi && glpi.checked) {
            return 'glpi';
        }
        return menuField(menu, 'bgimg-own').checked ? 'custom' : 'none';
    }

    /** Whether a background image shows in a menu: its own, or the one of GLPI's menu it takes over. */
    function menuHasImage(menu) {
        const mode = selectedBgImageMode(menu);
        return mode === 'custom' || (mode === 'glpi' && selectedBgImageMode(appearanceMenus[0]) === 'custom');
    }

    /**
     * Whether the logo in a preview has a colour at its edges, read from the loaded image (the check
     * of a chosen logo on the server, Appearance::checkLogo(), cannot know a background image chosen
     * later): the corners and the middles of the sides, with the limit of the server (alpha below
     * 15 of 255 counts as transparent).
     */
    function logoHasColouredEdges(preview) {
        const [width, height] = [preview.naturalWidth, preview.naturalHeight];
        if (!preview.getAttribute('src') || !preview.complete || width === 0) {
            return false;
        }
        const canvas = el('canvas', {width: String(width), height: String(height)});
        const context = canvas.getContext('2d', {willReadFrequently: true});
        context.drawImage(preview, 0, 0);
        const [right, bottom] = [width - 1, height - 1];
        const [middleX, middleY] = [Math.floor(right / 2), Math.floor(bottom / 2)];
        return [[0, 0], [right, 0], [0, bottom], [right, bottom], [middleX, 0], [middleX, bottom], [0, middleY], [right, middleY]]
            .some(([x, y]) => context.getImageData(x, y, 1, 1).data[3] >= 15);
    }

    function selectedLogoMode(menu) {
        const checked = document.querySelector('input[name="mm-' + menu.prefix + '-logo"]:checked');
        return checked ? checked.value : menu.logoDefault;
    }

    /**
     * Background colour behind a menu as chosen in the dialog: its own one, else (extra menu) the
     * one of GLPI's menu, else the one the browser shows now.
     */
    function chosenMenuColor(menu) {
        if (menuField(menu, 'bg-own').checked) {
            return menuField(menu, 'bg').value;
        }
        return menu.prefix === 'p' ? chosenMenuColor(appearanceMenus[0]) : shownMenuColor();
    }

    /**
     * The preview of a background image in the settings: its tooltip says where the image is
     * stored on the server ($source: the preview whose image it shows, with the name of its file);
     * for an own image ($own) a click on it opens the file choice. Also for the preview of a logo.
     */
    function describeBgPreview(preview, source, fileInput, own) {
        const lines = source.dataset.file ? [t.bgimg_stored.replace('%s', data.image_dir + '/' + source.dataset.file)] : [];
        if (own) {
            lines.push(t.bgimg_pick);
        }
        preview.setAttribute('role', own ? 'button' : (preview.classList.contains('mm-logo-preview') ? 'presentation' : 'img'));
        preview.title = lines.join('\n');
        preview.dataset.mmPick = own && fileInput ? fileInput.id : '';
        preview.classList.toggle('mm-bgimg-pick', own);
        preview.tabIndex = own ? 0 : -1;
    }

    // A click on the preview of an own logo or background image (or Enter / Space on it): the file choice
    document.querySelectorAll('.mm-bgimg-preview, .mm-logo-preview').forEach((preview) => {
        const pick = () => {
            if (preview.dataset.mmPick && field(preview.dataset.mmPick)) {
                field(preview.dataset.mmPick).click();
            }
        };
        preview.addEventListener('click', pick);
        preview.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                pick();
            }
        });
    });

    /** Shows what applies: file choice for an own logo, colour field for an own colour, preview background. */
    function updateAppearanceParts() {
        appearanceMenus.forEach((menu) => {
            if (!menuField(menu, 'logo-part')) {
                return;
            }
            smoothToggle(menuField(menu, 'logo-part'), selectedLogoMode(menu) !== 'custom');
            // Not disabled (a disabled field takes no click): only shown dimmed while "Own colour" is off
            menuField(menu, 'bg').classList.toggle('mm-inactive', !menuField(menu, 'bg-own').checked);
            menuField(menu, 'flyout-color').classList.toggle('mm-inactive', selectedFlyoutMode(menu) !== 'custom');
            // The preview shows the logo on the colour of its menu
            menuField(menu, 'logo-preview-box').style.backgroundColor = chosenMenuColor(menu);
            const preview = menuField(menu, 'logo-preview');
            smoothToggle(preview, !preview.getAttribute('src'));
            // An own logo: like an own background image, a click on the preview chooses another one
            describeBgPreview(menuField(menu, 'logo-preview-box'), preview, menuField(menu, 'logo-file'), selectedLogoMode(menu) === 'custom');
            // Background image: the preview with an image (own one, or GLPI's menu's for "glpi"),
            // file and veil only for an own one; the preview shows the image under the chosen share
            // of the menu colour, as the menu will
            const bgMode = selectedBgImageMode(menu);
            const glpiMenu = appearanceMenus[0];
            const imageOf = bgMode === 'glpi' ? glpiMenu : menu;
            smoothToggle(menuField(menu, 'bgimg-part'), bgMode === 'none');
            smoothToggle(menuField(menu, 'bgimg-own-part'), bgMode !== 'custom');
            const bgPreview = menuField(menu, 'bgimg-preview');
            const src = bgMode === 'glpi' && selectedBgImageMode(glpiMenu) !== 'custom' ? '' : (menuField(imageOf, 'bgimg-preview').dataset.src || '');
            const veil = Number(menuField(imageOf, 'bgimg-veil').value || 0);
            // The image of GLPI's menu comes with the veil in the colour of GLPI's menu (Appearance::panelCss())
            const layer = 'color-mix(in srgb, ' + chosenMenuColor(imageOf) + ' ' + veil + '%, transparent)';
            bgPreview.style.backgroundColor = chosenMenuColor(imageOf);
            // The address inside url("…"): a quote or backslash in it (/["\\]/g) gets a backslash
            bgPreview.style.backgroundImage = src ? 'linear-gradient(' + layer + ', ' + layer + '), url("' + src.replace(/["\\]/g, '\\$&') + '")' : 'none';
            smoothToggle(bgPreview, !src);
            describeBgPreview(bgPreview, menuField(imageOf, 'bgimg-preview'), menuField(imageOf, 'bgimg-file'), bgMode === 'custom');
        });
        updateUserMenuParts();
    }

    /**
     * The settings of a menu of its own in the settings: the user menu (top right; prefix "u",
     * settings "user_…") and the footer (prefix "f", settings "footer_…", also its height): only
     * colour, background image and font size. Colour: the default one ("bg-white": GLPI's white,
     * the footer's grey), the colour of GLPI's menu ("bg-glpi"), of the extra menu ("bg-panel") or an
     * own one ("bg-own"); image: none, own one, the one of GLPI's menu or of the extra menu; font
     * size: also "like GLPI's menu" (-1) or "like the extra menu" (-2). Stored as in Appearance:
     * <key>_bg '' / "glpi" / "panel" / colour, <key>_bg_image "none" / "custom" / "glpi" / "panel".
     */
    function ownMenuAppearance(prefix, key, defaultColour) {
        const own = (name) => field('mm-' + prefix + '-' + name);

        // (the footer also has "like the user menu": "…-bg-user", "…-bgimg-user")
        function colourMode() {
            return ['own', 'glpi', 'panel', 'user'].find((mode) => own('bg-' + mode) && own('bg-' + mode).checked) || 'white';
        }

        /** The colour it gets: own, GLPI's menu's, the extra menu's or the user menu's (as chosen in their tabs), or the default. */
        function colour() {
            const mode = colourMode();
            if (mode === 'user') {
                return userAppearance.colour();
            }
            return {own: own('bg').value, glpi: chosenMenuColor(appearanceMenus[0]), panel: chosenMenuColor(appearanceMenus[1])}[mode] || defaultColour;
        }

        function imageMode() {
            return ['custom', 'glpi', 'panel', 'user'].find((mode) => {
                const radio = own('bgimg-' + (mode === 'custom' ? 'own' : mode));
                return radio && radio.checked;
            }) || 'none';
        }

        /** The image it shows ('' = none) with the colour under it and the share of the veil. */
        function shownImage() {
            const mode = imageMode();
            if (mode === 'user') {
                return userAppearance.shownImage();
            }
            // The menu the image comes from: the extra menu with "like GLPI's menu" shows GLPI's image
            let source = {glpi: appearanceMenus[0], panel: appearanceMenus[1]}[mode] || null;
            if (source === appearanceMenus[1] && selectedBgImageMode(source) === 'glpi') {
                source = appearanceMenus[0];
            }
            return {
                src: source ? (selectedBgImageMode(source) === 'custom' ? menuField(source, 'bgimg-preview').dataset.src || '' : '') : (mode === 'custom' ? own('bgimg-preview').dataset.src || '' : ''),
                colour: source ? chosenMenuColor(source) : colour(),
                veil: Number((source ? menuField(source, 'bgimg-veil') : own('bgimg-veil')).value || 0),
                source: source,
            };
        }

        function update() {
            if (!own('bg')) {
                return;
            }
            own('bg').classList.toggle('mm-inactive', colourMode() !== 'own');
            const mode = imageMode();
            smoothToggle(own('bgimg-part'), mode === 'none');
            // File and veil only for an own image; the image of GLPI's menu or of the extra menu comes
            // with the veil and colour of that menu
            smoothToggle(own('bgimg-own-part'), mode !== 'custom');
            const image = shownImage();
            const source = image.source || null;
            const src = mode === 'user' || source ? image.src : own('bgimg-preview').dataset.src || '';
            const shown = image.colour;
            const veil = image.veil;
            const layer = 'color-mix(in srgb, ' + shown + ' ' + veil + '%, transparent)';
            const preview = own('bgimg-preview');
            preview.style.backgroundColor = shown;
            preview.style.backgroundImage = src ? 'linear-gradient(' + layer + ', ' + layer + '), url("' + src.replace(/["\\]/g, '\\$&') + '")' : 'none';
            smoothToggle(preview, !src);
            describeBgPreview(preview, source ? menuField(source, 'bgimg-preview') : own('bgimg-preview'), source ? menuField(source, 'bgimg-file') : own('bgimg-file'), mode === 'custom');
        }

        function fill(appearance) {
            if (!own('bg')) {
                return;
            }
            const value = appearance[key + '_bg'] || '';
            own({'': 'bg-white', glpi: 'bg-glpi', panel: 'bg-panel', user: 'bg-user'}[value] || 'bg-own').checked = true;
            own('bg').value = /^#[0-9a-f]{6}$/i.test(value) ? value : defaultColour;
            own('font').value = String(appearance[key + '_font'] || 0);
            const image = appearance[key + '_bg_image'] || 'none';
            own({custom: 'bgimg-own', glpi: 'bgimg-glpi', panel: 'bgimg-panel', user: 'bgimg-user'}[image] || 'bgimg-none').checked = true;
            own('bgimg-veil').value = String(appearance[key + '_bg_veil'] ?? 50);
            own('bgimg-file').value = '';
            own('bgimg-preview').dataset.file = image === 'custom' ? appearance[key + '_bg_image_file'] || '' : '';
            own('bgimg-preview').dataset.src = imageSrc(own('bgimg-preview').dataset.file);
            if (own('height')) {
                own('height').value = String(appearance[key + '_height'] || (key === 'header' ? 48 : 40));
            }
            // "Like the extra menu" offered by what is chosen now
            updatePanelAvailability();
        }

        /**
         * The height within the limits of its field (a number field accepts other values too; the
         * server would change them without a word): adjusted at once, with a message.
         */
        function limitHeight() {
            const input = own('height');
            const value = Math.round(Number(input.value));
            const kept = Number.isFinite(value) && input.value !== '' ? Math.min(Number(input.max), Math.max(Number(input.min), value)) : (key === 'header' ? 48 : 40);
            if (String(kept) !== input.value) {
                input.value = String(kept);
                notify(t.height_limited.replace('%1$s', input.min).replace('%2$s', input.max), 'warning');
            }
        }

        /** Its settings as chosen (the keys as in Appearance), put into $values. */
        function collect(values) {
            if (!own('bg')) {
                return;
            }
            values[key + '_bg'] = {own: own('bg').value, glpi: 'glpi', panel: 'panel', user: 'user'}[colourMode()] || '';
            values[key + '_font'] = Number(own('font').value);
            values[key + '_bg_image'] = imageMode();
            values[key + '_bg_veil'] = Number(own('bgimg-veil').value);
            values[key + '_bg_image_file'] = imageMode() === 'custom' ? own('bgimg-preview').dataset.file || '' : '';
            if (own('height')) {
                limitHeight();
                values[key + '_height'] = Number(own('height').value);
            }
        }

        if (own('height')) {
            own('height').addEventListener('change', limitHeight);
        }
        if (own('bg')) {
            // A change here also changes the footer when it is "like the user menu"
            ['bg-white', 'bg-glpi', 'bg-panel', 'bg-user', 'bg-own', 'bgimg-none', 'bgimg-glpi', 'bgimg-panel', 'bgimg-user', 'bgimg-own', 'bgimg-veil', 'font'].forEach((name) => {
                if (own(name)) {
                    own(name).addEventListener('change', updateUserMenuParts);
                }
            });
            own('bg').addEventListener('input', updateUserMenuParts);
            // A click on the colour (or the keyboard) switches "Own colour" on
            ['click', 'focus', 'input'].forEach((type) => own('bg').addEventListener(type, () => {
                if (!own('bg-own').checked) {
                    own('bg-own').checked = true;
                    update();
                }
            }));
            // A chosen image goes into the image store at once (checked there) and shows in the preview
            own('bgimg-file').addEventListener('change', () => uploadImage(own('bgimg-file'), 'bg', '', {u: 'user', f: 'footer', h: 'header'}[prefix], (stored) => {
                own('bgimg-preview').dataset.file = stored.file;
                own('bgimg-preview').dataset.src = stored.url;
                updateUserMenuParts();
            }));
        }
        return {update: update, fill: fill, collect: collect, colour: colour, shownImage: shownImage};
    }

    const userAppearance = ownMenuAppearance('u', 'user', '#ffffff');
    const footerAppearance = ownMenuAppearance('f', 'footer', '#e9ecef');
    const headerAppearance = ownMenuAppearance('h', 'header', '#ffffff');

    /** The user menu and the footer: their previews follow the settings of the other menus. */
    function updateUserMenuParts() {
        userAppearance.update();
        footerAppearance.update();
        headerAppearance.update();
    }

    /**
     * Fills the tabs of the menus with $settings (default: the own appearance of the layout, else the
     * one it inherits) – only the tabs of $parts (Appearance::PARTS; default: all).
     */
    function fillAppearance(settings, parts) {
        if (!field('mm-appearance')) {
            return;
        }
        const appearance = settings || shownAppearance();
        const filled = (part) => !parts || parts.includes(part);
        appearanceMenus.forEach((menu) => {
            if (!menuField(menu, 'logo-part') || !filled(menu.part)) {
                return;
            }
            const mode = menuField(menu, 'logo-' + (appearance[menu.logo] || menu.logoDefault));
            (mode || menuField(menu, 'logo-' + menu.logoDefault)).checked = true;
            menuField(menu, 'bg-own').checked = !!appearance[menu.bg];
            // Extra menu: "Own colour" is a radio button next to "Like GLPI's menu"
            if (menuField(menu, 'bg-glpi')) {
                menuField(menu, 'bg-glpi').checked = !appearance[menu.bg];
            }
            menuField(menu, 'bg').value = appearance[menu.bg] || appearance.bg || shownMenuColor() || '#2f3f64';
            menuField(menu, 'font').value = String(appearance[menu.font] || 0);
            // "Find menu" and "Collapse menu" shown unless switched off
            menuField(menu, 'find').checked = appearance[menu.find] !== false;
            menuField(menu, 'collapse').checked = appearance[menu.collapse] !== false;
            menuField(menu, 'logo-file').value = '';
            const preview = menuField(menu, 'logo-preview');
            preview.dataset.file = appearance[menu.logo] === 'custom' ? appearance[menu.logo + '_file'] || '' : '';
            if (preview.dataset.file) {
                preview.setAttribute('src', imageSrc(preview.dataset.file));
            } else {
                preview.removeAttribute('src');
            }
            if (menu.bgModes) {
                // Radio buttons: none, as GLPI's menu, own image ("…-bgimg-own")
                const bgMode = appearance[menu.bgImage] || 'glpi';
                (menuField(menu, 'bgimg-' + (bgMode === 'custom' ? 'own' : bgMode)) || menuField(menu, 'bgimg-glpi')).checked = true;
            } else {
                menuField(menu, 'bgimg-own').checked = !!appearance[menu.bgImage];
            }
            menuField(menu, 'bgimg-veil').value = String(appearance[menu.bgVeil] ?? 50);
            menuField(menu, 'bgimg-file').value = '';
            const ownImage = menu.bgModes ? appearance[menu.bgImage] === 'custom' : !!appearance[menu.bgImage];
            menuField(menu, 'bgimg-preview').dataset.file = ownImage ? appearance[menu.bgImage + '_file'] || '' : '';
            menuField(menu, 'bgimg-preview').dataset.src = imageSrc(menuField(menu, 'bgimg-preview').dataset.file);
            // Menus next to the folded menu: the mode, and the own colour (else the menu colour)
            (menuField(menu, 'flyout-' + (appearance[menu.flyout] || 'menu')) || menuField(menu, 'flyout-menu')).checked = true;
            menuField(menu, 'flyout-color').value = appearance[menu.flyout + '_color'] || menuField(menu, 'bg').value;
        });
        // The side of GLPI's menu (tab "GLPI menu")
        if (field('mm-a-side-left') && filled('glpi')) {
            (field('mm-a-side-' + (appearance.side || 'left')) || field('mm-a-side-left')).checked = true;
        }
        if (filled('user')) {
            userAppearance.fill(appearance);
        }
        if (filled('footer')) {
            footerAppearance.fill(appearance);
        }
        if (filled('header')) {
            headerAppearance.fill(appearance);
        }
        if (filled('css')) {
            fillOwnCss(appearance);
        }
        SCROLL_FIELDS.forEach(([letter, key, part]) => {
            if (filled(part)) {
                fillScroll(letter, key, appearance);
            }
        });
        // (an own logo of this layout locks the whole logo while the Pro functions are switched off)
        lockProLogo();
        updateAppearanceParts();
    }

    // ---- Scrollbars per part (Appearance::SCROLL_PARTS): fields "mm-<letter>-scroll-…" of each tab
    // [letter of the tab, prefix of the settings, part of Appearance::PARTS]
    const SCROLL_FIELDS = [['a', '', 'glpi'], ['p', 'panel_', 'panel'], ['u', 'user_', 'user'], ['f', 'footer_', 'footer'], ['h', 'header_', 'header']];

    /**
     * Fills the scrollbar fields of one tab from $settings. The setting is one text per part (see
     * Appearance::scroll()): '' = automatic, else "<bar>,<track>,<narrow>" (colours or '', "1" = narrow).
     * The colour fields keep a value while automatic.
     */
    function fillScroll(letter, key, settings) {
        const [thumb, track, thin] = String(settings[key + 'scroll'] || '').split(',');
        const radio = field('mm-' + letter + '-scroll-' + (thumb ? 'custom' : 'auto'));
        if (!radio) {
            return;
        }
        radio.checked = true;
        field('mm-' + letter + '-scroll-thumb').value = thumb || '#8a94a6';
        field('mm-' + letter + '-scroll-track').value = track || '#ffffff';
        field('mm-' + letter + '-scroll-track-none').checked = !track;
        field('mm-' + letter + '-scroll-thin').checked = thin === '1';
        showScrollColours(letter);
    }

    /** The colour fields only while "Own colours" is chosen; the track colour locked while it is transparent. */
    function showScrollColours(letter) {
        const custom = field('mm-' + letter + '-scroll-custom');
        if (!custom) {
            return;
        }
        smoothToggle(field('mm-' + letter + '-scroll-colours'), !custom.checked);
        field('mm-' + letter + '-scroll-track').disabled = field('mm-' + letter + '-scroll-track-none').checked;
    }

    /** Puts the scrollbar fields of every tab into $values (see collectAppearance()). */
    function collectScroll(values) {
        SCROLL_FIELDS.forEach(([letter, key]) => {
            if (!field('mm-' + letter + '-scroll-auto')) {
                return;
            }
            const custom = field('mm-' + letter + '-scroll-custom').checked;
            const thin = field('mm-' + letter + '-scroll-thin').checked;
            const thumb = custom ? field('mm-' + letter + '-scroll-thumb').value : '';
            const track = custom && !field('mm-' + letter + '-scroll-track-none').checked ? field('mm-' + letter + '-scroll-track').value : '';
            // (as the server stores it, see Appearance::scroll(): '' for automatic, normal scrollbars)
            values[key + 'scroll'] = thumb || thin ? thumb + ',' + track + ',' + (thin ? '1' : '0') : '';
        });
    }

    SCROLL_FIELDS.forEach(([letter]) => {
        document.querySelectorAll('input[name="mm-' + letter + '-scroll"], #mm-' + letter + '-scroll-track-none').forEach((input) => input.addEventListener('change', () => showScrollColours(letter)));
    });

    appearanceMenus.forEach((menu) => {
        if (!menuField(menu, 'logo-part')) {
            return;
        }
        document.querySelectorAll('input[name="mm-' + menu.prefix + '-logo"]').forEach((radio) => radio.addEventListener('change', updateAppearanceParts));
        menuField(menu, 'bg-own').addEventListener('change', updateAppearanceParts);
        menuField(menu, 'bg').addEventListener('input', updateAppearanceParts);
        // A click on the colour (or the keyboard) switches "Own colour" on
        const ownColour = () => {
            if (!menuField(menu, 'bg-own').checked) {
                menuField(menu, 'bg-own').checked = true;
                updateAppearanceParts();
            }
        };
        ['click', 'focus', 'input'].forEach((type) => menuField(menu, 'bg').addEventListener(type, ownColour));
        ['bgimg-own', 'bgimg-none', 'bgimg-glpi', 'bg-glpi'].forEach((name) => {
            if (menuField(menu, name)) {
                menuField(menu, name).addEventListener('change', updateAppearanceParts);
            }
        });
        menuField(menu, 'bgimg-veil').addEventListener('change', updateAppearanceParts);
        document.querySelectorAll('input[name="mm-' + menu.prefix + '-flyout"]').forEach((radio) => radio.addEventListener('change', updateAppearanceParts));
        // A click on the colour (or the keyboard) chooses "Own colour"
        ['click', 'focus', 'input'].forEach((type) => menuField(menu, 'flyout-color').addEventListener(type, () => {
            if (selectedFlyoutMode(menu) !== 'custom') {
                menuField(menu, 'flyout-custom').checked = true;
                updateAppearanceParts();
            }
        }));
        // A chosen background image goes into the image store at once (checked there) and shows in its preview
        menuField(menu, 'bgimg-file').addEventListener('change', () => uploadImage(menuField(menu, 'bgimg-file'), 'bg', '', menu.prefix === 'p' ? 'panel' : 'glpi', (stored) => {
            menuField(menu, 'bgimg-preview').dataset.file = stored.file;
            menuField(menu, 'bgimg-preview').dataset.src = stored.url;
            updateAppearanceParts();
        }));
        // Likewise a logo: checked against the colour of its menu as chosen now
        menuField(menu, 'logo-file').addEventListener('change', () => uploadImage(menuField(menu, 'logo-file'), 'logo', chosenMenuColor(menu), menu.prefix === 'p' ? 'panel' : 'glpi', (stored) => {
            menuField(menu, 'logo-preview').dataset.file = stored.file;
            menuField(menu, 'logo-preview').setAttribute('src', stored.url);
            updateAppearanceParts();
        }));
    });

    // Upload number per file field (input element => number of its newest upload), see uploadImage()
    const uploadRequests = new WeakMap();

    /**
     * Puts a chosen logo or background image ($kind "logo" or "bg"; a logo is checked against
     * $colour, the colour of its menu) into the image store of the server, then calls $done with
     * its name and address. A refusal is shown above the settings (the field marked, the choice
     * emptied). Only the answer to the newest choice of a field counts: an older upload that answers
     * later is ignored (it would else put back an image chosen before).
     */
    function uploadImage(input, kind, colour, menu, done) {
        const file = input.files ? input.files[0] : null;
        if (!file) {
            return;
        }
        // Number of this upload for this file field (counted per field in uploadRequests)
        const request = (uploadRequests.get(input) || 0) + 1;
        uploadRequests.set(input, request);
        const isStale = () => uploadRequests.get(input) !== request;
        const body = new FormData();
        body.set('kind', kind);
        body.set('color', colour);
        // (a logo in a menu with a background image must be transparent, see Appearance::checkLogo())
        const owner = appearanceMenus.find((candidate) => menuField(candidate, 'logo-file') === input);
        body.set('on_image', owner && menuHasImage(owner) ? '1' : '0');
        body.set('file', file);
        window.fetch(data.upload_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: body})
            .then((response) => response.json().catch(() => ({})).then((answer) => {
                if (isStale()) {
                    return;
                }
                if (!response.ok || !answer.file) {
                    throw new Error(answer.error || t.settings_failed);
                }
                smoothToggle(field('mm-settings-error'), true);
                settingsElement.querySelectorAll('.mm-field-error').forEach((shown) => shown.remove());
                done(answer);
            }))
            .catch((error) => {
                // A newer upload of this field is on its way: its answer decides
                if (isStale()) {
                    return;
                }
                input.value = '';
                showSettingsError(error.message, {panel: 'mm-settings-tab-panel', user: 'mm-settings-tab-user', footer: 'mm-settings-tab-footer', header: 'mm-settings-tab-header'}[menu] || 'mm-settings-tab-appearance', input);
            });
    }

    /** The appearance as chosen in the tabs of the menus (the keys as in Appearance). */
    function collectAppearance() {
        const values = {};
        appearanceMenus.forEach((menu) => {
            if (!menuField(menu, 'logo-part')) {
                return;
            }
            values[menu.logo] = selectedLogoMode(menu);
            values[menu.logo + '_file'] = values[menu.logo] === 'custom' ? menuField(menu, 'logo-preview').dataset.file || '' : '';
            values[menu.bg] = menuField(menu, 'bg-own').checked ? menuField(menu, 'bg').value : '';
            values[menu.font] = Number(menuField(menu, 'font').value);
            values[menu.find] = menuField(menu, 'find').checked;
            values[menu.collapse] = menuField(menu, 'collapse').checked;
            // Extra menu: the mode; GLPI's menu: on or off
            values[menu.bgImage] = menu.bgModes ? selectedBgImageMode(menu) : selectedBgImageMode(menu) === 'custom';
            values[menu.bgImage + '_file'] = selectedBgImageMode(menu) === 'custom' ? menuField(menu, 'bgimg-preview').dataset.file || '' : '';
            values[menu.bgVeil] = Number(menuField(menu, 'bgimg-veil').value);
            values[menu.flyout] = selectedFlyoutMode(menu);
            values[menu.flyout + '_color'] = selectedFlyoutMode(menu) === 'custom' ? menuField(menu, 'flyout-color').value : '';
        });
        userAppearance.collect(values);
        collectScroll(values);
        footerAppearance.collect(values);
        headerAppearance.collect(values);
        const side = document.querySelector('input[name="mm-a-side"]:checked');
        values.side = side ? side.value : 'left';
        // The own CSS (tab "Expert"; without it the server keeps the stored one, see
        // ConfigController::keepOwnCss())
        if (ownCss && field('mm-css-part')) {
            values.css = cleanOwnCss(ownCssDraft);
        }
        return values;
    }

    /**
     * Takes the tabs of the menus into the layout: its own appearance for the parts switched on,
     * the parts switched off in "inherit" (none on: no own appearance, it inherits all). Returns
     * false (after showing why) if an own logo or image is chosen without a file; else whether the
     * layout changed (it is saved with "Save").
     */
    function applyAppearance() {
        if (!field('mm-appearance') || data.readonly) {
            return {ok: true, changed: false};
        }
        const inherit = APPEARANCE_PARTS.filter((part) => !ownPartChosen(part));
        if (inherit.length === APPEARANCE_PARTS.length) {
            const changed = appearance !== null;
            appearance = null;
            return {ok: true, changed: changed};
        }
        const values = collectAppearance();
        values.inherit = inherit;
        // The parts switched off keep their own values (stored with the layout, never applied, see
        // keptValuesOf()); without kept ones GLPI's values, as the server stored them before
        inherit.forEach((part) => {
            Object.assign(values, keptValuesOf(part) || partValues(data.appearance_defaults || {}, part));
        });
        // An own logo or image needs its file (the field of the first one missing is marked)
        const missing = [['logo', 'logo_file', 'a', 'logo-file'], ['panel_logo', 'panel_logo_file', 'p', 'logo-file'], ['bg_image', 'bg_image_file', 'a', 'bgimg-file'],
            ['panel_bg_image', 'panel_bg_image_file', 'p', 'bgimg-file'], ['user_bg_image', 'user_bg_image_file', 'u', 'bgimg-file'], ['footer_bg_image', 'footer_bg_image_file', 'f', 'bgimg-file'], ['header_bg_image', 'header_bg_image_file', 'h', 'bgimg-file']]
            .find(([mode, file]) => !inherit.includes(appearancePartOf(mode)) && (values[mode] === 'custom' || values[mode] === true) && !values[file]);
        if (missing) {
            const tab = {a: 'mm-settings-tab-appearance', p: 'mm-settings-tab-panel', u: 'mm-settings-tab-user', f: 'mm-settings-tab-footer', h: 'mm-settings-tab-header'}[missing[2]];
            showSettingsError(missing[0].endsWith('logo') ? t.appearance_logo_missing : t.appearance_image_missing, tab, field('mm-' + missing[2] + '-' + missing[3]));
            return {ok: false, changed: false};
        }
        // An own logo with a coloured background on a background image (a logo stored before)
        const onImage = appearanceMenus.find((menu) => menuField(menu, 'logo-part') && !inherit.includes(menu.part) && selectedLogoMode(menu) === 'custom' && menuHasImage(menu) && logoHasColouredEdges(menuField(menu, 'logo-preview')));
        if (onImage) {
            showSettingsError(t.logo_on_image, onImage.prefix === 'p' ? 'mm-settings-tab-panel' : 'mm-settings-tab-appearance', menuField(onImage, 'logo-file'));
            return {ok: false, changed: false};
        }
        const changed = !sameAppearance(values, appearance);
        if (changed) {
            appearance = values;
        }
        return {ok: true, changed: changed};
    }

    /**
     * Whether the appearance chosen in the tabs ($values) is the stored one ($stored, cleaned by the
     * server: other order and types). The own colour of the menus next to the folded menu counts
     * only while it is chosen.
     */
    function sameAppearance(values, stored) {
        if (!stored) {
            return false;
        }
        // The same parts inherited (the stored values of an inherited part are only kept to come back,
        // not applied: not compared)
        const inherit = values.inherit || [];
        if (JSON.stringify(inherit) !== JSON.stringify(inheritedPartsOf(stored))) {
            return false;
        }
        return Object.keys(values).every((key) => {
            if (key === 'inherit' || inherit.includes(appearancePartOf(key))) {
                return true;
            }
            if (/^(panel_)?flyout_color$/.test(key) && values[key.replace(/_color$/, '')] !== 'custom') {
                return true;
            }
            // The own CSS: an object (part => declarations; the server sends an empty one as [])
            if (key === 'css') {
                return JSON.stringify(cssObject(values.css)) === JSON.stringify(cssObject(stored.css));
            }
            return String(values[key]) === String(stored[key] ?? '');
        });
    }

    // ---- Own CSS of the appearance (tab "Expert", only for users who may reset everything; see
    // Appearance::sanitizeCss()): declarations per part of the menus, shown on this page at once
    // (<style id="mm-own-css-live">) and saved with the layout like the rest of the appearance

    // Parts, their menus, the class of the preview and the longest text (null without the tab)
    const ownCss = data.own_css || null;
    const ownCssParts = ownCss ? ownCss.parts : [];
    // Texts of the own CSS as typed: key of the part => text (cleaned when taken, cleanOwnCss())
    let ownCssDraft = {};
    // How many rules "GLPI default" / "Menu Manager" show at most (the stylesheets of GLPI are large)
    const OWN_CSS_MAX_RULES = 200;

    // The rules of Appearance (the server cleans the same way, so the editor shows what is saved):
    // url() of a file of the image store – "url(", optional space and quote (group 1, the same one
    // closes it), optionally a path of segments "/name" (no segment starting with a dot, so no
    // "/../" or "//") ending in "/plugins/menumanager/image/", the name (group 2, as
    // Appearance::FILE_NAME_REGEX: at most 100 characters by the look-ahead "(?=…)", an old name of
    // 40 hexadecimal digits or a new one "<kind>-<words>" – "logo", "background" or "text", words of
    // a–z and 0–9 joined by single "-" –, ".png" or ".jpg"), optionally the version the plugin adds
    // to the address of an image ("?v=" and hexadecimal digits, Appearance::imageUrl(); dropped),
    // quote, optional space, ")"
    const CSS_URL = /[uU][rR][lL]\( ?(["']?)(?:(?:\/[A-Za-z0-9_~-][A-Za-z0-9_.~-]*)*\/plugins\/menumanager\/image\/)?((?=[a-z0-9.-]{1,100}(?![a-z0-9.-]))(?:[0-9a-f]{40}|(?:logo|background|text)-[a-z0-9]+(?:-[a-z0-9]+)*)\.(?:png|jpg))(?:\?v=[0-9a-f]{1,40})?\1 ?\)/g;
    // Code never allowed in a declaration: expressions of old browsers, script addresses, behaviours
    // ("behavior" not as the end of a longer name such as "scroll-behavior"), end of a stylesheet
    const CSS_FORBIDDEN = /expression *\(|javascript *:|vbscript *:|(?<![a-z-])behavior|-moz-binding|<\/style/i;
    // Functions loading something (url() of the store is replaced before this check)
    const CSS_LOADING = /(?:url|image|image-set|cross-fade|element|src|paint) ?\(/i;

    /** The own CSS of settings as an object (the server sends an empty one as an array). */
    function cssObject(value) {
        return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
    }

    /** Runs of white space as one space, without spaces at the ends (as on the server). */
    function cssSpaces(text) {
        return text.replace(/[\t\n\x0B\f\r ]+/g, ' ').replace(/^ | $/g, '');
    }

    /** A value of own CSS as Appearance::cssValue() takes it ('' = not allowed). */
    function cleanCssValue(value) {
        // Control characters, braces, angle brackets, ";", backslash or "@"
        if (value === '' || /[\x00-\x1F\x7F{}<>;\\@]/.test(value)) {
            return '';
        }
        const rest = value.replace(CSS_URL, 'x');
        if (CSS_LOADING.test(rest)) {
            return '';
        }
        // Without strings ("…" or '…') no quote may be left
        if (/["']/.test(rest.replace(/"[^"]*"|'[^']*'/g, ''))) {
            return '';
        }
        return value.replace(CSS_URL, 'url("/plugins/menumanager/image/$2")');
    }

    /** One declaration as Appearance::cssDeclaration() takes it: "property: value;" or ''. */
    function cleanDeclaration(piece) {
        const text = cssSpaces(piece);
        const colon = text.indexOf(':');
        if (colon < 0) {
            return '';
        }
        // (only A–Z lowered, as PHP's strtolower())
        const property = cssSpaces(text.slice(0, colon)).replace(/[A-Z]/g, (letter) => letter.toLowerCase());
        // An optional "-", a letter, then letters, digits and "-"
        if (!/^-?[a-z][a-z0-9-]*$/.test(property)) {
            return '';
        }
        const value = cleanCssValue(cssSpaces(text.slice(colon + 1)));
        const declaration = property + ': ' + value + ';';
        // Forbidden code also across property and value
        return value !== '' && !CSS_FORBIDDEN.test(declaration) ? declaration : '';
    }

    /**
     * The declarations of a text as Appearance::sanitizeDeclarations() keeps them ("clean", one per
     * line), the pieces left out ("dropped") and whether some did not fit any more ("tooLong").
     */
    function cleanDeclarations(text) {
        const result = {clean: '', dropped: [], tooLong: false};
        const lines = [];
        let length = 0;
        // The start of a very long text (counted in characters, as mb_substr()), without comments:
        // "/*", anything, up to the next "*/" or the end
        const source = Array.from(String(text)).slice(0, ownCss.max_length * 4).join('').replace(/\/\*[\s\S]*?(?:\*\/|$)/g, '');
        for (const piece of source.split(';')) {
            const declaration = cleanDeclaration(piece);
            if (declaration === '') {
                if (cssSpaces(piece) !== '') {
                    result.dropped.push(cssSpaces(piece));
                }
                continue;
            }
            const added = Array.from(declaration).length + (lines.length > 0 ? 1 : 0);
            if (length + added > ownCss.max_length) {
                result.tooLong = true;
                break;
            }
            lines.push(declaration);
            length += added;
        }
        result.clean = lines.join('\n');
        return result;
    }

    /** The own CSS as saved: part => cleaned declarations, in the order of the parts, none empty. */
    function cleanOwnCss(draft) {
        const css = {};
        ownCssParts.forEach((part) => {
            const clean = typeof draft[part.key] === 'string' ? cleanDeclarations(draft[part.key]).clean : '';
            if (clean !== '') {
                css[part.key] = clean;
            }
        });
        return css;
    }

    /** The own CSS chosen in the dialog: the own one, or (switch off) the inherited one. */
    function chosenOwnCss() {
        return ownPartChosen('css') ? cleanOwnCss(ownCssDraft) : cssObject((data.appearance_inherited || {}).css);
    }

    /**
     * Shows own CSS on this page at once: the rules in <style id="mm-own-css-live"> (the selector
     * of each part behind "html body.<live class>", the images of the store with GLPI's path), and
     * the class on <body> makes the stored rules of appearance.css step back (Appearance::CSS_PREFIX).
     */
    function showOwnCssLive(css) {
        if (!ownCss) {
            return;
        }
        let style = document.getElementById('mm-own-css-live');
        if (!style) {
            style = document.createElement('style');
            style.id = 'mm-own-css-live';
            document.head.append(style);
        }
        style.textContent = ownCssParts.filter((part) => css[part.key]).map((part) => 'html body.' + ownCss.live_class + ' ' + part.selector + ' {\n    '
            + css[part.key].split('url("/plugins/menumanager/image/').join('url("' + data.image_url).split('\n').join('\n    ') + '\n}').join('\n\n');
        document.body.classList.add(ownCss.live_class);
    }

    /** While the own CSS is previewed: the one of the layout in the editor (after undo, closing the settings). */
    function refreshOwnCssPreview() {
        if (ownCss && document.body.classList.contains(ownCss.live_class)) {
            showOwnCssLive(cssObject(shownAppearance().css));
        }
    }

    /** The parts in the choice, grouped by menu; a dot marks the ones with own CSS. */
    function fillOwnCssParts() {
        const select = field('mm-css-part');
        const chosen = select.value;
        select.replaceChildren();
        Object.entries(ownCss.groups).forEach(([group, name]) => {
            const optgroup = document.createElement('optgroup');
            optgroup.label = name;
            ownCssParts.filter((part) => part.group === group).forEach((part) => {
                const option = document.createElement('option');
                option.value = part.key;
                optgroup.append(option);
            });
            select.append(optgroup);
        });
        // The part chosen now, else the one chosen last (also before loading the page), else the first
        const remembered = String(readStorage(ownCssChoiceKey)[0] || '');
        select.value = chosen || (ownCssParts.some((part) => part.key === remembered) ? remembered : (ownCssParts[0] || {}).key || '');
        markOwnCssParts();
    }

    // Mark of a part with own CSS: a medium black circle (U+26AB) – it sits on the middle of the text,
    // the larger "●" below it – with U+FE0E, so it is drawn as a sign of the font, not as a coloured emoji
    const OWN_CSS_MARK = '\u26AB\uFE0E ';

    /** Text of each part: first what it changes, then its class; OWN_CSS_MARK in front with own CSS. */
    function markOwnCssParts() {
        // "Remove all own CSS" only while there is some
        const resetAll = field('mm-css-reset-all');
        if (resetAll) {
            resetAll.disabled = Object.values(ownCssDraft).every((value) => String(value || '').trim() === '');
        }
        const css = cleanOwnCss(ownCssDraft);
        field('mm-css-part').querySelectorAll('option').forEach((option) => {
            const part = ownCssParts.find((candidate) => candidate.key === option.value);
            const own = !!css[part.key];
            option.textContent = (own ? OWN_CSS_MARK : '') + part.label + ' (' + part.selector + ')';
            option.dataset.own = own ? '1' : '0';
        });
    }

    /** What the text field shows: "glpi", "plugin" or "own". */
    function ownCssMode() {
        const checked = document.querySelector('input[name="mm-css-source"]:checked');
        return checked ? checked.value : 'glpi';
    }

    function setOwnCssMode(mode) {
        field('mm-css-source-' + mode).checked = true;
        rememberOwnCssChoice();
    }

    // The part and the view chosen last in the tab "Expert" (in the browser): chosen again when the
    // settings are opened, also after loading the page
    const ownCssChoiceKey = 'menumanager.ownCssChoice';

    /** Remembers the part and the view chosen now. */
    function rememberOwnCssChoice() {
        const part = field('mm-css-part') ? field('mm-css-part').value : '';
        if (part !== '') {
            writeStorage(ownCssChoiceKey, [part, ownCssMode()]);
        }
    }

    /** Declarations of a rule (its style as text) one by one: split at ";" outside of strings and brackets. */
    function cssDeclarationList(text) {
        const list = [];
        let current = '';
        let depth = 0;
        let quote = '';
        for (const character of text) {
            if (quote) {
                quote = character === quote ? '' : quote;
            } else if (character === '"' || character === '\'') {
                quote = character;
            } else if (character === '(') {
                depth++;
            } else if (character === ')') {
                depth = Math.max(0, depth - 1);
            } else if (character === ';' && depth === 0) {
                list.push(current.trim());
                current = '';
                continue;
            }
            current += character;
        }
        list.push(current.trim());
        return list.filter((declaration) => declaration !== '');
    }

    /**
     * Whether a selector of a stylesheet applies to one of $elements: each part of the list (split
     * at commas outside of brackets) is checked with matches() – without pseudo-elements and states
     * (::before, :hover, …), so their rules are shown too; "*" alone (rules for everything) is not.
     */
    function selectorApplies(selectorText, elements) {
        const parts = [];
        let current = '';
        let depth = 0;
        for (const character of selectorText) {
            depth += character === '(' ? 1 : (character === ')' ? -1 : 0);
            if (character === ',' && depth === 0) {
                parts.push(current);
                current = '';
                continue;
            }
            current += character;
        }
        parts.push(current);
        return parts.some((part) => {
            // Pseudo-elements ("::before", old ":before", "::-webkit-…") and states (":hover", ":focus",
            // ":focus-visible", ":focus-within", ":active", ":visited") removed; "\b": the whole word
            const plain = part.replace(/::?(?:before|after|first-line|first-letter|marker|placeholder|selection|backdrop|-webkit-[\w-]+|-moz-[\w-]+)\b/g, '')
                .replace(/:(?:hover|focus-visible|focus-within|focus|active|visited)\b/g, '').trim();
            if (plain === '' || plain === '*') {
                return false;
            }
            try {
                return elements.some((element) => element.matches(plain));
            } catch (error) {
                // A selector this browser does not know
                return false;
            }
        });
    }

    /**
     * The rules of the stylesheets of this page that apply to a part now, readable: for each one a
     * comment with its selector, its file and the conditions (@media, …) it is in, then its
     * declarations. $plugin: the stylesheets of the Menu Manager (/plugins/menumanager/…, with the
     * appearance of the layout), else GLPI's (all others, without those of other plugins). Without
     * the own CSS. null: the part is not on this page.
     */
    /**
     * A declaration of the views "GLPI default" / "Menu Manager" as it can be taken as own CSS: one
     * using a variable that is not defined at the part ($element), or that holds an image with a
     * relative address, is commented out – in own CSS it would make the property invalid or point to
     * an image that does not exist (e.g. "background: var(--glpi-logo) no-repeat" took GLPI's logo
     * away); comments are removed when the own CSS is taken.
     * A variable with a fallback ("var(--x, red)") stays: the fallback applies.
     */
    function usableDeclaration(declaration, element) {
        // var( space, the name of the variable (group 1: "--" and letters, digits, "-" or "_"),
        // space, then ")" right away – no "," with a fallback
        const undefinedVariables = Array.from(declaration.matchAll(/var\(\s*(--[A-Za-z0-9_-]+)\s*\)/g), (match) => match[1])
            .filter((name) => {
                const value = element ? window.getComputedStyle(element).getPropertyValue(name).trim() : '';
                // Not defined, or an image with a relative address ("url(", optional space and quote, then
                // no scheme such as "https:" or "data:" and no "/" at the start): the browser takes it
                // relative to the stylesheet using the variable – in own CSS the one of the Menu Manager,
                // so e.g. GLPI's logo "../pics/…" pointed to a page that does not exist
                return value === '' || /url\(\s*["']?(?![a-z][a-z0-9+.-]*:|\/)/i.test(value);
            });
        if (undefinedVariables.length === 0) {
            return declaration + ';';
        }
        // ("*/" in the declaration would end the comment early)
        return '/* ' + t.css_variable_undefined.replace('%s', undefinedVariables.join(', ')) + ': ' + declaration.split('*/').join('* /') + '; */';
    }

    function cssRulesOfPart(selector, plugin) {
        let elements = [];
        try {
            // (not the dialog of the settings itself)
            elements = Array.from(document.querySelectorAll(selector)).filter((element) => !element.closest('#mm-settings')).slice(0, 30);
        } catch (error) {
            elements = [];
        }
        if (elements.length === 0) {
            return null;
        }
        const blocks = [];
        const walk = (rules, conditions, file) => {
            for (const rule of Array.from(rules || [])) {
                if (blocks.length >= OWN_CSS_MAX_RULES) {
                    return;
                }
                if (rule.styleSheet) {
                    // @import: the rules of the imported stylesheet
                    walk(sheetRules(rule.styleSheet), conditions, file);
                } else if (rule.media && rule.cssRules) {
                    // @media: only while it applies now
                    if (window.matchMedia(rule.media.mediaText).matches) {
                        walk(rule.cssRules, conditions.concat('@media ' + rule.media.mediaText), file);
                    }
                } else if (window.CSSSupportsRule && rule instanceof window.CSSSupportsRule) {
                    if (window.CSS && window.CSS.supports(rule.conditionText)) {
                        walk(rule.cssRules, conditions.concat('@supports ' + rule.conditionText), file);
                    }
                } else if (window.CSSLayerBlockRule && rule instanceof window.CSSLayerBlockRule) {
                    walk(rule.cssRules, conditions.concat('@layer ' + rule.name), file);
                } else if (rule.selectorText && rule.style) {
                    // The own CSS (stored or previewed) is not part of either
                    if (rule.selectorText.includes(ownCss.live_class) || !selectorApplies(rule.selectorText, elements)) {
                        continue;
                    }
                    // ("*/" in a selector would end the comment early)
                    const head = conditions.concat(rule.selectorText, file).join(' – ').split('*/').join('* /');
                    blocks.push('/* ' + head + ' */\n' + cssDeclarationList(rule.style.cssText).map((declaration) => usableDeclaration(declaration, elements[0])).join('\n'));
                }
            }
        };
        Array.from(document.styleSheets).forEach((sheet) => {
            const node = sheet.ownerNode;
            if (node && node.id === 'mm-own-css-live') {
                return;
            }
            const href = sheet.href || '';
            const ofPlugin = href.includes('/plugins/menumanager/');
            // GLPI: neither the Menu Manager nor other plugins
            if (plugin !== ofPlugin || (!plugin && /\/(plugins|marketplace)\//.test(href))) {
                return;
            }
            const file = href ? href.split(/[?#]/)[0].split('/').pop() : t.css_inline;
            walk(sheetRules(sheet), [], file);
        });
        return blocks.join('\n\n');
    }

    /** The rules of a stylesheet; none for one of another address (the browser does not give them). */
    function sheetRules(sheet) {
        try {
            return sheet.cssRules;
        } catch (error) {
            return [];
        }
    }

    /** Below the text: declarations of the own CSS that are left out, or that it is too long. */
    function showOwnCssStatus() {
        const result = cleanDeclarations(ownCssDraft[field('mm-css-part').value] || '');
        const notes = [];
        if (result.dropped.length > 0) {
            notes.push(t.css_dropped.replace('%s', result.dropped.join('; ')));
        }
        if (result.tooLong) {
            notes.push(t.css_too_long.replace('%d', String(ownCss.max_length)));
        }
        field('mm-css-status').textContent = notes.join(' ');
    }

    /** The text field for the part chosen: the rules of GLPI, of the plugin, or the own CSS. */
    function renderOwnCss() {
        const key = field('mm-css-part').value;
        const text = field('mm-css-text');
        if (ownCssMode() === 'own') {
            text.value = ownCssDraft[key] || '';
            text.placeholder = t.css_own_empty;
            showOwnCssStatus();
            // (the coloured editor shows no placeholder: its hint below instead)
            if (field('mm-css-code') && text.value === '' && field('mm-css-status').textContent === '') {
                field('mm-css-status').textContent = t.css_own_empty;
            }
            return;
        }
        const part = ownCssParts.find((candidate) => candidate.key === key);
        const shown = part ? cssRulesOfPart(part.selector, ownCssMode() === 'plugin') : null;
        text.value = shown || '';
        text.placeholder = '';
        field('mm-css-status').textContent = shown === null ? t.css_not_here : (shown === '' ? t.css_no_rules : '');
    }

    /** Fills the tab "Expert" with the own CSS of $settings and shows it on the page. */
    function fillOwnCss(settings) {
        if (!ownCss || !field('mm-css-part')) {
            return;
        }
        ownCssDraft = Object.assign({}, cssObject(settings.css));
        if (field('mm-css-part').options.length === 0) {
            fillOwnCssParts();
        } else {
            markOwnCssParts();
        }
        // The view chosen last (also before loading the page); without one: a part with own CSS
        // shows it, else what was shown before ("GLPI default" at first)
        const rememberedMode = String(readStorage(ownCssChoiceKey)[1] || '');
        if (['glpi', 'plugin', 'own'].includes(rememberedMode) && !document.querySelector('input[name="mm-css-source"]:checked')) {
            setOwnCssMode(rememberedMode);
        } else if (ownCssDraft[field('mm-css-part').value]) {
            setOwnCssMode('own');
        } else if (!document.querySelector('input[name="mm-css-source"]:checked')) {
            setOwnCssMode('glpi');
        }
        renderOwnCss();
        showOwnCssLive(chosenOwnCss());
    }

    if (ownCss && field('mm-css-part')) {
        onElement('mm-css-part', 'change', () => {
            if (ownCssDraft[field('mm-css-part').value]) {
                setOwnCssMode('own');
            }
            rememberOwnCssChoice();
            renderOwnCss();
        });
        document.querySelectorAll('input[name="mm-css-source"]').forEach((radio) => radio.addEventListener('change', () => {
            rememberOwnCssChoice();
            renderOwnCss();
        }));
        // Typing: the own CSS of the part (also in "GLPI default" or "Menu Manager": it switches to
        // "Own CSS" with the text shown as the start), shown on the page at once
        onElement('mm-css-text', 'input', () => {
            if (ownCssMode() !== 'own') {
                setOwnCssMode('own');
                field('mm-css-text').placeholder = t.css_own_empty;
            }
            ownCssDraft[field('mm-css-part').value] = field('mm-css-text').value;
            markOwnCssParts();
            showOwnCssStatus();
            showOwnCssLive(chosenOwnCss());
        });
        // "Own appearance" switched (the fields were filled again before, see above)
        document.querySelectorAll('.mm-own-appearance').forEach((switcher) => switcher.addEventListener('change', () => showOwnCssLive(chosenOwnCss())));
        // Closed: the page shows the own CSS of the layout in the editor again – the one taken by
        // "Save" of the settings, else the one before (nothing typed here is kept)
        settingsElement.addEventListener('hidden.bs.modal', refreshOwnCssPreview);
        // The coloured editor: GLPI loads Monaco as a module, which runs only after the page is
        // read – started when the tab is first shown, or once the page has loaded
        onElement('mm-settings-tab-expert', 'shown.bs.tab', startCssCodeEditor);
        // All own CSS removed at once (after a question; taken with "Save", "Cancel" brings it back)
        onElement('mm-css-reset-all', 'click', () => {
            ask(t.css_reset_all_confirm, {danger: true, ok: t.css_reset_all}).then((confirmed) => {
                if (!confirmed) {
                    return;
                }
                ownCssDraft = {};
                markOwnCssParts();
                renderOwnCss();
                showOwnCssLive(chosenOwnCss());
                notify(t.css_reset_all_done, 'info');
            });
        });
        window.addEventListener('load', startCssCodeEditor);
    }

    // Names of CSS properties offered while typing in the coloured editor (Ctrl+Space or as you type)
    const CSS_PROPERTIES = ['align-items', 'animation', 'background', 'background-color', 'background-image', 'background-position',
        'background-repeat', 'background-size', 'border', 'border-bottom', 'border-color', 'border-left', 'border-radius', 'border-right',
        'border-style', 'border-top', 'border-width', 'box-shadow', 'color', 'cursor', 'display', 'filter', 'flex', 'font-family',
        'font-size', 'font-style', 'font-weight', 'gap', 'height', 'justify-content', 'letter-spacing', 'line-height', 'margin',
        'margin-bottom', 'margin-left', 'margin-right', 'margin-top', 'max-height', 'max-width', 'min-height', 'min-width', 'opacity',
        'outline', 'overflow', 'padding', 'padding-bottom', 'padding-left', 'padding-right', 'padding-top', 'text-align',
        'text-decoration', 'text-shadow', 'text-transform', 'transform', 'transition', 'visibility', 'white-space', 'width', 'z-index'];

    /**
     * The coloured editor of the own CSS: GLPI's code editor (Monaco, loaded for this tab by
     * config.html.twig) in place of the text field – colours of the syntax, line numbers, names of
     * properties offered while typing. The text field stays (hidden) as the source of everything
     * else: what is typed in the editor goes into it with an "input" event (the own CSS, its live
     * preview, the switch to "Own CSS"), and what the code puts into it (another part, "GLPI
     * default", …) shows in the editor. Not on touch screens (the editor is hard to use there) and
     * not without Monaco: then the plain text field stays.
     */
    function startCssCodeEditor() {
        const text = field('mm-css-text');
        const touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
        // (only once: started already, or being started)
        if (!text || field('mm-css-code') || touch || !window.GLPI || !window.GLPI.Monaco || typeof window.GLPI.Monaco.createEditor !== 'function') {
            return;
        }
        const holder = el('div', {class: 'form-control p-0 mt-2 mm-css-code', id: 'mm-css-code'});
        text.after(holder);
        window.GLPI.Monaco.createEditor('mm-css-code', 'css', text.value, CSS_PROPERTIES.map((name) => ({name: name, type: 'Property'})), {
            automaticLayout: true,
            minimap: {enabled: false},
            scrollBeyondLastLine: false,
            wordWrap: 'on',
            fontSize: 13,
            tabSize: 4,
            // (no "Ctrl+F" box, no context menu of the code editor: a field of a dialog)
            find: {addExtraSpaceOnTop: false, seedSearchStringFromSelection: 'never'},
            contextmenu: false,
            // Own CSS is a Pro function: read-only while the Pro functions are switched off
            readOnly: proFrozen,
        }).then((monacoEditor) => {
            const editor = monacoEditor.editor;
            // (at once: the code editor takes its place)
            text.classList.add('d-none');
            // The value of the text field: still the one of the browser, but setting it also sets the
            // editor (once, without echoing back: "syncing")
            const native = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value');
            let syncing = false;
            Object.defineProperty(text, 'value', {
                configurable: true,
                get: () => native.get.call(text),
                set: (value) => {
                    native.set.call(text, value);
                    if (!syncing && editor.getValue() !== value) {
                        syncing = true;
                        editor.setValue(value);
                        syncing = false;
                    }
                },
            });
            editor.setValue(native.get.call(text));
            editor.onDidChangeModelContent(() => {
                if (syncing) {
                    return;
                }
                native.set.call(text, editor.getValue());
                text.dispatchEvent(new Event('input', {bubbles: true}));
            });
            // Read-only while the layout takes the appearance of the next level (the fields of the
            // tab are disabled then)
            const followDisabled = () => editor.updateOptions({readOnly: text.matches(':disabled')});
            followDisabled();
            document.querySelectorAll('.mm-own-appearance').forEach((switcher) => switcher.addEventListener('change', followDisabled));
            // Laid out again when its tab is shown (hidden, it has no size)
            onElement('mm-settings-tab-expert', 'shown.bs.tab', () => editor.layout());
            editor.layout();
        }).catch(() => {
            // Monaco could not be loaded: the plain text field stays
            holder.remove();
            smoothToggle(text, false);
        });
    }

    onElement('mm-settings-save', 'click', () => {
        // The warning about switching the extra menu off is not answered yet: shown again first
        if (panelOffPending) {
            const tab = field('mm-settings-tab-options');
            if (tab && window.bootstrap) {
                window.bootstrap.Tab.getOrCreateInstance(tab).show();
            }
            field('mm-panel-off-warning').scrollIntoView({block: 'nearest'});
            field('mm-panel-off-ok').focus();
            return;
        }
        // The appearance goes into the layout (saved with it); checked first, so nothing is saved
        // while an own logo or image lacks its file
        const appearanceResult = applyAppearance();
        if (!appearanceResult.ok) {
            return;
        }
        if (appearanceResult.changed) {
            markDirty();
        }
        const body = new URLSearchParams();
        // (not a locked switch, e.g. "Hide Pro hints" while the licence does not fit: its stored value
        // stays as it is and applies again once the licence fits)
        settingsElement.querySelectorAll('input[type="checkbox"][data-mm-setting]:not(.mm-locked)').forEach((box) => body.set(box.dataset.mmSetting, box.checked ? 'on' : 'off'));
        settingsElement.querySelectorAll('input[type="radio"]:checked').forEach((radio) => body.set(radio.name.replace(/^mm-s-/, ''), radio.value));
        // "Show hidden hints again": on = the closed hints are shown again, off = all of them closed
        // (setting "hiding_hint")
        if (field('mm-s-hints-shown')) {
            body.set('hiding_hint', field('mm-s-hints-shown').checked ? 'show' : 'hide');
        }
        const versions = field('mm-s-max_versions');
        if (versions) {
            if (!versions.checkValidity()) {
                // The field is on the tab "General": shown first, so the browser can point to it
                const tab = field('mm-settings-tab-general');
                if (tab && window.bootstrap) {
                    window.bootstrap.Tab.getOrCreateInstance(tab).show();
                }
                versions.reportValidity();
                return;
            }
            // Only when changed: while the Pro functions are switched off the field shows the number
            // kept now (at most 5), and sending it would replace a higher setting that applies again
            // once they are unlocked
            if (versions.value !== String((data.settings || {}).max_versions || '')) {
                body.set('max_versions', versions.value);
            }
        }
        window.fetch(data.settings_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: body})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                return response.json();
            })
            .then((saved) => {
                // The extra menu is built when the page is loaded: a change (also of "fold_sync",
                // which panel.js reads then) shows after a reload
                const before = data.settings || {};
                const panelChanged = saved.panel !== undefined
                    && (before.panel !== saved.panel || before.fold_sync !== saved.fold_sync || (saved.panel_width !== undefined && before.panel_width !== saved.panel_width)
                        // the menus hiding at the edge come with the page too, and so do the
                        // favorites and "Frequently visited" in the footer bar or the user menu
                        // (setup.php, favorites.js) and the groups "Recently viewed" and "Frequently
                        // visited" of the menu (MenuRenderer): without the reload they only showed
                        // after the next page was opened
                        || Object.keys(saved).some((name) => (name.startsWith('autohide_') || ['favorites_place', 'recent_place', 'frequent', 'recent'].includes(name))
                            && before[name] !== undefined && before[name] !== saved[name])
                        // hints closed for good shown again: they come with the page
                        || (before.hiding_hint === 'hide' && saved.hiding_hint === 'show'));
                // All hints closed (switch "Show hidden hints again" off): gone at once
                if (saved.hiding_hint === 'hide' && field('mm-hiding-hint')) {
                    field('mm-hiding-hint').remove();
                }
                // More versions than kept without the Pro functions: limited, the message says so
                if (saved.max_versions_limited) {
                    notify(saved.max_versions_limited, 'warning');
                    delete saved.max_versions_limited;
                }
                data.settings = saved;
                // "Hide Pro hints": at once on this page (only with a licence, see editor.css)
                if (saved.hide_pro_hints !== undefined) {
                    const marker = document.getElementById('mm-pro-hints-hidden');
                    const hide = saved.hide_pro_hints === 'on' && !!data.pro && data.pro.hide_hints_lock === '';
                    if (hide && !marker) {
                        document.body.append(el('span', {id: 'mm-pro-hints-hidden', hidden: 'hidden'}));
                    } else if (!hide && marker) {
                        marker.remove();
                    }
                }
                return saveSync().then(saveStatsSwitch).then((statsChanged) => statsChanged || panelChanged);
            })
            .then((reloadNeeded) => {
                if (reloadNeeded && !dirty) {
                    // The extra menu and the numbers of the statistics come with the page
                    window.location.reload();
                    return;
                }
                if (reloadNeeded) {
                    // Unsaved changes of the menu: no reload (they would be lost)
                    notify(t.appearance_later, 'info');
                }
                if (appearanceResult.changed) {
                    // Shown in the preview at once, in GLPI after saving the menu
                    notify(t.appearance_with_layout, 'info');
                }
                if (settingsDialog) {
                    settingsDialog.hide();
                }
            })
            .catch((error) => {
                showSettingsError((error && error.message && !/^\d+$/.test(error.message)) ? error.message : t.settings_failed, '', null);
            });
    });

    /**
     * Shows a message of the settings: $tab (id, '' = none) is shown, and it stands right below
     * $concerned (a field), which is marked red until it is changed and gets the cursor. Without a
     * field it stands at the top of the settings, and the dialog scrolls there.
     */
    function showSettingsError(message, tab, concerned) {
        const box = field('mm-settings-error');
        smoothToggle(box, true);
        settingsElement.querySelectorAll('.mm-field-error').forEach((shown) => shown.remove());
        box.textContent = message;
        // Explained in the help: a link to its chapter (a refusal on a tab of the appearance, e.g.
        // of an uploaded logo or a missing file: the section of that tab)
        const tabSection = {'mm-settings-tab-appearance': 'appearance-glpi', 'mm-settings-tab-user': 'appearance-user', 'mm-settings-tab-panel': 'appearance-panel', 'mm-settings-tab-footer': 'appearance-footer', 'mm-settings-tab-header': 'appearance-header',
            'mm-settings-tab-expert': 'settings-own-css'}[tab] || '';
        const chapter = (tabSection && document.getElementById('mm-help-' + tabSection) ? tabSection : '') || helpFor(message);
        settingsElement.querySelectorAll('.is-invalid').forEach((marked) => marked.classList.remove('is-invalid'));
        if (tab && field(tab) && window.bootstrap) {
            window.bootstrap.Tab.getOrCreateInstance(field(tab)).show();
        }
        if (concerned && !concerned.closest('.d-none')) {
            concerned.classList.add('is-invalid');
            ['input', 'change'].forEach((type) => concerned.addEventListener(type, () => concerned.classList.remove('is-invalid'), {once: true}));
            concerned.focus({preventScroll: true});
            fieldError(settingsElement, concerned, message, chapter);
            return;
        }
        if (chapter) {
            box.append(' ', helpLink(chapter));
        }
        smoothToggle(box, false);
        const body = box.closest('.modal-body');
        if (body) {
            body.scrollTop = 0;
        }
        box.scrollIntoView({block: 'nearest'});
    }

    /** "Counted since …" or "Nothing counted yet" next to "Reset counts". */
    function showStatsSince() {
        field('mm-stats-since').textContent = data.stats_state.since ? t.stats_since.replace('%s', data.stats_state.since) : t.stats_none;
    }

    /** Request to the statistics (operation "on", "off" or "reset"); resolves with the new state. */
    function statsRequest(operation) {
        return window.fetch(data.stats_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({operation: operation})})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                return response.json();
            })
            .then((state) => {
                data.stats_state = {enabled: !!state.enabled, since: state.since || ''};
                return data.stats_state;
            });
    }

    /**
     * Saves the switch of the statistics if it was changed. Resolves with true then (the page is
     * loaded again: the numbers next to the entries come with it).
     */
    function saveStatsSwitch() {
        const switcher = field('mm-s-stats');
        if (!switcher || switcher.checked === !!data.stats_state.enabled) {
            return Promise.resolve(false);
        }
        return statsRequest(switcher.checked ? 'on' : 'off').then(() => true);
    }

    /** The part "Synchronise" of the settings as stored (see Sync). */
    function showSync(settings) {
        if (!field('mm-sync') || !settings) {
            return;
        }
        data.sync = settings;
        field('mm-sync-role-' + settings.role).checked = true;
        field('mm-sync-url').value = settings.url;
        field('mm-sync-key').value = settings.key;
        field('mm-sync-insecure').checked = !!settings.insecure;
        field('mm-sync-delete').checked = !!settings.delete;
        syncParts();
        const last = settings.last || {};
        field('mm-sync-status').textContent = last.date ? t.sync_status_ok.replace('%1$s', last.date).replace('%2$s', last.message || '') : (settings.role === 'target' ? t.sync_never : '');
    }

    /** What the chosen role needs: address and "Fetch now" to fetch, a key if it is not off. */
    function syncParts() {
        const role = (document.querySelector('input[name="mm-sync-role"]:checked') || {}).value;
        smoothToggle(field('mm-sync-url-part'), role !== 'target');
        smoothToggle(field('mm-sync-key-part'), role === 'off');
        smoothToggle(field('mm-sync-new-key'), role !== 'source');
        smoothToggle(field('mm-sync-copy-key'), role !== 'source');
        smoothToggle(field('mm-sync-pull'), role !== 'target');
    }

    /** Request to the settings of the synchronisation; resolves with the answer. */
    function syncRequest(values) {
        return window.fetch(data.sync_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams(values)})
            .then((response) => {
                if (!response.ok) {
                    // The server's reason where it gives one (e.g. 403: the synchronisation is a Pro
                    // function and the Pro functions are switched off), kept as "reason"
                    return response.json().catch(() => ({})).then((answer) => {
                        const error = new Error(String(response.status));
                        error.reason = answer && typeof answer.error === 'string' ? answer.error : '';
                        throw error;
                    });
                }
                return response.json();
            });
    }

    /**
     * Saves the fields of the synchronisation if they differ from what is stored, so no other button
     * leaves them behind ("Fetch now", saving the settings, the switch of the certificates). Resolves
     * with true; with false if they could not be saved (a message says why).
     */
    function saveSync() {
        if (!field('mm-sync')) {
            return Promise.resolve(true);
        }
        const values = {
            role: document.querySelector('input[name="mm-sync-role"]:checked').value,
            url: field('mm-sync-url').value,
            key: field('mm-sync-key').value,
            insecure: field('mm-sync-insecure').checked,
            delete: field('mm-sync-delete').checked,
        };
        // (the address and key of the other roles are not used: their fields do not count there)
        const stored = data.sync;
        if (values.role === stored.role && values.url === stored.url && values.key === stored.key && values.insecure === !!stored.insecure && values.delete === !!stored.delete) {
            return Promise.resolve(true);
        }
        return syncRequest({operation: 'save', ...values, insecure: values.insecure ? '1' : '0', delete: values.delete ? '1' : '0'}).then((answer) => {
            if (answer.error) {
                // The server names the field ("key": e.g. too short, "url": the address), else by the role
                const errorField = answer.field === 'key' || answer.field === 'url' ? answer.field : (values.role === 'target' ? 'url' : 'key');
                showSettingsError(answer.error, '', field('mm-sync-' + errorField));
                return false;
            }
            showSync(answer.settings);
            return true;
        }).catch(() => {
            notify(t.settings_failed, 'error');
            return false;
        });
    }

    if (field('mm-sync')) {
        document.querySelectorAll('input[name="mm-sync-role"]').forEach((radio) => radio.addEventListener('change', syncParts));
        ['mm-sync-insecure', 'mm-sync-delete'].forEach((id) => onElement(id, 'change', () => {
            if (document.querySelector('input[name="mm-sync-role"]:checked').value === 'target' && field('mm-sync-url').value !== '' && field('mm-sync-key').value !== '') {
                saveSync();
            }
        }));
        showSync(data.sync);
    }
    // The key into the clipboard; without the clipboard of the browser (pages over http) selected
    // and copied by the older way
    onElement('mm-sync-copy-key', 'click', () => {
        const input = field('mm-sync-key');
        const older = () => {
            input.select();
            return document.execCommand('copy') ? Promise.resolve() : Promise.reject(new Error('copy'));
        };
        (navigator.clipboard ? navigator.clipboard.writeText(input.value).catch(older) : older())
            .then(() => notify(t.sync_key_in_clipboard, 'info'))
            .catch(() => input.select());
    });
    onElement('mm-sync-new-key', 'click', () => {
        // A key is there already: the new one replaces it (once saved), and the other installations
        // cannot fetch any more until it is entered there – asked first, with "Cancel"
        (field('mm-sync-key').value !== '' ? ask(t.sync_key_replace, {danger: true, ok: t.sync_key_replace_ok}) : Promise.resolve(true)).then((ok) => {
            if (!ok) {
                return;
            }
            syncRequest({operation: 'key'}).then((answer) => {
                field('mm-sync-key').value = answer.key;
                notify(t.sync_key_copied, 'info');
            }).catch(() => notify(t.settings_failed, 'error'));
        });
    });
    onElement('mm-sync-save', 'click', () => {
        saveSync().then((saved) => {
            if (saved) {
                notify(t.sync_saved, 'info');
            }
        });
    });
    /**
     * Fetches from the source now ("Fetch now" in the settings, "Synchronise now" in the note at the
     * top; $save: the fields of the settings are saved first) with a spinner on $button. The result as
     * a message, the sentence about the last synchronisation in the note updated; when changes were
     * taken over the page is loaded again (see below).
     */
    function pullNow(button, save) {
        const done = busyButton(button);
        (save ? saveSync() : Promise.resolve(true)).then((saved) => (saved ? syncRequest({operation: 'pull'}) : null)).then((answer) => {
            done();
            if (!answer) {
                return;
            }
            showSync(answer.settings);
            if (answer.last_text && field('mm-sync-when')) {
                field('mm-sync-when').textContent = answer.last_text;
            }
            if (answer.error) {
                notify(answer.error, 'error');
                return;
            }
            const result = answer.result || {};
            notify(result.message || '', result.status === 'error' ? 'error' : 'info');
            // Something was taken over (layouts imported or deleted, settings; "changed", or the
            // status for an older answer): the editor and the menus still show the former state, so
            // the page is loaded again. Nothing changed ("unchanged", "error"): no reload
            const changed = typeof result.changed === 'boolean' ? result.changed : (result.status === 'ok' || result.status === 'warning');
            if (!changed) {
                return;
            }
            if (!dirty) {
                window.location.reload();
                return;
            }
            // Unsaved changes in the editor would be lost: asked first (own dialog); "Cancel" keeps
            // them, a hint says the page shows the former state until it is loaded again
            ask(t.sync_reload_unsaved, {ok: t.sync_reload_ok}).then((reload) => {
                if (reload) {
                    // (no question of the browser about leaving with unsaved changes: answered here)
                    dirty = false;
                    window.location.reload();
                } else {
                    notify(t.sync_reload_later, 'warning');
                }
            });
        }).catch((error) => {
            done();
            notify((error && error.reason) || t.settings_failed, 'error');
        });
    }

    // "Fetch now" in the settings: with what is in the fields now, not what was saved last
    onElement('mm-sync-pull', 'click', () => pullNow(field('mm-sync-pull'), true));
    // "Synchronise now" in the note at the top: as the settings are stored
    onElement('mm-sync-now', 'click', () => pullNow(field('mm-sync-now'), false));

    // "Versions kept per layout" while the Pro functions are switched off: at most the free number
    // (the field's "max"); going above it – arrow up or Page up at the highest number, the spin button
    // of the field there, typing a larger number – keeps that number and shows the note of the Pro
    // function "versions" at the field (the server limits it too, see SettingsController)
    const versionsField = field('mm-s-max_versions');
    if (versionsField && proFrozen) {
        const highest = Number(versionsField.max) || 5;
        const refuse = () => {
            versionsField.value = String(highest);
            // (once: a second call for the same field would close it again)
            if (!proNote || proNote.anchor !== versionsField) {
                showProNote(versionsField, 'versions');
            }
        };
        versionsField.addEventListener('keydown', (event) => {
            if ((event.key === 'ArrowUp' || event.key === 'PageUp') && Number(versionsField.value) >= highest) {
                event.preventDefault();
                refuse();
            }
        });
        versionsField.addEventListener('input', () => {
            if (Number(versionsField.value) > highest) {
                refuse();
            }
        });
        // The spin buttons fire no event at the highest number: a press on the upper half of the
        // right end of the field (where browsers draw the "up" arrow, about 24 px wide) counts as one
        versionsField.addEventListener('pointerup', (event) => {
            const box = versionsField.getBoundingClientRect();
            const rtl = getComputedStyle(versionsField).direction === 'rtl';
            const onSpinner = rtl ? event.clientX - box.left < 24 : box.right - event.clientX < 24;
            if (onSpinner && event.clientY < box.top + box.height / 2 && Number(versionsField.value) >= highest) {
                refuse();
            }
        });
    }

    onElement('mm-stats-reset', 'click', () => {
        ask(t.stats_reset_confirm, {danger: true, ok: t.reset_ok}).then((confirmed) => {
            if (!confirmed) {
                return;
            }
            statsRequest('reset').then(() => {
                // All counts are gone: no clicks, no "last click", no start day (see
                // ConfigController::statsData() for these keys)
                if (data.stats) {
                    data.stats.clicks = {};
                    data.stats.last = {};
                    data.stats.since = '';
                    data.stats.since_day = '';
                }
                showStatsSince();
                // Draws the menu again: the click badges of the entries show the empty counts
                render();
                notify(t.stats_reset_done, 'info');
            }).catch(() => notify(t.settings_failed, 'error'));
        });
    });

    // "Recently viewed": empties the user's list. The menu shows it after the page is loaded again:
    // at once without unsaved changes of the editor (they would be lost).
    onElement('mm-recent-clear', 'click', () => {
        window.fetch(data.settings_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({clear_recent: '1'})})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                if (dirty) {
                    notify(t.recent_cleared_later, 'info');
                    return;
                }
                notify(t.recent_cleared, 'info');
                window.setTimeout(() => window.location.reload(), 800);
            })
            .catch(() => notify(t.settings_failed, 'error'));
    });

    // "Frequently visited" (tab Personal): forgets the user's counts. The menu shows it after the
    // page is loaded again: at once without unsaved changes of the editor (they would be lost).
    onElement('mm-frequent-clear', 'click', () => {
        window.fetch(data.settings_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({clear_frequent: '1'})})
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                if (dirty) {
                    notify(t.frequent_cleared_later, 'info');
                    return;
                }
                notify(t.frequent_cleared, 'info');
                window.setTimeout(() => window.location.reload(), 800);
            })
            .catch(() => notify(t.settings_failed, 'error'));
    });

    // Chapter of the help the user opened last (in the browser), shown again by the button "Help".
    // Chapters opened by the "?" of a dialog are not remembered (helpByButton: that chapter).
    const helpKey = 'menumanager.help';
    // Section of a chapter to scroll to once its chapter is open (see openHelp())
    let helpSection = null;
    let helpByButton = '';

    /**
     * Opens the help (side panel) with a chapter expanded, e.g. "links" from the dialog of a link;
     * without a chapter the one read last (else "Getting started"). It lies above open dialogs, so
     * it can be read next to them.
     */
    function openHelp(chapter) {
        // A section of a chapter (e.g. "appearance-footer", a tab of the settings): its chapter is
        // opened and the section scrolled to the top
        const sectionElement = chapter ? document.getElementById('mm-help-' + chapter) : null;
        helpSection = null;
        // (also a question of a FAQ – its <dt> has the id – and a paragraph about one option with an
        // anchor of its own, see the macro "paragraph" in help.html.twig)
        if (sectionElement && (sectionElement.classList.contains('mm-help-section') || sectionElement.classList.contains('mm-help-anchor') || sectionElement.matches('.mm-help-faq dt'))) {
            helpSection = sectionElement;
            // The chapter: "mm-help-<key>" of the accordion item around the section
            chapter = sectionElement.closest('.accordion-item').id.replace(/^mm-help-/, '');
        }
        if (!chapter) {
            const last = readStorage(helpKey)[0];
            chapter = typeof last === 'string' && document.getElementById('mm-help-' + last + '-body') ? last : 'start';
        }
        const panel = field('mm-help');
        if (!panel || !window.bootstrap) {
            return;
        }
        linkHelpReferences(panel);
        // Directly in <body>: inside the page it would be in the stacking context of GLPI's page
        // and stay below the dialogs
        if (panel.parentElement !== document.body) {
            document.body.append(panel);
            // Reading its width makes the browser lay it out at its new place (outside the window)
            // now; otherwise the first opening would start without that position and not slide in
            void panel.offsetWidth;
        }
        window.bootstrap.Offcanvas.getOrCreateInstance(panel).show();
        const body = document.getElementById('mm-help-' + chapter + '-body');
        if (body && !body.classList.contains('show')) {
            helpByButton = chapter;
        }
        if (body) {
            if (body.classList.contains('show')) {
                // Already open: only scrolled there (else "shown.bs.collapse" below does it)
                scrollHelpTo(helpSection || document.getElementById('mm-help-' + chapter));
                helpSection = null;
            } else {
                window.bootstrap.Collapse.getOrCreateInstance(body, {toggle: false}).show();
            }
        }
    }

    /**
     * A text for the search of the help: lower case, "ä", "ö", "ü" as "ae", "oe", "ue", "ß" as "ss",
     * other accents left out ("é" → "e") – so "ae" and "ä" find each other. "map": for every
     * character of the result the position of the character of $text it comes from (to mark the
     * words found in the original text).
     */
    function helpFold(text) {
        let folded = '';
        const map = [];
        for (let index = 0; index < text.length; index++) {
            const lower = text[index].toLowerCase();
            const special = {'ä': 'ae', 'ö': 'oe', 'ü': 'ue', 'ß': 'ss'}[lower];
            // NFD splits a letter from its accents; "̀-ͯ" are the accents, left out
            const plain = special || lower.normalize('NFD').replace(/[̀-ͯ]/g, '');
            for (const character of plain) {
                folded += character;
                map.push(index);
            }
        }
        return {text: folded, map: map};
    }

    // What the search of the help looks through, made once on the first search (see helpIndex())
    let helpSearchIndex = null;

    /**
     * The parts of the help for the search: the introduction of each chapter, each section and each
     * question of the FAQ – key (for openHelp()), title, text (without the stars) and both folded.
     */
    function helpIndex(panel) {
        if (helpSearchIndex) {
            return helpSearchIndex;
        }
        // The text of $nodes without the ratings ("Was this helpful?" and the stars) and the badges
        // "PRO" of the headings
        const textOf = (nodes) => nodes.map((node) => {
            const copy = node.cloneNode(true);
            copy.querySelectorAll('.mm-rate, [class*="mm-pro"]').forEach((rate) => rate.remove());
            return copy.textContent;
        }).join(' ').replace(/\s+/g, ' ').trim();
        const parts = [];
        panel.querySelectorAll('#mm-help-chapters > .accordion-item').forEach((item) => {
            const key = item.id.replace(/^mm-help-/, '');
            const chapterTitle = textOf([item.querySelector('.accordion-button')]);
            const body = item.querySelector('.accordion-body');
            // The introduction: the paragraphs right in the chapter
            parts.push({key: key, title: chapterTitle, text: textOf(Array.from(body.querySelectorAll(':scope > p')))});
            body.querySelectorAll(':scope > .mm-help-section').forEach((section) => {
                const heading = section.querySelector(':scope > h4, :scope > h5');
                parts.push({key: section.id.replace(/^mm-help-/, ''), title: heading ? textOf([heading]) : chapterTitle,
                    chapter: chapterTitle, text: textOf(Array.from(section.children).filter((child) => child !== heading))});
            });
            // Paragraphs with their own sub-heading (in the chapter or in a section)
            body.querySelectorAll('.mm-help-sub').forEach((sub) => {
                const heading = sub.querySelector(':scope > h5');
                parts.push({key: sub.id.replace(/^mm-help-/, ''), title: heading ? textOf([heading]) : chapterTitle,
                    chapter: chapterTitle, text: textOf(Array.from(sub.children).filter((child) => child !== heading))});
            });
            body.querySelectorAll(':scope > .mm-help-faq > dt').forEach((question) => {
                const answer = question.nextElementSibling;
                parts.push({key: question.id.replace(/^mm-help-/, ''), title: textOf([question]),
                    chapter: chapterTitle, text: answer ? textOf([answer]) : ''});
            });
        });
        parts.forEach((part) => {
            part.foldedTitle = helpFold(part.title).text;
            part.folded = helpFold(part.text);
        });
        helpSearchIndex = parts.filter((part) => part.title !== '' || part.text !== '');
        return helpSearchIndex;
    }

    /** $text as nodes with the parts of $ranges ([start, end] in $text) in <mark>. */
    function helpMarked(text, ranges) {
        const nodes = [];
        let last = 0;
        ranges.sort((a, b) => a[0] - b[0]).forEach(([start, end]) => {
            if (start < last) {
                return;
            }
            nodes.push(document.createTextNode(text.substring(last, start)), el('mark', {text: text.substring(start, end)}));
            last = end;
        });
        nodes.push(document.createTextNode(text.substring(last)));
        return nodes;
    }

    /** Where the words of the search are in $folded (helpFold() of $text): [start, end] in $text. */
    function helpRanges(folded, words) {
        const ranges = [];
        words.forEach((word) => {
            let at = folded.text.indexOf(word);
            while (at >= 0 && ranges.length < 50) {
                ranges.push([folded.map[at], folded.map[at + word.length - 1] + 1]);
                at = folded.text.indexOf(word, at + word.length);
            }
        });
        return ranges;
    }

    // The words of the last search: marked in the part of the help a result opens
    let helpSearchWords = [];
    // Ends a search of the help (field emptied, the chapters back, the words found no longer marked);
    // set by helpSearch(), used when a "?" opens the help at another part
    let resetHelpSearch = () => {};

    /**
     * The search of the help (field at its top): while something is typed (a short pause after the
     * last key), the parts containing all words – in the title or the text, case, umlauts ("ä" =
     * "ae") and accents not counting – are listed instead of the chapters, titles first, each with a
     * short piece of text around the first word found, the words marked. A result opens its part
     * (openHelp(), scrolled there gently) and marks the words there. Escape empties the field (a
     * second Escape closes the help); ↓ goes to the results, ↑ / ↓ move in them, Enter opens one.
     */
    function helpSearch() {
        const panel = field('mm-help');
        const input = field('mm-help-search');
        if (!panel || !input) {
            return;
        }
        const results = field('mm-help-results');
        const nothing = field('mm-help-nothing');
        const chapters = field('mm-help-chapters');
        const count = field('mm-help-search-count');
        let timer = 0;
        const unmark = () => panel.querySelectorAll('mark.mm-help-hit').forEach((mark) => mark.replaceWith(document.createTextNode(mark.textContent)));
        const run = () => {
            unmark();
            const words = helpFold(input.value).text.split(/\s+/).filter((word) => word !== '');
            helpSearchWords = words;
            results.replaceChildren();
            if (words.length === 0) {
                results.classList.add('d-none');
                nothing.classList.add('d-none');
                chapters.classList.remove('d-none');
                count.textContent = '';
                return;
            }
            linkHelpReferences(panel);
            const found = helpIndex(panel)
                .filter((part) => words.every((word) => part.foldedTitle.includes(word) || part.folded.text.includes(word)))
                // Parts with a word in the title first, then in the order of the help
                .map((part, order) => ({part: part, rank: (words.some((word) => part.foldedTitle.includes(word)) ? 0 : 1000) + order}))
                .sort((a, b) => a.rank - b.rank)
                .slice(0, 40)
                .map((entry) => entry.part);
            found.forEach((part) => {
                // About 40 characters before the first word found in the text and 120 after it
                const ranges = helpRanges(part.folded, words);
                const first = ranges.length > 0 ? Math.min(...ranges.map((range) => range[0])) : 0;
                const start = Math.max(0, first - 40);
                const end = Math.min(part.text.length, first + 120);
                const piece = part.text.substring(start, end);
                const pieceRanges = ranges.filter((range) => range[0] >= start && range[1] <= end).map(([a, b]) => [a - start, b - start]);
                const titleRanges = helpRanges(helpFold(part.title), words);
                const button = el('button', {type: 'button', class: 'list-group-item list-group-item-action mm-help-result', 'data-mm-help-result': part.key}, [
                    el('div', {class: 'mm-help-result-title'}, helpMarked(part.title, titleRanges)),
                    part.chapter ? el('div', {class: 'form-hint mm-help-result-chapter', text: part.chapter}) : null,
                    piece !== '' ? el('div', {class: 'mm-help-result-text'}, [start > 0 ? '… ' : '', ...helpMarked(piece, pieceRanges), end < part.text.length ? ' …' : '']) : null,
                ].filter(Boolean));
                results.append(button);
            });
            chapters.classList.add('d-none');
            // The results from their start (the help may have been scrolled down)
            const scroller = input.closest('.offcanvas-body');
            if (scroller) {
                scroller.scrollTop = 0;
            }
            results.classList.toggle('d-none', found.length === 0);
            nothing.classList.toggle('d-none', found.length > 0);
            count.textContent = (found.length === 1 ? count.dataset.mmOne : count.dataset.mmMany).replace('%d', String(found.length));
        };
        // The X in the field (shown only while something is typed): empties it at once, the cursor
        // stays in the field
        const clearButton = field('mm-help-search-clear');
        const showClear = () => {
            if (clearButton) {
                clearButton.classList.toggle('d-none', input.value === '');
            }
        };
        const clear = () => {
            input.value = '';
            run();
            showClear();
        };
        if (clearButton) {
            clearButton.addEventListener('click', () => {
                window.clearTimeout(timer);
                clear();
                input.focus();
            });
        }
        resetHelpSearch = () => {
            window.clearTimeout(timer);
            helpSearchWords = [];
            if (input.value !== '') {
                clear();
            }
            unmark();
        };
        // Marks the words of the search in $element (text nodes only; not in the ratings)
        const markIn = (element, words) => {
            if (!element || words.length === 0) {
                return;
            }
            const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
            const nodes = [];
            while (walker.nextNode()) {
                if (!walker.currentNode.parentElement.closest('.mm-rate, mark')) {
                    nodes.push(walker.currentNode);
                }
            }
            nodes.forEach((node) => {
                const ranges = helpRanges(helpFold(node.nodeValue), words);
                if (ranges.length > 0) {
                    const parts = helpMarked(node.nodeValue, ranges);
                    parts.forEach((part) => {
                        if (part.nodeName === 'MARK') {
                            part.className = 'mm-help-hit';
                        }
                    });
                    node.replaceWith(...parts);
                }
            });
        };
        input.addEventListener('input', () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(run, 200);
            showClear();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && input.value !== '') {
                // Only the field: the help stays open
                event.preventDefault();
                event.stopPropagation();
                clear();
            } else if (event.key === 'ArrowDown' && results.firstElementChild) {
                event.preventDefault();
                results.firstElementChild.focus();
            } else if (event.key === 'Enter' && results.firstElementChild) {
                event.preventDefault();
                results.firstElementChild.click();
            }
        });
        results.addEventListener('keydown', (event) => {
            const current = event.target instanceof Element ? event.target.closest('.mm-help-result') : null;
            if (!current) {
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const next = event.key === 'ArrowDown' ? current.nextElementSibling : current.previousElementSibling;
                (next || (event.key === 'ArrowUp' ? input : current)).focus();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                input.focus();
                clear();
            }
        });
        results.addEventListener('click', (event) => {
            const result = event.target instanceof Element ? event.target.closest('.mm-help-result') : null;
            if (!result) {
                return;
            }
            const words = helpSearchWords;
            const key = result.dataset.mmHelpResult;
            // The chapters back, the part opened and scrolled to; the words marked there
            input.value = '';
            showClear();
            results.classList.add('d-none');
            nothing.classList.add('d-none');
            chapters.classList.remove('d-none');
            count.textContent = '';
            const target = document.getElementById('mm-help-' + key);
            // (a question of the FAQ: its answer too)
            markIn(target, words);
            if (target && target.matches('dt')) {
                markIn(target.nextElementSibling, words);
            } else if (target && target.classList.contains('accordion-item')) {
                markIn(target.querySelector('.accordion-body'), words);
            }
            openHelp(key);
        });
    }

    // (the help comes after this script in the page: set up once the page is read)
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', helpSearch);
    } else {
        helpSearch();
    }

    /**
     * References in the texts of the help to other parts of it: "[[<key>|<words>]]" (see
     * help.html.twig) becomes a link with the words that opens that part ("data-mm-help", handled
     * like a "?" button: its chapter opens and the help scrolls gently to it). A part not shown to
     * this user (e.g. a section for administrators) leaves the words as plain text. Once per page.
     */
    function linkHelpReferences(panel) {
        if (panel.dataset.mmReferences) {
            return;
        }
        panel.dataset.mmReferences = '1';
        // "[[" + optionally "glpi:" + a key (lowercase letters, digits, "-") + "|" + the words (anything
        // but "]") + "]]"; group 1 = "glpi:" or nothing, group 2 = the key, group 3 = the words
        const pattern = /\[\[(glpi:)?([a-z0-9-]+)\|([^\]]+)\]\]/g;
        const walker = document.createTreeWalker(panel, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) {
            if (walker.currentNode.nodeValue.includes('[[')) {
                nodes.push(walker.currentNode);
            }
        }
        nodes.forEach((node) => {
            const text = node.nodeValue;
            const parts = [];
            let last = 0;
            let match;
            pattern.lastIndex = 0;
            while ((match = pattern.exec(text)) !== null) {
                parts.push(document.createTextNode(text.substring(last, match.index)));
                if (match[1]) {
                    // A place in GLPI ("[[glpi:profiles|…]]"): its address from the server
                    // (ConfigController::glpiLinks(), only where the user may open it), in a new tab –
                    // the editor may have unsaved changes; without an address the words only
                    const url = (data.glpi_links || {})[match[2]] || '';
                    if (url) {
                        const link = el('a', {href: url, target: '_blank', rel: 'noopener', class: 'mm-help-glpi', text: match[3]});
                        // (the prices: with the way back of a bought licence, see openProPrices())
                        if (match[2] === 'prices') {
                            link.dataset.mmProBuy = '';
                        }
                        link.append(el('i', {class: 'ti ti-external-link ms-1', 'aria-hidden': 'true'}));
                        parts.push(link);
                    } else {
                        parts.push(document.createTextNode(match[3]));
                    }
                    last = pattern.lastIndex;
                    continue;
                }
                const target = document.getElementById('mm-help-' + match[2]);
                parts.push(target && target.closest('#mm-help')
                    ? el('a', {href: '#mm-help-' + match[2], class: 'mm-help-ref', 'data-mm-help': match[2], text: match[3]})
                    : document.createTextNode(match[3]));
                last = pattern.lastIndex;
            }
            parts.push(document.createTextNode(text.substring(last)));
            node.replaceWith(...parts);
        });
    }

    // Also when the help is opened in another way than by openHelp() (Bootstrap's own toggles)
    document.addEventListener('show.bs.offcanvas', (event) => {
        if (event.target instanceof Element && event.target.id === 'mm-help') {
            linkHelpReferences(event.target);
        }
    });

    /**
     * Marks the part of the help a "?" or a reference led to for a moment (a light background that
     * fades, editor.css), so the eye finds it – above all a paragraph or a question inside a section.
     */
    function markHelpTarget(element) {
        if (!element || element.classList.contains('accordion-item')) {
            return;
        }
        element.classList.remove('mm-help-target');
        // (read once, so the animation starts again when the same part is chosen twice)
        void element.offsetWidth;
        element.classList.add('mm-help-target');
        window.setTimeout(() => element.classList.remove('mm-help-target'), 2000);
    }

    // ---- A layout from the source of the synchronisation (data.sync_locked) ----

    /**
     * Locks the buttons that would change the layout shown (save, import, templates, reset, restoring a
     * version, adding, cleaning up, choosing several, undo/redo): marked as locked but clickable, a
     * click only gives the reason (in the capture phase, before their own handlers). The tabs of the
     * appearance in the settings belong to the layout too: locked with the reason at their top. Personal
     * settings, the licence, the synchronisation and everything else of this installation stay free.
     */
    function lockSyncedLayout() {
        const selector = '#mm-save, #mm-save-top, #mm-import, #mm-templates-open, #mm-add-sector, #mm-cleanup-open, #mm-undo, #mm-redo, #mm-select-mode, .mm-reset, button[name="operation"][value="restore"]';
        document.querySelectorAll(selector).forEach((control) => {
            control.classList.add('mm-locked');
            control.setAttribute('aria-disabled', 'true');
            control.title = data.sync_locked;
            // (disabled ones, e.g. undo, could not say why)
            control.disabled = false;
        });
        document.addEventListener('click', (event) => {
            const control = event.target instanceof Element ? event.target.closest(selector) : null;
            if (control) {
                event.preventDefault();
                event.stopImmediatePropagation();
                notify(data.sync_locked, 'warning');
            }
        }, true);
        // The tabs of the appearance (also "Expert"): their fields locked, the reason at their top
        document.querySelectorAll('#mm-settings .tab-pane:has(.mm-own-appearance)').forEach((pane) => {
            pane.querySelectorAll('input, select, textarea, button:not(.mm-help-button):not(.mm-pro-badge)').forEach((control) => {
                control.disabled = true;
            });
            pane.prepend(el('div', {class: 'alert alert-warning py-2 mm-sync-locked-hint', role: 'status', text: data.sync_locked}));
        });
    }

    if (data.sync_locked) {
        lockSyncedLayout();
    }
    // "Stop the synchronisation" in the note at the top: the settings on the tab General (where it is
    // switched off; the layouts it brought then become local and can be changed again)
    onElement('mm-sync-stop', 'click', () => {
        settingsStartTab = 'mm-settings-tab-general';
        if (field('mm-settings-open')) {
            field('mm-settings-open').click();
        }
    });

    // "?licence=1" in the address (the page after buying, LicenceController::licenceReturn()): the
    // settings open on the tab Licence, with the cursor in its first empty field (see openLicence())
    if (new URLSearchParams(window.location.search).get('licence') === '1') {
        window.addEventListener('load', () => openLicence());
    }

    // "?help=<chapter>" in the address (links of messages of the server, see
    // ConfigController::withHelp()): that chapter of the help opens with the page. The help panel may
    // come after this script in the page: once it is loaded.
    // ^[a-z-]+$ = only lowercase letters and "-", as the keys of the chapters
    const helpAsked = new URLSearchParams(window.location.search).get('help') || '';
    if (/^[a-z-]+$/.test(helpAsked)) {
        window.addEventListener('load', () => {
            if (document.getElementById('mm-help-' + helpAsked)) {
                openHelp(helpAsked);
            }
        });
    }

    /**
     * Scrolls the help gently so that a chapter is at its top (without motion if the user asked
     * the system for reduced motion).
     */
    function scrollHelpTo(chapterElement) {
        const scroller = chapterElement ? chapterElement.closest('.offcanvas-body') : null;
        if (!scroller) {
            return;
        }
        // Position of the chapter inside the scrolled area: its distance to the top of the visible
        // part plus what is scrolled already
        // (below the search field, which stays at the top of the help while it scrolls)
        const search = scroller.querySelector('.mm-help-search');
        const covered = search ? search.offsetHeight : 0;
        const wanted = () => Math.round(chapterElement.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop - covered);
        // Near the end of the help (e.g. a section of the last chapters) it could not get to the top:
        // as much room below as missing (an empty block at the end, set anew for every jump)
        let spacer = document.getElementById('mm-help-spacer');
        if (!spacer) {
            spacer = el('div', {id: 'mm-help-spacer', 'aria-hidden': 'true'});
            scroller.append(spacer);
        }
        spacer.style.height = '0px';
        spacer.style.height = Math.max(0, wanted() - (scroller.scrollHeight - scroller.clientHeight)) + 'px';
        const target = () => Math.max(0, Math.min(scroller.scrollHeight - scroller.clientHeight, wanted()));
        const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        scroller.scrollTo({top: target(), behavior: reduced ? 'auto' : 'smooth'});
        markHelpTarget(chapterElement);
        // The chapter closed by the accordion may still be shrinking (or the panel still sliding in)
        // while the help scrolls, so the chapter can end up below the top: measured again when the
        // scrolling has ended (or after a moment, for browsers without "scrollend") and put there
        // – unless the user scrolls the help themselves meanwhile (wheel, finger, keys)
        let userScrolled = false;
        const byUser = () => {
            userScrolled = true;
        };
        const userEvents = ['wheel', 'touchstart', 'keydown'];
        userEvents.forEach((type) => scroller.addEventListener(type, byUser, {passive: true}));
        const correct = () => {
            if (!userScrolled && Math.abs(scroller.scrollTop - target()) > 2) {
                scroller.scrollTo({top: target(), behavior: 'auto'});
            }
        };
        scroller.addEventListener('scrollend', correct);
        window.setTimeout(() => {
            correct();
            scroller.removeEventListener('scrollend', correct);
            userEvents.forEach((type) => scroller.removeEventListener(type, byUser));
        }, 900);
    }

    // A chapter opened (by a "?" button or by its heading in the help): once it is open and the
    // chapter closed by the accordion is gone, it moves gently to the top of the help
    // (on the document: the help panel may come after this script in the page, and is moved into
    // <body> when opened)
    document.addEventListener('shown.bs.collapse', (event) => {
        if (event.target instanceof Element && event.target.closest('#mm-help')) {
            // A section asked for (see openHelp()) inside the chapter just opened, else the chapter
            const item = event.target.closest('.accordion-item');
            scrollHelpTo(helpSection && item.contains(helpSection) ? helpSection : item);
            helpSection = null;
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const button = target ? target.closest('[data-mm-help]') : null;
        if (button) {
            event.preventDefault();
            // A search made before ends: the part asked for is shown among the chapters (else the
            // results would stay in front of it, and the words of the old search marked)
            resetHelpSearch();
            openHelp(button.dataset.mmHelp);
            return;
        }
        // A click outside the open help closes it. The panel has no backdrop on purpose: the click
        // still does what it is for (e.g. in the dialog next to the help)
        const panel = field('mm-help');
        // (not a click in a dialog above the help, e.g. the feedback of a rating, and never while the
        // help is pinned: then it stays open next to the page)
        if (panel && target && panel.classList.contains('show') && !panel.contains(target) && !target.closest('.mm-above-help') && !helpDocked() && window.bootstrap) {
            window.bootstrap.Offcanvas.getOrCreateInstance(panel).hide();
        }
    });

    // ---- Pinned help: a side panel next to the editor and its dialogs ----

    // Pinned state in the browser (per user of this browser): [pinned (1/0), open when the page was
    // left (1/0), width in px (0 = default)] – a pinned help that was open comes back with the page
    const helpPinKey = 'menumanager.help-pin';
    // Pinning only in windows of at least 992 px (Bootstrap's "lg"): narrower, the help would leave
    // too little room and lies over the page as usual (the pin button is hidden there, see the template)
    const helpWide = window.matchMedia ? window.matchMedia('(min-width: 992px)') : {matches: true, addEventListener: () => {}};
    const helpPinState = (() => {
        const stored = readStorage(helpPinKey);
        return {pinned: stored[0] === 1, open: stored[1] === 1, width: Number(stored[2]) || 0};
    })();
    const saveHelpPin = () => writeStorage(helpPinKey, [helpPinState.pinned ? 1 : 0, helpPinState.open ? 1 : 0, Math.round(helpPinState.width)]);

    /** True while the help is pinned and the window wide enough for it (it then stays open). */
    function helpDocked() {
        return helpPinState.pinned && helpWide.matches;
    }

    /**
     * Shows the pinned state: <body> gets "mm-help-docked" while the pinned help is open (editor.css
     * then ends the page and the dialogs left of it), the width of the help, and the pin button
     * pressed or not (with the label of what a click does).
     */
    function showHelpPin() {
        const panel = field('mm-help');
        if (!panel) {
            return;
        }
        // (also while it is sliding in: "showing", before Bootstrap gives it "show")
        const open = panel.classList.contains('show') || panel.classList.contains('showing');
        document.body.classList.toggle('mm-help-docked', helpDocked() && open);
        if (helpPinState.width > 0) {
            // (kept within the limits of the current window, which may be narrower than when it was set)
            document.documentElement.style.setProperty('--mm-help-width', helpWidthAllowed(helpPinState.width) + 'px');
        } else {
            document.documentElement.style.removeProperty('--mm-help-width');
        }
        const button = field('mm-help-pin');
        if (button) {
            button.setAttribute('aria-pressed', helpPinState.pinned ? 'true' : 'false');
            const label = helpPinState.pinned ? button.dataset.mmUnpin : button.dataset.mmPin;
            button.title = label;
            button.setAttribute('aria-label', label);
            // (pinned: a filled pin, pressed; a click unpins it)
            button.querySelector('i').className = helpPinState.pinned ? 'ti ti-pinned-filled' : 'ti ti-pin';
        }
        fitPanelColumn();
    }

    /** The width a pinned help may have: at least 20rem (320 px), at most 60 % of the window. */
    function helpWidthAllowed(width) {
        return Math.round(Math.max(320, Math.min(window.innerWidth * 0.6, width)));
    }

    // ---- The extra menu beside the pinned help ----
    // The extra menu is a column from a width of the window (panel.css, "@media (min-width: 1400px)"
    // or the width set by the user). While the help is docked, the page has only the room left of it,
    // so the column is decided by that room: the media rules of the column in the plugin's stylesheets
    // (panel.css, appearance.css, autohide.css) get the width of the help added to their number, e.g.
    // "(min-width: 1400px)" becomes "(min-width: 1816px)" beside a help of 416 px. Below it the
    // extra menu is no column, as in a window of that width (its sections are in GLPI's menu again).
    // Media rules cannot use variables or classes, so they are changed in the browser's copy of the
    // stylesheets (CSSOM); the original text is kept to put it back.

    /** Media rules of the column: [{rule, width}], collected once (null = not yet). */
    let panelColumnRules = null;

    /**
     * Finds the media rules of the column of the extra menu. Their width is the one in panel.css
     * (its only "min-width" rule). Other rules of these stylesheets with the same number count only
     * if they are about the extra menu and do not place GLPI's menu itself (".sidebar {"): with the
     * width 992 px the rules of GLPI's menu as a column have the same number and must stay as they are.
     */
    function columnRules() {
        if (panelColumnRules !== null) {
            return panelColumnRules;
        }
        // Only the stylesheets with the column: panel.css, appearance.css and autohide.css of the
        // plugin ("…/plugins/menumanager/…/panel.css?…"); not editor.css or menumanager.css, whose
        // rules for the docked help and GLPI's menu may have the same number (992 px)
        const own = Array.from(document.styleSheets).filter((sheet) => /\/plugins\/menumanager\/(?:.*\/)?(?:panel|appearance|autohide)\.css(?:\?|$)/.test(sheet.href || ''));
        const rulesOf = (sheet) => {
            try {
                return Array.from(sheet.cssRules || []);
            } catch (error) {
                // (not readable yet, or from another origin)
                return [];
            }
        };
        // "(min-width: 1400px)" => 1400 (the browser writes it in this form)
        const minWidth = (rule) => {
            const match = rule.media ? /^\(min-width:\s*(\d+)px\)$/.exec(rule.media.mediaText) : null;
            return match ? Number(match[1]) : 0;
        };
        const panelSheet = own.find((sheet) => /\/panel\.css(\?|$)/.test(sheet.href));
        const panelRule = panelSheet ? rulesOf(panelSheet).find((rule) => minWidth(rule) > 0) : null;
        if (!panelRule) {
            // No extra menu for this user (panel.css not loaded): nothing to do
            panelColumnRules = [];
            return panelColumnRules;
        }
        const width = minWidth(panelRule);
        const found = [];
        // (media rules may be nested, e.g. in "@media (hover: hover)" of autohide.css)
        const walk = (rules) => rules.forEach((rule) => {
            if (minWidth(rule) === width && /mm-side-panel|i\.mm-panel|\.page::after/.test(rule.cssText) && !/\.sidebar\s*\{/.test(rule.cssText)) {
                found.push({rule, width});
            } else if (rule.cssRules) {
                walk(Array.from(rule.cssRules));
            }
        });
        own.forEach((sheet) => walk(rulesOf(sheet)));
        panelColumnRules = found;
        return found;
    }

    /** Width (px) the pinned and open help takes from the page; 0 while it is not docked. */
    function dockedHelpWidth() {
        if (!document.body.classList.contains('mm-help-docked')) {
            return 0;
        }
        const own = parseFloat(document.documentElement.style.getPropertyValue('--mm-help-width'));
        // (else the default of editor.css: 26rem)
        return own > 0 ? own : 26 * (parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16);
    }

    /**
     * The column of the extra menu by the room beside the docked help (see above); called whenever
     * the help is docked, undocked or changes its width. Only written when the number changes, so
     * dragging the edge of the help does not make the browser re-read the rules on every move.
     */
    function fitPanelColumn() {
        const extra = Math.round(dockedHelpWidth());
        columnRules().forEach((item) => {
            const media = '(min-width: ' + (item.width + extra) + 'px)';
            if (item.rule.media.mediaText !== media) {
                item.rule.media.mediaText = media;
            }
        });
        panelWidthHint();
    }

    /**
     * Sets up the pin of the help (once the page is read: the help comes after this script) – and
     * keeps the focus in the help while a dialog is open (see below).
     */
    function helpPin() {
        const panel = field('mm-help');
        if (!panel) {
            return;
        }
        // Bootstrap's dialogs keep the focus inside themselves: a "focusin" outside the open dialog
        // (listened on the document) puts it back on the first field of the dialog. The help lies
        // next to the dialog, outside it – so a click into its search field moved the cursor straight
        // back into the dialog, and nothing could be typed there (the help itself has no such trap:
        // no backdrop, the page may scroll). A "focusin" inside the help does not reach the document.
        panel.addEventListener('focusin', (event) => event.stopPropagation());

        const button = field('mm-help-pin');
        if (button) {
            button.addEventListener('click', () => {
                helpPinState.pinned = !helpPinState.pinned;
                helpPinState.open = helpPinState.pinned;
                saveHelpPin();
                showHelpPin();
            });
        }
        // Open or closed (also with Bootstrap's own close button): remembered for the next page load
        panel.addEventListener('show.bs.offcanvas', () => {
            helpPinState.open = true;
            saveHelpPin();
            // (before "showing" is set: docked from the start of the sliding)
            window.setTimeout(showHelpPin, 0);
        });
        panel.addEventListener('hide.bs.offcanvas', () => {
            helpPinState.open = false;
            saveHelpPin();
            document.body.classList.remove('mm-help-docked');
            fitPanelColumn();
        });
        // The window made narrower or wider than 992 px: docked or lying over the page; any other
        // change of its width: the width of the help within its limits again
        helpWide.addEventListener('change', showHelpPin);
        window.addEventListener('resize', () => {
            if (helpPinState.width > 0) {
                showHelpPin();
            }
        });

        // Width: the left edge dragged with the mouse or a finger (the pointer stays captured by the
        // edge until it is let go), or ← / → while the edge has the focus (16 px per key press)
        const edge = field('mm-help-resize');
        if (edge) {
            const setWidth = (width) => {
                helpPinState.width = helpWidthAllowed(width);
                showHelpPin();
            };
            edge.addEventListener('pointerdown', (event) => {
                event.preventDefault();
                edge.setPointerCapture(event.pointerId);
                edge.classList.add('mm-dragging');
                const move = (moved) => setWidth(window.innerWidth - moved.clientX);
                const stop = () => {
                    edge.classList.remove('mm-dragging');
                    edge.removeEventListener('pointermove', move);
                    edge.removeEventListener('pointerup', stop);
                    edge.removeEventListener('pointercancel', stop);
                    saveHelpPin();
                };
                edge.addEventListener('pointermove', move);
                edge.addEventListener('pointerup', stop);
                edge.addEventListener('pointercancel', stop);
            });
            edge.addEventListener('keydown', (event) => {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
                    return;
                }
                event.preventDefault();
                // ← makes the help wider (its edge moves left), → narrower
                setWidth(panel.getBoundingClientRect().width + (event.key === 'ArrowLeft' ? 16 : -16));
                saveHelpPin();
            });
        }
        showHelpPin();

        // Pinned and open when the page was left (e.g. after "Save"): open again at once, without
        // sliding in, at the chapter read last
        if (helpDocked() && helpPinState.open && window.bootstrap) {
            // Docked at once (Bootstrap marks the panel "showing" only a moment later): the page and
            // the extra menu take the room beside the help in the same paint as the help itself
            document.body.classList.add('mm-help-docked');
            fitPanelColumn();
            panel.classList.add('mm-help-instant');
            panel.addEventListener('shown.bs.offcanvas', () => panel.classList.remove('mm-help-instant'), {once: true});
            openHelp('');
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', helpPin);
    } else {
        helpPin();
    }

    // The chapter the user opens in the help is remembered
    // (listened on document: the panel comes after this script in the page; Bootstrap's events bubble)
    document.addEventListener('shown.bs.collapse', (event) => {
        const body = event.target instanceof Element ? event.target : null;
        if (!body || !body.closest('#mm-help')) {
            return;
        }
        // "mm-help-<chapter>-body" => "<chapter>"
        const chapter = body.id.replace(/^mm-help-/, '').replace(/-body$/, '');
        if (chapter === helpByButton) {
            helpByButton = '';
            return;
        }
        writeStorage(helpKey, [chapter]);
    });

    // ---- Ratings of the help: 1 to 5 stars below each chapter and question (see HelpRatings) ----
    // The stored ratings of the user are shown; a click rates again. 5 stars are only stored;
    // below 5 a dialog asks what was missing (name and e-mail optional) and the browser sends it
    // to developer-labs.com (data.feedback_url, php/feedback.php there), then it is stored too.
    let helpRatings = data.help_ratings || {};

    /** Shows the rating of one block: gold stars up to it, and the text below "Your rating …". */
    function showRating(box) {
        const rating = helpRatings[box.dataset.mmRate] || null;
        box.querySelectorAll('.mm-rate-star').forEach((star) => {
            const on = rating !== null && Number(star.dataset.mmStars) <= rating.rating;
            star.classList.toggle('mm-on', on);
            star.setAttribute('aria-pressed', rating !== null && Number(star.dataset.mmStars) === rating.rating ? 'true' : 'false');
            star.querySelector('i').className = on ? 'ti ti-star-filled' : 'ti ti-star';
        });
        const state = box.querySelector('.mm-rate-state');
        if (state) {
            // e.g. "Your rating: 3 of 5 was sent to the developer (2026-10-28)"; 5 stars are only
            // stored, so they have no word about sending: "Your rating: 5 of 5 (2026-10-28)"
            const text = rating === null ? '' : rating.rating >= 5 ? t.rate_yours : (rating.sent ? t.rate_sent : t.rate_not_sent);
            state.textContent = rating === null ? '' : text.replace('%1$d', String(rating.rating)).replace('%2$s', formatDate(rating.date));
            // Sent: in green, so it stands out (editor.css, readable in light and dark palettes)
            state.classList.toggle('mm-rate-sent', rating !== null && rating.rating < 5 && !!rating.sent);
        }
    }

    /** Stores a rating (POST helprating); resolves with true when stored. */
    function storeRating(key, stars, sent) {
        if (!data.help_rating_url) {
            return Promise.resolve(false);
        }
        const body = new URLSearchParams({key: key, rating: String(stars), sent: sent ? '1' : '0'});
        return window.fetch(data.help_rating_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: body})
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then((answer) => {
                helpRatings = answer.ratings || {};
                document.querySelectorAll('.mm-rate').forEach(showRating);
                return true;
            })
            .catch(() => {
                notify(t.rate_save_failed, 'error');
                return false;
            });
    }

    /**
     * Sends a comment to developer-labs.com (JSON, see php/feedback.php there: subject, message,
     * rating, optional name and e-mail address, language of the answer). Resolves with true when
     * it was accepted.
     */
    function sendFeedback(title, key, stars, values) {
        const language = String(data.language || 'en_GB');
        // Below the comment: what it is about, so the developer can find it – the part of the help
        // by its title and its key (the id in help.html.twig, e.g. "arrange" = "Arranging the menu")
        const context = 'Menu Manager ' + data.plugin_version + ', GLPI ' + data.glpi_version + ', ' + language + '\n'
            + t.rate_help_part + ': ' + title + ' (' + key + ')';
        // The points ticked (as the user read them), then the comment
        const reasons = (values.reasons || []).map((reason) => t['rate_' + reason] || reason);
        const text = [reasons.length > 0 ? t.rate_chosen + '\n' + reasons.map((reason) => '- ' + reason).join('\n') : '', values.message]
            .filter((part) => part !== '').join('\n\n');
        const body = {
            subject: ('Menu Manager: ' + title).substring(0, 200),
            message: text + '\n\n-- \n' + context,
            rating: stars,
            name: values.name,
            email: values.email,
            lang: language.startsWith('de') ? 'de' : 'en',
        };
        // No cookies or other data of GLPI go to the other website (credentials "omit")
        return window.fetch(data.feedback_url, {method: 'POST', credentials: 'omit', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify(body)})
            .then((response) => response.json().catch(() => ({})).then((answer) => ({ok: response.ok && answer.ok === true, message: answer.message || ''})))
            .catch(() => ({ok: false, message: ''}));
    }

    // Points that can be ticked in the feedback of a rating (texts "rate_<point>")
    const RATE_REASONS = ['unclear', 'too_long', 'too_short', 'mistakes', 'outdated', 'not_doable', 'not_working'];

    /** A click on a star: rate (and below 5 stars ask what was wrong and send it). */
    function rate(box, stars) {
        const key = box.dataset.mmRate;
        const title = box.dataset.mmRateTitle || key;
        if (stars === 5) {
            storeRating(key, 5, false).then((stored) => {
                if (stored) {
                    notify(t.rate_thanks, 'info');
                }
            });
            return;
        }
        if (!window.MenuManagerDialogs) {
            return;
        }
        window.MenuManagerDialogs.form({
            title: t.rate_title.replace('%s', title),
            message: t.rate_ask.replace('%d', String(stars)),
            fields: [
                // Points to tick (several), the comment optional – one of both is needed (validate)
                {name: 'reasons', label: t.rate_reasons, type: 'choices', options: RATE_REASONS.map((reason) => ({value: reason, label: t['rate_' + reason]}))},
                {name: 'message', label: t.rate_message, type: 'textarea', maxLength: 4000, rows: 4},
                {name: 'name', label: t.rate_name, maxLength: 100},
                {name: 'email', label: t.rate_email, type: 'email', maxLength: 254},
            ],
            note: t.rate_note,
            validate: (values) => (values.reasons.length === 0 && values.message === '' ? t.rate_need_one : ''),
            ok: t.rate_send,
            cancel: t.cancel,
            // Above the help (it lies above GLPI's dialogs, see editor.css)
            className: 'mm-above-help',
        }).then((values) => {
            // Cancelled: nothing is stored or sent
            if (values === null) {
                return;
            }
            box.classList.add('mm-busy');
            sendFeedback(title, key, stars, values)
                .then((result) => storeRating(key, stars, result.ok).then(() => result))
                .then((result) => {
                    if (result.ok) {
                        notify(result.message || t.rate_thanks, 'info');
                    } else {
                        notify(t.rate_failed + (result.message ? ' ' + result.message : ''), 'error');
                    }
                })
                .finally(() => box.classList.remove('mm-busy'));
        });
    }

    // The help panel comes after this script in the page: set up once the document is loaded
    const setUpRatings = () => document.querySelectorAll('.mm-rate').forEach((box) => {
        showRating(box);
        const stars = Array.from(box.querySelectorAll('.mm-rate-star'));
        stars.forEach((star) => {
            // While the mouse is over a star: it and the ones before it light up
            star.addEventListener('mouseenter', () => stars.forEach((other) => other.classList.toggle('mm-hover', Number(other.dataset.mmStars) <= Number(star.dataset.mmStars))));
            star.addEventListener('click', (event) => {
                event.preventDefault();
                rate(box, Number(star.dataset.mmStars));
            });
        });
        box.querySelector('.mm-rate-stars').addEventListener('mouseleave', () => stars.forEach((other) => other.classList.remove('mm-hover')));
        // Without a place to store them (column missing: plugin not updated yet), no stars
        if (!data.help_rating_url) {
            box.hidden = true;
        }
    });
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setUpRatings);
    } else {
        setUpRatings();
    }

    // ---- Pro functions (see Pro, Licence and pro_badge.html.twig) ----
    // The badges "PRO" (and the button "Pro", the badge at the top) show a note on the state of the
    // Pro functions (data.pro): during the trial how many days are left, after it that it has ended,
    // or unlocked until when; with "See all Pro functions" (the
    // website: comparison and prices) while not unlocked (in GLPI's green, "btn-success", which
    // follows the palette – close to the green of Developer Labs) and "Enter licence key" (settings,
    // tab Info). A second click, a click elsewhere or Escape closes it.
    let proNote = null;
    // Other Pro functions named in the note (the website shows all of them)
    const PRO_SHOWN = 4;

    /** A badge "PRO" in the colour of the state (also for the parts the editor builds, e.g. the header). */
    function proBadge(feature) {
        if (!data.pro) {
            return null;
        }
        const label = t.pro_feature.replace('%s', (data.pro.features || {})[feature] || feature);
        return el('button', {type: 'button', class: 'mm-pro-badge ' + (data.pro.state === 'licensed' ? 'mm-pro-on' : 'mm-pro-off'), 'data-mm-pro': feature,
            title: label, 'aria-label': label, 'aria-haspopup': 'dialog', 'aria-expanded': 'false'}, [el('i', {class: 'ti ti-crown', 'aria-hidden': 'true'}), el('span', {text: 'PRO'})]);
    }

    /** The content of the note for the state of the Pro functions ($feature: key of the badge's function, '' = all). */
    function proNoteContent(pro, feature) {
        const box = el('div');
        // One function (its badge) or all of them (the badge at the top of the editor, the button "Pro")
        const all = !feature;
        const text = {
            trial: () => plural(all ? t.pro_trial_all : t.pro_trial, pro.days_left).replace('%1$d', String(pro.days_left)).replace('%2$s', formatDate(pro.until)),
            expired: () => (all ? t.pro_expired_all : t.pro_expired).replace('%s', formatDate(pro.until)),
            licensed: () => plural(all ? t.pro_licensed_all : t.pro_licensed, pro.days_left).replace('%1$s', formatDate(pro.until)).replace('%2$d', String(pro.days_left)),
            // a valid licence, but this GLPI has had more users than it for longer than the grace days
            exceeded: () => (all ? t.pro_exceeded_all : t.pro_exceeded),
        }[pro.state];
        // Support is never part of the trial: its badge says so instead of the days left
        box.append(el('p', {class: 'mb-2', text: feature === 'support' && pro.state !== 'licensed' ? t.pro_support : (text ? text() : '')}));
        // More users than the licence, within the grace days: until when it still works
        if (pro.state === 'licensed' && pro.over_users) {
            box.append(el('p', {class: 'mb-2 text-danger', text: plural(t.pro_over_grace, pro.over_days_left).replace('%d', String(pro.over_days_left))}));
        }
        // A handful of the other Pro functions (not the one of this badge), in grey on a few lines,
        // so users see what else Pro holds; the whole list is on the website
        const others = Object.entries(pro.features || {}).filter(([key]) => key !== feature).map(([, name]) => name).slice(0, PRO_SHOWN);
        if (others.length > 0) {
            box.append(el('p', {class: 'small text-secondary mb-2', text: (all ? t.pro_more_all : t.pro_more).replace('%s', others.join(', '))}));
        }
        const buttons = el('div', {class: 'd-flex flex-wrap gap-2'});
        if ((pro.state !== 'licensed' || pro.over_users) && data.pro_prices_url) {
            // (data-mm-pro-buy: a token is added when clicked, see openProPrices(); with more users than the
            // licence: "Extend licence" – the prices carry the number of users, data-mm-pro-upgrade adds the
            // licensee and the key in the fragment)
            const link = el('a', Object.assign({class: 'btn btn-sm btn-success', href: data.pro_prices_url, target: '_blank', rel: 'noopener noreferrer', 'data-mm-pro-buy': ''},
                pro.over_users ? {'data-mm-pro-upgrade': ''} : {}));
            link.append(el('i', {class: 'ti ti-external-link me-1', 'aria-hidden': 'true'}), pro.over_users ? t.pro_extend : t.pro_all);
            buttons.append(link);
        }
        // The licence key (settings, tab Info): for users who may enter it – only while no dialog is
        // open (a note on a badge in a dialog, e.g. "Who sees it?" above the dialog of an entry, would
        // open the settings as a third dialog behind the others, which then could not be closed)
        if (pro.can_licence && field('mm-pro-code') && !document.querySelector('.modal.show')) {
            const enter = el('button', {type: 'button', class: 'btn btn-sm btn-outline-secondary', id: 'mm-pro-note-licence', on: {click: () => {
                hideProNote();
                openLicence();
            }}});
            enter.append(el('i', {class: 'ti ti-key me-1', 'aria-hidden': 'true'}), t.pro_enter_code);
            buttons.append(enter);
        }
        if (buttons.childElementCount > 0) {
            box.append(buttons);
        }
        return box;
    }

    function hideProNote() {
        if (proNote) {
            proNote.anchor.setAttribute('aria-expanded', 'false');
            proNote.popover.dispose();
            proNote = null;
        }
    }

    /**
     * Shows the note at $anchor (a badge, the button "Pro" or a Pro button) for the function
     * $feature ('' = all); a second call for the same anchor closes it. Users without the state (they
     * may not change the layouts) get a message instead.
     */
    function showProNote(anchor, feature) {
        const same = proNote && proNote.anchor === anchor;
        hideProNote();
        if (same) {
            return;
        }
        if (!data.pro || !window.bootstrap || !window.bootstrap.Popover) {
            notify(t.pro_locked_note, 'warning');
            return;
        }
        // Title: a badge in the colour of the state and "Pro function(s)"
        const title = el('span');
        const badgeCopy = el('span', {class: 'mm-pro-badge ' + (data.pro.state === 'licensed' ? 'mm-pro-on' : 'mm-pro-off'), 'aria-hidden': 'true'},
            [el('i', {class: 'ti ti-crown', 'aria-hidden': 'true'}), el('span', {text: 'PRO'})]);
        title.append(badgeCopy, ' ' + (feature ? t.pro_title : t.pro_title_all));
        const popover = new window.bootstrap.Popover(anchor, {
            html: true, sanitize: false, placement: 'bottom', trigger: 'manual', customClass: 'mm-pro-note',
            title: title, content: proNoteContent(data.pro, feature),
        });
        popover.show();
        anchor.setAttribute('aria-expanded', 'true');
        proNote = {anchor: anchor, popover: popover};
    }

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        // (the badges of the functions, the one at the top of the editor and the button "Pro": data-mm-pro)
        const badge = target ? target.closest('[data-mm-pro]') : null;
        // A click in the open note (e.g. on "See all Pro functions") leaves it open
        if (!badge && target && target.closest('.mm-pro-note')) {
            return;
        }
        // A click on the element the note was opened at without being a badge (the field of the
        // versions, see versionsField): it stays open – that click opened it
        if (!badge && target && proNote && proNote.anchor === target && !proNote.anchor.matches('[data-mm-pro-button]')) {
            return;
        }
        if (!badge) {
            hideProNote();
            return;
        }
        event.preventDefault();
        showProNote(badge, badge.dataset.mmPro);
    });

    // Pro buttons ("Copy to …", "Compare", naming a version, "Clean up …"): while the Pro
    // functions are switched off they show the note instead of acting. In the capturing phase on the
    // document, before the handlers of the buttons and of Bootstrap (dialog of "Copy to")
    document.addEventListener('click', (event) => {
        const button = proFrozen && event.target instanceof Element ? event.target.closest('[data-mm-pro-button]') : null;
        if (!button) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        showProNote(button, button.dataset.mmProButton);
    }, true);

    // The dialog or the tab with the badge goes: its note too
    document.addEventListener('hide.bs.modal', hideProNote);
    document.addEventListener('hide.bs.tab', hideProNote);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && proNote) {
            // (only the note: the dialog it lies on stays open)
            event.stopPropagation();
            proNote.anchor.focus();
            hideProNote();
        }
    }, true);

    /**
     * Locks the settings of Pro functions (parts marked "data-mm-pro-part") in $root while the Pro
     * functions are switched off: shown with their values, but not changeable, with a short hint
     * below. A fieldset is disabled as a whole (the "?" and the badge in its legend stay usable);
     * elsewhere each field is, but not the "?" and the badge. Again after the dialog of an entry is
     * filled (its lists are built anew).
     */
    function lockProParts(root) {
        if (!proFrozen) {
            return;
        }
        root.querySelectorAll('[data-mm-pro-part]').forEach((part) => {
            // Inside a part locked as a whole (the tabs Header and Extra menu): locked with it
            if (part.parentElement && part.parentElement.closest('[data-mm-pro-whole]')) {
                return;
            }
            // Own CSS: only the text is locked (read-only, see lockOwnCss()), not the switch of the
            // own appearance in the same tab
            if (part.dataset.mmProPart === 'own_css') {
                lockOwnCss();
            } else if (part.dataset.mmProPart === 'logo') {
                // The logo: only partly (see lockProLogo(), which also adds its own hint)
                lockProLogo();
                return;
            } else if (part.matches('fieldset')) {
                part.disabled = true;
            } else {
                part.querySelectorAll('input, select, textarea, button').forEach((control) => {
                    if (!control.matches('.mm-help-button, .mm-pro-badge')) {
                        control.disabled = true;
                        control.title = t.pro_locked;
                    }
                });
            }
            if (!part.querySelector(':scope > .mm-pro-locked')) {
                const hint = el('div', {class: 'form-hint text-danger mm-pro-locked', text: t.pro_locked});
                // A whole tab: the hint right below its title, not at its end
                const title = part.matches('[data-mm-pro-whole]') ? part.querySelector(':scope > h3') : null;
                if (title) {
                    title.after(hint);
                } else {
                    part.append(hint);
                }
            }
        });
    }

    /**
     * The logos of GLPI's menu and the extra menu while the Pro functions are switched off: an own
     * logo is a Pro function, GLPI's logo, none and "Like GLPI's menu" are free. While a menu shows
     * an own logo, its whole logo is locked (it stays as it is); otherwise only the choice "Own logo"
     * and the file choice are. Again after the tabs are filled (another layout, see fillAppearance()).
     */
    function lockProLogo() {
        if (!proFrozen) {
            return;
        }
        document.querySelectorAll('fieldset[data-mm-pro-part="logo"]').forEach((part) => {
            // (the logo of the extra menu: locked with its whole tab, see lockProParts())
            if (part.closest('[data-mm-pro-whole]')) {
                return;
            }
            const own = part.querySelector('input[type="radio"][value="custom"]');
            // An own logo shown: every field of the logo locked, one by one – not the fieldset as a
            // whole, which would also lock the badge "PRO" after "Own logo" (only the legend of a
            // disabled fieldset stays usable). Otherwise the other choices are free again
            const whole = !!own && own.checked;
            part.querySelectorAll('input, select, textarea, button').forEach((control) => {
                if (!control.matches('.mm-help-button, .mm-pro-badge')) {
                    control.disabled = whole;
                }
            });
            part.querySelectorAll('input[type="radio"][value="custom"], input[type="file"]').forEach((control) => {
                control.disabled = true;
                control.title = t.pro_locked_logo;
            });
            if (!part.querySelector(':scope > .mm-pro-locked')) {
                part.append(el('div', {class: 'form-hint text-danger mm-pro-locked', text: t.pro_locked_logo}));
            }
        });
    }

    /** Own CSS while the Pro functions are switched off: read-only (its text and the code editor). */
    function lockOwnCss() {
        ['mm-css-text', 'mm-css-reset-all'].forEach((id) => {
            const control = field(id);
            if (control && control.matches('textarea')) {
                control.readOnly = true;
            } else if (control) {
                control.disabled = true;
            }
        });
    }

    /**
     * The dialog of an entry while the Pro functions are switched off (after updateDialogParts()):
     * the Pro parts locked, no new embedded website, and an embedded one stays as it is (how it
     * opens, its address, the line above it and the options of its page).
     */
    function lockProDialog() {
        if (!proFrozen) {
            return;
        }
        lockProParts(dialogElement);
        field('mm-f-target-embed').disabled = true;
        field('mm-f-target-embed').title = t.pro_locked;
        const embedded = dialogMode.isLink && dialogProEmbed;
        // (locked for an embedded website; for other entries unlocked again – the dialog is the same
        // for all entries; "new tab" also depends on the address, see updateDialogParts())
        ['mm-f-target-self', 'mm-f-target-blank', 'mm-f-bar', 'mm-f-url', 'mm-f-url-paste', 'mm-f-url-tel', 'mm-f-url-mailto', 'mm-f-url-clear',
            'mm-f-kind', 'mm-f-search', 'mm-f-content-url', 'mm-f-content-glpi', 'mm-f-content-text', 'mm-f-noheader', 'mm-f-collapse', 'mm-f-hidemenus', 'mm-f-nofooter'].forEach((id) => {
            const control = field(id);
            if (!control) {
                return;
            }
            if (embedded && control.dataset.mmProLocked !== '1') {
                control.dataset.mmProLocked = '1';
                control.dataset.mmProTitle = control.getAttribute('title') || '';
                control.disabled = true;
                control.title = t.pro_locked;
            } else if (!embedded && control.dataset.mmProLocked === '1') {
                delete control.dataset.mmProLocked;
                control.disabled = id === 'mm-f-target-blank' && isAppUrl(field('mm-f-url').value.trim());
                control.title = control.dataset.mmProTitle || '';
                if (!control.title) {
                    control.removeAttribute('title');
                }
            }
        });
        let hint = field('mm-f-embed-locked');
        if (!hint) {
            hint = el('div', {class: 'form-hint text-danger', id: 'mm-f-embed-locked'});
            field('mm-f-embed-hint').after(hint);
        }
        hint.textContent = embedded ? t.pro_locked_embed : t.pro_locked;
        smoothToggle(hint, !dialogMode.isLink);
    }

    /**
     * "Enter licence key" (note on Pro): the settings on the tab Licence, the field of the licensee focused
     * (the field of the key once a name is entered).
     */
    function openLicence() {
        if (!field('mm-pro-code') || !field('mm-settings-open')) {
            return;
        }
        const first = field('mm-pro-name') && field('mm-pro-name').value.trim() === '' ? field('mm-pro-name') : field('mm-pro-code');
        // The settings are open already: only their tab Licence and the field
        if (settingsElement && settingsElement.classList.contains('show')) {
            const tab = field('mm-settings-tab-licence');
            if (tab && window.bootstrap) {
                window.bootstrap.Tab.getOrCreateInstance(tab).show();
            }
            first.focus();
            return;
        }
        // Never a dialog behind another open one (it could not be closed any more)
        if (document.querySelector('.modal.show')) {
            return;
        }
        settingsStartTab = 'mm-settings-tab-licence';
        if (settingsElement) {
            settingsElement.addEventListener('shown.bs.modal', () => {
                first.scrollIntoView({block: 'center'});
                first.focus();
            }, {once: true});
        }
        field('mm-settings-open').click();
    }

    /**
     * Sends the licence key with the licensee or removes both (LicenceController); the page is loaded
     * again on success. A refusal marks the field it concerns ("field": "name" or "code").
     */
    function licenceRequest(values, button) {
        const done = busyButton(button);
        return window.fetch(data.licence_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams(values)})
            .then((response) => response.json().catch(() => ({})).then((answer) => {
                // A short licence key the server could not activate (developer-labs.com not reached from it): the
                // browser asks developer-labs.com itself (CORS, without cookies, as for the automatic renewal) and
                // hands the answer to the server, which checks the signed key in it (operation "activate_answer")
                if (response.ok && answer.fetch && typeof answer.fetch.url === 'string' && answer.fetch.url.startsWith('https://')) {
                    return window.fetch(answer.fetch.url, {method: 'POST', mode: 'cors', credentials: 'omit', headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({name: answer.fetch.name, key: answer.fetch.key})})
                        .then((reply) => reply.json())
                        .then((reply) => {
                            done();
                            return licenceRequest({operation: 'activate_answer', code: answer.fetch.key, status: reply.status || '', key: reply.key || '',
                                name: reply.name || '', short: reply.short || ''}, button);
                        })
                        .catch(() => {
                            done();
                            showSettingsError(answer.offline || t.settings_failed, 'mm-settings-tab-licence', field('mm-pro-code'));
                        });
                }
                if (response.ok && answer.done) {
                    setDirty(false);
                    window.location.reload();
                    return;
                }
                done();
                showSettingsError(answer.error || t.settings_failed, 'mm-settings-tab-licence', field(answer.field === 'name' ? 'mm-pro-name' : 'mm-pro-code'));
            }))
            .catch(() => {
                done();
                showSettingsError(t.settings_failed, 'mm-settings-tab-licence', null);
            });
    }

    /**
     * "See all Pro functions" (the note of a badge, the tab Info) for users who may enter licences:
     * the website gets a one-time token and the address of this GLPI (LicenceController, operation
     * "buy_link"), so after buying, the browser comes back with the licence and the plugin asks to
     * take it over (see LicenceReturn) – the GLPI server need not be reachable from the internet.
     * The new tab is opened right in the click (a tab opened after waiting for the server would be
     * blocked as a popup) and gets the address once the server answered; without an answer it
     * gets the plain address. A blocked tab leaves the click to the link itself (plain address).
     * "Extend licence" (data-mm-pro-upgrade) asks for the address of the extension instead: the
     * server adds licensee, key and users in its fragment (never sent to a server, see
     * LicenceReturn::upgradeUrl()); "Renew licence (20 % loyalty discount)" (data-mm-pro-renewal) the address of the
     * renewal with the loyalty discount the same way ("#renewal?…").
     */
    function openProPrices(event, link) {
        const pro = data.pro || {};
        // (a click with Ctrl, Shift, Alt or the middle button: as the browser does it)
        if (!pro.can_licence || !data.licence_url || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        const tab = window.open('', '_blank');
        if (!tab) {
            return;
        }
        event.preventDefault();
        // The website must not reach back into the editor (as rel="noopener" would do)
        try {
            tab.opener = null;
        } catch (error) {
            // (nothing to do: some browsers do not allow it, the website then has the reference)
        }
        const plain = link.href;
        window.fetch(data.licence_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(),
            body: new URLSearchParams({operation: 'buy_link', origin: window.location.origin, upgrade: link.hasAttribute('data-mm-pro-upgrade') ? '1' : '',
                renewal: link.hasAttribute('data-mm-pro-renewal') ? '1' : ''})})
            .then((response) => (response.ok ? response.json() : {}))
            .catch(() => ({}))
            .then((answer) => {
                // Only an address of the website (https://…), else the plain one
                const url = typeof answer.url === 'string' && answer.url.startsWith('https://') ? answer.url : plain;
                tab.location.replace(url);
            });
    }
    // (on the document: the note of a badge is made anew each time it is shown)
    document.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[data-mm-pro-buy]') : null;
        if (link) {
            openProPrices(event, link);
        }
    });

    onElement('mm-pro-unlock', 'click', () => {
        const code = field('mm-pro-code').value.trim();
        const name = field('mm-pro-name') ? field('mm-pro-name').value.trim() : '';
        if (name === '') {
            showSettingsError(t.pro_name_missing, 'mm-settings-tab-licence', field('mm-pro-name'));
            return;
        }
        if (code === '') {
            showSettingsError(t.pro_code_missing, 'mm-settings-tab-licence', field('mm-pro-code'));
            return;
        }
        // (unsaved changes of the editor would be lost when the page is loaded again)
        (dirty ? ask(t.discard, {danger: true, ok: t.discard_ok}) : Promise.resolve(true)).then((ok) => {
            if (ok) {
                licenceRequest({operation: 'store', code: code, name: name}, field('mm-pro-unlock'));
            }
        });
    });
    // "Check now" of the automatic renewal (tab Info, see LicenceRenewal): the server asks
    // developer-labs.com at once; the answer replaces the line of the last check. A renewed key
    // loads the page again (the badges and dates change with it).
    onElement('mm-pro-renew-check', 'click', (event) => {
        const done = busyButton(event.currentTarget);
        window.fetch(data.licence_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({operation: 'renew_check'})})
            .then((response) => response.json().catch(() => ({})))
            .then((answer) => {
                done();
                if (answer.renewed && !dirty) {
                    window.location.reload();
                    return;
                }
                field('mm-pro-renew-state').textContent = answer.message || t.settings_failed;
            })
            .catch(() => {
                done();
                field('mm-pro-renew-state').textContent = t.settings_failed;
            });
    });
    onElement('mm-pro-remove', 'click', () => {
        ask(t.pro_remove_confirm, {danger: true, ok: t.pro_remove_ok}).then((ok) => (ok && dirty ? ask(t.discard, {danger: true, ok: t.discard_ok}) : ok)).then((ok) => {
            if (ok) {
                licenceRequest({operation: 'remove'}, field('mm-pro-remove'));
            }
        });
    });
    // Enter in the field of the licence key (several lines) adds no line break but unlocks, as Enter
    // does in a field of one line
    onElement('mm-pro-code', 'keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            field('mm-pro-unlock').click();
        }
    });
    // The field of the licence key formats it while typing (the short key of 20 characters as well as the long
    // offline key): capitals, a "-" after every five
    // characters ("k7q2m9" → "K7Q2M-9"); spaces and other characters are left out (the server is as
    // tolerant, see Licence::normalize()). The caret stays behind the same character.
    onElement('mm-pro-code', 'input', (event) => {
        const input = event.target;
        // (characters of the key before the caret: counted again after formatting)
        const before = input.value.slice(0, input.selectionStart || 0).toUpperCase().replace(/[^A-Z0-9]/g, '').length;
        // (not cut off after 125 characters: a key pasted with more in front or behind would turn into
        // a wrong one unnoticed; the server says what is wrong)
        const clean = input.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
        // .{1,5} = up to five characters: the blocks of the key, joined by "-"
        const formatted = (clean.match(/.{1,5}/g) || []).join('-');
        if (formatted === input.value) {
            return;
        }
        input.value = formatted;
        // The caret behind the same number of key characters (the "-" between them are passed over)
        let caret = 0;
        for (let seen = 0; caret < formatted.length && seen < before; caret++) {
            if (formatted[caret] !== '-') {
                seen++;
            }
        }
        input.setSelectionRange(caret, caret);
    });

    // Buttons inside the fields of the licence (".mm-input-tools", tab Licence): the X empties the field
    // (shown only while it has text; the focus stays in the field, a mark of a wrong entry goes), the
    // clipboard pastes into it – only where the browser can read the clipboard (secure context with
    // navigator.clipboard.readText()), else it is removed and Ctrl+V remains. A refusal by the
    // browser gives a short message of the plugin, never a dialog of the browser. Changes go through
    // the "input" event, so the key is formatted as if typed (see above).
    document.querySelectorAll('.mm-input-tools').forEach((box) => {
        // (the field: a line of text, or the key with several lines)
        const input = box.querySelector('input, textarea');
        const clear = box.querySelector('.mm-input-clear');
        const paste = box.querySelector('.mm-input-paste');
        const set = (value) => {
            input.value = value;
            input.classList.remove('is-invalid');
            input.dispatchEvent(new Event('input', {bubbles: true}));
            input.focus();
        };
        // (invisible, not removed: the paste button next to it keeps its place)
        const showClear = () => clear && clear.classList.toggle('invisible', input.value === '');
        input.addEventListener('input', showClear);
        showClear();
        if (clear) {
            clear.addEventListener('click', () => set(''));
        }
        if (paste && !(window.isSecureContext && navigator.clipboard && navigator.clipboard.readText)) {
            paste.remove();
            box.classList.remove('mm-input-tools-2');
        } else if (paste) {
            paste.addEventListener('click', () => {
                navigator.clipboard.readText()
                    .then((text) => set(text.trim()))
                    .catch(() => notify(t.paste_refused, 'warning'));
            });
        }
    });

    // The parts of the settings (statistics, synchronisation, background images, own CSS) locked at once
    lockProParts(document);

    // Escape closes the open help first – not the dialog it lies above (Bootstrap closes a dialog
    // on Escape). Listened in the capture phase on window, so it comes before the dialog.
    window.addEventListener('keydown', (event) => {
        const panel = field('mm-help');
        // (the pinned help is not closed by an Escape meant for the page or a dialog – only by one
        // pressed in the help itself, which Bootstrap's offcanvas handles)
        if (event.key !== 'Escape' || !panel || !panel.classList.contains('show') || !window.bootstrap || helpDocked()) {
            return;
        }
        // A dialog above the help (feedback of a rating): Escape closes that dialog first
        if (document.querySelector('.modal.show.mm-above-help')) {
            return;
        }
        // In the search of the help with something typed, or in its results: Escape empties the
        // search first (see helpSearch()), the help stays open
        const search = field('mm-help-search');
        if (search && event.target instanceof Element && (event.target === search || event.target.closest('#mm-help-results')) && search.value !== '') {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        window.bootstrap.Offcanvas.getOrCreateInstance(panel).hide();
    }, true);

    // The help closed above an open dialog: the focus back into the dialog when it was left in the
    // help or nowhere (on <body>, e.g. the search of the help left) – Bootstrap only closes a dialog
    // on an Escape pressed inside it, so else the next Escape would do nothing
    document.addEventListener('hidden.bs.offcanvas', (event) => {
        if (!(event.target instanceof Element) || event.target.id !== 'mm-help') {
            return;
        }
        // (the topmost one: the last open dialog in the page)
        const dialogs = document.querySelectorAll('.modal.show');
        const dialog = dialogs.length > 0 ? dialogs[dialogs.length - 1] : null;
        const active = document.activeElement;
        if (dialog && (!active || active === document.body || event.target.contains(active))) {
            dialog.focus({preventScroll: true});
        }
    });

    // Backup made on uninstall or before "Reset everything": restore it (replaces everything) or delete it
    document.querySelectorAll('[data-mm-backup]').forEach((button) => button.addEventListener('click', () => {
        const restore = button.dataset.mmBackup === 'restore';
        ask(restore ? t.backup_restore : t.backup_discard, {danger: true, ok: restore ? t.restore : t.delete})
            .then((ok) => {
                if (!ok) {
                    return;
                }
                window.fetch(data.backup_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({operation: restore ? 'restore' : 'discard'})})
                    // On failure the server says why (no backup any more, unreadable, database error)
                    .then((response) => response.json().catch(() => ({})).then((answer) => {
                        if (!response.ok) {
                            throw new Error(answer.error || t.backup_failed);
                        }
                        // The editor opens again with what was restored (and GLPI's message)
                        setDirty(false);
                        window.location.href = data.editor_url;
                    }))
                    // (a TypeError is a failed connection: its text "Failed to fetch" says nothing)
                    .catch((error) => notify(error instanceof TypeError || !error.message ? t.backup_failed : error.message, 'error'));
            });
    }));

    // "Reset everything": the word must be typed in (a click alone is not enough for this)
    onElement('mm-reset-all', 'click', () => {
        if (!window.MenuManagerDialogs) {
            return;
        }
        const reset = () => window.MenuManagerDialogs.prompt({
            title: t.reset_title,
            message: t.reset_prompt.replace('%s', t.reset_word),
            value: '',
            ok: t.reset_all_ok,
            cancel: t.cancel,
        }).then((typed) => {
            if (typed === null) {
                return;
            }
            if (typed.trim() !== t.reset_word) {
                notify(t.reset_wrong);
                return;
            }
            window.fetch(data.reset_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders()})
                // On failure the server says why (e.g. the backup could not be written: nothing deleted)
                .then((response) => response.json().catch(() => ({})).then((answer) => {
                    if (!response.ok) {
                        throw new Error(answer.error || t.settings_failed);
                    }
                    // Nothing is left to save: the editor opens again with GLPI's menu
                    setDirty(false);
                    window.location.href = data.editor_url;
                }))
                // (a TypeError is a failed connection: its text says nothing)
                .catch((error) => notify(error instanceof TypeError || !error.message ? t.settings_failed : error.message, 'error'));
        });
        // The settings dialog is closed first (two dialogs would lie on top of each other)
        if (settingsDialog && settingsElement.classList.contains('show')) {
            settingsElement.addEventListener('hidden.bs.modal', reset, {once: true});
            settingsDialog.hide();
        } else {
            reset();
        }
    });

    // ---------------------------------------------------------------- support request

    // Settings, tab "Info" (only with data.support: users who may change the layouts). The user
    // describes the problem, gives name and e-mail address, sees the data sent with it (server:
    // SupportInfo, browser: below) and must agree; the browser sends it to developer-labs.com
    // (php/support.php there), which answers with a support ID within SUPPORT_TIMEOUT.
    const SUPPORT_TIMEOUT = 5000;
    if (data.support && document.getElementById('mm-info-support')) {
        document.getElementById('mm-info-support').classList.remove('d-none');
    }

    /** Data of the browser for a support request ("Name: value" lines, like the server's). */
    function browserData() {
        const nav = window.navigator;
        let zone = '';
        try {
            zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        } catch (error) {
            zone = '';
        }
        return [
            'Browser: ' + nav.userAgent,
            'Browser languages: ' + (nav.languages && nav.languages.length ? Array.from(nav.languages).join(', ') : nav.language),
            'Screen: ' + window.screen.width + 'x' + window.screen.height + ' (pixel ratio ' + window.devicePixelRatio + '), window ' + window.innerWidth + 'x' + window.innerHeight,
            'Browser time zone: ' + zone,
            'Cookies: ' + (nav.cookieEnabled ? 'on' : 'off'),
            // Only the path: the query of the page could hold data of the user
            'Page: ' + window.location.pathname,
        ].join('\n');
    }

    /**
     * Sends a support request (JSON: subject, name, e-mail, message with the collected data,
     * language). Resolves with {ok, ticket, confirmation, message, timeout}; gives up after
     * SUPPORT_TIMEOUT milliseconds without an answer.
     */
    function sendSupport(values, collected) {
        const language = String(data.language || 'en_GB');
        const firstLine = values.message.split('\n')[0].trim();
        const body = {
            subject: ('Menu Manager ' + data.plugin_version + ': ' + firstLine).substring(0, 200),
            name: values.name,
            email: values.email,
            message: values.message + '\n\n-- \n' + collected,
            lang: language.startsWith('de') ? 'de' : 'en',
        };
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), SUPPORT_TIMEOUT);
        // No cookies or other data of GLPI go to the other website (credentials "omit")
        return window.fetch(data.support.url, {
            method: 'POST',
            credentials: 'omit',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
            body: JSON.stringify(body),
            signal: controller.signal,
        })
            .then((response) => response.json().catch(() => ({})).then((answer) => {
                const ticket = typeof answer.ticket === 'string' ? answer.ticket : '';
                // Accepted only with a support ID
                return {ok: response.ok && answer.ok === true && ticket !== '', ticket: ticket, confirmation: answer.confirmation === true, message: typeof answer.message === 'string' ? answer.message : '', timeout: false};
            }))
            .catch((error) => ({ok: false, ticket: '', confirmation: false, message: '', timeout: !!error && error.name === 'AbortError'}))
            .finally(() => window.clearTimeout(timer));
    }

    /** The form of the support request; previous: the values entered before (after a failure). */
    function supportForm(previous) {
        const values = previous || {message: '', name: data.support.name || '', email: data.support.email || ''};
        const collected = data.support.server + '\n' + browserData();
        window.MenuManagerDialogs.form({
            title: t.support_title,
            message: t.support_intro,
            wide: true,
            fields: [
                {name: 'message', label: t.support_problem, type: 'textarea', required: true, maxLength: 4000, rows: 6, value: values.message},
                {name: 'name', label: t.support_name, required: true, maxLength: 100, value: values.name},
                {name: 'email', label: t.support_email, type: 'email', required: true, maxLength: 254, value: values.email},
                {name: 'data', label: t.support_data, type: 'textarea', readonly: true, rows: 8, value: collected},
                {name: 'consent', label: t.support_consent, type: 'checkbox', required: true},
            ],
            note: t.support_note,
            ok: t.support_send,
            cancel: t.cancel,
        }).then((entered) => {
            if (entered === null) {
                return;
            }
            notify(t.support_sending, 'info');
            sendSupport(entered, collected).then((result) => {
                if (result.ok) {
                    window.MenuManagerDialogs.inform({
                        title: t.support_title,
                        message: t.support_sent.replace('%s', result.ticket) + (result.confirmation ? '\n' + t.support_confirmation : ''),
                        ok: t.close,
                    });
                    return;
                }
                // Not sent: the reason, and the form again with what was entered
                const reason = result.timeout ? t.support_timeout : (result.message || t.support_failed);
                window.MenuManagerDialogs.confirm({
                    title: t.support_title,
                    message: reason + '\n' + t.support_retry,
                    ok: t.support_retry_ok,
                    cancel: t.cancel,
                }).then((again) => {
                    if (again) {
                        supportForm(entered);
                    }
                });
            });
        });
    }

    onElement('mm-support-open', 'click', () => {
        if (!data.support || !window.MenuManagerDialogs) {
            return;
        }
        // Support requests only with a paid unlocking of the Pro functions: otherwise the button only
        // says so (real bugs can be reported on GitHub, see the hint below it)
        if (!data.pro || data.pro.state !== 'licensed') {
            notify(t.support_pro_only, 'warning');
            return;
        }
        // The settings dialog is closed first (two dialogs would lie on top of each other)
        if (settingsDialog && settingsElement.classList.contains('show')) {
            settingsElement.addEventListener('hidden.bs.modal', () => supportForm(null), {once: true});
            settingsDialog.hide();
        } else {
            supportForm(null);
        }
    });

    // ---------------------------------------------------------------- form

    const form = document.getElementById('mm-form');

    /** Last step before the form is sent: the layout of the editor (only for "Save"), no hints. */
    function finishSubmit(submitter) {
        // Only "Save" sends the layout of the editor; the imports send the file (see below).
        if (!submitter || submitter.value === 'save') {
            document.getElementById('mm-layout').value = layoutJson();
        }
        setDirty(false);
    }

    // The questions before sending (confirmations of the buttons, unsaved changes, name of a
    // version) are dialogs that do not block like the browser's confirm(): the form is held back,
    // the questions are asked one after the other, and after "OK" it is sent again (marked as
    // asked, so it is not held back a second time).
    form.addEventListener('submit', (event) => {
        const submitter = event.submitter;
        // "Save" without changes of a stored layout: nothing to send (no new version)
        if ((!submitter || submitter.value === 'save') && !dirty && data.saved) {
            event.preventDefault();
            notify(t.nothing_changed, 'info');
            return;
        }
        if (submitter && submitter.dataset.mmAsked === '1') {
            delete submitter.dataset.mmAsked;
            finishSubmit(submitter);
            return;
        }
        const steps = [];
        // Confirmations about one version name it ("%s" = the chosen version as shown in the list)
        const chosen = field('mm-version') ? field('mm-version').selectedOptions[0] : null;
        const question = submitter && submitter.dataset.mmConfirm && submitter.dataset.mmConfirmVersion
            ? submitter.dataset.mmConfirm.replace('%s', chosen ? chosen.textContent.trim() : '')
            : (submitter ? submitter.dataset.mmConfirm : '');
        if (question) {
            steps.push(() => ask(question, {danger: submitter.dataset.mmDanger === '1'}));
        }
        // Everything except "Save" reloads the page: unsaved changes of the editor would be lost.
        if (dirty && submitter && submitter.value !== 'save') {
            steps.push(() => ask(t.discard, {danger: true, ok: t.discard_ok}));
        }
        // Rename a version: ask for the name (prefilled with the current one)
        if (submitter && submitter.value === 'rename_version') {
            const option = field('mm-version').selectedOptions[0];
            steps.push(() => (window.MenuManagerDialogs
                ? window.MenuManagerDialogs.prompt({title: t.rename_version, message: t.version_name, value: option ? option.dataset.name || '' : '', ok: t.confirm_ok, cancel: t.cancel})
                : Promise.resolve(null)
            ).then((name) => {
                if (name === null) {
                    return false;
                }
                field('mm-version-name').value = name;
                return true;
            }));
        }
        // "Copy to": at least one target
        if (submitter && submitter.value === 'copy_to' && !form.querySelector('input[name="targets[]"]:checked')) {
            event.preventDefault();
            fieldError(field('mm-copy-to'), Array.from(form.querySelectorAll('input[name="targets[]"]')).pop().closest('.form-check'), t.copy_no_target, helpFor(t.copy_no_target));
            return;
        }
        if (submitter && submitter.value === 'copy_to' && !form.querySelector('input[name="parts[]"]:checked')) {
            event.preventDefault();
            fieldError(field('mm-copy-to'), field('mm-copy-parts'), t.copy_no_part, '');
            return;
        }
        if (steps.length === 0) {
            finishSubmit(submitter);
            return;
        }
        event.preventDefault();
        // A dialog of the page the button is in (e.g. "Copy to") is closed first: the questions
        // come in their own dialog, two at once would lie on top of each other
        const outer = submitter.closest('.modal.show');
        const closed = outer && window.bootstrap
            ? new Promise((resolve) => {
                outer.addEventListener('hidden.bs.modal', () => resolve(true), {once: true});
                window.bootstrap.Modal.getOrCreateInstance(outer).hide();
            })
            : Promise.resolve(true);
        steps.reduce((previous, step) => previous.then((ok) => (ok ? step() : false)), closed).then((ok) => {
            if (ok) {
                submitter.dataset.mmAsked = '1';
                form.requestSubmit(submitter);
            }
        });
    });

    /** The profiles here of an interface: id => name (only these can be a layout's profile). */
    function profilesOf(interfaceName) {
        return (data.profile_names || {})[interfaceName] || {};
    }

    /**
     * Ids of the profiles of the interface here with this name (as numbers; see Transfer::candidates()).
     */
    function profilesNamed(name, interfaceName) {
        return Object.entries(profilesOf(interfaceName)).filter(([, other]) => other === name).map(([id]) => Number(id));
    }

    /**
     * The profile of a layout of the file here, as Transfer::resolve() among the profiles of its
     * interface: its id, or null if not clear.
     */
    function profileHere(entry) {
        if (profilesOf(entry.interface)[entry.profiles_id] === entry.profile) {
            return Number(entry.profiles_id);
        }
        const same = profilesNamed(entry.profile, entry.interface);
        return same.length === 1 ? same[0] : null;
    }

    /**
     * "Import all layouts": layouts of the file whose profile cannot be told, as several profiles have
     * its name, are chosen by the user. Resolves with the choices (position in the file => id of the
     * profile, none = left out), or null if cancelled.
     */
    function chooseProfiles(layouts) {
        const open = layouts.map((entry, position) => ({entry, position})).filter(({entry}) => entry.profile && profileHere(entry) === null && profilesNamed(entry.profile, entry.interface).length > 1);
        if (open.length === 0) {
            return Promise.resolve({});
        }
        const list = field('mm-import-choice-list');
        const selects = open.map(({entry}) => {
            const select = el('select', {class: 'form-select'}, [el('option', {value: '', text: t.import_all_leave_out}),
                ...profilesNamed(entry.profile, entry.interface).map((id) => el('option', {value: String(id), text: entry.profile + ' – ' + t.import_all_id.replace('%d', id)}))]);
            return select;
        });
        list.replaceChildren(...open.map(({entry}, index) => el('div', {class: 'mb-3'}, [
            el('label', {class: 'form-label', text: entry.profile + (entry.user ? ' – ' + entry.user : '') + ' (' + (t['import_all_' + entry.interface] || entry.interface) + ')'}),
            selects[index],
        ])));
        const dialog = window.bootstrap.Modal.getOrCreateInstance(field('mm-import-choice'));
        return new Promise((resolve) => {
            let choices = null;
            field('mm-import-choice-ok').onclick = () => {
                choices = {};
                open.forEach(({position}, index) => {
                    if (selects[index].value !== '') {
                        choices[position] = Number(selects[index].value);
                    }
                });
                dialog.hide();
            };
            field('mm-import-choice').addEventListener('hidden.bs.modal', () => resolve(choices), {once: true});
            dialog.show();
        });
    }

    /**
     * The question before "Import all layouts" names what the file will do here: the layouts that
     * replace the stored ones and those left out, as their profile does not exist or none was chosen
     * (as the server does, see ConfigController::importAll()).
     */
    function describeImportAll(file, choices) {
        const button = field('mm-import-all-submit');
        const layouts = file.layouts.filter((entry) => entry && typeof entry === 'object');
        button.dataset.mmQuestion = button.dataset.mmQuestion || button.dataset.mmConfirm;
        const allProfiles = (entry) => t['import_all_' + entry.interface] || t.import_all_central;
        // Own menus (with "user"): the logins are checked by the server
        const own = layouts.filter((entry) => entry.user);
        const shared = layouts.filter((entry) => !entry.user);
        const found = shared.filter((entry) => !entry.profile || profileHere(entry) !== null || choices[file.layouts.indexOf(entry)] !== undefined);
        const users = Array.isArray(file.users) ? file.users.length : 0;
        const missing = shared.filter((entry) => !found.includes(entry));
        button.dataset.mmConfirm = [button.dataset.mmQuestion,
            found.length > 0 ? t.import_all_found.replace('%s', found.map((entry) => entry.profile || allProfiles(entry)).join(', ')) : '',
            missing.length > 0 ? t.import_all_missing.replace('%s', missing.map((entry) => entry.profile).join(', ')) : '',
            own.length > 0 ? t.import_all_own.replace('%d', own.length) : '',
            users > 0 ? t.import_all_users.replace('%d', users) : '',
            // Without the right to reset everything only the own ones of the user are taken over
            (own.length > 0 || users > 0) && !data.can_own_menus ? t.import_all_own_denied : '',
            file.settings ? t.import_all_settings : '',
        ].filter(Boolean).join(' ');
    }

    // Import: the chosen file is read and sent with the button "import" (after a confirmation).
    // The same for all layouts ("mm-import-all…"): the server checks that the file holds them.
    ['mm-import', 'mm-import-all'].forEach((id) => {
        onElement(id, 'click', () => field(id + '-file').click());
        onElement(id + '-file', 'change', () => {
            const file = field(id + '-file').files[0];
            if (!file) {
                return;
            }
            file.text().then((text) => {
                field(id + '-file').value = '';
                try {
                    JSON.parse(text);
                } catch (error) {
                    notify(t.import_invalid, 'error');
                    return;
                }
                field('mm-layout').value = text;
                if (id !== 'mm-import-all') {
                    form.requestSubmit(field(id + '-submit'));
                    return;
                }
                const all = JSON.parse(text);
                if (!all || !Array.isArray(all.layouts) || all.layouts.length === 0) {
                    notify(t.import_all_none, 'error');
                    return;
                }
                chooseProfiles(all.layouts.map((entry) => (entry && typeof entry === 'object' ? entry : {}))).then((choices) => {
                    if (choices) {
                        field('mm-import-choices').value = JSON.stringify(choices);
                        describeImportAll(all, choices);
                        form.requestSubmit(field(id + '-submit'));
                    }
                });
            });
        });
    });

    // Export downloads the saved layout (or the one taken over); unsaved changes are not in it.
    // The three entries of the menu "Export / Import": this layout, all layouts, all with own menus.
    ['mm-export', 'mm-export-all', 'mm-export-own'].forEach((id) => onElement(id, 'click', (event) => {
        if (!dirty) {
            return;
        }
        event.preventDefault();
        const link = event.currentTarget;
        ask(t.export_unsaved).then((confirmed) => {
            if (confirmed) {
                window.location.href = link.href;
            }
        });
    }));

    // Search and collapsing of the sections
    // The search field is inside the form of the editor: Enter would submit it with its first
    // submit button ("Save") – the search filters while typing, so Enter does nothing here.
    field('mm-search').addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
        // Escape empties the search (all sections and entries shown again)
        if (event.key === 'Escape' && field('mm-search').value !== '') {
            event.preventDefault();
            clearSearch();
        }
    });
    /** Empties the search field (and the filter by plugin) and shows everything again. */
    function clearSearch() {
        field('mm-search').value = '';
        searchTerm = '';
        pluginFilter = '';
        updatePluginFilter();
        applySearch();
        field('mm-search').focus();
    }
    // (the button in the message "nothing found" also ends the filter by properties)
    onElement('mm-search-clear', 'click', () => {
        resetPropertyFilter();
        clearSearch();
    });
    field('mm-search').addEventListener('input', () => {
        searchTerm = field('mm-search').value;
        applySearch();
    });
    onElement('mm-plugin-filter', 'change', (event) => {
        pluginFilter = event.target.value;
        applySearch();
    });
    field('mm-toggle-all').addEventListener('click', () => {
        // Collapse all while one is open, else expand all (also the user menu)
        const collapse = collapsibleSectors().some((sector) => !isCollapsed(sector));
        collapsibleSectors().forEach((sector) => {
            if (sector.usermenu) {
                collapsed[collapse ? 'delete' : 'add'](userMenuOpenMark);
            } else {
                collapsed[collapse ? 'add' : 'delete'](sector.id);
            }
        });
        writeStorage(collapsedKey, [...collapsed]);
        applySearch(true);
    });

    // ---- Filter by properties: button "Filter" next to the search, its panel with two fields of
    // chips ("with" / "without these properties"), the line above the list naming the chosen ones
    // (which properties there are and how they are tested: PROPERTIES; the filtering: applySearch())

    /** Name of a property in the filter. */
    function propertyName(key) {
        return t[PROPERTIES[key][0]] || key;
    }

    /**
     * Chooses the properties of the filter (known keys, each once; one in both fields stays only in
     * "with"), keeps them in the browser and shows the sections and entries they leave (not with
     * $apply false: while the editor starts, before it is drawn).
     */
    function setPropertyFilter(withKeys, withoutKeys, apply = true) {
        const known = (keys) => Array.from(new Set(keys)).filter((key) => Object.prototype.hasOwnProperty.call(PROPERTIES, key));
        propertyFilter.with = known(withKeys);
        propertyFilter.without = known(withoutKeys).filter((key) => !propertyFilter.with.includes(key));
        writeStorage(propertyFilterKey, propertyFilter.with.map((key) => '+' + key).concat(propertyFilter.without.map((key) => '-' + key)));
        if (apply) {
            applySearch();
        }
    }

    /**
     * Shows the chosen filter: chips in the panel (each with a button to remove it), the number on
     * the button "Filter" and the line above the list (called by applySearch()).
     */
    function showPropertyFilter() {
        const openButton = document.getElementById('mm-filter-open');
        if (!openButton) {
            return;
        }
        const count = propertyFilter.with.length + propertyFilter.without.length;
        ['with', 'without'].forEach((kind) => {
            document.getElementById('mm-filter-' + kind).replaceChildren(...propertyFilter[kind].map((key) => el('span', {class: 'badge mm-chip ' + (kind === 'with' ? 'bg-green-lt' : 'bg-red-lt'), 'data-mm-property': key}, [
                el('span', {text: propertyName(key)}),
                el('button', {type: 'button', class: 'btn-close ms-1', title: t.remove_user.replace('%s', propertyName(key)), 'aria-label': t.remove_user.replace('%s', propertyName(key)), on: {click: () => {
                    const other = kind === 'with' ? 'without' : 'with';
                    const rest = propertyFilter[kind].filter((chosen) => chosen !== key);
                    setPropertyFilter(kind === 'with' ? rest : propertyFilter[other], kind === 'with' ? propertyFilter[other] : rest);
                    document.getElementById('mm-filter-' + kind + '-input').focus();
                }}}),
            ])));
        });
        const counter = document.getElementById('mm-filter-count');
        counter.textContent = String(count);
        counter.classList.toggle('d-none', count === 0);
        openButton.classList.toggle('mm-filter-on', count > 0);
        const label = count > 0 ? t.filter_props_active.replace('%d', String(count)) : t.filter_props;
        openButton.title = label;
        openButton.setAttribute('aria-label', label);
        // The line above the list: "With: …" and "Without: …"
        const active = document.getElementById('mm-filter-active');
        if (active) {
            const parts = [];
            if (propertyFilter.with.length > 0) {
                parts.push(t.filter_with_list.replace('%s', propertyFilter.with.map(propertyName).join(', ')));
            }
            if (propertyFilter.without.length > 0) {
                parts.push(t.filter_without_list.replace('%s', propertyFilter.without.map(propertyName).join(', ')));
            }
            document.getElementById('mm-filter-active-text').textContent = parts.join(' – ');
            smoothToggle(active, count === 0);
        }
    }

    /** Opens or closes the panel of the filter (gently); closing puts the focus back on the button. */
    function togglePropertyPanel(open, focusButton = true) {
        const panel = document.getElementById('mm-filter-panel');
        const openButton = document.getElementById('mm-filter-open');
        if (open === !isHidden(panel)) {
            return;
        }
        openButton.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!open) {
            panel.querySelectorAll('.mm-filter-suggest').forEach((list) => showSuggestions(list.previousElementSibling, false));
            smoothToggle(panel, true);
            if (focusButton) {
                openButton.focus();
            }
            return;
        }
        // Placed below the button; moved to the left where it would stick out of the window
        panel.style.left = '';
        smoothToggle(panel, false);
        const box = panel.getBoundingClientRect();
        const over = box.right - (document.documentElement.clientWidth - 8);
        if (over > 0) {
            panel.style.left = -Math.min(over, Math.max(0, box.left - 8)) + 'px';
        }
        document.getElementById('mm-filter-with-input').focus();
    }

    /**
     * Fills the list of suggestions below a combobox field ($input; the list is the element named by
     * its aria-controls) and shows it, or hides it ($items null). $items: [{key, text}]; $marked: index
     * of the suggestion marked with ↑ / ↓ (-1: none); $attribute: the data attribute that carries the
     * key of each suggestion (e.g. "data-mm-property"); $choose(key): a click on a suggestion; $empty:
     * the grey line shown when there is none. Used by the filter by properties and by the users of
     * "Who sees it?".
     */
    function fillSuggestions(input, items, marked, attribute, choose, empty) {
        const list = document.getElementById(input.getAttribute('aria-controls'));
        const show = items !== null;
        const shown = items || [];
        list.replaceChildren(...(shown.length > 0 ? shown.map((item, index) => el('li', {}, [el('button', {
            type: 'button',
            class: 'dropdown-item' + (index === marked ? ' active' : ''),
            id: input.id + '-option-' + index,
            role: 'option',
            'aria-selected': index === marked ? 'true' : 'false',
            tabindex: '-1',
            [attribute]: item.key,
            text: item.text,
            // (mousedown: before the field loses the focus and closes the list)
            on: {mousedown: (event) => event.preventDefault(), click: () => choose(item.key)},
        })])) : [el('li', {class: 'dropdown-item-text text-muted small', text: empty})]));
        list.dataset.mmActive = String(marked);
        list.classList.toggle('show', show);
        input.setAttribute('aria-expanded', show ? 'true' : 'false');
        if (show && marked >= 0 && marked < shown.length) {
            input.setAttribute('aria-activedescendant', input.id + '-option-' + marked);
            list.children[marked].scrollIntoView({block: 'nearest'});
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    /**
     * Shows ($show) or hides the suggestions below a field of the panel ($input): the properties not
     * chosen in this field yet whose name contains the text typed (one chosen in the other field is
     * offered too: choosing it moves it). $active: index of the suggestion marked (↑ / ↓).
     */
    function showSuggestions(input, show, active = 0) {
        const kind = input.dataset.mmFilter;
        const text = input.value.trim().toLowerCase();
        const keys = show ? Object.keys(PROPERTIES).filter((key) => !propertyFilter[kind].includes(key) && propertyName(key).toLowerCase().includes(text)) : [];
        // (the index wraps around: ↑ on the first one marks the last one)
        const marked = keys.length > 0 ? (active + keys.length) % keys.length : -1;
        fillSuggestions(input, show ? keys.map((key) => ({key: key, text: propertyName(key)})) : null, marked, 'data-mm-property',
            (key) => chooseProperty(input, key), t.filter_no_property);
    }

    /** Adds a property to the field of $input (taken out of the other field) and empties the field. */
    function chooseProperty(input, key) {
        const kind = input.dataset.mmFilter;
        const other = kind === 'with' ? 'without' : 'with';
        const added = propertyFilter[kind].concat([key]);
        const rest = propertyFilter[other].filter((chosen) => chosen !== key);
        setPropertyFilter(kind === 'with' ? added : rest, kind === 'with' ? rest : added);
        input.value = '';
        showSuggestions(input, true);
        announce(t.filter_added.replace('%s', propertyName(key)));
    }

    /** Ends the filter by properties (all sections and entries shown again, as far as the search leaves them). */
    function resetPropertyFilter() {
        document.querySelectorAll('.mm-filter-input').forEach((input) => {
            input.value = '';
        });
        setPropertyFilter([], []);
    }

    if (document.getElementById('mm-filter-open')) {
        // The filter chosen last time (kept in the browser)
        const stored = readStorage(propertyFilterKey).map(String);
        propertyFilter.with = stored.filter((item) => item.startsWith('+')).map((item) => item.substring(1));
        propertyFilter.without = stored.filter((item) => item.startsWith('-')).map((item) => item.substring(1));
        setPropertyFilter(propertyFilter.with, propertyFilter.without, false);

        onElement('mm-filter-open', 'click', () => togglePropertyPanel(isHidden(document.getElementById('mm-filter-panel'))));
        // Escape on the button (panel closed): ends the filter
        onElement('mm-filter-open', 'keydown', (event) => {
            if (event.key === 'Escape' && isHidden(document.getElementById('mm-filter-panel')) && propertyFilter.with.length + propertyFilter.without.length > 0) {
                event.preventDefault();
                resetPropertyFilter();
            }
        });
        onElement('mm-filter-close', 'click', () => togglePropertyPanel(false));
        onElement('mm-filter-reset', 'click', () => {
            resetPropertyFilter();
            document.getElementById('mm-filter-with-input').focus();
        });
        onElement('mm-filter-active-reset', 'click', () => {
            resetPropertyFilter();
            document.getElementById('mm-filter-open').focus();
        });
        // Escape in the panel: closes the list of suggestions, then empties the field, then closes
        // the panel; a click outside the panel closes it too
        document.getElementById('mm-filter-panel').addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            const input = event.target.closest('.mm-filter-input');
            const list = input ? document.getElementById(input.getAttribute('aria-controls')) : null;
            if (list && list.classList.contains('show')) {
                showSuggestions(input, false);
            } else if (input && input.value !== '') {
                input.value = '';
            } else {
                togglePropertyPanel(false);
            }
        });
        document.addEventListener('mousedown', (event) => {
            const wrap = document.getElementById('mm-filter-open').parentElement;
            if (!isHidden(document.getElementById('mm-filter-panel')) && event.target instanceof Node && !wrap.contains(event.target)) {
                togglePropertyPanel(false, false);
            }
        });
        document.querySelectorAll('.mm-filter-input').forEach((input) => {
            const list = document.getElementById(input.getAttribute('aria-controls'));
            const marked = () => Number(list.dataset.mmActive || 0);
            // Clicking or typing into the field shows the suggestions (↓ too), leaving it hides them
            input.addEventListener('click', () => showSuggestions(input, true));
            input.addEventListener('input', () => showSuggestions(input, true));
            input.addEventListener('blur', () => showSuggestions(input, false));
            input.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    const open = list.classList.contains('show');
                    showSuggestions(input, true, open ? marked() + (event.key === 'ArrowDown' ? 1 : -1) : 0);
                } else if (event.key === 'Enter' && !event.isComposing) {
                    // (not submitting the form of the editor) Enter adds the marked suggestion
                    event.preventDefault();
                    const option = list.classList.contains('show') ? list.querySelector('.dropdown-item.active') : null;
                    if (option) {
                        chooseProperty(input, option.dataset.mmProperty);
                    } else {
                        showSuggestions(input, true);
                    }
                } else if (event.key === 'Backspace' && input.value === '' && propertyFilter[input.dataset.mmFilter].length > 0) {
                    // Backspace in the empty field removes the last chip of the field
                    const kind = input.dataset.mmFilter;
                    const rest = propertyFilter[kind].slice(0, -1);
                    setPropertyFilter(kind === 'with' ? rest : propertyFilter.with, kind === 'with' ? propertyFilter.without : rest);
                    showSuggestions(input, true);
                }
            });
        });
    }

    // Taking over another layout loads it into the editor; unsaved changes would be lost.
    const copyForm = document.getElementById('mm-copy-form');
    if (copyForm) {
        copyForm.addEventListener('submit', (event) => {
            if (dirty && copyForm.dataset.mmAsked !== '1') {
                event.preventDefault();
                ask(t.discard, {danger: true, ok: t.discard_ok}).then((confirmed) => {
                    if (confirmed) {
                        copyForm.dataset.mmAsked = '1';
                        copyForm.requestSubmit();
                    }
                });
                return;
            }
            delete copyForm.dataset.mmAsked;
            setDirty(false);
        });
    }

    // Changing the scope loads another layout; unsaved changes would be lost.
    const scopeSelect = document.getElementById('mm-scope');
    scopeSelect.addEventListener('change', () => {
        const load = () => {
            setDirty(false);
            scopeSelect.form.submit();
        };
        if (!dirty) {
            load();
            return;
        }
        ask(t.discard, {danger: true, ok: t.discard_ok}).then((confirmed) => {
            if (confirmed) {
                load();
            } else {
                scopeSelect.value = scopeSelect.querySelector('option[selected]').value;
            }
        });
    });

    window.addEventListener('beforeunload', (event) => {
        if (dirty) {
            event.preventDefault();
            // Older browsers show the dialog only with returnValue set.
            event.returnValue = t.unsaved;
        }
    });

    render();
    // A layout taken over from another one starts unsaved: the hints are shown at once
    setDirty(dirty);
    // The state the editor opened with: the first step of undo / redo. It counts as saved unless
    // the editor opened with unsaved changes. (Saving always leaves the page – form submit – so
    // savedSnapshot does not need to be updated afterwards.)
    history = [snapshot()];
    historyIndex = 0;
    savedSnapshot = dirty ? null : history[0];
    updateUndoButtons();
    onElement('mm-undo', 'click', undo);
    onElement('mm-redo', 'click', redo);
    // Ctrl+Z undoes, Ctrl+Y or Ctrl+Shift+Z redoes (Cmd on a Mac) – not in text fields (there the
    // browser undoes the typing) and not while a dialog is open
    document.addEventListener('keydown', (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.altKey || document.querySelector('.modal.show')) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (target && target.closest('input, textarea, select, [contenteditable="true"]')) {
            return;
        }
        const key = event.key.toLowerCase();
        if (key === 'z' && !event.shiftKey) {
            event.preventDefault();
            undo();
        } else if (key === 'y' || (key === 'z' && event.shiftKey)) {
            event.preventDefault();
            redo();
        }
    });

    // Page options: the menus are either collapsed or hidden at the edge, not both – switching one
    // on switches the other one off
    [['mm-f-collapse', 'mm-f-hidemenus'], ['mm-f-hidemenus', 'mm-f-collapse']].forEach(([id, other]) => onElement(id, 'change', () => {
        if (field(id).checked) {
            field(other).checked = false;
        }
    }));

    // ---------------------------------------------------------------- finding a section or entry

    /**
     * The section or entry with this id in the editor, with the list it is in (a section of the
     * main menu, the user menu, the header or the footer; null for a section itself), or null.
     * Looked up anew each time: undo and redo replace the objects.
     */
    function findById(id) {
        for (const sector of sectors) {
            if (sector.id === id) {
                return {node: sector, list: null};
            }
        }
        for (const list of [...sectors, userMenu, header, footer].filter(Boolean)) {
            const entry = list.entries.find((candidate) => candidate.id === id);
            if (entry) {
                return {node: entry, list: list};
            }
        }
        return null;
    }

    /**
     * Shows a section or entry in the list: the search and the filters end, its section opens, the
     * page scrolls to it and it is marked for a moment (class "mm-flash", see editor.css).
     */
    function revealNode(node, list) {
        if (searchTerm || pluginFilter || propertyFilter.with.length + propertyFilter.without.length > 0) {
            resetPropertyFilter();
            field('mm-search').value = '';
            searchTerm = '';
            pluginFilter = '';
            updatePluginFilter();
            applySearch();
        }
        if (list && isCollapsed(list)) {
            setCollapsed(list, false);
        }
        const item = Array.from(editor.querySelectorAll('.mm-entry, .mm-sector')).find((element) => nodes.get(element) === node);
        if (!item) {
            return;
        }
        item.scrollIntoView({block: 'center', behavior: smoothMotion() ? 'smooth' : 'auto'});
        item.classList.remove('mm-flash');
        // (read once, so the animation starts again when it is shown twice in a row)
        void item.offsetWidth;
        item.classList.add('mm-flash');
        window.setTimeout(() => item.classList.remove('mm-flash'), 2500);
    }

    // ---------------------------------------------------------------- "Who sees it?"
    // A Pro function (see Explain, ToolsController::whynot()): in the dialog of a section or entry of
    // the main menu, a check for a user (the own one by default), a profile and an entity of that
    // user. The server answers with the layout that applies to the user as saved – unsaved changes of
    // the editor are not part of it (said in the dialog).

    const whyNotElement = field('mm-whynot');
    // The section or entry asked about, and the number of the newest request (older answers are ignored)
    let whyNotId = '';
    let whyNotRequest = 0;
    // The users suggested for the text typed last ({login, name}, see ConfigController::users())
    let whyNotUsers = [];

    /**
     * The login to check: the one of the user chosen (the field then shows "Name (login)", the login
     * is in data-mm-login), else the text typed (a login typed by hand).
     */
    function whyNotLogin() {
        const input = field('mm-whynot-user');
        return input.dataset.mmLogin !== undefined ? input.dataset.mmLogin : input.value.trim();
    }

    /** Shows a user in the field as in the suggestions, "Name (login)" (only the login without a name). */
    function whyNotShowUser(login, text) {
        const input = field('mm-whynot-user');
        input.value = text || login;
        input.dataset.mmLogin = login;
    }

    /** Shows ($show) or hides the users suggested; $marked: the one marked with ↑ / ↓ (-1: none). */
    function whyNotSuggest(show, marked = -1) {
        fillSuggestions(field('mm-whynot-user'), show && whyNotUsers.length > 0 ? whyNotUsers.map((user) => ({key: user.login, text: whyNotUserText(user)})) : null,
            marked, 'data-mm-login', whyNotChoose, '');
    }

    /** "Name (login)" of a suggested user, as the server names the user in its answer. */
    function whyNotUserText(user) {
        return user.name ? user.name + ' (' + user.login + ')' : user.login;
    }

    /** A suggested user chosen: shown in the field, the list closed (until the next typing), checked. */
    function whyNotChoose(login) {
        const user = whyNotUsers.find((other) => other.login === login);
        whyNotShowUser(login, user ? whyNotUserText(user) : login);
        whyNotSuggest(false);
        whyNotCheck(true);
    }

    /** Asks the server for the user, profile and entity chosen ($fresh: a new user, his defaults). */
    function whyNotCheck(fresh) {
        const request = ++whyNotRequest;
        const body = new URLSearchParams({scope: data.scope, node: whyNotId, login: whyNotLogin()});
        if (!fresh && field('mm-whynot-profile').value) {
            body.set('profiles_id', field('mm-whynot-profile').value);
            if (field('mm-whynot-entity').value) {
                body.set('entities_id', field('mm-whynot-entity').value);
            }
        }
        const error = field('mm-whynot-error');
        const done = busyButton(field('mm-whynot-check'));
        window.fetch(data.whynot_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: body})
            .then((response) => response.json().catch(() => ({})).then((answer) => (response.ok ? answer : Promise.reject(new Error(answer.error || t.whynot_failed)))))
            .then((answer) => {
                if (request !== whyNotRequest) {
                    return;
                }
                smoothToggle(error, true);
                showWhyNot(answer);
            })
            .catch((problem) => {
                if (request !== whyNotRequest) {
                    return;
                }
                error.textContent = problem && problem.message && problem.message !== 'Failed to fetch' ? problem.message : t.whynot_failed;
                smoothToggle(error, false);
                field('mm-whynot-result').replaceChildren();
            })
            .finally(done);
    }

    /** Fills the choices of the profile and entity and shows the answer (see ToolsController::whynot()). */
    function showWhyNot(answer) {
        // The user checked, named as in the suggestions ("Name (login)"; the server says it in "user"). A
        // user just chosen from the suggestions keeps the text chosen
        const userInput = field('mm-whynot-user');
        if (!(userInput.dataset.mmLogin === (answer.login || '') && userInput.value !== '')) {
            whyNotShowUser(answer.login || '', answer.user || '');
        }
        const profileSelect = field('mm-whynot-profile');
        profileSelect.replaceChildren(...(answer.profiles || []).map((profile) => el('option', {value: String(profile.id), text: profile.name, selected: profile.id === answer.profile})));
        profileSelect.disabled = (answer.profiles || []).length < 2;
        const chosen = (answer.profiles || []).find((profile) => profile.id === answer.profile);
        const entitySelect = field('mm-whynot-entity');
        entitySelect.replaceChildren(...(chosen ? chosen.entities : []).map((entity) => el('option', {value: String(entity.id), text: entity.name, selected: entity.id === answer.entity})));
        entitySelect.disabled = !chosen || chosen.entities.length < 2;

        // A line with a symbol: green tick (shown), red cross (a reason), blue i (a note)
        const line = (icon, colour, text) => el('li', {class: 'd-flex align-items-start gap-2 mb-2'}, [
            el('i', {class: 'ti ' + icon + ' ' + colour + ' mt-1 flex-shrink-0', 'aria-hidden': 'true'}), el('span', {text: text}),
        ]);
        const verdict = (answer.visible ? t.whynot_visible : t.whynot_hidden).replace('%1$s', answer.user || '').replace('%2$s', answer.name || nameOf((findById(whyNotId) || {node: {}}).node));
        const result = el('div', {class: 'mm-whynot-result'}, [
            el('p', {class: 'fw-bold d-flex align-items-start gap-2 mb-2 ' + (answer.visible ? 'text-success' : 'text-danger'), 'data-mm-whynot': answer.visible ? 'visible' : 'hidden'}, [
                el('i', {class: 'ti ' + (answer.visible ? 'ti-circle-check' : 'ti-circle-x') + ' fs-2 flex-shrink-0', 'aria-hidden': 'true'}), el('span', {text: verdict}),
            ]),
            el('ul', {class: 'list-unstyled mb-0'}, [
                ...(answer.reasons || []).map((text) => line('ti-x', 'text-danger', text)),
                ...(answer.notes || []).map((text) => line('ti-info-circle', 'text-azure', text)),
                line('ti-layout-list', 'text-secondary', answer.applies || ''),
            ]),
        ]);
        field('mm-whynot-result').replaceChildren(result);
    }

    /** Opens "Who sees it?" for a section or entry of the main menu (above the edit dialog). */
    function whyNot(node) {
        whyNotId = node.id;
        field('mm-whynot-node').textContent = nameOf(node);
        // Another user only for who may see the users (else always oneself)
        smoothToggle(field('mm-whynot-user-part'), !data.whynot_others);
        field('mm-whynot-user').value = '';
        delete field('mm-whynot-user').dataset.mmLogin;
        whyNotUsers = [];
        whyNotSuggest(false);
        ['mm-whynot-profile', 'mm-whynot-entity'].forEach((id) => {
            field(id).replaceChildren();
            field(id).disabled = true;
        });
        field('mm-whynot-result').replaceChildren();
        smoothToggle(field('mm-whynot-error'), true);
        // The answer is about the saved layouts
        smoothToggle(field('mm-whynot-unsaved'), !dirty);
        window.bootstrap.Modal.getOrCreateInstance(whyNotElement).show();
        // First for oneself: the answer brings the choices
        whyNotCheck(true);
    }

    if (whyNotElement && data.whynot_url && window.bootstrap) {
        onElement('mm-f-whynot', 'click', () => {
            const found = dialogWhyNotNode ? findById(dialogWhyNotNode.id) : null;
            if (found) {
                whyNot(found.node);
            }
        });
        onElement('mm-whynot-check', 'click', () => whyNotCheck(true));
        // In the field: ↓ / ↑ mark a suggestion (↓ opens the list again), Enter chooses the marked
        // one or checks the text typed, Escape closes the list (a second Escape closes the dialog)
        const whyNotInput = field('mm-whynot-user');
        const whyNotList = field('mm-whynot-users-found');
        const whyNotMarked = () => Number(whyNotList.dataset.mmActive || -1);
        whyNotInput.addEventListener('keydown', (event) => {
            const open = whyNotList.classList.contains('show');
            if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && whyNotUsers.length > 0) {
                event.preventDefault();
                const count = whyNotUsers.length;
                // (wraps around; the first ↓ marks the first one, the first ↑ the last one)
                const next = open && whyNotMarked() >= 0 ? whyNotMarked() + (event.key === 'ArrowDown' ? 1 : -1) : (event.key === 'ArrowDown' ? 0 : -1);
                whyNotSuggest(true, (next + count) % count);
            } else if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                // (not "Apply and save" of the edit dialog below)
                event.stopPropagation();
                const option = open ? whyNotList.querySelector('.dropdown-item.active') : null;
                if (option) {
                    whyNotChoose(option.dataset.mmLogin);
                } else {
                    whyNotSuggest(false);
                    whyNotCheck(true);
                }
            } else if (event.key === 'Escape' && open) {
                // (not closing the dialog: only the list)
                event.preventDefault();
                event.stopPropagation();
                whyNotSuggest(false);
            }
        });
        whyNotInput.addEventListener('blur', () => whyNotSuggest(false));
        // Suggestions of users while typing (at least 2 characters, as in the tab Rights, see
        // ConfigController::users()); typing again forgets the user chosen before
        let whyNotSearch = 0;
        whyNotInput.addEventListener('input', () => {
            delete whyNotInput.dataset.mmLogin;
            const text = whyNotInput.value.trim();
            const request = ++whyNotSearch;
            if (!data.users_url || text.length < 2) {
                whyNotUsers = [];
                whyNotSuggest(false);
                return;
            }
            window.fetch(data.users_url + '?q=' + encodeURIComponent(text), {credentials: 'same-origin', headers: ajaxHeaders()})
                .then((response) => (response.ok ? response.json() : []))
                .then((users) => {
                    // Only the answer to the last text typed, and only while the field has the focus
                    // (a user chosen or the dialog closed in the meantime: no list)
                    if (request === whyNotSearch) {
                        whyNotUsers = Array.isArray(users) ? users : [];
                        whyNotSuggest(document.activeElement === whyNotInput);
                    }
                })
                .catch(() => {});
        });
        // Another profile: its first entity; another entity: as chosen
        onElement('mm-whynot-profile', 'change', () => {
            field('mm-whynot-entity').replaceChildren();
            whyNotCheck(false);
        });
        onElement('mm-whynot-entity', 'change', () => whyNotCheck(false));
        // Shown above the edit dialog: that one works as before again when this one closes
        whyNotElement.addEventListener('hidden.bs.modal', () => {
            if (window.MenuManagerDialogs && typeof window.MenuManagerDialogs.restoreBelow === 'function') {
                window.MenuManagerDialogs.restoreBelow(field('mm-f-whynot'));
            }
        });
    }

    // ---------------------------------------------------------------- "Clean up"
    // A Pro function (see Cleanup, ToolsController::cleanup()): the layout in the editor (also with
    // unsaved changes) is sent to the server, which lists its problems; each one has direct actions
    // here. Every fix is a change of the editor (undo, redo, "Save").

    const cleanupElement = field('mm-cleanup');
    // The problems listed (see show), by kind
    let cleanupProblems = [];
    let cleanupRequest = 0;

    /** The layout as "Save" sends it (with what the editor knows of GLPI's menu: "npage", "available"). */
    function cleanupLayout() {
        return JSON.stringify({sectors: sectors, usermenu: userMenu ? userMenu.entries : undefined, footer: footerState() || undefined, header: headerState() || undefined});
    }

    /** Asks the server for the problems of the layout in the editor and lists them. */
    function cleanupCheck() {
        const request = ++cleanupRequest;
        const done = busyButton(field('mm-cleanup-again'));
        const error = field('mm-cleanup-error');
        window.fetch(data.cleanup_url, {method: 'POST', credentials: 'same-origin', headers: ajaxHeaders(), body: new URLSearchParams({scope: data.scope, layout: cleanupLayout()})})
            .then((response) => response.json().catch(() => ({})).then((answer) => (response.ok ? answer : Promise.reject(new Error(answer.error || t.cleanup_failed)))))
            .then((answer) => {
                if (request !== cleanupRequest) {
                    return;
                }
                smoothToggle(error, true);
                cleanupProblems = answer.problems || [];
                showCleanup();
            })
            .catch((problem) => {
                if (request !== cleanupRequest) {
                    return;
                }
                error.textContent = problem && problem.message && problem.message !== 'Failed to fetch' ? problem.message : t.cleanup_failed;
                smoothToggle(error, false);
            })
            .finally(done);
    }

    /** Names of the values of a limit that do not exist (ids or logins). */
    function unknownValuesText(problem) {
        return problem.detail.values.map((value) => (typeof value === 'number' ? '#' + value : value)).join(', ');
    }

    /** What a problem says about its section or entry. */
    function cleanupText(problem) {
        const detail = problem.detail || {};
        switch (problem.kind) {
        case 'unused':
            // (the start of the counting: "since the statistics were started", else since the day chosen)
            return detail.since ? t.cleanup_unused_since_text.replace('%s', formatDate(detail.since)) : t.cleanup_unused_text;
        case 'expired':
            return t.cleanup_expired_text.replace('%s', formatDate(detail.until));
        case 'unknown_limit':
            return (t['cleanup_unknown_' + detail.key] || t.cleanup_unknown_groups).replace('%s', unknownValuesText(problem))
                + (detail.all ? ' ' + t.cleanup_unknown_all : '');
        case 'missing_target':
            return t.cleanup_missing_target_text.replace('%s', detail.url);
        case 'bad_url':
            return t.cleanup_bad_url_text.replace('%s', detail.url);
        case 'duplicate':
            return t.cleanup_duplicate_text.replace('%1$s', urlText(detail.url)).replace('%2$d', String((detail.ids || []).length));
        default:
            return t.cleanup_empty_section_text;
        }
    }

    /**
     * The actions of a problem: [key, label, danger]. The first one is the one "Fix all" applies (none
     * for duplicates: which one to keep is a choice).
     */
    function cleanupActions(problem) {
        switch (problem.kind) {
        case 'unused':
            return [['hide', t.hide]];
        case 'expired':
            return [['hide', t.hide], ['remove_period', t.cleanup_remove_period]];
        case 'unknown_limit':
            return [['remove', t.cleanup_remove_values], ['hide', t.hide]];
        case 'missing_target':
        case 'bad_url':
            return [['hide', t.hide], ['edit', t.edit]];
        case 'duplicate':
            return [['show', t.cleanup_show]];
        default:
            return [['delete', t.delete, true], ['hide', t.hide]];
        }
    }

    /**
     * Applies an action to a problem (false if its section or entry is not there any more). Changes
     * the editor only: undo and redo, and "Save" keeps them.
     */
    function cleanupApply(problem, action) {
        const found = findById(problem.id);
        if (!found) {
            return false;
        }
        const node = found.node;
        switch (action) {
        case 'hide':
            node.hidden = true;
            break;
        case 'remove_period':
            delete node.from;
            delete node.until;
            break;
        case 'remove': {
            const values = node[problem.detail.key] || [];
            setLimit(node, problem.detail.key, values.filter((value) => !problem.detail.values.includes(value)));
            // Fix all: where the limit ends with it, the entry is hidden instead of being shown to more users
            if (problem.detail.all && problem.fixAll) {
                node.hidden = true;
            }
            break;
        }
        case 'delete':
            if (found.list === null && node.custom) {
                sectors.splice(sectors.indexOf(node), 1);
            }
            break;
        default:
            return false;
        }
        return true;
    }

    // "Not clicked since" of the group of unused entries ("YYYY-MM-DD"; '' = the start of the counting)
    let cleanupSince = '';

    /** Today as "YYYY-MM-DD" (local day). */
    function todayDay() {
        const now = new Date();
        return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
    }

    /**
     * Entries of the main menu nobody clicked since $since (data.stats.last: day of the last click per
     * entry): like Cleanup::find() – not hidden, no separators, not the entry of the editor, not in a
     * hidden section, only entries that exist here.
     */
    function unusedSince(since) {
        const last = (data.stats || {}).last || {};
        const found = [];
        sectors.forEach((sector) => {
            if (sector.hidden) {
                return;
            }
            sector.entries.forEach((entry) => {
                if (entry.hidden || isSeparator(entry) || isEditorEntry(entry) || entry.available === false) {
                    return;
                }
                // ("YYYY-MM-DD" compare as text; never clicked: '')
                const day = last[entry.id] || '';
                if (day === '' || day < since) {
                    found.push({kind: 'unused', id: entry.id, list: sector.id, detail: {since: since}});
                }
            });
        });
        return found;
    }

    /**
     * The choice of the day for the unused entries (at the start of their group): from the start of
     * the counting to today; a change lists them again at once.
     */
    function cleanupSinceField(since) {
        const start = (data.stats || {}).since_day || '';
        const input = el('input', {type: 'date', class: 'form-control form-control-sm w-auto', id: 'mm-cleanup-since', value: since, min: start, max: todayDay(),
            on: {change: (event) => {
                const value = event.target.value;
                // (an empty or impossible day: the start of the counting)
                cleanupSince = value && value >= start && value <= todayDay() ? value : '';
                showCleanup();
                const again = field('mm-cleanup-since');
                if (again) {
                    again.focus();
                }
            }}});
        return el('label', {class: 'd-flex align-items-center gap-2 small mb-0', for: 'mm-cleanup-since'}, [el('span', {text: t.cleanup_unused_since}), input]);
    }

    /** Lists the problems, by kind, each with its actions; "Fix all" per kind. */
    function showCleanup() {
        const body = field('mm-cleanup-body');
        // (only problems whose section or entry is still there)
        cleanupProblems = cleanupProblems.filter((problem) => findById(problem.id) !== null);
        // Unused entries: as the server found them (never clicked since the start of the counting), or
        // for a later day chosen in their group, found here from the days of the last clicks
        const stats = data.stats || {};
        const counting = !!stats.enabled && !!stats.since_day;
        const since = counting ? (cleanupSince || stats.since_day) : '';
        const problems = counting && since !== stats.since_day
            ? cleanupProblems.filter((problem) => problem.kind !== 'unused').concat(unusedSince(since))
            : cleanupProblems;
        if (problems.length === 0 && !counting) {
            body.replaceChildren(el('p', {class: 'mb-0 d-flex align-items-center gap-2 text-success', 'data-mm-cleanup': 'none'}, [
                el('i', {class: 'ti ti-circle-check fs-2', 'aria-hidden': 'true'}), el('span', {text: t.cleanup_none}),
            ]));
            return;
        }
        const groups = [];
        const all = problems;
        ['unused', 'expired', 'unknown_limit', 'missing_target', 'bad_url', 'duplicate', 'empty_section'].forEach((kind) => {
            const problems = all.filter((problem) => problem.kind === kind);
            // (the group of unused entries stays while the clicks are counted: it holds the day)
            if (problems.length === 0 && !(kind === 'unused' && counting)) {
                return;
            }
            if (problems.length === 0) {
                groups.push(el('section', {class: 'mb-3', 'data-mm-cleanup': kind}, [
                    el('div', {class: 'd-flex flex-wrap align-items-center gap-2 mb-1'}, [el('h3', {class: 'h4 mb-0', text: t.cleanup_unused_title}), cleanupSinceField(since)]),
                    el('p', {class: 'small text-success mb-0', text: t.cleanup_unused_none}),
                ]));
                return;
            }
            const primary = cleanupActions(problems[0])[0];
            const fixAll = kind === 'duplicate' || problems.length < 2 ? null : el('button', {type: 'button', class: 'btn btn-sm btn-outline-secondary ms-auto', 'data-mm-cleanup-all': kind,
                text: t.cleanup_fix_all.replace('%s', primary[1]), on: {click: () => cleanupRun(problems, primary[0])}});
            groups.push(el('section', {class: 'mb-3', 'data-mm-cleanup': kind}, [
                el('div', {class: 'd-flex flex-wrap align-items-center gap-2 mb-1'}, [
                    el('h3', {class: 'h4 mb-0', text: (kind === 'unused' && counting ? t.cleanup_unused_title : t['cleanup_' + kind]) + ' (' + problems.length + ')'}),
                    kind === 'unused' && counting ? cleanupSinceField(since) : null,
                    fixAll,
                ]),
                el('ul', {class: 'list-group'}, problems.map((problem) => {
                    const found = findById(problem.id);
                    const where = found.list ? (found.list.usermenu || isBar(found.list) ? found.list.title : nameOf(found.list)) : t.section;
                    return el('li', {class: 'list-group-item d-flex flex-wrap align-items-center gap-2'}, [
                        el('i', {class: 'mm-icon ' + iconOf(found.node), 'aria-hidden': 'true'}),
                        el('div', {class: 'me-auto'}, [
                            el('button', {type: 'button', class: 'btn btn-link p-0 text-reset fw-bold', title: t.cleanup_show, text: nameOf(found.node), on: {click: () => cleanupRun([problem], 'show')}}),
                            el('span', {class: 'text-secondary small ms-1', text: '(' + where + ')'}),
                            el('div', {class: 'small text-secondary', text: cleanupText(problem)}),
                        ]),
                        el('div', {class: 'd-flex flex-wrap gap-1'}, cleanupActions(problem).map(([action, label, danger]) => el('button', {
                            type: 'button', class: 'btn btn-sm ' + (danger ? 'btn-outline-danger' : 'btn-outline-secondary'), 'data-mm-cleanup-action': action, text: label,
                            on: {click: () => cleanupRun([problem], action)},
                        }))),
                    ]);
                })),
            ]));
        });
        body.replaceChildren(...groups);
    }

    /**
     * Runs an action for problems: "show" and "edit" close the dialog and go to the entry; the others
     * change the editor (asked first where they show an entry to more users, or delete a section).
     */
    function cleanupRun(problems, action) {
        if (action === 'show' || action === 'edit') {
            const problem = problems[0];
            window.bootstrap.Modal.getOrCreateInstance(cleanupElement).hide();
            const ids = action === 'show' && problem.detail && problem.detail.ids ? problem.detail.ids : [problem.id];
            const found = findById(ids[0]);
            if (!found) {
                return;
            }
            if (action === 'edit') {
                if (found.list) {
                    editEntry(found.node, found.list);
                } else {
                    editNode(found.node, null);
                }
                return;
            }
            revealNode(found.node, found.list);
            // Duplicates: the others are marked too
            ids.slice(1).forEach((id) => {
                const other = findById(id);
                if (other) {
                    const item = Array.from(editor.querySelectorAll('.mm-entry')).find((element) => nodes.get(element) === other.node);
                    if (item) {
                        item.classList.add('mm-flash');
                        window.setTimeout(() => item.classList.remove('mm-flash'), 2500);
                    }
                }
            });
            return;
        }
        const fixAll = problems.length > 1;
        // Removing the last values of a limit shows the entry to more users: asked first (one by one;
        // "Fix all" hides those entries instead)
        const widens = !fixAll && action === 'remove' && problems[0].detail.all;
        const deletes = action === 'delete';
        (widens || deletes ? ask(widens ? t.cleanup_remove_all_confirm : t.confirm_delete, {danger: deletes, ok: deletes ? t.delete : t.cleanup_remove_values}) : Promise.resolve(true)).then((confirmed) => {
            if (!confirmed) {
                return;
            }
            let count = 0;
            problems.forEach((problem) => {
                if (cleanupApply(Object.assign({}, problem, {fixAll: fixAll}), action)) {
                    count++;
                    cleanupProblems = cleanupProblems.filter((other) => other !== problem);
                }
            });
            if (count > 0) {
                markDirty();
                render();
                announce(t.cleanup_done.replace('%d', String(count)));
            }
            showCleanup();
        });
    }

    if (cleanupElement && data.cleanup_url && window.bootstrap) {
        onElement('mm-cleanup-open', 'click', () => {
            field('mm-cleanup-body').replaceChildren(el('div', {class: 'text-secondary', text: t.cleanup_checking}));
            // (each time from the start of the counting)
            cleanupSince = '';
            window.bootstrap.Modal.getOrCreateInstance(cleanupElement).show();
            cleanupCheck();
        });
        onElement('mm-cleanup-again', 'click', cleanupCheck);
    } else {
        smoothToggle(field('mm-cleanup-open'), true);
    }

    // The choice of the layout: the chosen name in full as tooltip (a long one is cut off with "…")
    const scopeChoice = field('mm-scope');
    if (scopeChoice) {
        const showScopeTitle = () => {
            const option = scopeChoice.options[scopeChoice.selectedIndex];
            scopeChoice.title = option ? option.textContent.trim() : '';
        };
        scopeChoice.addEventListener('change', showScopeTitle);
        showScopeTitle();
    }

    // A link "preview" in a message (data-mm-preview-open, e.g. after loading a template): the preview
    document.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('[data-mm-preview-open]') : null;
        if (link && field('mm-preview-open')) {
            event.preventDefault();
            field('mm-preview-open').click();
        }
    });

    // ---------------------------------------------------------------- templates
    // Ready layouts of the main menu (see Templates): the chosen one is built on the server against
    // GLPI's menu of this layout and replaces the sections in the editor – not saved, undo possible.

    const templatesElement = field('mm-templates');

    /** Fills the list of the templates (the first one chosen). */
    function fillTemplates() {
        const list = field('mm-templates-list');
        list.replaceChildren(...(data.templates || []).map((template, index) => el('label', {class: 'list-group-item d-flex gap-2 align-items-start'}, [
            el('input', {type: 'radio', class: 'form-check-input mt-1 flex-shrink-0', name: 'mm-template', value: template.key, checked: index === 0}),
            el('span', {}, [el('strong', {class: 'd-block', text: template.name}), el('span', {class: 'small text-secondary', text: template.description})]),
        ])));
    }

    /** Loads the chosen template into the editor. */
    function loadTemplate() {
        const chosen = templatesElement.querySelector('input[name="mm-template"]:checked');
        if (!chosen) {
            return;
        }
        const template = (data.templates || []).find((candidate) => candidate.key === chosen.value) || {name: chosen.value};
        const done = busyButton(field('mm-templates-load'));
        const error = field('mm-templates-error');
        window.fetch(data.template_url + '?' + new URLSearchParams({scope: data.scope, key: chosen.value}), {credentials: 'same-origin', headers: ajaxHeaders()})
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then((answer) => {
                if (!Array.isArray(answer.sectors)) {
                    return Promise.reject(new Error('answer'));
                }
                smoothToggle(error, true);
                // Footer and header entries standing for an own section the template does not have go
                // (as with "Take over"): they would show nothing
                sectors = answer.sectors;
                const sectionIds = new Set(sectors.map((sector) => sector.id));
                [header, footer].filter(Boolean).forEach((bar) => {
                    bar.entries = bar.entries.filter((entry) => entry.kind !== 'section' || sectionIds.has(entry.key));
                });
                selected.clear();
                markDirty();
                render();
                window.bootstrap.Modal.getOrCreateInstance(templatesElement).hide();
                // "preview" in the message opens the preview (see the click handler below)
                if (window.MenuManagerDialogs) {
                    window.MenuManagerDialogs.notify(t.template_loaded.replace('%1$s', template.name), 'info', {inline: {token: '%2$s', label: t.template_preview, data: {mmPreviewOpen: '1'}}});
                }
                return null;
            })
            .catch(() => {
                error.textContent = t.template_failed;
                smoothToggle(error, false);
            })
            .finally(done);
    }

    if (templatesElement && data.template_url && (data.templates || []).length > 0 && window.bootstrap) {
        document.querySelectorAll('[data-mm-templates-open]').forEach((button) => button.addEventListener('click', () => {
            fillTemplates();
            smoothToggle(field('mm-templates-error'), true);
            window.bootstrap.Modal.getOrCreateInstance(templatesElement).show();
        }));
        onElement('mm-templates-load', 'click', loadTemplate);
    }

    // ---------------------------------------------------------------- what a version changed
    // Below the choice of the versions: who saved the chosen one and what it changed compared to the
    // version before (stored with it, see Changes; "–" for versions saved before that was recorded).

    function showVersionSummary() {
        const option = field('mm-version') ? field('mm-version').selectedOptions[0] : null;
        const line = field('mm-version-summary');
        if (!line) {
            return;
        }
        if (!option) {
            line.textContent = '';
            return;
        }
        const parts = [];
        if (option.dataset.user) {
            parts.push(t.version_saved_by.replace('%s', option.dataset.user));
        }
        parts.push(t.version_changes.replace('%s', option.dataset.summary || '–'));
        line.textContent = parts.join(' · ');
    }
    onElement('mm-version', 'change', showVersionSummary);
    showVersionSummary();

    // "Edit menu entry" on the page of an embedded website: open the dialog of that entry at once –
    // wherever it is: in the header, the user menu, a section or the footer (an embedded website is
    // often a link of the header or footer)
    if (data.edit) {
        for (const sector of [header, userMenu, ...sectors, footer].filter(Boolean)) {
            const entry = sector.entries.find((candidate) => candidate.id === data.edit);
            if (entry) {
                editEntry(entry, sector);
                break;
            }
        }
    }
})();
