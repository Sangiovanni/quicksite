/**
 * Dashboard Page JavaScript
 * 
 * Handles dashboard statistics, sitemap display, project management,
 * and My total space with its Manage Space.
 */

(function() {
    'use strict';

    // ========================================================================
    // Module State
    // ========================================================================
    
    let currentProject = null;
    let allProjects = [];
    let restoreTargetProject = null; // the project whose backups the restore modal is showing
    let manageSpaceLoaded = false;

    // ========================================================================
    // Helper Functions
    // ========================================================================

    /** Can this page run `command` now: the panel's one rule, QuickSiteAdmin.canRun() (permission and a project). */
    function canRun(command) {
        return window.QuickSiteAdmin.canRun(command);
    }

    /**
     * How long ago a backup was made, from its time in seconds (listBackups' `created`), in the panel's language: just
     * now, then minutes, hours and days ago, then its date once it is a week old.
     */
    function backupAge(created) {
        const at = Number(created) || 0;
        const seconds = Math.floor(Date.now() / 1000) - at;
        if (seconds < 60) return QSPanelWords.t('dashboard.projects.justNow');
        const ago = new Intl.RelativeTimeFormat(QSPanelWords.lang, { numeric: 'always' });
        if (seconds < 3600) return ago.format(-Math.floor(seconds / 60), 'minute');
        if (seconds < 86400) return ago.format(-Math.floor(seconds / 3600), 'hour');
        if (seconds < 604800) return ago.format(-Math.floor(seconds / 86400), 'day');
        return QSPanelWords.date(at * 1000, { year: 'numeric', month: 'short', day: 'numeric' });
    }

    // The coverage badge, the flags and the route tree are the Sitemap page's too: QSSitemapTree (core/sitemap-tree.js).

    /**
     * One route row — a link carrying its icon, name, path and the
     * external-link marker.
     * @returns {HTMLElement}
     */
    function _renderRouteLink(url, name, routePath, cls, depth, iconPath, iconCls) {
        const a = QSDom.el('a', {
            href: url,
            target: '_blank',
            class: cls,
            title: url,
            style: '--depth: ' + depth
        }, [
            QSDom.iconEl(iconPath, 14, iconCls),
            QSDom.el('span', { class: 'sitemap__route-name', text: name }),
            QSDom.el('span', { class: 'sitemap__route-path', text: routePath }),
            QSDom.iconEl(QuickSiteUtils.ICON_PATHS.externalLink, 12, 'sitemap__route-external')
        ]);
        return a;
    }

    /**
     * Render the route tree.
     *
     * Returns a DocumentFragment rather than one element because a level of
     * the tree is a SIBLING LIST — the markup this replaces concatenated
     * siblings into a string with no wrapper, and adding one would change the
     * CSS the sitemap depends on.
     *
     * @returns {DocumentFragment}
     */
    function renderRouteTree(tree, lang, depth = 0) {
        const frag = document.createDocumentFragment();
        const entries = Object.entries(tree).filter(([key]) => key !== '_route');

        entries.sort(([a], [b]) => {
            if (a === 'home') return -1;
            if (b === 'home') return 1;
            return a.localeCompare(b, QSPanelWords.lang);
        });

        entries.forEach(([name, node]) => {
            const route = node._route;
            const children = Object.entries(node).filter(([key]) => key !== '_route');
            const hasChildren = children.length > 0;
            const isHome = name === 'home';

            if (!route) return;

            const url = route.urls[lang] || route.urls['default'];
            const routePath = route.path;

            if (hasChildren) {
                const isExpanded = depth === 0;
                const toggle = QSDom.el('button', {
                    class: 'sitemap__tree-toggle',
                    type: 'button',
                    'aria-label': QSPanelWords.t('dashboard.sitemap.toggle')
                }, [QSDom.iconEl(QuickSiteUtils.ICON_PATHS.chevronRight, 12)]);

                const header = QSDom.el('div', { class: 'sitemap__tree-header' }, [
                    toggle,
                    _renderRouteLink(url, name, routePath,
                        'sitemap__route sitemap__route--parent', depth,
                        QuickSiteUtils.ICON_PATHS.folder, 'sitemap__route-icon')
                ]);

                const kids = QSDom.el('div', { class: 'sitemap__tree-children' }, [
                    renderRouteTree(node, lang, depth + 1)
                ]);

                frag.appendChild(QSDom.el('div', {
                    class: 'sitemap__tree-node' + (isExpanded ? ' sitemap__tree-node--open' : ''),
                    style: '--depth: ' + depth
                }, [header, kids]));
            } else {
                frag.appendChild(_renderRouteLink(url, name, routePath,
                    'sitemap__route sitemap__route--leaf', depth,
                    isHome ? QuickSiteUtils.ICON_PATHS.home : QuickSiteUtils.ICON_PATHS.file,
                    'sitemap__route-icon'));
            }
        });

        return frag;
    }

    /**
     * The counts line above the sitemap: URLs, routes, and either the language
     * count or the "single language" badge.
     * @returns {HTMLElement}
     */
    function _renderSitemapSummary(data, routes, languages, multilingual) {
        const dot = () => QSDom.el('span', { class: 'sitemap__divider', text: '\u2022' });
        const children = [
            QSDom.el('span', {
                class: 'sitemap__total',
                text: QSPanelWords.count('dashboard.sitemap.urlCount', data.totalUrls)
            }),
            dot(),
            QSDom.el('span', { text: QSPanelWords.count('dashboard.sitemap.routeCount', routes.length) }),
            dot(),
            multilingual
                ? QSDom.el('span', {
                    text: QSPanelWords.count('dashboard.sitemap.languageCount', languages.length)
                })
                : QSDom.el('span', {
                    class: 'badge',
                    text: QSPanelWords.t('dashboard.sitemap.monolingual')
                })
        ];
        return QSDom.el('div', { class: 'sitemap__summary' }, children);
    }

    /**
     * One collapsible language block of the sitemap: its header (flag, name,
     * default badge, page count, coverage) and its route tree.
     * @returns {HTMLElement}
     */
    function _renderSitemapLanguage(lang, isDefault, languageNames, coverage, routeTree, routes) {
        const langName = languageNames[lang] || lang.toUpperCase();
        const coveragePercent = coverage[lang]?.coverage_percent ?? null;

        // A button, so a keyboard opens and folds the block as a click does; aria-expanded says which it is.
        const header = QSDom.el('button', {
            type: 'button',
            class: 'sitemap__lang-header',
            'aria-expanded': isDefault ? 'true' : 'false',
            dataset: { toggleLang: lang }
        }, [
            QSDom.iconEl(QuickSiteUtils.ICON_PATHS.chevronRight, 16, 'sitemap__lang-toggle'),
            QSDom.el('span', { text: QSSitemapTree.flagEmoji(lang) }),
            QSDom.el('span', { text: langName }),
            isDefault
                ? QSDom.el('span', { class: 'badge', text: QSPanelWords.t('dashboard.sitemap.default') })
                : null,
            QSDom.el('span', {
                class: 'sitemap__lang-count',
                text: QSPanelWords.count('dashboard.sitemap.pageCount', routes.length)
            }),
            coveragePercent !== null
                ? QSDom.el('span', {
                    class: QSSitemapTree.coverageClass(coveragePercent),
                    text: QSPanelWords.number(coveragePercent / 100, { style: 'percent', maximumFractionDigits: 2 })
                })
                : null
        ]);

        const routesBox = QSDom.el('div', {
            class: 'sitemap__routes'
        }, [renderRouteTree(routeTree, lang)]);

        // The default language is the one that starts open.
        return QSDom.el('div', {
            class: 'sitemap__lang' + (isDefault ? ' sitemap__lang--open' : ''),
            dataset: { lang: lang }
        }, [header, routesBox]);
    }

    // ========================================================================
    // The page's dialogs
    // ========================================================================

    /**
     * Each dialog of this page is a box drawn in the template, hidden, and shown in the panel's one modal
     * (QuickSiteUtils.openModal): Escape, a click on the backdrop, its × and its Cancel close it, and the focus goes back
     * to what opened it. The handle of each one open, by its box's id.
     */
    const dialogsShown = new Map();

    /** Show the page's dialog `id`, filled already, the focus on `first`; nothing when it is open already. */
    function openDialog(id, first) {
        if (dialogsShown.has(id)) return;
        const box = document.getElementById(id);
        dialogsShown.set(id, QuickSiteUtils.openModal(box, {
            focusable: () => QuickSiteUtils.focusables(box),
            first: first,
            dismiss: () => closeDialog(id)
        }));
    }

    /** Close the page's dialog `id` if it is open: every way out of a dialog comes here. */
    function closeDialog(id) {
        const shown = dialogsShown.get(id);
        if (!shown) return;
        dialogsShown.delete(id);
        shown.close();
    }

    /** Close every dialog of the page that is open, the newest first. */
    function closeAllModals() {
        Array.from(dialogsShown.keys()).reverse().forEach(closeDialog);
    }

    // ========================================================================
    // Dashboard Stats
    // ========================================================================

    async function loadDashboardStats() {
        try {
            const hp = canRun;

            // getRoutes was the one stat call with no gate at all — not even a
            // permission check — so it fired for every account on every load.
            if (hp('getRoutes')) {
                const routesResult = await QuickSiteAdmin.apiRequest('getRoutes');
                if (routesResult.ok) {
                    document.getElementById('stat-routes').textContent = QSPanelWords.number(routesResult.data.data?.count || 0);
                }
            }

            if (hp('listPages')) {
                const pagesResult = await QuickSiteAdmin.apiRequest('listPages');
                if (pagesResult.ok) {
                    document.getElementById('stat-pages').textContent = QSPanelWords.number(pagesResult.data.data?.count || 0);
                }
            }

            if (hp('listComponents')) {
                const componentsResult = await QuickSiteAdmin.apiRequest('listComponents');
                if (componentsResult.ok) {
                    document.getElementById('stat-components').textContent = QSPanelWords.number(componentsResult.data.data?.count || 0);
                }
            }

            if (hp('getLangList')) {
                const langResult = await QuickSiteAdmin.apiRequest('getLangList');
                if (langResult.ok) {
                    document.getElementById('stat-languages').textContent = QSPanelWords.number(langResult.data.data?.languages?.length || 1);
                }
            }
        } catch (error) {
            console.error('Failed to load stats:', error);
        }
    }

    // ========================================================================
    // Site Map
    // ========================================================================

    async function loadSiteMap() {
        const container = document.getElementById('sitemap-container');

        try {
            const [sitemapResult, validationResult] = await Promise.all([
                QuickSiteAdmin.apiRequest('getSiteMap'),
                QuickSiteAdmin.apiRequest('validateTranslations')
            ]);
            
            if (!sitemapResult.ok || !sitemapResult.data?.data) {
                throw new Error(sitemapResult.data?.message || 'Failed to load sitemap');
            }
            
            const data = sitemapResult.data.data;
            const coverage = validationResult.ok ? validationResult.data?.data?.validation_results : {};
            const multilingual = data.multilingual || false;
            const defaultLang = data.defaultLang || 'en';
            const languages = data.languages || [];
            const languageNames = data.languageNames || {};
            const routes = data.routes || [];
            
            const routeTree = QSSitemapTree.buildRouteTree(routes);

            const root = QSDom.el('div', { class: 'sitemap' }, [
                _renderSitemapSummary(data, routes, languages, multilingual)
            ]);

            if (multilingual) {
                const sortedLangs = [...languages].sort((a, b) => {
                    if (a === defaultLang) return -1;
                    if (b === defaultLang) return 1;
                    return a.localeCompare(b, QSPanelWords.lang);
                });

                const langsBox = QSDom.el('div', { class: 'sitemap__languages' });
                sortedLangs.forEach((lang) => {
                    langsBox.appendChild(_renderSitemapLanguage(
                        lang, lang === defaultLang, languageNames, coverage,
                        routeTree, routes
                    ));
                });
                root.appendChild(langsBox);
            } else {
                root.appendChild(QSDom.el('div', {
                    class: 'sitemap__routes sitemap__routes--flat'
                }, [renderRouteTree(routeTree, 'default')]));
            }

            QSDom.clear(container);
            container.appendChild(root);

            // Event delegation for toggles
            container.addEventListener('click', function(e) {
                const header = e.target.closest('[data-toggle-lang]');
                if (header) {
                    e.preventDefault();
                    e.stopPropagation();
                    const langEl = header.closest('.sitemap__lang');
                    if (langEl) {
                        const open = langEl.classList.toggle('sitemap__lang--open');
                        header.setAttribute('aria-expanded', open ? 'true' : 'false');
                    }
                }

                const treeToggle = e.target.closest('.sitemap__tree-toggle');
                if (treeToggle) {
                    e.preventDefault();
                    e.stopPropagation();
                    const nodeEl = treeToggle.closest('.sitemap__tree-node');
                    if (nodeEl) {
                        nodeEl.classList.toggle('sitemap__tree-node--open');
                    }
                }
            });

        } catch (error) {
            console.error('Failed to load sitemap:', error);
            QSDom.clear(container);
            container.appendChild(_renderEmpty(QSPanelWords.t('dashboard.sitemap.error'), true));
        }
    }

    // ========================================================================
    // The Edited Project
    // ========================================================================

    /** The project you edit, as the page was served it: My total space's rows load apart from the project list, and may draw first. */
    function editedProjectId() {
        return currentProject || (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.currentProject) || null;
    }

    /** A project of listProjects' answer, by id, or null. */
    function projectById(id) {
        return allProjects.find(p => p.project === id) || null;
    }

    /** "Name #id" for a project id (the id alone when it is not in the list). */
    function labelOf(id) {
        const p = projectById(id);
        return QuickSiteAdmin.projectLabel(id, p ? p.name : null);
    }

    /** Rename is the OWNER's (renameProject is owner-only): the button follows your role on the edited project. */
    function _syncRenameButton() {
        const btn = document.getElementById('btn-rename-project');
        if (!btn) return;
        const p = projectById(currentProject);
        btn.disabled = !(p && p.my_role === 'owner');
    }

    /** The panel's spinner-plus-label loading block. @returns {HTMLElement} */
    function _renderLoading(text) {
        const spinner = QSDom.el('span', { class: 'admin-spinner' });
        return QSDom.el('div', { class: 'admin-loading' }, [spinner, ' ' + text]);
    }

    /** The "nothing here" block. @returns {HTMLElement} */
    function _renderEmpty(text, pad) {
        return QSDom.el('div',
            pad ? { class: 'admin-empty', style: 'padding: var(--space-lg);' }
                : { class: 'admin-empty' },
            [QSDom.el('p', { text: text })]);
    }

    async function loadProjectManager() {
        const infoContainer = document.getElementById('current-project-info');

        // The dashboard reflects the project you are EDITING (selected_project).
        // listProjects is membership-filtered (my_role) and lists no privileged project.
        currentProject = (window.QUICKSITE_CONFIG && window.QUICKSITE_CONFIG.currentProject) || null;

        let listResult;
        try {
            listResult = await QuickSiteAdmin.apiRequest('listProjects');
        } catch (error) {
            console.error('Failed to load project manager:', error);
            listResult = { ok: false };
        }
        allProjects = (listResult.ok && listResult.data?.data?.projects) ? listResult.data.data.projects : [];

        QSDom.clear(infoContainer);

        // 0-membership empty state — no doomed project-scoped calls (they'd 400/403).
        if (allProjects.length === 0) {
            infoContainer.appendChild(_renderProjectManagerEmpty());
            _setProjectActionsEnabled(false);
            _syncRenameButton();
            return;
        }

        // Default the edited project when the client emitted none / a stale one.
        if (!currentProject || !projectById(currentProject)) {
            currentProject = allProjects[0].project;
        }
        const edited = projectById(currentProject) || allProjects[0];
        infoContainer.appendChild(_renderProjectChip(edited));

        _setProjectActionsEnabled(true);
        _syncRenameButton();
    }

    /** The page's first line: the edited project's star, its name, that you edit it, and your role on it. @returns {HTMLElement} */
    function _renderProjectChip(edited) {
        const star = QSDom.el('button', { type: 'button', class: 'admin-btn admin-btn--ghost admin-project-star', id: 'btn-star-project' });
        QuickSiteAdmin.syncStarToggle(star, edited.project);
        QuickSiteAdmin.bindStarToggle(star);
        return QSDom.el('div', { class: 'dashboard-current__line' }, [
            star,
            QSDom.el('span', { class: 'dashboard-current__name', text: QuickSiteAdmin.projectLabel(edited.project, edited.name) }),
            _renderCopyIdButton(edited.project),
            QSDom.el('span', { class: 'badge', text: QSPanelWords.t('dashboard.projects.editing') }),
            edited.my_role ? QSDom.el('span', { class: 'members-role-chip members-role-chip--' + edited.my_role, text: QuickSiteUtils.roleName(edited.my_role) }) : null,
        ]);
    }

    /** A button copying the project's id: what someone types to ask to join it. @returns {HTMLElement} */
    function _renderCopyIdButton(projectId) {
        const label = QSPanelWords.t('nav.copyProjectId');
        return QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--ghost admin-btn--icon-only',
            title: label,
            'aria-label': label,
            onClick: function () {
                window.QuickSiteUtils.copyToClipboard(projectId, QSPanelWords.t('nav.projectIdCopied'));
            },
        }, [QSDom.svgIcon('M8 8h12v12H8zM16 8V4H4v12h4', 14)]);
    }

    /** The same line for an account in no project yet. @returns {HTMLElement} */
    function _renderProjectManagerEmpty() {
        return QSDom.el('div', {}, [
            QSDom.el('div', { class: 'dashboard-current__line', text: QSPanelWords.t('dashboard.projects.noProjects') }),
            QSDom.el('div', { class: 'dashboard-current__hint', text: QSPanelWords.t('dashboard.projects.noProjectsHint') }),
        ]);
    }

    // Only the project-SCOPED actions depend on having a project. `btn-create-project`
    // and `btn-import-project` are GLOBAL (create / create-from-archive) — a member of
    // nothing must still be able to make or import their first project.
    function _setProjectActionsEnabled(enabled) {
        ['btn-clone-project', 'btn-backup-project', 'btn-restore-backup',
         'btn-export-project'].forEach(id => {
            const b = document.getElementById(id);
            if (b) b.disabled = !enabled;
        });
    }

    // ========================================================================
    // Storage Overview
    // ========================================================================

    /**
     * A project's bin, in My total space: that list is the projects you own, and deleting one is
     * the owner's (the server authorizes the project in the URL marker). One question names the
     * project, what goes with it, and whether it is the one you are editing; then the page reloads,
     * as a project gone leaves the header's list, this list and the Members counts.
     *
     * @returns {HTMLElement}
     */
    function _renderDeleteProjectButton(project) {
        const label = QuickSiteAdmin.projectLabel(project.project, project.name);
        const button = QSControls.bin(QSPanelWords.t('dashboard.projects.deleteNamed', { name: label }), null,
            { focusKey: 'project-delete:' + project.project });

        button.addEventListener('click', async function () {
            let question = QSPanelWords.t('dashboard.projects.deleteConfirmNamed', { name: label });
            if (project.project === editedProjectId()) {
                question += '\n\n' + QSPanelWords.t('dashboard.projects.deleteConfirmEditing');
            }
            const confirmed = await QuickSiteAdmin.confirm(question, {
                title: QSPanelWords.t('dashboard.projects.deleteTitle'),
                type: 'danger',
                confirmText: QSPanelWords.t('dashboard.projects.deleteBtn'),
                confirmClass: 'danger'
            });
            if (!confirmed) return;

            this.disabled = true;
            try {
                // Target the project being deleted via the URL marker (opts.project); the server
                // authorizes THAT project (owner-only) and refuses if the body name disagrees.
                const result = await QuickSiteAdmin.apiRequest('deleteProject', 'DELETE', {
                    name: project.project,
                    confirm: true
                }, [], {}, { project: project.project });
                if (result.ok) {
                    reloadWithMessage(QSPanelWords.t('dashboard.projects.deleted'));
                    return;
                }
                QuickSiteAdmin.showToast(result.data?.message || QSPanelWords.t('dashboard.projects.deleteFailed'), 'error');
            } catch (error) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.deleteFailed'), 'error');
            }
            this.disabled = false;
        });
        return button;
    }

    /**
     * A row's name: another project's switches to it, after one question; the edited project's
     * is only its name. The same write as the header's list, panel state and not a command.
     *
     * @returns {HTMLElement}
     */
    function _renderProjectRowName(project) {
        const label = QuickSiteAdmin.projectLabel(project.project, project.name);
        if (project.project === editedProjectId()) {
            return QSDom.el('span', { class: 'owner-space__project-name', text: label, title: label });
        }
        const name = QSDom.el('button', {
            type: 'button',
            class: 'owner-space__project-name owner-space__project-switch',
            text: label,
            title: QSPanelWords.t('dashboard.projects.switchNamed', { name: label }),
        });
        name.addEventListener('click', async function () {
            const confirmed = await QuickSiteAdmin.confirm(
                QSPanelWords.t('dashboard.projects.switchConfirmNamed', { name: label }),
                { title: QSPanelWords.t('dashboard.projects.switch'), confirmText: QSPanelWords.t('dashboard.projects.switchBtn') }
            );
            if (!confirmed) return;
            this.disabled = true;
            try {
                const result = await QuickSiteAdmin.setSelectedProject(project.project);
                if (result.ok) {
                    reloadWithMessage(QSPanelWords.t('dashboard.projects.switched', { name: label }));
                    return;
                }
                QuickSiteAdmin.showToast(result.data?.message || QSPanelWords.t('dashboard.projects.switchFailed'), 'error');
            } catch (error) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.switchFailed'), 'error');
            }
            this.disabled = false;
        });
        return name;
    }

    /**
     * One row in the owner-space project list. Returns ONE element.
     * Built with createElement + textContent: project names are user-authored.
     */
    function _renderOwnerSpaceRow(project, grandTotal) {
        const row = document.createElement('div');
        row.className = 'owner-space__project';

        row.appendChild(_renderProjectRowName(project));

        const bar = document.createElement('span');
        bar.className = 'owner-space__project-bar';
        const fill = document.createElement('span');
        fill.className = 'owner-space__project-fill';
        const pct = grandTotal > 0 ? (project.total / grandTotal) * 100 : 0;
        fill.style.width = pct > 0 ? Math.max(pct, 1) + '%' : '0%';
        bar.appendChild(fill);
        row.appendChild(bar);

        const size = document.createElement('span');
        size.className = 'owner-space__project-size';
        size.textContent = QuickSiteUtils.formatSize(project.total);
        row.appendChild(size);
        row.appendChild(_renderDeleteProjectButton(project));

        // Backup/export counts only when there is something to say.
        const extras = [];
        if (project.backups?.count) {
            extras.push(QSPanelWords.count('dashboard.storage.backupCount', project.backups.count));
        }
        if (project.exports?.count) {
            extras.push(QSPanelWords.count('dashboard.storage.exportCount', project.exports.count));
        }
        if (extras.length) {
            const meta = document.createElement('span');
            meta.className = 'owner-space__project-meta';
            meta.textContent = extras.join(' · ');
            row.appendChild(meta);
        }

        return row;
    }

    // My total space lists its five largest projects (the answer comes largest
    // first), every one after "Show all", or every match of its search; the total,
    // the bar and the legend always count every project owned.
    const OWNER_SPACE_TOP = 5;
    let ownerSpaceRows = [];
    let ownerSpaceGrandTotal = 0;
    let ownerSpaceExpanded = false;

    /** The rows My total space shows now, with its search, its button and its no-match line. */
    function renderOwnerSpaceRows() {
        const list = document.getElementById('owner-space-projects');
        if (!list) return;
        const searchWrap = document.getElementById('owner-space-search-wrap');
        const search = document.getElementById('owner-space-search');
        const more = document.getElementById('owner-space-more');
        const noMatch = document.getElementById('owner-space-no-match');
        const many = ownerSpaceRows.length > OWNER_SPACE_TOP;
        const typed = many && search ? search.value.trim() : '';
        // a project id may be typed as it is shown, after a #
        const query = typed.replace(/^#/, '').toLowerCase();
        let shown;
        if (query !== '') {
            shown = ownerSpaceRows.filter(p => String(p.project || '').toLowerCase().includes(query)
                || String(p.name || '').toLowerCase().includes(query));
        } else {
            shown = (ownerSpaceExpanded || !many) ? ownerSpaceRows : ownerSpaceRows.slice(0, OWNER_SPACE_TOP);
        }
        list.replaceChildren(...shown.map(p => _renderOwnerSpaceRow(p, ownerSpaceGrandTotal)));
        if (searchWrap) searchWrap.hidden = !many;
        if (noMatch) {
            noMatch.hidden = !(query !== '' && shown.length === 0);
            noMatch.textContent = noMatch.hidden ? ''
                : QSPanelWords.t('dashboard.storage.noMatch', { query: typed });
        }
        if (more) {
            more.hidden = !many || query !== '';
            more.textContent = ownerSpaceExpanded
                ? QSPanelWords.t('dashboard.storage.showTop', { n: QSPanelWords.number(OWNER_SPACE_TOP) })
                : QSPanelWords.t('dashboard.storage.showAll', { n: QSPanelWords.number(ownerSpaceRows.length) });
            more.setAttribute('aria-expanded', ownerSpaceExpanded ? 'true' : 'false');
        }
    }

    /** My total space's search and its Show all / Show the 5 largest button. */
    function setupOwnerSpaceList() {
        const search = document.getElementById('owner-space-search');
        if (search) search.addEventListener('input', renderOwnerSpaceRows);
        const more = document.getElementById('owner-space-more');
        if (more) {
            more.addEventListener('click', () => {
                ownerSpaceExpanded = !ownerSpaceExpanded;
                renderOwnerSpaceRows();
            });
        }
    }

    /**
     * Owner-wide space usage — every project the caller OWNS, above the
     * per-project overview. Loaded independently so a slow disk walk never
     * blocks the rest of the dashboard.
     */
    async function loadOwnerSpaceUsage(refresh) {
        const section = document.getElementById('owner-space-section');
        if (!section) return;

        try {
            // Your own quota is a fact about your ACCOUNT, not about a project
            // being developed, so it comes from /admin/self.
            const result = await QuickSiteAdmin.accountRequest(
                refresh ? 'space-usage?refresh=1' : 'space-usage', 'GET'
            );
            const data = result.ok ? result.data?.data : null;

            // Owning nothing is a normal state, not an error: the card shows only
            // Manage Space, or nothing.
            if (!data || !data.project_count) {
                ownerSpaceRows = [];
                syncManageSpaceExports();
                showOwnerSpace(section, false);
                return;
            }
            showOwnerSpace(section, true);

            const total = data.total?.size || 0;
            document.getElementById('owner-space-total').textContent = QuickSiteUtils.formatSize(total);

            const count = document.getElementById('owner-space-count');
            count.textContent = QSPanelWords.count('dashboard.storage.ownerProjects', data.project_count);

            const cats = data.by_category || {};
            const quota = data.quota || {};

            // WHAT THE FULL BAR MEANS depends on whether a quota exists. With one,
            // the bar is the ALLOWANCE and the unfilled remainder is the free space —
            // the gap IS the figure, which is why free space needs no segment of its
            // own. With no quota there is no allowance to draw, so the bar falls back
            // to meaning "100% = what you have used" and only the proportions between
            // categories are readable. Over quota, the denominator becomes the total
            // again so the segments still add up to a full bar instead of overflowing.
            const denom = (quota.configured && quota.limit > 0)
                ? Math.max(quota.limit, total)
                : total;

            ['content', 'backups', 'builds', 'exports', 'snippets'].forEach(cat => {
                const bytes = cats[cat]?.size || 0;
                const seg = document.getElementById('owner-space-seg-' + cat);
                const val = document.getElementById('owner-space-val-' + cat);
                if (seg) {
                    const pct = denom > 0 ? (bytes / denom) * 100 : 0;
                    seg.style.width = pct > 0 ? Math.max(pct, 1) + '%' : '0%';
                }
                if (val) val.textContent = QuickSiteUtils.formatSize(bytes);
            });

            // Free space: shown only when a quota is actually configured. On the
            // default install there is no ceiling, so there is no "remaining" to
            // report and the row stays hidden rather than reading 0 or Unlimited.
            const freeRow = document.getElementById('owner-space-legend-free');
            const freeVal = document.getElementById('owner-space-val-free');
            if (freeRow) freeRow.style.display = quota.configured ? '' : 'none';
            if (freeVal && quota.configured) {
                const limit = QuickSiteUtils.formatSize(quota.limit);
                freeVal.textContent = quota.over
                    ? QSPanelWords.t('dashboard.storage.overQuota', { limit: limit })
                    : QSPanelWords.t('dashboard.storage.freeOfLimit', { free: QuickSiteUtils.formatSize(quota.free), limit: limit });
            }

            // Over the quota: a warning that says what is refused and how to get room back.
            const overBox = document.getElementById('owner-space-over');
            if (overBox) overBox.style.display = (quota.configured && quota.over) ? '' : 'none';

            ownerSpaceRows = data.projects || [];
            ownerSpaceGrandTotal = total;
            renderOwnerSpaceRows();
            syncManageSpaceExports();

            const hint = document.getElementById('owner-space-hint');
            if (hint) {
                hint.textContent = data.cache?.from_cache
                    ? QSPanelWords.t('dashboard.storage.cachedHint')
                    : '';
            }
        } catch (error) {
            console.error('Failed to load owner space usage:', error);
            showOwnerSpace(section, false);
        }
    }

    /**
     * My total space, with Manage Space at its foot. Your own space shows when you own
     * a project. Manage Space is about the EDITED project, so it stays for an account
     * that owns nothing but can read its build or its backups: the card then holds it
     * alone. With neither, the card stays hidden. (Its exports are a project you own.)
     */
    function showOwnerSpace(section, ownsProjects) {
        const manageReach = canRun('getBuild') || canRun('listBackups');
        const card = section.querySelector('.owner-space');
        if (card) card.classList.toggle('owner-space--manage-only', !ownsProjects);
        section.style.display = (ownsProjects || manageReach) ? '' : 'none';
    }

    /**
     * After something on this page changed what a project takes: your own figures
     * re-measured, Manage Space's exports with them, or a deletion reads high until
     * the cache lapses.
     */
    function refreshSpaceFigures() {
        loadOwnerSpaceUsage(true);
    }

    /** The same after a backup made or deleted from Project management, with Manage Space's list if it has been opened. */
    function afterBackupsChanged() {
        refreshSpaceFigures();
        if (manageSpaceLoaded && canRun('listBackups')) loadManageSpaceBackups();
    }

    // ========================================================================
    // Manage Space
    // ========================================================================

    function setupManageSpace() {
        const toggle = document.getElementById('manage-space-toggle');
        const body = document.getElementById('manage-space-body');
        if (!toggle || !body) return;

        toggle.addEventListener('click', () => {
            const isOpen = body.style.display !== 'none';
            body.style.display = isOpen ? 'none' : 'block';
            toggle.classList.toggle('manage-space__toggle--open', !isOpen);
            if (!isOpen && !manageSpaceLoaded) {
                manageSpaceLoaded = true;
                // Same rule as the load-time blocks: all three panels are
                // project-scoped, so with no project bound they would each fire a
                // call api.js refuses client-side and then render "Error loading
                // data" three times over. Gated at the CALL SITE rather than inside
                // each loader so the loaders stay untouched.
                if (canRun('getBuild'))     loadManageSpaceBuilds();
                syncManageSpaceExports();
                if (canRun('listBackups'))  loadManageSpaceBackups();
            }
        });
    }

    // Retention is one build per project, so this panel shows THE build or an
    // empty row - never a list. getBuild answers 404 when there is none, which
    // is the empty state rather than an error.
    async function loadManageSpaceBuilds() {
        const list = document.getElementById('manage-builds-list');
        const count = document.getElementById('manage-builds-count');
        if (!list) return;

        const emptyRow = () => QSDom.el('div', { class: 'manage-space__empty', text: QSPanelWords.t('dashboard.storage.noItems') });

        QSDom.clear(list);
        list.appendChild(QSDom.el('div', { class: 'manage-space__loading', text: QSPanelWords.t('common.loading') }));

        try {
            const result = await QuickSiteAdmin.apiRequest('getBuild');
            const build = (result.ok && result.data?.data?.exists) ? result.data.data : null;

            count.textContent = build ? '1' : '0';
            QSDom.clear(list);
            if (!build) { list.appendChild(emptyRow()); return; }

            list.appendChild(_renderManageSpaceBuild(build, list, count, emptyRow));
        } catch (error) {
            QSDom.clear(list);
            list.appendChild(QSDom.el('div', { class: 'manage-space__empty', text: QSPanelWords.t('dashboard.storage.loadError') }));
        }
    }

    function _renderManageSpaceBuild(build, list, count, emptyRow) {
        const sizeStr = QuickSiteUtils.formatSize(build.size_bytes);
        const date = build.created
            ? QSPanelWords.date(build.created, { year: 'numeric', month: 'numeric', day: 'numeric' })
            : '--';

        const nameChildren = [build.name];
        if (build.complete === false) {
            nameChildren.push(QSDom.el('span', {
                class: 'manage-space__item-badge',
                text: QSPanelWords.t('dashboard.storage.incomplete')
            }));
        }

        // A finished build that may carry the OAuth secrets is only for a role that may set
        // the project's keys: downloadBuild and deleteBuild refuse any other, so neither
        // button is offered. The builds page, linked above this list, says why.
        const outOfReach = build.complete !== false && build.oauth_secrets_included !== false && !canRun('setOAuthCredentials');

        // An incomplete build cannot be downloaded - the command refuses it, so
        // the button would only ever produce an error toast.
        const dlBtn = (build.complete === false || outOfReach) ? null : QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--ghost admin-action manage-space__download-btn',
            title: QSPanelWords.t('dashboard.storage.download'),
            'aria-label': QSPanelWords.t('dashboard.storage.download')
        }, [QSDom.svgIcon('M12 3v12m0 0l-4-4m4 4l4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2', 14)]);

        const delBtn = outOfReach ? null : QSControls.bin(
            QSPanelWords.t('dashboard.storage.deleteBuild', { name: build.name }), null,
            { focusKey: 'build-delete:' + build.name });

        const item = QSDom.el('div', { class: 'manage-space__item', dataset: { build: build.name } }, [
            QSDom.el('div', { class: 'manage-space__item-info' }, [
                QSDom.el('span', { class: 'manage-space__item-name' }, nameChildren),
                QSDom.el('span', { class: 'manage-space__item-meta', text: date + ' \u00b7 ' + sizeStr }),
            ]),
            dlBtn,
            delBtn,
        ]);

        if (dlBtn) {
            dlBtn.addEventListener('click', async function () {
                this.disabled = true;
                try {
                    // Not a link: the management surface needs an Authorization
                    // header, which an anchor cannot send. downloadFile fetches
                    // with the header and hands the blob to the browser.
                    const res = await QuickSiteAdmin.downloadFile('downloadBuild');
                    if (!res.ok) {
                        QuickSiteAdmin.showToast(res.data?.message || QSPanelWords.t('dashboard.storage.downloadFailed'), 'error');
                    }
                } catch (e) {
                    QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.downloadFailed'), 'error');
                }
                this.disabled = false;
            });
        }

        if (delBtn) {
            delBtn.addEventListener('click', async function () {
                if (!(await QuickSiteUtils.confirm('', {
                    title: QSPanelWords.t('dashboard.storage.deleteBuildTitle', { name: build.name }),
                    type: 'danger',
                    confirmText: QSPanelWords.t('dashboard.storage.delete')
                }))) return;
                this.disabled = true;
                try {
                    const res = await QuickSiteAdmin.apiRequest('deleteBuild', 'DELETE', {});
                    if (res.ok) {
                        const focusBack = QSDom.rememberFocus(this);
                        item.remove();
                        count.textContent = '0';
                        list.appendChild(emptyRow());
                        _focusAfterRemoval(focusBack);
                        refreshSpaceFigures();
                        QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.deleted', { name: build.name }), 'success');
                    } else {
                        QuickSiteAdmin.showToast(res.data?.message || QSPanelWords.t('dashboard.storage.deleteFailed'), 'error');
                        this.disabled = false;
                    }
                } catch (e) {
                    QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.deleteFailed'), 'error');
                    this.disabled = false;
                }
            });
        }

        return item;
    }

    /**
     * Manage Space's exports: the edited project's saved export files, from My total
     * space's own answer, which measures each project you own (its row's `exports`).
     * So the section shows only when you own the project you edit, can clear its
     * exports, and it holds one: the panel's Export keeps none on the server, and an
     * API caller's save=true is what leaves one. Called when Manage Space opens and
     * each time My total space loads, so a clear (which re-measures) hides it.
     */
    function syncManageSpaceExports() {
        const section = document.getElementById('manage-space-exports');
        const list = document.getElementById('manage-exports-list');
        const count = document.getElementById('manage-exports-count');
        if (!section || !list || !count || !manageSpaceLoaded) return;

        const edited = editedProjectId();
        const row = canRun('clearExports') ? ownerSpaceRows.find(p => p.project === edited) : null;
        const fileCount = row?.exports?.count || 0;
        const totalBytes = row?.exports?.size || 0;
        count.textContent = QSPanelWords.number(fileCount);

        QSDom.clear(list);
        if (fileCount === 0) { section.style.display = 'none'; return; }

        section.style.display = '';
        list.appendChild(_renderManageSpaceExports(fileCount, totalBytes, section));
    }

    function _renderManageSpaceExports(fileCount, totalBytes, section) {
        const clearBtn = QSDom.el('button', {
            type: 'button',
            class: 'admin-btn admin-btn--danger admin-btn--xs',
            id: 'clear-exports-btn',
            text: QSPanelWords.t('dashboard.storage.clearAll')
        });

        const item = QSDom.el('div', { class: 'manage-space__item' }, [
            QSDom.el('div', { class: 'manage-space__item-info' }, [
                QSDom.el('span', {
                    class: 'manage-space__item-name',
                    text: QSPanelWords.count('dashboard.storage.exportFileCount', fileCount)
                }),
                QSDom.el('span', { class: 'manage-space__item-meta', text: QuickSiteUtils.formatSize(totalBytes) }),
            ]),
            clearBtn,
        ]);

        clearBtn.addEventListener('click', async function () {
            if (!(await QuickSiteUtils.confirm('', {
                title: QSPanelWords.t('dashboard.storage.confirmClearExports'),
                type: 'danger',
                confirmText: QSPanelWords.t('dashboard.storage.clearAll')
            }))) return;
            this.disabled = true;
            try {
                const res = await QuickSiteAdmin.apiRequest('clearExports', 'DELETE', { confirm: true });
                if (res.ok) {
                    const focusBack = QSDom.rememberFocus(this);
                    section.style.display = 'none';
                    item.remove();
                    _focusAfterRemoval(focusBack);
                    refreshSpaceFigures();
                    QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.exportsCleared'), 'success');
                } else {
                    QuickSiteAdmin.showToast(res.data?.message || QSPanelWords.t('dashboard.storage.clearFailed'), 'error');
                    this.disabled = false;
                }
            } catch (e) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.clearFailed'), 'error');
                this.disabled = false;
            }
        });

        return item;
    }

    async function loadManageSpaceBackups() {
        const list = document.getElementById('manage-backups-list');
        const count = document.getElementById('manage-backups-count');
        const projectLabel = document.getElementById('manage-backups-project');
        const tip = document.getElementById('manage-backups-tip');
        if (!list) return;

        if (projectLabel && currentProject) {
            projectLabel.textContent = '(' + labelOf(currentProject) + ')';
        }
        if (tip) {
            tip.textContent = QSPanelWords.t('dashboard.storage.backupsTip');
        }

        QSDom.clear(list);
        list.appendChild(QSDom.el('div', { class: 'manage-space__loading', text: QSPanelWords.t('common.loading') }));

        // The manage-space backups list is scoped to the EDITED project.
        const managed = currentProject;
        const emptyRow = () => QSDom.el('div', { class: 'manage-space__empty', text: QSPanelWords.t('dashboard.storage.noItems') });

        try {
            const result = await QuickSiteAdmin.apiRequest('listBackups', 'GET', null, [], {}, { project: managed });
            const backups = result.data?.data?.backups || [];
            count.textContent = QSPanelWords.number(backups.length);

            QSDom.clear(list);
            if (backups.length === 0) { list.appendChild(emptyRow()); return; }

            backups.forEach(b => list.appendChild(_renderManageSpaceItem(b, managed, list, count, emptyRow)));
        } catch (error) {
            QSDom.clear(list);
            list.appendChild(QSDom.el('div', { class: 'manage-space__empty', text: QSPanelWords.t('dashboard.storage.loadError') }));
        }
    }

    function _renderManageSpaceItem(b, managed, list, count, emptyRow) {
        const date = b.created ? backupAge(b.created) : '--';
        const size = QuickSiteUtils.formatSize(b.size);
        const nameChildren = [b.name];
        // listBackups names two kinds: 'manual', and the snapshot a restore takes first.
        if (b.type === 'pre-restore') {
            nameChildren.push(QSDom.el('span', { class: 'manage-space__item-badge', text: QSPanelWords.t('dashboard.projects.pre_restore') }));
        }

        const delBtn = QSControls.bin(QSPanelWords.t('dashboard.storage.deleteBackup', { name: b.name }), null,
            { focusKey: 'backup-delete:' + b.name });
        const item = QSDom.el('div', { class: 'manage-space__item', dataset: { backup: b.name } }, [
            QSDom.el('div', { class: 'manage-space__item-info' }, [
                QSDom.el('span', { class: 'manage-space__item-name' }, nameChildren),
                QSDom.el('span', { class: 'manage-space__item-meta', text: date + ' · ' + size }),
            ]),
            delBtn,
        ]);
        delBtn.addEventListener('click', async function () {
            if (!(await QuickSiteUtils.confirm('', {
                title: QSPanelWords.t('dashboard.storage.deleteBackupTitle', { name: b.name }),
                type: 'danger',
                confirmText: QSPanelWords.t('dashboard.storage.delete')
            }))) return;
            this.disabled = true;
            try {
                const res = await QuickSiteAdmin.apiRequest('deleteBackup', 'DELETE', { backup: b.name }, [], {}, { project: managed });
                if (res.ok) {
                    const focusBack = QSDom.rememberFocus(this);
                    item.remove();
                    const remaining = list.querySelectorAll('.manage-space__item').length;
                    count.textContent = QSPanelWords.number(remaining);
                    if (remaining === 0) list.appendChild(emptyRow());
                    _focusAfterRemoval(focusBack);
                    refreshSpaceFigures();
                    QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.deleted', { name: b.name }), 'success');
                } else {
                    QuickSiteAdmin.showToast(res.data?.message || QSPanelWords.t('dashboard.storage.deleteFailed'), 'error');
                    this.disabled = false;
                }
            } catch (e) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.storage.deleteFailed'), 'error');
                this.disabled = false;
            }
        });
        return item;
    }

    // ========================================================================
    // The Edited Project's Buttons
    // ========================================================================

    /**
     * A typed project name as it is sent: trimmed. A name is free text (the
     * server's rule: 1 to 60 characters, no control character); the project's
     * id is drawn by the server, never made from the name.
     */
    function cleanProjectName(value) {
        return String(value || '').trim();
    }

    /**
     * The name Import suggests when the archive carries none: its file name
     * without `.zip`, a browser's duplicate-download marker (` (1)`), and the
     * `_export_<date>_<time>` suffix exportProject names every archive with
     * (with its `_<n>` when several were saved in one second).
     */
    function importNameFromFile(fileName) {
        const base = String(fileName || '')
            .replace(/\.zip$/i, '')
            .replace(/\s*\(\d+\)$/, '')
            .replace(/_export_\d{8}_\d{6}(?:_\d+)?$/, '')
            .trim();
        return Array.from(base).slice(0, 60).join('');
    }

    /**
     * The project name an archive carries: the `name` in its `config/project.json`
     * (at the archive's root or in its one project folder, as exportProject writes
     * it), read in the browser before anything is uploaded, so the Import dialog
     * opens with the source project's name. Reads the ZIP's central directory and
     * that one entry — stored, or deflated and inflated with the browser's own
     * DecompressionStream. Resolves to null when the archive cannot be read this
     * way or names nothing; the dialog then suggests the file name, and the server
     * decides in any case.
     *
     * @param {File} file
     * @returns {Promise<?string>}
     */
    async function readArchiveProjectName(file) {
        try {
            const tailSize = Math.min(file.size, 65557);   // the end record + its longest comment
            const tail = new DataView(await file.slice(file.size - tailSize).arrayBuffer());
            let eocd = -1;
            for (let i = tailSize - 22; i >= 0; i--) {
                if (tail.getUint32(i, true) === 0x06054b50) { eocd = i; break; }
            }
            if (eocd < 0) return null;
            const cdSize = tail.getUint32(eocd + 12, true);
            const cdOffset = tail.getUint32(eocd + 16, true);
            if (cdOffset + cdSize > file.size) return null;
            const cd = new DataView(await file.slice(cdOffset, cdOffset + cdSize).arrayBuffer());
            const decoder = new TextDecoder();
            for (let p = 0; p + 46 <= cd.byteLength && cd.getUint32(p, true) === 0x02014b50;) {
                const method = cd.getUint16(p + 10, true);
                const compSize = cd.getUint32(p + 20, true);
                const nameLen = cd.getUint16(p + 28, true);
                const extraLen = cd.getUint16(p + 30, true);
                const commentLen = cd.getUint16(p + 32, true);
                const localOffset = cd.getUint32(p + 42, true);
                const name = decoder.decode(new Uint8Array(cd.buffer, cd.byteOffset + p + 46, nameLen));
                p += 46 + nameLen + extraLen + commentLen;
                if (!/^([^/]+\/)?config\/project\.json$/.test(name) || compSize > 65536) continue;
                const local = new DataView(await file.slice(localOffset, localOffset + 30).arrayBuffer());
                if (local.getUint32(0, true) !== 0x04034b50) return null;
                const start = localOffset + 30 + local.getUint16(26, true) + local.getUint16(28, true);
                let bytes = file.slice(start, start + compSize);
                if (method === 8) {
                    if (typeof DecompressionStream !== 'function') return null;
                    bytes = await new Response(bytes.stream().pipeThrough(new DecompressionStream('deflate-raw'))).blob();
                } else if (method !== 0) {
                    return null;
                }
                const data = JSON.parse(await bytes.text());
                const value = data && typeof data.name === 'string' ? data.name.trim() : '';
                return value !== '' && Array.from(value).length <= 60 ? value : null;
            }
        } catch (error) {
            // Not an archive this can read: the file name stands in.
        }
        return null;
    }

    /**
     * Reload the dashboard after a success, its toast carried across the reload.
     * A toast shown just before a reload is wiped by it, and a reload that stays
     * on the same project then confirms nothing; admin.js shows the pending
     * message on the next page load. A failure that changed the project reloads
     * too, with its type ('error') and a duration of 0, so it stays until closed.
     */
    function reloadWithMessage(message, type, duration) {
        QuickSiteAdmin.setPendingMessage(message, type, duration);
        window.location.href = window.location.pathname + '?t=' + Date.now();
    }

    function setupProjectManagerEvents() {
        // The project's first language, offered from the installation's language
        // list with the installation's default language preselected — the one
        // createProject uses when none is sent. getLanguageList returns both, and
        // it is global, so it answers before any project exists. Filled once, the
        // first time the dialog opens.
        let createLanguagesLoading = null;

        async function fillCreateLanguageSelect() {
            const select = document.getElementById('create-project-language');
            if (!select) return;
            const placeholder = QSPanelWords.t('dashboard.projects.languagePlaceholder');
            QSDom.setSelectPlaceholder(select, placeholder);
            try {
                const res = await QuickSiteAdmin.apiRequest('getLanguageList', 'GET');
                const data = (res && res.ok && res.data && res.data.data) || {};
                const languages = data.languages || [];
                languages.forEach(l => {
                    // Its name in the panel's language as the item's line, which the search matches too ("Dutch" finds
                    // Nederlands).
                    const named = QSPanelWords.languageName(l.code, l.name);
                    select.appendChild(QSDom.el('option', Object.assign({
                        value: l.code,
                        text: (l.name && l.name !== l.code) ? l.name + ' (' + l.code + ')' : l.code
                    }, named ? { dataset: { description: named } } : {})));
                });
                if (languages.some(l => l.code === data.default_language)) {
                    select.value = data.default_language;
                }
            } catch (error) {
                // The placeholder stands: a create sent without a language takes
                // the command's own default.
            }
            if (window.QSSearchableSelect && !select._qsPicker) {
                select._qsPicker = new window.QSSearchableSelect(select, {
                    placeholder: placeholder,
                    searchPlaceholder: QSPanelWords.t('common.search'),
                    emptyText: QSPanelWords.t('common.noResults')
                });
            }
        }

        // New project: the focus in the name.
        function openCreateProjectModal() {
            openDialog('modal-create-project', document.getElementById('create-project-name'));
            if (!createLanguagesLoading) {
                createLanguagesLoading = fillCreateLanguageSelect();
            }
        }

        document.getElementById('btn-create-project').addEventListener('click', openCreateProjectModal);

        // ?create=project opens the form directly. The memberships page's
        // zero-membership empty state links here rather than carrying its own
        // copy of this modal, and a link that only gets you to the right PAGE
        // leaves the reader hunting for the button.
        if (new URLSearchParams(window.location.search).get('create') === 'project') {
            openCreateProjectModal();
        }
        
        // The selector's choice moves what Rename may act on, and what the star stars.

        // Clone project modal: prefilled with the source's name (the copy gets
        // an id of its own, drawn by the server).
        document.getElementById('btn-clone-project').addEventListener('click', function() {
            if (dialogsShown.has('modal-clone-project')) return;
            const target = currentProject;
            const source = projectById(target);
            document.getElementById('clone-source-name').textContent = labelOf(target);
            document.getElementById('clone-project-name').value = source ? source.name : target;
            openDialog('modal-clone-project', document.getElementById('clone-project-name'));
            document.getElementById('clone-project-name').select();
        });

        // Rename project modal: the edited project, its current name prefilled. The
        // button is enabled only for its owner.
        document.getElementById('btn-rename-project').addEventListener('click', function() {
            const target = currentProject;
            const current = projectById(target);
            if (!current || current.my_role !== 'owner' || dialogsShown.has('modal-rename-project')) return;
            document.getElementById('rename-project-current').textContent = labelOf(target);
            const input = document.getElementById('rename-project-name');
            input.value = current.name;
            openDialog('modal-rename-project', input);
            input.select();
        });

        document.getElementById('btn-confirm-rename').addEventListener('click', async function() {
            const target = currentProject;
            const name = cleanProjectName(document.getElementById('rename-project-name').value);
            if (!name) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.nameRequired'), 'error');
                return;
            }
            const originalText = QSDom.setButtonBusy(this, QSPanelWords.t('dashboard.projects.renaming'));
            let result = null;
            try {
                result = await QuickSiteAdmin.apiRequest('renameProject', 'POST', { name: name }, [], {}, { project: target });
            } catch (error) {
                console.error('Rename error:', error);
            }
            if (result && result.ok) {
                // Full reload: the name shows in the header picker, which the
                // server renders, as well as on this page.
                const d = result.data?.data || {};
                reloadWithMessage(QSPanelWords.t('dashboard.projects.renamed', {
                    name: QuickSiteAdmin.projectLabel(d.project || target, d.name || name)
                }));
                return;
            }
            QuickSiteAdmin.showToast(result?.data?.message || QSPanelWords.t('dashboard.projects.renameFailed'), 'error');
            this.disabled = false;
            this.textContent = originalText;
        });

        // Confirm clone project
        document.getElementById('btn-confirm-clone').addEventListener('click', async function() {
            const nameInput = document.getElementById('clone-project-name');
            const activateCheckbox = document.getElementById('clone-project-activate');
            const name = cleanProjectName(nameInput.value);
            
            if (!name) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.nameRequired'), 'error');
                return;
            }

            // The button's icon and words, put back as they were when the page stays.
            const restore = Array.from(this.childNodes);
            QSDom.setButtonBusy(this, QSPanelWords.t('dashboard.projects.cloning'));
            try {
                // Source = the selected target project (bound to the URL marker
                // server-side); body carries only the new name + switch_to.
                const target = currentProject;
                const result = await QuickSiteAdmin.apiRequest('cloneProject', 'POST', {
                    name: name,
                    switch_to: activateCheckbox.checked
                }, [], {}, { project: target });

                if (result.ok) {
                    const d = result.data?.data || {};
                    const label = QuickSiteAdmin.projectLabel(d.project, d.name || name);
                    const msg = d.files_copied
                        ? QSPanelWords.count('dashboard.projects.clonedFiles', d.files_copied, { name: label })
                        : QSPanelWords.t('dashboard.projects.cloned', { name: label });
                    // A clone never carries the source's OAuth keys: say which to create again.
                    // The warning stays until closed, and survives the reload.
                    const keysLeft = Array.isArray(d.oauth_keys_not_copied) ? d.oauth_keys_not_copied : [];
                    const keysMsg = keysLeft.length
                        ? QSPanelWords.t('dashboard.projects.cloneOAuthKeys', { providers: QSPanelWords.list(keysLeft) }) : '';
                    closeDialog('modal-clone-project');
                    if (activateCheckbox.checked) {
                        if (keysMsg) {
                            reloadWithMessage(QSPanelWords.t('dashboard.projects.clonedKeysLeft', { cloned: msg, keys: keysMsg }), 'warning', 0);
                        } else {
                            reloadWithMessage(msg);
                        }
                    } else {
                        QuickSiteAdmin.showToast(msg, 'success');
                        if (keysMsg) QuickSiteAdmin.showToast(keysMsg, 'warning', 0);
                        loadProjectManager();
                        this.disabled = false;
                        this.replaceChildren(...restore);
                    }
                } else {
                    QuickSiteAdmin.showToast(result.data?.message || QSPanelWords.t('dashboard.projects.cloneFailed'), 'error');
                    this.disabled = false;
                    this.replaceChildren(...restore);
                }
            } catch (error) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.cloneFailed'), 'error');
                this.disabled = false;
                this.replaceChildren(...restore);
            }
        });
        
        // Confirm create project
        document.getElementById('btn-confirm-create').addEventListener('click', async function() {
            const nameInput = document.getElementById('create-project-name');
            const activateCheckbox = document.getElementById('create-project-activate');
            const name = cleanProjectName(nameInput.value);
            
            if (!name) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.nameRequired'), 'error');
                return;
            }

            const originalText = QSDom.setButtonBusy(this, QSPanelWords.t('dashboard.projects.creating'));
            try {
                const body = { name: name, switch_to: activateCheckbox.checked };
                const languageSelect = document.getElementById('create-project-language');
                if (languageSelect && languageSelect.value) {
                    body.language = languageSelect.value;
                }
                const result = await QuickSiteAdmin.apiRequest('createProject', 'POST', body);

                if (result.ok) {
                    const d = result.data?.data || {};
                    const msg = QSPanelWords.t('dashboard.projects.created', {
                        name: QuickSiteAdmin.projectLabel(d.project, d.name || name)
                    });
                    closeDialog('modal-create-project');
                    if (activateCheckbox.checked) {
                        reloadWithMessage(msg);
                    } else {
                        QuickSiteAdmin.showToast(msg, 'success');
                        loadProjectManager();
                        this.disabled = false;
                        this.textContent = originalText;
                    }
                } else {
                    QuickSiteAdmin.showToast(result.data?.message || QSPanelWords.t('dashboard.projects.createFailed'), 'error');
                    this.disabled = false;
                    this.textContent = originalText;
                }
            } catch (error) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.createFailed'), 'error');
                this.disabled = false;
                this.textContent = originalText;
            }
        });
        
        // Export project: its dialog first, which asks whether the archive carries the
        // project's OAuth build keys (unticked each time it opens, and the focus on it).
        document.getElementById('btn-export-project').addEventListener('click', function() {
            if (dialogsShown.has('modal-export-project')) return;
            document.getElementById('export-source-name').textContent = labelOf(currentProject);
            document.getElementById('export-include-secrets').checked = false;
            openDialog('modal-export-project', document.getElementById('export-include-secrets'));
        });

        document.getElementById('btn-confirm-export').addEventListener('click', async function() {
            // The button's icon and words, put back as they were once the export is done.
            const restore = Array.from(this.childNodes);
            QSDom.setButtonBusy(this, QSPanelWords.t('dashboard.projects.exporting'));

            try {
                // exportProject streams a binary ZIP: the client's download path
                // carries the '/p/<id>/' marker for the target (the command binds it
                // as the target, so no ?name is needed), reads a refusal as an
                // envelope, and keeps the write allowance current like every call.
                const target = currentProject;
                const withKeys = document.getElementById('export-include-secrets').checked;
                const res = await QuickSiteAdmin.downloadFile('exportProject', [], {}, {
                    method: 'POST',
                    body: withKeys ? { include_oauth_secrets: true } : {},
                    project: target,
                    filename: target + '_export.zip'
                });

                if (res.ok) {
                    closeDialog('modal-export-project');
                    QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.exported'), 'success');
                } else {
                    QuickSiteAdmin.showToast((res.data && res.data.message) || QSPanelWords.t('dashboard.projects.exportFailed'), 'error');
                }
            } catch (error) {
                console.error('Export error:', error);
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.exportFailed'), 'error');
            }
            
            this.disabled = false;
            this.replaceChildren(...restore);
        });
        
        // Import project: choose the archive, then name the project it becomes.
        // The name is pre-filled from the archive's own name (readArchiveProjectName),
        // else its file name; the imported project always gets an id of its own,
        // drawn by the server. On any refusal the modal stays open to try again
        // with the same file.
        let importFile = null;

        document.getElementById('btn-import-project').addEventListener('click', function() {
            document.getElementById('import-file-input').click();
        });

        document.getElementById('import-file-input').addEventListener('change', async function() {
            if (!this.files || !this.files[0]) return;
            const file = this.files[0];
            importFile = file;
            // Cleared now, so choosing the same archive again still fires `change`.
            this.value = '';

            const fromArchive = await readArchiveProjectName(file);
            if (importFile !== file) return;   // another archive was chosen meanwhile
            const nameInput = document.getElementById('import-project-name');
            document.getElementById('import-file-name').textContent = file.name;
            nameInput.value = fromArchive || importNameFromFile(file.name);
            openDialog('modal-import-project', nameInput);
            nameInput.select();
        });

        document.getElementById('btn-confirm-import').addEventListener('click', async function() {
            if (!importFile) return;
            const name = cleanProjectName(document.getElementById('import-project-name').value);
            if (!name) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.nameRequired'), 'error');
                return;
            }

            const formData = new FormData();
            formData.append('file', importFile);
            formData.append('name', name);
            formData.append('switch_to', document.getElementById('import-project-activate').checked ? 'true' : 'false');

            const originalText = QSDom.setButtonBusy(this, QSPanelWords.t('dashboard.projects.importing'));
            // importProject is a GLOBAL command, so upload() sends it to the global
            // endpoint with no project marker. It reads the body without assuming
            // JSON: an archive is the biggest upload QuickSite accepts, so it is the
            // likeliest to be refused by the web server in front of PHP with an
            // HTML error page, and that refusal must reach the toast as a size
            // limit rather than as a parse error.
            let result = null;
            try {
                result = await QuickSiteAPI.upload('importProject', formData);
            } catch (error) {
                console.error('Import error:', error);
            }
            if (result && result.ok) {
                // Full reload: a new project changes the header picker, the nav
                // permission set and the storage totals — not just this card.
                reloadWithMessage(result.data?.message || QSPanelWords.t('dashboard.projects.imported'));
                return;
            }
            QuickSiteAdmin.showToast(result?.data?.message || QSPanelWords.t('dashboard.projects.importFailed'), 'error');
            this.disabled = false;
            this.textContent = originalText;
        });
        
        // Backup project
        document.getElementById('btn-backup-project').addEventListener('click', async function() {
            // The button's icon and words, put back as they were once the backup is done.
            const restore = Array.from(this.childNodes);
            QSDom.setButtonBusy(this, QSPanelWords.t('dashboard.projects.backing_up'));

            try {
                const result = await QuickSiteAdmin.apiRequest('backupProject', 'POST', null, [], {}, { project: currentProject });

                if (result.ok && result.data?.data?.backup) {
                    const backup = result.data.data.backup;
                    QuickSiteAdmin.showToast(
                        QSPanelWords.t('dashboard.projects.backup_created', { name: backup.name, size: QuickSiteUtils.formatSize(backup.size) }),
                        'success'
                    );
                    afterBackupsChanged();
                } else if (result.data?.code === 'backup.incomplete') {
                    // Nothing was kept, so nothing on the page changed: a red message that
                    // stays until it is closed, naming what could not be copied.
                    QuickSiteAdmin.showToast(
                        QSPanelWords.t('dashboard.projects.backup_incomplete', { items: QSPanelWords.list(result.data.data?.failed_items || []) }),
                        'error',
                        0
                    );
                } else {
                    // The server's own words: a quota refusal carries the figures and the
                    // way out, so it stays until it is closed too.
                    QuickSiteAdmin.showToast(
                        result.data?.message || QSPanelWords.t('dashboard.projects.backup_failed'),
                        'error',
                        result.data?.code === 'quota.storage_exceeded' ? 0 : undefined
                    );
                }
            } catch (error) {
                console.error('Backup error:', error);
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.backup_failed'), 'error');
            }

            this.disabled = false;
            this.replaceChildren(...restore);
        });
        
        // Restore backup dialog — pin the target project the dialog operates on. The focus on its body (it scrolls):
        // the list is still loading when it opens.
        document.getElementById('btn-restore-backup').addEventListener('click', async function() {
            if (dialogsShown.has('modal-restore-backup')) return;
            restoreTargetProject = currentProject;
            openDialog('modal-restore-backup', document.querySelector('#modal-restore-backup .admin-modal__body'));
            await loadBackupList();
        });
        
        // Each dialog's × and Cancel close it; Escape and a click on the backdrop do too (openDialog's dismiss).
        document.querySelectorAll('[data-close-modal]').forEach(btn => {
            const id = btn.closest('[role="dialog"]').id;
            btn.addEventListener('click', () => closeDialog(id));
        });
    }

    /**
     * After an item of Manage Space is taken out under the focus: the focus goes to the control of its kind after it (or
     * before it), else to the Manage Space toggle, never to nothing.
     */
    function _focusAfterRemoval(focusBack) {
        if (!focusBack.restore()) document.getElementById('manage-space-toggle')?.focus();
    }

    // ========================================================================
    // Restore Confirmation Modal
    // ========================================================================

    /**
     * Restore asks in the panel's one confirm: the backup, the warning and the two choices in its body (the template's);
     * the restore runs with the question open, and a refusal (a quota, say) stays in it in the server's words.
     */
    function openRestoreConfirmModal(backupName) {
        const template = document.getElementById('dashboard-restore-body');
        if (!template) return;
        const body = template.content.firstElementChild.cloneNode(true);
        body.querySelector('#restore-backup-name').textContent = backupName;
        const createBackup = body.querySelector('#restore-create-backup');
        const deleteBackup = body.querySelector('#restore-delete-backup');
        createBackup.addEventListener('change', () => updateRestoreWarning(body));
        updateRestoreWarning(body);

        return QuickSiteUtils.confirm('', {
            title: QSPanelWords.t('dashboard.projects.restoreQuestion', { name: backupName }),
            body: body,
            type: 'danger',
            confirmText: QSPanelWords.t('dashboard.projects.restoreBtn'),
            action: async function () {
                const result = await QuickSiteAdmin.apiRequest('restoreBackup', 'POST', {
                    backup: backupName,
                    create_backup: createBackup.checked,
                    delete_backup: deleteBackup.checked
                }, [], {}, { project: restoreTargetProject || currentProject });
                if (result.ok) {
                    closeAllModals();
                    reloadWithMessage(QSPanelWords.t('dashboard.projects.restore_success'));
                    return true;
                }
                if (result.data?.code === 'restore.incomplete') {
                    // Part of the backup came back, so the project has changed: the page
                    // reloads to show it as it now is, with a message that stays until
                    // it is closed and names what the restore could not bring back.
                    closeAllModals();
                    reloadWithMessage(
                        QSPanelWords.t('dashboard.projects.restore_incomplete', { items: QSPanelWords.list(result.data.data?.failed_items || []) }),
                        'error',
                        0
                    );
                    return true;
                }
                // A quota refusal names the way out (free space, or delete this backup
                // once it is restored): it stays in the question.
                return { ok: false, message: result.data?.message || QSPanelWords.t('dashboard.projects.restore_failed') };
            }
        });
    }

    function updateRestoreWarning(body) {
        const checkbox = body.querySelector('#restore-create-backup');
        const warningText = body.querySelector('#restore-warning-text');

        if (checkbox.checked) {
            warningText.textContent = QSPanelWords.t('dashboard.projects.restoreWarningWithBackup');
        } else {
            warningText.textContent = QSPanelWords.t('dashboard.projects.restoreWarningNoBackup');
        }
    }

    // ========================================================================
    // Backup List
    // ========================================================================

    async function loadBackupList() {
        const container = document.getElementById('backup-list-container');
        const target = restoreTargetProject || currentProject;

        QSDom.clear(container);
        container.appendChild(_renderLoading(QSPanelWords.t('common.loading')));

        let result;
        try {
            result = await QuickSiteAdmin.apiRequest('listBackups', 'GET', null, [], {}, { project: target });
        } catch (error) {
            console.error('Failed to load backups:', error);
            QSDom.clear(container);
            container.appendChild(QSDom.el('p', { text: QSPanelWords.t('dashboard.projects.loadBackupsFailed') }));
            return;
        }
        if (!result.ok) {
            QSDom.clear(container);
            container.appendChild(QSDom.el('p', { text: result.data?.message || QSPanelWords.t('dashboard.projects.loadBackupsFailed') }));
            return;
        }

        const data = result.data.data;
        const backups = data.backups || [];

        QSDom.clear(container);
        if (backups.length === 0) {
            container.appendChild(QSDom.el('div', { class: 'backup-empty' }, [
                QSDom.svgIcon('M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z', 48),
                QSDom.el('p', { text: QSPanelWords.t('dashboard.projects.no_backups') }),
                QSDom.el('p', { text: QSPanelWords.t('dashboard.projects.backup_hint') }),
            ]));
            return;
        }

        container.appendChild(QSDom.el('div', { class: 'backup-summary' }, [
            QSDom.el('span', { text: QSPanelWords.count('dashboard.storage.backupCount', data.count) }),
            QSDom.el('span', { class: 'backup-summary__divider', text: '•' }),
            QSDom.el('span', { text: QSPanelWords.t('dashboard.projects.total_size', { size: QuickSiteUtils.formatSize(data.total_size) }) }),
        ]));
        const listEl = QSDom.el('div', { class: 'backup-list' });
        backups.forEach(b => listEl.appendChild(_renderBackupItem(b, target)));
        container.appendChild(listEl);
    }

    function _renderBackupItem(backup, target) {
        let typeBadge = null;
        if (backup.type === 'pre-restore') {
            typeBadge = QSDom.el('span', { class: 'badge badge--warning', text: QSPanelWords.t('dashboard.projects.pre_restore') });
        }

        const restoreBtn = QSDom.el('button', { type: 'button', class: 'admin-btn admin-btn--primary' }, [
            QSDom.svgIcon('M23 4v6h-6M1 20v-6h6M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15', 14),
            ' ' + QSPanelWords.t('dashboard.projects.restore_btn'),
        ]);
        const delBtn = QSControls.bin(QSPanelWords.t('dashboard.storage.deleteBackup', { name: backup.name }), null,
            { focusKey: 'backup-restore-delete:' + backup.name });

        restoreBtn.addEventListener('click', () => openRestoreConfirmModal(backup.name));
        delBtn.addEventListener('click', async function () {
            if (!(await QuickSiteUtils.confirm('', {
                title: QSPanelWords.t('dashboard.storage.deleteBackupTitle', { name: backup.name }),
                type: 'danger',
                confirmText: QSPanelWords.t('dashboard.storage.delete')
            }))) return;
            this.disabled = true;
            try {
                const res = await QuickSiteAdmin.apiRequest('deleteBackup', 'DELETE', { backup: backup.name }, [], {}, { project: target });
                if (res.ok) {
                    QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.backup_deleted'), 'success');
                    // The list is drawn again: the focus goes to the next backup's bin, else to the list's ×.
                    const focusBack = QSDom.rememberFocus(this);
                    await loadBackupList();
                    if (!focusBack.restore()) document.querySelector('#modal-restore-backup .admin-modal__close')?.focus();
                    afterBackupsChanged();
                } else {
                    QuickSiteAdmin.showToast(res.data?.message || QSPanelWords.t('dashboard.projects.deleteBackupFailed'), 'error');
                    this.disabled = false;
                }
            } catch (error) {
                QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.deleteBackupFailed'), 'error');
                this.disabled = false;
            }
        });

        return QSDom.el('div', { class: 'backup-item', dataset: { backup: backup.name } }, [
            QSDom.el('div', { class: 'backup-item__info' }, [
                QSDom.el('div', { class: 'backup-item__name' }, [
                    QSDom.svgIcon('M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z', 16),
                    QSDom.el('span', { text: backup.name }),
                    typeBadge,
                ]),
                QSDom.el('div', { class: 'backup-item__meta' }, [
                    QSDom.el('span', { text: QuickSiteUtils.formatSize(backup.size) }),
                    QSDom.el('span', { class: 'backup-item__divider', text: '•' }),
                    QSDom.el('span', { text: QSPanelWords.count('dashboard.projects.fileCount', backup.files) }),
                    QSDom.el('span', { class: 'backup-item__divider', text: '•' }),
                    QSDom.el('span', { text: backupAge(backup.created) }),
                ]),
            ]),
            QSDom.el('div', { class: 'backup-item__actions' }, [restoreBtn, delBtn]),
        ]);
    }

    // ========================================================================
    // Initialization
    // ========================================================================

    document.addEventListener('DOMContentLoaded', async function() {
        setupOwnerSpaceList();

        // Wait for admin.js to finish loading permissions before checking them
        await (window.QuickSiteAdmin?.permissionsReady || Promise.resolve());

        const hp = canRun;

        // Load dashboard data, skipping sections the current user lacks permission
        // for OR that are project-scoped with no project bound.
        await Promise.all([
            loadDashboardStats(),
            hp('getSiteMap')         ? loadSiteMap()         : Promise.resolve(),
            hp('listProjects')       ? loadProjectManager()  : Promise.resolve(),
            // Owner-wide usage walks every owned project, so it loads alongside
            // rather than gating anything; when you own nothing it keeps only Manage
            // Space, or hides itself.
            // No canRun() gate: it is not a command, so there is no
            // permission to test — every authenticated account may ask for its
            // own quota, and the answer is empty when you own nothing.
            loadOwnerSpaceUsage(false)
        ]);

        // Refresh control — the escape hatch for the measurement cache TTL.
        const ownerRefresh = document.getElementById('owner-space-refresh');
        if (ownerRefresh) {
            ownerRefresh.addEventListener('click', async function () {
                this.disabled = true;
                try {
                    await loadOwnerSpaceUsage(true);
                } finally {
                    this.disabled = false;
                }
            });
        }
        
        // Setup project manager event listeners
        setupProjectManagerEvents();
        
        // Setup manage space toggle
        setupManageSpace();
    });

})();
