/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Browser test of the editor (run by tests/ui/run.sh, appended to the rendered editor page):
 * clicks through the editor like a user (buttons, dialog, drag and drop, saving) and writes the
 * results as JSON into <pre id="ui-result">, which run.sh reads.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */
window.addEventListener('load', () => window.setTimeout(async () => {
    const results = [];
    const check = (label, ok, extra) => results.push({label, ok: !!ok, extra: extra === undefined ? '' : String(extra)});
    // Progress readable from outside (debugging a run that does not finish): the last check in
    // <pre id="ui-progress">, which run.sh shows if no result arrives
    window.mmUiResults = results;
    // Parts are shown and hidden at once during the test (checks read the state right after a click);
    // the gentle showing itself is checked on its own with the bar of "Multiple selection"
    document.documentElement.classList.add('mm-no-motion');
    const progress = document.createElement('pre');
    progress.id = 'ui-progress';
    progress.hidden = true;
    document.body.append(progress);
    const reportProgress = () => {
        progress.textContent = results.length + ': ' + (results.length > 0 ? results[results.length - 1].label : '');
    };
    const pushResult = results.push.bind(results);
    results.push = (...items) => {
        const length = pushResult(...items);
        reportProgress();
        return length;
    };
    // Waits are generous: the fade animation of Bootstrap's dialog takes longer in headless
    // Chromium than in a normal browser, and Bootstrap ignores closing while it runs.
    const wait = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));
    const $ = (selector, root) => (root || document).querySelector(selector);
    const $$ = (selector, root) => Array.from((root || document).querySelectorAll(selector));
    const sectorNames = () => $$('#mm-sectors > .mm-sector > .mm-sector-head .mm-name').map((el) => el.textContent);
    const sector = (index) => $$('#mm-sectors > .mm-sector')[index];
    const sectors_of_dom = () => $$('#mm-sectors > .mm-sector');
    const entryNames = (index) => $$('.mm-entry > .mm-name', sector(index)).map((el) => el.textContent);
    const tool = (item, title) => $$(':scope > .mm-tools button, :scope > .mm-sector-head > .mm-tools button', item).find((b) => b.title === title);
    const texts = JSON.parse($('#mm-data').textContent).i18n;
    const isVisibleElement = (element) => !!element && element.offsetParent !== null;
    // Text of a message without its link "More in the help" (see editor.js helpLink())
    const messageText = (box) => Array.from(box ? box.childNodes : []).filter((node) => !(node instanceof Element && node.classList.contains('mm-message-help'))).map((node) => node.textContent).join('').trim();
    // Name of a node as the editor shows it (own name for the language, own name, GLPI's)
    const nameOf = (node) => (node.labels && Object.values(node.labels)[0]) || node.label || node.title || node.id;
    // Dialogs of the plugin (dialogs.js): the open one, its message, and answering it
    const openDialogBox = () => $('.modal.show[data-mm-dialog]');
    // Messages about a field stand right below it (see fieldError() in editor.js)
    const fieldMessage = () => $('#mm-dialog .mm-field-error') || $('#mm-f-error:not(.d-none)');
    const settingsMessage = () => $('#mm-settings .mm-field-error') || $('#mm-settings-error:not(.d-none)');
    const dialogMessage = () => (openDialogBox() ? $('.modal-body p', openDialogBox()).textContent : '');
    const answer = async (ok, value) => {
        await wait(600);
        const box = openDialogBox();
        if (!box) {
            return false;
        }
        if (value !== undefined) {
            $('input', box).value = value;
        }
        $('[data-mm-answer="' + (ok ? 'ok' : 'cancel') + '"]', box).click();
        await wait(600);
        return true;
    };
    // Answers all dialogs that come up one after the other (e.g. confirmation, then "discard changes?")
    const answerAll = async (ok) => {
        let count = 0;
        while (await answer(ok)) {
            count++;
        }
        return count;
    };

    try {
        const before = sectorNames();
        check('sections rendered', before.length > 3, before.join(','));
        check('first section cannot move up', tool(sector(0), texts.move_up).disabled);
        check('"Multiple selection": a tick box with its name at the start of the toolbar (the title "Menu" for screen readers only), the settings next to the choice of the layout', $('#mm-select-mode').type === 'checkbox' && !!$('#mm-select-mode').closest('label.mm-select-mode')
            && $('#mm-form .card-title').classList.contains('visually-hidden')
            && $('#mm-settings-open').closest('form') === $('#mm-scope').closest('form'));
        check('user menu collapsed when the editor is opened (changed less often)', !$('#mm-usermenu') || $('#mm-usermenu').classList.contains('mm-is-collapsed'));

        // Undo keeps 100 steps (HISTORY_LIMIT in editor.js): after more changes the oldest kept step
        // is not the saved menu any more and must count as unsaved; one step on ("Redo") the menu is
        // as saved again. 102 changes: one entry hidden and shown in turn (the saved state is the
        // state after every second change).
        const limitRow = $$('.mm-entry', sector(1)).find((item) => tool(item, texts.hide) || tool(item, texts.show));
        if (limitRow && !JSON.parse($('#mm-data').textContent).readonly && $('#mm-unsaved-top').classList.contains('d-none')) {
            const limitName = $('.mm-name', limitRow).textContent;
            const limitHidden = () => $$('.mm-entry', sector(1)).find((item) => $('.mm-name', item).textContent === limitName).classList.contains('mm-is-hidden');
            const hiddenAtStart = limitHidden();
            for (let change = 0; change < 102; change++) {
                const row = $$('.mm-entry', sector(1)).find((item) => $('.mm-name', item).textContent === limitName);
                tool(row, limitHidden() ? texts.show : texts.hide).click();
            }
            await wait(200);
            let undos = 0;
            while (!$('#mm-undo').disabled && undos < 200) {
                $('#mm-undo').click();
                undos++;
            }
            await wait(200);
            const unsavedAtOldest = !$('#mm-unsaved-top').classList.contains('d-none');
            check('undo beyond 100 changes: the oldest kept step counts as unsaved', undos === 99 && unsavedAtOldest && limitHidden() !== hiddenAtStart, undos + ' / ' + unsavedAtOldest);
            $('#mm-redo').click();
            await wait(200);
            check('… one step on, as saved again: no hint about unsaved changes', limitHidden() === hiddenAtStart && $('#mm-unsaved-top').classList.contains('d-none'));
        }

        // "Back to the top": hidden at the top of the page, shown when scrolled down, scrolls back up
        {
            const topButton = $('#mm-to-top');
            // (offsetParent is null for fixed elements: shown = has a box)
            const isVisibleElement = (element) => !!element && element.getClientRects().length > 0;
            // Room to scroll (the sections may still be short here)
            const spacer = document.createElement('div');
            spacer.style.height = '3000px';
            $('#mm-editor').after(spacer);
            // The element that scrolls the page (GLPI may scroll an inner container), as editor.js finds it
            let scroller = document.scrollingElement || document.documentElement;
            for (let node = $('#mm-editor').parentElement; node && node !== document.body; node = node.parentElement) {
                if (['auto', 'scroll'].includes(getComputedStyle(node).overflowY) && node.scrollHeight > node.clientHeight) {
                    scroller = node;
                    break;
                }
            }
            check('"Back to the top": hidden at the top of the page', !!topButton && !isVisibleElement(topButton));
            // Jumps instead of smooth scrolling (which does not run in headless Chromium)
            scroller.style.scrollBehavior = 'auto';
            scroller.scrollTop = scroller.scrollHeight;
            document.dispatchEvent(new Event('scroll'));
            const shownDown = isVisibleElement(topButton) && getComputedStyle(topButton).position === 'fixed';
            // Smooth scrolling does not run in headless Chromium: the request is checked
            const asked = [];
            const realScrollTo = scroller.scrollTo;
            scroller.scrollTo = (options) => asked.push(options);
            topButton.click();
            scroller.scrollTo = realScrollTo;
            check('… shown when scrolled down (fixed in the window), scrolls back to the top, the cursor in the search', shownDown && asked.length === 1 && asked[0].top === 0
                && document.activeElement === $('#mm-search'), shownDown + ' / ' + scroller.scrollTop + ' / ' + (document.activeElement && document.activeElement.id) + ' / ' + JSON.stringify(asked));
            scroller.scrollTop = 0;
            document.dispatchEvent(new Event('scroll'));
            check('… hidden again at the top', !isVisibleElement(topButton));
            spacer.remove();
            scroller.style.scrollBehavior = '';
        }

        // Entries of plugins: badge with the name of the plugin, filter next to the search
        const pluginData = JSON.parse($('#mm-data').textContent);
        const pluginNames = pluginData.plugins.names;
        const badgePrefix = texts.badge_plugin.split('%s')[0];
        const pluginBadges = () => $$('#mm-sectors .mm-entry:not(.d-none) .badge').filter((b) => b.textContent.startsWith(badgePrefix));
        const shownEntries = () => $$('#mm-sectors .mm-entry:not(.d-none)');
        const allShown = shownEntries().length;
        check('plugins: badge with the name of the plugin at its entries', pluginBadges().length >= Object.keys(pluginData.plugins.entries).length && pluginBadges().length > 0
            && pluginBadges().every((b) => Object.values(pluginNames).some((name) => b.textContent === texts.badge_plugin.replace('%s', name))), pluginBadges().map((b) => b.textContent).join(','));
        const filter = $('#mm-plugin-filter');
        check('… filter shown, with "all", "all plugins" and each plugin', !filter.classList.contains('d-none') && filter.options.length === 2 + Object.keys(pluginNames).length && filter.value === '',
            Array.from(filter.options).map((o) => o.text).join(','));
        // Entries of other plugins (not of the Menu Manager): a button to deactivate that plugin
        const deactivateTitle = (row) => $$('.mm-tools button', row).map((b) => b.title).find((title) => title.startsWith(texts.plugin_deactivate + ': '));
        const otherPluginRows = $$('#mm-sectors .mm-entry').filter((row) => $$('.badge', row).some((b) => b.textContent.startsWith(badgePrefix) && b.textContent !== texts.badge_plugin.replace('%s', pluginNames.menumanager)));
        const ownPluginRows = $$('#mm-sectors .mm-entry').filter((row) => $$('.badge', row).some((b) => b.textContent === texts.badge_plugin.replace('%s', pluginNames.menumanager)));
        check('… entries of other plugins: button "Deactivate the plugin" with its name, not at entries of the Menu Manager', !pluginData.plugin_url
            // (a test instance may have no other plugin: then only the entries of the Menu Manager count)
            || (otherPluginRows.every((row) => !!deactivateTitle(row)) && ownPluginRows.every((row) => !deactivateTitle(row))),
            otherPluginRows.length + ' / ' + otherPluginRows.map(deactivateTitle).slice(0, 2).join(','));
        filter.value = '*';
        filter.dispatchEvent(new Event('change'));
        check('… "all plugins": only their entries shown', shownEntries().length > 0 && shownEntries().length < allShown && shownEntries().length === pluginBadges().length, shownEntries().length + '/' + allShown);
        check('… sections without such entries hidden, the others open', $$('#mm-sectors > .mm-sector:not(.d-none)').every((item) => $$('.mm-entry:not(.d-none)', item).length > 0 && !item.classList.contains('mm-is-collapsed')));
        filter.value = 'menumanager';
        filter.dispatchEvent(new Event('change'));
        check('… one plugin: only its entries', shownEntries().length >= 1 && pluginBadges().every((b) => b.textContent === texts.badge_plugin.replace('%s', pluginNames.menumanager)), shownEntries().length);
        $('#mm-search').value = 'zzz-nothing-zzz';
        $('#mm-search').dispatchEvent(new Event('input'));
        check('… with a search without hits: the message', !$('#mm-search-empty').classList.contains('d-none'));
        $('#mm-search-clear').click();
        check('… "Clear the search" also ends the filter: everything shown', filter.value === '' && shownEntries().length === allShown && $('#mm-search-empty').classList.contains('d-none'));

        // Filter by properties: button "Filter", panel with "with" / "without" chips (editor.js PROPERTIES)
        {
            const nodeOf = window.MenuManagerEditorTest.nodeOf;
            const rows = () => $$('#mm-editor .mm-entry');
            const shownRows = () => rows().filter((row) => !row.classList.contains('d-none'));
            // Hidden itself or in a hidden section (what applies to a section applies to its entries)
            const isHiddenRow = (row) => !!nodeOf(row).hidden || !!nodeOf(row.closest('.mm-sector')).hidden;
            const sameRows = (a, b) => a.length === b.length && a.every((row) => b.includes(row));
            const panel = $('#mm-filter-panel');
            const withInput = $('#mm-filter-with-input');
            const withoutInput = $('#mm-filter-without-input');
            const stored = () => {
                try {
                    return window.localStorage.getItem('menumanager.propertyfilter');
                } catch (error) {
                    return 'n/a';
                }
            };
            const allRows = shownRows().length;
            check('property filter: button "Filter", panel closed', !!$('#mm-filter-open') && panel.classList.contains('d-none') && $('#mm-filter-count').classList.contains('d-none'));
            $('#mm-filter-open').click();
            await wait(100);
            check('… the button opens the panel, the focus in "With these properties"', !panel.classList.contains('d-none') && $('#mm-filter-open').getAttribute('aria-expanded') === 'true'
                && document.activeElement === withInput);
            withInput.value = texts.prop_hidden.substring(0, 4);
            withInput.dispatchEvent(new Event('input'));
            const options = $$('#mm-filter-with-list [role="option"]');
            check('… typing suggests matching properties', $('#mm-filter-with-list').classList.contains('show') && options.length >= 1
                && options.every((option) => option.textContent.toLowerCase().includes(texts.prop_hidden.substring(0, 4).toLowerCase())), options.map((o) => o.textContent).join(','));
            // The suggestion "Hidden" chosen with a click
            const hiddenOption = options.find((option) => option.dataset.mmProperty === 'hidden');
            hiddenOption.dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
            hiddenOption.click();
            const expectedHidden = rows().filter(isHiddenRow);
            check('… "with: Hidden": only hidden entries (or of hidden sections) shown', sameRows(shownRows(), expectedHidden)
                && (expectedHidden.length > 0 || !$('#mm-search-empty').classList.contains('d-none')), shownRows().length + '/' + expectedHidden.length);
            check('… chip, number on the button and the line above the list', $$('#mm-filter-with [data-mm-property="hidden"]').length === 1 && $('#mm-filter-count').textContent === '1'
                && $('#mm-filter-open').classList.contains('mm-filter-on') && !$('#mm-filter-active').classList.contains('d-none')
                && $('#mm-filter-active-text').textContent.includes(texts.prop_hidden), $('#mm-filter-active-text').textContent);
            check('… kept in the browser', stored() === '["+hidden"]' || stored() === 'n/a', stored());
            // The same property in "without" (with ↓ and Enter): moves it there
            withoutInput.value = texts.prop_hidden;
            withoutInput.dispatchEvent(new Event('input'));
            withoutInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true, cancelable: true}));
            withoutInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true, cancelable: true}));
            const enter = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
            withoutInput.dispatchEvent(enter);
            const expectedVisible = rows().filter((row) => !isHiddenRow(row));
            check('… "without: Hidden" (keyboard): moved from "with", only the others shown', enter.defaultPrevented && $$('#mm-filter-with .mm-chip').length === 0
                && $$('#mm-filter-without [data-mm-property="hidden"]').length === 1 && sameRows(shownRows(), expectedVisible)
                && (stored() === '["-hidden"]' || stored() === 'n/a'), shownRows().length + '/' + expectedVisible.length + ' ' + stored());
            // Together with the search: both apply
            const term = expectedVisible.length > 0 ? $('.mm-name', expectedVisible[0]).textContent.trim().toLowerCase() : 'zzz';
            $('#mm-search').value = term;
            $('#mm-search').dispatchEvent(new Event('input'));
            check('… combined with the search', shownRows().length >= 1 && shownRows().every((row) => !isHiddenRow(row)) && shownRows().length <= expectedVisible.length, term + ': ' + shownRows().length);
            $('#mm-search').value = '';
            $('#mm-search').dispatchEvent(new Event('input'));
            // Escape in the panel: closes it, the focus back on the button
            withoutInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
            withoutInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
            await wait(50);
            check('… Escape closes the panel (focus on the button), the filter stays', panel.classList.contains('d-none') && document.activeElement === $('#mm-filter-open')
                && $('#mm-filter-count').textContent === '1');
            // Escape on the button: ends the filter
            $('#mm-filter-open').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
            check('… Escape on the button ends it: everything shown', shownRows().length === allRows && $('#mm-filter-count').classList.contains('d-none')
                && $('#mm-filter-active').classList.contains('d-none') && (stored() === '[]' || stored() === 'n/a'), shownRows().length + '/' + allRows);
            // "Reset" in the panel
            $('#mm-filter-open').click();
            await wait(50);
            // (entries of plugins are there in every test instance, see above: the same rows as the
            // badges "Plugin: …" of the entries and their sections – badges and filter use one table)
            withInput.value = texts.prop_plugin;
            withInput.dispatchEvent(new Event('input'));
            withInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
            const hasPluginBadge = (element) => $$(':scope > .badge, :scope > .mm-sector-head > .badge', element).some((b) => b.textContent.startsWith(badgePrefix));
            const expectedPlugin = rows().filter((row) => hasPluginBadge(row) || hasPluginBadge(row.closest('.mm-sector')));
            check('… "with: From a plugin": the entries with the badge "Plugin: …" (or in such a section)', expectedPlugin.length > 0 && sameRows(shownRows(), expectedPlugin),
                shownRows().length + '/' + expectedPlugin.length);
            $('#mm-filter-reset').click();
            check('… "Reset" ends it', shownRows().length === allRows && $$('#mm-filter-panel .mm-chip').length === 0, shownRows().length + '/' + allRows);
            $('#mm-filter-close').click();
            await wait(50);
            check('… the close button closes the panel', panel.classList.contains('d-none'));
        }

        // Toolbar of the menu on a phone (about 390 px): the tick box "Multiple selection" with room
        // below it, the controls not overlapping and inside the card
        {
            const form = $('#mm-form');
            const before = form.style.width;
            form.style.width = '372px';
            await wait(50);
            const head = $('#mm-form > .card-header');
            const tick = $('.mm-select-mode', head);
            const actions = $('.card-actions', head);
            const gap = tick ? actions.getBoundingClientRect().top - tick.getBoundingClientRect().bottom : 99;
            const controls = Array.from(actions.children).filter((child) => child.getClientRects().length > 0).map((child) => child.getBoundingClientRect());
            const overlap = controls.some((a, i) => controls.some((b, j) => j > i && a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1));
            const headBox = head.getBoundingClientRect();
            check('toolbar at 390 px: room below "Multiple selection", controls not overlapping, inside the card', gap >= 6 && !overlap
                && controls.every((box) => box.right <= headBox.right + 0.5 && box.left >= headBox.left - 0.5), 'gap ' + gap + (overlap ? ' overlap' : ''));
            form.style.width = before;
        }

        // Sub-pages of entries: added as an own link below the entry with one click
        const subButtons = $$('#mm-sectors [data-mm-action="subtask"]');
        check('sub-pages: button at entries with sub-pages', subButtons.length > 0 && subButtons.length <= Object.keys(pluginData.subpages).length, subButtons.length + '/' + Object.keys(pluginData.subpages).length);
        if (subButtons.length > 0) {
            const subButton = subButtons[0];
            const row = subButton.closest('.mm-entry');
            const rowName = $('.mm-name', row).textContent;
            subButton.click();
            await wait(300);
            const list = subButton.parentElement.querySelector('.dropdown-menu');
            check('… opens the list of sub-pages', list.classList.contains('show') && $$('.dropdown-item', list).length > 0);
            const item = $$('.dropdown-item:not([disabled])', list)[0];
            const pageName = item.textContent.trim();
            item.click();
            await wait(300);
            const added = row.nextElementSibling ? $('.mm-name', row.nextElementSibling).textContent : '';
            const freshRow = $$('#mm-sectors .mm-entry').find((entryRow) => $('.mm-name', entryRow).textContent === rowName);
            const next = freshRow && freshRow.nextElementSibling ? $('.mm-name', freshRow.nextElementSibling).textContent : added;
            check('… own link right below, named "<entry> – <sub-page>"', next === rowName + ' – ' + pageName, next);
            check('… unsaved change', !document.getElementById('mm-unsaved-top').classList.contains('d-none'));
            const again = $('[data-mm-action="subtask"]', freshRow);
            again.click();
            await wait(300);
            const sameItem = $$('.dropdown-item', again.parentElement.querySelector('.dropdown-menu')).find((button) => button.textContent.trim() === pageName);
            check('… then marked as already in the menu', sameItem && sameItem.disabled && sameItem.title === texts.subpage_present);
            document.body.click();
            await wait(200);
            $('#mm-undo').click();
            await wait(300);
            check('… undo removes it again', !$$('#mm-sectors .mm-name').some((name) => name.textContent === rowName + ' – ' + pageName));
        }

        // Footer: a section at the bottom of the editor (not moved or deleted), with links, sections
        // of the menu (button or dragged onto it), alignment, pin and eye
        {
            const footerBox = () => $('#mm-footer');
            const footerTool = (title) => $$('.mm-sector-head .mm-tools button', footerBox()).find((b) => b.title === title);
            check('footer: a section at the bottom of the editor, empty at the start', !!footerBox() && footerBox() === $('#mm-editor').lastElementChild
                && $('.mm-name', footerBox()).textContent === texts.footer && !!$('.mm-empty', footerBox()));
            check('… not movable or deletable (no grip, no bin), with its own buttons', !$('.mm-sector-head .mm-handle', footerBox()) && !footerTool(texts.delete)
                && !!footerTool(texts.add_link) && !!footerTool(texts.footer_fix) && !!footerTool(texts.hide) && !$('.mm-sector-head .mm-tools button[data-mm-action="layout-navbar-expand"]', footerBox()));
            const steps = [];
            // A section shown in the footer: switch "Show in the footer" in its dialog, tab "Display"
            const chosenName = $('.mm-sector-head .mm-name', sector(0)).textContent;
            tool(sector(0), texts.edit).click();
            await wait(800);
            $('#mm-f-tab-display').click();
            await wait(300);
            check('section dialog, tab "Display": "Show in the user menu" at the top, "Show in the footer" at the bottom, the period in between',
                isVisibleElement($('#mm-f-in-usermenu')) && isVisibleElement($('#mm-f-in-footer')) && $('#mm-f-display').contains($('#mm-f-from'))
                && $('#mm-f-in-usermenu-part') === $('#mm-f-display .row').firstElementChild && $('#mm-f-in-footer-part') === $('#mm-f-display .row').lastElementChild);
            $('#mm-f-in-footer').checked = true;
            $('#mm-f-in-footer').dispatchEvent(new Event('change', {bubbles: true}));
            check('… the switch counted on the tab', $('#mm-f-display-count').textContent === '1');
            $('#mm-f-apply').click();
            await wait(800);
            steps.push('section');
            const sectionRows = () => $$('.mm-entry', footerBox()).filter((row) => row.querySelector('.badge') && row.textContent.includes(texts.footer_section_badge));
            check('… applied: the section in the footer, with its name', sectionRows().length === 1 && $('.mm-name', sectionRows()[0]).textContent === chosenName, chosenName);
            // The editor is drawn anew after every change: the section is looked up each time
            const sectorByName = (name) => sectors_of_dom().find((item) => $('.mm-sector-head .mm-name', item).textContent === name);
            const inFooterMark = (name) => !!sectorByName(name) && $$('.mm-sector-head .badge', sectorByName(name)).some((b) => b.textContent === texts.badge_in_footer);
            const chosenSector = sectorByName(chosenName);
            check('… the section is marked "In the footer" in the main menu', inFooterMark(chosenName));
            // Another section dragged onto the footer
            const otherSector = sectors_of_dom().find((item) => item !== chosenSector && $('.mm-sector-head .mm-handle', item));
            const otherName = $('.mm-sector-head .mm-name', otherSector).textContent;
            const orderBefore = sectorNames().join('|');
            $('.mm-sector-head .mm-handle', otherSector).dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
            const sectionTransfer = new DataTransfer();
            otherSector.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: sectionTransfer}));
            const footerList = $('.mm-entries', footerBox());
            const footerRect = footerList.getBoundingClientRect();
            footerList.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: sectionTransfer, clientX: footerRect.left + 20, clientY: footerRect.top + 5}));
            check('… a section dragged over the footer marks it', footerList.classList.contains('mm-drop-target'));
            footerList.dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: sectionTransfer}));
            otherSector.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: sectionTransfer}));
            await wait(200);
            steps.push('drag');
            check('… dropped there: in the footer too, the main menu in its order', sectionRows().length === 2 && sectionRows().some((row) => $('.mm-name', row).textContent === otherName) && sectorNames().join('|') === orderBefore,
                sectionRows().map((row) => $('.mm-name', row).textContent).join(','));
            // An entry of GLPI dragged into the footer: a link to its page there, the entry stays in its section
            {
                const footerRows = () => $$('.mm-entry', footerBox()).length;
                const rowsBefore = footerRows();
                const glpiEntry = $$('.mm-entry', sector(0)).find((row) => $('.mm-handle', row) && !row.textContent.includes('←'));
                const glpiName = $('.mm-name', glpiEntry).textContent;
                const sectionCount = $$('.mm-entry', sector(0)).length;
                $('.mm-handle', glpiEntry).dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
                const entryTransfer = new DataTransfer();
                glpiEntry.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: entryTransfer}));
                const list = $('.mm-entries', footerBox());
                const listBox = list.getBoundingClientRect();
                list.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: entryTransfer, clientX: listBox.left + 20, clientY: listBox.bottom - 5}));
                list.dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: entryTransfer}));
                glpiEntry.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: entryTransfer}));
                await wait(200);
                check('… an entry of GLPI dragged into the footer: a link with its name there, the entry stays in its section', footerRows() === rowsBefore + 1
                    && $$('.mm-entry .mm-name', footerBox()).some((name) => name.textContent === glpiName) && $$('.mm-entry', sector(0)).length === sectionCount,
                    rowsBefore + ' -> ' + footerRows() + ' / ' + glpiName);
                $('#mm-undo').click();
                await wait(300);
                check('… "Undo" takes the link back', footerRows() === rowsBefore);
                // Back to the top at once: the editor may have started a smooth scroll to the changed
                // place, which does not finish in headless Chromium and would move the later tests
                window.scrollTo({top: 0, behavior: 'instant'});
            }
            // Alignment, pin, eye
            footerTool(texts.footer_align_right).click();
            steps.push('align');
            check('… alignment chosen (pressed)', footerTool(texts.footer_align_right).getAttribute('aria-pressed') === 'true' && footerTool(texts.footer_align_center).getAttribute('aria-pressed') === 'false');
            footerTool(texts.footer_full_on).click();
            steps.push('full');
            check('… over the whole width: marked, the button pressed', footerTool(texts.header_full_off).getAttribute('aria-pressed') === 'true'
                && $$('.mm-sector-head .badge', footerBox()).some((b) => b.textContent === texts.header_full));
            footerTool(texts.footer_fix).click();
            steps.push('fix');
            check('… fixed: mark "Fixed", the pin pressed', $$('.mm-sector-head .badge', footerBox()).some((b) => b.textContent === texts.footer_fixed) && footerTool(texts.footer_unfix).getAttribute('aria-pressed') === 'true');
            footerTool(texts.hide).click();
            steps.push('hide');
            check('… hidden: marked, its sections back in the main menu (no mark there)', footerBox().classList.contains('mm-is-hidden') && !inFooterMark(chosenName));
            footerTool(texts.show).click();
            steps.push('show');
            // Back to the main menu (bin of the section in the footer)
            $$('button', sectionRows()[0]).find((b) => b.title === texts.footer_section_remove).click();
            steps.push('remove');
            check('… "Back to the main menu" takes it out of the footer', sectionRows().length === 1 && !inFooterMark(chosenName));
            // Everything undone again (the tests after this start from the menu as it was)
            for (let i = 0; i < steps.length; i++) {
                $('#mm-undo').click();
                await wait(100);
            }
            check('… "Undo" step by step back to the empty footer', sectionRows().length === 0 && !footerBox().classList.contains('mm-is-hidden') && !!footerTool(texts.footer_fix)
                && footerTool(texts.footer_align_spread).getAttribute('aria-pressed') === 'true');
        }

        // Header: the first section of the editor, above the user menu, with the parts of GLPI's top bar (buttons), "Hide
        // GLPI's top bar" only with the user menu in it, sections via the dialog
        {
            const headerBox = () => $('#mm-header');
            const headerTool = (title) => $$('.mm-sector-head .mm-tools button', headerBox()).find((b) => b.title === title);
            const widgetRows = () => $$('.mm-entry', headerBox()).filter((row) => $$('.badge', row).some((b) => b.textContent === texts.header_widget_badge));
            check('header: the first section, above the user menu, empty at the start', !!headerBox() && headerBox() === $('#mm-editor').firstElementChild && headerBox().nextElementSibling === $('#mm-usermenu')
                && $('.mm-name', headerBox()).textContent === texts.header && !!$('.mm-empty', headerBox()));
            check('… a button for each part of GLPI\'s top bar, "Hide GLPI\'s top bar", no grip or bin',
                ['breadcrumbs', 'search', 'usermenu'].every((widget) => !!headerTool(texts.header_widget_add.replace('%s', texts['header_widget_' + widget])))
                && !!headerTool(texts.header_hide_glpi) && !$('.mm-sector-head .mm-handle', headerBox()) && !headerTool(texts.delete));
            check('… links spread by default', headerTool(texts.footer_align_spread).getAttribute('aria-pressed') === 'true');
            const steps = [];
            // Between the menus by default; over the whole width on request (a mark)
            headerTool(texts.header_full_on).click();
            steps.push('full');
            check('… over the whole width: marked, the button pressed', headerTool(texts.header_full_off).getAttribute('aria-pressed') === 'true'
                && $$('.mm-sector-head .badge', headerBox()).some((b) => b.textContent === texts.header_full));
            // The pencil opens the settings on the tab of the appearance of the bar
            headerTool(texts.edit_appearance).click();
            await wait(600);
            check('… the pencil opens the settings on the tab "Header"', $('#mm-settings').classList.contains('show') && $('#mm-settings-tab-header').classList.contains('active'));
            bootstrap.Modal.getInstance($('#mm-settings')).hide();
            await wait(600);
            $$('.mm-sector-head .mm-tools button', $('#mm-usermenu')).find((b) => b.title === texts.edit_appearance).click();
            await wait(600);
            check('… the one of the user menu on its tab', $('#mm-settings-tab-user').classList.contains('active'));
            bootstrap.Modal.getInstance($('#mm-settings')).hide();
            await wait(600);
            $$('.mm-sector-head .mm-tools button', $('#mm-footer')).find((b) => b.title === texts.edit_appearance).click();
            await wait(600);
            check('… the one of the footer on its tab', $('#mm-settings-tab-footer').classList.contains('active'));
            // (back to the first tab: the tab chosen last is remembered for the tests below)
            $('#mm-settings-tab-options').click();
            await wait(300);
            bootstrap.Modal.getInstance($('#mm-settings')).hide();
            await wait(600);
            // Hiding GLPI's top bar without the user menu in the header: refused with a message
            headerTool(texts.header_hide_glpi).click();
            await wait(300);
            check('… "Hide GLPI\'s top bar" without the user menu: refused, a message', headerTool(texts.header_hide_glpi).getAttribute('aria-pressed') === 'false'
                && document.body.textContent.includes(texts.header_hide_needs_usermenu));
            headerTool(texts.header_widget_add.replace('%s', texts.header_widget_search)).click();
            steps.push('search');
            headerTool(texts.header_widget_add.replace('%s', texts.header_widget_usermenu)).click();
            steps.push('usermenu');
            // The search opening with a click: a button at its row, a mark
            const searchRow = () => widgetRows().find((row) => $('.mm-name', row).textContent === texts.header_widget_search);
            $$('button', searchRow()).find((b) => b.title === texts.header_search_expand).click();
            steps.push('search_expand');
            check('… the search opens with a click: marked at its row', $$('.badge', searchRow()).some((b) => b.textContent === texts.header_search_badge)
                && !!$$('button', searchRow()).find((b) => b.title === texts.header_search_open));
            check('… search and user menu added: two rows marked "From GLPI\'s top bar", their buttons gone',
                widgetRows().length === 2 && !headerTool(texts.header_widget_add.replace('%s', texts.header_widget_usermenu))
                && !!headerTool(texts.header_widget_add.replace('%s', texts.header_widget_breadcrumbs)));
            headerTool(texts.header_hide_glpi).click();
            steps.push('hide_glpi');
            check('… now GLPI\'s top bar can be hidden: marked, the button pressed', headerTool(texts.header_show_glpi).getAttribute('aria-pressed') === 'true'
                && $$('.mm-sector-head .badge', headerBox()).some((b) => b.textContent === texts.header_glpi_hidden));
            // All parts of GLPI's top bar in the header: it goes by itself, the button is not needed
            headerTool(texts.header_widget_add.replace('%s', texts.header_widget_breadcrumbs)).click();
            check('… all three parts in the header: GLPI\'s top bar hidden by itself, no button for it', !headerTool(texts.header_show_glpi) && !headerTool(texts.header_hide_glpi)
                && $$('.mm-sector-head .badge', headerBox()).some((b) => b.textContent === texts.header_glpi_hidden));
            $('#mm-undo').click();
            await wait(200);
            // The user menu taken out again: GLPI's top bar shown again
            const userRow = widgetRows().find((row) => $('.mm-name', row).textContent === texts.header_widget_usermenu);
            $$('button', userRow).find((b) => b.title === texts.header_widget_remove).click();
            steps.push('remove');
            check('… user menu back to GLPI\'s top bar: GLPI\'s top bar no longer hidden', widgetRows().length === 1
                && !!headerTool(texts.header_hide_glpi) && !$$('.mm-sector-head .badge', headerBox()).some((b) => b.textContent === texts.header_glpi_hidden));
            // A section in the header via "Show in the header" in its dialog
            tool(sector(0), texts.edit).click();
            await wait(800);
            $('#mm-f-tab-display').click();
            await wait(300);
            check('section dialog: switch "Show in the header"', isVisibleElement($('#mm-f-in-header')));
            $('#mm-f-in-header').checked = true;
            $('#mm-f-in-header').dispatchEvent(new Event('change', {bubbles: true}));
            $('#mm-f-apply').click();
            await wait(800);
            steps.push('section');
            check('… applied: the section in the header, marked "In the header" in the main menu',
                $$('.mm-entry', headerBox()).some((row) => row.textContent.includes(texts.footer_section_badge))
                && $$('.mm-sector-head .badge', sector(0)).some((b) => b.textContent === texts.badge_in_header));
            // Option "Icon only": at the section of the header, the breadcrumbs and the user menu, not
            // at the search
            const headerSectionRow = () => $$('.mm-entry', headerBox()).find((row) => row.textContent.includes(texts.footer_section_badge));
            const widgetRow = (kind) => widgetRows().find((row) => row.textContent.includes(texts['header_widget_' + kind]));
            check('… "Icon only" offered at the section of the header (icon not crossed out: the name shows), at the breadcrumbs and the user menu, not at the search', !!tool(headerSectionRow(), texts.icon_only_on)
                && !!tool(headerSectionRow(), texts.icon_only_on).querySelector('.ti-typography')
                && widgetRows().every((row) => !!tool(row, texts.icon_only_on) === (row !== widgetRow('search'))),
                widgetRows().map((row) => row.textContent.slice(0, 20) + ':' + !!tool(row, texts.icon_only_on)).join(' | '));
            tool(headerSectionRow(), texts.icon_only_on).click();
            await wait(300);
            steps.push('icon only');
            check('… switched on: marked at its row, the button (now "show the name again") crossed out like the eye of a hidden entry', $$('.badge', headerSectionRow()).some((b) => b.textContent === texts.icon_only_badge)
                && !!tool(headerSectionRow(), texts.icon_only_off) && !!tool(headerSectionRow(), texts.icon_only_off).querySelector('.ti-typography-off'));
            for (let i = 0; i < steps.length; i++) {
                $('#mm-undo').click();
                await wait(100);
            }
            check('… "Undo" step by step back to the empty header', !!$('.mm-empty', headerBox()) && !!headerTool(texts.header_hide_glpi)
                && !$$('.mm-sector-head .badge', sector(0)).some((b) => b.textContent === texts.badge_in_header));
            window.scrollTo({top: 0, behavior: 'instant'});
        }

        // "Import all layouts": the question names what the file will do (profiles found by name)
        if ($('#mm-import-all-file')) {
            // (profiles per interface: a layout's profile is only looked for in its own interface)
            const known = Object.values(JSON.parse($('#mm-data').textContent).profile_names.central)[0];
            const allFile = new DataTransfer();
            allFile.items.add(new File([JSON.stringify({layouts: [{interface: 'central', profile: '', layout: {}}, {interface: 'central', profile: known, layout: {}}, {interface: 'helpdesk', profile: 'Not here', layout: {}}, {interface: 'central', profile: '', user: 'someone', layout: {}}], users: [{user: 'someone'}, {user: 'other'}], settings: {max_versions: 5}})], 'all.json', {type: 'application/json'}));
            $('#mm-import-all-file').files = allFile.files;
            $('#mm-import-all-file').dispatchEvent(new Event('change'));
            // (the file is read asynchronously)
            for (let tries = 0; tries < 30 && !dialogMessage(); tries++) {
                await wait(100);
            }
            const question = dialogMessage();
            check('import of all: the question names the layouts replaced and those left out', question.includes(texts.import_all_found.replace('%s', texts.import_all_central + ', ' + known))
                && question.includes(texts.import_all_missing.replace('%s', 'Not here')) && question.includes(texts.import_all_own.replace('%d', '1')) && question.includes(texts.import_all_users.replace('%d', '2')) && question.includes(texts.import_all_settings), question);
            // Own data of other users: only with the right to reset everything (else the question says so)
            check('… own menus of other users: a note only without the right to take them over', question.includes(texts.import_all_own_denied) === !JSON.parse($('#mm-data').textContent).can_own_menus, question);
            await answer(false);
            // Several profiles of the same name (added here for the test): the user decides
            const pageData = JSON.parse($('#mm-data').textContent);
            const twinIds = Object.keys(pageData.profile_names.central).slice(0, 2);
            check('import: the questions ask for a backup', ['#mm-import-submit', '#mm-import-all-submit'].every((id) => $(id).dataset.mmConfirm.includes('files/_plugins/menumanager/images')));
            check('import of all: dialog for several profiles of a name is in the page', !!$('#mm-import-choice') && twinIds.length === 2);
            check('export of all: "with own menus" offered only with the right to take over own menus of others', !!$('#mm-export-own') === !!pageData.can_own_menus);
            // One menu "Export / Import" at the top for all of them, none of them next to "Save"
            check('export and import: all entries in the menu "Export / Import", none next to "Save"',
                ['#mm-export', '#mm-import', '#mm-export-all', '#mm-import-all'].every((id) => $(id) && $(id).closest('.mm-transfer-menu'))
                && !document.querySelector('.mm-actions #mm-export-all, .mm-actions #mm-import-all'));
            // Templates, "Export / Import" and "Help" in the row of the choice of the layout, not with the versions
            check('templates, export/import and help in the row of "Layout for", not in the row of the versions',
                ['#mm-transfer', '#mm-versions-help'].every((id) => $(id) && $(id).closest('form') !== $('#mm-form') && !$(id).closest('.mm-layout-tools')));
        }
        // Synchronisation: the choice shows what it needs
        if ($('#mm-sync')) {
            $('#mm-sync-role-target').checked = true;
            $('#mm-sync-role-target').dispatchEvent(new Event('change'));
            check('synchronisation: fetching asks for address and key, no new key', !$('#mm-sync-url-part').classList.contains('d-none') && !$('#mm-sync-key-part').classList.contains('d-none') && $('#mm-sync-new-key').classList.contains('d-none') && !!$('#mm-sync-insecure'));
            $('#mm-sync-role-source').checked = true;
            $('#mm-sync-role-source').dispatchEvent(new Event('change'));
            check('… the source: a key, buttons to copy it and for a new one', $('#mm-sync-url-part').classList.contains('d-none') && !$('#mm-sync-new-key').classList.contains('d-none') && !$('#mm-sync-copy-key').classList.contains('d-none'));
            // "Fetch now" with what is in the fields: saved first, also the switch of the certificates
            const syncCalls = [];
            const fetchBeforeSync = window.fetch;
            let syncStored = {role: 'target', url: 'https://source.example.org', key: 'k', insecure: true, last: {}};
            // (the answers say "nothing changed": after a pull that changed something the editor loads
            // the page again, which would start this test from the beginning)
            window.fetch = (url, options) => {
                const body = new URLSearchParams(options.body.toString());
                syncCalls.push(body.get('operation') + ':' + (body.get('insecure') || ''));
                return Promise.resolve(new Response(JSON.stringify({error: '', settings: syncStored, key: 'fresh', result: {status: 'ok', message: 'done', imported: 0, changed: false}}), {status: 200, headers: {'Content-Type': 'application/json'}}));
            };
            $('#mm-sync-role-target').checked = true;
            $('#mm-sync-role-target').dispatchEvent(new Event('change'));
            $('#mm-sync-url').value = 'https://source.example.org';
            $('#mm-sync-key').value = 'k';
            $('#mm-sync-insecure').checked = true;
            $('#mm-sync-pull').click();
            await wait(400);
            check('… "Fetch now" saves the fields first (also "self-signed"), then fetches', syncCalls.join(',') === 'save:1,pull:', syncCalls.join(','));
            syncCalls.length = 0;
            $('#mm-sync-insecure').checked = false;
            $('#mm-sync-insecure').dispatchEvent(new Event('change'));
            await wait(300);
            check('… the switch of the certificates is saved at once', syncCalls.join(',') === 'save:0', syncCalls.join(','));
            // "New key" with a key there: asked first (it replaces it), "Cancel" keeps it
            $('#mm-sync-role-source').checked = true;
            $('#mm-sync-role-source').dispatchEvent(new Event('change'));
            syncCalls.length = 0;
            $('#mm-sync-key').value = 'old';
            $('#mm-sync-new-key').click();
            await wait(800);
            check('… "New key" with a key there: asks first, says the old one is replaced', dialogMessage() === texts.sync_key_replace, dialogMessage());
            await answer(false);
            await wait(300);
            check('… cancelled: the key kept, nothing asked of the server', $('#mm-sync-key').value === 'old' && syncCalls.length === 0, syncCalls.join(','));
            $('#mm-sync-new-key').click();
            await wait(800);
            await answer(true);
            await wait(400);
            check('… confirmed: the new key in the field', $('#mm-sync-key').value === 'fresh' && syncCalls.join(',') === 'key:', syncCalls.join(','));
            syncCalls.length = 0;
            $('#mm-sync-key').value = '';
            $('#mm-sync-new-key').click();
            await wait(400);
            check('… without a key: made at once, no question', !openDialogBox() && $('#mm-sync-key').value === 'fresh' && syncCalls.join(',') === 'key:', syncCalls.join(','));
            $('#mm-sync-role-off').checked = true;
            $('#mm-sync-role-off').dispatchEvent(new Event('change'));
            check('… off: nothing else', $('#mm-sync-key-part').classList.contains('d-none'));
            // Back to "off" as stored (the tests below save the settings)
            syncStored = {role: 'off', url: '', key: '', insecure: false, last: {}};
            $('#mm-sync-save').click();
            await wait(300);
            window.fetch = fetchBeforeSync;
        }
        // Windows from 992 to 1399 px: a hint about the extra menu
        {
            const settingsData = JSON.parse($('#mm-data').textContent).settings || {};
            check('settings: choice of the width of the extra menu', !!$('#mm-s-panel_width-1200'));
            check('hint about hiding: button "Do not show again" on the right of it', !!$('#mm-hiding-hint-off') && $('#mm-hiding-hint-off').getBoundingClientRect().right > $('#mm-hiding-hint span').getBoundingClientRect().right);
            check('settings: menus hiding at the edge – a switch per menu, mode and strip', ['glpi', 'panel', 'header', 'footer'].every((menu) => $('#mm-s-autohide_' + menu) && $('#mm-s-autohide_' + menu).type === 'checkbox')
                && !!$('#mm-s-autohide_mode-push') && !!$('#mm-s-autohide_edge-8'));
            check('window of 1400 px: no hint about the width', $('#mm-panel-width-hint').classList.contains('d-none'), String(settingsData.panel));
        }

        // A section shown in the user menu: switch in its dialog, mark in the list
        {
            tool(sector(1), texts.edit).click();
            await wait(800);
            $('#mm-f-tab-display').click();
            await wait(300);
            $('#mm-f-in-usermenu').checked = true;
            $('#mm-f-apply').click();
            await wait(800);
            check('section "Show in the user menu": marked in the list', $$('.mm-sector-head .badge', sector(1)).some((b) => b.textContent === texts.badge_in_usermenu));
            $('#mm-undo').click();
            await wait(300);
            check('… "Undo" takes it back', !$$('.mm-sector-head .badge', sector(1)).some((b) => b.textContent === texts.badge_in_usermenu));
        }

        // "Copy to …": what is copied, chosen by tick boxes (only shown with something to copy to)
        if ($('#mm-copy-to')) {
            check('"Copy to": a choice of the parts, all ticked', $$('#mm-copy-parts input[name="parts[]"]').length === 5 && $$('#mm-copy-parts input:checked').length === 5);
        }

        // Formatted text of an own link: buttons format the selection, pasted HTML is cleaned
        {
            // (the variable "last" of the tests below is not set yet)
            const lastSector = sectors_of_dom().length - 1;
            tool(sector(lastSector), texts.add_link).click();
            await wait(800);
            $('#mm-f-tab-goal').click();
            await wait(300);
            $('#mm-f-label').value = 'Own help';
            $('#mm-f-content-text').checked = true;
            $('#mm-f-content-text').dispatchEvent(new Event('change'));
            const area = $('#mm-f-text');
            check('formatted text: an editor with buttons (bold, list, link, …) instead of a plain field', area.isContentEditable && !!$('[data-mm-rte="bold"]') && !!$('[data-mm-rte="link"]') && !!$('[data-mm-rte="insertUnorderedList"]'));
            area.focus();
            area.innerHTML = 'Hello world';
            const range = document.createRange();
            range.selectNodeContents(area);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
            $('[data-mm-rte="bold"]').click();
            check('… "Bold" formats the selection', !!area.querySelector('b, strong'), area.innerHTML);
            // A link to the text of another own link (an own help): the line below the toolbar
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
            $('[data-mm-rte="link"]').click();
            await wait(200);
            check('… "Link": its line with the address', isVisibleElement($('#mm-f-rte-url')));
            $('#mm-f-rte-url').value = '/front/ticket.php';
            $('#mm-f-rte-link-ok').click();
            check('… the link set on the selection', !!area.querySelector('a[href="/front/ticket.php"]') && !isVisibleElement($('#mm-f-rte-url')), area.innerHTML);
            // Pasting HTML with a script: only the allowed elements arrive (at the end of the text)
            area.focus();
            const atEnd = document.createRange();
            atEnd.selectNodeContents(area);
            atEnd.collapse(false);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(atEnd);
            const pasteData = new DataTransfer();
            pasteData.setData('text/html', '<p>Pasted <i>italic</i><script>alert(1)<\/script><img src=x onerror="alert(1)"></p>');
            area.dispatchEvent(new ClipboardEvent('paste', {clipboardData: pasteData, bubbles: true, cancelable: true}));
            check('… pasted HTML: formatting kept, script and image removed', area.innerHTML.includes('<i>italic</i>') && !area.innerHTML.includes('script') && !area.innerHTML.includes('img'), area.innerHTML);
            // "Insert image": a file uploaded into the image store (kind "text", upload answered by a
            // mock), its alternative text asked in the plugin's own dialog (mocked too), the image put
            // in at the cursor (the end of the text)
            {
                const imageButton = $('[data-mm-rte="image"]');
                check('… "Insert image": a button in the toolbar with a file field for images', !!imageButton && !!$('#mm-f-rte-image-file') && $('#mm-f-rte-image-file').accept.includes('image/webp'));
                const imageName = 'ab'.repeat(20) + '.png';
                const realFetch = window.fetch;
                const realPrompt = window.MenuManagerDialogs.prompt;
                let uploadKind = '';
                let promptOptions = null;
                window.fetch = (url, options) => {
                    uploadKind = options && options.body instanceof FormData ? options.body.get('kind') : '';
                    return Promise.resolve(new Response(JSON.stringify({file: imageName, url: '/glpi/plugins/menumanager/image/' + imageName}), {status: 200, headers: {'Content-Type': 'application/json'}}));
                };
                window.MenuManagerDialogs.prompt = (options) => {
                    promptOptions = options;
                    return Promise.resolve('A screenshot');
                };
                try {
                    area.focus();
                    const imageAt = document.createRange();
                    imageAt.selectNodeContents(area);
                    imageAt.collapse(false);
                    window.getSelection().removeAllRanges();
                    window.getSelection().addRange(imageAt);
                    imageButton.click();
                    // (the click opened no file chooser in the headless browser: the file is set directly)
                    const chosen = new DataTransfer();
                    chosen.items.add(new File([new Uint8Array([137, 80, 78, 71, 13, 10, 26, 10])], 'shot.png', {type: 'image/png'}));
                    $('#mm-f-rte-image-file').files = chosen.files;
                    $('#mm-f-rte-image-file').dispatchEvent(new Event('change'));
                    await wait(300);
                    const inserted = area.querySelector('img');
                    check('… image uploaded as kind "text", alternative text asked in the own dialog, the <img> put in', uploadKind === 'text' && !!promptOptions && promptOptions.title === texts.rte_image
                        && !!inserted && inserted.getAttribute('src').endsWith('/plugins/menumanager/image/' + imageName) && inserted.getAttribute('alt') === 'A screenshot', area.innerHTML);
                    // A pasted image of another website stays out, one of the store is kept
                    const pasteImages = new DataTransfer();
                    pasteImages.setData('text/html', '<img src="https://tracker.example/x.png" alt="t"><img src="data:image/png;base64,AAAA"><img src="/plugins/menumanager/image/' + 'cd'.repeat(20) + '.jpg" alt="kept" width="300" onload="alert(1)">');
                    area.dispatchEvent(new ClipboardEvent('paste', {clipboardData: pasteImages, bubbles: true, cancelable: true}));
                    check('… pasted images: only ones of the store, without other attributes', !area.innerHTML.includes('tracker.example') && !area.innerHTML.includes('data:') && !area.innerHTML.includes('onload')
                        && !!area.querySelector('img[alt="kept"][width="300"]'), area.innerHTML);
                } finally {
                    window.fetch = realFetch;
                    window.MenuManagerDialogs.prompt = realPrompt;
                }
            }
            // "HTML": the code of the text to edit directly; switching back cleans it
            const source = $('#mm-f-text-source');
            $('[data-mm-rte="source"]').click();
            check('… "HTML": the code instead of the editor, one block per line, format buttons off', isVisibleElement(source) && !isVisibleElement(area) && source.value.includes('<i>italic</i>')
                && source.value.includes('</a>\n') === false && /<\/p>\n|<br>\n/.test(source.value + '\n') && $('[data-mm-rte="bold"]').disabled && $('[data-mm-rte="source"]').getAttribute('aria-pressed') === 'true', source.value);
            source.value += '\n<h4>Own heading</h4><div onclick="alert(1)">clicked</div><script>alert(2)<\/script>';
            $('[data-mm-rte="source"]').click();
            check('… back in the editor: the code taken over, cleaned (no script, no attributes)', isVisibleElement(area) && !isVisibleElement(source) && !!area.querySelector('h4') && area.innerHTML.includes('clicked')
                && !area.innerHTML.includes('onclick') && !area.innerHTML.includes('script') && !$('[data-mm-rte="bold"]').disabled, area.innerHTML);
            // Applied while the code is shown: the code counts
            $('[data-mm-rte="source"]').click();
            source.value = source.value.replace('Hello world', 'Hello code');
            $('#mm-f-apply').click();
            await wait(800);
            const helpEntry = $$('.mm-entry', sector(lastSector)).find((item) => $('.mm-name', item).textContent === 'Own help');
            check('… applied (in the code view: the code taken over): the beginning of the text without HTML', !!helpEntry && helpEntry.textContent.includes('Hello code') && !helpEntry.textContent.includes('<'), helpEntry ? helpEntry.textContent : '');
            $('#mm-undo').click();
            await wait(300);
        }

        // Settings: tab "Footer" with its height; support request in the tab "Info"
        {
            // All tabs of the settings in one row (no sideways scrolling in a wide window)
            $('#mm-settings-open').click();
            await wait(800);
            const settingsTabs = $('#mm-settings .mm-settings-tabs');
            check('settings: all tabs next to each other', !!settingsTabs && settingsTabs.scrollWidth <= settingsTabs.clientWidth + 1, settingsTabs ? settingsTabs.scrollWidth + ' > ' + settingsTabs.clientWidth : '');
            $('#mm-settings .btn-close').click();
            await wait(800);
            const settingsOrder = $$('#mm-settings .mm-settings-tabs .nav-link').map((tab) => tab.id.replace('mm-settings-tab-', ''));
            // ("Expert" only for users who may reset everything, "Licence" only for those who may enter licences)
            check('settings: tabs in order, "Header" and "Footer" after "Extra menu", "Expert" before "Info", then "Licence"', settingsOrder.join(',') === 'options,general,appearance,user,panel,header,footer' + ($('#mm-settings-tab-expert') ? ',expert' : '') + ',info' + ($('#mm-settings-tab-licence') ? ',licence' : ''), settingsOrder.join(','));
            check('settings: tab "Footer" with colour, background image, font size and height', !!$('#mm-settings-tab-footer') && !!$('#mm-f-bg-white') && !!$('#mm-f-bgimg-own') && !!$('#mm-f-font')
                && $('#mm-f-height') && $('#mm-f-height').min === '24' && $('#mm-f-height').max === '64');
            // A height out of range: adjusted in the field at once, with a message
            $('#mm-f-height').value = '200';
            $('#mm-f-height').dispatchEvent(new Event('change', {bubbles: true}));
            await wait(200);
            check('… a height out of range adjusted at once, with a message', $('#mm-f-height').value === '64'
                && document.body.textContent.includes(texts.height_limited.replace('%1$s', '24').replace('%2$s', '64')));
            $('#mm-f-height').value = '40';
            const supportPart = $('#mm-info-support');
            check('support request: button in the tab "Info" (users who may change the layouts)', !!supportPart && !supportPart.classList.contains('d-none') && !!$('#mm-support-open'));
            // Only with a paid unlocking of the Pro functions: during the trial locked (still clickable), with the issues on GitHub
            const supportNotices = [];
            const realSupportNotify = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message) => supportNotices.push(message);
            $('#mm-support-open').click();
            await wait(600);
            window.MenuManagerDialogs.notify = realSupportNotify;
            check('… only with Pro: locked during the trial, a click says so (no dialog), the issues on GitHub linked', $('#mm-support-open').getAttribute('aria-disabled') === 'true'
                && supportNotices.includes(texts.support_pro_only) && !openDialogBox() && !!$('#mm-support-issues') && $('#mm-support-issues').href.startsWith('https://github.com/'), supportNotices.join(' | '));
            // The rest with a licence (the state in the browser; the request goes to developer-labs.com)
            window.MenuManagerEditorTest.proState('licensed');
            const realFetchSupport = window.fetch;
            const supportRequests = [];
            let supportAnswer = () => Promise.resolve(new Response(JSON.stringify({ok: true, status: 'sent', ticket: 'SUP-20261029-ABCDEF', confirmation: true, message: 'x'}), {status: 200}));
            window.fetch = (url, options) => {
                if (String(url) === pluginData.support.url) {
                    supportRequests.push({url: String(url), options: options});
                    return supportAnswer(options);
                }
                return realFetchSupport(url, options);
            };
            $('#mm-support-open').click();
            await wait(800);
            const supportBox = openDialogBox();
            const fields = supportBox ? $$('textarea, input', supportBox) : [];
            const dataField = fields.find((element) => element.readOnly);
            const consent = fields.find((element) => element.type === 'checkbox');
            check('… dialog: problem, name and e-mail required, the data read-only, consent required', !!supportBox && fields.filter((element) => element.required && element.type !== 'checkbox').length === 3
                && !!dataField && dataField.value.includes('GLPI: ') && dataField.value.includes('Browser: ') && !!consent && consent.required,
                fields.map((element) => element.name + (element.required ? '*' : '') + (element.readOnly ? '(ro)' : '')).join(','));
            // OK without the consent: not sent
            $('textarea[name="message"]', supportBox).value = 'The menu does not show.';
            $('input[name="name"]', supportBox).value = 'Test User';
            $('input[name="email"]', supportBox).value = 'test@example.com';
            $('[data-mm-answer="ok"]', supportBox).click();
            await wait(300);
            check('… without the consent: not sent, the box marked', supportRequests.length === 0 && consent.classList.contains('is-invalid') && !!openDialogBox());
            consent.checked = true;
            $('[data-mm-answer="ok"]', supportBox).click();
            await wait(1200);
            const sentSupport = supportRequests[0] ? JSON.parse(supportRequests[0].options.body) : {};
            check('… sent: subject, name, e-mail, the problem with the data below it, language; no cookies', supportRequests.length === 1 && supportRequests[0].options.credentials === 'omit'
                && sentSupport.name === 'Test User' && sentSupport.email === 'test@example.com' && sentSupport.subject.startsWith('Menu Manager ') && sentSupport.message.startsWith('The menu does not show.')
                && sentSupport.message.includes('GLPI: ') && ['de', 'en'].includes(sentSupport.lang), JSON.stringify(sentSupport).substring(0, 300));
            check('… answer: the support ID and the confirmation of receipt', !!openDialogBox() && dialogMessage().includes('SUP-20261029-ABCDEF') && dialogMessage().includes(texts.support_confirmation), dialogMessage());
            await answer(true);
            // No answer within 5 seconds: given up, the form again with what was entered
            supportAnswer = (options) => new Promise((resolve, reject) => options.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError'))));
            $('#mm-support-open').click();
            await wait(800);
            const secondBox = openDialogBox();
            $('textarea[name="message"]', secondBox).value = 'Second try.';
            $('input[name="name"]', secondBox).value = 'Test User';
            $('input[name="email"]', secondBox).value = 'test@example.com';
            $$('input', secondBox).find((element) => element.type === 'checkbox').checked = true;
            $('[data-mm-answer="ok"]', secondBox).click();
            await wait(6000);
            check('… no answer within 5 seconds: given up with a message', !!openDialogBox() && dialogMessage().includes(texts.support_timeout), dialogMessage());
            await answer(true);
            await wait(600);
            check('… "Try again": the form with what was entered', !!openDialogBox() && $('textarea[name="message"]', openDialogBox()).value === 'Second try.');
            await answer(false);
            window.fetch = realFetchSupport;
            window.MenuManagerEditorTest.proState('trial');
        }

        // Pro functions (trial): badges at the Pro options, crowns at the Pro buttons, the button "Pro"
        // between "Import" and "Help", the licence key in the tab "Info"
        {
            const proData = pluginData.pro || {};
            check('pro: the trial in the editor data, not frozen', proData.state === 'trial' && pluginData.pro_frozen === false, JSON.stringify(proData).substring(0, 200));
            const badgeFeatures = new Set($$('.mm-pro-badge[data-mm-pro]').map((badge) => badge.dataset.mmPro));
            check('… badges (red) at the Pro options', ['sync', 'stats', 'limits', 'period', 'required', 'embed', 'qr', 'header', 'panel', 'versions', 'appearance', 'logo', 'home', 'count', 'support'].every((feature) => badgeFeatures.has(feature))
                && $$('.mm-pro-badge[data-mm-pro]').every((badge) => badge.classList.contains('mm-pro-off')), [...badgeFeatures].join(','));
            check('… the header in the editor with its badge', !!$('#mm-header .mm-sector-head .mm-pro-badge[data-mm-pro="header"]'));
            check('… the tabs Header and Extra menu with the badge after their title, "Show in the extra menu" and the versions with theirs',
                !!$('#mm-appearance-header > h3 .mm-pro-badge[data-mm-pro="header"]') && !!$('#mm-appearance-panel > h3 .mm-pro-badge[data-mm-pro="panel"]')
                && !!$('#mm-f-panel-part .mm-pro-badge[data-mm-pro="panel"]') && !!$('label[for="mm-s-max_versions"] .mm-pro-badge[data-mm-pro="versions"]')
                && /\d/.test($('#mm-s-max_versions-pro').textContent) && !$('#mm-s-max_versions-pro').textContent.trim().endsWith('.'));
            check('… nothing locked during the trial', !$('.mm-pro-locked') && !$('#mm-header').classList.contains('mm-readonly') && !$('#mm-f-panel').disabled);
            const compareButton = $('#mm-version-compare');
            check('… crowns at the Pro buttons, inside them (the layout of the buttons unchanged)', !compareButton || (!!$('.mm-pro-mark.mm-pro-off', compareButton)
                && compareButton.getAttribute('aria-label').includes('Pro')));
            // No button "Pro" any more: the crown at the buttons with Pro functions (not at "Settings": most
            // settings are free); the note for all Pro functions from the badge at the top of the editor
            check('… no button "Pro"; no crown at "Settings"', !$('#mm-pro-open') && !$('.mm-pro-mark', $('#mm-settings-open')));
            const topBadge = $('#mm-pro-trial .mm-pro-badge');
            topBadge.click();
            await wait(500);
            const note = $('.popover.mm-pro-note');
            check('… the badge at the top shows the note for all Pro functions: the days left, "See all Pro functions", "Enter licence key"', !!note && note.textContent.includes(String(proData.days_left))
                && !!$('a.btn-success', note) && $('a.btn-success', note).hasAttribute('data-mm-pro-buy') && !!$('#mm-pro-note-licence', note) && topBadge.getAttribute('aria-expanded') === 'true');
            $('#mm-pro-note-licence', note).click();
            await wait(1200);
            // (no licence in the test instance: the field of the licensee is empty and focused first)
            check('… "Enter licence key": the settings on the tab "Licence", the field of the licensee focused (still empty)', $('#mm-settings').classList.contains('show') && $('#mm-settings-tab-licence').classList.contains('active')
                && document.activeElement === $('#mm-pro-name') && $('#mm-pro-name').value === '' && !$('.popover.mm-pro-note'));
            check('… two fields: "Licensee" before "Licence key", with their labels', !!$('label[for="mm-pro-name"]') && !!$('label[for="mm-pro-code"]')
                && !!($('#mm-pro-name').compareDocumentPosition($('#mm-pro-code')) & Node.DOCUMENT_POSITION_FOLLOWING));
            check('… tab "Info": the instance ID only as information (no copy button), "Unlock"', !!$('#mm-pro-instance') && $('#mm-pro-instance').textContent === proData.instance && proData.instance !== ''
                && !$('#mm-pro-instance-copy') && !!$('#mm-pro-unlock'));
            // The key is formatted while typing: capitals, a "-" after every five characters
            $('#mm-pro-code').value = 'k7q2m9xh4t q';
            $('#mm-pro-code').dispatchEvent(new Event('input', {bubbles: true}));
            check('… the licence key formatted while typing', $('#mm-pro-code').value === 'K7Q2M-9XH4T-Q', $('#mm-pro-code').value);
            const proNotices = [];
            const realProNotify = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message) => proNotices.push(message);
            // "Unlock" checks the fields in the browser first: nothing is sent without a name or a key
            const licenceSent = [];
            const realLicenceFetch = window.fetch;
            // (the page of this test has no GLPI session: LicenceController answers as for another licensee –
            // its server side is checked in tests/php/GlpiTest.php)
            window.fetch = (url, options) => {
                if (String(url).includes('/licence')) {
                    licenceSent.push(String((options || {}).body || ''));
                    return Promise.resolve(new Response(JSON.stringify({error: 'The licensee does not match this licence key.', field: 'name'}), {status: 422, headers: {'Content-Type': 'application/json'}}));
                }
                return realLicenceFetch(url, options);
            };
            $('#mm-pro-code').value = 'K7Q2M-9XH4T';
            $('#mm-pro-unlock').click();
            await wait(400);
            check('… "Unlock" without a licensee: its field marked, nothing sent', (document.body.textContent.includes(texts.pro_name_missing) || proNotices.includes(texts.pro_name_missing))
                && $('#mm-pro-name').classList.contains('is-invalid') && licenceSent.length === 0, proNotices.join(' | '));
            $('#mm-pro-name').value = 'Example Corp.';
            $('#mm-pro-code').value = '';
            $('#mm-pro-unlock').click();
            await wait(400);
            check('… "Unlock" without a code: the field marked, nothing sent', (document.body.textContent.includes(texts.pro_code_missing) || proNotices.includes(texts.pro_code_missing))
                && $('#mm-pro-code').classList.contains('is-invalid') && licenceSent.length === 0, proNotices.join(' | '));
            // A real key (made by Developer Labs for "Example Corp.", see tests/php/licence_keys.php) with
            // another name: refused (nothing stored), the field the answer names ("field": "name") marked
            $('#mm-pro-name').value = 'Other Corp.';
            $('#mm-pro-code').value = 'FZZZ2-222MG-TAKPN-YWFS5-UC3UT-TDX3H-4N9UK-CRJ7F-WNHFK-8YED8-V6H3R-36XYF-R6ZMP-6G3SP-3GV2U-SDLHZ-PBLWP-7H5BV-VUV5B-TBUS7-PWNFT-3KFSC-VHRH2-9QT8W-3DAFU';
            // (typing removes the marks of the earlier refusals, as for a user)
            ['#mm-pro-name', '#mm-pro-code'].forEach((selector) => $(selector).dispatchEvent(new Event('input', {bubbles: true})));
            $('#mm-pro-unlock').click();
            await wait(800);
            window.fetch = realLicenceFetch;
            window.MenuManagerDialogs.notify = realProNotify;
            check('… a key with another licensee: sent with both fields, refused, the field of the licensee marked', licenceSent.length === 1 && licenceSent[0].includes('name=Other+Corp.')
                && licenceSent[0].includes('code=FZZZ2-222MG') && $('#mm-pro-name').classList.contains('is-invalid') && !$('#mm-pro-code').classList.contains('is-invalid'), licenceSent.join(' | '));
            // "See all Pro functions" in the tab Info (an administrator who may enter licences): the server adds a
            // one-time token and the address of this GLPI (operation "buy_link"), the new tab is opened in the click and
            // gets that address – the server side is checked in tests/php/GlpiTest.php
            const buyLink = $('#mm-pro-buy');
            const buySent = [];
            const buyOpened = [];
            const realOpen = window.open;
            const realBuyFetch = window.fetch;
            const buyToken = 'a'.repeat(32);
            // (a stand-in of the new tab: records where it is sent)
            window.open = (url, target) => {
                buyOpened.push('open:' + url + ':' + target);
                return {opener: window, location: {replace: (address) => buyOpened.push(address)}};
            };
            window.fetch = (url, options) => {
                if (String(url).includes('/licence')) {
                    buySent.push(String((options || {}).body || ''));
                    return Promise.resolve(new Response(JSON.stringify({url: buyLink.href + '&return=https%3A%2F%2Fglpi.example.com&token=' + buyToken}), {status: 200, headers: {'Content-Type': 'application/json'}}));
                }
                return realBuyFetch(url, options);
            };
            // (a click the page let through would open the website: stopped after the editor's own listener)
            const buyDefaults = [];
            const stopBuy = (event) => {
                if (event.target instanceof Element && event.target.closest('a[data-mm-pro-buy]')) {
                    buyDefaults.push(event.defaultPrevented);
                    event.preventDefault();
                }
            };
            window.addEventListener('click', stopBuy);
            buyLink.click();
            await wait(400);
            const buyUrl = new URL(buyOpened[1] || 'about:blank');
            check('"See all Pro functions" (administrator): a token and the address of this GLPI from the server, the new tab opened in the click',
                !!buyLink && buySent.length === 1 && buySent[0].includes('operation=buy_link') && buySent[0].includes('origin=') && buyOpened[0] === 'open::_blank'
                && buyUrl.searchParams.get('token') === buyToken && buyUrl.searchParams.get('return') === 'https://glpi.example.com' && buyUrl.searchParams.has('version')
                && buyDefaults[0] === true, buySent.join(' | ') + ' → ' + buyOpened.join(' | '));
            // No answer of the server: the plain address in the new tab
            window.fetch = (url, options) => (String(url).includes('/licence') ? Promise.reject(new Error('offline')) : realBuyFetch(url, options));
            buyLink.click();
            await wait(400);
            check('… without an answer of the server: the plain address', buyOpened[buyOpened.length - 1] === buyLink.href && !buyLink.href.includes('token='), buyOpened.join(' | '));
            // A blocked new tab: the link opens itself (plain address, nothing asked of the server)
            window.open = () => null;
            const sentBefore = buySent.length;
            buyLink.click();
            await wait(200);
            check('… a blocked new tab: the click left to the link itself', buyDefaults[buyDefaults.length - 1] === false && buySent.length === sentBefore);
            window.removeEventListener('click', stopBuy);
            window.open = realOpen;
            window.fetch = realBuyFetch;
            $('#mm-pro-name').value = '';
            $('#mm-pro-code').value = '';
            // (the tab "Personal" again: the settings open with the tab chosen last, later tests expect it)
            $('#mm-settings-tab-options').click();
            await wait(400);
            $('#mm-settings .btn-close').click();
            await wait(800);
        }

        // Quick search: finds sub-pages under the name of their entry
        const paletteMeta = document.querySelector('meta[name="menumanager-palette"]');
        const paletteConfig = paletteMeta ? JSON.parse(paletteMeta.content) : {subpages: {}};
        const menuHrefs = new Set($$('.navbar-nav a[href]').map((a) => a.href));
        const withEntry = Object.entries(paletteConfig.subpages || {}).find(([page]) => menuHrefs.has(new URL(page, document.baseURI).href));
        if (window.MenuManagerPalette && withEntry) {
            const entryLink = $$('.navbar-nav a[href]').find((a) => a.href === new URL(withEntry[0], document.baseURI).href);
            const entryName = entryLink.textContent.replace(/\s+/g, ' ').trim();
            const subPage = withEntry[1][0];
            const found = window.MenuManagerPalette.results(entryName + ' ' + subPage.name);
            check('quick search: sub-page found with the name of its entry', found.some((result) => result.url === new URL(subPage.url, document.baseURI).href && result.section === entryName),
                entryName + ' ' + subPage.name + ' → ' + found.map((result) => result.section + '/' + result.name).join(','));
        } else {
            check('quick search: sub-pages given to the page', false, JSON.stringify(Object.keys(paletteConfig.subpages || {}).slice(0, 3)) + ' palette:' + !!window.MenuManagerPalette);
        }

        const unsavedShown = () => ['mm-unsaved-top', 'mm-unsaved-bottom'].map((id) => !document.getElementById(id).classList.contains('d-none'));
        check('no hint about unsaved changes at the start', unsavedShown().every((shown) => !shown));
        // The bottom hint is right above the "Save" button
        check('… bottom hint placed before "Save"', $('#mm-unsaved-bottom').nextElementSibling === $('#mm-save'));

        // Move the first section down with the arrow button.
        tool(sector(0), texts.move_down).click();
        check('arrow button moves a section', sectorNames()[1] === before[0] && sectorNames()[0] === before[1]);
        check('unsaved change: hint at the top and above "Save"', unsavedShown().every((shown) => shown));
        check('… the top hint has its own button "Save"', !!$('#mm-unsaved-top button#mm-save-top[value="save"]'));

        // Hide the first entry of the first section.
        const firstEntry = $('.mm-entry', sector(0));
        const hiddenName = $('.mm-name', firstEntry).textContent;
        tool(firstEntry, texts.hide).click();
        check('eye button hides an entry', $('.mm-entry', sector(0)).classList.contains('mm-is-hidden'));

        // Rename the first section in the dialog.
        tool(sector(0), texts.edit).click();
        await wait(800);
        check('dialog opens', $('#mm-dialog').classList.contains('show'));
        check('… with the cursor in the name field', document.activeElement === $('#mm-f-label'), document.activeElement && document.activeElement.id);
        check('fields for links hidden for a section', $('#mm-f-url').closest('.mm-f-link').classList.contains('d-none'));
        $('#mm-f-label').value = 'Renamed section';
        $('#mm-f-add-translation').click();
        $('.mm-t-row .mm-t-label').value = 'Umbenannt';
        $('.mm-t-row .mm-t-lang').value = 'de_DE';
        // Icon from the catalog: browse a category without typing, then filter and pick "star"
        check('icon: the current icon is the button that opens the choice (no extra button)', $('#mm-f-icon-toggle').classList.contains('mm-icon-current') && $('#mm-f-icon-toggle').contains($('#mm-f-icon-preview'))
            && $('#mm-f-icon-toggle').title === $('#mm-f-icon-toggle').getAttribute('aria-label') && $('#mm-f-icon-toggle').title !== '');
        $('#mm-f-icon-toggle').click();
        check('icon choice: cursor in the name filter', document.activeElement === $('#mm-icon-search'), document.activeElement && document.activeElement.id);
        check('icon choice opens with the catalog of GLPI', !$('#mm-icon-picker').classList.contains('d-none') && $$('.mm-icon-option').length > 50, $$('.mm-icon-option').length);
        const category = $('#mm-icon-category');
        check('icon categories offered', category.options.length > 20, category.options.length);
        category.value = category.options[1].value;
        category.dispatchEvent(new Event('change'));
        check('category shows its icons without typing', $$('.mm-icon-option').length > 0);
        category.value = '';
        $('#mm-icon-search').value = 'star';
        $('#mm-icon-search').dispatchEvent(new Event('input'));
        $('.mm-icon-option[title="star"]').click();
        check('icon chosen by clicking', $('#mm-f-icon').value === 'ti ti-star' && $('#mm-icon-picker').classList.contains('d-none'));
        check('page options not offered for sections', $('.mm-f-pageopts').classList.contains('d-none'));

        // Back to the default icon, then open the choice again: further icons load when scrolling
        const visible = (element) => !element.classList.contains('d-none') && element.offsetParent !== null;
        const grid = $('#mm-icon-grid');
        const scrollToEnd = () => {
            grid.scrollTop = grid.scrollHeight;
            grid.dispatchEvent(new Event('scroll'));
        };
        // An own icon first, so "Default icon" has something to take back
        const iconBefore = $('#mm-f-icon').value || 'ti ti-star';
        $('#mm-f-icon').value = iconBefore;
        $('#mm-f-icon-reset').click();
        check('default icon chosen', $('#mm-f-icon').value === '');
        check('… "Default icon" is a framed button, right after it "Undo" (also framed)', $('#mm-f-icon-reset').classList.contains('btn-outline-secondary')
            && !$('#mm-f-icon-reset').classList.contains('d-none') && $('#mm-f-icon-reset').textContent.trim() === texts.icon_undo_default, $('#mm-f-icon-reset').className + ' / ' + $('#mm-f-icon-reset').textContent);
        $('#mm-f-icon-reset').click();
        check('… "Undo": back to the icon chosen before, the button "Default icon" again', $('#mm-f-icon').value === iconBefore && $('#mm-f-icon-reset').textContent.trim() === texts.default_icon_button,
            $('#mm-f-icon').value);
        $('#mm-f-icon-reset').click();
        $('#mm-f-icon-toggle').click();
        const shownBefore = $$('.mm-icon-option').length;
        check('icon choice opens again with all icons, at the top', visible($('#mm-icon-picker')) && shownBefore > 0 && grid.scrollTop === 0, shownBefore);
        check('… the list scrolls (more icons than fit)', grid.scrollHeight > grid.clientHeight);
        scrollToEnd();
        check('… scrolling to the end loads more icons', $$('.mm-icon-option').length > shownBefore, shownBefore + ' -> ' + $$('.mm-icon-option').length);
        const small = Array.from(category.options).find((option) => option.value !== ''
            && Object.values(window.tablericons_definitions).filter((d) => (d.category || 'Other') === option.value).length < 100);
        category.value = small.value;
        category.dispatchEvent(new Event('change'));
        const smallCount = $$('.mm-icon-option').length;
        scrollToEnd();
        check('small category: all its icons, nothing more loaded', $$('.mm-icon-option').length === smallCount, small.value + ': ' + smallCount);
        category.value = '';
        $('#mm-icon-search').value = 'star';
        $('#mm-icon-search').dispatchEvent(new Event('input'));
        $('.mm-icon-option[title="star"]').click();
        check('icon chosen again', $('#mm-f-icon').value === 'ti ti-star');

        $('#mm-f-apply').click();
        await wait(800);
        check('name applied', sectorNames()[0] === 'Renamed section', sectorNames()[0]);
        check('"renamed" badge shown', $('.mm-sector-head', sector(0)).textContent.includes(texts.renamed));
        check('icon applied', $('.mm-sector-head .mm-icon', sector(0)).classList.contains('ti-star'));

        // The entry of the editor can be hidden like any entry (it stays reachable next to "Collapse menu")
        const editorEntry = $$('#mm-sectors .mm-entry').find((e) => $('.mm-name', e).textContent === 'Menu Manager');
        tool(editorEntry, texts.hide).click();
        await wait(300);
        const editorHidden = $$('#mm-sectors .mm-entry').find((e) => $('.mm-name', e).textContent === 'Menu Manager');
        check('editor entry can be hidden', editorHidden.classList.contains('mm-is-hidden'));
        tool(editorHidden, texts.show).click();
        await wait(300);
        const editorEntryNow = $$('#mm-sectors .mm-entry').find((e) => $('.mm-name', e).textContent === 'Menu Manager');
        tool(editorEntryNow, texts.edit).click();
        await wait(800);
        check('… its dialog offers no other page', $('#mm-f-url').closest('.mm-f-link').classList.contains('d-none'));
        $('#mm-dialog .btn-close').click();
        await wait(800);

        // New own section; a name is required.
        $('#mm-add-sector').click();
        await wait(800);
        check('"Add section": cursor in the name field', document.activeElement === $('#mm-f-label'), document.activeElement && document.activeElement.id);
        check('… a text colour for sections too', !$('#mm-f-color-part').classList.contains('d-none'));
        $('#mm-f-apply').click();
        check('own section needs a name', !!fieldMessage());
        $('#mm-f-label').value = 'My section';
        $('#mm-f-apply').click();
        await wait(800);
        const last = sectorNames().length - 1;
        check('own section added at the end', sectorNames()[last] === 'My section', sectorNames().join(','));
        check('empty section shows a hint', $('.mm-empty', sector(last)) !== null);

        // Own link in the new section; the address is checked.
        tool(sector(last), texts.add_link).click();
        await wait(800);
        $('#mm-f-label').value = 'Wiki';
        $('#mm-f-url').value = 'javascript:alert(1)';
        // Applied while another tab is shown: the tab of the address comes back
        $('#mm-f-tab-rights').click();
        await wait(400);
        $('#mm-f-apply').click();
        check('invalid address rejected', messageText(fieldMessage()) === texts.url_invalid);
        const errorHelp = $('.mm-message-help', fieldMessage());
        check('… the message links to the section about addresses in the help', !!errorHelp && errorHelp.dataset.mmHelp === 'links-address', errorHelp ? errorHelp.dataset.mmHelp : 'no link');
        check('… its tab "Target" shown, the address marked red, the cursor in it', $('#mm-f-tab-goal').classList.contains('active') && $('#mm-f-goal').classList.contains('show')
            && $('#mm-f-url').classList.contains('is-invalid') && document.activeElement === $('#mm-f-url'));
        const setUrl = (url) => {
            $('#mm-f-url').value = url;
            $('#mm-f-url').dispatchEvent(new Event('input'));
        };
        setUrl('/front/ticket.php');
        check('… the mark goes when the address is changed', !$('#mm-f-url').classList.contains('is-invalid'));
        check('page of GLPI: embedding not offered', $('#mm-f-target-embed').disabled);
        check('page of GLPI: page options offered', !$('.mm-f-pageopts').classList.contains('d-none'));
        check('page of GLPI: no placeholders offered', $('#mm-f-placeholder-hint').classList.contains('d-none'));
        setUrl('https://wiki.example.com');
        check('other website: placeholders for the user data offered', !$('#mm-f-placeholder-hint').classList.contains('d-none') && $('#mm-f-placeholders').textContent.includes('{login}'));
        $('#mm-f-target-blank').click();
        check('website in a new tab: page options not offered', $('.mm-f-pageopts').classList.contains('d-none'));
        check('line above the website: not offered for a new tab', $('#mm-f-bar-part').classList.contains('d-none'));
        $('#mm-f-target-embed').click();
        check('embedded: option for the line above the website, on by default', !$('#mm-f-bar-part').classList.contains('d-none') && $('#mm-f-bar').checked);
        $('#mm-f-bar').checked = false;
        check('embedded website: page options offered', !$('#mm-f-target-embed').disabled && !$('.mm-f-pageopts').classList.contains('d-none'));
        // Own text colour: choosing a colour switches it on
        check('text colour offered for a link, off by default', !$('#mm-f-color-part').classList.contains('d-none') && !$('#mm-f-color-on').checked && $('#mm-f-color').classList.contains('mm-inactive'));
        $('#mm-f-color').value = '#aa3300';
        $('#mm-f-color').dispatchEvent(new Event('input'));
        check('… choosing a colour switches it on', $('#mm-f-color-on').checked && !$('#mm-f-color').classList.contains('mm-inactive'));
        $('#mm-f-noheader').checked = true;
        // Page option "Hide the menus": offered for embedded websites too
        check('"Hide the menus" offered for an embedded website, off by default', !$('#mm-f-hidemenus').closest('.mm-f-pageopts').classList.contains('d-none') && !$('#mm-f-hidemenus').checked);
        $('#mm-f-hidemenus').checked = true;
        // Page option "Hide the footer": offered there too, off by default (left off here)
        check('"Hide the footer" offered for an embedded website, off by default', !$('#mm-f-nofooter').closest('.mm-f-pageopts').classList.contains('d-none') && !$('#mm-f-nofooter').checked);
        $('#mm-f-apply').click();
        await wait(800);
        check('own link added', entryNames(last).join(',') === 'Wiki', entryNames(last).join(','));
        check('… its name in its colour in the editor', getComputedStyle($('.mm-entry .mm-name', sector(last))).color === 'rgb(170, 51, 0)', getComputedStyle($('.mm-entry .mm-name', sector(last))).color);
        tool($('.mm-entry', sector(last)), texts.edit).click();
        await wait(800);
        check('… the dialog shows the colour', $('#mm-f-color-on').checked && $('#mm-f-color').value === '#aa3300');
        $('#mm-f-color-on').click();
        $('#mm-f-apply').click();
        await wait(800);
        check('… switched off: the colour of the menu again', !$('.mm-entry .mm-name', sector(last)).getAttribute('style'));
        tool($('.mm-entry', sector(last)), texts.edit).click();
        await wait(800);
        $('#mm-f-color').value = '#aa3300';
        $('#mm-f-color').dispatchEvent(new Event('input'));
        $('#mm-f-apply').click();
        await wait(800);
        // Two page options (without navigation, menus hidden): one badge "Options (2)" naming them
        check('marked as embedded, without navigation and with the menus hidden', $('.mm-entry', sector(last)).textContent.includes(texts.badge_embed)
            && $$('.badge', $('.mm-entry', sector(last))).some((b) => b.title.includes(texts.badge_noheader) && b.title.includes(texts.badge_hidemenus)));
        check('… and without the line above', $('.mm-entry', sector(last)).textContent.includes(texts.badge_nobar));

        // Limits besides the profiles: groups and entities as GLPI has them, the period
        const pageData = JSON.parse($('#mm-data').textContent);
        // Without a tab chosen before (the dialog opens with the tab chosen last, see below)
        localStorage.removeItem('menumanager.dialogTab');
        $('.mm-name', $('.mm-entry', sector(last))).click();
        await wait(800);
        check('tabs: "General" shown first (name, translations, icon, colour only); "Target" with the address and the page options', $('#mm-f-tab-main').classList.contains('active')
            && $('#mm-f-main').classList.contains('show') && !$('#mm-f-tabs').classList.contains('d-none') && $('#mm-f-goal').contains($('#mm-f-url')) && $('#mm-f-goal').contains($('#mm-f-noheader')) && $('#mm-f-goal').contains($('#mm-f-hidemenus'))
            && !$('#mm-f-main').contains($('#mm-f-url')) && !$('#mm-f-main').contains($('#mm-f-description')) && $('#mm-f-main').contains($('#mm-f-icon')) && $('#mm-f-main').contains($('#mm-f-color')),
            $$('#mm-f-tabs .nav-link').map((tab) => tab.id).join(','));
        // The row of tabs stays at the top while the content below it scrolls (a low dialog here)
        {
            const dialogBody = $('#mm-dialog .modal-body');
            dialogBody.style.maxHeight = '220px';
            dialogBody.style.overflowY = 'auto';
            dialogBody.scrollTop = dialogBody.scrollHeight;
            await wait(100);
            const rowTop = $('#mm-f-tabs').getBoundingClientRect().top;
            const bodyTop = dialogBody.getBoundingClientRect().top;
            check('… the row of tabs stays visible at the top while the dialog scrolls', dialogBody.scrollTop > 0 && getComputedStyle($('#mm-f-tabs').parentElement).position === 'sticky'
                && rowTop >= bodyTop - 1 && rowTop <= bodyTop + 40, Math.round(rowTop) + ' / ' + Math.round(bodyTop) + ' / ' + dialogBody.scrollTop);
            dialogBody.scrollTop = 0;
            dialogBody.style.maxHeight = '';
            dialogBody.style.overflowY = '';
        }
        check('dialog: period offered, groups and entities if GLPI has some', !$('.mm-f-period-part').classList.contains('d-none')
            && $('.mm-f-groups-part').classList.contains('d-none') === (Object.keys(pageData.groups).length === 0)
            && $('.mm-f-entities-part').classList.contains('d-none') === (Object.keys(pageData.entities).length === 0),
            JSON.stringify({open: $('#mm-dialog').classList.contains('show'), period: $('.mm-f-period-part').className, groups: Object.keys(pageData.groups || {}).length, entities: Object.keys(pageData.entities || {}).length}));
        check('period: GLPI\'s date picker (shown in GLPI\'s date format), if GLPI loaded it', typeof window.flatpickr !== 'function'
            || ($('#mm-f-from')._flatpickr && $('#mm-f-from')._flatpickr.config.altFormat === (pageData.date_format_js || 'Y-m-d') && $('#mm-f-from')._flatpickr.altInput !== undefined));
        check('… a filter only for long lists', $('#mm-f-entities-filter').classList.contains('d-none') === (Object.keys(pageData.entities).length <= 8));
        $('#mm-f-from').value = '2027-02-01';
        $('#mm-f-until').value = '2027-01-01';
        // A name typed in as well: a refused "Apply" must not take it over (checked below)
        $('#mm-f-label').value = 'Name of a refused apply';
        // The user is at the end of the dialog when applying (a low dialog, so it scrolls)
        $('#mm-dialog .modal-body').style.maxHeight = '150px';
        $('#mm-dialog .modal-body').style.overflowY = 'auto';
        $('#mm-dialog .modal-body').scrollTop = $('#mm-dialog .modal-body').scrollHeight;
        const scrolledDown = $('#mm-dialog .modal-body').scrollTop > 0;
        $('#mm-f-apply').click();
        check('period ending before it begins: refused, its tab "Display" shown', messageText(fieldMessage()) === texts.period_invalid && $('#mm-f-tab-display').classList.contains('active') && $('#mm-f-display').classList.contains('show'));
        check('… both date fields marked, the cursor in the end', [$('#mm-f-from'), $('#mm-f-until')].every((input) => ((input._flatpickr && input._flatpickr.altInput) || input).classList.contains('is-invalid'))
            && document.activeElement === (($('#mm-f-until')._flatpickr && $('#mm-f-until')._flatpickr.altInput) || $('#mm-f-until')));
        const periodBox = fieldMessage().getBoundingClientRect();
        const dialogBox = $('#mm-dialog .modal-body').getBoundingClientRect();
        check('… the message right at the field, in view', scrolledDown && periodBox.top >= dialogBox.top - 1 && periodBox.top < dialogBox.bottom, JSON.stringify({top: periodBox.top, from: dialogBox.top, to: dialogBox.bottom}));
        $('#mm-dialog .modal-body').style.maxHeight = '';
        $('#mm-dialog .modal-body').style.overflowY = '';
        // Refused: nothing of the entry was changed (closed and opened again, the dialog shows the
        // entry as it is stored)
        $('#mm-dialog .btn-close').click();
        await wait(800);
        $('.mm-name', $('.mm-entry', sector(last))).click();
        await wait(800);
        check('… nothing changed by the refused "Apply" (the name typed with it not taken over)', $('#mm-f-label').value !== 'Name of a refused apply'
            && !$$('#mm-sectors .mm-name').some((name) => name.textContent === 'Name of a refused apply'), $('#mm-f-label').value);
        $('#mm-f-from').value = '2000-01-01';
        $('#mm-f-until').value = '2000-01-31';
        $('#mm-f-apply').click();
        await wait(800);
        check('expired period: marked', $('.mm-entry', sector(last)).textContent.includes(texts.badge_expired));
        // Dates as GLPI shows them (date format of the user: 0 = YYYY-MM-DD, 1 = DD-MM-YYYY, 2 = MM-DD-YYYY), never with slashes
        const shownPeriod = {0: '2000-01-01', 1: '01-01-2000', 2: '01-01-2000'}[pageData.date_format || 0];
        check('… dates in the date format of GLPI', $('.mm-entry', sector(last)).textContent.includes(shownPeriod) && !$('.mm-entry', sector(last)).textContent.includes('/2000'));
        $('.mm-name', $('.mm-entry', sector(last))).click();
        await wait(800);
        check('… shown again in the dialog', $('#mm-f-from').value === '2000-01-01' && $('#mm-f-until').value === '2000-01-31');
        $('#mm-f-from').value = '';
        $('#mm-f-until').value = '';
        $('#mm-f-apply').click();
        await wait(800);
        check('… removed: no mark', !$('.mm-entry', sector(last)).textContent.includes(texts.badge_expired));
        // Only an end in the future: visible from today
        const now = new Date();
        const todayText = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
        $('.mm-name', $('.mm-entry', sector(last))).click();
        await wait(800);
        $('#mm-f-until').value = '2999-12-31';
        $('#mm-f-apply').click();
        await wait(800);
        $('.mm-name', $('.mm-entry', sector(last))).click();
        await wait(800);
        check('only an end: today taken as the beginning', $('#mm-f-from').value === todayText && $('#mm-f-until').value === '2999-12-31', $('#mm-f-from').value);
        $('#mm-f-from').value = '';
        $('#mm-f-until').value = '';
        $('#mm-f-apply').click();
        await wait(800);
        // A new link uses none of the more options: no number on the tab; the tab opens by a click
        localStorage.removeItem('menumanager.dialogTab');
        tool(sector(last), texts.add_link).click();
        await wait(800);
        check('new link: "General" shown, no number on "Display" and "Rights"', $('#mm-f-tab-main').classList.contains('active') && $('#mm-f-display-count').classList.contains('d-none')
            && $('#mm-f-rights-count').classList.contains('d-none'));
        $('#mm-f-tab-display').click();
        await wait(600);
        check('… "Display" opened by a click: tooltip, shortcut, mark, start page', $('#mm-f-display').classList.contains('show') && !$('#mm-f-main').classList.contains('show')
            && isVisibleElement($('#mm-f-description')) && isVisibleElement($('#mm-f-shortcut')) && $('#mm-f-display').contains($('#mm-f-tag')) && $('#mm-f-display').contains($('#mm-f-home')));
        // Four tabs; "Rights" last: who sees the link (profiles, groups, entities, right, users, period)
        const tabOrder = $$('#mm-f-tabs .nav-link').map((tab) => tab.id);
        check('new link: tabs "General", "Target", "Display", "Rights", the limits who sees it on "Rights"',
            tabOrder.join(',') === 'mm-f-tab-main,mm-f-tab-goal,mm-f-tab-display,mm-f-tab-rights' && !$('#mm-f-tab-rights-item').classList.contains('d-none')
            && $('#mm-f-rights').contains($('#mm-f-profiles')) && $('#mm-f-rights').contains($('#mm-f-right')) && $('#mm-f-rights').contains($('#mm-f-users-input'))
            && $('#mm-f-display').contains($('#mm-f-from')) && $('#mm-f-rights').contains($('#mm-f-required')), tabOrder.join(','));
        $('#mm-f-tab-rights').click();
        await wait(400);
        check('… opened by a click', $('#mm-f-rights').classList.contains('show') && !$('#mm-f-display').classList.contains('show'));
        // A text instead of an address: the address parts go, the text field comes
        $('#mm-f-tab-goal').click();
        await wait(300);
        $('#mm-f-label').value = 'Opening hours';
        $('#mm-f-content-text').checked = true;
        $('#mm-f-content-text').dispatchEvent(new Event('change'));
        check('text instead of an address: text field shown, address, "Choose in GLPI" and "Open" hidden', isVisibleElement($('#mm-f-text')) && !isVisibleElement($('#mm-f-url'))
            && $('#mm-f-search-part').classList.contains('d-none') && !isVisibleElement($('#mm-f-target-self')));
        $('#mm-f-apply').click();
        await wait(300);
        check('… without a text: refused, the text field marked', messageText(fieldMessage()) === texts.text_required && $('#mm-f-text').classList.contains('is-invalid'));
        $('#mm-f-text').innerText = 'Mo–Fr 8–17\nPhone 1234';
        check('… option "Without title" next to "A text in a dialog", off for a link with its name shown', isVisibleElement($('#mm-f-notitle')) && !$('#mm-f-notitle').checked);
        $('#mm-f-apply').click();
        await wait(800);
        const textEntry = $$('.mm-entry', sector(last)).find((item) => $('.mm-name', item).textContent === 'Opening hours');
        check('… applied: badge "Text" with the beginning of the text', !!textEntry && $$('.badge', textEntry).some((b) => b.textContent === texts.badge_text)
            && textEntry.textContent.includes('Mo–Fr 8–17 Phone 1234'));
        $('.mm-name', textEntry).click();
        await wait(800);
        check('… opened again: "A text" chosen, the text with its line break', $('#mm-f-content-text').checked && $('#mm-f-text').innerText.trim() === 'Mo–Fr 8–17\nPhone 1234', $('#mm-f-text').innerHTML);
        check('… not chosen by the user: nothing stored (it follows "icon only")', !Object.prototype.hasOwnProperty.call(window.MenuManagerEditorTest.nodeOf(textEntry), 'notitle'));
        $('#mm-f-notitle').checked = true;
        $('#mm-f-notitle').dispatchEvent(new Event('change'));
        $('#mm-f-apply').click();
        await wait(800);
        const textEntryAgain = $$('.mm-entry', sector(last)).find((item) => $('.mm-name', item).textContent === 'Opening hours');
        check('… ticked by the user: stored as chosen', !!textEntryAgain && window.MenuManagerEditorTest.nodeOf(textEntryAgain).notitle === true);
        $('.mm-name', textEntryAgain).click();
        await wait(800);
        check('… opened again: ticked', $('#mm-f-notitle').checked);
        $('#mm-f-content-url').checked = true;
        $('#mm-f-content-url').dispatchEvent(new Event('change'));
        check('… back to an address: the address parts again', isVisibleElement($('#mm-f-url')) && !isVisibleElement($('#mm-f-text')));
        $('#mm-dialog .btn-close').click();
        await wait(800);
        // Two steps back: "Without title" ticked, then the text link added
        $('#mm-undo').click();
        await wait(100);
        $('#mm-undo').click();
        await wait(300);
        // "Show QR code": only for other websites, e-mail and phone links; stored when switched on
        tool(sector(last), texts.add_link).click();
        await wait(800);
        $('#mm-f-tab-goal').click();
        await wait(300);
        $('#mm-f-label').value = 'QR link';
        const qrShownFor = async (url) => {
            $('#mm-f-url').value = url;
            $('#mm-f-url').dispatchEvent(new Event('input'));
            await wait(600);
            return !$('#mm-f-qr-part').classList.contains('d-none');
        };
        const qrShown = [await qrShownFor('https://example.com/qr'), await qrShownFor('mailto:it@example.com'), await qrShownFor('tel:+41 44 123'), await qrShownFor('/front/ticket.php'), await qrShownFor('')];
        check('"Show QR code": shown for a website, an e-mail and a phone link, not for a page of GLPI or an empty address', JSON.stringify(qrShown) === '[true,true,true,false,false]', JSON.stringify(qrShown));
        await qrShownFor('https://example.com/qr');
        $('#mm-f-qr').checked = true;
        $('#mm-f-qr').dispatchEvent(new Event('change'));
        await wait(700);
        check('… switched on: a preview of the code from the server', ($('#mm-f-qr-preview').getAttribute('src') || '').endsWith('/plugins/menumanager/qr?data=' + encodeURIComponent('https://example.com/qr')), $('#mm-f-qr-preview').getAttribute('src'));
        $('#mm-f-content-text').checked = true;
        $('#mm-f-content-text').dispatchEvent(new Event('change'));
        await wait(600);
        check('… not for a text in a dialog', $('#mm-f-qr-part').classList.contains('d-none'));
        $('#mm-f-content-url').checked = true;
        $('#mm-f-content-url').dispatchEvent(new Event('change'));
        $('#mm-f-apply').click();
        await wait(800);
        const qrEntry = $$('.mm-entry', sector(last)).find((item) => $('.mm-name', item).textContent === 'QR link');
        check('… applied: stored, with a badge', !!qrEntry && window.MenuManagerEditorTest.nodeOf(qrEntry).qr === true && $$('.badge', qrEntry).some((b) => b.textContent === texts.badge_qr));
        $('.mm-name', qrEntry).click();
        await wait(800);
        check('… opened again: switched on', $('#mm-f-qr').checked && !$('#mm-f-qr-part').classList.contains('d-none'));
        $('#mm-f-url').value = '/front/ticket.php';
        $('#mm-f-url').dispatchEvent(new Event('input'));
        $('#mm-f-apply').click();
        await wait(800);
        const qrEntryInternal = $$('.mm-entry', sector(last)).find((item) => $('.mm-name', item).textContent === 'QR link');
        check('… a page of GLPI: not stored any more', !!qrEntryInternal && !Object.prototype.hasOwnProperty.call(window.MenuManagerEditorTest.nodeOf(qrEntryInternal), 'qr'));
        // Two steps back: the change to a page of GLPI, then the link added
        $('#mm-undo').click();
        await wait(100);
        $('#mm-undo').click();
        await wait(300);
        // The tab chosen last opens again – for any section or entry (in the browser)
        tool(sector(last), texts.add_link).click();
        await wait(800);
        $('#mm-f-tab-display').click();
        await wait(400);
        $('#mm-dialog .btn-close').click();
        await wait(800);
        // The tab chosen last opens again – for any section or entry (in the browser)
        tool(sector(0), texts.edit).click();
        await wait(800);
        check('… the tab chosen last opens again, also for another section', $('#mm-f-display').classList.contains('show') && $('#mm-f-tab-display').classList.contains('active'));
        $('#mm-f-tab-main').click();
        await wait(400);
        $('#mm-dialog .btn-close').click();
        await wait(800);
        // Usage statistics: the number of clicks next to the entries (when switched on)
        check('clicks shown next to the entries while the statistics are on', !pageData.stats || !pageData.stats.enabled
            || ($('.mm-entry .mm-clicks', sector(0)) !== null && $('.mm-entry .mm-clicks', sector(last)).textContent === texts.clicks.replace('%d', '0')));
        // On a section in the colours of its menu: the number in the text colour of the menu (readable)
        const clicksBadge = $('.mm-entry .mm-clicks', sector(0));
        check('… on a coloured section in the text colour of the menu, not grey', !clicksBadge || !sector(0).classList.contains('mm-look')
            || getComputedStyle(clicksBadge).color === getComputedStyle(sector(0)).color, clicksBadge ? getComputedStyle(clicksBadge).color + ' / ' + getComputedStyle(sector(0)).color : '');

        // A drag that is cancelled (Escape, dropped outside the editor: no "drop"): back to its place
        {
            const cancelled = $$('.mm-entry', sector(1))[1];
            const namesBefore = entryNames(1).join(',');
            $('.mm-handle', cancelled).dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
            const cancelTransfer = new DataTransfer();
            cancelled.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: cancelTransfer}));
            const cancelTarget = $('.mm-sector-head', sector(last));
            const cancelBox = cancelTarget.getBoundingClientRect();
            cancelTarget.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: cancelTransfer, clientX: cancelBox.left + 10, clientY: cancelBox.bottom + 40}));
            cancelled.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: cancelTransfer}));
            await wait(300);
            check('cancelled drag: the entry goes back to its place', entryNames(1).join(',') === namesBefore && !entryNames(last).includes($('.mm-name', cancelled).textContent),
                entryNames(1).join(',') + ' / ' + entryNames(last).join(','));
        }

        // A finger drags too (Pointer Events of type "touch" on the grip): the entry moves to the place
        // under the finger, lifting it drops; undone right after
        {
            const touched = $$('.mm-entry', sector(1))[1];
            const touchedName = $('.mm-name', touched).textContent;
            const firstName = entryNames(1)[0];
            const touchHandle = $('.mm-handle', touched);
            // Shown in the window (a finger can only point at what is shown)
            touched.scrollIntoView({block: 'center'});
            await wait(100);
            const above = $$('.mm-entry', sector(1))[0].getBoundingClientRect();
            const pointer = (type, x, y) => new PointerEvent(type, {bubbles: true, cancelable: true, pointerId: 7, pointerType: 'touch', isPrimary: true, clientX: x, clientY: y});
            touchHandle.dispatchEvent(pointer('pointerdown', 5, 5));
            touchHandle.dispatchEvent(pointer('pointermove', above.left + 40, above.top + 3));
            touchHandle.dispatchEvent(pointer('pointerup', above.left + 40, above.top + 3));
            await wait(300);
            check('touch: a finger on the grip moves the entry to the place under it', entryNames(1)[0] === touchedName && entryNames(1)[1] === firstName, entryNames(1).slice(0, 3).join(','));
            $('#mm-undo').click();
            await wait(300);
            check('… "Undo" puts it back', entryNames(1)[1] === touchedName);
        }

        // Drag the second entry of section 1 into the new section (HTML5 drag events).
        const dragged = $$('.mm-entry', sector(1))[1];
        const draggedName = $('.mm-name', dragged).textContent;
        const handle = $('.mm-handle', dragged);
        handle.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
        const transfer = new DataTransfer();
        dragged.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: transfer}));
        const target = $('.mm-sector-head', sector(last));
        const box = target.getBoundingClientRect();
        target.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: transfer, clientX: box.left + 10, clientY: box.bottom + 40}));
        target.dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: transfer}));
        dragged.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: transfer}));
        check('drag and drop moves an entry into another section', entryNames(last).includes(draggedName), entryNames(last).join(','));
        check('… and removes it from the old one', !entryNames(1).includes(draggedName));
        check('moved entry shows its GLPI section', $$('.mm-entry', sector(last)).some((e) => e.textContent.includes('←')));

        // Drag an entry into an empty section, with the events Firefox sends: "dragenter" must be
        // cancelled, otherwise Firefox sends no "dragover" to the editor and nothing can be dropped.
        $('#mm-add-sector').click();
        await wait(800);
        $('#mm-f-label').value = 'Empty target';
        $('#mm-f-apply').click();
        await wait(800);
        const emptyIndex = sectorNames().length - 1;
        const emptyZone = $('.mm-empty', sector(emptyIndex));
        check('new section shows the drop zone with its hint', emptyZone !== null && emptyZone.getBoundingClientRect().height >= 40 && emptyZone.textContent === texts.empty_sector, emptyZone && emptyZone.textContent);
        const dragged2 = $$('.mm-entry', sector(1))[0];
        const dragged2Name = $('.mm-name', dragged2).textContent;
        $('.mm-handle', dragged2).dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
        const transfer3 = new DataTransfer();
        dragged2.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: transfer3}));
        // Firefox sends the events to the text node of the hint, not to the element
        const emptyText = emptyZone.firstChild;
        const accepted = !emptyText.dispatchEvent(new DragEvent('dragenter', {bubbles: true, cancelable: true, dataTransfer: transfer3}));
        check('dragging into the editor is allowed ("dragenter" cancelled, needed by Firefox)', accepted);
        // Near the bottom edge of the window the page scrolls by itself
        // GLPI scrolls an inner container (or the page): the nearest scrollable parent of the editor
        let scroller = $('#mm-editor').parentElement;
        while (scroller && scroller !== document.body && !(['auto', 'scroll'].includes(getComputedStyle(scroller).overflowY) && scroller.scrollHeight > scroller.clientHeight)) {
            scroller = scroller.parentElement;
        }
        if (!scroller || scroller === document.body) {
            scroller = document.scrollingElement;
        }
        scroller.scrollTop = 0;
        const canScroll = scroller.scrollHeight > scroller.clientHeight;
        emptyZone.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: transfer3, clientY: window.innerHeight - 5}));
        check('… the page scrolls near the bottom edge', !canScroll || scroller.scrollTop > 0, scroller.scrollTop);
        const zoneBox = emptyZone.getBoundingClientRect();
        const overAccepted = !emptyText.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: transfer3, clientY: zoneBox.top + zoneBox.height / 2}));
        check('… "dragover" on the text of the hint accepted (Firefox)', overAccepted && emptyText.nodeType === Node.TEXT_NODE);
        check('… the target section is marked', sector(emptyIndex).querySelector('.mm-entries').classList.contains('mm-drop-target'));
        emptyZone.dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: transfer3}));
        dragged2.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: transfer3}));
        check('entry dropped into the empty section', entryNames(emptyIndex).join(',') === dragged2Name && $('.mm-empty', sector(emptyIndex)) === null, entryNames(emptyIndex).join(','));
        check('… no mark left', $$('.mm-drop-target').length === 0);
        scroller.scrollTop = 0;

        // A link dragged from GLPI's menu on the left and dropped on a section of the editor
        const editorData = JSON.parse($('#mm-data').textContent);
        const native = editorData.layout.sectors.flatMap((s) => s.entries).find((e) => !e.custom && e.npage && !entryNames(emptyIndex).includes(e.title) && !entryNames(last).includes(e.title)
            && $$('.mm-entry .mm-name').some((n) => n.textContent === e.title));
        const menuLink = (url, html, moz) => {
            const transfer = new DataTransfer();
            if (moz) {
                transfer.setData('text/x-moz-url', moz);
            }
            transfer.setData('text/uri-list', url);
            transfer.setData('text/plain', url);
            if (html) {
                transfer.setData('text/html', html);
            }
            return transfer;
        };
        const dropOn = (element, transfer) => {
            element.scrollIntoView({block: 'center', behavior: 'instant'});
            const box = element.getBoundingClientRect();
            const options = {bubbles: true, cancelable: true, dataTransfer: transfer, clientX: box.left + 20, clientY: box.bottom - 2};
            // Firefox sends the events to the text node under the pointer
            const node = element.firstChild && element.firstChild.nodeType === Node.TEXT_NODE ? element.firstChild : element;
            const entered = !node.dispatchEvent(new DragEvent('dragenter', options));
            const over = !node.dispatchEvent(new DragEvent('dragover', options));
            const marked = !!element.closest('.mm-sector').querySelector('.mm-entries.mm-drop-target');
            const dropped = !node.dispatchEvent(new DragEvent('drop', options));
            return {entered, over, marked, dropped};
        };
        const glpiUrl = (page) => new URL((editorData.root_doc || '') + page, document.baseURI).href;
        const result1 = dropOn($('.mm-entry .mm-name', sector(emptyIndex)), menuLink(glpiUrl(native.npage) + (native.npage.includes('?') ? '&' : '?') + 'mm_view=collapse', '<a href="x">' + native.title + '</a>'));
        check('link of the menu accepted over the editor (also on text, as in Firefox)', result1.entered && result1.over && result1.marked && result1.dropped, JSON.stringify(result1));
        check('… the entry of the menu moved there (not added twice)', entryNames(emptyIndex).includes(native.title)
            && $$('.mm-entry .mm-name').filter((n) => n.textContent === native.title).length === 1, entryNames(emptyIndex).join(','));
        // The same entry of GLPI's menu dropped on the footer: an own link there, the entry stays in its section
        const footerHead = $('#mm-footer .mm-sector-head .mm-name') || $('#mm-footer .mm-sector-head');
        if (footerHead) {
            const footerBefore = $$('#mm-footer .mm-entry').length;
            dropOn(footerHead, menuLink(glpiUrl(native.npage), '<a href="x">' + native.title + '</a>'));
            check('… dropped on the footer: an own link to it there, the entry stays in its section', $$('#mm-footer .mm-entry').length === footerBefore + 1
                && $$('#mm-footer .mm-entry .mm-name').some((n) => n.textContent === native.title) && entryNames(emptyIndex).includes(native.title),
                $$('#mm-footer .mm-entry .mm-name').map((n) => n.textContent).join(','));
            $('#mm-undo').click();
            await wait(300);
        }
        // A page of the menu whose address has brackets (search criteria): recognized, not added twice
        const bracketed = editorData.layout.sectors.flatMap((s) => s.entries).find((e) => !e.custom && e.npage && /[\[\]]/.test(e.npage));
        if (bracketed) {
            const before = $$('.mm-entry .mm-name').filter((n) => n.textContent === bracketed.title).length;
            dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink(glpiUrl(bracketed.npage) + '&mm_view=collapse', '<a>' + bracketed.title + '</a>'));
            check('page with brackets in its address recognized (moved, not added twice)', $$('.mm-entry .mm-name').filter((n) => n.textContent === bracketed.title).length === before, bracketed.npage);
        } else {
            // Without such an entry in this GLPI: an own link with brackets keeps its address unchanged
            dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink(glpiUrl('/front/ticket.php?criteria[0][field]=12&mm_view=collapse'), '<a>Bracket page</a>'));
            check('address with brackets kept as it is (only the page options removed)', $$('.mm-entry', sector(emptyIndex)).some((e) => e.textContent.includes('/front/ticket.php?criteria[0][field]=12') && !e.textContent.includes('mm_view')));
        }
        dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink('https://example.org/handbook', '<meta charset="utf-8"><a href="https://example.org/handbook">  Company handbook </a>'));
        check('other website: new own link named after the link text', $$('.mm-entry', sector(emptyIndex)).some((e) => $('.mm-name', e).textContent === 'Company handbook' && e.textContent.includes('https://example.org/handbook')));
        // A link with an icon (e.g. from the user menu): the icon is taken over, without the classes
        // for spacing
        const iconEntry = (name) => $$('.mm-entry', sector(emptyIndex)).find((e) => $('.mm-name', e).textContent === name);
        dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink(glpiUrl('/front/preference.php?x=icon'), '<a href="x"><i class="ti ti-user-cog me-1"></i> Settings with icon</a>'));
        check('icon of the dropped link taken over', !!iconEntry('Settings with icon') && $('i.mm-icon', iconEntry('Settings with icon')).className === 'mm-icon ti ti-user-cog',
            iconEntry('Settings with icon') ? $('i.mm-icon', iconEntry('Settings with icon')).className : 'missing');
        // Without HTML of the link (some browsers): the icon of the same link on this page
        const pageLink = document.createElement('a');
        pageLink.href = glpiUrl('/front/user.form.php?x=page');
        pageLink.innerHTML = '<i class="ti ti-id-badge-2 fa-fw"></i>Profile';
        document.body.append(pageLink);
        dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink(glpiUrl('/front/user.form.php?x=page'), '', glpiUrl('/front/user.form.php?x=page') + '\nProfile from the page'));
        check('… without HTML: the icon of the same link on the page', !!iconEntry('Profile from the page') && $('i.mm-icon', iconEntry('Profile from the page')).className === 'mm-icon ti ti-id-badge-2',
            iconEntry('Profile from the page') ? $('i.mm-icon', iconEntry('Profile from the page')).className : 'missing');
        pageLink.remove();
        dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink('https://example.org/moz', '', 'https://example.org/moz\nFirefox link'));
        check('… name from Firefox\'s link data', entryNames(emptyIndex).includes('Firefox link'));
        dropOn($('.mm-sector-head .mm-name', sector(emptyIndex)), menuLink(glpiUrl('/front/notaninmenu.php?x=1'), '<a>Custom page</a>'));
        check('page of GLPI not in the menu: own link to it, without the address of GLPI', $$('.mm-entry', sector(emptyIndex)).some((e) => $('.mm-name', e).textContent === 'Custom page' && e.textContent.includes('/front/notaninmenu.php?x=1') && !e.textContent.includes('://')));
        // Plain text (no link): nothing happens (GLPI itself may cancel "dragover" on the page for
        // its file uploads, so only the result is checked)
        const plainText = new DataTransfer();
        plainText.setData('text/plain', 'just text');
        const countBefore = $$('#mm-sectors .mm-entry').length;
        const head = $('.mm-sector-head', sector(emptyIndex));
        head.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: plainText}));
        const textMarked = $$('.mm-drop-target').length > 0;
        head.dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: plainText}));
        check('plain text is not taken', !textMarked && $$('#mm-sectors .mm-entry').length === countBefore);
        check('… no mark left', $$('.mm-drop-target').length === 0);

        // Firefox starts no drag from elements with "user-select: none": the grip of a section and
        // the header around it must allow it
        const sectionHandle = $('.mm-sector-head .mm-handle', sector(0));
        check('section grip can start a drag in Firefox (no "user-select: none")', getComputedStyle(sectionHandle).userSelect !== 'none'
            && getComputedStyle($('.mm-sector-head', sector(0))).userSelect !== 'none', getComputedStyle($('.mm-sector-head', sector(0))).userSelect);

        // Drag a section to the top.
        document.scrollingElement.scrollTop = 0;
        const lastSection = sector(last);
        $('.mm-handle', lastSection).dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
        const transfer2 = new DataTransfer();
        lastSection.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: transfer2}));
        const top = sector(0).getBoundingClientRect();
        sector(0).dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: transfer2, clientY: top.top + 2}));
        // Firefox sends some "dragover" events in between to the list of sections, with the position
        // in the page (here: below the window): ignored, the section stays at the top
        const orderAtTop = sectorNames().join('|');
        $('#mm-sectors').dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: transfer2, clientX: top.left + 10, clientY: window.innerHeight + 900}));
        check('… a "dragover" of Firefox with the position in the page does not move it to the end', sectorNames().join('|') === orderAtTop, sectorNames().slice(0, 3).join(','));
        // Dropped in the editor (a browser sends "drop" there; without it the drag counts as cancelled)
        sector(0).dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: transfer2}));
        lastSection.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: transfer2}));
        check('drag and drop moves a section', sectorNames()[0] === 'My section', sectorNames().slice(0, 3).join(','));

        // Separator: a heading in the own section, no icon or address in the dialog
        tool(sector(0), texts.add_separator).click();
        await wait(800);
        check('separator dialog: no icon, address or page options', $('.mm-f-icon-part').classList.contains('d-none')
            && $('.mm-f-link').classList.contains('d-none') && $('.mm-f-pageopts').classList.contains('d-none'));
        $('#mm-f-label').value = 'Group';
        $('#mm-f-apply').click();
        await wait(800);
        check('heading added to the section', entryNames(0).includes('Group') && $$('.mm-entry', sector(0)).some((e) => e.textContent.includes(texts.heading)));

        // Profiles: offered for own links in the layout for all profiles
        const wikiEntry = $$('.mm-entry', sector(0)).find((e) => $('.mm-name', e).textContent === 'Wiki');
        tool(wikiEntry, texts.edit).click();
        await wait(800);
        const profileBoxes = $$('#mm-f-profiles input');
        check('profile choice offered for an own link', !$('.mm-f-profiles-part').classList.contains('d-none') && profileBoxes.length > 0, profileBoxes.length);
        profileBoxes[0].checked = true;
        check('"Reset to GLPI default" not offered for own entries', $('#mm-f-reset-default').classList.contains('d-none'));
        $('#mm-f-apply').click();
        await wait(800);
        const profileName = $('label[for="' + profileBoxes[0].id + '"]').textContent;
        check('limited link marked with its profile', $$('.mm-entry', sector(0)).some((e) => e.textContent.includes(texts.badge_profiles.replace('%s', profileName))), profileName);

        // Imported with profiles none of which exists here ("lost_profiles", set by the import – given
        // here by hand): marked with their names; showing it asks first, as it would be visible to all
        const lostRow = () => $$('.mm-entry', sector(0)).find((e) => $('.mm-name', e).textContent === 'Wiki');
        const lostNode = () => window.MenuManagerEditorTest.nodeOf(lostRow());
        Object.assign(lostNode(), {profiles: [], lost_profiles: ['Gone profile'], hidden: true});
        window.MenuManagerEditorTest.render();
        check('profiles not found on import: marked with their names', $$('.badge', lostRow()).some((b) => b.textContent === texts.badge_lost_profiles.replace('%s', 'Gone profile')));
        tool(lostRow(), texts.show).click();
        for (let tries = 0; tries < 30 && !dialogMessage(); tries++) {
            await wait(100);
        }
        const lostQuestion = dialogMessage();
        await answer(false);
        check('… showing it asks first in a dialog of the plugin; cancelled, it stays hidden', lostQuestion === texts.lost_profiles_show.replace('%s', 'Wiki (Gone profile)') && lostNode().hidden, lostQuestion);
        tool(lostRow(), texts.show).click();
        await answer(true);
        check('… confirmed: shown (still marked)', !lostNode().hidden && (lostNode().lost_profiles || []).length === 1);
        // Profiles chosen again in its dialog: the mark ends
        tool(lostRow(), texts.edit).click();
        await wait(800);
        $$('#mm-f-profiles input')[0].checked = true;
        $('#mm-f-apply').click();
        await wait(800);
        check('… profiles chosen again: the mark ends', lostNode().lost_profiles === undefined && lostNode().profiles.length === 1
            && !$$('.badge', lostRow()).some((b) => b.textContent.startsWith(texts.badge_lost_profiles.split('%s')[0])), JSON.stringify(lostNode()));

        // "Reset to GLPI default" for an entry of GLPI: name and icon back in the dialog fields
        const glpiEntry = $$('#mm-sectors .mm-entry').find((e) => !e.textContent.includes(texts.custom_link) && !e.textContent.includes(texts.heading));
        tool(glpiEntry, texts.edit).click();
        await wait(800);
        $('#mm-f-label').value = 'Temporary';
        $('#mm-f-noheader').checked = true;
        $('#mm-f-hidemenus').checked = true;
        $('#mm-f-nofooter').checked = true;
        check('"Reset to GLPI default" offered for entries of GLPI', !$('#mm-f-reset-default').classList.contains('d-none'));
        $('#mm-f-reset-default').click();
        check('… clears name and options', $('#mm-f-label').value === '' && !$('#mm-f-noheader').checked && !$('#mm-f-hidemenus').checked && !$('#mm-f-nofooter').checked && $('#mm-f-icon').value === '');
        $('#mm-dialog .btn-close').click();
        await wait(800);

        // Entry of GLPI: another page of GLPI (a saved search), in a new tab
        tool(glpiEntry, texts.edit).click();
        await wait(800);
        check('entry of GLPI: address offered, its own page in gray', !$('#mm-f-url').closest('.mm-f-link').classList.contains('d-none') && $('#mm-f-url').placeholder.startsWith('/'), $('#mm-f-url').placeholder);
        check('… no embedding, no placeholders', $('#mm-f-target-embed').closest('.form-check').classList.contains('d-none') && $('#mm-f-placeholder-hint').classList.contains('d-none'));
        const searchOption = $$('#mm-f-search option').find((option) => option.textContent === 'UI-Search');
        check('saved searches offered, grouped by type', searchOption && searchOption.parentElement.tagName === 'OPTGROUP', $$('#mm-f-search option').length);
        $('#mm-f-search').value = searchOption.value;
        $('#mm-f-search').dispatchEvent(new Event('change'));
        check('choosing a saved search fills in the address', $('#mm-f-url').value === searchOption.value && /savedsearch\.php\?action=load&id=\d+$/.test(searchOption.value), $('#mm-f-url').value);
        setUrl('https://evil.example.com');
        $('#mm-f-apply').click();
        check('… another website is refused', messageText(fieldMessage()) === texts.url_internal);
        setUrl(searchOption.value);
        check('… the saved search is shown as chosen again', $('#mm-f-search').value === searchOption.value);
        check('saved search: number of results offered', !$('#mm-f-count-part').classList.contains('d-none'));
        $('#mm-f-count').checked = true;
        $('#mm-f-target-blank').click();
        $('#mm-f-apply').click();
        await wait(800);
        const changedEntry = $$('#mm-sectors .mm-entry').find((e) => e.textContent.includes(texts.badge_other_page));
        check('entry marked "other page" with the name of the saved search, new tab', changedEntry && changedEntry.textContent.includes(texts.saved_search.replace('%s', 'UI-Search')) && changedEntry.textContent.includes(texts.badge_newtab));
        check('… and "number of results"', changedEntry && changedEntry.textContent.includes(texts.badge_count));
        const changedName = changedEntry ? $('.mm-name', changedEntry).textContent : '';
        tool(changedEntry, texts.edit).click();
        await wait(800);
        // The button says what it did (else it would seem to do nothing when all is GLPI's already)
        const resetDialogNotices = [];
        const notifyDialog = window.MenuManagerDialogs.notify;
        window.MenuManagerDialogs.notify = (message) => resetDialogNotices.push(message);
        $('#mm-f-reset-default').click();
        check('"Reset to GLPI default" also clears the page and the tab', $('#mm-f-url').value === '' && $('#mm-f-target-self').checked && !$('#mm-f-count').checked);
        check('… other page: no number of results offered', $('#mm-f-count-part').classList.contains('d-none'));
        $('#mm-f-reset-default').click();
        window.MenuManagerDialogs.notify = notifyDialog;
        check('… with a message: reset, then "nothing to reset"', resetDialogNotices.join('|') === texts.reset_default_done + '|' + texts.reset_default_nothing, resetDialogNotices.join(' | '));
        $('#mm-dialog .btn-close').click();
        await wait(800);

        // Preview "View as profile": the server is replaced by a fixed answer here; the request
        // must carry the layout of the editor (with unsaved changes) and the chosen profile.
        const realFetch = window.fetch;
        let previewRequest = null;
        window.fetch = (url, options) => {
            previewRequest = {url: String(url), body: new URLSearchParams(options.body)};
            return Promise.resolve(new Response(JSON.stringify({profiles_id: 4, sectors: [
                {title: 'Preview section', icon: 'ti ti-star', entries: [
                    {title: 'Entry A', icon: 'ti ti-link', separator: false, heading: false, newtab: true, count: true},
                    {title: 'Head', icon: '', separator: true, heading: true, newtab: false, count: false},
                    {title: '', icon: '', separator: true, heading: false, newtab: false, count: false},
                ]},
            ]}), {status: 200, headers: {'Content-Type': 'application/json'}}));
        };
        $('#mm-preview-open').click();
        await wait(800);
        check('preview opens with the menu', $('#mm-preview').classList.contains('show') && $('#mm-preview-menu').textContent.includes('Entry A'));
        check('… new tab, number, heading and line shown', $('#mm-preview-menu .mm-pv-newtab') && $('#mm-preview-menu .mm-pv-badge') && $('#mm-preview-menu .mm-pv-heading') && $('#mm-preview-menu .mm-pv-line'));
        check('… the layout of the editor is sent, with unsaved changes', previewRequest && previewRequest.url.endsWith('/plugins/menumanager/preview')
            && JSON.parse(previewRequest.body.get('layout')).sectors.some((s) => s.label === 'Renamed section') && previewRequest.body.get('scope') === 'central');
        check('… profiles to choose (layout for all profiles)', !$('#mm-preview-profile-part').classList.contains('d-none') && $('#mm-preview-profile').options.length > 0);
        const otherProfile = $('#mm-preview-profile').options[$('#mm-preview-profile').options.length - 1].value;
        $('#mm-preview-profile').value = otherProfile;
        $('#mm-preview-profile').dispatchEvent(new Event('change'));
        await wait(300);
        check('… another profile chosen: loaded again for it', previewRequest.body.get('profiles_id') === otherProfile);
        // The menus at the edges, the user menu between them: the preview uses the whole width
        const previewBody = $('#mm-preview .modal-body').getBoundingClientRect();
        const menusBox = $('#mm-preview-menu').getBoundingClientRect();
        const menuBoxes = $$('#mm-preview-menu > .mm-preview-menu, #mm-preview-menu > .mm-preview-usermenu').map((box) => box.getBoundingClientRect());
        check('… the whole width of the dialog: first menu at its left edge, last box at its right edge', window.innerWidth < 992 || (menuBoxes.length >= 2
            && Math.abs(menuBoxes[0].left - menusBox.left) < 2 && Math.abs(menuBoxes[menuBoxes.length - 1].right - menusBox.right) < 2
            && menusBox.width > previewBody.width - 60), menuBoxes.map((box) => Math.round(box.left) + '-' + Math.round(box.right)).join(',') + ' in ' + Math.round(menusBox.left) + '-' + Math.round(menusBox.right));
        // The header with a link showing its icon only ("icon_only")
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({profiles_id: 4, glpi: {bg: '#ffffff', fg: '#1f2937', logo: '', image: '', veil: 0, font: 0, find: false, collapse: false}, sectors: [],
            header: {fixed: false, align: 'spread', items: [{kind: 'link', title: 'Wiki', icon: 'ti ti-book', newtab: false, icon_only: true}, {kind: 'link', title: 'Plain', icon: 'ti ti-home', newtab: false}]}, header_look: {}}),
        {status: 200, headers: {'Content-Type': 'application/json'}}));
        $('#mm-preview-profile').dispatchEvent(new Event('change'));
        await wait(300);
        const pvHeaderItems = $$('#mm-preview-menu .mm-preview-header .mm-pv-footer-item');
        check('… header: a link with "Icon only" shows its icon, the name as tooltip; the others their name', pvHeaderItems.length === 2
            && pvHeaderItems[0].classList.contains('mm-pv-icon-only') && !pvHeaderItems[0].querySelector('span') && pvHeaderItems[0].title === 'Wiki' && !!pvHeaderItems[0].querySelector('.ti-book')
            && !pvHeaderItems[1].classList.contains('mm-pv-icon-only') && pvHeaderItems[1].textContent.includes('Plain'), pvHeaderItems.map((item) => item.outerHTML).join(' | '));
        window.fetch = () => Promise.resolve(new Response('', {status: 403}));
        $('#mm-preview-profile').dispatchEvent(new Event('change'));
        await wait(300);
        check('… error shown if it cannot be loaded', !$('#mm-preview-error').classList.contains('d-none'));
        check('… without sections of the extra menu: one menu, no hint', !$('#mm-preview-menu .mm-preview-panel') && $('#mm-preview-panel-hint').classList.contains('d-none'));
        // Sections marked for the extra menu: second column on its side, in its colours
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({profiles_id: 4,
            glpi: {bg: '#ffffff', fg: '#1f2937', logo: 'palette', image: '', veil: 0, font: 16, find: true, collapse: true},
            panel: {bg: '#ffffff', fg: '#1f2937', logo: '', image: '/x.png', veil: 50, font: 0, find: false, collapse: true, side: 'left'}, sectors: [
            // (many entries: the footer must stay in view below the menus all the same)
            {title: 'Main section', icon: 'ti ti-star', panel: false, entries: Array.from({length: 80}, (unused, index) => ({title: 'Entry ' + index, icon: 'ti ti-star', badge: ''}))},
            {title: 'New empty section', icon: 'ti ti-folder', panel: false, empty: true, entries: []},
            {title: 'Extra section', icon: 'ti ti-tool', panel: true, entries: []},
        ], footer: {fixed: false, align: 'spread', items: [{kind: 'link', title: 'Imprint', icon: '', url: '#', blank: false}]}, footer_look: {}}), {status: 200, headers: {'Content-Type': 'application/json'}}));
        $('#mm-preview-profile').dispatchEvent(new Event('change'));
        await wait(300);
        const pvPanel = $('#mm-preview-menu .mm-preview-panel');
        const pvFooter = $('#mm-preview-menu .mm-preview-footer').getBoundingClientRect();
        check('… the caption of the footer names its height', $('#mm-preview-menu .mm-preview-footer:not(.mm-preview-header) .mm-pv-caption').textContent.endsWith('(40 px)'),
            $('#mm-preview-menu .mm-preview-footer:not(.mm-preview-header) .mm-pv-caption').textContent);
        check('… the footer below the menus, in view however long they are', pvFooter.height > 0 && pvFooter.bottom <= $('#mm-preview .modal-body').getBoundingClientRect().bottom + 1,
            pvFooter.bottom + ' / ' + $('#mm-preview .modal-body').getBoundingClientRect().bottom);
        check('… extra menu shown as its own column with its sections, GLPI\'s menu without them', pvPanel && pvPanel.textContent.includes('Extra section') && !pvPanel.textContent.includes('Main section')
            && $('#mm-preview-menu .mm-preview-menu:not(.mm-preview-panel)').textContent.includes('Main section') && !$('#mm-preview-menu .mm-preview-menu:not(.mm-preview-panel)').textContent.includes('Extra section'));
        check('… on its side (left: menu of GLPI on the right), the user menu between them, in its colours, with the hint', $('#mm-preview-menu').firstElementChild === pvPanel
            && !!pvPanel.nextElementSibling && pvPanel.nextElementSibling.classList.contains('mm-preview-usermenu') && pvPanel.style.backgroundColor === 'rgb(255, 255, 255)'
            && !$('#mm-preview-panel-hint').classList.contains('d-none') && $('#mm-preview .modal-dialog').classList.contains('modal-xl'));
        const pvGlpi = $('#mm-preview-menu .mm-preview-menu:not(.mm-preview-panel)');
        check('… own section without entries: shown dimmed, with the hint that it shows in the menu once it has entries', $('.mm-pv-empty', pvGlpi) !== null
            && $('.mm-pv-empty', pvGlpi).textContent.includes('New empty section') && $('.mm-pv-empty .mm-pv-hint', pvGlpi).textContent === texts.preview_empty);
        check('… as the menus look: logo of GLPI fitting the colour, "Find menu", "Collapse menu", font size', ($('.mm-pv-logo img', pvGlpi) || {}).src.includes('logo-GLPI-100-black.png')
            && $('.mm-pv-find', pvGlpi) !== null && $('.mm-pv-collapse', pvGlpi) !== null && pvGlpi.style.getPropertyValue('--mm-pv-font') === '16px');
        check('… extra menu: no logo, no "Find menu", background image, the arrow of "Collapse menu" towards its side', $('.mm-pv-logo', pvPanel) === null && $('.mm-pv-find', pvPanel) === null
            && pvPanel.style.backgroundImage.includes('/x.png') && $('.mm-pv-collapse', pvPanel).classList.contains('mm-pv-collapse-end') === false && $('.mm-pv-collapse', pvGlpi).classList.contains('mm-pv-collapse-end'));
        window.fetch = realFetch;
        $('#mm-preview .btn-close').click();
        await wait(800);

        // Search and collapsing
        const search = $('#mm-search');
        search.value = 'wiki';
        search.dispatchEvent(new Event('input'));
        const visibleEntries = $$('#mm-sectors .mm-entry').filter((e) => !e.classList.contains('d-none') && !e.closest('.mm-sector').classList.contains('d-none'));
        check('search shows only matching entries', visibleEntries.length >= 1 && visibleEntries.every((e) => e.textContent.toLowerCase().includes('wiki')), visibleEntries.length);
        search.value = '';
        search.dispatchEvent(new Event('input'));
        check('… and all again when cleared', $$('.mm-entry.d-none').length === 0);
        $('.mm-collapse', sector(1)).click();
        // The list glides shut (as the menus at the edge), then it is gone
        await wait(100);
        const folding = $('.mm-entries', sector(1));
        check('section collapsing: its list glides shut (animated, still in view meanwhile)', !sector(1).classList.contains('mm-is-collapsed')
            && folding.getAnimations().length === 1 && folding.offsetParent !== null);
        // Near the end it is (almost) shut: not held up by the least height of a list (2.5rem)
        await wait(250);
        check('… near the end almost shut (the least height of a list does not hold it)', folding.getBoundingClientRect().height < 12, String(folding.getBoundingClientRect().height));
        await wait(200);
        check('section collapsed', sector(1).classList.contains('mm-is-collapsed') && $('.mm-entries', sector(1)).offsetParent === null && $('.mm-entries', sector(1)).style.overflow === '');
        // A click on the header of a section toggles it, a click on its buttons does not
        $('.mm-collapse', sector(1)).click();
        check('arrow expands it again (glides open)', !sector(1).classList.contains('mm-is-collapsed') && $('.mm-entries', sector(1)).getAnimations().length === 1);
        await wait(450);
        $('.mm-sector-head', sector(1)).click();
        await wait(450);
        check('click on the section header collapses it', sector(1).classList.contains('mm-is-collapsed'));
        $('.mm-sector-head .mm-name', sector(1)).click();
        await wait(450);
        check('… and expands it again (also on its name)', !sector(1).classList.contains('mm-is-collapsed'));
        tool(sector(1), texts.move_down).click();
        check('… buttons in the header do not toggle', !sector(1).classList.contains('mm-is-collapsed') && !sector(2).classList.contains('mm-is-collapsed'));
        tool(sector(2), texts.move_up).click();
        // The name of an entry opens its dialog
        $('.mm-entry .mm-name-link', sector(1)).click();
        await wait(800);
        check('click on the name of an entry opens its dialog', $('#mm-dialog').classList.contains('show') && $('#mm-dialog-title').textContent.startsWith(texts.edit_entry));
        // The name of the entry after the title, in brackets and not bold
        check('dialog title: the name of the entry in brackets, not bold', /^\(.+\)$/.test($('#mm-dialog-title .fw-normal')?.textContent || ''));
        $('#mm-dialog .btn-close').click();
        await wait(800);
        $('.mm-collapse', sector(1)).click();
        await wait(450);
        const toggleAll = $('#mm-toggle-all');
        check('one section collapsed: the button collapses all', toggleAll.title === texts.collapse_all);
        // Wide window (the test runs with 1400 px): the tools of the menu with their names, not only icons
        check('… the tools carry their names in wide windows (collapse all, help, settings)', toggleAll.textContent.trim() === texts.collapse_all_short
            && $('#mm-help-open').textContent.trim() !== '' && $('#mm-settings-open').textContent.trim() !== ''
            && $('#mm-help-open span').getBoundingClientRect().width > 0, toggleAll.textContent + ' / ' + $('#mm-help-open').textContent);
        toggleAll.click();
        await wait(450);
        check('collapse all', $$('#mm-sectors > .mm-sector').filter((e) => $('.mm-entries', e)).every((e) => e.classList.contains('mm-is-collapsed')));
        check('… now the button expands all', toggleAll.title === texts.expand_all);
        toggleAll.click();
        check('expand all', $$('#mm-sectors > .mm-sector.mm-is-collapsed').length === 0 && toggleAll.title === texts.collapse_all);

        // Save: the hidden field gets the layout as JSON (submission itself is stopped here).
        const form = $('#mm-form');
        let submitter = null;
        form.addEventListener('submit', (event) => {
            // Only what is really sent: the editor holds the form back while it asks (dialogs)
            if (!event.defaultPrevented) {
                submitter = event.submitter;
            }
            event.preventDefault();
        });

        // "Apply and save" in the dialog: applies the change and submits the form as "Save"
        tool($('.mm-entry', sector(2)), texts.edit).click();
        await wait(800);
        $('#mm-f-label').value = 'Saved at once';
        $('#mm-f-apply-save').click();
        await wait(800);
        check('"Apply and save": change applied, dialog closed', entryNames(2)[0] === 'Saved at once' && !$('#mm-dialog').classList.contains('show'), entryNames(2)[0]);
        check('… and the menu saved', submitter !== null && submitter.value === 'save' && $('#mm-layout').value.includes('Saved at once'));
        check('… hints about unsaved changes gone after saving', unsavedShown().every((shown) => !shown));
        // Invalid input: nothing is applied or saved, the dialog stays open with the error
        const linksBefore = $$('#mm-sectors .mm-entry').length;
        tool(sector(0), texts.add_link).click();
        await wait(800);
        $('#mm-f-label').value = 'Invalid';
        $('#mm-f-url').value = 'javascript:alert(1)';
        submitter = null;
        $('#mm-f-apply-save').click();
        await wait(800);
        check('… not saved while the input is invalid', submitter === null && $('#mm-dialog').classList.contains('show') && $$('#mm-sectors .mm-entry').length === linksBefore);
        $('#mm-dialog .btn-close').click();
        await wait(800);

        form.requestSubmit($('button[value="save"]', form));
        const layout = JSON.parse($('#mm-layout').value);
        const own = layout.sectors[0];
        check('saved: separator with its name', layout.sectors[0].entries.some((e) => e.kind === 'separator' && e.label === 'Group'));
        check('saved: link limited to a profile', layout.sectors[0].entries.some((e) => e.label === 'Wiki' && Array.isArray(e.profiles) && e.profiles.length === 1));
                check('saved: own section first', own.custom === true && own.label === 'My section' && /^c[a-z0-9]{10}$/.test(own.id), own.id);
        const wiki = own.entries.find((e) => e.custom && e.label === 'Wiki') || {};
        check('saved: own link, embedded, without navigation and line above', wiki.url === 'https://wiki.example.com' && wiki.target === 'embed' && wiki.noheader === true && wiki.hidemenus === true && wiki.collapse === false && wiki.bar === false);
        check('saved: moved entry', own.entries.some((e) => !e.custom && e.title === draggedName));
        const renamed = layout.sectors[1];
        check('saved: renamed section with translation and icon', renamed.label === 'Renamed section' && renamed.labels.de_DE === 'Umbenannt' && renamed.icon === 'ti ti-star');
        check('saved: hidden entry', renamed.entries.some((e) => e.hidden && e.title === hiddenName));
        check('saved: order of sections', layout.sectors[2].title === before[0], layout.sectors[2].title);
        const allEntries = layout.sectors.flatMap((s) => s.entries);
        check('saved: entry of GLPI with a saved search in a new tab, with its number', allEntries.some((e) => !e.custom && e.title === changedName && /savedsearch\.php/.test(e.url) && e.target === 'blank' && e.count === true), changedName);

        // "Delete all" versions: only the unnamed ones or all, each with a confirmation
        const unnamedButton = $('button[value="delete_unnamed_versions"]');
        const allButton = $('button[value="delete_versions"]');
        if ($('#mm-version')) {
            const oneButton = $('button[value="delete_version"]');
            check('versions: one bin with the chosen version, the unnamed ones or all, each with a confirmation', oneButton && unnamedButton && allButton
                && [oneButton, unnamedButton, allButton].every((b) => b.dataset.mmConfirm !== '' && b.closest('.dropdown-menu')) && $('#mm-versions-delete .ti-trash'));
            $('#mm-versions-delete').click();
            await wait(300);
            check('… the bin opens the menu', $('#mm-versions-delete').nextElementSibling.classList.contains('show'));
            // The confirmation (a dialog of the plugin, not the browser's) names the version
            submitter = null;
            oneButton.click();
            await wait(600);
            const chosenText = $('#mm-version').selectedOptions[0].textContent.trim();
            const asked = dialogMessage();
            check('… deleting one version: a dialog of the plugin names it', asked.includes('"' + chosenText + '"') && !asked.includes('%s')
                && $('[data-mm-answer="ok"]', openDialogBox()).classList.contains('btn-danger'), asked);
            await answerAll(false);
            check('… "Cancel": nothing sent', submitter === null && !openDialogBox());
            allButton.click();
            const answered = await answerAll(true);
            check('… "OK" (also to "discard changes?"): the operation is sent', submitter !== null && submitter.value === 'delete_versions', answered + ' dialogs');
        } else {
            check('versions: no "Delete all" without versions', !unnamedButton && !allButton);
        }

        // Deleting an own link: asked in a dialog of the plugin (red button); "Cancel" keeps it
        const ownLink = $$('#mm-sectors .mm-entry').find((e) => e.textContent.includes(texts.custom_link) && tool(e, texts.delete));
        const ownLinkName = $('.mm-name', ownLink).textContent;
        const countOwn = () => $$('.mm-entry .mm-name').filter((n) => n.textContent === ownLinkName).length;
        const ownBefore = countOwn();
        tool(ownLink, texts.delete).click();
        await wait(600);
        check('deleting an own link: dialog with a red "Delete"', dialogMessage() === texts.confirm_delete && $('[data-mm-answer="ok"]', openDialogBox()).classList.contains('btn-danger')
            && $('[data-mm-answer="ok"]', openDialogBox()).textContent === texts.delete);
        await answer(false);
        check('… "Cancel" keeps it', countOwn() === ownBefore && !openDialogBox());
        tool($$('#mm-sectors .mm-entry').find((e) => $('.mm-name', e).textContent === ownLinkName), texts.delete).click();
        await answer(true);
        check('… "Delete" removes it', countOwn() === ownBefore - 1);

        // "Reset to GLPI default" of a section of GLPI (own sections have no such button)
        const resetIndex = sectors_of_dom().findIndex((item) => tool(item, texts.reset_section) && $$('.mm-entry', item).filter((e) => !e.textContent.includes(texts.custom_link)).length >= 2);
        check('reset: offered for sections of GLPI only', resetIndex >= 0 && sectors_of_dom().every((item) => !tool(item, texts.reset_section) || !$('.mm-sector-head', item).textContent.includes(texts.custom_sector)));
        if (resetIndex >= 0) {
            const resetName = () => $('.mm-sector-head .mm-name', sector(resetIndex)).textContent;
            const originalNames = entryNames(resetIndex).filter((name) => !$$('.mm-entry', sector(resetIndex)).find((e) => $('.mm-name', e).textContent === name).textContent.includes(texts.custom_link));
            // Changes: renamed, an entry hidden, one moved to another section, an own link added
            tool(sector(resetIndex), texts.edit).click();
            await wait(800);
            $('#mm-f-label').value = 'Renamed for reset';
            $('#mm-f-apply').click();
            await wait(800);
            // Two entries of GLPI that are shown now (an earlier check may have hidden one)
            const shownNames = originalNames.filter((name) => !$$('.mm-entry', sector(resetIndex)).find((e) => $('.mm-name', e).textContent === name).classList.contains('mm-is-hidden'));
            const firstGlpi = $$('.mm-entry', sector(resetIndex)).find((e) => $('.mm-name', e).textContent === shownNames[0]);
            tool(firstGlpi, texts.hide).click();
            const movedGlpi = $$('.mm-entry', sector(resetIndex)).find((e) => $('.mm-name', e).textContent === shownNames[1]);
            tool(movedGlpi, texts.edit).click();
            await wait(800);
            $('#mm-f-sector').value = String(resetIndex === 0 ? 1 : 0);
            $('#mm-f-apply').click();
            await wait(800);
            tool(sector(resetIndex), texts.add_link).click();
            await wait(800);
            $('#mm-f-label').value = 'Gone after reset';
            $('#mm-f-url').value = 'https://example.org/reset';
            $('#mm-f-url').dispatchEvent(new Event('input'));
            $('#mm-f-apply').click();
            await wait(800);
            tool(sector(resetIndex), texts.reset_section).click();
            await wait(600);
            check('… asked first (red button "Reset", not "Delete")', dialogMessage() === texts.reset_section_confirm && $('[data-mm-answer="ok"]', openDialogBox()).classList.contains('btn-danger')
                && $('[data-mm-answer="ok"]', openDialogBox()).textContent.trim() === texts.reset_ok);
            await answer(true);
            const afterNames = entryNames(resetIndex);
            check('… name of GLPI again (no "renamed"), entries of GLPI back (also the moved one), shown, own link deleted', !$('.mm-sector-head', sector(resetIndex)).textContent.includes(texts.renamed) && resetName() !== 'Renamed for reset'
                && originalNames.every((name) => afterNames.includes(name)) && !afterNames.includes('Gone after reset')
                && !$$('.mm-entry', sector(resetIndex)).some((e) => e.classList.contains('mm-is-hidden'))
                && !entryNames(resetIndex === 0 ? 1 : 0).includes(shownNames[1]), resetName() + ': ' + afterNames.join(','));
            // Nothing (more) to reset: only a short message, no question
            const resetNotices = [];
            const notifyBefore = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message) => resetNotices.push(message);
            tool(sector(resetIndex), texts.reset_section).click();
            await wait(600);
            window.MenuManagerDialogs.notify = notifyBefore;
            check('… a second time: "nothing to reset", no question', resetNotices.includes(texts.reset_nothing) && !openDialogBox(), resetNotices.join(' | '));
        }

        // An entry of GLPI that GLPI's menu does not have (any more): marked, with the reason as
        // tooltip, and removable from the layout (only in the editor here, nothing is saved)
        const missing = $$('#mm-sectors .mm-entry').find((e) => e.textContent.includes(texts.not_available));
        if (missing) {
            const missingName = $('.mm-name', missing).textContent;
            check('entry not in GLPI\'s menu: marked with the reason as tooltip, removable', $$('.badge', missing).some((b) => b.title === texts.not_available_hint) && !!tool(missing, texts.remove_missing));
            tool(missing, texts.remove_missing).click();
            await answer(true);
            check('… removed from the layout', !$$('#mm-sectors .mm-entry .mm-name').some((n) => n.textContent === missingName));
        } else {
            check('entry not in GLPI\'s menu: none in this layout (nothing to check)', true);
        }

        // The user menu (right "Change user menu"): a section at the top, highlighted, not movable
        const userSection = $('#mm-usermenu');
        if (userSection) {
            check('user menu: section above the sections, without grip or arrows', userSection.nextElementSibling === $('#mm-sectors') && !$('.mm-sector-head .mm-handle', userSection)
                && !tool(userSection, texts.move_up) && $$('.mm-entry', userSection).length >= 7);
            const wasCollapsed = userSection.classList.contains('mm-is-collapsed');
            $('.mm-collapse', userSection).click();
            await wait(450);
            check('… collapsed and expanded with its arrow', $('#mm-usermenu').classList.contains('mm-is-collapsed') !== wasCollapsed);
            if ($('#mm-usermenu').classList.contains('mm-is-collapsed')) {
                $('.mm-collapse', $('#mm-usermenu')).click();
                await wait(450);
            }
            const userEntries = () => $$('.mm-entry .mm-name', $('#mm-usermenu')).map((n) => n.textContent);
            // An entry of GLPI there: name and icon only (no other page, no section)
            const language = $$('.mm-entry', userSection).find((e) => $('i.mm-icon', e).className.includes('ti-language'));
            tool(language, texts.edit).click();
            await wait(800);
            check('… entry of GLPI: no address, no section; the language keeps its text', $('#mm-f-url').closest('.mm-f-link').classList.contains('d-none')
                && $('#mm-f-sector').closest('.mm-f-entry').classList.contains('d-none') && $('#mm-f-label').readOnly);
            check('… no choice how it opens (only for "Help")', $('#mm-f-help-part').classList.contains('d-none'));
            $('#mm-dialog .btn-close').click();
            await wait(800);
            // "Help": opens in the same tab (GLPI), a new tab, embedded or in a pop-up window
            // (the user menu looked up each time: the editor draws it anew after "Apply", and an
            // element of the old drawing is no longer in the page – events on it reach nothing)
            const helpEntry = () => $$('.mm-entry', $('#mm-usermenu')).find((e) => $('i.mm-icon', e).className.includes('ti-help'));
            tool(helpEntry(), texts.edit).click();
            await wait(800);
            check('… "Help": five ways to open, "same tab (default)" chosen', !$('#mm-f-help-part').classList.contains('d-none') && $$('input[name="mm-f-help-target"]').length === 5 && $('#mm-f-help-target-self').checked && !!$('#mm-f-help-target-modal'));
            $('#mm-f-help-target-popup').checked = true;
            $('#mm-f-apply').click();
            await wait(800);
            tool(helpEntry(), texts.edit).click();
            await wait(800);
            check('… chosen "pop-up window" kept', $('#mm-f-help-target-popup').checked);
            $('#mm-f-reset-default').click();
            check('… "Reset to GLPI default" sets it back', $('#mm-f-help-target-self').checked);
            $('#mm-dialog .btn-close').click();
            await wait(800);
            // Own link: stays in the user menu
            tool($('#mm-usermenu'), texts.add_link).click();
            await wait(800);
            check('… new own link: no section to choose', $('#mm-f-sector').closest('.mm-f-entry').classList.contains('d-none'));
            $('#mm-f-label').value = 'User wiki';
            $('#mm-f-url').value = 'https://wiki.example.com';
            $('#mm-f-url').dispatchEvent(new Event('input'));
            $('#mm-f-apply').click();
            await wait(800);
            check('… own link added at the end of the user menu, not in the main menu', userEntries()[userEntries().length - 1] === 'User wiki'
                && !$$('#mm-sectors .mm-entry .mm-name').some((n) => n.textContent === 'User wiki'));
            // Dragging between the user menu and the main menu (synthetic drag events: grip pressed,
            // dragstart, dragover on the list aimed at, optionally drop, dragend)
            const dragInto = (item, list, drop) => {
                $('.mm-handle', item).dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
                const transfer = new DataTransfer();
                item.dispatchEvent(new DragEvent('dragstart', {bubbles: true, dataTransfer: transfer}));
                const box = list.getBoundingClientRect();
                list.dispatchEvent(new DragEvent('dragover', {bubbles: true, cancelable: true, dataTransfer: transfer, clientX: box.left + 10, clientY: box.top + 5}));
                if (drop) {
                    list.dispatchEvent(new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer: transfer}));
                }
                item.dispatchEvent(new DragEvent('dragend', {bubbles: true, dataTransfer: transfer}));
            };
            const dragNotices = [];
            const notifyDrag = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message) => dragNotices.push(message);
            // An entry of GLPI's user menu ("Help") stays in it, with a message
            dragInto(helpEntry(), $('.mm-entries', sector(0)), true);
            check('… entries of GLPI\'s user menu cannot be dragged into the main menu (message)', !!helpEntry() && !!helpEntry().closest('#mm-usermenu')
                && dragNotices.includes(texts.usermenu_entry_stays), dragNotices.join(' | '));
            // An own link of the user menu moves into the main menu, and back
            const userEntry = () => $$('.mm-entry').find((e) => $('.mm-name', e).textContent === 'User wiki');
            dragInto(userEntry(), $('.mm-entries', sector(0)), true);
            await wait(300);
            check('… its own links can be dragged into the main menu', !!userEntry() && !!userEntry().closest('#mm-sectors'));
            dragInto(userEntry(), $('.mm-entries', $('#mm-usermenu')), true);
            await wait(300);
            check('… and back into the user menu', !!userEntry() && !!userEntry().closest('#mm-usermenu'));
            window.MenuManagerDialogs.notify = notifyDrag;
            // Sent with the layout when saving
            const umLink = $$('.mm-entry', $('#mm-usermenu')).find((e) => $('.mm-name', e).textContent === 'User wiki');
            tool(umLink, texts.delete).click();
            await answer(true);
            check('… own link deleted again', !$$('.mm-entry .mm-name', $('#mm-usermenu')).some((n) => n.textContent === 'User wiki'));
            // Reset: GLPI's user menu again
            const hideFirst = $$('.mm-entry', $('#mm-usermenu'))[0];
            tool(hideFirst, texts.hide).click();
            tool($('#mm-usermenu'), texts.reset_section).click();
            await wait(600);
            check('… reset asked with its own text, button "Reset"', dialogMessage() === texts.reset_usermenu_confirm && $('[data-mm-answer="ok"]', openDialogBox()).textContent.trim() === texts.reset_ok);
            await answer(true);
            check('… reset to GLPI\'s user menu', !$$('.mm-entry', $('#mm-usermenu')).some((e) => e.classList.contains('mm-is-hidden'))
                && $$('.mm-entry', $('#mm-usermenu')).length === JSON.parse($('#mm-data').textContent).usermenu_default.length);
            const userNotices = [];
            const notifyUser = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message) => userNotices.push(message);
            tool($('#mm-usermenu'), texts.reset_section).click();
            await wait(600);
            window.MenuManagerDialogs.notify = notifyUser;
            check('… unchanged user menu: "nothing to reset"', userNotices.includes(texts.reset_nothing) && !openDialogBox());
            // A section shown in the user menu goes back to the main menu with the reset
            tool(sector(1), texts.edit).click();
            await wait(800);
            $('#mm-f-tab-display').click();
            await wait(300);
            $('#mm-f-in-usermenu').checked = true;
            $('#mm-f-apply').click();
            await wait(800);
            tool($('#mm-usermenu'), texts.reset_section).click();
            await wait(600);
            check('… with a section shown in it there is something to reset', dialogMessage() === texts.reset_usermenu_confirm);
            await answer(true);
            await wait(200);
            check('… the section is out of the user menu again', !$$('.mm-sector-head .badge', sector(1)).some((b) => b.textContent === texts.badge_in_usermenu));
        } else {
            check('user menu: no section without the right "Change user menu"', !JSON.parse($('#mm-data').textContent).usermenu);
        }

        // Enter in the search field filters, it does not submit the form (the browser would save)
        submitter = null;
        const searchEnter = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
        $('#mm-search').dispatchEvent(searchEnter);
        check('Enter in "Find entries" does not save the menu', searchEnter.defaultPrevented && submitter === null);

        // Double click on "Apply" while the dialog fades out: applied once only (moving an entry
        // into another section twice removed the last entry of its old section)
        const fromIndex = sectorNames().indexOf('Assets') >= 0 ? sectorNames().indexOf('Assets') : 2;
        const fromNames = entryNames(fromIndex);
        const doubleEntry = $$('.mm-entry', sector(fromIndex))[0];
        const doubleName = $('.mm-name', doubleEntry).textContent;
        tool(doubleEntry, texts.edit).click();
        await wait(800);
        const targetOption = Array.from($('#mm-f-sector').options).find((option) => option.textContent !== sectorNames()[fromIndex]);
        $('#mm-f-sector').value = targetOption.value;
        $('#mm-f-apply').click();
        $('#mm-f-apply').click();
        await wait(800);
        check('double click on "Apply": the entry moved once, nothing else lost', entryNames(fromIndex).join(',') === fromNames.slice(1).join(',')
            && $$('.mm-entry .mm-name').filter((n) => n.textContent === doubleName).length === 1, entryNames(fromIndex).length + ' of ' + fromNames.length);

        // An entry of GLPI moved into an own section can be taken out again (trash): back to its section
        const ownSection = sectors_of_dom().find((item) => $$('.mm-entry', item).some((e) => tool(e, texts.back_to_glpi)));
        const movedEntry = $$('.mm-entry', ownSection).find((e) => tool(e, texts.back_to_glpi));
        const movedEntryName = $('.mm-name', movedEntry).textContent;
        // "←" marks an entry of GLPI outside its section of GLPI
        check('entry of GLPI in another section: trash offered (not for entries in their own section)', !!movedEntry
            && $$('#mm-sectors .mm-entry').filter((e) => !e.textContent.includes('←')).every((e) => !tool(e, texts.back_to_glpi)));
        const ownIndex = sectors_of_dom().indexOf(ownSection);
        tool(movedEntry, texts.back_to_glpi).click();
        // The editor is drawn again: the section is looked up again by its position
        check('… back in its section of GLPI, not deleted', !$$('.mm-entry .mm-name', sector(ownIndex)).some((n) => n.textContent === movedEntryName)
            && $$('.mm-entry .mm-name').filter((n) => n.textContent === movedEntryName).length === 1);

        // Enter in the name field: only "Apply" (default setting), nothing saved
        submitter = null;
        tool($('.mm-entry', sector(2)), texts.edit).click();
        await wait(800);
        $('#mm-f-label').value = 'Applied by Enter';
        $('#mm-f-label').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await wait(800);
        check('Enter in the dialog: applied, not saved (default)', entryNames(2)[0] === 'Applied by Enter' && submitter === null && !$('#mm-dialog').classList.contains('show'));

        // Settings of the editor: the server is replaced by a fixed answer here
        const realFetch2 = window.fetch;
        let settingsRequest = null;
        window.fetch = (url, options) => {
            settingsRequest = {url: String(url), body: new URLSearchParams(options.body)};
            return Promise.resolve(new Response(JSON.stringify({enter: 'apply_save', panel: 'off', panel_fold: 'no', fold_sync: 'no', max_versions: 25}), {status: 200, headers: {'Content-Type': 'application/json'}}));
        };
        $('#mm-settings-open').click();
        await wait(800);
        check('settings: dialog shows the current settings', $('#mm-settings').classList.contains('show') && $('#mm-s-enter-apply').checked && !$('#mm-s-new_sector-end'));
        const isVisible = (element) => !!element && element.offsetParent !== null;
        check('settings: the tabs, "Personal" shown first with the settings only for the user, "Support" and "Licence" last', ['options', 'general', 'appearance', 'panel', 'user', 'info'].every((tab) => isVisible($('#mm-settings-tab-' + tab)))
            && ($$('#mm-settings .nav-tabs .nav-link').pop().id === 'mm-settings-tab-licence' || $$('#mm-settings .nav-tabs .nav-link').pop().id === 'mm-settings-tab-info')
            && (!$('#mm-settings-tab-licence') || $('#mm-settings-tab-licence').closest('li').previousElementSibling === $('#mm-settings-tab-info').closest('li'))
            && isVisible($('#mm-s-enter-apply_save')) && isVisible($('#mm-s-panel-on')) && !isVisible($('#mm-s-max_versions')) && !isVisible($('#mm-a-logo-default')));
        // Info: versions, the logo of Developer Labs from the plugin (not from the internet), the offer
        {
            const pageData = JSON.parse($('#mm-data').textContent);
            $('#mm-settings-tab-info').click();
            await wait(600);
            const logo = $('#mm-settings-info .mm-info-logo img');
            for (let i = 0; i < 20 && logo && !(logo.complete && logo.naturalWidth > 0); i++) {
                await wait(100);
            }
            check('… tab "Info": versions of the plugin and of GLPI', isVisible($('#mm-info-plugin')) && $('#mm-info-plugin').firstChild.textContent.trim() === pageData.plugin_version
                && !!$('#mm-info-plugin #mm-info-origin a')
                && $('#mm-info-glpi').textContent.trim() === pageData.glpi_version && !isVisible($('#mm-s-enter-apply_save')));
            check('… logo of Developer Labs stored in the plugin and loaded', !!logo && /\/plugins\/menumanager\/img\/developer-labs-(de|en)\.png\?v=/.test(logo.getAttribute('src'))
                && logo.naturalWidth === 750, logo ? logo.getAttribute('src') + ' ' + logo.naturalWidth : 'no logo');
            check('… no offer of plugins made to order any more', !$('#mm-info-development'));
        }
        // The appearance shown: the own one of the layout, else the one it inherits; switched to an
        // own one here, so the fields can be used (the dialog is closed without saving below)
        const shownLook = editorData.appearance || editorData.appearance_inherited || {};
        // (each tab has its own switch: all of them on)
        $$('.mm-own-appearance').forEach((own) => {
            if (!own.checked) {
                own.click();
            }
        });
        // Own CSS (tab "Expert", only for users who may reset everything): parts, the rules of GLPI and
        // of the plugin, typing switches to "Own CSS", shown on the page at once (closed without
        // saving below: the page shows the one of the layout again)
        if ($('#mm-settings-tab-expert')) {
            $('#mm-settings-tab-expert').click();
            await wait(600);
            const partSelect = $('#mm-css-part');
            const partOptions = $$('option', partSelect);
            check('… tab "Expert": the parts grouped by menu, each "what it changes (class)"', isVisible(partSelect) && $$('optgroup', partSelect).length === 5 && partOptions.length >= 20
                && partOptions.every((option) => / \(.+\)$/.test(option.textContent) && !option.textContent.startsWith('(')) && partOptions.some((option) => option.textContent.endsWith(' (.sidebar)')),
                partOptions.slice(0, 3).map((option) => option.textContent).join(' | '));
            check('… an own switch "Own appearance" for the own CSS (part "css"), three choices of what is shown', $('#mm-x-own').checked && $('#mm-x-own').dataset.mmAppearancePart === 'css'
                && ['glpi', 'plugin', 'own'].every((mode) => isVisible($('#mm-css-source-' + mode))));
            partSelect.value = 'glpi_menu';
            partSelect.dispatchEvent(new Event('change'));
            $('#mm-css-source-glpi').click();
            await wait(100);
            const sidebarHere = !!document.querySelector('.sidebar');
            const glpiRules = $('#mm-css-text').value;
            check('… "GLPI default": the rules of GLPI\'s stylesheets for the part (or "not on this page")', sidebarHere ? glpiRules.startsWith('/* ') && !glpiRules.includes('mm-own-css-live')
                : $('#mm-css-status').textContent === texts.css_not_here, glpiRules.slice(0, 160));
            $('#mm-css-source-plugin').click();
            await wait(100);
            const pluginRules = $('#mm-css-text').value;
            check('… "Menu Manager": other rules (those of the plugin\'s stylesheets)', !sidebarHere || pluginRules !== glpiRules || pluginRules === '', pluginRules.slice(0, 160));
            // Typing while "Menu Manager" is shown: "Own CSS", the text typed is the own CSS of the part
            $('#mm-css-text').value = 'outline: 3px solid rgb(255, 0, 0); .x { color: red }';
            $('#mm-css-text').dispatchEvent(new Event('input', {bubbles: true}));
            await wait(100);
            const live = $('#mm-own-css-live');
            check('… typing switches to "Own CSS"', $('#mm-css-source-own').checked && !$('#mm-css-source-plugin').checked);
            check('… shown on the page at once (own style element, class on <body>)', !!live && live.textContent.includes('html body.mm-own-css-live .sidebar {\n    outline: 3px solid rgb(255, 0, 0);\n}')
                && document.body.classList.contains('mm-own-css-live') && (!sidebarHere || window.getComputedStyle(document.querySelector('.sidebar')).outlineColor === 'rgb(255, 0, 0)'), live ? live.textContent : 'no style element');
            check('… what is not allowed is named below the field', $('#mm-css-status').textContent.startsWith(texts.css_dropped.split('%s')[0]) && $('#mm-css-status').textContent.includes('.x {'), $('#mm-css-status').textContent);
            check('… the part with own CSS marked in the choice', $('option[value="glpi_menu"]', partSelect).textContent.startsWith('\u26AB\uFE0E ') && !$('option[value="user_menu"]', partSelect).textContent.startsWith('\u26AB\uFE0E '));
            partSelect.value = 'user_menu';
            partSelect.dispatchEvent(new Event('change'));
            await wait(100);
            check('… another part without own CSS: an empty field to type in', $('#mm-css-source-own').checked && $('#mm-css-text').value === '' && !$('#mm-css-text').readOnly);
            partSelect.value = 'glpi_menu';
            partSelect.dispatchEvent(new Event('change'));
            await wait(100);
            check('… back on the first part: its own CSS as typed', $('#mm-css-text').value.startsWith('outline: 3px solid'));
            // "Remove all own CSS": asks first; cancelled nothing changes; confirmed all parts are empty
            const typedCss = $('#mm-css-text').value;
            check('… "Remove all own CSS" offered while there is own CSS', !!$('#mm-css-reset-all') && !$('#mm-css-reset-all').disabled);
            $('#mm-css-reset-all').click();
            await wait(800);
            check('… it asks first', dialogMessage() === texts.css_reset_all_confirm, dialogMessage());
            await answer(false);
            await wait(300);
            check('… cancelled: the own CSS stays', $('#mm-css-text').value === typedCss && $('option[value="glpi_menu"]', partSelect).textContent.startsWith('\u26AB\uFE0E '));
            $('#mm-css-reset-all').click();
            await wait(800);
            await answer(true);
            await wait(300);
            check('… confirmed: no part has own CSS any more, the page shows none, the button is off', $('#mm-css-text').value === ''
                && !$$('option', partSelect).some((option) => option.textContent.startsWith('\u26AB\uFE0E ')) && !($('#mm-own-css-live') || {textContent: ''}).textContent.includes('outline')
                && $('#mm-css-reset-all').disabled, ($('#mm-own-css-live') || {textContent: 'none'}).textContent);
            // (typed again for the checks below)
            $('#mm-css-source-own').checked = true;
            $('#mm-css-source-own').dispatchEvent(new Event('change'));
            $('#mm-css-text').value = typedCss;
            $('#mm-css-text').dispatchEvent(new Event('input', {bubbles: true}));
            await wait(100);
        }
        $('#mm-settings-tab-general').click();
        await wait(600);
        check('… tab "General": versions, "Reset everything" (the position of GLPI\'s menu is on its tab now)', !isVisible($('#mm-a-side-left')) && isVisible($('#mm-s-max_versions')) && isVisible($('#mm-reset-all'))
            && !isVisible($('#mm-s-enter-apply_save')) && $('#mm-settings-appearance').contains($('#mm-appearance')) && $('#mm-settings-appearance').contains($('#mm-a-side-left')));
        // The "?" of a switch on the line of its label, not in a line of its own
        const statsLabel = $('label[for="mm-s-stats"]');
        const statsHelp = statsLabel ? statsLabel.parentElement.querySelector(':scope > .mm-help-button') : null;
        check('… the "?" of "Count clicks on the menu entries" on the line of its label', !!statsHelp && Math.abs(statsHelp.getBoundingClientRect().bottom - statsLabel.getBoundingClientRect().bottom) < 10
            && statsHelp.getBoundingClientRect().left > statsLabel.getBoundingClientRect().left, statsHelp ? Math.round(statsLabel.getBoundingClientRect().top) + '/' + Math.round(statsHelp.getBoundingClientRect().top) : 'no "?"');
        $('#mm-settings-tab-appearance').click();
        await wait(600);
        check('… tab "GLPI menu": logo, colour, font size', isVisible($('#mm-a-logo-default')) && isVisible($('#mm-a-bg')) && isVisible($('#mm-a-font')) && !isVisible($('#mm-s-enter-apply_save')) && !isVisible($('#mm-p-logo-default')));
        // Its settings need the extra menu switched on (personal setting; here only in the dialog)
        const panelOnBefore = $('#mm-s-panel-on').checked;
        $('#mm-s-panel-on').checked = true;
        $('#mm-s-panel-on').dispatchEvent(new Event('change'));
        $('#mm-settings-tab-panel').click();
        await wait(600);
        check('… tab "Extra menu": the same settings of its own (as GLPI\'s menu by default)', isVisible($('#mm-p-logo-hidden')) && isVisible($('#mm-p-bg')) && isVisible($('#mm-p-font'))
            && $('#mm-p-logo-' + (shownLook.panel_logo || 'glpi')).checked && !isVisible($('#mm-a-logo-default')));
        check('… logo, colour and image also "like GLPI\'s menu" (colour: chosen without an own one)', isVisible($('#mm-p-logo-glpi')) && isVisible($('#mm-p-bg-glpi')) && isVisible($('#mm-p-bgimg-glpi'))
            && $('#mm-p-bg-glpi').checked === !shownLook.panel_bg && !$('#mm-a-logo-glpi') && !$('#mm-a-bgimg-glpi'));
        $('#mm-p-bgimg-glpi').click();
        check('… image "like GLPI\'s menu": no file and veil of its own', $('#mm-p-bgimg-own-part').classList.contains('d-none') && !$('#mm-p-bgimg-part').classList.contains('d-none'));
        $('#mm-p-bgimg-' + ({custom: 'own', glpi: 'glpi'}[shownLook.panel_bg_image] || 'glpi')).click();
        $('#mm-s-panel-' + (panelOnBefore ? 'on' : 'off')).checked = true;
        $('#mm-s-panel-' + (panelOnBefore ? 'on' : 'off')).dispatchEvent(new Event('change'));
        $('#mm-settings-tab-user').click();
        await wait(600);
        check('… tab "User menu": colour, background image and font size – no logo, no flyout menus', isVisible($('#mm-u-bg')) && isVisible($('#mm-u-font')) && isVisible($('#mm-u-bgimg-own'))
            && !$('#mm-u-logo-default') && !$('#mm-u-flyout-menu') && !isVisible($('#mm-p-bg'))
            && $('#mm-u-bg-' + ({'': 'white', glpi: 'glpi'}[shownLook.user_bg || ''] || 'own')).checked);
        // The extra menu off (personal setting, not saved): its tab only offers to switch it on, "like the extra menu" not offered
        const panelWasOn = $('#mm-s-panel-on').checked;
        $('#mm-s-panel-off').checked = true;
        $('#mm-s-panel-off').dispatchEvent(new Event('change'));
        // Switched off while sections of the layout are marked for the extra menu (and it is on for
        // the user): a warning naming them, to be confirmed or cancelled
        const footerKeys = ((editorData.footer || {}).entries || []).filter((entry) => entry.kind === 'section').map((entry) => entry.key);
        const markedForPanel = editorData.layout.sectors.filter((sector) => sector.panel && !sector.hidden && !sector.in_usermenu && !footerKeys.includes(sector.id)).map((sector) => (sector.labels && Object.values(sector.labels)[0]) || sector.label || sector.title || sector.id);
        if ((editorData.settings || {}).panel === 'on' && markedForPanel.length > 0) {
            check('… switched off with sections in the extra menu: warning naming them, with "Switch off" and "Cancel"', isVisible($('#mm-panel-off-warning'))
                && markedForPanel.every((name) => $('#mm-panel-off-text').textContent.includes(name)) && isVisible($('#mm-panel-off-ok')) && isVisible($('#mm-panel-off-cancel')), $('#mm-panel-off-text').textContent);
            $('#mm-panel-off-cancel').click();
            check('… "Cancel": the extra menu stays on, the warning goes', $('#mm-s-panel-on').checked && !isVisible($('#mm-panel-off-warning')));
            $('#mm-s-panel-off').checked = true;
            $('#mm-s-panel-off').dispatchEvent(new Event('change'));
            $('#mm-panel-off-ok').click();
            check('… "Switch off": off, the warning goes', $('#mm-s-panel-off').checked && !isVisible($('#mm-panel-off-warning')));
        } else {
            check('… switched off without sections in the extra menu (or already off): no warning', !isVisible($('#mm-panel-off-warning')));
        }
        $('#mm-settings-tab-panel').click();
        await wait(600);
        check('… extra menu off: its tab opens with only "switched off." and the button "Switch it on now", "like the extra menu" not offered', $('#mm-settings-tab-panel').classList.contains('active')
            && isVisible($('#mm-panel-off')) && isVisible($('#mm-panel-on-now')) && !isVisible($('#mm-p-bg'))
            && $('#mm-u-bg-panel').closest('.mm-u-panel-only').hidden === !$('#mm-u-bg-panel').checked && $('#mm-u-font option[value="-2"]').hidden === !$('#mm-u-font option[value="-2"]').selected);
        $('#mm-panel-personal').click();
        await wait(600);
        check('… "Personal" in the message opens that tab', $('#mm-settings-tab-options').classList.contains('active') && isVisible($('#mm-s-panel-off')));
        $('#mm-settings-tab-appearance').click();
        await wait(600);
        $('#mm-appearance [data-mm-tab="mm-settings-tab-options"]').click();
        await wait(600);
        check('… "Personal" in the hint of "Collapse menu" opens that tab too', $('#mm-settings-tab-options').classList.contains('active') && $$('#mm-settings a[data-mm-tab]').length >= 3);
        $('#mm-settings-tab-panel').click();
        await wait(600);
        $('#mm-panel-on-now').click();
        await wait(300);
        check('… "Switch it on now": setting in the tab Personal on, the settings shown at once', $('#mm-s-panel-on').checked && !isVisible($('#mm-panel-off')) && isVisible($('#mm-p-bg')));
        $('#mm-settings-tab-user').click();
        await wait(600);
        $('#mm-s-panel-on').checked = true;
        $('#mm-s-panel-on').dispatchEvent(new Event('change'));
        check('… switched on: "like the extra menu" (after "like GLPI\'s menu") offered', !$('#mm-u-bg-panel').closest('.mm-u-panel-only').hidden
            && $('#mm-u-bg-glpi').closest('.form-check').nextElementSibling === $('#mm-u-bg-panel').closest('.form-check') && $('#mm-u-bgimg-glpi').closest('.form-check').nextElementSibling === $('#mm-u-bgimg-panel').closest('.form-check')
            && $('#mm-u-font option[value="-1"]').nextElementSibling === $('#mm-u-font option[value="-2"]') && !$('#mm-u-font option[value="-2"]').hidden);
        $('#mm-s-panel-' + (panelWasOn ? 'on' : 'off')).checked = true;
        $('#mm-s-panel-' + (panelWasOn ? 'on' : 'off')).dispatchEvent(new Event('change'));
        check('… colour, image and font size also "like GLPI\'s menu"', isVisible($('#mm-u-bg-white')) && isVisible($('#mm-u-bg-glpi')) && isVisible($('#mm-u-bgimg-glpi')) && isVisible($('#mm-u-bgimg-none'))
            && !!$('#mm-u-font option[value="-1"]') && !$('#mm-p-font option[value="-1"]'));
        $('#mm-u-bgimg-glpi').click();
        check('… image "like GLPI\'s menu": no file and veil of its own', $('#mm-u-bgimg-own-part').classList.contains('d-none'));
        // Own image: the preview tells where it is stored (image store) and opens the file choice on a click
        const userImageBefore = $('#mm-u-bgimg-preview').dataset.file || '';
        $('#mm-u-bgimg-preview').dataset.file = 'b'.repeat(40) + '.jpg';
        $('#mm-u-bgimg-own').click();
        let filePicked = false;
        $('#mm-u-bgimg-file').addEventListener('click', (event) => {
            filePicked = true;
            event.preventDefault();
        }, {once: true});
        $('#mm-u-bgimg-preview').click();
        check('… own image: tooltip with where it is stored, a click opens the file choice', $('#mm-u-bgimg-preview').title.startsWith(texts.bgimg_stored.replace('%s', editorData.image_dir + '/' + 'b'.repeat(40) + '.jpg'))
            && $('#mm-u-bgimg-preview').title.includes(texts.bgimg_pick) && filePicked, $('#mm-u-bgimg-preview').title);
        $('#mm-u-bgimg-preview').dataset.file = userImageBefore;
        $('#mm-u-bgimg-' + ({custom: 'own', glpi: 'glpi'}[shownLook.user_bg_image] || 'none')).click();
        // "Reset counts" (tab "General"): a question above the settings dialog. Afterwards the
        // settings dialog works as before: <body> keeps "modal-open", the focus is back on the
        // button and cannot leave the dialog; the counts are gone (also the days of the last clicks)
        if ($('#mm-stats-reset')) {
            const fetchBeforeStats = window.fetch;
            const statsCalls = [];
            window.fetch = (url, options) => {
                if (String(url) !== editorData.stats_url) {
                    return fetchBeforeStats(url, options);
                }
                statsCalls.push(new URLSearchParams(options.body).get('operation'));
                return Promise.resolve(new Response(JSON.stringify({enabled: !!(editorData.stats_state || {}).enabled, since: ''}), {status: 200, headers: {'Content-Type': 'application/json'}}));
            };
            $('#mm-settings-tab-general').click();
            await wait(600);
            $('#mm-stats-reset').focus();
            $('#mm-stats-reset').click();
            await wait(800);
            const askedAbove = dialogMessage() === texts.stats_reset_confirm;
            await answer(true);
            await wait(400);
            window.fetch = fetchBeforeStats;
            check('statistics: "Reset counts" asks first, then resets', askedAbove && statsCalls.join(',') === 'reset' && $('#mm-settings').classList.contains('show'), statsCalls.join(','));
            check('… after the question: <body> still "modal-open", the focus back on the button', document.body.classList.contains('modal-open') && document.activeElement === $('#mm-stats-reset'),
                document.body.className + ' / ' + (document.activeElement ? document.activeElement.id || document.activeElement.tagName : ''));
            $('#mm-search').focus();
            check('… the focus cannot leave the settings dialog (its focus trap works again)', $('#mm-settings').contains(document.activeElement),
                document.activeElement ? document.activeElement.id || document.activeElement.tagName : '');
            // The words of "last click" (without the date) must not be in any badge any more
            const lastWords = texts.stats_last.split('%s').map((part) => part.trim()).filter((part) => part !== '').sort((a, b) => b.length - a.length)[0] || '';
            const clickBadges = $$('#mm-sectors .mm-clicks');
            check('… the badges of the entries show no clicks and no last click', clickBadges.every((item) => item.textContent === texts.clicks.replace('%d', '0') && (lastWords === '' || !item.title.includes(lastWords))),
                clickBadges.length + ' ' + clickBadges.slice(0, 3).map((item) => item.textContent + ' ' + item.title).join(' | '));
        }
        $('#mm-settings-tab-appearance').click();
        await wait(600);
        $('#mm-settings .btn-close').click();
        await wait(800);
        if ($('#mm-settings-tab-expert')) {
            check('… closed without saving: the page shows the own CSS of the layout again', !!$('#mm-own-css-live') && !$('#mm-own-css-live').textContent.includes('outline: 3px solid'));
        }
        $('#mm-settings-open').click();
        await wait(800);
        check('… opened again: the tab chosen last ("Appearance")', $('#mm-settings-tab-appearance').classList.contains('active') && isVisible($('#mm-a-own')) && !isVisible($('#mm-s-enter-apply_save'))
            && JSON.parse(window.localStorage.getItem('menumanager.settingsTab') || '[]')[0] === 'mm-settings-tab-appearance');
        check('… number of versions per layout shown (right "Update")', $('#mm-s-max_versions') && $('#mm-s-max_versions').value === String(editorData.settings.max_versions), $('#mm-s-max_versions') && $('#mm-s-max_versions').value);
        $('#mm-s-enter-apply_save').checked = true;
        $('#mm-s-max_versions').value = '0';
        $('#mm-settings-save').click();
        await wait(600);
        check('… invalid number of versions while on "Appearance": tab "General" shown', isVisible($('#mm-s-max_versions')));
        check('… invalid number of versions not sent', settingsRequest === null && $('#mm-settings').classList.contains('show'));
        $('#mm-s-max_versions').value = '25';
        $('#mm-settings-save').click();
        await wait(800);
        window.fetch = realFetch2;
        check('… saved on the server', settingsRequest && settingsRequest.url.endsWith('/plugins/menumanager/settings')
            && settingsRequest.body.get('enter') === 'apply_save' && settingsRequest.body.get('new_sector') === null && settingsRequest.body.get('max_versions') === '25'
            && !$('#mm-settings').classList.contains('show'));
        // Now Enter applies and saves; the new section goes where "Position" says (here: at the top)
        submitter = null;
        $('#mm-add-sector').click();
        await wait(800);
        const positions = Array.from($('#mm-f-position').options, (option) => option.value);
        check('new section: "Position" below the name – at the top, after each section, at the end', !$('#mm-f-position-part').classList.contains('d-none')
            && positions[0] === 'start' && positions[positions.length - 1] === 'end' && positions.length === sectorNames().length + 2
            && positions[1].startsWith('after:') && $('#mm-f-position').options[1].textContent.includes(sectorNames()[0]), positions.slice(0, 3).join(','));
        $('#mm-f-position').value = 'start';
        $('#mm-f-label').value = 'Top section';
        $('#mm-f-label').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await wait(800);
        check('setting "Apply and save": Enter applies and saves', submitter !== null && submitter.value === 'save' && !$('#mm-dialog').classList.contains('show'));
        check('"at the top": new section first', sectorNames()[0] === 'Top section', sectorNames().slice(0, 2).join(','));
        check('… with the folder as its icon (as in the dialog and the menu)', $('.mm-sector-head .mm-icon', sector(0)).classList.contains('ti-folder'));
        $('#mm-add-sector').click();
        await wait(800);
        check('… the choice made last preselected', $('#mm-f-position').value === 'start');
        // After the first section (now "Top section")
        $('#mm-f-position').value = $('#mm-f-position').options[1].value;
        $('#mm-f-label').value = 'Second section';
        $('#mm-f-apply').click();
        await wait(800);
        check('"after a section": right after it', sectorNames()[1] === 'Second section', sectorNames().slice(0, 3).join(','));
        tool(sector(1), texts.delete).click();
        await wait(500);
        await answer(true);
        await wait(500);
        tool(sector(0), texts.edit).click();
        await wait(800);
        check('… not offered when editing a section', $('#mm-f-position-part').classList.contains('d-none'));
        $('#mm-dialog .btn-close').click();
        await wait(800);
        // Enter in the name filter of the icons does nothing
        tool(sector(0), texts.edit).click();
        await wait(800);
        $('#mm-f-icon-toggle').click();
        $('#mm-icon-search').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await wait(300);
        check('Enter in the icon filter: dialog stays open', $('#mm-dialog').classList.contains('show'));
        // Enter in the filters of the groups and entities: only filters (no "Apply and save", the
        // page is not sent)
        {
            let filterSubmitted = false;
            const catchFilterSubmit = (event) => {
                filterSubmitted = true;
                event.preventDefault();
                event.stopImmediatePropagation();
            };
            window.addEventListener('submit', catchFilterSubmit, true);
            const filterEnters = ['#mm-f-groups-filter', '#mm-f-entities-filter'].map((selector) => {
                const enter = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
                $(selector).dispatchEvent(enter);
                return enter.defaultPrevented;
            });
            await wait(300);
            window.removeEventListener('submit', catchFilterSubmit, true);
            check('Enter in the filters of groups and entities: nothing sent, dialog stays open', !filterSubmitted && filterEnters.every((prevented) => prevented)
                && $('#mm-dialog').classList.contains('show'), filterSubmitted + ' / ' + filterEnters.join(','));
        }
        $('#mm-dialog .btn-close').click();
        await wait(800);

        // Targets of GLPI chosen in the dialog: form, new ticket; e-mail and phone links
        const setAddress = (url) => {
            $('#mm-f-url').value = url;
            $('#mm-f-url').dispatchEvent(new Event('input'));
        };
        const chooseKind = (kind) => {
            $('#mm-f-kind').value = kind;
            $('#mm-f-kind').dispatchEvent(new Event('change'));
        };
        tool(sector(0), texts.add_link).click();
        await wait(800);
        const kinds = $$('#mm-f-kind option').map((option) => option.value);
        check('targets: kinds offered (saved search, form, new ticket)', ['search', 'form', 'ticket'].every((kind) => kinds.includes(kind)), kinds.join(','));
        chooseKind('form');
        const formOption = $$('#mm-f-search option').find((option) => option.textContent === 'UI-Form');
        check('… forms listed', !!formOption && !$('#mm-f-choice-part').classList.contains('d-none'));
        $('#mm-f-search').value = formOption.value;
        $('#mm-f-search').dispatchEvent(new Event('change'));
        check('… choosing a form fills in its address, page options offered', /^\/Form\/Render\/\d+$/.test($('#mm-f-url').value) && !$('.mm-f-pageopts').classList.contains('d-none'), $('#mm-f-url').value);
        chooseKind('ticket');
        check('new ticket: address filled in at once, type and category offered', $('#mm-f-url').value === '/front/ticket.form.php' && !$('#mm-f-ticket-part').classList.contains('d-none') && $('#mm-f-choice-part').classList.contains('d-none'));
        const categoryOffered = () => $$('#mm-f-ticket-category option').some((option) => option.textContent === 'UI-Category');
        $('#mm-f-ticket-type').value = '1';
        $('#mm-f-ticket-type').dispatchEvent(new Event('change'));
        check('… a category for requests only is not offered for incidents', !categoryOffered() && $('#mm-f-url').value === '/front/ticket.form.php?type=1', $('#mm-f-url').value);
        $('#mm-f-ticket-type').value = '2';
        $('#mm-f-ticket-type').dispatchEvent(new Event('change'));
        const categoryOption = $$('#mm-f-ticket-category option').find((option) => option.textContent === 'UI-Category');
        $('#mm-f-ticket-category').value = categoryOption ? categoryOption.value : '0';
        $('#mm-f-ticket-category').dispatchEvent(new Event('change'));
        check('… for requests it is, the address has type and category', categoryOption && $('#mm-f-url').value === '/front/ticket.form.php?type=2&itilcategories_id=' + categoryOption.value, $('#mm-f-url').value);
        $('#mm-f-label').value = 'Order';
        $('#mm-f-apply').click();
        await wait(800);
        const ticketEntry = $$('.mm-entry', sector(0)).find((entry) => $('.mm-name', entry).textContent === 'Order');
        check('… shown in the list as "New ticket" with type and category', ticketEntry && ticketEntry.textContent.includes(texts.target_ticket) && ticketEntry.textContent.includes('UI-Category'), ticketEntry && ticketEntry.textContent);
        // Opened again: type and category chosen again
        tool(ticketEntry, texts.edit).click();
        await wait(800);
        check('… opened again: type and category shown', $('#mm-f-kind').value === 'ticket' && $('#mm-f-ticket-type').value === '2' && $('#mm-f-ticket-category').value === categoryOption.value);
        $('#mm-dialog .btn-close').click();
        await wait(800);

        tool(sector(0), texts.add_link).click();
        await wait(800);
        $('#mm-f-label').value = 'Mail IT';
        setAddress('mailto:it@example.com?subject=Help');
        check('e-mail link: only "same tab", no page options, placeholders offered', $('#mm-f-target-blank').disabled && $('#mm-f-target-embed').disabled && $('#mm-f-target-self').checked
            && $('.mm-f-pageopts').classList.contains('d-none') && !$('#mm-f-placeholder-hint').classList.contains('d-none'));
        $('#mm-f-apply').click();
        await wait(800);
        check('… accepted', !$('#mm-dialog').classList.contains('show') && entryNames(0).includes('Mail IT'), messageText(fieldMessage()));
        tool(sector(0), texts.add_link).click();
        await wait(800);
        $('#mm-f-label').value = 'Hotline';
        setAddress('tel:+41 44 123 45 67');
        check('phone link: no placeholders', $('#mm-f-placeholder-hint').classList.contains('d-none') && $('#mm-f-target-blank').disabled);
        $('#mm-f-apply').click();
        await wait(800);
        const phoneEntry = $$('.mm-entry', sector(0)).find((entry) => $('.mm-name', entry).textContent === 'Hotline');
        check('… accepted, stored without spaces', phoneEntry && phoneEntry.textContent.includes('tel:+41441234567'), phoneEntry && phoneEntry.textContent);
        tool(sector(0), texts.add_link).click();
        await wait(800);
        $('#mm-f-label').value = 'Bad';
        setAddress('tel:call-me');
        $('#mm-f-apply').click();
        check('… a phone link with letters is refused, with the reason', messageText(fieldMessage()) === texts.url_invalid_tel);
        const problemCases = [
            ['mailto:glpi.localhost/plugins/menumanager/config?scope=profile-2', texts.url_invalid_mailto],
            ['mailto:', texts.url_invalid_mailto],
            ['https://', texts.url_invalid_web],
            ['//example.com', texts.url_invalid_web],
            ['https://example.com/a b', texts.url_invalid_chars],
            ['/front/x.php?a="b"', texts.url_invalid_chars],
            ['ftp://example.com', texts.url_invalid],
            ['example', texts.url_invalid],
        ];
        const wrongProblems = [];
        for (const [input, expected] of problemCases) {
            setAddress(input);
            $('#mm-f-apply').click();
            if (messageText(fieldMessage()) !== expected) {
                wrongProblems.push(input + ' -> ' + messageText(fieldMessage()));
            }
        }
        check('… each kind of invalid address with its own reason', wrongProblems.length === 0, wrongProblems.join(' | '));
        $('#mm-dialog .btn-close').click();
        await wait(800);

        // Buttons of the address field: paste (protocol added where missing), tel:, mailto:, clear
        tool(sector(0), texts.add_link).click();
        await wait(800);
        // The address is on the tab "Target"
        $('#mm-f-tab-goal').click();
        await wait(300);
        let clipboardText = '';
        let clipboardFails = false;
        Object.defineProperty(navigator, 'clipboard', {configurable: true, value: {readText: () => (clipboardFails ? Promise.reject(new Error('denied')) : Promise.resolve(clipboardText))}});
        const pasted = async (text) => {
            clipboardText = text;
            $('#mm-f-url-paste').click();
            await wait(200);
            return $('#mm-f-url').value;
        };
        const pasteCases = [
            ['www.example.com', 'https://www.example.com'],
            ['example.com/wiki/page?x=1', 'https://example.com/wiki/page?x=1'],
            ['  it@example.com ', 'mailto:it@example.com'],
            ['+41 44 123 45 67', 'tel:+41441234567'],
            ['044/123-45.67', 'tel:044/123-45.67'],
            ['https://intranet.example.com', 'https://intranet.example.com'],
            ['mailto:a@example.com?subject=x', 'mailto:a@example.com?subject=x'],
            ['/front/ticket.php', '/front/ticket.php'],
            ['just some words', 'just some words'],
            ['1234', '1234'],
        ];
        const pasteResults = [];
        for (const [input, expected] of pasteCases) {
            const result = await pasted(input);
            if (result !== expected) {
                pasteResults.push(input + ' -> ' + result);
            }
        }
        check('paste: protocol added where missing (web, e-mail, phone), addresses kept', pasteResults.length === 0, pasteResults.join(' | '));
        await pasted('it@example.com');
        check('… e-mail link: only "same tab" offered at once', $('#mm-f-target-blank').disabled && document.activeElement === $('#mm-f-url'));
        const pasteNotices = [];
        const realNotify3 = window.MenuManagerDialogs.notify;
        window.MenuManagerDialogs.notify = (message) => pasteNotices.push(message);
        clipboardFails = true;
        await pasted('x');
        check('… clipboard not readable: hint at the field (paste with Ctrl+V), field unchanged', messageText(fieldMessage()) === texts.paste_failed && $('#mm-f-url').value === 'mailto:it@example.com');
        window.MenuManagerDialogs.notify = realNotify3;
        $('#mm-f-url-tel').click();
        check('"tel:" replaces "mailto:"', $('#mm-f-url').value === 'tel:it@example.com');
        $('#mm-f-url').value = '+41 44 123';
        $('#mm-f-url-tel').click();
        $('#mm-f-url-tel').click();
        check('"tel:" put in front once', $('#mm-f-url').value === 'tel:+41 44 123');
        $('#mm-f-url').value = 'it@example.com';
        $('#mm-f-url-mailto').click();
        check('"mailto:" put in front', $('#mm-f-url').value === 'mailto:it@example.com' && $('#mm-f-target-blank').disabled);
        $('#mm-f-url-clear').click();
        check('clear: field empty, the dialog updated', $('#mm-f-url').value === '' && !$('#mm-f-target-blank').disabled && document.activeElement === $('#mm-f-url'));
        $('#mm-dialog .btn-close').click();
        await wait(800);
        tool($$('#mm-sectors .mm-entry').find((e) => !e.textContent.includes(texts.custom_link) && !e.textContent.includes(texts.heading) && !e.classList.contains('mm-separator')), texts.edit).click();
        await wait(800);
        check('entry of GLPI: paste and clear offered, no tel: and mailto: (pages of GLPI only)', !$('#mm-f-url-paste').classList.contains('d-none') && !$('#mm-f-url-clear').classList.contains('d-none')
            && $('#mm-f-url-tel').classList.contains('d-none') && $('#mm-f-url-mailto').classList.contains('d-none'));
        $('#mm-dialog .btn-close').click();
        await wait(800);

        // Extra menu: switch for sections in their dialog (switches it on for the user), mark in the list, setting
        tool(sector(1), texts.edit).click();
        await wait(800);
        check('extra menu: switch in the dialog of a section', !$('#mm-f-panel-part').classList.contains('d-none') && !$('#mm-f-panel').checked);
        $('#mm-f-panel').checked = true;
        check('… no hint below the switch any more', !$('#mm-f-panel-off') && !$('#mm-f-panel-narrow'));
        let panelRequest = null;
        const realFetch5 = window.fetch;
        window.fetch = (url, options) => {
            panelRequest = {url: String(url), body: options.body};
            return realFetch5(url, options);
        };
        $('#mm-f-apply').click();
        await wait(800);
        window.fetch = realFetch5;
        check('… marking a section: nothing sent yet (the server switches the extra menu on when the menu is saved)', panelRequest === null);
        check('… section marked "Extra menu" in the list', $('.mm-sector-head', sector(1)).textContent.includes(texts.badge_panel));
        tool(sector(1), texts.edit).click();
        await wait(800);
        check('… shown as switched on again', $('#mm-f-panel').checked);
        $('#mm-f-panel').checked = false;
        $('#mm-f-apply').click();
        await wait(800);
        check('… switched off: no mark', !$('.mm-sector-head', sector(1)).textContent.includes(texts.badge_panel));
        tool($('.mm-entry', sector(1)), texts.edit).click();
        await wait(800);
        check('… no switch for entries', $('#mm-f-panel-part').classList.contains('d-none'));
        $('#mm-dialog .btn-close').click();
        await wait(800);
        $('#mm-settings-open').click();
        await wait(800);
        $('#mm-settings-tab-options').click();
        await wait(400);
        check('… setting "Extra menu" always shown, now switched on', !$('#mm-s-panel-part').classList.contains('d-none') && $('#mm-s-panel-on').checked);
        $('#mm-settings .btn-close').click();
        await wait(800);

        // Badges on coloured sections: solid colours that stand out; a section exactly in the blue of
        // a badge gets that badge in another colour
        {
            const rgbOf = (text) => window.MenuManagerBadges.parse(text);
            const solid = $$('#mm-sectors .mm-sector.mm-look .badge.mm-badge-solid');
            check('badges on coloured sections: solid and standing out from the background', solid.length > 0
                && solid.every((item) => window.MenuManagerBadges.standsOut(rgbOf(getComputedStyle(item).backgroundColor), rgbOf(getComputedStyle(item.closest('.mm-sector')).backgroundColor))));
            const blueSection = $$('#mm-sectors > .mm-sector').find((item) => $$('.badge', item).some((b) => b.dataset.mmBadge === 'blue'));
            if (blueSection) {
                const blue = window.MenuManagerBadges.colour('blue');
                blueSection.style.backgroundImage = 'none';
                blueSection.style.backgroundColor = 'rgb(' + blue.slice(0, 3).map(Math.round).join(',') + ')';
                // The badges as before adapting (light), then adapted to the new background
                $$('.badge.mm-badge-solid', blueSection).forEach((b) => {
                    b.classList.remove('bg-' + b.dataset.mmBadge, 'text-' + b.dataset.mmBadge + '-fg', 'mm-badge-solid');
                    b.classList.add('bg-' + (b.dataset.mmBadge === 'dark' ? 'secondary' : b.dataset.mmBadge) + '-lt');
                });
                window.MenuManagerBadges.adapt(blueSection);
                check('… on a section in the same blue: no blue badge, other colours that stand out', !$$('.badge', blueSection).some((b) => b.dataset.mmBadge === 'blue')
                    && $$('.badge.mm-badge-solid', blueSection).every((b) => window.MenuManagerBadges.standsOut(rgbOf(getComputedStyle(b).backgroundColor), blue)),
                    $$('.badge.mm-badge-solid', blueSection).map((b) => b.dataset.mmBadge).join(','));
            }
        }
        // The settings: wide enough for all tabs in one row, the row stays at the top while scrolling
        $('#mm-settings-open').click();
        await wait(800);
        const tabRow = $('#mm-settings .mm-settings-tabs');
        const tabTops = $$('.nav-link', tabRow).map((tab) => Math.round(tab.getBoundingClientRect().top));
        check('settings: all tabs in one row (also "Info")', tabTops.length >= 6 && new Set(tabTops).size === 1, tabTops.join(','));
        // Only the body of the dialog scrolls (scrollable dialog), the row of tabs sticks to its top
        check('… the row of tabs stays at the top while the settings scroll', getComputedStyle(tabRow.parentElement).position === 'sticky' && tabRow.parentElement.classList.contains('mm-tabs-nav')
            && $('#mm-settings .modal-dialog').classList.contains('modal-dialog-scrollable') && getComputedStyle($('#mm-settings .modal-body')).overflowY === 'auto',
            getComputedStyle(tabRow.parentElement).position + ' / ' + getComputedStyle($('#mm-settings .modal-body')).overflowY);
        // A narrow window (the dialog made narrow): arrows left and right go through the tabs
        // (a narrower window fires "resize"; the ResizeObserver does not run reliably in headless Chromium)
        $('#mm-settings .modal-dialog').style.maxWidth = '320px';
        window.dispatchEvent(new Event('resize'));
        await wait(300);
        const arrows = $$('.mm-tabs-arrow', tabRow.parentElement);
        check('narrow: the row of tabs does not fit, arrows left and right shown (left disabled on the first tab)', tabRow.scrollWidth > tabRow.clientWidth && arrows.length === 2 && arrows.every(isVisibleElement)
            && arrows[0].disabled && !arrows[1].disabled, tabRow.scrollWidth + ' / ' + tabRow.clientWidth + ' / ' + arrows.map((a) => a.className + ':' + a.disabled + ':' + isVisibleElement(a)).join(' | '));
        // The arrows move the row by one tab; the chosen tab stays chosen
        const firstTab = $('.nav-link.active', tabRow);
        const rowTabs = $$('.nav-link', tabRow);
        const startOf = (tab) => tab.offsetLeft - tabRow.offsetLeft;
        arrows[1].click();
        await wait(400);
        check('… "next" moves the row by one tab, the chosen tab stays', $('.nav-link.active', tabRow) === firstTab && Math.abs(tabRow.scrollLeft - startOf(rowTabs[1])) <= 1 && !arrows[0].disabled,
            tabRow.scrollLeft + ' / ' + startOf(rowTabs[1]));
        arrows[1].click();
        await wait(400);
        check('… again: one more tab', Math.abs(tabRow.scrollLeft - Math.min(startOf(rowTabs[2]), tabRow.scrollWidth - tabRow.clientWidth)) <= 1, String(tabRow.scrollLeft));
        arrows[0].click();
        await wait(400);
        check('… "previous" moves it back by one tab', Math.abs(tabRow.scrollLeft - startOf(rowTabs[1])) <= 1, String(tabRow.scrollLeft));
        // Choosing a tab brings it into view; at the end of the row "next" is locked
        rowTabs.slice(-1)[0].click();
        await wait(400);
        const lastBox = rowTabs.slice(-1)[0].getBoundingClientRect();
        check('… the last tab chosen: shown in the row, "next" locked', lastBox.right <= tabRow.getBoundingClientRect().right + 1 && arrows[1].disabled);
        $('#mm-settings .modal-dialog').style.maxWidth = '';
        window.dispatchEvent(new Event('resize'));
        await wait(300);
        check('… wide again: no arrows', $$('.mm-tabs-arrow', tabRow.parentElement).every((arrow) => !isVisibleElement(arrow)), tabRow.scrollWidth + ' / ' + tabRow.clientWidth);
        $$('.nav-link', tabRow)[0].click();
        $('#mm-settings .btn-close').click();
        await wait(800);

        // Sections in the colours of their menu; a section and an entry of the user menu can get an own text colour
        const sectionBg = getComputedStyle(sector(0)).backgroundColor;
        check('sections in the look of their menu (background and text colour of the menu)', $$('#mm-sectors > .mm-sector').every((item) => item.classList.contains('mm-look'))
            && sectionBg !== 'rgba(0, 0, 0, 0)' && sector(0).style.backgroundColor !== '' && sector(0).style.color !== '', sectionBg + ' / ' + sector(0).style.color);
        tool(sector(0), texts.edit).click();
        await wait(800);
        check('section: own text colour offered', isVisibleElement($('#mm-f-color')) || ($('#mm-f-tab-main').click(), isVisibleElement($('#mm-f-color'))));
        $('#mm-f-color').value = '#33aa66';
        $('#mm-f-color').dispatchEvent(new Event('input'));
        $('#mm-f-apply').click();
        await wait(800);
        check('… its name in that colour', getComputedStyle($('.mm-sector-head .mm-name', sector(0))).color === 'rgb(51, 170, 102)');
        $('#mm-undo').click();
        await wait(300);
        if ($('#mm-usermenu')) {
            const userEntry = $$('#mm-usermenu .mm-entry').find((item) => tool(item, texts.edit));
            tool(userEntry, texts.edit).click();
            await wait(800);
            check('user menu: own text colour offered for its entries', isVisibleElement($('#mm-f-color')) || ($('#mm-f-tab-main').click(), isVisibleElement($('#mm-f-color'))));
            $('#mm-dialog .btn-close').click();
            await wait(800);
        }

        // Comfort and keyboard: focus kept after a click, search without hits, duplicate, Ctrl+S,
        // questions that delete focus "Cancel", arrow keys in the icon grid
        {
            const moving = $$('.mm-entry', sector(1))[1];
            const movingName = $('.mm-name', moving).textContent;
            tool(moving, texts.move_up).focus();
            tool(moving, texts.move_up).click();
            await wait(300);
            const focused = document.activeElement;
            const focusedEntry = focused ? focused.closest('.mm-entry') : null;
            check('focus: after ↑ still on a button of the moved entry (now at the top: ↓)', !!focusedEntry && $('.mm-name', focusedEntry).textContent === movingName
                && focused.dataset.mmAction === 'arrow-down', focused ? focused.outerHTML.substring(0, 120) : 'nothing');
            check('… the move is announced for screen readers, the editor itself is no live region', !$('#mm-editor').hasAttribute('aria-live')
                && (await wait(100), $('#mm-live').textContent.startsWith(movingName + ':')), $('#mm-live').textContent);
            tool(focusedEntry, texts.move_down).click();
            await wait(300);

            // Keyboard: Alt+↑ / ↓ moves an entry, Alt+Shift+↓ into the next section
            const keyEntry = $$('.mm-entry', sector(1))[1];
            const keyName = $('.mm-name', keyEntry).textContent;
            const keyFocus = tool(keyEntry, texts.edit);
            keyFocus.focus();
            keyFocus.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', altKey: true, bubbles: true, cancelable: true}));
            await wait(200);
            check('keyboard: Alt+↑ moves the entry one place up, the focus stays on it', entryNames(1)[0] === keyName
                && document.activeElement && document.activeElement.closest('.mm-entry') && $('.mm-name', document.activeElement.closest('.mm-entry')).textContent === keyName);
            document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', altKey: true, shiftKey: true, bubbles: true, cancelable: true}));
            await wait(200);
            const nextNames = entryNames(2);
            check('… Alt+Shift+↓ moves it to the start of the next section (announced)', nextNames[0] === keyName && !entryNames(1).includes(keyName)
                && (await wait(100), $('#mm-live').textContent.includes('→')), nextNames.slice(0, 3).join(',') + ' / ' + $('#mm-live').textContent);
            document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowUp', altKey: true, bubbles: true, cancelable: true}));
            await wait(200);
            check('… Alt+↑ at the top of a section: on into the section before (at its end)', entryNames(1)[entryNames(1).length - 1] === keyName && !entryNames(2).includes(keyName));
            // Back as it was
            for (let step = 0; step < 3; step++) {
                $('#mm-undo').click();
                await wait(150);
            }
            check('… three times "Undo": back at its place', entryNames(1)[1] === keyName, entryNames(1).slice(0, 3).join(','));

            // Several entries at once: boxes, the bar, hide / move, undo
            $('#mm-select-mode').click();
            await wait(200);
            // A section with at least three entries
            const selIndex = $$('#mm-sectors > .mm-sector').findIndex((item) => $$('.mm-entry', item).length >= 3);
            const boxes = () => $$('.mm-entry > .mm-select', sector(selIndex));
            check('select several: a box in front of every entry, the bar with nothing chosen', boxes().length === $$('.mm-entry', sector(selIndex)).length && boxes().length > 2
                && !$('#mm-bulk').classList.contains('d-none') && $('[data-mm-bulk="hide"]').disabled,
                boxes().length + ' of ' + $$('.mm-entry', sector(selIndex)).length + ' bar=' + $('#mm-bulk').className + ' all=' + $$('.mm-select').length + ' modal=' + !!document.querySelector('.modal.show'));
            const chosenNames = [1, 2].map((index) => $('.mm-name', $$('.mm-entry', sector(selIndex))[index]).textContent);
            [1, 2].forEach((index) => {
                boxes()[index].checked = true;
                boxes()[index].dispatchEvent(new Event('change'));
            });
            check('… two chosen: counted, the actions available', $('#mm-bulk-count').textContent === texts.selected_count.replace('%d', '2') && !$('[data-mm-bulk="hide"]').disabled);
            $('[data-mm-bulk="hide"]').click();
            await wait(200);
            const hiddenNow = (name) => $$('.mm-entry', sector(selIndex)).find((item) => $('.mm-name', item).textContent === name).classList.contains('mm-is-hidden');
            check('… "Hide" hides both, they stay chosen', chosenNames.every(hiddenNow) && boxes().filter((box) => box.checked).length === 2);
            $('#mm-undo').click();
            await wait(200);
            check('… "Undo" shows them again (the choice starts again)', !chosenNames.some(hiddenNow) && boxes().filter((box) => box.checked).length === 0);
            check('… the bar counts nothing chosen again, its actions locked', $('#mm-bulk-count').textContent === texts.selected_count.replace('%d', '0')
                && $('[data-mm-bulk="hide"]').disabled, $('#mm-bulk-count').textContent);
            [1, 2].forEach((index) => {
                boxes()[index].checked = true;
                boxes()[index].dispatchEvent(new Event('change'));
            });
            const lastSectorIndex = $$('#mm-sectors > .mm-sector').length - 1;
            const targetSector = $$('#mm-bulk-target option').find((option) => option.value && option.textContent === sectorNames()[lastSectorIndex]);
            if (targetSector) {
                $('#mm-bulk-target').value = targetSector.value;
                $('[data-mm-bulk="move"]').click();
                await wait(200);
                check('… "Move" puts both at the end of the section chosen', chosenNames.every((name) => entryNames(lastSectorIndex).includes(name)) && !chosenNames.some((name) => entryNames(selIndex).includes(name)),
                    entryNames(lastSectorIndex).join(','));
                $('#mm-undo').click();
                await wait(200);
            }
            // "Set properties…": a mark for the two chosen entries, one change for undo
            [1, 2].forEach((index) => {
                boxes()[index].checked = true;
                boxes()[index].dispatchEvent(new Event('change'));
            });
            const bulkNotices = [];
            const bulkNotify = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message) => bulkNotices.push(message);
            $('[data-mm-bulk="properties"]').click();
            await wait(800);
            check('"Set properties…": its dialog for the chosen entries, every property "Leave as is"', $('#mm-bulk-dialog').classList.contains('show')
                && $('#mm-b-intro').textContent === texts.bulk_props_intro.other.replace('%d', '2') && $('#mm-b-target').value === '' && $('#mm-b-tag-mode').value === ''
                && $('#mm-b-tag').disabled && $('#mm-b-color').disabled);
            $('#mm-b-apply').click();
            await wait(300);
            check('… nothing chosen: refused with a message, the dialog stays', $('#mm-bulk-dialog').classList.contains('show') && $('#mm-b-error').textContent === texts.bulk_props_nothing);
            $('#mm-b-tag-mode').value = 'set';
            $('#mm-b-tag-mode').dispatchEvent(new Event('change'));
            check('… "Set": its fields usable', !$('#mm-b-tag').disabled);
            $('#mm-b-apply').click();
            await wait(300);
            check('… a mark without text: refused', $('#mm-b-error').textContent === texts.bulk_props_tag_required);
            $('#mm-b-tag').value = 'UiMark';
            $('#mm-b-apply').click();
            await wait(900);
            const markedRows = () => $$('.mm-entry', sector(selIndex)).filter((item) => chosenNames.includes($('.mm-name', item).textContent) && item.textContent.includes('UiMark'));
            check('… applied: both entries get the mark, the dialog closes, a message counts them', !$('#mm-bulk-dialog').classList.contains('show') && markedRows().length === 2
                && bulkNotices.includes(texts.bulk_props_changed.replace('%d', '2')), bulkNotices.join(' | '));

            // The edit dialog always shows all its options (the former simple view is gone)
            tool($$('.mm-entry', sector(selIndex)).find((item) => chosenNames.includes($('.mm-name', item).textContent)), texts.edit).click();
            await wait(800);
            check('dialog: all options, no switch of a simple view', !$('#mm-f-all-options') && !$('#mm-f-simple-hint') && !$('#mm-dialog').classList.contains('mm-dialog-simple')
                && !$('#mm-f-tab-display-item').classList.contains('d-none') && window.getComputedStyle($('#mm-f-color-part')).display !== 'none');
            check('… the mark is shown with its value', $('#mm-f-tag').value === 'UiMark');
            $('#mm-dialog [data-bs-dismiss="modal"].btn-ghost-secondary').click();
            await wait(800);
            $('#mm-undo').click();
            await wait(300);
            check('… "Undo" removes the marks again (one change)', markedRows().length === 0);

            // The text colour: possible for every entry
            [1, 2].forEach((index) => {
                boxes()[index].checked = true;
                boxes()[index].dispatchEvent(new Event('change'));
            });
            $('[data-mm-bulk="properties"]').click();
            await wait(800);
            $('#mm-b-color-mode').value = 'set';
            $('#mm-b-color-mode').dispatchEvent(new Event('change'));
            $('#mm-b-color').value = '#aa3300';
            bulkNotices.length = 0;
            $('#mm-b-apply').click();
            await wait(900);
            check('… the text colour (possible for every entry): both changed', bulkNotices.includes(texts.bulk_props_changed.replace('%d', '2')), bulkNotices.join(' | '));
            $('#mm-undo').click();
            await wait(300);
            window.MenuManagerDialogs.notify = bulkNotify;
            $('#mm-bulk-close').click();
            await wait(200);
            check('… "Done": no boxes, no bar', boxes().length === 0 && $('#mm-bulk').classList.contains('d-none') && chosenNames.every((name) => entryNames(selIndex).includes(name)));
            // With motion: the bar glides in and out instead of popping up
            document.documentElement.classList.remove('mm-no-motion');
            $('#mm-select-mode').click();
            await wait(50);
            const barIn = {shown: !$('#mm-bulk').classList.contains('d-none'), moving: $('#mm-bulk').dataset.mmSmooth, animations: $('#mm-bulk').getAnimations().length};
            await wait(400);
            check('gently: the bar of "Multiple selection" glides in (shown at once, its height growing)', barIn.shown && barIn.moving === 'show' && barIn.animations === 1
                && !$('#mm-bulk').dataset.mmSmooth && $('#mm-bulk').getAnimations().length === 0, JSON.stringify(barIn));
            $('#mm-select-mode').click();
            await wait(50);
            const barOut = {shown: !$('#mm-bulk').classList.contains('d-none'), moving: $('#mm-bulk').dataset.mmSmooth, animations: $('#mm-bulk').getAnimations().length};
            await wait(400);
            check('… and out (hidden at the end)', barOut.shown && barOut.moving === 'hide' && barOut.animations === 1 && $('#mm-bulk').classList.contains('d-none')
                && $('#mm-bulk').style.overflow === '' && !$('#mm-bulk').dataset.mmSmooth, JSON.stringify(barOut));
            document.documentElement.classList.add('mm-no-motion');

            // Compare a version with the editor: the saved version (answered here) differs by one
            // renamed entry, one entry that is new now and one that is gone
            if ($('#mm-version-compare')) {
                const pageData = JSON.parse($('#mm-data').textContent);
                const current = JSON.parse(JSON.stringify(pageData.layout));
                const holder = current.sectors.find((item) => (item.entries || []).length >= 3);
                const renamedEntry = holder.entries[0];
                const newNow = holder.entries.splice(1, 1)[0];
                renamedEntry.label = 'Old name of the entry';
                holder.entries.push({id: 'cgone00001', custom: true, kind: 'link', label: 'Gone link', labels: {}, icon: '', url: '/front/gone.php', hidden: false, target: 'self', collapse: false, noheader: false});
                const realFetchCompare = window.fetch;
                window.fetch = (url, options) => (String(url).startsWith(pageData.version_url)
                    ? Promise.resolve(new Response(JSON.stringify({layout: current}), {status: 200}))
                    : realFetchCompare(url, options));
                // (answered after a moment: meanwhile the button shows a spinner instead of its icon)
                window.fetch = (url, options) => (String(url).startsWith(pageData.version_url)
                    ? new Promise((resolve) => window.setTimeout(() => resolve(new Response(JSON.stringify({layout: current}), {status: 200})), 300))
                    : realFetchCompare(url, options));
                $('#mm-version-compare').click();
                await wait(100);
                check('compare: a spinner on the button while loading', !!$('#mm-version-compare .spinner-border') && $('#mm-version-compare').getAttribute('aria-busy') === 'true');
                await wait(900);
                window.fetch = realFetchCompare;
                check('… and its icon back afterwards', $('#mm-version-compare i').className === 'ti ti-arrows-diff' && !$('#mm-version-compare').hasAttribute('aria-busy'));
                const listOf = (kind) => $$('#mm-compare-body [data-mm-compare="' + kind + '"] li').map((li) => li.textContent);
                check('compare: the dialog lists what is new, gone and renamed', $('#mm-compare').classList.contains('show')
                    && listOf('added').some((text) => text.startsWith(nameOf(newNow))) && listOf('removed').some((text) => text.startsWith('Gone link'))
                    && listOf('renamed').some((text) => text.includes('Old name of the entry')),
                    JSON.stringify({added: listOf('added').slice(0, 3), removed: listOf('removed'), renamed: listOf('renamed').slice(0, 3)}));
                $('#mm-compare .btn-close').click();
                await wait(600);
                // Clicked twice: the answer to the first click arrives last and is ignored (the
                // dialog keeps the differences of the newer request, without the renamed entry)
                let compareNumber = 0;
                window.fetch = (url, options) => {
                    if (!String(url).startsWith(pageData.version_url)) {
                        return realFetchCompare(url, options);
                    }
                    compareNumber++;
                    const layout = compareNumber === 1 ? current : JSON.parse(JSON.stringify(pageData.layout));
                    const reply = new Response(JSON.stringify({layout: layout}), {status: 200});
                    return new Promise((resolve) => window.setTimeout(() => resolve(reply), compareNumber === 1 ? 500 : 0));
                };
                $('#mm-version-compare').click();
                $('#mm-version-compare').click();
                await wait(1100);
                window.fetch = realFetchCompare;
                check('… an older answer arriving last does not replace the newer comparison', compareNumber === 2 && $('#mm-compare').classList.contains('show')
                    && !$('#mm-compare-body').textContent.includes('Old name of the entry') && $('#mm-version-compare i').className === 'ti ti-arrows-diff', String(compareNumber));
                $('#mm-compare .btn-close').click();
                await wait(600);
            }

            const search = $('#mm-search');
            search.value = 'zzz-nothing-like-this';
            search.dispatchEvent(new Event('input'));
            await wait(200);
            check('search without hits: message with "Clear the search"', !$('#mm-search-empty').classList.contains('d-none') && isVisibleElement($('#mm-search-clear')));
            search.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
            await wait(200);
            check('… Escape in the field clears it, everything shown again', search.value === '' && $('#mm-search-empty').classList.contains('d-none') && sectorNames().length > 3);

            // An own link (badge "Own link"; separators have no name of their own to copy)
            const customEntry = $$('#mm-sectors .mm-entry').find((item) => tool(item, texts.duplicate) && item.textContent.includes(texts.custom_link));
            // The editor is drawn anew after every change: the section is found again by its position
            const customSectorIndex = $$('#mm-sectors > .mm-sector').indexOf(customEntry.closest('.mm-sector'));
            const countBefore = $$('.mm-entry', sector(customSectorIndex)).length;
            const originalName = $('.mm-name', customEntry).textContent;
            tool(customEntry, texts.duplicate).click();
            await wait(300);
            const copies = $$('.mm-entry', sector(customSectorIndex));
            const copyIndex = copies.findIndex((item) => $('.mm-name', item).textContent === texts.copy_of.replace('%s', originalName));
            check('duplicate: a copy of the own link right below it, focus on its name', copies.length === countBefore + 1 && copyIndex >= 1
                && $('.mm-name', copies[copyIndex - 1]).textContent === originalName && document.activeElement === $('.mm-name', copies[copyIndex]),
                copies.map((item) => $('.mm-name', item).textContent).join(',') + ' / ' + copyIndex + ' / ' + (document.activeElement ? document.activeElement.className : ''));
            // An entry of GLPI: neither an own link nor a separator or heading (those can be deleted)
            const glpiEntry = $$('#mm-sectors .mm-entry').find((item) => !item.textContent.includes(texts.custom_link) && !tool(item, texts.delete));
            check('… no duplicate button for entries of GLPI', !!glpiEntry && !tool(glpiEntry, texts.duplicate));
            // The copy deleted again; the question focuses "Cancel" (Enter must not delete)
            tool(copies[copyIndex], texts.delete).click();
            await wait(800);
            check('question that deletes: the cursor on "Cancel"', !!openDialogBox() && document.activeElement === $('[data-mm-answer="cancel"]', openDialogBox()),
                document.activeElement ? document.activeElement.outerHTML.substring(0, 100) : '');
            await answer(true);
            check('… deleted with OK', $$('.mm-entry', sector(customSectorIndex)).length === countBefore);

            // Ctrl+S: submits the form with "Save" (caught here, the page stays)
            let submitted = null;
            const catchSubmit = (event) => {
                submitted = event.submitter ? event.submitter.id : 'none';
                event.preventDefault();
                event.stopImmediatePropagation();
            };
            window.addEventListener('submit', catchSubmit, true);
            document.dispatchEvent(new KeyboardEvent('keydown', {key: 's', ctrlKey: true, bubbles: true, cancelable: true}));
            await wait(200);
            window.removeEventListener('submit', catchSubmit, true);
            check('Ctrl+S saves the menu (with the button "Save")', submitted === 'mm-save', String(submitted));

            // Undo / redo: a change taken back and done again, with the buttons and with Ctrl+Z / Ctrl+Y
            const undoEntry = () => $$('.mm-entry', sector(1)).find((item) => tool(item, texts.hide) || tool(item, texts.show));
            const undoName = $('.mm-name', undoEntry()).textContent;
            const isHidden = () => $$('.mm-entry', sector(1)).find((item) => $('.mm-name', item).textContent === undoName).classList.contains('mm-is-hidden');
            const hiddenBefore = isHidden();
            tool(undoEntry(), hiddenBefore ? texts.show : texts.hide).click();
            await wait(200);
            check('undo: button active after a change', !$('#mm-undo').disabled && $('#mm-redo').disabled && isHidden() !== hiddenBefore);
            $('#mm-undo').click();
            await wait(200);
            check('… "Undo" takes the change back, "Redo" offered', isHidden() === hiddenBefore && !$('#mm-redo').disabled);
            $('#mm-redo').click();
            await wait(200);
            check('… "Redo" does it again', isHidden() !== hiddenBefore && $('#mm-redo').disabled);
            document.body.dispatchEvent(new KeyboardEvent('keydown', {key: 'z', ctrlKey: true, bubbles: true, cancelable: true}));
            await wait(200);
            check('… Ctrl+Z undoes, Ctrl+Y redoes', isHidden() === hiddenBefore
                && (document.body.dispatchEvent(new KeyboardEvent('keydown', {key: 'y', ctrlKey: true, bubbles: true, cancelable: true})), await wait(200), isHidden() !== hiddenBefore));
            // "Hide unused entries" is part of "Clean up …" now (day "Not clicked since" there): no button of its own
            check('no separate button "Hide unused entries" any more', !$('#mm-hide-unused'));

            $('#mm-search').focus();
            $('#mm-search').dispatchEvent(new KeyboardEvent('keydown', {key: 'z', ctrlKey: true, bubbles: true, cancelable: true}));
            await wait(200);
            check('… not in a text field (there the browser undoes the typing)', isHidden() !== hiddenBefore);
            $('#mm-undo').click();
            await wait(200);

            // Icon grid: one tab stop, arrows move, choosing gives the focus back to its button
            // An entry of GLPI (separators have no icon)
            tool($$('#mm-sectors .mm-entry').find((item) => !item.textContent.includes(texts.custom_link) && !tool(item, texts.delete)), texts.edit).click();
            await wait(800);
            // The tab chosen last opens again: the icon is on "General"
            $('#mm-f-tab-main').click();
            await wait(400);
            $('#mm-f-icon-toggle').click();
            await wait(400);
            const iconOptions = $$('#mm-icon-grid .mm-icon-option');
            check('icon grid: one tab stop', iconOptions.filter((option) => option.tabIndex === 0).length === 1);
            const start = iconOptions.find((option) => option.tabIndex === 0);
            // (after the dialog has put the cursor into the name field)
            await wait(400);
            start.focus();
            start.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true, cancelable: true}));
            const second = document.activeElement;
            check('… the right arrow moves to the next icon', second === iconOptions[iconOptions.indexOf(start) + 1] && second.tabIndex === 0 && start.tabIndex === -1,
                iconOptions.indexOf(start) + ' -> ' + iconOptions.indexOf(second) + ' of ' + iconOptions.length + ' ' + (second ? second.outerHTML.substring(0, 80) : ''));
            second.click();
            await wait(300);
            check('… choosing an icon: the focus back on the button of the grid', document.activeElement === $('#mm-f-icon-toggle'));
            // Description (tooltip) and mark of the entry
            $('#mm-f-tab-display').click();
            await wait(400);
            check('description offered for entries on "Display", the mark there too', isVisibleElement($('#mm-f-description')) && $('#mm-f-display').contains($('#mm-f-tag')));
            $('#mm-f-description').value = 'All the profiles';
            check('keyboard shortcut offered for entries', isVisibleElement($('#mm-f-shortcut')));
            $('#mm-f-shortcut').value = 'p';
            $('#mm-f-home').checked = true;
            $('#mm-f-tag').value = 'New';
            // Collapsed or hidden menus, not both: switching one on switches the other off
            $('#mm-f-collapse').click();
            $('#mm-f-hidemenus').click();
            check('page options: "Hide the menus" switches "Collapse the menus" off', $('#mm-f-hidemenus').checked && !$('#mm-f-collapse').checked);
            $('#mm-f-collapse').click();
            check('… and the other way round', $('#mm-f-collapse').checked && !$('#mm-f-hidemenus').checked);
            check('… "Hide the navigation" first', $('.mm-f-pageopts input[type="checkbox"]').id === 'mm-f-noheader');
            // Two options of the page: one badge "Options (2)" in the list
            $('#mm-f-noheader').checked = true;
            const editedName = $('#mm-f-label').value || $('#mm-f-label').placeholder;
            $('#mm-f-apply').click();
            await wait(800);
            const tagged = $$('#mm-sectors .mm-entry').find((item) => $$('.badge', item).some((b) => b.textContent === 'New'));
            const optionsBadge = tagged ? $$('.badge', tagged).find((b) => b.textContent === texts.badge_options.replace('%d', '2')) : null;
            check('… the shortcut shown as badge', !!tagged && $$('.badge', tagged).some((b) => b.textContent === 'Alt+Shift+P'));
            check('… the start page shown as badge, only one entry has it', !!tagged && $$('.badge', tagged).some((b) => b.textContent === texts.badge_home)
                && $$('#mm-sectors .badge').filter((b) => b.textContent === texts.badge_home).length === 1);
            check('two options of the page: one badge "Options (2)" naming them in its tooltip', !!optionsBadge && optionsBadge.title.includes(texts.badge_collapse) && optionsBadge.title.includes(texts.badge_noheader)
                && !optionsBadge.title.includes(texts.badge_hidemenus)
                && !$$('.badge', tagged).some((b) => b.textContent === texts.badge_collapse));
            check('… shown in the editor: the mark as badge, the description in the tooltip of the name', !!tagged && $('.mm-name', tagged).title.includes('All the profiles'),
                editedName + ' / ' + (tagged ? $('.mm-name', tagged).title : 'no entry with the mark'));

            // Limits of an own link: a right of GLPI and single users (by login)
            const limitData = JSON.parse($('#mm-data').textContent);
            const ownLink = () => $$('#mm-sectors .mm-entry').find((item) => item.textContent.includes(texts.custom_link) && tool(item, texts.duplicate));
            tool(ownLink(), texts.edit).click();
            await wait(800);
            $('#mm-f-tab-rights').click();
            await wait(400);
            $('#mm-f-required').checked = true;
            check('own link: right, users and "required" offered on "Rights" (shared layout)', isVisibleElement($('#mm-f-right')) && isVisibleElement($('#mm-f-users-input'))
                && $('#mm-f-rights').contains($('#mm-f-required')) && !$('#mm-f-required').closest('.mm-f-required-part').classList.contains('d-none')
                && $$('#mm-f-right option').length === (limitData.rights || []).length + 1 && $('#mm-f-right-level').disabled);
            $('#mm-f-right').value = (limitData.rights || [{name: ''}])[0].name;
            $('#mm-f-right').dispatchEvent(new Event('change'));
            $('#mm-f-right-level').value = '4';
            $('#mm-f-users-input').value = ' JDoe ';
            $('#mm-f-users-input').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
            $('#mm-f-not-users-input').value = 'guest';
            check('… Enter adds the login as a chip (lowercase), the dialog stays open', $$('#mm-f-users [data-mm-login]').map((chip) => chip.dataset.mmLogin).join(',') === 'jdoe'
                && $('#mm-dialog').classList.contains('show') && !$('#mm-f-right-level').disabled);
            $('#mm-f-apply').click();
            await wait(800);
            const limitedText = ownLink().textContent;
            check('… applied (a login still in the field counts too): badges for users, excluded users, the right and "required"', limitedText.includes(texts.badge_users.replace('%s', 'jdoe'))
                && limitedText.includes(texts.badge_required)
                && limitedText.includes(texts.badge_not_users.replace('%s', 'guest')) && limitedText.includes(texts.badge_right.split('%s')[0]), limitedText.substring(0, 300));
            tool(ownLink(), texts.edit).click();
            await wait(800);
            $('#mm-f-tab-rights').click();
            await wait(400);
            $('#mm-f-users [data-mm-login="jdoe"] .btn-close').click();
            $('#mm-f-not-users [data-mm-login="guest"] .btn-close').click();
            $('#mm-f-right').value = '';
            $('#mm-f-right').dispatchEvent(new Event('change'));
            $('#mm-f-required').checked = false;
            $('#mm-f-apply').click();
            await wait(800);
            check('… removed again: no badges', !ownLink().textContent.includes(texts.badge_users.replace('%s', '')) && !ownLink().textContent.includes(texts.badge_right.split('%s')[0]));
        }

        // Help: side panel with chapters, also from a dialog (it lies above the dialog)
        const helpShown = () => $('#mm-help').classList.contains('show');
        // Until Bootstrap's slide animation has finished (it takes longer in headless Chromium)
        // (when open: also until the panel has really slid into the window – CSS transitions run
        // unevenly under the virtual time of headless Chromium)
        // Height of the search field at the top of the help: it stays there while the help scrolls,
        // so a chapter or section jumped to lies right below it (editor.js scrollHelpTo())
        const helpCovered = () => ($('#mm-help .mm-help-search') || {offsetHeight: 0}).offsetHeight;
        const helpSettled = async () => {
            const moving = () => $('#mm-help').classList.contains('showing') || $('#mm-help').classList.contains('hiding')
                || (helpShown() && $('#mm-help').getBoundingClientRect().right > window.innerWidth + 1);
            for (let i = 0; i < 50 && moving(); i++) {
                await wait(100);
            }
            await wait(400);
        };
        // No slide animation of the help in this test: it is checked where the panel lies, and the
        // animation runs unevenly under the virtual time of headless Chromium
        const noSlide = document.createElement('style');
        // (nor of its chapters: an open one from an earlier step – e.g. by a "?" – would still be
        // closing while the next one opens)
        noSlide.textContent = '#mm-help.offcanvas, #mm-help .collapsing { transition: none !important; }';
        document.head.append(noSlide);
        const pressEscape = () => (document.activeElement || document.body).dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        // "Nothing read before": earlier steps of this test may have opened a chapter (e.g. by a link
        // "More in the help" of a message), which the help remembers
        // The button "Help" of the editor opens the chapter about arranging; the chapter read last
        // opens for a "?" without a chapter (data-mm-help="", e.g. the one of the support request
        // outside the settings): such a button, only for this test
        const readLastHelp = document.createElement('button');
        readLastHelp.type = 'button';
        readLastHelp.dataset.mmHelp = '';
        readLastHelp.hidden = true;
        document.body.append(readLastHelp);
        const helpReadBefore = window.localStorage.getItem('menumanager.help') || '';
        window.localStorage.removeItem('menumanager.help');
        readLastHelp.click();
        await helpSettled();
        check('help: panel opens with "Getting started" (nothing read before)', helpShown() && $('#mm-help-start-body').classList.contains('show'),
            'shown ' + helpShown() + ', open: ' + $$('#mm-help .accordion-collapse.show').map((body) => body.id).join(',') + ', read before: ' + helpReadBefore);
        check('… chapters about the settings for everybody shown (right "Update")', !!$('#mm-help-appearance') && $$('#mm-help .accordion-item').length >= 8, $$('#mm-help .accordion-item').length);
        // The Pro functions: the badge "PRO" right after the heading of their section (and of a
        // question about one), the texts no longer say "a Pro function"
        {
            const helpPro = JSON.parse($('#mm-data').textContent).pro;
            const badgeAfter = (heading, feature) => !!heading && !!heading.lastElementChild && heading.lastElementChild.matches('.mm-pro-badge')
                && (!helpPro || heading.lastElementChild.dataset.mmPro === feature) && !!heading.lastElementChild.getAttribute('aria-label');
            const proSections = {'arrange-cleanup': 'cleanup', 'display-home': 'home', 'links-count': 'count', 'limits-users': 'limits', 'limits-whynot': 'whynot', 'layouts-copy': 'copy',
                'versions-compare': 'compare', 'settings-stats': 'stats', 'settings-sync': 'sync', 'appearance-logo-own': 'logo', 'appearance-image': 'appearance', 'settings-own-css': 'own_css', 'appearance-support': 'support'};
            const missing = Object.entries(proSections).filter(([key, feature]) => !badgeAfter($('#mm-help-' + key + ' > h4, #mm-help-' + key + ' > h5'), feature)).map(([key]) => key);
            check('help: the badge "PRO" after the heading of each section about a Pro function', missing.length === 0, missing.join(', '));
            check('… also after a question about one ("An embedded website stays empty")', badgeAfter($('#mm-help-faq-embed'), 'embed'));
            // (the logo: only "Own logo" needs Pro, the badge follows that paragraph, not the heading "Logo")
            check('… not after the heading of a free section', !$('#mm-help-limits-profiles .mm-pro-badge') && !$('#mm-help-display-mark .mm-pro-badge')
                && !$('#mm-help-appearance-logo > h5 .mm-pro-badge'));
            const proWords = $$('#mm-help .mm-help-section p').filter((text) => /\(a Pro function\)|A Pro function:|a Pro function;/.test(text.textContent));
            check('… the texts of the sections no longer say "a Pro function"', proWords.length === 0, proWords.map((text) => text.textContent.slice(0, 60)).join(' | '));
        }
        $('#mm-help-versions-head button').click();
        await wait(800);
        check('… a click inside the help keeps it open, the chapter is remembered', helpShown() && JSON.parse(window.localStorage.getItem('menumanager.help') || '[]')[0] === 'versions');
        $('#mm-sectors').click();
        await helpSettled();
        check('… a click outside the help closes it', !helpShown());
        readLastHelp.click();
        await helpSettled();
        check('… opened again: the chapter read last', helpShown() && $('#mm-help-versions-body').classList.contains('show') && !$('#mm-help-start-body').classList.contains('show'));
        pressEscape();
        await helpSettled();
        check('… Escape closes it', !helpShown());

        tool(sector(0), texts.add_link).click();
        await wait(800);
        // The chapter moves gently to the top of the help (scrollTo with "smooth")
        const helpScroller = $('#mm-help .offcanvas-body');
        const realScrollTo = helpScroller.scrollTo.bind(helpScroller);
        const helpScrolls = [];
        helpScroller.scrollTo = (options) => {
            helpScrolls.push(options);
            realScrollTo(options);
        };
        $('#mm-f-search-part [data-mm-help="links-choose"]').click();
        await helpSettled();
        await wait(1300);
        helpScroller.scrollTo = realScrollTo;
        // The "?" of "Choose in GLPI" points to its section of the chapter: that section is at the top
        const linksTop = $('#mm-help-links-choose').getBoundingClientRect().top - helpScroller.getBoundingClientRect().top - helpCovered();
        const helpAtEnd = helpScroller.scrollTop + helpScroller.clientHeight >= helpScroller.scrollHeight - 2;
        // Smooth scrolling does not run in the headless browser of the test (virtual time): the
        // gentle request is checked, and that the chapter is at the top in the end anyway (the
        // correction after the scrolling, which also catches a chapter still shrinking above)
        check('… the section scrolled gently to the top of the help, and is there in the end', helpScrolls.some((o) => o && o.behavior === 'smooth')
            && (Math.abs(linksTop) <= 2 || helpAtEnd), JSON.stringify({scrolls: helpScrolls, linksTop: linksTop, atEnd: helpAtEnd}));
        check('… "?" in the dialog of a link: chapter "Links and targets" (section "Choose in GLPI"), the dialog stays open', helpShown() && $('#mm-help-links-body').classList.contains('show')
            && !$('#mm-help-versions-body').classList.contains('show') && $('#mm-dialog').classList.contains('show'));
        const helpBox = $('#mm-help').getBoundingClientRect();
        const atHelp = document.elementFromPoint(helpBox.left + 20, helpBox.top + 80);
        check('… the panel lies above the dialog', atHelp && $('#mm-help').contains(atHelp),
            (atHelp ? atHelp.tagName + '#' + atHelp.id + '.' + atHelp.className : 'nothing') + ' box=' + Math.round(helpBox.left) + ',' + Math.round(helpBox.top) + ' w=' + Math.round(helpBox.width) + ' parent=' + $('#mm-help').parentElement.tagName + ' z=' + getComputedStyle($('#mm-help')).zIndex);
        // The search of the help next to the open dialog: the dialog's focus trap must not take the
        // cursor back (before, nothing could be typed into it from a dialog)
        $('#mm-help-search').focus();
        await wait(100);
        check('… the search of the help keeps the focus next to the open dialog', document.activeElement === $('#mm-help-search'), document.activeElement ? document.activeElement.id || document.activeElement.className : '');
        $('#mm-help-search').blur();
        pressEscape();
        await helpSettled();
        check('… Escape closes the help, not the dialog', !helpShown() && $('#mm-dialog').classList.contains('show'));
        pressEscape();
        await wait(800);
        check('… a second Escape closes the dialog (as before)', !$('#mm-dialog').classList.contains('show'));
        tool(sector(0), texts.add_link).click();
        await wait(800);
        $('#mm-f-search-part [data-mm-help="links-choose"]').click();
        await helpSettled();
        $('#mm-f-label').click();
        await helpSettled();
        check('… a click into the dialog closes the help, the dialog stays', !helpShown() && $('#mm-dialog').classList.contains('show'));
        // Pinned help (only in windows of at least 992 px – the test window is 1400 px wide): docked
        // next to the dialog, not closed by a click into the dialog or its Escape, remembered
        $('#mm-f-search-part [data-mm-help="links-choose"]').click();
        await helpSettled();
        $('#mm-help-pin').click();
        await wait(200);
        check('pinned help: the page and the dialogs end left of it', document.body.classList.contains('mm-help-docked') && $('#mm-help-pin').getAttribute('aria-pressed') === 'true'
            && $('#mm-dialog .modal-dialog').getBoundingClientRect().right <= $('#mm-help').getBoundingClientRect().left + 1,
            Math.round($('#mm-dialog .modal-dialog').getBoundingClientRect().right) + ' / ' + Math.round($('#mm-help').getBoundingClientRect().left));
        check('… remembered in the browser', JSON.stringify(JSON.parse(window.localStorage.getItem('menumanager.help-pin') || '[]').slice(0, 2)) === '[1,1]');
        // The page ends at the help also while a dialog is open (Bootstrap's padding of <body> while
        // a dialog is open must not take the room away: the page jumped behind the help)
        const pageBox = document.querySelector('body > .page');
        check('… the page ends left of the help while the dialog is open', !pageBox || pageBox.getBoundingClientRect().right <= $('#mm-help').getBoundingClientRect().left + 1,
            pageBox ? Math.round(pageBox.getBoundingClientRect().right) + ' / ' + Math.round($('#mm-help').getBoundingClientRect().left) : '');
        $('#mm-f-label').click();
        $('#mm-f-label').focus();
        await helpSettled();
        check('… a click into the dialog keeps it open', helpShown() && $('#mm-dialog').classList.contains('show'));
        $('#mm-dialog [data-mm-help="links-open"]').click();
        await helpSettled();
        check('… a "?" scrolls it to its part, it stays docked', helpShown() && document.body.classList.contains('mm-help-docked') && $('#mm-help-links-body').classList.contains('show'));
        $('#mm-f-label').focus();
        pressEscape();
        await helpSettled();
        check('… Escape outside the help does not close it', helpShown());
        $('#mm-help-resize').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true, cancelable: true}));
        await wait(100);
        check('… ← on its edge makes it wider (stored)', Number(JSON.parse(window.localStorage.getItem('menumanager.help-pin') || '[]')[2]) > 0);
        $('#mm-help-pin').click();
        await wait(200);
        check('… unpinned: no longer docked', !document.body.classList.contains('mm-help-docked') && JSON.parse(window.localStorage.getItem('menumanager.help-pin') || '[]')[0] === 0);
        // The X in the search field and a "?" after a search (help still open next to the dialog)
        const helpInput = $('#mm-help-search');
        helpInput.value = 'Favoriten';
        helpInput.dispatchEvent(new Event('input', {bubbles: true}));
        await wait(400);
        check('help search: the X shows while something is typed', !$('#mm-help-search-clear').classList.contains('d-none'));
        $('#mm-help-search-clear').click();
        await wait(100);
        check('… the X empties the field at once, the cursor stays, the chapters are back', helpInput.value === '' && document.activeElement === helpInput
            && $('#mm-help-search-clear').classList.contains('d-none') && !$('#mm-help-chapters').classList.contains('d-none'));
        helpInput.value = 'Symbol';
        helpInput.dispatchEvent(new Event('input', {bubbles: true}));
        await wait(400);
        $('#mm-dialog [data-mm-help="links-open"]').click();
        await helpSettled();
        check('… a "?" after a search ends it and shows its part', helpInput.value === '' && $('#mm-help-results').classList.contains('d-none')
            && !$('#mm-help-chapters').classList.contains('d-none') && $$('#mm-help mark.mm-help-hit').length === 0 && $('#mm-help-links-body').classList.contains('show'));
        window.localStorage.removeItem('menumanager.help-pin');
        // Suggestions of the browser (rememberDialogInput()): the free-text fields have a name and lie in
        // the own form of the dialog (outside #mm-form); search and filter fields are left out
        const namedFields = ['mm-f-label', 'mm-f-url', 'mm-f-description', 'mm-f-tag'];
        check('edit dialog: free-text fields with a name in their own form, for the browser\'s suggestions', namedFields.every((id) => $('#' + id).name !== '' && $('#' + id).closest('#mm-f-form'))
            && !$('#mm-f-form').closest('#mm-form') && ['mm-icon-search', 'mm-f-groups-filter', 'mm-f-entities-filter', 'mm-f-shortcut'].every((id) => !$('#' + id) || $('#' + id).getAttribute('autocomplete') === 'off'));
        $('#mm-help .btn-close').click();
        await helpSettled();
        $('#mm-dialog .btn-close').click();
        await wait(800);
        readLastHelp.click();
        await helpSettled();
        check('… the chapter opened by "?" is not remembered: the button shows the one read last', $('#mm-help-versions-body').classList.contains('show') && !$('#mm-help-links-body').classList.contains('show'));
        pressEscape();
        await helpSettled();

        // The "?" next to the labels of the dialogs and the settings (help_button.html.twig): each
        // points to a chapter or section of the help that is there for this user, and the options
        // that need explaining have one, pointing to their own section
        {
            // Without the button "Help" (empty key: the chapter read last) and the links "More in the help" of messages
            const helpButtons = $$('[data-mm-help]').filter((button) => button.dataset.mmHelp !== '' && !button.classList.contains('mm-message-help'));
            const missingHelp = helpButtons.map((button) => button.dataset.mmHelp).filter((key) => !document.getElementById('mm-help-' + key));
            check('help: every "?" of the dialogs and the settings points to a chapter or section of the help', helpButtons.length >= 30 && missingHelp.length === 0, helpButtons.length + ' buttons, missing: ' + missingHelp.join(', '));
            check('… each "?" names its topic for screen readers and as tooltip', $$('.mm-help-button').every((button) => (button.getAttribute('aria-label') || '').length > 0 && button.title === button.getAttribute('aria-label')));
            const expectedHelp = {
                '#mm-f-content-part': 'links-content',
                '#mm-f-bar-part': 'links-open-bar',
                '#mm-f-count-part': 'links-count',
                '.mm-f-pageopts': 'links-page-options',
                '#mm-f-help-part': 'links-help-target',
                '#mm-f-shortcut-part': 'display-shortcut',
                '#mm-f-tag-part': 'display-mark',
                '#mm-f-home-part': 'display-home',
                '#mm-f-panel-part': 'display-panel',
                '#mm-f-in-header-part': 'header-bar',
                '#mm-f-in-footer-part': 'footer-bar',
                '.mm-f-period-part': 'limits-period',
                '.mm-f-groups-part': 'limits-groups',
                '.mm-f-entities-part': 'limits-entities',
                '.mm-f-right-part': 'limits-right',
                '.mm-f-users-part': 'limits-users',
                '.mm-f-required-part': 'limits-required',
                '#mm-s-panel-part': 'settings-panel',
                '#mm-s-panel_width-part': 'settings-panel-width',
                '#mm-s-favorites_place-part': 'settings-favorites',
                '#mm-s-recent_place-part': 'settings-recent-place',
                '#mm-s-autohide-part': 'settings-autohide',
                '#mm-appearance': 'appearance-glpi',
                '#mm-appearance-header': 'appearance-header',
            };
            const wrongHelp = Object.entries(expectedHelp).filter(([part, key]) => !$(part + ' [data-mm-help="' + key + '"]')).map(([part]) => part);
            check('… key options have a "?" to their own section (embedding, page options, start page, limits, extra menu, hiding at the edge, …)', wrongHelp.length === 0, wrongHelp.join(', '));
            check('… the fields of the appearance too (own appearance, logo, image, height)', ['appearance-own', 'appearance-logo', 'appearance-image'].every((key) => !!$('#mm-appearance [data-mm-help="' + key + '"]'))
                && !!$('#mm-appearance-footer [data-mm-help="appearance-height"]'));
            // The sections of the settings for everybody ("admin") only with the right "Update" (given here)
            check('… the General tab: versions and statistics', !!$('#mm-settings-general [data-mm-help="settings-versions"]') && !!$('#mm-settings-general [data-mm-help="settings-stats"]')
                && (!$('#mm-sync') || !!$('#mm-sync [data-mm-help="settings-sync"]')));
            // A "?" of the dialog opens the help at its section (not only at the chapter)
            tool(sector(0), texts.add_link).click();
            await wait(800);
            $('#mm-f-bar-part [data-mm-help]').click();
            await helpSettled();
            check('… the "?" of the line above embedded websites opens "How a link opens" in "Links and targets", at its paragraph about the line', helpShown() && $('#mm-help-links-body').classList.contains('show')
                && !!$('#mm-help-links-open.mm-help-section #mm-help-links-open-bar.mm-help-anchor'));
            // The paragraph is at the top of the help now (scrolled there exactly, not only to its section)
            {
                // (after the correction of the scrolling: smooth scrolling does not run under the virtual time)
                await wait(1300);
                const scroller = $('#mm-help .offcanvas-body');
                const offset = $('#mm-help-links-open-bar').getBoundingClientRect().top - scroller.getBoundingClientRect().top - helpCovered();
                check('… scrolled exactly to that paragraph', Math.abs(offset) <= 4, Math.round(offset));
            }
            // References between parts of the help ("[[key|words]]"): links that open their part
            {
                const reference = $('#mm-help-links-open a.mm-help-ref[data-mm-help="faq-embed"]');
                check('… references in the help texts are links to the part they name (no brackets left)', !!reference && !$('#mm-help').textContent.includes('[['), reference ? reference.textContent : 'no link');
                if (reference) {
                    reference.click();
                    await helpSettled();
                    check('… a click opens that part (another chapter: "Questions and problems")', $('#mm-help-faq-body').classList.contains('show') && !$('#mm-help-links-body').classList.contains('show'));
                }
            }
            pressEscape();
            await helpSettled();
            pressEscape();
            await wait(800);
        }

        // Ratings of the help: stars below chapters and questions; 5 stars only stored, fewer ask
        // for a comment that goes to developer-labs.com (both requests answered here, nothing is sent)
        {
            const pageData = JSON.parse($('#mm-data').textContent);
            const rateBox = (key) => $('.mm-rate[data-mm-rate="' + key + '"]');
            // Whether the text below the stars is the template of the editor with a number of stars
            // for "%1$d" and a date for "%2$s" (the template's other characters escaped for the RegExp)
            const ratingText = (state, template) => !!state && new RegExp('^' + template.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
                .replace('%1\\$d', '\\d').replace('%2\\$s', '.+') + '$').test(state.textContent);
            const ratingRequests = [];
            const ratingNotices = [];
            let feedbackAnswer = {status: 200, body: {ok: true, status: 'sent', message: 'Thank you for your feedback.'}};
            const stored = {};
            const realFetchRating = window.fetch;
            const realNotifyRating = window.MenuManagerDialogs.notify;
            window.MenuManagerDialogs.notify = (message, level) => ratingNotices.push((level || '') + ':' + message);
            window.fetch = (url, options) => {
                if (url === pageData.help_rating_url) {
                    const body = new URLSearchParams(options.body);
                    ratingRequests.push({kind: 'store', key: body.get('key'), rating: body.get('rating'), sent: body.get('sent')});
                    stored[body.get('key')] = {rating: Number(body.get('rating')), date: '2026-10-28', sent: body.get('sent') === '1'};
                    return Promise.resolve(new Response(JSON.stringify({ratings: stored}), {status: 200}));
                }
                if (url === pageData.feedback_url) {
                    ratingRequests.push({kind: 'feedback', body: JSON.parse(options.body), credentials: options.credentials});
                    return Promise.resolve(new Response(JSON.stringify(feedbackAnswer.body), {status: feedbackAnswer.status}));
                }
                return realFetchRating(url, options);
            };
            try {
                check('rating: stars below every chapter and every question of the FAQ', $$('#mm-help .accordion-item').every((item) => !!$('.mm-rate', item))
                    && $$('#mm-help .mm-help-faq dd').every((answerBox) => !!$('.mm-rate', answerBox)) && $$('.mm-rate-star', rateBox('links')).length === 5);
                check('rating: stars below every section, with the key of the section', $$('#mm-help .mm-help-section').length > 0
                    && $$('#mm-help .mm-help-section').every((sectionBox) => !!$('.mm-rate[data-mm-rate="' + sectionBox.id.replace(/^mm-help-/, '') + '"]', sectionBox)));
                $('#mm-help-open').click();
                await helpSettled();
                $('#mm-help-links-head button').click();
                await helpSettled();
                // 5 stars: stored, not sent, no dialog
                $$('.mm-rate-star', rateBox('links'))[4].click();
                await wait(600);
                check('… 5 stars: stored without sending, no question', ratingRequests.length === 1 && ratingRequests[0].kind === 'store' && ratingRequests[0].key === 'links'
                    && ratingRequests[0].rating === '5' && ratingRequests[0].sent === '0' && !openDialogBox(), JSON.stringify(ratingRequests));
                check('… shown: 5 gold stars and "your rating"', $$('.mm-rate-star.mm-on', rateBox('links')).length === 5
                    && $('.mm-rate-state', rateBox('links')).textContent.startsWith(texts.rate_yours.split(':')[0]) && ratingNotices.some((n) => n === 'info:' + texts.rate_thanks),
                    $('.mm-rate-state', rateBox('links')).textContent);
                // Fewer stars: the question; cancelled = nothing stored or sent
                ratingRequests.length = 0;
                $$('.mm-rate-star', rateBox('links'))[2].click();
                await wait(800);
                const feedbackBox = openDialogBox();
                check('… 3 stars: asks what was missing, above the help, points to tick, optional comment, name and e-mail', !!feedbackBox && feedbackBox.classList.contains('mm-above-help')
                    && Number(getComputedStyle(feedbackBox).zIndex) > Number(getComputedStyle($('#mm-help')).zIndex)
                    && $$('.mm-dialog-choices input[type="checkbox"]', feedbackBox).length === 7 && $('.mm-dialog-choices label', feedbackBox).textContent === texts.rate_unclear
                    && !$('textarea[name="message"]', feedbackBox).required && !$('input[name="name"]', feedbackBox).required && $('input[name="email"]', feedbackBox).type === 'email');
                await answer(false);
                check('… cancelled: nothing stored or sent, the help stays open', ratingRequests.length === 0 && $$('.mm-rate-star.mm-on', rateBox('links')).length === 5 && helpShown());
                // Sent: a point ticked or a comment needed, e-mail checked
                $$('.mm-rate-star', rateBox('links'))[1].click();
                await wait(800);
                $('[data-mm-answer="ok"]', openDialogBox()).click();
                await wait(300);
                const needOne = $('.alert-danger', openDialogBox());
                check('… with nothing ticked and no comment the dialog stays open and says so', !!openDialogBox() && !!needOne && !needOne.classList.contains('d-none')
                    && needOne.textContent === texts.rate_need_one && ratingRequests.length === 0);
                const reasonBoxes = $$('.mm-dialog-choices input', openDialogBox());
                reasonBoxes[0].click();
                check('… ticking a point removes the message', needOne.classList.contains('d-none'));
                reasonBoxes[2].click();
                $('textarea[name="message"]', openDialogBox()).value = 'The part about embedding is unclear.';
                $('input[name="email"]', openDialogBox()).value = 'not-an-address';
                $('[data-mm-answer="ok"]', openDialogBox()).click();
                await wait(300);
                check('… an invalid e-mail address is marked too', !!openDialogBox() && $('input[name="email"]', openDialogBox()).classList.contains('is-invalid') && ratingRequests.length === 0);
                $('input[name="email"]', openDialogBox()).value = 'anna@example.com';
                $('input[name="name"]', openDialogBox()).value = 'Anna';
                await answer(true);
                await wait(600);
                const sent = ratingRequests.find((r) => r.kind === 'feedback');
                check('… sent to the feedback address: subject, comment with the versions, rating, name, e-mail, language; without cookies', !!sent && sent.credentials === 'omit'
                    && sent.body.subject === 'Menu Manager: ' + rateBox('links').dataset.mmRateTitle && sent.body.rating === 2 && sent.body.name === 'Anna' && sent.body.email === 'anna@example.com'
                    && sent.body.message.startsWith(texts.rate_chosen + '\n- ' + texts.rate_unclear + '\n- ' + texts.rate_too_short + '\n\nThe part about embedding is unclear.')
                    && sent.body.message.includes('Menu Manager ' + pageData.plugin_version + ', GLPI ' + pageData.glpi_version + ', ')
                    && sent.body.message.endsWith('\n' + texts.rate_help_part + ': ' + rateBox('links').dataset.mmRateTitle + ' (links)')
                    && ['de', 'en'].includes(sent.body.lang), JSON.stringify(sent));
                const storedSent = ratingRequests.find((r) => r.kind === 'store');
                check('… then stored as sent, shown with 2 stars', ratingRequests.indexOf(storedSent) > ratingRequests.indexOf(sent) && storedSent.rating === '2' && storedSent.sent === '1'
                    && $$('.mm-rate-star.mm-on', rateBox('links')).length === 2 && ratingText($('.mm-rate-state', rateBox('links')), texts.rate_sent) && $('.mm-rate-state', rateBox('links')).classList.contains('mm-rate-sent'));
                // The receiver refuses (or cannot be reached): stored as not sent, with a message
                ratingRequests.length = 0;
                ratingNotices.length = 0;
                feedbackAnswer = {status: 500, body: {ok: false, status: 'error', message: 'Technical problem.'}};
                $$('.mm-rate-star', rateBox('faq-embed'))[0].click();
                await wait(800);
                // (only a point ticked, no comment: enough)
                $$('.mm-dialog-choices input', openDialogBox())[6].click();
                await answer(true);
                await wait(600);
                const sentOnlyPoint = ratingRequests.find((r) => r.kind === 'feedback');
                check('… a point without a comment is sent as well', !!sentOnlyPoint && sentOnlyPoint.body.message.startsWith(texts.rate_chosen + '\n- ' + texts.rate_not_working + '\n\n-- \n'),
                    sentOnlyPoint ? sentOnlyPoint.body.message : '');
                const storedFailed = ratingRequests.find((r) => r.kind === 'store');
                check('… not accepted: stored as not sent, error shown', !!storedFailed && storedFailed.key === 'faq-embed' && storedFailed.sent === '0'
                    && ratingNotices.some((n) => n.startsWith('error:' + texts.rate_failed)) && ratingText($('.mm-rate-state', rateBox('faq-embed')), texts.rate_not_sent) && !$('.mm-rate-state', rateBox('faq-embed')).classList.contains('mm-rate-sent'), ratingNotices.join(' | '));
                check('… the help stayed open the whole time', helpShown());
            } finally {
                window.fetch = realFetchRating;
                window.MenuManagerDialogs.notify = realNotifyRating;
            }
            pressEscape();
            await helpSettled();
        }

        // The same in the settings dialog
        $('#mm-settings-open').click();
        await wait(800);
        $('#mm-settings-tab-appearance').click();
        await wait(600);
        $('#mm-appearance [data-mm-help="appearance-glpi"]').click();
        await helpSettled();
        await wait(1000);
        const helpBody = $('#mm-help .offcanvas-body');
        const glpiSectionTop = $('#mm-help-appearance-glpi').getBoundingClientRect().top - helpBody.getBoundingClientRect().top - helpCovered();
        check('settings: "?" of the tab "GLPI menu" opens "Appearance and settings" next to the dialog, at its section of that tab', helpShown() && $('#mm-help-appearance-body').classList.contains('show')
            && $('#mm-settings').classList.contains('show') && Math.abs(glpiSectionTop) <= 2, String(Math.round(glpiSectionTop)));
        check('… the chapter divided by the tabs of the settings', ['personal', 'general', 'glpi', 'user', 'panel', 'footer', 'info'].every((tab) => !!$('#mm-help-appearance-' + tab + '.mm-help-section')));
        pressEscape();
        await helpSettled();
        check('… Escape closes the help, the settings stay open', !helpShown() && $('#mm-settings').classList.contains('show'));
        // The "?" of the tab "Footer": its section
        $('#mm-settings-tab-footer').click();
        await wait(600);
        $('#mm-appearance-footer [data-mm-help]').click();
        await helpSettled();
        await wait(1000);
        const footerSectionTop = $('#mm-help-appearance-footer').getBoundingClientRect().top - helpBody.getBoundingClientRect().top - helpCovered();
        check('… the "?" of the tab "Footer": its section', $('#mm-appearance-footer [data-mm-help]').dataset.mmHelp === 'appearance-footer'
            && Math.abs(footerSectionTop) <= 2, String(Math.round(footerSectionTop)));
        pressEscape();
        await helpSettled();
        $('#mm-settings .btn-close, #mm-settings [data-bs-dismiss="modal"]').click();
        await wait(800);

        // Backup made on uninstall: hint with "Restore" and "Discard" (after a confirmation)
        check('backup: hint shown', !!$('#mm-backup') && $('#mm-backup').textContent.includes('2026'));
        const realFetch4 = window.fetch;
        const backupRequests = [];
        window.fetch = (url, options) => {
            backupRequests.push({url: String(url), body: options.body});
            return Promise.resolve(new Response('{}', {status: 500}));
        };
        const realNotify2 = window.MenuManagerDialogs.notify;
        const backupNotices = [];
        window.MenuManagerDialogs.notify = (message) => backupNotices.push(message);
        $('#mm-backup [data-mm-backup="restore"]').click();
        await wait(800);
        check('… "Restore" asks first (it replaces everything)', dialogMessage() === texts.backup_restore, dialogMessage());
        await answer(false);
        check('… cancelled: nothing sent', backupRequests.length === 0);
        $('#mm-backup [data-mm-backup="discard"]').click();
        await wait(800);
        await answer(true);
        await wait(400);
        check('… "Discard" confirmed: sent to the server', backupRequests.length === 1 && backupRequests[0].url.endsWith('/plugins/menumanager/backup') && backupRequests[0].body.get('operation') === 'discard');
        check('… failure without a reason from the server: a general message', backupNotices.includes(texts.backup_failed), backupNotices.join(' | '));
        // With a reason (e.g. "no backup any more"): that is shown
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({error: 'There is no backup any more.'}), {status: 404, headers: {'Content-Type': 'application/json'}}));
        $('#mm-backup [data-mm-backup="restore"]').click();
        await wait(800);
        await answer(true);
        await wait(400);
        check('… failure with a reason: the reason is shown', backupNotices.includes('There is no backup any more.'), backupNotices.join(' | '));
        window.fetch = realFetch4;
        window.MenuManagerDialogs.notify = realNotify2;

        // Messages with a link to the help (GLPI's toast): the text escaped, the link opens its chapter
        {
            window.MenuManagerDialogs.notify('A <b>message</b>', 'warning', {key: 'versions', label: texts.help_more});
            await wait(500);
            const toast = $$('.toast').reverse().find((item) => item.textContent.includes('A <b>message</b>'));
            const toastLink = toast ? $('[data-mm-help]', toast) : null;
            check('messages: the toast shows the text as text and links to the chapter of the help', !!toast && !$('b', toast) && !!toastLink
                && toastLink.dataset.mmHelp === 'versions' && toastLink.textContent === texts.help_more, toast ? toast.innerHTML : 'no toast');
            if (toastLink) {
                toastLink.click();
                await helpSettled();
                check('… a click on the link opens that chapter', helpShown() && $('#mm-help-versions-body').classList.contains('show'));
                pressEscape();
                await helpSettled();
            }
            if (toast) {
                toast.remove();
            }
        }

        // Appearance of the menu and "Reset everything" in the settings dialog (right UPDATE and
        // right to change the configuration). Messages of the toasts are collected here.
        const notices = [];
        const realNotify = window.MenuManagerDialogs.notify;
        window.MenuManagerDialogs.notify = (message) => notices.push(message);
        tool(sector(0), texts.move_down).click();
        $('#mm-settings-open').click();
        await wait(800);
        // The dialog shows the appearance of the layout: its own one, else the inherited one (fields locked)
        const storedAppearance = editorData.appearance || editorData.appearance_inherited || {};
        // Whether the part of a switch or of fields is own in the stored layout (none without an own appearance)
        const storedInherit = editorData.appearance ? (editorData.appearance.inherit || []) : ['glpi', 'user', 'panel', 'header', 'footer', 'css'];
        const partOwn = (element) => !storedInherit.includes(element.dataset.mmAppearancePart);
        check('appearance: tabs of the menus with the logo mode of the layout, the switch "Own appearance" as the layout has one', $('#mm-appearance') && $('#mm-a-logo-' + (storedAppearance.logo || 'default')).checked
            // (five tabs of the menus, a sixth switch in the tab "Expert" for users who may reset everything)
            && $$('.mm-own-appearance').length === ($('#mm-settings-tab-expert') ? 6 : 5) && $$('.mm-own-appearance').every((own) => own.checked === partOwn(own))
            && $$('.mm-appearance-fields').every((fields) => fields.disabled === !partOwn(fields) && fields.classList.contains('d-none') === !partOwn(fields)) && $('#mm-a-source').textContent !== '', storedAppearance.logo);
        // Switched on in one tab: only there (each part has its own switch)
        const othersBefore = $$('.mm-own-appearance').filter((own) => own.id !== 'mm-u-own').map((own) => own.checked);
        if (!$('#mm-u-own').checked) {
            $('#mm-u-own').click();
        }
        check('… "Own appearance" switched on in one tab: its fields shown and unlocked, the other tabs unchanged', $('#mm-u-own').checked && !$('#mm-appearance-user .mm-appearance-fields').disabled
            && JSON.stringify($$('.mm-own-appearance').filter((own) => own.id !== 'mm-u-own').map((own) => own.checked)) === JSON.stringify(othersBefore));
        $$('.mm-own-appearance').forEach((own) => {
            if (!own.checked) {
                own.click();
            }
        });
        check('… switched on in all tabs: fields shown and unlocked', $$('.mm-own-appearance').every((own) => own.checked) && $$('.mm-appearance-fields').every((fields) => !fields.disabled && !fields.classList.contains('d-none'))
            // (the hint names what applies when it is switched off: the level the part of GLPI's menu comes from)
            && $('#mm-a-source').textContent === (texts['appearance_own_' + (((editorData.appearance_from_parts || {}).glpi ?? editorData.appearance_from) || 'none')] || texts.appearance_own_none),
            $('#mm-a-source').textContent);
        // The following checks start from GLPI's logo and no own colour
        $('#mm-a-logo-default').checked = true;
        $('#mm-a-logo-default').dispatchEvent(new Event('change'));
        $('#mm-a-bg-own').checked = false;
        $('#mm-a-bg-own').dispatchEvent(new Event('change'));
        check('… no file choice without "Own logo", colour field dimmed without "Own colour"', $('#mm-a-logo-part').classList.contains('d-none') && $('#mm-a-bg').classList.contains('mm-inactive') && !$('#mm-a-bg').disabled);
        $('#mm-a-bg').dispatchEvent(new MouseEvent('click', {bubbles: true}));
        check('… a click on the colour switches "Own colour" on', $('#mm-a-bg-own').checked && !$('#mm-a-bg').classList.contains('mm-inactive'));
        $('#mm-a-bg-own').checked = false;
        $('#mm-a-bg-own').dispatchEvent(new Event('change'));
        $('#mm-a-logo-custom').checked = true;
        $('#mm-a-logo-custom').dispatchEvent(new Event('change'));
        $('#mm-a-bg-own').checked = true;
        $('#mm-a-bg-own').dispatchEvent(new Event('change'));
        $('#mm-a-bg').value = '#123456';
        $('#mm-a-bg').dispatchEvent(new Event('input'));
        check('… "Own logo": file choice (PNG only) with the preview on the menu colour', !$('#mm-a-logo-part').classList.contains('d-none')
            && $('#mm-a-logo-file').accept.includes('image/png') && $('#mm-a-logo-preview-box').style.backgroundColor === 'rgb(18, 52, 86)', $('#mm-a-logo-preview-box').style.backgroundColor);
        check('… font sizes offered', $$('#mm-a-font option').length > 3);
        const realFetch3 = window.fetch;
        const requests = [];
        let uploadAnswer = {status: 400, body: {error: 'Logo does not fit'}};
        window.fetch = (url, options) => {
            requests.push({url: String(url), body: options.body});
            const upload = String(url) === editorData.upload_url;
            const preview = String(url) === editorData.preview_url;
            const body = upload ? uploadAnswer.body : (preview ? {sectors: [], glpi: {}, panel: {}, usermenu: [], usermenu_look: {}} : {enter: 'apply', panel: 'off', panel_fold: 'no', fold_sync: 'no', max_versions: 25});
            return Promise.resolve(new Response(JSON.stringify(body), {status: upload ? uploadAnswer.status : 200, headers: {'Content-Type': 'application/json'}}));
        };
        // A file chosen goes into the image store at once (checked there against the menu colour)
        const choose = (input, name, type) => {
            const files = new DataTransfer();
            files.items.add(new File(['x'], name, {type: type}));
            input.files = files.files;
            input.dispatchEvent(new Event('change'));
        };
        choose($('#mm-a-logo-file'), 'logo.png', 'image/png');
        await wait(400);
        const sentLogo = requests.find((request) => request.url === editorData.upload_url);
        check('… a chosen logo is uploaded at once, with the colour of its menu', !!sentLogo && sentLogo.body.get('kind') === 'logo' && sentLogo.body.get('color') === '#123456' && sentLogo.body.get('file') instanceof File,
            sentLogo ? [...sentLogo.body.keys()].join(',') : 'no request');
        check('… refused: the reason shown on its tab, the field marked red and emptied', messageText(settingsMessage()) === 'Logo does not fit' && settingsMessage().previousElementSibling === $('#mm-a-logo-file') && $('#mm-settings-tab-appearance').classList.contains('active')
            && $('#mm-a-logo-file').classList.contains('is-invalid') && $('#mm-a-logo-file').files.length === 0);
        const logoName = 'a'.repeat(40) + '.png';
        uploadAnswer = {status: 200, body: {file: logoName, url: '/stored/logo.png'}};
        choose($('#mm-a-logo-file'), 'logo.png', 'image/png');
        await wait(400);
        check('… accepted: shown in the preview, its name kept for the layout', $('#mm-a-logo-preview').getAttribute('src') === '/stored/logo.png' && $('#mm-a-logo-preview').dataset.file === logoName);
        // Two files chosen one after the other: the answer to the first one arrives last and is
        // ignored (the newer choice stays)
        {
            const fetchBeforeRace = window.fetch;
            let uploadNumber = 0;
            window.fetch = (url, options) => {
                if (String(url) !== editorData.upload_url) {
                    return fetchBeforeRace(url, options);
                }
                uploadNumber++;
                const stored = uploadNumber === 1 ? {file: 'c'.repeat(40) + '.png', url: '/stored/older.png'} : {file: logoName, url: '/stored/newer.png'};
                const reply = new Response(JSON.stringify(stored), {status: 200, headers: {'Content-Type': 'application/json'}});
                // The first upload answers slowly, the second one at once
                return new Promise((resolve) => window.setTimeout(() => resolve(reply), uploadNumber === 1 ? 500 : 0));
            };
            choose($('#mm-a-logo-file'), 'older.png', 'image/png');
            choose($('#mm-a-logo-file'), 'newer.png', 'image/png');
            await wait(900);
            window.fetch = fetchBeforeRace;
            check('… an older upload answering last does not replace the newer image', $('#mm-a-logo-preview').getAttribute('src') === '/stored/newer.png' && $('#mm-a-logo-preview').dataset.file === logoName,
                $('#mm-a-logo-preview').getAttribute('src'));
        }
        // A background image in the menu: sent along, the server asks for a transparent logo
        $('#mm-a-bgimg-own').checked = true;
        $('#mm-a-bgimg-own').dispatchEvent(new Event('change', {bubbles: true}));
        requests.length = 0;
        choose($('#mm-a-logo-file'), 'logo.png', 'image/png');
        await wait(400);
        const logoOnImage = requests.find((request) => request.url === editorData.upload_url);
        check('… with a background image in the menu the upload says so', !!logoOnImage && logoOnImage.body.get('on_image') === '1');
        $('#mm-a-bgimg-own').checked = false;
        $('#mm-a-bgimg-own').dispatchEvent(new Event('change', {bubbles: true}));
        // An own logo of the extra menu without a file: refused before anything is sent
        $('#mm-p-logo-custom').checked = true;
        $('#mm-p-logo-custom').dispatchEvent(new Event('change'));
        $('#mm-p-logo-preview').dataset.file = '';
        requests.length = 0;
        $('#mm-settings-save').click();
        await wait(600);
        {
            // A click on the preview of an own logo chooses another file
            let picked = 0;
            const pickLogo = () => picked++;
            $('#mm-a-logo-file').addEventListener('click', pickLogo);
            $('#mm-a-logo-preview-box').click();
            $('#mm-a-logo-file').removeEventListener('click', pickLogo);
            check('… a click on the preview of the own logo chooses another file', picked === 1 && $('#mm-a-logo-preview-box').classList.contains('mm-bgimg-pick'), String(picked));
        }
        check('… own logo without a file: message on the tab of its menu, nothing sent', requests.length === 0 && messageText(settingsMessage()) === texts.appearance_logo_missing
            && $('#mm-settings-tab-panel').classList.contains('active'));
        const settingsHelp = $('.mm-message-help', settingsMessage());
        check('… with a link to the section of the help about that tab', !!settingsHelp && settingsHelp.dataset.mmHelp === 'appearance-panel' && settingsHelp.textContent === texts.help_more);
        $('#mm-p-logo-glpi').checked = true;
        $('#mm-p-logo-glpi').dispatchEvent(new Event('change'));
        $('#mm-a-font').value = '15';
        check('… position of the menu on the tab "GLPI menu", the one of the layout chosen', $('#mm-a-side-' + (storedAppearance.side || 'left')).checked && !!$('#mm-a-side-right') && !!$('#mm-a-side-left'));
        $('#mm-a-side-right').checked = true;
        $('#mm-settings-save').click();
        await wait(1000);
        // Put into the layout (not saved on the server by itself): the preview sends it as it is now
        check('… taken into the layout: the menu has unsaved changes, a hint says it is saved with the menu', !$('#mm-settings').classList.contains('show')
            && !$('#mm-unsaved-top').classList.contains('d-none') && notices.includes(texts.appearance_with_layout) && !requests.some((request) => request.url.endsWith('/appearance')), notices.join(' | '));
        requests.length = 0;
        $('#mm-preview-open').click();
        await wait(800);
        const previewed = requests.find((request) => request.url === editorData.preview_url);
        const sentLook = previewed ? (JSON.parse(previewed.body.get('layout')).appearance || {}) : {};
        check('… the preview gets it (not saved yet): own logo with its file, colour, font size, menu on the right', sentLook.logo === 'custom' && sentLook.logo_file === logoName && sentLook.bg === '#123456'
            && sentLook.font === 15 && sentLook.side === 'right' && sentLook.panel_logo === 'glpi', JSON.stringify(sentLook));
        $('#mm-preview .btn-close').click();
        await wait(600);
        // Switched off again: the layout has no own appearance any more (it inherits it)
        $('#mm-settings-open').click();
        await wait(800);
        check('… opened again: the own appearance of the layout shown', $('#mm-a-own').checked && $('#mm-a-side-right').checked && $('#mm-a-logo-custom').checked);
        // Switched off in one tab (the footer): only the footer inherits, GLPI's menu keeps its own appearance
        $('#mm-f-own').click();
        check('… switched off in one tab: only its settings hidden, the other tabs unchanged', !$('#mm-f-own').checked && $('#mm-appearance-footer .mm-appearance-fields').disabled
            && $('#mm-a-own').checked && !$('#mm-appearance .mm-appearance-fields').disabled && $('#mm-a-side-right').checked && $('#mm-a-logo-custom').checked);
        // … the extra menu switched on and off again: GLPI's menu still unchanged (bug: it was reset)
        if (!$('#mm-p-own').checked) {
            $('#mm-p-own').click();
        }
        $('#mm-p-own').click();
        check('… the extra menu switched on and off again: GLPI\'s menu unchanged', $('#mm-a-own').checked && $('#mm-a-side-right').checked && $('#mm-a-logo-custom').checked);
        // GLPI's menu switched off and on again: its own values come back (they were lost before)
        $('#mm-a-own').click();
        check('… GLPI\'s menu switched off: the inherited appearance shown', !$('#mm-a-own').checked && $('#mm-a-logo-' + ((editorData.appearance_inherited || {}).logo || 'default')).checked);
        $('#mm-a-own').click();
        check('… switched on again: its own values back (menu on the right, own logo)', $('#mm-a-own').checked && $('#mm-a-side-right').checked && $('#mm-a-logo-custom').checked);
        $$('.mm-own-appearance').forEach((own) => {
            if (own.checked) {
                own.click();
            }
        });
        check('… switched off in all tabs: the settings hidden, only where the appearance comes from', !$('#mm-a-own').checked && $$('.mm-appearance-fields').every((fields) => fields.disabled && fields.classList.contains('d-none'))
            && $('#mm-a-logo-' + ((editorData.appearance_inherited || {}).logo || 'default')).checked);
        $('#mm-settings-save').click();
        await wait(1000);
        requests.length = 0;
        $('#mm-preview-open').click();
        await wait(800);
        const previewedOff = requests.find((request) => request.url === editorData.preview_url);
        check('… the layout without own appearance then', !!previewedOff && JSON.parse(previewedOff.body.get('layout')).appearance === undefined);
        $('#mm-preview .btn-close').click();
        await wait(600);

        // "Reset everything": only after typing the word
        requests.length = 0;
        $('#mm-settings-open').click();
        await wait(800);
        check('reset: button in the settings', !!$('#mm-reset-all'));
        $('#mm-reset-all').click();
        await wait(1200);
        check('… settings closed, the word is asked for', !$('#mm-settings').classList.contains('show') && openDialogBox() && dialogMessage().includes(texts.reset_word), dialogMessage());
        check('… its button says "Reset everything" (not the "Reset" of other questions)', $('[data-mm-answer="ok"]', openDialogBox()).textContent.trim() === texts.reset_all_ok,
            $('[data-mm-answer="ok"]', openDialogBox()).textContent.trim());
        await answer(true, 'wrong');
        check('… wrong word: nothing sent, hint', requests.length === 0 && notices.includes(texts.reset_wrong));
        $('#mm-reset-all').click();
        await wait(800);
        await answer(false);
        check('… cancelled: nothing sent', requests.length === 0);
        window.fetch = realFetch3;
        window.MenuManagerDialogs.notify = realNotify;
        // ---- "Who sees it?", "Clean up", templates and what a version changed (answers of the server simulated)
        {
            const toolData = JSON.parse($('#mm-data').textContent);
            const realFetchTools = window.fetch;
            const toolRequests = [];
            const json = (value, status) => Promise.resolve(new Response(JSON.stringify(value), {status: status || 200, headers: {'Content-Type': 'application/json'}}));
            // Two entries of one section, found by their names in the list (the earlier steps changed it;
            // their ids come from the data of the page)
            const allEntries = toolData.layout.sectors.flatMap((item) => item.entries || []);
            let holderIndex = -1;
            let firstEntry = null;
            let secondEntry = null;
            sectors_of_dom().some((item, index) => {
                const found = $$('.mm-entry .mm-name-link', item).map((link) => allEntries.filter((entry) => nameOf(entry) === link.textContent)).filter((list) => list.length === 1).map((list) => list[0]);
                if (found.length >= 2) {
                    holderIndex = index;
                    [firstEntry, secondEntry] = found;
                }
                return found.length >= 2;
            });
            const holderData = {id: holderIndex >= 0 ? 'section' : ''};
            check('tools: two entries found to try them with', holderIndex >= 0);
            const rowOf = (entry) => $$('.mm-entry', sector(holderIndex)).find((row) => $('.mm-name', row).textContent === nameOf(entry));
            window.fetch = (url, options) => {
                const address = String(url);
                if (toolData.whynot_url && address.startsWith(toolData.whynot_url)) {
                    toolRequests.push('whynot:' + String(options && options.body));
                    // (a user chosen from the suggestions below is named as the server would do it)
                    if (String(options && options.body).includes('login=bob')) {
                        return json({user: 'Bob Builder (bob)', login: 'bob', profile: 4, entity: 0, visible: true, name: 'X', applies: 'Applies text', reasons: [], notes: [],
                            profiles: [{id: 4, name: 'Super-Admin', entities: [{id: 0, name: 'Root'}]}]});
                    }
                    return json({user: 'Ann (ann)', login: 'ann', profile: 5, entity: 3, visible: false, name: 'X', applies: 'Applies text', reasons: ['Reason one', 'Reason two'], notes: ['A note'],
                        profiles: [{id: 4, name: 'Super-Admin', entities: [{id: 0, name: 'Root'}]}, {id: 5, name: 'Observer', entities: [{id: 0, name: 'Root'}, {id: 3, name: 'Child'}]}]});
                }
                if (toolData.cleanup_url && address.startsWith(toolData.cleanup_url)) {
                    toolRequests.push('cleanup');
                    return json({problems: [
                        {kind: 'unused', id: firstEntry.id, list: holderData.id, detail: {}},
                        {kind: 'unused', id: secondEntry.id, list: holderData.id, detail: {}},
                        {kind: 'unknown_limit', id: secondEntry.id, list: holderData.id, detail: {key: 'groups', values: [99], all: true}},
                        {kind: 'duplicate', id: firstEntry.id, list: '', detail: {url: '/front/ticket.php', ids: [firstEntry.id, secondEntry.id]}},
                    ]});
                }
                if (toolData.template_url && address.startsWith(toolData.template_url)) {
                    toolRequests.push('template:' + address);
                    return json({sectors: JSON.parse(JSON.stringify(toolData.layout.sectors)).reverse()});
                }
                if (toolData.users_url && address.startsWith(toolData.users_url)) {
                    toolRequests.push('users:' + address);
                    return json([{login: 'bob', name: 'Bob Builder'}, {login: 'bobby', name: ''}]);
                }
                return realFetchTools(url, options);
            };

            if ($('#mm-f-whynot') && toolData.whynot_url && holderIndex >= 0) {
                rowOf(firstEntry).querySelector('.mm-name-link').click();
                await wait(900);
                check('who sees it: its button in the dialog of an entry of the main menu', isVisibleElement($('#mm-f-whynot')));
                $('#mm-f-whynot').click();
                await wait(1200);
                const crosses = $$('#mm-whynot-result .ti-x').length;
                check('… the dialog above the edit dialog: the verdict, each reason with a red cross, the notes and the layout that applies', $('#mm-whynot').classList.contains('show')
                    && !!$('#mm-whynot-result [data-mm-whynot="hidden"]') && crosses === 2 && $('#mm-whynot-result').textContent.includes('A note') && $('#mm-whynot-result').textContent.includes('Applies text'),
                    $('#mm-whynot-result').textContent);
                check('… asked first for oneself (no profile), then the choices of the user', toolRequests[0].includes('node=' + encodeURIComponent(firstEntry.id)) && !toolRequests[0].includes('profiles_id')
                    && $$('#mm-whynot-profile option').length === 2 && $('#mm-whynot-profile').value === '5' && !$('#mm-whynot-entity').disabled && $('#mm-whynot-entity').value === '3', toolRequests[0]);
                $('#mm-whynot-profile').value = '4';
                $('#mm-whynot-profile').dispatchEvent(new Event('change'));
                await wait(600);
                check('… another profile: asked again with it', (toolRequests[toolRequests.length - 1] || '').includes('profiles_id=4'), toolRequests[toolRequests.length - 1]);
                // The note of the PRO badge in this dialog: no "Enter licence key" (it would open the
                // settings as a third dialog behind the two open ones, which could then not be closed);
                // clicks in the note and in the dialog leave the dialogs as they are
                const whyNotBadge = $('#mm-whynot .mm-pro-badge[data-mm-pro]');
                if (whyNotBadge) {
                    whyNotBadge.click();
                    await wait(500);
                    const whyNotNote = $('.popover.mm-pro-note');
                    check('… the note of its PRO badge without "Enter licence key"', !!whyNotNote && !$('#mm-pro-note-licence', whyNotNote));
                    $('p', whyNotNote).click();
                    await wait(300);
                    $('#mm-whynot .modal-body').click();
                    await wait(400);
                    check('… clicks in the note and in the dialog: the note closes, no other dialog opens', !$('.popover.mm-pro-note') && $('#mm-whynot').classList.contains('show')
                        && !$('#mm-settings').classList.contains('show'));
                }
                // Another user from the suggestions: the field shows "Name (login)" (not only the login),
                // the list does not open again, the login is sent; also with ↓ and Enter, Escape
                // closes only the list
                if (toolData.users_url && isVisibleElement($('#mm-whynot-user'))) {
                    const userInput = $('#mm-whynot-user');
                    const typeUser = async (text) => {
                        userInput.focus();
                        userInput.value = text;
                        userInput.dispatchEvent(new Event('input', {bubbles: true}));
                        await wait(500);
                    };
                    await typeUser('bo');
                    const suggested = $$('#mm-whynot-users-found [data-mm-login]');
                    check('… users suggested below the field with name and login', $('#mm-whynot-users-found').classList.contains('show') && suggested.length === 2
                        && suggested[0].textContent === 'Bob Builder (bob)' && suggested[1].textContent === 'bobby' && userInput.getAttribute('aria-expanded') === 'true',
                        suggested.map((option) => option.textContent).join(' | '));
                    suggested[0].dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
                    suggested[0].click();
                    await wait(700);
                    const lastWhyNot = () => toolRequests.filter((request) => request.startsWith('whynot:')).pop() || '';
                    check('… a user chosen: the field shows "Name (login)", no list open, the login is sent', userInput.value === 'Bob Builder (bob)' && userInput.dataset.mmLogin === 'bob'
                        && !$('#mm-whynot-users-found').classList.contains('show') && userInput.getAttribute('aria-expanded') === 'false' && lastWhyNot().includes('login=bob')
                        && !!$('#mm-whynot-result [data-mm-whynot="visible"]'), userInput.value + ' / ' + lastWhyNot());
                    check('… profile and entity locked for a user with only one of each', $('#mm-whynot-profile').disabled && $('#mm-whynot-entity').disabled);
                    const whyNotCount = toolRequests.filter((request) => request.startsWith('whynot:')).length;
                    $('#mm-whynot-check').click();
                    await wait(600);
                    check('… "Check" again: the chosen login is sent, not the text shown', lastWhyNot().includes('login=bob') && toolRequests.filter((request) => request.startsWith('whynot:')).length === whyNotCount + 1, lastWhyNot());
                    await typeUser('bob');
                    userInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
                    await wait(300);
                    check('… Escape closes only the list, not the dialog', !$('#mm-whynot-users-found').classList.contains('show') && $('#mm-whynot').classList.contains('show'));
                    userInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true, cancelable: true}));
                    await wait(200);
                    check('… ↓ opens the list again and marks the first user', $('#mm-whynot-users-found').classList.contains('show') && userInput.getAttribute('aria-activedescendant') === 'mm-whynot-user-option-0');
                    userInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
                    await wait(700);
                    check('… Enter chooses it: "Name (login)" in the field, no list', userInput.value === 'Bob Builder (bob)' && !$('#mm-whynot-users-found').classList.contains('show') && lastWhyNot().includes('login=bob'), userInput.value);
                    // A login typed by hand (no suggestion marked): Enter sends the text typed
                    await typeUser('ann');
                    userInput.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
                    await wait(700);
                    check('… a login typed by hand and Enter: that login is sent, the list closed', lastWhyNot().includes('login=ann') && userInput.value === 'Ann (ann)'
                        && !$('#mm-whynot-users-found').classList.contains('show'), lastWhyNot());
                    // Emptied: no list, oneself is checked (no login sent)
                    await typeUser('');
                    $('#mm-whynot-check').click();
                    await wait(600);
                    check('… emptied: no list, the check without a login (oneself)', !$('#mm-whynot-users-found').classList.contains('show') && /login=(&|$)/.test(lastWhyNot()), lastWhyNot());
                }
                $('#mm-whynot .btn-close').click();
                await wait(900);
                check('… closed: the edit dialog is still open and works', !$('#mm-whynot').classList.contains('show') && $('#mm-dialog').classList.contains('show') && document.body.classList.contains('modal-open'));
                $('#mm-dialog [data-bs-dismiss="modal"]').click();
                await wait(900);
            }

            if ($('#mm-cleanup-open') && toolData.cleanup_url && holderIndex >= 0) {
                $('#mm-cleanup-open').click();
                await wait(1200);
                // While the clicks are counted the group of unused entries has the day "Not clicked since" (start of the counting)
                // (the statistics were reset further up: then nothing is counted until the next click – the
                // start shown in the settings is gone – and the group has no day)
                const cleanupStats = JSON.parse($('#mm-data').textContent).stats || {};
                const cleanupCounting = !!(cleanupStats.enabled && cleanupStats.since_day) && !!$('#mm-stats-since') && $('#mm-stats-since').textContent !== texts.stats_none;
                check('clean up: the day "Not clicked since" at the unused entries only while counting, from the start of the counting', cleanupCounting
                    ? !!$('#mm-cleanup-since') && $('#mm-cleanup-since').value === cleanupStats.since_day && $('#mm-cleanup-since').min === cleanupStats.since_day
                    : !$('#mm-cleanup-since'), String(cleanupCounting));
                check('clean up: the problems by kind, with their actions', $('#mm-cleanup').classList.contains('show') && !!$('#mm-cleanup [data-mm-cleanup="unused"]')
                    && !!$('#mm-cleanup [data-mm-cleanup="unknown_limit"]') && !!$('#mm-cleanup [data-mm-cleanup="duplicate"]') && !!$('#mm-cleanup [data-mm-cleanup-all="unused"]'), $('#mm-cleanup-body').textContent.slice(0, 300));
                $('#mm-cleanup [data-mm-cleanup="unknown_limit"] [data-mm-cleanup-action="remove"]').click();
                await wait(900);
                check('… removing the last values of a limit asks first (more users would see it)', !!openDialogBox() && dialogMessage() === texts.cleanup_remove_all_confirm, dialogMessage());
                await answer(false);
                $('#mm-cleanup [data-mm-cleanup="unused"] [data-mm-cleanup-action="hide"]').click();
                await wait(600);
                check('… "Hide": the entry is hidden in the editor, unsaved, undo possible', rowOf(firstEntry).classList.contains('mm-is-hidden') && isVisibleElement($('#mm-unsaved-top')) && !$('#mm-undo').disabled
                    && $$('#mm-cleanup [data-mm-cleanup="unused"] li').length === 1);
                $('#mm-undo').click();
                await wait(600);
                check('… undone', !rowOf(firstEntry).classList.contains('mm-is-hidden'));
                $('#mm-cleanup [data-mm-cleanup="duplicate"] [data-mm-cleanup-action="show"]').click();
                await wait(1200);
                check('… "Show in the list": the dialog closes, the entries are marked', !$('#mm-cleanup').classList.contains('show') && rowOf(firstEntry).classList.contains('mm-flash') && rowOf(secondEntry).classList.contains('mm-flash'));
                $('#mm-cleanup-open').click();
                await wait(1200);
                $('#mm-cleanup [data-mm-cleanup-all="unused"]').click();
                await wait(700);
                check('… "Hide: all": both entries hidden', rowOf(firstEntry).classList.contains('mm-is-hidden') && rowOf(secondEntry).classList.contains('mm-is-hidden') && !$('#mm-cleanup [data-mm-cleanup="unused"]'));
                $('#mm-cleanup .btn-close').click();
                await wait(900);
                $('#mm-undo').click();
                await wait(600);
            }

            if ($('#mm-templates-open') && (toolData.templates || []).length > 0) {
                const before = sectorNames();
                $('#mm-templates-open').click();
                await wait(1000);
                check('templates: the list with names and descriptions, the first one chosen', $('#mm-templates').classList.contains('show') && $$('#mm-templates-list input[type="radio"]').length === toolData.templates.length
                    && $('#mm-templates-list input:checked').value === toolData.templates[0].key && $('#mm-templates-list').textContent.includes(toolData.templates[0].description));
                $$('#mm-templates-list input[type="radio"]')[1].click();
                $('#mm-templates-load').click();
                await wait(1200);
                const lastData = toolData.layout.sectors[toolData.layout.sectors.length - 1];
                check('… loaded: the sections replaced in the editor, not saved, the dialog closed', !$('#mm-templates').classList.contains('show') && sectorNames().length === toolData.layout.sectors.length
                    && sectorNames()[0] === nameOf(lastData)
                    && isVisibleElement($('#mm-unsaved-top')) && (toolRequests[toolRequests.length - 1] || '').includes('key=' + toolData.templates[1].key), JSON.stringify(sectorNames().slice(0, 4)));
                $('#mm-undo').click();
                await wait(600);
                check('… undo brings the menu back', JSON.stringify(sectorNames()) === JSON.stringify(before));
            }

            if ($('#mm-version-summary') && $('#mm-version')) {
                const option = $('#mm-version').selectedOptions[0];
                check('versions: who saved the chosen one and what it changed (or "–")', $('#mm-version-summary').textContent.includes(texts.version_changes.replace('%s', option.dataset.summary || '–')),
                    $('#mm-version-summary').textContent);
            }
            window.fetch = realFetchTools;
        }
    } catch (error) {
        check('no JavaScript error', false, error.stack || error);
    }

    const pre = document.createElement('pre');
    pre.id = 'ui-result';
    pre.textContent = JSON.stringify(results);
    document.body.append(pre);
}, 300));
