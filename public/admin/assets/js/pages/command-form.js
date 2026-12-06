/**
 * Command Form Page JavaScript — /admin/command/<name>.
 * Extracted from command-form.php for browser caching.
 *
 * Dependencies:
 * - QuickSiteAdmin global (from admin.js) — apiRequest, populateSelect,
 *   appendOptionsToSelect, fetchHelperData, showToast, displayResponse
 * - QSDom (from js/core/dom.js, loaded in the layout <head>) — el,
 *   setSelectPlaceholder, clear
 * - QuickSiteUtils (from js/core/utils.js) — svgIcon, ICON_PATHS
 * - QSPanelWords (js/core/panel-words.js): the words command-form.php hands
 *   (commandForm, each snippet category's preview.snippetCategory<Category>)
 *   and the layout's commands and common, each read by its key's whole path.
 *
 * DOM is built with createElement + textContent through QSDom and named
 * _render* helpers, per the CLAUDE.md HTML-in-JS hygiene rule.
 */
(function() {
    'use strict';

    function init() {
        // Wait for QuickSiteAdmin to be available
        if (typeof QuickSiteAdmin === 'undefined') {
            setTimeout(init, 50);
            return;
        }

        // Get configuration from data attributes
        const container = document.querySelector('.admin-command-form-page');
        if (!container) return;

const COMMAND_NAME = container.dataset.commandName || '';

/**
 * A one-line hint/blurb paragraph.
 * @param {Array<Node|string|null>} children
 * @param {string} [cls]
 * @returns {HTMLParagraphElement}
 */
function _renderHint(children, cls) {
    return QSDom.el('p', { class: cls || 'admin-hint' }, children);
}

/**
 * A form label.
 * @param {string} text
 * @param {string} [cls]
 * @param {string} [forId]
 * @returns {HTMLLabelElement}
 */
function _renderLabel(text, cls, forId) {
    const props = { class: cls || 'admin-label', text: text };
    if (forId) props.for = forId;
    return QSDom.el('label', props);
}

/**
 * A <button type="button">, so it never submits the form it sits in.
 * @param {string} id
 * @param {string} cls
 * @param {string} text
 * @param {string} [title]
 * @returns {HTMLButtonElement}
 */
function _renderButton(id, cls, text, title) {
    const props = { type: 'button', class: cls, text: text };
    if (id) props.id = id;
    if (title) props.title = title;
    return QSDom.el('button', props);
}

/**
 * The page's own error block, for the two failures that leave no form to fill.
 * @param {string} message
 * @returns {HTMLDivElement}
 */
function _renderAlertError(message) {
    return QSDom.el('div', { class: 'admin-alert admin-alert--error', text: message });
}

/**
 * The banner shown on a command this surface documents but will not run.
 *
 * Sits above the parameters rather than replacing them: the fields are part of
 * the documentation, and a reader comparing this page to the API needs to see
 * them.
 *
 * @param {string} reasonKey  a CONSOLE_NON_EXECUTABLE translation path
 * @returns {HTMLDivElement}
 */
function _renderNotExecutableNotice(reasonKey) {
    return QSDom.el('div', { class: 'admin-alert admin-alert--warning' }, [
        QSDom.el('strong', { text: QSPanelWords.t('commandForm.notExecutable.title') }),
        _renderHint([QSPanelWords.t(reasonKey)])
    ]);
}

/**
 * What stands where a command's fields and button would be, for a role that does not grant it:
 * filterByPermissions() hides the form, and the documentation stays beside this. Not a security
 * control: the command refuses the call whoever sends it.
 *
 * @returns {HTMLDivElement}
 */
function _renderNotPermittedNotice() {
    const role = QuickSiteAdmin.permissions.role;
    let reason = QSPanelWords.t('commandForm.notPermitted.noProject');
    if (role === 'unknown' || role === 'error') {
        reason = QSPanelWords.t('commandForm.notPermitted.unread');
    } else if (role) {
        reason = QSPanelWords.t('commandForm.notPermitted.role', { role: QuickSiteUtils.roleName(role) });
    }
    return QSDom.el('div', { class: 'admin-alert admin-alert--warning', id: 'command-not-permitted' }, [
        QSDom.el('strong', { text: QSPanelWords.t('commandForm.notPermitted.title') }),
        _renderHint([reason])
    ]);
}

/**
 * The picker's value in the field it serves: that field is what the form sends, and its reader can
 * still edit it. A picker emptied empties the field, so no date is sent, and an hour or a minute
 * with no date fills nothing.
 *
 * @param {string} fieldId       the field's id; the picker's parts are named after it
 * @param {boolean} includeTime  whether the value carries the hour and minute
 */
function _fillFromPicker(fieldId, includeTime) {
    const dateInput = document.getElementById(fieldId + '-date');
    const field = document.getElementById(fieldId);
    if (!dateInput || !field) return;
    let value = dateInput.value;
    if (value && includeTime) {
        const hour = document.getElementById(fieldId + '-hour');
        const minute = document.getElementById(fieldId + '-min');
        value = value + 'T' + (hour ? hour.value : '00') + ':' + (minute ? minute.value : '00') + ':00';
    }
    field.value = value;
    field.dispatchEvent(new Event('change', { bubbles: true }));
}

/**
 * Whether help's type for a parameter means JSON: `object`, `array`, or a choice between them
 * (`object|array`), `null` beside them changing nothing. A type that also allows a string
 * (`string|object`) does not: what the field holds is sent as text.
 *
 * @param {string} type
 * @returns {boolean}
 */
function _isJsonType(type) {
    const parts = String(type).split('|').map(part => part.trim()).filter(part => part !== 'null');
    return parts.length > 0 && parts.every(part => part === 'object' || part === 'array');
}

/**
 * The centred placeholder line inside a component-data field area.
 * @param {string} text
 * @param {boolean} [isError]
 * @returns {HTMLParagraphElement}
 */
function _renderCenteredHint(text, isError) {
    return QSDom.el('p', {
        class: isError ? 'admin-hint' : 'admin-hint',
        style: 'text-align: center; padding: var(--space-md);',
        text: text
    });
}

/**
 * The component-data builder shell, shared by addComponentToNode and
 * editComponentToNode — same structure, different wording and field id.
 *
 * @param {string} fieldsId    id for the fields area the form later fills
 * @param {string} subtitleKey translation path for the header subtitle
 * @param {string} emptyKey    translation path for the initial empty line
 * @returns {HTMLDivElement}
 */
function _renderComponentDataBuilder(fieldsId, subtitleKey, emptyKey) {
    return QSDom.el('div', { class: 'admin-component-data-builder' }, [
        QSDom.el('div', { class: 'admin-component-data-header' }, [
            QSDom.el('span', { class: 'admin-label', text: QSPanelWords.t('commandForm.componentData.title') }),
            QSDom.el('span', { class: 'admin-hint', text: QSPanelWords.t(subtitleKey) })
        ]),
        QSDom.el('div', { class: 'admin-component-data-fields', id: fieldsId }, [
            _renderCenteredHint(QSPanelWords.t(emptyKey))
        ])
    ]);
}

/** Replace a container's contents with one centred hint line. */
function _showCenteredHint(container, text, isError) {
    if (!container) return;
    QSDom.clear(container);
    container.appendChild(_renderCenteredHint(text, isError));
}

/**
 * One editable row per component variable, shared by addComponentToNode and
 * editComponentToNode — the two differ only in the id prefix and in whether
 * they seed the inputs with the node's current data.
 *
 * The variable's NAME and TYPE come from the project's own component
 * definitions through fetchHelperData. They land in an id, two data-*
 * attributes, a label and a placeholder, all set through the DOM rather than
 * glued into a markup string.
 *
 * @param {Array<{name: string, type?: string}>} variables
 * @param {string} idPrefix                 e.g. 'data-var-'
 * @param {Object<string,string>} [currentData]  existing values, by variable name
 * @returns {HTMLDivElement} the table wrapper — ONE element
 */
function _renderComponentDataTable(variables, idPrefix, currentData) {
    const table = QSDom.el('div', { class: 'admin-data-table' });
    const data = currentData || {};

    for (const variable of variables) {
        const varName = variable.name;
        const varType = variable.type || 'string';
        const inputId = idPrefix + varName;
        // A `{{$name}}` slot binds the key `$name`, else `name` (qs_resolve_component_placeholders()):
        // the field shows the value the page shows.
        const currentValue = data[varName]
            || (varName.charAt(0) === '$' && !(varName in data) ? data[varName.slice(1)] : '')
            || '';

        const input = QSDom.el('input', {
            type: 'text',
            id: inputId,
            class: 'admin-input',
            'data-var-input': varName,
            placeholder: varType === 'textKey'
                ? QSPanelWords.t('commandForm.componentData.textKeyPlaceholder')
                : QSPanelWords.t('commandForm.componentData.valuePlaceholder', { name: varName })
        });
        if (currentValue) input.value = currentValue;

        let inputArea;
        if (varType === 'textKey') {
            const keySelect = QSDom.el('select', {
                id: inputId + '-select',
                class: 'admin-select admin-select--textkey',
                'data-target': inputId
            });
            QSDom.setSelectPlaceholder(keySelect, QSPanelWords.t('commandForm.componentData.loadingKeys'));
            inputArea = QSDom.el('div', { class: 'admin-textkey-selector' }, [
                keySelect,
                QSDom.el('span', {
                    class: 'admin-hint',
                    text: QSPanelWords.t('commandForm.componentData.orEnterManually')
                }),
                input
            ]);
        } else {
            inputArea = input;
        }

        table.appendChild(QSDom.el('div', {
            class: 'admin-data-row',
            dataset: { varName: varName, varType: varType }
        }, [
            QSDom.el('div', { class: 'admin-data-label' }, [
                _renderLabel(varName, 'admin-label', inputId),
                QSDom.el('span', { class: 'admin-badge admin-badge--small', text: varType })
            ]),
            QSDom.el('div', { class: 'admin-data-input' }, [inputArea])
        ]));
    }

    return table;
}

// Load documentation immediately (init() already waits for DOM ready)
loadCommandDocumentation();

// A form this role cannot use is hidden: the reason stands in its place.
(QuickSiteAdmin.permissionsReady || Promise.resolve()).then(() => {
    const form = document.getElementById('command-form');
    if (!form || !QuickSiteAdmin.permissions.loaded || QuickSiteAdmin.hasPermission(COMMAND_NAME)) return;
    form.parentNode.insertBefore(_renderNotPermittedNotice(), form);
});

async function loadCommandDocumentation() {
    try {
        const result = await QuickSiteAdmin.apiRequest('help', 'GET', null, [COMMAND_NAME]);
        
        if (result.ok && result.data.data) {
            const doc = result.data.data;
            renderCommandForm(doc);
            renderCommandDocs(doc);
            // Initialize enhanced features after form renders
            await initEnhancedFeatures();
        } else {
            const target = document.getElementById('command-params');
            QSDom.clear(target);
            target.appendChild(_renderAlertError(QSPanelWords.t('commandForm.errors.docNotFound')));
        }
    } catch (error) {
        const target = document.getElementById('command-params');
        QSDom.clear(target);
        target.appendChild(_renderAlertError(
            QSPanelWords.t('commandForm.errors.docLoadFailed', { message: error.message })
        ));
    }
}

/**
 * Initialize enhanced features for complex commands
 */
/**
 * The identifier-picker table.
 *
 * Command forms whose field names something that ALREADY EXISTS: a page, a
 * route, an API, an endpoint, a snippet, a language. One mechanism wired many
 * times rather than many implementations - a row here is the whole wiring, and
 * a new command is a row.
 *
 * A row is one spec, or an ARRAY of them when a command carries two pickers
 * (insertSnippet takes a page AND a snippet; importStructureTranslations takes
 * a route AND a language).
 *
 * ⚠ A field is only ever wired when its own help.php description says it
 * REFERENCES an existing thing. A field that NAMES something being created
 * (createProject.name, addStorageItem.id) and a field that merely ECHOES the
 * URL marker (backupProject.name - "the project backed up is ALWAYS the one in
 * the URL marker") are both left as text boxes. A dropdown on either would
 * offer a choice that is refused if taken.
 *
 * `kind` picks the shape (the rows below name the other kinds):
 *   'command'   a command name a filter reads -> the index's commands, searchable, blank
 *               meaning all, and typing stays open for a command the log still holds.
 *   'select'    the route must already exist -> a real dropdown of routes.
 *   'suggest'   a valid value may be OUTSIDE the list -> keep the text input,
 *               hang a <datalist> on it and say so in a hint. Only three
 *               commands need this: setStateStores accepts the special pages
 *               404/500/403/401 that getRoutes does not return, and the two
 *               policy generators NAME a route they are about to create.
 *   'structure' the parameter means a page OR a component depending on a
 *               type/structType field beside it -> convert both to selects and
 *               cascade, the shape editStructure already uses.
 *
 * `allowEmpty` keeps the blank option selectable where blank is meaningful:
 * getStateStores reads "omit to retrieve stores for ALL routes".
 */
// Documented value sets, read from each parameter's own help.php description.
// Bare labels and no translation keys: these are the literal strings the
// command receives, and the boolean renderer below labels its options
// 'true'/'false' for the same reason.
const ENUM_VALUES = {
    // "Where to insert: before, after, or inside". The labels REUSE the keys
    // initAddComponentToNodeForm already uses for the same three values - one
    // set of words for one concept, and they are prose worth translating.
    position: [
        { value: 'before', labelKey: 'commandForm.addComponent.positionBefore' },
        { value: 'after', labelKey: 'commandForm.addComponent.positionAfter' },
        { value: 'inside', labelKey: 'commandForm.addComponent.positionInside' }
    ],
    // moveNode's and addNode's four: the three every insert takes, and "inside-end" (the
    // target's last child) - the editor's drop inside an element, and its Text tab's Inside.
    positionWithEnd: [
        { value: 'before', labelKey: 'commandForm.addComponent.positionBefore' },
        { value: 'after', labelKey: 'commandForm.addComponent.positionAfter' },
        { value: 'inside', labelKey: 'commandForm.addComponent.positionInside' },
        { value: 'inside-end', labelKey: 'commandForm.addComponent.positionInsideEnd' }
    ],
    // "Page-level event the interaction sits on: onload, onresize or onscroll".
    // Literal DOM event names, not prose - labelled bare, the same reasoning
    // the boolean renderer uses for 'true'/'false'.
    pageEvent: [
        { value: 'onload' }, { value: 'onresize' }, { value: 'onscroll' }
    ],
    // The snippet categories, NOT a copy: command-form.php writes the server's one
    // list (qs_snippet_categories()) and hands each one's word, the editor's own.
    snippetCategory: (window.QS_SNIPPET_CATEGORIES || []).map(value => ({
        value: value,
        labelKey: 'preview.snippetCategory' + value.charAt(0).toUpperCase() + value.slice(1)
    }))
};

// The sentinel value a pick-or-type field's "type your own" entry carries.
// Nothing it stands in for can collide with it: addRoute takes a literal route
// segment only as lowercase letters, digits and hyphens, and a parameter segment
// only after a ':', and an event name is validated against a fixed allowlist of
// on* names.
const QS_PICK_CUSTOM = '__custom__';

/**
 * Commands this surface LISTS and DOCUMENTS but does not run, mapped to the
 * translation path explaining why.
 *
 * The rows stay: the console's value is being a COMPLETE view of the API, and a
 * missing row is a second source of truth about what exists. Both commands still
 * open, still show their help documentation and their parameters — only the
 * submit path closes, with the reason on screen.
 *
 * Each entry names a hazard THIS surface creates, which is why the list lives in
 * the panel and not in help.php: `login` here mints a second session on top of
 * the one the panel is already holding, and `logoutSession` here destroys the
 * very session rendering the page. Neither is a property of the command — both
 * are properties of calling it from a page that is itself authenticated. The
 * same two commands are correct and necessary against the Management API.
 *
 * ⚠ NOT a security control. Permissions authorise every command server-side;
 * this is a guard rail on one client.
 */
const CONSOLE_NON_EXECUTABLE = {
    login:         'commandForm.notExecutable.login',
    logoutSession: 'commandForm.notExecutable.logoutSession'
};

/**
 * Commands a given INSTALLATION cannot run, as opposed to the ones above, which
 * this SURFACE must not run.
 *
 * The distinction matters. login and logoutSession are refused here on every
 * installation, because the hazard is the console itself. These are refused only
 * where the operator has switched the feature off — the command is fine, the
 * installation simply does not offer it, and submitting would earn a 403 and
 * nothing else.
 *
 * Same treatment either way: listed, documented, not submittable, reason on
 * screen. `enabled` reads a flag command-form.php emits from the server's own
 * config, so the page never guesses.
 *
 * ⚠ Still not a security control, and less so than the map above: the server
 * refuses these on its own. This only stops the operator discovering it by
 * filling in a form first.
 */
const CONSOLE_DISABLED_BY_CONFIG = {
    register: {
        enabled: () => (window.QS_CONSOLE_FLAGS || {}).selfRegistration !== false,
        reasonKey: 'commandForm.notExecutable.registerDisabled'
    }
};

/**
 * Why this surface will not run `command`, or null when it will.
 * @param {string} command
 * @returns {string|null} a translation path for the reason
 */
function consoleRefusalKey(command) {
    if (CONSOLE_NON_EXECUTABLE[command]) {
        return CONSOLE_NON_EXECUTABLE[command];
    }
    const gate = CONSOLE_DISABLED_BY_CONFIG[command];
    return (gate && !gate.enabled()) ? gate.reasonKey : null;
}

const FIELD_PICKERS = {
    getCommandHistory:           { kind: 'command', param: 'command' },
    // --- the route must already exist: a real dropdown ---------------------
    setRouteResolver:            { kind: 'select', param: 'route', source: 'routes' },
    importStructureTranslations: [
        { kind: 'select', param: 'route', source: 'routes' },
        { kind: 'select', param: 'language', source: 'languages' }
    ],
    getStateStores:              { kind: 'select', param: 'route', source: 'routes', allowEmpty: true },
    // A social preview: every page when the route is left empty, the site's values when it is left empty on a write.
    getSocialPreview:            { kind: 'select', param: 'route', source: 'routes', allowEmpty: true },
    setSocialPreview: [
        { kind: 'select', param: 'route', source: 'routes', allowEmpty: true, placeholder: 'commandForm.select.siteOrRoute' },
        { kind: 'picture', param: 'picture', placeholder: 'commandForm.select.mediaPicture' },
        { kind: 'select', param: 'lang', source: 'languages' }
    ],
    // addPageEvent's `event` takes the same three literals its two siblings
    // already offer as a dropdown (the server's allowlist is one shared array);
    // it was the only one of the three still asking you to type them.
    addPageEvent: [
        { kind: 'select', param: 'pageName', source: 'routes' },
        { kind: 'enum', param: 'event', values: 'pageEvent' },
        { kind: 'jsfunction', param: 'function', eventParam: 'event' }
    ],
    editPageEvent: [
        { kind: 'select', param: 'pageName', source: 'routes' },
        { kind: 'enum', param: 'event', values: 'pageEvent' },
        // "Move the interaction to a different page-level event" — same three.
        { kind: 'enum', param: 'newEvent', values: 'pageEvent' },
        { kind: 'jsfunction', param: 'function', eventParam: 'event' }
    ],
    deletePageEvent: [
        { kind: 'select', param: 'pageName', source: 'routes' },
        { kind: 'enum', param: 'event', values: 'pageEvent' }
    ],
    getPageEvents:               { kind: 'select', param: 'pageName', source: 'routes' },

    // --- a valid value may be OUTSIDE the list: input + suggestions --------
    // setStateStores accepts the special pages 404/500/403/401, which getRoutes
    // does not return; the two policy commands NAME a route they are about to
    // create. A <select> would refuse all three.
    // ⚠ The four special pages are a HARDCODED list, and deliberately so: they
    // are the fixed set setStateStores documents, they are the same on every
    // installation, and getRoutes has no reason to return them. Offering them
    // turns "type 404 and hope" into a pick. If they ever become configurable
    // this is the one place to read them from instead.
    setStateStores:              { kind: 'suggest', param: 'route',
                                   specialValues: ['404', '500', '403', '401'] },
    generateCookiePolicy:        { kind: 'suggest', param: 'route' },
    generatePrivacyPolicy:       { kind: 'suggest', param: 'route' },

    // --- API and endpoint. Endpoints arrive nested inside each api, so the
    //     cascade filters what it already has instead of fetching again. A
    //     blank api means "no filter", which is what the optional apiId
    //     parameters document, so the endpoint list then spans every api.
    editApi:            { kind: 'api', apiParam: 'apiId' },
    deleteApi:          { kind: 'api', apiParam: 'apiId' },
    listApiEndpoints:   { kind: 'api', apiParam: 'apiId', allowEmpty: true },
    getApiEndpoint:     { kind: 'api', apiParam: 'apiId', endpointParam: 'endpointId', allowEmpty: true },
    testApiEndpoint:    { kind: 'api', apiParam: 'apiId', endpointParam: 'endpointId', allowEmpty: true },
    cleanResolverCache: [
        { kind: 'api', apiParam: 'apiId', allowEmpty: true },
        // "Exact endpoint reference (@apiId/endpointId)" - the compound form.
        { kind: 'api', endpointRefParam: 'endpoint', allowEmpty: true }
    ],

    // --- Snippet -----------------------------------------------------------
    getSnippet:       { kind: 'snippet', param: 'id' },
    injectSnippetCss: { kind: 'snippet', param: 'id' },
    duplicateSnippet: { kind: 'snippet', param: 'id' },
    // ⚠ user snippets only: "Core snippets cannot be deleted", so offering one
    // would offer a choice the command refuses.
    deleteSnippet:    { kind: 'snippet', param: 'id', userOnly: true },
    // The category is one of a fixed set the server keeps; "default other".
    createSnippet:    { kind: 'enum', param: 'category', values: 'snippetCategory', defaultValue: 'other' },

    // --- The storage and privacy registries ---------------------------------
    // Each list comes from a read every role that may run these commands holds:
    // listStorageItems and getPrivacyStatus are config.read, the four commands
    // privacy.manage, and every role granted privacy.manage (editor and up) also
    // holds config.read. So a picker never shows its user what they cannot read.
    // An id that must exist is a dropdown; setCollectedDatum CREATES or edits, so
    // its id is the existing ones as suggestions, with free entry. The language a
    // description is read or written in is one the project has; left blank, the
    // command takes the default language.
    deleteStorageItem:    { kind: 'registry', param: 'id', source: 'storageItems' },
    editStorageItem:      { kind: 'registry', param: 'id', source: 'storageItems' },
    deleteCollectedDatum: { kind: 'registry', param: 'id', source: 'collectedData' },
    setCollectedDatum: [
        { kind: 'registry', param: 'id', source: 'collectedData', freeEntry: true },
        { kind: 'select', param: 'lang', source: 'languages' }
    ],
    listStorageItems:     { kind: 'select', param: 'lang', source: 'languages' },
    getPrivacyStatus:     { kind: 'select', param: 'lang', source: 'languages' },

    // --- Language: the languages the project ALREADY HAS -------------------
    // Labelled with each language's name, and without the default: deleteLang
    // answers "Cannot remove default language", so offering it would offer a
    // choice the command refuses.
    deleteLang:         { kind: 'language', param: 'code', source: 'project', exclude: 'default' },

    // --- Language: a NEW one, from the installation's language list --------
    // addLang leaves out the languages the project already has (it answers 409).
    // createProject preselects the installation's default language, the one the
    // command uses when none is sent.
    addLang:            { kind: 'language', param: 'code', source: 'list', exclude: 'project' },
    createProject:      { kind: 'language', param: 'language', source: 'list', preselect: 'default' },

    // --- the parameter is a page OR a component, per its type field -------
    //
    // `nodeParams` is the THIRD cascade level: type -> name -> node. One row
    // carries every node field of its command, so moveNode's two ids are one
    // row rather than two - a second row for the same command is the collision
    // insertSnippet already had to have unpicked.
    //
    // ⚠ EVERY node field here takes a DOT PATH. The four interaction commands
    // are documented as taking a `data-qs-node` value like "hero/cta-button";
    // that documentation is stale. data-qs-node CARRIES the dot path, and all
    // four resolve their id through NodeNavigator::getNode, which parses
    // nothing else.
    //
    // `allowRoot` prepends the literal "root", which is a documented value that
    // is NOT a node - true for every structure type, or an array naming the
    // types that accept it (duplicateNode refuses root unless type=component).
    moveNode: [
        { kind: 'structure', typeParam: 'type', param: 'name',
          nodeParams: ['sourceNodeId', 'targetNodeId'] },
        // "default: after" — optional, so the select shows what it will send.
        { kind: 'enum', param: 'position', values: 'positionWithEnd', defaultValue: 'after' }
    ],
    deleteNode:        { kind: 'structure', typeParam: 'type', param: 'name',
                         nodeParams: ['nodeId'] },
    duplicateNode:     { kind: 'structure', typeParam: 'type', param: 'name',
                         nodeParams: ['nodeId'], allowRoot: ['component'] },
    addNode: [
        { kind: 'structure', typeParam: 'type', param: 'name',
          nodeParams: ['targetNodeId'], allowRoot: true },
        // "default after" — optional, so the select shows what it will send.
        { kind: 'enum', param: 'position', values: 'positionWithEnd', defaultValue: 'after' },
        { kind: 'tag', param: 'tag' }
    ],
    // The tag a node becomes; blank keeps the one it has.
    editNode: [
        { kind: 'structure', typeParam: 'type', param: 'name',
          nodeParams: ['nodeId'] },
        { kind: 'tag', param: 'tag' }
    ],
    insertSnippet: [
        { kind: 'structure', typeParam: 'type', param: 'name',
          nodeParams: ['targetNodeId'], allowRoot: true },
        { kind: 'snippet', param: 'snippetId' }
    ],
    addComplexElement: [
        { kind: 'structure', typeParam: 'structType', param: 'pageName',
          nodeParams: ['targetNodeId'], allowRoot: true },
        // 'Default "after"' — optional.
        { kind: 'enum', param: 'position', values: 'position', defaultValue: 'after' }
    ],
    //
    // `eventParams` is a FOURTH cascade level: type -> name -> node -> event.
    // One fetch of listInteractions feeds it, and the SOURCE differs per field
    // because the commands mean different things by "event":
    //
    //   'available' — availableEventsGrouped, what the chosen node's TAG can
    //                 carry. For attaching something new, or moving it.
    //   'existing'  — the keys of groupedByEvent, the events the node ACTUALLY
    //                 has. "Event name containing the interaction to edit" —
    //                 an event with nothing on it is not editable, and offering
    //                 one is the defect this picker work exists to avoid.
    //
    // ⚠ 'available' is NARROWER than what the command accepts: addInteraction
    // and editInteraction validate against the flat union of every tag's events
    // (25), while the tag-filtered list is the subset this element supports.
    // Those two therefore get the free-entry escape; 'existing' needs none,
    // because the node's own interactions ARE the complete valid set.
    listInteractions:  { kind: 'structure', typeParam: 'structType', param: 'pageName',
                         nodeParams: ['nodeId'] },
    addInteraction: [
        { kind: 'structure', typeParam: 'structType', param: 'pageName',
          nodeParams: ['nodeId'],
          eventParams: [{ param: 'event', source: 'available' }] },
        { kind: 'jsfunction', param: 'function', eventParam: 'event' }
    ],
    editInteraction: [
        { kind: 'structure', typeParam: 'structType', param: 'pageName',
          nodeParams: ['nodeId'],
          eventParams: [
              { param: 'event', source: 'existing' },
              // "New event name to move this interaction to" — a destination,
              // so it takes the tag's events, not the node's current ones.
              { param: 'newEvent', source: 'available' }
          ] },
        { kind: 'jsfunction', param: 'function', eventParam: 'event' }
    ],
    deleteInteraction: { kind: 'structure', typeParam: 'structType', param: 'pageName',
                         nodeParams: ['nodeId'],
                         eventParams: [{ param: 'event', source: 'existing' }] }
};

/**
 * Wrap a <select> in QSSearchableSelect: inline search, keyboard navigation,
 * optgroup filtering, and matching on data-description as well as the label.
 *
 * The component WRAPS rather than replaces — the native <select> stays in the
 * DOM as the data store, so `.value`, `change` events, `required` and the
 * form's own field collection keep working. Nothing about the shared component
 * is modified by adopting it here.
 *
 * Applied to every picker select whose options come from PROJECT DATA, where
 * the list is as long as the project is big. NOT applied to the enum selects,
 * whose options are three or four documented literals — a search box over three
 * items is chrome, not help.
 *
 * @param {HTMLSelectElement} select
 * @param {string} placeholder  shown on the trigger while nothing is chosen
 * @returns {Object|null} the picker instance, also parked on select._qsPicker
 */
function _makeSearchable(select, placeholder) {
    if (!select || !window.QSSearchableSelect) return null;
    if (select._qsPicker) return select._qsPicker;

    // The search box and the empty state reuse the keys the panel already has
    // for exactly those two strings rather than minting a pair beside them.
    select._qsPicker = new window.QSSearchableSelect(select, {
        placeholder: placeholder,
        searchPlaceholder: QSPanelWords.t('common.search'),
        emptyText: QSPanelWords.t('common.noResults')
    });
    _syncPicker(select);
    return select._qsPicker;
}

/**
 * Re-read a wrapped select after its options or its disabled state changed.
 *
 * refresh() re-reads the options, the trigger label and the disabled state:
 * the native select is hidden, so the cascade's "pick the level above first"
 * affordance shows on the wrapper's own trigger.
 *
 * A no-op on an unwrapped select, so every call site can be unconditional.
 *
 * @param {HTMLSelectElement} select
 */
function _syncPicker(select) {
    const picker = select && select._qsPicker;
    if (!picker) return;
    picker.refresh();
}

/**
 * populateSelect + appendOptionsToSelect + setSelectPlaceholder, each followed
 * by the wrapper sync.
 *
 * They exist so that adopting the wrapper did not scatter a `_syncPicker` call
 * beside every populate in the file — one forgotten call is a dropdown that
 * silently shows the previous level's options.
 */
async function _populateArm(select, arm, params, placeholder) {
    await QuickSiteAdmin.populateSelect(select, arm, params || [], placeholder);
    _syncPicker(select);
}

function _appendOptions(select, rows) {
    QuickSiteAdmin.appendOptionsToSelect(select, rows);
    _syncPicker(select);
}

function _placeholder(select, text, opts) {
    const option = QSDom.setSelectPlaceholder(select, text, opts);
    // ⚠ The wrapper shows ITS OWN `placeholder` whenever the blank option is
    // selected, not the blank option's text — so a cascade that changes its
    // placeholder ("Select type first…" -> "Select name first…" -> "Select
    // target node…") would keep reading the first one on the trigger, and the
    // field would say the wrong thing about why it is empty.
    if (select && select._qsPicker) select._qsPicker.placeholder = text;
    _syncPicker(select);
    return option;
}

/**
 * Move one field's group to sit directly after another's.
 *
 * The form renders REQUIRED parameters first and optional ones under a second
 * heading, which separates pairs that have to be answered together:
 *
 *   - `pageName` is optional ("required when structType is page"), so it landed
 *     below the node field it must be answered BEFORE — the cascade read as
 *     broken when it was only badly ordered.
 *   - `newEvent` is optional, so the field saying where an interaction moves TO
 *     landed far below the one saying where it is now.
 *
 * Safe to move: the URL is built from fields marked `data-url-param`, which is
 * set only for parameters help.php writes in braces, and no command this is
 * used on has one — so no request changes shape. A pair added here must keep
 * that true: neither of its fields may be a URL parameter.
 *
 * @param {HTMLElement} anchorEl  the field to sit after
 * @param {HTMLElement} movedEl   the field to move
 */
function _placeFieldAfter(anchorEl, movedEl) {
    const anchorGroup = anchorEl && anchorEl.closest('.admin-form-group');
    const movedGroup = movedEl && movedEl.closest('.admin-form-group');
    if (!anchorGroup || !movedGroup || anchorGroup === movedGroup) return;
    if (anchorGroup.parentNode !== movedGroup.parentNode) return;
    anchorGroup.parentNode.insertBefore(movedGroup, anchorGroup.nextSibling);
}

/**
 * Show the name field only for the types that take one.
 *
 * menu and footer have no name, and the field said so in a placeholder nobody
 * had reason to read. Hiding it removes the question instead of answering it.
 * The field stays disabled while hidden, so `new FormData(form)` skips it and
 * the request is unchanged either way.
 *
 * @param {HTMLElement} nameSelect
 * @param {boolean} show
 */
function _showNameField(nameSelect, show) {
    const group = nameSelect && nameSelect.closest('.admin-form-group');
    if (group) group.hidden = !show;
}

/**
 * Set a cascade field's disabled state through the wrapper as well as on the
 * native element, so the level you cannot use yet also LOOKS unusable.
 *
 * @param {HTMLSelectElement} select
 * @param {boolean} flag
 */
function _setDisabled(select, flag) {
    if (!select) return;
    select.disabled = !!flag;
    _syncPicker(select);
}

/**
 * A route field where the value may legitimately NOT exist yet: a picker of the
 * project's real routes, plus an explicit escape to type something new.
 *
 * ⚠ This is the hybrid shape the preview's own route picker already uses
 * (`preview-js-interactions.js` -> `_renderRouteArgRow`), reproduced here rather
 * than reinvented: a QSSearchableSelect over the known values, a sentinel
 * option at the top of the list that swaps the row to a free-text input, and a
 * back button to return. It even reuses that picker's CSS classes
 * (`qs-route-picker*`, which live in the globally loaded `admin.css`), so the
 * two surfaces look identical because they ARE the same widget.
 *
 * It replaces an <input> + <datalist>, which was correct but unreadable: a
 * datalist looks exactly like a plain text box until you happen to click it, so
 * nothing told the caller either that suggestions existed or that typing a new
 * value was allowed. Both are now visible without clicking anything.
 *
 * ⚠ EXACTLY ONE of the select and the input carries the field's `name` at a
 * time, because the form is collected with `new FormData(form)` — two elements
 * sharing a name would submit both values.
 *
 * cfg.specialValues names documented values the arm does not return (the state
 * stores accept 404/500/403/401, which getRoutes has no reason to list); they
 * are offered under their own heading rather than left for the caller to guess.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 * @returns {Promise<void>}
 */
/**
 * Turn a plain text field into a PICK-OR-TYPE field: a searchable dropdown of
 * the known values, with a sentinel entry at the top of the list that swaps the
 * row to a free-text input and a back button that returns.
 *
 * ⚠ EXACTLY ONE of the select and the input carries the field's `name` at a
 * time, and its `required` flag and url-param marker travel with it — the form
 * is collected with `new FormData(form)`, so two elements sharing a name would
 * submit both values.
 *
 * The `qs-route-picker*` classes are this widget's styling in `admin.css`, and
 * they are the same classes the preview's copy of the widget uses, so the two
 * surfaces stay identical without the rules being written twice.
 *
 * Caller fills the select AFTER this returns, and calls `syncPicker()` when it
 * does. The sentinel is already in place by then, so it stays at the top.
 *
 * @param {HTMLFormElement} form
 * @param {string} param            the field name
 * @param {Object} opts             {sentinelText, sentinelHint, inputPlaceholder, placeholder}
 * @returns {{select: HTMLSelectElement, input: HTMLInputElement}|null}
 */
function _initPickOrType(form, param, opts) {
    const input = form.querySelector('[name="' + param + '"]');
    if (!input || input.tagName === 'SELECT' || input.closest('.qs-route-picker')) return null;

    const wrap = QSDom.el('div', { class: 'qs-route-picker' });
    const select = QSDom.el('select', { name: param, class: 'admin-select' });
    const custom = QSDom.el('input', {
        type: 'text',
        class: 'qs-route-picker__custom-input',
        placeholder: opts.inputPlaceholder
    });
    custom.style.display = 'none';
    const backBtn = QSDom.el('button', {
        type: 'button',
        class: 'qs-route-picker__back',
        title: QSPanelWords.t('commandForm.select.backToPicker'),
        text: '←'
    });
    backBtn.style.display = 'none';

    const wasRequired = input.required;
    const isUrlParam = input.dataset.urlParam !== undefined;
    // The select starts as the live field, so it starts holding the flags.
    // activate() moves them on every swap; this is the initial state.
    if (wasRequired) select.required = true;
    if (isUrlParam) select.dataset.urlParam = '';

    input.replaceWith(wrap);
    wrap.appendChild(select);
    wrap.appendChild(custom);
    wrap.appendChild(backBtn);

    /** Move the field's identity — and its required flag — to one element. */
    function activate(el, other) {
        other.removeAttribute('name');
        other.required = false;
        if (isUrlParam) delete other.dataset.urlParam;
        el.setAttribute('name', param);
        el.required = wasRequired;
        if (isUrlParam) el.dataset.urlParam = '';
    }

    function swapToCustom() {
        if (select._qsPicker && select._qsPicker.containerEl) {
            select._qsPicker.containerEl.style.display = 'none';
        }
        custom.style.display = '';
        backBtn.style.display = '';
        activate(custom, select);
        custom.focus();
    }

    function swapToPicker() {
        if (select._qsPicker && select._qsPicker.containerEl) {
            select._qsPicker.containerEl.style.display = '';
        }
        custom.style.display = 'none';
        backBtn.style.display = 'none';
        custom.value = '';
        activate(select, custom);
        select.value = '';
        _syncPicker(select);
    }

    select.addEventListener('change', () => {
        if (select.value === QS_PICK_CUSTOM) swapToCustom();
    });
    backBtn.addEventListener('click', swapToPicker);

    _makeSearchable(select, opts.placeholder);
    _placeholder(select, opts.placeholder);

    // The escape hatch sits at the TOP of the list, where it is seen before the
    // caller concludes the value they want is missing.
    select.appendChild(QSDom.el('option', {
        value: QS_PICK_CUSTOM,
        text: opts.sentinelText,
        'data-description': opts.sentinelHint
    }));

    return { select: select, input: custom };
}

/**
 * A route field where the value may legitimately NOT exist yet.
 *
 * cfg.specialValues names documented values the arm does not return (the state
 * stores accept 404/500/403/401, which getRoutes has no reason to list); they
 * are offered under their own heading rather than left for the caller to guess.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 * @returns {Promise<void>}
 */
async function _initRouteSuggest(form, cfg) {
    const built = _initPickOrType(form, cfg.param, {
        placeholder: QSPanelWords.t('commandForm.select.route'),
        sentinelText: QSPanelWords.t('commandForm.select.routeCustom'),
        sentinelHint: QSPanelWords.t('commandForm.select.routeCustomHint'),
        inputPlaceholder: QSPanelWords.t('commandForm.select.routeSuggest')
    });
    if (!built) return;
    const select = built.select;

    let routes = [];
    try {
        routes = await QuickSiteAdmin.fetchHelperData('routes');
    } catch (error) {
        routes = []; // the sentinel still stands; the field is still usable
    }
    if (Array.isArray(routes) && routes.length) {
        const group = QSDom.el('optgroup', { label: QSPanelWords.t('commandForm.select.routeExisting') });
        routes.forEach(r => group.appendChild(QSDom.el('option', { value: r.value, text: r.label || r.value })));
        select.appendChild(group);
    }
    if (cfg.specialValues && cfg.specialValues.length) {
        const group = QSDom.el('optgroup', { label: QSPanelWords.t('commandForm.select.routeSpecial') });
        cfg.specialValues.forEach(v => group.appendChild(QSDom.el('option', { value: v, text: v })));
        select.appendChild(group);
    }
    _syncPicker(select);
}

/**
 * A command name: every command the index lists, in its groups, searchable. The page holds the
 * list (QS_COMMAND_GROUPS, the index's own). Blank means all, and a name can still be typed, as
 * a log keeps the name of a command that has since been removed.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 */
function _initCommandPicker(form, cfg) {
    const built = _initPickOrType(form, cfg.param, {
        placeholder: QSPanelWords.t('commandForm.select.allCommands'),
        sentinelText: QSPanelWords.t('commandForm.select.commandCustom'),
        sentinelHint: QSPanelWords.t('commandForm.select.commandCustomHint'),
        inputPlaceholder: QSPanelWords.t('commandForm.select.commandCustomPlaceholder')
    });
    if (!built) return;
    (window.QS_COMMAND_GROUPS || []).forEach(group => {
        built.select.appendChild(QSDom.el('optgroup', { label: group.label }, (group.commands || []).map(name =>
            QSDom.el('option', { value: name, text: name }))));
    });
    _syncPicker(built.select);
}

/**
 * Swap a text input for a dropdown fed by one of the /admin/api helper arms.
 *
 * Used where the parameter's own description says the value must already
 * exist, so constraining it refuses nothing valid.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row; cfg.source names the arm
 * @returns {Promise<HTMLSelectElement|null>}
 */
async function _initArmSelect(form, cfg) {
    const select = _swapForSelect(form, cfg.param);
    if (!select) return null;

    // allowEmpty keeps the blank option meaningful: getStateStores reads
    // "omit to retrieve stores for ALL routes". A row whose blank means something
    // else names its own words (setSocialPreview: the whole site).
    const placeholder = cfg.placeholder
        ? QSPanelWords.t(cfg.placeholder)
        : cfg.source === 'languages'
            ? QSPanelWords.t('commandForm.select.language')
            : (cfg.allowEmpty ? QSPanelWords.t('commandForm.select.allRoutes') : QSPanelWords.t('commandForm.select.route'));

    _makeSearchable(select, placeholder);
    await _populateArm(select, cfg.source || 'routes', [], placeholder);
    return select;
}

/**
 * A picture from Media: a searchable dropdown of the pictures a card can show
 * (QSMediaPictures, js/core/media-pictures.js, the list the Social previews page
 * offers too). A read that fails leaves the field a text box, still submittable.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row: param, placeholder (a word's key)
 */
async function _initMediaPicturePicker(form, cfg) {
    const input = form.querySelector('[name="' + cfg.param + '"]');
    if (!input || input.tagName === 'SELECT' || !window.QSMediaPictures) return;
    const pictures = await window.QSMediaPictures.list();
    if (!pictures) return;
    const select = _swapForSelect(form, cfg.param);
    if (!select) return;
    const placeholder = QSPanelWords.t(cfg.placeholder);
    _makeSearchable(select, placeholder);
    _placeholder(select, pictures.length ? placeholder : QSPanelWords.t('commandForm.empty.noImages'));
    _appendOptions(select, pictures);
}

/**
 * Replace a form field with an empty <select> carrying its name, its required
 * flag and its url-param marker. Returns null when the field is missing or has
 * already been converted, so every caller can no-op safely.
 *
 * @param {HTMLFormElement} form
 * @param {string} paramName
 * @returns {HTMLSelectElement|null}
 */
function _swapForSelect(form, paramName) {
    const input = form.querySelector('[name="' + paramName + '"]');
    if (!input || input.tagName === 'SELECT') return null;

    const select = QSDom.el('select', { name: paramName, class: 'admin-select' });
    if (input.required) select.required = true;
    if (input.dataset.urlParam !== undefined) select.dataset.urlParam = '';
    input.replaceWith(select);
    return select;
}

/**
 * Fill a <select> with {value, label} rows behind a placeholder.
 *
 * @param {HTMLSelectElement} select
 * @param {Array<{value: string, label: string}>} rows
 * @param {string} placeholder
 */
function _fillSelect(select, rows, placeholder) {
    QSDom.setSelectPlaceholder(select, placeholder);
    rows.forEach(r => {
        const props = { value: r.value, text: r.label };
        // The wrapper matches a search against data-description as well as the
        // label, so a row carrying one becomes findable by it. The verb picker
        // supplies it; the rest have nothing to say beyond their label.
        if (r.description) props['data-description'] = r.description;
        select.appendChild(QSDom.el('option', props));
    });
    _syncPicker(select);
}

/**
 * Replace a text input with a select of documented literal values.
 *
 * No fetch and no source: the values come from the parameter's own description.
 * cfg.defaultValue preselects the documented default, so a field that would
 * otherwise default SERVER-side shows what it is about to send. A parameter
 * with no documented default starts on the blank placeholder instead - which
 * on a required field is what makes it an explicit choice.
 *
 * ⚠ Every value is offered even where the description says one is FORCED under
 * some condition (position becomes "inside" when targetNodeId="root"). The
 * server enforces that; a dropdown that pre-empted it would be guessing at
 * state this form does not have.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 */
function _initEnumSelect(form, cfg) {
    const select = _swapForSelect(form, cfg.param);
    if (!select) return;

    _fillSelect(
        select,
        (ENUM_VALUES[cfg.values] || []).map(v => ({
            value: v.value,
            label: v.labelKey ? QSPanelWords.t(v.labelKey) : v.value
        })),
        QSPanelWords.t('commandForm.field.selectPlaceholder'));

    if (cfg.defaultValue) select.value = cfg.defaultValue;
}

/**
 * Tag picker: the tags addNode and editNode take, grouped and described as the
 * editor's HTML Tag picker shows them, searchable by a tag or its description.
 * command-form.php writes the groups from TagRegistry, so the page keeps no list of
 * its own; every tag the commands accept is in them, the ones the editor's picker
 * leaves out in its last group.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 */
function _initTagSelect(form, cfg) {
    const select = _swapForSelect(form, cfg.param);
    if (!select) return;

    QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.field.selectPlaceholder'));
    (window.QS_TAG_GROUPS || []).forEach(group => {
        select.appendChild(QSDom.el('optgroup', { label: group.label }, (group.tags || []).map(tag => {
            const props = { value: tag.value, text: '<' + tag.value + '>' };
            if (tag.description) props['data-description'] = tag.description;
            return QSDom.el('option', props);
        })));
    });
    _makeSearchable(select, QSPanelWords.t('commandForm.field.selectPlaceholder'));
}

/**
 * Snippet picker, read from the listSnippets COMMAND.
 *
 * There is no /admin/api arm for snippets; preview.js reads the command
 * directly and so does this, which keeps the caller's own permission check as
 * the gate rather than adding a registration layer for the same data.
 *
 * ⚠ cfg.userOnly drops the core snippets. deleteSnippet's description is
 * "Core snippets cannot be deleted", so listing one would offer a choice the
 * command refuses - the same defect as a dropdown on an echo-check field.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 * @returns {Promise<void>}
 */
async function _initSnippetSelect(form, cfg) {
    const select = _swapForSelect(form, cfg.param);
    if (!select) return;

    _makeSearchable(select, QSPanelWords.t('commandForm.select.snippet'));
    _placeholder(select, QSPanelWords.t('commandForm.select.snippet'));

    let snippets = [];
    try {
        const res = await QuickSiteAdmin.apiRequest('listSnippets', 'GET');
        snippets = (res && res.ok && res.data && res.data.data && res.data.data.snippets) || [];
    } catch (error) {
        return; // the placeholder stands; the field is still submittable
    }

    const rows = snippets
        .filter(s => !(cfg.userOnly && s.source === 'core'))
        .map(s => ({
            value: s.id,
            label: s.name ? s.name + ' (' + s.id + ')' : s.id
        }));

    _fillSelect(select, rows, QSPanelWords.t('commandForm.select.snippet'));
}

/**
 * A field naming an entry of the project's storage registry (listStorageItems) or of
 * its collected data (getPrivacyStatus): a searchable dropdown of the ids, or, with
 * cfg.freeEntry, the ids as suggestions with a way to type a new one (the route
 * picker's pick-or-type). An empty registry leaves the placeholder alone, as every
 * picker does; a read that fails too, and the field stays submittable. The list is
 * read again after the command succeeds: a delete or a rename changed it.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row (cfg.source 'storageItems' | 'collectedData')
 * @returns {Promise<void>}
 */
async function _initRegistryPicker(form, cfg) {
    const storage = cfg.source === 'storageItems';
    const placeholder = QSPanelWords.t(storage ? 'commandForm.select.storageItem' : 'commandForm.select.collectedDatum');

    let select;
    let group = null;
    if (cfg.freeEntry) {
        const built = _initPickOrType(form, cfg.param, {
            placeholder: placeholder,
            sentinelText: QSPanelWords.t('commandForm.select.collectedDatumCustom'),
            sentinelHint: QSPanelWords.t('commandForm.select.collectedDatumCustomHint'),
            inputPlaceholder: QSPanelWords.t('commandForm.select.collectedDatumPlaceholder')
        });
        if (!built) return;
        select = built.select;
    } else {
        select = _swapForSelect(form, cfg.param);
        if (!select) return;
        _makeSearchable(select, placeholder);
        _placeholder(select, placeholder);
    }

    const rows = async () => {
        try {
            const res = await QuickSiteAdmin.apiRequest(storage ? 'listStorageItems' : 'getPrivacyStatus', 'GET');
            const data = (res && res.ok && res.data && res.data.data) || {};
            const list = (storage ? data.items : data.collectedData) || [];
            return list.filter(row => row && row.id !== undefined && row.id !== '').map(row => ({
                value: String(row.id),
                label: String(row.id),
                // Found by what it is as well as by its id.
                description: storage
                    ? [row.scope, row.category].filter(Boolean).join(' · ')
                    : String(row.label || '')
            }));
        } catch (error) {
            return [];
        }
    };

    const load = async () => {
        const found = await rows();
        if (!cfg.freeEntry) {
            _fillSelect(select, found, placeholder);
            return;
        }
        if (group) group.remove();
        group = null;
        if (found.length) {
            group = QSDom.el('optgroup', { label: QSPanelWords.t('commandForm.select.collectedDatumExisting') }, found.map(r =>
                QSDom.el('option', { value: r.value, text: r.label, 'data-description': r.description })));
            select.appendChild(group);
        }
        _syncPicker(select);
    };
    await load();

    form.addEventListener('command-success', async (e) => {
        if (e.detail.command === COMMAND_NAME) {
            await load();
        }
    });
}

/**
 * setRouteResolver's form: one line to the Sitemap, where each route's resolver has
 * an editor of its own, under the route field.
 */
function initRouteResolverNote() {
    const field = document.querySelector('#command-form [name="route"]');
    const group = field && field.closest('.admin-form-group');
    if (!group) return;
    const href = QuickSiteAdmin.config.adminBase + '/sitemap';
    group.appendChild(_renderHint(QSPanelWords.parts('commandForm.setRouteResolver.sitemapNote', {
        link: QSDom.el('a', { href: href, text: QSPanelWords.t('commandForm.setRouteResolver.sitemapLink') })
    })));
}

/**
 * A language field: a searchable dropdown, each language labelled with its name.
 *
 *   cfg.source 'list'    the installation's language list (getLanguageList), for
 *                        a field that ADDS a language. cfg.exclude 'project'
 *                        leaves out the ones the project already has.
 *   cfg.source 'project' the project's own languages (getLangList), for a field
 *                        that names one it HAS. cfg.exclude 'default' leaves out
 *                        the project's default language.
 *   cfg.preselect 'default' preselects the installation's default language
 *                        (getLanguageList's default_language) when it is offered:
 *                        the language a NEW project starts in when none is sent,
 *                        so the form shows what the command would use anyway.
 *
 * The options are read again after the command succeeds: a language was just
 * added or removed, and the list must not offer it the wrong way round.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 * @returns {Promise<void>}
 */
async function _initLanguagePicker(form, cfg) {
    const select = _swapForSelect(form, cfg.param);
    if (!select) return;

    const placeholder = QSPanelWords.t('commandForm.select.language');
    _makeSearchable(select, placeholder);

    const load = async () => {
        let offer = { rows: [], preferred: null };
        try {
            offer = await _languageRows(cfg);
        } catch (error) {
            // the placeholder stands; the field is still submittable
        }
        _fillSelect(select, offer.rows, placeholder);
        if (offer.preferred && offer.rows.some(r => r.value === offer.preferred)) {
            select.value = offer.preferred;
            _syncPicker(select);
        }
    };
    await load();

    form.addEventListener('command-success', async (e) => {
        if (e.detail.command === COMMAND_NAME) {
            await load();
        }
    });
}

/**
 * What a language picker offers, per its FIELD_PICKERS row: the {value, label}
 * rows, and the code to preselect (null when the row asks for none).
 *
 * @param {Object} cfg
 * @returns {Promise<{rows: Array<{value: string, label: string}>, preferred: ?string}>}
 */
async function _languageRows(cfg) {
    const read = async (command) => {
        const res = await QuickSiteAdmin.apiRequest(command, 'GET');
        return (res && res.ok && res.data && res.data.data) || {};
    };
    const label = (name, code) => (name && name !== code) ? name + ' (' + code + ')' : code;

    const needsProject = cfg.source === 'project' || cfg.exclude === 'project';
    const project = needsProject ? await read('getLangList') : {};
    const projectCodes = Array.isArray(project.languages) ? project.languages : [];

    if (cfg.source === 'project') {
        const names = project.language_names || {};
        return {
            rows: projectCodes
                .filter(code => !(cfg.exclude === 'default' && code === project.default_language))
                .map(code => ({ value: code, label: label(names[code], code) })),
            preferred: null
        };
    }

    const list = await read('getLanguageList');
    const languages = Array.isArray(list.languages) ? list.languages : [];
    return {
        rows: languages
            .filter(l => !(cfg.exclude === 'project' && projectCodes.includes(l.code)))
            // Its name in the panel's language as the item's line, which the search matches too ("Dutch" finds Nederlands).
            .map(l => ({ value: l.code, label: label(l.name, l.code), description: QSPanelWords.languageName(l.code, l.name) })),
        preferred: (cfg.preselect === 'default' && typeof list.default_language === 'string') ? list.default_language : null
    };
}

/**
 * API picker, and the endpoint picker that cascades from it.
 *
 * listApiEndpoints returns every api with its endpoints NESTED inside it, so
 * one fetch feeds both levels and changing the api filters what is already in
 * hand. A blank api means "no filter" - which is what the optional apiId
 * parameters document - so the endpoint list then spans every api and its
 * labels carry the api id to tell duplicates apart.
 *
 * cfg.endpointRefParam handles cleanResolverCache's compound
 * "@apiId/endpointId" form instead of a plain endpoint id.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 * @returns {Promise<void>}
 */
async function _initApiEndpointPicker(form, cfg) {
    const apiSelect = cfg.apiParam ? _swapForSelect(form, cfg.apiParam) : null;
    const endpointSelect = cfg.endpointParam ? _swapForSelect(form, cfg.endpointParam) : null;
    const refSelect = cfg.endpointRefParam ? _swapForSelect(form, cfg.endpointRefParam) : null;
    if (!apiSelect && !endpointSelect && !refSelect) return;

    const apiPlaceholder = cfg.allowEmpty
        ? QSPanelWords.t('commandForm.select.allApis')
        : QSPanelWords.t('commandForm.select.api');
    if (apiSelect) {
        _makeSearchable(apiSelect, apiPlaceholder);
        _placeholder(apiSelect, apiPlaceholder);
    }
    if (endpointSelect) {
        _makeSearchable(endpointSelect, QSPanelWords.t('commandForm.select.endpoint'));
        _placeholder(endpointSelect, QSPanelWords.t('commandForm.select.endpoint'));
    }
    if (refSelect) {
        _makeSearchable(refSelect, QSPanelWords.t('commandForm.select.endpointRef'));
        _placeholder(refSelect, QSPanelWords.t('commandForm.select.endpointRef'));
    }

    let apis = [];
    try {
        const res = await QuickSiteAdmin.apiRequest('listApiEndpoints', 'GET');
        apis = (res && res.ok && res.data && res.data.data && res.data.data.apis) || [];
    } catch (error) {
        return;
    }

    if (apiSelect) {
        _fillSelect(apiSelect,
            apis.map(a => ({ value: a.apiId, label: a.name ? a.name + ' (' + a.apiId + ')' : a.apiId })),
            apiPlaceholder);
    }

    /** Endpoints of one api, or of every api when none is chosen. */
    function endpointRows(apiId, compound) {
        const chosen = apiId ? apis.filter(a => a.apiId === apiId) : apis;
        const rows = [];
        chosen.forEach(a => {
            (a.endpoints || []).forEach(e => {
                const label = (e.name || e.id) + (apiId ? '' : ' — ' + a.apiId);
                rows.push({ value: compound ? '@' + a.apiId + '/' + e.id : e.id, label: label });
            });
        });
        return rows;
    }

    if (endpointSelect) {
        _fillSelect(endpointSelect, endpointRows(apiSelect ? apiSelect.value : '', false),
            QSPanelWords.t('commandForm.select.endpoint'));
    }
    if (refSelect) {
        _fillSelect(refSelect, endpointRows('', true), QSPanelWords.t('commandForm.select.endpointRef'));
    }

    // The api drives the endpoint list, so it belongs ABOVE it. The form
    // renders required parameters first and `apiId` is an optional filter,
    // which put the field you pick FIRST in second place.
    if (apiSelect && endpointSelect) {
        const apiGroup = apiSelect.closest('.admin-form-group');
        const endpointGroup = endpointSelect.closest('.admin-form-group');
        if (apiGroup && endpointGroup && apiGroup.parentNode === endpointGroup.parentNode) {
            endpointGroup.parentNode.insertBefore(apiGroup, endpointGroup);
        }
    }

    if (apiSelect && (endpointSelect || refSelect)) {
        apiSelect.addEventListener('change', () => {
            const id = apiSelect.value;
            if (endpointSelect) {
                _fillSelect(endpointSelect, endpointRows(id, false), QSPanelWords.t('commandForm.select.endpoint'));
            }
            if (refSelect) {
                _fillSelect(refSelect, endpointRows(id, true), QSPanelWords.t('commandForm.select.endpointRef'));
            }
        });
    }
}

/**
 * Convert a type/structType field, its page-or-component field, and any node-id
 * fields into cascading selects: type -> name -> node.
 *
 * Which list the second field takes depends on the first: a page name when the
 * type is "page", a component name when it is "component", and nothing at all
 * for menu/footer, where the parameter is not required.
 *
 * The third level reads the `structure-nodes` arm, which runs getStructure and
 * returns EVERY node of the chosen structure, labelled with its tag, first
 * class and id and indented by depth — the same arm and the same labels
 * editStructure has always used. Because the enumeration is complete, a select
 * refuses nothing the command would have accepted from a text box, with one
 * exception the row has to name: the literal "root", which is a valid value
 * that is not a node. cfg.allowRoot prepends it.
 *
 * menu and footer have nodes but no name, so they load as soon as the type is
 * picked; page and component wait for the name.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row
 * @returns {Promise<void>}
 */
async function _initStructurePicker(form, cfg) {
    const typeInput = form.querySelector('[name="' + cfg.typeParam + '"]');
    const nameInput = form.querySelector('[name="' + cfg.param + '"]');
    if (!typeInput || !nameInput) return;

    let typeSelect = typeInput;
    if (typeInput.tagName !== 'SELECT') {
        typeSelect = QSDom.el('select', {
            name: cfg.typeParam,
            class: 'admin-select'
        });
        if (typeInput.required) typeSelect.required = true;
        if (typeInput.dataset.urlParam !== undefined) typeSelect.dataset.urlParam = '';
        typeInput.replaceWith(typeSelect);
        // ⚠ NOT wrapped. structure-types is four fixed documented values
        // (page / component / menu / footer), the same on every installation —
        // the same category as the position and page-event enums, which stay
        // native too. A search box over four items is chrome, not help.
        await _populateArm(typeSelect, 'structure-types', [], QSPanelWords.t('commandForm.select.structureType'));
    }

    let nameSelect = nameInput;
    if (nameInput.tagName !== 'SELECT') {
        nameSelect = QSDom.el('select', {
            name: cfg.param,
            class: 'admin-select'
        });
        if (nameInput.dataset.urlParam !== undefined) nameSelect.dataset.urlParam = '';
        nameInput.replaceWith(nameSelect);
        _makeSearchable(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _placeholder(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _setDisabled(nameSelect, true);
    }

    // The name field belongs directly under the type field that decides it, and
    // only for the types that have one.
    _placeFieldAfter(typeSelect, nameSelect);
    _showNameField(nameSelect, ['page', 'component'].indexOf(typeSelect.value) !== -1);

    const nodeSelects = (cfg.nodeParams || [])
        .map(param => _swapForSelect(form, param))
        .filter(Boolean);
    nodeSelects.forEach(select => {
        _makeSearchable(select, QSPanelWords.t('commandForm.select.typeFirst'));
        _placeholder(select, QSPanelWords.t('commandForm.select.typeFirst'));
        _setDisabled(select, true);
    });

    // The fourth level. An 'available' field gets the free-entry escape,
    // because the tag-filtered list is narrower than what the command
    // accepts; an 'existing' field does not, because the events already on
    // the node are the whole valid set.
    const eventFields = (cfg.eventParams || []).map(spec => {
        if (spec.source === 'available') {
            const built = _initPickOrType(form, spec.param, {
                placeholder: QSPanelWords.t('commandForm.select.nodeFirst'),
                sentinelText: QSPanelWords.t('commandForm.select.eventCustom'),
                sentinelHint: QSPanelWords.t('commandForm.select.eventCustomHint'),
                inputPlaceholder: QSPanelWords.t('commandForm.select.eventCustomPlaceholder')
            });
            return built ? { spec: spec, select: built.select } : null;
        }
        const select = _swapForSelect(form, spec.param);
        if (!select) return null;
        _makeSearchable(select, QSPanelWords.t('commandForm.select.nodeFirst'));
        _placeholder(select, QSPanelWords.t('commandForm.select.nodeFirst'));
        return { spec: spec, select: select };
    }).filter(Boolean);
    eventFields.forEach(f => _setDisabled(f.select, true));

    /** Does this structure type accept the literal "root" for a node field? */
    function rootAllowedFor(type) {
        if (cfg.allowRoot === true) return true;
        return Array.isArray(cfg.allowRoot) && cfg.allowRoot.indexOf(type) !== -1;
    }

    /** Refill every node select for the chosen type/name, or park it. */
    async function loadNodes() {
        if (nodeSelects.length === 0) return;

        const type = typeSelect.value;
        const name = nameSelect.value;

        if (!type) {
            nodeSelects.forEach(s => {
                _placeholder(s, QSPanelWords.t('commandForm.select.typeFirst'));
                _setDisabled(s, true);
            });
            return;
        }
        if ((type === 'page' || type === 'component') && !name) {
            nodeSelects.forEach(s => {
                _placeholder(s, QSPanelWords.t('commandForm.select.nameFirst'));
                _setDisabled(s, true);
            });
            return;
        }

        const params = (type === 'page' || type === 'component') ? [type, name] : [type];
        let nodes;
        try {
            nodes = await QuickSiteAdmin.fetchHelperData('structure-nodes', params);
        } catch (error) {
            nodeSelects.forEach(s => {
                _placeholder(s, QSPanelWords.t('commandForm.errors.loadNodes'));
                _setDisabled(s, true);
            });
            return;
        }

        const withRoot = rootAllowedFor(type);
        nodeSelects.forEach(select => {
            _setDisabled(select, false);
            _placeholder(select, QSPanelWords.t('commandForm.select.targetNode'));
            if (withRoot) {
                select.appendChild(QSDom.el('option', {
                    value: 'root', text: QSPanelWords.t('commandForm.select.structureRoot')
                }));
            }
            _appendOptions(select, Array.isArray(nodes) ? nodes : []);
        });
    }

    /**
     * Refill every event select for the chosen node, or park it.
     *
     * ONE listInteractions call answers both sources: it returns the tag's
     * available events AND the node's existing ones. That is the command the
     * preview's interaction editor already uses for the same question, so no
     * new /admin/api arm is registered for data the caller can already read.
     */
    async function loadEvents() {
        if (eventFields.length === 0) return;

        const park = key => eventFields.forEach(f => {
            _placeholder(f.select, QSPanelWords.t(key));
            _setDisabled(f.select, true);
        });

        const type = typeSelect.value;
        const name = nameSelect.value;
        const nodeId = nodeSelects.length ? nodeSelects[0].value : '';
        if (!type || ((type === 'page' || type === 'component') && !name) || !nodeId) {
            park('commandForm.select.nodeFirst');
            return;
        }

        const urlParams = (type === 'page' || type === 'component')
            ? [type, name, nodeId]
            : [type, nodeId];
        let data;
        try {
            const res = await QuickSiteAdmin.apiRequest('listInteractions', 'GET', null, urlParams);
            data = res && res.ok && res.data && res.data.data;
        } catch (error) {
            data = null;
        }
        if (!data) {
            park('commandForm.errors.loadEvents');
            return;
        }

        const grouped = data.availableEventsGrouped || {};
        const existing = data.groupedByEvent || {};
        const tag = (data.element && data.element.tag) || '';

        eventFields.forEach(f => {
            const select = f.select;
            if (f.spec.source === 'existing') {
                const names = Object.keys(existing);
                if (names.length === 0) {
                    // ⚠ NOT an empty dropdown on a required field. The node
                    // carries nothing to edit or delete, and saying so is the
                    // only useful answer — the command would refuse anything
                    // this field could offer.
                    _placeholder(select, QSPanelWords.t('commandForm.empty.noInteractionsOnNode'));
                    _setDisabled(select, true);
                    return;
                }
                _setDisabled(select, false);
                _placeholder(select, QSPanelWords.t('commandForm.select.event'));
                names.forEach(ev => select.appendChild(QSDom.el('option', {
                    value: ev,
                    text: QSPanelWords.t('commandForm.select.eventWithCount',
                            { event: ev, count: (existing[ev] || []).length })
                })));
                _syncPicker(select);
                return;
            }

            // 'available' — two of the three buckets listInteractions returns.
            //
            // ⚠ THE `advanced` BUCKET IS DROPPED, and this is the one thing
            // here that is not obvious. The command validates `event`
            // against the union of UNIVERSAL_EVENTS and TAG_SPECIFIC_EVENTS;
            // the advanced bucket comes from ADVANCED_EVENTS, which is in
            // NEITHER. Measured by calling the command with each offered
            // event: every advanced one answers 400, on every tag that has
            // such a bucket, with zero overlap with the accepted set. Offering them
            // would be the exact defect this picker work exists to avoid.
            //
            // Dropping the BUCKET rather than filtering against a copy of
            // the accepted list keeps this correct without the panel holding
            // a second copy of an engine constant. Anything in it stays
            // reachable through the free-entry escape below.
            _setDisabled(select, false);
            _placeholder(select, QSPanelWords.t('commandForm.select.event'));
            select.appendChild(QSDom.el('option', {
                value: QS_PICK_CUSTOM,
                text: QSPanelWords.t('commandForm.select.eventCustom'),
                'data-description': QSPanelWords.t('commandForm.select.eventCustomHint')
            }));
            [['common', tag ? QSPanelWords.t('commandForm.select.eventsCommonFor', { tag: tag })
                            : QSPanelWords.t('commandForm.select.eventsCommon')],
             ['lessCommon', QSPanelWords.t('commandForm.select.eventsLessCommon')]
            ].forEach(pair => {
                const list = grouped[pair[0]] || [];
                if (!list.length) return;
                const group = QSDom.el('optgroup', { label: pair[1] });
                list.forEach(ev => group.appendChild(QSDom.el('option', { value: ev, text: ev })));
                select.appendChild(group);
            });
            _syncPicker(select);
        });
    }

    nodeSelects.forEach(select => select.addEventListener('change', loadEvents));

    typeSelect.addEventListener('change', async () => {
        const type = typeSelect.value;
        _showNameField(nameSelect, type === 'page' || type === 'component');
        if (type === 'page') {
            _setDisabled(nameSelect, false);
            await _populateArm(nameSelect, 'pages', [], QSPanelWords.t('commandForm.select.page'));
        } else if (type === 'component') {
            _setDisabled(nameSelect, false);
            await _populateArm(nameSelect, 'components', [], QSPanelWords.t('commandForm.select.component'));
        } else {
            _placeholder(nameSelect, QSPanelWords.t('commandForm.select.notRequiredForType'));
            _setDisabled(nameSelect, true);
        }
        // A new type invalidates whatever node was chosen under the old one,
        // and with it whatever event was chosen under that node.
        await loadNodes();
        await loadEvents();
    });

    nameSelect.addEventListener('change', async () => {
        await loadNodes();
        await loadEvents();
    });

    // A command that succeeded may have moved, added or removed nodes, so the ids the
    // node fields list are read again for the same structure; the answer stays on screen.
    form.addEventListener('command-success', async () => {
        await loadNodes();
        await loadEvents();
    });
}

/**
 * QS.* verb picker, narrowed by the event the caller chose.
 *
 * Read from the listJsFunctions COMMAND, the same source the preview's
 * interaction editor uses — there is no /admin/api arm for verbs, and adding
 * one would be a registration layer for data the caller's own permission check
 * already gates. Each verb declares the events it is meant for; the preview
 * filters on exactly that field, and a setup verb hooked to the wrong event is
 * a silent break rather than an error, which is why the narrowing exists.
 *
 * ⚠ The narrowing is presented as TWO OPTGROUPS, not as a filter that removes
 * rows. Measured: 15 of the 25 events the engine recognises have no verb
 * declaring them, and two of the three page-level events (onresize, onscroll)
 * are among them — so a filter that removed non-matching verbs would leave the
 * dropdown EMPTY on a required field, for events the event picker right above
 * it offers. The suggested ones come first under a heading naming the event;
 * everything else stays reachable below it. The wrapper's search hides an
 * optgroup with no matches, so typing collapses whichever group is irrelevant.
 *
 * @param {HTMLFormElement} form
 * @param {Object} cfg  a FIELD_PICKERS row; cfg.eventParam names the field that narrows it
 * @returns {Promise<void>}
 */
async function _initJsFunctionSelect(form, cfg) {
    const select = _swapForSelect(form, cfg.param);
    if (!select) return;

    _makeSearchable(select, QSPanelWords.t('commandForm.select.jsFunction'));
    _placeholder(select, QSPanelWords.t('commandForm.select.jsFunction'));

    let functions = [];
    try {
        const res = await QuickSiteAdmin.apiRequest('listJsFunctions', 'GET');
        functions = (res && res.ok && res.data && res.data.data && res.data.data.functions) || [];
    } catch (error) {
        return; // the placeholder stands; the field is still submittable
    }

    const eventField = cfg.eventParam ? form.querySelector('[name="' + cfg.eventParam + '"]') : null;

    /** One <option> per verb, carrying its description for the search to match. */
    function verbOption(fn) {
        const props = { value: fn.name, text: fn.name };
        if (fn.description) props['data-description'] = fn.description;
        return QSDom.el('option', props);
    }

    function repopulate() {
        const eventName = eventField ? eventField.value : '';
        const chosen = select.value;

        _placeholder(select, QSPanelWords.t('commandForm.select.jsFunction'));

        const matching = eventName
            ? functions.filter(fn => Array.isArray(fn.events) && fn.events.indexOf(eventName) !== -1)
            : [];
        const rest = functions.filter(fn => matching.indexOf(fn) === -1);

        if (matching.length > 0) {
            const group = QSDom.el('optgroup', {
                label: QSPanelWords.t('commandForm.select.verbsForEvent', { event: eventName })
            });
            matching.forEach(fn => group.appendChild(verbOption(fn)));
            select.appendChild(group);
        }
        if (rest.length > 0) {
            const group = QSDom.el('optgroup', {
                label: matching.length > 0
                    ? QSPanelWords.t('commandForm.select.verbsOther')
                    : QSPanelWords.t('commandForm.select.verbsAll')
            });
            rest.forEach(fn => group.appendChild(verbOption(fn)));
            select.appendChild(group);
        }

        // Re-narrowing must not silently drop a choice already made: every verb
        // is still in the list, just in a different group.
        if (chosen) select.value = chosen;
        _syncPicker(select);
    }

    repopulate();
    if (eventField) eventField.addEventListener('change', repopulate);
}

/**
 * Wire whichever picker this command's table row asks for.
 *
 * Runs after the per-command switch, so a command may appear in both without
 * either clobbering the other - each helper no-ops on a field already
 * converted.
 *
 * @returns {Promise<void>}
 */
async function applyPagePickers() {
    const specs = FIELD_PICKERS[COMMAND_NAME];
    if (!specs) return;

    const form = document.getElementById('command-form');
    if (!form) return;

    for (const cfg of (Array.isArray(specs) ? specs : [specs])) {
        if (cfg.kind === 'select') {
            await _initArmSelect(form, cfg);
        } else if (cfg.kind === 'suggest') {
            await _initRouteSuggest(form, cfg);
        } else if (cfg.kind === 'picture') {
            await _initMediaPicturePicker(form, cfg);
        } else if (cfg.kind === 'structure') {
            await _initStructurePicker(form, cfg);
        } else if (cfg.kind === 'snippet') {
            await _initSnippetSelect(form, cfg);
        } else if (cfg.kind === 'api') {
            await _initApiEndpointPicker(form, cfg);
        } else if (cfg.kind === 'enum') {
            _initEnumSelect(form, cfg);
        } else if (cfg.kind === 'tag') {
            _initTagSelect(form, cfg);
        } else if (cfg.kind === 'jsfunction') {
            await _initJsFunctionSelect(form, cfg);
        } else if (cfg.kind === 'language') {
            await _initLanguagePicker(form, cfg);
        } else if (cfg.kind === 'command') {
            _initCommandPicker(form, cfg);
        } else if (cfg.kind === 'registry') {
            await _initRegistryPicker(form, cfg);
        }
    }

    // `newEvent` answers "move it to which event?", so it belongs beside the
    // field that says which event it is on now — not under the Optional
    // heading the form would otherwise put it below. A convention rather than
    // a per-command row: the two commands that carry the pair mean the same
    // thing by it, and a third would too.
    _placeFieldAfter(form.querySelector('[name="event"]'),
                     form.querySelector('[name="newEvent"]'));
}

async function initEnhancedFeatures() {
    const form = document.getElementById('command-form');

    // The form's Reset changes its selects with no change event, and a searchable list shows its
    // own label: without this it keeps naming a choice the form no longer holds.
    form.addEventListener('reset', () => {
        setTimeout(() => form.querySelectorAll('select').forEach(_syncPicker), 0);
    });

    // Initialize JSON editors
    form.querySelectorAll('textarea[data-json-editor]').forEach(textarea => {
        QuickSiteAdmin.initJsonEditor(textarea);
    });
    
    // Check for special commands that need enhanced forms
    switch (COMMAND_NAME) {
        case 'editStructure':
            await initEditStructureForm();
            break;
        case 'deleteAsset':
            await initDeleteAssetForm();
            break;
        case 'editAsset':
            await initAssetSelectForm();
            initEditAssetExtensionHint();
            break;
        case 'listAssets':
            await initListAssetsForm();
            break;
        case 'getStructure':
            await initGetStructureForm();
            break;
        case 'deleteRoute':
        case 'setRouteLayout':
            await initRouteSelectForm();
            break;
        case 'addRoute':
            await initAddRouteParentSelect();
            break;
        case 'getTranslation':
        case 'getTranslationKeys':
        case 'validateTranslations':
        case 'getUnusedTranslationKeys':
        case 'analyzeTranslations':
        case 'setDefaultLang':
            await initLanguageSelectForm();
            break;
        case 'createAlias':
            await initCreateAliasForm();
            break;
        case 'deleteAlias':
            await initDeleteAliasForm();
            break;
        case 'setTranslationKeys':
            await initSetTranslationKeysForm();
            break;
        case 'deleteTranslationKeys':
            await initDeleteTranslationKeysForm();
            break;
        case 'uploadAsset':
            await initUploadAssetForm();
            break;
        case 'editFavicon':
            await initEditFaviconForm();
            break;
        case 'editTitle':
            await initEditTitleForm();
            break;
        case 'editStyles':
            await initEditStylesForm();
            break;
        case 'setRootVariables':
            await initSetRootVariablesForm();
            break;
        case 'getStyleRule':
        case 'setStyleRule':
        case 'deleteStyleRule':
            await initStyleRuleForm();
            break;
        case 'getKeyframes':
        case 'deleteKeyframes':
            await initKeyframeSelectForm();
            break;
        case 'setKeyframes':
            await initSetKeyframesForm();
            break;
        case 'clearCommandHistory':
            await initClearHistoryForm();
            break;
        case 'findComponentUsages':
            await initFindComponentUsagesForm();
            break;
        case 'renameComponent':
            await initRenameComponentForm();
            break;
        case 'duplicateComponent':
            await initDuplicateComponentForm();
            break;
        case 'addComponentToNode':
            await initAddComponentToNodeForm();
            break;
        case 'editComponentToNode':
            await initEditComponentToNodeForm();
            break;
        case 'setRouteResolver':
            initRouteResolverNote();
            break;
    }

    // The page/route group: twenty-one forms whose page field is wired from one
    // table rather than a case each. After the switch, so a command listed in
    // both gets both.
    await applyPagePickers();
}

/**
 * Initialize editStructure form with cascading selects
 * Also handles URL parameters for pre-filling from Structure page
 */
async function initEditStructureForm() {
    const form = document.getElementById('command-form');
    
    // Read URL parameters (from Structure page navigation)
    const urlParams = new URLSearchParams(window.location.search);
    const prefillType = urlParams.get('type');
    const prefillName = urlParams.get('name');
    const prefillNodeId = urlParams.get('nodeId');
    const prefillAction = urlParams.get('action');
    
    // Convert type input to select
    const typeInput = form.querySelector('[name="type"]');
    if (typeInput && typeInput.tagName !== 'SELECT') {
        const typeSelect = document.createElement('select');
        typeSelect.name = 'type';
        typeSelect.className = 'admin-select';
        typeSelect.required = typeInput.required;
        typeInput.replaceWith(typeSelect);
        // ⚠ NOT wrapped. structure-types is four fixed documented values
        // (page / component / menu / footer), the same on every installation —
        // the same category as the position and page-event enums, which stay
        // native too. A search box over four items is chrome, not help.
        await _populateArm(typeSelect, 'structure-types', [], QSPanelWords.t('commandForm.select.structureType'));
    }

    // Convert name input to select
    const nameInput = form.querySelector('[name="name"]');
    if (nameInput && nameInput.tagName !== 'SELECT') {
        const nameSelect = document.createElement('select');
        nameSelect.name = 'name';
        nameSelect.className = 'admin-select';
        nameInput.replaceWith(nameSelect);
        _makeSearchable(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _placeholder(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _setDisabled(nameSelect, true);
    }

    // Convert action input to select
    const actionInput = form.querySelector('[name="action"]');
    if (actionInput && actionInput.tagName !== 'SELECT') {
        const actionSelect = document.createElement('select');
        actionSelect.name = 'action';
        actionSelect.className = 'admin-select';
        actionInput.replaceWith(actionSelect);
        await _populateArm(actionSelect, 'edit-actions', [], QSPanelWords.t('commandForm.select.action'));
    }

    // Convert nodeId input to select (if exists)
    const nodeIdInput = form.querySelector('[name="nodeId"]');
    if (nodeIdInput && nodeIdInput.tagName !== 'SELECT') {
        const nodeIdSelect = document.createElement('select');
        nodeIdSelect.name = 'nodeId';
        nodeIdSelect.className = 'admin-select';
        nodeIdInput.replaceWith(nodeIdSelect);
        _makeSearchable(nodeIdSelect, QSPanelWords.t('commandForm.select.nodeOptional'));
        _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.structureFirst'));
        _setDisabled(nodeIdSelect, true);
    }
    
    // Move structure field to the end (before the action buttons)
    const structureGroup = form.querySelector('[name="structure"]')?.closest('.admin-form-group');
    const formActions = form.querySelector('.admin-form-actions');
    if (structureGroup && formActions) {
        formActions.parentNode.insertBefore(structureGroup, formActions);
    }

    // Set up cascading behavior
    const typeSelect = form.querySelector('[name="type"]');
    const nameSelect = form.querySelector('[name="name"]');
    const nodeIdSelect = form.querySelector('[name="nodeId"]');
    const actionSelect = form.querySelector('[name="action"]');
    const structureTextarea = form.querySelector('[name="structure"]');

    // The name field sits under the type field that decides it, and appears
    // only for the types that have one.
    _placeFieldAfter(typeSelect, nameSelect);
    _showNameField(nameSelect, ['page', 'component'].indexOf(typeSelect && typeSelect.value) !== -1);
    
    // Function to load node options and return them for selection
    async function loadNodeOptions(selectValue = null) {
        if (!nodeIdSelect) return;
        
        const type = typeSelect?.value;
        const name = nameSelect?.value;
        
        if (!type) {
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.typeFirst'));
            _setDisabled(nodeIdSelect, true);
            return;
        }

        if ((type === 'page' || type === 'component') && !name) {
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.nameFirst'));
            _setDisabled(nodeIdSelect, true);
            return;
        }

        _setDisabled(nodeIdSelect, false);

        // Build params based on type
        const params = (type === 'page' || type === 'component') ? [type, name] : [type];

        try {
            const nodes = await QuickSiteAdmin.fetchHelperData('structure-nodes', params);
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.nodeOptional'));
            _appendOptions(nodeIdSelect, nodes);

            // Select the prefilled value if provided
            if (selectValue) {
                nodeIdSelect.value = selectValue;
                _syncPicker(nodeIdSelect);
                // Trigger the node content loading
                await loadNodeContent();
            }
        } catch (error) {
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.errors.loadNodes'));
        }
    }
    
    // Function to load node content when action is 'update' and nodeId is selected
    async function loadNodeContent() {
        if (!structureTextarea || !nodeIdSelect) return;
        
        const action = actionSelect?.value;
        const nodeId = nodeIdSelect?.value;
        const type = typeSelect?.value;
        const name = nameSelect?.value;
        
        // Only load for update action with a selected nodeId
        if (action !== 'update' || !nodeId) return;
        
        // Build API params
        const apiParams = [type];
        if (type === 'page' || type === 'component') {
            apiParams.push(name);
        }
        apiParams.push(nodeId); // This fetches the specific node
        
        try {
            structureTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.loadingNode');
            const result = await QuickSiteAdmin.apiRequest('getStructure', 'GET', null, apiParams);
            
            if (result.ok && result.data.data?.node) {
                // Format the node JSON nicely
                const nodeJson = JSON.stringify(result.data.data.node, null, 2);
                structureTextarea.value = nodeJson;
                structureTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.nodeLoaded');
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.nodeLoaded'), 'info');
            }
        } catch (error) {
            console.error('Failed to load node content:', error);
            structureTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.newStructure');
        }
    }
    
    if (typeSelect && nameSelect) {
        typeSelect.addEventListener('change', async () => {
            const type = typeSelect.value;
            _setDisabled(nameSelect, false);
            _showNameField(nameSelect, type === 'page' || type === 'component');

            if (type === 'page') {
                await _populateArm(nameSelect, 'pages', [], QSPanelWords.t('commandForm.select.page'));
            } else if (type === 'component') {
                await _populateArm(nameSelect, 'components', [], QSPanelWords.t('commandForm.select.component'));
            } else {
                _placeholder(nameSelect, QSPanelWords.t('commandForm.select.notRequiredForType'));
                _setDisabled(nameSelect, true);
                // For menu/footer, load nodes directly
                await loadNodeOptions();
            }

            // Reset nodeId for page/component (will be populated after name selection)
            if (nodeIdSelect && (type === 'page' || type === 'component')) {
                _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.nameFirst'));
                _setDisabled(nodeIdSelect, true);
            }
            
            // Clear structure textarea when type changes
            if (structureTextarea) {
                structureTextarea.value = '';
            }
        });
        
        // When name changes, populate nodeId options
        nameSelect.addEventListener('change', async () => {
            await loadNodeOptions();
            // Clear structure textarea when name changes
            if (structureTextarea) {
                structureTextarea.value = '';
            }
        });
    }
    
    // When nodeId changes and action is 'update', load the node content
    if (nodeIdSelect) {
        nodeIdSelect.addEventListener('change', loadNodeContent);
    }
    
    // When action changes to 'update' with a nodeId, load the node content
    // Also toggle structure required based on action
    if (actionSelect) {
        actionSelect.addEventListener('change', () => {
            loadNodeContent();
            // Structure is not required for 'delete' action
            if (structureTextarea) {
                if (actionSelect.value === 'delete') {
                    structureTextarea.removeAttribute('required');
                    structureTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.notRequiredDelete');
                } else {
                    structureTextarea.setAttribute('required', '');
                    structureTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.jsonStructure');
                }
            }
        });
    }
    
    // Pre-fill form from URL parameters
    if (prefillType) {
        typeSelect.value = prefillType;
        _syncPicker(typeSelect);

        // Trigger cascading for name select
        if (prefillType === 'page' || prefillType === 'component') {
            const endpoint = prefillType === 'page' ? 'pages' : 'components';
            await _populateArm(nameSelect, endpoint, [], prefillType === 'page'
                ? QSPanelWords.t('commandForm.select.page')
                : QSPanelWords.t('commandForm.select.component'));
            _setDisabled(nameSelect, false);

            if (prefillName) {
                nameSelect.value = prefillName;
                _syncPicker(nameSelect);
                // Load node options and select the prefilled nodeId
                await loadNodeOptions(prefillNodeId);
            }
        } else {
            // menu/footer
            _placeholder(nameSelect, QSPanelWords.t('commandForm.select.notRequiredForType'));
            _setDisabled(nameSelect, true);
            await loadNodeOptions(prefillNodeId);
        }
    }
    
    // Pre-fill action
    if (prefillAction && actionSelect) {
        actionSelect.value = prefillAction;
        // If action is update and nodeId is set, load the node content
        if (prefillAction === 'update' && prefillNodeId) {
            await loadNodeContent();
        }
    }
}

/**
 * Initialize getStructure form with cascading selects
 */
async function initGetStructureForm() {
    const form = document.getElementById('command-form');
    
    // Convert type input to select
    const typeInput = form.querySelector('[name="type"]');
    if (typeInput && typeInput.tagName !== 'SELECT') {
        const typeSelect = document.createElement('select');
        typeSelect.name = 'type';
        typeSelect.className = 'admin-select';
        typeSelect.required = typeInput.required;
        if (typeInput.dataset.urlParam !== undefined) {
            typeSelect.dataset.urlParam = '';
        }
        typeInput.replaceWith(typeSelect);
        await QuickSiteAdmin.populateSelect(typeSelect, 'structure-types', [], QSPanelWords.t('commandForm.select.structureType'));
    }
    
    // Convert name input to select
    const nameInput = form.querySelector('[name="name"]');
    if (nameInput && nameInput.tagName !== 'SELECT') {
        const nameSelect = document.createElement('select');
        nameSelect.name = 'name';
        nameSelect.className = 'admin-select';
        if (nameInput.dataset.urlParam !== undefined) {
            nameSelect.dataset.urlParam = '';
        }
        QSDom.setSelectPlaceholder(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        nameSelect.disabled = true;
        nameInput.replaceWith(nameSelect);
    }
    
    // Convert option input to select (for showIds, summary, nodeId)
    const optionInput = form.querySelector('[name="option"]');
    if (optionInput && optionInput.tagName !== 'SELECT') {
        const optionSelect = document.createElement('select');
        optionSelect.name = 'option';
        optionSelect.className = 'admin-select';
        if (optionInput.dataset.urlParam !== undefined) {
            optionSelect.dataset.urlParam = '';
        }
        optionInput.replaceWith(optionSelect);
        _makeSearchable(optionSelect, QSPanelWords.t('commandForm.getStructure.optionNone'));
    }
    
    // Set up cascading behavior
    const typeSelect = form.querySelector('[name="type"]');
    const nameSelect = form.querySelector('[name="name"]');

    // ⚠ No reorder happens here: getStructure writes all three parameters as
    // URL segments ({type}/{name?}/{option?}), so their DOM order IS the URL
    // order — and the form already renders them in it. _placeNameAfterType is
    // a no-op on an adjacent pair and is called for the same reason the other
    // four call it: so a later parameter change cannot silently break it.
    _placeFieldAfter(typeSelect, nameSelect);
    _showNameField(nameSelect, ['page', 'component'].indexOf(typeSelect && typeSelect.value) !== -1);
    if (nameSelect && nameSelect.tagName === 'SELECT') {
        _makeSearchable(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
    }
    
    const optionSelect = form.querySelector('[name="option"]');

    /**
     * One field, two kinds of value.
     *
     * The parameter documents exactly three things: the keyword showIds, the
     * keyword summary, or a node id. A dropdown of only the keywords would
     * refuse every node id; a dropdown of only nodes would refuse both
     * keywords. Two optgroups offer all three, and the node group refills
     * from the same structure-nodes arm the other forms use as soon as the
     * structure above it is chosen.
     */
    async function fillOptions() {
        if (!optionSelect) return;
        _placeholder(optionSelect, QSPanelWords.t('commandForm.getStructure.optionNone'));

        // showIds / summary are the command's own argument values, so they
        // stay literal; only the parenthetical explanation is translated.
        const keywords = QSDom.el('optgroup', { label: QSPanelWords.t('commandForm.getStructure.optionKeywords') });
        [['showIds', 'commandForm.getStructure.optionShowIds'],
         ['summary', 'commandForm.getStructure.optionSummary']
        ].forEach(pair => keywords.appendChild(
            QSDom.el('option', { value: pair[0], text: QSPanelWords.t(pair[1]) })));
        optionSelect.appendChild(keywords);

        const type = typeSelect ? typeSelect.value : '';
        const name = nameSelect ? nameSelect.value : '';
        if (!type || ((type === 'page' || type === 'component') && !name)) {
            _syncPicker(optionSelect);
            return;
        }

        const params = (type === 'page' || type === 'component') ? [type, name] : [type];
        let nodes;
        try {
            nodes = await QuickSiteAdmin.fetchHelperData('structure-nodes', params);
        } catch (error) {
            _syncPicker(optionSelect);
            return; // the keywords still stand; the field is still usable
        }
        if (!Array.isArray(nodes) || !nodes.length) {
            _syncPicker(optionSelect);
            return;
        }
        const group = QSDom.el('optgroup', { label: QSPanelWords.t('commandForm.getStructure.optionNodes') });
        nodes.forEach(n => group.appendChild(
            QSDom.el('option', { value: n.value, text: n.label || n.value })));
        optionSelect.appendChild(group);
        _syncPicker(optionSelect);
    }

    await fillOptions();

    if (typeSelect && nameSelect) {
        typeSelect.addEventListener('change', async () => {
            const type = typeSelect.value;
            _setDisabled(nameSelect, false);
            _showNameField(nameSelect, type === 'page' || type === 'component');
            
            if (type === 'page') {
                await _populateArm(nameSelect, 'pages', [], QSPanelWords.t('commandForm.select.page'));
            } else if (type === 'component') {
                await _populateArm(nameSelect, 'components', [], QSPanelWords.t('commandForm.select.component'));
            } else {
                // menu and footer don't need name
                _placeholder(nameSelect, QSPanelWords.t('commandForm.select.notRequiredForType'));
                _setDisabled(nameSelect, true);
            }
            await fillOptions();
        });
        nameSelect.addEventListener('change', fillOptions);
    }
}

/**
 * Initialize asset-related commands with category filter and file selection.
 * Category is no longer a form param (auto-detected from extension).
 * A category filter dropdown is added for UX convenience.
 */
async function initAssetSelectForm() {
    const form = document.getElementById('command-form');
    
    // Convert filename input to a select
    const filenameInput = form.querySelector('[name="filename"]');
    if (filenameInput && filenameInput.tagName !== 'SELECT') {
        // Add a category filter (not a form param, just for UX)
        const categoryFilter = QSDom.el('select', {
            class: 'admin-select',
            id: 'asset-category-filter'
        });
        QSDom.setSelectPlaceholder(categoryFilter, QSPanelWords.t('commandForm.select.allCategories'));
        const filterGroup = QSDom.el('div', { class: 'admin-form-group' }, [
            _renderLabel(QSPanelWords.t('commandForm.assets.filterByCategory')),
            categoryFilter
        ]);
        filenameInput.closest('.admin-form-group')?.before(filterGroup);
        
        // Populate category filter options
        try {
            const categories = await QuickSiteAdmin.fetchHelperData('asset-categories', []);
            categories.forEach(cat => {
                const option = document.createElement('option');
                option.value = cat.value;
                option.textContent = cat.label;
                categoryFilter.appendChild(option);
            });
        } catch (e) { /* non-critical */ }
        
        const filenameSelect = document.createElement('select');
        filenameSelect.name = 'filename';
        filenameSelect.className = 'admin-select';
        filenameSelect.required = filenameInput.required;
        QSDom.setSelectPlaceholder(filenameSelect, QSPanelWords.t('commandForm.status.loadingFiles'));
        filenameInput.replaceWith(filenameSelect);
        
        // Load all assets initially (no category filter)
        await populateAssetFilenames(filenameSelect, '');
        
        // Re-populate when category filter changes
        categoryFilter.addEventListener('change', async () => {
            await populateAssetFilenames(filenameSelect, categoryFilter.value);
        });
        
        // Refresh select after successful asset operations
        form.addEventListener('command-success', (e) => {
            const { command, data, result } = e.detail || {};
            if (command === 'deleteAsset') {
                // Single delete: remove filename from select
                if (data?.filename) {
                    const option = filenameSelect.querySelector(`option[value="${CSS.escape(data.filename)}"]`);
                    if (option) option.remove();
                }
                // Batch delete: remove all deleted filenames
                if (result?.deleted) {
                    result.deleted.forEach(d => {
                        const option = filenameSelect.querySelector(`option[value="${CSS.escape(d.filename)}"]`);
                        if (option) option.remove();
                    });
                }
                filenameSelect.value = '';
            }
            if (command === 'editAsset' && result?.oldFilename) {
                // Rename: update the option value and text
                const option = filenameSelect.querySelector(`option[value="${CSS.escape(result.oldFilename)}"]`);
                if (option) {
                    option.value = result.filename;
                    option.textContent = result.filename;
                    filenameSelect.value = result.filename;
                }
            }
        });
    }
}

/**
 * Populate a select with asset filenames, optionally filtered by category.
 */
async function populateAssetFilenames(selectEl, category) {
    try {
        const args = category ? [category] : [];
        await QuickSiteAdmin.populateSelect(selectEl, 'assets', args, QSPanelWords.t('commandForm.select.file'));
    } catch (e) {
        QSDom.setSelectPlaceholder(selectEl, QSPanelWords.t('commandForm.errors.loadFiles'));
    }
}

/**
 * For editAsset: show the file extension as a read-only suffix next to newFilename input.
 * Updates when the filename select changes.
 */
function initEditAssetExtensionHint() {
    const form = document.getElementById('command-form');
    const filenameSelect = form.querySelector('[name="filename"]');
    const newFilenameInput = form.querySelector('[name="newFilename"]');
    if (!filenameSelect || !newFilenameInput) return;

    // Create suffix element
    const wrapper = document.createElement('div');
    wrapper.style.display = 'flex';
    wrapper.style.alignItems = 'center';
    wrapper.style.gap = '0';
    newFilenameInput.parentNode.insertBefore(wrapper, newFilenameInput);
    wrapper.appendChild(newFilenameInput);
    newFilenameInput.style.borderTopRightRadius = '0';
    newFilenameInput.style.borderBottomRightRadius = '0';
    newFilenameInput.style.borderRight = 'none';

    const suffix = document.createElement('span');
    suffix.style.cssText = 'padding:0.5rem 0.75rem;background:var(--admin-bg-tertiary,#374151);border:1px solid var(--admin-border,#4b5563);border-top-right-radius:0.375rem;border-bottom-right-radius:0.375rem;color:var(--admin-text-muted);font-family:monospace;white-space:nowrap;';
    suffix.textContent = '';
    wrapper.appendChild(suffix);

    // Hint below the input
    const hint = document.createElement('small');
    hint.style.cssText = 'display:block;margin-top:0.25rem;color:var(--admin-text-light);font-size:0.75rem;';
    hint.textContent = QSPanelWords.t('commandForm.hint.renameNoExtension');
    wrapper.parentNode.insertBefore(hint, wrapper.nextSibling);

    // Update suffix when filename changes
    function updateSuffix() {
        const selected = filenameSelect.value;
        if (selected) {
            const ext = selected.includes('.') ? '.' + selected.split('.').pop() : '';
            suffix.textContent = ext;
        } else {
            suffix.textContent = '';
        }
    }

    filenameSelect.addEventListener('change', updateSuffix);
    updateSuffix();

    // Update placeholder based on selection
    newFilenameInput.setAttribute('placeholder', QSPanelWords.t('commandForm.placeholder.newName'));
}

/**
 * Initialize deleteAsset form with checkbox-based multi-select.
 */
async function initDeleteAssetForm() {
    const form = document.getElementById('command-form');

    // Remove the auto-generated filename input
    const filenameInput = form.querySelector('[name="filename"]');
    const filenameGroup = filenameInput?.closest('.admin-form-group');
    if (!filenameGroup) return;

    /** One line of the file list — a status message, not a file. */
    function _renderListNotice(text, isError) {
        return QSDom.el('div', {
            style: 'padding:0.75rem;color:var(--admin-' + (isError ? 'error' : 'text-secondary') + ')',
            text: text
        });
    }

    /** One selectable file row. */
    function _renderFileRow(file) {
        return QSDom.el('label', {
            class: 'admin-checkbox-list__item',
            style: 'display:flex;align-items:center;gap:0.5rem;padding:0.375rem 0.75rem;cursor:pointer;',
            title: file.value
        }, [
            QSDom.el('input', { type: 'checkbox', class: 'delete-file-cb', value: file.value }),
            QSDom.el('span', { style: 'flex:1;font-size:0.875rem;', text: file.label })
        ]);
    }

    // Build the container
    const selectAllCheckbox = QSDom.el('input', { type: 'checkbox', id: 'delete-select-all' });
    const fileListEl = QSDom.el('div', {
        id: 'delete-file-list',
        style: 'max-height:320px;overflow-y:auto;border:1px solid var(--admin-border,#4b5563);'
             + 'border-radius:0.375rem;padding:0.25rem 0;'
    }, [_renderListNotice(QSPanelWords.t('commandForm.status.loadingFiles'))]);
    const countHint = QSDom.el('small', {
        id: 'delete-count-hint',
        style: 'display:block;margin-top:0.25rem;color:var(--admin-text-light);font-size:0.75rem;'
    });

    const container = QSDom.el('div', { class: 'admin-form-group' }, [
        _renderLabel(QSPanelWords.t('commandForm.deleteAsset.filesToDelete')),
        QSDom.el('div', { style: 'display:flex;gap:0.5rem;align-items:center;margin-bottom:0.5rem;' }, [
            QSDom.el('label', {
                style: 'display:flex;align-items:center;gap:0.3rem;font-size:0.8rem;'
                     + 'color:var(--admin-text-muted);white-space:nowrap;cursor:pointer;'
            }, [selectAllCheckbox, ' ' + QSPanelWords.t('commandForm.deleteAsset.selectAll')])
        ]),
        fileListEl,
        countHint
    ]);
    filenameGroup.replaceWith(container);

    // Load and render file checkboxes
    async function loadFiles() {
        QSDom.clear(fileListEl);
        fileListEl.appendChild(_renderListNotice(QSPanelWords.t('common.loading')));
        try {
            const files = await QuickSiteAdmin.fetchHelperData('assets', []);
            QSDom.clear(fileListEl);
            if (!files || files.length === 0) {
                fileListEl.appendChild(_renderListNotice(QSPanelWords.t('commandForm.empty.noFiles')));
                updateCount();
                return;
            }

            files.forEach(f => fileListEl.appendChild(_renderFileRow(f)));
            updateCount();
        } catch (e) {
            QSDom.clear(fileListEl);
            fileListEl.appendChild(_renderListNotice(QSPanelWords.t('commandForm.errors.loadFiles'), true));
        }
    }

    function getChecked() {
        return Array.from(fileListEl.querySelectorAll('.delete-file-cb:checked')).map(cb => cb.value);
    }

    // deleteAsset declares TWO parameters, `filename` and `filenames`. The
    // checkbox list above replaced the `filename` field, but `filenames` is a
    // separate field of its own and stayed on screen, empty, whatever you
    // ticked — which reads as a broken form. Mirror the ticked files into it so
    // the visible field shows what the request will carry.
    const filenamesField = form.querySelector('[name="filenames"]');

    function updateCount() {
        const checked = getChecked();
        countHint.textContent = checked.length === 0 ? ''
            : QSPanelWords.count('commandForm.deleteAsset.selectedCount', checked.length);
        selectAllCheckbox.checked = fileListEl.querySelectorAll('.delete-file-cb').length > 0 &&
            fileListEl.querySelectorAll('.delete-file-cb:not(:checked)').length === 0;
        if (filenamesField) {
            filenamesField.value = JSON.stringify(checked, null, 2);
        }
    }

    selectAllCheckbox.addEventListener('change', () => {
        fileListEl.querySelectorAll('.delete-file-cb').forEach(cb => {
            cb.checked = selectAllCheckbox.checked;
        });
        updateCount();
    });

    fileListEl.addEventListener('change', updateCount);

    await loadFiles();

    // Override form submission: send batch or single delete
    form.addEventListener('submit', async function(e) {
        const checked = getChecked();
        if (checked.length === 0) return; // let normal validation handle it

        e.preventDefault();
        e.stopPropagation();

        // This submit runs in place of the console's, so it asks what the console's asks.
        if (!(await QuickSiteAdmin.confirmDestructiveCommand(COMMAND_NAME, form))) return;

        const submitBtn = document.getElementById('submit-btn');
        submitBtn.disabled = true;
        // Hold the button's own child nodes so they go back verbatim, rather
        // than round-tripping the label through an innerHTML string.
        const originalBtnNodes = Array.from(submitBtn.childNodes);
        QSDom.clear(submitBtn);
        submitBtn.appendChild(QSDom.el('span', { class: 'admin-spinner' }));
        submitBtn.appendChild(document.createTextNode(' ' + QSPanelWords.count('commandForm.deleteAsset.deletingCount', checked.length)));

        const responseDiv = document.getElementById('command-response');

        try {
            let result;
            if (checked.length === 1) {
                result = await QuickSiteAdmin.apiRequest('deleteAsset', 'DELETE', { filename: checked[0] });
            } else {
                result = await QuickSiteAdmin.apiRequest('deleteAsset', 'DELETE', { filenames: checked });
            }

            QuickSiteAdmin.displayResponse(responseDiv, result);

            if (result.ok) {
                // A batch can delete some and not others: a file the answer lists as failed stays listed.
                const failed = (result.data?.data?.failed || []).map(f => f.filename);
                checked.filter(fname => !failed.includes(fname)).forEach(fname => {
                    const cb = fileListEl.querySelector(`.delete-file-cb[value="${CSS.escape(fname)}"]`);
                    if (cb) cb.closest('.admin-checkbox-list__item')?.remove();
                });
                updateCount();

                if (failed.length > 0) {
                    QuickSiteAdmin.showToast(QSPanelWords.count('commandForm.deleteAsset.deletedPartialCount', checked.length, {
                        deleted: QSPanelWords.number(checked.length - failed.length),
                        names: QSPanelWords.list(failed, 'unit')
                    }), 'warning');
                } else {
                    QuickSiteAdmin.showToast(QSPanelWords.count('commandForm.deleteAsset.deletedCount', checked.length), 'success');
                }
            } else {
                QuickSiteAdmin.showToast(
                    result.data?.message || QSPanelWords.t('commandForm.deleteAsset.deleteFailed'), 'error');
            }
        } catch (error) {
            QuickSiteAdmin.displayResponse(responseDiv, { ok: false, status: 0, data: { error: error.message } });
            QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.deleteFailed', { message: error.message }), 'error');
        }

        QSDom.clear(submitBtn);
        originalBtnNodes.forEach(node => submitBtn.appendChild(node));
        submitBtn.disabled = false;
    }, true);
}

/**
 * Initialize listAssets form with optional category select
 */
async function initListAssetsForm() {
    const form = document.getElementById('command-form');
    
    // Convert category to select (it's a URL segment parameter)
    const categoryInput = form.querySelector('[name="category"]');
    if (categoryInput && categoryInput.tagName !== 'SELECT') {
        const categorySelect = document.createElement('select');
        categorySelect.name = 'category';
        categorySelect.className = 'admin-select';
        // Not required - it's optional for listAssets
        categorySelect.required = false;
        
        // Preserve URL param attribute if present
        if (categoryInput.dataset.urlParam !== undefined) {
            categorySelect.dataset.urlParam = '';
        }
        
        categoryInput.replaceWith(categorySelect);
        
        // Add "All categories" option first, then populate with categories
        QSDom.setSelectPlaceholder(categorySelect, QSPanelWords.t('commandForm.select.allCategories'));
        try {
            const categories = await QuickSiteAdmin.fetchHelperData('asset-categories', []);
            categories.forEach(cat => {
                const option = document.createElement('option');
                option.value = cat.value;
                option.textContent = cat.label;
                categorySelect.appendChild(option);
            });
        } catch (error) {
            console.error('Failed to load categories:', error);
        }
    }
}

/**
 * Initialize uploadAsset form — single file upload (atomic command).
 * For multi-file upload, use the dedicated Media page (/admin/media).
 * Category is auto-detected from file extension (no category select needed).
 */
async function initUploadAssetForm() {
    const form = document.getElementById('command-form');
    
    // Fetch allowed extensions for hint display
    let allExtensions = [];
    try {
        const extensionsMap = await QuickSiteAdmin.fetchHelperData('asset-extensions');
        allExtensions = Object.values(extensionsMap).flat();
    } catch (e) { /* extensions hint is non-critical */ }
    
    // Set file accept attribute to all allowed extensions
    const fileInput = form.querySelector('input[type="file"]');
    if (fileInput && allExtensions.length) {
        fileInput.setAttribute('accept', allExtensions.map(e => '.' + e).join(','));
    }
    
    // Show allowed extensions hint below file input
    if (fileInput && allExtensions.length) {
        const hint = document.createElement('small');
        hint.textContent = QSPanelWords.t('commandForm.uploadAsset.allowedExtensions', { list: QSPanelWords.list(allExtensions, 'unit') });
        const group = fileInput.closest('.admin-form-group');
        if (group) group.appendChild(hint);
    }
    
    // Add "or" divider + URL field after file input group
    const fileGroup = fileInput?.closest('.admin-form-group');
    const urlInput = form.querySelector('[name="url"]');
    if (fileGroup && urlInput) {
        const urlGroup = urlInput.closest('.admin-form-group');
        if (urlGroup) {
            const divider = QSDom.el('div', { class: 'admin-url-upload__divider' }, [
                QSDom.el('span', { text: QSPanelWords.t('commandForm.uploadAsset.or') })
            ]);
            fileGroup.after(divider);
            divider.after(urlGroup);
        }
        
        // Mutual visual disable: selecting a file dims the URL, typing a URL dims the file
        urlInput.addEventListener('input', () => {
            if (urlInput.value.trim()) {
                fileGroup.classList.add('admin-file-input--dimmed');
            } else {
                fileGroup.classList.remove('admin-file-input--dimmed');
            }
        });
        
        if (fileInput) {
            fileInput.addEventListener('change', () => {
                if (fileInput.files.length > 0) {
                    const urlGroup = urlInput.closest('.admin-form-group');
                    if (urlGroup) urlGroup.classList.add('admin-url-upload--dimmed');
                    urlInput.value = '';
                } else {
                    const urlGroup = urlInput.closest('.admin-form-group');
                    if (urlGroup) urlGroup.classList.remove('admin-url-upload--dimmed');
                }
            });
        }
    }
    
    // Add link to the Media page for multi-file uploads
    const pageHeader = document.querySelector('.admin-page-header');
    if (pageHeader) {
        const tip = _renderHint(QSPanelWords.parts('commandForm.uploadAsset.multiFileTip', {
            // The Media page is routed 'media', NOT 'assets' — a directory
            // named 'assets' would shadow it, and public/admin/assets/ is a
            // real one. See AdminRouter::$validPages.
            link: QSDom.el('a', {
                class: 'admin-link',
                href: (window.QUICKSITE_CONFIG?.adminBase || '/admin') + '/media',
                text: QSPanelWords.t('commandForm.uploadAsset.assetManagement')
            })
        }), 'admin-form-hint');
        tip.style.marginTop = 'var(--space-sm)';
        pageHeader.appendChild(tip);
    }
}

/**
 * Initialize editFavicon form with image selector from assets/images
 */
async function initEditFaviconForm() {
    const form = document.getElementById('command-form');
    const imageNameInput = form.querySelector('[name="imageName"]');
    
    if (imageNameInput && imageNameInput.tagName !== 'SELECT') {
        const imageSelect = document.createElement('select');
        imageSelect.name = 'imageName';
        imageSelect.className = 'admin-select';
        imageSelect.required = imageNameInput.required;
        
        imageNameInput.replaceWith(imageSelect);
        
        // Load images from assets/images
        QSDom.setSelectPlaceholder(imageSelect, QSPanelWords.t('commandForm.status.loadingImages'));
        
        try {
            const images = await QuickSiteAdmin.fetchHelperData('assets', ['images']);
            QSDom.setSelectPlaceholder(imageSelect, QSPanelWords.t('commandForm.select.faviconImage'));
            
            // Filter for PNG images (favicon requires PNG)
            images.forEach(img => {
                const option = document.createElement('option');
                option.value = img.value;
                option.textContent = img.label;
                // Highlight PNG files
                if (img.value.toLowerCase().endsWith('.png')) {
                    option.textContent = '✓ ' + img.label;
                }
                imageSelect.appendChild(option);
            });
            
            if (images.length === 0) {
                QSDom.setSelectPlaceholder(imageSelect, QSPanelWords.t('commandForm.empty.noImages'));
            }
        } catch (error) {
            QSDom.setSelectPlaceholder(imageSelect, QSPanelWords.t('commandForm.errors.loadImages'));
        }
    }
    
    // Add hint about PNG requirement
    const hint = _renderHint([QSPanelWords.t('commandForm.editFavicon.pngOnlyHint')]);
    const formGroup = form.querySelector('[name="imageName"]')?.parentNode;
    if (formGroup) {
        formGroup.appendChild(hint);
    }
}

/**
 * Initialize editTitle form with route and language selectors
 */
async function initEditTitleForm() {
    const form = document.getElementById('command-form');
    const routeInput = form.querySelector('[name="route"]');
    const langInput = form.querySelector('[name="lang"]');
    const titleInput = form.querySelector('[name="title"]');
    
    // Convert route input to select
    if (routeInput && routeInput.tagName !== 'SELECT') {
        const routeSelect = document.createElement('select');
        routeSelect.name = 'route';
        routeSelect.className = 'admin-select';
        routeSelect.required = routeInput.required;
        routeInput.replaceWith(routeSelect);
        await QuickSiteAdmin.populateSelect(routeSelect, 'routes', [], QSPanelWords.t('commandForm.select.route'));
    }
    
    // Convert lang input to select
    if (langInput && langInput.tagName !== 'SELECT') {
        const langSelect = document.createElement('select');
        langSelect.name = 'lang';
        langSelect.className = 'admin-select';
        langSelect.required = langInput.required;
        langInput.replaceWith(langSelect);
        await QuickSiteAdmin.populateSelect(langSelect, 'languages', [], QSPanelWords.t('commandForm.select.language'));
    }
    
    // Function to load current title
    const loadCurrentTitle = async () => {
        const routeSelect = form.querySelector('[name="route"]');
        const langSelect = form.querySelector('[name="lang"]');
        
        if (!routeSelect || !langSelect || !titleInput) return;
        
        const route = routeSelect.value;
        const lang = langSelect.value;
        
        if (!route || !lang) return;
        
        try {
            const result = await QuickSiteAdmin.fetchHelperData('page-title', [route, lang]);
            if (result && result.title !== undefined) {
                titleInput.value = result.title;
                titleInput.placeholder = result.title
                    ? QSPanelWords.t('commandForm.placeholder.currentTitle', { title: result.title })
                    : QSPanelWords.t('commandForm.placeholder.noTitleSet');
            }
        } catch (error) {
            console.error('Error loading current title:', error);
            titleInput.placeholder = QSPanelWords.t('commandForm.placeholder.newTitle');
        }
    };
    
    // Add change listeners to load title when route or lang changes
    const routeSelect = form.querySelector('[name="route"]');
    const langSelect = form.querySelector('[name="lang"]');
    
    if (routeSelect) {
        routeSelect.addEventListener('change', loadCurrentTitle);
    }
    if (langSelect) {
        langSelect.addEventListener('change', loadCurrentTitle);
    }
}

/**
 * Initialize clearCommandHistory form with date picker
 */
async function initClearHistoryForm() {
    const form = document.getElementById('command-form');

    // `before` declares ui_type 'date' in help.php, so renderFormField has
    // ALREADY built the date-picker widget: a date input that fills the
    // "Or enter manually" field, which carries the submitted value. This
    // enhances that picker: replacing the manual field with a second date input
    // would leave the picker nothing to fill.
    const today = new Date().toISOString().split('T')[0];
    const thirtyDaysAgo = new Date();
    thirtyDaysAgo.setDate(thirtyDaysAgo.getDate() - 30);
    const defaultDate = thirtyDaysAgo.toISOString().split('T')[0];

    const beforeInput = form.querySelector('[name="before"]');
    // The picker's own date input is bound to the value field by id — the
    // association renderFormField sets up — so find it that way rather than
    // rebuilding the id here.
    const picker = beforeInput && beforeInput.id
        ? form.querySelector('[data-datetime-date="' + beforeInput.id + '"]')
        : null;
    if (picker) {
        picker.max = today;            // nothing later than today is clearable
        picker.value = defaultDate;
    }
    // Seed the submitted field too, so the form arrives ready to run.
    if (beforeInput && !beforeInput.value) {
        beforeInput.value = defaultDate;
    }

    // Add hint. `confirm` is the command's own parameter name, so it stays
    // literal inside the <code> — only the sentence around it is translated.
    const hint = _renderHint(QSPanelWords.parts('commandForm.clearHistory.hint', {
        before: QSDom.el('strong', { text: QSPanelWords.t('commandForm.clearHistory.hintBefore') }),
        confirm: QSDom.el('code', { text: 'confirm' })
    }));
    const formGroup = form.querySelector('[name="before"]')?.parentNode;
    if (formGroup && !formGroup.querySelector('.admin-hint')) {
        formGroup.appendChild(hint);
    }
}

/**
 * Initialize editStyles form - loads current CSS content into textarea
 */
async function initEditStylesForm() {
    const form = document.getElementById('command-form');
    const contentTextarea = form.querySelector('[name="content"]');
    
    if (contentTextarea) {
        // Add loading indicator
        contentTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.loadingStyles');
        contentTextarea.disabled = true;
        
        // Add helper buttons above textarea
        const loadBtn = _renderButton('load-styles-btn',
            'admin-btn',
            QSPanelWords.t('commandForm.editStyles.reload'));
        const formatBtn = _renderButton('format-css-btn',
            'admin-btn admin-btn--outline',
            QSPanelWords.t('commandForm.editStyles.formatCss'));
        const helperDiv = QSDom.el('div', {}, [
            QSDom.el('div', {
                style: 'display: flex; gap: var(--space-sm); margin-bottom: var(--space-sm); flex-wrap: wrap;'
            }, [loadBtn, formatBtn]),
            _renderHint([QSPanelWords.t('commandForm.editStyles.replaceWarning')])
        ]);
        contentTextarea.parentNode.insertBefore(helperDiv, contentTextarea);

        // Function to load current styles
        async function loadCurrentStyles() {
            contentTextarea.disabled = true;
            contentTextarea.placeholder = QSPanelWords.t('common.loading');
            
            try {
                const data = await QuickSiteAdmin.fetchHelperData('current-styles', []);
                // Normalize line endings for textarea display
                contentTextarea.value = data.content ? data.content.replace(/\r\n/g, '\n') : '';
                contentTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.cssContent');
            } catch (error) {
                contentTextarea.placeholder = QSPanelWords.t('commandForm.placeholder.stylesFailed');
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.stylesFailed'), 'error');
            }
            
            contentTextarea.disabled = false;
        }
        
        // Load styles on init
        await loadCurrentStyles();
        
        // Reload button
        loadBtn.addEventListener('click', async () => {
            await loadCurrentStyles();
            QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.stylesReloaded'), 'success');
        });
        
        // Basic CSS formatting (just normalizes whitespace)
        formatBtn.addEventListener('click', () => {
            let css = contentTextarea.value;
            // Basic formatting: ensure newlines after { and ;, before }
            css = css
                .replace(/\s*{\s*/g, ' {\n  ')
                .replace(/;\s*/g, ';\n  ')
                .replace(/\s*}\s*/g, '\n}\n')
                .replace(/\n\s+\n/g, '\n')
                .replace(/  }/g, '}')
                .trim();
            contentTextarea.value = css;
            QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.cssFormatted'), 'success');
        });
        
        // Make textarea taller for CSS editing
        contentTextarea.style.minHeight = '400px';
        contentTextarea.style.fontFamily = 'monospace';
    }
}

/**
 * Initialize setRootVariables form with variable selector
 */
async function initSetRootVariablesForm() {
    const form = document.getElementById('command-form');
    const variablesTextarea = form.querySelector('[name="variables"]');
    
    if (variablesTextarea) {
        // Add helper above textarea
        const varSelector = QSDom.el('select', {
            id: 'var-selector', class: 'admin-select', style: 'flex: 1;', size: '6'
        });
        QSDom.setSelectPlaceholder(varSelector, QSPanelWords.t('commandForm.setRootVariables.loadingVariables'),
            { disabled: true });
        const varValueInput = QSDom.el('input', {
            type: 'text', id: 'var-value-input', class: 'admin-input',
            placeholder: QSPanelWords.t('commandForm.setRootVariables.newValue'), style: 'width: 180px;'
        });
        const currentValueSpan = QSDom.el('span', {
            id: 'var-current-value', style: 'font-style: italic;', text: '-'
        });
        const addBtn = _renderButton('add-var-btn', 'admin-btn',
            QSPanelWords.t('commandForm.setRootVariables.addUpdate'));
        const clearBtn = _renderButton('clear-vars-btn', 'admin-btn admin-btn--outline',
            QSPanelWords.t('common.clearAll'));

        const helperDiv = QSDom.el('div', { class: 'admin-variable-selector' }, [
            _renderLabel(QSPanelWords.t('commandForm.setRootVariables.title')),
            QSDom.el('div', {
                style: 'display: flex; gap: var(--space-sm); margin-bottom: var(--space-sm);'
            }, [
                varSelector,
                QSDom.el('div', {
                    style: 'display: flex; flex-direction: column; gap: var(--space-xs);'
                }, [
                    varValueInput,
                    QSDom.el('p', { class: 'admin-hint', style: 'margin: 0;' },
                        QSPanelWords.parts('commandForm.setRootVariables.currentValue', { value: currentValueSpan })),
                    addBtn,
                    clearBtn
                ])
            ]),
            _renderHint([QSPanelWords.t('commandForm.setRootVariables.hint')])
        ]);
        variablesTextarea.parentNode.insertBefore(helperDiv, variablesTextarea);

        // Store variables data
        let variablesData = [];
        
        // Load variables
        async function loadVariables() {
            QSDom.setSelectPlaceholder(varSelector, QSPanelWords.t('common.loading'), { disabled: true });
            try {
                variablesData = await QuickSiteAdmin.fetchHelperData('root-variables', []);
                QSDom.clear(varSelector);
                
                if (variablesData.length === 0) {
                    QSDom.setSelectPlaceholder(varSelector, QSPanelWords.t('commandForm.empty.noVariables'), { disabled: true });
                    return;
                }
                
                variablesData.forEach(v => {
                    const option = document.createElement('option');
                    option.value = v.value;
                    option.textContent = v.label;
                    option.dataset.currentValue = v.currentValue;
                    varSelector.appendChild(option);
                });
            } catch (error) {
                QSDom.setSelectPlaceholder(varSelector, QSPanelWords.t('commandForm.errors.loadVariables'), { disabled: true });
            }
        }
        
        await loadVariables();
        
        // Show current value on select
        varSelector.addEventListener('change', () => {
            const selected = varSelector.selectedOptions[0];
            if (selected && selected.dataset.currentValue) {
                currentValueSpan.textContent = selected.dataset.currentValue;
                // Pre-fill input with current value for easy editing
                varValueInput.value = selected.dataset.currentValue;
            } else {
                currentValueSpan.textContent = '-';
            }
        });
        
        // Add variable button
        addBtn.addEventListener('click', () => {
            const varName = varSelector.value;
            const varValue = varValueInput.value.trim();
            
            if (!varName) {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.selectVariable'), 'warning');
                return;
            }
            if (!varValue) {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.enterValue'), 'warning');
                return;
            }
            
            // Parse current variables object
            let variables = {};
            try {
                variables = JSON.parse(variablesTextarea.value || '{}');
            } catch {
                variables = {};
            }
            
            // Add/update variable
            variables[varName] = varValue;
            
            // Update textarea
            variablesTextarea.value = JSON.stringify(variables, null, 2);
            
            // Clear input
            varValueInput.value = '';
            currentValueSpan.textContent = '-';
            
            QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.addedVariable', { name: varName }), 'success');
        });
        
        // Clear button
        clearBtn.addEventListener('click', () => {
            variablesTextarea.value = '';
        });
        
        // Refresh after successful command
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'setRootVariables') {
                await loadVariables();
                variablesTextarea.value = '';
                currentValueSpan.textContent = '-';
            }
        });
    }
}

/**
 * Initialize getStyleRule/setStyleRule/deleteStyleRule form with selector picker
 */
async function initStyleRuleForm() {
    const form = document.getElementById('command-form');
    const selectorInput = form.querySelector('[name="selector"]');
    const mediaQueryInput = form.querySelector('[name="mediaQuery"]');
    // getStyleRule takes the selector and the media query in its address and decodes each once more
    // after the dispatcher has, so each is one segment encoded twice (QuickSiteAdmin.urlSegments):
    // encoded once, a "+" would arrive as a space, and "#", "?" or "/" would end or split the path.
    if (COMMAND_NAME === 'getStyleRule') {
        [selectorInput, mediaQueryInput].forEach((input) => {
            if (input) input.dataset.urlEncode = 'twice';
        });
    }
    // setStyleRule: the chosen rule's current declarations fill the styles field, so
    // the rule the command merges into is on screen.
    const stylesInput = COMMAND_NAME === 'setStyleRule' ? form.querySelector('[name="styles"]') : null;
    
    if (selectorInput) {
        // Create a helper section above the selector input
        const ruleSelector = QSDom.el('select', {
            id: 'rule-selector', class: 'admin-select', style: 'flex: 1;', size: '8'
        });
        QSDom.setSelectPlaceholder(ruleSelector, QSPanelWords.t('commandForm.styleRule.loadingSelectors'),
            { disabled: true });
        const helperDiv = QSDom.el('div', {}, [
            _renderLabel(QSPanelWords.t('commandForm.styleRule.title')),
            QSDom.el('div', {
                style: 'display: flex; gap: var(--space-sm); margin-bottom: var(--space-sm);'
            }, [ruleSelector]),
            _renderHint([QSPanelWords.t(stylesInput ? 'commandForm.styleRule.hintSet' : 'commandForm.styleRule.hint')])
        ]);
        selectorInput.parentNode.parentNode.insertBefore(helperDiv, selectorInput.parentNode);
        
        // Store selectors with their media queries
        let selectorsData = [];
        
        // Load selectors
        async function loadSelectors() {
            QSDom.setSelectPlaceholder(ruleSelector, QSPanelWords.t('common.loading'), { disabled: true });
            try {
                const data = await QuickSiteAdmin.fetchHelperData('style-rules', []);
                QSDom.clear(ruleSelector);
                selectorsData = [];
                
                // Build optgroups
                data.forEach(group => {
                    if (group.type === 'optgroup') {
                        const optgroup = document.createElement('optgroup');
                        optgroup.label = group.label;
                        
                        group.options.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt.value;
                            option.textContent = opt.label;
                            option.dataset.mediaQuery = opt.mediaQuery || '';
                            optgroup.appendChild(option);
                            
                            selectorsData.push({
                                selector: opt.value,
                                mediaQuery: opt.mediaQuery
                            });
                        });
                        
                        ruleSelector.appendChild(optgroup);
                    }
                });
                
                if (ruleSelector.options.length === 0) {
                    QSDom.setSelectPlaceholder(ruleSelector, QSPanelWords.t('commandForm.empty.noCssRules'), { disabled: true });
                }
            } catch (error) {
                QSDom.setSelectPlaceholder(ruleSelector, QSPanelWords.t('commandForm.errors.loadSelectors'), { disabled: true });
            }
        }
        
        await loadSelectors();
        
        // The declarations of the rule last chosen, one per line with the stylesheet's
        // indentation dropped. A later choice wins over an answer still on its way.
        let declarationsRequest = 0;
        async function loadDeclarations(selector, mediaQuery) {
            const request = ++declarationsRequest;
            const segments = [selector].concat(mediaQuery ? [mediaQuery] : [])
                .map((value) => QuickSiteAdmin.urlSegments(value, 'twice'));
            let res = null;
            try {
                res = await QuickSiteAdmin.apiRequest('getStyleRule', 'GET', null, segments);
            } catch (error) {
                res = null;
            }
            if (request !== declarationsRequest) return;
            if (!(res && res.ok && res.data && res.data.data)) {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.styleRule.loadFailed'), 'error');
                return;
            }
            stylesInput.value = String(res.data.data.styles || '')
                .split(/\r?\n/)
                .map(line => line.trim())
                .filter(line => line !== '')
                .join('\n');
        }

        // When a selector is chosen, fill in the form fields
        ruleSelector.addEventListener('change', async () => {
            const selected = ruleSelector.selectedOptions[0];
            if (selected) {
                // Fill selector input
                if (selectorInput.tagName === 'INPUT') {
                    selectorInput.value = selected.value;
                }
                
                // Fill media query input if present
                const mediaQuery = selected.dataset.mediaQuery || '';
                if (mediaQueryInput && mediaQueryInput.tagName === 'INPUT') {
                    mediaQueryInput.value = mediaQuery;
                }

                if (stylesInput) {
                    await loadDeclarations(selected.value, mediaQuery);
                }
            }
        });
        
        // Refresh after a rule is deleted, or one may have been created
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'deleteStyleRule' || e.detail.command === 'setStyleRule') {
                await loadSelectors();
            }
        });
    }
}

