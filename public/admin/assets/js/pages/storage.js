/**
 * Storage registry admin page — list + add/edit modal + delete.
 *
 * Calls listStorageItems / addStorageItem / editStorageItem /
 * deleteStorageItem via QuickSiteAdmin.apiRequest. The registry is the
 * GDPR / cookie-consent data layer.
 *
 * A description is each language's own word (storage.desc.<id> in that language's
 * word file). The page shows one language at a time, the panel's editing language
 * (QSSiteWords.editingLanguage() / rememberLanguage(), shared with the editor and the
 * Translations page): the top selector and the item dialog's picker choose it, in
 * step. Each of the project's languages is read with listStorageItems' `lang`; a
 * save writes the languages edited and only them.
 *
 * Above the keys, the Cookies page section (getConsentStatus): the page's route, Generate or Update
 * (generateCookiePolicy, and nothing else), Delete (deleteCookiePolicy), Rebuild the whole page, the warning
 * that the page is written from the settings, and the line saying the page no longer matches them. Under the
 * keys, what QuickSite itself keeps in a visitor's browser (listStorageItems' `builtIn`): read-only rows, outside
 * the registry and its scope filter. The Consent layer dialog writes the banner and the popup alone
 * (generateConsentLayer), and names the Cookies page its banner links to.
 *
 * Every control that sends a command carries that command's role mark
 * (data-requires-command), filtered as it is drawn.
 *
 * Built with createElement + textContent + named _render* helpers per the
 * CLAUDE.md HTML-in-JS hygiene rule. No innerHTML string-glueing. Styling
 * lives in public/admin/assets/css/storage-admin.css.
 */
