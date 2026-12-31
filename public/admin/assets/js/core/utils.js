/**
 * QuickSite Admin - Core Utilities Module
 * Provides shared utility functions: toasts, modals, escaping, formatting, preferences.
 * 
 * @module core/utils
 */

window.QuickSiteUtils = (function() {
    'use strict';

    // ============================================
    // Preferences Management
    // ============================================

    const PREFS_KEY = QuickSiteStorageKeys.adminPrefs;
    let preferences = {};

    /**
     * Load preferences from localStorage
     */
    function loadPreferences() {
        try {
            preferences = JSON.parse(localStorage.getItem(PREFS_KEY) || '{}');
        } catch {
            preferences = {};
        }
    }

    /**
     * Get a preference value
     * @param {string} key - Preference key
     * @param {any} defaultValue - Default value if not set
     * @returns {any} The preference value
     */
    function getPref(key, defaultValue = null) {
        if (Object.keys(preferences).length === 0) {
            loadPreferences();
        }
        return preferences[key] !== undefined ? preferences[key] : defaultValue;
    }

    /**
     * Set a preference value
     * @param {string} key - Preference key
     * @param {any} value - Value to store
     */
    function setPref(key, value) {
        preferences[key] = value;
        try {
            localStorage.setItem(PREFS_KEY, JSON.stringify(preferences));
        } catch (e) {
            console.warn('Failed to save preference:', e);
        }
    }

    // ============================================
    // Pending Messages (for cross-page notifications)
    // ============================================

    const PENDING_MSG_KEY = QuickSiteStorageKeys.pendingMessage;

    /**
     * Store a message to show after redirect
     * @param {string} message - Message text
     * @param {string} type - Toast type (success, error, warning, info)
     * @param {number} duration - Display duration in ms
     */
    function setPendingMessage(message, type = 'info', duration = 4000) {
        const pendingMessage = { message, type, duration };
        sessionStorage.setItem(PENDING_MSG_KEY, JSON.stringify(pendingMessage));
    }

    /**
     * Check for and display any pending message
     * Should be called on page load
     */
    function checkPendingMessage() {
        const stored = sessionStorage.getItem(PENDING_MSG_KEY);
        if (stored) {
            sessionStorage.removeItem(PENDING_MSG_KEY);
            try {
                const { message, type, duration } = JSON.parse(stored);
                // Small delay to ensure toast container exists
                setTimeout(() => showToast(message, type, duration), 100);
            } catch (e) {
                console.error('Failed to parse pending message:', e);
            }
        }
    }

    // ============================================
    // Text Utilities
    // ============================================

    /**
     * Escape HTML for TEXT-node context (between tags).
     * This is a TEXT escaper: it neutralises & < > but deliberately leaves quotes
     * alone, which is correct and sufficient for `>${escapeHtml(x)}<`. It is NOT
     * safe for attribute values — a quote in `x` closes the attribute. For
     * `attr="${...}"` use escapeAttr().
     * @param {string} text - Text to escape
     * @returns {string} Escaped HTML string
     */
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    /**
     * Escape a value for use inside a double-quoted HTML ATTRIBUTE (`attr="${...}"`).
     * Unlike escapeHtml, this also escapes both quote characters, so the value
     * cannot close the attribute and inject further markup or an event handler.
     * Prefer building DOM with createElement + element.value / setAttribute where
     * practical; use this where an innerHTML template is genuinely the right tool.
     * @param {string} text - Value to place inside a quoted attribute
     * @returns {string} Attribute-safe string
     */
    function escapeAttr(text) {
        return String(text == null ? '' : text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    /**
     * Format JSON for display
     * @param {any} data - Data to format
     * @returns {string} Formatted JSON string
     */
    function formatJson(data) {
        return JSON.stringify(data, null, 2);
    }

    /**
     * Truncate text with ellipsis
     * @param {string} text - Text to truncate
     * @param {number} maxLength - Maximum length
     * @returns {string} Truncated text
     */
    function truncate(text, maxLength = 50) {
        if (!text || text.length <= maxLength) return text;
        return text.substring(0, maxLength - 3) + '...';
    }

    /**
     * The panel's one size: bytes under 1024 as a whole number, then KB, MB or GB
     * with two decimals (1024 bytes to the KB), the number in the panel's language
     * (QSPanelWords.number: "1.50 KB" in English, "1,50" in French) and the unit a
     * word of its own (common.size.bytes, kilobytes, megabytes, gigabytes), so a
     * language writes its own units. No digit grouping: a figure stays under 1024
     * before its unit grows.
     *
     * @param {number} bytes
     * @returns {string}
     */
    function formatSize(bytes) {
        const W = window.QSPanelWords;
        const n = Number(bytes) || 0;
        const tiers = [['gigabytes', 1024 * 1024 * 1024], ['megabytes', 1024 * 1024], ['kilobytes', 1024]];
        for (const [unit, size] of tiers) {
            if (n >= size) {
                return W.t('common.size.' + unit, {
                    size: W.number(n / size, { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: false })
                });
            }
        }
        return W.t('common.size.bytes', { size: W.number(n, { useGrouping: false }) });
    }

    // ============================================
    // Toast Notifications
    // ============================================

    /**
     * The two toast icons that exist only here, as INNER <svg> markup — the
     * shape ICON_PATHS uses and QSDom.iconEl consumes. `warning` and `info`
     * are not repeated: toastIconMarkup() reads them from ICON_PATHS.
     */
    const TOAST_ICONS_OWN = {
        success: '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        error: '<circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>'
    };

    /**
     * Inner markup for a toast type. Resolved when a toast is shown rather
     * than at module evaluation, because ICON_PATHS is declared further down
     * this file and a const cannot be read before its declaration runs.
     * Anything unrecognised falls back to the info icon, as it always has.
     */
    function toastIconMarkup(type) {
        if (TOAST_ICONS_OWN[type]) return TOAST_ICONS_OWN[type];
        if (type === 'warning') return ICON_PATHS.warning;
        return ICON_PATHS.info;
    }

    /**
     * A word of the `common` section (layout.php hands it on every page), for the panel-wide chrome built in this file:
     * QSPanelWords.t('common.' + name), so a word nothing hands shows its path.
     *
     * @param {string} name  a leaf of `common`, e.g. 'cancel'
     * @returns {string}
     */
    function tCommon(name) {
        return QSPanelWords.t('common.' + name);
    }

    /**
     * A role's name in the panel's language: the word of one of the shipped implementation's roles (`roles.<id>`, which
     * layout.php hands on every page), and any other implementation's role by its id, as no word names it. The PHP twin is
     * __adminRole().
     *
     * @param {string} id  the role's id, e.g. 'owner'
     * @returns {string}
     */
    function roleName(id) {
        return QSPanelWords.has('roles.' + id) ? QSPanelWords.t('roles.' + id) : String(id);
    }

    /**
     * A role in the one chip every page shows it in: its name, in the colour the stylesheet gives its id
     * (members-admin.css, .members-role-chip--<id>), neutral for an id it has none for; '?' where no role is told.
     *
     * @param {string|null} id  the role's id
     * @returns {HTMLElement}
     */
    function roleChip(id) {
        return QSDom.el('span', {
            class: 'members-role-chip members-role-chip--' + String(id || ''),
            text: id ? roleName(id) : '?'
        });
    }

    /**
     * What qs.js puts before a declared storage key: `qsp_<project>_`, the edited
     * project's. Kept in step with QS_STORAGE_PREFIX + _storageKey() in
     * secure/src/runtime/qs.js. The declared id is the identity everywhere in this
     * panel; this is what an author searches for in the browser's developer tools.
     *
     * @returns {string}
     */
    function storageKeyPrefix() {
        const project = (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.currentProject) || '';
        return 'qsp_' + project + '_';
    }

    /**
     * The non-editable `qsp_<project>_` chip that sits in front of a storage key,
     * on the Storage page's form and in the storage-key picker.
     *
     * ⚠ IT IS A <span>, NOT AN INPUT, AND DELIBERATELY SO. The registry and every
     * attribute and verb argument store the DECLARED key, and nothing else. The
     * prefix is composed at the moment it is used and is never persisted. Persisting
     * it would bake a project id into the very field consent gating matches on, and
     * an import into a project with a different id would then match nothing.
     *
     * @param {string} title  the tooltip, in the words of the page that shows it
     * @returns {HTMLElement}
     */
    function renderStorageKeyPrefixChip(title) {
        return QSDom.el('span', {
            class: 'storage-keyfield__prefix',
            text: storageKeyPrefix(),
            title: title,
        });
    }

    /**
     * Show a toast notification
     *
     * @param {string} message - Message to display
     * @param {string} [type='info'] - Toast type: success, error, warning, info
     * @param {number|null} [duration=null] - Duration in ms (null = use preference)
     * @returns {HTMLElement} The toast element
     * 
     * @example
     * QuickSiteUtils.showToast('File saved!', 'success');
     * QuickSiteUtils.showToast('Something went wrong', 'error', 8000);
     */
    function showToast(message, type = 'info', duration = null) {
        // Use preference duration if not explicitly provided
        if (duration === null) {
            duration = parseInt(getPref('toastDuration', 4000));
        }
        
        // Create toast container if it doesn't exist
        let container = document.querySelector('.admin-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.className = 'admin-toast-container';
            document.body.appendChild(container);
        }

        // Create toast element
        const toast = document.createElement('div');
        toast.className = `admin-toast admin-toast--${type}`;

        const icon = QSDom.el('span', { class: 'admin-toast__icon' });
        // size 0: the toast icon is sized by CSS, as the markup here always was.
        const iconSvg = QSDom.iconEl(toastIconMarkup(type), 0);
        if (iconSvg) icon.appendChild(iconSvg);
        toast.appendChild(icon);
        toast.appendChild(QSDom.el('span', { class: 'admin-toast__message', text: message }));
        // The panel's one × (ICON_PATHS.close), named for a screen reader.
        toast.appendChild(QSDom.el('button', {
            type: 'button',
            class: 'admin-toast__close',
            'aria-label': tCommon('close'),
            title: tCommon('close'),
            onclick: function () { toast.remove(); }
        }, [QSDom.iconEl(ICON_PATHS.close, 14)]));

        container.appendChild(toast);

        // Animate in
        requestAnimationFrame(() => toast.classList.add('admin-toast--visible'));

        // Auto dismiss
        if (duration > 0) {
            setTimeout(() => {
                toast.classList.remove('admin-toast--visible');
                setTimeout(() => toast.remove(), 300);
            }, duration);
        }

        return toast;
    }

    // ============================================
    // The panel's dialogs: confirm() and prompt()
    // ============================================

    /** The dialogs open now, the newest last: only the newest answers the keyboard. */
    const openDialogs = [];
    let dialogSeq = 0;

    /**
     * The panel's one modal: confirm(), prompt(), the mode chooser and every dialog a page
     * draws show their content in it.
     *
     * It stands in for the browser's own dialog, so it behaves like one: it opens above
     * every layer of the panel (a modal included), takes the focus, keeps Tab inside,
     * and lets no key reach the page while it is open: the editor's shortcuts (Delete,
     * Escape), the panel's (g d, ?) and a modal underneath would otherwise act behind
     * it. A key aimed inside the dialog reaches the control it was aimed at first (a
     * list's arrows, a field's Enter) and stops at the dialog's layer. Closing gives the
     * focus back where it was and drops every listener it added. Only the newest open
     * modal answers the keyboard.
     *
     * Escape and a click on the backdrop do what `dismiss` says: confirm() and prompt()
     * cancel. A caller that passes none (the chooser, which closes only by a pick) makes
     * both do nothing. Escape is the dialog's only when no control inside used it (a
     * searchable list closes its own dropdown first, and calls preventDefault()); Tab, the
     * same, then keeps the focus inside.
     *
     * A box the page drew (a dialog in a template, `hidden` until it opens) is shown in
     * the layer and, once closed, put back where it was, `hidden` again, to open another
     * time. A box made for one opening (confirm(), a page's script) goes with its layer.
     * A list or popup one of its controls opens draws itself in the same layer
     * (popupHost(): QSSearchableSelect, the editor's property selector, colour picker and
     * keyframe list), so a key aimed there is the dialog's too. A picker that is a dialog
     * of its own (the easing picker) opens in a second layer, above this one.
     *
     * The focus goes back to what held it, or, when the page drew that again while the
     * dialog was open (a save that redraws a list), to what took its place: the same id or
     * `data-focus-key`, else the next control of its kind (QSDom.rememberFocus), else what
     * `returnFocus` gives.
     *
     * @param {HTMLElement} modal  the box: role="dialog", aria-modal and its labels are the caller's
     * @param {Object} opts
     * @param {function(): HTMLElement[]} opts.focusable  what Tab cycles through, in order
     * @param {HTMLElement} opts.first  what takes the focus when it opens
     * @param {?function()} [opts.dismiss]  what Escape and the backdrop do; none: nothing
     * @param {function(KeyboardEvent): boolean} [opts.onKey]  a key the caller answers (true: answered)
     * @param {function(): ?HTMLElement} [opts.returnFocus]  where the focus goes when nothing took its place
     * @returns {{close: function(), overlay: HTMLElement}} close() removes it
     */
    function openModal(modal, opts) {
        const focusBack = QSDom.rememberFocus(document.activeElement);
        const home = pageBoxHome(modal);
        const overlay = QSDom.el('div', { class: 'admin-modal-overlay admin-modal-overlay--dialog' }, [modal]);
        if (home) modal.hidden = false;
        document.body.appendChild(overlay);

        const entry = { overlay };
        let closed = false;

        const close = () => {
            if (closed) return;
            closed = true;
            window.removeEventListener('keydown', onKey, true);
            openDialogs.splice(openDialogs.indexOf(entry), 1);
            overlay.classList.remove('admin-modal-overlay--visible');
            setTimeout(() => {
                // A page's box goes home once faded out, unless it opened again meanwhile (another layer holds it).
                if (home && modal.parentNode === overlay) {
                    modal.hidden = true;
                    home.parent.insertBefore(modal, home.next && home.next.parentNode === home.parent ? home.next : null);
                }
                overlay.remove();
            }, 300);
            if (!focusBack.restore() && opts.returnFocus) {
                const target = opts.returnFocus();
                if (target && typeof target.focus === 'function') target.focus();
            }
        };

        // Window, capture phase: before any listener of the page sees the key.
        function onKey(e) {
            if (openDialogs[openDialogs.length - 1] !== entry) return;
            if (!overlay.contains(e.target)) {
                // The focus got out (a click on the backdrop, a script moved it): the key is not the page's either.
                e.stopPropagation();
                e.preventDefault();
                if (e.key === 'Escape') {
                    if (opts.dismiss) opts.dismiss();
                    return;
                }
                // `first`, or, when the dialog drew its content again and `first` went with it (or is not drawn on the
                // screen shown now), its first control now.
                const back = opts.first && overlay.contains(opts.first) && isDrawn(opts.first) ? opts.first : opts.focusable()[0];
                if (back) back.focus();
                return;
            }
            if (opts.onKey && opts.onKey(e)) e.stopPropagation();
            // Any other key goes on to the control it was aimed at, and stops at the layer (onLayerKey).
        }

        // The layer, bubble phase: after the control inside, before the page.
        function onLayerKey(e) {
            e.stopPropagation();
            if (e.defaultPrevented) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                if (opts.dismiss) opts.dismiss();
                return;
            }
            // A key from a list a control opened in the layer (a searchable list's search): Tab is the list's, which
            // gives the focus back to its control, from where the browser moves it on.
            if (e.key === 'Tab' && modal.contains(e.target)) {
                const list = opts.focusable();
                const at = list.indexOf(e.target);
                let next;
                if (at >= 0) {
                    // From the last control to the first, and back: within the list, the browser's own order.
                    next = e.shiftKey ? (at === 0 ? list[list.length - 1] : null) : (at === list.length - 1 ? list[0] : null);
                } else {
                    // A stop the list does not hold (Firefox makes a scrolling body one): on to the listed control after
                    // it, or before it with Shift, round to the other end past the last.
                    const after = list.filter((el) => e.target.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING);
                    const before = list.filter((el) => e.target.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_PRECEDING);
                    next = e.shiftKey ? (before[before.length - 1] || list[list.length - 1]) : (after[0] || list[0]);
                }
                if (next) {
                    e.preventDefault();
                    next.focus();
                }
            }
        }

        overlay.addEventListener('click', (e) => {
            if (e.target === overlay && opts.dismiss) opts.dismiss();
        });
        overlay.addEventListener('keydown', onLayerKey);
        openDialogs.push(entry);
        window.addEventListener('keydown', onKey, true);
        // `first`, else the box's first control: a dialog never opens without the focus inside it.
        const opening = opts.first || opts.focusable()[0];
        if (opening) opening.focus();

        // Animate in
        requestAnimationFrame(() => overlay.classList.add('admin-modal-overlay--visible'));
        return { close: close, overlay: overlay };
    }

    /** Where each box a page drew lives in the page, kept from its first opening (a box opened again while it fades out is in a layer). */
    const pageBoxHomes = new WeakMap();

    /** A page's box: where it goes back when its dialog closes ({parent, next}); null for a box made for one opening. */
    function pageBoxHome(modal) {
        if (pageBoxHomes.has(modal)) return pageBoxHomes.get(modal);
        const parent = modal.parentNode;
        if (!parent) return null;
        const home = { parent: parent, next: modal.nextSibling };
        pageBoxHomes.set(modal, home);
        return home;
    }

    /**
     * What Tab reaches inside a dialog: its enabled controls (a <details>' summary among them), those inside something
     * hidden and those not drawn (a screen's button set to display: none) left out.
     */
    const DIALOG_FOCUSABLE = 'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], summary, [tabindex]:not([tabindex="-1"])';

    /**
     * The controls Tab reaches inside a dialog, in order: what openModal()'s `focusable` gives
     * for a dialog whose content changes while it is open.
     *
     * @param {Element} root
     * @returns {HTMLElement[]}
     */
    function focusables(root) {
        return Array.from(root.querySelectorAll(DIALOG_FOCUSABLE)).filter((el) => !el.closest('[hidden]') && isDrawn(el));
    }

    /**
     * Where a list or popup a control opens is drawn: the dialog layer the control sits in (above the
     * dialog's box, its keys the dialog's), else the page's body. Every dropdown and popup of the panel
     * asks here, so one rule says where a popup goes.
     *
     * @param {?Element} el  the control that opens it
     * @returns {HTMLElement}
     */
    function popupHost(el) {
        return (el && el.closest && el.closest('.admin-modal-overlay')) || document.body;
    }

    /**
     * Whether an element is drawn: it has a box (none under display: none). An element not in the page yet (a box a
     * script builds and then opens, its first control chosen before) has no box to judge by, and counts as drawn.
     */
    function isDrawn(el) {
        return !el.isConnected || typeof el.getClientRects !== 'function' || el.getClientRects().length > 0;
    }

    /** What openDialog() answers for a question's second verb. */
    const OTHER_ANSWER = Symbol('the second verb');

    /**
     * The content behind confirm() and prompt(), in the one modal (openModal): the × at
     * its top right, a title when one is given, the message (its line breaks kept) or a
     * text field, what the body holds, and Cancel / the verb. The focus goes to the verb,
     * to Cancel for a 'danger' one, to the text field, or to what `focus` names; the ×,
     * Escape and the backdrop cancel.
     *
     * With an `action`, the verb runs it with the dialog still open, its button busy: the
     * dialog closes when it succeeds, and stays open showing its words when it is refused
     * ({ok: false, message} or false), so nothing chosen in the body is lost.
     *
     * @param {string} message
     * @param {Object} options   see confirm() and prompt()
     * @param {boolean} withInput true: a text field (prompt)
     * @returns {Promise<string|null|Symbol>} the field's text ('' for a confirm) once done, null on cancel,
     *          OTHER_ANSWER for the second verb of a question that has two (otherText)
     */
    function openDialog(message, options, withInput) {
        return new Promise((resolve) => {
            const id = 'qs-dialog-' + (++dialogSeq);
            const type = options.type || 'warning';
            const title = options.title || '';

            const modal = QSDom.el('div', {
                class: 'admin-modal-dialog' + (withInput ? ' admin-modal-dialog--prompt' : '') + (options.wide ? ' admin-modal-dialog--wide' : ''),
                role: 'dialog',
                'aria-modal': 'true'
            });
            const content = QSDom.el('div', { class: 'admin-modal-dialog__content' });
            if (!withInput && options.icon !== false) {
                const iconBox = QSDom.el('div', { class: 'admin-modal-dialog__icon admin-modal-dialog__icon--' + type });
                // size 0: sized by CSS, as this dialog's inline <svg> always was.
                const warnIcon = QSDom.iconEl(ICON_PATHS.warning, 0);
                if (warnIcon) iconBox.appendChild(warnIcon);
                content.appendChild(iconBox);
            }
            // The question names the thing it is about: a title when the caller gives one, else the message itself.
            if (title) content.appendChild(QSDom.el('h3', { class: 'admin-modal-dialog__title', id: id + '-title', text: title }));
            let input = null;
            if (withInput) {
                content.appendChild(QSDom.el('label', {
                    class: 'admin-modal-dialog__message', id: id + '-message', for: id + '-input', text: message
                }));
                input = QSDom.el('input', {
                    class: 'admin-input admin-modal-dialog__input', id: id + '-input', type: 'text', autocomplete: 'off'
                });
                input.value = options.defaultValue == null ? '' : String(options.defaultValue);
                if (options.placeholder) input.placeholder = options.placeholder;
                content.appendChild(input);
            } else if (message) {
                content.appendChild(QSDom.el('p', { class: 'admin-modal-dialog__message', id: id + '-message', text: message }));
            }
            if (title || message) modal.setAttribute('aria-labelledby', id + (title ? '-title' : '-message'));
            if (title && message) modal.setAttribute('aria-describedby', id + '-message');
            const body = options.body ? [].concat(options.body).filter(Boolean) : [];
            if (body.length) content.appendChild(QSDom.el('div', { class: 'admin-modal-dialog__body' }, body));
            // Where a refused action says why (only a dialog that runs one has it).
            const error = QSDom.el('p', { class: 'admin-modal-dialog__error', role: 'alert' });
            error.hidden = true;
            if (options.action) content.appendChild(error);
            const cancelBtn = QSDom.el('button', {
                type: 'button',
                class: 'admin-btn admin-btn--outline admin-modal-dialog__cancel',
                text: options.otherText || options.cancelText || tCommon('cancel')
            });
            const confirmBtn = QSDom.el('button', {
                type: 'button',
                class: 'admin-btn admin-btn--' + (options.confirmClass || (type === 'danger' ? 'danger' : 'primary')),
                text: options.confirmText || tCommon('confirm')
            });
            content.appendChild(QSDom.el('div', { class: 'admin-modal-dialog__actions' }, [cancelBtn, confirmBtn]));

            let shown = null;
            let busy = false;
            // A question that needs something first (a date picked and what it would delete read) keeps its verb
            // disabled until the body says it is ready (onOpen's setReady).
            let ready = true;
            const setReady = (on) => {
                ready = !!on;
                if (!busy) confirmBtn.disabled = !ready;
            };
            const close = (result) => {
                if (!shown) return;
                const s = shown;
                shown = null;
                s.close();
                resolve(result);
            };
            const cancel = () => {
                if (!busy) close(null);
            };
            const closeBtn = window.QSControls.close(tCommon('close'), cancel);
            modal.appendChild(closeBtn);
            modal.appendChild(content);
            const first = options.focus || input || (type === 'danger' ? cancelBtn : confirmBtn);

            const ok = async () => {
                if (busy || !ready) return;
                const value = input ? input.value : '';
                if (!options.action) {
                    close(value);
                    return;
                }
                busy = true;
                error.hidden = true;
                error.textContent = '';
                const label = confirmBtn.textContent;
                cancelBtn.disabled = true;
                QSDom.setButtonBusy(confirmBtn, label);
                let result;
                let failure = null;
                try {
                    result = await options.action(input ? value : undefined);
                } catch (e) {
                    failure = String((e && e.message) || e);
                }
                busy = false;
                if (failure === null && result !== false && !(result && result.ok === false)) {
                    close(value);
                    return;
                }
                confirmBtn.textContent = label;
                confirmBtn.disabled = !ready;
                cancelBtn.disabled = false;
                const words = failure !== null ? failure : ((result && result.message) || '');
                if (words) {
                    error.textContent = words;
                    error.hidden = false;
                }
                // The action may have given the focus to the field it wants filled; else the verb takes it back.
                if (!modal.contains(document.activeElement)) confirmBtn.focus();
            };

            // The second click of the double one that opened the question answers nothing, wherever it falls (detail counts
            // the clicks of a series).
            const once = (answer) => (e) => { if (e.detail < 2) answer(); };
            cancelBtn.addEventListener('click', once(options.otherText ? () => close(OTHER_ANSWER) : cancel));
            confirmBtn.addEventListener('click', once(ok));
            shown = openModal(modal, {
                focusable: () => focusables(modal),
                first: first,
                dismiss: cancel,
                returnFocus: options.returnFocus,
                onKey: (e) => {
                    if (e.key === 'Enter' && e.target === input) {
                        e.preventDefault();
                        ok();
                        return true;
                    }
                    return false;
                }
            });
            if (input && first === input) input.select();
            if (options.onOpen) options.onOpen({
                setReady: setReady,
                verb: confirmBtn,
                clearError: () => { error.hidden = true; error.textContent = ''; }
            });
        });
    }

    /**
     * Ask the user to confirm: the panel's dialog in place of the browser's
     * window.confirm(), as a promise of the answer.
     *
     * The words are the question's own: a delete names what it deletes (its title,
     * "Delete the key cartItems?") and its red button says the verb ("Delete",
     * "Remove"), never "Confirm".
     *
     * @param {string} message - What the question needs to say (its line breaks are kept); '' when the title says it all
     * @param {Object} [options={}] - Dialog options
     * @param {string} [options.title] - The question, naming the thing; none: the message is the question
     * @param {string} [options.type='warning'] - Icon type: warning, danger, info. 'danger' is
     *        for an action that destroys or overwrites: Cancel takes the focus, the button is red.
     * @param {boolean} [options.icon=true] - false for a form, which asks nothing to be weighed
     * @param {boolean} [options.wide=false] - A form with two columns of its own
     * @param {string} [options.confirmText='Confirm'] - The verb on the button: required for a 'danger' one
     * @param {string} [options.cancelText='Cancel'] - Cancel button text
     * @param {string} [options.otherText] - A second verb, in Cancel's place: the question then has two answers,
     *        and the ×, Escape and the backdrop alone leave it unanswered
     * @param {string} [options.confirmClass] - Confirm button class ('danger' for a 'danger'
     *        dialog, else 'primary')
     * @param {Node|Node[]} [options.body] - What the question shows or asks to choose, under the message
     * @param {HTMLElement} [options.focus] - What takes the focus when it opens (a field of the body)
     * @param {function(): (Promise<*>|*)} [options.action] - Run on the verb, the dialog open and its
     *        button busy: closes on success, stays open showing its words on a refusal
     *        ({ok: false, message}, false, or an error thrown)
     * @param {function(): ?HTMLElement} [options.returnFocus] - Where the focus goes when what held
     *        it is gone and nothing took its place
     * @param {function({setReady: function(boolean), verb: HTMLButtonElement, clearError: function()})} [options.onOpen] - Called
     *        once the dialog is open, for a question that needs something first: setReady(false) disables
     *        the verb until the body calls setReady(true); a form of several steps hides it (verb.hidden),
     *        and clears what a refused save said when it goes to another step
     * @returns {Promise<boolean|string>} True once confirmed (and its action done), false if cancelled, 'other' for
     *          the second verb of a question that has one
     *
     * @example
     * const deleted = await QuickSiteUtils.confirm('', {
     *     title: 'Delete the key "cartItems"?',
     *     type: 'danger',
     *     confirmText: 'Delete',
     *     action: () => deleteTheKey()   // {ok: false, message} keeps the dialog open
     * });
     */
    async function confirm(message, options = {}) {
        const answer = await openDialog(message, options, false);
        return answer === OTHER_ANSWER ? 'other' : answer !== null;
    }

    /**
     * Ask the user for a line of text: the panel's dialog in place of the
     * browser's window.prompt(), as a promise of the text.
     *
     * @param {string} message - The question, the text field's label (its line breaks are kept)
     * @param {Object} [options={}] - Dialog options
     * @param {string} [options.defaultValue=''] - The field's text when it opens (selected)
     * @param {string} [options.placeholder] - The field's placeholder
     * @param {string} [options.title] - A title above the question (none by default)
     * @param {string} [options.confirmText='Confirm'] - OK button text
     * @param {string} [options.cancelText='Cancel'] - Cancel button text
     * @returns {Promise<string|null>} The text on OK (Enter in the field is OK; '' when left
     *          empty), null on Cancel, the ×, Escape or the backdrop
     *
     * @example
     * const name = await QuickSiteUtils.prompt('Component name:', { defaultValue: 'card' });
     * if (name === null) return;
     */
    async function prompt(message, options = {}) {
        return openDialog(message, options, true);
    }

    // ============================================
    // Copy to Clipboard
    // ============================================

    /**
     * Copy text to clipboard with feedback
     * Works in both HTTPS (modern API) and HTTP (legacy fallback)
     * 
     * @param {string} text - Text to copy
     * @param {string} successMessage - Success toast message (the caller's word)
     * @returns {Promise<boolean>} True if successful
     */
    async function copyToClipboard(text, successMessage) {
        let copied = false;
        
        // Try modern clipboard API first (requires HTTPS or localhost)
        if (navigator.clipboard && navigator.clipboard.writeText) {
            try {
                await navigator.clipboard.writeText(text);
                copied = true;
            } catch (e) {
                console.warn('Clipboard API failed:', e);
            }
        }
        
        // Fallback for HTTP or if clipboard API failed - use temporary textarea
        if (!copied) {
            const tempTextarea = document.createElement('textarea');
            tempTextarea.value = text;
            tempTextarea.style.position = 'fixed';
            tempTextarea.style.left = '-9999px';
            tempTextarea.style.top = '0';
            document.body.appendChild(tempTextarea);
            tempTextarea.focus();
            tempTextarea.select();
            try {
                copied = document.execCommand('copy');
            } catch (e) {
                console.error('execCommand copy failed:', e);
            }
            document.body.removeChild(tempTextarea);
        }
        
        if (copied) {
            showToast(successMessage, 'success', 2000);
            return true;
        } else {
            showToast(tCommon('copyFailed'), 'error');
            return false;
        }
    }

    // ============================================
    // SVG Icon Helpers
    // ============================================

    const ICON_PATHS = {
        trash: '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        edit: '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
        check: '<polyline points="20 6 9 17 4 12"/>',
        refresh: '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>',
        chevronRight: '<polyline points="9 18 15 12 9 6"/>',
        chevronLeft: '<polyline points="15 18 9 12 15 6"/>',
        chevronDown: '<polyline points="6 9 12 15 18 9"/>',
        chevronUp: '<polyline points="18 15 12 9 6 15"/>',
        close: '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        plus: '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
        play: '<polygon points="5 3 19 12 5 21 5 3"/>',
        info: '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
        alertCircle: '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
        warning: '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        spinner: '<circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="2" stroke-dasharray="32" stroke-linecap="round"><animateTransform attributeName="transform" type="rotate" from="0 12 12" to="360 12 12" dur="1s" repeatCount="indefinite"/></circle>',
        list: '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
        clock: '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        eye: '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        eyeOff: '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/>',
        key: '<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
        upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
        file: '<path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><polyline points="13 2 13 9 20 9"/>',
        arrowRight: '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        ban: '<circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>',
        folder: '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
        externalLink: '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
        star: '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
        gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        save: '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
        copy: '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        home: '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>'
    };

    // ============================================
    // Initialize on Load
    // ============================================

    /** Show an inline alert, or clear it when no message is supplied. */
    function setInlineMessage(id, message) {
        const box = document.getElementById(id);
        if (!box) return;
        box.textContent = message ?? '';
        box.hidden = message === undefined;
    }

    /** Toggle a password and keep its button and icons in step with the field. */
    function togglePassword(button, input, eye, eyeOff, wordPrefix) {
        const reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        if (eye) eye.style.display = reveal ? 'none' : '';
        if (eyeOff) eyeOff.style.display = reveal ? '' : 'none';
        const label = QSPanelWords.t(wordPrefix + (reveal ? '.hidePassword' : '.showPassword'));
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
        input.focus();
    }

    /** Bind the password controls drawn on the sign-in and account creation pages. */
    function bindPasswordToggles() {
        document.querySelectorAll('[data-password-toggle]').forEach(button => {
            const input = document.getElementById(button.dataset.passwordToggle);
            const eye = button.querySelector('[data-eye="show"]');
            const eyeOff = button.querySelector('[data-eye="hide"]');
            if (!input || !eye || !eyeOff) return;
            button.addEventListener('click', () => togglePassword(button, input, eye, eyeOff, 'login'));
        });
    }

    // Load preferences on module init
    loadPreferences();

    // ============================================
    // Public API
    // ============================================

    return {
        // Preferences
        getPref,
        setPref,
        loadPreferences,
        
        // Pending Messages
        setPendingMessage,
        checkPendingMessage,
        
        // Text Utilities
        escapeHtml,
        escapeAttr,
        formatJson,
        truncate,
        formatSize,
        
        // The panel-wide words layout.php ships (the searchable select reads its own here)
        tCommon,

        // A role: its name (a word of the panel, else its id) and the chip that shows it
        roleName,
        roleChip,

        // A storage key's fixed prefix: its text and its chip
        storageKeyPrefix,
        renderStorageKeyPrefixChip,

        // Toast Notifications
        showToast,
        setInlineMessage,
        togglePassword,
        bindPasswordToggles,
        
        // Dialogs
        confirm,
        prompt,
        openModal,
        focusables,
        popupHost,

        // Clipboard
        copyToClipboard,
        
        // The panel's icons (drawn by QSDom.iconEl and QSControls)
        ICON_PATHS
    };

})();