/**
 * Initialize getKeyframes/deleteKeyframes form with keyframe name selector
 */
async function initKeyframeSelectForm() {
    const form = document.getElementById('command-form');
    const nameInput = form.querySelector('[name="name"]');
    
    if (nameInput && nameInput.tagName !== 'SELECT') {
        const nameSelect = document.createElement('select');
        nameSelect.name = 'name';
        nameSelect.className = 'admin-select';
        nameSelect.required = nameInput.required;
        
        // Preserve URL param attribute if present
        if (nameInput.dataset.urlParam !== undefined) {
            nameSelect.dataset.urlParam = '';
        }
        
        nameInput.replaceWith(nameSelect);
        
        // Add empty option for "all keyframes" on getKeyframes
        const isGetCommand = COMMAND_NAME === 'getKeyframes';
        const placeholder = isGetCommand
            ? QSPanelWords.t('commandForm.select.allKeyframes')
            : QSPanelWords.t('commandForm.select.keyframe');

        QSDom.setSelectPlaceholder(nameSelect, placeholder);

        try {
            const keyframes = await QuickSiteAdmin.fetchHelperData('keyframes', []);
            keyframes.forEach(kf => {
                const option = document.createElement('option');
                option.value = kf.value;
                option.textContent = kf.label;
                nameSelect.appendChild(option);
            });
        } catch (error) {
            console.error('Failed to load keyframes:', error);
        }
        
        // Refresh after successful delete
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'deleteKeyframes') {
                // Reload the select
                QSDom.setSelectPlaceholder(nameSelect, placeholder);
                try {
                    const keyframes = await QuickSiteAdmin.fetchHelperData('keyframes', []);
                    keyframes.forEach(kf => {
                        const option = document.createElement('option');
                        option.value = kf.value;
                        option.textContent = kf.label;
                        nameSelect.appendChild(option);
                    });
                } catch (error) {
                    console.error('Failed to reload keyframes:', error);
                }
            }
        });
    }
}

