/**
 * API Registry Page JavaScript
 * Manages external API definitions and endpoints for the QuickSite admin interface.
 *
 * Its words come the panel's one way: apis.php hands the `apis` section, and every word is read by its key's
 * whole path through QSPanelWords (core/panel-words.js); `common` comes with every page.
 *
 * AN API'S KEY is typed on its card and saved by the server, for one server and for one use (the preview here, or a
 * build): no answer holds one, so the page knows only whether one is saved. What is typed stands in its field alone
 * until it is saved, never in the page's text, the console, the browser's storage or an address.
 *
 * DOM is built with createElement + textContent through QSDom and named
 * _render* helpers, per the CLAUDE.md HTML-in-JS hygiene rule.
 */

(function() {
    'use strict';

    // State
    let apisData = {};
    let canSetKeys = false;         // may this account set the project's API keys: listApiEndpoints' can_set_keys
    let keysUnreadable = null;      // why the project's keys cannot be read, or null when they can: its keys_unreadable
    let currentTestEndpoint = null;
    // The page's dialogs while open: each its handle from the panel's one modal (_openDialog), else null.
    let apiDialog = null;
    let endpointDialog = null;
    let testDialog = null;
    let importDialog = null;
    let tokenSource = null;         // the API form's two token sources (_tokenSourceField)
    let refreshTokenSource = null;
    // The prefixes that name a storage key. `header` names something else, and stays typed.
    const STORAGE_PREFIXES = ['localStorage', 'sessionStorage'];
    // The endpoint form's option for an endpoint that holds an auth object of its own.
    const AUTH_OWN = '__own__';
    // How many refused imports a toast names, one each.
    const MAX_IMPORT_REFUSALS_SHOWN = 5;
    // Each token location as apis.php renders it, with the auth types that read it. The list offers those.
    let tokenLocations = [];
    // The two keys of an API: the one this project's pages use here, and the one a build carries.
    const KEY_SETS = ['preview', 'build'];
    // The warnings shown of an API whose saved keys are for another address than its own: each its toast, by the API's id.
    const movedKeysTold = new Map();
    // What the API form shows of an `auth`. Anything else a saved one holds, no field shows, and a save keeps it.
    const AUTH_FORM_KEYS = ['type', 'tokenSource', 'refreshEndpoint', 'refreshTokenSource',
        'refreshTokenBodyField', 'responseTokenPath', 'responseRefreshTokenPath'];

    // DOM Ready
    document.addEventListener('DOMContentLoaded', init);

    async function init() {
        bindEvents();
        // The cards hide what this account cannot run, so they are drawn once its permissions are known.
        await (window.QuickSiteAdmin?.permissionsReady || Promise.resolve());
        loadApis();
    }

    /**
     * Can this page run `command` now: the panel's one rule, QuickSiteAdmin.canRun() (permission and a project).
     * It decides what the page shows and nothing else: the command's own refusal stays the authority.
     */
    function canRun(command) {
        return QuickSiteAdmin.canRun(command);
    }

    // =========================================================================
    // Event Binding
    // =========================================================================

    function bindEvents() {
        // Toolbar actions
        document.getElementById('btn-add-api')?.addEventListener('click', () => openApiModal('add'));
        document.getElementById('btn-add-api-empty')?.addEventListener('click', () => openApiModal('add'));
        document.getElementById('btn-refresh')?.addEventListener('click', loadApis);
        document.getElementById('btn-import')?.addEventListener('click', openImportModal);
        document.getElementById('btn-export')?.addEventListener('click', exportApis);

        // API form
        document.getElementById('form-api')?.addEventListener('submit', handleApiSubmit);
        document.getElementById('api-auth-type')?.addEventListener('change', updateAuthFields);
        document.getElementById('api-token-source-prefix')?.addEventListener('change', updateTokenSourceWords);
        tokenLocations = Array.from(document.getElementById('api-token-source-prefix')?.options || []).map((option) => ({
            value: option.value,
            label: option.textContent,
            types: (option.getAttribute('data-auth-types') || '').split(' '),
        }));
        tokenSource = _tokenSourceField('api-token-source-prefix', 'api-token-source-picker', 'api-token-source-key');
        refreshTokenSource = _tokenSourceField('api-refresh-token-source-prefix', 'api-refresh-token-source-picker');

        // Endpoint form
        document.getElementById('form-endpoint')?.addEventListener('submit', handleEndpointSubmit);
        document.getElementById('btn-add-endpoint-param')?.addEventListener('click', () => addParamRow());
        document.getElementById('endpoint-callable-from')?.addEventListener('change', updateCallableFromAutoPreview);

        // Schema JSON validation & formatting
        document.getElementById('endpoint-request-schema')?.addEventListener('input', (e) => validateJsonField(e.target, 'request-schema-status'));
        document.getElementById('endpoint-response-schema')?.addEventListener('input', (e) => validateJsonField(e.target, 'response-schema-status'));
        document.querySelectorAll('[data-format-json]').forEach(btn => {
            btn.addEventListener('click', () => formatJsonField(btn.dataset.formatJson));
        });
        
        // Schema template buttons
        document.querySelectorAll('[data-schema-template]').forEach(btn => {
            btn.addEventListener('click', () => {
                const type = btn.dataset.schemaTemplate;
                const textareaId = type === 'request' ? 'endpoint-request-schema' : 'endpoint-response-schema';
                insertSchemaTemplate(textareaId, type);
            });
        });

        // Test panel
        document.getElementById('btn-run-test')?.addEventListener('click', runTest);
        
        // Sync raw JSON with form changes
        document.getElementById('test-request-body')?.addEventListener('input', syncFormFromRawJson);
        document.getElementById('test-query-params')?.addEventListener('input', syncFormFromRawJson);

        // Import (two-step flow: paste → preview → confirm)
        document.getElementById('btn-import-next')?.addEventListener('click', handleImportNext);
        document.getElementById('btn-import-back')?.addEventListener('click', handleImportBack);
        document.getElementById('btn-import-confirm')?.addEventListener('click', handleImportConfirm);
        document.getElementById('btn-load-example-ours')?.addEventListener('click', () => loadExampleJson('ours'));

        // Each dialog's × and Cancel close it through its own close. Escape and a click on the backdrop are the panel's
        // modal's, which calls the same close (_openDialog's dismiss) and leaves Escape to an open searchable list first.
        [
            ['modal-api', closeApiModal],
            ['modal-endpoint', closeEndpointModal],
            ['modal-test', closeTestModal],
            ['modal-import', closeImportModal],
        ].forEach(([id, close]) => {
            document.querySelectorAll('#' + id + ' [data-dismiss="modal"]').forEach((btn) => btn.addEventListener('click', close));
        });

        // Toggle expand/collapse styling (delegated)
        document.addEventListener('click', (e) => {
            const card = e.target.closest('.api-card');
            if (card) _drawFold(card);
        });
    }

    /** Shows a card open or folded, as its class says. */
    function _drawFold(card) {
        const open = card.classList.contains('api-card--expanded');
        card.querySelector('.api-card__body').style.display = open ? 'block' : 'none';
        card.querySelector('.api-card__chevron').style.transform = open ? 'rotate(90deg)' : 'rotate(0deg)';
        card.querySelector('.api-card__fold').setAttribute('aria-expanded', String(open));
    }

    // =========================================================================
    // API Loading
    // =========================================================================

    async function loadApis() {
        showLoading(true);
        
        try {
            const response = await QuickSiteAdmin.apiRequest('listApiEndpoints', 'GET');
            
            if (response.ok && response.data) {
                const apisList = response.data.data?.apis || response.data.apis || [];
                const totalEndpoints = response.data.data?.totalEndpoints || response.data.totalEndpoints || 0;
                canSetKeys = response.data.data?.can_set_keys === true;
                keysUnreadable = response.data.data?.keys_unreadable || null;
                
                // Convert array to object keyed by apiId for easy lookups
                apisData = {};
                for (const api of apisList) {
                    apisData[api.apiId] = api;
                }
                
                updateStats(apisData, totalEndpoints);
                renderApisList(apisData);
            } else {
                showToast(response.data?.message || QSPanelWords.t('apis.toast.loadFailed'), 'error');
            }
        } catch (error) {
            console.error('Failed to load APIs:', error);
            showToast(QSPanelWords.t('apis.toast.loadFailedDetail', { message: error.message }), 'error');
        } finally {
            showLoading(false);
        }
    }

    function showLoading(show) {
        // While loading: hide both empty and list, show spinner.
        // After loading: hide the spinner only — renderApisList owns
        // the list/empty toggle so the final view matches the data.
        document.getElementById('apis-loading').style.display = show ? 'block' : 'none';
        if (show) {
            document.getElementById('apis-empty').style.display = 'none';
            document.getElementById('apis-list').style.display = 'none';
        }
    }

    function updateStats(apis, totalEndpoints) {
        const apiCount = Object.keys(apis).length;
        let getCount = 0;
        let postCount = 0;

        Object.values(apis).forEach(api => {
            (api.endpoints || []).forEach(ep => {
                if (ep.method === 'GET') getCount++;
                else if (ep.method === 'POST') postCount++;
            });
        });

        document.getElementById('stat-apis').textContent = apiCount;
        document.getElementById('stat-endpoints').textContent = totalEndpoints;
        document.getElementById('stat-get').textContent = getCount;
        document.getElementById('stat-post').textContent = postCount;
    }

    // =========================================================================
    // Rendering
    // =========================================================================

    function renderApisList(apis) {
        const container = document.getElementById('apis-list');
        const apiIds = Object.keys(apis);
        _forgetTokens(apis);
        _closeSettledWarnings();

        // Always clear stale cards first — without this, deleting the
        // last API leaves the previous markup behind when we early-return.
        container.replaceChildren();

        // The warning stands above an empty list too: what closes the keys may hide the APIs.
        container.style.display = apiIds.length > 0 || keysUnreadable ? 'block' : 'none';
        document.getElementById('apis-empty').style.display = apiIds.length > 0 || keysUnreadable ? 'none' : 'block';

        if (keysUnreadable) container.appendChild(QSProjectKeys.renderUnreadable(keysUnreadable, 'data/api-keys.json'));
        apiIds.forEach(apiId => container.appendChild(_bindCard(renderApiCard(apiId, apis[apiId]))));
    }

    /**
     * What a card's header, its actions and its token row do. A click on the header folds the card or opens it, one of its
     * actions apart; the chevron is a button of its own, for the keyboard. @returns {HTMLElement} the card
     */
    function _bindCard(card) {
        card.querySelector('.api-card__header').addEventListener('click', (e) => {
            if (!e.target.closest('.api-card__actions button')) card.classList.toggle('api-card--expanded');
        });
        card.querySelectorAll('[data-action]').forEach(btn => btn.addEventListener('click', handleAction));
        card.querySelectorAll('.api-auth-token__toggle').forEach(btn => btn.addEventListener('click', toggleTokenVisibility));
        card.querySelectorAll('.api-auth-token__save').forEach(btn => btn.addEventListener('click', saveApiAuthToken));
        return card;
    }

    /** An API's card on the page, or undefined. */
    function _cardOf(apiId) {
        return Array.from(document.querySelectorAll('.api-card')).find((card) => card.dataset.apiId === apiId);
    }

    /**
     * One API's card: header, the API's keys, optional auth-token row, endpoint table.
     *
     * Every data-* attribute here is set with setAttribute rather than spliced
     * into markup. That is what retires the 14 sites where the TEXT escaper
     * stood in an ATTRIBUTE slot: escapeHtml deliberately leaves quotes alone
     * (core/utils.js says so), so `data-api="${escapeHtml(id)}"` would break
     * the attribute on a value carrying a quote. There is no escaper to pick
     * wrongly once the value goes through setAttribute.
     *
     * @returns {HTMLElement} one .api-card
     */
    function renderApiCard(apiId, api) {
        const endpoints = api.endpoints || [];
        const hasAuth = !!(api.auth?.type && api.auth.type !== 'none');

        const headCells = [
            QSDom.el('th', { style: 'width: 80px;', text: QSPanelWords.t('apis.form.method') }),
            QSDom.el('th', { text: QSPanelWords.t('apis.columns.endpoint') }),
            QSDom.el('th', { text: QSPanelWords.t('apis.form.path') })
        ];
        if (_endpointActionsShown()) {
            headCells.push(QSDom.el('th', { style: 'width: 120px;', text: QSPanelWords.t('apis.columns.actions') }));
        }

        const tbody = QSDom.el('tbody');
        if (endpoints.length > 0) {
            endpoints.forEach(ep => tbody.appendChild(renderEndpointRow(apiId, ep)));
        } else {
            // The empty row spans the table's own columns: four, or three for an account with no action on a row.
            tbody.appendChild(QSDom.el('tr', null, [
                QSDom.el('td', {
                    colspan: String(headCells.length),
                    style: 'text-align: center; padding: var(--space-md);',
                    text: QSPanelWords.t('apis.noEndpoints')
                })
            ]));
        }

        const heading = QSDom.el('h3', { class: 'api-card__name' }, [api.name || apiId]);
        if (hasAuth) {
            heading.appendChild(QSDom.el('span', {
                class: 'admin-badge admin-badge--info', text: api.auth.type
            }));
        }

        const body = QSDom.el('div', { class: 'api-card__body', style: 'display: none;' });
        if (api.description) {
            body.appendChild(QSDom.el('p', {
                style: 'margin-bottom: var(--space-md);',
                text: api.description
            }));
        }
        const keys = _renderKeys(apiId, api);
        if (keys) body.appendChild(keys);
        // The row feeds the Test panel alone.
        const tokenType = canRun('testApiEndpoint') ? _tokenRowType(api) : null;
        if (tokenType) body.appendChild(_renderAuthTokenRow(apiId, tokenType));
        body.appendChild(QSDom.tableWrapper(QSDom.el('table', { class: 'admin-table admin-table--striped' }, [
            QSDom.el('thead', null, [QSDom.el('tr', null, headCells)]),
            tbody
        ])));

        const headerActions = [];
        if (canRun('editApi')) {
            headerActions.push(_renderApiAction('add-endpoint', apiId, QSPanelWords.t('apis.addEndpoint'),
                QuickSiteUtils.ICON_PATHS.plus));
            headerActions.push(QSControls.edit(QSPanelWords.t('apis.editApi'), null, {
                attrs: { 'data-action': 'edit-api', 'data-api': apiId }, focusKey: 'api-edit:' + apiId
            }));
        }
        if (canRun('deleteApi')) {
            headerActions.push(QSControls.bin(QSPanelWords.t('apis.deleteApi'), null, {
                attrs: { 'data-action': 'delete-api', 'data-api': apiId }, focusKey: 'api-delete:' + apiId
            }));
        }

        return QSDom.el('div', {
            class: 'admin-card api-card',
            dataset: { apiId: apiId }
        }, [
            QSDom.el('div', { class: 'api-card__header' }, [
                QSDom.el('div', { class: 'api-card__title-row' }, [
                    QSDom.el('button', {
                        type: 'button',
                        class: 'api-card__fold',
                        'aria-expanded': 'false',
                        'aria-label': QSPanelWords.t('apis.cardFold', { name: api.name || apiId })
                    }, [QSDom.iconEl(QuickSiteUtils.ICON_PATHS.chevronRight, 20, 'api-card__chevron')]),
                    QSDom.el('div', { class: 'api-card__text' }, [
                        heading,
                        QSDom.el('p', { class: 'api-card__meta' }, [
                            QSDom.el('code', { text: apiId }),
                            ' · ' + api.baseUrl + ' · ' + QSPanelWords.count('apis.endpointCount', endpoints.length)
                        ])
                    ])
                ]),
                QSDom.el('div', { class: 'api-card__actions' }, headerActions)
            ]),
            body
        ]);
    }

    /**
     * The auth type the card's token row is for, or null for none. The row holds what a test sends in the
     * place of a visitor's own credential, so it is for Bearer and Basic. A `cookie` call carries no token: the
     * browser holds its credential and testApiEndpoint reads none. An API key is the project's, saved on the card
     * (_renderKeys). So an API of another type shows the row only for an endpoint of its own that takes a token.
     */
    function _tokenRowType(api) {
        const type = api.auth?.type || 'none';
        if (_takesToken(type)) return type;
        return (api.endpoints || []).map((endpoint) => _endpointAuthType(api, endpoint)).find(_takesToken) || null;
    }

    /** Is a test under this auth type sent with a token of the card's row? */
    function _takesToken(type) {
        return type === 'bearer' || type === 'basic';
    }

    /** Does a call under this auth type carry a token, which the API's form says where to find? */
    function _carriesToken(type) {
        return type !== 'none' && type !== 'cookie';
    }

    // -------------------------------------------------------------------------
    // An API's keys
    // -------------------------------------------------------------------------

    /**
     * The keys of an API, at the head of its card: for one a call to which sends a key, or that still has a key saved;
     * null for any other. What holds for both is said once, then each has its form (QSProjectKeys, which the OAuth
     * providers page draws too). Somebody who may not set the keys reads the preview's state alone, and an API no call
     * sends a key to shows the ones saved, to be removed.
     */
    function _renderKeys(apiId, api) {
        const keys = api.keys;
        const sets = KEY_SETS.filter((set) => keys[set] && (keys.needed || keys[set].saved));
        if (sets.length === 0) return null;
        return QSDom.el('section', { class: 'api-keys' }, [
            QSDom.el('h4', { class: 'api-keys__title', text: QSPanelWords.t('apis.keys.title') }),
            keys.needed ? _renderKeysHint(keys) : null,
            QSProjectKeys.renderSets(sets.map((set) => _renderKeySet(apiId, api, set))),
            keys.needed && !canSetKeys ? QSDom.el('p', { class: 'admin-hint', text: QSPanelWords.t('apis.keys.readOnly') }) : null
        ]);
    }

    /** What holds for both keys of an API: the one server they go to, or why none can be saved for its address (`why.<reason>`). */
    function _renderKeysHint(keys) {
        if (keys.why) {
            return QSDom.el('p', { class: 'admin-hint admin-hint--warning', text: QSPanelWords.t('apis.keys.why.' + keys.why) });
        }
        const words = QSPanelWords.parts('apis.keys.sentTo', { origin: _renderOrigin(keys.origin) });
        return QSDom.el('p', { class: 'admin-hint' }, canSetKeys && !keysUnreadable ? words.concat(' ' + QSPanelWords.t('apis.keys.howTo')) : words);
    }

    /** The address of a server, as a sentence of the card holds it. */
    function _renderOrigin(origin) {
        return QSDom.el('code', { text: origin });
    }

    /** One key's form: `preview` or `build`, whose words are apis.keys.<set>, <set>Hint and <set>Missing. */
    function _renderKeySet(apiId, api, set) {
        const keys = api.keys;
        const title = QSPanelWords.t('apis.keys.' + set);
        // A key is not saved over a file that cannot be read: no form is offered then.
        const offered = canSetKeys && keys.needed && keys.origin !== null && keys[set].saved !== null;
        const form = QSProjectKeys.renderSet({
            title: title,
            heading: 'h5',
            hint: QSPanelWords.t('apis.keys.' + set + 'Hint'),
            state: _renderKeyState(keys, set),
            fields: offered ? [{
                name: title,
                secret: true,
                placeholder: QSPanelWords.t(keys[set].sent ? 'apis.keys.replace' : 'apis.keys.paste')
            }] : [],
            save: offered ? {
                label: QSPanelWords.t('common.save'),
                run: (typed) => _saveKey(apiId, set, typed[0]),
                done: () => _keyChanged(apiId, set, 'apis.keys.savedToast.' + set)
            } : null,
            clear: canSetKeys && keys[set].saved ? {
                label: QSPanelWords.t('apis.keys.remove.' + set),
                ask: () => _askRemoveKey(apiId, set),
                run: () => _removeKey(apiId, set),
                done: () => _keyChanged(apiId, set, 'apis.keys.removedToast.' + set)
            } : null,
            failed: QSPanelWords.t('apis.keys.failed')
        });
        form.dataset.keySet = set;
        return form;
    }

    /** What is saved of one key: for which server, and whether calls send it. A key kept for another address is a warning. */
    function _renderKeyState(keys, set) {
        const held = keys[set];
        let words;
        if (held.saved === null) {
            words = [QSPanelWords.t('apis.keys.unknown')];
        } else if (!held.saved) {
            words = [QSPanelWords.t('apis.keys.' + set + 'Missing')];
        } else if (!keys.needed) {
            words = [QSPanelWords.t('apis.keys.unused')];
        } else if (held.sent) {
            words = QSPanelWords.parts('apis.keys.saved', { origin: _renderOrigin(held.origin) });
        } else if (keys.origin !== null) {
            words = QSPanelWords.parts('apis.keys.savedElsewhere', { old: _renderOrigin(held.origin), new: _renderOrigin(keys.origin) });
            if (canSetKeys) words.push(' ' + QSPanelWords.t('apis.keys.saveAgain'));
        } else {
            words = QSPanelWords.parts('apis.keys.savedUnsendable', { old: _renderOrigin(held.origin) });
        }
        return QSDom.el('p', { class: 'key-set__state' + (_isKeptBack(keys, set) ? ' key-set__state--warning' : '') }, words);
    }

    /** Is a key saved that the calls to its API do not send, because it is for another address or theirs takes none? */
    function _isKeptBack(keys, set) {
        return keys.needed && keys[set]?.saved === true && !keys[set].sent;
    }

    /**
     * Saves a key typed on an API's card, for the server the card shows: the command refuses it when the API's address is
     * another by then, and the card, read again, says both. Answers why nothing was saved, or ''.
     */
    async function _saveKey(apiId, set, typed) {
        // A paste often brings a space or the end of a line along: no key starts or ends with one.
        const key = typed.trim();
        if (key === '') return QSPanelWords.t('apis.keys.empty');
        const response = await QuickSiteAdmin.apiRequest('setApiKey', 'POST', { apiId: apiId, set: set, key: key, origin: apisData[apiId].keys.origin });
        if (response.ok) return _holdKey(apiId, set, response.data.data);
        const answer = response.data || {};
        const field = answer.errors?.[0]?.field;
        if (field === 'key') return QSPanelWords.t('apis.keys.badKey');
        const moved = answer.code === 'api.key.address_changed';
        if (!moved && field !== 'apiId') return answer.message || QSPanelWords.t('apis.keys.failed');
        const why = moved
            ? QSPanelWords.t('apis.keys.addressChanged', { new: answer.data.origin, old: answer.data.sent })
            : QSPanelWords.t('apis.keys.apiChanged');
        await _readCardAgain(apiId, set, why);
        return why;
    }

    /** The question before a key is removed: what stops with it, and that it cannot be read back. */
    function _askRemoveKey(apiId, set) {
        const api = apisData[apiId];
        return QuickSiteUtils.confirm(QSPanelWords.t('apis.keys.removeText.' + (api.keys[set].sent ? set : 'unused')), {
            title: QSPanelWords.t('apis.keys.removeTitle.' + set, { name: api.name || apiId }),
            type: 'danger',
            confirmText: QSPanelWords.t('apis.keys.removeConfirm')
        });
    }

    /** Removes a saved key. Answers why it was not, or ''. */
    async function _removeKey(apiId, set) {
        const response = await QuickSiteAdmin.apiRequest('setApiKey', 'POST', { apiId: apiId, set: set, clear: true });
        if (!response.ok) return response.data?.message || QSPanelWords.t('apis.keys.failed');
        return _holdKey(apiId, set, response.data.data);
    }

    /** Keeps what setApiKey answers of a key it saved or removed, which is all a card says of it. @returns {string} '' */
    function _holdKey(apiId, set, answer) {
        const saved = answer.key_set === true;
        apisData[apiId].keys[set] = { saved: saved, origin: answer.origin, sent: saved };
        return '';
    }

    /** Says that a key is saved or removed, and draws its form again. The other form keeps what is typed in it. */
    function _keyChanged(apiId, set, word) {
        showToast(QSPanelWords.t(word), 'success');
        _closeSettledWarnings();
        const block = _cardOf(apiId)?.querySelector('.api-keys');
        if (!block) return;
        const old = block.querySelector('[data-key-set="' + set + '"]');
        const focusIsFree = document.activeElement === document.body || old?.contains(document.activeElement);
        const fresh = _renderKeys(apiId, apisData[apiId]);
        const form = fresh?.querySelector('[data-key-set="' + set + '"]');
        if (old && form) old.replaceWith(form);
        else if (fresh) block.replaceWith(fresh);
        else block.remove();
        if (focusIsFree) _focusKeySet(apiId, set);
    }

    /**
     * An API's card read again and left open, when the API differs from what the card shows; `said`, why a key is not saved,
     * stands in the form it is typed in. A key is typed for the API the card shows, so the card read again keeps none.
     */
    async function _readCardAgain(apiId, set, said) {
        const response = await QuickSiteAdmin.apiRequest('listApiEndpoints', 'GET', null, [QuickSiteAdmin.urlSegments(apiId)]);
        const answer = response.ok ? response.data.data : null;
        const old = _cardOf(apiId);
        if (!answer?.apis?.[0] || !old) {
            showToast(said, 'error');
            await loadApis();
            return;
        }
        apisData[apiId] = answer.apis[0];
        canSetKeys = answer.can_set_keys === true;
        const card = _bindCard(renderApiCard(apiId, apisData[apiId]));
        card.classList.add('api-card--expanded');
        _drawFold(card);
        old.replaceWith(card);
        const status = card.querySelector('[data-key-set="' + set + '"] .key-set__status');
        if (status) status.textContent = said;
        else showToast(said, 'error');
        _focusKeySet(apiId, set);
    }

    /** Gives the focus to a key's form drawn again: to its first button, else to the card's. */
    function _focusKeySet(apiId, set) {
        const card = _cardOf(apiId);
        const target = card?.querySelector('[data-key-set="' + set + '"] button') || card?.querySelector('button');
        if (target) target.focus();
    }

    /**
     * Warns that keys of an API are saved for another address than its own (editApi's keysForAnotherAddress). The warning
     * stays until it is closed, or until every saved key of the API is sent. Nothing is said of keys no call sends.
     */
    function _tellMovedKeys(apiId, sets) {
        const api = apisData[apiId];
        if (!Array.isArray(sets) || sets.length === 0 || !api?.keys.needed) return;
        _closeWarning(apiId);
        const word = sets.length > 1 ? 'both' : sets[0];
        movedKeysTold.set(apiId, showToast(QSPanelWords.t('apis.keys.moved.' + word, { name: api.name || apiId }), 'warning', 0));
    }

    /** Closes the warnings of the APIs that are gone, or whose saved keys are all sent. */
    function _closeSettledWarnings() {
        Array.from(movedKeysTold.keys())
            .filter((apiId) => !apisData[apiId] || !KEY_SETS.some((set) => _isKeptBack(apisData[apiId].keys, set)))
            .forEach(_closeWarning);
    }

    function _closeWarning(apiId) {
        movedKeysTold.get(apiId)?.remove();
        movedKeysTold.delete(apiId);
    }

    /** Does this account see any action on an endpoint's row? */
    function _endpointActionsShown() {
        return canRun('testApiEndpoint') || canRun('editApi');
    }

    /** A card-header action other than the pencil and the bin, drawn in their frame. @returns {HTMLElement} */
    function _renderApiAction(action, apiId, title, iconPath) {
        return QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--ghost admin-action',
            'data-action': action,
            'data-api': apiId,
            title: title,
            'aria-label': title
        }, [QSDom.iconEl(iconPath, 14)]);
    }

    /**
     * The saved-token row of an API a test of which is sent with a token (_tokenRowType).
     * @returns {HTMLElement} one .api-auth-token
     */
    function _renderAuthTokenRow(apiId, authType) {
        const eyeOff = QSDom.iconEl(QuickSiteUtils.ICON_PATHS.eyeOff, 16, 'icon-eye-off');
        if (eyeOff) eyeOff.style.display = 'none';
        return QSDom.el('div', { class: 'api-auth-token' }, [
            QSDom.el('label', { class: 'api-auth-token__label', text: QSPanelWords.t('apis.authTokenLabel') }),
            QSDom.el('div', { class: 'api-auth-token__field' }, [
                QSDom.el('input', {
                    type: 'password',
                    class: 'admin-input admin-input--sm api-auth-token__input',
                    'data-api': apiId,
                    value: loadAuthToken(apiId),
                    placeholder: QSPanelWords.t('apis.authTokenPlaceholder', { type: authType })
                }),
                QSDom.el('button', {
                    type: 'button',
                    class: 'admin-btn admin-btn--ghost api-auth-token__toggle',
                    'data-api': apiId,
                    title: QSPanelWords.t('apis.test.showHide')
                }, [
                    QSDom.iconEl(QuickSiteUtils.ICON_PATHS.eye, 16, 'icon-eye'),
                    eyeOff
                ]),
                QSDom.el('button', {
                    type: 'button',
                    class: 'admin-btn admin-btn--ghost api-auth-token__save',
                    'data-api': apiId,
                    title: QSPanelWords.t('apis.test.saveToken')
                }, [QSDom.iconEl(QuickSiteUtils.ICON_PATHS.save, 16)])
            ])
        ]);
    }

    function renderEndpointRow(apiId, endpoint) {
        const methodClass = {
            'GET': 'admin-badge--success',
            'POST': 'admin-badge--primary',
            'PUT': 'admin-badge--warning',
            'PATCH': 'admin-badge--warning',
            'DELETE': 'admin-badge--danger'
        }[endpoint.method] || 'admin-badge--default';

        // Auth badge based on what a call to it carries
        const authLabel = _endpointAuthLabel(apisData[apiId], endpoint);

        const idCell = QSDom.el('td', null, [
            QSDom.el('code', { text: endpoint.id }),
            ' '
        ]);
        if (authLabel) {
            idCell.appendChild(QSDom.el('span', {
                class: 'admin-badge admin-badge--info',
                title: QSPanelWords.t('apis.authBadgeTitle', { type: authLabel }),
                style: 'font-size: 0.7em;',
                text: '🔐 ' + authLabel
            }));
        }
        idCell.appendChild(QSDom.el('br'));
        idCell.appendChild(QSDom.el('small', {
            text: endpoint.name || ''
        }));

        const cells = [
            QSDom.el('td', null, [
                QSDom.el('span', {
                    class: 'admin-badge ' + methodClass, text: endpoint.method
                })
            ]),
            idCell,
            QSDom.el('td', null, [QSDom.el('code', { text: endpoint.path })])
        ];
        if (_endpointActionsShown()) cells.push(_renderEndpointActions(apiId, endpoint));
        return QSDom.el('tr', null, cells);
    }

    /** An endpoint row's actions cell: what this account can run. Editing and deleting one are both editApi. @returns {HTMLElement} */
    function _renderEndpointActions(apiId, endpoint) {
        const actions = [];
        if (canRun('testApiEndpoint')) {
            actions.push(_renderEndpointAction('test-endpoint', apiId, endpoint.id,
                QSPanelWords.t('apis.actions.test'), QuickSiteUtils.ICON_PATHS.play));
        }
        if (canRun('editApi')) {
            const attrs = { 'data-action': 'edit-endpoint', 'data-api': apiId, 'data-endpoint': endpoint.id };
            actions.push(QSControls.edit(QSPanelWords.t('common.edit'), null, {
                attrs: attrs, focusKey: 'endpoint-edit:' + apiId + '/' + endpoint.id
            }));
            actions.push(QSControls.bin(QSPanelWords.t('common.delete'), null, {
                attrs: Object.assign({}, attrs, { 'data-action': 'delete-endpoint' }), focusKey: 'endpoint-delete:' + apiId + '/' + endpoint.id
            }));
        }
        return QSDom.el('td', null, [
            QSDom.el('div', { style: 'display: flex; gap: var(--space-xs);' }, actions)
        ]);
    }

    /**
     * What a call to this endpoint carries, as every runtime reads it (qs_api_effective_auth()): absent,
     * `inherit` and `required` the API's auth, `none` nothing, an auth object itself.
     * @returns {string} an auth type
     */
    function _endpointAuthType(api, endpoint) {
        const own = endpoint?.auth;
        if (own && typeof own === 'object') return own.type || 'none';
        if (own === 'none') return 'none';
        return api?.auth?.type || 'none';
    }

    /** The auth an endpoint shows, or null for a public one. `required` under an API with none still says so. */
    function _endpointAuthLabel(api, endpoint) {
        const type = _endpointAuthType(api, endpoint);
        if (type !== 'none') return type;
        return endpoint?.auth === 'required' ? 'required' : null;
    }

    /** An endpoint-row action other than the pencil and the bin (Test), drawn in their frame. @returns {HTMLElement} */
    function _renderEndpointAction(action, apiId, endpointId, title, iconPath) {
        return QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--ghost admin-action',
            'data-action': action,
            'data-api': apiId,
            'data-endpoint': endpointId,
            title: title,
            'aria-label': title
        }, [QSDom.iconEl(iconPath, 14)]);
    }

    // =========================================================================
    // Action Handlers
    // =========================================================================

    function handleAction(e) {
        const btn = e.currentTarget;
        const action = btn.dataset.action;
        const apiId = btn.dataset.api;
        const endpointId = btn.dataset.endpoint;

        switch (action) {
            case 'add-endpoint':
                openEndpointModal('add', apiId);
                break;
            case 'edit-api':
                openApiModal('edit', apiId);
                break;
            case 'delete-api':
                promptDeleteApi(apiId);
                break;
            case 'test-endpoint':
                openTestModal(apiId, endpointId);
                break;
            case 'edit-endpoint':
                openEndpointModal('edit', apiId, endpointId);
                break;
            case 'delete-endpoint':
                promptDeleteEndpoint(apiId, endpointId);
                break;
        }
    }

    // =========================================================================
    // API Modal
    // =========================================================================

    function openApiModal(mode, apiId = null) {
        if (apiDialog) return;
        const modal = document.getElementById('modal-api');
        const form = document.getElementById('form-api');
        const title = document.getElementById('modal-api-title');
        
        form.reset();
        document.getElementById('api-edit-mode').value = mode;
        // An API's id is fixed once saved: endpoints, pages and interactions refer to it by this id.
        document.getElementById('api-id').readOnly = mode === 'edit';
        document.getElementById('api-id-hint').textContent = QSPanelWords.t(mode === 'edit' ? 'apis.form.apiIdFixed' : 'apis.form.apiIdHint');

        if (mode === 'edit' && apiId && apisData[apiId]) {
            const api = apisData[apiId];
            title.textContent = QSPanelWords.t('apis.editApi');
            document.getElementById('api-id').value = apiId;
            document.getElementById('api-name').value = api.name || '';
            document.getElementById('api-base-url').value = api.baseUrl || '';
            document.getElementById('api-description').value = api.description || '';
            document.getElementById('api-auth-type').value = api.auth?.type || 'none';

            _offerTokenLocations();
            tokenSource.load(api.auth?.tokenSource || '');

            populateRefreshEndpointDropdown(api.auth?.refreshEndpoint || '');
            if (api.auth?.refreshEndpoint) {
                document.getElementById('api-refresh-endpoint').value = api.auth.refreshEndpoint;
            }
            refreshTokenSource.load(api.auth?.refreshTokenSource || '');
            document.getElementById('api-refresh-body-field').value = api.auth?.refreshTokenBodyField || '';
            document.getElementById('api-refresh-response-token-path').value = api.auth?.responseTokenPath || '';
            document.getElementById('api-refresh-response-refresh-token-path').value = api.auth?.responseRefreshTokenPath || '';
            // Open the <details> when any refresh field is wired, so the
            // existing config is visible at a glance on edit.
            document.getElementById('auth-refresh-group').open = !!api.auth?.refreshEndpoint;
        } else {
            title.textContent = QSPanelWords.t('apis.addApi');
            tokenSource.load('');
            refreshTokenSource.load('');
            populateRefreshEndpointDropdown('');
            document.getElementById('auth-refresh-group').open = false;
        }

        updateAuthFields();
        // The first field a person fills: the id, fixed once saved, leaves an edit to start at the name.
        apiDialog = _openDialog(modal, document.getElementById(mode === 'edit' ? 'api-name' : 'api-id'), closeApiModal);
    }

    /** Close the API dialog (its ×, Cancel, Escape, the backdrop, a save): the focus goes back to what opened it. */
    function closeApiModal() {
        if (!apiDialog) return;
        const shown = apiDialog;
        apiDialog = null;
        _closeDialog(shown);
    }

    /**
     * One token source of the API form: its prefix list, the shared picker for a storage key and,
     * where a prefix names something else, a typed field (the refresh token's source has none). A
     * prefix switched away and back finds what it held, and nothing is carried over to another: a
     * storage key is no header name, and it would save as one unnoticed. The two storage prefixes share
     * their key, whose row says what is true of it under the other. A form opened reads the registry
     * afresh: the picker is mounted again by load().
     */
    function _tokenSourceField(prefixId, pickerId, inputId) {
        const prefix = document.getElementById(prefixId);
        const holder = document.getElementById(pickerId);
        const input = inputId ? document.getElementById(inputId) : null;
        let typedNames = {};
        let storageKey = '';
        let picker = null;

        const namesStorageKey = () => STORAGE_PREFIXES.includes(prefix.value);

        function show() {
            const usesPicker = namesStorageKey();
            holder.style.display = usesPicker ? '' : 'none';
            if (input) {
                input.style.display = usesPicker ? 'none' : '';
                input.value = typedNames[prefix.value] || '';
            }
            if (!usesPicker) return;
            if (picker) {
                picker.refresh();
                return;
            }
            picker = window.QSComplexWizard.createStorageKeyPicker({
                container: holder,
                value: storageKey,
                getScope: () => prefix.value,
                setScope: (scope) => { prefix.value = scope; },
                onChange: (key) => { storageKey = key; },
            });
        }

        prefix.addEventListener('change', show);
        input?.addEventListener('input', () => { typedNames[prefix.value] = input.value; });
        // Enter in the picker's Create form stays there: this form would save the API.
        holder.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault();
        });

        return {
            /**
             * What a saved source holds, its key everything after the first ':'; '' for none. A location
             * the list does not offer holds nothing: it opens on the first one, and Save asks for a name.
             */
            load(source) {
                const at = source.indexOf(':');
                const location = at !== -1 ? source.slice(0, at) : '';
                const offered = Array.from(prefix.options).some((option) => option.value === location);
                if (offered) prefix.value = location;
                else prefix.selectedIndex = 0;
                const key = offered ? source.slice(at + 1) : '';
                storageKey = namesStorageKey() ? key : '';
                typedNames = namesStorageKey() ? {} : { [prefix.value]: key };
                if (picker) {
                    picker.destroy();
                    picker = null;
                }
                show();
            },
            prefix: () => prefix.value,
            key: () => (namesStorageKey() ? storageKey : (typedNames[prefix.value] || '').trim()),
        };
    }

    function updateAuthFields() {
        const authType = document.getElementById('api-auth-type').value;
        const tokenGroup = document.getElementById('auth-token-source-group');
        const refreshGroup = document.getElementById('auth-refresh-group');

        // 'cookie' (Pattern X — same-origin session cookies) doesn't
        // need a tokenSource; the browser owns the cookie. Treat it
        // like 'none' for the storage-location group's purposes.
        const needsTokenSource = _offerTokenLocations();

        if (!needsTokenSource) {
            tokenGroup.style.display = 'none';
        } else {
            tokenGroup.style.display = 'block';
            updateTokenSourceWords();
        }

        // Refresh is meaningful only for bearer auth; collapse + hide
        // for any other type so the form stays uncluttered.
        if (refreshGroup) {
            refreshGroup.style.display = authType === 'bearer' ? 'block' : 'none';
            if (authType !== 'bearer') refreshGroup.open = false;
        }
    }

    /**
     * The location list offers what this auth type reads, and nothing a runtime would ignore. A location
     * no longer offered gives way to the first that is, which the source field follows by its own
     * change listener.
     * @returns {boolean} whether this auth type takes a location at all
     */
    function _offerTokenLocations() {
        const authType = document.getElementById('api-auth-type').value;
        const select = document.getElementById('api-token-source-prefix');
        const offered = tokenLocations.filter((location) => location.types.includes(authType));
        if (offered.length === 0) return false;
        const current = select.value;
        select.replaceChildren(...offered.map((location) => QSDom.el('option', { value: location.value, text: location.label })));
        const kept = offered.some((location) => location.value === current);
        select.value = kept ? current : offered[0].value;
        if (!kept) select.dispatchEvent(new Event('change'));
        return true;
    }

    /**
     * Build the refresh-endpoint <select> from apisData (all registered
     * @apiId/endpointId pairs). Called on form open so the list always
     * reflects the current registry.
     */
    function populateRefreshEndpointDropdown(selected) {
        const select = document.getElementById('api-refresh-endpoint');
        if (!select) return;

        const noneText = QSPanelWords.t('apis.form.refreshNone');
        // Drop existing dynamic options but keep the empty default.
        while (select.firstChild) select.removeChild(select.firstChild);
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = noneText;
        select.appendChild(placeholder);

        const refs = [];
        for (const apiId in apisData) {
            if (!Object.prototype.hasOwnProperty.call(apisData, apiId)) continue;
            const endpoints = (apisData[apiId] && apisData[apiId].endpoints) || [];
            for (const ep of endpoints) {
                if (ep && ep.id) refs.push('@' + apiId + '/' + ep.id);
            }
        }
        refs.sort();
        for (const ref of refs) {
            const opt = document.createElement('option');
            opt.value = ref;
            opt.textContent = ref;
            select.appendChild(opt);
        }

        // If the saved value isn't in the current registry (e.g. endpoint
        // was deleted), still surface it so the user sees the staleness.
        if (selected && !refs.includes(selected)) {
            const stale = document.createElement('option');
            stale.value = selected;
            stale.textContent = QSPanelWords.t('apis.form.refreshEndpointMissing', { ref: selected });
            select.appendChild(stale);
        }
    }
    
    /** What the location chosen says: a header's name its own words. */
    function updateTokenSourceWords() {
        const prefix = document.getElementById('api-token-source-prefix').value;
        const isHeader = prefix === 'header';
        document.getElementById('api-token-source-key-label').textContent = QSPanelWords.t(isHeader ? 'apis.form.headerName' : 'apis.form.storageKeyName');
        document.getElementById('api-token-source-hint').textContent = QSPanelWords.t(isHeader ? 'apis.form.headerNameHint' : 'apis.form.storageKeyHint');
        document.getElementById('api-token-source-key').placeholder = isHeader ? 'X-API-Key' : 'authToken';
    }

    /**
     * Validate that a parsed schema has the JSON-Schema shape downstream
     * features expect: an object with a top-level `type`, and `properties`
     * when type is "object". Catches the most common authoring mistake —
     * pasting the whole `{"responseSchema": {...}}` envelope instead of
     * the inner schema. Returns null when OK, or a user-facing error.
     * An empty `properties` comes back from a save as an empty list, because
     * PHP has one empty array, so that reads as the empty map it was.
     */
    function _validateSchemaShape(schema, label) {
        if (schema === null || typeof schema !== 'object' || Array.isArray(schema)) {
            return QSPanelWords.t('apis.schema.mustBeObject', { label: label });
        }
        // Double-wrap detection: the user pasted the outer container.
        if (!schema.type && (schema.responseSchema || schema.requestSchema)) {
            const wrapKey = schema.responseSchema ? 'responseSchema' : 'requestSchema';
            return QSPanelWords.t('apis.schema.doubleWrapped', { label: label, wrapKey: wrapKey });
        }
        if (!schema.type) {
            return QSPanelWords.t('apis.schema.needsType', { label: label });
        }
        const typeIsValid = typeof schema.type === 'string' || Array.isArray(schema.type);
        if (!typeIsValid) {
            return QSPanelWords.t('apis.schema.typeShape', { label: label });
        }
        const isObjectType = schema.type === 'object'
            || (Array.isArray(schema.type) && schema.type.indexOf('object') !== -1);
        const propertiesIsEmptyList = Array.isArray(schema.properties) && schema.properties.length === 0;
        if (isObjectType && !propertiesIsEmptyList
            && (!schema.properties || typeof schema.properties !== 'object' || Array.isArray(schema.properties))) {
            return QSPanelWords.t('apis.schema.needsProperties', { label: label });
        }
        return null;
    }

    async function handleApiSubmit(e) {
        e.preventDefault();
        
        const mode = document.getElementById('api-edit-mode').value;
        
        const apiId = document.getElementById('api-id').value.trim();
        const name = document.getElementById('api-name').value.trim();
        const baseUrl = document.getElementById('api-base-url').value.trim();
        const description = document.getElementById('api-description').value.trim();
        const authType = document.getElementById('api-auth-type').value;
        
        // Build auth config. 'cookie' takes no tokenSource, since the browser owns the session cookie.
        const savedAuth = mode === 'edit' ? apisData[apiId]?.auth : null;
        const auth = _authToSave(savedAuth, authType);
        if (_carriesToken(authType)) {
            if (!tokenSource.key()) {
                showToast(QSPanelWords.t('apis.toast.tokenSourceMissing'), 'error');
                return;
            }
            auth.tokenSource = `${tokenSource.prefix()}:${tokenSource.key()}`;
        }

        // Refresh config (Tier 2). Only collected when type === 'bearer'.
        // Symmetric requirement: the four primary fields move together.
        // responseRefreshTokenPath is optional (only set when the endpoint
        // rotates the refresh token).
        if (authType === 'bearer') {
            const rEndpoint = document.getElementById('api-refresh-endpoint').value.trim();
            const rKey = refreshTokenSource.key();
            const rBody = document.getElementById('api-refresh-body-field').value.trim();
            const rPath = document.getElementById('api-refresh-response-token-path').value.trim();
            const rRefreshPath = document.getElementById('api-refresh-response-refresh-token-path').value.trim();

            const anyRefresh = rEndpoint || rKey || rBody || rPath || rRefreshPath;
            if (anyRefresh) {
                const missing = [];
                if (!rEndpoint) missing.push(QSPanelWords.t('apis.refreshMissing.endpoint'));
                if (!rKey) missing.push(QSPanelWords.t('apis.refreshMissing.storageKey'));
                if (!rBody) missing.push(QSPanelWords.t('apis.refreshMissing.bodyField'));
                if (!rPath) missing.push(QSPanelWords.t('apis.refreshMissing.tokenPath'));
                if (missing.length) {
                    showToast(QSPanelWords.t('apis.toast.refreshIncomplete', { list: QSPanelWords.list(missing, 'unit') }), 'error');
                    return;
                }
                auth.refreshEndpoint = rEndpoint;
                auth.refreshTokenSource = `${refreshTokenSource.prefix()}:${rKey}`;
                auth.refreshTokenBodyField = rBody;
                auth.responseTokenPath = rPath;
                if (rRefreshPath) auth.responseRefreshTokenPath = rRefreshPath;
            }
        }

        // Prepare command params. Always send `auth` — even { type: 'none' }.
        // editApi treats an OMITTED auth as "leave unchanged", so sending
        // undefined on None made a previously-set bearer/apiKey/etc stick
        // (you couldn't switch an API back to None). editApi replaces `auth`
        // whole, and _authToSave() builds it from the form's fields, so this
        // also drops stale tokenSource/refresh fields on downgrade.
        const params = {
            apiId: apiId,
            name: name,
            baseUrl: baseUrl,
            description: description,
            auth: auth
        };

        try {
            let response;
            if (mode === 'edit') {
                response = await QuickSiteAdmin.apiRequest('editApi', 'POST', params);
            } else {
                response = await QuickSiteAdmin.apiRequest('addApi', 'POST', params);
            }

            if (response.ok) {
                // Saved keys that are for another address: the page says them itself, in place of the answer's sentence.
                const moved = response.data?.data?.keysForAnotherAddress || [];
                showToast((moved.length === 0 && response.data?.message) || QSPanelWords.t('apis.toast.apiSaved'), 'success');
                const gone = _authKeysLeft(savedAuth).filter((key) => !(key in auth));
                if (gone.length > 0) showToast(QSPanelWords.t('apis.toast.authKeysDropped', { list: QSPanelWords.list(gone, 'unit') }), 'warning');
                closeApiModal();
                await loadApis();
                _tellMovedKeys(apiId, moved);
            } else {
                showToast(response.data?.message || QSPanelWords.t('apis.toast.apiSaveFailed'), 'error');
            }
        } catch (error) {
            console.error('Failed to save API:', error);
            showToast(QSPanelWords.t('apis.toast.apiSaveFailedDetail', { message: error.message }), 'error');
        }
    }

    /** What a saved `auth` holds that no field of the form shows. */
    function _authKeysLeft(saved) {
        return Object.keys(saved || {}).filter((key) => !AUTH_FORM_KEYS.includes(key));
    }

    /**
     * The `auth` a save starts from, before the form's fields go on it. editApi replaces `auth` whole, so
     * what no field shows is sent back as it was: a cookie API's `csrf`, for one. A new type takes none of
     * it: those keys were written for the old type, and `csrf` under any type but `cookie` is refused.
     */
    function _authToSave(saved, type) {
        const auth = { type: type };
        if (saved?.type === type) {
            _authKeysLeft(saved).forEach((key) => { auth[key] = saved[key]; });
        }
        return auth;
    }

    // =========================================================================
    // Endpoint Modal
    // =========================================================================

    /**
     * Open the endpoint dialog. `firstId` names the field that takes the focus: the id, as a person fills the form, or the
     * response schema a draft from a test was put in.
     */
    function openEndpointModal(mode, apiId, endpointId = null, firstId = 'endpoint-id') {
        if (endpointDialog) return;
        const modal = document.getElementById('modal-endpoint');
        const form = document.getElementById('form-endpoint');
        const title = document.getElementById('modal-endpoint-title');
        const authGroup = document.getElementById('endpoint-auth-group');
        
        form.reset();
        document.getElementById('endpoint-api-id').value = apiId;
        document.getElementById('endpoint-edit-mode').value = mode;
        document.getElementById('endpoint-original-id').value = endpointId || '';

        // Show auth option only if API has authentication configured, or the endpoint its own
        const api = apisData[apiId];
        const apiHasAuth = api?.auth?.type && api.auth.type !== 'none';
        const editedEndpoint = mode === 'edit' ? (api?.endpoints || []).find(ep => ep.id === endpointId) : null;
        const holdsOwnAuth = _showEndpointAuth(editedEndpoint?.auth);
        authGroup.style.display = (apiHasAuth || holdsOwnAuth) ? 'block' : 'none';
        _renderDraftNotes(null);

        // Clear parameter rows; populated either from existing endpoint or left empty.
        const paramRows = document.getElementById('endpoint-params-rows');
        if (paramRows) QSDom.clear(paramRows);

        if (mode === 'edit' && endpointId && apisData[apiId]) {
            const endpoint = (apisData[apiId].endpoints || []).find(ep => ep.id === endpointId);
            if (endpoint) {
                title.textContent = QSPanelWords.t('apis.editEndpoint');
                document.getElementById('endpoint-id').value = endpoint.id;
                document.getElementById('endpoint-method').value = endpoint.method;
                document.getElementById('endpoint-name').value = endpoint.name || '';
                document.getElementById('endpoint-path').value = endpoint.path;
                document.getElementById('endpoint-description').value = endpoint.description || '';
                // An explicit callableFrom value, or empty for auto-derive.
                document.getElementById('endpoint-callable-from').value = endpoint.callableFrom || '';
                document.getElementById('endpoint-request-schema').value =
                    endpoint.requestSchema ? JSON.stringify(endpoint.requestSchema, null, 2) : '';
                document.getElementById('endpoint-response-schema').value =
                    endpoint.responseSchema ? JSON.stringify(endpoint.responseSchema, null, 2) : '';
                // Parameters: array of {name, type?, required?, description?}
                (endpoint.parameters || []).forEach(p => addParamRow(p));
            }
        } else {
            title.textContent = QSPanelWords.t('apis.addEndpoint');
            // New endpoints default to auto-derive.
            document.getElementById('endpoint-callable-from').value = '';
        }

        // Sync the auto-derive preview with the API's current auth type
        // so the user immediately sees what "Auto" would resolve to.
        updateCallableFromAutoPreview();

        endpointDialog = _openDialog(modal, document.getElementById(firstId), closeEndpointModal);
    }

    /** Close the endpoint dialog (its ×, Cancel, Escape, the backdrop, a save): the focus goes back to what opened it. */
    function closeEndpointModal() {
        if (!endpointDialog) return;
        const shown = endpointDialog;
        endpointDialog = null;
        _closeDialog(shown);
    }

    /**
     * The form's auth list shows what the endpoint holds. Absent means "inherit from API", as every
     * runtime reads it. An auth object has an option of its own, which Save keeps: the list has no
     * other words for it. A value that means nothing, which no call goes out under, shows as `none`.
     * @returns {boolean} whether the endpoint holds an auth object of its own
     */
    function _showEndpointAuth(auth) {
        const select = document.getElementById('endpoint-auth');
        Array.from(select.options).filter((option) => option.value === AUTH_OWN).forEach((option) => option.remove());
        if (auth && typeof auth === 'object') {
            select.appendChild(QSDom.el('option', { value: AUTH_OWN, text: QSPanelWords.t('apis.form.authOwn', { type: auth.type || '' }) }));
            select.value = AUTH_OWN;
            return true;
        }
        select.value = !auth ? 'inherit' : (['none', 'inherit', 'required'].includes(auth) ? auth : 'none');
        return false;
    }

    /**
     * Refresh the "Auto resolves to: <value>" hint shown when the
     * callableFrom select is set to the empty (Auto) option. Reads
     * the parent API's SAVED auth type from apisData[apiId] (not the
     * API edit form, which is a separate modal and not open while
     * the endpoint modal is) and applies the same derivation rule as
     * ApiEndpointManager::deriveCallableFrom server-side: 'apiKey' →
     * 'server'; everything else → 'both'. By design: DESIGN_DECISIONS.md
     * "`callableFrom` auto-derive from auth type".
     */
    function updateCallableFromAutoPreview() {
        const select  = document.getElementById('endpoint-callable-from');
        const preview = document.getElementById('callable-from-auto-preview');
        const valueEl = document.getElementById('callable-from-auto-value');
        if (!select || !preview || !valueEl) return;

        // Read from the parent API's STORED auth type. The endpoint
        // modal carries the parent API id in a hidden field — read it
        // and look up the saved auth.type. Fallback to 'none' when the
        // API has no auth declared (matches server-side default). An
        // endpoint's own auth object decides instead, as it does on the
        // server (qs_api_effective_callable_from()).
        const apiId = document.getElementById('endpoint-api-id')?.value;
        const api = (apiId && apisData) ? apisData[apiId] : null;
        const endpointId = document.getElementById('endpoint-original-id')?.value;
        const ownAuth = (api?.endpoints || []).find(ep => ep.id === endpointId)?.auth;
        const authType = ((ownAuth && typeof ownAuth === 'object') ? ownAuth.type : api?.auth?.type) || 'none';
        const derived  = (authType === 'apiKey') ? 'server' : 'both';
        // The value Auto resolves to, in words: callableFromResolves.server or .both.
        valueEl.textContent = QSPanelWords.t('apis.form.callableFromResolves.' + derived);

        // Show the preview only when the select is on "Auto" (empty value).
        preview.style.display = (select.value === '') ? '' : 'none';
    }

    // -------------------------------------------------------------------------
    // Parameter rows (for endpoints with :placeholders or query-string params)
    // -------------------------------------------------------------------------

    const PARAM_TYPES = ['string', 'number', 'integer', 'boolean'];

    /**
     * A parameter row shows its name, type and Required. A stored parameter holds what an import or a hand edit gave it (its
     * `description` among them, which the form does not show): the row keeps the stored parameter and Save
     * starts from it, as the API form keeps its auth (AUTH_FORM_KEYS), so a save never drops a key it never showed.
     */
    const _paramRowStored = new WeakMap();

    function addParamRow(existing) {
        const rows = document.getElementById('endpoint-params-rows');
        if (!rows) return;
        const row = QSDom.el('div', { class: 'apis-param-row' });
        if (existing && typeof existing === 'object') _paramRowStored.set(row, existing);

        const typeSelect = QSDom.el('select', { class: 'admin-input apis-param-row__type' });
        PARAM_TYPES.forEach(type => {
            const opt = document.createElement('option');
            opt.value = type;
            opt.textContent = type;
            if (existing?.type === type) opt.selected = true;
            typeSelect.appendChild(opt);
        });

        const requiredInput = QSDom.el('input', {
            type: 'checkbox', class: 'apis-param-row__required-input'
        });
        requiredInput.checked = !!existing?.required;

        const requiredLabel = QSPanelWords.t('apis.form.paramRequired');
        const removeLabel = QSPanelWords.t('common.delete');

        row.appendChild(QSDom.el('input', {
            type: 'text',
            class: 'admin-input apis-param-row__name',
            placeholder: QSPanelWords.t('apis.form.paramName'),
            value: existing?.name || ''
        }));
        row.appendChild(typeSelect);
        row.appendChild(QSDom.el('label', {
            class: 'apis-param-row__required', title: requiredLabel
        }, [
            requiredInput,
            QSDom.el('span', { text: requiredLabel })
        ]));
        row.appendChild(QSControls.removeRow(removeLabel, null, { className: 'apis-param-row__delete' }));

        rows.appendChild(row);
    }

    // Delegated click handler — survives any innerHTML rebuilds and
    // doesn't depend on per-row closure captures (the per-row attach
    // was unreliable in some browsers when the row was re-inserted).
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.apis-param-row__delete');
        if (!btn) return;
        // Guard: only handle clicks inside the endpoint params editor.
        if (!btn.closest('#endpoint-params-rows')) return;
        e.preventDefault();
        e.stopPropagation();
        const row = btn.closest('.apis-param-row');
        if (row) row.remove();
    });

    function collectParamRows() {
        const rows = document.querySelectorAll('#endpoint-params-rows .apis-param-row');
        const out = [];
        rows.forEach(r => {
            const name = r.querySelector('.apis-param-row__name').value.trim();
            if (!name) return; // empty rows are dropped silently
            // The stored parameter, its keys in their order, with what the row shows put over it.
            out.push(Object.assign({}, _paramRowStored.get(r) || {}, {
                name,
                type: r.querySelector('.apis-param-row__type').value,
                required: r.querySelector('.apis-param-row__required-input').checked
            }));
        });
        return out;
    }

    async function handleEndpointSubmit(e) {
        e.preventDefault();
        
        const apiId = document.getElementById('endpoint-api-id').value;
        const mode = document.getElementById('endpoint-edit-mode').value;
        const originalId = document.getElementById('endpoint-original-id').value;
        
        const endpointId = document.getElementById('endpoint-id').value.trim();
        const method = document.getElementById('endpoint-method').value;
        const name = document.getElementById('endpoint-name').value.trim();
        const path = document.getElementById('endpoint-path').value.trim();
        const description = document.getElementById('endpoint-description').value.trim();
        
        // Only get auth value if API has auth configured. An auth object of its own is kept as it is.
        const api = apisData[apiId];
        const apiHasAuth = api?.auth?.type && api.auth.type !== 'none';
        const authChoice = document.getElementById('endpoint-auth').value;
        const keepsOwnAuth = authChoice === AUTH_OWN;
        const auth = apiHasAuth ? authChoice : null;

        // Parse schemas
        let requestSchema = null;
        let responseSchema = null;
        
        try {
            const reqSchemaText = document.getElementById('endpoint-request-schema').value.trim();
            if (reqSchemaText) {
                requestSchema = JSON.parse(reqSchemaText);
                const shapeErr = _validateSchemaShape(requestSchema, QSPanelWords.t('apis.schema.request'));
                if (shapeErr) {
                    showToast(shapeErr, 'error');
                    return;
                }
            }
        } catch (err) {
            showToast(QSPanelWords.t('apis.toast.invalidRequestSchema'), 'error');
            return;
        }

        try {
            const resSchemaText = document.getElementById('endpoint-response-schema').value.trim();
            if (resSchemaText) {
                responseSchema = JSON.parse(resSchemaText);
                const shapeErr = _validateSchemaShape(responseSchema, QSPanelWords.t('apis.schema.response'));
                if (shapeErr) {
                    showToast(shapeErr, 'error');
                    return;
                }
            }
        } catch (err) {
            showToast(QSPanelWords.t('apis.toast.invalidResponseSchema'), 'error');
            return;
        }

        // Collect parameter rows (name + type + required); skip empty-name rows.
        const parameters = collectParamRows();

        // Send explicit empties (not undefined) for the managed optional
        // fields. JSON.stringify keeps '' and [] but strips undefined —
        // dropping the key was what hid clears before (the backend then
        // merged and the old value survived). The backend treats an empty
        // value as "remove the key" (absent = default/none), so clearing
        // a field in the editor now actually clears it.
        const endpoint = {
            id: endpointId,
            method: method,
            name: name,
            path: path,
            description: description,
            // Send the explicit picker value,
            // including 'none'. Previously 'none' was collapsed to '' which
            // the backend's normalizer strips entirely, making "explicit
            // public" indistinguishable from "auth field absent" (which
            // serverFetch interprets as "inherit from API"). Persisting
            // 'none' literally lets downstream consumers — including the
            // resolver's cache-eligibility check — see the author's intent.
            // Other inherited string values stay literal; an empty
            // picker value (no selection) still strips the field.
            auth: auth || '',
            parameters: parameters,
            requestSchema: requestSchema || '',
            responseSchema: responseSchema || '',
            // Empty string = auto-derive (backend
            // drops the key); explicit 'client'/'server'/'both' persists.
            callableFrom: document.getElementById('endpoint-callable-from').value || ''
        };
        if (keepsOwnAuth) delete endpoint.auth;

        // Build editApi params
        const params = { apiId: apiId };
        
        if (mode === 'edit') {
            const { id, ...updates } = endpoint;
            if (originalId !== endpointId) {
                // ID changed → atomic server-side rename. The backend preserves
                // the endpoint's own fields (unmanaged kept via merge, managed
                // overlaid from `updates`) AND re-points every external reference
                // (interactions, page events, refreshEndpoint) from the old id
                // to the new one — no delete+add, no data loss.
                params.renameEndpoint = { from: originalId, to: endpointId, updates: updates };
            } else {
                // Same ID - field edit only.
                params.editEndpoint = { id: endpointId, updates: updates };
            }
        } else {
            params.addEndpoint = endpoint;
        }

        try {
            const response = await QuickSiteAdmin.apiRequest('editApi', 'POST', params);

            if (response.ok) {
                showToast(response.data?.message || QSPanelWords.t('apis.toast.endpointSaved'), 'success');
                closeEndpointModal();
                loadApis();
            } else {
                showToast(response.data?.message || QSPanelWords.t('apis.toast.endpointSaveFailed'), 'error');
            }
        } catch (error) {
            console.error('Failed to save endpoint:', error);
            showToast(QSPanelWords.t('apis.toast.endpointSaveFailedDetail', { message: error.message }), 'error');
        }
    }

    // =========================================================================
    // Delete Operations
    // =========================================================================

    /**
     * An API's delete, asked first: the question names the API, its endpoints and the keys that go with it, the red button
     * says the verb. Keys the server could not remove are said, until the warning is closed.
     */
    async function promptDeleteApi(apiId) {
        const api = apisData[apiId];
        const name = api?.name || apiId;
        const endpointCount = (api?.endpoints || []).length;
        const message = [
            endpointCount > 0 ? QSPanelWords.count('apis.confirm.deleteApiEndpoints', endpointCount) : '',
            KEY_SETS.some((set) => api?.keys[set]?.saved) ? QSPanelWords.t('apis.confirm.deleteApiKeys') : ''
        ].filter(Boolean).join(' ');
        let keysLeft = false;
        let unread = false;
        await _askDelete(QSPanelWords.t('apis.confirm.deleteApi', { name: name }), message,
            () => QuickSiteAdmin.apiRequest('deleteApi', 'DELETE', { apiId: apiId }),
            (answer) => {
                unread = !!answer?.data?.keys_unreadable;
                keysLeft = unread || answer?.data?.keysNotRemoved === true;
                return keysLeft ? '' : answer?.message;
            });
        if (keysLeft) showToast(QSPanelWords.t(unread ? 'apis.keys.notRemovedUnknown' : 'apis.keys.notRemoved', { name: name }), 'warning', 0);
    }

    /** An endpoint's delete, asked first. */
    function promptDeleteEndpoint(apiId, endpointId) {
        const api = apisData[apiId];
        const endpoint = (api?.endpoints || []).find(ep => ep.id === endpointId);
        return _askDelete(QSPanelWords.t('apis.confirm.deleteEndpoint', { name: endpoint?.name || endpointId }), '',
            () => QuickSiteAdmin.apiRequest('editApi', 'POST', { apiId: apiId, deleteEndpoint: endpointId }));
    }

    /**
     * A delete in the panel's one confirm: `send` runs on the verb, the dialog open; a refusal stays in it in the server's
     * words, and the list is drawn again before it closes, so the focus goes to the next one of its kind. `words` reads what
     * to say from the answer, '' for the page's own words.
     */
    async function _askDelete(title, message, send, words = (answer) => answer?.message) {
        let said = '';
        const done = await QuickSiteUtils.confirm(message, {
            title: title,
            type: 'danger',
            confirmText: QSPanelWords.t('apis.confirm.delete'),
            action: async () => {
                const response = await send();
                if (!response.ok) return { ok: false, message: response.data?.message || QSPanelWords.t('apis.toast.deleteFailed') };
                said = words(response.data) || QSPanelWords.t('apis.toast.deleted');
                await loadApis();
                return true;
            }
        });
        if (done) showToast(said, 'success');
    }

    // =========================================================================
    // Test Endpoint
    // =========================================================================

    function openTestModal(apiId, endpointId) {
        if (testDialog) return;
        const api = apisData[apiId];
        const endpoint = (api?.endpoints || []).find(ep => ep.id === endpointId);
        
        if (!api || !endpoint) {
            showToast(QSPanelWords.t('apis.toast.endpointNotFound'), 'error');
            return;
        }

        currentTestEndpoint = { apiId, endpointId, api, endpoint };

        // What a call to this endpoint carries
        const effectiveAuth = _endpointAuthLabel(api, endpoint);

        // Show request info
        const fullUrl = api.baseUrl.replace(/\/$/, '') + endpoint.path;
        const requestInfo = document.getElementById('test-request-info');
        QSDom.clear(requestInfo);
        requestInfo.appendChild(QSDom.el('strong', { text: endpoint.method }));
        requestInfo.appendChild(document.createTextNode(' ' + fullUrl));
        if (effectiveAuth) {
            requestInfo.appendChild(QSDom.el('br'));
            requestInfo.appendChild(QSDom.el('small', {
                text: QSPanelWords.t('apis.authBadgeTitle', { type: effectiveAuth })
            }));
        }

        // Show/hide body/query based on method
        const hasBody = ['POST', 'PUT', 'PATCH'].includes(endpoint.method);
        document.getElementById('test-body-group').style.display = hasBody ? 'block' : 'none';
        document.getElementById('test-query-group').style.display = 'block';

        // Always reset both textareas first
        document.getElementById('test-request-body').value = '';
        document.getElementById('test-query-params').value = '';

        // Generate inputs for :placeholders in the path, plus form fields from schema
        generateTestPathParams(endpoint);
        generateTestForm(endpoint, hasBody);
        _renderTestKey(api, endpoint);

        // Pre-fill raw JSON with example from schema
        if (endpoint.requestSchema) {
            const example = schemaToExample(endpoint.requestSchema);
            if (hasBody) {
                document.getElementById('test-request-body').value = JSON.stringify(example, null, 2);
            } else {
                document.getElementById('test-query-params').value = JSON.stringify(example, null, 2);
            }
        }
        
        // Reset response
        QSDom.clear(document.getElementById('test-response-status'));
        document.getElementById('test-response-time').textContent = '';
        _setResponseKey('');
        _setResponseBody(QSDom.el('span', {
            text: QSPanelWords.t('apis.test.noResponse')
        }));
        _renderDraftOffer(null);

        // The request's first field, as a person fills it; an endpoint that takes none starts at Run.
        const box = document.getElementById('modal-test');
        const first = box.querySelector('#test-path-params-form [data-path-param], #test-params-form [data-field]')
            || document.getElementById('btn-run-test');
        testDialog = _openDialog(box, first, closeTestModal);
    }

    /** Close the Test dialog (its ×, Escape, the backdrop, a draft taken to the endpoint form). A key typed for a test goes with it. */
    function closeTestModal() {
        if (!testDialog) return;
        const shown = testDialog;
        testDialog = null;
        _closeDialog(shown);
        QSDom.clear(document.getElementById('test-key'));
    }

    /**
     * The API key a test goes with, for an endpoint that asks for one: whether the project's saved preview key does, then a
     * fold to type one for this test alone, which the dialog keeps nowhere but in its field. A test that has none is not
     * sent, and its answer says why.
     */
    function _renderTestKey(api, endpoint) {
        const box = document.getElementById('test-key');
        QSDom.clear(box);
        if (_endpointAuthType(api, endpoint) !== 'apiKey') return;
        const sent = api.keys.preview.sent;
        box.appendChild(QSDom.el('p', {
            class: 'admin-hint' + (sent ? '' : ' admin-hint--warning'), text: QSPanelWords.t(sent ? 'apis.test.key.used' : 'apis.test.key.none')
        }));
        box.appendChild(QSDom.el('details', { class: 'admin-details apis-test-details' }, [
            QSDom.el('summary', { class: 'admin-details__summary', text: QSPanelWords.t('apis.test.key.type') }),
            QSDom.el('div', { class: 'apis-test-details-content' }, [
                QSDom.el('input', {
                    type: 'password', class: 'admin-input', id: 'test-key-typed', autocomplete: 'new-password',
                    placeholder: QSPanelWords.t('apis.keys.paste'), 'aria-label': QSPanelWords.t('apis.test.key.type')
                }),
                QSDom.el('p', { class: 'admin-hint', text: QSPanelWords.t('apis.test.key.typeHint') })
            ])
        ]));
    }


    /** Why a test that asks for an API key is not sent, by the reason testApiEndpoint gives; '' for one with no words here. */
    function _noKeyWords(reason, addresses) {
        const word = 'apis.test.noKey.' + reason;
        return QSPanelWords.has(word) ? QSPanelWords.t(word, addresses) : '';
    }
    
    /**
     * Render an input per :placeholder in the endpoint path so the user
     * can fill them in before running the test. Inputs sit in the
     * `#test-path-params-form` container, separate from the schema form.
     *
     * Uses `endpoint.parameters` for type / required metadata when the
     * placeholder name matches a declared parameter. Unknown placeholders
     * default to string + optional.
     */
    function generateTestPathParams(endpoint) {
        let container = document.getElementById('test-path-params-form');
        if (!container) {
            // First time: lazily insert the container above the schema form.
            const paramsForm = document.getElementById('test-params-form');
            if (!paramsForm) return;
            container = document.createElement('div');
            container.id = 'test-path-params-form';
            paramsForm.parentNode.insertBefore(container, paramsForm);
        }

        const path = endpoint.path || '';
        const placeholders = [...path.matchAll(/:([a-zA-Z][a-zA-Z0-9_]*)/g)].map(m => m[1]);

        if (placeholders.length === 0) {
            container.replaceChildren();
            container.style.display = 'none';
            return;
        }

        // Build a map from declared parameters for type / required hints
        const declared = {};
        (endpoint.parameters || []).forEach(p => { if (p && p.name) declared[p.name] = p; });

        const group = QSDom.el('div', { class: 'admin-test-params' });
        for (const name of placeholders) {
            const def = declared[name] || {};
            const type = def.type || 'string';
            const fieldId = `test-pathparam-${name}`;
            const inputType = (type === 'integer' || type === 'number') ? 'number' : 'text';

            const label = QSDom.el('label', {
                class: 'admin-label', for: fieldId
            }, [
                ':' + name + ' ',
                QSDom.el('small', { text: '(' + type + ')' })
            ]);
            if (def.required) {
                label.appendChild(document.createTextNode(' '));
                label.appendChild(QSDom.el('span', { text: '*' }));
            }

            const input = QSDom.el('input', {
                type: inputType,
                class: 'admin-input admin-input--sm',
                id: fieldId,
                'data-path-param': name
            });
            if (type === 'integer') input.setAttribute('step', '1');
            else if (type === 'number') input.setAttribute('step', 'any');

            group.appendChild(QSDom.el('div', {
                class: 'admin-form-group admin-form-group--compact'
            }, [label, input]));
        }

        QSDom.clear(container);
        container.appendChild(QSDom.el('h4', {
            class: 'apis-test-section-title', text: QSPanelWords.t('apis.form.pathParameters')
        }));
        container.appendChild(group);
        container.style.display = '';
    }

    /**
     * Read the path-param inputs back into a plain object.
     * Empty values are dropped (left as `:name` literals at the server).
     */
    function collectTestPathParams() {
        const out = {};
        document.querySelectorAll('#test-path-params-form [data-path-param]').forEach(el => {
            const name = el.dataset.pathParam;
            const v = el.value;
            if (v !== '' && v !== null && v !== undefined) {
                out[name] = v;
            }
        });
        return out;
    }

    /**
     * Generate form fields from endpoint's requestSchema
     */
    function generateTestForm(endpoint, hasBody) {
        const container = document.getElementById('test-params-form');
        const schema = endpoint.requestSchema;
        
        if (!schema || !schema.properties || Object.keys(schema.properties).length === 0) {
            QSDom.clear(container);
            container.appendChild(QSDom.el('p', {
                class: 'admin-hint', text: QSPanelWords.t('apis.test.noSchemaParams')
            }));
            return;
        }

        const required = schema.required || [];
        const group = QSDom.el('div', { class: 'admin-test-params' });

        for (const [fieldName, fieldDef] of Object.entries(schema.properties)) {
            const isRequired = required.includes(fieldName);
            const fieldType = fieldDef.type || 'string';
            const fieldId = `test-param-${fieldName}`;

            const label = QSDom.el('label', {
                class: 'admin-label', for: fieldId, text: fieldName
            });
            if (isRequired) {
                label.appendChild(document.createTextNode(' '));
                label.appendChild(QSDom.el('span', { text: '*' }));
            }

            const wrapper = QSDom.el('div', {
                class: 'admin-form-group admin-form-group--compact'
            }, [label]);

            // Generate field based on type
            if (fieldDef.enum && fieldDef.enum.length > 0) {
                // Enum → Select
                const select = QSDom.el('select', {
                    class: 'admin-input admin-input--sm', id: fieldId,
                    'data-field': fieldName, 'data-type': fieldType
                });
                if (!isRequired) {
                    QSDom.setSelectPlaceholder(select, QSPanelWords.t('apis.test.selectPlaceholder'));
                }
                for (const opt of fieldDef.enum) {
                    const option = document.createElement('option');
                    option.value = opt;
                    option.textContent = opt;
                    if (opt === fieldDef.default) option.selected = true;
                    select.appendChild(option);
                }
                wrapper.appendChild(select);
            } else if (fieldType === 'boolean') {
                // Boolean → Checkbox
                const cb = QSDom.el('input', {
                    type: 'checkbox', id: fieldId,
                    'data-field': fieldName, 'data-type': 'boolean'
                });
                cb.checked = fieldDef.default === true;
                wrapper.appendChild(QSDom.el('label', { class: 'admin-checkbox' }, [
                    cb, QSDom.el('span', { text: QSPanelWords.t('common.yes') })
                ]));
            } else if (fieldType === 'integer' || fieldType === 'number') {
                // Number → Number input
                const input = QSDom.el('input', {
                    type: 'number', class: 'admin-input admin-input--sm', id: fieldId,
                    'data-field': fieldName, 'data-type': fieldType,
                    value: fieldDef.default !== undefined ? fieldDef.default : '',
                    step: fieldType === 'integer' ? '1' : 'any'
                });
                if (fieldDef.minimum !== undefined) input.setAttribute('min', fieldDef.minimum);
                if (fieldDef.maximum !== undefined) input.setAttribute('max', fieldDef.maximum);
                wrapper.appendChild(input);
            } else if (fieldType === 'array') {
                // Array → one comma-separated input
                wrapper.appendChild(QSDom.el('input', {
                    type: 'text', class: 'admin-input admin-input--sm', id: fieldId,
                    'data-field': fieldName, 'data-type': 'array',
                    placeholder: QSPanelWords.t('apis.test.arrayPlaceholder')
                }));
                wrapper.appendChild(QSDom.el('p', {
                    class: 'admin-hint', text: QSPanelWords.t('apis.test.arrayHint')
                }));
            } else {
                // String → Input if short (maxLength < 255), textarea otherwise
                const maxLen = fieldDef.maxLength;
                const placeholder = fieldDef.format
                    ? QSPanelWords.t('apis.test.formatPlaceholder', { format: fieldDef.format })
                    : '';
                if (maxLen && maxLen < 255) {
                    wrapper.appendChild(QSDom.el('input', {
                        type: 'text', class: 'admin-input admin-input--sm', id: fieldId,
                        'data-field': fieldName, 'data-type': 'string',
                        placeholder: placeholder, maxlength: maxLen
                    }));
                } else {
                    wrapper.appendChild(QSDom.el('textarea', {
                        class: 'admin-input admin-input--sm', id: fieldId,
                        'data-field': fieldName, 'data-type': 'string',
                        rows: '3', placeholder: placeholder
                    }));
                }
            }

            group.appendChild(wrapper);
        }

        QSDom.clear(container);
        container.appendChild(group);

        // Add event listeners to sync with raw JSON
        container.querySelectorAll('[data-field]').forEach(field => {
            const eventType = field.type === 'checkbox' ? 'change' : 'input';
            field.addEventListener(eventType, updateRawJsonFromForm);
        });
    }
    
    /**
     * Collect form data and update raw JSON textareas
     */
    function updateRawJsonFromForm() {
        if (!currentTestEndpoint) return;
        
        const container = document.getElementById('test-params-form');
        const fields = container.querySelectorAll('[data-field]');
        const data = {};
        
        fields.forEach(field => {
            const name = field.dataset.field;
            const type = field.dataset.type;
            let value;
            
            if (field.type === 'checkbox') {
                value = field.checked;
            } else if (type === 'integer') {
                value = field.value ? parseInt(field.value, 10) : undefined;
            } else if (type === 'number') {
                value = field.value ? parseFloat(field.value) : undefined;
            } else if (type === 'boolean') {
                value = field.value === 'true';
            } else if (type === 'array') {
                value = field.value ? field.value.split(',').map(s => s.trim()).filter(s => s) : undefined;
            } else {
                value = field.value || undefined;
            }
            
            if (value !== undefined && value !== '') {
                data[name] = value;
            }
        });
        
        const json = Object.keys(data).length > 0 ? JSON.stringify(data, null, 2) : '';
        
        // Update appropriate textarea based on method
        const hasBody = ['POST', 'PUT', 'PATCH'].includes(currentTestEndpoint.endpoint.method);
        if (hasBody) {
            document.getElementById('test-request-body').value = json;
        } else {
            document.getElementById('test-query-params').value = json;
        }
    }
    
    /**
     * Sync form fields from raw JSON (when user edits raw JSON)
     */
    function syncFormFromRawJson(e) {
        // Only sync if user is editing raw JSON directly
        // We could implement this but it adds complexity - for now just leave form as-is
    }
    
    /**
     * Load auth token for an API
     */
    function loadAuthToken(apiId) {
        try {
            const key = _authTokensKey();
            if (!key) return '';
            const tokens = JSON.parse(localStorage.getItem(key) || '{}');
            const name = _tokenName(apiId, apisData[apiId]);
            return Object.prototype.hasOwnProperty.call(tokens, name) ? (tokens[name] || '') : '';
        } catch (e) {
            return '';
        }
    }

    /**
     * The name an API's token is kept under: its id for the API's own auth, and its id with the type for the auth of an
     * endpoint of its own, so that one is never read as the other.
     */
    function _tokenName(apiId, api) {
        return _takesToken(api.auth?.type || 'none') ? apiId : apiId + '/' + _tokenRowType(api);
    }

    /**
     * This browser keeps the tokens of the rows the list shows and nothing else: one under another name is removed, of an API
     * that takes none here or that is gone. An API key is the project's, kept by the server: one lying here is read by nothing.
     */
    function _forgetTokens(apis) {
        try {
            const key = _authTokensKey();
            const text = key ? localStorage.getItem(key) : null;
            if (text === null) return;
            const names = Object.keys(apis).filter((apiId) => _tokenRowType(apis[apiId])).map((apiId) => _tokenName(apiId, apis[apiId]));
            let tokens = {};
            try {
                tokens = JSON.parse(text) || {};
            } catch (e) {
                // No list of tokens: nothing in it can be read, so nothing of it is kept.
            }
            const kept = Object.entries(tokens).filter(([name]) => names.includes(name));
            if (kept.length === 0) localStorage.removeItem(key);
            else if (kept.length < Object.keys(tokens).length) localStorage.setItem(key, JSON.stringify(Object.fromEntries(kept)));
        } catch (e) {
            // A browser that refuses its storage to the page keeps no token either.
        }
    }
    
    /**
     * Where the tokens typed for the Test panel are kept: the panel's own key, one per project. One
     * project's test never sends a token typed for another's API of the same id, and no page reaches them:
     * every name a page uses starts `qsp_`. No project, no key.
     * @returns {?string}
     */
    function _authTokensKey() {
        const project = window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.currentProject;
        return project ? QuickSiteStorageKeys.apiAuthTokens + ':' + project : null;
    }

    /**
     * Toggle token visibility in API card
     */
    function toggleTokenVisibility(e) {
        const btn = e.currentTarget;
        const card = btn.closest('.api-card');
        if (!card) return;
        const input = card.querySelector('.api-auth-token__input');
        if (!input) return;
        const iconEye = btn.querySelector('.icon-eye');
        const iconEyeOff = btn.querySelector('.icon-eye-off');
        
        if (input.type === 'password') {
            input.type = 'text';
            if (iconEye) iconEye.style.display = 'none';
            if (iconEyeOff) iconEyeOff.style.display = '';
        } else {
            input.type = 'password';
            if (iconEye) iconEye.style.display = '';
            if (iconEyeOff) iconEyeOff.style.display = 'none';
        }
    }
    
    /**
     * Save auth token from API card
     */
    function saveApiAuthToken(e) {
        const btn = e.currentTarget;
        const apiId = btn.dataset.api;
        const card = btn.closest('.api-card');
        const input = card.querySelector('.api-auth-token__input');
        const token = input.value.trim();

        try {
            const key = _authTokensKey();
            if (!key) {
                showToast(QSPanelWords.t('apis.toast.tokenSaveFailed'), 'error');
                return;
            }
            const tokens = JSON.parse(localStorage.getItem(key) || '{}');
            const name = _tokenName(apiId, apisData[apiId]);
            if (token) {
                tokens[name] = token;
            } else {
                delete tokens[name];
            }
            localStorage.setItem(key, JSON.stringify(tokens));
            showToast(QSPanelWords.t(token ? 'apis.toast.tokenSaved' : 'apis.toast.tokenCleared'), 'success');
        } catch (e) {
            showToast(QSPanelWords.t('apis.toast.tokenSaveFailed'), 'error');
        }
    }

    async function runTest() {
        if (!currentTestEndpoint) return;
        
        const { apiId, endpointId } = currentTestEndpoint;
        const btn = document.getElementById('btn-run-test');
        
        // Get auth token from API card (not test modal)
        const api = apisData[apiId];
        const endpoint = (api?.endpoints || []).find(ep => ep.id === endpointId);

        // Send one only if a call to this endpoint would carry one
        let authToken = null;
        const authType = _endpointAuthType(api, endpoint);
        if (_takesToken(authType)) {
            // Get token from API card's token input (if visible)
            const apiCardTokenInput = document.querySelector('.api-auth-token__input[data-api="' + _cssEscape(apiId) + '"]');
            authToken = apiCardTokenInput?.value.trim() || loadAuthToken(apiId) || '';
        } else if (authType === 'apiKey') {
            // The one typed for this test; with none, the server sends the project's own.
            authToken = document.getElementById('test-key-typed')?.value.trim() || '';
        }

        // Parse body if present
        let body = null;
        const bodyText = document.getElementById('test-request-body').value.trim();
        if (bodyText) {
            try {
                body = JSON.parse(bodyText);
            } catch (err) {
                showToast(QSPanelWords.t('apis.toast.invalidBodyJson'), 'error');
                return;
            }
        }

        // Parse query params
        let queryParams = null;
        const queryText = document.getElementById('test-query-params').value.trim();
        if (queryText) {
            try {
                queryParams = JSON.parse(queryText);
            } catch (err) {
                showToast(QSPanelWords.t('apis.toast.invalidQueryJson'), 'error');
                return;
            }
        }

        QSDom.setButtonBusy(btn, QSPanelWords.t('apis.test.testing'));

        _renderDraftOffer(null);
        QSDom.clear(document.getElementById('test-response-status'));
        document.getElementById('test-response-time').textContent = QSPanelWords.t('apis.test.executing');
        _setResponseKey('');
        _setResponseBody(QSDom.el('span', {
            text: QSPanelWords.t('apis.test.waiting')
        }));

        // Collect :placeholder values for path substitution
        const pathParams = collectTestPathParams();

        try {
            const params = {
                apiId: apiId,
                endpointId: endpointId,
                testData: body,
                queryParams: queryParams,
                pathParams: Object.keys(pathParams).length > 0 ? pathParams : undefined,
                authToken: authToken || undefined,
                // An API key typed here is for the server this page shows, and the command sends it to no other.
                origin: (authType === 'apiKey' && authToken && api.keys.origin) || undefined
            };

            const response = await QuickSiteAdmin.apiRequest('testApiEndpoint', 'POST', params);

            if (response.ok && response.data?.data) {
                const testResult = response.data.data;
                const statusCode = testResult.response?.status;
                const statusClass = statusCode >= 200 && statusCode < 300 
                    ? 'admin-badge--success' 
                    : 'admin-badge--danger';
                
                _setResponseStatus(String(statusCode || QSPanelWords.t('apis.test.noStatus')), statusClass);
                document.getElementById('test-response-time').textContent =
                    testResult.timing?.duration_ms ? `${testResult.timing.duration_ms}ms` : '';
                _setResponseKey(testResult.request?.key);

                // Format response body
                const responseBody = testResult.response?.body;
                if (responseBody !== undefined && responseBody !== null && responseBody !== '') {
                    let text;
                    try {
                        const parsed = typeof responseBody === 'string' ? JSON.parse(responseBody) : responseBody;
                        text = JSON.stringify(parsed, null, 2);
                    } catch {
                        text = String(responseBody);
                    }
                    _setResponseBody(QSDom.el('pre', { text: text }));
                } else {
                    _setResponseBody(QSDom.el('span', {
                        text: QSPanelWords.t('apis.test.emptyResponse')
                    }));
                }
                _renderDraftOffer(testResult);
            } else if (response.data?.code === 'api.error.no_key' && _noKeyWords(response.data.data?.reason)) {
                document.getElementById('test-response-time').textContent = '';
                _setResponseStatus(QSPanelWords.t('apis.test.notSent'), 'admin-badge--warning');
                _setResponseBody(QSDom.el('p', { text: _noKeyWords(response.data.data.reason, response.data.data) }));
            } else {
                _setResponseStatus(QSPanelWords.t('apis.test.errorBadge'), 'admin-badge--danger');
                _setResponseBody(QSDom.el('pre', {
                    text: response.data?.message || QSPanelWords.t('apis.test.requestFailed')
                }));
            }
        } catch (error) {
            console.error('Test failed:', error);
            _setResponseStatus(QSPanelWords.t('apis.test.errorBadge'), 'admin-badge--danger');
            _setResponseBody(QSDom.el('pre', {
                text: error.message
            }));
        } finally {
            btn.disabled = false;
            QSDom.clear(btn);
            btn.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.play, 16));
            btn.appendChild(document.createTextNode(' ' + QSPanelWords.t('apis.test.run')));
        }
    }

    // -------------------------------------------------------------------------
    // A test response becomes a draft response schema
    // -------------------------------------------------------------------------

    /**
     * What the Test panel offers under an answer. A test that answered 2xx with a JSON body offers its
     * draft; a failed call, an error's body and a non-JSON body offer nothing, because an error's
     * shape is not the response's. A JSON answer with nothing to draft from says so.
     *
     * @param {?Object} testResult testApiEndpoint's data; null clears the offer
     */
    function _renderDraftOffer(testResult) {
        const box = document.getElementById('test-draft-offer');
        QSDom.clear(box);
        box.style.display = 'none';
        const response = testResult?.response;
        if (!testResult?.success || response?.isJson !== true) return;
        const draft = window.QSApiImport.draftResponseSchema(response.body);
        box.style.display = '';
        if (!draft.schema) {
            box.appendChild(QSDom.el('p', { class: 'admin-hint', text: QSPanelWords.t('apis.draft.nothing') }));
            return;
        }
        box.appendChild(QSDom.el('button', {
            type: 'button',
            class: 'admin-btn',
            id: 'btn-use-draft',
            text: QSPanelWords.t('apis.draft.offer'),
            onClick: () => _useDraft(draft)
        }));
        box.appendChild(QSDom.el('p', { class: 'admin-hint', text: QSPanelWords.t('apis.draft.offerHint') }));
    }

    /**
     * Hand a draft from the test modal to the endpoint form: the test modal closes and the form opens
     * with the draft in its response schema field, unsaved. Saving is the author's own act, through
     * the form's own Save and checks; Cancel leaves everything as it was. A schema already saved is
     * replaced in the field only on the author's yes; on a no, the test stays as it is.
     */
    async function _useDraft(draft) {
        const { apiId, endpointId } = currentTestEndpoint;
        const saved = (apisData[apiId]?.endpoints || []).find(ep => ep.id === endpointId)?.responseSchema;
        if (saved) {
            const replace = await QuickSiteUtils.confirm(QSPanelWords.t('apis.draft.replaceQuestion'), {
                title: QSPanelWords.t('apis.draft.replaceTitle'),
                confirmText: QSPanelWords.t('apis.draft.replaceConfirm')
            });
            if (!replace) return;
        }
        closeTestModal();
        // The form opens at the field the draft goes in.
        openEndpointModal('edit', apiId, endpointId, 'endpoint-response-schema');
        const field = document.getElementById('endpoint-response-schema');
        field.value = JSON.stringify(draft.schema, null, 2);
        validateJsonField(field, 'response-schema-status');
        _renderDraftNotes(draft);
    }

    /**
     * One line of a draft's notes: what it could not tell, then each path it could not tell it of, each in a <code>,
     * listed as the panel's language lists them (Intl.ListFormat's parts: its separators between the paths).
     */
    function _renderDraftNote(words, paths) {
        const line = QSDom.el('li', null, [words]);
        if (!paths || paths.length === 0) return line;
        const shown = paths.map((path) => (path === '' ? QSPanelWords.t('apis.draft.top') : path));
        let next = 0;
        line.appendChild(document.createTextNode(' '));
        new Intl.ListFormat(QSPanelWords.lang, { type: 'unit' }).formatToParts(shown).forEach((part) => {
            line.appendChild(part.type === 'element'
                ? QSDom.el('code', { text: shown[next++] })
                : document.createTextNode(part.value));
        });
        return line;
    }

    /**
     * What this draft could not determine, beside the field it landed in, each path named. The first
     * lines hold for every draft: one response cannot tell them whatever it holds.
     *
     * @param {?Object} draft draftResponseSchema()'s answer; null clears the notes
     */
    function _renderDraftNotes(draft) {
        const box = document.getElementById('response-schema-draft');
        QSDom.clear(box);
        box.style.display = 'none';
        if (!draft) return;
        const limits = window.QSApiImport.DRAFT_LIMITS;
        const notes = draft.notes;
        const list = QSDom.el('ul');
        list.appendChild(_renderDraftNote(QSPanelWords.t('apis.draft.notRequired')));
        list.appendChild(_renderDraftNote(QSPanelWords.t('apis.draft.public')));
        if (draft.root === 'array' || draft.root === 'map') {
            list.appendChild(_renderDraftNote(QSPanelWords.t('apis.draft.noFieldsAtTop')));
        }
        const reasons = [
            ['empty', QSPanelWords.t('apis.draft.empty')],
            ['nullOnly', QSPanelWords.t('apis.draft.nullOnly')],
            ['sometimesNull', QSPanelWords.t('apis.draft.sometimesNull')],
            ['sometimesAbsent', QSPanelWords.t('apis.draft.sometimesAbsent')],
            ['mixed', QSPanelWords.t('apis.draft.mixed')],
            ['map', QSPanelWords.t('apis.draft.map', { fields: limits.fields })],
            ['unsafe', QSPanelWords.t('apis.draft.unsafe')],
            ['sampled', QSPanelWords.t('apis.draft.sampled', { items: limits.items })],
            ['deep', QSPanelWords.t('apis.draft.deep', { depth: limits.depth })],
        ];
        reasons.forEach(([reason, words]) => {
            if (notes[reason] && notes[reason].length) list.appendChild(_renderDraftNote(words, notes[reason]));
        });
        box.appendChild(QSDom.el('strong', { text: QSPanelWords.t('apis.draft.title') }));
        box.appendChild(list);
        box.style.display = '';
    }

    /**
     * Show one sentence in the import modal's error box: its parts as QSPanelWords.parts() cuts the word, each
     * {name} part an element (a link, a <code>), so a translator orders the whole sentence.
     */
    function _setImportError(parts) {
        const errBox = document.getElementById('import-parse-error');
        if (!errBox) return;
        errBox.replaceChildren(...parts);
        errBox.style.display = '';
    }

    /** Replace the test modal's response body with one element. */
    function _setResponseBody(element) {
        const box = document.getElementById('test-response-body');
        if (!box) return;
        QSDom.clear(box);
        box.appendChild(element);
    }

    /** Says which API key the test was sent with: 'stored', the project's saved one, or 'typed'; nothing for any other test. */
    function _setResponseKey(from) {
        const words = { stored: 'apis.test.key.stored', typed: 'apis.test.key.typed' };
        document.getElementById('test-response-key').textContent = words[from] ? QSPanelWords.t(words[from]) : '';
    }

    /** Replace the test modal's status badge. */
    function _setResponseStatus(text, badgeClass) {
        const box = document.getElementById('test-response-status');
        if (!box) return;
        QSDom.clear(box);
        box.appendChild(QSDom.el('span', {
            class: 'admin-badge ' + badgeClass, text: text
        }));
    }

    // =========================================================================
    // Import — paste JSON, review the converted draft, then confirm
    // =========================================================================

    // Holds the parsed/converted payload between the two screens.
    let _importPending = null;

    function openImportModal() {
        if (importDialog) return;
        _importPending = null;
        document.getElementById('import-json').value = '';
        showImportScreen('paste');
        importDialog = _openDialog(document.getElementById('modal-import'), _importScreenFirst('paste'), closeImportModal);
    }

    /** Close the Import dialog (its ×, Cancel, Escape, the backdrop, an import done). */
    function closeImportModal() {
        if (!importDialog) return;
        const shown = importDialog;
        importDialog = null;
        _closeDialog(shown);
    }

    /**
     * Where a screen of the Import dialog starts: the JSON to paste; on the preview, the first base URL to fix, else the
     * tree's first box, else Import. Next and Back hide themselves, so the screen they show takes the focus.
     */
    function _importScreenFirst(which) {
        if (which === 'paste') return document.getElementById('import-json');
        return document.querySelector('#import-baseurl-fixer-rows input, #import-tree input')
            || document.getElementById('btn-import-confirm');
    }

    function showImportScreen(which) {
        const isPaste = which === 'paste';
        document.getElementById('import-screen-paste').style.display = isPaste ? '' : 'none';
        document.getElementById('import-screen-preview').style.display = isPaste ? 'none' : '';
        document.getElementById('btn-import-next').style.display = isPaste ? '' : 'none';
        document.getElementById('btn-import-back').style.display = isPaste ? 'none' : '';
        document.getElementById('btn-import-confirm').style.display = isPaste ? 'none' : '';
        document.getElementById('import-title').textContent = isPaste
            ? QSPanelWords.t('apis.importJson')
            : QSPanelWords.t('apis.importModal.previewTitle');
        // Clear inline error
        const errBox = document.getElementById('import-parse-error');
        if (errBox) { errBox.style.display = 'none'; errBox.textContent = ''; }
        // Reset preview-only widgets when returning to paste so a fresh
        // conversion starts from a clean slate.
        if (isPaste) {
            const fixerRows = document.getElementById('import-baseurl-fixer-rows');
            const fixerWrap = document.getElementById('import-baseurl-fixer');
            if (fixerRows) fixerRows.replaceChildren();
            if (fixerWrap) fixerWrap.style.display = 'none';
            const tree = document.getElementById('import-tree');
            if (tree) tree.replaceChildren();
        }
    }

    // Provides a single ready-to-edit example so new users don't face a
    // blank textarea. The "Load test.api example" button was removed in
    // Step 6 of API_REGISTRY_DEMO; the *converter* for foreign formats
    // (incl. test.api) stays in place — paste any recognised foreign JSON
    // by hand and it still detects + converts on Next.
    function loadExampleJson(kind) {
        const ours = {
            apis: {
                "main-backend": {
                    name: "Main Backend",
                    baseUrl: "https://api.example.com",
                    description: "Example API in our native format.",
                    auth: { type: "bearer", tokenSource: "localStorage:authToken" },
                    endpoints: [
                        {
                            id: "list-users",
                            name: "List Users",
                            method: "GET",
                            path: "/users",
                            description: "Paged user list.",
                            parameters: [
                                { name: "page", type: "integer", required: false },
                                { name: "limit", type: "integer", required: false }
                            ]
                        },
                        {
                            id: "get-user",
                            name: "Get User",
                            method: "GET",
                            path: "/users/:id",
                            parameters: [
                                { name: "id", type: "string", required: true }
                            ]
                        }
                    ]
                }
            }
        };
        document.getElementById('import-json').value = JSON.stringify(ours, null, 2);
    }

    /**
     * Detect the foreign-format signature of a parsed JSON object.
     * Returns: 'ours' | 'testapi-filemanager' | 'openapi-3' | 'swagger-2'
     * | 'unknown'. Swagger 2.0 is recognised distinctly so the caller can
     * surface a "convert to 3.x first" hint instead of a generic error.
     */
    function detectImportFormat(data) {
        if (!data || typeof data !== 'object') return 'unknown';
        if (data.apis && typeof data.apis === 'object' && !Array.isArray(data.apis)) {
            return 'ours';
        }
        // test.api file-manager shape: top-level endpoints.{public,secured}
        if (data.endpoints && typeof data.endpoints === 'object' &&
            (Array.isArray(data.endpoints.public) ||
             (data.endpoints.secured && Array.isArray(data.endpoints.secured.endpoints)))) {
            return 'testapi-filemanager';
        }
        if (window.QSApiImport && typeof window.QSApiImport.detectOpenApi === 'function') {
            const kind = window.QSApiImport.detectOpenApi(data);
            if (kind === 'openapi-3') return 'openapi-3';
            if (kind === 'swagger-2') return 'swagger-2';
        }
        return 'unknown';
    }

    /** Build an endpoint id from a name ("List Files" → "list-files"). */
    function slugifyEndpointId(name) {
        return String(name || 'endpoint')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .replace(/^([0-9])/, 'x$1')         // mustn't start with a digit
            || 'endpoint';
    }

    /**
     * Given a foreign URL + its parameters list + the API's declared
     * route_format, produce the path in our native shape where every
     * parameter that lives in the URL appears as `:name`.
     *
     * Three cases handled:
     *  - URL already has `:name`   → leave it.
     *  - URL has `/name/` literal  → rewrite as `:name`.
     *  - Otherwise + route_format = "path segments"
     *                              → append `/name/:name`.
     *  - Otherwise (query-string)  → leave the path; QS.fetch routes
     *                                the leftover to the query string.
     */
    function buildOurPath(foreignUrl, params, routeFormat) {
        let path = String(foreignUrl || '/');
        if (!Array.isArray(params) || params.length === 0) return path;
        const pathSegmentMode = (routeFormat || '').toLowerCase().includes('path segment');

        for (const p of params) {
            const name = p && p.name;
            if (!name) continue;
            if (path.indexOf(':' + name) !== -1) continue;  // already templated
            const literalSeg = new RegExp('(/)' + name + '(/|$)');
            if (literalSeg.test(path)) {
                path = path.replace(literalSeg, '$1:' + name + '$2');
                continue;
            }
            if (pathSegmentMode) {
                path += '/' + name + '/:' + name;
            }
            // else: leave; the runtime puts it in the query string.
        }
        return path;
    }

    function convertEndpoint(ep, routeFormat) {
        const params = Array.isArray(ep.parameters) ? ep.parameters : [];
        const out = {
            id: slugifyEndpointId(ep.name),
            name: ep.name || 'Endpoint',
            method: (ep.method || 'GET').toUpperCase(),
            path: buildOurPath(ep.url || '/', params, routeFormat),
            description: ep.description || undefined
        };
        if (params.length > 0) {
            const cleaned = params.map(p => ({
                name: p.name,
                type: p.type || 'string',
                required: !!p.required,
                description: p.description || undefined
            })).filter(p => p.name);
            if (cleaned.length > 0) out.parameters = cleaned;
        }
        return out;
    }

    /**
     * Convert a foreign-format payload to our native shape:
     *   { apis: { "<apiId>": { name, baseUrl, auth, endpoints: [...] } } }
     *
     * Returns { converted, notes } where `notes` is a list of
     * human-readable strings the preview should surface (e.g. slug
     * collisions, dropped header params, relative base URLs).
     *
     * For the test.api file-manager format, EVERY group under
     * `endpoints` (public, auth, pagination, secured, ...) becomes its
     * own API named `test-api-<group>`. Groups can be either a flat
     * array of endpoints OR an object `{ authentication, endpoints }`
     * (the bearer-auth shape).
     */
    function convertImportPayload(data, format) {
        if (format === 'ours') return { converted: data, notes: [] };

        if (format === 'testapi-filemanager') {
            const baseUrl = String(data.base_url || '').trim();
            const routeFormat = data.route_format || '';
            const apiNameRoot = data.api_name || 'Test API';
            const apis = {};

            const groups = (data.endpoints && typeof data.endpoints === 'object') ? data.endpoints : {};
            for (const groupName of Object.keys(groups)) {
                const group = groups[groupName];
                let endpoints;
                let auth = { type: 'none' };

                if (Array.isArray(group)) {
                    endpoints = group;
                } else if (group && Array.isArray(group.endpoints)) {
                    endpoints = group.endpoints;
                    const authType = (group.authentication?.type || '').toLowerCase();
                    if (authType.includes('bearer')) {
                        auth = { type: 'bearer', tokenSource: 'localStorage:authToken' };
                    } else if (authType.includes('basic')) {
                        auth = { type: 'basic', tokenSource: 'localStorage:basicAuth' };
                    } else if (authType.includes('api') && authType.includes('key')) {
                        auth = { type: 'apiKey', tokenSource: 'header:X-API-Key' };
                    }
                } else {
                    continue;  // unrecognised group shape
                }

                if (!endpoints.length) continue;

                apis['test-api-' + groupName] = {
                    name: apiNameRoot + ' (' + groupName + ')',
                    baseUrl,
                    description: groupName + ' endpoints.',
                    auth,
                    endpoints: endpoints.map(ep => convertEndpoint(ep, routeFormat))
                };
            }

            return { converted: { apis }, notes: [] };
        }

        if (format === 'openapi-3' && window.QSApiImport
                && typeof window.QSApiImport.convertOpenApi === 'function') {
            return window.QSApiImport.convertOpenApi(data);
        }

        return null;
    }

    /**
     * Slug a collected-data label into a stable id (mirrors privacy.js / the
     * server-side _privacySanitizeId convention closely enough for matching).
     */
    function _privSlug(label) {
        return String(label || '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    }

    /**
     * The notes a token source gets when its key is not declared: under a consent layer an undeclared
     * key is never stored or read, and declaring one needs a category only the author can choose. Every
     * format is read the same way, so a pasted native API gets the note a converter's fixed key does.
     *
     * @returns {Promise<string[]>}
     */
    async function _importKeyNotes(apis) {
        const sources = [];
        for (const apiId of Object.keys(apis)) {
            const auth = apis[apiId]?.auth || {};
            [auth.tokenSource, auth.refreshTokenSource].forEach((source) => {
                if (typeof source !== 'string') return;
                const at = source.indexOf(':');
                if (at > 0 && STORAGE_PREFIXES.includes(source.slice(0, at))) {
                    sources.push({ api: apiId, key: source.slice(at + 1), location: source.slice(0, at) });
                }
            });
        }
        if (sources.length === 0) return [];
        let items = null;
        try {
            const answer = await QuickSiteAdmin.apiRequest('listStorageItems', 'GET');
            if (answer.ok && Array.isArray(answer.data?.data?.items)) items = answer.data.data.items;
        } catch (e) {
            items = null;
        }
        if (items === null) return [QSPanelWords.t('apis.importModal.keysUnchecked')];
        const declared = new Set(items.map((item) => item.id));
        return sources.filter((source) => !declared.has(source.key))
            .map((source) => QSPanelWords.t('apis.importModal.keyUndeclared', source));
    }

    /**
     * Inspect optional `privacy` blocks in a (native) import payload for the
     * preview: counts of data-collected / classified hosts / field mappings, plus
     * ⚠ flags for endpoint fields referencing labels not declared in their API's
     * `collects`, per-baseUrl host-kind conflicts across APIs, and a datum that comes
     * with several purposes: one is kept, the last the import writes (_applyImportPrivacy()).
     */
    function _computeImportPrivacy(apis) {
        const datumIds = {};
        const purposes = new Map();   // a datum's id => its label, and each purpose it comes with, the last written last
        const hostSet = {};
        const hostKinds = {};
        let mappings = 0;
        const flags = [];
        for (const apiId of Object.keys(apis)) {
            const a = apis[apiId] || {};
            const p = a.privacy || {};
            const labels = {};
            if (Array.isArray(p.collects)) {
                for (const c of p.collects) {
                    if (!c || !c.label) continue;
                    const id = _privSlug(c.label);
                    labels[c.label] = true;
                    datumIds[id] = true;
                    const purpose = String(c.purpose || '').trim();
                    const before = purposes.has(id) ? purposes.get(id).said : [];
                    purposes.set(id, { label: c.label, said: before.filter((other) => other !== purpose).concat(purpose) });
                }
            }
            if (p.host === 'self' || p.host === 'third-party') {
                hostSet[a.baseUrl] = true;
                if (hostKinds[a.baseUrl] && hostKinds[a.baseUrl] !== p.host) {
                    flags.push(QSPanelWords.t('apis.importModal.flagHostBothWays', { host: a.baseUrl }));
                }
                hostKinds[a.baseUrl] = p.host;
            }
            for (const ep of (a.endpoints || [])) {
                const f = ep.privacy && ep.privacy.fields;
                if (!f) continue;
                const epId = ep.id || ep.name || ep.path;
                for (const field of Object.keys(f)) {
                    if (labels[f[field]]) mappings++;
                    else flags.push(QSPanelWords.t('apis.importModal.flagFieldUnknown', {
                        endpoint: apiId + '/' + epId, field: field, label: f[field] }));
                }
            }
        }
        for (const { label, said } of purposes.values()) {
            const kept = said[said.length - 1];
            const lost = said.slice(0, -1).filter(Boolean);
            if (lost.length === 0) continue;
            flags.push(QSPanelWords.t(kept ? 'apis.importModal.flagPurposeReplaced' : 'apis.importModal.flagPurposeLost', {
                datum: label, kept: kept, lost: QSPanelWords.list(lost, 'unit') }));
        }
        return { datums: Object.keys(datumIds).length, hosts: Object.keys(hostSet).length, mappings, flags };
    }

    /**
     * Build the import preview summary as a DOM Element. The caller is
     * expected to use `container.replaceChildren(summarisePayload(...))`,
     * not innerHTML. Notes (slug collisions, dropped header params, etc.)
     * render as a bullet list under the summary line.
     */
    function summarisePayload(converted, format, notes) {
        notes = Array.isArray(notes) ? notes : [];
        const apis = (converted && converted.apis) || {};
        const apiIds = Object.keys(apis);
        const totalEndpoints = apiIds.reduce(
            (n, id) => n + ((apis[id].endpoints && apis[id].endpoints.length) || 0), 0);
        const existing = apiIds.filter(id => apisData[id]);
        const fmtLabel = format === 'ours' ? QSPanelWords.t('apis.importModal.formatNative')
            : format === 'testapi-filemanager' ? 'test.api file-manager'
            : format === 'openapi-3' ? 'OpenAPI 3.x'
            : QSPanelWords.t('apis.importModal.formatUnknown');

        const root = document.createElement('div');

        // One sentence, its format in bold; the APIs it replaces, when there are some, a second sentence after it.
        const line = QSDom.el('p', null, QSPanelWords.parts('apis.importModal.summary', {
            format: QSDom.el('strong', { text: fmtLabel }),
            apis: QSPanelWords.count('apis.apiCount', apiIds.length),
            endpoints: QSPanelWords.count('apis.endpointCount', totalEndpoints)
        }));
        if (existing.length > 0) {
            line.appendChild(document.createTextNode(' ' + QSPanelWords.count('apis.importModal.summaryReplaces',
                existing.length, { list: QSPanelWords.list(existing, 'unit') })));
        }
        root.appendChild(line);

        // Optional privacy blocks (native format): summary line + ⚠ flags.
        const priv = _computeImportPrivacy(apis);
        if (priv.datums || priv.hosts || priv.mappings || priv.flags.length) {
            const pLine = document.createElement('p');
            pLine.appendChild(document.createTextNode(QSPanelWords.t('apis.importModal.privacySummary', {
                datums: QSPanelWords.count('apis.importModal.datumCount', priv.datums),
                hosts: QSPanelWords.count('apis.importModal.hostCount', priv.hosts),
                fields: QSPanelWords.count('apis.importModal.fieldCount', priv.mappings)
            })));
            root.appendChild(pLine);
        }

        const allNotes = notes.concat(priv.flags.map(f => '⚠ ' + f));
        if (allNotes.length) {
            const list = document.createElement('ul');
            for (const note of allNotes) {
                const li = document.createElement('li');
                li.textContent = note;
                list.appendChild(li);
            }
            root.appendChild(list);
        }

        return root;
    }

    const METHOD_BADGE_CLASS = {
        GET: 'admin-badge--success',
        POST: 'admin-badge--primary',
        PUT: 'admin-badge--warning',
        PATCH: 'admin-badge--warning',
        DELETE: 'admin-badge--danger',
        HEAD: 'admin-badge--default',
        OPTIONS: 'admin-badge--default',
        TRACE: 'admin-badge--default'
    };

    /**
     * Build the per-API + per-endpoint checkbox tree. Tree state is the
     * source of truth for which endpoints get sent on Import; the raw
     * JSON textarea handles everything else (descriptions, schemas).
     *
     * Selection model: checked = include. A "select all" checkbox in
     * each API header toggles all of its endpoint checkboxes; endpoint
     * checkboxes feed back into the header's indeterminate / checked
     * state. Defaults to all-checked.
     */
    function _renderImportTree(converted) {
        const host = document.getElementById('import-tree');
        if (!host) return;
        host.replaceChildren();

        const apis = (converted && converted.apis) || {};
        const apiIds = Object.keys(apis);
        if (apiIds.length === 0) {
            const empty = document.createElement('p');
            empty.textContent = QSPanelWords.t('apis.importModal.noApis');
            host.appendChild(empty);
            return;
        }

        for (const apiId of apiIds) {
            host.appendChild(_renderImportTreeApi(apiId, apis[apiId] || {}));
        }
    }

    function _renderImportTreeApi(apiId, apiData) {
        const section = document.createElement('div');
        section.className = 'admin-card';
        section.dataset.apiId = apiId;
        section.style.padding = 'var(--space-sm)';
        section.style.marginBottom = 'var(--space-sm)';

        const endpoints = Array.isArray(apiData.endpoints) ? apiData.endpoints : [];

        // ─ Header: select-all + name + apiId + endpoint count ────────────
        const header = document.createElement('div');
        header.style.display = 'flex';
        header.style.alignItems = 'center';
        header.style.gap = 'var(--space-sm)';
        header.style.marginBottom = 'var(--space-xs)';

        const selectAll = document.createElement('input');
        selectAll.type = 'checkbox';
        selectAll.checked = true;
        selectAll.dataset.apiSelectAll = apiId;
        header.appendChild(selectAll);

        const titleWrap = document.createElement('div');
        titleWrap.style.flex = '1';
        const title = document.createElement('strong');
        title.textContent = apiData.name || apiId;
        titleWrap.appendChild(title);
        titleWrap.appendChild(document.createTextNode(' '));
        const idCode = document.createElement('code');
        idCode.style.fontSize = 'var(--font-size-sm)';
        idCode.textContent = apiId;
        titleWrap.appendChild(idCode);
        header.appendChild(titleWrap);

        const countBadge = document.createElement('span');
        countBadge.className = 'admin-badge';
        header.appendChild(countBadge);

        section.appendChild(header);

        const total = endpoints.length;

        // Single source of truth for the header state: recomputes the
        // select-all tri-state AND the count badge ("19 endpoints" vs "15 / 19 endpoints")
        // from the current endpoint checkboxes. Called on every toggle.
        function refreshState() {
            const boxes = section.querySelectorAll('input[type="checkbox"][data-endpoint-id]');
            let checked = 0;
            for (const b of boxes) if (b.checked) checked += 1;
            if (boxes.length === 0 || checked === boxes.length) {
                selectAll.checked = boxes.length > 0;
                selectAll.indeterminate = false;
            } else if (checked === 0) {
                selectAll.checked = false;
                selectAll.indeterminate = false;
            } else {
                selectAll.checked = false;
                selectAll.indeterminate = true;
            }
            countBadge.textContent = (checked === total)
                ? QSPanelWords.count('apis.endpointCount', total)
                : QSPanelWords.count('apis.importModal.endpointsChecked', total, { checked: QSPanelWords.number(checked) });
        }

        selectAll.addEventListener('change', () => {
            const boxes = section.querySelectorAll('input[type="checkbox"][data-endpoint-id]');
            for (const b of boxes) b.checked = selectAll.checked;
            refreshState();
        });

        // ─ Endpoint list ────────────────────────────────────────────────
        if (total === 0) {
            const note = document.createElement('p');
            note.style.margin = '0';
            note.style.fontSize = 'var(--font-size-sm)';
            note.textContent = QSPanelWords.t('apis.importModal.noEndpointsInApi');
            section.appendChild(note);
            refreshState();
            return section;
        }

        const list = document.createElement('ul');
        list.style.listStyle = 'none';
        list.style.padding = '0';
        list.style.margin = '0';

        const apiAuthType = (apiData.auth && apiData.auth.type) || 'none';
        for (const ep of endpoints) {
            list.appendChild(_renderImportTreeEndpoint(apiId, ep, apiAuthType, refreshState));
        }
        section.appendChild(list);
        refreshState();

        return section;
    }

    function _renderImportTreeEndpoint(apiId, endpoint, apiAuthType, onToggle) {
        const li = document.createElement('li');
        li.style.display = 'flex';
        li.style.alignItems = 'center';
        li.style.gap = 'var(--space-xs)';
        li.style.padding = 'var(--space-xs) 0';

        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.checked = true;
        cb.dataset.apiId = apiId;
        cb.dataset.endpointId = endpoint.id || '';
        cb.addEventListener('change', onToggle);
        li.appendChild(cb);

        const methodBadge = document.createElement('span');
        const methodClass = METHOD_BADGE_CLASS[endpoint.method] || 'admin-badge--default';
        methodBadge.className = 'admin-badge ' + methodClass;
        methodBadge.style.minWidth = '54px';
        methodBadge.style.textAlign = 'center';
        methodBadge.textContent = endpoint.method || '?';
        li.appendChild(methodBadge);

        const idCode = document.createElement('code');
        idCode.style.fontSize = 'var(--font-size-sm)';
        idCode.textContent = endpoint.id || '';
        li.appendChild(idCode);

        const pathCode = document.createElement('code');
        pathCode.style.fontSize = 'var(--font-size-sm)';
        pathCode.style.flex = '1';
        pathCode.textContent = endpoint.path || '';
        li.appendChild(pathCode);

        // Auth indicator — surface inherit vs required vs none. The card
        // table later (post-import) collapses inherit + required when the
        // API has auth, but in the preview we want the converter's intent
        // visible so the author can spot scheme-divergence at a glance.
        const authEl = document.createElement('span');
        authEl.className = 'admin-badge';
        authEl.style.fontSize = '0.7em';
        const epAuth = endpoint.auth || 'inherit';
        if (epAuth === 'none') {
            authEl.textContent = QSPanelWords.t('apis.importModal.authPublic');
        } else if (epAuth === 'required') {
            authEl.textContent = QSPanelWords.t('apis.importModal.authRequired');
            authEl.title = QSPanelWords.t('apis.importModal.authMismatch');
        } else {
            // inherit
            authEl.textContent = apiAuthType === 'none'
                ? QSPanelWords.t('apis.importModal.authInherit')
                : QSPanelWords.t('apis.importModal.authInheritFrom', { type: apiAuthType });
        }
        li.appendChild(authEl);

        if (endpoint.requestSchema) {
            const reqBadge = document.createElement('span');
            reqBadge.className = 'admin-badge admin-badge--info';
            reqBadge.style.fontSize = '0.7em';
            reqBadge.title = QSPanelWords.t('apis.importModal.hasRequestSchema');
            reqBadge.textContent = QSPanelWords.t('apis.importModal.badgeReq');
            li.appendChild(reqBadge);
        }
        if (endpoint.responseSchema) {
            const respBadge = document.createElement('span');
            respBadge.className = 'admin-badge admin-badge--info';
            respBadge.style.fontSize = '0.7em';
            respBadge.title = QSPanelWords.t('apis.importModal.hasResponseSchema');
            respBadge.textContent = QSPanelWords.t('apis.importModal.badgeResp');
            li.appendChild(respBadge);
        }

        return li;
    }

    /**
     * Walk the tree's checkboxes and produce a filtered `apis` map.
     * Endpoints unchecked are dropped; APIs with zero remaining endpoints
     * are dropped entirely. Endpoints present in `toImport.apis` but not
     * in the tree (e.g. added via the raw-JSON advanced edit after the
     * tree was rendered) default to included — the tree is opt-OUT, not
     * opt-IN.
     */
    function _filterApisByTreeSelection(toImport) {
        const sourceApis = (toImport && toImport.apis) || {};
        const filtered = { apis: {} };

        for (const apiId of Object.keys(sourceApis)) {
            const apiData = sourceApis[apiId];
            const endpoints = Array.isArray(apiData.endpoints) ? apiData.endpoints : [];

            const excluded = new Set();
            const boxes = document.querySelectorAll(
                '#import-tree input[type="checkbox"][data-endpoint-id][data-api-id="' +
                _cssEscape(apiId) + '"]'
            );
            for (const b of boxes) {
                if (!b.checked) excluded.add(b.dataset.endpointId);
            }

            const kept = endpoints.filter(ep => !excluded.has(ep.id));
            if (kept.length === 0) continue;
            filtered.apis[apiId] = Object.assign({}, apiData, { endpoints: kept });
        }
        return filtered;
    }

    /** CSS.escape polyfill — for apiIds with `.`/`:` we don't expect, but
     *  cheap insurance for the selector lookup. */
    function _cssEscape(s) {
        if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(s);
        return String(s).replace(/(["'\\.])/g, '\\$1');
    }

    /**
     * Build an editable "Base URL: <input>" row per API whose baseUrl
     * isn't absolute (http:// or https://). Keeps the JSON preview in
     * sync as the user types, so the textarea + the input never disagree.
     * Returns true when at least one row was rendered.
     */
    function _renderBaseUrlFixer(converted) {
        const wrap = document.getElementById('import-baseurl-fixer');
        const rows = document.getElementById('import-baseurl-fixer-rows');
        if (!wrap || !rows) return false;
        rows.replaceChildren();

        const apis = (converted && converted.apis) || {};
        let shown = 0;
        for (const apiId of Object.keys(apis)) {
            const url = (apis[apiId] && apis[apiId].baseUrl) || '';
            if (/^https?:\/\//i.test(url)) continue;

            const row = document.createElement('div');
            row.className = 'admin-form-group admin-form-group--compact';

            const label = document.createElement('label');
            label.className = 'admin-label';
            label.appendChild(document.createTextNode(apiId + ' baseUrl:'));

            const input = document.createElement('input');
            input.type = 'url';
            input.className = 'admin-input';
            input.value = url;
            input.placeholder = 'https://api.example.com' + (url || '');
            input.dataset.apiId = apiId;
            input.addEventListener('input', () => _syncBaseUrlToJson(apiId, input.value));

            row.appendChild(label);
            row.appendChild(input);
            rows.appendChild(row);
            shown += 1;
        }

        wrap.style.display = shown > 0 ? '' : 'none';
        return shown > 0;
    }

    /**
     * Mirror a baseUrl-fixer input value into the JSON preview textarea
     * so the two surfaces stay aligned. Silently no-ops when the textarea
     * is mid-edit and unparseable — user owns the JSON surface.
     */
    function _syncBaseUrlToJson(apiId, newUrl) {
        const ta = document.getElementById('import-preview-json');
        if (!ta) return;
        let parsed;
        try { parsed = JSON.parse(ta.value); }
        catch { return; }
        if (parsed && parsed.apis && parsed.apis[apiId]) {
            parsed.apis[apiId].baseUrl = newUrl;
            ta.value = JSON.stringify(parsed, null, 2);
        }
    }

    /** Screen 1 → Screen 2: parse, detect, convert, render preview. */
    async function handleImportNext() {
        const errBox = document.getElementById('import-parse-error');
        const raw = document.getElementById('import-json').value.trim();
        if (!raw) {
            errBox.textContent = QSPanelWords.t('apis.importModal.pasteFirst');
            errBox.style.display = '';
            return;
        }
        let data;
        try { data = JSON.parse(raw); }
        catch (err) {
            errBox.textContent = QSPanelWords.t('apis.importModal.invalidJson', { message: err.message });
            errBox.style.display = '';
            return;
        }
        const fmt = detectImportFormat(data);
        if (fmt === 'swagger-2') {
            _setImportError(QSPanelWords.parts('apis.importModal.swagger2', {
                link: QSDom.el('a', {
                    href: 'https://converter.swagger.io',
                    target: '_blank', rel: 'noopener', text: 'converter.swagger.io'
                })
            }));
            return;
        }
        if (fmt === 'unknown') {
            _setImportError(QSPanelWords.parts('apis.importModal.unknownFormat', {
                shape: QSDom.el('code', { text: '{"apis": {...}}' }),
                openapi: QSDom.el('code', { text: 'openapi: "3.x.x"' }),
                publicPath: QSDom.el('code', { text: 'endpoints.public' }),
                securedPath: QSDom.el('code', { text: 'endpoints.secured' })
            }));
            return;
        }
        const result = convertImportPayload(data, fmt);
        if (!result || !result.converted) {
            errBox.textContent = QSPanelWords.t('apis.importModal.converterEmpty');
            errBox.style.display = '';
            return;
        }
        const converted = result.converted;
        const notes = (Array.isArray(result.notes) ? result.notes : [])
            .concat(await _importKeyNotes(converted.apis || {}));
        _importPending = { converted, format: fmt, notes };
        document.getElementById('import-preview-json').value = JSON.stringify(converted, null, 2);
        document.getElementById('import-preview-summary').replaceChildren(
            summarisePayload(converted, fmt, notes)
        );
        _renderBaseUrlFixer(converted);
        _renderImportTree(converted);
        showImportScreen('preview');
        if (importDialog) _importScreenFirst('preview').focus();
    }

    function handleImportBack() {
        _importPending = null;
        showImportScreen('paste');
        if (importDialog) _importScreenFirst('paste').focus();
    }

    /** Screen 2 confirm: save APIs + endpoints, then reload list. */
    /**
     * Apply a native import's optional `privacy` blocks to the privacy registry,
     * via the existing setCollectedDatum / setPrivacyHost / setPrivacyMapping
     * commands. Labels are resolved to slug ids; endpoint fields referencing a
     * label not in this API's `collects` are skipped (flagged in the preview).
     * Best-effort — failures here don't abort the API import.
     */
    async function _applyImportPrivacy(apiId, apiData) {
        const p = (apiData && apiData.privacy) || {};
        const labelToId = {};
        // What the server refused, in its own words: shown once the import is done.
        const refused = [];
        const send = async (command, body) => {
            try {
                const r = await QuickSiteAdmin.apiRequest(command, 'POST', body);
                if (!r || !r.ok) refused.push((r && r.data && r.data.message) || command);
                return !!(r && r.ok);
            } catch (e) {
                refused.push(String((e && e.message) || e));
                return false;
            }
        };
        if (Array.isArray(p.collects)) {
            for (const c of p.collects) {
                if (!c || !c.label) continue;
                const id = _privSlug(c.label);
                if (!id) continue;
                labelToId[c.label] = id;
                await send('setCollectedDatum', { id, label: c.label, purpose: c.purpose || '' });
            }
        }
        if (p.host === 'self' || p.host === 'third-party') {
            // The API's server, declared once for every address on it: the command keeps the base address's server.
            await send('setPrivacyHost', { host: apiData.baseUrl, kind: p.host, name: p.name || '', privacyUrl: p.url || '' });
        }
        for (const endpoint of (apiData.endpoints || [])) {
            const fields = endpoint.privacy && endpoint.privacy.fields;
            if (!fields) continue;
            const epId = endpoint.id || endpoint.name || endpoint.path;
            if (!epId) continue;
            for (const field of Object.keys(fields)) {
                const id = labelToId[fields[field]];
                if (!id) continue; // unknown label — flagged in preview, skip
                await send('setPrivacyMapping', { endpoint: apiId + '/' + epId, field: field, datum: id });
            }
        }
        if (refused.length) showToast(QSPanelWords.t('apis.toast.privacyRefused', { reasons: refused.join(' · ') }), 'warning');
    }

    async function handleImportConfirm() {
        if (!_importPending) return;

        // Re-parse from the preview textarea so manual edits the author
        // made (fixing a relative baseUrl, dropping endpoints, adjusting
        // auth) actually take effect. Empty textarea falls back to the
        // original converted payload — anything else must be valid JSON
        // with a top-level `apis` object, else we block with a clear error.
        let toImport = _importPending.converted;
        const previewText = document.getElementById('import-preview-json').value.trim();
        if (previewText) {
            let parsed;
            try { parsed = JSON.parse(previewText); }
            catch (err) {
                showToast(QSPanelWords.t('apis.toast.previewInvalid', { message: err.message }), 'error');
                return;
            }
            if (!parsed || typeof parsed !== 'object' || !parsed.apis || typeof parsed.apis !== 'object') {
                showToast(QSPanelWords.t('apis.toast.previewNoApis'), 'error');
                return;
            }
            toImport = parsed;
        }

        // Overlay any baseUrl-fixer input values onto the parsed payload
        // (they take precedence over the JSON-derived baseUrl), then
        // filter by tree selection — endpoints the author unchecked are
        // dropped here, APIs with zero selected endpoints are removed
        // entirely. Finally preflight every remaining API for an absolute
        // URL so the server doesn't 400 mid-import-loop.
        const fixerInputs = document.querySelectorAll('#import-baseurl-fixer-rows input[data-api-id]');
        for (const inp of fixerInputs) {
            const apiId = inp.dataset.apiId;
            const v = inp.value.trim();
            if (toImport.apis && toImport.apis[apiId] && v) toImport.apis[apiId].baseUrl = v;
        }
        const filtered = _filterApisByTreeSelection(toImport);
        const apis = filtered.apis;
        if (Object.keys(apis).length === 0) {
            showToast(QSPanelWords.t('apis.toast.nothingSelected'), 'error');
            return;
        }
        for (const apiId of Object.keys(apis)) {
            const u = (apis[apiId] && apis[apiId].baseUrl) || '';
            if (!/^https?:\/\//i.test(u)) {
                showToast(QSPanelWords.t('apis.toast.baseUrlInvalid', { api: apiId }), 'error');
                return;
            }
        }

        const btn = document.getElementById('btn-import-confirm');
        btn.disabled = true;
        const origLabel = btn.textContent;
        btn.textContent = QSPanelWords.t('apis.importModal.importing');

        let imported = 0;
        let errors = 0;
        const refusals = [];
        const moved = [];   // the APIs with keys saved for another address than theirs: [id, sets]

        // Strip any optional `privacy` block so it never lands in api-endpoints.json:
        // it is applied to the privacy registry below.
        const withoutPrivacy = (endpoint) => {
            const clean = Object.assign({}, endpoint);
            delete clean.privacy;
            return clean;
        };

        for (const [apiId, apiData] of Object.entries(apis)) {
            try {
                const replaced = {
                    apiId,
                    name: apiData.name || apiId,
                    baseUrl: apiData.baseUrl,
                    description: apiData.description || '',
                    auth: apiData.auth || { type: 'none' }
                };
                if (apisData[apiId]) {
                    // An API that exists is replaced in one call, which the server takes whole or not at
                    // all: a refused import leaves the API as it was, and an endpoint it keeps keeps
                    // what refers to it.
                    const answer = await QuickSiteAdmin.apiRequest('editApi', 'POST', Object.assign(replaced, {
                        endpoints: (apiData.endpoints || []).map(withoutPrivacy)
                    }));
                    if (!answer.ok) {
                        errors++;
                        refusals.push(QSPanelWords.t('apis.toast.importRefused', { api: apiId, message: answer.data?.message || '' }));
                        continue;
                    }
                    moved.push([apiId, answer.data?.data?.keysForAnotherAddress]);
                } else {
                    // Add the API shell (without endpoints — addApi rejects unknown fields).
                    const addRes = await QuickSiteAdmin.apiRequest('addApi', 'POST', replaced);
                    if (!addRes.ok) {
                        errors++;
                        refusals.push(QSPanelWords.t('apis.toast.importRefused', { api: apiId, message: addRes.data?.message || '' }));
                        continue;
                    }
                    // Then attach endpoints one by one (validation runs per endpoint): a refused
                    // one stays out of the API, and the author is told which and why.
                    for (const endpoint of (apiData.endpoints || [])) {
                        const answer = await QuickSiteAdmin.apiRequest('editApi', 'POST', {
                            apiId,
                            addEndpoint: withoutPrivacy(endpoint)
                        });
                        if (!answer.ok) {
                            errors++;
                            refusals.push(QSPanelWords.t('apis.toast.importEndpointRefused', {
                                api: apiId, endpoint: endpoint.id || endpoint.name || '', message: answer.data?.message || ''
                            }));
                        }
                    }
                }
                // Apply optional privacy blocks (collects + host + field mappings).
                await _applyImportPrivacy(apiId, apiData);
                imported++;
            } catch (err) {
                console.error('Import error for', apiId, err);
                errors++;
            }
        }

        btn.disabled = false;
        btn.textContent = origLabel;
        closeImportModal();
        await loadApis();
        moved.forEach(([apiId, sets]) => _tellMovedKeys(apiId, sets));

        if (errors === 0) {
            showToast(QSPanelWords.count('apis.toast.importedOk', imported), 'success');
        } else {
            showToast(QSPanelWords.t('apis.toast.importedWithErrors', {
                apis: QSPanelWords.count('apis.apiCount', imported),
                errors: QSPanelWords.count('apis.toast.errorCount', errors)
            }), 'warning');
        }
        refusals.slice(0, MAX_IMPORT_REFUSALS_SHOWN).forEach((refusal) => showToast(refusal, 'error'));
        if (refusals.length > MAX_IMPORT_REFUSALS_SHOWN) {
            showToast(QSPanelWords.count('apis.toast.importMoreRefused', refusals.length - MAX_IMPORT_REFUSALS_SHOWN), 'error');
        }
    }

    function exportApis() {
        // Which keys this project has saved is no part of an API's definition: the file leaves it out.
        const exportData = { apis: Object.fromEntries(Object.entries(apisData).map(([apiId, { keys, ...api }]) => [apiId, api])) };
        const json = JSON.stringify(exportData, null, 2);
        
        // Download as file
        const blob = new Blob([json], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `api-endpoints-${new Date().toISOString().split('T')[0]}.json`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        
        showToast(QSPanelWords.t('apis.toast.exported'), 'success');
    }

    // =========================================================================
    // Dialogs
    // =========================================================================

    /**
     * Show one of the page's dialogs (a box apis.php draws, hidden until it opens) in the panel's one modal: `first`
     * takes the focus and Tab stays in the box, Escape and a click on the backdrop do `dismiss` (the dialog's own
     * close), and the page behind it does not scroll. Returns its handle, for _closeDialog().
     */
    function _openDialog(box, first, dismiss) {
        const shown = QuickSiteUtils.openModal(box, {
            focusable: () => QuickSiteUtils.focusables(box),
            first: first,
            dismiss: dismiss
        });
        document.body.style.overflow = 'hidden';
        return shown;
    }

    /** Close a dialog _openDialog() showed: the focus goes back to what opened it, and the page scrolls again. */
    function _closeDialog(shown) {
        shown.close();
        document.body.style.overflow = '';
    }

    // =========================================================================
    // Utilities
    // =========================================================================

    /**
     * Convert JSON Schema to example object
     * Supports: type, properties, items, example, default, enum
     */
    function schemaToExample(schema) {
        if (!schema || typeof schema !== 'object') return {};
        
        // If schema has an explicit example, use it
        if (schema.example !== undefined) return schema.example;
        if (schema.default !== undefined) return schema.default;
        
        const type = schema.type || 'object';
        
        switch (type) {
            case 'string':
                if (schema.enum && schema.enum.length > 0) return schema.enum[0];
                if (schema.format === 'email') return 'user@example.com';
                if (schema.format === 'date') return '2026-01-01';
                if (schema.format === 'date-time') return '2026-01-01T12:00:00Z';
                if (schema.format === 'uri') return 'https://example.com';
                return '';
                
            case 'number':
            case 'integer':
                if (schema.enum && schema.enum.length > 0) return schema.enum[0];
                return schema.minimum || 0;
                
            case 'boolean':
                return false;
                
            case 'array':
                if (schema.items) {
                    return [schemaToExample(schema.items)];
                }
                return [];
                
            case 'object':
                const obj = {};
                if (schema.properties) {
                    for (const [key, propSchema] of Object.entries(schema.properties)) {
                        obj[key] = schemaToExample(propSchema);
                    }
                }
                return obj;
                
            case 'null':
                return null;
                
            default:
                return null;
        }
    }
    
    /**
     * Get a JSON Schema template for the given type
     */
    function getSchemaTemplate(type) {
        const templates = {
            request: {
                type: 'object',
                required: ['name', 'email'],
                properties: {
                    name: { type: 'string' },
                    email: { type: 'string', format: 'email' },
                    message: { type: 'string' }
                }
            },
            response: {
                type: 'object',
                properties: {
                    success: { type: 'boolean' },
                    data: {
                        type: 'object',
                        properties: {
                            id: { type: 'integer' },
                            createdAt: { type: 'string', format: 'date-time' }
                        }
                    },
                    message: { type: 'string' }
                }
            }
        };
        return templates[type] || templates.request;
    }
    
    /**
     * Insert a JSON Schema template into a textarea
     */
    function insertSchemaTemplate(textareaId, type) {
        const textarea = document.getElementById(textareaId);
        if (!textarea) return;
        
        const template = getSchemaTemplate(type);
        textarea.value = JSON.stringify(template, null, 2);
        
        // Trigger validation
        const statusId = textareaId === 'endpoint-request-schema' ? 'request-schema-status' : 'response-schema-status';
        validateJsonField(textarea, statusId);
        
        showToast(QSPanelWords.t('apis.toast.templateInserted'), 'success');
    }

    // =========================================================================
    // JSON Schema Helpers
    // =========================================================================

    /**
     * Validate JSON in a textarea and update status indicator
     */
    function validateJsonField(textarea, statusId) {
        const statusEl = document.getElementById(statusId);
        const editorEl = textarea.closest('.admin-schema-editor');
        const value = textarea.value.trim();
        
        // Empty is valid (optional field)
        if (!value) {
            statusEl.textContent = '';
            statusEl.className = 'admin-schema-editor__status';
            editorEl?.classList.remove('admin-schema-editor--invalid');
            return true;
        }
        
        try {
            JSON.parse(value);
            statusEl.textContent = QSPanelWords.t('apis.schema.validJson');
            statusEl.className = 'admin-schema-editor__status admin-schema-editor__status--valid';
            editorEl?.classList.remove('admin-schema-editor--invalid');
            return true;
        } catch (e) {
            statusEl.textContent = QSPanelWords.t('apis.schema.invalidJson');
            statusEl.className = 'admin-schema-editor__status admin-schema-editor__status--invalid';
            editorEl?.classList.add('admin-schema-editor--invalid');
            return false;
        }
    }

    /**
     * Format/prettify JSON in a textarea
     */
    function formatJsonField(textareaId) {
        const textarea = document.getElementById(textareaId);
        if (!textarea) return;
        
        const value = textarea.value.trim();
        if (!value) return;
        
        try {
            const parsed = JSON.parse(value);
            textarea.value = JSON.stringify(parsed, null, 2);
            
            // Re-validate to update status
            const statusId = textareaId === 'endpoint-request-schema' ? 'request-schema-status' : 'response-schema-status';
            validateJsonField(textarea, statusId);
            
            showToast(QSPanelWords.t('apis.toast.jsonFormatted'), 'success');
        } catch (e) {
            showToast(QSPanelWords.t('apis.toast.cannotFormat'), 'error');
        }
    }

    /** A toast, the panel's own (QuickSiteAdmin.showToast), returned; a duration of 0 leaves it until it is closed. */
    function showToast(message, type = 'info', duration = null) {
        return QuickSiteAdmin.showToast(message, type, duration);
    }

})();

