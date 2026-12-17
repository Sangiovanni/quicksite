/**
 * Preview Style Theme Module
 * 
 * Handles CSS theme variable editing in the Visual Editor.
 * Allows viewing and modifying :root CSS custom properties.
 * 
 * Features:
 * - Load theme variables from API
 * - Live preview changes in iframe
 * - Save changes to server
 * - Reset to original values
 * - Color picker integration
 * 
 * Dependencies:
 * - QSPanelWords (the panel's words)
 * - PreviewState (for iframe access and showToast)
 * - QSColorPicker (optional, for color inputs)
 */
(function() {
    'use strict';
    
    // ==================== DOM Elements ====================
    
    const themePanel = document.getElementById('theme-panel');
    const themeLoading = document.getElementById('theme-loading');
    const themeContent = document.getElementById('theme-content');
    const themeColorsGrid = document.getElementById('theme-colors-grid');
    const themeFontsGrid = document.getElementById('theme-fonts-grid');
    const themeSpacingGrid = document.getElementById('theme-spacing-grid');
    const themeOtherGrid = document.getElementById('theme-other-grid');
    const themeOtherSection = document.getElementById('theme-other-section');
    const themeResetBtn = document.getElementById('theme-reset-btn');
    const themeSaveBtn = document.getElementById('theme-save-btn');
    
    // ==================== State ====================
    
    let themeVariablesLoaded = false;
    let originalThemeVariables = {};    // values for current scope
    let currentThemeVariables = {};     // edited values for current scope
    let lightVariables = {};            // :root values (always loaded)
    let currentScope = 'light';         // 'light' | 'dark': the Theme preview switch's mode (startOnSavedMode())
    let resolvePending = false;         // a System default not resolved yet: the frame's next page says it (frameLoaded())
    let lastMarkedDoc = null;           // the frame's document last marked, never read again for its own mode
    let _loadAbortCtrl = null;          // AbortController for in-flight loadThemeVariables calls
    
    // ==================== Configuration ====================
    
    function getIframe() {
        return window.PreviewState?.getIframe?.() || document.getElementById('preview-iframe');
    }
    
    function showToast(message, type) {
        // The panel's own toast, else the admin's, else the console: a theme message
        // (a save refused for a brace in a value, for instance) is always seen.
        if (window.QuickSiteUtils && typeof QuickSiteUtils.showToast === 'function') {
            QuickSiteUtils.showToast(message, type);
        } else if (window.QuickSiteAdmin && typeof QuickSiteAdmin.showToast === 'function') {
            QuickSiteAdmin.showToast(message, type);
        } else if (typeof window.showToast === 'function') {
            window.showToast(message, type);
        } else {
            console.log(`[Toast ${type}]`, message);
        }
    }
    
    function reloadPreview() {
        if (window.PreviewState?.reloadPreview) {
            PreviewState.reloadPreview();
        } else if (window.Preview?.reload) {
            Preview.reload();
        } else {
            // Fallback - try to reload iframe directly
            const iframe = getIframe();
            if (iframe) iframe.src = iframe.src;
        }
    }

    function hotReloadCss() {
        if (window.PreviewState?.hotReloadCss) {
            PreviewState.hotReloadCss();
        } else {
            reloadPreview();
        }
    }
    
    // ==================== Utility Functions ====================
    
    /**
     * Check if a value looks like a color
     */
    function isColorValue(value) {
        if (!value) return false;
        value = value.trim().toLowerCase();
        return value.startsWith('#') || 
               value.startsWith('rgb') || 
               value.startsWith('hsl') ||
               value.startsWith('var(--color');
    }
    
    /**
     * Check if a value looks like a size (px, rem, em, etc.)
     */
    function isSizeValue(value) {
        if (!value) return false;
        return /^\d+(\.\d+)?(px|rem|em|%|vh|vw|vmin|vmax)$/.test(value.trim());
    }
    
    /**
     * Format variable name for display (--color-primary -> Color Primary)
     */
    function formatVariableName(name) {
        return name
            .replace(/^--/, '')
            .split('-')
            .map(word => word.charAt(0).toUpperCase() + word.slice(1))
            .join(' ');
    }
    
    // ==================== Load Theme Variables ====================

    /**
     * Fetch variables for one scope from the API
     * @param {string} scope 'light' | 'dark'
     * @returns {Promise<Object>} variable map
     */
    async function fetchScopeVariables(scope, signal) {
        // Through the panel's API client, like every management call.
        const result = await QuickSiteAdmin.apiRequest(
            'getRootVariables',
            'GET',
            null,
            [],
            scope === 'dark' ? { themeTarget: 'dark' } : {}
        );
        if (signal?.aborted) throw new DOMException('Aborted', 'AbortError');
        if (result.ok && result.data?.data?.variables) {
            return result.data.data.variables;
        }
        throw new Error(result.data?.message || result.data?.error || 'Failed to load theme variables');
    }

    /**
     * Load theme variables for the current scope.
     * For 'dark': always loads :root names, then overlays saved dark overrides.
     */
    async function loadThemeVariables() {
        if (!themeLoading || !themeContent) return;

        // Abort any in-flight load and start a fresh controller.
        if (_loadAbortCtrl) _loadAbortCtrl.abort();
        _loadAbortCtrl = new AbortController();
        const { signal } = _loadAbortCtrl;

        themeLoading.style.display = '';
        themeContent.style.display = 'none';
        if (themeSaveBtn) themeSaveBtn.disabled = true;
        if (themeResetBtn) themeResetBtn.disabled = true;
        themeVariablesLoaded = false;
        originalThemeVariables = {};
        currentThemeVariables = {};
        
        try {
            // Always load :root so we have canonical variable names
            lightVariables = await fetchScopeVariables('light', signal);

            let displayVars = lightVariables;

            if (currentScope === 'dark') {
                // Load dark overrides; fall back to light values for any missing variable
                const darkVars = await fetchScopeVariables('dark', signal);
                displayVars = {};
                for (const [name, lightVal] of Object.entries(lightVariables)) {
                    displayVars[name] = darkVars[name] !== undefined ? darkVars[name] : lightVal;
                }
                // Also pick up any dark-only variables not in :root
                for (const [name, darkVal] of Object.entries(darkVars)) {
                    if (!(name in displayVars)) displayVars[name] = darkVal;
                }
            }

            // Ignore results if a newer load was triggered while we were awaiting.
            if (signal.aborted) return;

            originalThemeVariables = { ...displayVars };
            currentThemeVariables  = { ...displayVars };
            themeVariablesLoaded   = true;
            
            populateThemeEditor(displayVars);
            
            themeLoading.style.display = 'none';
            themeContent.style.display = '';
            if (themeSaveBtn) themeSaveBtn.disabled = false;
            if (themeResetBtn) themeResetBtn.disabled = false;
        } catch (error) {
            if (error.name === 'AbortError') return; // superseded by a newer load — ignore silently
            console.error('[PreviewStyleTheme] Error loading theme variables:', error);
            themeLoading.replaceChildren(
                _renderLoadErrorIcon(),
                ' ',
                QSDom.el('span', { style: 'color: #ef4444;', text: QSPanelWords.t('preview.themeLoadError') })
            );
            if (themeSaveBtn) themeSaveBtn.disabled = true;
            if (themeResetBtn) themeResetBtn.disabled = true;
        }
    }
    
    // ==================== Populate UI ====================
    
    /**
     * Categorize and populate the theme editor with variables
     */
    function populateThemeEditor(variables) {
        const categories = {
            colors: [],
            fonts: [],
            spacing: [],
            other: []
        };
        
        // Categorize variables by prefix
        for (const [name, value] of Object.entries(variables)) {
            if (name.startsWith('--color-') || name.includes('color') || isColorValue(value)) {
                categories.colors.push({ name, value });
            } else if (name.startsWith('--font-') || name.includes('font')) {
                categories.fonts.push({ name, value });
            } else if (name.startsWith('--spacing-') || name.startsWith('--gap-') || name.startsWith('--margin-') || name.startsWith('--padding-') || name.includes('size') || isSizeValue(value)) {
                categories.spacing.push({ name, value });
            } else {
                categories.other.push({ name, value });
            }
        }
        
        // Render each category
        renderColorInputs(themeColorsGrid, categories.colors);
        renderFontInputs(themeFontsGrid, categories.fonts);
        renderSpacingInputs(themeSpacingGrid, categories.spacing);
        renderOtherInputs(themeOtherGrid, categories.other);
        
        // Show/hide "Other" section based on content
        if (themeOtherSection) {
            themeOtherSection.style.display = categories.other.length > 0 ? '' : 'none';
        }
    }
    
    // ==================== Render Functions ====================
    
    // ── DOM builders ────────────────────────────────────────────────────────
    // Theme variable NAMES and VALUES are attacker-controllable (they come out of
    // the project stylesheet via getRootVariables), so they must never be glued
    // into an HTML string. These helpers build one element each with createElement
    // + textContent + property assignment; a value like `red" onmouseover=…` lands
    // in `input.value` / `el.style` as inert data, never parsed as markup. Static
    // structure stays here; nothing user-derived touches innerHTML.

    /** The red alert icon a failed load shows beside its message. */
    function _renderLoadErrorIcon() {
        const icon = QSDom.iconEl(QuickSiteUtils.ICON_PATHS.alertCircle, 24);
        icon.setAttribute('style', 'color: #ef4444;');
        return icon;
    }

    /** The note a variable section shows when it has nothing to list. */
    function _renderEmptyNote(text) {
        return QSDom.el('p', { class: 'preview-theme-empty', text: text });
    }

    /**
     * Build one color-variable row. Returns { item, swatch, input } so the caller
     * can wire events. `value` reaches the swatch via style.backgroundColor and the
     * field via input.value — both property assignments, never an HTML parse.
     */
    function _renderColorRow(name, value) {
        const item = document.createElement('div');
        item.className = 'preview-theme-color';

        const swatch = document.createElement('div');
        swatch.className = 'preview-theme-color__swatch';
        swatch.style.backgroundColor = value;      // invalid CSS just no-ops; no markup parse
        swatch.setAttribute('data-var', name);

        const info = document.createElement('div');
        info.className = 'preview-theme-color__info';

        const nameEl = document.createElement('span');
        nameEl.className = 'preview-theme-color__name';
        nameEl.textContent = formatVariableName(name);

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'preview-theme-color__value';
        input.value = value;
        input.setAttribute('data-var', name);
        input.setAttribute('data-original', value);

        info.appendChild(nameEl);
        info.appendChild(input);
        item.appendChild(swatch);
        item.appendChild(info);
        return { item, swatch, input };
    }

    /**
     * Build one text-variable row (fonts / spacing / other). Returns { item, input }.
     */
    function _renderTextRow(name, value, placeholder) {
        const item = document.createElement('div');
        item.className = 'preview-theme-input';

        const label = document.createElement('label');
        label.className = 'preview-theme-input__label';
        label.textContent = formatVariableName(name);

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'preview-theme-input__field';
        input.value = value;
        input.setAttribute('data-var', name);
        input.setAttribute('data-original', value);
        if (placeholder) input.setAttribute('placeholder', placeholder);

        item.appendChild(label);
        item.appendChild(input);
        return { item, input };
    }

    /**
     * Render color inputs
     */
    function renderColorInputs(container, variables) {
        if (!container) return;
        container.replaceChildren();

        if (variables.length === 0) {
            container.replaceChildren(_renderEmptyNote(QSPanelWords.t('preview.noColorVariables')));
            return;
        }

        variables.forEach(({ name, value }) => {
            const { item, swatch, input } = _renderColorRow(name, value);

            // Initialize QSColorPicker on the input if available
            if (typeof QSColorPicker !== 'undefined') {
                new QSColorPicker(input, {
                    onChange: (color) => {
                        swatch.style.backgroundColor = color;
                        handleVariableChange(name, color);
                        previewThemeVariable(name, color);
                    }
                });
            }

            // Big swatch click → trigger input click (opens QSColorPicker)
            swatch.addEventListener('click', () => input.click());

            // Manual input change handler (for typing hex values)
            input.addEventListener('change', (e) => {
                handleVariableChange(name, e.target.value);
                swatch.style.backgroundColor = e.target.value;
            });
            input.addEventListener('input', (e) => {
                // Live preview on input
                previewThemeVariable(name, e.target.value);
                swatch.style.backgroundColor = e.target.value;
            });

            container.appendChild(item);
        });
    }

    /**
     * Render text-based variable inputs (fonts, spacing, other)
     */
    function renderTextInputs(container, variables, emptyMsg, placeholder) {
        if (!container) return;
        container.replaceChildren();

        if (variables.length === 0) {
            if (emptyMsg) container.replaceChildren(_renderEmptyNote(emptyMsg));
            return;
        }

        variables.forEach(({ name, value }) => {
            const { item, input } = _renderTextRow(name, value, placeholder);
            input.addEventListener('change', (e) => handleVariableChange(name, e.target.value));
            input.addEventListener('input', (e) => previewThemeVariable(name, e.target.value));
            container.appendChild(item);
        });
    }
    
    function renderFontInputs(container, variables) {
        renderTextInputs(container, variables, QSPanelWords.t('preview.noFontVariables'));
    }
    
    function renderSpacingInputs(container, variables) {
        renderTextInputs(container, variables, QSPanelWords.t('preview.noSpacingVariables'), QSPanelWords.t('preview.themeSpacingPlaceholder'));
    }
    
    function renderOtherInputs(container, variables) {
        renderTextInputs(container, variables);
    }
    
    // ==================== Change Handling ====================
    
    /**
     * Handle variable value change
     */
    function handleVariableChange(name, value) {
        currentThemeVariables[name] = value;
    }
    
    /**
     * Live preview a theme variable change in the iframe.
     * For dark scope, injects overrides into [data-theme="dark"] block.
     */
    function previewThemeVariable(name, value) {
        currentThemeVariables[name] = value;
        
        try {
            const iframe = getIframe();
            if (!iframe) return;
            
            const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
            if (!iframeDoc) return;
            
            writeVariablePreview(iframeDoc);
        } catch (e) {
            console.warn('[PreviewStyleTheme] Could not preview theme variable:', e);
        }
    }
    
    /** The variables edited and not saved yet, as [name, value] pairs. */
    function modifiedVariables() {
        return Object.entries(currentThemeVariables).filter(([k, v]) => v !== originalThemeVariables[k]);
    }

    /**
     * The frame's live preview of the edited variables: one style element, #quicksite-theme-preview, holding them
     * in the scope edited (:root, or [data-theme="dark"]).
     */
    function writeVariablePreview(iframeDoc) {
        let previewStyle = iframeDoc.getElementById('quicksite-theme-preview');
        if (!previewStyle) {
            previewStyle = iframeDoc.createElement('style');
            previewStyle.id = 'quicksite-theme-preview';
            iframeDoc.head.appendChild(previewStyle);
        }
        const modifiedVars = modifiedVariables()
            .map(([k, v]) => `${k}: ${v};`)
            .join('\n    ');
        const selector = currentScope === 'dark' ? '[data-theme="dark"]' : ':root';
        previewStyle.textContent = `${selector} {\n    ${modifiedVars}\n}`;
    }

    // ==================== Save / Reset ====================
    
    /**
     * Save theme variables to the server
     */
    async function saveThemeVariables() {
        if (!themeSaveBtn) return;
        if (!themeVariablesLoaded) {
            showToast(QSPanelWords.t('preview.themeStillLoading'), 'warning');
            return;
        }
        
        // Disable button and show loading. The button's own nodes are kept and
        // put back afterwards.
        themeSaveBtn.disabled = true;
        const originalContent = Array.from(themeSaveBtn.childNodes);
        themeSaveBtn.replaceChildren(renderSavingSpinner(), document.createTextNode(' ' + QSPanelWords.t('common.saving')));

        try {
            const changedVariables = Object.fromEntries(
                Object.entries(currentThemeVariables).filter(([name, value]) => value !== originalThemeVariables[name])
            );

            if (Object.keys(changedVariables).length === 0) {
                showToast(QSPanelWords.t('preview.noChanges'), 'info');
                return;
            }

            const body = { variables: changedVariables };
            if (currentScope === 'dark') body.themeTarget = 'dark';

            const result = await QuickSiteAdmin.apiRequest('setRootVariables', 'PATCH', body);
            if (!result.ok) {
                throw new Error(result.data?.message || result.data?.error || 'Failed to save theme variables');
            }
            const data = result.data;

            if (data.status === 200 || data.status === 201) {
                // Update baseline only for the values we persisted.
                for (const [name, value] of Object.entries(changedVariables)) {
                    originalThemeVariables[name] = value;
                }
                currentThemeVariables = { ...originalThemeVariables };
                
                // Show success toast
                showToast(QSPanelWords.t('preview.themeSaved'), 'success');
                
                // Hot-reload CSS without full page reload
                hotReloadCss();
            } else {
                throw new Error(data.message || 'Failed to save theme variables');
            }
        } catch (error) {
            console.error('[PreviewStyleTheme] Error saving theme variables:', error);
            showToast(QSPanelWords.t('preview.themeSaveError'), 'error');
        } finally {
            // Restore button
            themeSaveBtn.disabled = false;
            themeSaveBtn.replaceChildren(...originalContent);
        }
    }

    /** The spinner the Save button shows while a save runs. */
    function renderSavingSpinner() {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        const attrs = { class: 'preview-theme-spinner', viewBox: '0 0 24 24', fill: 'none',
            stroke: 'currentColor', 'stroke-width': '2', width: '14', height: '14' };
        Object.keys(attrs).forEach(k => svg.setAttribute(k, attrs[k]));
        const circle = document.createElementNS(ns, 'circle');
        circle.setAttribute('cx', '12');
        circle.setAttribute('cy', '12');
        circle.setAttribute('r', '10');
        circle.setAttribute('opacity', '0.25');
        const arc = document.createElementNS(ns, 'path');
        arc.setAttribute('d', 'M12 2a10 10 0 0 1 10 10');
        arc.setAttribute('stroke-linecap', 'round');
        svg.appendChild(circle);
        svg.appendChild(arc);
        return svg;
    }
    
    /**
     * Reset theme variables to original values
     */
    function resetThemeVariables() {
        currentThemeVariables = { ...originalThemeVariables };
        
        // Update all inputs
        document.querySelectorAll('[data-var]').forEach(el => {
            const varName = el.dataset.var;
            const originalValue = originalThemeVariables[varName];
            
            if (el.classList.contains('preview-theme-color__swatch')) {
                el.style.backgroundColor = originalValue;
            } else if (el.classList.contains('preview-theme-color__value') || el.classList.contains('preview-theme-input__field')) {
                el.value = originalValue;
            }
        });
        
        // Remove preview style from iframe
        try {
            const iframe = getIframe();
            if (iframe) {
                const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
                const previewStyle = iframeDoc?.getElementById('quicksite-theme-preview');
                if (previewStyle) {
                    previewStyle.remove();
                }
            }
        } catch (e) {
            console.warn('[PreviewStyleTheme] Could not reset iframe preview:', e);
        }
        
        showToast(QSPanelWords.t('preview.themeReset'), 'info');
    }
    
    // ==================== Scope Switcher ====================

    /**
     * Switch between light and dark variable scope.
     * Reloads variables and updates iframe preview theme.
     */
    function switchScope(scope) {
        const wasPending = resolvePending;
        resolvePending = false;
        if (scope === currentScope) {
            // The mode was the placeholder of a System default not resolved yet: it is now the switch's
            if (wasPending) {
                showScope();
                markFrame();
            }
            return;
        }
        currentScope = scope;

        // Remove transient preview override from previous scope to avoid stale values
        // leaking when switching between :root and [data-theme="dark"].
        try {
            const iframe = getIframe();
            const iframeDoc = iframe?.contentDocument || iframe?.contentWindow?.document;
            iframeDoc?.getElementById('quicksite-theme-preview')?.remove();
        } catch (e) { /* cross-origin guard */ }

        // The switch's buttons, the toolbar's and the CSS tool's
        showScope();

        // Set data-theme on iframe <html> so the preview renders in the right mode
        markFrame();

        // Reload variables for the new scope (resets unsaved changes)
        themeVariablesLoaded = false;
        if (themeSaveBtn) themeSaveBtn.disabled = true;
        if (themeResetBtn) themeResetBtn.disabled = true;
        loadThemeVariables();

        // Any open quick-add forms now show a stale scope
        // banner. Easiest correct behaviour: close them. Refreshing the
        // banners mid-edit is also possible but risks the user submitting
        // against the wrong scope they intended.
        closeAllAddForms();
    }

    /**
     * A new document in the frame (every load: a page or a language picked, Reload, a save's reload, a reload by the
     * frame's own window): preview.js calls this from its one load handler. The new document shows the site's own
     * mode, so it is marked with the switch's (the mark on its <html>, as a click puts it) while the editor offers
     * dark mode, and the variables edited and not saved yet are shown in it again. Nothing is read or fetched.
     */
    function frameLoaded() {
        try {
            const iframe = getIframe();
            const iframeDoc = iframe && (iframe.contentDocument || iframe.contentWindow.document);
            if (!iframeDoc || !iframeDoc.documentElement) return;
            if (darkModeOffered()) {
                // A System default is resolved by the frame's own script, which the panel never does (it reads no media
                // query): the first page marks itself before it loads, and the switch takes that mode. A component's
                // preview carries no mark of its own: the resolution waits for the next page.
                const own = iframeDoc !== lastMarkedDoc ? iframeDoc.documentElement.getAttribute('data-theme') : null;
                if (resolvePending && (own === 'light' || own === 'dark')) {
                    switchScope(own);
                }
                markFrame();
            }
            if (modifiedVariables().length > 0 && iframeDoc.head) {
                writeVariablePreview(iframeDoc);
            }
        } catch (e) { /* cross-origin guard */ }
    }

    /** Whether the editor offers dark mode: the toolbar's group is shown (showSavedThemeMode()) */
    function darkModeOffered() {
        const group = document.getElementById('preview-theme-toggle-group');
        return !!group && group.style.display !== 'none';
    }

    /** The frame's <html> marked with the switch's mode, as the site's own switch marks it */
    function markFrame() {
        try {
            const iframe = getIframe();
            const iframeDoc = iframe && (iframe.contentDocument || iframe.contentWindow.document);
            if (iframeDoc?.documentElement) {
                iframeDoc.documentElement.setAttribute('data-theme', currentScope);
                lastMarkedDoc = iframeDoc;
            }
        } catch (e) { /* cross-origin guard */ }
    }

    /**
     * The switch's buttons, the toolbar's and the CSS tool's: the mode's button active; none while a System default
     * waits for the frame to resolve it.
     */
    function showScope() {
        const shown = resolvePending ? null : currentScope;
        document.querySelectorAll('[data-scope]').forEach(btn => {
            btn.classList.toggle('preview-theme-scope__btn--active', btn.dataset.scope === shown);
        });
        document.querySelectorAll('[data-theme-preview]').forEach(btn => {
            btn.classList.toggle('preview-toolbar__seg-btn--active', btn.dataset.themePreview === shown);
        });
    }

    /**
     * The mode the switch takes from the saved default: Light or Dark as saved; System waits for the frame to resolve
     * it (frameLoaded()), Light standing in until then. Dark mode not offered: Light.
     */
    function takeSavedMode(enabled, mode) {
        if (enabled && mode === 'system') {
            resolvePending = true;
            showScope();
            return;
        }
        switchScope(enabled && mode === 'dark' ? 'dark' : 'light');
    }

    // Wire scope switcher buttons (inside style panel)
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-scope]');
        if (btn) switchScope(btn.dataset.scope);
    });

    // Wire toolbar preview toggle buttons
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-theme-preview]');
        if (btn) switchScope(btn.dataset.themePreview);
    });

    // ==================== Theme Mode Config Panel ====================

    const themeConfigToggle   = document.getElementById('theme-config-toggle');
    const themeConfigBody     = document.getElementById('theme-config-body');
    const themeConfigSaveBtn  = document.getElementById('theme-config-save-btn');
    const themeConfigEnabled  = document.getElementById('theme-config-enabled');
    const themeConfigDefault  = document.getElementById('theme-config-default');
    const themeConfigToggleEl = document.getElementById('theme-config-usertoggle');

    /**
     * Sync the dependent controls (default mode, visitor toggle) based on
     * whether dark mode support is ticked. When it is not, reset to defaults
     * and prevent interaction.
     */
    function syncThemeConfigDependents() {
        if (!themeConfigEnabled) return;
        const enabled = themeConfigEnabled.checked;

        if (themeConfigDefault)  { themeConfigDefault.disabled  = !enabled; }
        if (themeConfigToggleEl) { themeConfigToggleEl.disabled = !enabled; }
        if (!enabled) {
            if (themeConfigDefault)  themeConfigDefault.value    = 'light';
            if (themeConfigToggleEl) themeConfigToggleEl.checked = false;
        }
    }

    /**
     * Show what the editor offers of dark mode: what the project has saved, so
     * a tick moves nothing until Save Settings succeeds.
     */
    function showSavedThemeMode() {
        if (!themeConfigEnabled) return;
        const enabled = themeConfigEnabled.checked;

        // Scope switcher inside style panel
        const scopeSwitcher = document.getElementById('theme-scope-switcher');
        if (scopeSwitcher) scopeSwitcher.style.display = enabled ? '' : 'none';

        // Toolbar theme toggle group
        const toolbarGroup = document.getElementById('preview-theme-toggle-group');
        if (toolbarGroup) toolbarGroup.style.display = enabled ? '' : 'none';

        // The quick-add forms' "also add to the other scope" rows
        document.querySelectorAll('[data-also-other-row]').forEach(row => { row.hidden = !enabled; });
    }

    /**
     * The project's theme mode was saved from outside this panel (a workflow's step): the three controls take what
     * was saved, and the editor offers dark mode, or stops offering it, as after Save Settings. The variables are
     * read again when the panel next shows them.
     */
    function themeModeSaved(saved) {
        if (!themeConfigEnabled || !saved) return;
        const yes = v => v === true || v === 'true' || v === 1 || v === '1';
        const enabled = yes(saved.enabled);
        themeConfigEnabled.checked = enabled;
        // The mode saved, System included (resolved by the frame on its next load, as after Save Settings).
        const mode = enabled && ['light', 'dark', 'system'].indexOf(saved.default) !== -1 ? saved.default : 'light';
        if (themeConfigDefault) themeConfigDefault.value = mode;
        if (themeConfigToggleEl) themeConfigToggleEl.checked = enabled && yes(saved.userToggle);
        syncThemeConfigDependents();
        showSavedThemeMode();
        takeSavedMode(enabled, mode);
        invalidate();
    }

    if (themeConfigEnabled) {
        themeConfigEnabled.addEventListener('change', syncThemeConfigDependents);
        // Run once on init to set correct state based on current PHP-rendered value
        syncThemeConfigDependents();
        showSavedThemeMode();
        // The switch starts on the site's saved default (the templates draw its button active already)
        if (themeConfigEnabled.checked && themeConfigDefault && themeConfigDefault.value === 'dark') {
            currentScope = 'dark';
        }
        resolvePending = themeConfigEnabled.checked && !!themeConfigDefault && themeConfigDefault.value === 'system';
        showScope();
    }

    if (themeConfigToggle && themeConfigBody) {
        themeConfigToggle.addEventListener('click', function() {
            const open = themeConfigBody.style.display !== 'none';
            themeConfigBody.style.display = open ? 'none' : '';
            themeConfigToggle.setAttribute('aria-expanded', String(!open));
        });
    }

    if (themeConfigSaveBtn) {
        themeConfigSaveBtn.addEventListener('click', async function() {
            const body = {};
            if (themeConfigEnabled  !== null) body.enabled    = themeConfigEnabled.checked;
            if (themeConfigDefault  !== null) body.default    = themeConfigDefault.value;
            if (themeConfigToggleEl !== null) body.userToggle = themeConfigToggleEl.checked;

            themeConfigSaveBtn.disabled = true;
            try {
                const res = await QuickSiteAdmin.apiRequest('setThemeMode', 'POST', body);
                const data = res.data || {};
                if (data.status === 200) {
                    // Reflect new config immediately in this panel and toolbar visibility.
                    showSavedThemeMode();

                    // The switch takes the saved default; a System one is resolved by the reload below.
                    takeSavedMode(!!themeConfigEnabled?.checked, themeConfigDefault?.value);

                    // Theme mode impacts frontend rendering conditions (e.g. visitor toggle).
                    // Force a preview refresh so controls appear/disappear without full tab reload.
                    reloadPreview();

                    showToast(QSPanelWords.t('preview.themeConfigSaved'), 'success');
                } else {
                    throw new Error(data.message || 'Failed to save');
                }
            } catch (err) {
                showToast(QSPanelWords.t('preview.themeConfigSaveError'), 'error');
                console.error('[PreviewStyleTheme] setThemeMode error:', err);
            } finally {
                themeConfigSaveBtn.disabled = false;
            }
        });
    }

    // ==================== Quick-add variable ====================
    // Each Theme section (Colors / Fonts / Spacing) carries an inline
    // `.preview-theme-add` container with a toggle + form. Clicking the
    // toggle opens the form, which is scope-aware (banner reflects the
    // currently-selected light/dark scope) and, when dark mode is
    // enabled, offers an "Also add to the other scope" checkbox so the
    // user can populate both scopes in one action. Writes go through
    // the existing `setRootVariables` command.

    const SECTION_PREFIXES = {
        colors:  '--color-',
        fonts:   '--font-',
        spacing: '--spacing-'
    };

    function initThemeAddForms() {
        const containers = document.querySelectorAll('.preview-theme-add');
        containers.forEach(wireThemeAddForm);
    }

    function wireThemeAddForm(container) {
        const section = container.dataset.section;
        const toggle  = container.querySelector('[data-action="toggle"]');
        const form    = container.querySelector('[data-form]');
        const banner  = container.querySelector('[data-scope-banner]');
        const alsoOtherCb = container.querySelector('[data-also-other]');
        const nameInput   = container.querySelector('[data-input-name]');
        const valueInput  = container.querySelector('[data-input-value]');
        const cancelBtn   = container.querySelector('[data-action="cancel"]');
        const submitBtn   = container.querySelector('[data-action="submit"]');
        if (!toggle || !form || !nameInput || !valueInput) return;

        const prefix = SECTION_PREFIXES[section] || '--';

        function openForm() {
            form.hidden = false;
            updateScopeBanner(banner);
            if (alsoOtherCb) alsoOtherCb.checked = false;
            nameInput.value = prefix;
            valueInput.value = '';
            nameInput.focus();
            try { nameInput.setSelectionRange(prefix.length, prefix.length); } catch (e) { /* no-op */ }
        }

        function closeForm() {
            form.hidden = true;
            nameInput.value = '';
            valueInput.value = '';
        }

        toggle.addEventListener('click', function () {
            if (form.hidden) openForm(); else closeForm();
        });
        if (cancelBtn) cancelBtn.addEventListener('click', closeForm);
        if (submitBtn) submitBtn.addEventListener('click', function () {
            submitThemeAddVariable(container, nameInput, valueInput, alsoOtherCb, submitBtn, closeForm);
        });
        nameInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); valueInput.focus(); }
            else if (e.key === 'Escape') { e.preventDefault(); closeForm(); }
        });
        valueInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                submitThemeAddVariable(container, nameInput, valueInput, alsoOtherCb, submitBtn, closeForm);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeForm();
            }
        });
    }

    function updateScopeBanner(banner) {
        if (!banner) return;
        banner.textContent = currentScope === 'dark'
            ? QSPanelWords.t('preview.themeAddVariableTargetDark')
            : QSPanelWords.t('preview.themeAddVariableTargetLight');
    }

    function refreshAllScopeBanners() {
        document.querySelectorAll('.preview-theme-add [data-scope-banner]').forEach(updateScopeBanner);
    }

    function closeAllAddForms() {
        document.querySelectorAll('.preview-theme-add [data-form]').forEach(function (form) {
            form.hidden = true;
            const c = form.closest('.preview-theme-add');
            if (!c) return;
            const n = c.querySelector('[data-input-name]');
            const v = c.querySelector('[data-input-value]');
            if (n) n.value = '';
            if (v) v.value = '';
        });
    }

    async function submitThemeAddVariable(container, nameInput, valueInput, alsoOtherCb, submitBtn, closeForm) {
        let name = (nameInput.value || '').trim();
        const value = (valueInput.value || '').trim();

        if (!name || name === '--') {
            showToast(QSPanelWords.t('preview.themeAddVariableNameRequired'), 'warning');
            nameInput.focus();
            return;
        }
        if (!value) {
            showToast(QSPanelWords.t('preview.themeAddVariableValueRequired'), 'warning');
            valueInput.focus();
            return;
        }
        if (!name.startsWith('--')) name = '--' + name;

        if (Object.prototype.hasOwnProperty.call(originalThemeVariables, name)
            || Object.prototype.hasOwnProperty.call(currentThemeVariables, name)) {
            showToast(QSPanelWords.t('preview.themeAddVariableNameExists', { name: name }), 'warning');
            nameInput.focus();
            return;
        }

        const alsoOther = !!(alsoOtherCb && alsoOtherCb.checked);
        if (submitBtn) submitBtn.disabled = true;
        try {
            await postSetRootVariable(name, value, currentScope);
            if (alsoOther) {
                const otherScope = (currentScope === 'dark') ? 'light' : 'dark';
                await postSetRootVariable(name, value, otherScope);
            }

            // Local state: only the current-scope value matters for the
            // editor's diff baseline. The other-scope write is a no-op
            // for our in-memory state (we'd see it on next scope switch).
            originalThemeVariables[name] = value;
            currentThemeVariables[name] = value;

            // Re-render to include the new variable in the appropriate
            // section's grid. The add-form containers live OUTSIDE the
            // grid divs that get cleared, so they stay intact.
            populateThemeEditor(originalThemeVariables);

            showToast(alsoOther
                ? QSPanelWords.t('preview.themeAddVariableAddedBoth', { name: name })
                : QSPanelWords.t('preview.themeAddVariableAdded', { name: name }), 'success');
            hotReloadCss();
            closeForm();
        } catch (err) {
            showToast(QSPanelWords.t('preview.themeAddVariableAddError', { error: (err && err.message) || '' }), 'error');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    async function postSetRootVariable(name, value, scope) {
        const body = { variables: { [name]: value } };
        if (scope === 'dark') body.themeTarget = 'dark';

        const result = await QuickSiteAdmin.apiRequest('setRootVariables', 'PATCH', body);
        if (!result.ok) {
            throw new Error((result.data && (result.data.message || result.data.error)) || QSPanelWords.t('common.saveFailed'));
        }
        return result.data;
    }

    // ==================== Event Listeners ====================

    if (themeResetBtn) {
        themeResetBtn.addEventListener('click', resetThemeVariables);
    }

    if (themeSaveBtn) {
        themeSaveBtn.addEventListener('click', saveThemeVariables);
    }

    // Wire all `.preview-theme-add` toggles + forms.
    initThemeAddForms();

    // ==================== Public API ====================
    
    /**
     * Mark the in-memory cache stale so the next view triggers a fresh
     * fetch. Used by Source when its save / cancel
     * rewrites style.css — without this, the Theme tab would keep
     * showing the variables it loaded before the Source write.
     */
    function invalidate() {
        themeVariablesLoaded = false;
    }

    window.PreviewStyleTheme = {
        load: loadThemeVariables,
        save: saveThemeVariables,
        reset: resetThemeVariables,
        invalidate,
        themeModeSaved,
        switchScope,
        frameLoaded,
        getScope: () => currentScope,
        isLoaded: () => themeVariablesLoaded,
        getOriginal: () => ({ ...originalThemeVariables }),
        getCurrent: () => ({ ...currentThemeVariables })
    };
    
    console.log('[PreviewStyleTheme] Module loaded');
    
})();
