/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Star "Add to my favorites" next to the breadcrumbs: adds the current page – with its filters and
 * the icon of its menu entry – to the user's favorites (shown at the top of the menu), or removes it again
 * (Controller\FavoriteController). Only loaded for users with the right "Own menu" (setup.php).
 * After a change the page is reloaded, so the menu shows it. The pages of the group "Frequently
 * visited" below the favorites (see Frequent) get a star each that takes them into the favorites.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */
(function () {
    'use strict';

    const rootDoc = (window.CFG_GLPI && window.CFG_GLPI.root_doc) || '';
    const endpoint = rootDoc + '/plugins/menumanager/favorite';

    /** Address of the current page without the path of GLPI, e.g. "/front/ticket.php?is_deleted=0". */
    function currentPage() {
        let path = window.location.pathname;
        if (rootDoc !== '' && path.startsWith(rootDoc)) {
            path = path.substring(rootDoc.length);
        }
        return path + window.location.search;
    }

    /**
     * Name of the object a page shows (e.g. the title of a ticket), or '': on pages of one object
     * (address with "id=" a number) GLPI's title is "<type> - <name> - ID <number> - GLPI".
     */
    function objectName() {
        const id = Number(new URLSearchParams(window.location.search).get('id'));
        if (!(id > 0)) {
            return '';
        }
        const parts = document.title.split(' - ');
        // Without " - GLPI" at the end and the part "ID 12" (or just the number)
        if (parts.length > 0 && parts[parts.length - 1].trim() === 'GLPI') {
            parts.pop();
        }
        // ^(ID\s*)?<id>$ = "ID 12", "ID12" or "12" (the id of the object)
        if (parts.length > 0 && new RegExp('^(ID\\s*)?' + id + '$', 'i').test(parts[parts.length - 1].trim())) {
            parts.pop();
        }
        // The first part is the type ("Ticket"); the rest is the name (it may contain " - " itself)
        return parts.length >= 2 ? parts.slice(1).join(' - ').trim() : '';
    }

    /**
     * Name proposed for the menu: the name of the object of the page (e.g. of a ticket), else the
     * current entry of the breadcrumbs, else the title of the page.
     */
    function proposedName() {
        const name = objectName();
        if (name !== '') {
            return name;
        }
        const here = document.querySelector('.breadcrumb a.here');
        const text = here ? here.textContent.trim() : '';
        // GLPI's titles end with " - GLPI"
        return text !== '' ? text : document.title.replace(/\s+-\s+GLPI$/, '').trim();
    }

    /**
     * Icon of the menu entry of the current page: the highlighted entry of the menu (with the icon of
     * the layout), else the current entry of the breadcrumbs; '' = default icon of own links.
     * The classes of the plugin ("mm-...") are removed (the server sanitizes the value too).
     */
    function currentIcon() {
        // Links only: the profile choice of the user menu has an "active" item too (a button).
        // In the simplified interface the current page is often a single link of the menu
        // ("a.nav-link" in an active "li.nav-item") and there are no breadcrumbs.
        const icon = document.querySelector('.navbar-nav a.dropdown-item.active[href] > i')
            || document.querySelector('.breadcrumb a.here > i')
            || document.querySelector('ul.navbar-nav[id^="menu_"] > li.nav-item.active > a.nav-link[href] > i');
        if (!icon) {
            return '';
        }
        return Array.from(icon.classList).filter((name) => !name.startsWith('mm-')).join(' ');
    }

    /** Headers of GLPI's AJAX requests: GLPI 11 checks the CSRF token of the page (GLPI 12 the origin). */
    function headers() {
        const result = {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'};
        const token = document.querySelector('meta[property="glpi:csrf_token"]');
        if (token && token.content) {
            result['X-Glpi-Csrf-Token'] = token.content;
        }
        return result;
    }

    /** Where the star goes: after the breadcrumbs, or – simplified interface without them – before the user menu. */
    function place(button) {
        // Breadcrumbs moved into the header (menumanager.js), or GLPI's top bar hidden without them
        const moved = document.querySelector('.mm-header-breadcrumbs nav');
        if (moved) {
            moved.after(button);
            return true;
        }
        const headerUser = document.querySelector('.mm-hide-glpi-header .mm-header-usermenu');
        if (headerUser) {
            headerUser.prepend(button);
            return true;
        }
        const breadcrumbs = document.querySelector('header nav ol.breadcrumb, .secondary-bar nav ol.breadcrumb');
        if (breadcrumbs && breadcrumbs.closest('nav')) {
            breadcrumbs.closest('nav').after(button);
            return true;
        }
        const user = document.querySelector('header .header-container > .ms-md-4');
        if (user) {
            user.before(button);
            return true;
        }
        // The user menu moved into the header (also without hiding GLPI's top bar, e.g. in GLPI's
        // horizontal layout, where it is no longer in GLPI's bar): the star before it there
        const movedUser = document.querySelector('.mm-header-usermenu');
        if (movedUser) {
            movedUser.prepend(button);
            return true;
        }
        return false;
    }

    function init() {
        const page = currentPage();
        window.fetch(endpoint + '?page=' + encodeURIComponent(page), {credentials: 'same-origin', headers: headers()})
            .then((response) => (response.ok ? response.json() : null))
            .then((state) => {
                if (!state || !state.allowed) {
                    return;
                }
                const texts = state.texts;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-sm btn-ghost-secondary mm-favorite' + (state.favorite ? ' mm-favorite-on' : '');
                button.title = state.favorite ? texts.remove : texts.add;
                button.setAttribute('aria-label', button.title);
                button.setAttribute('aria-pressed', state.favorite ? 'true' : 'false');
                const icon = document.createElement('i');
                icon.className = state.favorite ? 'ti ti-star-filled' : 'ti ti-star';
                icon.setAttribute('aria-hidden', 'true');
                button.append(icon);
                const send = (body) => {
                    button.disabled = true;
                    window.fetch(endpoint, {method: 'POST', credentials: 'same-origin', headers: headers(), body: body})
                        .then((response) => {
                            if (!response.ok) {
                                // {"error": "limit"}: no room for another page in the menu
                                return response.json().catch(() => ({})).then((answer) => {
                                    throw new Error(answer && answer.error === 'limit' ? texts.full : texts.failed);
                                });
                            }
                            // The menu is built by GLPI on the server: reload to show the change
                            window.location.reload();
                            return null;
                        })
                        .catch((error) => {
                            button.disabled = false;
                            if (window.MenuManagerDialogs) {
                                window.MenuManagerDialogs.notify(error && error.message === texts.full ? texts.full : texts.failed);
                            }
                        });
                };
                button.addEventListener('click', () => {
                    if (state.favorite) {
                        send(new URLSearchParams({page: page, operation: 'remove'}));
                        return;
                    }
                    // Name in the menu, asked in a dialog of the plugin (dialogs.js, not prompt())
                    if (!window.MenuManagerDialogs) {
                        return;
                    }
                    // With headings in the favorites (groups, made in "My favorites"): also below which one
                    const groups = state.groups || [];
                    if (groups.length > 0) {
                        window.MenuManagerDialogs.form({
                            title: texts.add,
                            fields: [
                                {name: 'name', label: texts.name, value: proposedName(), maxLength: 100},
                                {name: 'group', label: texts.group, type: 'select', options: [{value: '', label: texts.no_group}].concat(groups.map((group) => ({value: group.id, label: group.name})))},
                            ],
                            ok: texts.ok,
                            cancel: texts.cancel,
                        }).then((values) => {
                            if (values !== null) {
                                send(new URLSearchParams({page: page, operation: 'add', name: values.name, icon: currentIcon(), group: values.group}));
                            }
                        });
                        return;
                    }
                    window.MenuManagerDialogs.prompt({title: texts.add, message: texts.name, value: proposedName(), ok: texts.ok, cancel: texts.cancel})
                        .then((name) => {
                            if (name !== null) {
                                send(new URLSearchParams({page: page, operation: 'add', name: name, icon: currentIcon()}));
                            }
                        });
                });
                place(button);
                addFrequentStars(texts);
                // Copies of the menu made later (e.g. a menu built when it opens): their stars then
                document.addEventListener('show.bs.dropdown', () => addFrequentStars(texts));
            })
            .catch(() => {
                // No star (e.g. offline): the page works as before
            });
    }

    /** Address of a link of the menu without the path of GLPI (as the favorites store it). */
    function pageOfLink(link) {
        const url = new URL(link.getAttribute('href') || '', window.location.href);
        let path = url.pathname;
        if (rootDoc !== '' && path.startsWith(rootDoc)) {
            path = path.substring(rootDoc.length);
        }
        return path + url.search;
    }

    /** Name of a link of the menu without its badges (number of results, mark). */
    function nameOfLink(link) {
        const copy = link.cloneNode(true);
        copy.querySelectorAll('.badge').forEach((badge) => badge.remove());
        return (copy.textContent || '').replace(/\s+/g, ' ').trim();
    }

    /**
     * A star after each page of "Frequently visited" in the menus: a click takes the page into the
     * favorites at their end, with its name and icon in the menu (renamed or moved into a group later
     * in "My favorites"), and loads the page again – the menu then shows it among the favorites and
     * no longer in the group. Link and star share a row ("mm-frequent-row"), like the QR code button.
     */
    function addFrequentStars(texts) {
        document.querySelectorAll('a[href] > i.mm-frequent').forEach((icon) => {
            const link = icon.parentElement;
            if (link.closest('.breadcrumb, .mm-quick') || (link.parentElement && link.parentElement.classList.contains('mm-frequent-row'))) {
                return;
            }
            const star = document.createElement('button');
            star.type = 'button';
            star.className = 'mm-frequent-star';
            star.title = texts.add;
            star.setAttribute('aria-label', texts.add + ': ' + nameOfLink(link));
            const starIcon = document.createElement('i');
            starIcon.className = 'ti ti-star';
            starIcon.setAttribute('aria-hidden', 'true');
            star.append(starIcon);
            star.addEventListener('click', (event) => {
                // Not on to the menu (a dropdown stays open until the page loads again)
                event.preventDefault();
                event.stopPropagation();
                star.disabled = true;
                // The icon without the classes of the plugin ("mm-…"; the server cleans it too)
                const iconClasses = Array.from(icon.classList).filter((name) => !name.startsWith('mm-')).join(' ');
                window.fetch(endpoint, {method: 'POST', credentials: 'same-origin', headers: headers(),
                    body: new URLSearchParams({page: pageOfLink(link), operation: 'add', name: nameOfLink(link), icon: iconClasses})})
                    .then((response) => {
                        if (!response.ok) {
                            return response.json().catch(() => ({})).then((answer) => {
                                throw new Error(answer && answer.error === 'limit' ? texts.full : texts.failed);
                            });
                        }
                        window.location.reload();
                        return null;
                    })
                    .catch((error) => {
                        star.disabled = false;
                        if (window.MenuManagerDialogs) {
                            window.MenuManagerDialogs.notify(error && error.message === texts.full ? texts.full : texts.failed);
                        }
                    });
            });
            const row = document.createElement('div');
            row.className = 'mm-frequent-row';
            link.before(row);
            row.append(link, star);
        });
    }

    /**
     * The favorites (with "Frequently visited", a part of them) and "Recently viewed" in the footer
     * bar or the user menu (meta "menumanager-quick", see MenuHook::quickAccess(); personal settings
     * "favorites_place" and "recent_place"): each where the user put it,
     * - "footer": in the footer bar of the layout – the favorites and then "Frequently visited" at its
     *   left end, "Recently viewed" at its right end, the links of the footer between them as arranged
     *   (their alignment applies to the room left). Only offered while the layout has a footer; the
     *   server already sends "usermenu" without one, and a footer that was not built after all
     *   (nothing in it to show) gets the same: the group goes into the user menu,
     * - "usermenu": an expandable entry in GLPI's user menu (remembered open or closed in the browser);
     *   "Frequently visited" in the list of the favorites, below its heading.
     * The links come from their sections in GLPI's menu, which stay there hidden (icon class
     * "mm-quick-only", see MenuHook::placePersonalSections()): their icons keep their classes, so a
     * click counts like one in the menu (see menumanager.js), and the keyboard shortcuts stay. Each
     * group has a small caption ("Favorites", "Frequently visited" or "Recently viewed"; the tooltip
     * names the Menu Manager as the source).
     */
    function addQuickAccess() {
        const meta = document.querySelector('meta[name="menumanager-quick"]');
        let data = null;
        try {
            data = JSON.parse(meta ? meta.content : 'null');
        } catch (error) {
            return;
        }
        // No meta: nothing goes into the footer or the user menu (setup.php)
        if (!data || typeof data !== 'object') {
            return;
        }
        const labels = data.labels || {};
        const groups = [];
        const favorites = data.favorites ? sectionLinks('favorites') : null;
        if (favorites && favorites.links.length + favorites.frequent.length > 0) {
            if (data.favorites === 'usermenu') {
                // One entry: the favorites, then "Frequently visited" below its heading
                const items = favorites.links.concat(favorites.frequent.length > 0 ? [{heading: labels.frequent || ''}].concat(favorites.frequent) : []);
                groups.push({key: 'favorites', place: 'usermenu', icon: 'ti ti-star', caption: labels.favorites || '', items: items});
            } else {
                if (favorites.links.length > 0) {
                    groups.push({key: 'favorites', place: data.favorites, icon: 'ti ti-star', caption: labels.favorites || '', items: favorites.links});
                }
                if (favorites.frequent.length > 0) {
                    groups.push({key: 'frequent', place: data.favorites, icon: 'ti ti-flame', caption: labels.frequent || '', items: favorites.frequent});
                }
            }
        }
        const recent = data.recent ? sectionLinks('recent') : null;
        if (recent && recent.links.length > 0) {
            groups.push({key: 'recent', place: data.recent, icon: 'ti ti-history', caption: labels.recent || '', items: recent.links.filter((item) => !item.heading)});
        }
        const footer = document.querySelector('nav.mm-footer');
        groups.forEach((group) => {
            if (group.place === 'footer' && footer) {
                addToFooter(footer, group, data.origin || '');
            } else if (group.place === 'footer' || group.place === 'usermenu') {
                addToUserMenu(group, data.origin || '');
            }
        });
    }

    /**
     * The links of a personal section of GLPI's menu ("favorites" or "recent", icon class
     * "mm-quick-<key>"), each as {name, url, icon, target}: "links" the ones chosen by the user (the
     * favorites, or the recently viewed objects), with the named separators of the favorites as
     * {heading}; "frequent" the pages of the group "Frequently visited" (icon class "mm-frequent",
     * see Frequent), without its heading. Not the entries hidden in the menu. Null without the section.
     */
    function sectionLinks(key) {
        const icon = Array.from(document.querySelectorAll('ul.navbar-nav > li.nav-item > .nav-link > i.mm-quick-' + key))
            .find((candidate) => !candidate.closest('.user-menu, .mm-side-panel'));
        const section = icon ? icon.closest('li.nav-item') : null;
        if (!section) {
            return null;
        }
        const result = {links: [], frequent: []};
        section.querySelectorAll('.dropdown-menu .dropdown-item').forEach((link) => {
            const mark = link.querySelector(':scope > i');
            if (!mark || mark.classList.contains('mm-hidden') || link.classList.contains('mm-hidden')) {
                return;
            }
            if (mark.classList.contains('mm-separator')) {
                // A named separator of the favorites: a heading in the user menu (lines are left out;
                // the heading of "Frequently visited" is made by addQuickAccess())
                if (mark.classList.contains('mm-separator-heading') && !mark.classList.contains('mm-frequent-heading')) {
                    result.links.push({heading: nameOfLink(link)});
                }
                return;
            }
            const href = link.getAttribute('href');
            if (!href) {
                return;
            }
            const item = {name: nameOfLink(link), url: href, icon: mark.className, target: link.getAttribute('target') || ''};
            (mark.classList.contains('mm-frequent') ? result.frequent : result.links).push(item);
        });
        // Headings with nothing after them (e.g. a group whose links are all hidden) are left out
        result.links = result.links.filter((item, index, all) => !item.heading || (all[index + 1] && !all[index + 1].heading));
        return result;
    }

    /** A link of a group: icon and name (the name also as tooltip, as the footer may show icons only). */
    function quickLink(item, className) {
        const link = document.createElement('a');
        link.href = item.url;
        link.className = className;
        link.title = item.name;
        // (links opening in a new tab, as in the menu)
        if (item.target) {
            link.target = item.target;
            link.rel = 'noopener noreferrer';
        }
        const icon = document.createElement('i');
        icon.className = item.icon;
        icon.setAttribute('aria-hidden', 'true');
        const name = document.createElement('span');
        name.textContent = item.name;
        link.append(icon, name);
        return link;
    }

    /**
     * A group in the footer bar ($bar): the favorites and "Frequently visited" before its links (left
     * end), "Recently viewed" after them (right end); a tiny caption above the links of the group.
     */
    function addToFooter(bar, group, origin) {
        const box = document.createElement('div');
        box.className = 'mm-quick mm-footer-quick mm-footer-quick-' + group.key;
        box.title = origin;
        const caption = document.createElement('div');
        caption.className = 'mm-quick-caption';
        const mark = document.createElement('i');
        mark.className = group.icon + ' me-1';
        mark.setAttribute('aria-hidden', 'true');
        caption.append(mark, document.createTextNode(group.caption));
        const row = document.createElement('div');
        row.className = 'mm-quick-items';
        row.setAttribute('role', 'group');
        row.setAttribute('aria-label', group.caption);
        // (headings only in the user menu: a row of the footer has no room for them)
        group.items.filter((item) => !item.heading).forEach((item) => row.append(quickLink(item, 'mm-quick-link')));
        box.append(caption, row);
        if (group.key === 'recent') {
            bar.append(box);
        } else {
            // The favorites first, "Frequently visited" right after them; the last of them takes the
            // room after it (menumanager.css)
            const before = bar.querySelector(':scope > .mm-footer-quick-left-end');
            if (before) {
                before.classList.remove('mm-footer-quick-left-end');
                before.after(box);
            } else {
                bar.prepend(box);
            }
            box.classList.add('mm-footer-quick-left-end');
        }
        document.body.classList.add('mm-has-footer-quick');
        fitFooterGroups(bar);
    }

    /**
     * The groups with their names only while everything fits into one row of the footer: otherwise
     * (class "mm-quick-compact") only their icons, the name as tooltip – checked again when the
     * footer changes its width. Wrapping into further rows only if even that does not fit.
     */
    function fitFooterGroups(bar) {
        const fit = () => {
            bar.classList.remove('mm-quick-compact');
            // In one row: every child starts in the row of the first one (a wrapped one lies lower)
            const children = Array.from(bar.children).filter((child) => child.getClientRects().length > 0);
            const top = children.length > 0 ? children[0].getBoundingClientRect().top : 0;
            const wrapped = children.some((child) => child.getBoundingClientRect().top > top + child.getBoundingClientRect().height / 2);
            bar.classList.toggle('mm-quick-compact', wrapped);
        };
        if (bar.dataset.mmQuickFit) {
            fit();
            return;
        }
        bar.dataset.mmQuickFit = '1';
        fit();
        // (the width of the footer, not its height: the height changes with the class). Once the
        // width has settled: while a menu folds or slides out the footer changes its width in every
        // frame, and measuring each time made the browser lay out the page again and again
        let width = bar.clientWidth;
        let timer = 0;
        if (window.ResizeObserver) {
            new ResizeObserver((entries) => {
                const box = entries[0] && entries[0].contentRect;
                const now = box ? Math.round(box.width) : bar.clientWidth;
                if (now !== width) {
                    width = now;
                    window.clearTimeout(timer);
                    timer = window.setTimeout(fit, 120);
                }
            }).observe(bar);
        }
        // The fonts and icons may come later and change the widths
        window.addEventListener('load', fit);
    }

    /** Whether an expandable group of the user menu is open (remembered in the browser; closed without). */
    function userMenuGroupOpen(key, open) {
        const storageKey = 'menumanager-usermenu-' + key;
        try {
            if (open === undefined) {
                return window.localStorage.getItem(storageKey) === '1';
            }
            window.localStorage.setItem(storageKey, open ? '1' : '0');
        } catch (error) {
            // Not stored (private mode, storage blocked): it opens closed next time
        }
        return !!open;
    }

    /**
     * A group in GLPI's user menu (each copy of it, e.g. the one moved into the header): an entry with
     * the mark of the group and a chevron that opens or closes its links below it. The click does not
     * close the user menu (Bootstrap closes a dropdown on any click inside it otherwise).
     */
    function addToUserMenu(group, origin) {
        document.querySelectorAll('.user-menu .dropdown-menu-end').forEach((menu, index) => {
            if (menu.querySelector('.mm-usermenu-quick-' + group.key)) {
                return;
            }
            const id = 'mm-usermenu-quick-' + group.key + '-' + index;
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'dropdown-item mm-quick mm-usermenu-quick mm-usermenu-quick-' + group.key;
            toggle.title = origin;
            toggle.setAttribute('aria-controls', id);
            const mark = document.createElement('i');
            mark.className = group.icon + ' me-2';
            mark.setAttribute('aria-hidden', 'true');
            const name = document.createElement('span');
            name.textContent = group.caption;
            const chevron = document.createElement('i');
            chevron.className = 'ti ti-chevron-down ms-auto mm-usermenu-quick-chevron';
            chevron.setAttribute('aria-hidden', 'true');
            toggle.append(mark, name, chevron);
            const list = document.createElement('div');
            list.id = id;
            list.className = 'mm-quick mm-usermenu-quick-list';
            group.items.forEach((item) => {
                if (item.heading !== undefined) {
                    const heading = document.createElement('h6');
                    heading.className = 'dropdown-header';
                    heading.textContent = item.heading;
                    list.append(heading);
                } else {
                    list.append(quickLink(item, 'dropdown-item mm-quick-link'));
                }
            });
            const show = (open) => {
                list.hidden = !open;
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            };
            show(userMenuGroupOpen(group.key));
            toggle.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                show(userMenuGroupOpen(group.key, list.hidden));
            });
            const divider = document.createElement('div');
            divider.className = 'dropdown-divider';
            menu.append(divider, toggle, list);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', addQuickAccess);
    } else {
        addQuickAccess();
    }

    if (!window.fetch) {
        return;
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