/**
 * Initialize setKeyframes form with name selector/input and frame builder
 */
async function initSetKeyframesForm() {
    const form = document.getElementById('command-form');
    const nameInput = form.querySelector('[name="name"]');
    const framesTextarea = form.querySelector('[name="frames"]');
    
    if (nameInput && framesTextarea) {
        // Store existing keyframes for reference
        let existingKeyframes = {};
        
        // Add helper section above the name input
        const kfNameSelector = QSDom.el('select', {
            id: 'kf-name-selector', class: 'admin-select', style: 'margin-bottom: var(--space-xs);'
        });
        QSDom.setSelectPlaceholder(kfNameSelector, QSPanelWords.t('commandForm.select.existingOrNew'));
        const kfNameInput = QSDom.el('input', {
            type: 'text', id: 'kf-name-input', class: 'admin-input',
            placeholder: QSPanelWords.t('commandForm.setKeyframes.newNamePlaceholder')
        });
        const kfCurrentFrames = QSDom.el('div', {
            id: 'kf-current-frames', class: 'admin-hint',
            style: 'background: var(--admin-bg-secondary); padding: var(--space-sm); '
                 + 'border-radius: var(--radius-sm); min-height: 60px; font-family: monospace; '
                 + 'font-size: 12px; overflow: auto; max-height: 100px;',
            text: QSPanelWords.t('commandForm.setKeyframes.noAnimationSelected')
        });
        // from / to / 0% … are CSS keyframe selectors — the command's own values,
        // not labels, so only "Custom…" is translated.
        const kfFrameKey = QSDom.el('select', { id: 'kf-frame-key', class: 'admin-select' });
        QuickSiteAdmin.appendOptionsToSelect(kfFrameKey, [
            { value: 'from', label: 'from' },
            { value: 'to', label: 'to' },
            { value: '0%', label: '0%' },
            { value: '25%', label: '25%' },
            { value: '50%', label: '50%' },
            { value: '75%', label: '75%' },
            { value: '100%', label: '100%' },
            { value: 'custom', label: QSPanelWords.t('common.custom') }
        ]);
        const kfFrameKeyCustom = QSDom.el('input', {
            type: 'text', id: 'kf-frame-key-custom', class: 'admin-input',
            placeholder: QSPanelWords.t('commandForm.setKeyframes.customKeyPlaceholder'),
            style: 'margin-top: var(--space-xs); display: none;'
        });
        const kfFrameValue = QSDom.el('input', {
            type: 'text', id: 'kf-frame-value', class: 'admin-input',
            placeholder: QSPanelWords.t('commandForm.setKeyframes.framePropsPlaceholder')
        });
        // A shortcut into the value box, built like the frame-key select above:
        // the common animatable properties, then Custom last.
        //
        // The box stays the authoritative field rather than being revealed only
        // for Custom, because a keyframe value is a DECLARATION LIST —
        // "opacity: 0; transform: scale(.5)" — which a property select alone
        // cannot express. Picking a property types "property: " into the box and
        // puts the cursor after it; Custom just hands the box back empty-handed.
        // Nothing you could write before is unreachable now.
        const KEYFRAME_PROPERTIES = [
            'opacity', 'transform', 'color', 'background-color', 'width', 'height',
            'top', 'left', 'right', 'bottom', 'margin', 'padding',
            'border-radius', 'border-color', 'box-shadow', 'filter', 'visibility'
        ];
        const kfFrameProperty = QSDom.el('select', {
            id: 'kf-frame-property', class: 'admin-select',
            style: 'margin-bottom: var(--space-xs);'
        });
        QSDom.setSelectPlaceholder(kfFrameProperty, QSPanelWords.t('commandForm.setKeyframes.insertProperty'));
        QuickSiteAdmin.appendOptionsToSelect(kfFrameProperty, [
            ...KEYFRAME_PROPERTIES.map(prop => ({ value: prop, label: prop })),
            { value: 'custom', label: QSPanelWords.t('common.custom') }
        ]);
        const kfAddFrameBtn = _renderButton('kf-add-frame-btn', 'admin-btn',
            QSPanelWords.t('commandForm.setKeyframes.addFrame'));
        const kfApplyNameBtn = _renderButton('kf-apply-name-btn',
            'admin-btn admin-btn--outline',
            QSPanelWords.t('commandForm.setKeyframes.applyName'));
        const kfClearBtn = _renderButton('kf-clear-btn',
            'admin-btn admin-btn--outline',
            QSPanelWords.t('commandForm.setKeyframes.clearFrames'));
        const kfLoadExistingBtn = _renderButton('kf-load-existing-btn',
            'admin-btn admin-btn--outline',
            QSPanelWords.t('commandForm.setKeyframes.loadExisting'));

        const helperDiv = QSDom.el('div', {}, [
            _renderLabel(QSPanelWords.t('commandForm.setKeyframes.title')),
            QSDom.el('div', {
                style: 'display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-sm); '
                     + 'margin-bottom: var(--space-sm);'
            }, [
                QSDom.el('div', null, [
                    _renderLabel(QSPanelWords.t('commandForm.setKeyframes.animationName'), 'admin-label'),
                    kfNameSelector,
                    kfNameInput
                ]),
                QSDom.el('div', null, [
                    _renderLabel(QSPanelWords.t('commandForm.setKeyframes.currentFrames'), 'admin-label'),
                    kfCurrentFrames
                ])
            ]),
            QSDom.el('div', {
                style: 'border: 1px solid var(--admin-border); border-radius: var(--radius-sm); '
                     + 'padding: var(--space-sm); margin-bottom: var(--space-sm);'
            }, [
                _renderLabel(QSPanelWords.t('commandForm.setKeyframes.addFrame'), 'admin-label'),
                // the frame's key, its property and value, the button: admin.css, one under the other on a phone
                QSDom.el('div', { class: 'admin-keyframe-add' }, [
                    QSDom.el('div', { class: 'admin-keyframe-add__key' }, [kfFrameKey, kfFrameKeyCustom]),
                    QSDom.el('div', { class: 'admin-keyframe-add__property' }, [kfFrameProperty, kfFrameValue]),
                    kfAddFrameBtn
                ])
            ]),
            QSDom.el('div', {
                style: 'display: flex; flex-wrap: wrap; gap: var(--space-sm); margin-bottom: var(--space-sm);'
            }, [kfApplyNameBtn, kfClearBtn, kfLoadExistingBtn]),
            _renderHint([QSPanelWords.t('commandForm.setKeyframes.hint')])
        ]);
        nameInput.parentNode.parentNode.insertBefore(helperDiv, nameInput.parentNode);

        // Load existing keyframes
        async function loadKeyframes() {
            try {
                const keyframes = await QuickSiteAdmin.fetchHelperData('keyframes', []);
                QSDom.setSelectPlaceholder(kfNameSelector, QSPanelWords.t('commandForm.select.existingOrNew'));
                existingKeyframes = {};
                
                keyframes.forEach(kf => {
                    const option = document.createElement('option');
                    option.value = kf.value;
                    option.textContent = kf.label;
                    kfNameSelector.appendChild(option);
                    existingKeyframes[kf.value] = kf.frames;
                });
            } catch (error) {
                console.error('Failed to load keyframes:', error);
            }
        }
        
        await loadKeyframes();
        
        // Show/hide custom key input
        // Picking a property appends "property: " to the value box and leaves the
        // cursor there. It APPENDS rather than replaces so a second property can
        // be added to the same frame, which is what a declaration list is for.
        kfFrameProperty.addEventListener('change', () => {
            const property = kfFrameProperty.value;
            kfFrameProperty.selectedIndex = 0;   // a shortcut, not a stored choice
            kfFrameValue.focus();
            if (!property || property === 'custom') return;
            const current = kfFrameValue.value.trim();
            const needsSeparator = current !== '' && !current.endsWith(';');
            kfFrameValue.value = current + (needsSeparator ? '; ' : current ? ' ' : '') + property + ': ';
        });

        kfFrameKey.addEventListener('change', () => {
            kfFrameKeyCustom.style.display = kfFrameKey.value === 'custom' ? 'block' : 'none';
        });
        
        /**
         * The read-only "current frames" panel: one `key: value` line per frame.
         * Both come from the project's own style.css via fetchHelperData, so
         * they are built as text nodes rather than glued into markup.
         * @param {Object<string,string>} frames
         * @returns {DocumentFragment|null} null when there is nothing to show
         */
        function _renderFrameList(frames) {
            const entries = Object.entries(frames || {});
            if (entries.length === 0) return null;
            const frag = document.createDocumentFragment();
            for (const [key, value] of entries) {
                frag.appendChild(QSDom.el('strong', { text: key + ':' }));
                frag.appendChild(document.createTextNode(' ' + value));
                frag.appendChild(QSDom.el('br'));
            }
            return frag;
        }

        /** Replace the frames panel with a single line of text. */
        function _showFramesNotice(key) {
            QSDom.clear(kfCurrentFrames);
            kfCurrentFrames.appendChild(document.createTextNode(QSPanelWords.t(key)));
        }

        // When selecting existing keyframe, show its frames
        kfNameSelector.addEventListener('change', () => {
            const name = kfNameSelector.value;
            if (name && existingKeyframes[name]) {
                kfNameInput.value = '';
                const list = _renderFrameList(existingKeyframes[name]);
                if (list) {
                    QSDom.clear(kfCurrentFrames);
                    kfCurrentFrames.appendChild(list);
                } else {
                    _showFramesNotice('commandForm.setKeyframes.noFrames');
                }
            } else {
                _showFramesNotice('commandForm.setKeyframes.noAnimationSelected');
            }
        });

        // Clear selector when typing new name
        kfNameInput.addEventListener('input', () => {
            if (kfNameInput.value) {
                kfNameSelector.selectedIndex = 0;
                _showFramesNotice('commandForm.setKeyframes.newAnimation');
            }
        });
        
        // Add frame button
        kfAddFrameBtn.addEventListener('click', () => {
            let frameKey = kfFrameKey.value;
            if (frameKey === 'custom') {
                frameKey = kfFrameKeyCustom.value.trim();
            }
            const frameValue = kfFrameValue.value.trim();
            
            if (!frameKey) {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.selectFrameKey'), 'warning');
                return;
            }
            if (!frameValue) {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.enterCssProps'), 'warning');
                return;
            }
            
            // Parse current frames
            let frames = {};
            try {
                frames = JSON.parse(framesTextarea.value || '{}');
            } catch {
                frames = {};
            }
            
            // Add frame
            frames[frameKey] = frameValue;
            
            // Update textarea
            framesTextarea.value = JSON.stringify(frames, null, 2);
            
            // Clear value input
            kfFrameValue.value = '';
            
            QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.addedFrame', { key: frameKey }), 'success');
        });
        
        // Apply name button
        kfApplyNameBtn.addEventListener('click', () => {
            const name = kfNameInput.value || kfNameSelector.value;
            if (name) {
                nameInput.value = name;
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.nameSet', { name: name }), 'success');
            } else {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.selectAnimationName'), 'warning');
            }
        });
        
        // Clear frames button
        kfClearBtn.addEventListener('click', () => {
            framesTextarea.value = '';
            QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.framesCleared'), 'success');
        });
        
        // Load existing frames into textarea
        kfLoadExistingBtn.addEventListener('click', () => {
            const name = kfNameSelector.value;
            if (name && existingKeyframes[name]) {
                framesTextarea.value = JSON.stringify(existingKeyframes[name], null, 2);
                nameInput.value = name;
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.framesLoaded', { name: name }), 'success');
            } else {
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.selectExistingAnimation'), 'warning');
            }
        });
        
        // Refresh after successful command
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'setKeyframes') {
                await loadKeyframes();
                framesTextarea.value = '';
                nameInput.value = '';
                _showFramesNotice('commandForm.setKeyframes.noAnimationSelected');
            }
        });
    }
}