(function () {
    'use strict';

    // Until the registry answers: the project's languages come from listStorageItems.
    var DEFAULT_LANG = (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.defaultLang) || 'en';

    // The retention presets, as the registry stores them. The generated cookie policy names the same list
    // (consentLayerHelpers.php CONSENT_RETENTION_PRESETS): the two change together.
    var RETENTION_PRESETS = ['session', '1d', '7d', '30d', '90d', '1y', 'persistent', 'signout'];

    // The page's words are the `storage` section of the panel's words, which storage.php hands: each is read
    // by its key's whole path through QSPanelWords (core/panel-words.js).

    /** A storage category's word (its id is one of the engine's four, STORAGE_CATEGORIES). */
    function _categoryWord(id) {
        return QSPanelWords.t('storage.categories.' + id);
    }
    /** A retention option's word: a preset's (its value is the preset), or the duration choice's. */
    function _retentionOptionWord(value) {
        if (value === '__custom__') return QSPanelWords.t('storage.keyDialog.retentionCustom');
        return QSPanelWords.t('storage.retentionPresets.' + value);
    }
    /** A key's retention as the panel shows it: a preset's word, a duration's counted word, or a held text as written. */
    function _retentionWord(retention) {
        if (RETENTION_PRESETS.indexOf(retention) !== -1) return _retentionOptionWord(retention);
        return QSDuration.word(retention);
    }
    var SAMESITE_OPTIONS = ['Lax', 'Strict', 'None'];

    var state = {
        items: [],
        scopes: ['localStorage', 'sessionStorage', 'cookie'],
        categories: ['essential', 'functional', 'analytics', 'marketing'],
        languages: [DEFAULT_LANG],     // the PROJECT's languages, never the panel's
        languageNames: {},             // {code: name}, as listStorageItems names them
        defaultLanguage: DEFAULT_LANG,
        lang: DEFAULT_LANG,            // the language the page shows (the editing language)
        words: {},                     // {code: {id: description}}: each language read, as its pages show it
        cookieSetters: {},
        builtIn: {},                   // {code: [entry]}: what QuickSite itself keeps, each language's texts as read
        filter: 'all',
    };

    // The Cookies page section: the last getConsentStatus answer (null when it could not be read) and what the
    // last action said ({text, note}), drawn until the section is read again without one.
    var cookiePage = {
        status: null,
        result: null,
    };

    // Scan / reconcile state. `data` holds the last scanStorageUsage payload
    // ({ buckets, counts }); `expanded` tracks the two collapsible sections.
    var scan = {
        data: null,
        loading: false,
        error: null,
        expanded: { ok: false, orphan: false },
    };

    function api(cmd, method, params) {
        var adminApi = window.QuickSiteAdmin;
        if (!adminApi || typeof adminApi.apiRequest !== 'function') {
            // Its message is shown: the dialog's error line, the scan panel's error.
            return Promise.reject(new Error(QSPanelWords.t('common.adminUnavailable')));
        }
        return method === 'GET'
            ? adminApi.apiRequest(cmd, method, null, [], params)
            : adminApi.apiRequest(cmd, method, params);
    }

    /** A refusal in the server's own words (QSSiteWords.serverWords()), else its message. */
    function _serverWords(r, fallback) {
        if (window.QSSiteWords && typeof window.QSSiteWords.serverWords === 'function' && r && r.data) {
            return window.QSSiteWords.serverWords(r);
        }
        return (r && r.data && r.data.message) || fallback;
    }

    /** The role mark of the command a control sends: the panel's filter hides it from a role without it. */
    function _mark(el, command) {
        el.setAttribute('data-requires-command', command);
        return el;
    }

    /** Hide, under `root`, every control whose command the role cannot run. */
    function _filterControls(root) {
        if (root && window.QuickSiteAdmin && typeof window.QuickSiteAdmin.filterByPermissions === 'function') {
            window.QuickSiteAdmin.filterByPermissions(root);
        }
    }

    function multilingual() { return state.languages.length > 1; }

    /** A language as the selectors name it: its name and its code. */
    function langLabel(code) {
        var name = state.languageNames[code];
        return name && name !== code ? name + ' (' + code + ')' : code;
    }
    function langName(code) { return state.languageNames[code] || code; }

    /** The project's languages as a select, `selected` chosen. */
    function _renderLanguageSelect(selected) {
        var sel = QSDom.el('select', { class: 'admin-input' });
        state.languages.forEach(function (code) {
            var o = QSDom.el('option', { value: code, text: langLabel(code) });
            if (code === selected) o.selected = true;
            sel.appendChild(o);
        });
        return sel;
    }

    /** Show the page in a language and remember it as the editing language: the cards and the top selector follow. */
    function setLanguage(code) {
        if (state.languages.indexOf(code) === -1) return;
        state.lang = code;
        if (window.QSSiteWords && typeof window.QSSiteWords.rememberLanguage === 'function') {
            window.QSSiteWords.rememberLanguage(code);
        }
        renderList();
        var sel = document.getElementById('storage-shown-language');
        if (sel && sel.value !== code) sel.value = code;
    }

    /** What a language says now for an item (null when that language could not be read). */
    function storedDescription(id, code) {
        var words = state.words[code];
        if (!words) return null;
        return Object.prototype.hasOwnProperty.call(words, id) ? words[id] : '';
    }

    /**
     * Whether the Cookies page that exists shows no description of this key yet (null: a new key): its row takes a place for
     * one when the page is generated, and only for a key described by then in some language. From then on each edit is live.
     */
    function _awaitsCookiePage(id) {
        var status = cookiePage.status;
        if (!status || !status.policyRoute || !status.policyRouteExists) return false;
        return id === null || state.languages.every(function (code) { return storedDescription(id, code) === ''; });
    }

    function _renderLabel(text, required) {
        var l = QSDom.el('label', { class: 'admin-label' });
        l.appendChild(document.createTextNode(text));
        if (required) l.appendChild(QSDom.el('span', { text: ' *' }));
        return l;
    }
    function _renderHint(text) { return QSDom.el('p', { class: 'admin-hint', text: text }); }
    function _renderGroup(label, child, hint) {
        var g = QSDom.el('div', { class: 'admin-form-group' });
        if (label) g.appendChild(label);
        if (child) g.appendChild(child);
        if (hint) g.appendChild(hint);
        return g;
    }

    function _renderPill(text, kind) {
        return QSDom.el('span', { class: 'storage-pill storage-pill--' + kind, text: text });
    }

    /** The slot qs.js actually writes, or null for scopes it does not write. */
    function _physicalKey(item) {
        if (item.scope !== 'localStorage' && item.scope !== 'sessionStorage') {
            return null;   // cookie items are declared here but written elsewhere
        }
        return QuickSiteUtils.storageKeyPrefix() + item.id;
    }

    /** The prefix chip in front of the key input in the add/edit modal: never stored (core/utils.js). */
    function _renderKeyPrefixChip() {
        return QuickSiteUtils.renderStorageKeyPrefixChip(QSPanelWords.t('storage.keyDialog.prefixTitle'));
    }

    /**
     * The key field's hint, which changes with the scope: what the key is (typed, or found by the scan), whether
     * qs.js prefixes it (localStorage and sessionStorage) or not (a cookie), and that its value is never stored.
     */
    function _keyHintText(isDeclare, prefixed) {
        if (isDeclare) {
            return prefixed ? QSPanelWords.t('storage.keyDialog.keyHint.declarePrefixed')
                : QSPanelWords.t('storage.keyDialog.keyHint.declareCookie');
        }
        return prefixed ? QSPanelWords.t('storage.keyDialog.keyHint.prefixed')
            : QSPanelWords.t('storage.keyDialog.keyHint.cookie');
    }

    /**
     * "stored as qsp_<project>_<id>" line, or null when it does not apply: one word holding the key's <code>, its
     * text drawn as the line's label, the flex gap between them.
     */
    function _renderPhysicalKey(item) {
        var physical = _physicalKey(item);
        if (physical === null) return null;
        var key = QSDom.el('code', {
            class: 'storage-card__physical-key',
            text: physical,
            title: QSPanelWords.t('storage.card.storedAsTitle'),
        });
        var line = QSDom.el('div', { class: 'storage-card__physical' });
        QSPanelWords.parts('storage.card.storedAs', { key: key }).forEach(function (part) {
            if (typeof part !== 'string') { line.appendChild(part); return; }
            var text = part.trim();
            if (text) line.appendChild(QSDom.el('span', { class: 'storage-card__physical-label', text: text }));
        });
        return line;
    }

    /** The card's description line: the shown language's word, or what that language lacks. */
    function _renderDescription(item) {
        var desc = storedDescription(item.id, state.lang);
        var text = desc
            || (desc === null ? QSPanelWords.t('storage.languages.unread', { language: langName(state.lang) })
                : multilingual() ? QSPanelWords.t('storage.languages.noDescriptionIn', { language: langName(state.lang) })
                : QSPanelWords.t('storage.languages.noDescription'));
        return QSDom.el('div', {
            class: 'storage-card__summary' + (desc ? '' : ' storage-card__summary--none'),
            text: text,
        });
    }

    function _setterOptions() {
        return state.cookieSetters[state.lang] || state.cookieSetters[state.defaultLanguage] || [];
    }

    function _setterWord(value) {
        if (value === 'site') return QSPanelWords.t('storage.keyDialog.setBySite');
        if (value === '') return QSPanelWords.t('storage.keyDialog.setByNone');
        var option = _setterOptions().find(function (entry) { return entry.value === value; });
        return option ? option.label : value;
    }

    function _renderCard(item) {
        var card = QSDom.el('div', { class: 'storage-card' });
        var row = QSDom.el('div', { class: 'storage-card__row' });

        var main = QSDom.el('div', { class: 'storage-card__main' });
        var pills = QSDom.el('div', { class: 'storage-card__pills' });
        pills.appendChild(QSDom.el('span', { class: 'storage-card__id', text: item.id }));
        pills.appendChild(_renderPill(item.scope || '—', 'scope'));
        pills.appendChild(_renderPill(item.category ? _categoryWord(item.category) : '—', 'cat-' + (item.category || 'functional')));
        if (item.consentRequired) {
            pills.appendChild(_renderPill(QSPanelWords.t('storage.card.needsConsent'), 'consent'));
        } else {
            pills.appendChild(_renderPill(QSPanelWords.t('storage.card.noConsent'), 'essential'));
        }
        if (item.retention) {
            pills.appendChild(_renderPill(QSPanelWords.t('storage.card.keeps', { retention: _retentionWord(item.retention) }), 'retention'));
        }
        main.appendChild(pills);

        var physical = _renderPhysicalKey(item);
        if (physical) main.appendChild(physical);

        if (item.scope === 'cookie' && item.setBy) {
            main.appendChild(QSDom.el('div', {
                class: 'storage-card__why',
                text: QSPanelWords.t('storage.card.setBy', { name: _setterWord(item.setBy) }),
            }));
        }
        main.appendChild(_renderDescription(item));
        row.appendChild(main);

        var actions = QSDom.el('div', { class: 'storage-card__actions' });
        actions.appendChild(QSControls.edit(QSPanelWords.t('storage.actions.edit', { id: item.id }),
            function () { openEditModal(item); }, { command: 'editStorageItem', focusKey: 'edit:' + item.id }));
        actions.appendChild(QSControls.bin(QSPanelWords.t('storage.actions.delete', { id: item.id }),
            function () { openDeleteConfirm(item); }, { command: 'deleteStorageItem', focusKey: 'delete:' + item.id }));
        row.appendChild(actions);

        card.appendChild(row);
        return card;
    }

    function _renderFilterBar() {
        var bar = QSDom.el('div', { class: 'storage-filter-bar' });
        var keys = ['all'].concat(state.scopes);
        keys.forEach(function (key) {
            var count = key === 'all'
                ? state.items.length
                : state.items.filter(function (it) { return it.scope === key; }).length;
            var isActive = state.filter === key;
            var cls = 'admin-btn admin-btn--ghost' + (isActive ? ' storage-filter-bar__btn--active' : '');
            bar.appendChild(QSDom.el('button', {
                class: cls, type: 'button',
                onclick: function () { state.filter = key; renderList(); },
                text: key === 'all'
                    ? QSPanelWords.count('storage.filter.all', count)
                    : QSPanelWords.count('storage.filter.scope', count, { scope: key }),
            }));
        });
        return bar;
    }

    function applyFilter(items, filter) {
        if (filter === 'all') return items;
        return items.filter(function (it) { return it.scope === filter; });
    }

    function _renderEmptyState(filter) {
        return QSDom.el('div', {
            class: 'storage-list__empty',
            text: filter === 'all'
                ? QSPanelWords.t('storage.list.empty')
                : QSPanelWords.t('storage.list.emptyScope', { scope: filter }),
        });
    }

    // ====================================================================
    // What QuickSite itself keeps (read-only)
    // ====================================================================

    /** What QuickSite itself keeps, in the shown language's texts (the default language's when that read failed). */
    function _builtInShown() {
        return state.builtIn[state.lang] || state.builtIn[state.defaultLanguage] || [];
    }

    /**
     * One thing QuickSite itself keeps, as a card with no control: its name, scope, category, retention and
     * description as listStorageItems answers them, and why it is kept (its id: theme, record, oauth_session,
     * oauth_user). No command writes it, so the card offers none.
     */
    function _renderBuiltInCard(entry) {
        var card = QSDom.el('div', { class: 'storage-card storage-card--builtin' });
        var main = QSDom.el('div', { class: 'storage-card__main' });
        var pills = QSDom.el('div', { class: 'storage-card__pills' });
        pills.appendChild(QSDom.el('code', { class: 'storage-card__id storage-card__name', text: entry.name }));
        pills.appendChild(_renderPill(entry.scope || '—', 'scope'));
        pills.appendChild(_renderPill(entry.category ? _categoryWord(entry.category) : '—', 'cat-' + (entry.category || 'essential')));
        pills.appendChild(_renderPill(QSPanelWords.t('storage.card.noConsent'), 'essential'));
        if (entry.retention) {
            pills.appendChild(_renderPill(QSPanelWords.t('storage.card.keeps', { retention: entry.retention }), 'retention'));
        }
        main.appendChild(pills);
        if (entry.description) {
            main.appendChild(QSDom.el('div', { class: 'storage-card__summary', text: entry.description }));
        }
        main.appendChild(QSDom.el('div', { class: 'storage-card__why', text: QSPanelWords.t('storage.builtIn.why.' + entry.id) }));
        card.appendChild(main);
        return card;
    }

    /**
     * The group "Kept by QuickSite itself", under the registry's keys: its title, its count, what it is, a card each.
     * Outside the scope filter and its counts, so no filter hides it; null when QuickSite keeps nothing for this site.
     */
    function _renderBuiltInGroup() {
        var entries = _builtInShown();
        if (!entries.length) return null;
        var group = QSDom.el('section', { class: 'storage-builtin', 'aria-labelledby': 'storage-builtin-title' });
        group.appendChild(QSDom.el('div', { class: 'storage-builtin__head' }, [
            QSDom.el('h2', { class: 'storage-builtin__title', id: 'storage-builtin-title', text: QSPanelWords.t('storage.builtIn.title') }),
            QSDom.el('span', { class: 'storage-builtin__count', text: QSPanelWords.number(entries.length) }),
        ]));
        group.appendChild(QSDom.el('p', { class: 'admin-hint storage-builtin__hint', text: QSPanelWords.t('storage.builtIn.hint') }));
        entries.forEach(function (entry) { group.appendChild(_renderBuiltInCard(entry)); });
        return group;
    }

    function renderList() {
        var root = document.getElementById('storage-list');
        if (!root) return;
        // A redraw under the focus (a save, a delete, a language) gives it to the control that took its place.
        var focusBack = root.contains(document.activeElement) ? QSDom.rememberFocus() : null;
        root.textContent = '';
        root.className = 'storage-list';

        var filtered = applyFilter(state.items, state.filter);
        if (filtered.length === 0) {
            root.appendChild(_renderEmptyState(state.filter));
        } else {
            filtered.forEach(function (it) { root.appendChild(_renderCard(it)); });
        }
        var builtIn = _renderBuiltInGroup();
        if (builtIn) root.appendChild(builtIn);
        _filterControls(root);
        if (focusBack) focusBack.restore();

        var filterBar = document.getElementById('storage-filter-bar');
        if (filterBar) {
            filterBar.textContent = '';
            filterBar.appendChild(_renderFilterBar());
        }
    }

    /** One language's read of the registry ({items, …}), or null when it failed. */
    async function _readLanguage(code) {
        try {
            var r = await api('listStorageItems', 'GET', code ? { lang: code } : {});
            var payload = r && r.ok && r.data && (r.data.data || r.data);
            return payload && Array.isArray(payload.items) ? payload : null;
        } catch (e) {
            console.warn('[storage] load failed:', e);
            return null;
        }
    }

    /** {id: description} of one language's read. */
    function _descriptionsOf(items, code) {
        var out = {};
        items.forEach(function (it) {
            var d = it.description;
            out[it.id] = (d && typeof d === 'object' && typeof d[code] === 'string') ? d[code] : '';
        });
        return out;
    }

    /** What QuickSite itself keeps, as one language's read answers it (an empty list when it answers none). */
    function _builtInOf(read) {
        return Array.isArray(read.builtIn) ? read.builtIn : [];
    }

    /**
     * Read the registry: the project's default language first (the items, the scopes and categories, the
     * project's languages), then each other language's descriptions and texts of what QuickSite itself keeps.
     * The page shows the editing language. The Cookies page section is read again beside it: a key changed
     * may leave the page no longer matching the settings.
     */
    async function refresh() {
        // The controls drawn depend on the role: wait for it, as every page that draws them does.
        try { await (QuickSiteAdmin.permissionsReady || Promise.resolve()); } catch (e) { /* drawn as a role without them */ }
        var pageRead = refreshCookiePage(null);
        var first = await _readLanguage(null);
        state.words = {};
        state.builtIn = {};
        state.cookieSetters = {};
        if (first) {
            state.items = first.items;
            if (Array.isArray(first.scopes) && first.scopes.length) state.scopes = first.scopes;
            if (Array.isArray(first.categories) && first.categories.length) state.categories = first.categories;
            if (Array.isArray(first.languages) && first.languages.length) state.languages = first.languages;
            if (first.languageNames && typeof first.languageNames === 'object') state.languageNames = first.languageNames;
            var answered = typeof first.lang === 'string' && first.lang ? first.lang : state.languages[0];
            state.defaultLanguage = typeof first.defaultLanguage === 'string' && first.defaultLanguage ? first.defaultLanguage : answered;
            state.words[answered] = _descriptionsOf(first.items, answered);
            state.builtIn[answered] = _builtInOf(first);
            state.cookieSetters[answered] = first.cookieSetters || [];
            var others = state.languages.filter(function (code) { return code !== answered; });
            var reads = await Promise.all(others.map(function (code) { return _readLanguage(code); }));
            reads.forEach(function (read, i) {
                if (!read) return;
                state.words[others[i]] = _descriptionsOf(read.items, others[i]);
                state.builtIn[others[i]] = _builtInOf(read);
                state.cookieSetters[others[i]] = read.cookieSetters || [];
            });
        } else {
            state.items = [];
        }
        var remembered = window.QSSiteWords && typeof window.QSSiteWords.editingLanguage === 'function'
            ? window.QSSiteWords.editingLanguage(state.languages, state.defaultLanguage) : state.defaultLanguage;
        state.lang = state.languages.indexOf(remembered) !== -1 ? remembered : state.defaultLanguage;
        renderList();
        renderLanguageBar();
        renderLanguageHint();
        await pageRead;
    }

    // ====================================================================
    // The language shown (multilingual projects only)
    // ====================================================================

    /** The hint above the toolbar: what a language's description is and where it shows. */
    function renderLanguageHint() {
        var host = document.getElementById('storage-desclang-hint');
        if (!host) return;
        if (!multilingual()) { host.hidden = true; host.textContent = ''; return; }
        host.hidden = false;
        host.textContent = QSPanelWords.t('storage.languages.hint');
    }

    /** The top selector: the language the cards show, the item dialog's picker in step with it. */
    function renderLanguageBar() {
        var host = document.getElementById('storage-desc-lang-bar');
        if (!host) return;
        host.textContent = '';
        if (!multilingual()) return; // one language: nothing to choose
        host.appendChild(QSDom.el('label', { class: 'storage-desc-lang-bar__label', for: 'storage-shown-language', text: QSPanelWords.t('storage.languages.shownIn') }));
        var sel = _renderLanguageSelect(state.lang);
        sel.id = 'storage-shown-language';
        sel.classList.add('storage-desc-lang-bar__select');
        sel.addEventListener('change', function () { setLanguage(sel.value); });
        host.appendChild(sel);
    }

    // ====================================================================
    // Modal — add / edit
    // ====================================================================

    /** The page's open dialog ({close} from QuickSiteUtils.openModal), or null. */
    var shownModal = null;
    var modalSeq = 0;

    /**
     * A dialog of the page, in the panel's one modal: its title and its × at the top right. The caller fills it, then
     * shows it with _showModal(); the ×, Escape and the backdrop close it.
     */
    function _renderModalShell(titleText) {
        closeModal();
        var titleId = 'storage-modal-title-' + (++modalSeq);
        var dialog = QSDom.el('div', {
            class: 'storage-modal-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId,
        });
        dialog.appendChild(QSDom.el('div', { class: 'storage-modal-header' }, [
            QSDom.el('h2', { class: 'storage-modal-header__title', id: titleId, text: titleText }),
            QSControls.close(null, closeModal),
        ]));
        return dialog;
    }

    /** Show a filled dialog: the focus on its first control past the header, kept inside, given back on close. */
    function _showModal(dialog) {
        var inside = QuickSiteUtils.focusables(dialog);
        var first = inside.filter(function (el) { return !el.closest('.storage-modal-header'); })[0] || inside[0];
        shownModal = QuickSiteUtils.openModal(dialog, {
            focusable: function () { return QuickSiteUtils.focusables(dialog); },
            first: first,
            dismiss: closeModal,
        });
    }

    function closeModal() {
        if (!shownModal) return;
        var shown = shownModal;
        shownModal = null;
        shown.close();
    }

    /** A select of values; each option shows its value, or the word wordOf(value) gives (a category's, a retention's). */
    function _renderSelect(options, selected, wordOf) {
        var sel = QSDom.el('select', { class: 'admin-input' });
        options.forEach(function (opt) {
            var o = QSDom.el('option', { value: opt, text: wordOf ? wordOf(opt) : opt });
            if (opt === selected) o.selected = true;
            sel.appendChild(o);
        });
        return sel;
    }

    /**
     * The key dialog's Retention field, opened on what a key holds ('session' for a new key, none for a key that has
     * none): none (—, the empty value: a save leaves the retention out), the presets, then Custom… (a duration: a whole
     * number and a unit, saved as 13mo). A key that holds another text (typed before, or sent through the API) has one
     * more option, that text as typed, chosen: a save keeps it, another choice replaces it. read() answers the value to
     * save ('' for none), or null when the duration's number is not a whole number from 1 to 9999.
     */
    function _renderRetentionField(held) {
        held = held || '';
        var duration = QSDuration.parse(held);
        // A preset first: 30d is a preset as well as a duration's form.
        var preset = RETENTION_PRESETS.indexOf(held) !== -1;
        var kept = held !== '' && !preset && !duration;
        var choice = held === '' || preset ? held : (duration ? '__custom__' : '__text__');
        var values = [''].concat(RETENTION_PRESETS, ['__custom__'], kept ? ['__text__'] : []);
        var select = _renderSelect(values, choice, function (value) {
            if (value === '') return QSPanelWords.t('storage.keyDialog.retentionNone');
            return value === '__text__' ? QSPanelWords.t('storage.keyDialog.retentionKept', { text: held }) : _retentionOptionWord(value);
        });
        var number = QSDom.el('input', {
            type: 'number', class: 'admin-input storage-retention-number', min: QSDuration.min, max: QSDuration.max, step: '1', inputmode: 'numeric',
            'aria-label': QSPanelWords.t('storage.keyDialog.retentionNumber'),
            value: duration ? String(duration.count) : '',
        });
        var unit = _renderSelect(QSDuration.units, duration ? duration.unit : 'd', QSDuration.unitName);
        unit.classList.add('storage-retention-unit');
        unit.setAttribute('aria-label', QSPanelWords.t('storage.keyDialog.retentionUnit'));
        var durationRow = QSDom.el('div', { class: 'storage-retention-duration' }, [number, unit]);
        function sync() {
            durationRow.style.display = select.value === '__custom__' ? '' : 'none';
        }
        select.addEventListener('change', sync);
        sync();
        var wrap = QSDom.el('div', { class: 'storage-retention' }, [select, durationRow]);
        return {
            group: _renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.retention')), wrap,
                _renderHint(QSPanelWords.t('storage.keyDialog.retentionHint'))),
            read: function () {
                if (select.value === '__text__') return held;
                if (select.value !== '__custom__') return select.value;
                return QSDuration.fromParts(number.value, unit.value) || null;
            },
        };
    }

    function _openModal(mode, item, prefill) {
        var isEdit = (mode === 'edit');
        // Declare-from-scan: the key name is fixed by usage, only used when the
        // scope couldn't be inferred (one-click declare needs a scope).
        var isDeclare = (!isEdit && prefill && prefill.id);
        var titleText = isEdit ? QSPanelWords.t('storage.keyDialog.titleEdit', { id: item.id })
            : (isDeclare ? QSPanelWords.t('storage.keyDialog.titleDeclare', { id: prefill.id })
                : QSPanelWords.t('storage.keyDialog.titleAdd'));
        var dialog = _renderModalShell(titleText);

        // id — shown behind the non-editable prefix chip, so the author reads
        // the WHOLE physical key as they type rather than discovering it in
        // devtools later.
        var idInput = QSDom.el('input', {
            type: 'text', class: 'admin-input storage-keyfield__input', autocomplete: 'off',
            placeholder: QSPanelWords.t('storage.keyDialog.keyPlaceholder'),
            value: isEdit ? item.id : (isDeclare ? prefill.id : ''),
        });
        if (isDeclare) idInput.readOnly = true;
        var keyPrefixChip = _renderKeyPrefixChip();
        var keyField = QSDom.el('div', { class: 'storage-keyfield' }, [keyPrefixChip, idInput]);
        var keyHint = _renderHint('');
        dialog.appendChild(_renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.keyName'), true), keyField, keyHint));

        // scope
        var scopeSelect = _renderSelect(state.scopes, isEdit ? item.scope : ((isDeclare && prefill.scope) ? prefill.scope : 'localStorage'));
        dialog.appendChild(_renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.scope'), true), scopeSelect));

        // The chip follows the SCOPE: qs.js prefixes localStorage and
        // sessionStorage, and does not write cookies at all. Showing
        // "qsp_<project>_" in front of a cookie name would be a plain lie about
        // what lands in the browser — the one thing this chip exists to prevent.
        function syncKeyPrefix() {
            var prefixed = (scopeSelect.value === 'localStorage' || scopeSelect.value === 'sessionStorage');
            keyPrefixChip.hidden = !prefixed;
            keyHint.textContent = _keyHintText(isDeclare, prefixed);
        }
        scopeSelect.addEventListener('change', syncKeyPrefix);
        syncKeyPrefix();

        // category
        var categorySelect = _renderSelect(state.categories, isEdit ? item.category : 'functional', _categoryWord);
        dialog.appendChild(_renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.category'), true), categorySelect,
            _renderHint(QSPanelWords.t('storage.keyDialog.categoryHint'))));

        // retention (none, a preset, a duration, or the text a key already holds): a new key starts on Session, an
        // edited key on what it holds, none included (a save of none writes none)
        var retention = _renderRetentionField(isEdit ? (item.retention || '') : 'session');
        dialog.appendChild(retention.group);

        // description — each language's own word (translate/, keyed; edits are live). One language shows at a
        // time, the page's; what was typed in another is kept until Save, which writes the languages edited.
        var description = _renderDescriptionField(isEdit ? item.id : null, isEdit ? 'editStorageItem' : 'addStorageItem');
        dialog.appendChild(description.group);

        // cookie-only conditional fields
        var cookieWrap = QSDom.el('div', { class: 'storage-cookie-fields' });
        var heldSetter = (isEdit && item.setBy) || '';
        var setterChoices = ['', 'site'].concat(_setterOptions().map(function (entry) { return entry.value; }));
        if (setterChoices.indexOf(heldSetter) === -1) setterChoices.push(heldSetter);
        var setterSelect = _renderSelect(setterChoices, heldSetter, _setterWord);
        var setterLabel = _renderLabel(QSPanelWords.t('storage.keyDialog.setBy'));
        setterSelect.id = 'storage-cookie-setter';
        setterLabel.htmlFor = setterSelect.id;
        cookieWrap.appendChild(_renderGroup(setterLabel, setterSelect));
        var domainInput = QSDom.el('input', { type: 'text', class: 'admin-input', placeholder: QSPanelWords.t('storage.keyDialog.cookieDomainPlaceholder'), value: (isEdit && item.domain) || '' });
        var pathInput = QSDom.el('input', { type: 'text', class: 'admin-input', placeholder: '/', value: (isEdit && item.path) || '' });
        var sameSiteSelect = _renderSelect(SAMESITE_OPTIONS, (isEdit && item.sameSite) || 'Lax');
        var secureLabel = QSDom.el('label', { class: 'storage-cookie-secure' });
        var secureCb = QSDom.el('input', { type: 'checkbox' });
        if (isEdit && item.secure) secureCb.checked = true;
        secureLabel.appendChild(secureCb);
        secureLabel.appendChild(document.createTextNode(' ' + QSPanelWords.t('storage.keyDialog.cookieSecure')));
        cookieWrap.appendChild(_renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.cookieDomain')), domainInput));
        cookieWrap.appendChild(_renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.cookiePath')), pathInput));
        cookieWrap.appendChild(_renderGroup(_renderLabel(QSPanelWords.t('storage.keyDialog.cookieSameSite')), sameSiteSelect));
        cookieWrap.appendChild(_renderGroup(null, secureLabel));
        function syncCookieFields() {
            cookieWrap.style.display = (scopeSelect.value === 'cookie') ? '' : 'none';
        }
        syncCookieFields();
        scopeSelect.addEventListener('change', syncCookieFields);
        dialog.appendChild(cookieWrap);

        // The error sits in the dialog's flow, above the buttons, never in their sticky row: it covers no field.
        var errBox = _renderModalError();
        dialog.appendChild(errBox.el);

        // Actions
        var actionsRow = QSDom.el('div', { class: 'storage-modal-actions' });
        actionsRow.appendChild(QSDom.el('button', { class: 'admin-btn admin-btn--ghost', type: 'button', text: QSPanelWords.t('common.cancel'), onclick: closeModal }));
        var saveBtn = QSDom.el('button', {
            class: 'admin-btn admin-btn--primary', type: 'button',
            text: isEdit ? QSPanelWords.t('storage.keyDialog.save') : QSPanelWords.t('storage.keyDialog.add'),
        });
        actionsRow.appendChild(saveBtn);
        dialog.appendChild(actionsRow);

        saveBtn.addEventListener('click', async function () {
            errBox.clear();
            var id = idInput.value.trim();
            if (id === '') { errBox.show(QSPanelWords.t('storage.keyDialog.keyRequired')); return; }
            if (/\s/.test(id)) { errBox.show(QSPanelWords.t('storage.keyDialog.keyNoSpaces')); return; }

            var body = {
                id: id,
                scope: scopeSelect.value,
                category: categorySelect.value,
            };
            var retained = retention.read();
            if (retained === null) { errBox.show(QSPanelWords.t('storage.keyDialog.retentionNumberInvalid')); return; }
            if (retained) body.retention = retained;

            // The description of each language edited, and only those: on an edit an emptied language
            // removes that language's word; a language not edited keeps its word.
            var descriptions = description.changes(isEdit);
            if (Object.keys(descriptions).length) body.description = descriptions;
            if (scopeSelect.value === 'cookie') {
                if (setterSelect.value) body.setBy = setterSelect.value;
                if (domainInput.value.trim()) body.domain = domainInput.value.trim();
                if (pathInput.value.trim()) body.path = pathInput.value.trim();
                body.secure = !!secureCb.checked;
                body.sameSite = sameSiteSelect.value;
            }
            if (isEdit) {
                body.id = item.id;
                if (id !== item.id) body.newId = id;
            }

            saveBtn.disabled = true;
            try {
                var r = await api(isEdit ? 'editStorageItem' : 'addStorageItem', 'POST', body);
                if (!r || !r.ok) {
                    errBox.show(_serverWords(r, QSPanelWords.t('common.saveFailed')));
                    saveBtn.disabled = false;
                    return;
                }
                closeModal();
                await refresh();
                // A renamed key's pencil is the one that took the edited one's place.
                var renamed = body.newId ? QSDom.byFocusKey('edit:' + body.newId) : null;
                if (renamed) renamed.focus();
                if (scan.data) await runScan();
            } catch (e) {
                errBox.show((e && e.message) || QSPanelWords.t('storage.errors.network'));
                saveBtn.disabled = false;
            }
        });
        _filterControls(dialog);
        _showModal(dialog);
    }

    /** A dialog's error line, in its flow: show() brings it into view above the sticky buttons. */
    function _renderModalError() {
        var el = QSDom.el('p', { class: 'storage-modal-error', role: 'alert', hidden: 'hidden' });
        return {
            el: el,
            show: function (text) {
                el.textContent = text;
                el.hidden = false;
                if (typeof el.scrollIntoView === 'function') el.scrollIntoView({ block: 'nearest' });
            },
            clear: function () { el.textContent = ''; el.hidden = true; },
        };
    }

    /**
     * The item dialog's description, one language at a time: the project's languages in a picker beside the field
     * (a project of two or more, a role that runs the dialog's command), which moves the page's language with it;
     * what was typed in a language is kept while another shows, until Save. changes(isEdit) answers {code: text}:
     * on an edit each language whose text differs from its word ('' removes it), on an add each language typed in.
     *
     * @param {?string} id       the item edited (null for a new one)
     * @param {string}  command  the dialog's command (its role mark)
     */
    function _renderDescriptionField(id, command) {
        var drafts = {};
        var shown = state.lang;
        var inputId = 'storage-desc-' + Date.now();
        var stored = function (code) { return id === null ? '' : storedDescription(id, code); };
        var awaits = _awaitsCookiePage(id);
        var input = QSDom.el('input', {
            type: 'text', class: 'admin-input storage-desc-row__input', autocomplete: 'off', id: inputId,
            placeholder: QSPanelWords.t('storage.languages.descriptionPlaceholder'),
        });
        var hint = _renderHint('');
        function showLanguage(code) {
            shown = code;
            var word = stored(code);
            input.disabled = word === null && !Object.prototype.hasOwnProperty.call(drafts, code);
            input.value = Object.prototype.hasOwnProperty.call(drafts, code) ? drafts[code] : (word || '');
            hint.textContent = word === null
                ? QSPanelWords.t('storage.languages.unread', { language: langName(code) })
                : awaits ? QSPanelWords.t('storage.languages.descriptionHintFirst') + (multilingual() ? ' ' + QSPanelWords.t('storage.languages.descriptionKept') : '')
                    : multilingual() ? QSPanelWords.t('storage.languages.descriptionHint') + ' ' + QSPanelWords.t('storage.languages.descriptionKept')
                        : QSPanelWords.t('storage.languages.descriptionHintOne');
        }
        input.addEventListener('input', function () { drafts[shown] = input.value; });
        var row = QSDom.el('div', { class: 'storage-desc-row' });
        if (multilingual() && window.QuickSiteAdmin && window.QuickSiteAdmin.canRun(command)) {
            var picker = _mark(_renderLanguageSelect(shown), command);
            picker.classList.add('storage-desc-row__lang');
            picker.setAttribute('aria-label', QSPanelWords.t('storage.languages.descriptionLanguage'));
            picker.title = QSPanelWords.t('storage.languages.descriptionLanguage');
            picker.addEventListener('change', function () {
                showLanguage(picker.value);
                setLanguage(picker.value);
            });
            row.appendChild(picker);
        }
        row.appendChild(input);
        var label = _renderLabel(QSPanelWords.t('storage.languages.descriptionLabel'));
        label.setAttribute('for', inputId);
        showLanguage(shown);
        return {
            group: _renderGroup(label, row, hint),
            changes: function (isEdit) {
                var out = {};
                Object.keys(drafts).forEach(function (code) {
                    var text = String(drafts[code]).trim();
                    var word = stored(code);
                    if (isEdit) {
                        if (word !== null && text !== String(word).trim()) out[code] = text;
                    } else if (text !== '') {
                        out[code] = text;
                    }
                });
                return out;
            },
        };
    }

    function openAddModal() { _openModal('add', null); }
    function openEditModal(item) { _openModal('edit', item); }

    // ====================================================================
    // Delete confirmation
    // ====================================================================

    /**
     * A key's delete, asked first in the panel's one confirm: the question names the key, the red button says the
     * verb, and a refusal stays in the dialog in the server's words. The list is drawn again before the dialog closes,
     * so the focus goes to the next key's bin.
     */
    async function openDeleteConfirm(item) {
        var deleted = await QuickSiteUtils.confirm(QSPanelWords.t('storage.dialogs.deleteKeyText'), {
            title: QSPanelWords.t('storage.dialogs.deleteKey', { id: item.id }),
            type: 'danger',
            confirmText: QSPanelWords.t('storage.dialogs.delete'),
            action: async function () {
                var r = await api('deleteStorageItem', 'DELETE', { id: item.id });
                if (!r || !r.ok) return { ok: false, message: _serverWords(r, QSPanelWords.t('storage.dialogs.deleteFailed')) };
                await refresh();
                return true;
            },
        });
        if (deleted && scan.data) await runScan();
    }

    // ====================================================================
    // Scan / reconcile
    // ====================================================================

    // A labelled group of location chips ("writes" / "reads" / "clears" + the
    // page/component/menu labels the scan engine returns). Null when empty.
    function _renderRefChips(label, list) {
        if (!list || !list.length) return null;
        var wrap = QSDom.el('span', { class: 'storage-refs' });
        wrap.appendChild(QSDom.el('span', { class: 'storage-refs__label', text: label }));
        list.forEach(function (loc) {
            wrap.appendChild(QSDom.el('span', { class: 'storage-loc', text: loc }));
        });
        return wrap;
    }

    // One row in a scan bucket. `opts.declare` adds the one-click Declare button
    // (incomplete bucket only).
    function _renderScanRow(row, opts) {
        var r = QSDom.el('div', { class: 'storage-scan-row' });

        var mainCol = QSDom.el('div', { class: 'storage-scan-row__main' });
        var head = QSDom.el('div', { class: 'storage-scan-row__head' });
        head.appendChild(QSDom.el('span', { class: 'storage-card__id', text: row.id }));
        var scope = row.inferredScope || row.scope;
        if (scope) head.appendChild(_renderPill(scope, 'scope'));
        if (row.category) head.appendChild(_renderPill(_categoryWord(row.category), 'cat-' + row.category));
        mainCol.appendChild(head);

        var refs = QSDom.el('div', { class: 'storage-scan-row__refs' });
        var w = _renderRefChips(QSPanelWords.t('storage.scan.writes'), row.writers);
        var c = _renderRefChips(QSPanelWords.t('storage.scan.clears'), row.clearers);
        var rd = _renderRefChips(QSPanelWords.t('storage.scan.reads'), row.readers);
        if (w) refs.appendChild(w);
        if (c) refs.appendChild(c);
        if (rd) refs.appendChild(rd);
        if (refs.childNodes.length) mainCol.appendChild(refs);
        r.appendChild(mainCol);

        if (opts && opts.declare) {
            var act = QSDom.el('div', { class: 'storage-scan-row__action' });
            var btn = _mark(QSDom.el('button', {
                class: 'admin-btn admin-btn--primary',
                type: 'button', text: QSPanelWords.t('storage.scan.declare'), 'data-focus-key': 'declare:' + row.id,
            }), 'addStorageItem');
            btn.addEventListener('click', function () { declareIncomplete(row, btn); });
            act.appendChild(btn);
            r.appendChild(act);
        }
        return r;
    }

    /** A bucket's head: its title (a counted word, the bucket's size in it) and what the bucket means. */
    function _renderScanSecHead(title, subtitle) {
        var head = QSDom.el('div', { class: 'storage-scan-sec__head' });
        head.appendChild(QSDom.el('h3', { class: 'storage-scan-sec__title', text: title }));
        if (subtitle) head.appendChild(QSDom.el('p', { class: 'storage-scan-sec__sub', text: subtitle }));
        return head;
    }

    // Incomplete = used-but-undeclared (the GDPR gap). Most prominent; always open.
    function _renderIncompleteSection(list) {
        var sec = QSDom.el('section', { class: 'storage-scan-sec storage-scan-sec--incomplete' });
        sec.appendChild(_renderScanSecHead(QSPanelWords.count('storage.scan.undeclared', list.length),
            QSPanelWords.t('storage.scan.undeclaredHint')));
        if (!list.length) {
            sec.appendChild(QSDom.el('div', { class: 'storage-scan__ok-note', text: QSPanelWords.t('storage.scan.allDeclared') }));
        } else {
            list.forEach(function (row) { sec.appendChild(_renderScanRow(row, { declare: true })); });
        }
        return sec;
    }

    // Dangling reads = read by a binding but never written. Not a GDPR item; a
    // likely-leftover flag. No Declare.
    function _renderDanglingSection(list) {
        var sec = QSDom.el('section', { class: 'storage-scan-sec' });
        sec.appendChild(_renderScanSecHead(QSPanelWords.count('storage.scan.dangling', list.length),
            QSPanelWords.t('storage.scan.danglingHint')));
        list.forEach(function (row) { sec.appendChild(_renderScanRow(row, null)); });
        return sec;
    }

    // OK / Orphan — collapsible, ignorable-by-default sections. `title` is the bucket's counted word.
    function _renderCollapsibleSection(key, title, list, subtitle) {
        var sec = QSDom.el('section', { class: 'storage-scan-sec storage-scan-sec--' + key });
        var toggle = QSDom.el('button', { class: 'storage-scan-sec__toggle', type: 'button' });
        var open = !!scan.expanded[key];
        toggle.appendChild(QSDom.el('span', { class: 'storage-scan-sec__chevron', text: open ? '▾' : '▸' }));
        toggle.appendChild(QSDom.el('span', { text: title }));
        toggle.addEventListener('click', function () {
            scan.expanded[key] = !scan.expanded[key];
            renderScanPanel();
        });
        sec.appendChild(toggle);
        if (open) {
            if (subtitle) sec.appendChild(QSDom.el('p', { class: 'storage-scan-sec__sub', text: subtitle }));
            if (!list.length) {
                sec.appendChild(QSDom.el('div', { class: 'storage-scan__empty-note', text: QSPanelWords.t('storage.scan.none') }));
            } else {
                list.forEach(function (row) { sec.appendChild(_renderScanRow(row, null)); });
            }
        }
        return sec;
    }

    function _renderScanHeader() {
        var h = QSDom.el('div', { class: 'storage-scan__header' });
        h.appendChild(QSDom.el('h2', { class: 'storage-scan__title', text: QSPanelWords.t('storage.scan.title') }));
        h.appendChild(QSControls.close(QSPanelWords.t('storage.scan.dismiss'), dismissScan));
        return h;
    }

    function dismissScan() {
        scan.data = null;
        scan.error = null;
        var root = document.getElementById('storage-scan-panel');
        if (root) { root.textContent = ''; root.hidden = true; }
    }

    function renderScanPanel() {
        var root = document.getElementById('storage-scan-panel');
        if (!root) return;
        var focusBack = root.contains(document.activeElement) ? QSDom.rememberFocus() : null;
        _drawScanPanel(root);
        if (focusBack) focusBack.restore();
    }

    function _drawScanPanel(root) {
        root.textContent = '';

        if (!scan.loading && !scan.error && !scan.data) {
            root.hidden = true;
            return;
        }
        root.hidden = false;
        root.appendChild(_renderScanHeader());

        if (scan.loading) {
            root.appendChild(QSDom.el('div', { class: 'storage-scan__loading', text: QSPanelWords.t('storage.scan.scanning') }));
            return;
        }
        if (scan.error) {
            root.appendChild(QSDom.el('div', { class: 'storage-scan__error', text: scan.error }));
            return;
        }

        var b = scan.data.buckets || {};
        root.appendChild(_renderIncompleteSection(b.incomplete || []));
        if ((b.dangling_read || []).length) {
            root.appendChild(_renderDanglingSection(b.dangling_read));
        }
        var ok = b.ok || [];
        var orphans = b.orphan || [];
        root.appendChild(_renderCollapsibleSection('ok', QSPanelWords.count('storage.scan.ok', ok.length), ok,
            QSPanelWords.t('storage.scan.okHint')));
        root.appendChild(_renderCollapsibleSection('orphan', QSPanelWords.count('storage.scan.orphans', orphans.length), orphans,
            QSPanelWords.t('storage.scan.orphansHint')));
        _filterControls(root);
    }

    async function runScan() {
        scan.loading = true;
        scan.error = null;
        renderScanPanel();
        try {
            var r = await api('scanStorageUsage', 'GET');
            if (!r || !r.ok) {
                // A refused scan says so: it never reads as a scan that found every key declared.
                scan.error = _serverWords(r, QSPanelWords.t('storage.scan.failed'));
            } else {
                var payload = (r.data && (r.data.data || r.data)) || {};
                scan.data = (payload && payload.buckets)
                    ? payload
                    : { buckets: { ok: [], incomplete: [], dangling_read: [], orphan: [] }, counts: {} };
            }
        } catch (e) {
            console.warn('[storage] scan failed:', e);
            scan.error = (e && e.message) || QSPanelWords.t('storage.scan.failed');
        } finally {
            scan.loading = false;
        }
        renderScanPanel();
    }

    // One-click Declare for an incomplete key (safe defaults: inferred scope +
    // category 'functional'; refine later on the list). When the scope couldn't
    // be inferred, fall back to the prefilled add modal since scope is required.
    async function declareIncomplete(row, btn) {
        if (!row.inferredScope) {
            _openModal('add', null, { id: row.id });
            return;
        }
        if (btn) { btn.disabled = true; btn.textContent = QSPanelWords.t('storage.scan.declaring'); }
        try {
            var r = await api('addStorageItem', 'POST', {
                id: row.id,
                scope: row.inferredScope,
                category: 'functional',
            });
            if (!r || !r.ok) {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = QSPanelWords.t('storage.scan.declare');
                    var msg = (r && r.data && r.data.message) || QSPanelWords.t('storage.scan.declareFailed');
                    var err = QSDom.el('span', { class: 'storage-scan-row__err', text: msg });
                    if (btn.parentNode) btn.parentNode.appendChild(err);
                }
                return;
            }
            await refresh();
            await runScan();
        } catch (e) {
            console.warn('[storage] declare failed:', e);
            if (btn) { btn.disabled = false; btn.textContent = QSPanelWords.t('storage.scan.declare'); }
        }
    }

    // ====================================================================
    // Generate consent layer
    // ====================================================================

    function _declaredNonEssentialCategories() {
        var set = {};
        state.items.forEach(function (it) {
            var c = it.category || 'functional';
            if (c !== 'essential') set[c] = true;
        });
        return Object.keys(set);
    }

    async function openGenerateConsentModal() {
        var dialog = _renderModalShell(QSPanelWords.t('storage.consent.title'));
        // All body content lives in one container drawn again from a fresh status after
        // Generate / Update, so the dialog always says what is true (Generate becomes
        // Update once the layer exists; the Cookies page it names).
        var content = QSDom.el('div', {});
        dialog.appendChild(content);
        content.appendChild(QSDom.el('p', { class: 'admin-hint', text: QSPanelWords.t('storage.consent.loading') }));
        _showModal(dialog);
        await _refreshConsentContent(content, '');
    }

    // Re-fetch consent status and (re)render the modal body, optionally showing
    // a success message at the top.
    async function _refreshConsentContent(content, message) {
        var status = {};
        try {
            var s = await api('getConsentStatus', 'GET');
            status = (s && s.data && (s.data.data || s.data)) || {};
        } catch (e) { /* treat as fresh */ }
        if (!content.isConnected) return; // modal closed during the fetch
        var dialog = content.closest('.storage-modal-dialog');
        _renderConsentContent(content, status, message);
        // The content drawn again under the focus: it goes to its first control.
        if (dialog && !dialog.contains(document.activeElement)) {
            var first = QuickSiteUtils.focusables(content)[0];
            if (first) first.focus();
        }
    }

    /**
     * A site that declares no non-essential key: the warning, its limit and the offer. `box` is the
     * tick box, which the caller reads when it generates.
     */
    function _renderEssentialBannerOffer(box) {
        var offer = QSDom.el('div', { class: 'admin-alert admin-alert--warning storage-consent-offer' });
        offer.appendChild(QSDom.el('p', { text: QSPanelWords.t('storage.consent.essentialOnly') }));
        offer.appendChild(QSDom.el('p', { text: QSPanelWords.t('storage.consent.essentialOnlyLimit') }));
        var label = QSDom.el('label', { class: 'storage-consent-check' });
        label.appendChild(box);
        label.appendChild(document.createTextNode(' ' + QSPanelWords.t('storage.consent.essentialBanner')));
        offer.appendChild(label);
        return offer;
    }

    /** A command's answer data, or {} when it holds none. */
    function _payload(r) {
        return (r && r.data && (r.data.data || r.data)) || {};
    }

    /** The languages a generation wrote words in (its languagesSeeded: {code: count}). */
    function _seededLanguages(d) {
        return d && d.languagesSeeded && typeof d.languagesSeeded === 'object' ? Object.keys(d.languagesSeeded) : [];
    }

    /** The Cookies page's route while its page exists ('/cookies'), else '': a recorded route whose page is gone is none. */
    function _cookiePageRoute(status) {
        return status && status.policyRoute && status.policyRouteExists ? String(status.policyRoute) : '';
    }

    /** A route as the generator takes it: no slash at either end. */
    function _routeArgument(route) {
        return String(route || '').trim().replace(/^\/+|\/+$/g, '');
    }

    /** A sentence holding a route: one word cut at {route}, the route drawn in a <code>, in a <p> of `cls`. */
    function _renderRouteSentence(cls, path, route) {
        var code = QSDom.el('code', { class: 'storage-policy__route', text: route });
        return QSDom.el('p', { class: cls }, QSPanelWords.parts(path, { route: code }));
    }

    /**
     * The Consent layer dialog names the Cookies page its banner links to, or says there is none and that the banner
     * then shows no link. The page itself is generated in the Cookies page section, never by this dialog.
     */
    function _renderConsentPageLine(status) {
        var route = _cookiePageRoute(status);
        if (!route) return _renderHint(QSPanelWords.t('storage.consent.noCookiePage'));
        return _renderRouteSentence('admin-hint', 'storage.consent.cookiePageLinked', route);
    }

    function _renderConsentContent(content, status, message) {
        content.textContent = '';

        var cats = _declaredNonEssentialCategories();
        content.appendChild(_renderHint(QSPanelWords.t('storage.consent.generateHint')));
        var essentialBannerBox = null;
        if (cats.length) {
            content.appendChild(QSDom.el('p', {
                class: 'admin-hint',
                text: QSPanelWords.t('storage.consent.popupRows', { categories: QSPanelWords.list(cats.map(_categoryWord), 'unit') }),
            }));
        } else {
            essentialBannerBox = QSDom.el('input', { type: 'checkbox' });
            essentialBannerBox.checked = !!(status && status.essentialBanner);
            content.appendChild(_renderEssentialBannerOffer(essentialBannerBox));
        }

        content.appendChild(_renderConsentPageLine(status));

        // The banner shows once the layer is on and the site asks its visitors anything.
        var bannerShows = !!(status && status.enabled && status.asks !== false);

        // Asking every visitor again (the stored version bumped) is offered while the banner shows; a
        // change to a category's keys asks again for that category by itself.
        var askAgainCb = null;
        if (bannerShows) {
            askAgainCb = QSDom.el('input', { type: 'checkbox' });
            var askAgainLabel = QSDom.el('label', { class: 'storage-consent-check' });
            askAgainLabel.appendChild(askAgainCb);
            askAgainLabel.appendChild(document.createTextNode(' ' + QSPanelWords.t('storage.consent.askAgain')));
            content.appendChild(_renderGroup(null, askAgainLabel, _renderHint(QSPanelWords.t('storage.consent.askAgainHint'))));
        }

        var resultBox = QSDom.el('div', { class: 'storage-modal-actions__error' });
        resultBox.style.color = 'var(--admin-success)';
        if (message) { resultBox.textContent = message; } else { resultBox.hidden = true; }
        content.appendChild(resultBox);
        var errBox = QSDom.el('div', { class: 'storage-modal-actions__error' });
        errBox.hidden = true;
        content.appendChild(errBox);

        // Generate until the banner and the popup exist, Update after.
        var layerExists = !!(status && status.generated);
        var actions = QSDom.el('div', { class: 'storage-modal-actions' });
        var genBtn = _mark(QSDom.el('button', {
            class: 'admin-btn admin-btn--primary', type: 'button',
            text: layerExists ? QSPanelWords.t('storage.consent.update') : QSPanelWords.t('storage.consent.generate'),
        }), 'generateConsentLayer');
        actions.appendChild(genBtn);
        content.appendChild(actions);
        _filterControls(content);

        genBtn.addEventListener('click', function () {
            _runConsentGenerate({
                isUpdate: layerExists,
                askAgain: !!(askAgainCb && askAgainCb.checked),
                essentialBanner: essentialBannerBox ? essentialBannerBox.checked : null,
                content: content, genBtn: genBtn, resultBox: resultBox, errBox: errBox,
            });
        });
    }

    /**
     * The consent layer generated: generateConsentLayer alone. It writes the Cookies page's blocks again when the page
     * holds them (policyRefreshed), so the result says so; the dialog is drawn again from a fresh status, and the
     * page's list (what QuickSite itself keeps follows the layer) and its Cookies page section are read again.
     */
    async function _runConsentGenerate(opts) {
        var genBtn = opts.genBtn, resultBox = opts.resultBox, errBox = opts.errBox;
        errBox.hidden = true; errBox.textContent = '';
        resultBox.hidden = true;
        genBtn.disabled = true;
        try {
            // The author's answer goes only when the offer was on screen: absent keeps what is stored.
            var layerBody = {};
            if (opts.askAgain) layerBody.askAgain = true;
            if (opts.essentialBanner !== null) layerBody.essentialBanner = opts.essentialBanner;
            var r = await api('generateConsentLayer', 'POST', layerBody);
            if (!r || !r.ok) {
                errBox.hidden = false;
                errBox.textContent = _serverWords(r, QSPanelWords.t('storage.consent.generateFailed'));
                genBtn.disabled = false;
                return;
            }
            var d = _payload(r);
            var langs = _seededLanguages(d);

            // The outcome, one word per sentence that applies, the sentences in a row.
            var sentences = [opts.isUpdate
                ? QSPanelWords.t('storage.consent.layerUpdated')
                : QSPanelWords.t('storage.consent.layerGenerated')];
            if (langs.length) sentences.push(QSPanelWords.t('storage.consent.seeded', { languages: QSPanelWords.list(langs, 'unit') }));
            if (d.askedAgain) sentences.push(QSPanelWords.t('storage.consent.askedAgain'));
            if (d.policyRefreshed) sentences.push(QSPanelWords.t('storage.consent.cookiePageRefreshed'));
            sentences.push(d.asks === false
                ? QSPanelWords.t('storage.consent.noBanner')
                : QSPanelWords.t('storage.consent.previewBanner'));
            var msg = sentences.join(' ');
            QuickSiteUtils.showToast(msg, 'success');
            await Promise.all([_refreshConsentContent(opts.content, msg), refresh()]);
        } catch (e) {
            errBox.hidden = false;
            errBox.textContent = (e && e.message) || QSPanelWords.t('storage.errors.network');
            genBtn.disabled = false;
        }
    }

    // ====================================================================
    // The Cookies page
    // ====================================================================

    /** Read the consent status and draw the section; `result` is what the last action said ({text, note}), or null. */
    async function refreshCookiePage(result, focusKey) {
        var status = null;
        try {
            var r = await api('getConsentStatus', 'GET');
            if (r && r.ok) status = _payload(r);
        } catch (e) {
            console.warn('[storage] consent status failed:', e);
        }
        cookiePage.status = status;
        cookiePage.result = result || null;
        renderCookiePage(focusKey);
    }

    /**
     * Draw the section. A redraw under the focus gives it to the control that took its place (Generate becomes
     * Update); after an action that left the focus on nothing, it goes to the control `focusKey` names.
     */
    function renderCookiePage(focusKey) {
        var host = document.getElementById('storage-cookie-page');
        if (!host) return;
        var focusBack = host.contains(document.activeElement) ? QSDom.rememberFocus() : null;
        host.textContent = '';
        host.appendChild(_renderCookiePageSection(cookiePage.status, cookiePage.result));
        _filterControls(host);
        if (focusBack && focusBack.restore()) return;
        var active = document.activeElement;
        if (focusKey && (!active || active === document.body)) {
            var target = QSDom.byFocusKey(focusKey);
            if (target) target.focus();
        }
    }

    /**
     * The page no longer matches the settings: a warning box right above the buttons, said to a screen reader when it
     * appears, its sign only seen. Its second sentence names Update, so it shows where Update does.
     */
    function _renderCookiePageStale() {
        return QSDom.el('div', { class: 'admin-alert admin-alert--warning admin-alert--icon admin-alert--stale storage-policy__stale', role: 'status' }, [
            QSDom.el('span', { class: 'admin-alert__icon', 'aria-hidden': 'true', text: '⚠' }),
            QSDom.el('div', { class: 'admin-alert__body' }, [
                QSDom.el('p', {}, [QSDom.el('strong', { text: QSPanelWords.t('storage.cookiePage.stale') })]),
                _mark(QSDom.el('p', { text: QSPanelWords.t('storage.cookiePage.staleAction') }), 'generateCookiePolicy'),
            ]),
        ]);
    }

    /**
     * The Cookies page section: the route (a field while there is no page, prefilled `cookies`; once there is one, the
     * route it was generated at, so a typo cannot make a second page), the box Rebuild the whole page, the warning,
     * the box saying the page no longer matches the settings, Generate or Update and Delete, what a regeneration
     * keeps, and what the last action said. A status that could not be read offers nothing.
     */
    function _renderCookiePageSection(s, result) {
        var sec = QSDom.el('section', { class: 'storage-policy', 'aria-labelledby': 'storage-cookie-page-title' });
        sec.appendChild(QSDom.el('h2', { class: 'storage-policy__title', id: 'storage-cookie-page-title', text: QSPanelWords.t('storage.cookiePage.title') }));
        sec.appendChild(QSDom.el('p', { class: 'admin-hint storage-policy__intro', text: QSPanelWords.t('storage.cookiePage.intro') }));
        if (!s) {
            sec.appendChild(QSDom.el('p', { class: 'storage-policy__error', role: 'alert', text: QSPanelWords.t('storage.cookiePage.readFailed') }));
            return sec;
        }

        var route = _cookiePageRoute(s);
        var routeInput = null;
        if (route) {
            sec.appendChild(_renderRouteSentence('storage-policy__generated', 'storage.cookiePage.generatedAt', route));
            sec.appendChild(_mark(_renderHint(QSPanelWords.t('storage.cookiePage.moveHint')), 'deleteCookiePolicy,generateCookiePolicy'));
        } else {
            // A route recorded whose page is gone is offered again, and said.
            var recorded = s.policyRoute ? _routeArgument(s.policyRoute) : '';
            routeInput = QSDom.el('input', {
                type: 'text', class: 'admin-input storage-policy__route-input', id: 'storage-cookie-page-route', autocomplete: 'off',
                placeholder: QSPanelWords.t('storage.cookiePage.routePlaceholder'), value: recorded || 'cookies',
            });
            var label = QSDom.el('label', { class: 'admin-label', for: 'storage-cookie-page-route', text: QSPanelWords.t('storage.cookiePage.route') });
            sec.appendChild(_mark(_renderGroup(label, routeInput,
                recorded ? _renderHint(QSPanelWords.t('storage.cookiePage.staleRoute', { route: recorded })) : null), 'generateCookiePolicy'));
        }

        var rebuildBox = QSDom.el('input', { type: 'checkbox' });
        sec.appendChild(_mark(QSDom.el('label', { class: 'storage-consent-check storage-policy__rebuild' },
            [rebuildBox, ' ' + QSPanelWords.t('storage.cookiePage.rebuild')]), 'generateCookiePolicy'));
        sec.appendChild(_mark(QSDom.el('div', {
            class: 'admin-alert admin-alert--warning storage-policy__warning', text: QSPanelWords.t('storage.cookiePage.warning'),
        }), 'generateCookiePolicy'));
        if (route && s.policyStale === true) sec.appendChild(_renderCookiePageStale());

        var actions = QSDom.el('div', { class: 'storage-policy__actions' });
        var genBtn = _mark(QSDom.el('button', {
            class: 'admin-btn admin-btn--primary', type: 'button', 'data-focus-key': 'cookie-page:generate',
            text: route ? QSPanelWords.t('storage.cookiePage.update') : QSPanelWords.t('storage.cookiePage.generate'),
        }), 'generateCookiePolicy');
        actions.appendChild(genBtn);
        var delBtn = null;
        if (route) {
            delBtn = _mark(QSDom.el('button', {
                class: 'admin-btn admin-btn--danger', type: 'button', 'data-focus-key': 'cookie-page:delete',
                text: QSPanelWords.t('storage.cookiePage.delete'),
            }), 'deleteCookiePolicy');
            actions.appendChild(delBtn);
        }
        sec.appendChild(actions);
        if (route) sec.appendChild(_mark(_renderHint(QSPanelWords.t('storage.cookiePage.updateHint')), 'generateCookiePolicy'));

        if (result) {
            sec.appendChild(QSDom.el('p', { class: 'storage-policy__result', text: result.text }));
            if (result.note) sec.appendChild(QSDom.el('p', { class: 'storage-policy__notice', text: result.note }));
        }
        var error = QSDom.el('p', { class: 'storage-policy__error', role: 'alert', hidden: 'hidden' });
        sec.appendChild(error);

        var ui = {
            busy: function (on) {
                genBtn.disabled = on;
                rebuildBox.disabled = on;
                if (delBtn) delBtn.disabled = on;
                if (routeInput) routeInput.disabled = on;
            },
            error: function (text) { error.textContent = text; error.hidden = false; },
            clear: function () { error.textContent = ''; error.hidden = true; },
        };
        genBtn.addEventListener('click', function () {
            ui.clear();
            var arg = _routeArgument(route || (routeInput && routeInput.value));
            if (!arg) {
                ui.error(QSPanelWords.t('storage.cookiePage.routeRequired'));
                if (routeInput) routeInput.focus();
                return;
            }
            onGenerateCookiePage(arg, rebuildBox.checked, ui);
        });
        if (delBtn) delBtn.addEventListener('click', function () { ui.clear(); onDeleteCookiePage(s); });
        return sec;
    }

    /**
     * What a generation did, as the section says it: the page written, its blocks written into a page that existed,
     * or the page rebuilt; the languages its words were written in, and those that failed; and, for a page an earlier
     * generation wrote whole (its older parts stay beside the blocks), that ticking Rebuild once makes it the generator's.
     */
    function _cookiePageResult(d) {
        var route = d.route || '';
        var sentences = [d.rebuilt ? QSPanelWords.t('storage.cookiePage.rebuilt', { route: route })
            : d.overwritten ? QSPanelWords.t('storage.cookiePage.blocksWritten', { route: route })
                : QSPanelWords.t('storage.cookiePage.written', { route: route })];
        var langs = _seededLanguages(d);
        if (langs.length) sentences.push(QSPanelWords.t('storage.consent.seeded', { languages: QSPanelWords.list(langs, 'unit') }));
        var failed = Array.isArray(d.languagesFailed) ? d.languagesFailed : [];
        if (failed.length) sentences.push(QSPanelWords.t('storage.cookiePage.seedFailed', { languages: QSPanelWords.list(failed, 'unit') }));
        return {
            text: sentences.join(' '),
            note: d.olderPage && !d.rebuilt ? QSPanelWords.t('storage.cookiePage.olderPage') : '',
            warning: failed.length > 0,
        };
    }

    /**
     * Generate or update the Cookies page: generateCookiePolicy, and nothing else, first without overwrite. A route
     * that does not exist is written whole with no question, Rebuild ticked or not. A route that exists answers 409
     * route.exists when its page would change in a way the author has not accepted: with Rebuild ticked (`rebuild`
     * in the answer), asked once that the whole page is written anew and the author's parts dropped; without it (the
     * page holds none of the blocks), asked that the blocks be added to it. Either is sent again with overwrite. The
     * section is then read again and says what was done.
     */
    async function onGenerateCookiePage(route, rebuild, ui) {
        var shown = '/' + route;
        ui.busy(true);
        try {
            var r = await api('generateCookiePolicy', 'POST', rebuild ? { route: route, rebuild: true } : { route: route });
            var d = _payload(r);
            if (r && !r.ok && d.needsConfirm) {
                // The question is asked with the section's controls free, so Cancel gives the focus back to Generate.
                ui.busy(false);
                var params = { route: d.route || shown };
                var accepted = await QuickSiteUtils.confirm(d.rebuild
                    ? QSPanelWords.t('storage.cookiePage.rebuildText') : QSPanelWords.t('storage.cookiePage.addBlocksText'), {
                    title: d.rebuild
                        ? QSPanelWords.t('storage.cookiePage.rebuildTitle', params) : QSPanelWords.t('storage.cookiePage.addBlocksTitle', params),
                    type: d.rebuild ? 'danger' : 'warning',
                    confirmText: d.rebuild
                        ? QSPanelWords.t('storage.cookiePage.rebuildConfirm') : QSPanelWords.t('storage.cookiePage.addBlocks'),
                });
                if (!accepted) return;
                ui.busy(true);
                r = await api('generateCookiePolicy', 'POST', d.rebuild
                    ? { route: route, overwrite: true, rebuild: true } : { route: route, overwrite: true });
                d = _payload(r);
            }
            if (!r || !r.ok) {
                ui.busy(false);
                ui.error(_serverWords(r, QSPanelWords.t('storage.cookiePage.generateFailed')));
                return;
            }
            var result = _cookiePageResult(d);
            QuickSiteUtils.showToast(result.text, result.warning ? 'warning' : 'success');
            await refreshCookiePage(result, 'cookie-page:generate');
        } catch (e) {
            ui.busy(false);
            ui.error((e && e.message) || QSPanelWords.t('storage.errors.network'));
        }
    }

    /**
     * What a delete did, as the section says it: the route and its page deleted, or the blocks removed with the
     * author's page and its route kept (pageKept), or a route already gone forgotten; then, where a banner shows,
     * that it no longer links to the page (the command takes its link out either way).
     */
    function _cookiePageDeleted(d, route, bannerShows) {
        var sentences = [d.routeDeleted ? QSPanelWords.t('storage.cookiePage.deleted')
            : d.pageKept ? QSPanelWords.t('storage.cookiePage.blocksRemoved', { route: d.route || route })
                : QSPanelWords.t('storage.cookiePage.forgotten')];
        if (bannerShows) sentences.push(QSPanelWords.t('storage.cookiePage.bannerUnlinked'));
        return sentences.join(' ');
    }

    /**
     * Delete the Cookies page, asked first in the panel's one confirm, the question naming the case: a page holding
     * the author's own parts beside the blocks (policyOwnParts) keeps them and its route, the blocks alone leave;
     * any other page goes with its route. A refusal stays in the dialog in the server's words. The section is drawn
     * again before the dialog closes, so the focus goes to Generate (the route is forgotten either way).
     */
    async function onDeleteCookiePage(s) {
        var bannerShows = !!(s.enabled && s.asks !== false);
        var keepsPage = s.policyOwnParts === true;
        await QuickSiteUtils.confirm(keepsPage
            ? QSPanelWords.t('storage.cookiePage.deleteBlocksText', { route: s.policyRoute })
            : QSPanelWords.t('storage.cookiePage.deleteText'), {
            title: QSPanelWords.t('storage.cookiePage.deleteTitle', { route: s.policyRoute }),
            type: 'danger',
            confirmText: QSPanelWords.t('storage.dialogs.delete'),
            returnFocus: function () { return QSDom.byFocusKey('cookie-page:generate'); },
            action: async function () {
                var r = await api('deleteCookiePolicy', 'DELETE', {});
                if (!r || !r.ok) return { ok: false, message: _serverWords(r, QSPanelWords.t('storage.cookiePage.deleteFailed')) };
                var text = _cookiePageDeleted(_payload(r), s.policyRoute, bannerShows);
                await refreshCookiePage({ text: text, note: '' }, null);
                QuickSiteUtils.showToast(text, 'success');
                return true;
            },
        });
    }

    // ====================================================================
    // Init
    // ====================================================================

    function init() {
        var addBtn = document.getElementById('btn-add-storage-item');
        if (addBtn) addBtn.addEventListener('click', openAddModal);
        var refreshBtn = document.getElementById('btn-refresh-storage');
        if (refreshBtn) refreshBtn.addEventListener('click', refresh);
        var scanBtn = document.getElementById('btn-scan-storage');
        if (scanBtn) scanBtn.addEventListener('click', runScan);
        var genConsentBtn = document.getElementById('btn-generate-consent');
        if (genConsentBtn) genConsentBtn.addEventListener('click', openGenerateConsentModal);
        refresh();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
