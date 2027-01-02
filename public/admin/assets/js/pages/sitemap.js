/**
 * Sitemap Page JavaScript
 * 
 * Visual route tree, reachability graph, route CRUD, and layout management.
 */

(function() {
    'use strict';

    // ========================================================================
    // Module State
    // ========================================================================

    let sitemapData = null;
    let reachabilityData = null;
    let expandedNodes = new Set();      // track which tree nodes are open
    let openContextMenu = null;         // currently open [⋯] menu element
    let contextMenuOpener = null;       // the ⋮ that opened it: where a question asked from it gives the focus back

    // ========================================================================
    // Helpers
    // ========================================================================

    // A word of the page's own section (`sitemapPage`, which sitemap.php hands), by its name in that section.
    function t(name, params) { return QSPanelWords.t('sitemapPage.' + name, params); }

    // The coverage badge, the flags and the route tree are the Dashboard's sitemap card's too: QSSitemapTree
    // (core/sitemap-tree.js), which sitemap.php loads first.

    /**
     * Get the depth of a route path (segments count - 1)
     */
    function getRouteDepth(routePath) {
        return String(routePath).split('/').length - 1;
    }

    // ========================================================================
    // DOM render helpers (createElement style — CLAUDE.md HTML-in-JS hygiene)
    // ========================================================================
    //
    // The render functions below build DOM trees via createElement +
    // textContent + setAttribute, returning Elements / DocumentFragments.
    // An icon is QSDom.iconEl() of a constant: a QuickSiteUtils.ICON_PATHS
    // entry, or one of the sitemap's own below. iconEl parses its argument
    // as markup, so it is never given a value from data.

    /** The sitemap's icons that QuickSiteUtils.ICON_PATHS does not hold: the inner markup of an <svg>. */
    const ICONS = {
        menu: '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        footer: '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="15" x2="21" y2="15"/>',
        actions: '<circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/>',
        allReachable: '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        viewInEditor: '<rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>',
        resolver: '<rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/>',
    };

    /**
     * Render the route path with param-segment styling +
     * a trailing param-count badge.
     *
     * Splits the path on '/' and wraps any ':name' segment in a span
     * with the --param accent class. Static (literal) segments stay as
     * text nodes. If any param segments are present, appends a small
     * "<N> param[s]" badge so the user can spot variable routes at a
     * glance.
     *
     * Also appends a "resolver" badge when the
     * route has a server-side data resolver configured. Presence is
     * passed in by the caller (renderRouteTree) reading
     * `sitemapData.routeResolvers[routeName]` from the getSiteMap
     * response. Sparse map: undefined/null = no resolver, no badge.
     *
     * Example output for '/products/:slug' with a resolver:
     *   <span class="sitemap__route-path">
     *     /products/<span class="sitemap__route-path-segment--param">:slug</span>
     *     <span class="sitemap__route-badge--params">1 param</span>
     *     <span class="sitemap__route-badge--resolver">resolver</span>
     *   </span>
     *
     * @param {string} pathString — e.g. '/products/:slug'
     * @param {object|null} resolverConfig — the route's resolver block,
     *   or null/undefined when no resolver is attached.
     * @returns {HTMLElement}
     */
    function _renderRoutePath(pathString, resolverConfig) {
        const wrapper = document.createElement('span');
        wrapper.className = 'sitemap__route-path';

        const path = String(pathString || '');
        const segments = path.split('/');
        let paramCount = 0;

        segments.forEach((seg, idx) => {
            // Re-emit the leading slash between segments. segments[0] is
            // empty when path starts with '/' — handled by skipping idx 0.
            if (idx > 0) wrapper.appendChild(document.createTextNode('/'));
            if (seg.startsWith(':')) {
                paramCount++;
                const paramSpan = document.createElement('span');
                paramSpan.className = 'sitemap__route-path-segment--param';
                paramSpan.textContent = seg;
                wrapper.appendChild(paramSpan);
            } else if (seg !== '') {
                wrapper.appendChild(document.createTextNode(seg));
            }
        });

        if (paramCount > 0) {
            const badge = document.createElement('span');
            badge.className = 'sitemap__route-badge--params';
            badge.textContent = QSPanelWords.count('sitemapPage.paramCount', paramCount);
            wrapper.appendChild(badge);
        }

        if (resolverConfig && typeof resolverConfig === 'object') {
            // Handle both scalar AND array shapes.
            // Sidecar entry can be either:
            //   - object  → single resolver, show "resolver" badge
            //   - array   → N resolvers, show "resolver × N" counter
            const isArrayShape = Array.isArray(resolverConfig);
            const configs = isArrayShape ? resolverConfig : [resolverConfig];
            const count = configs.length;

            const badge = document.createElement('span');
            badge.className = 'sitemap__route-badge--resolver';
            badge.textContent = QSPanelWords.count('sitemapPage.resolverBadge', count);
            // Tooltip surfaces each endpoint id so authors can see "which
            // endpoints does this route fetch?" without opening the list.
            const endpoints = configs
                .map((c) => (c && typeof c.endpoint === 'string') ? c.endpoint : '')
                .filter((e) => e !== '');
            badge.title = endpoints.length > 0
                ? t('resolverBadgeTitleEndpoints', { endpoints: QSPanelWords.list(endpoints, 'unit') })
                : t('resolverBadgeTitle');
            wrapper.appendChild(badge);
        }

        return wrapper;
    }

    /** A layout toggle's tooltip: whether the route shows the menu (field 'menu') or the footer. */
    function _layoutToggleTitle(field, on) {
        if (field === 'menu') return on ? t('menuOn') : t('menuOff');
        return on ? t('footerOn') : t('footerOff');
    }

    /**
     * Render the per-route layout toggles (menu / footer visibility).
     * Each is a button carrying data-action + data-route consumed by the
     * delegated click listener in bindEvents.
     */
    function _renderLayoutToggles(routePath, layout) {
        const wrap = document.createElement('span');
        wrap.className = 'sitemap-layout-toggles';

        const menuBtn = document.createElement('button');
        menuBtn.type = 'button';
        menuBtn.className = 'sitemap-layout-toggle' + (layout.menu ? ' sitemap-layout-toggle--on' : '');
        menuBtn.setAttribute('data-action', 'toggle-menu');
        menuBtn.setAttribute('data-route', routePath);
        menuBtn.title = _layoutToggleTitle('menu', layout.menu);
        menuBtn.appendChild(QSDom.iconEl(ICONS.menu, 13));
        wrap.appendChild(menuBtn);

        const footerBtn = document.createElement('button');
        footerBtn.type = 'button';
        footerBtn.className = 'sitemap-layout-toggle' + (layout.footer ? ' sitemap-layout-toggle--on' : '');
        footerBtn.setAttribute('data-action', 'toggle-footer');
        footerBtn.setAttribute('data-route', routePath);
        footerBtn.title = _layoutToggleTitle('footer', layout.footer);
        footerBtn.appendChild(QSDom.iconEl(ICONS.footer, 13));
        wrap.appendChild(footerBtn);

        return wrap;
    }

    /**
     * Render the row-hover action buttons (add-child + kebab context menu).
     */
    function _renderRouteActions(routePath, canAddChild, isHome, hasChildren, routeDepth) {
        const wrap = document.createElement('span');
        wrap.className = 'sitemap-actions';

        if (canAddChild) {
            const addBtn = document.createElement('button');
            addBtn.type = 'button';
            addBtn.className = 'sitemap-action sitemap-action--add';
            addBtn.setAttribute('data-action', 'add-child');
            addBtn.setAttribute('data-route', routePath);
            addBtn.title = t('addChild');
            addBtn.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.plus, 14));
            wrap.appendChild(addBtn);
        }

        const ctxBtn = document.createElement('button');
        ctxBtn.type = 'button';
        ctxBtn.className = 'sitemap-action';
        ctxBtn.setAttribute('data-action', 'context-menu');
        ctxBtn.setAttribute('data-route', routePath);
        ctxBtn.setAttribute('data-is-home', String(isHome));
        ctxBtn.setAttribute('data-has-children', String(hasChildren));
        ctxBtn.setAttribute('data-depth', String(routeDepth));
        ctxBtn.title = t('actions');
        ctxBtn.appendChild(QSDom.iconEl(ICONS.actions, 14));
        wrap.appendChild(ctxBtn);

        return wrap;
    }

    // ========================================================================
    // Route Tree (each row with its actions)
    // ========================================================================

    /**
     * Render the route tree as a DocumentFragment. Recursive — child trees
     * are produced by sub-calls and grafted into a wrapping container.
     * Caller appends the returned fragment to its target element.
     */
    function renderRouteTree(tree, depth = 0, parentPath = '') {
        const fragment = document.createDocumentFragment();
        const entries = Object.entries(tree).filter(([key]) => key !== '_route');
        const layouts = sitemapData?.routeLayouts || {};
        // Sparse map of routePath → resolver config.
        // Routes without a resolver are absent (not present with a null).
        // _renderRoutePath receives undefined → no resolver badge.
        const resolvers = sitemapData?.routeResolvers || {};

        entries.sort(([a], [b]) => {
            if (a === 'home') return -1;
            if (b === 'home') return 1;
            return a.localeCompare(b);
        });

        entries.forEach(([name, node]) => {
            const route = node._route;
            if (!route) return;

            const children = Object.entries(node).filter(([key]) => key !== '_route');
            const hasChildren = children.length > 0;
            const isHome = name === 'home';
            const routePath = route.name;
            const routeDepth = getRouteDepth(routePath);
            const canAddChild = routeDepth < 4; // max depth 5 = index 4
            const isExpanded = expandedNodes.has(routePath) || (expandedNodes.size === 0 && depth === 0);
            const layout = layouts[routePath] || { menu: true, footer: true };

            if (hasChildren) {
                const treeNode = document.createElement('div');
                treeNode.className = 'sitemap__tree-node' + (isExpanded ? ' sitemap__tree-node--open' : '');
                treeNode.style.setProperty('--depth', String(depth));
                treeNode.setAttribute('data-route-path', routePath);

                const header = document.createElement('div');
                header.className = 'sitemap__tree-header';

                const toggleBtn = document.createElement('button');
                toggleBtn.className = 'sitemap__tree-toggle';
                toggleBtn.type = 'button';
                toggleBtn.setAttribute('aria-label', t('treeToggle'));
                toggleBtn.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.chevronRight, 12));
                header.appendChild(toggleBtn);

                const routeSpan = document.createElement('span');
                routeSpan.className = 'sitemap__route sitemap__route--parent';
                routeSpan.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.folder, 14, 'sitemap__route-icon'));
                const nameSpan = document.createElement('span');
                nameSpan.className = 'sitemap__route-name';
                nameSpan.textContent = name;
                routeSpan.appendChild(nameSpan);
                routeSpan.appendChild(_renderRoutePath(route.path, resolvers[routePath]));
                header.appendChild(routeSpan);

                header.appendChild(_renderLayoutToggles(routePath, layout));
                header.appendChild(_renderRouteActions(routePath, canAddChild, isHome, hasChildren, routeDepth));
                treeNode.appendChild(header);

                const childrenWrap = document.createElement('div');
                childrenWrap.className = 'sitemap__tree-children';
                childrenWrap.appendChild(renderRouteTree(node, depth + 1, routePath));
                treeNode.appendChild(childrenWrap);

                fragment.appendChild(treeNode);
            } else {
                const leafNode = document.createElement('div');
                leafNode.className = 'sitemap__route sitemap__route--leaf';
                leafNode.style.setProperty('--depth', String(depth));
                leafNode.setAttribute('data-route-path', routePath);

                const iconPath = isHome ? QuickSiteUtils.ICON_PATHS.home : QuickSiteUtils.ICON_PATHS.file;
                leafNode.appendChild(QSDom.iconEl(iconPath, 14, 'sitemap__route-icon'));

                const nameSpan = document.createElement('span');
                nameSpan.className = 'sitemap__route-name';
                nameSpan.textContent = name;
                leafNode.appendChild(nameSpan);

                leafNode.appendChild(_renderRoutePath(route.path, resolvers[routePath]));
                leafNode.appendChild(_renderLayoutToggles(routePath, layout));
                leafNode.appendChild(_renderRouteActions(routePath, canAddChild, isHome, hasChildren, routeDepth));

                fragment.appendChild(leafNode);
            }
        });

        return fragment;
    }

    // ========================================================================
    // Summary bar (its counts are the dashboard sitemap card's words)
    // ========================================================================

    function renderSummary(data, validationData) {
        const routes = data.routes || [];

        const summary = document.createElement('div');
        summary.className = 'sitemap__summary';

        const totalSpan = document.createElement('span');
        totalSpan.className = 'sitemap__total';
        totalSpan.textContent = QSPanelWords.count('dashboard.sitemap.urlCount', data.totalUrls);
        summary.appendChild(totalSpan);

        const dividerA = document.createElement('span');
        dividerA.className = 'sitemap__divider';
        dividerA.textContent = '•';
        summary.appendChild(dividerA);

        const routesSpan = document.createElement('span');
        routesSpan.textContent = QSPanelWords.count('dashboard.sitemap.routeCount', routes.length);
        summary.appendChild(routesSpan);

        const dividerB = document.createElement('span');
        dividerB.className = 'sitemap__divider';
        dividerB.textContent = '•';
        summary.appendChild(dividerB);

        summary.appendChild(renderCoverage(data, validationData));
        return summary;
    }

    // ========================================================================
    // Language Coverage
    // ========================================================================

    /** A coverage figure (validateTranslations' percent, two decimals at most) in the panel's language: "86.67%". */
    function _percentText(percent) {
        return QSPanelWords.number(percent / 100, { style: 'percent', maximumFractionDigits: 2 });
    }

    function renderCoverage(data, validationData) {
        const multilingual = data.multilingual || false;
        const defaultLang = data.defaultLang || 'en';
        const languages = data.languages || [];
        const languageNames = data.languageNames || {};
        const coverage = validationData || {};

        if (!multilingual || languages.length <= 1) {
            const ghost = document.createElement('span');
            ghost.className = 'badge';
            ghost.textContent = languages[0]?.toUpperCase() || 'EN';
            return ghost;
        }

        const sorted = [...languages].sort((a, b) => {
            if (a === defaultLang) return -1;
            if (b === defaultLang) return 1;
            return a.localeCompare(b);
        });

        const wrap = document.createElement('div');
        wrap.style.cssText = 'display:flex; gap:var(--space-sm); flex-wrap:wrap; align-items:center;';

        sorted.forEach(lang => {
            const langName = languageNames[lang] || lang.toUpperCase();
            const isDefault = lang === defaultLang;
            const langCoverage = coverage[lang];
            const coveragePercent = langCoverage?.coverage_percent ?? null;
            const missingCount = langCoverage?.total_missing ?? 0;
            const coverageClass = coveragePercent !== null ? QSSitemapTree.coverageClass(coveragePercent) : '';
            let tooltip = langName;
            if (coveragePercent !== null) {
                const figures = { language: langName, percent: _percentText(coveragePercent) };
                tooltip = missingCount > 0
                    ? QSPanelWords.count('sitemapPage.coverageTooltipMissing', missingCount, figures)
                    : t('coverageTooltip', figures);
            }

            const badge = document.createElement('span');
            badge.className = 'sitemap-lang-badge' + (coverageClass ? ' ' + coverageClass : '');
            badge.title = tooltip;

            const flag = document.createElement('span');
            flag.className = 'sitemap-lang-badge__flag';
            flag.textContent = QSSitemapTree.flagEmoji(lang);
            badge.appendChild(flag);

            const code = document.createElement('span');
            code.className = 'sitemap-lang-badge__code';
            code.textContent = lang.toUpperCase();
            badge.appendChild(code);

            if (isDefault) {
                const star = document.createElement('span');
                star.className = 'sitemap-lang-badge__default';
                star.textContent = '*';
                badge.appendChild(star);
            }

            if (coveragePercent !== null) {
                const pct = document.createElement('span');
                pct.className = 'sitemap-lang-badge__pct';
                pct.textContent = _percentText(coveragePercent);
                badge.appendChild(pct);
            }

            wrap.appendChild(badge);
        });

        return wrap;
    }

    // ========================================================================
    // Reachability Graph
    // ========================================================================

    /**
     * Build the 3-column stats strip (total / reachable / orphans).
     */
    function _renderReachabilityStats(data) {
        const { total_routes, reachable_count, orphan_count } = data;
        const stats = document.createElement('div');
        stats.style.cssText = 'display:flex; gap:var(--space-lg); flex-wrap:wrap; margin-bottom:var(--space-lg);';

        function statBlock(value, label, color) {
            const block = document.createElement('div');
            block.style.textAlign = 'center';
            const val = document.createElement('div');
            val.style.cssText = 'font-size:var(--font-size-2xl); font-weight:var(--font-weight-bold);' + (color ? ' color:' + color + ';' : '');
            val.textContent = QSPanelWords.number(value);
            const lbl = document.createElement('div');
            lbl.style.cssText = 'font-size:var(--font-size-sm); color:var(--admin-text-muted);';
            lbl.textContent = label;
            block.appendChild(val);
            block.appendChild(lbl);
            return block;
        }

        stats.appendChild(statBlock(total_routes, t('totalRoutes')));
        stats.appendChild(statBlock(reachable_count, t('reachable'), 'var(--admin-success)'));
        stats.appendChild(statBlock(orphan_count, t('orphans'),
            orphan_count > 0 ? 'var(--admin-error)' : 'var(--admin-text-muted)'));
        return stats;
    }

    /**
     * Orphan-routes section. Returns null when there are no orphans so the
     * caller can skip the divider visually.
     */
    function _renderReachabilityOrphans(orphans) {
        if (!orphans || orphans.length === 0) return null;
        const section = document.createElement('div');
        section.style.marginBottom = 'var(--space-lg)';

        const h3 = document.createElement('h3');
        h3.style.cssText = 'margin-bottom:var(--space-sm); color:var(--admin-error);';
        h3.textContent = t('unreachableRoutes');
        section.appendChild(h3);

        const list = document.createElement('div');
        list.style.cssText = 'display:flex; gap:var(--space-xs); flex-wrap:wrap;';
        orphans.forEach(r => {
            const badge = document.createElement('span');
            badge.className = 'admin-badge admin-badge--error';
            badge.textContent = '/' + r;
            list.appendChild(badge);
        });
        section.appendChild(list);

        const hint = document.createElement('p');
        hint.style.cssText = 'font-size:var(--font-size-sm); color:var(--admin-text-muted); margin-top:var(--space-xs);';
        hint.textContent = t('unreachableHint');
        section.appendChild(hint);
        return section;
    }

    /**
     * Global menu / footer link rows.
     */
    function _renderReachabilityGlobalNav(globalLinks) {
        const section = document.createElement('div');
        section.style.marginBottom = 'var(--space-lg)';

        const h3 = document.createElement('h3');
        h3.style.marginBottom = 'var(--space-sm)';
        h3.textContent = t('globalNav');
        section.appendChild(h3);

        // label: the row's word, its colon in it ("Menu:")
        function navRow(label, links, isLast) {
            const row = document.createElement('div');
            if (!isLast) row.style.marginBottom = 'var(--space-xs)';
            const strong = document.createElement('strong');
            strong.textContent = label;
            row.appendChild(strong);
            row.appendChild(document.createTextNode(' '));
            if (links && links.length > 0) {
                links.forEach((r, i) => {
                    const badge = document.createElement('span');
                    badge.className = 'admin-badge admin-badge--info';
                    badge.textContent = '/' + r;
                    row.appendChild(badge);
                    if (i < links.length - 1) row.appendChild(document.createTextNode(' '));
                });
            } else {
                const em = document.createElement('em');
                em.textContent = t('none');
                row.appendChild(em);
            }
            return row;
        }

        section.appendChild(navRow(t('menu'), globalLinks?.menu, false));
        section.appendChild(navRow(t('footer'), globalLinks?.footer, true));
        return section;
    }

    /**
     * Link-graph table: each route → its outgoing internal links.
     */
    function _renderReachabilityLinkGraph(graph, orphans) {
        const section = document.createElement('div');

        const h3 = document.createElement('h3');
        h3.style.marginBottom = 'var(--space-sm)';
        h3.textContent = t('linkGraph');
        section.appendChild(h3);

        const desc = document.createElement('p');
        desc.style.cssText = 'font-size:var(--font-size-sm); color:var(--admin-text-muted); margin-bottom:var(--space-sm);';
        desc.textContent = t('linkGraphDesc');
        section.appendChild(desc);

        const table = document.createElement('table');
        table.className = 'admin-table';
        table.style.width = '100%';

        const thead = document.createElement('thead');
        const headerRow = document.createElement('tr');
        const th1 = document.createElement('th');
        th1.textContent = t('route');
        headerRow.appendChild(th1);
        headerRow.appendChild(document.createElement('th'));
        const th3 = document.createElement('th');
        th3.textContent = t('linksTo');
        headerRow.appendChild(th3);
        thead.appendChild(headerRow);
        table.appendChild(thead);

        const tbody = document.createElement('tbody');
        const sortedRoutes = Object.keys(graph || {}).sort();
        sortedRoutes.forEach(route => {
            const targets = (graph[route] || []).sort();
            const isOrphan = orphans && orphans.includes(route);
            const row = document.createElement('tr');

            const td1 = document.createElement('td');
            const routeBadge = document.createElement('span');
            routeBadge.className = 'admin-badge ' + (isOrphan ? 'admin-badge--error' : 'admin-badge--success');
            routeBadge.textContent = '/' + route;
            td1.appendChild(routeBadge);
            row.appendChild(td1);

            const td2 = document.createElement('td');
            td2.style.fontSize = 'var(--font-size-sm)';
            td2.textContent = '→';
            row.appendChild(td2);

            const td3 = document.createElement('td');
            if (targets.length > 0) {
                targets.forEach((target, idx) => {
                    const cls = (orphans && orphans.includes(target)) ? 'admin-badge--error' : 'admin-badge--muted';
                    const badge = document.createElement('span');
                    badge.className = 'admin-badge admin-badge--small ' + cls;
                    badge.textContent = '/' + target;
                    td3.appendChild(badge);
                    if (idx < targets.length - 1) td3.appendChild(document.createTextNode(' '));
                });
            } else {
                const em = document.createElement('em');
                em.style.color = 'var(--admin-text-muted)';
                em.textContent = t('noLinks');
                td3.appendChild(em);
            }
            row.appendChild(td3);
            tbody.appendChild(row);
        });
        table.appendChild(tbody);
        section.appendChild(QSDom.tableWrapper(table));
        return section;
    }

    /**
     * Top-level reachability render. Returns a DocumentFragment so the
     * caller can swap it into the section via replaceChildren.
     */
    function renderReachability(data) {
        if (!data) {
            const p = document.createElement('p');
            p.style.color = 'var(--admin-text-muted)';
            p.textContent = t('reachabilityError');
            return p;
        }

        const fragment = document.createDocumentFragment();
        const { orphan_count, orphans, graph, global_links } = data;
        const allGood = orphan_count === 0;

        // Status banner
        const banner = document.createElement('div');
        banner.className = 'admin-alert ' + (allGood ? 'admin-alert--success' : 'admin-alert--warning');
        banner.style.marginBottom = 'var(--space-lg)';
        banner.appendChild(QSDom.iconEl(allGood ? ICONS.allReachable : QuickSiteUtils.ICON_PATHS.warning, 20));
        const bannerStrong = document.createElement('strong');
        bannerStrong.textContent = allGood
            ? t('allReachable')
            : QSPanelWords.count('sitemapPage.orphanRoutesFound', orphan_count);
        banner.appendChild(bannerStrong);
        fragment.appendChild(banner);

        fragment.appendChild(_renderReachabilityStats(data));
        const orphansEl = _renderReachabilityOrphans(orphans);
        if (orphansEl) fragment.appendChild(orphansEl);
        fragment.appendChild(_renderReachabilityGlobalNav(global_links));
        fragment.appendChild(_renderReachabilityLinkGraph(graph, orphans));

        return fragment;
    }

    // ========================================================================
    // Inline Add Route Form
    // ========================================================================

    /**
     * The route an "Add child" adds under. Home is the site's root: its children are the top-level
     * routes, so on home Add child opens the form "Add root route" opens.
     */
    function _addChildParent(route) {
        return route === 'home' ? null : route;
    }

    function showInlineAddForm(parentRoute) {
        // Remove any existing inline form
        hideInlineAddForm();

        const isRoot = !parentRoute;

        const form = document.createElement('div');
        form.className = 'sitemap-inline-form';
        form.id = 'sitemap-add-form';

        const labelSpan = document.createElement('span');
        labelSpan.className = 'sitemap-inline-form__label';
        labelSpan.textContent = isRoot ? t('newRoute') : t('newChildOf', { route: parentRoute });
        form.appendChild(labelSpan);

        const nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.className = 'admin-input admin-input--sm';
        nameInput.id = 'sitemap-new-route-name';
        nameInput.placeholder = isRoot ? t('routeNameNested') : t('routeName');
        // Escape the '/' inside the class — an unescaped '/' is invalid in a character
        // class under the RegExp 'v' flag that modern browsers use to compile the
        // pattern attribute (throws "invalid character in class" while typing).
        nameInput.setAttribute('pattern', '[a-z0-9\\-\\/]+');
        nameInput.autofocus = true;
        form.appendChild(nameInput);

        const createBtn = document.createElement('button');
        createBtn.type = 'button';
        createBtn.className = 'admin-btn admin-btn--primary';
        createBtn.id = 'sitemap-create-btn';
        createBtn.textContent = t('create');
        form.appendChild(createBtn);

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'admin-btn admin-btn--ghost';
        cancelBtn.id = 'sitemap-cancel-btn';
        cancelBtn.textContent = t('cancel');
        form.appendChild(cancelBtn);

        const errorSpan = document.createElement('span');
        errorSpan.className = 'sitemap-inline-form__error';
        errorSpan.id = 'sitemap-add-error';
        form.appendChild(errorSpan);

        if (isRoot) {
            // Insert at top of tree container
            const treeContainer = document.getElementById('sitemap-tree-container');
            treeContainer.prepend(form);
        } else {
            // Insert after the route's tree header or leaf element
            const routeEl = document.querySelector(`[data-route-path="${CSS.escape(parentRoute)}"]`);
            if (routeEl) {
                const header = routeEl.querySelector('.sitemap__tree-header') || routeEl;
                header.after(form);
            }
        }

        nameInput.focus();

        // Segment validation matches the server-side rules in
        // addRoute.php. Two valid shapes:
        //   1. Literal: lowercase letters / digits / hyphens (no leading/
        //      trailing hyphen).
        //   2. Param: ':' followed by a lowercase identifier
        //      ([a-z_][a-z0-9_]*). Captures URL path-segment values into
        //      the matched route at request time.
        // Final / leading slash + empty segments are not accepted.
        const isLiteralSeg = (s) => /^[a-z0-9][a-z0-9-]*[a-z0-9]$|^[a-z0-9]$/.test(s);
        const isParamSeg   = (s) => /^:[a-z_][a-z0-9_]*$/.test(s);

        const doCreate = async () => {
            const name = nameInput.value.trim();
            if (!name) return;

            // Split + validate each segment. Empty segments (e.g. leading
            // or trailing slash, double slash) fail both checks → invalid.
            const segments = name.split('/');
            const badSeg = segments.find(s => !isLiteralSeg(s) && !isParamSeg(s));
            if (badSeg !== undefined) {
                document.getElementById('sitemap-add-error').textContent = t('invalidSegment', { segment: badSeg });
                return;
            }

            QSDom.setButtonBusy(createBtn, t('create'));

            try {
                // Build full route path — addRoute handles cascade parent creation
                const fullRoute = parentRoute ? parentRoute + '/' + name : name;
                const body = { route: fullRoute };

                const result = await QuickSiteAdmin.apiRequest('addRoute', 'POST', body);
                if (result.ok) {
                    // The server's ApiResponse envelope is
                    //   {status, code, message, data: {…inner payload…}}
                    // so the addRoute response data (cascade_created, warnings,
                    // route, etc.) lives at result.data.data — NOT result.data,
                    // which is the envelope itself.
                    const payload = result.data?.data || {};

                    // Remember expanded state + expand parent
                    saveExpandedState();
                    if (parentRoute) expandedNodes.add(parentRoute);
                    // Also expand any cascade-created parents
                    if (Array.isArray(payload.cascade_created)) {
                        payload.cascade_created.forEach(r => expandedNodes.add(r));
                    }
                    QuickSiteAdmin.showToast(t('routeCreated'), 'success');
                    await _writeFirstTitles((payload.cascade_created || []).concat(fullRoute));

                    // Server-side conflict warnings show as toasts: each its
                    // own message (the command's words), else its type.
                    if (Array.isArray(payload.warnings) && payload.warnings.length > 0) {
                        payload.warnings.forEach((w) => {
                            const msg = w.message || w.type || t('routeWarning');
                            QuickSiteAdmin.showToast(msg, 'warning');
                        });
                    }

                    await refreshAll();
                } else {
                    document.getElementById('sitemap-add-error').textContent = result.data?.message || QSPanelWords.t('common.status.error');
                    createBtn.disabled = false;
                    createBtn.textContent = t('create');
                }
            } catch (err) {
                document.getElementById('sitemap-add-error').textContent = err.message;
                createBtn.disabled = false;
                createBtn.textContent = t('create');
            }
        };

        createBtn?.addEventListener('click', doCreate);
        nameInput?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') doCreate();
            if (e.key === 'Escape') hideInlineAddForm();
        });
        cancelBtn?.addEventListener('click', hideInlineAddForm);
    }

    function hideInlineAddForm() {
        document.getElementById('sitemap-add-form')?.remove();
    }

    // ========================================================================
    // Context Menu
    // ========================================================================

    /**
     * Build one context-menu button. icon is the inner markup of its <svg>,
     * a constant (a QuickSiteUtils.ICON_PATHS entry or one of ICONS).
     * data-ctx-action + data-route attrs feed the delegated click handler below.
     */
    function _ctxMenuItem({ action, route, icon, label, danger, disabled, hasChildren }) {
        const btn = document.createElement('button');
        btn.className = 'sitemap-ctx__item'
            + (danger ? ' sitemap-ctx__item--danger' : '')
            + (disabled ? ' sitemap-ctx__item--disabled' : '');
        if (action) btn.setAttribute('data-ctx-action', action);
        if (route !== undefined) btn.setAttribute('data-route', route);
        if (hasChildren !== undefined) btn.setAttribute('data-has-children', String(hasChildren));
        if (disabled) btn.disabled = true;
        btn.appendChild(QSDom.iconEl(icon, 14));
        btn.appendChild(document.createTextNode(' ' + label));
        return btn;
    }

    function showContextMenu(button) {
        closeContextMenu();
        contextMenuOpener = button;

        const route = button.dataset.route;
        const isHome = button.dataset.isHome === 'true';
        const hasChildren = button.dataset.hasChildren === 'true';
        const depth = parseInt(button.dataset.depth || '0');
        const canAddChild = depth < 4;

        const menu = document.createElement('div');
        menu.className = 'sitemap-ctx';

        if (canAddChild) {
            menu.appendChild(_ctxMenuItem({
                action: 'add-child', route,
                label: t('addChild'),
                icon: QuickSiteUtils.ICON_PATHS.plus,
            }));
        }

        menu.appendChild(_ctxMenuItem({
            action: 'view-in-editor', route,
            label: t('viewInEditor'),
            icon: ICONS.viewInEditor,
        }));

        menu.appendChild(_ctxMenuItem({
            action: 'open-page', route,
            label: t('openPage'),
            icon: QuickSiteUtils.ICON_PATHS.externalLink,
        }));

        // The panel's pencil, as every edit control draws it.
        menu.appendChild(_ctxMenuItem({
            action: 'edit-title', route,
            label: t('editTitle'),
            icon: QuickSiteUtils.ICON_PATHS.edit,
        }));

        // Configure-resolver opens the per-route data
        // resolver editor (route-resolvers.json sidecar). Server-rack icon
        // signals "server-side data fetch" — distinct from edit-title's
        // pencil (content) and the layout-toggle hamburger/footer icons.
        menu.appendChild(_ctxMenuItem({
            action: 'configure-resolver', route,
            label: t('configureResolver'),
            icon: ICONS.resolver,
        }));

        const divider = document.createElement('div');
        divider.className = 'sitemap-ctx__divider';
        menu.appendChild(divider);

        if (!isHome) {
            menu.appendChild(_ctxMenuItem({
                action: 'delete', route, hasChildren,
                label: t('deleteRoute'),
                danger: true, icon: QuickSiteUtils.ICON_PATHS.trash,
            }));
        } else {
            menu.appendChild(_ctxMenuItem({
                disabled: true,
                label: t('cannotDeleteHome'),
                icon: QuickSiteUtils.ICON_PATHS.trash,
            }));
        }

        // Position using fixed positioning relative to button
        const rect = button.getBoundingClientRect();
        menu.style.position = 'fixed';
        menu.style.top = (rect.bottom + 4) + 'px';
        menu.style.right = (window.innerWidth - rect.right) + 'px';
        menu.style.left = 'auto';
        document.body.appendChild(menu);
        openContextMenu = menu;

        // The keyboard, as in a menu: its first item takes the focus; the arrows move between its items; Escape closes it
        // and gives the focus back to the ⋮, and so does Tab, from which the browser then moves on to what follows the ⋮.
        const items = () => Array.from(menu.querySelectorAll('[data-ctx-action]:not([disabled])'));
        menu.addEventListener('keydown', (e) => {
            const list = items();
            const at = list.indexOf(document.activeElement);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!list.length) return;
                const step = e.key === 'ArrowDown' ? 1 : -1;
                list[(at + step + list.length) % list.length].focus();
            } else if (e.key === 'Escape' || e.key === 'Tab') {
                if (e.key === 'Escape') e.preventDefault();
                closeContextMenu();
                if (button.isConnected) button.focus();
            }
        });
        const firstItem = items()[0];
        if (firstItem) firstItem.focus();

        // Handle clicks on context menu items
        menu.addEventListener('click', (e) => {
            const ctxItem = e.target.closest('[data-ctx-action]');
            if (!ctxItem) return;
            e.preventDefault();
            e.stopPropagation();
            const action = ctxItem.dataset.ctxAction;
            const itemRoute = ctxItem.dataset.route;

            closeContextMenu();
            handleContextAction(action, itemRoute, ctxItem);
        });

        // Close on outside click
        setTimeout(() => {
            document.addEventListener('click', closeContextMenuOnOutside);
        }, 0);
    }

    function closeContextMenu() {
        if (openContextMenu) {
            openContextMenu.remove();
            openContextMenu = null;
        }
        document.removeEventListener('click', closeContextMenuOnOutside);
    }

    function closeContextMenuOnOutside(e) {
        if (openContextMenu && !openContextMenu.contains(e.target)) {
            closeContextMenu();
        }
    }

    // ========================================================================
    // Delete Route
    // ========================================================================

    async function deleteRoute(route, hasChildren) {
        const childCount = hasChildren ? countDescendantsForRoute(route) : 0;
        // The question names the route; a route with children says they go with it.
        const message = hasChildren
            ? QSPanelWords.count('sitemapPage.deleteConfirmChildrenCount', childCount, { route })
            : '';

        if (!(await QuickSiteUtils.confirm(message, {
            title: t('deleteConfirm', { route }),
            type: 'danger',
            confirmText: t('deleteRoute'),
            returnFocus: () => (contextMenuOpener && contextMenuOpener.isConnected ? contextMenuOpener : null),
        }))) return;

        try {
            const body = { route };
            if (hasChildren) body.force = true;

            const result = await QuickSiteAdmin.apiRequest('deleteRoute', 'DELETE', body);
            if (result.ok) {
                saveExpandedState();
                expandedNodes.delete(route);
                QuickSiteAdmin.showToast(t('routeDeleted'), 'success');
                await refreshAll();
            } else {
                QuickSiteAdmin.showToast(result.data?.message || t('deleteFailed'), 'error');
            }
        } catch (err) {
            QuickSiteAdmin.showToast(t('errorMessage', { message: err.message }), 'error');
        }
    }

    function countDescendantsForRoute(routePath) {
        // Walk the sitemapData routes to count children under routePath
        if (!sitemapData?.routes) return 0;
        return sitemapData.routes.filter(r => r.name !== routePath && r.name.startsWith(routePath + '/')).length;
    }

    // ========================================================================
    // State Management
    // ========================================================================

    function saveExpandedState() {
        expandedNodes = new Set();
        document.querySelectorAll('.sitemap__tree-node--open').forEach(node => {
            const path = node.dataset.routePath;
            if (path) expandedNodes.add(path);
        });
    }

    // ========================================================================
    // Data Loading & Full Render
    // ========================================================================

    async function loadSitemapData() {
        const [sitemapResult, reachabilityResult, validationResult] = await Promise.all([
            QuickSiteAdmin.apiRequest('getSiteMap'),
            QuickSiteAdmin.apiRequest('analyzeReachability'),
            QuickSiteAdmin.apiRequest('validateTranslations')
        ]);

        if (!sitemapResult.ok || !sitemapResult.data?.data) {
            throw new Error(sitemapResult.data?.message || t('error'));
        }

        sitemapData = sitemapResult.data.data;
        reachabilityData = reachabilityResult.ok ? reachabilityResult.data?.data : null;

        const validationData = validationResult.ok ? validationResult.data?.data?.validation_results : {};

        return { sitemapData, reachabilityData, validationData };
    }

    function renderAll(data) {
        const { sitemapData: sd, reachabilityData: rd, validationData: vd } = data;

        // Tree
        const treeContainer = document.getElementById('sitemap-tree-container');
        const routes = sd.routes || [];

        if (routes.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'admin-empty';
            empty.style.padding = 'var(--space-lg)';
            const p = document.createElement('p');
            p.textContent = t('emptyHint');
            empty.appendChild(p);
            treeContainer.replaceChildren(empty);
        } else {
            const routeTree = QSSitemapTree.buildRouteTree(routes);
            const routesWrap = document.createElement('div');
            routesWrap.className = 'sitemap__routes sitemap__routes--flat';
            routesWrap.appendChild(renderRouteTree(routeTree));
            treeContainer.replaceChildren(renderSummary(sd, vd), routesWrap);
        }

        // Reachability
        const reachContainer = document.getElementById('sitemap-reachability-container');
        reachContainer.replaceChildren(renderReachability(rd));
    }

    async function refreshAll() {
        try {
            const data = await loadSitemapData();
            renderAll(data);
        } catch (err) {
            console.error('Sitemap refresh error:', err);
        }
        // A route added or deleted: the Sitemap File's links follow, the choices on screen kept
        if (sitemapLinksShown) await loadSitemapLinks();
    }

    // ========================================================================
    // Context Action Handler (shared by tree delegation + context menu)
    // ========================================================================

    async function toggleRouteLayout(btn) {
        const route = btn.dataset.route;
        const field = btn.dataset.action === 'toggle-menu' ? 'menu' : 'footer';
        const layouts = sitemapData?.routeLayouts || {};
        const current = layouts[route] || { menu: true, footer: true };
        const newValue = !current[field];

        // Optimistic UI update
        btn.classList.toggle('sitemap-layout-toggle--on', newValue);
        btn.title = _layoutToggleTitle(field, newValue);

        try {
            const result = await QuickSiteAdmin.apiRequest('setRouteLayout', 'POST', {
                route: route,
                menu: field === 'menu' ? newValue : current.menu,
                footer: field === 'footer' ? newValue : current.footer
            });
            if (result.ok) {
                // Update local data
                if (!sitemapData.routeLayouts) sitemapData.routeLayouts = {};
                sitemapData.routeLayouts[route] = {
                    menu: field === 'menu' ? newValue : current.menu,
                    footer: field === 'footer' ? newValue : current.footer
                };
                // Refresh reachability (menu/footer visibility affects reachable routes)
                const reachResult = await QuickSiteAdmin.apiRequest('analyzeReachability');
                if (reachResult.ok) {
                    reachabilityData = reachResult.data?.data || null;
                    const reachContainer = document.getElementById('sitemap-reachability-container');
                    if (reachContainer) reachContainer.replaceChildren(renderReachability(reachabilityData));
                }
            } else {
                // Revert
                btn.classList.toggle('sitemap-layout-toggle--on', !newValue);
                btn.title = _layoutToggleTitle(field, !newValue);
                QuickSiteAdmin.showToast(result.data?.message || QSPanelWords.t('common.status.error'), 'error');
            }
        } catch (err) {
            btn.classList.toggle('sitemap-layout-toggle--on', !newValue);
            btn.title = _layoutToggleTitle(field, !newValue);
            QuickSiteAdmin.showToast(t('errorMessage', { message: err.message }), 'error');
        }
    }

    function handleContextAction(action, route, element) {
        switch (action) {
            case 'add-child':
                showInlineAddForm(_addChildParent(route));
                break;
            case 'view-in-editor':
                window.location.href = QUICKSITE_CONFIG.adminBase + '/preview?target=page-' + encodeURIComponent(route);
                break;
            case 'open-page': {
                const routeData = sitemapData?.routes?.find(r => r.name === route);
                const url = routeData?.urls?.[sitemapData.defaultLang] || routeData?.urls?.['default'];
                // The page has no hold on this one. A route with no address has no page to open.
                if (url) window.open(url, '_blank', 'noopener');
                break;
            }
            case 'delete':
                deleteRoute(route, element?.dataset?.hasChildren === 'true');
                break;
            case 'edit-title':
                openEditTitleModal(route);
                break;
            case 'configure-resolver':
                // Always go through the list view.
                // For single-resolver routes the list shows ONE entry +
                // "+ Add resolver"; for multi it shows them all. The
                // per-resolver modal opens FROM the list (a row's pencil / + Add).
                openResolverListModal(route);
                break;
        }
    }

    // ========================================================================
    // Edit page title (modal triggered from context menu)
    // ========================================================================
    // The `page.titles.<route>` translation lives in the per-language
    // translation files. To fix missing/wrong titles without digging into
    // the translation editor, this modal shows ONE input per configured
    // language pre-filled with the current value (empty when missing).
    // Save writes only the languages the user actually changed.

    // The titles come from the panel's one list of the site's words (QSSiteWords), read again each time the dialog
    // opens: a read that fails caches nothing, and a title written elsewhere since (the editor, another tab) shows.

    /**
     * Where a dialog opened from the ⋮ menu gives the focus back when it closes: the ⋮ that opened the menu (the menu's
     * item is gone by then, the menu closing before the dialog opens), or, when a save drew the tree again meanwhile,
     * the ⋮ of the same route in the new tree.
     */
    function _contextMenuOpenerForFocus() {
        if (!contextMenuOpener) return null;
        if (contextMenuOpener.isConnected) return contextMenuOpener;
        const route = contextMenuOpener.dataset.route;
        return Array.from(document.querySelectorAll('[data-action="context-menu"]'))
            .find((btn) => btn.dataset.route === route) || null;
    }

    // DOM refs cached on first call. The box opens in the panel's one modal: Escape and a click on the backdrop close
    // it as its × and Cancel do (closeEditTitleModal).
    /**
     * Pages just made get their title in each of the site's languages, as the pages QuickSite writes itself have
     * theirs: the last part of the address, which is what a page with no title shows. One that has a title already (a
     * page of that address was deleted, its words kept) keeps it; a parameter's page gets none, since what it shows is
     * the value in the address asked.
     */
    async function _writeFirstTitles(routes) {
        if (!QuickSiteAdmin.canRun('setTranslationKeys')) return;
        const list = await QSSiteWords.read({ fresh: true });
        if (!list) return;
        const langs = list.multilingual ? list.languages : [list.defaultLanguage];
        for (const lang of langs) {
            const tree = list.words[QSSiteWords.shownLanguage(list, lang)] || {};
            const words = {};
            routes.forEach((route) => {
                const name = route.split('/').pop().replace(/-+/g, ' ').trim();
                const key = 'page.titles.' + route;
                if (name && name.charAt(0) !== ':' && !_readDotKey(tree, key)) words[key] = name.charAt(0).toUpperCase() + name.slice(1);
            });
            if (Object.keys(words).length === 0) continue;
            const done = await QSSiteWords.write(lang, words);
            if (!done.ok) QuickSiteAdmin.showToast(t('editTitleFailure', { lang, message: done.message }), 'warning');
        }
    }

    let _editTitleRefs = null;
    let _editTitleShown = null;   // the open dialog ({close} from QuickSiteUtils.openModal), or null
    function _ensureEditTitleRefs() {
        if (_editTitleRefs) return _editTitleRefs;
        _editTitleRefs = {
            modal:  document.getElementById('sitemap-edit-title-modal'),
            close:  document.getElementById('sitemap-edit-title-close'),
            cancel: document.getElementById('sitemap-edit-title-cancel'),
            save:   document.getElementById('sitemap-edit-title-save'),
            route:  document.getElementById('sitemap-edit-title-route'),
            rows:   document.getElementById('sitemap-edit-title-rows'),
            status: document.getElementById('sitemap-edit-title-status'),
        };
        // Wire one-time listeners.
        if (_editTitleRefs.close)  _editTitleRefs.close.addEventListener('click', closeEditTitleModal);
        if (_editTitleRefs.cancel) _editTitleRefs.cancel.addEventListener('click', closeEditTitleModal);
        if (_editTitleRefs.save)   _editTitleRefs.save.addEventListener('click', submitEditTitleModal);
        return _editTitleRefs;
    }

    // Walk a nested translation object via dot-notation. Returns the
    // resolved string OR null when any segment is missing or not a
    // string (e.g. a parent that's a branch object).
    function _readDotKey(tree, dotPath) {
        if (!tree || typeof tree !== 'object') return null;
        const parts = dotPath.split('.');
        let cursor = tree;
        for (let i = 0; i < parts.length; i++) {
            if (!cursor || typeof cursor !== 'object') return null;
            cursor = cursor[parts[i]];
        }
        return (typeof cursor === 'string') ? cursor : null;
    }

    async function openEditTitleModal(route) {
        const refs = _ensureEditTitleRefs();
        if (!refs.modal) {
            console.warn('[sitemap] Edit-title modal markup not found in DOM');
            return;
        }
        if (_editTitleShown) return;
        const langs = (sitemapData && Array.isArray(sitemapData.languages))
            ? sitemapData.languages
            : (sitemapData && sitemapData.defaultLang ? [sitemapData.defaultLang] : ['en']);
        const titleKey = 'page.titles.' + route;

        // Reset modal UI.
        refs.route.textContent = '"' + route + '"';
        refs.rows.replaceChildren();
        refs.status.textContent = t('loading');
        refs.status.style.color = '';
        refs.save.disabled = true;
        // It opens at once, showing that the words are being read: the language fields are drawn once they are, so
        // until then the focus waits on Cancel (Save stays disabled), and the first field takes it when drawn.
        const shown = QuickSiteUtils.openModal(refs.modal, {
            focusable: () => QuickSiteUtils.focusables(refs.modal),
            first: refs.cancel,
            dismiss: closeEditTitleModal,
            returnFocus: _contextMenuOpenerForFocus,
        });
        _editTitleShown = shown;

        // Every language's words, from the one list: on a one-language site default.json, the file its pages read.
        const list = await QSSiteWords.read({ fresh: true });
        // Closed (or opened again) while the words were read: this opening has nothing left to fill.
        if (_editTitleShown !== shown) return;
        if (!list) {
            refs.status.textContent = t('editTitleReadFailed');
            refs.status.style.color = 'var(--admin-error)';
            return;
        }
        const trees = langs.map((lang) => list.words[QSSiteWords.shownLanguage(list, lang)] || {});

        // Build one input row per language. Marked --missing when the
        // key resolves to null/empty in that language so the user
        // immediately sees which need filling.
        //
        // createElement throughout: the project's escapeHtml is a
        // text-node escaper (textContent→innerHTML), not an attribute
        // escaper — it does NOT encode `"`, so passing a value
        // containing a double-quote into a `value="${esc(v)}"`
        // template would close the attribute early and corrupt the
        // row markup (the user could end up with phantom links /
        // unexpected click behaviour, e.g. page-reloading clicks).
        // createElement + setAttribute / property assignment defers
        // quoting to the browser, which is always correct.
        refs.rows.textContent = '';
        langs.forEach((lang, idx) => {
            const value = _readDotKey(trees[idx], titleKey);
            const hasValue = (typeof value === 'string' && value.length > 0);
            const row = document.createElement('div');
            row.className = 'sitemap-edit-title-row' + (hasValue ? '' : ' sitemap-edit-title-row--missing');

            const langSpan = document.createElement('span');
            langSpan.className = 'sitemap-edit-title-row__lang';
            langSpan.textContent = lang;

            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'admin-input sitemap-edit-title-row__input';
            input.setAttribute('data-title-lang', lang);
            input.setAttribute('data-original', hasValue ? value : '');
            input.value = hasValue ? value : '';
            input.placeholder = t('editTitlePlaceholder', { lang });

            row.appendChild(langSpan);
            row.appendChild(input);
            refs.rows.appendChild(row);
        });

        refs.status.textContent = '';
        refs.save.disabled = false;
        // Focus the first input for fast keyboard editing.
        const firstInput = refs.rows.querySelector('input');
        if (firstInput) firstInput.focus();
    }

    /** Close the edit-title dialog: its ×, Cancel, Escape, the backdrop, and a save that wrote every title. */
    function closeEditTitleModal() {
        if (!_editTitleShown) return;
        const shown = _editTitleShown;
        _editTitleShown = null;
        shown.close();
    }

    async function submitEditTitleModal() {
        const refs = _ensureEditTitleRefs();
        if (!refs.modal) return;
        const shown = _editTitleShown;   // the opening this save closes once it is done
        const inputs = refs.rows.querySelectorAll('input.sitemap-edit-title-row__input');
        if (inputs.length === 0) return;

        // Read which route the modal was opened on from the displayed id
        // (no separate state variable needed — the modal is single-instance
        // and the route shows as a literal in the header).
        const routeTxt = refs.route.textContent || '';
        const route = routeTxt.replace(/^"|"$/g, '');
        if (!route) {
            refs.status.textContent = t('editTitleNoRoute');
            refs.status.style.color = 'var(--admin-error)';
            return;
        }

        // Gather changes: per-language new value WHEN the input differs
        // from its `data-original`. Untouched languages are NOT written
        // (keeps the translation files clean).
        const changes = [];
        inputs.forEach(input => {
            const lang = input.getAttribute('data-title-lang');
            const original = input.getAttribute('data-original') || '';
            const value = input.value;
            if (value !== original) changes.push({ lang, value });
        });
        if (changes.length === 0) {
            refs.status.textContent = t('editTitleNoChanges');
            refs.status.style.color = '';
            return;
        }

        refs.save.disabled = true;
        refs.status.textContent = QSPanelWords.count('sitemapPage.editTitleSaving', changes.length);
        refs.status.style.color = '';

        // Each changed language through the one list of the site's words (QSSiteWords.write(): its answer checked,
        // a refusal's words shown), one after another.
        const titleKey = 'page.titles.' + route;
        const failures = [];
        try {
            for (const { lang, value } of changes) {
                const words = {};
                words[titleKey] = value;
                const done = await QSSiteWords.write(lang, words);
                if (!done.ok) failures.push(t('editTitleFailure', { lang, message: done.message }));
            }
            if (failures.length > 0) {
                // The failures, each a language and the refusal's own words, set apart by a bar
                refs.status.textContent = t('editTitleSavedSome', {
                    saved: QSPanelWords.number(changes.length - failures.length),
                    total: QSPanelWords.number(changes.length),
                    failures: failures.join(' | '),
                });
                refs.status.style.color = 'var(--admin-warning, #b3691e)';
                refs.save.disabled = false;
                if (failures.length < changes.length) await refreshAll();
                return;
            }
            refs.status.textContent = QSPanelWords.count('sitemapPage.editTitleSaved', changes.length);
            refs.status.style.color = 'var(--admin-success, #2c7a3f)';
            // The coverage badges count the titles: they follow the save.
            await refreshAll();
            // Close after a short pause so the user sees the confirmation; a dialog closed meanwhile, or opened again,
            // is left as it is.
            setTimeout(() => { if (_editTitleShown === shown) closeEditTitleModal(); }, 700);
        } catch (err) {
            console.error('[sitemap] edit-title save failed:', err);
            refs.status.textContent = t('editTitleSaveFailed');
            refs.status.style.color = 'var(--admin-error)';
            refs.save.disabled = false;
        }
    }

    // ========================================================================
    // Configure-resolver modal
    // ========================================================================
    // Opens from sitemap context menu (⋮ → "Configure resolver"). Authors
    // the per-route resolver sidecar (route-resolvers.json) through a
    // structured form: endpoint picker + inputs / expose /
    // cacheTTL / onMiss editors. Submits via setRouteResolver — same
    // idempotent set/clear endpoint used by direct callers.
    //
    // Module-scoped state mirrors the edit-title pattern: refs cache,
    // single-instance "current selection," module-level lazy fetch cache
    // for the API endpoints list (rebuilt only when stale enough to
    // matter — page session is the lifetime). The modal is single-
    // instance: only one route's resolver is being edited at a time.

    let _resolverRefs = null;
    let _resolverShown = null;               // the open dialog ({close} from QuickSiteUtils.openModal), or null
    let _resolverApiEndpointsCache = null;   // populated by _loadApiEndpointsForResolver
    let _resolverCurrentRoute = null;        // route key the modal is editing
    let _resolverCurrentConfig = null;       // pre-edit snapshot of the resolver block
    let _resolverInitialForm = null;
    let _resolverRouteStores = {};

    // Character validation for names.
    // Two different rules because the fields end up in different places:
    //
    //   - Input name: becomes an endpoint param key (URL path / query /
    //     body). Allow hyphens so kebab-case APIs (`api-key`,
    //     `content-type`) work without quoting / encoding gymnastics.
    //
    //   - Expose name: becomes a $<name> PHP template variable. MUST
    //     be a valid PHP identifier — anything else silently breaks the
    //     template at render time. Strict letters/digits/underscore.
    //
    // Both must start with a letter or underscore (no leading digit).
    // Server-side checks the same rules in resolverHelpers.php so direct
    // POST callers don't slip through.
    const RESOLVER_INPUT_NAME_RE  = /^[a-zA-Z_][a-zA-Z0-9_\-]*$/;
    const RESOLVER_EXPOSE_NAME_RE = /^[a-zA-Z_][a-zA-Z0-9_]*$/;

    /**
     * Extract param segment names from a route path. `:name` segments are
     * the only legal source for `param:<name>` input specs — the value
     * picker for kind=param uses this list. Routes with no params (e.g.
     * `home`, `collection`) return [], which disables kind=param in the
     * inputs editor.
     */
    function _extractParamSegments(routePath) {
        if (typeof routePath !== 'string' || routePath === '') return [];
        return routePath.split('/')
            .filter((s) => s.startsWith(':'))
            .map((s) => s.slice(1))
            .filter((s) => s !== '');
    }

    /**
     * Split a source spec into its (kind, value) parts. The on-disk
     * convention (per resolverHelpers.php):
     *   "param:<name>"   → {kind:'param',   value:<name>}
     *   "query:<name>"   → {kind:'query',   value:<name>}
     *   "session:<name>" → {kind:'session', value:<name>}
     *   "<literal>"      → {kind:'literal', value:<literal>}  (bare value)
     *
     * Strings with no recognised prefix fall through to kind='literal'.
     * Non-strings (shouldn't happen — validator rejects them) default
     * to an empty literal so the form can still render the row safely.
     */
    function _parseSourceSpec(spec) {
        if (typeof spec !== 'string') return { kind: 'literal', value: '' };
        const m = spec.match(/^(param|query|session):(.*)$/);
        if (m) return { kind: m[1], value: m[2] };
        return { kind: 'literal', value: spec };
    }

    /** Inverse of _parseSourceSpec — composes a kind + value back into
     *  the on-disk spec string. Used at save time. */
    function _buildSourceSpec(kind, value) {
        if (kind === 'literal') return value;
        return kind + ':' + value;
    }

    /**
     * Walk a JSON-Schema-shaped object and enumerate every reachable
     * dot-path through it. Used by the expose-editor's autocomplete
     * datalist — so authors typing a path see live suggestions shaped
     * like the endpoint's actual response.
     *
     * Conventions match resolverHelpers.php::_generateSampleFromSchemaPath:
     *   - Object types: walk `properties.<name>`
     *   - Array types: walk into `items` (suggests `<key>.items.<sub>`)
     *   - Empty string '' represents the root (whole response) and is
     *     included as a first suggestion
     *
     * Depth-capped to defend against cyclic schemas (rare but possible
     * when authors reference shared definitions). Cap chosen high
     * enough that realistic schemas (3-5 levels deep) all enumerate
     * fully; deeper-than-cap paths can still be typed by hand.
     *
     * @param {object|null} schema  JSON Schema node
     * @param {string} prefix       Current dot-path accumulator
     * @param {number} maxDepth     Remaining recursion budget
     * @param {string[]} acc        Mutated accumulator (function returns it)
     * @returns {string[]} Sorted, deduplicated paths
     */
    function _walkSchemaToDotPaths(schema, prefix = '', maxDepth = 6, acc = null) {
        if (acc === null) acc = [];
        if (!schema || typeof schema !== 'object') return acc;
        if (maxDepth < 0) return acc;

        // Add the current path. The root call adds '' (whole response).
        if (acc.indexOf(prefix) < 0) acc.push(prefix);

        if (schema.type === 'object' && schema.properties && typeof schema.properties === 'object') {
            Object.entries(schema.properties).forEach(([key, propSchema]) => {
                const next = prefix ? prefix + '.' + key : key;
                _walkSchemaToDotPaths(propSchema, next, maxDepth - 1, acc);
            });
        }
        if (schema.type === 'array' && schema.items && typeof schema.items === 'object') {
            const next = prefix ? prefix + '.items' : 'items';
            _walkSchemaToDotPaths(schema.items, next, maxDepth - 1, acc);
        }

        // Top-level call returns sorted unique paths. The empty-string
        // root sits first; the rest sort alphabetically.
        if (prefix === '' && maxDepth === 6) {
            return acc.sort((a, b) => {
                if (a === '') return -1;
                if (b === '') return 1;
                return a.localeCompare(b);
            });
        }
        return acc;
    }

    /**
     * Look up the currently-selected endpoint's declared parameters.
     * Returns [] when no endpoint is picked, the picked endpoint is an
     * orphan, or the endpoint declares no parameters. Used by the
     * inputs editor to drive the NAME picker — symmetric to how
     * _findCurrentEndpointSchema drives the expose PATH picker.
     */
    function _findCurrentEndpointParameters() {
        const refs = _resolverRefs;
        if (!refs || !refs.endpoint) return [];
        const value = refs.endpoint.value;
        if (!value) return [];
        const selected = refs.endpoint.options[refs.endpoint.selectedIndex];
        if (!selected || (selected.dataset && selected.dataset.orphan === 'true')) return [];
        const apiId = selected.dataset && selected.dataset.apiId;
        const epId  = selected.dataset && selected.dataset.endpointId;
        const api = (_resolverApiEndpointsCache || []).find((a) => a.apiId === apiId);
        const ep  = api && api.endpoints ? api.endpoints.find((e) => e.id === epId) : null;
        return (ep && Array.isArray(ep.parameters)) ? ep.parameters : [];
    }

    /**
     * Normalise an auth value (endpoint OR api level) to its string type.
     *
     * The api-endpoints.json schema accepts auth in TWO shapes:
     *   - string: 'none' / 'apiKey' / 'bearer' / 'cookie' / 'basic' /
     *     'inherit' (special: means "fall through to API-level")
     *   - object: {type: '<one of the above>', ...config}
     *
     * Returns null when the value means "inherit" or is malformed —
     * callers fall through to the parent (API) level.
     *
     * Reading `(x && x.type)` alone would miss a bare string
     * ('none'.type === undefined): an endpoint with explicit 'none' auth
     * would inherit the API's bearer and show "disabled for bearer" in
     * the cache badge.
     */
    function _normalizeAuthValue(authValue) {
        // `required` carries the API's auth, as `inherit` does: neither names a type.
        if (typeof authValue === 'string' && authValue !== '' && authValue !== 'inherit' && authValue !== 'required') {
            return authValue;
        }
        if (authValue && typeof authValue === 'object' && typeof authValue.type === 'string' && authValue.type !== '') {
            return authValue.type;
        }
        return null;
    }

    /**
     * Look up the currently-selected endpoint's effective auth type
     * (string: 'none' / 'apiKey' / 'bearer' / 'cookie' / 'basic').
     * Endpoint-level auth wins over API-level auth; missing /
     * 'inherit' fields fall through to API-level, then to 'none' as
     * final fallback. Used by the cacheTTL section to drive the
     * shared-cache-safe badge (by design — TTL is enforced
     * disabled for bearer/cookie/basic).
     */
    function _findCurrentEndpointAuth() {
        const refs = _resolverRefs;
        if (!refs || !refs.endpoint) return null;
        const value = refs.endpoint.value;
        if (!value) return null;
        const selected = refs.endpoint.options[refs.endpoint.selectedIndex];
        if (!selected || (selected.dataset && selected.dataset.orphan === 'true')) return null;
        const apiId = selected.dataset && selected.dataset.apiId;
        const epId  = selected.dataset && selected.dataset.endpointId;
        const api = (_resolverApiEndpointsCache || []).find((a) => a.apiId === apiId);
        const ep  = api && api.endpoints ? api.endpoints.find((e) => e.id === epId) : null;
        if (!ep) return null;
        const epAuth = _normalizeAuthValue(ep.auth);
        if (epAuth !== null) return epAuth;
        const apiAuth = api ? _normalizeAuthValue(api.auth) : null;
        return apiAuth || 'none';
    }

    /**
     * Is this auth type safe to share cache entries across users?
     *
     * 'none' and 'apiKey' — yes (no per-user identity in the request,
     * so two users hitting the same endpoint+inputs share the cached
     * response safely).
     *
     * 'bearer' / 'cookie' / 'basic' — no (per-user credentials;
     * caching would leak one user's data to another). The server-side
     * DataResolver disables caching for these auth types REGARDLESS
     * of cacheTTL — the badge surfaces that runtime rule in the form.
     */
    function _isAuthCacheable(authType) {
        return authType === 'none' || authType === 'apiKey';
    }

    /**
     * Look up the currently-selected endpoint's responseSchema, if any.
     * Returns null when no endpoint is picked, the picked endpoint is
     * an orphan (not in the registry), or the endpoint has no schema
     * declared. The datalist refresh handler uses this to recompute
     * paths whenever the endpoint changes.
     */
    function _findCurrentEndpointSchema() {
        const refs = _resolverRefs;
        if (!refs || !refs.endpoint) return null;
        const value = refs.endpoint.value;
        if (!value) return null;
        const selected = refs.endpoint.options[refs.endpoint.selectedIndex];
        if (!selected || (selected.dataset && selected.dataset.orphan === 'true')) return null;
        const apiId = selected.dataset && selected.dataset.apiId;
        const epId  = selected.dataset && selected.dataset.endpointId;
        const api = (_resolverApiEndpointsCache || []).find((a) => a.apiId === apiId);
        const ep  = api && api.endpoints ? api.endpoints.find((e) => e.id === epId) : null;
        return (ep && ep.responseSchema && typeof ep.responseSchema === 'object') ? ep.responseSchema : null;
    }

    function _ensureResolverRefs() {
        if (_resolverRefs) return _resolverRefs;
        _resolverRefs = {
            modal:        document.getElementById('sitemap-resolver-modal'),
            close:        document.getElementById('sitemap-resolver-close'),
            cancel:       document.getElementById('sitemap-resolver-cancel'),
            save:         document.getElementById('sitemap-resolver-save'),
            route:        document.getElementById('sitemap-resolver-route'),
            endpoint:     document.getElementById('sitemap-resolver-endpoint'),
            endpointMeta: document.getElementById('sitemap-resolver-endpoint-meta'),
            browser:      document.getElementById('sitemap-resolver-browser'),
            storeNote:    document.getElementById('sitemap-resolver-store-note'),
            status:       document.getElementById('sitemap-resolver-status'),
        };
        // The ×, Cancel, Escape and the backdrop close it and return to the list (closeResolverModal).
        if (_resolverRefs.close)  _resolverRefs.close.addEventListener('click', () => closeResolverModal(true));
        if (_resolverRefs.cancel) _resolverRefs.cancel.addEventListener('click', () => closeResolverModal(true));
        if (_resolverRefs.save)   _resolverRefs.save.addEventListener('click', submitResolverModal);
        if (_resolverRefs.endpoint) {
            _resolverRefs.endpoint.addEventListener('change', _onResolverEndpointChange);
        }
        return _resolverRefs;
    }

    /**
     * Lazy-fetch the API endpoints list (listApiEndpoints command). Cached
     * for the page session — endpoint configs change rarely enough that
     * a per-page-load cache is fine. Invalidation: refresh the page.
     *
     * Returns the `apis` array shape from listApiEndpoints (each item is
     * `{apiId, name, baseUrl, auth, endpoints: [...]}`), or [] on failure: a
     * list that could not be read is not kept, so the modal says it was not
     * read (not that the endpoint is missing) and the next opening reads again.
     */
    async function _loadApiEndpointsForResolver() {
        if (_resolverApiEndpointsCache) return _resolverApiEndpointsCache;
        try {
            const res = await QuickSiteAdmin.apiRequest('listApiEndpoints');
            const payload = (res && res.data && (res.data.data || res.data)) || {};
            if (res && res.ok && Array.isArray(payload.apis)) _resolverApiEndpointsCache = payload.apis;
        } catch (err) {
            console.warn('[sitemap] listApiEndpoints failed', err);
        }
        return _resolverApiEndpointsCache || [];
    }

    /** The two warnings about what the chosen endpoint does not declare: none while no endpoint the list holds is chosen. */
    function _showResolverEndpointHints(params, paths) {
        const { endpoint } = _ensureResolverRefs();
        const chosen = endpoint.options[endpoint.selectedIndex];
        const known = !!endpoint.value && !!chosen && chosen.dataset.orphan !== 'true';
        const noParamsHint = document.getElementById('sitemap-resolver-inputs-no-params-hint');
        if (noParamsHint) noParamsHint.style.display = known && params.length === 0 ? '' : 'none';
        const noSchemaHint = document.getElementById('sitemap-resolver-expose-no-schema-hint');
        if (noSchemaHint) noSchemaHint.style.display = known && paths.length === 0 ? '' : 'none';
    }

    /**
     * Build the cascading API → endpoint dropdown. One <select> with one
     * <optgroup> per API; values are the canonical `@apiId/endpointId`
     * reference shape consumed by setRouteResolver + DataResolver.
     *
     * Client-only endpoints (callableFrom === 'client') are filtered out
     * because the resolver can't call them — surfacing them would let the
     * author pick something that would fail validation on save.
     *
     * When the route's existing config points at an endpoint that's no
     * longer in the registry (deleted, renamed), an orphan option keeps
     * the picker showing the saved value so the author can see what was
     * there and decide what to do. dataset.orphan flag drives the warning
     * in _onResolverEndpointChange.
     */
    function _populateResolverEndpointPicker(apis, currentEndpointRef) {
        const refs = _ensureResolverRefs();
        if (!refs.endpoint) return;
        refs.endpoint.textContent = '';

        const blank = document.createElement('option');
        blank.value = '';
        blank.textContent = t('resolverEndpointPlaceholder');
        refs.endpoint.appendChild(blank);

        apis.forEach((api) => {
            const group = document.createElement('optgroup');
            // Use the auth-shape normaliser — `(api.auth && api.auth.type)`
            // breaks when api.auth is a bare string ('bearer'.type ===
            // undefined → silently shows 'none' in the label).
            const authType = _normalizeAuthValue(api.auth) || 'none';
            group.label = api.name + ' (' + authType + ')';
            (api.endpoints || []).forEach((ep) => {
                // callableFrom defaults to 'both' when unset (matches
                // ApiEndpointManager::effectiveCallableFrom's auto-derive
                // for non-secret auth types). We're conservative here:
                // skip only explicit 'client'. 'server'/'both' both go in.
                const callableFrom = ep.callableFrom || (api.auth && api.auth.callableFrom) || 'both';
                if (callableFrom === 'client') return;
                const opt = document.createElement('option');
                opt.value = '@' + api.apiId + '/' + ep.id;
                opt.textContent = ep.name + ' (' + ep.method + ' ' + ep.path + ')';
                opt.dataset.apiId = api.apiId;
                opt.dataset.endpointId = ep.id;
                group.appendChild(opt);
            });
            if (group.children.length > 0) {
                refs.endpoint.appendChild(group);
            }
        });

        if (currentEndpointRef) {
            refs.endpoint.value = currentEndpointRef;
            // If the saved endpoint no longer exists in the registry,
            // setting .value above silently leaves the picker on the
            // empty option. Detect that miss + append an orphan row so
            // the author sees what was previously configured.
            if (refs.endpoint.value !== currentEndpointRef) {
                const orphan = document.createElement('option');
                orphan.value = currentEndpointRef;
                orphan.textContent = t('resolverEndpointOrphanShort', { endpoint: currentEndpointRef });
                orphan.dataset.orphan = 'true';
                refs.endpoint.appendChild(orphan);
                refs.endpoint.value = currentEndpointRef;
            }
        }
        _onResolverEndpointChange();
    }

    /**
     * Run on every endpoint-picker change. Updates the meta hint below
     * the picker (showing METHOD baseUrl+path + auth type) AND gates the
     * Save button — Save is disabled when no endpoint is picked, because
     * setRouteResolver requires it.
     */
    function _onResolverEndpointChange() {
        const refs = _ensureResolverRefs();
        if (!refs.endpoint) return;
        const value = refs.endpoint.value;
        refs.save.disabled = !value;
        _renderResolverStoreNote();
        const selected = refs.endpoint.options[refs.endpoint.selectedIndex];
        const orphan = !!(selected && selected.dataset && selected.dataset.orphan === 'true');
        if (!value || orphan) {
            const unread = !_resolverApiEndpointsCache;
            refs.endpointMeta.textContent = unread ? t('resolverEndpointsUnread') : (orphan ? t('resolverEndpointOrphan') : '');
            refs.endpointMeta.style.color = 'var(--admin-warning, #b3691e)';
            _showResolverEndpointHints([], []);
            return;
        }
        const apiId = selected && selected.dataset ? selected.dataset.apiId : null;
        const epId  = selected && selected.dataset ? selected.dataset.endpointId : null;
        const api = (_resolverApiEndpointsCache || []).find((a) => a.apiId === apiId);
        const ep  = api && api.endpoints ? api.endpoints.find((e) => e.id === epId) : null;
        if (ep) {
            // Use the auth-shape normaliser instead of inline `.type`
            // chaining — same bug as the optgroup label otherwise (bare
            // string auth misreports as 'none').
            const epAuth = _normalizeAuthValue(ep.auth)
                || _normalizeAuthValue(api.auth)
                || 'none';
            refs.endpointMeta.textContent = t('resolverEndpointMeta', {
                method: ep.method,
                url: (api.baseUrl || '') + ep.path,
                auth: epAuth,
            });
            refs.endpointMeta.style.color = '';
        }

        // Refresh every expose row's path
        // cell when the endpoint changes. Different endpoints have
        // different responseSchema → different paths → maybe a
        // different cell type (select ↔ input). Each row's
        // _refreshPathCell hook preserves the current value across the
        // swap and surfaces orphan paths as warning options. Safe
        // no-op when the expose section hasn't been rendered yet (e.g.
        // first call from openResolverModal before
        // _renderResolverExposeSection runs).
        const newSchema = _findCurrentEndpointSchema();
        // Pass raw schema (null when none declared) — see openResolverModal's
        // docblock for why we skip the `|| {}` fallback.
        const newPaths = _walkSchemaToDotPaths(newSchema);
        const exposeWrap = document.getElementById('sitemap-resolver-expose-rows');
        if (exposeWrap) {
            exposeWrap.querySelectorAll('.sitemap-resolver-expose-row').forEach((row) => {
                if (typeof row._refreshPathCell === 'function') {
                    row._refreshPathCell(newPaths);
                }
            });
        }

        // Refresh inputs row name
        // fields based on the new endpoint's declared parameters. Same
        // refresh-in-place pattern as the expose path cell, with the
        // same value preservation + orphan-option handling.
        const newParams = _findCurrentEndpointParameters();
        const inputsWrap = document.getElementById('sitemap-resolver-inputs-rows');
        if (inputsWrap) {
            inputsWrap.querySelectorAll('.sitemap-resolver-input-row').forEach((row) => {
                if (typeof row._refreshNameField === 'function') {
                    row._refreshNameField(newParams);
                }
            });
        }
        _showResolverEndpointHints(newParams, newPaths);

        // Refresh the cache badge AND TTL
        // input disabled state based on the new endpoint's auth. The
        // typed value persists across the swap (disabled preserves
        // it) so the author isn't punished for switching to peek at
        // a per-user endpoint.
        _refreshCacheControls(_findCurrentEndpointAuth());
    }

    /**
     * Build one row of the inputs editor — `[name] = [kind] [value] [×]`.
     *
     * The value cell is rebuilt whenever the kind changes:
     *   - kind=param   → <select> of the route's :name segments
     *   - kind=query   → <input type=text> placeholder "query string key"
     *   - kind=session → <input type=text> placeholder "session field"
     *   - kind=literal → <input type=text> placeholder "literal value"
     *
     * Current-value preservation: when the user swaps kind between two
     * free-text kinds (e.g. query→literal), the typed value carries over.
     * Swapping to param resets to the segment dropdown's first option
     * unless the current value happens to match an existing segment.
     *
     * Routes with no :name segments mark kind=param as disabled in the
     * dropdown — the picker is shown but unselectable, which makes the
     * "param: doesn't apply here" state explicit.
     */
    function _renderResolverInputRow(name, sourceSpec, paramSegments, endpointParams) {
        const parsed = _parseSourceSpec(sourceSpec);
        // If the existing spec uses kind=param but the route has no
        // segments (config inherited from a renamed route?), fall back
        // to literal so the row still renders sanely.
        let initialKind = parsed.kind;
        if (initialKind === 'param' && paramSegments.length === 0) initialKind = 'literal';
        const initialValue = parsed.value;

        const row = document.createElement('div');
        row.className = 'sitemap-resolver-input-row';

        // Name cell — rendered as <select> when the endpoint declares
        // parameters, plain <input> otherwise. Symmetric to the expose
        // path cell pattern, with the same orphan handling for saved
        // names that don't match the current endpoint's declared
        // parameters.
        const nameCell = document.createElement('span');
        nameCell.className = 'sitemap-resolver-input-row__name-cell';
        row.appendChild(nameCell);

        function _refreshNameField(params) {
            const oldEl = nameCell.firstElementChild;
            const currentValue = oldEl ? (oldEl.value || '') : (name || '');

            nameCell.textContent = '';
            const hasParams = Array.isArray(params) && params.length > 0;
            let el;
            if (hasParams) {
                el = document.createElement('select');
                el.className = 'admin-input sitemap-resolver-input-row__name';
                const blank = document.createElement('option');
                blank.value = '';
                blank.textContent = t('resolverInputNamePlaceholder');
                el.appendChild(blank);
                params.forEach((p) => {
                    const opt = document.createElement('option');
                    opt.value = p.name || '';
                    // Decorate with type + required flag so authors see
                    // what they're picking. e.g. "id (string) *"
                    const type = (p.type || (p.schema && p.schema.type) || '').toString();
                    const req  = p.required ? ' *' : '';
                    opt.textContent = (p.name || '') + (type ? ' (' + type + ')' : '') + req;
                    el.appendChild(opt);
                });
                el.value = currentValue;
                // Orphan handling — saved name not in declared params.
                if (el.value !== currentValue && currentValue !== '') {
                    const orphan = document.createElement('option');
                    orphan.value = currentValue;
                    orphan.textContent = t('resolverInputNameOrphan', { name: currentValue });
                    orphan.dataset.orphan = 'true';
                    el.appendChild(orphan);
                    el.value = currentValue;
                }
            } else {
                el = document.createElement('input');
                el.type = 'text';
                el.className = 'admin-input sitemap-resolver-input-row__name';
                el.placeholder = t('resolverInputName');
                el.value = currentValue;
            }

            // Live-clear listener — same logic as before, now lives
            // inside _refreshNameField so it re-binds when the cell
            // type swaps (select <-> input).
            const eventName = (el.tagName === 'SELECT') ? 'change' : 'input';
            el.addEventListener(eventName, () => {
                if ((el.value || '').trim() !== '') {
                    const valueEl = row.querySelector('.sitemap-resolver-input-row__value > *');
                    const valueOk = valueEl && (valueEl.value || '').trim() !== '';
                    if (valueOk) row.classList.remove('sitemap-resolver-input-row--error');
                }
                _maybeClearResolverStatus();
            });
            nameCell.appendChild(el);
        }
        _refreshNameField(endpointParams);
        // Hook for _onResolverEndpointChange to refresh in place when
        // the endpoint (and its declared parameters) changes.
        row._refreshNameField = _refreshNameField;

        const sep = document.createElement('span');
        sep.className = 'sitemap-resolver-input-row__sep';
        sep.textContent = '=';
        row.appendChild(sep);

        // Kind selector.
        const kindSelect = document.createElement('select');
        kindSelect.className = 'admin-input sitemap-resolver-input-row__kind';
        // A route with no :name segment offers param: disabled, its label saying why
        const kinds = [
            { v: 'param',   l: paramSegments.length === 0 ? t('resolverKindParamNoSegments') : t('resolverKindParam') },
            { v: 'query',   l: t('resolverKindQuery') },
            { v: 'literal', l: t('resolverKindLiteral') },
        ];
        // A resolver is given no session, so `session:` always reads as nothing and is never offered. A row
        // saved with it still shows what it holds, and saves as it was unless its author changes it.
        if (initialKind === 'session') {
            kinds.push({ v: 'session', l: t('resolverKindSessionNothing') });
        }
        kinds.forEach(({ v, l }) => {
            const opt = document.createElement('option');
            opt.value = v;
            opt.textContent = l;
            if (v === 'param' && paramSegments.length === 0) opt.disabled = true;
            kindSelect.appendChild(opt);
        });
        kindSelect.value = initialKind;
        row.appendChild(kindSelect);

        // Value cell — rebuilt by renderValue() each time kind changes.
        const valueCell = document.createElement('span');
        valueCell.className = 'sitemap-resolver-input-row__value';
        row.appendChild(valueCell);

        function renderValue(currentValue) {
            valueCell.textContent = '';
            const k = kindSelect.value;
            let el;
            if (k === 'param') {
                el = document.createElement('select');
                el.className = 'admin-input';
                paramSegments.forEach((p) => {
                    const opt = document.createElement('option');
                    opt.value = p;
                    opt.textContent = ':' + p;
                    el.appendChild(opt);
                });
                // Preserve value if it matches a known segment; else pick
                // the first segment so the row always has a usable value.
                el.value = paramSegments.includes(currentValue)
                    ? currentValue
                    : (paramSegments[0] || '');
            } else {
                el = document.createElement('input');
                el.type = 'text';
                el.className = 'admin-input';
                el.placeholder =
                    k === 'query'   ? t('resolverValueQuery') :
                    k === 'session' ? t('resolverValueSession') :
                                      t('resolverValueLiteral');
                el.value = currentValue || '';
            }
            valueCell.appendChild(el);

            // Live-clear the row's --error highlight + the status hint
            // when the value becomes non-empty (and the name is also
            // non-empty). 'input' fires on every keystroke for text
            // inputs; 'change' fires when a <select> commits. Both are
            // hooked because renderValue swaps element types.
            const eventName = (el.tagName === 'SELECT') ? 'change' : 'input';
            el.addEventListener(eventName, () => {
                if ((el.value || '').trim() !== '') {
                    const nameEl = row.querySelector('.sitemap-resolver-input-row__name');
                    const nameOk = nameEl && (nameEl.value || '').trim() !== '';
                    if (nameOk) row.classList.remove('sitemap-resolver-input-row--error');
                }
                _maybeClearResolverStatus();
            });
        }
        renderValue(initialValue);

        kindSelect.addEventListener('change', () => {
            // Carry the current typed value across the kind swap so the
            // user doesn't lose work when they tweak the kind dropdown.
            const oldEl = valueCell.firstElementChild;
            const oldValue = oldEl ? (oldEl.value || '') : '';
            renderValue(oldValue);
        });

        // The small ×: the row leaves the form, nothing is written before Save.
        row.appendChild(QSControls.removeRow(t('resolverRemoveInput'), () => row.remove()));

        return row;
    }

    /**
     * Render the entire Inputs section into its placeholder slot. Called
     * by openResolverModal. The section's id (`sitemap-resolver-inputs-
     * section`) was reserved in the modal partial so each step just
     * fills its own slot — no markup shuffling needed.
     */
    function _renderResolverInputsSection(inputs, paramSegments, endpointParams) {
        const section = document.getElementById('sitemap-resolver-inputs-section');
        if (!section) return;
        section.textContent = '';

        const label = document.createElement('label');
        label.className = 'sitemap-resolver-label';
        label.textContent = t('resolverInputs');
        section.appendChild(label);

        const hint = document.createElement('p');
        hint.className = 'sitemap-resolver-hint';
        hint.textContent = t('resolverInputsHint');
        section.appendChild(hint);

        // Symmetric "endpoint has no declared parameters" warning to
        // the expose section's no-schema hint. Stable id:
        // _showResolverEndpointHints() shows or hides it.
        const noParamsHint = document.createElement('p');
        noParamsHint.id = 'sitemap-resolver-inputs-no-params-hint';
        noParamsHint.className = 'sitemap-resolver-hint sitemap-resolver-hint--warning';
        noParamsHint.textContent = t('resolverInputsNoParamsHint');
        section.appendChild(noParamsHint);

        const rowsWrap = document.createElement('div');
        rowsWrap.id = 'sitemap-resolver-inputs-rows';
        rowsWrap.className = 'sitemap-resolver-rows';
        section.appendChild(rowsWrap);

        const entries = inputs && typeof inputs === 'object' ? Object.entries(inputs) : [];
        entries.forEach(([n, s]) => {
            rowsWrap.appendChild(_renderResolverInputRow(n, s, paramSegments, endpointParams));
        });

        const addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'sitemap-resolver-add admin-btn admin-btn--ghost';
        addBtn.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.plus, 14));
        addBtn.appendChild(document.createTextNode(' ' + t('resolverInputAdd')));
        addBtn.addEventListener('click', () => {
            // New row uses the most up-to-date endpoint parameters so it
            // gets the right cell type immediately.
            const currentParams = _findCurrentEndpointParameters();
            rowsWrap.appendChild(_renderResolverInputRow('', '', paramSegments, currentParams));
        });
        section.appendChild(addBtn);
    }

    /**
     * Clear the modal's inline error status line when no rows in EITHER
     * the inputs editor OR the expose editor still have an --error
     * class. Called from the live-typing listeners on row fields so a
     * fixed row erases its own stale error message without waiting for
     * the next Save.
     *
     * Distinguishing error status from transient status ("Loading…",
     * "Saving…") is by inline color — error status sets the danger
     * colour; loading/saving leave it default. We only clear when the
     * colour is danger so a Saving… status that overlaps with a
     * keystroke doesn't get wiped.
     */
    function _maybeClearResolverStatus() {
        const refs = _resolverRefs;
        if (!refs || !refs.status) return;
        const inputsWrap = document.getElementById('sitemap-resolver-inputs-rows');
        const exposeWrap = document.getElementById('sitemap-resolver-expose-rows');
        if (inputsWrap && inputsWrap.querySelector('.sitemap-resolver-input-row--error')) return;
        if (exposeWrap && exposeWrap.querySelector('.sitemap-resolver-expose-row--error')) return;
        const c = (refs.status.style.color || '');
        const isErrorStatus = c.indexOf('rgb') === 0
            || c.indexOf('var(--admin-error') >= 0;
        if (isErrorStatus) {
            refs.status.textContent = '';
            refs.status.style.color = '';
        }
    }

    /**
     * Read the current state of the inputs rows. Returns `{result, errors}`:
     *   - result: `{name: spec}` object, or null when no usable rows exist
     *     (so the caller can omit `inputs` from the saved config — per the
     *     schema, inputs is optional).
     *   - errors: array of `{rowNumber, reason, element}` for invalid
     *     rows. The caller surfaces these inline + focuses the first
     *     errant element; save is blocked until errors clear.
     *
     * Three row-handling rules — all surface as blocking errors so an
     * incomplete row never silently disappears from the saved config:
     *
     *   - Totally-empty row (no name, no value):  reason `empty_row`.
     *     The author either forgot to fill it after clicking + Add, or
     *     means to delete it — make the choice explicit via × button.
     *   - Filled value, empty name:               reason `missing_name`.
     *     Author typed a value but forgot to name it; silent-skip would
     *     hide their work.
     *   - Filled name, empty value:               reason `missing_value`.
     *     No legitimate inputs case wants an empty value (param: dropdown
     *     is auto-picked, query:/session: with empty key is meaningless,
     *     empty literal is ~always a mistake). Inputs-specific rule —
     *     expose has a different policy because an empty dot-path
     *     means "expose the whole response".
     *
     * Side effect: rows are visually marked with the --error class as
     * each is evaluated, so the user sees every offender at once.
     */
    function _collectResolverInputs() {
        const wrap = document.getElementById('sitemap-resolver-inputs-rows');
        if (!wrap) return { result: null, errors: [] };
        const out = {};
        const errors = [];

        wrap.querySelectorAll('.sitemap-resolver-input-row').forEach((row, idx) => {
            const nameInput  = row.querySelector('.sitemap-resolver-input-row__name');
            const kindSelect = row.querySelector('.sitemap-resolver-input-row__kind');
            const valueEl    = row.querySelector('.sitemap-resolver-input-row__value > *');
            if (!nameInput || !kindSelect || !valueEl) return;

            // Clear any stale error highlight before re-evaluating.
            row.classList.remove('sitemap-resolver-input-row--error');

            const name  = (nameInput.value || '').trim();
            const value = (valueEl.value   || '').trim();
            const hasName  = name  !== '';
            const hasValue = value !== '';

            if (!hasName && !hasValue) {
                row.classList.add('sitemap-resolver-input-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'empty_row', element: nameInput });
                return;
            }
            if (!hasName) {
                row.classList.add('sitemap-resolver-input-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'missing_name', element: nameInput });
                return;
            }
            if (!RESOLVER_INPUT_NAME_RE.test(name)) {
                row.classList.add('sitemap-resolver-input-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'invalid_input_name_chars', element: nameInput });
                return;
            }
            if (!hasValue) {
                row.classList.add('sitemap-resolver-input-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'missing_value', element: valueEl });
                return;
            }
            out[name] = _buildSourceSpec(kindSelect.value, value);
        });

        return {
            result: Object.keys(out).length > 0 ? out : null,
            errors: errors,
        };
    }

    // ====================================================================
    // Expose editor
    // ====================================================================
    // Mirror of inputs editor structurally: `[varName] ← [dotPath] [×]`
    // rows in the #sitemap-resolver-expose-section slot. Two differences
    // worth flagging:
    //
    //   1. Empty dot-path is LEGITIMATE (means "expose the whole
    //      response as varName"). The
    //      filled-name + empty-path case is ACCEPTED, unlike the
    //      inputs editor which blocks empty values.
    //
    //   2. Hybrid schema autocomplete: when the picked endpoint has a
    //      responseSchema, a shared <datalist> seeds the path field
    //      with every dot-path the schema enumerates. The author can
    //      still type custom paths (e.g. dynamic keys, undocumented
    //      fields). Endpoint changes refresh the datalist.

    /**
     * Build one row of the expose editor — `[varName] ← [dotPath] [×]`.
     *
     * The path cell is rendered based on whether the picked endpoint
     * declares a `responseSchema`:
     *   - schemaPaths non-empty → `<select>` populated with the schema's
     *     enumerated paths (clearer UX than datalist's quirky two-click;
     *     also creates discipline pressure for endpoints to declare
     *     schemas — better authoring experience is the reward).
     *   - schemaPaths empty → plain `<input>` (free-text fallback when
     *     no schema declared, e.g. third-party APIs without docs).
     *
     * On endpoint change, the row's `_refreshPathCell(newPaths)` hook is
     * called from _onResolverEndpointChange to re-render the cell. The
     * current value is preserved across the swap; if it's not in the
     * new schema, an orphan option is added with a warning (same
     * pattern as the endpoint picker's orphan handling).
     */
    function _renderResolverExposeRow(varName, dotPath, schemaPaths) {
        const row = document.createElement('div');
        row.className = 'sitemap-resolver-expose-row';

        const nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.className = 'admin-input sitemap-resolver-expose-row__name';
        nameInput.placeholder = t('resolverExposeName');
        nameInput.value = varName || '';
        nameInput.addEventListener('input', () => {
            if ((nameInput.value || '').trim() !== '') {
                row.classList.remove('sitemap-resolver-expose-row--error');
            }
            _maybeClearResolverStatus();
        });
        row.appendChild(nameInput);

        const sep = document.createElement('span');
        sep.className = 'sitemap-resolver-expose-row__sep';
        sep.textContent = '←';
        row.appendChild(sep);

        // Path cell — rendered by _refreshPathCell so endpoint-change
        // can re-render in place.
        const pathCell = document.createElement('span');
        row.appendChild(pathCell);

        function _refreshPathCell(paths) {
            // Preserve current value across re-renders so swapping
            // endpoints doesn't drop the author's typed/selected path.
            const oldEl = pathCell.firstElementChild;
            const currentValue = oldEl ? (oldEl.value || '') : (dotPath || '');

            pathCell.textContent = '';
            const hasSchema = Array.isArray(paths) && paths.length > 0;
            let el;
            if (hasSchema) {
                el = document.createElement('select');
                el.className = 'admin-input sitemap-resolver-expose-row__path';
                paths.forEach((p) => {
                    const opt = document.createElement('option');
                    opt.value = p;
                    opt.textContent = (p === '') ? t('resolverExposeWholeResponse') : p;
                    el.appendChild(opt);
                });
                el.value = currentValue;
                // Orphan handling: if the saved path isn't in the new
                // schema, surface it explicitly so the author sees the
                // mismatch instead of the value silently snapping to
                // the first option.
                if (el.value !== currentValue) {
                    const orphan = document.createElement('option');
                    orphan.value = currentValue;
                    orphan.textContent = t('resolverExposePathOrphan', { path: currentValue });
                    orphan.dataset.orphan = 'true';
                    el.appendChild(orphan);
                    el.value = currentValue;
                }
            } else {
                el = document.createElement('input');
                el.type = 'text';
                el.className = 'admin-input sitemap-resolver-expose-row__path';
                el.placeholder = t('resolverExposePath');
                el.value = currentValue;
            }

            // Listener (same change-clears-error pattern as inputs).
            const eventName = (el.tagName === 'SELECT') ? 'change' : 'input';
            el.addEventListener(eventName, () => {
                if ((nameInput.value || '').trim() !== '') {
                    row.classList.remove('sitemap-resolver-expose-row--error');
                }
                _maybeClearResolverStatus();
            });
            pathCell.appendChild(el);
        }
        _refreshPathCell(schemaPaths);
        // Expose the re-render hook so _onResolverEndpointChange can
        // refresh all rows when the endpoint changes (and therefore
        // the schema paths change).
        row._refreshPathCell = _refreshPathCell;

        // The small ×: the row leaves the form, nothing is written before Save.
        row.appendChild(QSControls.removeRow(t('resolverRemoveExpose'), () => row.remove()));

        return row;
    }

    /**
     * Render the entire Expose section into its placeholder slot. Called
     * by openResolverModal AFTER the endpoint picker is populated so
     * the per-row path cell reflects the current endpoint's schema.
     *
     * When schemaPaths is non-empty, rows use a <select> seeded with
     * the enumerated paths. When schemaPaths is empty (endpoint has
     * no responseSchema declared), rows fall back to plain <input>.
     * Endpoint change → _onResolverEndpointChange calls each row's
     * `_refreshPathCell(newPaths)` hook to swap the cell type in place.
     */
    function _renderResolverExposeSection(expose, schemaPaths) {
        const section = document.getElementById('sitemap-resolver-expose-section');
        if (!section) return;
        section.textContent = '';

        const label = document.createElement('label');
        label.className = 'sitemap-resolver-label';
        label.textContent = t('resolverExpose');
        section.appendChild(label);

        const hint = document.createElement('p');
        hint.className = 'sitemap-resolver-hint';
        hint.textContent = t('resolverExposeHint');
        section.appendChild(hint);

        // No-schema warning. Always rendered (stable id):
        // _showResolverEndpointHints() shows or hides it, the section
        // not rendered again.
        const noSchemaHint = document.createElement('p');
        noSchemaHint.id = 'sitemap-resolver-expose-no-schema-hint';
        noSchemaHint.className = 'sitemap-resolver-hint sitemap-resolver-hint--warning';
        noSchemaHint.textContent = t('resolverExposeNoSchemaHint');
        section.appendChild(noSchemaHint);

        const rowsWrap = document.createElement('div');
        rowsWrap.id = 'sitemap-resolver-expose-rows';
        rowsWrap.className = 'sitemap-resolver-rows';
        section.appendChild(rowsWrap);

        const entries = expose && typeof expose === 'object' ? Object.entries(expose) : [];
        entries.forEach(([n, p]) => {
            rowsWrap.appendChild(_renderResolverExposeRow(n, p, schemaPaths));
        });

        const addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'sitemap-resolver-add admin-btn admin-btn--ghost';
        addBtn.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.plus, 14));
        addBtn.appendChild(document.createTextNode(' ' + t('resolverExposeAdd')));
        addBtn.addEventListener('click', () => {
            // New row uses the most up-to-date schema paths so it gets
            // the right cell type immediately. Null schema → [] paths →
            // input fallback (see openResolverModal docblock).
            const currentPaths = _walkSchemaToDotPaths(_findCurrentEndpointSchema());
            rowsWrap.appendChild(_renderResolverExposeRow('', '', currentPaths));
        });
        section.appendChild(addBtn);
    }

    /**
     * Read the current state of the expose rows. Returns `{result, errors}`
     * with the same shape as _collectResolverInputs.
     *
     * Two row-handling rules — different from inputs because expose's
     * empty-value case is legitimate:
     *
     *   - Totally-empty row (no name, no path):  reason `empty_row`.
     *     Same as inputs — author either forgot or wants to delete.
     *   - Empty name + filled path:              reason `missing_name`.
     *     Author typed a path but forgot to name it.
     *   - Filled name + empty path:              ACCEPT.
     *     Empty path = whole response. Common case
     *     for "give me the whole API response as $data".
     */
    function _collectResolverExpose() {
        const wrap = document.getElementById('sitemap-resolver-expose-rows');
        if (!wrap) return { result: null, errors: [] };
        const out = {};
        const errors = [];

        wrap.querySelectorAll('.sitemap-resolver-expose-row').forEach((row, idx) => {
            const nameInput = row.querySelector('.sitemap-resolver-expose-row__name');
            const pathInput = row.querySelector('.sitemap-resolver-expose-row__path');
            if (!nameInput || !pathInput) return;

            row.classList.remove('sitemap-resolver-expose-row--error');

            const name = (nameInput.value || '').trim();
            const path = (pathInput.value || '').trim();
            const hasName = name !== '';
            const hasPath = path !== '';

            if (!hasName && !hasPath) {
                row.classList.add('sitemap-resolver-expose-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'empty_row', element: nameInput });
                return;
            }
            if (!hasName) {
                row.classList.add('sitemap-resolver-expose-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'missing_name', element: nameInput });
                return;
            }
            if (!RESOLVER_EXPOSE_NAME_RE.test(name)) {
                row.classList.add('sitemap-resolver-expose-row--error');
                errors.push({ rowNumber: idx + 1, reason: 'invalid_expose_name_chars', element: nameInput });
                return;
            }
            // Filled name + any path (including empty) — accept.
            out[name] = path;
        });

        return {
            result: Object.keys(out).length > 0 ? out : null,
            errors: errors,
        };
    }

    // ====================================================================
    // Cache TTL section
    // ====================================================================
    // Number input (seconds) + shared-cache-safe badge. The badge is a
    // read-only surface for the server-side rule: caching is force-
    // disabled for bearer/cookie/basic auth REGARDLESS of TTL (a shared
    // cache would leak per-user data across users).

    /**
     * Refresh both the auth-cacheable badge AND the TTL input's
     * disabled state. The input is disabled when caching isn't allowed
     * — the value would otherwise be silently ignored by the server,
     * misleading the author. Disabled preserves the typed value (so
     * swapping back to a cacheable endpoint restores it).
     *
     * Both reads from the DOM (so _onResolverEndpointChange can call
     * this without re-rendering the whole section).
     */
    function _refreshCacheControls(authType) {
        const badge = document.getElementById('sitemap-resolver-cache-badge');
        const input = document.getElementById('sitemap-resolver-cache-ttl');
        const at = authType || 'none';
        const cacheable = _isAuthCacheable(at);
        if (badge) {
            badge.classList.remove('sitemap-resolver-cache-badge--ok', 'sitemap-resolver-cache-badge--blocked');
            if (cacheable) {
                badge.classList.add('sitemap-resolver-cache-badge--ok');
                badge.textContent = t('resolverCacheCacheable');
                badge.title = t('resolverCacheCacheableTitle', { auth: at });
            } else {
                badge.classList.add('sitemap-resolver-cache-badge--blocked');
                badge.textContent = t('resolverCacheBlocked', { auth: at });
                badge.title = t('resolverCacheBlockedTitle', { auth: at });
            }
        }
        if (input) {
            input.disabled = !cacheable;
        }
    }

    function _renderResolverCacheSection(cacheTTL, authType) {
        const section = document.getElementById('sitemap-resolver-cache-section');
        if (!section) return;
        section.textContent = '';

        const label = document.createElement('label');
        label.className = 'sitemap-resolver-label';
        label.setAttribute('for', 'sitemap-resolver-cache-ttl');
        label.textContent = t('resolverCacheTTL');
        section.appendChild(label);

        const row = document.createElement('div');
        row.className = 'sitemap-resolver-cache-row';

        const input = document.createElement('input');
        input.type = 'number';
        input.id = 'sitemap-resolver-cache-ttl';
        input.className = 'admin-input sitemap-resolver-cache-input';
        input.min = '0';
        input.step = '1';
        input.placeholder = '0';
        input.value = (typeof cacheTTL === 'number' && cacheTTL >= 0) ? String(cacheTTL) : '';
        // Live-clear listener so a stale "invalid cache TTL" error
        // hint clears as soon as the user types a valid number.
        input.addEventListener('input', () => {
            _maybeClearResolverStatus();
        });
        row.appendChild(input);

        const unit = document.createElement('span');
        unit.className = 'sitemap-resolver-cache-unit';
        unit.textContent = t('resolverCacheTTLUnit');
        row.appendChild(unit);

        const badge = document.createElement('span');
        badge.id = 'sitemap-resolver-cache-badge';
        badge.className = 'sitemap-resolver-cache-badge';
        row.appendChild(badge);

        section.appendChild(row);

        // Both the badge text/colour AND the input's disabled state
        // are driven by the auth type. Call _refreshCacheControls AFTER
        // the row is in the document so the getElementById lookups
        // resolve to the freshly-appended nodes.
        _refreshCacheControls(authType);

        const hint = document.createElement('p');
        hint.className = 'sitemap-resolver-hint';
        hint.textContent = t('resolverCacheTTLHint');
        section.appendChild(hint);
    }

    /**
     * Read the cacheTTL input. Empty / 0 → null (omitted from saved
     * config — semantically identical to "no cache"). Positive integer
     * → number. Anything else → error.
     */
    function _collectResolverCacheTTL() {
        const input = document.getElementById('sitemap-resolver-cache-ttl');
        if (!input) return { result: null, errors: [] };
        const raw = (input.value || '').trim();
        if (raw === '') return { result: null, errors: [] };
        const num = Number(raw);
        if (!Number.isFinite(num) || num < 0 || !Number.isInteger(num)) {
            return {
                result: null,
                errors: [{ reason: 'invalid_cache_ttl', element: input }],
            };
        }
        // 0 → null (omit from config); positive → keep.
        return { result: num > 0 ? num : null, errors: [] };
    }

    // ====================================================================
    // onMiss section
    // ====================================================================
    // Single-select for the failure-mode behaviour: the default, or
    // render-empty.

    function _renderResolverOnMissSection(onMiss) {
        const section = document.getElementById('sitemap-resolver-onmiss-section');
        if (!section) return;
        section.textContent = '';

        const label = document.createElement('label');
        label.className = 'sitemap-resolver-label';
        label.setAttribute('for', 'sitemap-resolver-onmiss');
        label.textContent = t('resolverOnMiss');
        section.appendChild(label);

        const select = document.createElement('select');
        select.id = 'sitemap-resolver-onmiss';
        select.className = 'admin-input sitemap-resolver-onmiss-select';
        [
            { v: '', l: t('resolverOnMissDefault') },
            { v: 'render-empty', l: t('resolverOnMissRenderEmpty') },
        ].forEach(({ v, l }) => {
            const opt = document.createElement('option');
            opt.value = v;
            opt.textContent = l;
            select.appendChild(opt);
        });
        select.value = onMiss || '';
        section.appendChild(select);

        const hint = document.createElement('p');
        hint.className = 'sitemap-resolver-hint';
        hint.textContent = t('resolverOnMissHint');
        section.appendChild(hint);
    }

    /**
     * Read the onMiss select. Empty (default) → null (omitted from
     * saved config). Non-empty value → string: the dropdown offers
     * 'render-empty' alone, so the select reports no error.
     */
    function _collectResolverOnMiss() {
        const select = document.getElementById('sitemap-resolver-onmiss');
        if (!select) return { result: null, errors: [] };
        const value = (select.value || '').trim();
        return { result: value || null, errors: [] };
    }

    function _resolverSharesWithBrowser(config) {
        return !!config && (config.delivery === undefined || config.delivery === 'browser');
    }

    /**
     * Open the per-resolver config modal.
     *
     * Always invoked from the list view.
     * The optional `options` second arg carries:
     *   - config:    the resolver config to pre-populate from (a slot of
     *                the list view's normalised array snapshot)
     *   - editIndex: which slot of the array this submit will target
     *                (= setRouteResolver `index` param). For new
     *                resolvers via "+ Add resolver", this equals the
     *                current array length (= append).
     */
    async function openResolverModal(route, options) {
        const refs = _ensureResolverRefs();
        if (!refs.modal) {
            console.warn('[sitemap] Resolver modal markup not found in DOM');
            return;
        }
        if (_resolverShown) return;
        options = options || {};

        _resolverCurrentRoute = route;
        // The list view passes the config (null for a new one) and the index.
        _resolverCurrentConfig = options.config || null;
        refs.browser.checked = _resolverSharesWithBrowser(_resolverCurrentConfig);
        _renderResolverStoreNote();

        refs.route.textContent = '"' + route + '"';
        refs.save.disabled = true;
        // The panel's one modal, open while the endpoints load: the endpoint picker, its first field, takes the focus.
        _resolverShown = QuickSiteUtils.openModal(refs.modal, {
            focusable: () => QuickSiteUtils.focusables(refs.modal),
            first: refs.endpoint,
            dismiss: () => closeResolverModal(true),
            returnFocus: _contextMenuOpenerForFocus,
        });

        refs.status.textContent = t('loading');
        refs.status.style.color = '';

        const shown = _resolverShown;
        const apis = await _loadApiEndpointsForResolver();
        if (_resolverShown !== shown) return;
        _populateResolverEndpointPicker(apis, (_resolverCurrentConfig && _resolverCurrentConfig.endpoint) || '');

        // Render the inputs editor into its
        // placeholder slot. paramSegments comes from the route path
        // (e.g. `user/:id/posts/:postid` → ['id','postid']) and drives
        // the kind=param value picker. endpointParams comes from the
        // selected endpoint's declared parameters and drives the input
        // NAME picker.
        const paramSegments = _extractParamSegments(route);
        const endpointParams = _findCurrentEndpointParameters();
        _renderResolverInputsSection(
            (_resolverCurrentConfig && _resolverCurrentConfig.inputs) || null,
            paramSegments,
            endpointParams
        );

        // Render the expose editor into its
        // placeholder slot. Schema-paths come from the picked endpoint's
        // responseSchema. When no schema is declared, the walker is
        // called with null (NOT {} — that'd still produce a single
        // empty-string root path, which would force a select with one
        // useless "whole response" option) → returns []. Row renderer
        // then falls back to plain <input> so authors can type custom
        // paths against undocumented endpoints.
        const schemaPaths = _walkSchemaToDotPaths(_findCurrentEndpointSchema());
        _renderResolverExposeSection(
            (_resolverCurrentConfig && _resolverCurrentConfig.expose) || null,
            schemaPaths
        );
        _showResolverEndpointHints(endpointParams, schemaPaths);

        // Render cacheTTL + onMiss sections. With them the modal
        // surfaces every resolver config field, and submitResolverModal
        // collects each one from its own section.
        const authType = _findCurrentEndpointAuth();
        _renderResolverCacheSection(
            (_resolverCurrentConfig && typeof _resolverCurrentConfig.cacheTTL === 'number')
                ? _resolverCurrentConfig.cacheTTL
                : null,
            authType
        );
        _renderResolverOnMissSection(
            (_resolverCurrentConfig && _resolverCurrentConfig.onMiss) || null
        );

        _resolverInitialForm = _resolverCurrentConfig
            ? JSON.stringify(_readResolverForm().config)
            : null;
        refs.status.textContent = '';

        try {
            const res = await QuickSiteAdmin.apiRequest('getStateStores', 'GET', null, [], { route });
            if (_resolverShown !== shown || !res.ok) return;
            _resolverRouteStores = res.data?.data?.stores || {};
            _renderResolverStoreNote();
        } catch (err) {
            console.warn('[sitemap] Could not load the route’s state stores', err);
        }
    }

    function _renderResolverStoreNote() {
        const { endpoint, storeNote } = _ensureResolverRefs();
        const names = Object.keys(_resolverRouteStores).filter((name) =>
            _resolverRouteStores[name]?.endpoint === endpoint.value
        );
        storeNote.hidden = names.length === 0;
        storeNote.textContent = names.length
            ? t('resolverStoreFetchNote', { stores: QSPanelWords.list(names, 'unit') })
            : '';
    }

    /**
     * Close the per-resolver modal. When opened FROM the list view
     * (Cancel / X / Escape / backdrop click), returns the user to the list
     * automatically — the per-config modal isn't a destination, it's
     * a sub-screen of the list view.
     *
     * `returnToList`:
     *   - true (default) — used by Cancel / X / Escape / backdrop click.
     *     Returns to list view if applicable.
     *   - false — used by submitResolverModal after a successful save,
     *     because that path needs to await refreshAll() before re-
     *     opening the list view (otherwise the list shows stale data).
     */
    function closeResolverModal(returnToList) {
        if (returnToList === undefined) returnToList = true;
        if (!_resolverShown) return;
        const shown = _resolverShown;
        _resolverShown = null;
        shown.close();
        // Stash list-mode handshake before resetting so the re-open
        // logic below sees the original values.
        const fromList = _resolverEditFromList;
        const listRoute = _resolverEditFromListRoute;

        _resolverCurrentRoute = null;
        _resolverCurrentConfig = null;
        _resolverInitialForm = null;
        _resolverRouteStores = {};
        _resolverEditFromList = false;
        _resolverEditFromListRoute = null;
        _resolverEditIndex = null;

        if (returnToList && fromList && listRoute) {
            openResolverListModal(listRoute);
        }
    }

    function _readResolverForm() {
        const refs = _ensureResolverRefs();
        const collectedInputs   = _collectResolverInputs();
        const collectedExpose   = _collectResolverExpose();
        const collectedCacheTTL = _collectResolverCacheTTL();
        const collectedOnMiss   = _collectResolverOnMiss();
        const allErrors = [];
        collectedInputs.errors.forEach((e) => allErrors.push(Object.assign({ section: 'input' },  e)));
        collectedExpose.errors.forEach((e) => allErrors.push(Object.assign({ section: 'expose' }, e)));
        collectedCacheTTL.errors.forEach((e) => allErrors.push(Object.assign({ section: 'cache' },  e)));

        const config = { endpoint: refs.endpoint.value };
        if (collectedInputs.result)   config.inputs   = collectedInputs.result;
        if (collectedExpose.result)   config.expose   = collectedExpose.result;
        if (collectedCacheTTL.result !== null) config.cacheTTL = collectedCacheTTL.result;
        if (collectedOnMiss.result)   config.onMiss   = collectedOnMiss.result;
        if (!refs.browser.checked) {
            config.delivery = 'server';
        } else if (!_resolverCurrentConfig || _resolverCurrentConfig.delivery !== undefined) {
            config.delivery = 'browser';
        }
        return { config, allErrors };
    }

    async function submitResolverModal() {
        const refs = _ensureResolverRefs();
        if (!_resolverCurrentRoute || !refs.endpoint.value) return;

        const { config, allErrors } = _readResolverForm();
        if (allErrors.length > 0) {
            // Each error is one sentence: where it is (a row-based section
            // names the row's number, the cache field names itself) and why.
            // The sections and reasons are those the collectors above report.
            const msgs = allErrors.map((e) => {
                let reason;
                switch (e.reason) {
                    case 'empty_row':
                        reason = t('resolverErrEmptyRow');
                        break;
                    case 'missing_name':
                        reason = t('resolverErrMissingName');
                        break;
                    case 'missing_value':
                        reason = t('resolverErrMissingValue');
                        break;
                    case 'invalid_input_name_chars':
                        // Input names allow hyphens (kebab-case for API params).
                        reason = t('resolverErrInvalidInputNameChars');
                        break;
                    case 'invalid_expose_name_chars':
                        // Expose names become PHP template vars — strict identifier rule.
                        reason = t('resolverErrInvalidExposeNameChars');
                        break;
                    case 'invalid_cache_ttl':
                        reason = t('resolverErrInvalidCacheTTL');
                        break;
                }
                switch (e.section) {
                    case 'input':  return t('resolverErrInputRow',  { row: QSPanelWords.number(e.rowNumber), reason });
                    case 'expose': return t('resolverErrExposeRow', { row: QSPanelWords.number(e.rowNumber), reason });
                    case 'cache':  return t('resolverErrCacheField', { reason });
                }
            });
            // A separator between whole messages, not a list inside a sentence
            refs.status.textContent = msgs.join(QSPanelWords.t('common.join.semicolon'));
            refs.status.style.color = 'var(--admin-error)';
            // Focus the first errant element so the user knows where to fix.
            if (allErrors[0] && allErrors[0].element) {
                try { allErrors[0].element.focus(); } catch (e) {}
            }
            return;
        }

        // A no-op keeps the sidecar's stored shape and omitted defaults.
        if (JSON.stringify(config) === _resolverInitialForm) {
            QuickSiteAdmin.showToast(t('resolverSaved'), 'success');
            closeResolverModal();
            return;
        }

        refs.save.disabled = true;
        refs.status.textContent = t('saving');
        refs.status.style.color = '';

        try {
            // When opened from the list view,
            // include `index` in the POST so the command patches/appends
            // that specific slot instead of replacing the whole entry.
            const body = {
                route: _resolverCurrentRoute,
                resolver: config,
            };
            if (_resolverEditFromList && _resolverEditIndex !== null) {
                body.index = _resolverEditIndex;
            }
            const res = await QuickSiteAdmin.apiRequest('setRouteResolver', 'POST', body);
            if (res.ok) {
                QuickSiteAdmin.showToast(t('resolverSaved'), 'success');
                // Stash the route + list-mode flag BEFORE close clears them.
                // Pass false to closeResolverModal so it doesn't auto-
                // return — we need to await refreshAll() first, then
                // re-open the list view with fresh data.
                const fromList = _resolverEditFromList;
                const listRoute = _resolverEditFromListRoute;
                closeResolverModal(false);
                await refreshAll();
                if (fromList && listRoute) {
                    openResolverListModal(listRoute);
                }
            } else {
                // Surface validateResolverConfig errors. setRouteResolver
                // returns {errors: [{field, reason, hint?}]} on 400; show
                // the hint when present (more actionable than reason): the
                // command's own words, set apart as whole messages.
                const errors = (res.data && Array.isArray(res.data.errors)) ? res.data.errors : [];
                const summary = errors.length > 0
                    ? errors.map((e) => e.hint || e.reason || e.field).filter(Boolean).join(' · ')
                    : ((res.data && res.data.message) || QSPanelWords.t('common.saveFailed'));
                refs.status.textContent = summary;
                refs.status.style.color = 'var(--admin-error)';
                refs.save.disabled = false;
            }
        } catch (err) {
            refs.status.textContent = err.message || QSPanelWords.t('common.saveFailed');
            refs.status.style.color = 'var(--admin-error)';
            refs.save.disabled = false;
        }
    }

    // ========================================================================
    // Resolver list-view modal
    // ========================================================================
    // The entry point for ALL resolver authoring. Opens from the sitemap
    // context menu (⋮ → "Configure resolver") with a row per resolver
    // configured on the route + a "+ Add resolver" button. A row's pencil
    // opens the existing per-config modal scoped to that index; its bin
    // removes that slot (asked first); drag-and-drop reorders.
    //
    // Backward compat: single-resolver routes show with ONE entry. They
    // grow to multi by clicking "+ Add resolver" — no extra setup needed.
    // Removing the only resolver clears the sidecar entry entirely.

    let _resolverListRefs = null;
    let _resolverListShown = null;              // the open dialog ({close} from QuickSiteUtils.openModal), or null
    let _resolverListCurrentRoute   = null;     // route the list is editing
    let _resolverListCurrentConfigs = [];       // local snapshot (array)
    let _resolverListDragSrcIndex   = null;     // drag-and-drop source idx

    // Cross-talk between list view and per-config modal:
    //   - When per-config modal opens FROM the list, we record both flag
    //     + route so the modal's submit handler can re-open the list with
    //     refreshed data afterwards (instead of closing entirely).
    //   - For ADD flow, editIndex equals current array length (= append).
    //   - For EDIT flow, editIndex is the row's array index.
    let _resolverEditFromList = false;
    let _resolverEditFromListRoute = null;
    let _resolverEditIndex = null;

    function _ensureResolverListRefs() {
        if (_resolverListRefs) return _resolverListRefs;
        _resolverListRefs = {
            modal:  document.getElementById('sitemap-resolver-list-modal'),
            close:  document.getElementById('sitemap-resolver-list-close'),
            add:    document.getElementById('sitemap-resolver-list-add'),
            route:  document.getElementById('sitemap-resolver-list-route'),
            count:  document.getElementById('sitemap-resolver-list-count'),
            rows:   document.getElementById('sitemap-resolver-list-rows'),
            empty:  document.getElementById('sitemap-resolver-list-empty'),
            status: document.getElementById('sitemap-resolver-list-status'),
        };
        // The ×, Escape and the backdrop close it (closeResolverListModal).
        if (_resolverListRefs.close) _resolverListRefs.close.addEventListener('click', closeResolverListModal);
        if (_resolverListRefs.add)   _resolverListRefs.add.addEventListener('click', _handleResolverListAdd);
        return _resolverListRefs;
    }

    /**
     * Open the list view for a route. Reads the resolver config from
     * sitemapData.routeResolvers[route] — that's already array-aware as
     * of the badge update so scalar / array shapes both land here. We
     * normalise to a local array snapshot so the rest of the list-view
     * code doesn't have to think about the on-disk shape.
     *
     * Called again while it is open (after a remove or a reorder), it
     * draws the rows again in the open dialog.
     */
    function openResolverListModal(route) {
        const refs = _ensureResolverListRefs();
        if (!refs.modal) {
            console.warn('[sitemap] Resolver list-view modal markup not found in DOM');
            return;
        }

        _resolverListCurrentRoute = route;
        const raw = (sitemapData && sitemapData.routeResolvers && sitemapData.routeResolvers[route]) || null;
        _resolverListCurrentConfigs = Array.isArray(raw)
            ? raw.slice()
            : (raw && typeof raw === 'object' ? [raw] : []);

        refs.route.textContent = '"' + route + '"';
        refs.status.textContent = '';
        refs.status.style.color = '';

        // Drawn again while open (a remove, a reorder): a row's control that held the focus has it again (its focus key).
        const focusBack = refs.modal.contains(document.activeElement) ? QSDom.rememberFocus() : null;
        _renderResolverListRows();
        if (focusBack) focusBack.restore();

        if (_resolverListShown) return;
        // The panel's one modal. It has no field: + Add resolver, the one action it always shows, takes the focus.
        _resolverListShown = QuickSiteUtils.openModal(refs.modal, {
            focusable: () => QuickSiteUtils.focusables(refs.modal),
            first: refs.add,
            dismiss: closeResolverListModal,
            returnFocus: _contextMenuOpenerForFocus,
        });
    }

    function closeResolverListModal() {
        if (!_resolverListShown) return;
        const shown = _resolverListShown;
        _resolverListShown = null;
        shown.close();
        _resolverListCurrentRoute = null;
        _resolverListCurrentConfigs = [];
        _resolverListDragSrcIndex = null;
    }

    /**
     * Render the rows container based on _resolverListCurrentConfigs.
     * Toggles the empty-state hint when there are zero rows. Always
     * shown is the count chip in the header + the "+ Add resolver"
     * button at the bottom.
     */
    function _renderResolverListRows() {
        const refs = _ensureResolverListRefs();
        if (!refs.rows) return;
        refs.rows.textContent = '';

        const configs = _resolverListCurrentConfigs;
        const count = configs.length;

        // Count chip in the header — keeps the single-vs-multi state
        // explicit even when the list itself is short.
        if (refs.count) {
            refs.count.textContent = count === 0
                ? ''
                : QSPanelWords.count('sitemapPage.resolverListCount', count);
        }

        if (count === 0) {
            if (refs.empty) refs.empty.style.display = '';
        } else {
            if (refs.empty) refs.empty.style.display = 'none';
            configs.forEach((cfg, idx) => {
                refs.rows.appendChild(_renderResolverListRow(idx, cfg, count));
            });
        }
    }

    /**
     * Render one row in the list view. Row carries data-index so the
     * delegated handlers + drag events can identify which slot they're
     * operating on without re-walking the DOM.
     */
    function _renderResolverListRow(idx, config, total) {
        const row = document.createElement('div');
        row.className = 'sitemap-resolver-list-row';
        row.setAttribute('draggable', 'true');
        row.dataset.index = String(idx);

        // Drag handle — visual affordance + the row itself is draggable.
        // Showing a handle even on single-row lists is fine; it just
        // means a no-op drag (drop onto itself = no reorder).
        const handle = document.createElement('span');
        handle.className = 'sitemap-resolver-list-row__handle';
        handle.title = t('resolverListReorderHint');
        handle.textContent = '⋮⋮';
        row.appendChild(handle);

        const indexLabel = document.createElement('span');
        indexLabel.className = 'sitemap-resolver-list-row__index';
        indexLabel.textContent = 'r' + idx;
        row.appendChild(indexLabel);

        const endpointLabel = document.createElement('span');
        endpointLabel.className = 'sitemap-resolver-list-row__endpoint';
        const endpoint = (config && typeof config.endpoint === 'string') ? config.endpoint : '';
        endpointLabel.textContent = endpoint || t('resolverListNoEndpoint');
        if (!endpoint) endpointLabel.style.color = 'var(--admin-warning, #b3691e)';
        row.appendChild(endpointLabel);

        if (!_resolverSharesWithBrowser(config)) {
            const delivery = document.createElement('span');
            delivery.className = 'admin-badge admin-badge--small admin-badge--info';
            delivery.textContent = t('resolverServerOnly');
            row.appendChild(delivery);
        }

        const name = 'r' + idx;
        row.appendChild(QSControls.edit(t('resolverListEditNamed', { name }),
            () => _handleResolverListEdit(idx), { focusKey: 'resolver-edit:' + name }));
        row.appendChild(QSControls.bin(t('resolverListRemoveNamed', { name }),
            () => _handleResolverListRemove(idx), { focusKey: 'resolver-remove:' + name }));

        // Drag-and-drop handlers — native HTML5. Reorder applies
        // immediately on drop (no separate "Save order" button, by
        // design).
        row.addEventListener('dragstart', (e) => {
            _resolverListDragSrcIndex = idx;
            row.classList.add('sitemap-resolver-list-row--dragging');
            // Setting dataTransfer is required by Firefox for the drag
            // to actually fire; the payload itself is unused (we use
            // module state).
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                try { e.dataTransfer.setData('text/plain', String(idx)); } catch (_e) {}
            }
        });
        row.addEventListener('dragend', () => {
            row.classList.remove('sitemap-resolver-list-row--dragging');
        });
        row.addEventListener('dragover', (e) => {
            // Calling preventDefault is what marks the row as a valid
            // drop target.
            e.preventDefault();
            if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
            row.classList.add('sitemap-resolver-list-row--drag-target');
        });
        row.addEventListener('dragleave', () => {
            row.classList.remove('sitemap-resolver-list-row--drag-target');
        });
        row.addEventListener('drop', (e) => {
            e.preventDefault();
            row.classList.remove('sitemap-resolver-list-row--drag-target');
            const fromIdx = _resolverListDragSrcIndex;
            const toIdx   = idx;
            _resolverListDragSrcIndex = null;
            if (fromIdx === null || fromIdx === toIdx) return;
            _handleResolverListReorder(fromIdx, toIdx);
        });

        return row;
    }

    /**
     * Edit row N → open per-config modal scoped to that index. Closes
     * the list view first so we don't end up with stacked modals;
     * submitResolverModal re-opens the list with refreshed data on save.
     */
    function _handleResolverListEdit(idx) {
        const route = _resolverListCurrentRoute;
        const config = _resolverListCurrentConfigs[idx] || null;
        if (!route || !config) return;
        _resolverEditFromList = true;
        _resolverEditFromListRoute = route;
        _resolverEditIndex = idx;
        closeResolverListModal();
        openResolverModal(route, { config: config, editIndex: idx });
    }

    /**
     * Add a new resolver → open per-config modal in append mode (index
     * equals current array length, so save lands at end).
     */
    function _handleResolverListAdd() {
        const route = _resolverListCurrentRoute;
        if (!route) return;
        const appendIndex = _resolverListCurrentConfigs.length;
        _resolverEditFromList = true;
        _resolverEditFromListRoute = route;
        _resolverEditIndex = appendIndex;
        closeResolverListModal();
        openResolverModal(route, { config: null, editIndex: appendIndex });
    }

    /**
     * Remove row N → confirm + POST setRouteResolver with the index
     * (no resolver body = remove-at-index, as the command defines it).
     * On success, refresh + re-render the list view in place.
     */
    async function _handleResolverListRemove(idx) {
        const refs = _ensureResolverListRefs();
        const route = _resolverListCurrentRoute;
        if (!route) return;
        const isLast = _resolverListCurrentConfigs.length === 1;
        // The question names the resolver; the route's only one says what the route loses.
        const confirmMsg = isLast ? t('resolverListRemoveLastText') : '';
        if (!(await QuickSiteUtils.confirm(confirmMsg, {
            title: t('resolverListRemoveTitle', { name: 'r' + idx, route }),
            type: 'danger',
            confirmText: t('remove'),
        }))) return;

        refs.status.textContent = t('removing');
        refs.status.style.color = '';

        try {
            const res = await QuickSiteAdmin.apiRequest('setRouteResolver', 'POST', {
                route: route,
                index: idx,
            });
            if (res.ok) {
                QuickSiteAdmin.showToast(t('resolverRemoved'), 'success');
                await refreshAll();
                // Re-open the list view with the refreshed data. If the
                // last resolver was removed, the route now has none —
                // the list view shows the empty state.
                openResolverListModal(route);
            } else {
                refs.status.textContent = (res.data && res.data.message) || t('removeFailed');
                refs.status.style.color = 'var(--admin-error)';
            }
        } catch (err) {
            refs.status.textContent = err.message || t('removeFailed');
            refs.status.style.color = 'var(--admin-error)';
        }
    }

    /**
     * Reorder via drag-and-drop — swap the snapshot, POST the full
     * array, refresh + re-render. No optimistic update; we wait for the
     * server's confirmation before showing the new order (avoids a
     * brief flicker if the save fails).
     */
    async function _handleResolverListReorder(fromIdx, toIdx) {
        const refs = _ensureResolverListRefs();
        const route = _resolverListCurrentRoute;
        if (!route) return;

        // Build the reordered array.
        const next = _resolverListCurrentConfigs.slice();
        const [moved] = next.splice(fromIdx, 1);
        next.splice(toIdx, 0, moved);

        refs.status.textContent = t('reordering');
        refs.status.style.color = '';

        try {
            const res = await QuickSiteAdmin.apiRequest('setRouteResolver', 'POST', {
                route: route,
                resolver: next,
            });
            if (res.ok) {
                QuickSiteAdmin.showToast(t('resolverReordered'), 'success');
                await refreshAll();
                openResolverListModal(route);
            } else {
                refs.status.textContent = (res.data && res.data.message) || t('reorderFailed');
                refs.status.style.color = 'var(--admin-error)';
            }
        } catch (err) {
            refs.status.textContent = err.message || t('reorderFailed');
            refs.status.style.color = 'var(--admin-error)';
        }
    }

    // ========================================================================
    // Event Delegation
    // ========================================================================

    function bindEvents() {
        const treeContainer = document.getElementById('sitemap-tree-container');

        // Tree expand/collapse + action buttons
        treeContainer.addEventListener('click', (e) => {
            const toggle = e.target.closest('.sitemap__tree-toggle');
            if (toggle) {
                e.preventDefault();
                e.stopPropagation();
                const nodeEl = toggle.closest('.sitemap__tree-node');
                if (nodeEl) nodeEl.classList.toggle('sitemap__tree-node--open');
                return;
            }

            // Add child button
            const addBtn = e.target.closest('[data-action="add-child"]');
            if (addBtn) {
                e.preventDefault();
                e.stopPropagation();
                closeContextMenu();
                showInlineAddForm(_addChildParent(addBtn.dataset.route));
                return;
            }

            // Context menu button
            const ctxBtn = e.target.closest('[data-action="context-menu"]');
            if (ctxBtn) {
                e.preventDefault();
                e.stopPropagation();
                showContextMenu(ctxBtn);
                return;
            }

            // Layout toggle buttons (menu/footer)
            const layoutBtn = e.target.closest('[data-action="toggle-menu"], [data-action="toggle-footer"]');
            if (layoutBtn) {
                e.preventDefault();
                e.stopPropagation();
                toggleRouteLayout(layoutBtn);
                return;
            }
        });

        // Add root route button
        document.getElementById('add-root-route-btn')?.addEventListener('click', (e) => {
            e.preventDefault();
            closeContextMenu();
            showInlineAddForm(null);
        });

        // Sitemap File: another base URL rewrites the links (its change event: Enter, or leaving
        // the field); Generate writes the file; Copy copies the file written
        document.getElementById('sitemap-base-url')?.addEventListener('change', loadSitemapLinks);
        document.getElementById('sitemap-generate-btn')?.addEventListener('click', generateSitemapFile);
        document.getElementById('sitemap-file-copy')?.addEventListener('click', copyGeneratedSitemap);

        // Delegate clicks inside the URL list (exclude/include toggles)
        document.getElementById('sitemap-url-list')?.addEventListener('click', (e) => {
            const row = e.target.closest('[data-sitemap-route]');
            if (!row) return;
            e.preventDefault();
            row.classList.toggle('sitemap-url--excluded');
            updatePagesKept();
        });
    }

    // ========================================================================
    // Sitemap File: the links to select, the custom URLs, Generate, the file
    // ========================================================================

    // Whether the links are on screen: a later load (another base URL, a route added or
    // deleted) keeps the choices made there rather than the saved ones.
    let sitemapLinksShown = false;

    /** The route names struck out of the links. */
    function excludedRoutesShown() {
        return Array.from(document.querySelectorAll('#sitemap-url-list .sitemap-url--excluded'))
            .map((el) => el.dataset.sitemapRoute)
            .filter(Boolean);
    }

    function updatePagesKept() {
        const countEl = document.getElementById('sitemap-pages-kept');
        if (!countEl) return;
        const kept = document.querySelectorAll('#sitemap-url-list [data-sitemap-route]:not(.sitemap-url--excluded)').length;
        countEl.textContent = QSPanelWords.count('sitemapPage.pagesKeptCount', kept);
    }

    /**
     * One page of the links: its first URL and how many languages it has; struck out, it is left
     * out of the file. Each toggle icon carries its class (sitemap-url__check / __cross) for the
     * CSS-driven toggle reveal; the check is drawn at stroke-width 2.5 for visual emphasis
     * (QSDom.iconEl draws 2).
     */
    function _renderSitemapLink(route, excluded) {
        const urls = Object.values(route.urls || {});
        const row = document.createElement('div');
        row.className = 'sitemap-url' + (excluded ? ' sitemap-url--excluded' : '');
        row.setAttribute('data-sitemap-route', route.name);

        const toggle = document.createElement('span');
        toggle.className = 'sitemap-url__toggle';
        toggle.title = t('toggleInclude');
        const checkEl = QSDom.iconEl(QuickSiteUtils.ICON_PATHS.check, 14, 'sitemap-url__check');
        checkEl.setAttribute('stroke-width', '2.5');
        toggle.appendChild(checkEl);
        toggle.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.close, 14, 'sitemap-url__cross'));
        row.appendChild(toggle);

        const text = document.createElement('span');
        text.className = 'sitemap-url__text';
        text.textContent = urls[0] || route.path;
        if (urls.length > 1) {
            text.appendChild(document.createTextNode(' '));
            const langCount = document.createElement('span');
            langCount.className = 'sitemap-url__lang-count';
            langCount.textContent = QSPanelWords.count('sitemapPage.langCount', urls.length);
            text.appendChild(langCount);
        }
        row.appendChild(text);
        return row;
    }

    /**
     * The links, one per page, written with the base URL in its field. The first load strikes
     * out the pages the saved configuration leaves out and fills the custom URLs from it; a later
     * one keeps what is on screen.
     */
    async function loadSitemapLinks() {
        const baseUrl = (document.getElementById('sitemap-base-url')?.value || '').trim();
        if (!baseUrl) return;
        try {
            const result = await QuickSiteAdmin.apiRequest('getSiteMap', 'GET', null, [], { baseUrl });
            if (!result.ok || !result.data?.data) {
                QuickSiteAdmin.showToast(result.data?.message || t('error'), 'error');
                return;
            }
            const data = result.data.data;
            const config = data.sitemapConfig || { excludedRoutes: [], customUrls: [] };
            const excluded = new Set(sitemapLinksShown ? excludedRoutesShown() : (config.excludedRoutes || []));
            const links = document.createDocumentFragment();
            (data.routes || []).forEach((route) => links.appendChild(_renderSitemapLink(route, excluded.has(route.name))));
            document.getElementById('sitemap-url-list').replaceChildren(links);
            if (!sitemapLinksShown) {
                document.getElementById('sitemap-custom-urls').value = (config.customUrls || []).join('\n');
            }
            sitemapLinksShown = true;
            document.getElementById('sitemap-links').hidden = false;
            updatePagesKept();
        } catch (err) {
            QuickSiteAdmin.showToast(err.message, 'error');
        }
    }

    /**
     * Generate: setSiteMapConfig saves the pages struck out and the custom URLs and writes the
     * site's sitemap.txt (getSiteMap is read-only, so both writes are its), then the file written
     * is shown.
     */
    async function generateSitemapFile() {
        const baseUrlInput = document.getElementById('sitemap-base-url');
        const btn = document.getElementById('sitemap-generate-btn');
        const baseUrl = (baseUrlInput?.value || '').trim();
        if (!baseUrl) {
            QuickSiteAdmin.showToast(t('baseUrlRequired'), 'error');
            baseUrlInput?.focus();
            return;
        }
        const customUrls = (document.getElementById('sitemap-custom-urls')?.value || '')
            .split('\n').map((line) => line.trim()).filter(Boolean);

        btn.disabled = true;
        try {
            const result = await QuickSiteAdmin.apiRequest('setSiteMapConfig', 'POST', {
                baseUrl,
                save: true,
                excludedRoutes: excludedRoutesShown(),
                customUrls
            });
            if (!result.ok) {
                QuickSiteAdmin.showToast(result.data?.message || QSPanelWords.t('common.status.error'), 'error');
                return;
            }
            QuickSiteAdmin.showToast(t('sitemapSaved'), 'success');
            // A custom URL that is not a full address never reaches the file: the command names it
            const rejected = result.data?.data?.rejectedUrls || [];
            if (rejected.length) {
                QuickSiteAdmin.showToast(t('customUrlsRejected', { urls: QSPanelWords.list(rejected, 'unit') }), 'warning');
            }
            await showGeneratedSitemap(baseUrl);
        } catch (err) {
            QuickSiteAdmin.showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    /**
     * The sitemap.txt Generate wrote, read back as getSiteMap's text form: the saved configuration
     * applied to the routes, one URL a line, as setSiteMapConfig writes the file. A plain-text
     * answer reaches apiRequest as `message`.
     */
    async function showGeneratedSitemap(baseUrl) {
        const result = await QuickSiteAdmin.apiRequest('getSiteMap', 'GET', null, ['text'], { baseUrl });
        const text = result.ok && typeof result.data?.message === 'string' ? result.data.message : null;
        if (text === null) {
            QuickSiteAdmin.showToast(result.data?.message || t('error'), 'error');
            return;
        }
        const urls = text.split('\n').filter(Boolean);
        document.getElementById('sitemap-file-text').textContent = urls.join('\n');
        document.getElementById('sitemap-file-count').textContent = QSPanelWords.count('sitemapPage.fileUrlCount', urls.length);
        document.getElementById('sitemap-file').hidden = false;
    }

    function copyGeneratedSitemap() {
        QuickSiteUtils.copyToClipboard(document.getElementById('sitemap-file-text').textContent, QSPanelWords.t('common.copied'));
    }

    // ========================================================================
    // Init
    // ========================================================================

    async function init() {
        bindEvents();
        // The Sitemap File's links come with the page (their own getSiteMap, with the base URL field's)
        loadSitemapLinks();

        try {
            const data = await loadSitemapData();
            renderAll(data);
        } catch (err) {
            const treeContainer = document.getElementById('sitemap-tree-container');
            const alert = document.createElement('div');
            alert.className = 'admin-alert admin-alert--error';
            alert.textContent = err.message;
            treeContainer.replaceChildren(alert);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