/**
 * Initialize route selection for deleteRoute
 */
async function initRouteSelectForm() {
    const form = document.getElementById('command-form');
    const routeInput = form.querySelector('[name="route"]');
    
    if (routeInput && routeInput.tagName !== 'SELECT') {
        // Convert to select
        const routeSelect = document.createElement('select');
        routeSelect.name = 'route';
        routeSelect.className = 'admin-select';
        routeSelect.required = routeInput.required;
        
        if (routeInput.dataset.urlParam !== undefined) {
            routeSelect.dataset.urlParam = '';
        }
        
        routeInput.replaceWith(routeSelect);
        
        await QuickSiteAdmin.populateSelect(routeSelect, 'routes', [], QSPanelWords.t('commandForm.select.route'));

        // Refresh route list after successful delete
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'deleteRoute') {
                await QuickSiteAdmin.populateSelect(routeSelect, 'routes', [], QSPanelWords.t('commandForm.select.route'));
                routeSelect.selectedIndex = 0;
            }
        });
    }
}

/**
 * Initialize addRoute form: convert parent field to route select dropdown
 */
async function initAddRouteParentSelect() {
    const form = document.getElementById('command-form');
    const parentInput = form.querySelector('[name="parent"]');
    
    if (parentInput && parentInput.tagName !== 'SELECT') {
        const parentSelect = document.createElement('select');
        parentSelect.name = 'parent';
        parentSelect.className = 'admin-select';
        // parent is optional — no required attribute
        
        if (parentInput.dataset.urlParam !== undefined) {
            parentSelect.dataset.urlParam = '';
        }
        
        parentInput.replaceWith(parentSelect);
        
        // Add "None (root level)" as first option
        const noneOption = document.createElement('option');
        noneOption.value = '';
        noneOption.textContent = QSPanelWords.t('commandForm.select.noneRoot');
        parentSelect.appendChild(noneOption);
        
        await QuickSiteAdmin.populateSelect(parentSelect, 'routes', [], QSPanelWords.t('commandForm.select.noneRoot'));

        // Refresh route list after successful add
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'addRoute') {
                await QuickSiteAdmin.populateSelect(parentSelect, 'routes', [], QSPanelWords.t('commandForm.select.noneRoot'));
            }
        });
    }
}

