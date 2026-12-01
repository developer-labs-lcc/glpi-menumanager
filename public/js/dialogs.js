/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Dialogs of the plugin in the style of GLPI (Bootstrap/Tabler modal), instead of the browser's
 * own alert(), confirm() and prompt(): those look out of place, and a browser offers to suppress
 * them after the second one – then nothing happens any more. Loaded on every page (setup.php),
 * used by editor.js and favorites.js:
 *
 *   MenuManagerDialogs.confirm({title, message, ok, cancel, danger}) → Promise<boolean>
 *   MenuManagerDialogs.prompt({title, message, value, ok, cancel})   → Promise<string|null>
 *   MenuManagerDialogs.form({title, message, fields, note, ok, cancel, wide, validate}) → Promise<object|null>
 *       fields: [{name, label, type ("text", "email", "textarea", "checkbox" or "choices"), required,
 *       readonly, maxLength, rows, placeholder, value, options}]; resolves with {name: value, …} (OK) or
 *       null. OK checks the fields first (required ones filled or ticked, e-mail addresses valid)
 *       and keeps the dialog open otherwise. A ticked checkbox gives "1", else "". "choices": a group
 *       of tick boxes under the label, options [{value, label}], gives the list of the ticked values
 *       (several at once). readonly: shown, not changeable (e.g. data sent with a request). wide: a
 *       wider dialog. validate(values): a check of the whole form after that, returns '' or the
 *       message shown in the dialog (which then stays open), e.g. "tick a reason or write a comment".
 *   MenuManagerDialogs.inform({title, message, ok})                    → Promise<true> (one button)
 *   MenuManagerDialogs.restoreBelow(opener)                            (after an own modal of the page
 *                                                                       shown above another one closed)
 *   MenuManagerDialogs.notify(message, level, help)                    (GLPI's toast, bottom right;
 *                                                                       level "error" = red, "info" =
 *                                                                       blue, else warning; help:
 *                                                                       {key, label} adds a link that
 *                                                                       opens that chapter of the help)
 *
 * All texts are set as text (never as HTML).
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */
(function () {
    'use strict';

    /**
     * Every modal shown while another one is open (a question from the settings, a dialog of GLPI
     * above one of the plugin, …) gets the class "mm-stacked": menumanager.css then puts it above the
     * second backdrop, which it raises above the first modal. Without it the backdrop covered the new
     * dialog. Bootstrap's events bubble, so one listener on the document is enough; the class is taken
     * away again when it was added here (not from modals that carry it in their markup).
     */
    document.addEventListener('show.bs.modal', (event) => {
        const modal = event.target;
        if (!(modal instanceof Element) || !modal.classList.contains('modal')) {
            return;
        }
        const othersOpen = Array.from(document.querySelectorAll('.modal.show')).some((other) => other !== modal);
        if (othersOpen && !modal.classList.contains('mm-stacked')) {
            modal.classList.add('mm-stacked');
            modal.dataset.mmAutoStacked = '1';
        }
    });
    document.addEventListener('hidden.bs.modal', (event) => {
        const modal = event.target;
        if (modal instanceof Element && modal.dataset.mmAutoStacked === '1') {
            modal.classList.remove('mm-stacked');
            delete modal.dataset.mmAutoStacked;
        }
    });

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

    /**
     * After a dialog was closed: when it was shown above another modal that is still open (e.g. a
     * question asked from the settings dialog), that modal works as before again, and the element
     * that opened the dialog ($opener) gets the focus back.
     *
     * Bootstrap 5.3 does not support stacked modals: closing the upper one removes the class
     * "modal-open" from <body> (the page behind would scroll again), and as all focus traps share
     * one set of document events, showing the upper modal had already switched off the focus trap
     * of the lower one (Tab could leave it). Its trap has no public method to start again; it is
     * switched off and on (only if Bootstrap still has these methods), else the focus is only put
     * back into the lower modal.
     */
    function restoreBelow(opener) {
        // The modal shown last (the topmost one) that is still open
        const shown = Array.from(document.querySelectorAll('.modal.show'));
        const below = shown.length > 0 ? shown[shown.length - 1] : null;
        if (below) {
            document.body.classList.add('modal-open');
            const instance = window.bootstrap.Modal.getInstance(below);
            const trap = instance ? instance._focustrap : null;
            // (not for modals that switched their trap off themselves, "data-bs-focus=false": e.g.
            // GLPI's dialogs with select2 lists, whose search fields lie outside the modal)
            const usesTrap = !!instance && !(instance._config && instance._config.focus === false);
            if (usesTrap && trap && typeof trap.deactivate === 'function' && typeof trap.activate === 'function') {
                trap.deactivate();
                trap.activate();
            }
        }
        // Back to the opener if it is still on the page (and inside the modal below, if any) –
        // else to the modal below itself, so the focus does not stay on <body>
        const canFocusOpener = opener && opener !== document.body && opener.isConnected && typeof opener.focus === 'function'
            && (!below || below.contains(opener));
        if (canFocusOpener) {
            opener.focus();
        } else if (below) {
            below.focus();
        }
    }

    /**
     * Shows a modal dialog and resolves with the value of the button used (or of "Escape" / the
     * close button: the value of "cancel"). input: {value} adds a text field (prompt); fields: a
     * list of form fields (form(), see above) and note: a small text below them.
     */
    function open({title, message, ok, cancel, danger, input, fields, note, className, wide, single, validate}) {
        return new Promise((resolve) => {
            if (!window.bootstrap || !window.bootstrap.Modal) {
                // Without Bootstrap (not on a page of GLPI): nothing can be asked, nothing is done
                resolve(null);
                return;
            }
            // The element that had the focus (e.g. the button that opened this dialog): it gets the
            // focus back when the dialog is closed
            const opener = document.activeElement;
            // className: an extra class of the dialog, e.g. to place it above the help
            const modal = element('div', 'modal fade' + (className ? ' ' + className : ''));
            modal.tabIndex = -1;
            modal.setAttribute('role', 'dialog');
            modal.setAttribute('aria-modal', 'true');
            modal.dataset.mmDialog = '1';
            const dialog = element('div', 'modal-dialog modal-dialog-centered' + (wide ? ' modal-lg modal-dialog-scrollable' : ''));
            const content = element('div', 'modal-content');
            const header = element('div', 'modal-header');
            const heading = element('h2', 'modal-title fs-4', title || '');
            heading.id = 'mm-dialog-' + Math.random().toString(36).substring(2);
            modal.setAttribute('aria-labelledby', heading.id);
            const close = element('button', 'btn-close');
            close.type = 'button';
            close.setAttribute('aria-label', cancel);
            close.dataset.bsDismiss = 'modal';
            header.append(heading, close);

            const body = element('div', 'modal-body');
            const text = element('p', input || fields ? 'mb-2' : 'mb-0', message);
            // Line breaks of the message are kept (e.g. a support ID on its own line)
            text.style.whiteSpace = 'pre-line';
            body.append(text);
            let field = null;
            if (input) {
                field = element('input', 'form-control');
                field.type = 'text';
                field.value = input.value || '';
                field.maxLength = 100;
                field.setAttribute('aria-label', message);
                body.append(field);
            }
            // Form fields: label above each, the browser's own check of required fields and
            // e-mail addresses (checkValidity) before OK closes the dialog
            const formFields = [];
            const choiceGroups = [];
            // Message of validate() (hidden until there is one)
            const problem = element('div', 'alert alert-danger mb-2 d-none');
            problem.setAttribute('role', 'alert');
            if (fields) {
                const form = element('form', 'mm-dialog-form');
                form.noValidate = true;
                form.addEventListener('submit', (event) => event.preventDefault());
                fields.forEach((spec, index) => {
                    const id = heading.id + '-f' + index;
                    if (spec.type === 'choices') {
                        // Tick boxes under one label, several may be ticked (e.g. reasons of a rating)
                        const group = element('fieldset', 'mb-2 mm-dialog-choices');
                        group.dataset.mmName = spec.name;
                        group.append(element('legend', 'form-label', spec.label));
                        (spec.options || []).forEach((option, number) => {
                            const box = element('input', 'form-check-input');
                            box.type = 'checkbox';
                            box.id = id + '-' + number;
                            box.value = option.value;
                            const boxLabel = element('label', 'form-check-label', option.label);
                            boxLabel.htmlFor = box.id;
                            const check = element('div', 'form-check mb-1');
                            check.append(box, boxLabel);
                            group.append(check);
                        });
                        form.append(group);
                        choiceGroups.push(group);
                        return;
                    }
                    if (spec.type === 'checkbox') {
                        // Box in front of its text (e.g. agreeing that data is sent)
                        const box = element('input', 'form-check-input');
                        box.type = 'checkbox';
                        box.id = id;
                        box.name = spec.name;
                        box.required = !!spec.required;
                        box.checked = spec.value === '1';
                        box.addEventListener('change', () => box.classList.remove('is-invalid'));
                        const boxLabel = element('label', 'form-check-label' + (spec.required ? ' required' : ''), spec.label);
                        boxLabel.htmlFor = id;
                        const check = element('div', 'form-check mb-2');
                        check.append(box, boxLabel);
                        form.append(check);
                        formFields.push(box);
                        return;
                    }
                    const label = element('label', 'form-label' + (spec.required ? ' required' : ''), spec.label);
                    label.htmlFor = id;
                    const tag = spec.type === 'textarea' ? 'textarea' : (spec.type === 'select' ? 'select' : 'input');
                    const control = element(tag, tag === 'select' ? 'form-select' : 'form-control');
                    control.id = id;
                    control.name = spec.name;
                    if (tag === 'input') {
                        control.type = spec.type || 'text';
                    } else if (tag === 'textarea') {
                        control.rows = spec.rows || 4;
                    } else {
                        // Choices of a select: [{value, label}]
                        (spec.options || []).forEach((option) => {
                            const item = element('option', '', option.label);
                            item.value = option.value;
                            control.append(item);
                        });
                    }
                    control.required = !!spec.required;
                    if (spec.readonly) {
                        // Shown only (no length limit, not checked or trimmed)
                        control.readOnly = true;
                    } else if (tag !== 'select') {
                        control.maxLength = spec.maxLength || 100;
                        control.placeholder = spec.placeholder || '';
                    }
                    // A select keeps its first choice unless another one is given ('' would choose none)
                    if (tag !== 'select' || spec.value !== undefined) {
                        control.value = spec.value || '';
                    }
                    // A field marked wrong is fine again once it is changed
                    control.addEventListener('input', () => control.classList.remove('is-invalid'));
                    const group = element('div', 'mb-2');
                    group.append(label, control);
                    form.append(group);
                    formFields.push(control);
                });
                // The message of validate() goes once something is ticked or typed
                form.addEventListener('input', () => problem.classList.add('d-none'));
                form.addEventListener('change', () => problem.classList.add('d-none'));
                body.append(problem, form);
                if (note) {
                    body.append(element('div', 'form-hint', note));
                }
            }

            const footer = element('div', 'modal-footer');
            const cancelButton = element('button', 'btn btn-ghost-secondary', cancel);
            cancelButton.type = 'button';
            cancelButton.dataset.mmAnswer = 'cancel';
            const okButton = element('button', 'btn ' + (danger ? 'btn-danger' : 'btn-primary'), ok);
            okButton.type = 'button';
            okButton.dataset.mmAnswer = 'ok';
            // A message with one button only (inform())
            footer.append(...(single ? [okButton] : [cancelButton, okButton]));

            content.append(header, body, footer);
            dialog.append(content);
            modal.append(dialog);
            document.body.append(modal);

            // "ok": true (confirm) or the text (prompt); anything else: false / null (inform(): always true)
            let answer = input || fields ? null : !!single;
            const instance = new window.bootstrap.Modal(modal);
            const accept = () => {
                if (fields) {
                    // Values trimmed; a required field left empty or an invalid e-mail address is
                    // marked and gets the focus, the dialog stays open
                    formFields.forEach((control) => {
                        if (control.type !== 'checkbox' && !control.readOnly) {
                            control.value = control.value.trim();
                        }
                    });
                    const wrong = formFields.filter((control) => !control.checkValidity());
                    formFields.forEach((control) => control.classList.toggle('is-invalid', wrong.includes(control)));
                    if (wrong.length > 0) {
                        wrong[0].focus();
                        return;
                    }
                    const values = Object.fromEntries(formFields.map((control) => [control.name, control.type === 'checkbox' ? (control.checked ? '1' : '') : control.value]));
                    choiceGroups.forEach((group) => {
                        values[group.dataset.mmName] = Array.from(group.querySelectorAll('input:checked'), (box) => box.value);
                    });
                    const complaint = validate ? validate(values) : '';
                    if (complaint) {
                        problem.textContent = complaint;
                        if (problem.classList.contains('d-none')) {
                            problem.classList.remove('d-none');
                            // Faded in, not popping up (not where the system asks for less motion)
                            const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                            if (!reduced && typeof problem.animate === 'function') {
                                problem.animate([{opacity: 0, transform: 'translateY(-.25rem)'}, {opacity: 1, transform: 'none'}], {duration: 250, easing: 'ease-out'});
                            }
                        }
                        return;
                    }
                    answer = values;
                } else {
                    answer = input ? field.value : true;
                }
                instance.hide();
            };
            okButton.addEventListener('click', accept);
            cancelButton.addEventListener('click', () => instance.hide());
            if (field) {
                // Enter in the text field = OK
                field.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' && !event.isComposing) {
                        event.preventDefault();
                        accept();
                    }
                });
            }
            // The cursor: in the text field, else on OK – for questions that delete or reset
            // (danger) on "Cancel", so Enter does not destroy anything by accident
            modal.addEventListener('shown.bs.modal', () => (field || formFields[0] || (danger ? cancelButton : okButton)).focus());
            modal.addEventListener('hidden.bs.modal', () => {
                instance.dispose();
                modal.remove();
                restoreBelow(opener);
                resolve(answer);
            });
            instance.show();
        });
    }

    window.MenuManagerDialogs = {
        /**
         * After a dialog of the page shown above another one was closed (e.g. "Who sees it?" above the
         * edit dialog): the one below works as before again, $opener gets the focus (see restoreBelow()).
         */
        restoreBelow(opener) {
            restoreBelow(opener);
        },

        /** Asks a question; resolves with true (OK) or false. danger: the OK button in red. */
        confirm(options) {
            return open(options).then((answer) => answer === true);
        },

        /** Asks for a text; resolves with it, or with null when cancelled. */
        prompt(options) {
            return open(Object.assign({}, options, {input: {value: options.value}}));
        },

        /** A message with one button (OK); resolves with true when it is closed. */
        inform(options) {
            return open(Object.assign({}, options, {single: true, cancel: options.ok})).then(() => true);
        },

        /** Asks for several values (see above); resolves with {name: value, …}, or null when cancelled. */
        form(options) {
            return open(Object.assign({}, options, {fields: options.fields || []}));
        },

        /**
         * Short message in GLPI's toasts (glpi_toast_warning() of GLPI 11 and 12, which takes HTML:
         * the text is escaped first). $help ({key, label}, optional): a link to that chapter of the
         * help after the text (data-mm-help, opened by the editor).
         */
        notify(message, level, help) {
            let escaped = element('span', '', message).innerHTML;
            // help.inline = {token, label, data}: the token in the message (e.g. "%2$s") becomes a
            // link with these data attributes (the page handles its click, e.g. "open the preview")
            if (help && help.inline && help.inline.token) {
                const action = element('a', '', help.inline.label || '');
                action.href = '#';
                Object.entries(help.inline.data || {}).forEach(([name, value]) => {
                    action.dataset[name] = value;
                });
                escaped = escaped.replace(element('span', '', help.inline.token).innerHTML, action.outerHTML);
            }
            if (help && help.key) {
                const link = element('a', 'ms-1', help.label || '');
                link.href = '#';
                link.dataset.mmHelp = help.key;
                escaped += ' ' + link.outerHTML;
            }
            // level "error": GLPI's red toast (e.g. something that is not possible), "info": the blue
            // one (e.g. a thank-you), else a warning
            if (level === 'error' && typeof glpi_toast_error === 'function') {
                glpi_toast_error(escaped);
            } else if (level === 'info' && typeof glpi_toast_info === 'function') {
                glpi_toast_info(escaped);
            } else if (typeof glpi_toast_warning === 'function') {
                glpi_toast_warning(escaped);
            }
        },
    };
})();
