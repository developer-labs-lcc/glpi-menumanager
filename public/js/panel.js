/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Extra menu (internally "side panel"): the sections of the layout marked "Show in the extra menu" (their icon has the class
 * "mm-panel", see MenuRenderer::PANEL_CLASS) are shown in an own panel on the other side of GLPI's
 * menu. Only loaded for users who switched the panel on (setup.php, setting "panel").
 *
 * The sections stay in GLPI's menu (breadcrumbs, buttons and the menu search keep working); the
 * panel shows copies of them. Which one is visible is decided by panel.css alone, by the width of
 * the window:
 * - wide (from 1400 px): the panel as a column, the sections hidden in GLPI's menu,
 * - medium (992–1399 px): no panel, the sections in GLPI's menu as usual,
 * - narrow (below 992 px, GLPI's menu behind its "hamburger" button): an own button next to the
 *   user menu opens the panel from the bottom.
 * The copies have none of GLPI's event handlers (they belong to its menu): a section opens and
 * closes with a click here, which closes the other sections of the panel.
 *
 * Runs before menumanager.js (setup.php), so the copies get the numbers of results, the separators
 * and the "new tab" links like the menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-25
 */
(function () {
    'use strict';

    /** Texts of the panel (translated), from <meta name="menumanager-panel"> (setup.php). */
    function texts() {
        const meta = document.querySelector('meta[name="menumanager-panel"]');
        try {
            return Object.assign({label: 'Extra menu', open: 'Open the extra menu', home: 'Home', fold: 'Collapse menu', unfold: 'Expand menu', url: '', sync: false}, JSON.parse(meta ? meta.content : '{}'));
        } catch (error) {
            return {label: 'Extra menu', open: 'Open the extra menu', home: 'Home', fold: 'Collapse menu', unfold: 'Expand menu', url: '', sync: false};
        }
    }

    /**
     * A section of GLPI's menu prepared for the panel: ids made unique, no access keys (the
     * original keeps them), the sections open and close with a click of their own (not with
     * Bootstrap's dropdown, whose handlers GLPI adapted for its menu). The current section is open.
     */
    function prepare(copy, index) {
        copy.querySelectorAll('[id]').forEach((element) => {
            const id = element.id;
            element.id = 'mm-side-panel-' + index + '-' + id;
            copy.querySelectorAll('[aria-labelledby="' + id + '"]').forEach((labelled) => labelled.setAttribute('aria-labelledby', element.id));
        });
        copy.querySelectorAll('[accesskey]').forEach((element) => element.removeAttribute('accesskey'));
        // The section may also be in the footer, the header or the user menu: without their classes
        // on the icon, or the stylesheet would hide the copy too and menumanager.js would take the
        // copy for the section (mm-fs-… = its mark for the footer and the header, see Footer::sectionClass())
        const icon = copy.querySelector(':scope > .nav-link > i');
        if (icon) {
            Array.from(icon.classList).filter((name) => ['mm-footer-only', 'mm-header-only', 'mm-usermenu-only'].includes(name) || name.startsWith('mm-fs-'))
                .forEach((name) => icon.classList.remove(name));
        }
        const toggle = copy.querySelector(':scope > .nav-link.dropdown-toggle');
        if (!toggle) {
            return;
        }
        toggle.removeAttribute('data-bs-toggle');
        const menu = toggle.nextElementSibling;
        const open = copy.classList.contains('active');
        toggle.classList.toggle('show', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (menu) {
            menu.classList.toggle('show', open);
            // No animation when the page is loaded (the section of the current page is open); it
            // is added again when a section is opened (see toggleSection())
            menu.classList.remove('animate__animated');
        }
    }

    // The section of the panel the user opened last (by its name), opened again when a page is
    // loaded – in the browser; '' = the user closed it (all stay closed), none stored = as GLPI
    const openKey = 'menumanager.panelOpen';

    function sectionName(item) {
        const link = item.querySelector(':scope > .nav-link');
        const label = link ? link.querySelector('.menu-label') || link : null;
        return label ? label.textContent.trim() : '';
    }

    /** Name of the section opened last, '' = closed by the user, null = nothing remembered. */
    function readOpen() {
        try {
            return window.localStorage.getItem(openKey);
        } catch (error) {
            return null;
        }
    }

    function writeOpen(name) {
        try {
            window.localStorage.setItem(openKey, name);
        } catch (error) {
            // Not remembered: after loading a page, the section of the current page is open
        }
    }

    /**
     * Opens or closes a section of the panel; opening one closes the others (as GLPI's menu does).
     * The entries of an opened section slide in from the left, like in GLPI's menu (animate.css
     * classes of GLPI; the animation runs when the list is shown).
     */
    function toggleSection(list, toggle) {
        const open = !toggle.classList.contains('show');
        list.querySelectorAll(':scope > li > .nav-link.dropdown-toggle').forEach((other) => {
            const show = other === toggle && open;
            other.classList.toggle('show', show);
            other.setAttribute('aria-expanded', show ? 'true' : 'false');
            if (other.nextElementSibling) {
                if (show) {
                    other.nextElementSibling.classList.add('animate__animated', 'animate__fadeInLeft');
                }
                other.nextElementSibling.classList.toggle('show', show);
            }
        });
        writeOpen(open ? sectionName(toggle.parentElement) : '');
    }

    function init() {
        // Only with GLPI's vertical menu (users with the menu at the top keep everything there)
        if (!document.body.classList.contains('vertical-layout')) {
            return;
        }
        const menu = document.querySelector('aside.sidebar ul.navbar-nav[id^="menu_"]');
        const sections = menu ? Array.from(menu.children).filter((item) => item.matches('li.nav-item') && item.querySelector(':scope > .nav-link > i.mm-panel')) : [];
        if (sections.length === 0) {
            return;
        }
        const text = texts();

        const panel = document.createElement('aside');
        panel.id = 'mm-side-panel';
        panel.className = 'mm-side-panel';
        panel.setAttribute('aria-label', text.label);
        const list = document.createElement('ul');
        list.className = 'navbar-nav mm-side-panel-menu';
        sections.forEach((section, index) => {
            const copy = section.cloneNode(true);
            prepare(copy, index);
            list.append(copy);
        });
        // As the user left it: closed by the user – all closed, also the section of the current
        // page (prepare() opened it); otherwise the section of the current page, on other pages
        // the one the user opened last
        const remembered = readOpen();
        const openItem = (item, open) => {
            const toggle = item ? item.querySelector(':scope > .nav-link.dropdown-toggle') : null;
            if (toggle) {
                toggle.classList.toggle('show', open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (toggle.nextElementSibling) {
                    toggle.nextElementSibling.classList.toggle('show', open);
                }
            }
        };
        if (remembered === '') {
            Array.from(list.children).forEach((child) => openItem(child, false));
        } else if (remembered !== null && !list.querySelector(':scope > li.active')) {
            openItem(Array.from(list.children).find((child) => sectionName(child) === remembered), true);
        }
        list.addEventListener('click', (event) => {
            const toggle = event.target instanceof Element ? event.target.closest('.mm-side-panel-menu > li > .nav-link.dropdown-toggle') : null;
            if (toggle) {
                event.preventDefault();
                toggleSection(list, toggle);
            }
        });
        // Logo at the top (a link to the home page like GLPI's logo); shown only if chosen in the
        // appearance of the extra menu (panel.css / stylesheet of the appearance)
        const brand = document.createElement('a');
        brand.className = 'mm-side-panel-brand';
        brand.href = ((window.CFG_GLPI && window.CFG_GLPI.root_doc) || '') + '/';
        brand.setAttribute('aria-label', text.home);
        // "glpi-logo": GLPI shows its logo of the palette in it (inside ".page"); an own image comes
        // from the stylesheet of the appearance
        const logo = document.createElement('span');
        logo.className = 'glpi-logo mm-side-panel-logo';
        brand.append(logo);
        // Folded: GLPI's reduced logo ("G") of the palette. GLPI's variable holds an address relative
        // to GLPI's stylesheet, which would point elsewhere from panel.css: its file name with
        // GLPI's path, as variable of the panel (panel.css)
        const reduced = window.getComputedStyle(document.documentElement).getPropertyValue('--glpi-logo-reduced');
        // The file name inside url("…/logo-G-100-white.png"): letters, digits, "-", "_" and ".png"
        const file = /([\w-]+\.png)/.exec(reduced);
        if (file) {
            panel.style.setProperty('--mm-logo-reduced', 'url("' + ((window.CFG_GLPI && window.CFG_GLPI.root_doc) || '') + '/pics/logos/' + file[1] + '")');
        }
        // Button "Collapse menu" at the bottom (wide windows), as in GLPI's menu: folded, only the
        // icons are shown and the entries of a section open next to the column. Saved for the user
        // (setting "panel_fold"); the state when the page is loaded comes from the class
        // "mm-panel-folded" on the icons (MenuRenderer::PANEL_FOLDED_CLASS).
        const fold = document.createElement('button');
        fold.type = 'button';
        fold.className = 'btn btn-sm btn-ghost-secondary mm-side-panel-fold';
        // The double arrow is drawn by panel.css exactly like GLPI's (Font Awesome, same size)
        const foldIcon = document.createElement('i');
        foldIcon.className = 'mm-side-panel-fold-icon';
        foldIcon.setAttribute('aria-hidden', 'true');
        const foldLabel = document.createElement('span');
        foldLabel.className = 'menu-label';
        fold.append(foldIcon, foldLabel);
        // Sections open when the column was folded, opened again when it is unfolded
        let openBeforeFolding = [];
        const setFolded = (folded) => {
            const wasFolded = panel.classList.contains('mm-folded');
            panel.classList.toggle('mm-folded', folded);
            // Folded: the open sections are remembered and closed (as GLPI does for its menu), else
            // their entries would stay next to the column. Unfolded: exactly those open again – none
            // if all were closed. In the list, not the panel: when the page is loaded, the list is
            // not in the panel yet.
            const sections = Array.from(list.querySelectorAll(':scope > .nav-item'));
            const setOpen = (item, open) => {
                const link = item.querySelector(':scope > .nav-link');
                const entries = item.querySelector(':scope > .dropdown-menu');
                if (link && entries) {
                    link.classList.toggle('show', open);
                    link.setAttribute('aria-expanded', open ? 'true' : 'false');
                    entries.classList.toggle('show', open);
                }
            };
            if (folded) {
                // Only when it is folded now (not when it already was)
                if (!wasFolded) {
                    openBeforeFolding = sections.filter((item) => item.querySelector(':scope > .dropdown-menu.show'));
                }
                sections.forEach((item) => setOpen(item, false));
            } else if (wasFolded) {
                sections.forEach((item) => setOpen(item, openBeforeFolding.includes(item)));
            }
            // The class on the sections of GLPI's menu: panel.css keeps the room of the column
            menu.querySelectorAll('i.mm-panel').forEach((icon) => icon.classList.toggle('mm-panel-folded', folded));
            foldLabel.textContent = folded ? text.unfold : text.fold;
            fold.title = folded ? text.unfold : text.fold;
            fold.setAttribute('aria-expanded', folded ? 'false' : 'true');
        };
        setFolded(!!menu.querySelector('i.mm-panel.mm-panel-folded'));
        // Saves the folded state of the extra menu for the user (also with "fold_sync", so it is
        // right when the setting is switched off again)
        const saveFolded = (folded) => {
            if (text.url && window.fetch) {
                const headers = {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'};
                const token = document.querySelector('meta[property="glpi:csrf_token"]');
                if (token && token.content) {
                    headers['X-Glpi-Csrf-Token'] = token.content;
                }
                window.fetch(text.url, {method: 'POST', credentials: 'same-origin', headers: headers, body: new URLSearchParams({panel_fold: folded ? 'yes' : 'no'})})
                    .catch(() => {
                        // Not saved (e.g. offline): folded for this page only
                    });
            }
        };
        const glpiFolded = () => document.body.classList.contains('navbar-collapsed');
        fold.addEventListener('click', () => {
            const folded = !panel.classList.contains('mm-folded');
            // Setting "fold_sync": only GLPI's menu is switched here, with GLPI's own function (it
            // saves the state for the user and animates its menu); the extra menu follows when GLPI
            // has changed the class of the page (observer below), so both move at the same moment.
            // GLPI's function toggles, so it is only called when GLPI's menu is in the other state.
            if (text.sync && typeof window.switchFoldMenu === 'function') {
                if (glpiFolded() !== folded) {
                    window.switchFoldMenu();
                    return;
                }
            }
            setFolded(folded);
            saveFolded(folded);
        });
        // Setting "fold_sync": the extra menu follows GLPI's menu – whichever button was used. GLPI
        // marks its folded menu with the class "navbar-collapsed" on <body> (at once since
        // menumanager.js instantFold(), GLPI itself only after its request to save the state was
        // answered); reacting to that class (not to the click) keeps both menus in step.
        if (text.sync && window.MutationObserver) {
            new MutationObserver(() => {
                const folded = glpiFolded();
                if (panel.classList.contains('mm-folded') !== folded) {
                    setFolded(folded);
                    saveFolded(folded);
                }
            }).observe(document.body, {attributes: true, attributeFilter: ['class']});
        }
        // GLPI's button "Find menu" (Ctrl+Alt+G), copied: GLPI handles its clicks on the whole page
        // (class "trigger-fuzzy"), so the copy opens the same menu search
        const findMenu = document.querySelector('aside.sidebar .trigger-fuzzy');
        const find = findMenu ? findMenu.cloneNode(true) : null;
        if (find) {
            find.removeAttribute('data-bs-toggle');
            find.classList.remove('mb-md-2');
            find.classList.add('mm-side-panel-find');
        }
        // Row of "Collapse menu" with the symbol of the editor before it (mirror image of GLPI's
        // menu, see menumanager.js), so the editor stays reachable when its entry is hidden
        const foot = document.createElement('div');
        foot.className = 'mm-side-panel-foot';
        foot.append(fold);
        // From menumanager.js, which may be loaded after this script: added when it is there
        const addEditorLink = () => {
            const link = typeof window.MenuManagerEditorLink === 'function' && !foot.querySelector('.mm-editor-link') ? window.MenuManagerEditorLink() : null;
            if (link) {
                foot.prepend(link);
            }
        };
        addEditorLink();
        // (the panel is built before menumanager.js has run, see the end of this file: added once
        // the page is parsed, with "load" as a last chance)
        document.addEventListener('DOMContentLoaded', addEditorLink);
        window.addEventListener('load', addEditorLink);
        panel.append(...[brand, find, list, foot].filter(Boolean));

        // Narrow windows: button next to the user menu, the panel opens from the bottom
        // In the style of GLPI's own menu button ("hamburger"): same class and icon
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'navbar-toggler mm-side-panel-toggle';
        button.title = text.open;
        button.setAttribute('aria-label', text.open);
        button.setAttribute('aria-controls', panel.id);
        button.setAttribute('aria-expanded', 'false');
        const icon = document.createElement('span');
        icon.className = 'navbar-toggler-icon';
        icon.setAttribute('aria-hidden', 'true');
        button.append(icon);
        // The open panel lies above the page (GLPI's top bar scrolls with the page), with a dimmed
        // backdrop behind it that closes it when clicked
        const backdrop = document.createElement('div');
        backdrop.className = 'mm-side-panel-backdrop';
        const setOpen = (open) => {
            const wasOpen = panel.classList.contains('mm-open');
            panel.classList.toggle('mm-open', open);
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            // Keyboard: opened, the focus goes to its first link that can be seen (in narrow windows
            // the logo at its top is hidden: no box, getClientRects() empty) and is not left out of
            // the Tab order; closed while the focus was in it, back to the button that opens it
            if (open && !wasOpen) {
                const first = Array.from(panel.querySelectorAll('a[href], button'))
                    .find((element) => element.getClientRects().length > 0 && element.tabIndex >= 0 && !element.disabled
                        && window.getComputedStyle(element).visibility !== 'hidden');
                if (first) {
                    first.focus({preventScroll: true});
                }
            } else if (!open && wasOpen && panel.contains(document.activeElement)) {
                button.focus({preventScroll: true});
            }
            backdrop.classList.toggle('mm-open', open);
        };
        // Narrow windows: GLPI's menu (opened with its own button, "#navbar-menu") and the panel
        // are never open together – with the fixed top bar the open GLPI menu would fill it and
        // hide the panel. Opening one closes the other.
        const glpiMenu = document.getElementById('navbar-menu');
        const closeGlpiMenu = () => {
            if (glpiMenu && glpiMenu.classList.contains('show') && window.bootstrap && window.bootstrap.Collapse) {
                window.bootstrap.Collapse.getOrCreateInstance(glpiMenu, {toggle: false}).hide();
            }
        };
        if (glpiMenu) {
            glpiMenu.addEventListener('show.bs.collapse', (event) => {
                // (only GLPI's menu itself, not a collapsible part inside it)
                if (event.target === glpiMenu && panel.classList.contains('mm-open')) {
                    setOpen(false);
                }
            });
        }
        button.addEventListener('click', () => {
            const open = !panel.classList.contains('mm-open');
            if (open) {
                closeGlpiMenu();
            }
            setOpen(open);
        });
        backdrop.addEventListener('click', () => setOpen(false));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && panel.classList.contains('mm-open')) {
                setOpen(false);
            }
        });
        // A link of the panel opens its page: the panel closes (also when it opens in a new tab)
        list.addEventListener('click', (event) => {
            if (event.target instanceof Element && event.target.closest('a[href]')) {
                setOpen(false);
            }
        });

        // The button goes into the group of the user menu of the narrow header, left of the user menu
        // (right of it with GLPI's menu on the right, see the stylesheet of the appearance);
        // panel.css keeps its room free before this script runs, so nothing moves when it appears
        const header = document.querySelector('aside.sidebar > .container-fluid');
        const user = header ? header.querySelector(':scope > .d-lg-none') : null;
        if (user) {
            user.prepend(button);
        } else if (header) {
            header.append(button);
        }
        // Inside GLPI's ".page" (GLPI styles its logo class only there); fixed in place by panel.css
        (document.querySelector('body > .page') || document.body).append(panel, backdrop);
        document.body.classList.add('mm-has-side-panel');
        restoreScroll(panel);
    }

    // Where the user had scrolled the panel to (long sections), kept in the browser tab for the next
    // page, so the panel does not jump back to its top on every page
    const scrollKey = 'menumanager.panelScroll';

    function restoreScroll(panel) {
        try {
            const top = Number(window.sessionStorage.getItem(scrollKey));
            // Set before the first paint (see the end of this file); the browser limits it to what
            // can be scrolled
            if (top > 0) {
                panel.scrollTop = top;
            }
        } catch (error) {
            // No storage (e.g. blocked): the panel starts at its top
        }
        // Saved when the page is left ("pagehide" also fires when the page goes into the browser's
        // back/forward cache)
        window.addEventListener('pagehide', () => {
            try {
                window.sessionStorage.setItem(scrollKey, String(Math.round(panel.scrollTop)));
            } catch (error) {
                // Not saved: the next page starts at the top of the panel
            }
        });
    }

    // Built at once when GLPI's menu is already there: GLPI loads the scripts of plugins at the end
    // of <body> (after the whole page), so the menu and ".page" exist now. Waiting for
    // DOMContentLoaded also waited for the scripts after this one, and the browser may paint in
    // between. Until now panel.css shows a stand-in of the column (its colour and width), so only
    // the entries appear when it is built – nothing moves. Elsewhere (e.g. the script in the
    // <head> of a test page): once the page is parsed.
    if (document.readyState === 'loading' && !document.querySelector('aside.sidebar ul.navbar-nav[id^="menu_"]')) {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