/**
 * Initialize findComponentUsages form with component select
 */
async function initFindComponentUsagesForm() {
    const form = document.getElementById('command-form');
    const componentInput = form.querySelector('[name="component"]');
    
    if (componentInput && componentInput.tagName !== 'SELECT') {
        const componentSelect = document.createElement('select');
        componentSelect.name = 'component';
        componentSelect.className = 'admin-select';
        componentSelect.required = componentInput.required;
        
        if (componentInput.dataset.urlParam !== undefined) {
            componentSelect.dataset.urlParam = '';
        }
        
        componentInput.replaceWith(componentSelect);
        await QuickSiteAdmin.populateSelect(componentSelect, 'components', [], QSPanelWords.t('commandForm.select.component'));
    }
}

/**
 * Initialize renameComponent form with oldName component select
 */
async function initRenameComponentForm() {
    const form = document.getElementById('command-form');
    const oldNameInput = form.querySelector('[name="oldName"]');
    
    if (oldNameInput && oldNameInput.tagName !== 'SELECT') {
        const oldNameSelect = document.createElement('select');
        oldNameSelect.name = 'oldName';
        oldNameSelect.className = 'admin-select';
        oldNameSelect.required = oldNameInput.required;
        oldNameInput.replaceWith(oldNameSelect);
        await QuickSiteAdmin.populateSelect(oldNameSelect, 'components', [], QSPanelWords.t('commandForm.select.componentRename'));

        // Refresh component list after successful rename
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'renameComponent') {
                await QuickSiteAdmin.populateSelect(oldNameSelect, 'components', [], QSPanelWords.t('commandForm.select.componentRename'));
                oldNameSelect.selectedIndex = 0;
            }
        });
    }
}

