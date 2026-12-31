/**
 * QuickSite Admin Panel JavaScript
 * 
 * Handles client-side functionality for the admin interface.
 * Delegates to core modules (QuickSiteAPI, QuickSiteUtils) for shared functionality.
 * 
 * @requires js/core/api.js
 * @requires js/core/utils.js
 */

const QuickSiteAdmin = {
    // Configuration - delegates to QuickSiteAPI.config with additional admin-specific values
    config: {
        get apiBase() {
            return window.QuickSiteAPI?.config.apiBase || window.QUICKSITE_CONFIG?.apiBase || '/management';
        },
        get adminBase() {
            return window.QuickSiteAPI?.config.adminBase || window.QUICKSITE_CONFIG?.adminBase || '/admin';
        },
        get baseUrl() {
            return window.QuickSiteAPI?.config.baseUrl || window.QUICKSITE_CONFIG?.baseUrl || '';
        },
        get publicSpace() {
            return window.QuickSiteAPI?.config.publicSpace || window.QUICKSITE_CONFIG?.publicSpace || '';
        },
        get token() {
            // The per-session token, emitted with the page. There is no cookie
            // fallback: the session cookie is HttpOnly by design and JS cannot
            // read it — a page with no token is a page with no session.
            return window.QUICKSITE_CONFIG?.token || '';
        },
        get defaultLang() {
            return window.QUICKSITE_CONFIG?.defaultLang || 'en';
        },
        get multilingual() {
            return window.QUICKSITE_CONFIG?.multilingual || false;
        }
    },

    // ============================================
    // Permission System
    // ============================================
    
    /**
     * What the person may do: the page's ONE list, which the router asked the user interface for before it drew the page
     * (QUICKSITE_CONFIG.access, AdminRouter::access()). Nothing here asks the server. `loaded` is true from the start, as the
     * list came with the page.
     */
    permissions: {
        loaded: true,
        get role() {
            return window.QUICKSITE_CONFIG?.access?.role ?? null;
        },
        get commands() {
            return window.QUICKSITE_CONFIG?.access?.commands || [];
        }
    },

    /**
     * Check if current user has permission for a command
     */
    hasPermission(command) {
        return this.permissions.commands.includes(command);
    },

    /**
     * Check if user has all commands in a list, one written a|b being either of the two (as adminMayRun(), AdminHelper.php)
     */
    hasAllPermissions(commands) {
        return commands.every(cmd => cmd.split('|').some(one => this.permissions.commands.includes(one)));
    },

    /**
     * Does this account hold `command`, with a project to run it on? It decides what a page shows and nothing
     * else: the command's own refusal stays the authority.
     *
     * Permission AND a bound project: a project-scoped command with no project never reaches the server, so a
     * control gated on the permission alone would show for an account that is a member of nothing and only
     * ever produce an error. A command of unknown scope counts as project-scoped, as api.js and the server's
     * own `'scope' ?? 'project'` default have it (fail closed).
     *
     * @param {string} command
     * @returns {boolean}
     */
    canRun(command) {
        if (!this.hasPermission(command)) return false;
        const api = window.QuickSiteAPI;
        if (api && !api.isProjectScoped(command)) return true;
        return !!(api ? api.getCurrentProject() : window.QUICKSITE_CONFIG?.currentProject);
    },

    /**
     * Does this account hold `command` in a project of theirs that is not necessarily the edited one? Answered on the
     * page that asked about it (AdminRouter::COMMANDS_PER_PROJECT), false on any other and for a project the page was
     * drawn without. As canRun(), it shows or hides and decides nothing else.
     *
     * @param {string} project - the project's id
     * @param {string} command
     * @returns {boolean}
     */
    canRunIn(project, command) {
        const projects = window.QUICKSITE_CONFIG?.access?.projects || {};
        return Object.hasOwn(projects, project) && projects[project].includes(command);
    },

    /**
     * Hides an element the person may not use: the one hidden state of the panel (admin.css, [data-not-allowed]), the same a
     * page arrives with (adminNotAllowed(), AdminHelper.php). A script that asks whether something is offered reads it.
     */
    _notAllowed(el) {
        el.setAttribute('data-not-allowed', '');
        el.setAttribute('aria-hidden', 'true');
    },

    /**
     * Filter UI elements based on permissions
     * Hides elements with data-requires-command that user doesn't have access to. What the page itself draws arrives
     * hidden already (adminRequires(), AdminHelper.php), so nothing shows and then goes, and this changes nothing in it;
     * it covers what scripts draw.
     *
     * @param {ParentNode} [root=document] where to look: the page, or what a script adds later (the mode chooser's
     *        lists), which the same rule filters
     */
    filterByPermissions(root = document) {
        // Filter command links
        root.querySelectorAll('[data-command]').forEach(el => {
            if (!this.hasPermission(el.dataset.command)) this._notAllowed(el);
        });
        
        // Filter elements requiring specific commands
        root.querySelectorAll('[data-requires-command]').forEach(el => {
            const required = el.dataset.requiresCommand.split(',').map(c => c.trim());
            if (!this.hasAllPermissions(required)) this._notAllowed(el);
        });
        
        // Update category counts after filtering
        root.querySelectorAll('.admin-category').forEach(category => {
            const visible = category.querySelectorAll('.admin-command-link:not([data-not-allowed])');
            const countEl = category.querySelector('.admin-category__count');
            if (countEl) {
                countEl.textContent = visible.length;
            }
            // Hide category if no visible commands
            if (visible.length === 0) this._notAllowed(category);
        });
    },

    /**
     * The menu's groups after both filters, the role (filterByPermissions) and the mode (the page's
     * admin-body--simple class hides every entry marked data-menu-advanced): a group with no entry left is not
     * drawn, and a group with one entry left is drawn as that entry, a plain link with its own words, icon,
     * address and count, moved out of the group to the group's place. Run again after a switch of mode: each
     * moved entry goes back into its group first. The page arrives in that state (layout.php), an entry drawn in its
     * group's place carrying its place in the group (data-nav-lone).
     *
     * The mode is not a permission: this only decides what the menu draws.
     */
    applyMenuGroups() {
        const simple = document.body.classList.contains('admin-body--simple');
        const shown = (el) => !el.hasAttribute('data-not-allowed') && !(simple && el.hasAttribute('data-menu-advanced'));
        document.querySelectorAll('.admin-nav__group').forEach((group) => {
            const dropdown = group.querySelector('.admin-nav__group-dropdown');
            if (!dropdown) return;
            if (group._qsLone === undefined) {
                const drawn = group.previousElementSibling;
                const place = drawn ? drawn.getAttribute('data-nav-lone') : null;
                group._qsLone = place === null ? null : { link: drawn, next: dropdown.children[Number(place)] || null };
            }
            if (group._qsLone) {
                dropdown.insertBefore(group._qsLone.link, group._qsLone.next);
                group._qsLone = null;
            }
            const left = Array.from(dropdown.children).filter((el) => el.classList.contains('admin-nav__link') && shown(el));
            group.classList.toggle('admin-nav__group--empty', left.length === 0);
            group.classList.toggle('admin-nav__group--lone', left.length === 1);
            if (left.length === 1) {
                const link = left[0];
                group._qsLone = { link: link, next: link.nextSibling };
                group.parentNode.insertBefore(link, group);
            }
        });
    },

    /**
     * Open the account menu, pinned, as a click on your name does (the mode chooser opens it after a pick).
     * @returns {HTMLElement|null} the menu, or null on a page without one
     */
    openAccountMenu() {
        return this._openAccountMenu ? this._openAccountMenu() : null;
    },

    /**
     * Initialize the admin panel
     */
    init() {
        this.initHeaderMenus();
        this.initAccountSignOut();
        this.initCategoryToggles();
        this.initForms();
        this.initKeyboardShortcuts();
        this.checkPendingMessage();
        this.initWriteRate();
        // Last: the write rate's figure takes room in the header it measures.
        this.initHeaderHeight();
    },

    /**
     * The write allowance in the header: the window closest to its limit as the
     * figure, every window on hover. The page renders the element only when a
     * window is set; the figure comes from QuickSiteAPI.getWriteRate(), which the
     * page seeds and every counted answer updates. A window refills whole at its
     * reset, so the figure is redrawn then without a request.
     */
    initWriteRate() {
        const el = document.getElementById('admin-write-rate');
        const api = window.QuickSiteAPI;
        if (!el || !api || typeof api.getWriteRate !== 'function') return;
        const figure = el.querySelector('.admin-write-rate__figure');
        const left = el.querySelector('.admin-write-rate__left');
        let timer = null;

        const render = () => {
            const state = api.getWriteRate();
            if (state.windows.length === 0) {
                el.hidden = true;
                return;
            }
            // Closest to its limit: the smallest share left; on a tie, the one freeing last.
            const tightest = state.windows.slice().sort((a, b) =>
                (a.remaining / a.max) - (b.remaining / b.max) || b.resetAt - a.resetAt)[0];
            el.hidden = false;
            el.classList.toggle('admin-write-rate--low', tightest.remaining <= Math.max(1, Math.floor(tightest.max * 0.1)));
            figure.textContent = QSPanelWords.count('writeRate.figure', tightest.remaining, {
                max: QSPanelWords.number(tightest.max), period: api.periodText(tightest.period)
            });
            // What a phone's row shows in its place: what is left, alone.
            if (left) left.textContent = String(tightest.remaining);
            el.title = [QSPanelWords.t('writeRate.titleHead')]
                .concat(state.windows.map(w => w.remaining >= w.max
                    // A whole window has not opened yet: nothing to wait for.
                    ? QSPanelWords.t('writeRate.titleWindowFull', {
                        remaining: QSPanelWords.number(w.remaining), max: QSPanelWords.number(w.max), period: api.periodText(w.period)
                    })
                    : QSPanelWords.t('writeRate.titleWindow', {
                        remaining: QSPanelWords.number(w.remaining), max: QSPanelWords.number(w.max),
                        period: api.periodText(w.period), time: api.clockText(w.resetAt)
                    }))).join('\n');
            el.setAttribute('aria-label', el.title);
            // Redraw when the next window refills.
            clearTimeout(timer);
            const next = Math.min.apply(null, state.windows.map(w => w.resetAt)) - Date.now();
            timer = setTimeout(render, Math.max(1000, next + 250));
        };

        window.addEventListener('quicksite:write-rate', render);
        render();
    },

    /**
     * --admin-header-height follows the header, whose rows wrap at any width, in a longer
     * language and at a larger text size. What sits under it reads the variable. The header
     * itself never does, or it would feed itself, and the phone's panel is out of the flow, so
     * opening it changes nothing here.
     */
    initHeaderHeight() {
        const header = document.querySelector('.admin-header');
        if (!header) return;
        const write = () => {
            document.documentElement.style.setProperty('--admin-header-height', header.getBoundingClientRect().height + 'px');
        };
        write();
        if (window.ResizeObserver) new ResizeObserver(write).observe(header);
    },

    /**
     * The header's menus: a group of the menu, the account menu, and the panel a phone's menu
     * button opens. One helper opens and closes the three, so they close by the same rules. One
     * is open at a time, but for a group inside the open panel. Each closes on Escape, which puts
     * the focus back on what opened it; on a click or tap outside; when the focus leaves it; and
     * when the page changes. A group the panel shows in place is the exception: it closes with
     * the panel, or when another group opens.
     *
     * A group's arrow opens it from a touch and from the keyboard, and a mouse also opens it on
     * hover. Only a mouse: a tap fires an emulated mouseenter before its click, so a hover that
     * opens and a click that toggles would shut what the tap had just opened.
     *
     * A click pins a menu open, so a mouse straying off it does not close it. A click on the arrow
     * of a group that hover opened pins it and leaves it open, and the next click closes it. While
     * a menu is pinned, hover opens nothing. A group the panel shows in place has no hover at all:
     * it would move the entries under the pointer.
     */
    initHeaderMenus() {
        const header = document.querySelector('.admin-header');
        if (!header) return;

        const menu = (owner, trigger, box, openClass) => ({ owner, trigger, box, openClass, pinned: false, closeTimer: null });
        const groups = Array.from(header.querySelectorAll('.admin-nav__group')).map((group) => menu(
            group,
            group.querySelector('.admin-nav__group-arrow-btn'),
            group.querySelector('.admin-nav__group-dropdown'),
            'admin-nav__group--open'
        ));
        const accountEl = header.querySelector('.admin-account');
        const account = menu(accountEl, accountEl.querySelector('#admin-user-badge'), accountEl.querySelector('#admin-account-menu'), 'admin-account--open');
        const panelEl = header.querySelector('#admin-header-panel');
        const panel = menu(panelEl, header.querySelector('#admin-header-menu-button'), panelEl, 'admin-header__panel--open');
        // Innermost first: Escape closes the first one open.
        const menus = [...groups, account, panel];

        const isOpen = (m) => m.owner.classList.contains(m.openClass);
        const inside = (m, el) => m.owner.contains(el) || m.trigger.contains(el);
        const shownInPlace = (m) => getComputedStyle(m.box).position !== 'absolute';
        // A group the panel shows in place closes with the panel, when another group opens, or by
        // its own arrow and Escape. Closing it on the way to a click would move what is under the
        // pointer before the click lands: the press meant for the next arrow fell on whatever slid
        // there, or on the page once the panel had shrunk.
        const closesFromOutside = (m) => !(groups.includes(m) && shownInPlace(m));

        // A box stays inside the header, which is as wide as the window: nothing here reads a width.
        const place = (m) => {
            m.box.style.transform = '';
            if (m === panel || shownInPlace(m)) return;
            const edge = header.getBoundingClientRect();
            const box = m.box.getBoundingClientRect();
            const margin = 8;
            let shift = 0;
            if (box.right > edge.right - margin) shift = edge.right - margin - box.right;
            if (box.left + shift < edge.left + margin) shift = edge.left + margin - box.left;
            if (shift) m.box.style.transform = 'translateX(' + shift + 'px)';
        };
        const close = (m) => {
            clearTimeout(m.closeTimer);
            m.owner.classList.remove(m.openClass);
            m.trigger.setAttribute('aria-expanded', 'false');
            m.box.style.transform = '';
            m.pinned = false;
            if (m === panel) groups.forEach(close);
        };
        const open = (m, pinned) => {
            clearTimeout(m.closeTimer);
            menus.forEach((other) => {
                const holdsIt = other === panel && groups.includes(m);
                if (other !== m && !holdsIt && isOpen(other)) close(other);
            });
            m.owner.classList.add(m.openClass);
            m.trigger.setAttribute('aria-expanded', 'true');
            m.pinned = pinned;
            place(m);
        };

        menus.forEach((m) => {
            m.trigger.addEventListener('click', () => {
                if (isOpen(m) && m.pinned) close(m);
                else open(m, true);
            });
        });

        // openAccountMenu(): the account menu opened as a click on your name opens it.
        this._openAccountMenu = () => {
            open(account, true);
            return account.box;
        };

        groups.forEach((m) => {
            m.owner.addEventListener('pointerenter', (e) => {
                if (e.pointerType !== 'mouse') return;
                clearTimeout(m.closeTimer);
                if (isOpen(m) || menus.some((other) => isOpen(other) && other.pinned) || shownInPlace(m)) return;
                open(m, false);
            });
            m.owner.addEventListener('pointerleave', (e) => {
                if (e.pointerType !== 'mouse' || m.pinned || !isOpen(m)) return;
                m.closeTimer = setTimeout(() => close(m), 150); // leaves time to cross a small gap
            });
        });

        const closeOutside = (e) => {
            menus.forEach((m) => { if (isOpen(m) && closesFromOutside(m) && !inside(m, e.target)) close(m); });
        };
        document.addEventListener('pointerup', closeOutside);
        document.addEventListener('click', closeOutside);

        // No relatedTarget: the window lost the focus, or a click landed on nothing focusable, which closeOutside answers.
        document.addEventListener('focusout', (e) => {
            if (!e.relatedTarget) return;
            menus.forEach((m) => {
                if (isOpen(m) && closesFromOutside(m) && inside(m, e.target) && !inside(m, e.relatedTarget)) close(m);
            });
        });

        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape') return;
            // Inside the project list, Escape is the list's own.
            if (e.target.closest && e.target.closest('.qs-searchable-select__dropdown')) return;
            const m = menus.find(isOpen);
            if (!m) return;
            const focus = document.activeElement;
            const focusNear = !focus || focus === document.body || inside(m, focus);
            close(m);
            if (focusNear) m.trigger.focus();
        });

        // A page kept for the back button comes back as it left.
        window.addEventListener('pagehide', () => menus.forEach(close));

        // The window changed: an open box is kept inside it, and a panel with no button left to close it goes.
        if (window.ResizeObserver) {
            new ResizeObserver(() => {
                menus.filter(isOpen).forEach(place);
                if (isOpen(panel) && getComputedStyle(panelEl).display === 'contents') close(panel);
            }).observe(header);
        }
    },

    /**
     * The account menu's two sign-outs (Logout, Logout everywhere): each button names its operation of the account
     * door in data-account-sign-out. Signed out, or already signed out (the door recognizes nobody), the browser
     * goes to the sign-in page. Any other answer means the session still lives: the page stays and says the
     * refusal, so that nobody leaves a shared computer believing a sign-out that did not happen.
     *
     * Logout leaves the person's agents connected, so it asks about those that live first (QSAgents.beforeSignOut(),
     * core/agents.js); Logout everywhere ends them with the sessions and asks nothing.
     */
    initAccountSignOut() {
        document.querySelectorAll('[data-account-sign-out]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const api = window.QuickSiteAPI;
                btn.disabled = true;
                const asked = btn.dataset.accountSignOut === 'signOut' && window.QSAgents ? await window.QSAgents.beforeSignOut() : { go: true, notice: '' };
                if (!asked.go) {
                    btn.disabled = false;
                    return;
                }
                const res = await api.accountDoor(btn.dataset.accountSignOut, {});
                const code = (res && res.data && res.data.code) || '';
                if ((res && res.ok) || code === 'access.not_recognized') {
                    if (asked.notice) this.setPendingMessage(asked.notice, 'warning', 12000);
                    window.location.href = this.config.adminBase + '/login';
                    return;
                }
                btn.disabled = false;
                window.QuickSiteUtils.showToast(api.doorSays(res), 'error');
            });
        });
    },

    /**
     * Check for pending message from redirect - delegates to QuickSiteUtils
     */
    checkPendingMessage() {
        return window.QuickSiteUtils.checkPendingMessage();
    },

    /**
     * Store a message to show after redirect - delegates to QuickSiteUtils
     */
    setPendingMessage(message, type = 'success', duration = 6000) {
        return window.QuickSiteUtils.setPendingMessage(message, type, duration);
    },

    /**
     * Get a preference value with default
     */
    getPref(key, defaultValue) {
        return window.QuickSiteUtils.getPref(key, defaultValue);
    },

    /**
     * Get the per-session token - delegates to QuickSiteAPI (it never lives in
     * browser storage; the page-embedded config is the fallback)
     */
    getToken() {
        return window.QuickSiteAPI.getToken();
    },

    /**
     * Clear the per-session token - delegates to QuickSiteAPI
     */
    clearToken() {
        return window.QuickSiteAPI.clearToken();
    },

    /**
     * Make an API request - delegates to QuickSiteAPI
     */
    async apiRequest(command, method = 'GET', data = null, urlParams = [], queryParams = {}, opts = {}) {
        return window.QuickSiteAPI.request(command, method, data, urlParams, queryParams, false, opts);
    },

    /**
     * A value as the part of a command's address it is sent as (apiRequest's
     * urlParams take it as it is). Each piece between two slashes is encoded on
     * its own, so "#", "?", "+" and "%" arrive as typed while a slash stays a
     * separator: getStructure and getPageEvents join their segments back into a
     * nested page name. With mode 'twice' the whole value is ONE segment encoded
     * twice, for getStyleRule, which decodes its segments once more after the
     * dispatcher has: a slash inside it (a media query's ratio) then reaches the
     * server as %252F, never as the %2F Apache refuses.
     *
     * @param {string} value
     * @param {string} [mode] 'twice', or nothing
     * @returns {string}
     */
    urlSegments(value, mode) {
        const text = String(value);
        if (mode === 'twice') return encodeURIComponent(encodeURIComponent(text));
        return text.split('/').map(encodeURIComponent).join('/');
    },

    /**
     * getStyleRule's segments for one rule, the way every panel reader sends them:
     * its selector, then the media query of a rule inside @media, each one segment
     * encoded twice (urlSegments 'twice': the command decodes its segments once
     * more, so a '+' in "h1 + p" would arrive as a space and a '/' in a ratio
     * would split the query).
     *
     * @param {string} selector
     * @param {string|null} [mediaQuery]
     * @returns {string[]}
     */
    styleRuleSegments(selector, mediaQuery) {
        const segments = [this.urlSegments(selector, 'twice')];
        if (mediaQuery) segments.push(this.urlSegments(mediaQuery, 'twice'));
        return segments;
    },

    /**
     * A duration in the panel's words: seconds, minutes, hours or days, with
     * the unit chosen after rounding. Waits round up and estimates to the
     * nearest unit. Anything under a second counts as one.
     *
     * @param {number} seconds
     * @param {string} [round] 'up' (the default) or 'nearest'
     * @returns {string}
     */
    durationText(seconds, round = 'up') {
        const s = Math.max(1, Math.floor(Number(seconds) || 0));
        const count = (unit) => (round === 'nearest' ? Math.round(s / unit) : Math.ceil(s / unit));
        let n;
        let unit;
        if (s < 60) {
            n = s;
            unit = 'second';
        } else if ((n = count(60)) < 60) {
            unit = 'minute';
        } else if ((n = count(3600)) < 24) {
            unit = 'hour';
        } else {
            n = count(86400);
            unit = 'day';
        }
        return QSPanelWords.count('common.duration.' + unit, n);
    },

    /**
     * How long ago something was, in the panel's words: "3 minutes ago". The seconds come from the server's own
     * times, never from this browser's clock. Its PHP twin is __adminAgo() (AdminTranslation.php).
     *
     * @param {number} seconds
     * @returns {string}
     */
    agoText(seconds) {
        return QSPanelWords.t('common.ago', { duration: this.durationText(seconds, 'nearest') });
    },

    /**
     * A moment, in the panel's words, to stand inside a sentence: "at 17:31" today, "yesterday at 17:31" or
     * "tomorrow at 17:31", "on 29 January at 17:31" on another day.
     *
     * @param {number} time - in seconds since 1970, as the server's times are
     * @param {number} [now] - the time it is there, in the same seconds: which day is today is then the server's word,
     *        and this browser's without it
     * @returns {string}
     */
    momentText(time, now = Date.now() / 1000) {
        const moment = new Date(time * 1000);
        const clock = window.QuickSiteAPI.clockText(moment.getTime());
        // Midday to midday: a day of 23 or 25 hours is one day all the same.
        const noon = (date) => new Date(date.getFullYear(), date.getMonth(), date.getDate(), 12).getTime();
        const near = { '-1': 'yesterday', '0': 'today', '1': 'tomorrow' }[Math.round((noon(moment) - noon(new Date(now * 1000))) / 86400000)];
        return near
            ? QSPanelWords.t('common.moment.' + near, { time: clock })
            : QSPanelWords.t('common.moment.day', { date: QSPanelWords.date(moment, { day: 'numeric', month: 'long' }), time: clock });
    },

    /**
     * Download a command's response as a file - delegates to QuickSiteAPI.
     *
     * For the commands that answer BYTES instead of a JSON envelope
     * (downloadBuild, downloadExport). A plain link cannot be used: this
     * surface needs an Authorization header as well as the session cookie.
     * There is no fallback implementation - without QuickSiteAPI there is no
     * token plumbing to hand-roll this against.
     *
     * @returns {Promise<{ok: boolean, status: number, data: Object|null, filename?: string}>}
     */
    async downloadFile(command, urlParams = [], queryParams = {}, opts = {}) {
        return window.QuickSiteAPI.downloadFile(command, urlParams, queryParams, opts);
    },

    /**
     * Change which project this user's panel edits - delegates to QuickSiteAPI.
     *
     * NOT a command: which project somebody has open is theirs, and changes
     * nothing of the project. It goes to the account door
     * (selectProject), and resolves with the same {ok, status, data} shape
     * apiRequest uses: a caller branches on res.ok and says a refusal with
     * QuickSiteAPI.doorSays(res).
     *
     * @returns {Promise<{ok: boolean, status: number, data: Object}>}
     */
    async setSelectedProject(projectId) {
        return window.QuickSiteAPI.setSelectedProject(projectId);
    },

    /**
     * Make an API request with file upload - delegates to QuickSiteAPI
     */
    async apiUpload(command, formData, urlParams = []) {
        return window.QuickSiteAPI.upload(command, formData, urlParams);
    },

    /**
     * Initialize category toggle functionality
     */
    initCategoryToggles() {
        document.querySelectorAll('.admin-category__header').forEach(header => {
            header.addEventListener('click', () => {
                const category = header.closest('.admin-category');
                category.classList.toggle('admin-category--open');
            });
        });
    },

    /**
     * Initialize form handling
     */
    initForms() {
        // Login form: plain server-side POST (username+password — the router
        // verifies credentials and holds the session; no JS pre-validation).

        // Command execution forms
        document.querySelectorAll('.admin-command-form').forEach(form => {
            form.addEventListener('submit', (e) => this.handleCommandSubmit(e));
        });
    },

    /**
     * A panel word by its key's whole path, its {name} parts filled: QSPanelWords.t() (core/panel-words.js), the
     * panel's one lookup. A word nothing hands shows its path.
     *
     * @param {string} path   e.g. 'commands.execute'
     * @param {Object} [params]
     * @returns {string}
     */
    t(path, params) {
        return QSPanelWords.t(path, params);
    },

    /**
     * How a project is shown wherever it is listed or named: "Name #id". A
     * project's id is drawn and its name is free, so two projects may share a
     * name and the id tells them apart. A project without a name of its own (the
     * server answers its id as the name) is shown by its id alone. The server's
     * twin is qs_project_label() (projectIdentity.php).
     *
     * @param {string} id
     * @param {?string} [name]
     * @returns {string}
     */
    projectLabel(id, name) {
        const pid = String(id || '');
        const label = (typeof name === 'string') ? name : '';
        return (label === '' || label === pid) ? pid : label + ' #' + pid;
    },

    /**
     * Why a project was not deleted, in the panel's words: one in use says what to do; any other refusal says what
     * the server answered.
     *
     * @param {object|null} result what deleteProject answered (apiRequest()), or null when nothing did
     * @param {string} label the project, as projectLabel() shows it
     */
    projectNotDeleted(result, label) {
        const answer = result && result.data;
        return answer && answer.code === 'project.busy'
            ? QSPanelWords.t('dashboard.projects.deleteBusy', { name: label })
            : (answer && answer.message) || QSPanelWords.t('dashboard.projects.deleteFailed');
    },

    /** The mark a starred project carries in a list. */
    PROJECT_STAR: '★',

    /**
     * The projects this account starred, kept for it by the user interface, which
     * layout.php hands the page. Starred projects come first in each project list;
     * a list stars only a project it lists.
     *
     * @returns {string[]}
     */
    starredProjects() {
        const list = window.QUICKSITE_CONFIG?.starredProjects;
        return Array.isArray(list) ? list.slice() : [];
    },

    /**
     * Whether the user interface keeps this account's stars: layout.php hands no list
     * where it keeps none, and then no page draws a star.
     *
     * @returns {boolean}
     */
    keepsStars() {
        return Array.isArray(window.QUICKSITE_CONFIG?.starredProjects);
    },

    /** @returns {boolean} */
    isProjectStarred(id) {
        return this.starredProjects().indexOf(String(id || '')) !== -1;
    },

    /**
     * Star or unstar a project (the account door's starProject). On success
     * the account's list becomes the server's answer and `quicksite:stars-changed`
     * fires on the document with it (event.detail.starred), so every list on the
     * page re-orders. A refusal changes nothing. Resolves with the request's
     * {ok, status, data}.
     *
     * @param {string} id
     * @param {boolean} starred
     */
    async setProjectStar(id, starred) {
        const res = await window.QuickSiteAPI.setProjectStar(id, starred);
        const list = res && res.ok ? res.data?.data?.stars : null;
        if (Array.isArray(list)) {
            if (window.QUICKSITE_CONFIG) window.QUICKSITE_CONFIG.starredProjects = list.slice();
            document.dispatchEvent(new CustomEvent('quicksite:stars-changed', { detail: { starred: list.slice() } }));
        }
        return res;
    },

    /**
     * A project list in its starred order: the starred projects first, then the
     * rest, each group in the order it came (the server's: by name, then id).
     *
     * @param {Array} items
     * @param {function(*): string} idOf  an item's project id
     * @returns {Array} a new array
     */
    starredFirst(items, idOf) {
        const starred = this.starredProjects();
        const isOn = (item) => starred.indexOf(String(idOf(item))) !== -1;
        return items.filter(isOn).concat(items.filter((item) => !isOn(item)));
    },

    /** How many projects a list shows with no search over it. */
    PROJECT_LIST_SHORT: 5,

    /**
     * What a search over a project list looks for: a project id may be typed as it is shown, after a #.
     *
     * @param {string} typed
     * @returns {string} '' when there is nothing to look for
     */
    projectQuery(typed) {
        return typed.trim().replace(/^#/, '').toLowerCase();
    },

    /**
     * The projects of a list whose id or name holds what a search looks for, in the order they came.
     *
     * @param {Array} items
     * @param {string} query  as projectQuery() answers it
     * @param {function(*): string} idOf  an item's project id
     * @param {function(*): string} nameOf  its name
     * @returns {Array} a new array
     */
    matchingProjects(items, query, idOf, nameOf) {
        return items.filter((item) => [idOf(item), nameOf(item)].some((text) => String(text || '').toLowerCase().includes(query)));
    },

    /** A project's label in a list: the star before it when the account starred it. */
    starredLabel(id, label) {
        return this.isProjectStarred(id) ? this.PROJECT_STAR + ' ' + label : label;
    },

    /**
     * Put a project <select> in its starred order. Each option's value is a project
     * id; the first pass keeps its label without the star (data-label) and its place
     * in the list as written (data-order), so each group stays in that order however
     * often the stars change. An option with no value (a placeholder) stays first. The
     * choice is kept, and a searchable select wrapping it is refreshed.
     *
     * @param {HTMLSelectElement} select
     */
    orderProjectSelect(select) {
        if (!select) return;
        const options = Array.from(select.options);
        const projects = options.filter((o) => o.value !== '');
        projects.forEach((o, i) => {
            if (o.dataset.label === undefined) o.dataset.label = o.textContent;
            if (o.dataset.order === undefined) o.dataset.order = String(i);
            o.textContent = this.starredLabel(o.value, o.dataset.label);
        });
        projects.sort((a, b) => Number(a.dataset.order) - Number(b.dataset.order));
        const chosen = select.value;
        options.filter((o) => o.value === '')
            .concat(this.starredFirst(projects, (o) => o.value))
            .forEach((o) => select.appendChild(o));
        select.value = chosen;
        if (select._qsPicker) select._qsPicker.refresh();
    },

    /**
     * Draw a star toggle for a project: ★ and the title "Unstar this project" when the
     * account starred it, ☆ and "Star this project" when not, aria-pressed to match.
     * Its name stays "Starred" (common.starred): a toggle says its state by
     * aria-pressed. With no project the toggle is disabled.
     *
     * @param {HTMLButtonElement} button
     * @param {?string} id
     */
    syncStarToggle(button, id) {
        if (!button) return;
        const on = !!id && this.isProjectStarred(id);
        button.textContent = on ? this.PROJECT_STAR : '☆';
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        button.setAttribute('aria-label', this.t('common.starred'));
        button.title = this.t(on ? 'common.unstarProject' : 'common.starProject');
        button.dataset.project = id || '';
        button.disabled = !id;
    },

    /**
     * Make a button a star toggle: a click stars or unstars the project it names
     * (`projectOf()` when given, else its data-project), and it redraws whenever
     * the account's stars change (`quicksite:stars-changed`) — until the page drops
     * the button (a list redrawn). A refused star says so in the panel's toast, in
     * the panel's words (QuickSiteAPI.doorSays()), and changes nothing.
     *
     * @param {HTMLButtonElement} button
     * @param {function(): ?string} [projectOf]
     */
    bindStarToggle(button, projectOf) {
        if (!button || button.dataset.starToggle === 'bound') return;
        button.dataset.starToggle = 'bound';
        const current = () => (projectOf ? projectOf() : button.dataset.project) || '';
        button.addEventListener('click', async () => {
            const id = current();
            if (!id) return;
            button.disabled = true;
            const res = await this.setProjectStar(id, !this.isProjectStarred(id));
            if (!res || !res.ok) {
                this.showToast(this.t('common.starFailed', { message: window.QuickSiteAPI.doorSays(res) }), 'error');
            }
            this.syncStarToggle(button, current());
        });
        const redraw = () => {
            if (!button.isConnected) {
                document.removeEventListener('quicksite:stars-changed', redraw);
                return;
            }
            this.syncStarToggle(button, current());
        };
        document.addEventListener('quicksite:stars-changed', redraw);
    },

    /**
     * Does executing this command warrant an "are you sure"?
     *
     * TWO sources, in this order:
     *
     *  1. The command's own `help` entry, handed over by command-form.js as
     *     `data-destructive` on the form. Driven by the spec, exactly like
     *     `data-binary-response` beside it — so declaring a command destructive
     *     is a help.php edit and nothing else, and a deleted command takes its
     *     flag with it.
     *  2. A naming convention, for everything the flag does not name.
     *
     * The convention exists because the list this replaced was SEVEN command
     * names of which FIVE no longer existed: it gated 2 live commands while a
     * dozen genuinely destructive ones ran with no prompt. A convention cannot
     * rot that way: a removed command simply stops existing. The flag covers what
     * a name does not reveal (transferOwnership, restoreBackup, setOAuthCredentials …).
     *
     * Reading flag OR convention means forgetting the flag on an obvious
     * `deleteFoo` is harmless.
     *
     * ⚠ This is a safety net, not a security control. Permissions authorise
     * every one of these commands server-side; the prompt only asks a human to
     * look twice.
     *
     * @param {string} command
     * @param {HTMLFormElement} [form]  the submitting form, for the help flag
     * @returns {boolean}
     */
    isDestructiveCommand(command, form) {
        if (form && form.dataset.destructive === '1') return true;
        return /^(delete|remove|clear|reset|purge)/i.test(command || '');
    },

    /**
     * Ask before a destructive command runs. A form that takes over the console's submit
     * calls this too, or its command never asks.
     *
     * @param {string} command
     * @param {HTMLFormElement} [form]  the submitting form, for the help flag
     * @returns {Promise<boolean>} true when it may run: not destructive, or the user said yes
     */
    async confirmDestructiveCommand(command, form) {
        if (!this.isDestructiveCommand(command, form)) return true;
        // A danger, as every question before a change that cannot be taken back: Cancel takes the focus, the verb is red.
        return this.confirm(this.t('commands.confirmDestructive.text'), {
            title: this.t('commands.confirmDestructive.question', { command: command }),
            type: 'danger',
            confirmText: this.t('common.execute')
        });
    },

    /**
     * Handle command form submission
     */
    async handleCommandSubmit(e) {
        e.preventDefault();
        
        const form = e.target;

        const command = form.dataset.command;
        const method = form.dataset.method || 'POST';
        const submitBtn = form.querySelector('[type="submit"]');
        const responseDiv = document.getElementById('command-response');
        
        // Check if this is a destructive command that needs confirmation
        if (!(await this.confirmDestructiveCommand(command, form))) {
            return;
        }
        
        // Collect form data
        const formData = new FormData(form);
        const data = {};
        const urlParams = [];
        
        // Check if this is a file upload
        let hasFile = false;
        for (const [key, value] of formData.entries()) {
            if (value instanceof File && value.size > 0) {
                hasFile = true;
                break;
            }
        }
        
        if (hasFile) {
            // Use FormData for file uploads
            QSDom.setButtonBusy(submitBtn, this.t('commands.uploading'));
            
            try {
                const result = await this.apiUpload(command, formData, urlParams);
                this.displayResponse(responseDiv, result);
                
                // Show toast notification
                if (result.ok) {
                    this.showToast(this.t('commands.executedMsg'), 'success');
                } else {
                    this.showToast(result.data?.message || this.t('commands.failedMsg'), 'error');
                }
            } catch (error) {
                this.displayResponse(responseDiv, {
                    ok: false,
                    status: 0,
                    data: { error: error.message }
                });
                this.showToast(this.t('common.errorDetail', { message: error.message }), 'error');
            }
            
            submitBtn.disabled = false;
            submitBtn.textContent = this.t('commands.execute');
        } else {
            // A secret travels in a body, never in an address (help marks the parameter, the form
            // marks its field). A GET has no body to carry it: nothing is sent, and the page says why.
            if (method === 'GET') {
                const secret = Array.from(form.querySelectorAll('[data-secret]')).find(field => field.value);
                if (secret) {
                    this.showToast(this.t('commands.secretNotInAddress', { name: secret.name }), 'error');
                    return;
                }
            }

            // Build JSON data
            for (const [key, value] of formData.entries()) {
                // A URL parameter (marked data-url-param) travels in the address, encoded
                // (urlSegments); its form marks a field its command decodes twice.
                const input = form.querySelector(`[name="${key}"]`);
                if (input?.dataset.urlParam !== undefined) {
                    if (value) urlParams.push(this.urlSegments(value, input.dataset.urlEncode));
                } else if (value) {
                    // Only JSON-parse for JSON editor fields and selects (e.g. booleans)
                    // Plain text inputs/textareas stay as strings to avoid type coercion bugs
                    if (input?.hasAttribute('data-json-editor') || input?.tagName === 'SELECT') {
                        try {
                            const parsed = JSON.parse(value);
                            // A node's id reads as a number and is none: 0.10 would be sent as 0.1, and
                            // 0.0 as 0. A number that does not write the same text again stays the text.
                            data[key] = typeof parsed === 'number' && String(parsed) !== value ? value : parsed;
                        } catch {
                            data[key] = value;
                        }
                    } else {
                        data[key] = value;
                    }
                }
            }
            
            if (command === 'editStyles') {
                data.preservePalette = false;
                if (formData.has('content')) data.content = formData.get('content');
            }

            QSDom.setButtonBusy(submitBtn, this.t('commands.executing'));
            
            try {
                // Streaming answers go through the authenticated download path. A saved export
                // answers with JSON and its download URL.
                const streams = form.dataset.binaryResponse === '1' || (command === 'exportProject' && !data.save);
                const result = streams
                    ? await this.downloadFile(command, urlParams, method === 'GET' ? data : {}, {
                        method, body: method === 'GET' ? null : data
                    })
                    : await this.apiRequest(
                        command,
                        method,
                        method === 'GET' ? null : data,
                        urlParams,
                        method === 'GET' ? data : {}
                    );

                // A successful download has no envelope to show — displayResponse
                // would print "null". Describe what was saved instead. Errors keep
                // their real envelope: a refusal IS JSON on these commands.
                this.displayResponse(
                    responseDiv,
                    (result.ok && result.filename)
                        ? { ok: true, status: result.status, data: { downloaded: result.filename } }
                        : result
                );
                
                // Show toast notification
                if (result.ok) {
                    let message = this.t('commands.executedMsg');
                    if (result.filename) {
                        message = this.t('commands.downloaded', { file: result.filename });
                    } else if (result.data?.code === 'route.skipped') {
                        message = this.t('commands.routeSkipped');
                    } else if (command === 'deleteTranslationKeys' && result.data?.data?.deleted_count === 0) {
                        message = this.t('commands.translationKeysAlreadyAbsent');
                    }
                    if (command === 'deleteComponent' && result.data?.data?.warnings?.length) {
                        this.showToast(this.t('commands.componentDeletedWithReferences'), 'warning');
                    } else {
                        this.showToast(message, 'success');
                    }
                    
                    // Dispatch custom event for command success
                    // This allows forms to react (e.g., refresh selects after deletion)
                    form.dispatchEvent(new CustomEvent('command-success', {
                        detail: { command, data, result: result.data }
                    }));
                } else {
                    this.showToast(result.data?.message || this.t('commands.failedMsg'), 'error');
                }
            } catch (error) {
                this.displayResponse(responseDiv, {
                    ok: false,
                    status: 0,
                    data: { error: error.message }
                });
                this.showToast(this.t('common.errorDetail', { message: error.message }), 'error');
            }
            
            submitBtn.disabled = false;
            submitBtn.textContent = this.t('commands.execute');
        }
    },

    /**
     * Display API response
     */
    displayResponse(container, result) {
        if (!container) return;
        
        const statusClass = result.ok ? 'admin-alert--success' : 'admin-alert--error';
        const statusText = this.t(result.ok ? 'common.status.success' : 'common.status.error');
        const responseJson = JSON.stringify(result.data, null, 2);

        QSDom.clear(container);
        container.appendChild(this._renderResponseAlert(statusClass, statusText, result.status));
        container.appendChild(this._renderResponseBody(responseJson));

        container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    },

    /** The status line above a command response. @returns {HTMLElement} */
    _renderResponseAlert(statusClass, statusText, status) {
        return QSDom.el('div', { class: 'admin-alert ' + statusClass }, [
            QSDom.el('strong', { text: statusText }),
            ' ' + this.t('commands.responseStatus', { status: status })
        ]);
    },

    /** The response JSON plus its copy button. @returns {HTMLElement} */
    _renderResponseBody(responseJson) {
        const copyBtn = QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--ghost',
            onclick: () => this.copyResponse(copyBtn)
        }, [
            QSDom.iconEl(window.QuickSiteUtils.ICON_PATHS.copy, 16),
            ' ' + this.t('common.copy')
        ]);

        return QSDom.el('div', { class: 'admin-code admin-code--response' }, [
            QSDom.el('div', { class: 'admin-code__header' }, [copyBtn]),
            // textContent, so a response carrying < or & shows the bytes the
            // server actually sent rather than being parsed as markup. This is
            // what escapeHtml() was doing by hand.
            QSDom.el('pre', { text: responseJson })
        ]);
    },

    /**
     * Copy command response to clipboard
     */
    copyResponse(button) {
        const pre = button.closest('.admin-code').querySelector('pre');
        if (pre && window.QuickSiteUtils) {
            window.QuickSiteUtils.copyToClipboard(pre.textContent, this.t('commands.responseCopied'));
        }
    },

    /**
     * Escape HTML to prevent XSS - delegates to QuickSiteUtils
     */
    escapeHtml(text) {
        return window.QuickSiteUtils.escapeHtml(text);
    },

    /**
     * Format JSON for display - delegates to QuickSiteUtils
     */
    formatJson(data) {
        return window.QuickSiteUtils.formatJson(data);
    },

    // ============================================
    // Helper API Methods for Dynamic Form Options
    // ============================================

    /**
     * Fetch data from admin helper API - delegates to QuickSiteAPI
     */
    async fetchHelperData(action, params = []) {
        return window.QuickSiteAPI.fetchHelper(action, params);
    },

    /**
     * Populate a select element with options (supports optgroups)
     */
    async populateSelect(selectElement, action, params = [], placeholder = this.t('commands.selectPlaceholder')) {
        if (!selectElement) return;
        
        // Show loading state
        selectElement.disabled = true;
        QSDom.setSelectPlaceholder(selectElement, placeholder);
        
        try {
            const options = await this.fetchHelperData(action, params);
            QSDom.setSelectPlaceholder(selectElement, placeholder);
            
            // Handle flat array or hierarchical structure
            if (Array.isArray(options)) {
                this.appendOptionsToSelect(selectElement, options);
            }
        } catch (error) {
            console.error('Failed to populate select:', error);
            const errorMsg = error.message || this.t('commands.errorLoadingOptions');
            QSDom.setSelectPlaceholder(selectElement, this.t('common.errorDetail', { message: errorMsg }));
        }
        
        selectElement.disabled = false;
    },
    
    /**
     * Recursively append options/optgroups to a select element
     */
    appendOptionsToSelect(parent, options) {
        options.forEach(opt => {
            if (opt.type === 'optgroup') {
                // Create optgroup
                const optgroup = document.createElement('optgroup');
                optgroup.label = opt.label;
                
                // Recursively add children
                if (opt.options && opt.options.length > 0) {
                    this.appendOptionsToSelect(optgroup, opt.options);
                }
                
                parent.appendChild(optgroup);
            } else {
                // Regular option
                const option = document.createElement('option');
                option.value = opt.value;
                option.textContent = opt.label;
                parent.appendChild(option);
            }
        });
    },

    // ============================================
    // Toast Notifications
    // ============================================

    /**
     * Show a toast notification - delegates to QuickSiteUtils, which
     * layout.php always loads before this file.
     */
    showToast(message, type = 'info', duration = null) {
        return window.QuickSiteUtils.showToast(message, type, duration);
    },

    // ============================================
    // Confirmation Dialogs
    // ============================================

    /**
     * Show a confirmation dialog - delegates to QuickSiteUtils, which
     * layout.php always loads before this file.
     */
    async confirm(message, options = {}) {
        return window.QuickSiteUtils.confirm(message, options);
    },

    // ============================================
    // JSON Editor Helper
    // ============================================

    /**
     * Initialize JSON editor for a textarea
     */
    initJsonEditor(textarea) {
        if (!textarea) return;

        const wrapper = document.createElement('div');
        wrapper.className = 'admin-json-editor';
        textarea.parentNode.insertBefore(wrapper, textarea);
        wrapper.appendChild(textarea);

        // Add toolbar
        const toolbar = this._renderJsonToolbar();
        wrapper.insertBefore(toolbar, textarea);

        // Add validation indicator
        const statusEl = toolbar.querySelector('.admin-json-editor__status');

        // An empty box is neither valid nor invalid. The live check below
        // already treats it that way; the two buttons say so plainly instead
        // of handing '' to JSON.parse and showing the browser's own
        // "unexpected end of data" error.
        const reportIfEmpty = () => {
            if (textarea.value.trim()) return false;
            this.setJsonStatus(statusEl, this.t('commands.jsonEditor.empty'), 'empty');
            return true;
        };

        // Format button
        toolbar.querySelector('[data-action="format"]').addEventListener('click', () => {
            if (reportIfEmpty()) return;
            try {
                const parsed = JSON.parse(textarea.value);
                textarea.value = JSON.stringify(parsed, null, 2);
                this.setJsonStatus(statusEl, this.t('commands.jsonEditor.valid'), 'success');
            } catch (e) {
                this.setJsonStatus(statusEl,
                    this.t('commands.jsonEditor.invalid', { message: e.message }), 'error');
            }
        });

        // Validate button
        toolbar.querySelector('[data-action="validate"]').addEventListener('click', () => {
            if (reportIfEmpty()) return;
            try {
                JSON.parse(textarea.value);
                this.setJsonStatus(statusEl, this.t('commands.jsonEditor.valid'), 'success');
            } catch (e) {
                this.setJsonStatus(statusEl,
                    this.t('commands.jsonEditor.invalidShort', { message: e.message }), 'error');
            }
        });

        // Real-time validation on input
        textarea.addEventListener('input', () => {
            if (!textarea.value.trim()) {
                statusEl.textContent = '';
                return;
            }
            try {
                JSON.parse(textarea.value);
                this.setJsonStatus(statusEl, '✓', 'success');
            } catch {
                this.setJsonStatus(statusEl, '✗', 'error');
            }
        });
    },

    /**
     * The JSON editor's Format / Validate bar plus its status slot.
     * Buttons keep their data-action hooks — initJsonEditor binds by selector.
     * @returns {HTMLElement}
     */
    _renderJsonToolbar() {
        const btn = (action, label) => QSDom.el('button', {
            type: 'button',
            class: 'admin-btn',
            dataset: { action: action },
            text: label
        });
        return QSDom.el('div', { class: 'admin-json-editor__toolbar' }, [
            btn('format', this.t('commands.jsonEditor.format')),
            btn('validate', this.t('common.validate')),
            QSDom.el('span', { class: 'admin-json-editor__status' })
        ]);
    },

    /**
     * Set JSON editor status
     */
    setJsonStatus(el, message, type) {
        el.textContent = message;
        el.className = `admin-json-editor__status admin-json-editor__status--${type}`;
    },

    // ============================================
    // Keyboard Shortcuts
    // ============================================

    /**
     * Initialize keyboard shortcuts
     */
    initKeyboardShortcuts() {
        document.addEventListener('keydown', (e) => {
            if (!this.getPref('shortcuts', true)) return;
            
            // Don't trigger when typing in inputs
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA' || e.target.tagName === 'SELECT') {
                // Allow Escape to blur inputs
                if (e.key === 'Escape') {
                    e.target.blur();
                }
                return;
            }

            // ? - Show shortcuts help
            if (e.key === '?' || (e.shiftKey && e.key === '/')) {
                e.preventDefault();
                this.showShortcutsHelp();
                return;
            }

            // g + key combinations (vim-style navigation)
            if (e.key === 'g' && !e.ctrlKey && !e.metaKey) {
                this.waitingForG = true;
                setTimeout(() => { this.waitingForG = false; }, 1000);
                return;
            }

            if (this.waitingForG) {
                this.waitingForG = false;
                switch (e.key) {
                    case 'd': // go to dashboard
                        window.location.href = this.config.adminBase + '/dashboard';
                        break;
                    case 'c': // go to commands
                        window.location.href = this.config.adminBase + '/command';
                        break;
                    case 'h': // go to history
                        window.location.href = this.config.adminBase + '/command?tab=history';
                        break;
                    case 's': // go to settings
                        window.location.href = this.config.adminBase + '/settings';
                        break;
                }
                return;
            }

            // / - Focus search input
            if (e.key === '/' && !e.ctrlKey) {
                const searchInput = document.querySelector('.admin-input[type="text"][placeholder*="Search"], #command-search, #search-input');
                if (searchInput) {
                    e.preventDefault();
                    searchInput.focus();
                }
                return;
            }

            // Escape - Close modals/panels
            if (e.key === 'Escape') {
                const modal = document.querySelector('.admin-modal-overlay--visible');
                if (modal) {
                    modal.querySelector('.admin-modal-dialog__cancel')?.click();
                }
                const nodeDetails = document.getElementById('node-details');
                if (nodeDetails && nodeDetails.style.display !== 'none') {
                    nodeDetails.style.display = 'none';
                }
            }
        });
    },

    /**
     * One `<kbd>g</kbd> <kbd>d</kbd> <span>Dashboard</span>` row.
     * @param {string[]} keys
     * @param {string} label
     * @returns {HTMLElement}
     */
    _renderShortcutRow(keys, label) {
        const children = [];
        keys.forEach(k => {
            children.push(QSDom.el('kbd', { text: k }));
            children.push(' ');
        });
        children.push(QSDom.el('span', { text: label }));
        return QSDom.el('div', { class: 'admin-shortcut' }, children);
    },

    /**
     * The keyboard-shortcuts help dialog.
     *
     * ⚠ The rows are written from what initKeyboardShortcuts ACTUALLY binds.
     * The markup this replaced listed `g s → Structure` and `g t → Settings`;
     * the switch has no `t` case at all, and its `s` case goes to /settings. So
     * the panel documented one shortcut that does nothing and mislabelled
     * another. The documentation follows the behaviour, not the other way
     * round: the bindings are as initKeyboardShortcuts has them.
     *
     * @param {HTMLElement} closeBtn  its × (QSControls.close), at the top right
     * @returns {HTMLElement}
     */
    _renderShortcutsModal(closeBtn) {
        const nav = QSDom.el('div', { class: 'admin-shortcut-group' }, [
            QSDom.el('h4', { text: this.t('shortcuts.navGroup') }),
            this._renderShortcutRow(['g', 'd'], this.t('nav.dashboard')),
            this._renderShortcutRow(['g', 'c'], this.t('nav.commands')),
            this._renderShortcutRow(['g', 'h'], this.t('nav.history')),
            this._renderShortcutRow(['g', 's'], this.t('nav.settings'))
        ]);

        const actions = QSDom.el('div', { class: 'admin-shortcut-group' }, [
            QSDom.el('h4', { text: this.t('shortcuts.actionsGroup') }),
            this._renderShortcutRow(['/'], this.t('shortcuts.focusSearch')),
            this._renderShortcutRow(['?'], this.t('shortcuts.showHelp')),
            this._renderShortcutRow([this.t('shortcuts.keyEscape')], this.t('shortcuts.closeModal'))
        ]);

        return QSDom.el('div', {
            class: 'admin-modal-dialog admin-modal-dialog--shortcuts',
            role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'admin-shortcuts-title'
        }, [
            closeBtn,
            QSDom.el('div', { class: 'admin-modal-dialog__content' }, [
                QSDom.el('h3', { class: 'admin-modal-dialog__title', id: 'admin-shortcuts-title', text: this.t('shortcuts.title') }),
                QSDom.el('div', { class: 'admin-shortcuts-grid' }, [nav, actions])
            ])
        ]);
    },

    /**
     * The keyboard-shortcuts help, in the panel's one modal (QuickSiteUtils.openModal): its × at the top right, and
     * Escape and the backdrop close it, the focus given back where it was.
     */
    showShortcutsHelp() {
        let shown = null;
        const close = () => {
            if (!shown) return;
            const s = shown;
            shown = null;
            s.close();
        };
        const closeBtn = window.QSControls.close(null, close);
        const modal = this._renderShortcutsModal(closeBtn);
        shown = window.QuickSiteUtils.openModal(modal, {
            focusable: () => [closeBtn],
            first: closeBtn,
            dismiss: close
        });
    },

};

// The page above is parsed (this file is in the footer): its marks and its menu are set before any
// script starts on DOMContentLoaded.
QuickSiteAdmin.filterByPermissions();
QuickSiteAdmin.applyMenuGroups();

// Initialize when DOM is ready. A page's script that awaits permissionsReady goes on once the panel is
// set up, after every other script's start.
QuickSiteAdmin.permissionsReady = new Promise((resolve) => {
    document.addEventListener('DOMContentLoaded', () => {
        QuickSiteAdmin.init();
        resolve();
    });
});

// Export for use in other scripts
window.QuickSiteAdmin = QuickSiteAdmin;
