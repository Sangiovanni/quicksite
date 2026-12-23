/**
 * Preview Style Editor Module
 * 
 * Handles CSS property editing for selected selectors.
 * Part of the Visual Editor refactoring.
 * 
 * Dependencies:
 * - EditorBridge (the page the frame shows: the rule's preview, what a variable is worth there)
 * - PreviewState global (from preview-state.js)
 * - QSPanelWords (the panel's words)
 * - QSPropertySelector class
 * - QSValueInput class
 * - QSColorPicker class
 */
(function() {
    'use strict';
    
    // ==================== DOM Elements ====================
    
    const styleEditor = document.getElementById('style-editor');
    const styleEditorBack = document.getElementById('style-editor-back');
    const styleEditorLabel = document.getElementById('style-editor-label');
    const styleEditorSelector = document.getElementById('style-editor-selector');
    const styleEditorMedia = document.getElementById('style-editor-media');
    const styleEditorCount = document.getElementById('style-editor-count');
    const styleEditorLoading = document.getElementById('style-editor-loading');
    const styleEditorEmpty = document.getElementById('style-editor-empty');
    const styleEditorProperties = document.getElementById('style-editor-properties');
    const styleEditorAdd = document.getElementById('style-editor-add');
    const styleEditorAddBtn = document.getElementById('style-editor-add-btn');
    const styleEditorAddFirst = document.getElementById('style-editor-add-first');
    const styleEditorActions = document.getElementById('style-editor-actions');
    const styleEditorReset = document.getElementById('style-editor-reset');
    const styleEditorSave = document.getElementById('style-editor-save');
    const selectorsPanel = document.getElementById('selectors-panel');
    const selectorsLoading = document.getElementById('selectors-loading');
    const selectorsGroups = document.getElementById('selectors-groups');
    const selectorSelected = document.getElementById('selector-selected');
    
    // ==================== Configuration ====================
    
    
    // Common CSS properties that should use color picker
    const colorProperties = [
        'color', 'background-color', 'background', 'border-color', 'border-top-color',
        'border-right-color', 'border-bottom-color', 'border-left-color', 'outline-color',
        'box-shadow', 'text-shadow', 'fill', 'stroke', 'caret-color', 'accent-color',
        'text-decoration-color', 'column-rule-color'
    ];

    // A custom property's name the page can be asked about: EditorBridge's own shape of one
    const VARIABLE_NAME = /^--[^\s\p{Cc}"'`<>{}\\;&(),]{1,100}$/u;
    
    // ==================== State ====================
    
    let styleEditorVisible = false;
    // The editor stands in the Selectors tab's place: another tab hides it, open as it is
    let selectorsTabShown = true;
    let editingSelector = null;
    // The media query of the rule being edited, when it sits inside @media (null: outside any)
    let editingMediaQuery = null;
    let editingSelectorCount = 0;
    let originalStyles = {};
    let currentStyles = {};
    let newProperties = [];
    let deletedProperties = [];
    let currentSelectedSelector = null;
    
    // Color picker tracking
    let activeColorPicker = null;
    let activeColorPickerInput = null;
    
    // Live preview debounce
    let livePreviewTimeout = null;
    
    // Callbacks
    let showToastFn = null;
    let getThemeVariablesFn = null;
    let getPropertyTypesFn = null;
    
    // ==================== Utility Functions ====================
    
    function showToast(message, type, duration) {
        if (showToastFn) {
            showToastFn(message, type, duration);
        } else {
            console.log(`[StyleEditor Toast] ${type}: ${message}`);
        }
    }
    
    function getThemeVariables() {
        if (getThemeVariablesFn) return getThemeVariablesFn();
        if (window.PreviewStyleTheme && PreviewStyleTheme.isLoaded()) return PreviewStyleTheme.getCurrent();
        return {};
    }
    
    function getPropertyType(property) {
        if (getPropertyTypesFn) return getPropertyTypesFn(property);
        return { type: 'text' };
    }
    
    // ==================== Style Editor Functions ====================
    
    /**
     * Open the Style Editor for a selector
     * @param {string} selector - CSS selector to edit
     * @param {number} matchCount - Number of elements matching this selector
     * @param {string|null} initialStylesString - Optional styles to merge in (copy-from flow)
     * @param {boolean} hasRules - Whether the selector already has a rule on disk.
     *                             When false, we skip the GET getStyleRule call
     *                             (which would 404 for unstyled selectors).
     * @param {string|null} mediaQuery - The rule's media query when it sits inside
     *                             @media: read, previewed and saved there
     */
    async function openStyleEditor(selector, matchCount = 0, initialStylesString = null, hasRules = true, mediaQuery = null) {
        if (!styleEditor) return;
        
        // Auto-load theme variables if not already loaded (for CSS var dropdowns)
        if (window.PreviewStyleTheme && !PreviewStyleTheme.isLoaded()) {
            PreviewStyleTheme.load();
        }
        
        editingSelector = selector;
        editingMediaQuery = mediaQuery || null;
        editingSelectorCount = matchCount;
        originalStyles = {};
        currentStyles = {};
        newProperties = [];
        deletedProperties = [];
        
        // Update header
        if (styleEditorSelector) styleEditorSelector.textContent = selector;
        if (styleEditorMedia) {
            styleEditorMedia.textContent = editingMediaQuery ? '@media ' + editingMediaQuery : '';
            styleEditorMedia.hidden = !editingMediaQuery;
        }
        if (styleEditorCount) styleEditorCount.textContent = QSPanelWords.number(matchCount);
        
        // Show loading state
        showStyleEditorState('loading');
        
        // Hide selector browser content, show style editor
        if (selectorsPanel) {
            selectorsPanel.querySelector('.preview-selectors-search')?.style.setProperty('display', 'none');
            selectorsLoading?.style.setProperty('display', 'none');
            selectorsGroups?.style.setProperty('display', 'none');
            selectorSelected?.style.setProperty('display', 'none');
        }
        styleEditorVisible = true;
        showWithTab();
        
        // Load styles from API.
        // Skip the GET if caller already told us this selector has no rule
        // on disk (avoids a guaranteed 404 on every "edit unstyled selector"
        // and every "copy styles into unstyled selector" flow).
        try {
            if (hasRules === false) {
                originalStyles = {};
                currentStyles = {};
            } else {
                const response = await QuickSiteAdmin.apiRequest('getStyleRule', 'GET', null,
                    QuickSiteAdmin.styleRuleSegments(selector, editingMediaQuery));

                const result = response.data || {};
                
                if (response.ok && result.data) {
                    const stylesString = result.data.styles || '';
                    originalStyles = parseStylesString(stylesString);
                    currentStyles = { ...originalStyles };
                } else {
                    originalStyles = {};
                    currentStyles = {};
                }
            }
            
            // Merge copied styles on top of existing ones (if any)
            if (initialStylesString) {
                const copiedStyles = parseStylesString(initialStylesString);
                for (const [prop, val] of Object.entries(copiedStyles)) {
                    currentStyles[prop] = val;
                }
            }
            
            if (Object.keys(currentStyles).length === 0) {
                showStyleEditorState('empty');
            } else {
                renderStyleProperties();
                showStyleEditorState('properties');
                // If copied styles were merged, trigger live preview immediately
                if (initialStylesString) {
                    applyLivePreview();
                }
            }
        } catch (error) {
            console.error('Failed to load styles:', error);
            showToast(QSPanelWords.t('preview.failedToLoadStyles'), 'error');
            closeStyleEditor();
        }
    }
    
    /** The editor drawn while it is open and its tab, Selectors, is the one shown. Hidden, it keeps what is not saved. */
    function showWithTab() {
        if (styleEditor) styleEditor.style.display = styleEditorVisible && selectorsTabShown ? 'flex' : 'none';
    }

    /**
     * Close the Style Editor and return to selector browser
     */
    function closeStyleEditor() {
        styleEditorVisible = false;
        editingSelector = null;
        editingMediaQuery = null;
        
        EditorBridge.live('rule', '');
        
        // Hide style editor
        showWithTab();
        
        // Show selector browser content
        if (selectorsPanel) {
            selectorsPanel.querySelector('.preview-selectors-search')?.style.setProperty('display', '');
            selectorsGroups?.style.setProperty('display', '');
            if (currentSelectedSelector) {
                selectorSelected?.style.setProperty('display', '');
            }
        }
    }
    
    /**
     * Show a specific state of the style editor
     * @param {'loading'|'empty'|'properties'} state
     */
    function showStyleEditorState(state) {
        if (styleEditorLoading) styleEditorLoading.style.display = state === 'loading' ? '' : 'none';
        if (styleEditorEmpty) styleEditorEmpty.style.display = state === 'empty' ? '' : 'none';
        if (styleEditorProperties) styleEditorProperties.style.display = state === 'properties' ? '' : 'none';
        if (styleEditorAdd) styleEditorAdd.style.display = (state === 'properties' || state === 'empty') ? '' : 'none';
        if (styleEditorActions) styleEditorActions.style.display = (state === 'properties' || state === 'empty') ? '' : 'none';
    }
    
    /**
     * Parse CSS styles string into object.
     * Delegates to PreviewState.utils.parseStylesString (canonical).
     */
    function parseStylesString(stylesString) {
        return PreviewState.utils.parseStylesString(stylesString);
    }
    
    /**
     * Extract color from a compound CSS value (like box-shadow, text-shadow, border)
     * @param {string} value - Full CSS value
     * @returns {object|null} - { color, prefix, suffix, fullMatch } or null if no color found
     */
    function extractColorFromValue(value) {
        if (!value) return null;
        
        const trimmed = value.trim();
        
        // If the value is a simple var() reference, don't treat as compound
        if (/^var\(--[\w-]+(?:\s*,\s*[^)]+)?\)$/i.test(trimmed)) {
            return null;
        }
        
        // Patterns to match colors in compound values
        const colorPatterns = [
            // rgba(r, g, b, a)
            /(rgba?\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*(?:,\s*[\d.]+)?\s*\))/i,
            // hsla(h, s%, l%, a)
            /(hsla?\(\s*\d+\s*,\s*[\d.]+%\s*,\s*[\d.]+%\s*(?:,\s*[\d.]+)?\s*\))/i,
            // #hex colors (3, 4, 6, or 8 digits)
            /(#[0-9a-fA-F]{3,8})\b/
        ];
        
        // Named colors - checked separately to avoid matching inside var()
        const namedColors = ['red', 'blue', 'green', 'yellow', 'orange', 'purple', 'pink', 
            'white', 'black', 'gray', 'grey', 'cyan', 'magenta', 'lime', 'navy', 
            'teal', 'maroon', 'olive', 'silver', 'aqua', 'fuchsia', 'transparent'];
        
        for (const pattern of colorPatterns) {
            const match = value.match(pattern);
            if (match) {
                const colorMatch = match[1];
                const index = match.index;
                return {
                    color: colorMatch,
                    prefix: value.substring(0, index),
                    suffix: value.substring(index + colorMatch.length),
                    fullMatch: colorMatch
                };
            }
        }
        
        // Check for named colors, but exclude matches inside var() functions
        const varMatches = [];
        const tempValue = value.replace(/var\([^)]+\)/gi, (match) => {
            varMatches.push(match);
            return `__VAR_${varMatches.length - 1}__`;
        });
        
        for (const colorName of namedColors) {
            const regex = new RegExp(`\\b(${colorName})\\b`, 'i');
            const match = tempValue.match(regex);
            if (match) {
                const tempIndex = match.index;
                
                let offset = 0;
                for (let i = 0; i < varMatches.length; i++) {
                    const placeholder = `__VAR_${i}__`;
                    const placeholderPos = tempValue.indexOf(placeholder);
                    if (placeholderPos !== -1 && placeholderPos < tempIndex) {
                        offset += varMatches[i].length - placeholder.length;
                    }
                }
                
                const actualIndex = tempIndex + offset;
                return {
                    color: match[1],
                    prefix: value.substring(0, actualIndex),
                    suffix: value.substring(actualIndex + match[1].length),
                    fullMatch: match[1]
                };
            }
        }
        
        return null;
    }
    
    /**
     * Rebuild a compound value with a new color
     */
    function rebuildValueWithColor(prefix, newColor, suffix) {
        return prefix + newColor + suffix;
    }
    
    /**
     * Check if a value looks like a color
     */
    function isColorValue(value) {
        if (!value) return false;
        const v = value.toLowerCase().trim();
        return v.startsWith('#') || 
               v.startsWith('rgb') || 
               v.startsWith('hsl') ||
               /^(red|blue|green|yellow|orange|purple|pink|white|black|gray|grey|transparent|inherit|currentcolor)$/i.test(v);
    }
    
    /**
     * Render all style properties in the editor
     */
    function renderStyleProperties() {
        if (!styleEditorProperties) return;
        styleEditorProperties.replaceChildren();
        const onVariables = [];
        
        // Render existing properties
        for (const [property, value] of Object.entries(currentStyles)) {
            const isModified = originalStyles[property] !== value;
            onVariables.push(renderPropertyRow(property, value, isModified, false));
        }
        
        // Render new properties
        for (const prop of newProperties) {
            onVariables.push(renderPropertyRow(prop.property, prop.value, false, true));
        }

        correctVariableRows(onVariables.filter(Boolean));
    }
    
    /**
     * The rows drawn on a variable's stored value, corrected by what the page computes it to now: the mode shown, the
     * unsaved previews and a variable set outside the theme count there. No answer leaves them as drawn.
     */
    function correctVariableRows(rows) {
        if (rows.length === 0) return;
        const names = Array.from(new Set(rows.map(row => row.variable)));
        EditorBridge.ask('variableValues', { names: names }).then(
            ({ values }) => rows.forEach(row => row.correct(values[row.variable])),
            () => {}
        );
    }

    /**
     * Render a single property row. For one whose value holds a variable: { variable, correct(worth) }, its name and what
     * draws the row again on what the page says it is worth ('' for a variable the page has not); else null.
     */
    function renderPropertyRow(property, value, isModified, isNew) {
        const row = document.createElement('div');
        row.className = 'preview-style-property';
        if (isModified) row.classList.add('preview-style-property--modified');
        if (isNew) row.classList.add('preview-style-property--new');
        row.dataset.property = property;
        
        // Track if original value used var()
        const originalValue = isNew ? '' : (originalStyles[property] || '');
        const originalUsedVar = /var\(([^)]+)\)/.test(originalValue);
        
        // Check if current value uses var()
        const varMatch = value.match(/var\(([^)]+)\)/);
        const usesVar = !!varMatch;
        const varName = usesVar ? varMatch[1].split(',')[0].trim() : '';
        const variable = VARIABLE_NAME.test(varName) ? varName : null;
        let resolvedValue = (variable && getThemeVariables()[variable]) || value;
        
        // Property name (editable for new properties, static for existing)
        if (isNew) {
            const selectorContainer = createPropertySelector(property, (newName) => {
                const currentName = row.dataset.property;
                updatePropertyName(currentName, newName, row);
                updateValueInputForProperty(row, newName, value);
            });
            row.appendChild(selectorContainer);
        } else {
            const nameEl = document.createElement('span');
            nameEl.className = 'preview-style-property__name';
            nameEl.textContent = property;
            nameEl.title = property;
            row.appendChild(nameEl);
        }
        
        // Value container
        const valueContainer = document.createElement('div');
        valueContainer.className = 'preview-style-property__value';
        
        // Color swatch, for a property that takes a color or a value that is one: the color it shows, or null for none
        const swatchColor = () => {
            if (!colorProperties.some(p => property.includes(p)) && !isColorValue(resolvedValue)) return null;
            const extracted = extractColorFromValue(resolvedValue);
            return extracted ? extracted.color : resolvedValue;
        };
        const colorSwatch = document.createElement('button');
        colorSwatch.type = 'button';
        colorSwatch.className = 'preview-style-property__color';
        colorSwatch.title = QSPanelWords.t('preview.clickToPickColor');
        colorSwatch.addEventListener('click', () => {
            const currentProp = row.dataset.property;
            openColorPickerForProperty(currentProp, resolvedValue, colorSwatch);
        });
        const drawnColor = swatchColor();
        if (drawnColor !== null) {
            colorSwatch.style.background = drawnColor;
            valueContainer.appendChild(colorSwatch);
        }
        
        // Value input
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'preview-style-property__input';
        input.value = value;
        input.dataset.originalUsedVar = originalUsedVar ? '1' : '0';
        input.addEventListener('input', (e) => {
            const currentProp = row.dataset.property;
            updatePropertyValue(currentProp, e.target.value, isNew);
        });
        input.addEventListener('blur', (e) => {
            const hadVar = e.target.dataset.originalUsedVar === '1';
            const nowHasVar = /var\(([^)]+)\)/.test(e.target.value);
            if (hadVar && !nowHasVar && e.target.value.trim() !== '') {
                showVarReplacementWarning(row.dataset.property, e.target.value);
            }
            applyLivePreview();
        });
        valueContainer.appendChild(input);
        
        // CSS Variables dropdown button
        const varDropdownBtn = document.createElement('button');
        varDropdownBtn.type = 'button';
        varDropdownBtn.className = 'preview-style-property__var-btn';
        varDropdownBtn.appendChild(QSDom.iconEl(QuickSiteUtils.ICON_PATHS.chevronDown, 12));
        varDropdownBtn.title = QSPanelWords.t('preview.selectVariable');
        varDropdownBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            showVarDropdown(row.dataset.property, input, varDropdownBtn);
        });
        valueContainer.appendChild(varDropdownBtn);
        
        // Variable indicator
        if (usesVar) {
            const varIndicator = document.createElement('span');
            varIndicator.className = 'preview-style-property__var';
            varIndicator.textContent = 'var';
            varIndicator.title = varMatch[1];
            valueContainer.appendChild(varIndicator);
        }
        
        row.appendChild(valueContainer);
        
        // The row's ×: the property leaves the form, removed from the rule on Save (deletedProperties)
        row.appendChild(QSControls.removeRow(QSPanelWords.t('common.remove'), () => {
            deleteProperty(row.dataset.property, isNew);
        }, { className: 'preview-style-property__delete' }));

        styleEditorProperties.appendChild(row);

        return variable === null ? null : {
            variable: variable,
            correct: (worth) => {
                // The row has gone, or holds another value by now
                if (!input.isConnected || input.value !== value || resolvedValue === (worth || value)) return;
                resolvedValue = worth || value;
                const color = swatchColor();
                if (color === null) {
                    colorSwatch.remove();
                    return;
                }
                // The page's word is taken as a color alone: `background` would take an address to load as well
                colorSwatch.style.background = '';
                colorSwatch.style.backgroundColor = color;
                if (!colorSwatch.isConnected) valueContainer.prepend(colorSwatch);
            }
        };
    }
    
    /**
     * Update property name (for new properties)
     */
    function updatePropertyName(oldName, newName, row) {
        const prop = newProperties.find(p => p.property === oldName);
        if (prop) {
            prop.property = newName;
            row.dataset.property = newName;
        }
    }
    
    /**
     * Create a property selector using QSPropertySelector class
     */
    function createPropertySelector(currentValue, onSelect) {
        const container = document.createElement('div');
        container.className = 'preview-property-selector';
        
        const existingPropertyNames = [
            ...Object.keys(currentStyles),
            ...newProperties.map(p => p.property)
        ];
        
        if (typeof QSPropertySelector !== 'undefined') {
            const selector = new QSPropertySelector({
                container: container,
                currentValue: currentValue,
                excludeProperties: existingPropertyNames,
                onSelect: onSelect
            });
            container._selector = selector;
        }
        
        return container;
    }
    
    /**
     * Update value input based on selected property type
     */
    function updateValueInputForProperty(row, property, currentValue) {
        const valueContainer = row.querySelector('.preview-style-property__value');
        if (!valueContainer) return;
        
        const propType = getPropertyType(property);
        const isNew = row.classList.contains('preview-style-property--new');
        const varBtn = valueContainer.querySelector('.preview-style-property__var-btn');
        
        while (valueContainer.firstChild) {
            if (valueContainer.firstChild === varBtn) break;
            valueContainer.removeChild(valueContainer.firstChild);
        }
        
        const isColorProperty = colorProperties.some(p => property.includes(p)) || propType.type === 'color';
        
        if (isColorProperty) {
            const colorSwatch = document.createElement('button');
            colorSwatch.type = 'button';
            colorSwatch.className = 'preview-style-property__color';
            colorSwatch.style.background = currentValue || '#ffffff';
            colorSwatch.title = QSPanelWords.t('preview.clickToPickColor');
            colorSwatch.addEventListener('click', () => {
                openColorPickerForProperty(row.dataset.property, currentValue, colorSwatch);
            });
            valueContainer.insertBefore(colorSwatch, varBtn);
        }
        
        let inputEl = createSpecializedInput(propType, property, currentValue, (newValue) => {
            updatePropertyValue(row.dataset.property, newValue, isNew);
            
            if (isColorProperty) {
                const swatch = valueContainer.querySelector('.preview-style-property__color');
                if (swatch) swatch.style.background = newValue;
            }
        });
        
        valueContainer.insertBefore(inputEl, varBtn);
        applyLivePreview();
    }
    
    /**
     * Create a specialized input control based on property type
     */
    function createSpecializedInput(propType, property, value, onChange) {
        const container = document.createElement('div');
        
        if (typeof QSValueInput !== 'undefined') {
            const valueInput = new QSValueInput({
                container: container,
                property: property,
                value: value,
                className: 'preview-style-property',
                onChange: onChange,
                onBlur: () => applyLivePreview()
            });
            container._valueInput = valueInput;
        }
        
        return container;
    }
    
    /**
     * Show warning when user replaces var() with fixed value
     */
    function showVarReplacementWarning(property, newValue) {
        showToast(QSPanelWords.t('preview.varReplacementWarning'), 'warning', 5000);
    }
    
    /**
     * Show dropdown with available CSS variables
     */
    function showVarDropdown(property, input, anchorEl) {
        closeVarDropdown();
        
        const themeVariables = getThemeVariables();
        const allVariables = Object.keys(themeVariables);
        if (allVariables.length === 0) {
            showToast(QSPanelWords.t('preview.noVariablesAvailable'), 'info');
            return;
        }
        
        // Filter variables based on property type
        const isFontProperty = property.startsWith('font') || property === 'line-height' || property === 'letter-spacing';
        const isColorProperty = colorProperties.some(p => property.includes(p));
        const isSizeProperty = ['width', 'height', 'margin', 'padding', 'gap', 'border-radius', 'top', 'left', 'right', 'bottom'].some(p => property.includes(p));
        
        let variables = allVariables;
        let filterHint = '';
        
        if (isFontProperty) {
            const fontVars = allVariables.filter(v => v.includes('font') || v.includes('text') || v.includes('line') || v.includes('letter'));
            const otherVars = allVariables.filter(v => !fontVars.includes(v));
            variables = [...fontVars, ...otherVars];
            filterHint = fontVars.length > 0 ? ' ' + QSPanelWords.count('preview.varFilterFontCount', fontVars.length) : '';
        } else if (isColorProperty) {
            const colorVars = allVariables.filter(v => v.includes('color') || v.includes('bg') || v.includes('border') || v.includes('text'));
            const otherVars = allVariables.filter(v => !colorVars.includes(v));
            variables = [...colorVars, ...otherVars];
            filterHint = colorVars.length > 0 ? ' ' + QSPanelWords.count('preview.varFilterColorCount', colorVars.length) : '';
        } else if (isSizeProperty) {
            const sizeVars = allVariables.filter(v => v.includes('spacing') || v.includes('gap') || v.includes('size') || v.includes('radius') || v.includes('width') || v.includes('height'));
            const otherVars = allVariables.filter(v => !sizeVars.includes(v));
            variables = [...sizeVars, ...otherVars];
            filterHint = sizeVars.length > 0 ? ' ' + QSPanelWords.count('preview.varFilterSizeCount', sizeVars.length) : '';
        }
        
        // Create dropdown
        const dropdown = document.createElement('div');
        dropdown.className = 'preview-var-dropdown';
        dropdown.id = 'var-dropdown';
        
        const searchInput = document.createElement('input');
        searchInput.type = 'text';
        searchInput.className = 'preview-var-dropdown__search';
        searchInput.placeholder = QSPanelWords.t('common.search') + filterHint;
        dropdown.appendChild(searchInput);
        
        const list = document.createElement('div');
        list.className = 'preview-var-dropdown__list';
        
        const renderItems = (filter = '') => {
            list.replaceChildren();
            const filterLower = filter.toLowerCase();
            
            for (const varName of variables) {
                if (filterLower && !varName.toLowerCase().includes(filterLower)) continue;
                
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'preview-var-dropdown__item';
                
                const nameSpan = document.createElement('span');
                nameSpan.className = 'preview-var-dropdown__item-name';
                nameSpan.textContent = varName;
                item.appendChild(nameSpan);
                
                const valueSpan = document.createElement('span');
                valueSpan.className = 'preview-var-dropdown__item-value';
                const varValue = themeVariables[varName] || '';
                valueSpan.textContent = varValue.length > 20 ? varValue.substring(0, 20) + '...' : varValue;
                if (isColorValue(varValue)) {
                    valueSpan.style.setProperty('--preview-color', varValue);
                    valueSpan.classList.add('preview-var-dropdown__item-value--color');
                }
                item.appendChild(valueSpan);
                
                item.addEventListener('click', () => {
                    input.value = `var(${varName})`;
                    const currentProp = input.closest('.preview-style-property')?.dataset.property || property;
                    const isNew = input.closest('.preview-style-property')?.classList.contains('preview-style-property--new');
                    updatePropertyValue(currentProp, input.value, isNew);
                    applyLivePreview();
                    closeVarDropdown();
                });
                
                list.appendChild(item);
            }
            
            if (list.children.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'preview-var-dropdown__empty';
                empty.textContent = QSPanelWords.t('common.noResults');
                list.appendChild(empty);
            }
        };
        
        renderItems();
        dropdown.appendChild(list);
        
        searchInput.addEventListener('input', (e) => {
            renderItems(e.target.value);
        });
        
        const rect = anchorEl.getBoundingClientRect();
        dropdown.style.position = 'fixed';
        dropdown.style.top = (rect.bottom + 4) + 'px';
        dropdown.style.left = (rect.left - 200 + rect.width) + 'px';
        
        document.body.appendChild(dropdown);
        searchInput.focus();
        
        setTimeout(() => {
            document.addEventListener('click', closeVarDropdownOnOutsideClick);
        }, 10);
    }
    
    function closeVarDropdown() {
        const dropdown = document.getElementById('var-dropdown');
        if (dropdown) dropdown.remove();
        document.removeEventListener('click', closeVarDropdownOnOutsideClick);
    }
    
    function closeVarDropdownOnOutsideClick(e) {
        const dropdown = document.getElementById('var-dropdown');
        if (dropdown && !dropdown.contains(e.target)) {
            closeVarDropdown();
        }
    }
    
    /**
     * Update a property value
     */
    function updatePropertyValue(property, value, isNew) {
        if (isNew) {
            const prop = newProperties.find(p => p.property === property);
            if (prop) prop.value = value;
        } else {
            currentStyles[property] = value;
        }
        
        const row = styleEditorProperties?.querySelector(`[data-property="${property}"]`);
        if (row && !isNew) {
            row.classList.toggle('preview-style-property--modified', originalStyles[property] !== value);
        }
        
        applyLivePreviewDebounced();
    }
    
    /**
     * Delete a property
     */
    function deleteProperty(property, isNew) {
        if (isNew) {
            newProperties = newProperties.filter(p => p.property !== property);
        } else {
            delete currentStyles[property];
            if (originalStyles.hasOwnProperty(property) && !deletedProperties.includes(property)) {
                deletedProperties.push(property);
            }
        }
        
        const row = styleEditorProperties?.querySelector(`[data-property="${property}"]`);
        if (row) row.remove();
        
        if (Object.keys(currentStyles).length === 0 && newProperties.length === 0) {
            showStyleEditorState('empty');
        }
        
        applyLivePreview();
    }
    
    /**
     * Add a new property
     */
    function addNewProperty() {
        const property = '';
        const uniqueProp = getUniquePropertyName(property);
        newProperties.push({ property: uniqueProp, value: '' });
        
        renderPropertyRow(uniqueProp, '', false, true);
        showStyleEditorState('properties');
        
        const row = styleEditorProperties?.querySelector(`[data-property="${uniqueProp}"]`);
        const nameInput = row?.querySelector('.preview-style-property__name-input');
        if (nameInput) {
            nameInput.focus();
            nameInput.select();
        }
        
        applyLivePreview();
    }
    
    /**
     * Get a unique property name
     */
    function getUniquePropertyName(baseName) {
        let name = baseName;
        let counter = 1;
        while (currentStyles[name] || newProperties.some(p => p.property === name)) {
            name = `${baseName}-${counter++}`;
        }
        return name;
    }
    
    /**
     * Open color picker for a property
     */
    function openColorPickerForProperty(property, currentColor, swatchEl) {
        if (typeof QSColorPicker === 'undefined') return;
        
        const row = swatchEl.closest('.preview-style-property');
        const input = row?.querySelector('.preview-style-property__input');
        if (!input) return;
        
        if (activeColorPicker) {
            activeColorPicker.destroy();
            activeColorPicker = null;
        }
        if (activeColorPickerInput?.parentNode) {
            activeColorPickerInput.remove();
        }
        
        const fullValue = input.value;
        const extracted = extractColorFromValue(fullValue);
        let colorToEdit = currentColor;
        let isCompound = false;
        let prefix = '', suffix = '';
        
        if (extracted && extracted.color !== fullValue) {
            colorToEdit = extracted.color;
            prefix = extracted.prefix;
            suffix = extracted.suffix;
            isCompound = true;
        }
        
        const tempInput = document.createElement('input');
        tempInput.type = 'text';
        tempInput.value = colorToEdit;
        tempInput.style.cssText = 'position:absolute;opacity:0;pointer-events:none;width:1px;height:1px;';
        swatchEl.parentNode.appendChild(tempInput);
        activeColorPickerInput = tempInput;
        
        const themeVariables = getThemeVariables();
        const colorVariables = {};
        for (const [name, value] of Object.entries(themeVariables)) {
            if (name.includes('color') || name.includes('bg') || name.includes('text')) {
                colorVariables[name] = value;
            }
        }
        
        const picker = new QSColorPicker(tempInput, {
            position: 'auto',
            cssVariables: Object.keys(colorVariables).length > 0 ? colorVariables : null,
            onChange: (color) => {
                let swatchColor = color;
                if (color.startsWith('var(')) {
                    const varName = color.match(/var\(([^)]+)\)/)?.[1];
                    if (varName && colorVariables[varName]) {
                        swatchColor = colorVariables[varName];
                    }
                }
                swatchEl.style.background = swatchColor;
                
                let newValue;
                if (isCompound) {
                    newValue = rebuildValueWithColor(prefix, color, suffix);
                } else {
                    newValue = color;
                }
                input.value = newValue;
                updatePropertyValue(property, newValue, row?.classList.contains('preview-style-property--new'));
                applyLivePreview();
            }
        });
        
        activeColorPicker = picker;
        
        // Hide the swatch wrapper created by QSColorPicker (we already have our own swatch button)
        const cpWrapper = tempInput.parentNode;
        if (cpWrapper?.classList.contains('qs-cp-input-wrap')) {
            cpWrapper.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden;';
        }
        
        tempInput.click();
    }
    
    function applyLivePreviewDebounced() {
        clearTimeout(livePreviewTimeout);
        livePreviewTimeout = setTimeout(applyLivePreview, 150);
    }
    
    /**
     * Preview the rule in the page as the form holds it, until it is saved or the editor closes
     */
    function applyLivePreview() {
        if (!editingSelector) return;
        
        const allStyles = { ...currentStyles };
        for (const prop of newProperties) {
            if (prop.property && prop.value) {
                allStyles[prop.property] = prop.value;
            }
        }
            
        const cssRules = Object.entries(allStyles)
            .map(([prop, val]) => `${prop}: ${val} !important`);
            
        for (const deletedProp of deletedProperties) {
            cssRules.push(`${deletedProp}: unset !important`);
        }
            
        // A rule inside @media is previewed inside it: the page shows the change only where
        // the saved rule will apply
        const rule = `${editingSelector} { ${cssRules.join('; ')} }`;
        EditorBridge.live('rule', editingMediaQuery ? `@media ${editingMediaQuery} { ${rule} }` : rule);
    }
    
    /**
     * Reset styles to original values
     */
    function resetStyleEditor() {
        currentStyles = { ...originalStyles };
        newProperties = [];
        deletedProperties = [];
        
        if (Object.keys(originalStyles).length === 0) {
            showStyleEditorState('empty');
        } else {
            renderStyleProperties();
        }
        
        applyLivePreview();
        showToast(QSPanelWords.t('preview.stylesReset'), 'info');
    }
    
    /**
     * Save styles via API
     */
    async function saveStyleEditor() {
        if (!editingSelector) return;
        
        const allStyles = { ...currentStyles };
        for (const prop of newProperties) {
            if (prop.property && prop.value) {
                allStyles[prop.property] = prop.value;
            }
        }
        
        const stylesString = Object.entries(allStyles)
            .map(([prop, val]) => `${prop}: ${val}`)
            .join(';\n    ');
        
        const requestBody = {
            selector: editingSelector,
            styles: stylesString
        };
        if (editingMediaQuery) {
            requestBody.mediaQuery = editingMediaQuery;
        }
        
        if (deletedProperties.length > 0) {
            requestBody.removeProperties = deletedProperties;
        }
        
        try {
            const response = await QuickSiteAdmin.apiRequest('setStyleRule', 'PATCH', requestBody);

            const result = response.data || {};
            
            if (response.ok) {
                originalStyles = { ...allStyles };
                currentStyles = { ...allStyles };
                newProperties = [];
                deletedProperties = [];
                
                renderStyleProperties();
                
                // The preview goes, then the page fetches its stylesheet again, without a full page reload
                EditorBridge.live('rule', '');
                PreviewState.hotReloadCss();
                
                showToast(QSPanelWords.t('preview.stylesSaved'), 'success');
            } else {
                showToast(result.message || QSPanelWords.t('common.saveFailed'), 'error');
            }
        } catch (error) {
            console.error('Failed to save styles:', error);
            showToast(QSPanelWords.t('common.saveFailed'), 'error');
        }
    }
    
    /**
     * Initialize Style Editor event listeners
     */
    function initStyleEditor() {
        if (styleEditorBack) {
            styleEditorBack.addEventListener('click', closeStyleEditor);
        }
        
        if (styleEditorLabel) {
            styleEditorLabel.style.cursor = 'pointer';
            styleEditorLabel.addEventListener('click', closeStyleEditor);
        }
        
        if (styleEditorAddBtn) {
            styleEditorAddBtn.addEventListener('click', addNewProperty);
        }
        if (styleEditorAddFirst) {
            styleEditorAddFirst.addEventListener('click', addNewProperty);
        }
        
        if (styleEditorReset) {
            styleEditorReset.addEventListener('click', resetStyleEditor);
        }
        
        if (styleEditorSave) {
            styleEditorSave.addEventListener('click', saveStyleEditor);
        }
        
        // Escape key to close style editor, while it is on screen: under another tab or tool the key is not for it
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && styleEditorVisible && styleEditor?.getClientRects().length) {
                const activeEl = document.activeElement;
                const isInInput = activeEl && (activeEl.tagName === 'INPUT' || activeEl.tagName === 'TEXTAREA');
                if (!isInInput) {
                    e.preventDefault();
                    closeStyleEditor();
                }
            }
        });
    }
    
    // Initialize on load
    initStyleEditor();
    
    // ==================== Public API ====================
    
    window.PreviewStyleEditor = {
        open: openStyleEditor,
        close: closeStyleEditor,
        isVisible: () => styleEditorVisible,
        /** Whether the Selectors tab is the one shown: the editor is drawn with it alone. */
        setTabShown: (shown) => { selectorsTabShown = shown; showWithTab(); },
        
        // Callbacks for integration
        setShowToast: (fn) => { showToastFn = fn; },
        setGetThemeVariables: (fn) => { getThemeVariablesFn = fn; },
        setGetPropertyTypes: (fn) => { getPropertyTypesFn = fn; },
        setCurrentSelectedSelector: (selector) => { currentSelectedSelector = selector; }
    };
    
    console.log('[PreviewStyleEditor] Module loaded');
    
})();