/**
 * Initialize duplicateComponent form with source component select
 */
async function initDuplicateComponentForm() {
    const form = document.getElementById('command-form');
    const sourceInput = form.querySelector('[name="source"]');
    
    if (sourceInput && sourceInput.tagName !== 'SELECT') {
        const sourceSelect = document.createElement('select');
        sourceSelect.name = 'source';
        sourceSelect.className = 'admin-select';
        sourceSelect.required = sourceInput.required;
        sourceInput.replaceWith(sourceSelect);
        await QuickSiteAdmin.populateSelect(sourceSelect, 'components', [], QSPanelWords.t('commandForm.select.componentDuplicate'));

        // Refresh component list after successful duplicate
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'duplicateComponent') {
                await QuickSiteAdmin.populateSelect(sourceSelect, 'components', [], QSPanelWords.t('commandForm.select.componentDuplicate'));
                sourceSelect.selectedIndex = 0;
            }
        });
    }
}

/**
 * Initialize addComponentToNode form with cascading selects and dynamic data fields
 */
async function initAddComponentToNodeForm() {
    const form = document.getElementById('command-form');
    
    // Convert type input to select
    const typeInput = form.querySelector('[name="type"]');
    if (typeInput && typeInput.tagName !== 'SELECT') {
        const typeSelect = document.createElement('select');
        typeSelect.name = 'type';
        typeSelect.className = 'admin-select';
        typeSelect.required = typeInput.required;
        typeInput.replaceWith(typeSelect);
        // ⚠ NOT wrapped. structure-types is four fixed documented values
        // (page / component / menu / footer), the same on every installation —
        // the same category as the position and page-event enums, which stay
        // native too. A search box over four items is chrome, not help.
        await _populateArm(typeSelect, 'structure-types', [], QSPanelWords.t('commandForm.select.structureType'));
    }

    // Convert name input to select
    const nameInput = form.querySelector('[name="name"]');
    if (nameInput && nameInput.tagName !== 'SELECT') {
        const nameSelect = document.createElement('select');
        nameSelect.name = 'name';
        nameSelect.className = 'admin-select';
        nameInput.replaceWith(nameSelect);
        _makeSearchable(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _placeholder(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _setDisabled(nameSelect, true);
    }

    // Convert targetNodeId input to select
    const targetNodeIdInput = form.querySelector('[name="targetNodeId"]');
    if (targetNodeIdInput && targetNodeIdInput.tagName !== 'SELECT') {
        const targetNodeIdSelect = document.createElement('select');
        targetNodeIdSelect.name = 'targetNodeId';
        targetNodeIdSelect.className = 'admin-select';
        targetNodeIdSelect.required = targetNodeIdInput.required;
        targetNodeIdInput.replaceWith(targetNodeIdSelect);
        _makeSearchable(targetNodeIdSelect, QSPanelWords.t('commandForm.select.targetNode'));
        _placeholder(targetNodeIdSelect, QSPanelWords.t('commandForm.select.structureFirst'));
        _setDisabled(targetNodeIdSelect, true);
    }

    // Convert position input to select
    const positionInput = form.querySelector('[name="position"]');
    if (positionInput && positionInput.tagName !== 'SELECT') {
        const positionSelect = document.createElement('select');
        positionSelect.name = 'position';
        positionSelect.className = 'admin-select';
        QSDom.setSelectPlaceholder(positionSelect, QSPanelWords.t('commandForm.addComponent.selectPosition'));
        QuickSiteAdmin.appendOptionsToSelect(positionSelect, [
            { value: 'inside', label: QSPanelWords.t('commandForm.addComponent.positionInside') },
            { value: 'before', label: QSPanelWords.t('commandForm.addComponent.positionBefore') },
            { value: 'after', label: QSPanelWords.t('commandForm.addComponent.positionAfter') }
        ]);
        positionInput.replaceWith(positionSelect);
    }
    
    // Convert component input to select
    const componentInput = form.querySelector('[name="component"]');
    if (componentInput && componentInput.tagName !== 'SELECT') {
        const componentSelect = document.createElement('select');
        componentSelect.name = 'component';
        componentSelect.className = 'admin-select';
        componentSelect.required = componentInput.required;
        componentInput.replaceWith(componentSelect);
        _makeSearchable(componentSelect, QSPanelWords.t('commandForm.select.componentAdd'));
        await _populateArm(componentSelect, 'components', [], QSPanelWords.t('commandForm.select.componentAdd'));
    }

    // Find or create data field container
    const dataInput = form.querySelector('[name="data"]');
    let dataContainer = null;
    if (dataInput) {
        // Create a container for the dynamic variable fields
        dataContainer = _renderComponentDataBuilder(
            'component-data-fields',
            'commandForm.addComponent.dataSubtitle',
            'commandForm.addComponent.dataEmpty'
        );
        dataInput.parentNode.insertBefore(dataContainer, dataInput);
        dataInput.style.display = 'none'; // Hide the original JSON textarea
    }
    
    // Set up cascading behavior
    const typeSelect = form.querySelector('[name="type"]');
    const nameSelect = form.querySelector('[name="name"]');
    const targetNodeIdSelect = form.querySelector('[name="targetNodeId"]');
    const componentSelect = form.querySelector('[name="component"]');

    // The name field sits under the type field that decides it, and appears
    // only for the types that have one.
    _placeFieldAfter(typeSelect, nameSelect);
    _showNameField(nameSelect, ['page', 'component'].indexOf(typeSelect && typeSelect.value) !== -1);
    
    // Function to load node options
    async function loadNodeOptions() {
        if (!targetNodeIdSelect) return;
        
        const type = typeSelect?.value;
        const name = nameSelect?.value;
        
        if (!type) {
            _placeholder(targetNodeIdSelect, QSPanelWords.t('commandForm.select.typeFirst'));
            _setDisabled(targetNodeIdSelect, true);
            return;
        }
        
        if ((type === 'page' || type === 'component') && !name) {
            _placeholder(targetNodeIdSelect, QSPanelWords.t('commandForm.select.nameFirst'));
            _setDisabled(targetNodeIdSelect, true);
            return;
        }
        
        _setDisabled(targetNodeIdSelect, false);
        
        const params = (type === 'page' || type === 'component') ? [type, name] : [type];
        
        try {
            const nodes = await QuickSiteAdmin.fetchHelperData('structure-nodes', params);
            _placeholder(targetNodeIdSelect, QSPanelWords.t('commandForm.select.targetNode'));
            // addComponentToNode accepts the literal "root" to splice at the top
            // of the structure, the same as addNode and addComplexElement.
            targetNodeIdSelect.appendChild(QSDom.el('option', {
                value: 'root', text: QSPanelWords.t('commandForm.select.structureRoot')
            }));
            _appendOptions(targetNodeIdSelect, nodes);
        } catch (error) {
            _placeholder(targetNodeIdSelect, QSPanelWords.t('commandForm.errors.loadNodes'));
        }
    }
    
    // Function to build dynamic data fields based on component variables
    async function buildDataFields(componentName) {
        const fieldsContainer = document.getElementById('component-data-fields');
        if (!fieldsContainer || !componentName) {
            _showCenteredHint(fieldsContainer, QSPanelWords.t('commandForm.addComponent.dataEmpty'));
            return;
        }

        try {
            const componentData = await QuickSiteAdmin.fetchHelperData('component-variables', [componentName]);
            const variables = componentData.variables || [];

            if (variables.length === 0) {
                _showCenteredHint(fieldsContainer, QSPanelWords.t('commandForm.componentData.noVariables'));
                return;
            }

            QSDom.clear(fieldsContainer);
            fieldsContainer.appendChild(_renderComponentDataTable(variables, 'data-var-'));

            // Initialize textKey selectors with translation keys
            const textKeySelects = fieldsContainer.querySelectorAll('.admin-select--textkey');
            if (textKeySelects.length > 0) {
                await initTextKeySelectors(textKeySelects);
            }

            // Set up event listeners to sync to hidden data field
            setupDataFieldSync();

        } catch (error) {
            console.error('Failed to load component variables:', error);
            _showCenteredHint(fieldsContainer, QSPanelWords.t('commandForm.componentData.loadFailed'), true);
        }
    }
    
    // Initialize textKey selectors with translation keys
    async function initTextKeySelectors(selects) {
        try {
            // Get available languages first
            const languages = await QuickSiteAdmin.fetchHelperData('languages', []);
            const defaultLang = languages[0]?.value || 'en';
            
            // Fetch translation keys
            const keys = await QuickSiteAdmin.fetchHelperData('translation-keys', [defaultLang]);
            
            selects.forEach(select => {
                const targetId = select.dataset.target;
                QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.select.translationKey'));
                
                keys.forEach(key => {
                    const option = document.createElement('option');
                    option.value = key.value;
                    option.textContent = key.label;
                    select.appendChild(option);
                });
                
                // When select changes, update the input field
                select.addEventListener('change', () => {
                    const input = document.getElementById(targetId);
                    if (input && select.value) {
                        input.value = select.value;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                });
            });
        } catch (error) {
            console.error('Failed to load translation keys:', error);
            selects.forEach(select => {
                QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.errors.loadKeys'));
            });
        }
    }
    
    // Sync all variable inputs to the hidden data JSON field
    function setupDataFieldSync() {
        const dataField = form.querySelector('[name="data"]');
        if (!dataField) return;
        
        const varInputs = document.querySelectorAll('[data-var-input]');
        varInputs.forEach(input => {
            input.addEventListener('input', () => {
                const data = {};
                varInputs.forEach(inp => {
                    const varName = inp.dataset.varInput;
                    const value = inp.value.trim();
                    if (value) {
                        data[varName] = value;
                    }
                });
                dataField.value = Object.keys(data).length > 0 ? JSON.stringify(data, null, 2) : '';
            });
        });
    }
    
    if (typeSelect && nameSelect) {
        typeSelect.addEventListener('change', async () => {
            const type = typeSelect.value;
            _setDisabled(nameSelect, false);
            _showNameField(nameSelect, type === 'page' || type === 'component');
            
            if (type === 'page') {
                await _populateArm(nameSelect, 'pages', [], QSPanelWords.t('commandForm.select.page'));
            } else if (type === 'component') {
                await _populateArm(nameSelect, 'components', [], QSPanelWords.t('commandForm.select.component'));
            } else {
                _placeholder(nameSelect, QSPanelWords.t('commandForm.select.notRequiredForType'));
                _setDisabled(nameSelect, true);
                await loadNodeOptions();
            }
            
            if (targetNodeIdSelect && (type === 'page' || type === 'component')) {
                _placeholder(targetNodeIdSelect, QSPanelWords.t('commandForm.select.nameFirst'));
                _setDisabled(targetNodeIdSelect, true);
            }
        });
        
        nameSelect.addEventListener('change', loadNodeOptions);
    }
    
    // When component is selected, build the data fields
    if (componentSelect) {
        componentSelect.addEventListener('change', () => {
            buildDataFields(componentSelect.value);
        });
    }
}

/**
 * Initialize editComponentToNode form with cascading selects and dynamic data fields
 */
async function initEditComponentToNodeForm() {
    const form = document.getElementById('command-form');
    
    // Convert type input to select
    const typeInput = form.querySelector('[name="type"]');
    if (typeInput && typeInput.tagName !== 'SELECT') {
        const typeSelect = document.createElement('select');
        typeSelect.name = 'type';
        typeSelect.className = 'admin-select';
        typeSelect.required = typeInput.required;
        typeInput.replaceWith(typeSelect);
        // ⚠ NOT wrapped. structure-types is four fixed documented values
        // (page / component / menu / footer), the same on every installation —
        // the same category as the position and page-event enums, which stay
        // native too. A search box over four items is chrome, not help.
        await _populateArm(typeSelect, 'structure-types', [], QSPanelWords.t('commandForm.select.structureType'));
    }
    
    // Convert name input to select
    const nameInput = form.querySelector('[name="name"]');
    if (nameInput && nameInput.tagName !== 'SELECT') {
        const nameSelect = document.createElement('select');
        nameSelect.name = 'name';
        nameSelect.className = 'admin-select';
        nameInput.replaceWith(nameSelect);
        _makeSearchable(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _placeholder(nameSelect, QSPanelWords.t('commandForm.select.typeFirst'));
        _setDisabled(nameSelect, true);
    }
    
    // Convert nodeId input to select
    const nodeIdInput = form.querySelector('[name="nodeId"]');
    if (nodeIdInput && nodeIdInput.tagName !== 'SELECT') {
        const nodeIdSelect = document.createElement('select');
        nodeIdSelect.name = 'nodeId';
        nodeIdSelect.className = 'admin-select';
        nodeIdSelect.required = nodeIdInput.required;
        nodeIdInput.replaceWith(nodeIdSelect);
        _makeSearchable(nodeIdSelect, QSPanelWords.t('commandForm.select.componentNode'));
        _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.structureFirst'));
        _setDisabled(nodeIdSelect, true);
    }
    
    // Find or create data field container
    const dataInput = form.querySelector('[name="data"]');
    let dataContainer = null;
    if (dataInput) {
        dataContainer = _renderComponentDataBuilder(
            'edit-component-data-fields',
            'commandForm.editComponent.dataSubtitle',
            'commandForm.editComponent.dataEmpty'
        );
        dataInput.parentNode.insertBefore(dataContainer, dataInput);
        dataInput.style.display = 'none';
    }
    
    // Set up cascading behavior
    const typeSelect = form.querySelector('[name="type"]');
    const nameSelect = form.querySelector('[name="name"]');
    const nodeIdSelect = form.querySelector('[name="nodeId"]');

    // The name field sits under the type field that decides it, and appears
    // only for the types that have one.
    _placeFieldAfter(typeSelect, nameSelect);
    _showNameField(nameSelect, ['page', 'component'].indexOf(typeSelect && typeSelect.value) !== -1);
    
    // Store component nodes data for extracting component names
    let componentNodesData = [];
    
    // Function to load node options - only show component nodes
    async function loadComponentNodes() {
        if (!nodeIdSelect) return;
        
        const type = typeSelect?.value;
        const name = nameSelect?.value;
        
        if (!type) {
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.typeFirst'));
            _setDisabled(nodeIdSelect, true);
            componentNodesData = [];
            return;
        }
        
        if ((type === 'page' || type === 'component') && !name) {
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.nameFirst'));
            _setDisabled(nodeIdSelect, true);
            componentNodesData = [];
            return;
        }
        
        _setDisabled(nodeIdSelect, false);
        
        const params = (type === 'page' || type === 'component') ? [type, name] : [type];
        
        try {
            const nodes = await QuickSiteAdmin.fetchHelperData('structure-nodes', params);
            componentNodesData = nodes.filter(n => n.label && n.label.includes('[component:'));
            
            if (componentNodesData.length === 0) {
                _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.empty.noComponentNodes'));
            } else {
                _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.componentNode'));
                _appendOptions(nodeIdSelect, componentNodesData);
            }
        } catch (error) {
            _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.errors.loadNodes'));
            componentNodesData = [];
        }
        
        // Clear data fields
        _showCenteredHint(document.getElementById('edit-component-data-fields'),
            QSPanelWords.t('commandForm.editComponent.dataEmpty'));
    }
    
    // Extract component name from node label (e.g., "div [component:hero]" -> "hero")
    function getComponentNameFromNode(nodeValue) {
        const node = componentNodesData.find(n => n.value === nodeValue);
        if (!node || !node.label) return null;
        
        const match = node.label.match(/\[component:([^\]]+)\]/);
        return match ? match[1] : null;
    }
    
    // Build dynamic data fields for the component
    async function buildDataFields(componentName, currentData = {}) {
        const fieldsContainer = document.getElementById('edit-component-data-fields');
        if (!fieldsContainer || !componentName) {
            _showCenteredHint(fieldsContainer, QSPanelWords.t('commandForm.editComponent.dataEmpty'));
            return;
        }

        try {
            const componentData = await QuickSiteAdmin.fetchHelperData('component-variables', [componentName]);
            const variables = componentData.variables || [];

            if (variables.length === 0) {
                _showCenteredHint(fieldsContainer, QSPanelWords.t('commandForm.componentData.noVariables'));
                return;
            }

            QSDom.clear(fieldsContainer);
            fieldsContainer.appendChild(
                _renderComponentDataTable(variables, 'edit-data-var-', currentData));

            // Initialize textKey selectors
            const textKeySelects = fieldsContainer.querySelectorAll('.admin-select--textkey');
            if (textKeySelects.length > 0) {
                await initTextKeySelectors(textKeySelects, currentData);
            }

            // editComponentToNode edits param slots only: a text slot's field shows its value, read-only.
            fieldsContainer.querySelectorAll('.admin-data-row[data-var-type="textKey"]').forEach(row => {
                row.querySelectorAll('select').forEach(select => _setDisabled(select, true));
                row.querySelectorAll('input').forEach(input => { input.readOnly = true; });
            });

            setupDataFieldSync();

        } catch (error) {
            console.error('Failed to load component variables:', error);
            _showCenteredHint(fieldsContainer, QSPanelWords.t('commandForm.componentData.loadFailed'), true);
        }
    }
    
    // Initialize textKey selectors
    async function initTextKeySelectors(selects, currentData = {}) {
        try {
            const languages = await QuickSiteAdmin.fetchHelperData('languages', []);
            const defaultLang = languages[0]?.value || 'en';
            const keys = await QuickSiteAdmin.fetchHelperData('translation-keys', [defaultLang]);
            
            selects.forEach(select => {
                const targetId = select.dataset.target;
                const input = document.getElementById(targetId);
                const currentValue = input?.value || '';
                
                QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.select.translationKey'));
                
                keys.forEach(key => {
                    const option = document.createElement('option');
                    option.value = key.value;
                    option.textContent = key.label;
                    if (key.value === currentValue) {
                        option.selected = true;
                    }
                    select.appendChild(option);
                });
                
                select.addEventListener('change', () => {
                    if (input && select.value) {
                        input.value = select.value;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                });
            });
        } catch (error) {
            console.error('Failed to load translation keys:', error);
            selects.forEach(select => {
                QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.errors.loadKeys'));
            });
        }
    }
    
    // Sync variable inputs to hidden data field
    function setupDataFieldSync() {
        const dataField = form.querySelector('[name="data"]');
        if (!dataField) return;
        
        // Only the param slots are sent: the command refuses a text slot (textKey_not_editable).
        const varInputs = Array.from(document.querySelectorAll('[data-var-input]'))
            .filter(inp => inp.closest('.admin-data-row')?.dataset.varType === 'param');
        
        // Initial sync
        const data = {};
        varInputs.forEach(inp => {
            const varName = inp.dataset.varInput;
            const value = inp.value.trim();
            if (value) {
                data[varName] = value;
            }
        });
        dataField.value = Object.keys(data).length > 0 ? JSON.stringify(data, null, 2) : '';
        
        // Listen for changes
        varInputs.forEach(input => {
            input.addEventListener('input', () => {
                const data = {};
                varInputs.forEach(inp => {
                    const varName = inp.dataset.varInput;
                    const value = inp.value.trim();
                    if (value) {
                        data[varName] = value;
                    }
                });
                dataField.value = Object.keys(data).length > 0 ? JSON.stringify(data, null, 2) : '';
            });
        });
    }
    
    // Fetch current node data when a component node is selected
    async function loadCurrentNodeData(nodeId) {
        const type = typeSelect?.value;
        const name = nameSelect?.value;
        
        const componentName = getComponentNameFromNode(nodeId);
        if (!componentName) {
            return;
        }
        
        try {
            // Fetch the node to get current data
            const params = [type];
            if (type === 'page' || type === 'component') {
                params.push(name);
            }
            params.push(nodeId);
            
            const result = await QuickSiteAdmin.apiRequest('getStructure', 'GET', null, params);
            const currentData = result.data?.data?.node?.data || {};
            
            await buildDataFields(componentName, currentData);
        } catch (error) {
            console.error('Failed to load node data:', error);
            await buildDataFields(componentName, {});
        }
    }
    
    if (typeSelect && nameSelect) {
        typeSelect.addEventListener('change', async () => {
            const type = typeSelect.value;
            _setDisabled(nameSelect, false);
            _showNameField(nameSelect, type === 'page' || type === 'component');
            
            if (type === 'page') {
                await _populateArm(nameSelect, 'pages', [], QSPanelWords.t('commandForm.select.page'));
            } else if (type === 'component') {
                await _populateArm(nameSelect, 'components', [], QSPanelWords.t('commandForm.select.component'));
            } else {
                _placeholder(nameSelect, QSPanelWords.t('commandForm.select.notRequiredForType'));
                _setDisabled(nameSelect, true);
                await loadComponentNodes();
            }
            
            if (nodeIdSelect && (type === 'page' || type === 'component')) {
                _placeholder(nodeIdSelect, QSPanelWords.t('commandForm.select.nameFirst'));
                _setDisabled(nodeIdSelect, true);
            }
        });
        
        nameSelect.addEventListener('change', loadComponentNodes);
    }
    
    // When a component node is selected, load its current data and build fields
    if (nodeIdSelect) {
        nodeIdSelect.addEventListener('change', async () => {
            const nodeId = nodeIdSelect.value;
            if (nodeId) {
                await loadCurrentNodeData(nodeId);
            }
        });
    }
}

/**
 * Initialize language selection for getTranslation, validateTranslations and the
 * other read-only language commands.
 */
async function initLanguageSelectForm() {
    const form = document.getElementById('command-form');
    const langInput = form.querySelector('[name="lang"]');
    
    if (langInput && langInput.tagName !== 'SELECT') {
        // Convert to select
        const langSelect = document.createElement('select');
        langSelect.name = 'lang';
        langSelect.className = 'admin-select';
        langSelect.required = langInput.required;
        
        if (langInput.dataset.urlParam !== undefined) {
            langSelect.dataset.urlParam = '';
        }
        
        langInput.replaceWith(langSelect);
        
        await QuickSiteAdmin.populateSelect(langSelect, 'languages', [], QSPanelWords.t('commandForm.select.language'));

        // No refresh-after-success listener: every command that reaches this form
        // is read-only, so the language list cannot go stale under it. The one
        // command here that DID delete a language takes `code` rather than
        // `lang`, so it renders a different form entirely.
    }
}

/**
 * Initialize createAlias form with type and target selects
 */
async function initCreateAliasForm() {
    const form = document.getElementById('command-form');
    
    // Convert type input to select
    const typeInput = form.querySelector('[name="type"]');
    if (typeInput && typeInput.tagName !== 'SELECT') {
        const typeSelect = document.createElement('select');
        typeSelect.name = 'type';
        typeSelect.className = 'admin-select';
        
        if (typeInput.dataset.urlParam !== undefined) {
            typeSelect.dataset.urlParam = '';
        }
        
        typeInput.replaceWith(typeSelect);
        
        await QuickSiteAdmin.populateSelect(typeSelect, 'alias-types', [], QSPanelWords.t('commandForm.select.aliasType'));
    }
    
    // Convert target input to select with routes
    const targetInput = form.querySelector('[name="target"]');
    if (targetInput && targetInput.tagName !== 'SELECT') {
        const targetSelect = document.createElement('select');
        targetSelect.name = 'target';
        targetSelect.className = 'admin-select';
        targetSelect.required = targetInput.required;
        
        if (targetInput.dataset.urlParam !== undefined) {
            targetSelect.dataset.urlParam = '';
        }
        
        targetInput.replaceWith(targetSelect);
        
        // Fetch routes and format with leading slash
        const routesData = await QuickSiteAdmin.fetchHelperData('routes', []);
        QSDom.setSelectPlaceholder(targetSelect, QSPanelWords.t('commandForm.select.targetRoute'));
        routesData.forEach(route => {
            const option = document.createElement('option');
            option.value = '/' + route.value; // Add leading slash for target
            option.textContent = '/' + route.label;
            targetSelect.appendChild(option);
        });
    }
}

/**
 * Initialize deleteAlias form with alias select
 */
async function initDeleteAliasForm() {
    const form = document.getElementById('command-form');
    const aliasInput = form.querySelector('[name="alias"]');
    
    if (aliasInput && aliasInput.tagName !== 'SELECT') {
        const aliasSelect = document.createElement('select');
        aliasSelect.name = 'alias';
        aliasSelect.className = 'admin-select';
        aliasSelect.required = aliasInput.required;
        
        if (aliasInput.dataset.urlParam !== undefined) {
            aliasSelect.dataset.urlParam = '';
        }
        
        aliasInput.replaceWith(aliasSelect);
        
        await QuickSiteAdmin.populateSelect(aliasSelect, 'aliases', [], QSPanelWords.t('commandForm.select.aliasDelete'));
        
        // Listen for successful deletion to refresh the select
        form.addEventListener('command-success', async (e) => {
            if (e.detail.command === 'deleteAlias') {
                // Refresh the select after successful deletion
                await QuickSiteAdmin.populateSelect(aliasSelect, 'aliases', [], QSPanelWords.t('commandForm.select.aliasDelete'));
                // Reset to default option
                aliasSelect.selectedIndex = 0;
            }
        });
    }
}

/**
 * Initialize setTranslationKeys form with language select and key selector helper
 */
async function initSetTranslationKeysForm() {
    const form = document.getElementById('command-form');
    const langInput = form.querySelector('[name="language"]');
    const translationsTextarea = form.querySelector('[name="translations"]');
    
    // Convert language to select if needed
    if (langInput && langInput.tagName !== 'SELECT') {
        const langSelect = document.createElement('select');
        langSelect.name = 'language';
        langSelect.className = 'admin-select';
        langSelect.required = langInput.required;
        
        if (langInput.dataset.urlParam !== undefined) {
            langSelect.dataset.urlParam = '';
        }
        
        langInput.replaceWith(langSelect);
        
        await QuickSiteAdmin.populateSelect(langSelect, 'languages', [], QSPanelWords.t('commandForm.select.language'));
        
        // Add key selector helper above the translations textarea
        if (translationsTextarea) {
            const keySelector = QSDom.el('select', {
                id: 'key-selector', class: 'admin-select', style: 'flex: 1;', size: '8'
            });
            QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.select.languageFirst'),
                { disabled: true });
            // A textarea, not a single-line input: a translation value can be a
            // paragraph, and the author needs to see what they are editing. It is
            // resizable VERTICALLY only — a horizontal drag would widen this
            // column and squeeze the key list beside it, which is the problem
            // this layout had when the current value was printed as a hint.
            const valueInput = QSDom.el('textarea', {
                id: 'value-input', class: 'admin-textarea', rows: '3',
                placeholder: QSPanelWords.t('commandForm.setTranslationKeys.valuePlaceholder'),
                style: 'resize: vertical;'
            });
            const addBtn = _renderButton('add-translation-btn', 'admin-btn',
                QSPanelWords.t('commandForm.setTranslationKeys.addTranslation'));
            const clearBtn = _renderButton('clear-translations-btn', 'admin-btn admin-btn--outline',
                QSPanelWords.t('common.clearAll'), QSPanelWords.t('commandForm.setTranslationKeys.clearAllTitle'));

            const helperDiv = QSDom.el('div', {}, [
                _renderLabel(QSPanelWords.t('commandForm.setTranslationKeys.title')),
                QSDom.el('div', {
                    style: 'display: flex; gap: var(--space-sm); margin-bottom: var(--space-sm);'
                }, [
                    keySelector,
                    // Fixed width, flex:none — nothing in this column can grow and
                    // steal space from the key list, whatever a value contains.
                    QSDom.el('div', {
                        style: 'display: flex; flex-direction: column; gap: var(--space-xs); '
                             + 'width: 220px; flex: none;'
                    }, [valueInput, addBtn, clearBtn])
                ]),
                _renderHint([QSPanelWords.t('commandForm.setTranslationKeys.legend')])
            ]);
            translationsTextarea.parentNode.insertBefore(helperDiv, translationsTextarea);

            // Store current translations data for showing current values
            let currentTranslations = {};
            
            // Load keys when language changes
            langSelect.addEventListener('change', async () => {
                const lang = langSelect.value;
                if (lang) {
                    try {
                        // Fetch grouped keys (used/unused/unset)
                        const data = await QuickSiteAdmin.fetchHelperData('translation-keys-grouped', [lang]);
                        QSDom.clear(keySelector);
                        
                        // Add unset keys first (most important - needs translation)
                        if (data.unset && data.unset.length > 0) {
                            const unsetGroup = document.createElement('optgroup');
                            unsetGroup.label = QSPanelWords.t('commandForm.keyGroup.unset', { count: data.unset.length });
                            data.unset.forEach(opt => {
                                const option = document.createElement('option');
                                option.value = opt.value;
                                option.textContent = opt.label;
                                option.dataset.isUnset = 'true';
                                unsetGroup.appendChild(option);
                            });
                            keySelector.appendChild(unsetGroup);
                        }
                        
                        // Add used keys
                        if (data.used && data.used.length > 0) {
                            const usedGroup = document.createElement('optgroup');
                            usedGroup.label = QSPanelWords.t('commandForm.keyGroup.used', { count: data.used.length });
                            data.used.forEach(opt => {
                                const option = document.createElement('option');
                                option.value = opt.value;
                                option.textContent = opt.label;
                                usedGroup.appendChild(option);
                            });
                            keySelector.appendChild(usedGroup);
                        }
                        
                        // Add unused keys
                        if (data.unused && data.unused.length > 0) {
                            const unusedGroup = document.createElement('optgroup');
                            unusedGroup.label = QSPanelWords.t('commandForm.keyGroup.unused', { count: data.unused.length });
                            data.unused.forEach(opt => {
                                const option = document.createElement('option');
                                option.value = opt.value;
                                option.textContent = opt.label;
                                unusedGroup.appendChild(option);
                            });
                            keySelector.appendChild(unusedGroup);
                        }
                        
                        // Also fetch full translations for current value display
                        const fullData = await QuickSiteAdmin.fetchHelperData('translation-full', [lang]);
                        currentTranslations = fullData || {};
                    } catch (error) {
                        QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.errors.loadKeys'), { disabled: true });
                    }
                } else {
                    QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.select.languageFirst'), { disabled: true });
                    currentTranslations = {};
                }
                valueInput.value = '';
            });

            // Selecting a key seeds the value box with what is stored, so an edit
            // starts from what is there — the same affordance the Variable
            // Selector on setRootVariables gives. The box IS the display of the
            // current value; there is no separate readout to keep in step.
            // An UNSET key seeds nothing: there is no current value to edit, and
            // pre-filling one would invite saving a value the author never typed.
            // The key list already marks those keys, so nothing is lost by it.
            keySelector.addEventListener('change', () => {
                const key = keySelector.value;
                const isUnset = keySelector.selectedOptions[0]?.dataset.isUnset === 'true';
                const value = (key && !isUnset) ? getNestedValue(currentTranslations, key) : undefined;
                valueInput.value = value !== undefined ? value : '';
            });
            
            // Add translation button
            addBtn.addEventListener('click', () => {
                const key = keySelector.value;
                const value = valueInput.value;
                
                if (!key) {
                    QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.selectKey'), 'warning');
                    return;
                }
                if (!value) {
                    QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.enterValue'), 'warning');
                    return;
                }
                
                // Parse current translations object
                let translations = {};
                try {
                    translations = JSON.parse(translationsTextarea.value || '{}');
                } catch {
                    translations = {};
                }
                
                // Convert dot notation to nested object and merge
                setNestedValue(translations, key, value);
                
                // Update textarea
                translationsTextarea.value = JSON.stringify(translations, null, 2);
                
                // Clear inputs
                valueInput.value = '';
                
                QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.addedKey', { key: key }), 'success');
            });
            
            // Clear button
            clearBtn.addEventListener('click', () => {
                translationsTextarea.value = '';
            });
            
            // Helper function to refresh key selector
            async function refreshKeySelector() {
                const lang = langSelect.value;
                if (!lang) return;
                
                try {
                    const data = await QuickSiteAdmin.fetchHelperData('translation-keys-grouped', [lang]);
                    QSDom.clear(keySelector);
                    
                    // Add unset keys first
                    if (data.unset && data.unset.length > 0) {
                        const unsetGroup = document.createElement('optgroup');
                        unsetGroup.label = QSPanelWords.t('commandForm.keyGroup.unset', { count: data.unset.length });
                        data.unset.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt.value;
                            option.textContent = opt.label;
                            option.dataset.isUnset = 'true';
                            unsetGroup.appendChild(option);
                        });
                        keySelector.appendChild(unsetGroup);
                    }
                    
                    // Add used keys
                    if (data.used && data.used.length > 0) {
                        const usedGroup = document.createElement('optgroup');
                        usedGroup.label = QSPanelWords.t('commandForm.keyGroup.used', { count: data.used.length });
                        data.used.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt.value;
                            option.textContent = opt.label;
                            usedGroup.appendChild(option);
                        });
                        keySelector.appendChild(usedGroup);
                    }
                    
                    // Add unused keys
                    if (data.unused && data.unused.length > 0) {
                        const unusedGroup = document.createElement('optgroup');
                        unusedGroup.label = QSPanelWords.t('commandForm.keyGroup.unused', { count: data.unused.length });
                        data.unused.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt.value;
                            option.textContent = opt.label;
                            unusedGroup.appendChild(option);
                        });
                        keySelector.appendChild(unusedGroup);
                    }
                    
                    // Refresh full translations too
                    const fullData = await QuickSiteAdmin.fetchHelperData('translation-full', [lang]);
                    currentTranslations = fullData || {};
                } catch (error) {
                    console.error('Error refreshing keys:', error);
                }
            }
            
            // Refresh selector after successful command
            form.addEventListener('command-success', async (e) => {
                if (e.detail.command === 'setTranslationKeys') {
                    await refreshKeySelector();
                    // Clear the textarea for next input
                    translationsTextarea.value = '';
                    valueInput.value = '';
                }
            });
        }
    }
}

