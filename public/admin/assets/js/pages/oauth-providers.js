/**
 * OAuth providers admin page — the providers the installation offers, and this project's keys.
 *
 * Calls listOAuthProviders / setOAuthCredentials via QuickSiteAdmin.apiRequest.
 *
 * The providers come from a file the installation's operator edits; this page only lists them.
 * For each one it shows a how-to (the provider's console, the callback addresses to register,
 * a note on the provider's own rules) and the project's two key sets:
 *   preview  the keys the sign-in uses on this installation;
 *   build    the keys a build carries to the deployed site — present in the list answer only for
 *            the project's owner and admin, so only they see this form.
 * A secret is never shown, only whether one is stored. The two forms are the panel's own for a
 * project's keys (QSProjectKeys, js/core/project-keys.js), which the APIs page draws too.
 *
 * Styling lives in public/admin/assets/css/oauth-admin.css; its words are the oauthProviders section
 * the page hands, read through t() below. Built with createElement + textContent + named _render* helpers.
 */
(function () {
    'use strict';

    const state = { providers: [], canManage: false, failed: false, unreadable: null };

    const ICON_CHECK = 'M5 12l5 5L20 7';
    const ICON_WARN  = 'M12 9v4M12 17h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z';
    const ICON_COPY  = 'M9 9h11v11H9zM5 15H4V4h11v1';
    const ICON_LINK  = 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6M15 3h6v6M10 14L21 3';

    function api(cmd, method, body) {
        const adminApi = window.QuickSiteAdmin;
        if (!adminApi || typeof adminApi.apiRequest !== 'function') {
            return Promise.reject(new Error(QSPanelWords.t('common.adminUnavailable')));
        }
        return adminApi.apiRequest(cmd, method, body);
    }

    /** A word of this page (oauthProviders), its {name} parts filled. */
    function t(name, params) { return QSPanelWords.t('oauthProviders.' + name, params); }

    function _renderPill(text, kind, iconD) {
        const p = QSDom.el('span', { class: 'oauth-pill oauth-pill--' + kind });
        if (iconD) p.appendChild(QSDom.svgIcon(iconD, 11));
        p.appendChild(document.createTextNode(text));
        return p;
    }

    function _renderKeyPill(label, set) {
        if (set && set.secret_set === null) return _renderPill(label + ' · ' + t('statusUnknown'), 'warning', ICON_WARN);
        const ok = !!(set && set.secret_set);
        return _renderPill(label + ' · ' + (ok ? t('statusSet') : t('statusMissing')), ok ? 'success' : 'danger', ok ? ICON_CHECK : ICON_WARN);
    }

    function _renderRoutesPill(setup) {
        if (setup.fully_set_up) return _renderPill(t('routesReady'), 'success', ICON_CHECK);
        if (setup.start_route_exists || setup.callback_route_exists) return _renderPill(t('routesPartial'), 'warning');
        return _renderPill(t('routesNone'), 'neutral');
    }

    function _renderHead(p) {
        const pills = QSDom.el('div', { class: 'oauth-provider-card__pills' }, [
            QSDom.el('span', { class: 'oauth-provider-card__name', text: p.name }),
            QSDom.el('span', { class: 'oauth-provider-card__id', text: p.id }),
        ]);
        pills.appendChild(_renderKeyPill(t('keysPreview'), p.credentials && p.credentials.preview));
        if (p.credentials && p.credentials.build) {
            pills.appendChild(_renderKeyPill(t('keysBuild'), p.credentials.build));
        }
        pills.appendChild(_renderRoutesPill(p.setup || {}));
        if (p.resolver_count > 0) {
            pills.appendChild(_renderPill(QSPanelWords.count('oauthProviders.usedBy', p.resolver_count), 'warning'));
        }
        return pills;
    }

    /** An address to register in a console, with a button that copies it. */
    function _renderAddress(text) {
        const copyBtn = QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--ghost oauth-address__copy',
            'aria-label': QSPanelWords.t('common.copy'),
            title: QSPanelWords.t('common.copy'),
            onclick: function () {
                const utils = window.QuickSiteUtils;
                if (utils && typeof utils.copyToClipboard === 'function') utils.copyToClipboard(text, t('copied'));
            },
        });
        copyBtn.appendChild(QSDom.svgIcon(ICON_COPY, 14));
        return QSDom.el('div', { class: 'oauth-address' }, [
            QSDom.el('code', { class: 'oauth-address__value', text: text }),
            copyBtn,
        ]);
    }

    /** The provider's console link, when the list gives a web address for it. */
    function _renderConsoleLink(p) {
        const url = typeof p.console_url === 'string' ? p.console_url : '';
        if (!/^https?:\/\//i.test(url)) return null;
        const a = QSDom.el('a', {
            class: 'oauth-howto__console',
            href: url,
            target: '_blank',
            rel: 'noopener noreferrer',
        });
        a.appendChild(QSDom.svgIcon(ICON_LINK, 12));
        a.appendChild(document.createTextNode(' ' + t('howStep1Link', { provider: p.name })));
        return a;
    }

    function _renderHowTo(p) {
        const callback = p.callback || {};
        const steps = QSDom.el('ol', { class: 'oauth-howto__steps' }, [
            QSDom.el('li', null, [t('howStep1'), ' ', _renderConsoleLink(p)]),
            QSDom.el('li', null, [t('howStep2'), _renderAddress(callback.preview_url || '')]),
            QSDom.el('li', null, [t('howStep3'), _renderAddress(t('howStep3Example', { path: callback.path || '' }))]),
            QSDom.el('li', null, [t('howStep4')]),
        ]);
        const details = QSDom.el('details', { class: 'oauth-howto' }, [
            QSDom.el('summary', { class: 'oauth-howto__summary', text: t('howTo') }),
            steps,
        ]);
        // A provider's own rules, for the providers the word files hold a note for (oauthProviders.notes.<id>).
        const note = 'oauthProviders.notes.' + p.id;
        if (QSPanelWords.has(note)) details.appendChild(QSDom.el('p', { class: 'oauth-howto__note', text: QSPanelWords.t(note) }));
        return details;
    }

    /** One key set: a form for whoever may set keys, its status otherwise, or when the keys cannot be read: nothing is saved over them. */
    function _renderKeySet(p, setName, title, hint) {
        const current = (p.credentials && p.credentials[setName]) || { client_id: null, secret_set: false };
        const unknown = current.secret_set === null;
        if (!state.canManage || unknown) {
            return QSProjectKeys.renderSet({
                title: title,
                hint: hint,
                state: QSDom.el('p', { class: 'key-set__state' }, [
                    QSDom.el('strong', { text: t(unknown ? 'statusUnknown' : (current.secret_set ? 'statusSet' : 'statusMissing')) }),
                    current.client_id ? ' · ' + t('clientIdValue', { id: current.client_id }) : '',
                ]),
            });
        }
        return QSProjectKeys.renderSet({
            title: title,
            hint: hint,
            fields: [
                { name: t('clientId'), label: t('clientId'), value: current.client_id || '' },
                { name: t('clientSecret'), label: t('clientSecret'), secret: true, placeholder: current.secret_set ? t('secretKeep') : t('secretNew') },
            ],
            save: {
                label: t('save'),
                run: function (typed) { return saveSet(p, setName, typed[0].trim(), typed[1]); },
                done: function () { return told(t('saved')); },
            },
            clear: current.client_id ? {
                label: t('clear'),
                ask: function () { return askClear(p, title); },
                run: function () { return send({ provider: p.id, set: setName, clear: true }); },
                done: function () { return told(t('cleared')); },
            } : null,
            failed: t('saveFailed'),
        });
    }

    function _renderCard(p) {
        const sets = [_renderKeySet(p, 'preview', t('keysPreview'), t('keysPreviewHint'))];
        if (p.credentials && p.credentials.build) {
            sets.push(_renderKeySet(p, 'build', t('keysBuild'), t('keysBuildHint')));
        }
        const card = QSDom.el('div', { class: 'oauth-provider-card' }, [
            QSDom.el('div', { class: 'oauth-provider-card__row' }, [
                QSDom.el('div', { class: 'oauth-provider-card__main' }, [_renderHead(p)]),
            ]),
            _renderHowTo(p),
            QSProjectKeys.renderSets(sets),
        ]);
        if (!state.canManage) card.appendChild(QSDom.el('p', { class: 'admin-hint oauth-provider-card__readonly', text: t('readOnly') }));
        return card;
    }

    function renderList() {
        const root = document.getElementById('oauth-providers-list');
        if (!root) return;
        QSDom.clear(root);
        if (state.failed) {
            root.appendChild(QSDom.el('div', { class: 'oauth-providers-list__empty', text: t('loadFailed') }));
            return;
        }
        if (state.providers.length === 0) {
            root.appendChild(QSDom.el('div', { class: 'oauth-providers-list__empty', text: t('none') }));
            return;
        }
        if (state.unreadable) root.appendChild(QSProjectKeys.renderUnreadable(state.unreadable, 'data/oauth-secrets.json'));
        state.providers.forEach(function (p) { root.appendChild(_renderCard(p)); });
    }

    async function refresh() {
        try {
            const r = await api('listOAuthProviders', 'GET');
            const payload = (r && r.data && (r.data.data || r.data)) || {};
            state.failed = !(r && r.ok);
            state.providers = Array.isArray(payload.providers) ? payload.providers : [];
            state.canManage = payload.can_manage === true;
            state.unreadable = payload.keys_unreadable || null;
        } catch (e) {
            console.warn('[oauth-providers] load failed:', e);
            state.failed = true;
            state.providers = [];
        }
        renderList();
    }

    /** Asks for one change of a key set. Answers '' once it is made, else why it is not. */
    async function send(body) {
        const r = await api('setOAuthCredentials', 'POST', body);
        return r && r.ok ? '' : ((r && r.data && r.data.message) || t('saveFailed'));
    }

    /** Saves a key set; an empty secret leaves the stored one as it is. */
    function saveSet(p, setName, clientId, secret) {
        const body = { provider: p.id, set: setName, client_id: clientId };
        if (secret !== '') body.client_secret = secret;
        return send(body);
    }

    /** The question before a key set is removed. */
    async function askClear(p, title) {
        const utils = window.QuickSiteUtils;
        return utils && typeof utils.confirm === 'function'
            ? utils.confirm(t('clearText', { provider: p.name }), {
                title: t('clearTitle', { set: title, provider: p.name }),
                type: 'danger',
                confirmText: t('clear'),
            })
            : false;
    }

    /** A change that was made: said, then the list is read again. */
    function told(message) {
        const utils = window.QuickSiteUtils;
        if (utils && typeof utils.showToast === 'function') utils.showToast(message, 'success');
        return refresh();
    }

    function init() {
        const refreshBtn = document.getElementById('btn-refresh-oauth-providers');
        if (refreshBtn) refreshBtn.addEventListener('click', refresh);
        refresh();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
