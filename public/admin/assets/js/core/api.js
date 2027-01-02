/**
 * QuickSite Admin - Core API Module
 * Handles all API communication, authentication, and token management.
 * 
 * @module core/api
 * @requires window.QUICKSITE_CONFIG (from layout.php)
 */

window.QuickSiteAPI = (function() {
    'use strict';

    // ============================================
    // Configuration
    // ============================================

    /**
     * Get configuration value
     * Falls back to data attributes on body element if QUICKSITE_CONFIG not available
     */
    const config = {
        get apiBase() {
            return window.QUICKSITE_CONFIG?.apiBase || 
                   document.body?.dataset?.apiBase || 
                   '/management';
        },
        get adminBase() {
            return window.QUICKSITE_CONFIG?.adminBase || 
                   document.body?.dataset?.adminBase || 
                   '/admin';
        },
        get baseUrl() {
            return window.QUICKSITE_CONFIG?.baseUrl || 
                   document.body?.dataset?.baseUrl || 
                   '';
        },
        get publicSpace() {
            return window.QUICKSITE_CONFIG?.publicSpace || 
                   document.body?.dataset?.publicSpace || 
                   '';
        }
    };

    // ============================================
    // Session token
    // ============================================
    // The panel's session is the user interface's: the browser holds its cookie
    // and the server holds everything else. The page is handed ONE value — the
    // token the user interface answered for it (QUICKSITE_CONFIG.token) — which
    // every request sends back as `Authorization: Bearer`. It is not a
    // credential on its own: the cookie is. Sending it is how a request proves
    // it came from something that could READ this page, which is what stops
    // another site driving the API through the visitor's browser.
    //
    // There is nothing to refresh and nothing to expire client-side. The
    // session ends when the person signs out, when it reaches one of its limits,
    // or when the account's sessions are all ended ("sign out everywhere") —
    // all of which surface as a 401 on the next call, which sends the person to
    // the sign-in page. Nothing of the session touches localStorage or
    // sessionStorage.

    // In-memory session token, seeded from the server-rendered page config.
    let currentToken = (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.token) || null;

    // Token-SOURCE seam: a deployment embedding QuickSite (e.g. a SaaS
    // platform) can plug its own async token provider here.
    let customTokenSource = null;

    /**
     * Get the current session token
     * @returns {string|null}
     */
    function getToken() {
        return currentToken ||
               (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.token) || null;
    }

    /**
     * Adopt a token: update this module + the page-embedded global, so that
     * whoever reads QUICKSITE_CONFIG.token stays valid.
     * @param {string} token
     */
    function applyToken(token) {
        currentToken = token;
        if (window.QUICKSITE_CONFIG) window.QUICKSITE_CONFIG.token = token;
    }

    /**
     * Seam — plug a custom token source (async function resolving to a token
     * string). Used by deployments whose auth lives outside QuickSite.
     * @param {(() => Promise<string|null>)|null} fn
     */
    function setTokenSource(fn) {
        customTokenSource = (typeof fn === 'function') ? fn : null;
    }

    // Single-flight: a burst of concurrent 401s collapses into ONE call to the
    // custom source. With no source there is nothing to obtain — the built-in
    // session either works or is over.
    let refreshInFlight = null;

    /**
     * Obtain a token from the custom source, when one is plugged in.
     * @returns {Promise<string|null>}
     */
    function refreshAccessToken() {
        if (!customTokenSource) return Promise.resolve(null);
        if (refreshInFlight) return refreshInFlight;
        refreshInFlight = (async () => {
            try {
                const token = await customTokenSource();
                if (token) { applyToken(token); return token; }
                return null;
            } catch {
                return null;
            } finally {
                refreshInFlight = null;
            }
        })();
        return refreshInFlight;
    }

    /**
     * Clear the in-memory token.
     */
    function clearToken() {
        currentToken = null;
        if (window.QUICKSITE_CONFIG) window.QUICKSITE_CONFIG.token = '';
    }

    /**
     * Check if user is authenticated
     * @returns {boolean} True if token exists
     */
    function isAuthenticated() {
        return !!getToken();
    }

    // ============================================
    // Project scope transport
    // ============================================
    // The server requires the '/management/p/<projectId>/<cmd>' marker for project-scoped
    // commands; global commands stay '/management/<cmd>'. This module decides which
    // is which and builds the path accordingly. The authoritative scope set and the
    // default project both come from the server (QUICKSITE_CONFIG, emitted from
    // categories.php + the project the panel edits) so client + server agree.

    // The project the client targets by default. Seeded from the server; a future
    // project picker can override it via setCurrentProject(). UX DEFAULT ONLY — the
    // server re-validates membership on every request, so this is never authz.
    let currentProject = (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.currentProject) || null;

    function getCurrentProject() {
        return currentProject;
    }

    function setCurrentProject(projectId) {
        currentProject = (projectId === undefined || projectId === '') ? null : projectId;
    }

    // Defensive mirror of categories.php scope==='global' — used ONLY if the page
    // failed to emit QUICKSITE_CONFIG.globalCommands. The emitted set is
    // authoritative. This copy must still name EVERY global command: one it
    // misses is treated as project-scoped, so it gets a project marker, or is
    // refused client-side when no project is selected.
    const FALLBACK_GLOBAL_COMMANDS = [
        'help',
        'listProjects', 'createProject', 'importProject', 'getLanguageList', 'listSiteTemplates',
        'listMyMemberships', 'listMyInvitations', 'listMyProposals', 'acceptInvitation',
        'declineInvitation', 'leaveProject', 'requestToJoin', 'withdrawRequest', 'dismissNotice'
    ];

    function globalCommandSet() {
        const emitted = window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.globalCommands;
        return (Array.isArray(emitted) && emitted.length > 0) ? emitted : FALLBACK_GLOBAL_COMMANDS;
    }

    // A command is project-scoped unless it is in the global set (mirrors the
    // server's 'scope' ?? 'project' default: unmapped/unknown => project-scoped).
    function isProjectScoped(command) {
        return !globalCommandSet().includes(command);
    }

    // Build the management path for a command (WITHOUT the /management prefix):
    // project-scoped commands get the 'p/<project>/' marker, globals don't.
    // `projectOverride` (optional) targets a SPECIFIC project for this one call
    // instead of the panel default — used by the dashboard, where a row's bin acts on
    // a project you own that may not be the edited one. The
    // server still re-authorizes the marker project on every request. Returns null
    // when a project-scoped command has no project — the caller surfaces a clean
    // error rather than firing '/management/p//<cmd>' (dispatcher reads command 'p' → 404).
    function buildCommandPath(command, projectOverride) {
        if (!isProjectScoped(command)) return command;
        const project = projectOverride || currentProject;
        if (!project) return null;
        return 'p/' + encodeURIComponent(project) + '/' + command;
    }

    // Shared client-side error for a project-scoped call with no project selected.
    function noProjectError() {
        return clientError('client.project_required', QSPanelWords.t('common.request.projectRequired'), 0);
    }

    // Every failure this module answers WITHOUT reaching the server carries the
    // reason under both keys a caller may read: `message`, as the server's own
    // envelope (ApiResponse) has it and as most callers read it
    // (`result.data.message`), and `error`, which the rest read. With one key
    // alone, a client-side refusal would print the other callers' generic
    // fallback ("… failed: Unknown error"), with no hint that the cause was, say,
    // a missing project.
    function clientError(code, text, status) {
        return {
            ok: false,
            status: status,
            data: {
                success: false,
                code: code,
                message: text,
                error: text
            }
        };
    }

    // The failure of a request nothing came back from. The browser says why in its own language and its own words, which
    // go to the console (logRequestError()): the page says it in the panel's.
    function noAnswer(code) {
        return clientError(code, QSPanelWords.t('common.request.network'), 0);
    }

    // A part that is one or two dots, between slashes or at either end, as written or encoded.
    const DOT_PART = /(?:^|[\\/])(?:\.|%2e){1,2}(?=[\\/?#]|$)/i;

    /**
     * The address a command is sent to, for everything here that sends one, or the refusal that answers
     * in its place: no project to send it for, or a value with a part of one or two dots. A browser takes
     * such a part out of an address before it sends the request, which would then name another command
     * than the one asked for, and checked.
     *
     * @param {string} command
     * @param {Array} urlParams - the parts after the command's name, encoded as they are sent
     * @param {string} [project] - the project it is sent for (else the panel's default)
     * @returns {{url: string}|{refusal: {ok: boolean, status: number, data: Object}}}
     */
    function commandAddress(command, urlParams, project) {
        const commandPath = buildCommandPath(command, project);
        if (commandPath === null) {
            return { refusal: noProjectError() };
        }
        const parts = urlParams.join('/');
        if (DOT_PART.test(parts)) {
            return { refusal: clientError('client.address_refused', QSPanelWords.t('common.request.addressRefused'), 0) };
        }
        return { url: `${config.apiBase}/${commandPath}` + (urlParams.length > 0 ? '/' + parts : '') };
    }

    // Read a response body WITHOUT assuming the server produced JSON.
    //
    // Not every answer to a QuickSite request comes from QuickSite. Anything in
    // front of PHP can reply on its own — an nginx `client_max_body_size`
    // refusal is an HTML 413 page emitted before PHP runs at all, and a proxy,
    // a WAF or a gateway timeout answers HTML the same way. `response.json()`
    // throws on all of them, and the caller's catch then reports a JSON parse
    // error where the user needed "your file is too large".
    //
    // The status code survives that, and it is the part that carries meaning, so
    // this returns an envelope shaped like ApiResponse's with a sentence derived
    // from the status. The upstream body is deliberately NOT used as the
    // message: it is an unbounded HTML document, and panel code interpolates
    // `data.message` into the DOM.
    //
    // A SUCCESSFUL response is passed through exactly as before (parsed JSON, or
    // the raw text under `message`, or null for an empty body) — the synthesis
    // below applies only when the status already says the request failed, so no
    // working call site changes shape. A caller that needs an answer tells a
    // null apart itself, as request() does.
    async function readResponseBody(response) {
        const text = await response.text();
        if (text) {
            try {
                return JSON.parse(text);
            } catch {
                if (response.ok) {
                    return { message: text };
                }
            }
        } else if (response.ok) {
            return null;
        }

        const sentence = nonJsonMessage(response.status);
        return {
            success: false,
            code: 'client.non_json_response',
            message: sentence,
            error: sentence,
            http_status: response.status
        };
    }

    // What to tell a user when the answer did not come from QuickSite. 413 is
    // the one worth naming precisely: on nginx it is the default 1 MB request
    // body limit, which is SMALLER than the upload size PHP accepts, so it is
    // the failure a deployer actually hits.
    //
    // ⚠ NAMES THE DIRECTIVE, NOT A PATH. This used to point at
    // `secure/deploy/nginx-vhosts.conf.example`, which is wrong on any install
    // whose secure folder was renamed — the same defect the engine avoids by
    // interpolating SECURE_FOLDER_NAME. That constant cannot reach this file
    // without publishing the folder name into every admin page's HTML via
    // QUICKSITE_CONFIG, which is a disclosure trade for one sentence. It is not
    // needed: the person who sees this message is whoever tried the upload, not
    // necessarily the operator, and `client_max_body_size` is the actionable
    // fact. Anyone with server access finds the shipped example by name.
    function nonJsonMessage(status) {
        if (status === 413) {
            return QSPanelWords.t('common.request.tooLarge');
        }
        if (status === 502 || status === 503 || status === 504) {
            return QSPanelWords.t('common.request.notResponding', { status: status });
        }
        if (status === 0) {
            return QSPanelWords.t('common.request.incomplete');
        }
        return QSPanelWords.t('common.request.unreadable', { status: status });
    }

    // No fence for the dashboard here. Every project.data command
    // (backup/restore/clone/export/deleteBackup/listBackups) is marker-contained
    // server-side (target bound to PROJECT_NAME, body mismatch → 400 project.mismatch)
    // and the dashboard targets each call with an explicit opts.project = the selected
    // project (marker == target). importProject is GLOBAL (create-from-archive,
    // caller = owner) so it needs no marker at all. deleteProject follows the same
    // pattern as the project.data commands.

    // ============================================
    // Core API Methods
    // ============================================

    // Commands return an envelope. An empty success, including 204, gives
    // the caller no answer to read and must never announce a completed change.
    function commandResult(response, result) {
        if (result === null) {
            return clientError('client.empty_response', nonJsonMessage(response.status), response.status);
        }
        return { ok: response.ok, status: response.status, data: result };
    }

    /**
     * @typedef {Object} ApiResponse
     * @property {boolean} ok - True if HTTP response was successful (2xx)
     * @property {number} status - HTTP status code (0 on network error)
     * @property {Object} data - Parsed JSON response body
     */

    let redirectingToLogin = false;

    // Firefox rejects every request still in flight when the page navigates
    // away, a reload included, with the same TypeError a real network failure
    // raises. beforeunload fires before that, so a failure soon after it is the
    // page leaving, not the network, and it gets no console error. The listener
    // is attached only while a request is out: a page with one in flight is kept
    // out of the back/forward cache anyway, and a page with none keeps its place
    // there. A navigation that does not happen after all (an attachment link,
    // "stay on this page") stops counting after LEAVING_MS.
    const LEAVING_MS = 10000;
    let leavingAt = 0;
    let requestsOut = 0;
    const noteLeaving = () => { leavingAt = Date.now(); };

    /** fetch(), watching for the page leaving while the request is out. */
    async function watchedFetch(url, options) {
        if (requestsOut++ === 0) {
            window.addEventListener('beforeunload', noteLeaving);
        }
        try {
            return await fetch(url, options);
        } finally {
            if (--requestsOut === 0) {
                window.removeEventListener('beforeunload', noteLeaving);
            }
        }
    }

    /** A failed request's console error, unless the page is leaving (see above). */
    function logRequestError(label, error) {
        if (Date.now() - leavingAt >= LEAVING_MS) {
            console.error(label, error);
        }
    }

    /**
     * Make an API request to the QuickSite management API
     * 
     * @param {string} command - API command/endpoint name (e.g., 'getStructure', 'listMedia')
     * @param {string} [method='GET'] - HTTP method (GET, POST, PUT, DELETE)
     * @param {Object|null} [data=null] - Request body data for POST/PUT
     * @param {Array} [urlParams=[]] - URL path parameters (e.g., ['page', 'home'])
     * @param {Object} [queryParams={}] - Query string parameters
     * @returns {Promise<{ok: boolean, data: Object, status: number}>} Response object
     * 
     * @example
     * // Simple GET
     * const result = await QuickSiteAPI.request('getStructure');
     * 
     * // GET with URL params: /management/getStructure/page/home/showIds
     * const result = await QuickSiteAPI.request('getStructure', 'GET', null, ['page', 'home', 'showIds']);
     * 
     * // POST with data
     * const result = await QuickSiteAPI.request('addRoute', 'POST', { route: '/about', page: 'about' });
     * 
     * // GET with query params: /management/getCommandHistory?limit=50&offset=0
     * const result = await QuickSiteAPI.request('getCommandHistory', 'GET', null, [], { limit: 50, offset: 0 });
     *
     * // Target a SPECIFIC project (the dashboard's bin on a row): opts.project sets the marker
     * const result = await QuickSiteAPI.request('deleteProject', 'DELETE', { confirm: true }, [], {}, false, { project: 'prj_x' });
     *
     * @param {Object} [opts] - { project?: string } marker override for this call; { origin?: string } a mark the
     *        answer's quicksite:command-answered event carries back (announceAnswer())
     */
    async function request(command, method = 'GET', data = null, urlParams = [], queryParams = {}, _isRetry = false, opts = {}) {
        const token = getToken();
        if (!token) {
            return clientError('client.no_token', QSPanelWords.t('common.request.noToken'), 401);
        }

        // Build URL — project-scoped commands carry the '/p/<projectId>/' marker;
        // opts.project targets a specific project for this call (else the panel default).
        const address = commandAddress(command, urlParams, opts.project);
        if (address.refusal) {
            return address.refusal;
        }
        let url = address.url;

        // Add query parameters
        if (Object.keys(queryParams).length > 0) {
            const searchParams = new URLSearchParams();
            // An object travels by the names it holds, name[key]=value: the command log reads those, and leaves a secret's value out.
            const put = (key, value) => {
                if (value === null || value === undefined) return;
                if (typeof value === 'object') Object.entries(value).forEach(([name, held]) => put(key + '[' + name + ']', held));
                else searchParams.append(key, value);
            };
            Object.entries(queryParams).forEach(([key, value]) => put(key, value));
            const queryString = searchParams.toString();
            if (queryString) {
                url += '?' + queryString;
            }
        }

        const options = {
            method: method,
            // The session cookie is the credential; the header proves this call
            // came from a page of that session. 'same-origin' is fetch's default
            // and is stated here because the request does not work without it.
            credentials: 'same-origin',
            headers: {
                'Authorization': `Bearer ${token}`,
                'Content-Type': 'application/json'
            }
        };

        if (data && method !== 'GET') {
            options.body = JSON.stringify(data);
        }

        try {
            const response = await watchedFetch(url, options);
            const result = await readResponseBody(response);

            noteWait(response, result);
            // What is left of the write rate, and its refusal in the panel's language
            noteWriteRate(response);
            localizeRefusal(result, response.status);

            const answer = commandResult(response, result);
            if (result === null) return answer;

            // A 401 means the session is over (signed out, past a limit, or
            // ended elsewhere): the person goes to the sign-in page. An embedding
            // platform that plugged its own token source gets one transparent
            // retry through it first.
            if (response.status === 401) {
                if (!_isRetry && customTokenSource) {
                    const fresh = await refreshAccessToken();
                    if (fresh) {
                        return request(command, method, data, urlParams, queryParams, true, opts);
                    }
                }
                if (!redirectingToLogin) {
                    redirectingToLogin = true;
                    clearToken();
                    window.location.href = config.adminBase + '/login';
                }
                return { ok: false, status: 401, data: result };
            }

            announceAnswer(command, method, response, opts);
            return answer;
        } catch (error) {
            logRequestError('API request error:', error);
            return noAnswer('client.network_error');
        }
    }

    /**
     * Tell the page a command was answered: its name, whether it succeeded, the project it ran on and the mark its
     * sender gave it (opts.origin), and nothing of what it carried or answered. Read by what keeps a copy of
     * something commands change (js/core/site-words.js keeps the site's words), so a change made by any script of
     * the page reaches it.
     */
    function announceAnswer(command, method, response, opts) {
        window.dispatchEvent(new CustomEvent('quicksite:command-answered', {
            detail: {
                command: command,
                method: method,
                ok: response.ok,
                status: response.status,
                project: (opts && opts.project) || currentProject,
                origin: (opts && opts.origin) || null
            }
        }));
    }

    /**
     * Download a command's response as a FILE the browser saves.
     *
     * A plain <a href> cannot do this. The management surface requires the
     * session cookie AND an Authorization header, and an anchor sends no
     * headers — which is why downloadExport has never been reachable from a
     * link, and why downloadBuild used to answer a URL pointing at a statically
     * served copy instead of streaming (that static path was also how a public
     * project's build ended up anonymously downloadable).
     *
     * So: fetch with the header, take the body as a blob, and hand it to the
     * user through an object URL and a synthetic click. Dependency-free, and one
     * implementation for every command that answers bytes.
     *
     * The filename comes from Content-Disposition when the server sent one,
     * because the server is what knows the real name.
     *
     * ERRORS STILL ARRIVE AS JSON. A refusal (404, 409, 401) answers the usual
     * envelope, so a non-OK response is read as JSON and returned in the same
     * {ok, status, data} shape request() uses — the caller branches once, not
     * twice.
     *
     * @param {string} command - Command that streams a file (downloadBuild, downloadExport)
     * @param {Array}  [urlParams=[]] - URL path segments
     * @param {Object} [queryParams={}] - Query string parameters
     * @param {Object} [opts] - { project?: string, filename?: string, method?: string, body?: Object }
     * @returns {Promise<{ok: boolean, status: number, data: Object|null, filename?: string}>}
     *
     * @example
     * const res = await QuickSiteAdmin.downloadFile('downloadBuild');
     * if (!res.ok) showToast(res.data?.message || 'Download failed', 'error');
     */
    async function downloadFile(command, urlParams = [], queryParams = {}, opts = {}) {
        const token = getToken();
        if (!token) {
            return clientError('client.no_token', QSPanelWords.t('common.request.noToken'), 401);
        }

        const address = commandAddress(command, urlParams, opts.project);
        if (address.refusal) {
            return address.refusal;
        }
        let url = address.url;
        const searchParams = new URLSearchParams();
        for (const [key, value] of Object.entries(queryParams)) {
            if (value !== null && value !== undefined && value !== '') {
                searchParams.append(key, value);
            }
        }
        const queryString = searchParams.toString();
        if (queryString) {
            url += '?' + queryString;
        }

        let response;
        try {
            const options = {
                method: opts.method || 'GET',
                credentials: 'same-origin',
                headers: { 'Authorization': `Bearer ${token}` }
            };
            if (options.method !== 'GET' && opts.body) {
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(opts.body);
            }
            response = await watchedFetch(url, options);
        } catch (error) {
            logRequestError('Download error:', error);
            return noAnswer('client.network_error');
        }

        noteWriteRate(response);

        // A refusal is a normal envelope — read it as one and let the caller
        // show the message rather than saving an error page as a .zip.
        if (!response.ok) {
            const result = await readResponseBody(response);
            localizeRefusal(result, response.status);
            if (response.status === 401 && !redirectingToLogin) {
                redirectingToLogin = true;
                clearToken();
                window.location.href = config.adminBase + '/login';
            }
            return { ok: false, status: response.status, data: result };
        }

        const blob = await response.blob();

        // Prefer the server's own name.
        let filename = opts.filename || command;
        const disposition = response.headers.get('Content-Disposition') || '';
        const match = disposition.match(/filename="?([^"\n;]+)"?/i);
        if (match && match[1]) {
            filename = match[1].trim();
        }

        const objectUrl = URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = objectUrl;
        anchor.download = filename;
        document.body.appendChild(anchor);
        anchor.click();
        document.body.removeChild(anchor);
        // Revoked on the next tick: revoking synchronously can cancel the
        // download the click just started.
        setTimeout(() => URL.revokeObjectURL(objectUrl), 0);

        return { ok: true, status: response.status, data: null, filename };
    }

    /**
     * Upload a file via the API
     * 
     * @param {string} command - The upload command/endpoint
     * @param {FormData} formData - Form data containing the file and other fields
     * @param {Array} [urlParams=[]] - URL path parameters
     * @returns {Promise<{ok: boolean, data: Object, status: number}>} Response object
     * 
     * @example
     * const formData = new FormData();
     * formData.append('file', fileInput.files[0]);
     * const result = await QuickSiteAPI.upload('uploadMedia', formData);
     */
    async function upload(command, formData, urlParams = [], _isRetry = false) {
        const token = getToken();
        if (!token) {
            return clientError('client.no_token', QSPanelWords.t('common.request.noToken'), 401);
        }

        // Project-scoped commands (uploadMedia) carry the '/p/<projectId>/' marker
        const address = commandAddress(command, urlParams);
        if (address.refusal) {
            return address.refusal;
        }

        try {
            const response = await watchedFetch(address.url, {
                method: 'POST',
                credentials: 'same-origin', // the session cookie is the credential
                headers: {
                    'Authorization': `Bearer ${token}`
                    // Don't set Content-Type - browser will set it with boundary for FormData
                },
                body: formData
            });

            // NOT response.json(). This is the one call in the panel most likely
            // to be answered by something that is not QuickSite: an oversized
            // upload is refused by the web server in front of PHP, with an HTML
            // error page. Parsing that as JSON threw, and the catch below then
            // reported the parse error — a sentence about tokens where the user
            // needed to be told the file was too big.
            const result = await readResponseBody(response);
            noteWriteRate(response);
            localizeRefusal(result, response.status);

            // Same 401 handling as request(), kept symmetric.
            if (response.status === 401) {
                if (!_isRetry && customTokenSource) {
                    const fresh = await refreshAccessToken();
                    if (fresh) {
                        return upload(command, formData, urlParams, true);
                    }
                }
                if (!redirectingToLogin) {
                    redirectingToLogin = true;
                    clearToken();
                    window.location.href = config.adminBase + '/login';
                }
                return { ok: false, status: 401, data: result };
            }

            return response.ok ? commandResult(response, result) : { ok: false, status: response.status, data: result };
        } catch (error) {
            logRequestError('API upload error:', error);
            return noAnswer('client.upload_failed');
        }
    }

    /**
     * Build the /admin/api path segment for a helper ACTION, carrying the edited
     * project as a URL marker the same way buildCommandPath() does for
     * /management. THE single place that knows the helper marker convention:
     * fetchHelper and postHelper use it, and nothing else asks this endpoint.
     *
     * The helper endpoint authorizes each arm's underlying command
     * against THIS project and binds its context, so a project-scoped arm reads
     * the project you are EDITING rather than the one the site happens to serve.
     * Emitted unconditionally when a project is known — arms that expose no
     * project data ignore it, which keeps the scope decision on the server
     * instead of duplicating the arm list on the client.
     *
     * @param {string} action - helper action, e.g. 'pages' or 'ai-spec-raw'
     * @returns {string} e.g. 'p/my-project/pages' or 'pages'
     */
    function helperPath(action, project = currentProject) {
        const marker = project ? `p/${encodeURIComponent(project)}/` : '';
        return `${marker}${action}`;
    }

    /**
     * Fetch data from admin helper API endpoints
     * Used for dynamic form options (routes, languages, assets, etc.)
     *
     * A value goes into the address as it is named: each part between its own slashes is encoded (a nested page,
     * guides/first, stays two parts), and the server reads the parts decoded. One with a part of one or two dots is
     * refused and nothing is sent, as commandAddress() refuses it: a browser takes such a part out of an address, and
     * the request, with its token, would go to another one.
     *
     * @param {string} action - Helper API action (e.g., 'routes', 'languages')
     * @param {Array} [params=[]] - the values the address holds after the action
     * @param {Object} [query] - what follows the address's `?`, name by name
     * @returns {Promise<any>} The data from the API
     * @throws {Error} If the address is refused, the request fails or the server returns an error: its message is a
     *   sentence of the panel, or the server's
     *
     * @example
     * const routes = await QuickSiteAPI.fetchHelper('routes');
     * const langKeys = await QuickSiteAPI.fetchHelper('translation-keys', ['en']);
     * const spec = await QuickSiteAPI.fetchHelper('ai-spec-raw', ['fresh-start'], { withData: 1 });
     */
    async function fetchHelper(action, params = [], query = null) {
        const token = getToken();
        if (!token) {
            throw new Error(QSPanelWords.t('common.request.noToken'));
        }

        const parts = params.map((value) => String(value ?? '').split('/').map(encodeURIComponent).join('/')).join('/');
        if (DOT_PART.test(parts)) {
            throw new Error(QSPanelWords.t('common.request.addressRefused'));
        }
        const url = `${config.adminBase}/api/${helperPath(action)}` + (params.length > 0 ? '/' + parts : '')
            + (query ? '?' + new URLSearchParams(query).toString() : '');

        let result;
        let response;
        try {
            response = await fetch(url, {
                credentials: 'same-origin', // the session cookie is the credential
                headers: {
                    'Authorization': `Bearer ${token}`,
                    'Accept-Language': QSPanelWords.lang
                }
            });

            // Same reasoning as upload(): a helper request can be answered by the
            // web server rather than by QuickSite, and this function's contract is
            // to throw a message a caller can show. A JSON parse error is not one.
            result = await readResponseBody(response);
        } catch (error) {
            // Nothing came back: the browser says so in its own language and its own words.
            logRequestError('Helper request error:', error);
            throw new TypeError(QSPanelWords.t('common.request.network'));
        }

        if (response.ok && result && result.success) {
            return result.data;
        }

        throw new Error((result && (result.error || result.message)) || QSPanelWords.t('common.request.incomplete'));
    }

    /**
     * What the projects charged to this person take on the disk, one by one and all together, what other apps hold of
     * the same total, and what is left of it: the dashboard's My total space and the Builds page read it. A fact about
     * an account, so no command: the panel's own endpoint answers it, whatever project is edited. Throws as
     * fetchHelper() does.
     *
     * @param {boolean} [refresh] - measure the projects again instead of taking figures a few minutes old
     * @returns {Promise<?Object>} total, by_category, others, quota, projects, project_count, cache; null where the
     *   installation's user interface keeps no storage
     */
    async function fetchSpaceUsage(refresh) {
        return fetchHelper('space-usage', [], refresh ? { refresh: 1 } : null);
    }

    /**
     * POST a JSON body to an /admin/api helper action (the workflow arm, workflow-generate-steps), for every page
     * that asks it: the editor's Workflows tool and the Translations page. The answer is never thrown on a refusal:
     * {ok, status, data, body, message}, data the answer's data when it succeeded, body the parsed answer (null when
     * there is none) so a caller reads a refusal's own fields (the arm's planChanged), message the server's words on
     * a refusal. A missing token or a network failure throws, as fetchHelper() does.
     *
     * @param {string} action - helper action, e.g. 'workflow-generate-steps'
     * @param {Object} body - what is sent, as JSON
     * @returns {Promise<{ok: boolean, status: number, data: ?Object, body: ?Object, message: string}>}
     */
    async function postHelper(action, body, project) {
        const token = getToken();
        if (!token) {
            throw new Error(QSPanelWords.t('common.request.noToken'));
        }

        let response;
        let result;
        try {
            response = await fetch(`${config.adminBase}/api/${helperPath(action, project)}`, {
                method: 'POST',
                credentials: 'same-origin', // the session cookie is the credential
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'Authorization': `Bearer ${token}`,
                    'Accept-Language': QSPanelWords.lang
                },
                body: JSON.stringify(body || {})
            });
            result = await readResponseBody(response);
        } catch (error) {
            // Nothing came back: said as fetchHelper() says it, and still a TypeError, which a caller tells apart.
            logRequestError('Helper request error:', error);
            throw new TypeError(QSPanelWords.t('common.request.network'));
        }
        const ok = response.ok && !!(result && result.success);
        return {
            ok: ok,
            status: response.status,
            data: ok ? (result.data || {}) : null,
            body: result,
            message: ok ? '' : ((result && (result.error || result.message)) || QSPanelWords.t('common.request.incomplete'))
        };
    }

    /**
     * The name of the preference that holds the menu a person chose: the engine declares it, with the values it
     * takes, beside the menus (QS_PANEL_PREFERENCES, panelMenu.php).
     */
    const MENU_MODE_PREFERENCE = 'menu_mode';

    /**
     * Change which project THIS user's panel edits: the account door's selectProject.
     *
     * NOT a command. Which project a person has open is theirs, kept for them by
     * the user interface as their stars and their menu are, so it goes to the
     * account door. The door refuses a project not among theirs, whether it
     * exists or not (403 account.project_not_yours), and the value is never an
     * authorization input: every request re-authorizes against the URL project.
     *
     * Resolves as accountDoor() does, with {ok, status, data}: a caller branches
     * on `res.ok` and says a refusal with doorSays(res).
     *
     * @param {string} projectId
     * @returns {Promise<{ok: boolean, status: number, data: Object}>}
     */
    async function setSelectedProject(projectId) {
        return accountDoor('selectProject', { project: projectId });
    }

    /**
     * Star or unstar a project for THIS user: the account door's starProject.
     * Starred projects come first in each of their project lists. Like the
     * selection, a project not among theirs is refused. A success answers the
     * whole list of their stars, `data.data.stars`.
     *
     * @param {string} projectId
     * @param {boolean} starred
     * @returns {Promise<{ok: boolean, status: number, data: Object}>}
     */
    async function setProjectStar(projectId, starred) {
        return accountDoor('starProject', { project: projectId, starred: starred === true });
    }

    /**
     * Save THIS user's panel mode, 'simple' or 'advanced', the menu the panel
     * draws for them: the account door's setPreference, under the preference
     * the engine declares for it. Like the star, no permission: it hides menu
     * entries and refuses nothing.
     *
     * @param {string} mode 'simple' or 'advanced'
     * @returns {Promise<{ok: boolean, status: number, data: Object}>}
     */
    async function setPanelMode(mode) {
        return accountDoor('setPreference', { name: MENU_MODE_PREFERENCE, value: mode });
    }

    // ============================================
    // The account door
    // ============================================

    /**
     * Ask the account door (/management/account/<name>): what is about a person
     * alone is answered there by the installation's user interface, and is no
     * command. Signing in and out, registering, the first run, an account's own
     * operations, the search for a person and the people one works with go
     * through here. The answer is JSON alone, and a session's
     * cookie is set or cleared by the answer itself.
     *
     * Resolves with the {ok, status, data} shape request() uses, `data` being
     * the answer's envelope: `data.code`, `data.message`, `data.data`,
     * `data.errors`. It never rejects: a request that did not reach the server
     * answers `ok: false` with `data.code` 'client.network_error'. A 401 is an
     * answer like any other here (a refused sign-in is one): nothing is
     * redirected.
     *
     * The page's token is sent when it has one, so that an operation for
     * someone signed in is recognized; signing in needs none.
     *
     * @param {string} name - the operation, as the door names it: 'signIn', 'signOut', …
     * @param {Object} [fields] - the fields it takes
     * @returns {Promise<{ok: boolean, status: number, data: Object}>}
     */
    async function accountDoor(name, fields) {
        const headers = { 'Content-Type': 'application/json', 'Accept-Language': QSPanelWords.lang };
        const token = getToken();
        if (token) {
            headers['Authorization'] = `Bearer ${token}`;
        }
        try {
            const response = await watchedFetch(`${config.apiBase}/account/${encodeURIComponent(name)}`, {
                method: 'POST',
                credentials: 'same-origin',   // the session's cookie is set, sent and cleared by the browser
                headers: headers,
                body: JSON.stringify(fields || {})
            });
            const body = await readResponseBody(response);
            // Every answer of the door is an envelope ({status, code, …}). A 2xx
            // that is not one did not come from the door, and is never read as
            // a success: on an operation that deletes, a false success is the
            // worst failure there is.
            const fromDoor = body && typeof body === 'object'
                && typeof body.status === 'number' && typeof body.code === 'string';
            if (response.ok && !fromDoor) {
                return clientError('client.unexpected_response', QSPanelWords.t('common.request.notAccount'), response.status);
            }
            noteWait(response, body);
            return { ok: response.ok, status: response.status, data: body };
        } catch (error) {
            logRequestError('Account door request error:', error);
            return noAnswer('client.network_error');
        }
    }

    /**
     * The sentence to show for an answer of the account door, in the panel's
     * words for its code (the `door` section: door.account.sign_in_refused, …).
     * See answerSays().
     *
     * @param {{status: number, data: Object}} result - what accountDoor() resolved with
     * @param {Object<string, string>} [own] - a page's own words, by code: {'account.password_refused': 'account.delete.wrongCredentials'}
     * @param {string} [otherwise] - the page's own sentence, said when the answer names nothing the panel knows and carries no message
     * @returns {string}
     */
    function doorSays(result, own, otherwise) {
        return answerSays('door', result, own, otherwise);
    }

    /**
     * The sentence to show for a member command's refusal, in the panel's words
     * for its code (the `membershipAnswers` section, which a page that shows one
     * hands its scripts). The answer is the installation's user interface's: a
     * code of its own that the panel has no word for shows its own message.
     * See answerSays().
     *
     * @param {{status: number, data: Object}} result - what request() resolved with
     * @param {Object<string, string>} [own] - a page's own words, by code
     * @param {string} [otherwise] - the page's own sentence, said when the answer names nothing the panel knows and carries no message
     * @returns {string}
     */
    function membershipSays(result, own, otherwise) {
        return answerSays('membershipAnswers', result, own, otherwise);
    }

    /**
     * The sentence to show for an answer whose code the panel has words for:
     * the page's own word for the code when it names one, else the panel's word
     * for the code, in the section named, else the answer's own message, else
     * the page's own sentence when it gives one, else the panel's Error. A
     * password's minimum length and its byte limit are filled in from the
     * answer; an answer that carries a wait says it after its sentence
     * (door.wait), whatever its code, but for the write rate's refusal, whose
     * message says it already (localizeRefusal()).
     *
     * @param {string} words - the section that holds a word for each code: 'door', 'membershipAnswers'
     * @param {{status: number, data: Object}} result
     * @param {Object<string, string>} [own]
     * @param {string} [otherwise]
     * @returns {string}
     */
    function answerSays(words, result, own, otherwise) {
        const answer = (result && result.data) || {};
        const code = typeof answer.code === 'string' ? answer.code : '';
        const detail = (answer.data && typeof answer.data === 'object') ? answer.data : {};
        const wait = Number(detail.retry_after) || 0;
        const params = {
            duration: wait > 0 && window.QuickSiteAdmin ? window.QuickSiteAdmin.durationText(wait) : '',
            min_length: detail.min_length !== undefined ? QSPanelWords.number(Number(detail.min_length)) : '',
            max_bytes: detail.max_bytes !== undefined ? QSPanelWords.number(Number(detail.max_bytes)) : ''
        };
        let text = '';
        for (const path of [own && own[code], code && words + '.' + code]) {
            if (path && QSPanelWords.has(path)) {
                text = QSPanelWords.t(path, params);
                break;
            }
        }
        if (!text) {
            text = answer.message || answer.error || otherwise || QSPanelWords.t('common.error');
        }
        // No word for a code names a wait: an answer that carries one says it after its sentence.
        if (wait > 0 && code !== 'quota.rate_limited' && QSPanelWords.has('door.wait')) {
            text += ' ' + QSPanelWords.t('door.wait', params);
        }
        return text;
    }

    /**
     * The username just assigned to an account made in this browser, by
     * registration or the first run: kept from the answer that created the
     * account until the first sign-in here, `hours` hours at most, so that a
     * closed tab does not lose the only copy its owner was shown. It is private
     * to its owner: it is kept in this browser alone, and shown on the sign-in
     * page alone.
     */
    const assignedLogin = {
        /** How long a kept username lasts, in hours: the pages' words say the same figure. */
        hours: 24,
        key() {
            return (window.QuickSiteStorageKeys && window.QuickSiteStorageKeys.assignedLogin) || 'qs_assigned_login';
        },
        /** Keep the username an answer just gave. A browser that refuses storage keeps none: the page that showed the answer was then the only copy. */
        keep(login) {
            try {
                localStorage.setItem(this.key(), JSON.stringify({ login: String(login), at: Date.now() }));
            } catch { /* storage refused */ }
        },
        /** The username kept, or '' when there is none; one older than `hours` is dropped. */
        read() {
            try {
                const kept = JSON.parse(localStorage.getItem(this.key()) || 'null');
                if (kept && typeof kept.login === 'string' && kept.login !== ''
                    && typeof kept.at === 'number' && Date.now() - kept.at <= this.hours * 3600000) {
                    return kept.login;
                }
            } catch { /* unreadable: as none */ }
            this.forget();
            return '';
        },
        /** Drop it: a sign-in succeeded in this browser. */
        forget() {
            try {
                localStorage.removeItem(this.key());
            } catch { /* storage refused */ }
        }
    };

    // ============================================
    // Write rate — what is left of each window
    // ============================================
    // The server counts every command but a read against the caller's windows
    // and says what is left on each counted answer, in the two headers of the
    // IETF RateLimit draft: `RateLimit-Policy: "3600";q=1000;w=3600` (each
    // window's size and length) and `RateLimit: "3600";r=937;t=1380` (what is
    // left, and in how many seconds it frees). The page hands the starting
    // point (QUICKSITE_CONFIG.writeRate), with the commands that never count.
    // This module keeps the one current picture: the header's figure and the
    // batch runner read it, and every request through here updates it.

    const writeRate = {
        windows: [],        // [{period, max, remaining, resetAt (ms)}]
        waitSeconds: 0,
        reads: new Set(),
        account: ''
    };
    (function seedWriteRate() {
        const seed = window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.writeRate;
        if (!seed) return;
        const now = Date.now();
        writeRate.windows = (seed.windows || []).map(w => ({
            period: Number(w.period_seconds),
            max: Number(w.max_commands),
            remaining: Number(w.remaining),
            resetAt: now + Number(w.reset) * 1000
        }));
        writeRate.waitSeconds = Number(seed.wait_seconds) || 0;
        writeRate.reads = new Set(seed.reads || []);
        writeRate.account = String(seed.account || '');
    })();

    /** One structured-field list ("name";k=v;k=v, …) as [{name, params}]. */
    function parseRateField(value) {
        if (!value) return [];
        return String(value).split(',').map(item => {
            const parts = item.trim().split(';');
            const name = parts.shift().trim().replace(/^"|"$/g, '');
            const params = {};
            parts.forEach(p => {
                const eq = p.indexOf('=');
                if (eq > 0) params[p.slice(0, eq).trim()] = Number(p.slice(eq + 1).trim());
            });
            return { name, params };
        }).filter(i => i.name !== '');
    }

    /** Adopt the allowance a counted answer carries, and tell the page. */
    function noteWriteRate(response) {
        if (!response || !response.headers || typeof response.headers.get !== 'function') return;
        const left = parseRateField(response.headers.get('RateLimit'));
        if (left.length === 0) return;
        const policy = {};
        parseRateField(response.headers.get('RateLimit-Policy')).forEach(p => { policy[p.name] = p.params; });
        const now = Date.now();
        writeRate.windows = left.map(l => ({
            period: Number((policy[l.name] || {}).w || l.name),
            max: Number((policy[l.name] || {}).q || 0),
            remaining: Number(l.params.r),
            resetAt: now + Number(l.params.t) * 1000
        }));
        window.dispatchEvent(new CustomEvent('quicksite:write-rate', { detail: getWriteRate() }));
    }

    /**
     * Every window as it stands now. A window whose reset has passed is over:
     * its allowance is whole again, and the next window opens with the account's
     * next counted command, so until an answer says otherwise it would free a
     * whole period from now.
     */
    function getWriteRate() {
        const now = Date.now();
        writeRate.windows.forEach(w => {
            if (w.period > 0 && now >= w.resetAt) {
                w.resetAt = now + w.period * 1000;
                w.remaining = w.max;
            }
        });
        return {
            windows: writeRate.windows.map(w => Object.assign({}, w)),
            waitSeconds: writeRate.waitSeconds,
            account: writeRate.account
        };
    }

    /** Does this command count against the write rate? (the server's own list) */
    function countsAsWrite(command) {
        return !writeRate.reads.has(command);
    }

    /** "hour", "2 hours", "minute"… for a period in seconds, in the panel's language (writeRate.period.*). */
    function periodText(seconds) {
        const units = [[86400, 'day'], [3600, 'hour'], [60, 'minute']];
        for (const [size, unit] of units) {
            if (seconds % size === 0) {
                return QSPanelWords.count('writeRate.period.' + unit, seconds / size);
            }
        }
        return QSPanelWords.count('writeRate.period.second', seconds);
    }

    /** A wait in seconds, as the panel says it: "45 s", "12 min". */
    function waitText(seconds) {
        return seconds < 120
            ? QSPanelWords.t('writeRate.waitSeconds', { n: QSPanelWords.number(Math.max(0, Math.round(seconds))) })
            : QSPanelWords.t('writeRate.waitMinutes', { n: QSPanelWords.number(Math.ceil(seconds / 60)) });
    }

    /**
     * The wait of a refusal, in seconds, put where every reader of an answer looks for it, `data.retry_after`, when
     * the answer gives it as the Retry-After header alone: how the server sends the wait of an answer the
     * installation's user interface writes. One the answer's data gives stands; a header that is no number of seconds
     * is none.
     */
    function noteWait(response, answer) {
        if (response.ok || !answer || typeof answer.code !== 'string' || (answer.data && answer.data.retry_after !== undefined)) {
            return;
        }
        const wait = Number(response.headers.get('Retry-After'));
        if (Number.isInteger(wait) && wait > 0) {
            answer.data = { ...answer.data, retry_after: wait };
        }
    }

    /** A clock time, in the panel's language, for a moment in milliseconds. */
    function clockText(ms) {
        return QSPanelWords.date(ms, { hour: '2-digit', minute: '2-digit' });
    }

    /**
     * The refusals any command may give, said in the panel's language (the
     * server's sentence is English), so a caller that shows `data.message` shows
     * this: what the project was still busy with, a restore of it cut short
     * and not mended yet, and the write
     * rate's, which window is used up and when it frees, from every 429 that
     * names a window.
     */
    function localizeRefusal(result, status) {
        if (status === 409 && result && result.code === 'project.being_changed') {
            const busy = result.data && result.data.busy_with;
            result.message = busy === 'restore' ? QSPanelWords.t('common.request.projectBeingRestored')
                : busy === 'copy' ? QSPanelWords.t('common.request.projectBeingCopied')
                    : busy === 'read' ? QSPanelWords.t('common.request.projectBeingRead')
                        : QSPanelWords.t('common.request.projectBeingChanged');
            return;
        }
        if (status === 503 && result && result.code === 'project.restore_unfinished') {
            result.message = QSPanelWords.t('common.request.projectRestoreUnfinished');
            return;
        }
        if (status !== 429 || !result || result.code !== 'quota.rate_limited' || !result.data || !result.data.window) {
            return;
        }
        const wait = Number(result.data.retry_after) || 0;
        result.message = QSPanelWords.count('writeRate.refused', Number(result.data.window.max_commands), {
            period: periodText(Number(result.data.window.period_seconds)),
            time: clockText(Date.now() + wait * 1000),
            wait: waitText(wait)
        });
    }

    /** Send a resolved workflow step using the server's ordered path fields and declared method. */
    function requestWorkflowStep(step, project) {
        const params = { ...step.params };
        const path = [];
        for (const { name, encoding } of step.pathParams || []) {
            const value = params[name];
            delete params[name];
            if (value !== undefined && value !== null && value !== '') {
                path.push(window.QuickSiteAdmin.urlSegments(value, encoding));
            }
        }
        const read = step.method === 'GET';
        return window.QuickSiteAdmin.apiRequest(step.command || step.name, step.method,
            read ? null : params, path, read ? params : {}, { project });
    }

    // ============================================
    // Public API
    // ============================================

    return {
        // Configuration
        config,

        // Session token (the credential is the session cookie; see the top of
        // this module). refreshAccessToken only does anything when an embedding
        // platform plugged its own source via setTokenSource.
        getToken,
        clearToken,
        isAuthenticated,
        refreshAccessToken,
        setTokenSource,

        // Project scope
        getCurrentProject,
        setCurrentProject,
        isProjectScoped,

        // API Methods
        request,
        requestWorkflowStep,
        upload,
        // Commands that answer BYTES rather than a JSON envelope
        // (downloadBuild, downloadExport). See the note on downloadFile: a
        // plain link cannot carry the Authorization header this surface needs.
        downloadFile,
        fetchHelper,
        postHelper,

        // A person's own state of the panel, at the account door — not commands. See setSelectedProject.
        setSelectedProject,
        setProjectStar,
        setPanelMode,

        // What the projects charged to the caller take on the disk — not a command either.
        fetchSpaceUsage,

        // The account door (/management/account/<name>): signing in and out,
        // registering, the first run, an account's own operations, the search
        // for a person and the people one works with.
        accountDoor,
        doorSays,
        membershipSays,
        assignedLogin,

        // For a caller that hand-rolls its own fetch (the dashboard's Export,
        // which reads a ZIP stream rather than an envelope). Exported so it does
        // not hand-roll the body reading too — that is where the assumption
        // "an HTTP answer is JSON" keeps coming back.
        readResponseBody,

        // The write rate: what is left of each window, and the server's rule
        // for what counts (see the section above).
        getWriteRate,
        countsAsWrite,
        periodText,
        waitText,
        clockText
    };

})();