/**
 * Get nested value from object using dot notation
 */
function getNestedValue(obj, path) {
    return path.split('.').reduce((current, key) => 
        current && current[key] !== undefined ? current[key] : undefined, obj);
}

/**
 * Set nested value in object using dot notation
 */
function setNestedValue(obj, path, value) {
    const keys = path.split('.');
    let current = obj;
    
    for (let i = 0; i < keys.length - 1; i++) {
        const key = keys[i];
        if (!(key in current) || typeof current[key] !== 'object') {
            current[key] = {};
        }
        current = current[key];
    }
    
    current[keys[keys.length - 1]] = value;
}

/**
 * Initialize deleteTranslationKeys form with key selector helper
 */
async function initDeleteTranslationKeysForm() {
    const form = document.getElementById('command-form');
    const langInput = form.querySelector('[name="language"]');
    const keysTextarea = form.querySelector('[name="keys"]');
    
    // Convert language to select if needed
    if (langInput && langInput.tagName !== 'SELECT') {
        const langSelect = document.createElement('select');
        langSelect.name = 'language';
        langSelect.className = 'admin-select';
        langSelect.required = langInput.required;
        
        if (langInput.dataset.urlParam !== undefined) {
            langSelect.dataset.urlParam = '';
        }
        
        langInput.replaceWith(langSelect);
        
        await QuickSiteAdmin.populateSelect(langSelect, 'languages', [], QSPanelWords.t('commandForm.select.language'));
        
        // Add key selector helper above the keys textarea
        if (keysTextarea) {
            const keySelector = QSDom.el('select', {
                id: 'key-selector', class: 'admin-select', style: 'flex: 1;',
                multiple: 'multiple', size: '8'
            });
            QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.select.languageFirst'),
                { disabled: true });
            const addSelectedBtn = _renderButton('add-selected-btn', 'admin-btn',
                QSPanelWords.t('commandForm.deleteTranslationKeys.addSelected'));
            const addAllUnusedBtn = _renderButton('add-all-unused-btn', 'admin-btn admin-btn--outline',
                QSPanelWords.t('commandForm.deleteTranslationKeys.addAllUnused'),
                QSPanelWords.t('commandForm.deleteTranslationKeys.addAllUnusedTitle'));
            const clearKeysBtn = _renderButton('clear-keys-btn', 'admin-btn admin-btn--outline',
                QSPanelWords.t('commandForm.deleteTranslationKeys.clearList'),
                QSPanelWords.t('commandForm.deleteTranslationKeys.clearListTitle'));

            const helperDiv = QSDom.el('div', {}, [
                _renderLabel(QSPanelWords.t('commandForm.deleteTranslationKeys.title')),
                QSDom.el('div', {
                    style: 'display: flex; gap: var(--space-sm); margin-bottom: var(--space-sm);'
                }, [
                    keySelector,
                    QSDom.el('div', {
                        style: 'display: flex; flex-direction: column; gap: var(--space-xs);'
                    }, [addSelectedBtn, addAllUnusedBtn, clearKeysBtn])
                ]),
                _renderHint([QSPanelWords.t('commandForm.deleteTranslationKeys.hint')])
            ]);
            keysTextarea.parentNode.insertBefore(helperDiv, keysTextarea);

            // Store unused keys for bulk add
            let unusedKeys = [];
            
            // Load keys when language changes
            langSelect.addEventListener('change', async () => {
                const lang = langSelect.value;
                if (lang) {
                    // Fetch grouped keys (used/unused)
                    QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('common.loading'), { disabled: true });
                    try {
                        const data = await QuickSiteAdmin.fetchHelperData('translation-keys-grouped', [lang]);
                        QSDom.clear(keySelector);
                        
                        // Store unused keys for bulk add
                        unusedKeys = (data.unused || []).map(k => k.value);
                        
                        // Add Used keys optgroup
                        if (data.used && data.used.length > 0) {
                            const usedGroup = document.createElement('optgroup');
                            usedGroup.label = QSPanelWords.t('commandForm.keyGroup.used', { count: data.used.length });
                            data.used.forEach(opt => {
                                const option = document.createElement('option');
                                option.value = opt.value;
                                option.textContent = opt.label;
                                usedGroup.appendChild(option);
                            });
                            keySelector.appendChild(usedGroup);
                        }
                        
                        // Add Unused keys optgroup
                        if (data.unused && data.unused.length > 0) {
                            const unusedGroup = document.createElement('optgroup');
                            unusedGroup.label = QSPanelWords.t('commandForm.keyGroup.unused', { count: data.unused.length });
                            data.unused.forEach(opt => {
                                const option = document.createElement('option');
                                option.value = opt.value;
                                option.textContent = opt.label;
                                unusedGroup.appendChild(option);
                            });
                            keySelector.appendChild(unusedGroup);
                        }
                        
                        if (!data.used?.length && !data.unused?.length) {
                            QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.empty.noKeys'), { disabled: true });
                        }
                    } catch (error) {
                        QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.errors.loadKeys'), { disabled: true });
                    }
                } else {
                    QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.select.languageFirst'), { disabled: true });
                    unusedKeys = [];
                }
            });
            
            // Add selected keys button handler
            addSelectedBtn.addEventListener('click', () => {
                const selectedOptions = Array.from(keySelector.selectedOptions);
                if (selectedOptions.length === 0) return;
                
                // Parse current keys
                let currentKeys = [];
                try {
                    currentKeys = JSON.parse(keysTextarea.value || '[]');
                } catch {
                    currentKeys = [];
                }
                
                // Add selected keys
                selectedOptions.forEach(opt => {
                    if (opt.value && !currentKeys.includes(opt.value)) {
                        currentKeys.push(opt.value);
                    }
                });
                
                keysTextarea.value = JSON.stringify(currentKeys, null, 2);
            });
            
            // Add all unused keys button handler
            addAllUnusedBtn.addEventListener('click', () => {
                if (unusedKeys.length === 0) {
                    QuickSiteAdmin.showToast(QSPanelWords.t('commandForm.toast.noUnusedKeys'), 'warning');
                    return;
                }
                
                // Parse current keys
                let currentKeys = [];
                try {
                    currentKeys = JSON.parse(keysTextarea.value || '[]');
                } catch {
                    currentKeys = [];
                }
                
                // Add all unused keys
                unusedKeys.forEach(key => {
                    if (!currentKeys.includes(key)) {
                        currentKeys.push(key);
                    }
                });
                
                keysTextarea.value = JSON.stringify(currentKeys, null, 2);
                QuickSiteAdmin.showToast(QSPanelWords.count('commandForm.toast.addedUnusedKeysCount', unusedKeys.length), 'success');
            });
            
            // Clear keys button handler
            clearKeysBtn.addEventListener('click', () => {
                keysTextarea.value = '';
            });
            
            // Helper function to refresh key selector
            async function refreshKeySelector() {
                const lang = langSelect.value;
                if (!lang) return;
                
                QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.status.refreshing'), { disabled: true });
                try {
                    const data = await QuickSiteAdmin.fetchHelperData('translation-keys-grouped', [lang]);
                    QSDom.clear(keySelector);
                    
                    // Store unused keys for bulk add
                    unusedKeys = (data.unused || []).map(k => k.value);
                    
                    // Add Used keys optgroup
                    if (data.used && data.used.length > 0) {
                        const usedGroup = document.createElement('optgroup');
                        usedGroup.label = QSPanelWords.t('commandForm.keyGroup.used', { count: data.used.length });
                        data.used.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt.value;
                            option.textContent = opt.label;
                            usedGroup.appendChild(option);
                        });
                        keySelector.appendChild(usedGroup);
                    }
                    
                    // Add Unused keys optgroup
                    if (data.unused && data.unused.length > 0) {
                        const unusedGroup = document.createElement('optgroup');
                        unusedGroup.label = QSPanelWords.t('commandForm.keyGroup.unused', { count: data.unused.length });
                        data.unused.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt.value;
                            option.textContent = opt.label;
                            unusedGroup.appendChild(option);
                        });
                        keySelector.appendChild(unusedGroup);
                    }
                    
                    if (!data.used?.length && !data.unused?.length) {
                        QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.empty.noKeys'), { disabled: true });
                    }
                } catch (error) {
                    QSDom.setSelectPlaceholder(keySelector, QSPanelWords.t('commandForm.errors.refreshKeys'), { disabled: true });
                }
            }
            
            // Refresh selector after successful deletion
            form.addEventListener('command-success', async (e) => {
                if (e.detail.command === 'deleteTranslationKeys') {
                    await refreshKeySelector();
                    // Clear the textarea
                    keysTextarea.value = '';
                }
            });
        }
    }
}

