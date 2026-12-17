/**
 * Preview Selector Browser Module
 * Handles the Selectors tab in Style mode
 * 
 * Dependencies:
 * - QSPanelWords (the panel's words)
 * - PreviewState global (from preview-state.js)
 */
(function() {
    'use strict';

    // ==================== Module State ====================
    
    let selectorsLoaded = false;
    // Whether the Selectors list is drawn from that data. The Interactions tool and Motion's
    // apply-keyframe picker load the data without drawing it, and the Style tool opens the tab's
    // load only while isLoaded() is false: so isLoaded() answers this.
    let selectorsShown = false;
    // Set by the qs:editor:structure-changed listener (bottom of file).
    // Producers: preview.js broadcastStructureChanged() after each
    // addNode / editNode / deleteNode / duplicateNode / addComponentToNode
    // / addComplexElement / insertSnippet success. Cleared the next time
    // getCategorizedSelectors runs after re-scanning the iframe DOM.
    let selectorsStale = false;
    let allSelectors = [];
    let categorizedSelectors = {
        tags: [],
        classes: [],
        ids: [],
        attributes: [],
        media: {}
    };
    let currentSelectedSelector = null;
    let hoveredSelector = null;
    let editingSelectorCount = 0;
    let elementFilterActive = false;
    let elementFilterInfo = null;
    
    // DOM element references
    let selectorsLoading = null;
    let selectorsGroups = null;
    let selectorCount = null;
    let selectorSearchInput = null;
    let selectorSearchClear = null;
    let selectorSelected = null;
    let selectorSelectedValue = null;
    let selectorSelectedMedia = null;
    let selectorSelectedClear = null;
    let selectorMatches = null;
    let selectorEditBtn = null;
    let selectorAnimateBtn = null;
    let selectorCopyFromBtn = null;
    let selectorCopyPicker = null;
    let selectorCopyPickerClose = null;
    let selectorCopySearch = null;
    let selectorCopyList = null;
    let selectorTagsList = null;
    let selectorTagsCount = null;
    let selectorClassesList = null;
    let selectorClassesCount = null;
    let selectorIdsList = null;
    let selectorIdsCount = null;
    let selectorAttributesList = null;
    let selectorAttributesCount = null;
    let selectorMediaList = null;
    let selectorMediaCount = null;
    
    // Shared references (management calls go through QuickSiteAdmin.apiRequest)
    let iframe = null;
    
    // Callback references
    let onOpenStyleEditor = null;
    let onOpenTransitionEditor = null;
    let onCopyStyleFrom = null;

    // ==================== Utility Functions ====================
    
    function sendToIframe(action, data) {
        // Delegate to PreviewState canonical sender (uses its own iframe ref).
        if (window.PreviewState && PreviewState.sendToIframe) {
            PreviewState.sendToIframe(action, data);
            return;
        }
        // Fallback for very early calls before PreviewState.init().
        if (iframe && iframe.contentWindow) {
            iframe.contentWindow.postMessage({ source: 'quicksite-admin', action, ...data }, window.location.origin);
        }
    }

    // ==================== Initialization ====================
    
    function init() {
        // Get DOM references
        selectorsLoading = document.getElementById('selectors-loading');
        selectorsGroups = document.getElementById('selectors-groups');
        selectorCount = document.getElementById('selector-count');
        selectorSearchInput = document.getElementById('selector-search-input');
        selectorSearchClear = document.getElementById('selector-search-clear');
        selectorSelected = document.getElementById('selector-selected');
        selectorSelectedValue = document.getElementById('selector-selected-value');
        selectorSelectedMedia = document.getElementById('selector-selected-media');
        selectorSelectedClear = document.getElementById('selector-selected-clear');
        selectorMatches = document.getElementById('selector-matches');
        selectorEditBtn = document.getElementById('selector-edit-btn');
        selectorAnimateBtn = document.getElementById('selector-animate-btn');
        selectorCopyFromBtn = document.getElementById('selector-copy-from-btn');
        selectorCopyPicker = document.getElementById('selector-copy-picker');
        selectorCopyPickerClose = document.getElementById('selector-copy-picker-close');
        selectorCopySearch = document.getElementById('selector-copy-search');
        selectorCopyList = document.getElementById('selector-copy-list');
        selectorTagsList = document.getElementById('selectors-tags-list');
        selectorTagsCount = document.getElementById('selectors-tags-count');
        selectorClassesList = document.getElementById('selectors-classes-list');
        selectorClassesCount = document.getElementById('selectors-classes-count');
        selectorIdsList = document.getElementById('selectors-ids-list');
        selectorIdsCount = document.getElementById('selectors-ids-count');
        selectorAttributesList = document.getElementById('selectors-attributes-list');
        selectorAttributesCount = document.getElementById('selectors-attributes-count');
        selectorMediaList = document.getElementById('selectors-media-list');
        selectorMediaCount = document.getElementById('selectors-media-count');
        
        iframe = document.getElementById('preview-iframe');
        
        // Initialize event handlers
        initSelectorBrowser();
    }

    // ==================== Load Selectors ====================
    
    /**
     * Load CSS selectors data from API (data only, no UI)
     * Used by both Style mode and JS mode picker
     */
    async function loadSelectorsData() {
        if (selectorsLoaded) return true;
        
        try {
            const response = await QuickSiteAdmin.apiRequest('listStyleRules');
            const data = response.data || {};
            
            if (data.status === 200 && data.data?.selectors) {
                allSelectors = data.data.selectors;
                selectorsLoaded = true;
                
                // Categorize CSS selectors from stylesheet
                categorizeSelectors(data.data);
                
                // Merge with DOM-present tags/classes/IDs from the iframe
                mergeWithDomSelectors();
                
                return true;
            }
        } catch (error) {
            console.error('Error loading selectors data:', error);
        }
        return false;
    }
    
    /**
     * Load all CSS selectors from the API (with UI updates for Style panel)
     */
    async function loadStyleSelectors() {
        if (!selectorsLoading || !selectorsGroups) {
            // No UI elements - just load data
            await loadSelectorsData();
            return;
        }
        
        // Show loading state
        selectorsLoading.style.display = '';
        selectorsGroups.style.display = 'none';
        
        const success = await loadSelectorsData();
        
        if (success) {
            // Populate the UI
            populateSelectorBrowser();
            
            // Show content, hide loading
            selectorsLoading.style.display = 'none';
            selectorsGroups.style.display = '';
            selectorsShown = true;
        } else {
            selectorsLoading.replaceChildren(
                _renderLoadErrorIcon(),
                ' ',
                QSDom.el('span', { style: 'color: #ef4444;', text: QSPanelWords.t('preview.selectorsLoadError') })
            );
        }
    }

    /** The red alert icon a failed load shows beside its message. */
    function _renderLoadErrorIcon() {
        const icon = QSDom.iconEl(QuickSiteUtils.ICON_PATHS.alertCircle, 24);
        icon.setAttribute('style', 'color: #ef4444;');
        return icon;
    }

    // ==================== Categorize Selectors ====================
    
    /**
     * Categorize selectors by type
     */
    function categorizeSelectors(data) {
        categorizedSelectors = { tags: [], classes: [], ids: [], attributes: [], media: {} };
        
        // Process global selectors
        const globalSelectors = data.grouped?.global || [];
        globalSelectors.forEach(selector => {
            categorizeSelector(selector, null);
        });
        
        // Process media query selectors: each rule kept as the other groups keep theirs, with
        // its media query
        const mediaSelectors = data.grouped?.media || {};
        for (const [mediaQuery, selectors] of Object.entries(mediaSelectors)) {
            categorizedSelectors.media[mediaQuery] = [];
            selectors.forEach(selector => {
                categorizedSelectors.media[mediaQuery].push({ selector, mediaQuery, hasRules: true });
            });
        }
    }
    
    /**
     * Categorize a single selector
     */
    function categorizeSelector(selector, mediaQuery) {
        // Skip :root and complex compound selectors for simplicity
        if (selector === ':root') return;
        
        // Extract the primary selector part (before any combinator or pseudo)
        const primarySelector = selector.split(/[\s>+~:]/)[0];
        
        if (primarySelector.startsWith('.')) {
            categorizedSelectors.classes.push({ selector, mediaQuery, hasRules: true });
        } else if (primarySelector.startsWith('#')) {
            categorizedSelectors.ids.push({ selector, mediaQuery, hasRules: true });
        } else if (primarySelector.startsWith('[')) {
            categorizedSelectors.attributes.push({ selector, mediaQuery, hasRules: true });
        } else if (/^[a-zA-Z]/.test(primarySelector)) {
            // Starts with a letter = tag selector
            categorizedSelectors.tags.push({ selector, mediaQuery, hasRules: true });
        } else {
            // Other (like * or complex selectors) - put in tags for now
            categorizedSelectors.tags.push({ selector, mediaQuery, hasRules: true });
        }
    }

    // ==================== DOM Selector Merging ====================

    /**
     * Scan the iframe DOM for tag names and class names not already in the
     * CSS selectors list, then merge them in. This gives a complete picture
     * of all targetable selectors on the current page.
     */
    function mergeWithDomSelectors() {
        let iframeDoc;
        try {
            iframeDoc = iframe?.contentDocument || iframe?.contentWindow?.document;
        } catch (e) {
            console.warn('[SelectorBrowser] Cannot access iframe document for DOM scan:', e);
            return;
        }
        if (!iframeDoc) return;

        // Strip previously-merged DOM-only entries (hasRules: false) so
        // ids/classes/tags removed from the iframe disappear from the
        // cache too. CSS-backed entries (hasRules: true) survive — those
        // are owned by loadSelectorsData (CSS fetch), not this scan.
        categorizedSelectors.tags = categorizedSelectors.tags.filter(function(t) { return t.hasRules; });
        categorizedSelectors.classes = categorizedSelectors.classes.filter(function(c) { return c.hasRules; });
        categorizedSelectors.ids = categorizedSelectors.ids.filter(function(i) { return i.hasRules; });

        // Collect existing CSS selector names for fast lookup
        const existingTags = new Set(categorizedSelectors.tags.map(t => t.selector.toLowerCase()));
        const existingClasses = new Set(categorizedSelectors.classes.map(c => c.selector));
        const existingIds = new Set(categorizedSelectors.ids.map(i => i.selector));

        // Scan all elements in the iframe body
        const allElements = iframeDoc.body?.querySelectorAll('*') || [];
        const domTags = new Set();
        const domClasses = new Set();
        const domIds = new Set();

        allElements.forEach(function(el) {
            // Skip QuickSite overlay elements
            if (el.closest('#qs-overlay-root') || el.id === 'qs-overlay-root') return;
            if (el.closest('#qs-live-preview-style')) return;

            // A script or a style is never the page's own (both are blocked tags): the
            // editor's own, whose ids and classes are no selector to offer
            const tag = el.tagName.toLowerCase();
            if (tag === 'script' || tag === 'style') return;

            // Collect tag name
            if (tag !== 'link' && tag !== 'meta') {
                domTags.add(tag);
            }

            // Collect classes (skip qs- internal classes)
            el.classList.forEach(function(cls) {
                if (!cls.startsWith('qs-')) {
                    domClasses.add(cls);
                }
            });

            // Collect IDs (skip qs- internal IDs)
            if (el.id && !el.id.startsWith('qs-') && !el.id.startsWith('qs_')) {
                domIds.add(el.id);
            }
        });

        // Merge tags that are in DOM but not yet in CSS selectors
        domTags.forEach(function(tag) {
            if (!existingTags.has(tag)) {
                categorizedSelectors.tags.push({ selector: tag, mediaQuery: null, hasRules: false });
            }
        });

        // Merge classes
        domClasses.forEach(function(cls) {
            const classSelector = '.' + cls;
            if (!existingClasses.has(classSelector)) {
                categorizedSelectors.classes.push({ selector: classSelector, mediaQuery: null, hasRules: false });
            }
        });

        // Merge IDs
        domIds.forEach(function(id) {
            const idSelector = '#' + id;
            if (!existingIds.has(idSelector)) {
                categorizedSelectors.ids.push({ selector: idSelector, mediaQuery: null, hasRules: false });
            }
        });

        // Sort: CSS selectors (hasRules) first, then DOM-only, alphabetically within each group
        const sortFn = function(a, b) {
            if (a.hasRules !== b.hasRules) return a.hasRules ? -1 : 1;
            return a.selector.localeCompare(b.selector);
        };
        categorizedSelectors.tags.sort(sortFn);
        categorizedSelectors.classes.sort(sortFn);
        categorizedSelectors.ids.sort(sortFn);
    }

    // ==================== Populate UI ====================
    
    /**
     * Populate the selector browser UI
     */
    function populateSelectorBrowser() {
        // Clear existing items
        if (selectorTagsList) selectorTagsList.replaceChildren();
        if (selectorClassesList) selectorClassesList.replaceChildren();
        if (selectorIdsList) selectorIdsList.replaceChildren();
        if (selectorAttributesList) selectorAttributesList.replaceChildren();
        if (selectorMediaList) selectorMediaList.replaceChildren();
        
        // Populate Tags
        categorizedSelectors.tags.forEach(item => {
            const chip = createSelectorChip(item.selector, 'tag', null, item.hasRules);
            selectorTagsList?.appendChild(chip);
        });
        
        // Populate Classes
        categorizedSelectors.classes.forEach(item => {
            const chip = createSelectorChip(item.selector, 'class', null, item.hasRules);
            selectorClassesList?.appendChild(chip);
        });
        
        // Populate IDs
        categorizedSelectors.ids.forEach(item => {
            const chip = createSelectorChip(item.selector, 'id', null, item.hasRules);
            selectorIdsList?.appendChild(chip);
        });
        
        // Populate Attributes
        categorizedSelectors.attributes.forEach(item => {
            const chip = createSelectorChip(item.selector, 'attribute', null, item.hasRules !== false);
            selectorAttributesList?.appendChild(chip);
        });
        
        // Populate Media Queries
        for (const [mediaQuery, selectors] of Object.entries(categorizedSelectors.media)) {
            const mediaGroup = document.createElement('div');
            mediaGroup.className = 'preview-selectors-media-group';
            
            const mediaTitle = document.createElement('div');
            mediaTitle.className = 'preview-selectors-media-group__title';
            mediaTitle.textContent = `@media ${mediaQuery}`;
            mediaGroup.appendChild(mediaTitle);
            
            const mediaChips = document.createElement('div');
            mediaChips.className = 'preview-selectors-group__list';
            mediaChips.style.paddingLeft = '0';
            
            selectors.forEach(item => {
                const chip = createSelectorChip(item.selector, 'media', mediaQuery, item.hasRules);
                mediaChips.appendChild(chip);
            });
            
            mediaGroup.appendChild(mediaChips);
            selectorMediaList?.appendChild(mediaGroup);
        }
        
        // Update counts
        updateSelectorCounts();
        
        // Update total count
        const totalCount = categorizedSelectors.tags.length + 
                          categorizedSelectors.classes.length + 
                          categorizedSelectors.ids.length + 
                          categorizedSelectors.attributes.length +
                          Object.values(categorizedSelectors.media).flat().length;
        if (selectorCount) selectorCount.textContent = QSPanelWords.number(totalCount);
        
        // Hide empty groups
        hideEmptyGroups();
    }
    
    /**
     * Create a selector chip element
     * @param {string} selector - CSS selector
     * @param {string} type - tag|class|id|attribute|media
     * @param {string|null} mediaQuery - media query string if applicable
     * @param {boolean} hasRules - whether the selector has existing CSS rules
     */
    function createSelectorChip(selector, type, mediaQuery, hasRules) {
        if (hasRules === undefined) hasRules = true;
        
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.className = `preview-selector-item preview-selector-item--${type}`;
        if (!hasRules) {
            chip.classList.add('preview-selector-item--dom-only');
        }
        chip.textContent = selector;
        chip.title = selector + (mediaQuery ? ` (${mediaQuery})` : '') + (hasRules ? '' : ' — ' + QSPanelWords.t('preview.selectorNoRulesYet'));
        chip.dataset.selector = selector;
        chip.dataset.hasRules = hasRules ? '1' : '0';
        if (mediaQuery) chip.dataset.media = mediaQuery;
        
        // Hover: highlight elements in iframe
        chip.addEventListener('mouseenter', () => {
            hoveredSelector = selector;
            sendToIframe('highlightBySelector', { selector });
        });
        
        chip.addEventListener('mouseleave', () => {
            if (hoveredSelector === selector) {
                hoveredSelector = null;
                sendToIframe('clearSelectorHighlight', {});
            }
        });
        
        // Click: select this selector
        chip.addEventListener('click', () => {
            selectSelector(selector, mediaQuery, hasRules);
        });
        
        return chip;
    }
    
    /**
     * Update selector counts in group headers
     */
    function updateSelectorCounts() {
        if (selectorTagsCount) selectorTagsCount.textContent = QSPanelWords.number(categorizedSelectors.tags.length);
        if (selectorClassesCount) selectorClassesCount.textContent = QSPanelWords.number(categorizedSelectors.classes.length);
        if (selectorIdsCount) selectorIdsCount.textContent = QSPanelWords.number(categorizedSelectors.ids.length);
        if (selectorAttributesCount) selectorAttributesCount.textContent = QSPanelWords.number(categorizedSelectors.attributes.length);
        if (selectorMediaCount) {
            const mediaCount = Object.values(categorizedSelectors.media).flat().length;
            selectorMediaCount.textContent = QSPanelWords.number(mediaCount);
        }
    }
    
    /**
     * Hide empty selector groups
     */
    function hideEmptyGroups() {
        const groups = selectorsGroups?.querySelectorAll('.preview-selectors-group');
        groups?.forEach(group => {
            const groupName = group.dataset.group;
            let isEmpty = false;
            
            if (groupName === 'tags') isEmpty = categorizedSelectors.tags.length === 0;
            else if (groupName === 'classes') isEmpty = categorizedSelectors.classes.length === 0;
            else if (groupName === 'ids') isEmpty = categorizedSelectors.ids.length === 0;
            else if (groupName === 'attributes') isEmpty = categorizedSelectors.attributes.length === 0;
            else if (groupName === 'media') isEmpty = Object.keys(categorizedSelectors.media).length === 0;
            
            group.style.display = isEmpty ? 'none' : '';
        });
    }

    // ==================== Selection ====================
    
    /**
     * Select a selector and show its info
     */
    function selectSelector(selector, mediaQuery = null, hasRules = true) {
        currentSelectedSelector = { selector, mediaQuery, hasRules };
        
        // Update UI: the selector, and the media query of a rule inside @media
        if (selectorSelectedValue) selectorSelectedValue.textContent = selector;
        if (selectorSelectedMedia) {
            selectorSelectedMedia.textContent = mediaQuery ? '@media ' + mediaQuery : '';
            selectorSelectedMedia.hidden = !mediaQuery;
        }
        if (selectorSelected) selectorSelected.style.display = '';
        
        // Clear previous active states
        selectorsGroups?.querySelectorAll('.preview-selector-item--active').forEach(el => {
            el.classList.remove('preview-selector-item--active');
        });
        
        // Mark the clicked rule's chip as active: this selector, inside this @media or outside any
        const activeChip = findRuleChip(selector, mediaQuery);
        if (activeChip) activeChip.classList.add('preview-selector-item--active');
        
        // Highlight and count matching elements in iframe
        sendToIframe('selectBySelector', { selector });
        
        // Count matches
        countSelectorMatches(selector);
    }
    
    /**
     * The chip of one rule: its selector, inside @media <mediaQuery>, or outside any when null.
     */
    function findRuleChip(selector, mediaQuery) {
        const bySelector = `.preview-selector-item[data-selector="${CSS.escape(selector)}"]`;
        return selectorsGroups?.querySelector(mediaQuery
            ? `${bySelector}[data-media="${CSS.escape(mediaQuery)}"]`
            : `${bySelector}:not([data-media])`) || null;
    }

    /**
     * Clear selector selection
     */
    function clearSelectorSelection() {
        currentSelectedSelector = null;
        if (selectorSelected) selectorSelected.style.display = 'none';
        
        // Clear active states
        selectorsGroups?.querySelectorAll('.preview-selector-item--active').forEach(el => {
            el.classList.remove('preview-selector-item--active');
        });
        
        // Clear highlight in iframe
        sendToIframe('clearSelectorHighlight', {});
    }
    
    /**
     * Count how many elements match the selector in the iframe
     */
    function countSelectorMatches(selector) {
        try {
            const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
            if (iframeDoc) {
                const matches = iframeDoc.querySelectorAll(selector);
                const count = matches.length;
                renderMatchCount(count);
                editingSelectorCount = count;
            }
        } catch (e) {
            console.warn('Could not count selector matches:', e);
            renderMatchCount(null);
            editingSelectorCount = 0;
        }
    }

    /**
     * "Affects 3 elements": one counted word, its number in bold. A count that could not be read shows "?" in the
     * word's other form. The word is asked with a mark in place of its number, then split around it, so the number
     * can be its own element wherever a language puts it.
     */
    function renderMatchCount(count) {
        if (!selectorMatches) return;
        const MARK = '\u0000';
        const word = count === null
            ? QSPanelWords.t('preview.affectsElementsCount.other', { count: MARK })
            : QSPanelWords.count('preview.affectsElementsCount', count, { count: MARK });
        const parts = word.split(MARK);
        selectorMatches.replaceChildren();
        parts.forEach((part, i) => {
            if (i > 0) {
                const strong = document.createElement('strong');
                strong.textContent = count === null ? '?' : QSPanelWords.number(count);
                selectorMatches.appendChild(strong);
            }
            if (part !== '') selectorMatches.appendChild(document.createTextNode(part));
        });
    }

    // ==================== Filtering ====================
    
    /**
     * Filter selectors based on search input
     */
    function filterSelectors(query) {
        // If element filter is active, combine with text search
        if (elementFilterActive && elementFilterInfo) {
            filterByElementAndSearch(query);
            return;
        }
        
        const searchLower = query.toLowerCase();
        
        selectorsGroups?.querySelectorAll('.preview-selector-item:not(.preview-selector-item--create)').forEach(chip => {
            const selector = chip.dataset.selector || '';
            const matches = selector.toLowerCase().includes(searchLower);
            chip.style.display = matches ? '' : 'none';
        });
        
        // Update visible counts
        updateVisibleSelectorCounts();
        
        // Show/hide clear button
        if (selectorSearchClear) {
            selectorSearchClear.style.display = query ? '' : 'none';
        }
        
        // Show/hide create chip
        updateCreateSelectorChip(query);
    }
    
    /**
     * Filter selectors by element context (tag + classes + id).
     * Shows only selectors that are relevant to the clicked element.
     * 
     * @param {Object} elementInfo - { tag, classList, id }
     */
    function filterByElement(elementInfo) {
        if (!elementInfo) return;
        
        elementFilterActive = true;
        elementFilterInfo = elementInfo;
        
        // Build a set of relevant selectors for this element
        const relevantSelectors = new Set();
        
        // The element's tag
        if (elementInfo.tag) {
            relevantSelectors.add(elementInfo.tag.toLowerCase());
        }
        
        // The element's classes
        if (elementInfo.classList && elementInfo.classList.length > 0) {
            elementInfo.classList.forEach(function(cls) {
                if (!cls.startsWith('qs-')) {
                    relevantSelectors.add('.' + cls);
                }
            });
        }
        
        // The element's ID
        if (elementInfo.id) {
            relevantSelectors.add('#' + elementInfo.id);
        }
        
        // Show filter bar
        showElementFilterBar(elementInfo);
        
        // Apply filter (combined with any existing search text)
        const searchQuery = selectorSearchInput?.value || '';
        filterByElementAndSearch(searchQuery);
    }
    
    /**
     * Apply both element filter and text search
     */
    function filterByElementAndSearch(searchQuery) {
        if (!elementFilterInfo) return;
        
        const searchLower = searchQuery.toLowerCase();
        
        // Build a set of relevant selectors for this element
        const relevantSelectors = new Set();
        if (elementFilterInfo.tag) {
            relevantSelectors.add(elementFilterInfo.tag.toLowerCase());
        }
        if (elementFilterInfo.classList) {
            elementFilterInfo.classList.forEach(function(cls) {
                if (!cls.startsWith('qs-')) {
                    relevantSelectors.add('.' + cls);
                }
            });
        }
        if (elementFilterInfo.id) {
            relevantSelectors.add('#' + elementFilterInfo.id);
        }
        
        selectorsGroups?.querySelectorAll('.preview-selector-item:not(.preview-selector-item--create)').forEach(chip => {
            const selector = chip.dataset.selector || '';
            
            // Must match element (tag, class, or id)
            const matchesElement = relevantSelectors.has(selector.toLowerCase());
            
            // Also must match text search if provided
            const matchesSearch = !searchQuery || selector.toLowerCase().includes(searchLower);
            
            chip.style.display = (matchesElement && matchesSearch) ? '' : 'none';
        });
        
        // Update visible counts
        updateVisibleSelectorCounts();
        
        // Show/hide search clear button
        if (selectorSearchClear) {
            selectorSearchClear.style.display = searchQuery ? '' : 'none';
        }
        
        // Show/hide create chip
        updateCreateSelectorChip(searchQuery);
    }
    
    /**
     * Show the element filter bar above the selectors list
     */
    function showElementFilterBar(elementInfo) {
        removeElementFilterBar();
        
        if (!selectorsGroups) return;
        
        const filterBar = document.createElement('div');
        filterBar.className = 'preview-selectors-filter-bar';
        filterBar.id = 'selectors-element-filter-bar';
        
        // Build display label (e.g. "div.hero-section")
        let label = elementInfo.tag || '';
        if (elementInfo.classList && elementInfo.classList.length > 0) {
            const visibleClasses = elementInfo.classList.filter(function(c) { return !c.startsWith('qs-'); });
            if (visibleClasses.length > 0) {
                label += '.' + visibleClasses.slice(0, 3).join('.');
                if (visibleClasses.length > 3) label += '...';
            }
        }
        if (elementInfo.id) {
            label = elementInfo.tag + '#' + elementInfo.id;
        }
        
        const labelSpan = document.createElement('span');
        labelSpan.className = 'preview-selectors-filter-bar__label';
        labelSpan.textContent = label;
        labelSpan.title = label;
        
        const prefix = document.createElement('span');
        prefix.textContent = QSPanelWords.t('preview.selectorsFilteringBy') + ' ';
        
        const clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'preview-selectors-filter-bar__clear';
        clearBtn.textContent = QSPanelWords.t('preview.selectorsShowAll');
        clearBtn.addEventListener('click', clearElementFilter);
        
        filterBar.appendChild(prefix);
        filterBar.appendChild(labelSpan);
        filterBar.appendChild(clearBtn);
        
        selectorsGroups.parentNode.insertBefore(filterBar, selectorsGroups);
    }
    
    /**
     * Remove the element filter bar
     */
    function removeElementFilterBar() {
        var existingBar = document.getElementById('selectors-element-filter-bar');
        if (existingBar) existingBar.remove();
    }
    
    /**
     * Clear the element filter and show all selectors again
     */
    function clearElementFilter() {
        elementFilterActive = false;
        elementFilterInfo = null;
        removeElementFilterBar();
        
        // Re-apply only the text search filter (or show all)
        const searchQuery = selectorSearchInput?.value || '';
        filterSelectors(searchQuery);
    }
    
    // ==================== Create Selector Chip ====================
    
    /**
     * Determine the normalized selector and target group for a search query.
     * @param {string} query - raw search input
     * @returns {{ selector: string, targetList: HTMLElement|null, type: string }|null}
     */
    function resolveCreateTarget(query) {
        const trimmed = query.trim();
        if (!trimmed) return null;
        
        if (trimmed.startsWith('#')) {
            return { selector: trimmed, targetList: selectorIdsList, type: 'id' };
        }
        if (trimmed.startsWith('.')) {
            return { selector: trimmed, targetList: selectorClassesList, type: 'class' };
        }
        if (trimmed.startsWith('[')) {
            return { selector: trimmed, targetList: selectorAttributesList, type: 'attribute' };
        }
        // Default: treat as class
        return { selector: '.' + trimmed, targetList: selectorClassesList, type: 'class' };
    }
    
    /**
     * Check if an exact selector already exists among all known selectors.
     */
    function selectorExists(selector) {
        const lower = selector.toLowerCase();
        for (const group of ['tags', 'classes', 'ids', 'attributes']) {
            for (const item of categorizedSelectors[group]) {
                if (item.selector.toLowerCase() === lower) return true;
            }
        }
        for (const items of Object.values(categorizedSelectors.media)) {
            for (const item of items) {
                const sel = typeof item === 'string' ? item : item.selector;
                if (sel && sel.toLowerCase() === lower) return true;
            }
        }
        return false;
    }
    
    /**
     * Show or hide the "Create selector" chip based on current search query.
     */
    function updateCreateSelectorChip(query) {
        // Remove any existing create chip
        selectorsGroups?.querySelectorAll('.preview-selector-item--create').forEach(el => el.remove());
        
        const target = resolveCreateTarget(query);
        if (!target) return;
        
        // Don't show if this selector already exists
        if (selectorExists(target.selector)) return;
        
        // Create the chip
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'preview-selector-item preview-selector-item--create preview-selector-item--' + target.type;
        
        // "+" icon
        const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        icon.setAttribute('viewBox', '0 0 24 24');
        icon.setAttribute('fill', 'none');
        icon.setAttribute('stroke', 'currentColor');
        icon.setAttribute('stroke-width', '2');
        const line1 = document.createElementNS('http://www.w3.org/2000/svg', 'line');
        line1.setAttribute('x1', '12'); line1.setAttribute('y1', '5');
        line1.setAttribute('x2', '12'); line1.setAttribute('y2', '19');
        const line2 = document.createElementNS('http://www.w3.org/2000/svg', 'line');
        line2.setAttribute('x1', '5'); line2.setAttribute('y1', '12');
        line2.setAttribute('x2', '19'); line2.setAttribute('y2', '12');
        icon.appendChild(line1);
        icon.appendChild(line2);
        
        const label = document.createElement('span');
        label.textContent = QSPanelWords.t('preview.createSelectorNamed', { selector: target.selector });
        
        chip.appendChild(icon);
        chip.appendChild(label);
        chip.title = label.textContent;
        chip.dataset.selector = target.selector;
        
        chip.addEventListener('click', () => {
            createNewSelector(target.selector);
        });
        
        // Insert at the top of the target group list
        if (target.targetList) {
            target.targetList.prepend(chip);
            // Make sure the parent group is visible
            const group = target.targetList.closest('.preview-selectors-group');
            if (group) group.style.display = '';
        }
    }
    
    /**
     * Create a new empty CSS rule via the API, add the chip, and auto-select it.
     */
    async function createNewSelector(selector) {
        try {
            const response = await QuickSiteAdmin.apiRequest('setStyleRule', 'PATCH', { selector: selector, styles: '/* empty */' });

            const result = response.data || {};
            
            if (!response.ok || result.status >= 400) {
                if (typeof showToast === 'function') {
                    showToast(QSPanelWords.t('preview.selectorCreateError'), 'error');
                }
                return;
            }
            
            // Add to categorized selectors
            const target = resolveCreateTarget(selector);
            if (target) {
                const entry = { selector: selector, mediaQuery: null, hasRules: true };
                if (target.type === 'class') categorizedSelectors.classes.push(entry);
                else if (target.type === 'id') categorizedSelectors.ids.push(entry);
                else if (target.type === 'attribute') categorizedSelectors.attributes.push(entry);
                else categorizedSelectors.tags.push(entry);
            }
            
            // Remove the create chip
            selectorsGroups?.querySelectorAll('.preview-selector-item--create').forEach(el => el.remove());
            
            // Add a real chip in the right list
            const type = target?.type || 'class';
            const listMap = { class: selectorClassesList, id: selectorIdsList, attribute: selectorAttributesList, tag: selectorTagsList };
            const listEl = listMap[type];
            if (listEl) {
                const chip = createSelectorChip(selector, type, null, true);
                listEl.prepend(chip);
            }
            
            // Update counts
            updateSelectorCounts();
            updateVisibleSelectorCounts();
            
            // Auto-select it and open editor
            selectSelector(selector, null);
            
            // Clear search
            if (selectorSearchInput) selectorSearchInput.value = '';
            filterSelectors('');
            
            if (typeof showToast === 'function') {
                showToast(QSPanelWords.t('preview.selectorCreated'), 'success');
            }
        } catch (error) {
            console.error('[SelectorBrowser] Create selector error:', error);
            if (typeof showToast === 'function') {
                showToast(QSPanelWords.t('preview.selectorCreateError'), 'error');
            }
        }
    }

    /**
     * Update counts based on visible selectors after filtering
     */
    function updateVisibleSelectorCounts() {
        const countVisibleIn = (listEl) => {
            return listEl?.querySelectorAll('.preview-selector-item:not([style*="display: none"]):not(.preview-selector-item--create)').length || 0;
        };
        
        if (selectorTagsCount) selectorTagsCount.textContent = QSPanelWords.number(countVisibleIn(selectorTagsList));
        if (selectorClassesCount) selectorClassesCount.textContent = QSPanelWords.number(countVisibleIn(selectorClassesList));
        if (selectorIdsCount) selectorIdsCount.textContent = QSPanelWords.number(countVisibleIn(selectorIdsList));
        if (selectorAttributesCount) selectorAttributesCount.textContent = QSPanelWords.number(countVisibleIn(selectorAttributesList));
        
        // Media - count all visible in media list
        if (selectorMediaCount) {
            selectorMediaCount.textContent = QSPanelWords.number(countVisibleIn(selectorMediaList));
        }
        
        // Update total
        const total = countVisibleIn(selectorTagsList) + 
                     countVisibleIn(selectorClassesList) + 
                     countVisibleIn(selectorIdsList) + 
                     countVisibleIn(selectorAttributesList) +
                     countVisibleIn(selectorMediaList);
        if (selectorCount) selectorCount.textContent = QSPanelWords.number(total);
    }

    // ==================== Event Handlers ====================
    
    /**
     * Initialize selector browser event handlers
     */
    function initSelectorBrowser() {
        // Search input
        if (selectorSearchInput) {
            selectorSearchInput.addEventListener('input', (e) => {
                filterSelectors(e.target.value);
            });
        }
        
        // Search clear button
        if (selectorSearchClear) {
            selectorSearchClear.addEventListener('click', () => {
                if (selectorSearchInput) selectorSearchInput.value = '';
                filterSelectors('');
            });
        }
        
        // Clear selection button
        if (selectorSelectedClear) {
            selectorSelectedClear.addEventListener('click', clearSelectorSelection);
        }
        
        // Edit styles button - calls callback
        if (selectorEditBtn) {
            selectorEditBtn.addEventListener('click', () => {
                if (currentSelectedSelector && onOpenStyleEditor) {
                    // Pass hasRules so the editor can skip the GET when we
                    // already know there's no existing style rule (avoids a
                    // noisy 404 from getStyleRule on unstyled selectors).
                    onOpenStyleEditor(
                        currentSelectedSelector.selector,
                        editingSelectorCount || 0,
                        null,
                        currentSelectedSelector.hasRules !== false,
                        currentSelectedSelector.mediaQuery || null
                    );
                }
            });
        }
        
        // Animate button - calls callback
        if (selectorAnimateBtn) {
            selectorAnimateBtn.addEventListener('click', () => {
                if (currentSelectedSelector && onOpenTransitionEditor) {
                    onOpenTransitionEditor(currentSelectedSelector.selector, currentSelectedSelector.mediaQuery || null);
                }
            });
        }
        
        // Copy From button - shows selector picker
        if (selectorCopyFromBtn) {
            selectorCopyFromBtn.addEventListener('click', () => {
                if (currentSelectedSelector) {
                    showCopyFromPicker();
                }
            });
        }
        
        // Copy From picker close
        if (selectorCopyPickerClose) {
            selectorCopyPickerClose.addEventListener('click', hideCopyFromPicker);
        }
        
        // Copy From search filter
        if (selectorCopySearch) {
            selectorCopySearch.addEventListener('input', (e) => {
                filterCopyFromList(e.target.value);
            });
        }
        
        // Group header collapse/expand
        selectorsGroups?.querySelectorAll('.preview-selectors-group__header').forEach(header => {
            header.addEventListener('click', () => {
                const isExpanded = header.classList.contains('preview-selectors-group__header--expanded');
                header.classList.toggle('preview-selectors-group__header--expanded');
                
                const list = header.nextElementSibling;
                if (list) {
                    list.style.display = isExpanded ? 'none' : '';
                }
            });
        });
    }

    // ==================== Copy From Selector Picker ====================
    
    function showCopyFromPicker() {
        if (!selectorCopyPicker || !selectorCopyList) return;
        
        // Build list of all rules but the selected one (the same selector in another @media, or
        // outside any, is another rule)
        const currentSel = currentSelectedSelector?.selector;
        const currentMedia = currentSelectedSelector?.mediaQuery || null;
        selectorCopyList.replaceChildren();
        
        const withRules = getSelectorsWithRules().filter(s => s.selector !== currentSel || s.mediaQuery !== currentMedia);
        
        if (withRules.length === 0) {
            selectorCopyList.replaceChildren(QSDom.el('div', {
                class: 'preview-selector-copy-picker__empty',
                text: QSPanelWords.t('preview.noSelectorsWithRules')
            }));
        } else {
            withRules.forEach(item => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'preview-selector-copy-picker__item';
                btn.dataset.selector = item.selector;
                btn.textContent = item.selector;
                if (item.mediaQuery) {
                    const mq = document.createElement('span');
                    mq.className = 'preview-selector-copy-picker__mq';
                    mq.textContent = '@' + item.mediaQuery;
                    btn.appendChild(mq);
                }
                btn.addEventListener('click', () => {
                    selectCopyFromSource(item.selector, item.mediaQuery);
                });
                selectorCopyList.appendChild(btn);
            });
        }
        
        if (selectorCopySearch) selectorCopySearch.value = '';
        selectorCopyPicker.style.display = '';
        selectorCopySearch?.focus();
    }
    
    function hideCopyFromPicker() {
        if (selectorCopyPicker) selectorCopyPicker.style.display = 'none';
    }
    
    function filterCopyFromList(query) {
        if (!selectorCopyList) return;
        const q = query.toLowerCase().trim();
        selectorCopyList.querySelectorAll('.preview-selector-copy-picker__item').forEach(btn => {
            const sel = (btn.dataset.selector || '').toLowerCase();
            btn.style.display = (!q || sel.includes(q)) ? '' : 'none';
        });
    }
    
    function getSelectorsWithRules() {
        const result = [];
        const cats = categorizedSelectors;
        for (const group of ['tags', 'classes', 'ids', 'attributes']) {
            for (const item of cats[group]) {
                if (item.hasRules) {
                    result.push({ selector: item.selector, mediaQuery: item.mediaQuery || null });
                }
            }
        }
        // Media selectors
        if (cats.media) {
            for (const [mq, items] of Object.entries(cats.media)) {
                for (const item of items) {
                    if (item.hasRules) {
                        result.push({ selector: item.selector, mediaQuery: mq });
                    }
                }
            }
        }
        return result;
    }
    
    async function selectCopyFromSource(sourceSelector, mediaQuery) {
        hideCopyFromPicker();
        
        if (!currentSelectedSelector || !onCopyStyleFrom) return;
        
        try {
            // Fetch the source rule's styles, inside its @media when it has one
            const response = await QuickSiteAdmin.apiRequest('getStyleRule', 'GET', null,
                QuickSiteAdmin.styleRuleSegments(sourceSelector, mediaQuery));

            const result = response.data || {};
            
            if (!response.ok || !result.data?.styles) {
                if (typeof showToast === 'function') {
                    showToast(QSPanelWords.t('preview.noStylesToCopy'), 'warning');
                }
                return;
            }
            
            // Open style editor for the selected rule (inside its @media) with copied styles
            onCopyStyleFrom(currentSelectedSelector.selector, editingSelectorCount || 0, result.data.styles,
                currentSelectedSelector.hasRules !== false, currentSelectedSelector.mediaQuery || null);
        } catch (error) {
            console.error('[SelectorBrowser] Copy from error:', error);
        }
    }

    // ==================== Public API ====================
    
    window.PreviewSelectorBrowser = {
        init: init,
        load: loadStyleSelectors,
        loadData: loadSelectorsData,
        // The list is drawn (what the Style tool's tabs ask); a reader of the data alone calls loadData(),
        // which answers at once when the data is in
        isLoaded: function() { return selectorsLoaded && selectorsShown; },
        reset: function() {
            selectorsLoaded = false;
            selectorsShown = false;
            allSelectors = [];
            categorizedSelectors = { tags: [], classes: [], ids: [], attributes: [], media: {} };
            currentSelectedSelector = null;
            elementFilterActive = false;
            elementFilterInfo = null;
            removeElementFilterBar();
        },
        
        // Get data for external use
        getAllSelectors: function() { return allSelectors; },
        getCategorizedSelectors: function() {
            // Lazy refresh: a structure mutation fired since last call,
            // so re-scan the iframe DOM before handing the cache back.
            // mergeWithDomSelectors only ADDS new ids/classes/tags it
            // finds — removals aren't tracked (acceptable for the
            // picker; a full re-fetch happens on style mode reload).
            if (selectorsStale && selectorsLoaded) {
                mergeWithDomSelectors();
                selectorsStale = false;
            }
            return categorizedSelectors;
        },
        getSelectedSelector: function() { return currentSelectedSelector; },
        getSelectedCount: function() { return editingSelectorCount; },
        
        // Selection methods
        selectSelector: selectSelector,
        clearSelection: clearSelectorSelection,
        
        // Element filtering
        filterByElement: filterByElement,
        clearElementFilter: clearElementFilter,
        isElementFilterActive: function() { return elementFilterActive; },
        
        // Register callbacks
        onOpenStyleEditor: function(callback) { onOpenStyleEditor = callback; },
        onOpenTransitionEditor: function(callback) { onOpenTransitionEditor = callback; },
        onCopyStyleFrom: function(callback) { onCopyStyleFrom = callback; }
    };

    // Mark cache stale on every structure mutation so the next
    // getCategorizedSelectors call re-scans the iframe DOM. Fired
    // by preview.js broadcastStructureChanged() after each successful
    // addNode / editNode / deleteNode / duplicateNode /
    // addComponentToNode / addComplexElement / insertSnippet.
    window.addEventListener('qs:editor:structure-changed', function() {
        selectorsStale = true;
    });

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();
