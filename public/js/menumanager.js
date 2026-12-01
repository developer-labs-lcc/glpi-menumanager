/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Loaded on every page: menu links marked "Open in a new tab" carry the class "mm-newtab"
 * on their icon (GLPI's menu has no option for the link target), so the target is set here;
 * separators ("mm-separator") lose their link; entries showing the number of results of their saved
 * search ("mm-count mm-count-<id>") get it after the page has loaded; a click on an entry marked
 * for the usage statistics ("mm-k-<key>") is reported to the server; next to GLPI's button
 * "Collapse menu" a symbol opens the editor; the footer (meta "menumanager-footer") is built at the
 * end of the page; links with "Show QR code" get a small QR code button next to them (see
 * addQrButtons()).
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */
(function () {
    'use strict';

    function openInNewTab() {
        document.querySelectorAll('.navbar-nav i.mm-newtab').forEach((icon) => {
            const link = icon.closest('a');
            if (link) {
                link.target = '_blank';
                // The other website gets no access to this window.
                link.rel = 'noopener noreferrer';
            }
        });
    }

    /**
     * Separators of the layout are menu links of GLPI with the class "mm-separator" on their icon
     * (drawn by menumanager.css): they get no link and are skipped by the keyboard; a line is
     * hidden from screen readers, a heading stays readable.
     */
    function disableSeparators() {
        document.querySelectorAll('.navbar-nav i.mm-separator').forEach((icon) => {
            const link = icon.closest('a');
            if (!link) {
                return;
            }
            link.removeAttribute('href');
            link.removeAttribute('accesskey');
            link.tabIndex = -1;
            if (icon.classList.contains('mm-separator-heading')) {
                link.setAttribute('role', 'heading');
                link.setAttribute('aria-level', '3');
            } else {
                link.setAttribute('role', 'separator');
                link.setAttribute('aria-hidden', 'true');
            }
        });
    }

    /** Path of this GLPI (e.g. "/glpi"), from GLPI's configuration for scripts. */
    function rootDoc() {
        return (window.CFG_GLPI && window.CFG_GLPI.root_doc) || '';
    }

    /**
     * Numbers of results of saved searches: one request for all entries of the menu that show one
     * (Controller\CountController); each number is added as a small badge after the name.
     */
    function loadCounts() {
        const icons = Array.from(document.querySelectorAll('.navbar-nav i.mm-count'));
        if (icons.length === 0 || !window.fetch) {
            return;
        }
        window.fetch(rootDoc() + '/plugins/menumanager/counts', {
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'},
        }).then((response) => (response.ok ? response.json() : {})).then((counts) => {
            icons.forEach((icon) => {
                // Class "mm-count-<id>": id of the saved search
                const match = Array.from(icon.classList).map((name) => /^mm-count-(\d+)$/.exec(name)).find(Boolean);
                const link = icon.closest('a');
                if (!match || !link || !(match[1] in counts) || link.querySelector('.mm-count-badge')) {
                    return;
                }
                const badge = document.createElement('span');
                badge.className = 'badge mm-count-badge';
                badge.textContent = String(counts[match[1]]);
                link.append(badge);
            });
        }).catch(() => {
            // No numbers (e.g. offline): the menu works as before
        });
    }

    /**
     * Usage statistics: a click on a menu entry marked "mm-k-<key>" (8 hexadecimal digits, see
     * MenuRenderer::clickKey()) – in GLPI's menu or in the extra menu – is reported to
     * Controller\StatsController. "keepalive" lets the request finish while the clicked page loads.
     * Caught on the way down (capture), before GLPI or Bootstrap handle the click. GLPI's breadcrumbs
     * show the icon of the entry with all its classes, so links in them are not counted. The same
     * click also counts for the user's own "Frequently visited" (see Frequent); a click on a page of
     * that group itself ("mm-frequent", a copy below the favorites, also in the favorites bar) is sent
     * with "p=1": counted for the user only, not in the usage statistics.
     * Own links of the header, the footer and the user menu and GLPI's entries of the user menu carry
     * their key as attribute "data-mm-k" instead (they may have no icon; "About" of GLPI 12 is a
     * button): counted in the usage statistics only (the server leaves them out of "Frequently
     * visited", which shows pages of the menu).
     */
    function reportClicks() {
        const report = (event) => {
            const found = event.target instanceof Element ? event.target.closest('a[href], [data-mm-k]') : null;
            const link = found && !found.closest('.breadcrumb') ? found : null;
            const icon = link ? link.querySelector('i[class*="mm-k-"]') : null;
            // The class "mm-k-" followed by the 8 hexadecimal digits of the key, or the attribute
            // "data-mm-k" holding exactly these 8 hexadecimal digits
            const match = icon ? /(?:^|\s)mm-k-([0-9a-f]{8})(?:\s|$)/.exec(icon.className)
                : (link ? /^([0-9a-f]{8})$/.exec(link.dataset.mmK || '') : null);
            if (!match || !window.fetch) {
                return;
            }
            const headers = {'X-Requested-With': 'XMLHttpRequest'};
            const token = document.querySelector('meta[property="glpi:csrf_token"]');
            if (token && token.content) {
                headers['X-Glpi-Csrf-Token'] = token.content;
            }
            window.fetch(rootDoc() + '/plugins/menumanager/click', {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: headers,
                body: new URLSearchParams(icon && icon.classList.contains('mm-frequent') ? {k: match[1], p: '1'} : {k: match[1]}),
            }).catch(() => {
                // Not counted (e.g. offline): nothing else depends on it
            });
        };
        // Also the middle button (link opened in a new tab)
        document.addEventListener('click', report, true);
        document.addEventListener('auxclick', report, true);
    }

    /**
     * The editor (address, name, icon) for the symbol next to "Collapse menu", or null if the user
     * may not open it (meta "menumanager-editor", set by setup.php).
     */
    function editorLink() {
        const meta = document.querySelector('meta[name="menumanager-editor"]');
        let editor = null;
        try {
            editor = meta ? JSON.parse(meta.content) : null;
        } catch (error) {
            return null;
        }
        if (!editor || !editor.url) {
            return null;
        }
        const link = document.createElement('a');
        link.className = 'btn btn-sm btn-ghost-secondary mm-editor-link';
        link.href = editor.url;
        link.title = editor.title;
        link.setAttribute('aria-label', editor.title);
        const icon = document.createElement('i');
        icon.className = editor.icon;
        icon.setAttribute('aria-hidden', 'true');
        link.append(icon);
        return link;
    }

    /**
     * The symbol of the editor in the row of GLPI's button "Collapse menu" (after it; mirrored with
     * the menu on the right), so the editor stays reachable when its menu entry is hidden. The row
     * stays when the button is hidden in the appearance (see Appearance::css()).
     */
    function addEditorLink() {
        const collapse = document.querySelector('aside.sidebar .reduce-menu');
        const link = collapse ? editorLink() : null;
        if (!link || !collapse.parentElement || collapse.parentElement.querySelector('.mm-editor-link')) {
            return;
        }
        collapse.parentElement.classList.add('mm-collapse-row');
        collapse.after(link);
    }

    // Also for panel.js (the same symbol in the row of "Collapse menu" of the extra menu)
    window.MenuManagerEditorLink = editorLink;

    /**
     * Hint at the top of the page while the menu shows a layout opened in the editor instead of the
     * user's (meta "menumanager-view", see MenuHook::viewHint()): "Back to my menu" ends it (the page
     * is loaded again), the link "Menu Manager" in the text opens that layout in the editor. Not on
     * the editor page
     * (#mm-editor): it shows its own hint (#mm-shadow) when needed – the meta is made before the
     * editor ends or starts the view, so it may be outdated there (e.g. after choosing the own menu
     * in the select).
     */
    function showViewHint() {
        const meta = document.querySelector('meta[name="menumanager-view"]');
        const body = document.querySelector('.page-body');
        if (!meta || !body || document.getElementById('mm-editor') || document.getElementById('mm-view-hint')) {
            return;
        }
        let hint = null;
        try {
            hint = JSON.parse(meta.content);
        } catch (error) {
            return;
        }
        const box = document.createElement('div');
        box.className = 'alert alert-info mb-3 mm-view-hint';
        box.id = 'mm-view-hint';
        box.setAttribute('role', 'status');
        const icon = document.createElement('i');
        icon.className = 'ti ti-info-circle me-1';
        icon.setAttribute('aria-hidden', 'true');
        const text = document.createElement('span');
        // "Menu Manager" between the marks \u0001 and \u0002: a link to the layout in the editor
        const parts = String(hint.text).split(/[\u0001\u0002]/);
        if (parts.length === 3) {
            const editorLink = document.createElement('a');
            editorLink.href = hint.edit_url;
            editorLink.textContent = parts[1];
            text.append(parts[0], editorLink, parts[2]);
        } else {
            text.textContent = parts.join('');
        }
        const back = document.createElement('button');
        back.type = 'button';
        back.className = 'btn btn-sm btn-blue ms-auto';
        back.textContent = hint.back;
        back.addEventListener('click', () => {
            const headers = {'X-Requested-With': 'XMLHttpRequest'};
            const token = document.querySelector('meta[property="glpi:csrf_token"]');
            if (token && token.content) {
                headers['X-Glpi-Csrf-Token'] = token.content;
            }
            back.disabled = true;
            window.fetch(hint.end_url, {method: 'POST', credentials: 'same-origin', headers: headers})
                .then(() => window.location.reload())
                .catch(() => {
                    back.disabled = false;
                });
        });
        box.append(icon, text, back);
        body.prepend(box);
    }

    /**
     * The user menu (top right) as arranged in the layout (meta "menumanager-usermenu", see
     * UserMenu::render()): GLPI's elements in the order of the layout, renamed, with other icons
     * or hidden, own links and separators added. GLPI's separators are replaced by those of the
     * layout; the name of the user stays at the top; entries of GLPI the layout does not know (a
     * newer GLPI) stay at the end.
     * GLPI puts the user menu into the page more than once (in the sidebar for narrow screens, in
     * the header for wide ones, only one of them visible), so every copy is arranged.
     */
    function applyUserMenu() {
        const meta = document.querySelector('meta[name="menumanager-usermenu"]');
        if (!meta) {
            return;
        }
        let items = null;
        try {
            items = JSON.parse(meta.content);
        } catch (error) {
            return;
        }
        if (!Array.isArray(items)) {
            return;
        }
        document.querySelectorAll('.user-menu .dropdown-menu-end').forEach((menu) => arrangeUserMenu(menu, items));
    }

    /** One copy of GLPI's user menu arranged as in applyUserMenu(). */
    function arrangeUserMenu(menu, items) {
        if (menu.dataset.mmArranged) {
            return;
        }
        menu.dataset.mmArranged = '1';
        const children = Array.from(menu.children);
        const header = children.find((child) => child.classList.contains('dropdown-header'));
        const byChild = (test) => children.find((child) => !child.classList.contains('dropdown-divider') && test(child));
        // GLPI's entries by key: the profile and entity choices (between the name and the first
        // separator), then the links and buttons by their address, id or icon
        const firstDivider = children.findIndex((child) => child.classList.contains('dropdown-divider'));
        const glpi = {
            profile: children.slice(children.indexOf(header) + 1, firstDivider < 0 ? 0 : firstDivider),
            debug: byChild((child) => child.matches('a[href*="switchdebug.php"]')),
            language: byChild((child) => !!child.querySelector(':scope > i.ti-language')),
            help: byChild((child) => child.matches('a.dropdown-item') && !!child.querySelector(':scope > i.ti-help')),
            // GLPI 12: <button>, GLPI 11: <a href="#">
            about: byChild((child) => child.matches('[id^="show_about_modal_"]')),
            preferences: byChild((child) => child.matches('a[href*="/front/preference.php"]')),
            logout: byChild((child) => child.matches('a[href*="/front/logout.php"]')),
        };
        children.filter((child) => child.classList.contains('dropdown-divider')).forEach((divider) => divider.remove());
        const icon = (className) => {
            const element = document.createElement('i');
            element.className = className;
            element.setAttribute('aria-hidden', 'true');
            return element;
        };
        items.forEach((item) => {
            if (item.kind === 'separator') {
                // With a name: a heading, else a line
                const separator = document.createElement(item.title ? 'span' : 'div');
                separator.className = item.title ? 'dropdown-header' : 'dropdown-divider';
                separator.textContent = item.title || '';
                if (item.title && item.color) {
                    separator.style.color = item.color;
                }
                menu.append(separator);
                return;
            }
            if (item.kind === 'link') {
                const link = document.createElement('a');
                link.className = 'dropdown-item';
                link.href = item.url;
                if (item.blank) {
                    link.target = '_blank';
                    link.rel = 'noopener';
                }
                link.append(icon(item.icon), document.createTextNode(' ' + item.title));
                // Key for the usage statistics (see reportClicks())
                if (item.k) {
                    link.dataset.mmK = item.k;
                }
                // Own text colour of the entry
                if (item.color) {
                    link.style.color = item.color;
                }
                // "Show QR code": the address of the code (see addQrButtons())
                if (item.qr) {
                    link.dataset.mmQr = item.qr;
                }
                menu.append(link);
                return;
            }
            const found = glpi[item.key];
            delete glpi[item.key];
            const elements = (Array.isArray(found) ? found : [found]).filter(Boolean);
            elements.forEach((element) => {
                // Hidden, not removed: GLPI's scripts may still look for it (e.g. "About")
                element.classList.toggle('d-none', !!item.hidden);
                // Key for the usage statistics (see reportClicks(); not on the choices of profile
                // and language)
                if (item.k) {
                    element.dataset.mmK = item.k;
                }
                if (item.color) {
                    element.style.color = item.color;
                }
                if (item.icon) {
                    const current = element.querySelector(':scope > i');
                    if (current) {
                        current.className = item.icon;
                    }
                }
                if (item.title) {
                    // The text after the icon (badges, e.g. a new version of GLPI, stay)
                    Array.from(element.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '').forEach((node) => node.remove());
                    const iconElement = element.querySelector(':scope > i');
                    const text = document.createTextNode(' ' + item.title + ' ');
                    if (iconElement) {
                        iconElement.after(text);
                    } else {
                        element.prepend(text);
                    }
                }
                if (item.target) {
                    openHelpAs(element, item);
                }
                menu.append(element);
            });
        });
        // Entries of GLPI not in the layout: at the end
        Object.values(glpi).forEach((found) => (Array.isArray(found) ? found : [found]).filter(Boolean).forEach((element) => menu.append(element)));
    }

    /**
     * "Help" of the user menu not opening as in GLPI (UserMenu::render()): in a new tab, embedded
     * in a page of GLPI (item.url), in a dialog over the page or in a pop-up window (GLPI's
     * address of the help, in the link).
     */
    function openHelpAs(element, item) {
        if (item.target === 'modal' && !element.dataset.mmModal) {
            // Once per element (the menu may be arranged again)
            element.dataset.mmModal = '1';
            element.addEventListener('click', (event) => {
                // Without Bootstrap (should not happen in GLPI): GLPI's link opens as usual
                if (!window.bootstrap || !window.bootstrap.Modal) {
                    return;
                }
                event.preventDefault();
                // The user menu closes (it would stay open behind the dialog)
                const toggle = element.closest('.dropdown') ? element.closest('.dropdown').querySelector('[data-bs-toggle="dropdown"]') : null;
                if (toggle && window.bootstrap.Dropdown) {
                    window.bootstrap.Dropdown.getOrCreateInstance(toggle).hide();
                }
                showHelpDialog(element.href, element.textContent.replace(/\s+/g, ' ').trim(), item.texts || {});
            });
        } else if (item.target === 'blank') {
            element.target = '_blank';
            element.rel = 'noopener';
        } else if (item.target === 'embed' && item.url) {
            element.href = item.url;
        } else if (item.target === 'popup' && !element.dataset.mmPopup) {
            // Once per element (the menu may be arranged again)
            element.dataset.mmPopup = '1';
            element.addEventListener('click', (event) => {
                event.preventDefault();
                // Two thirds of the screen, at least 800 × 600; "popup" = window without toolbars
                const width = Math.max(800, Math.round(window.screen.availWidth * 2 / 3));
                const height = Math.max(600, Math.round(window.screen.availHeight * 2 / 3));
                const popup = window.open(element.href, 'glpi-help', 'popup,width=' + width + ',height=' + height);
                if (popup) {
                    // The help page gets no access to GLPI's window (while it is still about:blank)
                    try {
                        popup.opener = null;
                    } catch (error) {
                        // Already on the other website: nothing to do
                    }
                    popup.focus();
                } else {
                    // Pop-ups blocked by the browser: a new tab instead
                    window.open(element.href, '_blank', 'noopener');
                }
            });
        }
    }

    /**
     * The help in a dialog over the page (Bootstrap modal, built once): a header with the title,
     * "Open in a new tab" and the close button, the help page in an iframe that fills the dialog.
     * The iframe is emptied when the dialog is closed (no sound or video keeps running).
     */
    function showHelpDialog(url, title, texts) {
        let modal = document.getElementById('mm-help-dialog');
        if (!modal) {
            const make = (tag, className) => {
                const element = document.createElement(tag);
                element.className = className;
                return element;
            };
            modal = make('div', 'modal fade');
            modal.id = 'mm-help-dialog';
            modal.tabIndex = -1;
            modal.setAttribute('aria-labelledby', 'mm-help-dialog-title');
            modal.setAttribute('aria-hidden', 'true');
            const dialog = make('div', 'modal-dialog modal-xl modal-dialog-centered');
            const content = make('div', 'modal-content');
            const header = make('div', 'modal-header');
            const heading = make('h5', 'modal-title');
            heading.id = 'mm-help-dialog-title';
            const newTab = make('a', 'ms-auto me-3 small');
            newTab.target = '_blank';
            newTab.rel = 'noopener noreferrer';
            newTab.append(make('i', 'ti ti-external-link me-1'), document.createTextNode(texts.open_tab || ''));
            const close = make('button', 'btn-close ms-0');
            close.type = 'button';
            close.setAttribute('data-bs-dismiss', 'modal');
            close.setAttribute('aria-label', texts.close || '');
            header.append(heading, newTab, close);
            const body = make('div', 'modal-body p-0');
            const frame = document.createElement('iframe');
            frame.referrerPolicy = 'strict-origin-when-cross-origin';
            // Like an embedded website (view.html.twig): no navigation of GLPI's page, no writing
            // to the clipboard
            frame.allow = 'fullscreen';
            frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox allow-downloads allow-modals allow-presentation');
            body.append(frame);
            content.append(header, body);
            dialog.append(content);
            modal.append(dialog);
            document.body.append(modal);
            modal.addEventListener('hidden.bs.modal', () => modal.querySelector('iframe').removeAttribute('src'));
        }
        modal.querySelector('.modal-title').textContent = title;
        modal.querySelector('.modal-header a').href = url;
        const frame = modal.querySelector('iframe');
        frame.title = title;
        frame.src = url;
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    }

    /**
     * Own links with a text instead of an address (MenuRenderer::TEXT_PATH, in the menus, the
     * footer and the user menu): a click shows the text in a dialog over the page instead of opening
     * its page (which stays for a new tab, a middle click or Ctrl+click).
     */
    function listenTextLinks() {
        document.addEventListener('click', (event) => {
            const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
            // /plugins/menumanager/text/<id> at the end of the address (after GLPI's path)
            if (!link || !/\/plugins\/menumanager\/text\/c[a-z0-9]{4,20}$/.test(link.pathname)
                || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank' || !window.bootstrap) {
                return;
            }
            event.preventDefault();
            // (a link showing only its icon: its dialog starts without a title, see ViewController::text())
            openTextLink(link.href, link.textContent.replace(/\s+/g, ' ').trim(), !!link.closest('.mm-icon-only'));
        });
        // A menu (the user menu, a section of the footer) where a text was opened stays open: neither
        // the click on its text link nor clicks in the dialog (its links, closing it, its backdrop)
        // close it – so the user can open the next text from there. Bootstrap passes the click that
        // would close a menu as "clickEvent" of its event "hide.bs.dropdown".
        document.addEventListener('hide.bs.dropdown', (event) => {
            const target = event.clickEvent && event.clickEvent.target instanceof Element ? event.clickEvent.target : null;
            const textLink = target ? target.closest('a[href]') : null;
            if (target && (target.closest('#mm-text-dialog, #mm-qr-dialog')
                || (textLink && /\/plugins\/menumanager\/text\/c[a-z0-9]{4,20}$/.test(textLink.pathname)))) {
                event.preventDefault();
            }
        });
        // Also for the quick search (palette.js)
        window.MenuManagerTexts = {open: openTextLink};
    }

    /**
     * Shows the dialog at once (the name of the link and a spinner: the answer may wait for other
     * requests of the session), then loads the text of the link into it.
     */
    function openTextLink(href, name, notitle = false) {
        showTextDialog(name || '', null, '', false, notitle);
        window.fetch(href, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then((answer) => showTextDialog(String(answer.title || ''), String(answer.text || ''), String(answer.close || ''), answer.html === true, answer.notitle === true))
            // Not readable as JSON (e.g. the session ended): the page of the text instead
            .catch(() => {
                window.location.href = href;
            });
    }

    /**
     * The dialog of a text (made once): its name as title, the text with its line breaks – or, with
     * $html, the formatted text (HTML cleaned by the server, see HtmlText). Links in it to the text of
     * another own link open in the same dialog (see listenTextLinks()). $notitle: the title is hidden
     * from the eye (option "Without title" of the link), screen readers still get it as the name.
     */
    function showTextDialog(title, text, closeLabel, html, notitle = false) {
        let modal = document.getElementById('mm-text-dialog');
        if (!modal) {
            modal = document.createElement('div');
            modal.className = 'modal fade';
            modal.id = 'mm-text-dialog';
            modal.tabIndex = -1;
            modal.setAttribute('aria-labelledby', 'mm-text-dialog-title');
            modal.setAttribute('aria-hidden', 'true');
            modal.innerHTML = '<div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">'
                + '<div class="modal-header"><h5 class="modal-title" id="mm-text-dialog-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>'
                + '<div class="modal-body mm-text-dialog-body"></div></div></div>';
            document.body.append(modal);
        }
        // Set as text, never as HTML; without a text (still loading) a spinner
        modal.querySelector('.modal-title').textContent = title;
        modal.querySelector('.modal-title').classList.toggle('visually-hidden', notitle);
        // (the header keeps only its close button then, at the right)
        modal.querySelector('.modal-header').classList.toggle('mm-text-dialog-notitle', notitle);
        if (closeLabel) {
            modal.querySelector('.btn-close').setAttribute('aria-label', closeLabel);
        }
        const body = modal.querySelector('.modal-body');
        body.style.whiteSpace = html ? 'normal' : 'pre-line';
        if (text === null) {
            body.innerHTML = '<div class="text-center p-3"><div class="spinner-border text-secondary" role="status"></div></div>';
        } else if (html) {
            // Cleaned by the server: only paragraphs, formatting, lists, checked links and images of
            // the plugin's image store (scaled to the dialog's width by menumanager.css)
            body.innerHTML = text;
        } else {
            body.textContent = text;
        }
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    }

    /**
     * Own links with "Show QR code" (attribute data-mm-qr = their address, set by applyExtras(),
     * footerItem() and arrangeUserMenu(); copies of the extra menu, the footer and the user menu take
     * it along) get a small button with a QR code symbol right after them. The link itself opens as
     * always, on every device (e.g. an e-mail link writes the e-mail here); only the button shows the
     * QR code of the address in a dialog (meta "menumanager-qr": address of the codes and the texts),
     * so it can be scanned with a phone. The button is shown by menumanager.css only where the main
     * pointer can hover and is precise ("(hover: hover) and (pointer: fine)": not on phones and
     * tablets), and not for links showing only their icon in the header or footer (no room there).
     * The quick search (palette.js) and the favorites bar have no button: they open links directly.
     */
    /** Address of the codes and texts of the dialog (meta "menumanager-qr", see MenuHook::qrSettings()), or null. */
    function qrSettings() {
        const meta = document.querySelector('meta[name="menumanager-qr"]');
        try {
            const settings = meta ? JSON.parse(meta.content) : null;
            return settings && settings.url && settings.texts ? settings : null;
        } catch (error) {
            return null;
        }
    }

    /**
     * Adds the button to every link with data-mm-qr that has none yet (also copies made since, see
     * listenQrButtons()). In a list of links (GLPI's menu, the extra menu, the user menu) the link
     * and the button are put into a row ("mm-qr-row"), so the button stays at the end of the
     * entry's line; in the header and footer the button follows the link in its list item.
     */
    function addQrButtons() {
        const settings = qrSettings();
        if (!settings) {
            return;
        }
        document.querySelectorAll('a[href][data-mm-qr]').forEach((link) => {
            const next = link.nextElementSibling;
            if ((next && next.classList.contains('mm-qr-button')) || link.closest('.breadcrumb')) {
                return;
            }
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'mm-qr-button';
            button.title = settings.texts.show || '';
            button.setAttribute('aria-label', (settings.texts.show || '') + ': ' + qrLinkName(link));
            const icon = document.createElement('i');
            icon.className = 'ti ti-qrcode';
            icon.setAttribute('aria-hidden', 'true');
            button.append(icon);
            if (link.parentElement && link.parentElement.matches('li')) {
                // Header, footer: the list item holds the link only
                link.after(button);
            } else {
                const row = document.createElement('div');
                row.className = 'mm-qr-row';
                link.before(row);
                row.append(link, button);
            }
        });
    }

    /** The name of a link without its badges (number of results, mark). */
    function qrLinkName(link) {
        const copy = link.cloneNode(true);
        copy.querySelectorAll('.badge').forEach((badge) => badge.remove());
        return (copy.textContent || '').replace(/\s+/g, ' ').trim() || link.title || '';
    }

    function listenQrButtons() {
        document.addEventListener('click', (event) => {
            const button = event.target instanceof Element ? event.target.closest('.mm-qr-button') : null;
            const link = button ? button.previousElementSibling : null;
            const settings = qrSettings();
            if (!button || !link || !link.matches('a[href][data-mm-qr]') || !settings || !window.bootstrap) {
                return;
            }
            event.preventDefault();
            // Not on to the page: a menu the button is in (dropdown) stays open, as for text links.
            // Listened in the capture phase of the document, so stopping here also keeps the click
            // from the other listeners on the document (e.g. Bootstrap's, which closes dropdowns) –
            // in the bubbling phase they would get it anyway
            event.stopPropagation();
            showQrDialog(link, settings);
        }, true);
        // Entries copied later into a menu that opens (e.g. by another script): their button then
        document.addEventListener('show.bs.dropdown', addQrButtons);
    }

    /**
     * The address as people read it: an e-mail link its recipients, a phone link its number (both
     * without "mailto:" / "tel:" and with %-codes decoded), other addresses as they are.
     */
    function qrDisplayAddress(address) {
        // ^(mailto|tel): = the scheme (any case); the rest up to a "?" (parameters such as a subject)
        const match = /^(mailto|tel):([^?]*)/i.exec(address);
        if (!match) {
            return address;
        }
        try {
            return decodeURIComponent(match[2]);
        } catch (error) {
            return match[2];
        }
    }

    /**
     * The dialog of a QR code (made once, in GLPI's style): the name of the link as title, the code
     * (about 240 px), the address as selectable text with "Copy", a hint, and the buttons "Close" and
     * "Open here".
     */
    function showQrDialog(link, settings) {
        const texts = settings.texts;
        let modal = document.getElementById('mm-qr-dialog');
        if (!modal) {
            modal = document.createElement('div');
            modal.className = 'modal fade';
            modal.id = 'mm-qr-dialog';
            modal.tabIndex = -1;
            modal.setAttribute('aria-labelledby', 'mm-qr-dialog-title');
            modal.setAttribute('aria-hidden', 'true');
            modal.innerHTML = '<div class="modal-dialog modal-sm modal-dialog-centered"><div class="modal-content">'
                + '<div class="modal-header"><h5 class="modal-title text-truncate" id="mm-qr-dialog-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>'
                + '<div class="modal-body text-center">'
                + '<img class="mm-qr-image" width="240" height="240">'
                // The hint right below the code, the address with "Copy" after some room
                + '<div class="form-hint mt-2 mm-qr-hint"></div>'
                + '<div class="input-group input-group-sm mt-3"><input type="text" class="form-control mm-qr-address" readonly>'
                + '<button type="button" class="btn btn-outline-secondary mm-qr-copy"><i class="ti ti-copy" aria-hidden="true"></i><span></span></button></div></div>'
                + '<div class="modal-footer"><button type="button" class="btn btn-ghost-secondary" data-bs-dismiss="modal"></button>'
                + '<button type="button" class="btn btn-primary mm-qr-open"></button></div></div></div>';
            document.body.append(modal);
            // A click in the field selects the whole address (to copy it by hand)
            modal.querySelector('.mm-qr-address').addEventListener('focus', (event) => event.target.select());
            modal.querySelector('.mm-qr-copy').addEventListener('click', () => copyQrAddress(modal));
            modal.querySelector('.mm-qr-open').addEventListener('click', () => {
                const target = modal.mmLink;
                window.bootstrap.Modal.getOrCreateInstance(modal).hide();
                if (!target) {
                    return;
                }
                // A click on the link: same tab, new tab or the page with the embedded website,
                // exactly as the link opens without the dialog
                target.click();
            });
        }
        // Texts set as text, never as HTML
        const name = qrLinkName(link);
        modal.mmLink = link;
        modal.querySelector('.modal-title').textContent = name;
        modal.querySelector('.btn-close').setAttribute('aria-label', texts.close || '');
        const image = modal.querySelector('.mm-qr-image');
        image.alt = texts.alt || '';
        image.src = settings.url + '?data=' + encodeURIComponent(link.dataset.mmQr || '');
        const address = modal.querySelector('.mm-qr-address');
        address.value = qrDisplayAddress(link.dataset.mmQr || '');
        address.setAttribute('aria-label', texts.address || '');
        modal.querySelector('.mm-qr-copy span').textContent = ' ' + (texts.copy || '');
        modal.querySelector('.mm-qr-copy').classList.remove('mm-qr-copied');
        modal.querySelector('.mm-qr-hint').textContent = texts.hint || '';
        modal.querySelector('.modal-footer [data-bs-dismiss]').textContent = texts.close || '';
        modal.querySelector('.mm-qr-open').textContent = texts.open || '';
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    }

    /**
     * "Copy": the address shown into the clipboard; the button says "Copied" for 2 seconds. Without
     * the clipboard of the browser (not a secure connection, refused) the text is selected instead,
     * so Ctrl+C copies it.
     */
    function copyQrAddress(modal) {
        const field = modal.querySelector('.mm-qr-address');
        const button = modal.querySelector('.mm-qr-copy');
        const texts = (qrSettings() || {texts: {}}).texts;
        const done = () => {
            button.classList.add('mm-qr-copied');
            button.querySelector('span').textContent = ' ' + (texts.copied || '');
            button.querySelector('i').className = 'ti ti-check';
            window.setTimeout(() => {
                button.classList.remove('mm-qr-copied');
                button.querySelector('span').textContent = ' ' + (texts.copy || '');
                button.querySelector('i').className = 'ti ti-copy';
            }, 2000);
        };
        const select = () => {
            field.focus();
            field.select();
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(field.value).then(done, select);
        } else {
            select();
        }
    }

    /**
     * Own text colours of entries: the icon of such an entry has the class "mm-fg-<rrggbb>"
     * (MenuRenderer::COLOR_CLASS); its link gets that colour (also the copies of the extra menu
     * and the menus next to the folded menu, which carry the same class).
     */
    function applyColors() {
        document.querySelectorAll('i[class*="mm-fg-"]').forEach((icon) => {
            // "mm-fg-" followed by exactly six hexadecimal digits
            const match = Array.from(icon.classList).map((name) => /^mm-fg-([0-9a-f]{6})$/.exec(name)).find(Boolean);
            const link = icon.closest('a, .dropdown-item');
            if (match && link) {
                link.style.color = '#' + match[1];
            }
        });
    }

    /**
     * Descriptions and marks of entries (meta "menumanager-extras", see MenuHook::extras()): the icon
     * of such an entry has the class "mm-x-<key>"; its link gets the description as tooltip and the
     * mark ("New", …) as a small badge behind the name. Done once per link (copies of the extra menu
     * made afterwards take it along). Not in GLPI's breadcrumbs, which repeat the icon of the entry
     * with all its classes.
     */
    // Keyboard shortcuts of the menu (key => link), filled by applyExtras()
    const shortcuts = new Map();

    function applyExtras() {
        const meta = document.querySelector('meta[name="menumanager-extras"]');
        let extras = {};
        try {
            extras = JSON.parse(meta ? meta.content : '{}') || {};
        } catch (error) {
            return;
        }
        document.querySelectorAll('i[class*="mm-x-"]').forEach((icon) => {
            if (icon.closest('.breadcrumb')) {
                return;
            }
            // "mm-x-" followed by the 8 hexadecimal digits of the key
            const match = Array.from(icon.classList).map((name) => /^mm-x-([0-9a-f]{8})$/.exec(name)).find(Boolean);
            const link = icon.closest('a, .dropdown-item');
            const extra = match ? extras['mm-x-' + match[1]] : null;
            if (!extra || !link || link.dataset.mmExtras === '1') {
                return;
            }
            link.dataset.mmExtras = '1';
            // Keyboard shortcut: Alt+Shift+key opens the link (the first entry with that key)
            if (extra.k && !shortcuts.has(extra.k)) {
                shortcuts.set(extra.k, link);
            }
            const keys = extra.k ? 'Alt+Shift+' + extra.k.toUpperCase() : '';
            if (extra.d || keys) {
                link.title = extra.d && keys ? extra.d + ' (' + keys + ')' : extra.d || keys;
            }
            if (keys) {
                link.setAttribute('aria-keyshortcuts', 'Alt+Shift+' + extra.k.toUpperCase());
            }
            if (extra.t) {
                const tag = document.createElement('span');
                tag.className = 'badge mm-tag';
                tag.textContent = extra.t;
                link.append(tag);
            }
            // "Show QR code": the address of the code (see addQrButtons())
            if (extra.q) {
                link.dataset.mmQr = extra.q;
            }
            // The real address of another website, an e-mail or a phone link instead of the redirect
            // of the plugin, so the browser shows it on the link (only these kinds of address:
            // ^(https?:|mailto:|tel:) = starts with one of these schemes)
            if (extra.u && /^(https?:|mailto:|tel:)/i.test(extra.u)) {
                link.href = extra.u;
            }
        });
    }

    /** Alt+Shift+letter or digit: opens the menu entry with that shortcut (not while typing). */
    function listenShortcuts() {
        document.addEventListener('keydown', (event) => {
            if (!event.altKey || !event.shiftKey || event.ctrlKey || event.metaKey || shortcuts.size === 0) {
                return;
            }
            const target = event.target instanceof Element ? event.target : null;
            if (target && target.closest('input, textarea, select, [contenteditable="true"]')) {
                return;
            }
            // event.code ("KeyH", "Digit5") does not depend on what Shift makes of the key
            const match = /^(?:Key([A-Z])|Digit([0-9]))$/.exec(event.code || '');
            const key = match ? (match[1] || match[2]).toLowerCase() : '';
            const link = shortcuts.get(key);
            if (link) {
                event.preventDefault();
                link.click();
            }
        });
    }

    /**
     * The footer (meta "menumanager-footer", see Footer::render()): a bar at the end of the page
     * with the links next to each other – own links, separators (with a name: a small heading) and
     * sections of the main menu, which open upwards (a copy of their entries in GLPI's menu, where
     * they are hidden: icon class "mm-footer-only", see menumanager.css). "fixed": it stays at the
     * bottom of the window (position sticky: it keeps its own room, so it never covers the page).
     * Built after the menu links are prepared (new tab, colours, marks), so the copies take that
     * along.
     */
    function buildFooter() {
        buildBar('footer');
    }

    /**
     * The footer or (kind "header") the header (see Header): a bar of the same kind at the top,
     * above GLPI's top bar; its sections open downwards, and the parts of GLPI's top bar it holds
     * (breadcrumbs, search, user menu) are moved into it. With "hide_glpi" GLPI's top bar is hidden
     * (menumanager.css, class "mm-hide-glpi-header"); fixed, GLPI's top bar sticks below it. Next to
     * GLPI's menu and the extra menu, whose columns it leaves free (margins in the stylesheets); with
     * "full" over the whole width, both menus then start below it.
     */
    function buildBar(kind) {
        const meta = document.querySelector('meta[name="menumanager-' + kind + '"]');
        if (!meta || document.querySelector('.mm-' + kind)) {
            return;
        }
        let footer = null;
        try {
            footer = JSON.parse(meta.content);
        } catch (error) {
            return;
        }
        if (!footer || !Array.isArray(footer.items)) {
            return;
        }
        const header = kind === 'header';
        const bar = document.createElement('nav');
        // (the classes of the alignment and the list are the same for both bars)
        bar.className = 'mm-' + kind + ' mm-footer-align-' + (['left', 'center', 'right', 'spread'].includes(footer.align) ? footer.align : 'spread')
            + (footer.fixed ? ' mm-' + kind + '-fixed' : '') + (header && footer.full ? ' mm-header-full' : '');
        bar.setAttribute('aria-label', meta.dataset.label || (header ? 'Header' : 'Footer'));
        const list = document.createElement('ul');
        list.className = 'mm-footer-list';
        footer.items.forEach((item) => {
            const element = footerItem(item, header);
            if (element) {
                list.append(element);
            }
        });
        if (!list.querySelector('a, button, input')) {
            return;
        }
        // GLPI's top bar goes: what is left of it (the links "Add", "Templates", … of the page) stays
        // reachable in the header. Only in GLPI's vertical layout: in the horizontal one GLPI's top bar
        // holds the main menu itself, which must never be hidden or moved
        const hidesGlpi = header && footer.hide_glpi && verticalLayout() && list.querySelector('.user-menu');
        if (hidesGlpi) {
            const rest = glpiBarRest();
            if (rest.length > 0) {
                const context = document.createElement('li');
                context.className = 'mm-header-widget mm-header-context';
                context.append(...rest);
                list.append(context);
            }
        }
        if (header && footer.search_expand) {
            collapsibleSearch(list.querySelector('.mm-header-search'));
        }
        bar.append(list);
        // Its height for the stylesheets (menus hiding at the edge, see autohide.css): --mm-header-h / --mm-footer-h
        // (while a menu folds or slides out, the bar changes its width in every frame: only a new
        // height is set – setting the variable on <body> makes the browser lay out the whole page
        // again, which made folding the menus jerky)
        const remember = () => setBodyVariable('--mm-' + kind + '-h', bar.offsetHeight + 'px');
        window.requestAnimationFrame(remember);
        window.addEventListener('load', remember);
        if (window.ResizeObserver) {
            new ResizeObserver(remember).observe(bar);
        }
        if (!header) {
            // At the end of GLPI's page area (next to the menu); pages without it: at the end of the page
            const wrapper = document.querySelector('.page-wrapper');
            if (footer.full && wrapper) {
                // Over the whole width: below GLPI's page area, whose margins keep the room of the
                // menus; GLPI's menu and the extra menu end at its upper edge
                bar.classList.add('mm-footer-full');
                wrapper.after(bar);
                document.body.classList.add('mm-has-footer-full');
                followBar(bar, '--mm-footer-side', (box) => window.innerHeight - box.top);
            } else {
                (wrapper || document.body).append(bar);
            }
            document.body.classList.add('mm-has-footer');
            // Fixed: the room it takes at the bottom of the window is kept free (menumanager.css)
            if (footer.fixed) {
                document.body.classList.add('mm-has-footer-fixed');
            }
            return;
        }
        // Above GLPI's top bar (in its place in GLPI's page); pages without it: at the top
        const glpiBar = glpiTopBar();
        if (glpiBar) {
            glpiBar.before(bar);
        } else {
            (document.querySelector('.page-wrapper') || document.body).prepend(bar);
        }
        document.body.classList.add('mm-has-header');
        if (verticalLayout()) {
            watchGlpiBar();
        }
        // Hidden only if the user menu really got into the header (else the user could no longer
        // change the profile or the entity or log out)
        if (hidesGlpi && glpiBar) {
            document.body.classList.add('mm-hide-glpi-header');
        }
        if (footer.fixed) {
            // GLPI's top bar (sticky too) stays below the fixed header: its height as offset
            const measure = () => setBodyVariable('--mm-header-offset', bar.offsetHeight + 'px');
            measure();
            if (window.ResizeObserver) {
                new ResizeObserver(measure).observe(bar);
            }
            document.body.classList.add('mm-has-header-fixed');
        }
        if (footer.full) {
            // GLPI's menu and the extra menu (fixed in the window) start at the lower edge of the
            // header; without "fixed" the header scrolls away, so this edge is followed
            document.body.classList.add('mm-has-header-full');
            followBar(bar, '--mm-header-side', (box) => box.bottom);
        }
    }

    /**
     * GLPI's search in the header with "search_expand": only the magnifier, a click opens the field
     * and puts the cursor into it (the stylesheet moves it out). A click on the magnifier then searches;
     * empty, or left empty, or with Escape, the field closes again.
     */
    function collapsibleSearch(widget) {
        const form = widget ? widget.querySelector('form') : null;
        const input = form ? form.querySelector('input[name="globalsearch"]') : null;
        const button = form ? form.querySelector('button[type="submit"]') : null;
        if (!input || !button) {
            return;
        }
        const setClosed = (closed) => {
            widget.classList.toggle('mm-search-closed', closed);
            button.setAttribute('aria-expanded', closed ? 'false' : 'true');
            // The closed field is not reached with Tab (only the magnifier); open, as usual again
            if (closed) {
                input.tabIndex = -1;
            } else {
                input.removeAttribute('tabindex');
            }
        };
        widget.classList.add('mm-search-collapsible');
        setClosed(true);
        button.addEventListener('click', (event) => {
            if (widget.classList.contains('mm-search-closed')) {
                event.preventDefault();
                setClosed(false);
                input.focus();
            } else if (input.value.trim() === '') {
                event.preventDefault();
                setClosed(true);
            }
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                input.value = '';
                setClosed(true);
                button.focus();
            }
        });
        // Left empty: closed again (relatedTarget: the element that gets the focus; not the magnifier,
        // whose own click decides)
        form.addEventListener('focusout', (event) => {
            if (input.value.trim() === '' && !form.contains(event.relatedTarget)) {
                setClosed(true);
            }
        });
    }

    /**
     * A bar over the whole width: the CSS variable $variable holds the room GLPI's menu and the extra
     * menu (fixed in the window) leave for it, from $room(position of the bar); kept up to date when
     * the page scrolls (a bar not fixed comes and goes) or the window changes.
     */
    /**
     * Sets a CSS variable on <body> only when its value changes: every change makes the browser
     * compute the styles of the whole page again – done in every frame of an animation (e.g. by a
     * ResizeObserver while a menu folds) that kept the browser busy and the menus moved jerkily.
     */
    function setBodyVariable(name, value) {
        if (document.body.style.getPropertyValue(name) !== value) {
            document.body.style.setProperty(name, value);
        }
    }

    function followBar(bar, variable, room) {
        const place = () => setBodyVariable(variable, Math.max(0, Math.round(room(bar.getBoundingClientRect()))) + 'px');
        place();
        window.addEventListener('scroll', place, {passive: true});
        window.addEventListener('resize', place);
        window.addEventListener('load', place);
        if (window.ResizeObserver) {
            new ResizeObserver(place).observe(bar);
        }
    }

    /**
     * Menus hiding at the edge (autohide.css): GLPI's menu, the extra menu, the header and the footer
     * also slide out when the mouse reaches the edge of the window they are at (the stylesheet alone
     * only reacts to the mouse on their strip) – on the right the scrollbar of the page covers the
     * strip, but the browser reports the mouse over it too (clientX beyond the width of the page).
     * And when the mouse leaves the window over that edge: with a strip of 2 px the mouse easily
     * goes past it (e.g. onto a taskbar right below the window), and the browser reports no mouse
     * outside the window. The menu then stays out until the mouse is back in the window and moves
     * away from it (the stylesheet hides it after its usual pause). Class "mm-autohide-peek" while
     * the mouse is at the edge, on the menu, or left the window over its edge. The header and the
     * footer only where their strip is at the edge of the window (fixed, or the page scrolled to
     * its top or end).
     */
    function watchAutoHideEdges() {
        const root = window.getComputedStyle(document.documentElement);
        const flag = (name) => root.getPropertyValue(name).trim() === '1';
        // Each menu that hides: how to find it and at which edge it is ("side": left or right is
        // found out each time – GLPI's menu can be on either side, the extra menu on the other)
        const parts = [
            {flag: '--mm-autohide-glpi', selector: 'aside.sidebar', side: 'side'},
            {flag: '--mm-autohide-panel', selector: '#mm-side-panel', side: 'side'},
            {flag: '--mm-autohide-header', selector: '.page > .mm-header', side: 'top'},
            {flag: '--mm-autohide-footer', selector: 'nav.mm-footer', side: 'bottom'},
        ].filter((part) => flag(part.flag));
        if (parts.length === 0) {
            return;
        }
        const edge = parseFloat(root.getPropertyValue('--mm-edge')) || 4;
        // How far from the edge the mouse may have been last seen when it left the window over it
        // (a fast movement is reported only once per frame, so the last point may be well inside)
        const leaveZone = 120;
        const page = document.documentElement;
        /** The edge of the window a menu is at now ("left", "right", "top", "bottom"), or '' if its strip is not at one. */
        const sideOf = (part, menu) => {
            const box = menu.getBoundingClientRect();
            if (part.side === 'side') {
                return box.left > page.clientWidth / 2 ? 'right' : 'left';
            }
            if (part.side === 'top') {
                return box.top <= 1 && box.bottom > 0 ? 'top' : '';
            }
            return box.bottom >= page.clientHeight - 1 && box.top < page.clientHeight ? 'bottom' : '';
        };
        /** Whether the point (x, y) of the mouse is on the given edge of the window (within the strip). */
        const atEdge = (side, x, y) => ({
            left: x <= edge,
            right: x >= page.clientWidth - edge,
            top: y <= edge,
            bottom: y >= page.clientHeight - edge,
        })[side] || false;
        const each = (callback) => parts.forEach((part) => {
            const menu = document.querySelector(part.selector);
            if (menu) {
                callback(part, menu);
            }
        });
        // The last two points of the mouse inside the window: the way it went out
        let last = null;
        let before = null;
        let pending = false;
        // The mouse is outside the window (left it, see "mouseout" below): what was decided then stays
        let outside = false;
        document.addEventListener('mousemove', (event) => {
            before = last;
            last = {x: event.clientX, y: event.clientY};
            outside = false;
            if (pending) {
                return;
            }
            pending = true;
            // Once per frame
            window.requestAnimationFrame(() => {
                pending = false;
                // (a movement of this frame before the mouse left the window must not undo that)
                if (outside) {
                    return;
                }
                each((part, menu) => {
                    const side = sideOf(part, menu);
                    menu.classList.toggle('mm-autohide-peek', !!side && (atEdge(side, last.x, last.y) || menu.contains(event.target)));
                });
            });
        }, {passive: true});
        /**
         * The edge the mouse left the window over: where its last movement points to (the edge it
         * reaches first going on that way), else the nearest edge; '' when it was too far from it.
         */
        const exitSide = (event) => {
            const width = page.clientWidth;
            const height = page.clientHeight;
            // The point of the event (it may already lie outside the window), else the last one seen
            const x = Number.isFinite(event.clientX) ? event.clientX : (last ? last.x : 0);
            const y = Number.isFinite(event.clientY) ? event.clientY : (last ? last.y : 0);
            if (x <= 0 || x >= width || y <= 0 || y >= height) {
                return x <= 0 ? 'left' : x >= width ? 'right' : y <= 0 ? 'top' : 'bottom';
            }
            const distance = {left: x, right: width - x, top: y, bottom: height - y};
            const dx = last && before ? last.x - before.x : 0;
            const dy = last && before ? last.y - before.y : 0;
            // Time to each edge along the movement (Infinity for the edges it moves away from)
            const steps = {
                left: dx < 0 ? x / -dx : Infinity,
                right: dx > 0 ? (width - x) / dx : Infinity,
                top: dy < 0 ? y / -dy : Infinity,
                bottom: dy > 0 ? (height - y) / dy : Infinity,
            };
            const moving = Object.values(steps).some(Number.isFinite);
            const side = Object.keys(distance).reduce((best, name) => ((moving ? steps[name] < steps[best] : distance[name] < distance[best]) ? name : best), 'left');
            return distance[side] <= leaveZone ? side : '';
        };
        // Tooltips of the entries (e.g. the names in GLPI's folded menu) go with the menu: the menu
        // slides away under the mouse, so their element never gets the "mouseleave" that hides them
        // – and the tooltip lies in <body>, so it would stay over the page (or an embedded website)
        const hideTooltips = (menu) => {
            if (!window.bootstrap || !window.bootstrap.Tooltip) {
                return;
            }
            menu.querySelectorAll('[aria-describedby^="tooltip"], [data-bs-original-title]').forEach((element) => {
                const tooltip = window.bootstrap.Tooltip.getInstance(element);
                if (tooltip) {
                    tooltip.hide();
                }
            });
        };
        // All hidden again – except the menus at the edge $keep (the mouse left the window over it)
        const hideAll = (keep) => each((part, menu) => {
            const stays = !!keep && sideOf(part, menu) === keep;
            menu.classList.toggle('mm-autohide-peek', stays);
            if (!stays) {
                hideTooltips(menu);
            }
        });
        each((part, menu) => menu.addEventListener('mouseleave', () => hideTooltips(menu)));
        // The mouse leaves the window ("relatedTarget": the element it goes to, null outside the page):
        // the menu at the edge it went over comes out (or stays out), the others hide. Into an iframe
        // (e.g. an embedded website) this page gets no "mousemove" from there, so a menu would stay out
        // – all hidden as the mouse goes into the frame, and when a click goes into the frame (the
        // window loses the focus to it)
        document.addEventListener('mouseout', (event) => {
            const to = event.relatedTarget;
            if (to === null) {
                outside = true;
                hideAll(exitSide(event));
            } else if (to instanceof Element && to.tagName === 'IFRAME') {
                hideAll('');
            }
        });
        window.addEventListener('blur', () => {
            if (document.activeElement && document.activeElement.tagName === 'IFRAME') {
                hideAll('');
            }
        });
    }

    function buildHeader() {
        try {
            buildBar('header');
        } finally {
            // Ends the room kept for the header until now (setup.php, MenuHook::headerReserve()),
            // also when the header could not be built
            document.body.classList.add('mm-header-built');
        }
        const bar = document.querySelector('.page > .mm-header');
        rememberHeaderRoom(bar);
        if (bar) {
            // Again when the fonts, the avatar, … have arrived
            window.addEventListener('load', () => rememberHeaderRoom(bar));
        }
    }

    /** Name of the cookie with the room of the header (read by MenuHook::headerReserve()). */
    const HEADER_COOKIE = 'menumanager_header';

    /** Pages remembered in it besides the last value ("*"), the most recent first. */
    const HEADER_COOKIE_PAGES = 16;

    /**
     * The key of the current page in that cookie: its path after GLPI's root folder, e.g.
     * "/front/computer.php" (the same for every computer); characters other than letters, digits,
     * "/", ".", "_" and "-" become "_" and it is cut after 60 characters – exactly as in
     * MenuHook::headerPageKey().
     */
    function headerPageKey() {
        let path = window.location.pathname;
        if (rootDoc() && path.startsWith(rootDoc())) {
            path = path.slice(rootDoc().length);
        }
        return path.replace(/[^A-Za-z0-9/._-]/g, '_').slice(0, 60);
    }

    /**
     * How much room the header and GLPI's top bar take above the page together (px: from the top
     * of the header to the top of GLPI's page area), saved in a cookie for the next visit: setup.php
     * then gives GLPI's top bar this height until the header is built (MenuHook::headerReserve()),
     * so the page does not move when the header replaces the top bar or is put above it.
     * The room differs from page to page (long breadcrumbs make the header two rows high), so it is
     * kept per page (the last HEADER_COOKIE_PAGES pages) and as "*", the value of the last page, for
     * pages not seen yet. Each value is "<wide>,<narrow>": from 992 px on (GLPI's menu as a column)
     * and below; 0 = not known. Cookie value: "key:wide,narrow" entries separated by "|".
     * Only in GLPI's vertical layout (in the horizontal one, a second bar of GLPI stands between the
     * bars and the page).
     */
    function rememberHeaderRoom(bar) {
        const wrapper = document.querySelector('.page > .page-wrapper');
        // (scrolled, a fixed header stays at the top while the page moves: not measurable then)
        if (!verticalLayout() || !wrapper || window.scrollY !== 0) {
            return;
        }
        const room = bar ? Math.round(wrapper.getBoundingClientRect().top - bar.getBoundingClientRect().top) : 0;
        if (room < 0 || room > 400) {
            return;
        }
        // "(?:^|; )name=([^;]*)": the cookie at the start of the list or after "; ", its value up to the next ";"
        const match = document.cookie.match(new RegExp('(?:^|; )' + HEADER_COOKIE + '=([^;]*)'));
        const entries = new Map();
        (match ? decodeURIComponent(match[1]) : '').split('|').forEach((entry) => {
            // "key:123,45" – a key without ":" and "|", then two numbers of up to 3 digits
            const parts = /^([^:|]{1,60}):(\d{1,3}),(\d{1,3})$/.exec(entry);
            if (parts) {
                entries.set(parts[1], [parts[2], parts[3]]);
            }
        });
        const index = window.matchMedia('(min-width: 992px)').matches ? 0 : 1;
        const key = headerPageKey();
        const page = entries.get(key) || ['0', '0'];
        const last = entries.get('*') || ['0', '0'];
        if (page[index] === String(room) && last[index] === String(room)) {
            return;
        }
        page[index] = String(room);
        last[index] = String(room);
        // This page first (the most recent), the oldest ones fall out
        entries.delete(key);
        entries.delete('*');
        const list = [['*', last], [key, page], ...entries].slice(0, HEADER_COOKIE_PAGES + 1);
        document.cookie = HEADER_COOKIE + '=' + encodeURIComponent(list.map(([name, values]) => name + ':' + values.join(',')).join('|'))
            + '; path=' + (rootDoc() || '') + '/; max-age=31536000; SameSite=Lax';
    }

    /**
     * Whether GLPI shows its vertical layout (menu in the sidebar, body class "vertical-layout"). In the
     * horizontal one GLPI's top bar holds the main menu, its logo and the button for narrow windows,
     * and the breadcrumbs and the search stand in a second bar below it.
     */
    function verticalLayout() {
        return document.body.classList.contains('vertical-layout');
    }

    /** GLPI's top bar with the breadcrumbs, its search and the user menu (not the sidebar). */
    function glpiTopBar() {
        return document.querySelector('.page > header.navbar');
    }

    /**
     * GLPI's top bar only while something can be seen in it, never empty: with parts moved into the
     * header nothing may be left, or only what GLPI hides at this width (search and user menu show
     * in wide windows only). Checked again when the window changes or something is added to it.
     */
    function watchGlpiBar() {
        const container = glpiTopBar() ? glpiTopBar().querySelector('.header-container') : null;
        if (!container) {
            return;
        }
        const check = () => {
            // Measured with the bar shown (nothing is drawn in between)
            document.body.classList.remove('mm-glpi-bar-empty');
            const visible = Array.from(container.children).some((child) => child.getClientRects().length > 0);
            document.body.classList.toggle('mm-glpi-bar-empty', !visible);
        };
        check();
        window.addEventListener('resize', check);
        window.addEventListener('load', check);
        new MutationObserver(check).observe(container, {childList: true});
    }

    /**
     * What stands in GLPI's top bar besides its parts (breadcrumbs, search, user menu and the button
     * "Create" before it): the links of the page ("Add", "Templates", …) right after the breadcrumbs.
     */
    function glpiBarRest() {
        // Horizontal layout: the rest of the top bar is GLPI's main menu with its logo – it stays
        const container = glpiTopBar() && verticalLayout() ? glpiTopBar().querySelector('.header-container') : null;
        return container ? Array.from(container.children).filter((child) => !child.matches(
            'nav:has(.breadcrumb), div:has(#global-search, form[role="search"], input[name="globalsearch"]), div:has(.user-menu), #mm-create')) : [];
    }

    /**
     * A part of GLPI's top bar in the header ("breadcrumbs", "search", "usermenu"): moved there with
     * its events (the user menu with the button "Create" before it, see palette.js, the breadcrumbs
     * with the links of the page after them, which belong to them); null if GLPI's
     * page has no such part. The search and the user menu keep GLPI's classes, so they show only in
     * wide windows (in narrow ones GLPI has the user menu in the sidebar, or in the horizontal layout
     * a second copy in its top bar, which stays there).
     * In GLPI's horizontal layout only the user menu is taken: the breadcrumbs and the search stand
     * in GLPI's second bar there, which stays as it is.
     */
    function headerWidget(element, kind, iconOnlyNames = false) {
        const container = glpiTopBar() ? glpiTopBar().querySelector('.header-container') : null;
        if (!container) {
            return null;
        }
        const vertical = verticalLayout();
        let part = null;
        if (kind === 'breadcrumbs' && vertical) {
            part = container.querySelector(':scope > nav:has(.breadcrumb)');
        } else if (kind === 'search' && vertical) {
            part = container.querySelector(':scope > div:has(#global-search, form[role="search"], input[name="globalsearch"])');
        } else if (kind === 'usermenu') {
            // GLPI 11: div > .user-menu; GLPI 12 wraps it in a div.btn-group (any depth below a child div).
            // ":not(.d-lg-none)": the copy for wide windows – the horizontal layout has a second copy for
            // narrow windows (class "d-lg-none") in the same bar, which stays where it is
            part = container.querySelector(':scope > div:has(.user-menu):not(.d-lg-none)');
        }
        if (!part) {
            return null;
        }
        element.className = 'mm-header-widget mm-header-' + kind;
        if (kind === 'usermenu' && iconOnlyNames) {
            userMenuIconOnly(element, part);
        }
        if (kind === 'usermenu' && document.getElementById('mm-create')) {
            element.append(document.getElementById('mm-create'));
        }
        element.append(part);
        // The button "Create" stands right of the search (see palette.js)
        if (kind === 'search' && document.getElementById('mm-create')) {
            element.append(document.getElementById('mm-create'));
        }
        if (kind === 'breadcrumbs') {
            element.append(...glpiBarRest());
            if (iconOnlyNames) {
                breadcrumbIconsOnly(element, part);
            }
        }
        return element;
    }

    /**
     * Option "Icon only" of the user menu in the header: GLPI's button shows the profile and the
     * entity next to the picture (or initials) of the user, in a block "div.pe-2" (GLPI 11 and 12).
     * The block is hidden from the eye by the stylesheet (screen readers still read it); the button
     * gets profile and entity as tooltip.
     */
    function userMenuIconOnly(element, part) {
        element.classList.add('mm-icon-only');
        const toggle = part.querySelector('.user-menu-dropdown-toggle');
        const info = toggle ? toggle.querySelector(':scope > div.pe-2') : null;
        if (!toggle || !info) {
            return;
        }
        // Profile and entity, each on its own line in GLPI: joined by a dash
        const lines = Array.from(info.children).map((line) => line.textContent.replace(/\s+/g, ' ').trim()).filter((text) => text !== '');
        if (lines.length > 0 && !toggle.title) {
            toggle.title = lines.join(' – ');
        }
    }

    /**
     * Option "Icon only" of the breadcrumbs in the header: GLPI writes the name of each part as plain
     * text after its icon (and already has it as tooltip, "title"); that text is wrapped, so the
     * stylesheet can hide it from the eye (screen readers still read it). Parts without an icon (an
     * empty <i>, e.g. an object's name at the end) keep their text – nothing else would be left.
     */
    function breadcrumbIconsOnly(element, breadcrumbs) {
        element.classList.add('mm-icon-only');
        breadcrumbs.querySelectorAll('.breadcrumb-item a').forEach((link) => {
            const icon = link.querySelector(':scope > i');
            // A real icon: a class not of the plugin (GLPI repeats the classes the plugin puts on the
            // icon of a menu entry, "mm-k-…" and others, also on entries without an icon)
            if (!icon || !Array.from(icon.classList).some((name) => !name.startsWith('mm-'))) {
                return;
            }
            Array.from(link.childNodes).forEach((node) => {
                if (node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '') {
                    const name = document.createElement('span');
                    name.className = 'mm-icon-only-name';
                    name.textContent = node.textContent.trim();
                    node.replaceWith(name);
                }
            });
            // (GLPI's tooltip names the part; set if it lacks one)
            if (!link.title && !link.getAttribute('data-bs-original-title')) {
                link.title = (link.textContent || '').trim();
            }
        });
    }

    /** One element of the footer or ($header) of the header (see buildBar()), or null if there is nothing to show. */
    function footerItem(item, header) {
        const element = document.createElement('li');
        if (['breadcrumbs', 'search', 'usermenu'].includes(item.kind)) {
            return header ? headerWidget(element, item.kind, !!item.icon_only) : null;
        }
        if (item.kind === 'separator') {
            // With a name: a small heading, else a thin line
            element.className = item.title ? 'mm-footer-heading' : 'mm-footer-separator';
            if (item.title) {
                element.textContent = item.title;
                element.setAttribute('role', 'heading');
                element.setAttribute('aria-level', '2');
            } else {
                element.setAttribute('aria-hidden', 'true');
            }
            if (item.color) {
                element.style.color = item.color;
            }
            return element;
        }
        if (item.kind === 'section') {
            return footerSection(element, item, header);
        }
        const link = document.createElement('a');
        link.className = 'mm-footer-link';
        link.href = item.url;
        if (item.blank) {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
        }
        if (item.description) {
            link.title = item.description;
        }
        if (item.color) {
            link.style.color = item.color;
        }
        // "Show QR code": the address of the code (see addQrButtons())
        if (item.qr) {
            link.dataset.mmQr = item.qr;
        }
        // Key for the usage statistics (see reportClicks())
        if (item.k) {
            link.dataset.mmK = item.k;
        }
        if (item.icon) {
            const icon = document.createElement('i');
            icon.className = item.icon;
            icon.setAttribute('aria-hidden', 'true');
            link.append(icon);
        }
        const text = document.createElement('span');
        text.textContent = item.title;
        link.append(text);
        element.append(link);
        if (item.icon_only && item.icon) {
            iconOnly(element, link, text, item.title, item.description);
        }
        return element;
    }

    /**
     * Option "Icon only" of a link or section in the header or footer: the name is hidden from the eye but
     * still read by screen readers (menumanager.css, class "mm-icon-only"), and shown as tooltip
     * ($description after it).
     */
    function iconOnly(element, control, text, name, description) {
        element.classList.add('mm-icon-only');
        text.classList.add('mm-icon-only-name');
        control.title = description ? name + ' – ' + description : name;
    }

    /**
     * A section of the main menu in the footer: its button (icon and name as in GLPI's menu) opens
     * a copy of its entries upwards. A section without entries of its own (a single link) is a link.
     */
    function footerSection(element, item, header) {
        const icon = document.querySelector('ul.navbar-nav i.' + CSS.escape(item.class));
        const source = icon ? icon.closest('li.nav-item') : null;
        const toggle = source ? source.querySelector(':scope > .nav-link') : null;
        if (!toggle) {
            return null;
        }
        const label = (toggle.querySelector('.menu-label') || toggle).textContent.replace(/\s+/g, ' ').trim();
        // The icon of the section without the classes of the plugin (they would hide it again)
        const sectionIcon = document.createElement('i');
        sectionIcon.className = Array.from(icon.classList).filter((name) => !name.startsWith('mm-')).join(' ');
        sectionIcon.setAttribute('aria-hidden', 'true');
        const text = document.createElement('span');
        text.textContent = label;
        const links = menuCopies(source);
        // "Icon only" needs an icon (an own section may have none: nothing would be left)
        const iconOnlyHere = !!item.icon_only && sectionIcon.className !== '';
        if (links.length === 0) {
            // A section whose entries are all hidden here (GLPI's toggle is a button without an
            // address): left out, instead of a link that leads nowhere
            if (!toggle.getAttribute('href')) {
                return null;
            }
            const link = document.createElement('a');
            link.className = 'mm-footer-link';
            link.href = toggle.getAttribute('href') || '#';
            link.append(sectionIcon, text);
            element.append(link);
            if (iconOnlyHere) {
                iconOnly(element, link, text, label, '');
            }
            return element;
        }
        // In the footer opening upwards, in the header downwards
        element.className = (header ? 'dropdown' : 'dropup') + ' mm-footer-section';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'mm-footer-link dropdown-toggle';
        button.setAttribute('data-bs-toggle', 'dropdown');
        button.setAttribute('aria-expanded', 'false');
        // In the header of narrow windows the list scrolls sideways: "fixed" keeps the menu out of it
        if (header) {
            button.setAttribute('data-bs-popper-config', '{"strategy":"fixed"}');
        }
        button.append(sectionIcon, text);
        const menu = document.createElement('div');
        menu.className = 'dropdown-menu mm-footer-menu';
        menu.append(...links);
        element.append(button, menu);
        if (iconOnlyHere) {
            iconOnly(element, button, text, label, '');
        }
        return element;
    }

    /**
     * Copies of the entries of a section of GLPI's menu (list item $source) for another menu (footer,
     * header, user menu): not the entries hidden in GLPI's menu (icon class "mm-hidden", e.g. the
     * hidden entry of the current page), without GLPI's ids (they must stay unique). Separators come
     * along as they are (no link, drawn by menumanager.css).
     */
    function menuCopies(source) {
        return Array.from(source.querySelectorAll('.dropdown-menu a.dropdown-item'))
            .filter((link) => !link.classList.contains('mm-hidden') && !link.querySelector(':scope > i.mm-hidden'))
            .map((link) => {
                const copy = link.cloneNode(true);
                copy.removeAttribute('id');
                return copy;
            });
    }

    /**
     * Sections of the main menu shown in the user menu (option "Show in the user menu", icon class
     * "mm-usermenu-only", see MenuRenderer::USERMENU_CLASS): a line, the name of the section as a
     * heading and a copy of its entries at the end of every copy of the user menu (GLPI has one for
     * narrow and one for wide windows). The section stays hidden in the main menu (menumanager.css).
     */
    function addUserMenuSections() {
        const sections = Array.from(document.querySelectorAll('ul.navbar-nav i.mm-usermenu-only'))
            .map((icon) => icon.closest('li.nav-item'))
            .filter((item) => item && !item.closest('.user-menu'));
        if (sections.length === 0) {
            return;
        }
        document.querySelectorAll('.user-menu .dropdown-menu-end').forEach((menu) => {
            if (menu.dataset.mmSections) {
                return;
            }
            menu.dataset.mmSections = '1';
            sections.forEach((item) => {
                const toggle = item.querySelector(':scope > .nav-link');
                const label = toggle ? (toggle.querySelector('.menu-label') || toggle).textContent.replace(/\s+/g, ' ').trim() : '';
                const divider = document.createElement('div');
                divider.className = 'dropdown-divider';
                const heading = document.createElement('h6');
                heading.className = 'dropdown-header mm-usermenu-section-head';
                heading.textContent = label;
                menu.append(divider, heading, ...menuCopies(item));
            });
        });
    }

    /**
     * The user menu in the window: GLPI's header stays at the top while the page scrolls, so a user
     * menu longer than the window (e.g. with sections of the main menu, see addUserMenuSections())
     * could not be scrolled to its end – the wheel moved the page behind it. When it is opened (and
     * when the window changes), a menu that does not fit gets the height up to the bottom of the
     * window and scrolls itself ("mm-usermenu-scroll"; its sub-menus of profiles and entities then
     * open inside it, as in narrow windows, see menumanager.css).
     */
    function fitUserMenu() {
        const fit = (menu) => {
            menu.classList.remove('mm-usermenu-scroll');
            menu.style.maxHeight = '';
            if (!menu.classList.contains('show')) {
                return;
            }
            // Room from the top of the menu to the bottom of the window, with a small gap
            const room = Math.floor(window.innerHeight - menu.getBoundingClientRect().top - 8);
            if (room > 120 && menu.scrollHeight > room) {
                menu.style.maxHeight = room + 'px';
                menu.classList.add('mm-usermenu-scroll');
            }
        };
        // Only the menu itself (the list right in the user menu's dropdown), not its sub-menus (not by
        // ".dropdown-menu-end": that class is taken away while it opens to the right, see below)
        const userMenuOf = (target) => (target instanceof Element && target.closest('.user-menu') && !target.closest('.dropdown-menu')
            ? target.closest('.dropdown').querySelector(':scope > .dropdown-menu') : null);
        // The user menu in the left half of the header: it slides in from the left (GLPI's animation
        // comes from the right, which suits a menu at the right edge only). Checked each time it
        // opens, so it also holds after the header was rearranged or the window resized
        document.addEventListener('show.bs.dropdown', (event) => {
            const header = event.target instanceof Element ? event.target.closest('.mm-header') : null;
            const part = header && userMenuOf(event.target) ? event.target.closest('.mm-header-usermenu') : null;
            if (part) {
                const box = part.getBoundingClientRect();
                const bar = header.getBoundingClientRect();
                const start = box.left + box.width / 2 < bar.left + bar.width / 2;
                part.classList.toggle('mm-usermenu-start', start);
                // Bootstrap places the list by its class, read right after this event: without
                // "dropdown-menu-end" it is aligned to the left edge of the button and opens to the
                // right (its little arrow goes to the left with it); put back in the right half
                const menu = userMenuOf(event.target);
                if (menu && (start || menu.dataset.mmEnd === '1')) {
                    menu.classList.toggle('dropdown-menu-end', !start);
                    menu.dataset.mmEnd = '1';
                }
            }
        });
        document.addEventListener('shown.bs.dropdown', (event) => {
            const menu = userMenuOf(event.target);
            if (menu) {
                fit(menu);
            }
        });
        window.addEventListener('resize', () => document.querySelectorAll('.user-menu > .dropdown > .dropdown-menu.show').forEach(fit));
    }

    /**
     * Steady menus when changing pages (Chromium 126+, cross-document view transitions; see
     * "@view-transition" in menumanager.css): GLPI loads the scripts of plugins at the end of the
     * page, so the extra menu, the header and the footer are built only after the browser has
     * painted the new page – and GLPI streams its pages, so the first paint may even be an empty
     * page without GLPI's menu and its logo. When a link leads to the next page, the old page
     * gives its menus and bars a name ("pageswap" comes just before the browser takes its
     * snapshot); the browser keeps showing their snapshot over the new page until that page has
     * built its own (class "mm-page-ready" on <html>, set by init()), at most 2 s
     * (menumanager.css). The rest of the page is not part of the transition: it appears as usual.
     * Names only here and only for this moment: an element with a view-transition-name is a
     * stacking context of its own, which could change how GLPI's dropdowns overlap the page.
     * Without support (Firefox, older browsers) there is no "pageswap" with a transition and
     * nothing changes.
     */
    function holdMenusAcrossPages() {
        window.addEventListener('pageswap', (event) => {
            if (!event.viewTransition) {
                return;
            }
            // Name => element; only what is visible in the window (an element outside, or the
            // closed extra menu of narrow windows, would only cost a snapshot)
            const parts = {
                'mm-sidebar': document.querySelector('body.vertical-layout aside.sidebar'),
                'mm-panel': document.getElementById('mm-side-panel'),
                'mm-header': document.querySelector('.mm-header'),
                'mm-footer': document.querySelector('.mm-footer'),
            };
            Object.entries(parts).forEach(([name, element]) => {
                if (!element) {
                    return;
                }
                const style = window.getComputedStyle(element);
                const box = element.getBoundingClientRect();
                const visible = style.visibility === 'visible' && box.width > 0 && box.height > 0
                    && box.bottom > 0 && box.top < window.innerHeight && box.right > 0 && box.left < window.innerWidth;
                // The footer only while it stays at the bottom of the window ("fixed" = sticky):
                // in the flow of the page its snapshot would stand where the old page had it,
                // in the middle of the new one
                const steady = name !== 'mm-footer' || ['sticky', 'fixed'].includes(style.position);
                if (visible && steady) {
                    element.style.viewTransitionName = name;
                }
            });
        });
        // Back to this page from the browser's back/forward cache: the names go again
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                document.querySelectorAll('[style*="view-transition-name"]').forEach((element) => element.style.removeProperty('view-transition-name'));
            }
        });
    }

    holdMenusAcrossPages();

    /**
     * The renewed key of a bought licence, fetched by the browser (meta "menumanager-renew": only for
     * administrators who may enter licences, and only while the GLPI server could not ask
     * developer-labs.com for some days, see LicenceRenewal). Asks developer-labs.com (CORS, without
     * cookies) at most once a day per browser and hands its answer to the plugin, which checks a new
     * key itself before it takes it. Licensee and key go only in the bodies of the requests, never in
     * an address. Errors change nothing: the server or the next day tries again.
     */
    function renewLicence() {
        const meta = document.querySelector('meta[name="menumanager-renew"]');
        if (!meta || !window.fetch) {
            return;
        }
        let renew = null;
        try {
            renew = JSON.parse(meta.content);
        } catch (error) {
            return;
        }
        if (!renew || !renew.url || !renew.route) {
            return;
        }
        // Once a day per browser (the day of the browser; without storage, e.g. blocked: on every
        // page until the plugin has an answer – then the meta tag is not sent any more)
        const today = new Date().toISOString().slice(0, 10);
        try {
            if (window.localStorage.getItem('menumanager.renewAsked') === today) {
                return;
            }
            window.localStorage.setItem('menumanager.renewAsked', today);
        } catch (error) {
            // Asked anyway
        }
        window.fetch(renew.url, {
            method: 'POST',
            mode: 'cors',
            credentials: 'omit',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({name: renew.name, key: renew.key}),
        })
            .then((response) => response.json())
            .then((answer) => {
                // Only the answers the plugin acts on (not "rate" or "invalid")
                if (!answer || !['renewed', 'current', 'unknown'].includes(answer.status)) {
                    return null;
                }
                const headers = {'X-Requested-With': 'XMLHttpRequest'};
                const token = document.querySelector('meta[property="glpi:csrf_token"]');
                if (token && token.content) {
                    headers['X-Glpi-Csrf-Token'] = token.content;
                }
                return window.fetch(renew.route, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: headers,
                    body: new URLSearchParams({status: answer.status, key: answer.key || '', name: answer.name || ''}),
                });
            })
            .catch(() => {
                // Not reached (offline, blocked): tried again the next day
            });
    }

    function init() {
        // The user menu first: its entries are built anew there (with their colours)
        applyUserMenu();
        applyColors();
        applyExtras();
        listenShortcuts();
        listenTextLinks();
        listenQrButtons();
        fitUserMenu();
        openInNewTab();
        disableSeparators();
        loadCounts();
        reportClicks();
        renewLicence();
        addEditorLink();
        showViewHint();
        // Last: the footer, the header and the user menu copy the links prepared above
        buildFooter();
        buildHeader();
        watchAutoHideEdges();
        addUserMenuSections();
        instantFold();
        // After all copies of the links are made
        addQrButtons();
        // Everything of the plugin is built: the snapshots of the last page's menus can go
        // (holdMenusAcrossPages(), menumanager.css)
        document.documentElement.classList.add('mm-page-ready');
    }

    /**
     * "Collapse menu" of GLPI at once. GLPI's own function (switchFoldMenu() of its common.js) first
     * asks the server to store the new state and changes the page only when the answer is there –
     * and the server answers a request of the page only after the ones before it (PHP keeps the
     * session locked while it works on one), so right after a page was loaded, with the numbers of
     * results, the favorites star and other requests still running, the menu often folded a second
     * or more after the click (measured up to 1.8 s), and the extra menu with it ("Collapse and expand
     * the menus together" follows GLPI's menu). Here the page changes first, exactly as GLPI does it
     * after a successful answer, and the same request is sent afterwards; should it fail, the menu goes
     * back to the state stored. GLPI calls the function by its name, so replacing it is enough.
     */
    function instantFold() {
        const glpiFold = window.switchFoldMenu;
        const $ = window.jQuery;
        if (typeof glpiFold !== 'function' || glpiFold.mmInstant || typeof $ !== 'function') {
            return;
        }
        // GLPI's changes of the page (as in its switchFoldMenu() after the answer)
        const toggle = () => {
            $('body').toggleClass('navbar-collapsed');
            const folded = $('body').hasClass('navbar-collapsed');
            $('#navbar-menu li.dropdown').toggleClass('dropend');
            $('#navbar-menu .dropdown-menu.animate__animated').toggleClass('animate__animated');
            if (folded) {
                $('#navbar-menu .dropdown-menu, #navbar-menu .nav-link').removeClass('show');
            } else if ($('#navbar-menu .nav-link.show').length === 0) {
                $('#navbar-menu .nav-link.active + .dropdown-menu').addClass('show');
            }
        };
        const instant = function () {
            toggle();
            // (jQuery, as GLPI: its ajaxSetup adds the CSRF token of the page)
            $.ajax({url: rootDoc() + '/ajax/switchfoldmenu.php', type: 'POST', dataType: 'json'})
                .done((answer) => {
                    if (!answer || answer.success !== true) {
                        toggle();
                    }
                })
                .fail(() => toggle());
        };
        instant.mmInstant = true;
        window.switchFoldMenu = instant;
    }

    // As early as possible (GLPI's scripts come before the ones of plugins), and again when the page
    // is ready, in case GLPI's function came later
    instantFold();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