function renderCommandForm(doc) {
    const form = document.getElementById('command-form');
    const paramsContainer = document.getElementById('command-params');
    const descriptionEl = document.getElementById('command-description');
    const methodBadge = document.getElementById('method-badge');
    
    // Set description
    descriptionEl.textContent = doc.description || '';
    
    // Set method badge
    const method = doc.method || 'GET';
    methodBadge.textContent = method;
    methodBadge.className = 'badge badge--' + method.toLowerCase();
    form.dataset.method = method;

    // Commands that answer BYTES rather than a JSON envelope (downloadBuild,
    // downloadExport) are declared as such in help.php with the code 'binary'.
    // The executor reads this flag and saves the response as a file instead of
    // parsing it — without it the page reads a ZIP as text, fails to parse it,
    // and prints megabytes of mangled binary into the response panel.
    // Driven by the spec, not by a list of command names, so declaring a new
    // streaming command in help.php is all that is needed.
    if (doc.success_response && doc.success_response.code === 'binary') {
        form.dataset.binaryResponse = '1';
    } else {
        delete form.dataset.binaryResponse;
    }

    // Destructive commands get an "are you sure" before they run. The panel
    // already has this command's help doc in hand, so the flag rides across on
    // the form exactly as binaryResponse above does — admin.js reads it in
    // isDestructiveCommand() and there is no second help fetch.
    //
    // The flag names only what a command's NAME does not already reveal
    // (transferOwnership, restoreBackup, setOAuthCredentials …); the
    // gate falls back to a delete/remove/clear/reset/purge naming convention,
    // so an obvious deleteFoo is covered whether or not anyone flagged it.
    if (doc.destructive === true) {
        form.dataset.destructive = '1';
    } else {
        delete form.dataset.destructive;
    }

    // The two commands this surface documents but does not run. The flag rides
    // on the form exactly as destructive and binaryResponse do above, and
    // admin.js reads it in handleCommandSubmit — so a form submitted by any
    // route (Enter in a text field included) lands in the same refusal as the
    // disabled button.
    const notExecutableKey = consoleRefusalKey(COMMAND_NAME);
    const submitBtn = document.getElementById('submit-btn');
    if (notExecutableKey) {
        form.dataset.notExecutable = '1';
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.title = QSPanelWords.t(notExecutableKey);
        }
    } else {
        delete form.dataset.notExecutable;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.removeAttribute('title');
        }
    }

    // Generate form fields
    const params = doc.parameters || {};
    const paramKeys = Object.keys(params);

    QSDom.clear(paramsContainer);

    if (notExecutableKey) {
        paramsContainer.appendChild(_renderNotExecutableNotice(notExecutableKey));
    }

    if (paramKeys.length === 0) {
        paramsContainer.appendChild(
            QSDom.el('div', { class: 'admin-empty', style: 'padding: var(--space-md);' }, [
                QSDom.el('p', { text: QSPanelWords.t('commands.noParameters') })
            ]));
        return;
    }

    // Separate required, required in some cases and optional. help marks a parameter only some
    // requests need 'conditional', its description saying when: it is listed apart and the form
    // does not require it, or every request would have to send it.
    const required = paramKeys.filter(k => params[k].required === true);
    const conditional = paramKeys.filter(k => params[k].required === 'conditional');
    const optional = paramKeys.filter(k => params[k].required !== true && params[k].required !== 'conditional');

    if (required.length > 0) {
        paramsContainer.appendChild(QSDom.el('h4', {
            class: 'admin-form-section-title', text: QSPanelWords.t('commands.requiredParams')
        }));
        required.forEach(key => {
            paramsContainer.appendChild(renderFormField(key, params[key], true));
        });
    }

    if (conditional.length > 0) {
        paramsContainer.appendChild(QSDom.el('h4', {
            class: 'admin-form-section-title',
            style: 'margin-top: var(--space-lg);',
            text: QSPanelWords.t('commands.conditionalParams')
        }));
        conditional.forEach(key => {
            paramsContainer.appendChild(renderFormField(key, params[key], false));
        });
    }

    if (optional.length > 0) {
        paramsContainer.appendChild(QSDom.el('h4', {
            class: 'admin-form-section-title',
            style: 'margin-top: var(--space-lg);',
            text: QSPanelWords.t('commands.optionalParams')
        }));
        optional.forEach(key => {
            paramsContainer.appendChild(renderFormField(key, params[key], false));
        });
    }
}

/**
 * Build ONE parameter's form group, as an element.
 *
 * Every value that reaches the DOM here — the parameter name, its example,
 * its description, its validation string — comes from help.php's spec through
 * the API. They are set as properties and text nodes, so the escaping that the
 * old string build depended on is no longer load-bearing.
 *
 * @param {string} rawName   the spec's key, possibly '{name}' or '{name?}'
 * @param {Object} param     the spec entry
 * @param {boolean} required
 * @returns {HTMLDivElement} ONE .admin-form-group
 */
function renderFormField(rawName, param, required) {
    const type = param.type || 'string';
    const uiType = param.ui_type || null; // Custom UI type for special inputs
    const description = param.description || '';
    // An example that offers alternatives cannot be typed as it stands, so it is never
    // the placeholder: the field shows it as a hint instead (below the description).
    const offersAlternatives = _exampleOffersAlternatives(param.example);
    const example = offersAlternatives ? '' : (param.example || '');
    const validation = param.validation || '';

    // Detect URL parameters from curly braces in name (e.g., {lang}, {type}, {name?})
    const isUrlParam = rawName.startsWith('{') && rawName.endsWith('}');
    // Strip {} and optional ? marker: {name?} -> name
    let name = rawName;
    if (isUrlParam) {
        name = rawName.slice(1, -1); // Remove { and }
        if (name.endsWith('?')) {
            name = name.slice(0, -1); // Remove trailing ?
        }
    }
    const displayName = isUrlParam
        ? QSPanelWords.t('commandForm.field.urlSegment', { name: name })
        : name;

    const inputId = 'param-' + name;

    /** The attributes every field input shares. */
    function _fieldProps(extra) {
        const props = Object.assign({ name: name, id: inputId }, extra || {});
        if (required) props.required = 'required';
        if (isUrlParam) props['data-url-param'] = '';
        return props;
    }

    /** A two-digit 00..max option list, used by the hour and minute pickers. */
    function _renderTwoDigitSelect(id, dataAttr, count) {
        const props = { id: id, class: 'admin-select' };
        props[dataAttr] = inputId;
        const select = QSDom.el('select', props);
        for (let i = 0; i < count; i++) {
            const label = String(i).padStart(2, '0');
            const option = QSDom.el('option', { value: label, text: label });
            if (i === 0) option.selected = true;
            select.appendChild(option);
        }
        return select;
    }

    /** One of the two eye icons on the password toggle. */
    function _renderEye(marker, paths, hidden) {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute(marker, '');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', '20');
        svg.setAttribute('height', '20');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        if (hidden) svg.setAttribute('style', 'display: none;');
        paths.forEach(spec => {
            const shape = document.createElementNS(ns, spec.tag);
            Object.keys(spec.attrs).forEach(k => shape.setAttribute(k, spec.attrs[k]));
            svg.appendChild(shape);
        });
        return svg;
    }

    let inputArea = null;

    // Handle special UI types first
    if (uiType === 'datetime' || uiType === 'date') {
        const includeTime = (uiType === 'datetime');
        const today = new Date().toISOString().split('T')[0];
        const defaultExample = example || today;

        // Empty until someone picks: a date shown beforehand could not be picked, as choosing
        // the value an input already holds fires no change.
        const dateProps = { type: 'date', id: inputId + '-date', class: 'admin-input' };
        dateProps['data-datetime-date'] = inputId;

        const selectors = [
            QSDom.el('div', { class: 'admin-form-group admin-form-group--inline' }, [
                _renderLabel(QSPanelWords.t('commandForm.field.date'), 'admin-label'),
                QSDom.el('input', dateProps)
            ])
        ];
        if (includeTime) {
            selectors.push(QSDom.el('div', { class: 'admin-form-group admin-form-group--inline' }, [
                _renderLabel(QSPanelWords.t('commandForm.field.hour'), 'admin-label'),
                _renderTwoDigitSelect(inputId + '-hour', 'data-datetime-hour', 24)
            ]));
            selectors.push(QSDom.el('div', { class: 'admin-form-group admin-form-group--inline' }, [
                _renderLabel(QSPanelWords.t('commandForm.field.minute'), 'admin-label'),
                _renderTwoDigitSelect(inputId + '-min', 'data-datetime-min', 60)
            ]));
        }
        inputArea = QSDom.el('div', { class: 'admin-datetime-picker', 'data-target': inputId }, [
            // A change in any of them bubbles here: one listener fills the field.
            QSDom.el('div', {
                onchange: () => _fillFromPicker(inputId, includeTime)
            }, selectors),
            QSDom.el('div', { class: 'admin-form-group', style: 'margin-top: var(--space-sm);' }, [
                _renderLabel(QSPanelWords.t('commandForm.field.orEnterManually'), 'admin-label'),
                QSDom.el('input', _fieldProps({
                    type: 'text', class: 'admin-input', placeholder: String(defaultExample)
                }))
            ])
        ]);

    // Explicit ui_type overrides type heuristics
    } else if (uiType === 'textarea') {
        inputArea = QSDom.el('textarea', _fieldProps({
            class: 'admin-textarea', rows: '4', placeholder: String(example || '')
        }));
    } else if (uiType === 'text') {
        inputArea = QSDom.el('input', _fieldProps({
            type: 'text', class: 'admin-input', placeholder: String(example || '')
        }));
    } else if (uiType === 'password') {
        // Masked input + visibility toggle (login/register params declare
        // ui_type 'password' in help.php).
        const toggle = QSDom.el('button', {
            type: 'button',
            'aria-label': QSPanelWords.t('commandForm.field.showPassword'),
            title: QSPanelWords.t('commandForm.field.showPassword'),
            'data-password-toggle': inputId,
            style: 'position: absolute; top: 50%; right: 0.5rem; transform: translateY(-50%); '
                 + 'background: none; border: none; padding: 0.25rem; cursor: pointer; '
                 + 'color: inherit; opacity: 0.65; line-height: 0;'
        }, [
            _renderEye('data-eye', [
                { tag: 'path', attrs: { d: 'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z' } },
                { tag: 'circle', attrs: { cx: '12', cy: '12', r: '3' } }
            ], false),
            _renderEye('data-eye-off', [
                { tag: 'path', attrs: { d: 'M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94' } },
                { tag: 'path', attrs: { d: 'M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19' } },
                { tag: 'path', attrs: { d: 'M14.12 14.12a3 3 0 1 1-4.24-4.24' } },
                { tag: 'line', attrs: { x1: '1', y1: '1', x2: '23', y2: '23' } }
            ], true)
        ]);
        inputArea = QSDom.el('div', { style: 'position: relative;' }, [
            QSDom.el('input', _fieldProps({
                type: 'password', class: 'admin-input',
                style: 'padding-right: 2.75rem;', autocomplete: 'new-password'
            })),
            toggle
        ]);
    } else if (uiType === 'checkbox') {
        inputArea = QSDom.el('label', {
            class: 'admin-checkbox',
            style: 'display:flex;align-items:center;gap:0.5rem;cursor:pointer;'
        }, [
            QSDom.el('input', (function () {
                const props = { type: 'checkbox', name: name, id: inputId, value: 'true' };
                if (isUrlParam) props['data-url-param'] = '';
                return props;
            })()),
            QSDom.el('span', { text: description })
        ]);
    } else {
        switch (_isJsonType(type) && type !== 'array' ? 'object' : type) {
            case 'boolean': {
                const select = QSDom.el('select', (function () {
                    const props = { name: name, id: inputId, class: 'admin-select' };
                    if (isUrlParam) props['data-url-param'] = '';
                    return props;
                })());
                QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.field.selectPlaceholder'));
                QuickSiteAdmin.appendOptionsToSelect(select, [
                    { value: 'true', label: 'true' },
                    { value: 'false', label: 'false' }
                ]);
                inputArea = select;
                break;
            }

            case 'file': {
                const props = { type: 'file', name: name, id: inputId, class: 'admin-input' };
                if (isUrlParam) props['data-url-param'] = '';
                inputArea = QSDom.el('input', props);
                break;
            }

            case 'array':
            case 'object': {
                // An example help.php writes as JSON text is shown as written; encoding
                // it again would fill the placeholder with quotes and backslashes.
                // The box starts EMPTY: a pre-filled [] or {} hid the example, and was
                // sent as a value the user never chose — an empty field is not sent.
                const placeholderValue = example
                    ? (typeof example === 'string' ? example : JSON.stringify(example, null, 2))
                    : (type === 'array' ? '[]' : '{}');
                const props = { name: name, id: inputId, class: 'admin-textarea', placeholder: placeholderValue };
                if (type !== 'array' && type !== 'object') props.rows = '6';
                props['data-json-editor'] = '';
                if (isUrlParam) props['data-url-param'] = '';
                inputArea = QSDom.el('textarea', props);
                break;
            }

            default: {
                // The values help lists for the parameter (`enum`) are the only ones the command takes: a dropdown of
                // exactly those, so a value cannot be mistyped. Blank first: an optional one left blank is not sent,
                // and a required one asks for a choice.
                if (Array.isArray(param.enum) && param.enum.length) {
                    const select = QSDom.el('select', _fieldProps({ class: 'admin-select' }));
                    QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.field.selectPlaceholder'));
                    QuickSiteAdmin.appendOptionsToSelect(select, param.enum.map(v => ({ value: String(v), label: String(v) })));
                    inputArea = select;
                    break;
                }

                // Check for select options in validation
                if (validation && validation.includes('|')) {
                    const options = validation.split(',')[0]?.split('|').map(o => o.trim()) || [];
                    if (options.length > 1) {
                        const select = QSDom.el('select', _fieldProps({ class: 'admin-select' }));
                        QSDom.setSelectPlaceholder(select, QSPanelWords.t('commandForm.field.selectPlaceholder'));
                        QuickSiteAdmin.appendOptionsToSelect(select,
                            options.map(opt => ({ value: opt, label: opt })));
                        inputArea = select;
                        break;
                    }
                }

                // Fields that should use textarea for better visibility
                const textareaFields = ['structure', 'content', 'data', 'json', 'value', 'keys', 'translations', 'variables', 'properties', 'rule', 'keyframes'];
                const nameLower = name.toLowerCase();
                const needsTextarea = textareaFields.some(f => nameLower.includes(f)) ||
                                      (example && typeof example === 'string' && (example.includes('{') || example.includes('[') || example.length > 50));

                // Fields that should have JSON editor
                const jsonEditorFields = ['structure', 'translations', 'keys', 'data', 'json', 'properties', 'variables'];
                const needsJsonEditor = jsonEditorFields.some(f => nameLower.includes(f));

                if (needsTextarea) {
                    const props = _fieldProps({
                        class: 'admin-textarea', rows: '6', placeholder: String(example || '')
                    });
                    if (needsJsonEditor) props['data-json-editor'] = '';
                    inputArea = QSDom.el('textarea', props);
                    break;
                }

                // Default text input
                inputArea = QSDom.el('input', _fieldProps({
                    type: 'text', class: 'admin-input', placeholder: String(example || '')
                }));
            }
        }
    }

    const group = QSDom.el('div', { class: 'admin-form-group' }, [
        QSDom.el('label', {
            class: 'admin-label' + (required ? ' admin-label--required' : ''),
            for: inputId
        }, [
            displayName + ' ',
            QSDom.el('span', { text: '(' + type + ')' })
        ]),
        inputArea,
        _renderHint([description])
    ]);

    if (offersAlternatives) {
        group.appendChild(_renderHint([
            QSDom.el('strong', { text: QSPanelWords.t('commandForm.field.examplesLabel') }),
            ' ' + param.example
        ]));
    }

    // What the command uses when the field is left empty, as help.php documents it.
    if (param.default !== undefined) {
        group.appendChild(_renderHint([
            QSDom.el('strong', { text: QSPanelWords.t('commandForm.field.defaultLabel') }),
            ' ' + _formatDefault(param.default)
        ]));
    }

    if (validation) {
        group.appendChild(_renderHint([
            QSDom.el('strong', { text: QSPanelWords.t('commandForm.field.validationLabel') }),
            ' ' + validation
        ]));
    }

    return group;
}

/**
 * A documented default as the form shows it: text as written, booleans and
 * numbers as their literal, anything structured as JSON.
 *
 * @param {*} value
 * @returns {string}
 */
function _formatDefault(value) {
    if (typeof value === 'string') return value;
    if (typeof value === 'boolean' || typeof value === 'number') return String(value);
    return JSON.stringify(value);
}

/**
 * Whether a documented example offers alternatives ("landing or app/dashboard")
 * instead of being one value a user can type as it stands: the word "or" standing
 * alone in it.
 *
 * @param {*} example
 * @returns {boolean}
 */
function _exampleOffersAlternatives(example) {
    return typeof example === 'string' && /(^|\s)or(\s|$)/.test(example);
}

/**
 * ui_type 'password' visibility toggle — DELEGATED click handler.
 * Delegation, not an inline onclick attribute: this whole file is IIFE-scoped,
 * so an attribute compiled in global scope cannot reach its functions. The
 * fields themselves are built and inserted after the page loads, which is why
 * the listener sits on `document` rather than on each button.
 */
document.addEventListener('click', function (e) {
    const btn = e.target.closest('[data-password-toggle]');
    if (!btn) return;
    const input = document.getElementById(btn.getAttribute('data-password-toggle'));
    if (!input) return;
    const reveal = input.type === 'password';
    input.type = reveal ? 'text' : 'password';
    const eye = btn.querySelector('[data-eye]');
    const eyeOff = btn.querySelector('[data-eye-off]');
    if (eye) eye.style.display = reveal ? 'none' : '';
    if (eyeOff) eyeOff.style.display = reveal ? '' : 'none';
    const label = QSPanelWords.t(reveal ? 'commandForm.field.hidePassword' : 'commandForm.field.showPassword');
    btn.setAttribute('aria-label', label);
    btn.setAttribute('title', label);
    input.focus();
});

function renderCommandDocs(doc) {
    const container = document.getElementById('command-docs');

    /** One titled block of the documentation panel. */
    function _renderDocSection(title, body) {
        return QSDom.el('div', {}, [
            QSDom.el('h4', { text: title }),
            body
        ]);
    }

    /** A preformatted code block. */
    function _renderCodeBlock(text) {
        return QSDom.el('div', { class: 'admin-code' }, [
            QSDom.el('pre', { text: text })
        ]);
    }

    const sections = [];

    // Notes
    if (doc.notes) {
        sections.push(_renderDocSection(QSPanelWords.t('commands.notes'),
            QSDom.el('p', { text: doc.notes })));
    }

    // Examples: every one the entry has, under whichever verb it names
    const examples = Object.keys(doc)
        .filter(key => key.startsWith('example') && typeof doc[key] === 'string')
        .map(key => doc[key]);
    if (examples.length > 0) {
        sections.push(_renderDocSection(QSPanelWords.t('commands.example'),
            QSDom.el('div', null, examples.map(text => _renderCodeBlock(text)))));
    }

    // Success Response
    if (doc.success_response) {
        sections.push(_renderDocSection(QSPanelWords.t('commands.successResponse'),
            _renderCodeBlock(JSON.stringify(doc.success_response, null, 2))));
    }

    // Error Responses
    if (doc.error_responses && Object.keys(doc.error_responses).length > 0) {
        const list = QSDom.el('ul', { class: 'admin-error-list' });
        Object.entries(doc.error_responses).forEach(([code, message]) => {
            list.appendChild(QSDom.el('li', null, [
                QSDom.el('code', { text: code }),
                ': ' + message
            ]));
        });
        sections.push(_renderDocSection(QSPanelWords.t('commands.errorResponses'), list));
    }

    QSDom.clear(container);
    if (sections.length === 0) {
        container.appendChild(QSDom.el('p', { text: QSPanelWords.t('commandForm.noDocumentation') }));
        return;
    }
    sections.forEach(section => container.appendChild(section));
}
    } // end init()
    
    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
