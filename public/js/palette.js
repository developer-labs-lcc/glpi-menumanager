/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Quick search ("command palette"), opened with Ctrl+K (Cmd+K on a Mac) on every page of GLPI:
 * one field that finds the entries of the menu as arranged (also the favorites, recently viewed
 * objects and the extra menu – everything with an address in the menu – and the sub-pages of the
 * entries, such as "Setup" of a plugin), opens a ticket by its number ("#1234" or just "1234")
 * and offers actions ("Create ticket", …; meta "menumanager-palette", see setup.php). ↑ / ↓ choose, Enter opens, Escape closes. GLPI's own "Find
 * menu" (Ctrl+Alt+G) stays as it is. The same actions are in the button "Create" (+) of the header.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.1
 * @created   2026-10-28
 * @changed   2026-12-03
 */
(function () {
    'use strict';

    const MAX_RESULTS = 12;

    /** Texts, actions and the address of tickets (meta tag from setup.php). */
    function settings() {
        const meta = document.querySelector('meta[name="menumanager-palette"]');
        try {
            return JSON.parse(meta ? meta.content : 'null');
        } catch (error) {
            return null;
        }
    }

    /**
     * Whether a link of the menu is hidden by the layout: class "mm-hidden" on the link, on its icon,
     * on an element around it, or on the icon of the section it is in (the hidden entry or section of
     * the current page, which GLPI needs in its menu, see MenuRenderer::HIDDEN_CLASS). Sections shown
     * elsewhere (header, footer, user menu, extra menu) have other classes and are found.
     */
    function hiddenByLayout(link) {
        if (link.closest('.mm-hidden') || link.querySelector(':scope > i.mm-hidden')) {
            return true;
        }
        // Each list item of a menu around the link: hidden if its own button or link (direct child
        // ".nav-link") has the icon with "mm-hidden"
        for (let item = link.closest('li.nav-item'); item; item = item.parentElement ? item.parentElement.closest('li.nav-item') : null) {
            if (item.querySelector(':scope > .nav-link > i.mm-hidden')) {
                return true;
            }
        }
        return false;
    }

    /**
     * The entries of the menus of the page: address, name, icon and section (each address once; the
     * copies of the extra menu and of the user menu are the same links). Not those hidden by the
     * layout (see hiddenByLayout()).
     */
    function menuEntries() {
        const seen = new Set();
        const entries = [];
        document.querySelectorAll('.navbar-nav a[href], .mm-side-panel a[href], .user-menu a.dropdown-item[href]').forEach((link) => {
            const href = link.getAttribute('href') || '';
            // Only real pages (not "#", separators or scripts): ^\s*(javascript|data|vbscript): = an address of one of
            // these schemes, in any case and after spaces (browsers ignore both)
            if (href === '' || href.startsWith('#') || /^\s*(javascript|data|vbscript):/i.test(href) || link.closest('.mm-palette') || hiddenByLayout(link)) {
                return;
            }
            // The name without the badges the plugin adds (mark "New", number of results)
            const copy = link.cloneNode(true);
            copy.querySelectorAll('.badge').forEach((badge) => badge.remove());
            const name = (copy.textContent || '').replace(/\s+/g, ' ').trim();
            if (name === '' || seen.has(link.href)) {
                return;
            }
            seen.add(link.href);
            const icon = link.querySelector('i');
            // The section: the toggle of the dropdown the link is in
            const section = link.closest('.dropdown-menu, .collapse');
            const toggle = section && section.previousElementSibling ? section.previousElementSibling : null;
            entries.push({
                name: name,
                url: link.href,
                icon: icon ? Array.from(icon.classList).filter((name) => !name.startsWith('mm-')).join(' ') : 'ti ti-link',
                section: toggle && toggle !== link ? (toggle.textContent || '').replace(/\s+/g, ' ').trim() : '',
                target: link.target || '',
            });
        });
        return entries;
    }

    /**
     * The sub-pages of the entries of the menu (buttons GLPI shows on their pages, e.g. "Setup" of a
     * plugin; meta "menumanager-palette", see MenuHook::paletteSubPages()): found with the name of
     * their entry as section, only for entries in the menu of the page (each address once).
     */
    function subPageEntries(config, entries) {
        const byPage = new Map();
        for (const [page, pages] of Object.entries(config.subpages || {})) {
            byPage.set(new URL(page, document.baseURI).href, pages);
        }
        const seen = new Set(entries.map((entry) => entry.url));
        const found = [];
        entries.forEach((entry) => {
            (byPage.get(entry.url) || []).forEach((page) => {
                const url = new URL(page.url, document.baseURI).href;
                if (!seen.has(url)) {
                    seen.add(url);
                    found.push({name: page.name, url: url, icon: page.icon || 'ti ti-file', section: entry.name, target: ''});
                }
            });
        });
        return found;
    }

    /**
     * How well a text matches the search: 3 = starts with it, 2 = a word starts with it, 1 = contains
     * it, 0 = all its letters in that order (e.g. "tkt" for "Tickets"), -1 = not at all.
     */
    function score(text, term) {
        const lower = text.toLowerCase();
        if (lower.startsWith(term)) {
            return 3;
        }
        // \s|[-–>/(] = a space or a sign between words, e.g. "Setup > Plugins", "Self-Service"
        if (new RegExp('(^|[\\s\\-–>/(])' + term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).test(lower)) {
            return 2;
        }
        if (lower.includes(term)) {
            return 1;
        }
        let position = 0;
        for (const letter of term) {
            position = lower.indexOf(letter, position);
            if (position < 0) {
                return -1;
            }
            position++;
        }
        return 0;
    }

    /** Results for a search: a ticket by its number, the actions and the entries of the menu. */
    function results(term, config) {
        const found = [];
        const text = term.trim();
        // "#1234" or "1234": that ticket (only with the right to see tickets)
        const number = /^#?(\d{1,10})$/.exec(text);
        if (number && config.ticket_url) {
            found.push({name: config.texts.ticket.replace('%d', number[1]), url: config.ticket_url + number[1], icon: 'ti ti-ticket', section: ''});
        }
        const lower = text.toLowerCase();
        const scored = [];
        const menu = menuEntries();
        (config.actions || []).concat(menu, subPageEntries(config, menu)).forEach((entry, index) => {
            const value = lower === '' ? 0 : Math.max(score(entry.name, lower), entry.section ? score(entry.section + ' ' + entry.name, lower) - 1 : -1);
            if (value >= 0) {
                scored.push({entry: entry, value: value, index: index});
            }
        });
        // Best match first; the same match in the order of the menu (actions first)
        scored.sort((a, b) => b.value - a.value || a.index - b.index);
        return found.concat(scored.map((item) => item.entry)).slice(0, MAX_RESULTS);
    }

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    let palette = null;

    /** The dialog (made once): field, list of results, hint. */
    function build(config) {
        const modal = element('div', 'modal fade mm-palette');
        modal.tabIndex = -1;
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-label', config.texts.title);
        const dialog = element('div', 'modal-dialog modal-dialog-scrollable');
        const content = element('div', 'modal-content');
        const body = element('div', 'modal-body p-2');
        const input = element('input', 'form-control form-control-lg');
        input.type = 'search';
        input.placeholder = config.texts.placeholder;
        input.setAttribute('aria-label', config.texts.title);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-expanded', 'true');
        input.setAttribute('aria-controls', 'mm-palette-list');
        input.autocomplete = 'off';
        const list = element('ul', 'list-unstyled mb-0 mt-2 mm-palette-list');
        list.id = 'mm-palette-list';
        list.setAttribute('role', 'listbox');
        const hint = element('div', 'form-hint mt-2', config.texts.hint);
        body.append(input, list, hint);
        content.append(body);
        dialog.append(content);
        modal.append(dialog);
        document.body.append(modal);

        let shown = [];
        let active = 0;
        const render = () => {
            shown = results(input.value, config);
            active = Math.min(active, Math.max(0, shown.length - 1));
            list.replaceChildren(...shown.map((entry, index) => {
                const item = element('li', 'mm-palette-item' + (index === active ? ' active' : ''));
                item.id = 'mm-palette-' + index;
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', index === active ? 'true' : 'false');
                const icon = element('i', entry.icon || 'ti ti-link');
                icon.setAttribute('aria-hidden', 'true');
                item.append(icon, element('span', 'mm-palette-name', entry.name));
                if (entry.section) {
                    item.append(element('span', 'mm-palette-section', entry.section));
                }
                item.addEventListener('mousedown', (event) => event.preventDefault());
                item.addEventListener('click', () => open(entry));
                return item;
            }));
            if (shown.length === 0) {
                list.append(element('li', 'text-muted p-2', config.texts.none));
            }
            input.setAttribute('aria-activedescendant', shown.length > 0 ? 'mm-palette-' + active : '');
        };
        const open = (entry) => {
            // An own link with a text: its dialog (menumanager.js) instead of its page
            if (window.MenuManagerTexts && entry.target !== '_blank' && /\/plugins\/menumanager\/text\/c[a-z0-9]{4,20}$/.test(new URL(entry.url, document.baseURI).pathname)) {
                window.bootstrap.Modal.getOrCreateInstance(modal).hide();
                window.MenuManagerTexts.open(entry.url, entry.name);
                return;
            }
            // Links with "Show QR code" open directly here, without the QR code dialog of the menus:
            // the quick search is made to go somewhere fast
            if (entry.target === '_blank') {
                window.open(entry.url, '_blank', 'noopener');
            } else {
                window.location.href = entry.url;
            }
            window.bootstrap.Modal.getOrCreateInstance(modal).hide();
        };
        input.addEventListener('input', () => {
            active = 0;
            render();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                active = (active + (event.key === 'ArrowDown' ? 1 : -1) + shown.length) % Math.max(1, shown.length);
                render();
                const current = list.children[active];
                if (current) {
                    current.scrollIntoView({block: 'nearest'});
                }
            } else if (event.key === 'Enter' && shown[active]) {
                event.preventDefault();
                open(shown[active]);
            }
        });
        modal.addEventListener('shown.bs.modal', () => input.focus());
        modal.addEventListener('show.bs.modal', () => {
            input.value = '';
            active = 0;
            render();
        });
        return modal;
    }

    function show() {
        const config = settings();
        if (!config || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }
        palette = palette || build(config);
        window.bootstrap.Modal.getOrCreateInstance(palette).show();
    }

    // Ctrl+K / Cmd+K: also in text fields (as in other web applications); not while a dialog is open
    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'k') {
            if (document.querySelector('.modal.show') && !(palette && palette.classList.contains('show'))) {
                return;
            }
            event.preventDefault();
            show();
        }
    });

    /**
     * Button "Create" in the header (standard interface, with at least one action the user may do):
     * a menu with "Create ticket", "Create computer", …; placed before the user menu, which is
     * right of the search in GLPI's top bar – so right of the search if that is in the header.
     */
    function addCreateButton() {
        const config = settings();
        // GLPI's user menu in its top bar, or moved into the header of the Menu Manager (menumanager.js)
        const container = document.querySelector('header .header-container > .ms-md-4, .mm-header-usermenu > .ms-md-4');
        const headerSearch = document.querySelector('.mm-header-search');
        if (!config || !(config.actions || []).length || (!container && !headerSearch) || document.getElementById('mm-create')) {
            return;
        }
        const group = element('div', 'dropdown mm-create');
        group.id = 'mm-create';
        const toggle = element('button', 'btn btn-sm btn-ghost-secondary');
        toggle.type = 'button';
        toggle.title = config.texts.create;
        toggle.setAttribute('aria-label', config.texts.create);
        toggle.dataset.bsToggle = 'dropdown';
        toggle.setAttribute('aria-expanded', 'false');
        const plus = element('i', 'ti ti-plus');
        plus.setAttribute('aria-hidden', 'true');
        toggle.append(plus);
        const menu = element('ul', 'dropdown-menu dropdown-menu-end');
        config.actions.forEach((action) => {
            const item = element('li');
            const link = element('a', 'dropdown-item');
            link.href = action.url;
            const icon = element('i', action.icon + ' me-2');
            icon.setAttribute('aria-hidden', 'true');
            link.append(icon, document.createTextNode(action.name));
            item.append(link);
            menu.append(item);
        });
        group.append(toggle, menu);
        if (headerSearch) {
            headerSearch.append(group);
        } else {
            container.before(group);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', addCreateButton);
    } else {
        addCreateButton();
    }

    window.MenuManagerPalette = {show: show, results: (term) => results(term, settings() || {texts: {}, actions: []})};
})();
