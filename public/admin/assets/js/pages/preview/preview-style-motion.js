/**
 * Preview Style Motion Module
 *
 * Hosts the Motion tab in CSS mode. Section ordering: "Selectors with motion"
 * (transitions + animations + hover-state-only) primary; "Keyframes library"
 * secondary. The internal DOM ids (#animations-panel, #keyframes-*, etc.) and
 * the tab routing key (data-tab="animations") are intentionally kept on the
 * old "animations" name to avoid touching every CSS selector + JS lookup;
 * the user-facing label "Motion" is the panel's word preview.animations.
 *
 * Dependencies:
 * - QSPanelWords (the panel's words)
 * - PreviewState global (from preview-state.js)
 */
(function() {
    'use strict';

    // ==================== Module State ====================
    
    let animationsLoaded = false;
    let keyframesData = [];
    let animatedSelectorsData = {
        transitions: [],
        animations: [],
        triggersWithoutTransition: []
    };
    let keyframePreviewActive = null;
    
    // Keyframe Editor state
    let keyframeEditorMode = null;     // 'edit' or 'create'
    let editingKeyframeName = null;
    let keyframeFrames = [];
    let selectedFramePercent = null;
    let keyframePreviewStyleElement = null;
    
    // Animation Preview Modal state
    let currentPreviewKeyframe = null;
    
    // DOM element references (set during init)
    let animationsPanel = null;
    let animationsLoading = null;
    let animationsContent = null;
    let keyframesCount = null;
    let keyframesEmpty = null;
    let keyframesList = null;
    let keyframeAddBtn = null;
    let transitionsCount = null;
    let transitionsList = null;
    let animationsCount = null;
    let animationsList = null;
    let triggersCount = null;
    let triggersList = null;
    let animatedEmpty = null;
    
    // Keyframe Editor Modal elements
    let keyframeModal = null;
    let keyframeModalTitle = null;
    let keyframeModalClose = null;
    let keyframeNameInput = null;
    let keyframeTimeline = null;
    let keyframeFramesContainer = null;
    let keyframePreviewBtn = null;
    let keyframeCancelBtn = null;
    let keyframeSaveBtn = null;
    
    // Animation Preview Modal elements
    let animationPreviewModal = null;
    let animationPreviewCloseBtn = null;
    let animationPreviewPlayBtn = null;
    let animationPreviewName = null;
    let animationPreviewStage = null;
    let animationPreviewDuration = null;
    let animationPreviewTiming = null;
    let animationPreviewDelay = null;
    let animationPreviewCount = null;
    let animationPreviewInfinite = null;
    let animationPreviewCss = null;

    // The handles of the two dialogs while they are open (QuickSiteUtils.openModal); null when closed.
    let keyframeDialog = null;
    let animationPreviewDialog = null;

    // The keyframe editor's Preview animation: the editor steps aside while the keyframe plays this many times on
    // the page, then comes back (as Animate's Preview Hover does); a later preview or a close drops an earlier one.
    const KEYFRAME_PREVIEW_RUNS = 2;
    const KEYFRAME_PREVIEW_RUN_MS = 1000;
    const KEYFRAME_PREVIEW_SETTLE_MS = 600;
    let keyframePreviewSeq = 0;
    
    // Shared references (management calls go through QuickSiteAdmin.apiRequest)
    let iframe = null;

    // ==================== Utility Functions ====================
    
    // The apply arrow, which QuickSiteUtils.ICON_PATHS does not hold, in the shape QSDom.iconEl takes
    const ICON_APPLY = '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="13 6 19 12 13 18"/>';

    /** An icon as an element; `round` / `round-join`: the rounded line ends (and joins) some of this tab's icons have. */
    function _icon(paths, size, round, cls) {
        const svg = QSDom.iconEl(paths, size, cls);
        if (svg && round) {
            svg.setAttribute('stroke-linecap', 'round');
            if (round === 'round-join') svg.setAttribute('stroke-linejoin', 'round');
        }
        return svg;
    }
    
    function showToast(message, type) {
        if (typeof window.showToast === 'function') {
            window.showToast(message, type);
        } else if (window.QuickSiteAdmin?.showToast) {
            window.QuickSiteAdmin.showToast(message, type);
        } else {
            console.log(`[${type}] ${message}`);
        }
    }
    
    function showNotification(message, type) {
        showToast(message, type);
    }

    // ==================== Initialization ====================
    
    function init() {
        // Get DOM references
        animationsPanel = document.getElementById('animations-panel');
        animationsLoading = document.getElementById('animations-loading');
        animationsContent = document.getElementById('animations-content');
        keyframesCount = document.getElementById('keyframes-count');
        keyframesEmpty = document.getElementById('keyframes-empty');
        keyframesList = document.getElementById('keyframes-list');
        keyframeAddBtn = document.getElementById('keyframe-add-btn');
        transitionsCount = document.getElementById('transitions-count');
        transitionsList = document.getElementById('transitions-list');
        animationsCount = document.getElementById('animations-count');
        animationsList = document.getElementById('animations-list');
        triggersCount = document.getElementById('triggers-count');
        triggersList = document.getElementById('triggers-list');
        animatedEmpty = document.getElementById('animated-empty');
        
        // Keyframe Editor Modal
        keyframeModal = document.getElementById('preview-keyframe-modal');
        keyframeModalTitle = document.getElementById('keyframe-modal-title');
        keyframeModalClose = document.getElementById('keyframe-modal-close');
        keyframeNameInput = document.getElementById('keyframe-name');
        keyframeTimeline = document.getElementById('keyframe-timeline');
        keyframeFramesContainer = document.getElementById('keyframe-frames');
        keyframePreviewBtn = document.getElementById('keyframe-preview-btn');
        keyframeCancelBtn = document.getElementById('keyframe-cancel');
        keyframeSaveBtn = document.getElementById('keyframe-save');
        
        // Animation Preview Modal
        animationPreviewModal = document.getElementById('animation-preview-modal');
        animationPreviewCloseBtn = document.getElementById('animation-preview-close');
        animationPreviewPlayBtn = document.getElementById('animation-preview-play');
        animationPreviewName = document.getElementById('animation-preview-name');
        animationPreviewStage = document.getElementById('animation-preview-stage');
        animationPreviewDuration = document.getElementById('animation-preview-duration');
        animationPreviewTiming = document.getElementById('animation-preview-timing');
        animationPreviewDelay = document.getElementById('animation-preview-delay');
        animationPreviewCount = document.getElementById('animation-preview-count');
        animationPreviewInfinite = document.getElementById('animation-preview-infinite');
        animationPreviewCss = document.getElementById('animation-preview-css');
        
        iframe = document.getElementById('preview-iframe');
        
        // Initialize components
        initKeyframeEditor();
        initAnimationPreviewModal();
        initAnimationsGroups();
    }

    // ==================== Animations Groups ====================
    
    function initAnimationsGroups() {
        const groups = document.querySelectorAll('.preview-animations-group');
        groups.forEach(group => {
            const header = group.querySelector('.preview-animations-group__header');
            const list = group.querySelector('.preview-animations-group__list');
            
            if (header && list) {
                header.addEventListener('click', () => {
                    const isExpanded = header.classList.contains('preview-animations-group__header--expanded');
                    header.classList.toggle('preview-animations-group__header--expanded');
                    list.classList.toggle('preview-animations-group__list--collapsed', isExpanded);
                });
            }
        });
    }

    // ==================== Load Animations Tab ====================
    
    async function loadAnimationsTab() {
        if (!animationsLoading || !animationsContent) return;
        
        // Show loading state
        animationsLoading.style.display = '';
        animationsContent.style.display = 'none';
        
        try {
            // Fetch both keyframes and animated selectors in parallel
            const [keyframesResponse, selectorsResponse] = await Promise.all([
                QuickSiteAdmin.apiRequest('listKeyframes'),
                QuickSiteAdmin.apiRequest('getAnimatedSelectors')
            ]);

            const keyframesData_response = keyframesResponse.data || {};
            const selectorsData = selectorsResponse.data || {};

            // Process animated selectors FIRST — populateKeyframesList()
            // (below) reads animatedSelectorsData to compute the
            // keyframe→users map for the "used by N" badges. Reversing
            // the order means the badges would render against stale /
            // empty cache and stay wrong until the next refresh.
            if (selectorsData.status === 200 && selectorsData.data) {
                animatedSelectorsData = {
                    transitions: selectorsData.data.transitions || [],
                    animations: selectorsData.data.animations || [],
                    triggersWithoutTransition: selectorsData.data.triggersWithoutTransition || []
                };
            } else {
                animatedSelectorsData = { transitions: [], animations: [], triggersWithoutTransition: [] };
            }
            populateAnimatedSelectorsList();

            // Process keyframes — now animatedSelectorsData is fresh, so
            // the used-by map is accurate.
            if (keyframesData_response.status === 200 && keyframesData_response.data?.keyframes) {
                keyframesData = keyframesData_response.data.keyframes;
            } else {
                keyframesData = [];
            }
            populateKeyframesList();
            
            animationsLoaded = true;
            
            // Show content, hide loading
            animationsLoading.style.display = 'none';
            animationsContent.style.display = '';
            
        } catch (error) {
            console.error('Failed to load animations:', error);
            const message = document.createElement('span');
            message.textContent = QSPanelWords.t('preview.loadAnimationsFailed');
            const icon = QSDom.iconEl(QuickSiteUtils.ICON_PATHS.alertCircle, 24);
            animationsLoading.replaceChildren(...(icon ? [icon, message] : [message]));
        }
    }

    // ==================== Populate Keyframes List ====================
    
    function populateKeyframesList() {
        if (!keyframesList || !keyframesCount || !keyframesEmpty) return;

        const count = keyframesData.length;
        keyframesCount.textContent = QSPanelWords.number(count);

        if (count === 0) {
            keyframesList.replaceChildren();
            keyframesEmpty.style.display = '';
            return;
        }

        keyframesEmpty.style.display = 'none';

        // Build keyframe→users map from cached animatedSelectorsData
        // (no extra fetch — same data drives the Animations sub-group).
        const usersMap = computeKeyframeUsersMap();
        keyframesList.replaceChildren(...keyframesData.map(kf => _renderKeyframeItem(kf, usersMap[kf.name] || [])));
    }

    /**
     * One keyframe row: its name, frame count and "used by" badge, its actions (preview, apply, its pencil and
     * its bin), the selectors using it.
     */
    function _renderKeyframeItem(kf, users) {
        const name = kf.name || '';
        const info = QSDom.el('div', { class: 'preview-keyframe-item__info' }, [
            QSDom.el('span', { class: 'preview-keyframe-item__name', text: '@keyframes ' + name }),
            QSDom.el('span', { class: 'preview-keyframe-item__frames', text: QSPanelWords.count('preview.keyframeFrameCount', kf.frameCount) })
        ]);
        const item = QSDom.el('div', { class: 'preview-keyframe-item', dataset: { keyframe: name } }, [
            info,
            QSDom.el('div', { class: 'preview-keyframe-item__actions' }, [
                _renderKeyframeAction(kf.name, 'preview', QSPanelWords.t('preview.previewAnimation'), _icon(QuickSiteUtils.ICON_PATHS.play, 14)),
                _renderKeyframeAction(kf.name, 'apply', QSPanelWords.t('preview.applyKeyframeToSelector'), _icon(ICON_APPLY, 14, 'round-join')),
                QSControls.edit(QSPanelWords.t('preview.editNamed', { name: name }), (e) => {
                    e.stopPropagation();
                    if (name) editKeyframe(name);
                }, { className: 'preview-keyframe-item__btn--edit', focusKey: 'keyframe-edit:' + name, attrs: { 'data-action': 'edit' } }),
                QSControls.bin(QSPanelWords.t('preview.deleteNamed', { name: name }), (e) => {
                    e.stopPropagation();
                    if (name) deleteKeyframe(name);
                }, { focusKey: 'keyframe-delete:' + name, attrs: { 'data-action': 'delete' } })
            ])
        ]);
        if (users.length > 0) {
            // "used by N" badge toggles the inline user list
            const usersDiv = QSDom.el('div', { class: 'preview-keyframe-item__users', 'data-users': '', hidden: '' },
                users.map(sel => _renderKeyframeUser(kf.name, sel)));
            const badge = QSDom.el('button', {
                type: 'button',
                class: 'preview-keyframe-item__used-by',
                'data-action': 'toggle-users',
                title: QSPanelWords.t('preview.keyframeUsedByTitle'),
                text: QSPanelWords.t('preview.keyframeUsedByCount', { n: QSPanelWords.number(users.length) }),
                onclick: (e) => {
                    e.stopPropagation();
                    usersDiv.hidden = !usersDiv.hidden;
                    badge.classList.toggle('preview-keyframe-item__used-by--open', !usersDiv.hidden);
                }
            });
            info.appendChild(badge);
            item.appendChild(usersDiv);
        }
        return item;
    }

    /** A keyframe row's preview or apply button (its pencil and its bin are QSControls'). */
    function _renderKeyframeAction(keyframeName, action, title, icon) {
        return QSDom.el('button', {
            type: 'button',
            class: 'preview-keyframe-item__btn preview-keyframe-item__btn--' + action,
            'data-action': action,
            'data-focus-key': 'keyframe-' + action + ':' + keyframeName,
            title: title,
            onclick: (e) => {
                e.stopPropagation();
                if (!keyframeName) return;
                if (action === 'preview') previewKeyframe(keyframeName);
                else if (action === 'apply') applyKeyframeToSelector(keyframeName);
            }
        }, [icon]);
    }

    /**
     * A selector using a keyframe; its bin removes the animation from that selector, after asking
     * (removeKeyframeFromSelector: setStyleRule + removeProperties).
     */
    function _renderKeyframeUser(keyframeName, selector) {
        return QSDom.el('div', { class: 'preview-keyframe-item__user' }, [
            QSDom.el('code', { text: selector }),
            QSControls.bin(QSPanelWords.t('preview.keyframeRemoveFromSelector'), (e) => {
                e.stopPropagation();
                if (!keyframeName || !selector) return;
                removeKeyframeFromSelector(keyframeName, selector);
            }, { focusKey: 'keyframe-user:' + keyframeName + '|' + selector, attrs: { 'data-action': 'remove-user', 'data-target': selector } })
        ]);
    }

    // ==================== Keyframe Editor Initialization ====================
    
    function initKeyframeEditor() {
        // Add click listener to keyframe-add-btn
        if (keyframeAddBtn) {
            keyframeAddBtn.addEventListener('click', () => createNewKeyframe());
        }
        
        // Modal close button
        if (keyframeModalClose) {
            keyframeModalClose.addEventListener('click', closeKeyframeModal);
        }
        
        // Cancel button
        if (keyframeCancelBtn) {
            keyframeCancelBtn.addEventListener('click', closeKeyframeModal);
        }
        
        // Save button
        if (keyframeSaveBtn) {
            keyframeSaveBtn.addEventListener('click', saveKeyframe);
        }
        
        // Preview button
        if (keyframePreviewBtn) {
            keyframePreviewBtn.addEventListener('click', previewKeyframeAnimation);
        }
        
        
    }

    // ==================== Populate Animated Selectors List ====================
    
    function populateAnimatedSelectorsList() {
        // Transitions
        if (transitionsList && transitionsCount) {
            const transitions = animatedSelectorsData.transitions || [];
            transitionsCount.textContent = QSPanelWords.number(transitions.length);

            // "+ Add transition" button first in the list, so it shows whether the group has
            // transitions or not, and folds away with the group (same parent).
            const addBtn = QSDom.el('button', {
                type: 'button',
                class: 'preview-animations-group__add',
                'data-action': 'add-transition',
                'data-focus-key': 'add-transition',
                onclick: (e) => {
                    e.stopPropagation();
                    openTransitionWizard();
                }
            }, [
                _icon(QuickSiteUtils.ICON_PATHS.plus, 14, 'round'),
                QSDom.el('span', { text: QSPanelWords.t('preview.addTransition') })
            ]);
            transitionsList.replaceChildren(addBtn, ...(transitions.length === 0
                ? [QSDom.el('p', { text: QSPanelWords.t('preview.noTransitions') })]
                : transitions.map(item => _renderAnimatedSelectorGroup(item, 'transition'))));
        }

        // Animations
        if (animationsList && animationsCount) {
            const animations = animatedSelectorsData.animations || [];
            animationsCount.textContent = QSPanelWords.number(animations.length);
            animationsList.replaceChildren(...(animations.length === 0
                ? [QSDom.el('p', { text: QSPanelWords.t('preview.noAnimationSelectors') })]
                : animations.map(item => _renderAnimatedSelectorGroup(item, 'animation'))));
        }

        // Hover-state only: a selector whose states (:hover…) change its look with no transition declared. Its
        // states fold under it as a transition's do, and a click opens Animate on it to add one.
        if (triggersList && triggersCount) {
            const triggers = animatedSelectorsData.triggersWithoutTransition || [];
            triggersCount.textContent = QSPanelWords.number(triggers.length);
            triggersList.replaceChildren(...(triggers.length === 0
                ? [QSDom.el('p', { text: QSPanelWords.t('preview.noHoverStateOnly') })]
                : triggers.map(item => _renderAnimatedSelectorGroup(item, 'trigger'))));
        }

        // Show/hide empty message
        const totalCount = (animatedSelectorsData.transitions?.length || 0) +
                          (animatedSelectorsData.animations?.length || 0) +
                          (animatedSelectorsData.triggersWithoutTransition?.length || 0);
        if (animatedEmpty) {
            animatedEmpty.style.display = totalCount === 0 ? '' : 'none';
        }
    }

    /** The name is a keyboard button. The rest of the row opens the same editor with a click. */
    function _selectorButton(className, text, selector) {
        return QSDom.el('button', {
            type: 'button', class: className, text: text, 'aria-label': selector || text,
            style: 'border: 0; cursor: pointer; text-align: start; line-height: inherit'
        });
    }

    /** Opens the transition editor on the base selector from a row click or its name button. */
    function _openSelectorOnClick(el) {
        el.addEventListener('click', (e) => {
            if (e.target.closest('.preview-animated-selector-group__toggle')) return;

            const selector = el.dataset.selector;
            if (selector) {
                // Open transition editor (delegate to main preview.js)
                const baseSelector = selector.replace(/:(hover|focus|active|visited|focus-within|focus-visible)$/i, '');
                if (typeof window.openTransitionEditor === 'function') {
                    window.openTransitionEditor(baseSelector);
                }
            }
        });
        return el;
    }

    // ==================== Render Animated Selector Group ====================

    /** One animated selector: a single row, or (with states) a group whose states fold under its header. */
    function _renderAnimatedSelectorGroup(item, type) {
        const hasStates = item.states && item.states.length > 0;
        const selector = item.selector || item.baseSelector || '';

        // Details for the base selector
        let details = '';
        if (type === 'transition' && item.parsed) {
            details = formatTransitionDetails(item.parsed);
        } else if (type === 'animation' && item.parsed) {
            details = formatAnimationDetails(item.parsed);
        } else if (item.properties) {
            const prop = type === 'transition' ? item.properties.transition : item.properties.animation;
            details = prop || '';
        }
        const name = () => _selectorButton('preview-animated-selector__name', item.baseSelector || selector, selector);
        const detailsEl = () => QSDom.el('span', { class: 'preview-animated-selector__details', text: details });
        const arrow = () => _icon(QuickSiteUtils.ICON_PATHS.arrowRight, 12, null, 'preview-animated-selector__arrow');

        if (!hasStates) {
            return _openSelectorOnClick(QSDom.el('div', {
                class: 'preview-animated-selector preview-animated-selector--clickable' + (item.isOrphan ? ' preview-animated-selector--orphan' : ''),
                'data-selector': selector,
                'data-type': type
            }, [
                QSDom.el('div', { class: 'preview-animated-selector__main' }, [name(), detailsEl(), arrow()]),
                _renderOrphanHint(item)
            ]));
        }

        // Group with states - render as tree
        const toggle = QSDom.el('button', {
            type: 'button',
            class: 'preview-animated-selector-group__toggle',
            title: QSPanelWords.t('preview.toggleStates'),
            onclick: (e) => {
                e.stopPropagation();
                toggle.closest('.preview-animated-selector-group')?.classList.toggle('preview-animated-selector-group--collapsed');
            }
        }, [_icon(QuickSiteUtils.ICON_PATHS.chevronDown, 12)]);
        return QSDom.el('div', { class: 'preview-animated-selector-group', 'data-type': type }, [
            _openSelectorOnClick(QSDom.el('div', {
                class: 'preview-animated-selector-group__header preview-animated-selector-group__header--clickable',
                'data-selector': selector
            }, [
                toggle,
                name(),
                detailsEl(),
                QSDom.el('span', { class: 'preview-animated-selector__state-count', text: QSPanelWords.count('preview.animatedSelectorStateCount', item.states.length) }),
                arrow()
            ])),
            QSDom.el('div', { class: 'preview-animated-selector-group__states' }, item.states.map(_renderAnimatedState))
        ]);
    }

    /** A state of a group (`:hover`…), with up to three of the properties it changes. */
    function _renderAnimatedState(state) {
        const changedProps = Object.entries(state.properties || {})
            .filter(([prop]) => !prop.startsWith('transition') && !prop.startsWith('animation'))
            .map(([prop, val]) => `${prop}: ${val}`)
            .slice(0, 3);

        const propsDisplay = changedProps.length > 0
            ? changedProps.join('; ') + (Object.keys(state.properties || {}).length > 3 ? '...' : '')
            : '';

        return _openSelectorOnClick(QSDom.el('div', {
            class: 'preview-animated-selector-state preview-animated-selector-state--clickable',
            'data-selector': state.selector || ''
        }, [
            _selectorButton('preview-animated-selector-state__pseudo', state.pseudo || '', state.selector),
            QSDom.el('span', { class: 'preview-animated-selector-state__props', text: propsDisplay })
        ]));
    }

    /** An orphan's hint: the selectors that may trigger it, or a warning that none does (null when not an orphan). */
    function _renderOrphanHint(item) {
        if (item.isOrphan && item.relatedTriggers && item.relatedTriggers.length > 0) {
            const related = [];
            item.relatedTriggers.forEach((r, i) => {
                if (i > 0) related.push(', ');
                related.push(QSDom.el('code', { text: r.selector || '' }));
            });
            return QSDom.el('div', { class: 'preview-animated-selector__orphan-hint' }, [
                _icon(QuickSiteUtils.ICON_PATHS.info, 12),
                QSDom.el('span', null, [QSPanelWords.t('preview.mayBeTriggeredVia') + QSPanelWords.t('common.join.colon') + ' ', ...related])
            ]);
        }
        if (item.isOrphan) {
            return QSDom.el('div', { class: 'preview-animated-selector__orphan-hint preview-animated-selector__orphan-hint--warning' }, [
                _icon(QuickSiteUtils.ICON_PATHS.warning, 12),
                QSDom.el('span', { text: QSPanelWords.t('preview.noDirectTrigger') })
            ]);
        }
        return null;
    }

    // ==================== Format Details ====================
    
    function formatTransitionDetails(parsed) {
        if (!Array.isArray(parsed) || parsed.length === 0) return '';
        
        return parsed.map(t => {
            const parts = [];
            if (t.property && t.property !== 'all') parts.push(t.property);
            if (t.duration) parts.push(t.duration);
            if (t.timing && t.timing !== 'ease') parts.push(t.timing);
            return parts.join(' ');
        }).filter(Boolean).join(', ') || 'transition';
    }
    
    function formatAnimationDetails(parsed) {
        if (!Array.isArray(parsed) || parsed.length === 0) return '';
        
        return parsed.map(a => {
            const parts = [];
            if (a.name) parts.push(a.name);
            if (a.duration) parts.push(a.duration);
            if (a.iterationCount === 'infinite') {
                // The CSS keyword itself, as the name and the duration beside it are written.
                parts.push('infinite');
            } else if (a.iterationCount && a.iterationCount !== '1') {
                parts.push(a.iterationCount + 'x');
            }
            return parts.join(' ');
        }).filter(Boolean).join(', ') || 'animation';
    }

    // ==================== Preview Keyframe ====================
    
    async function previewKeyframe(keyframeName) {
        if (!animationPreviewModal) return;
        
        currentPreviewKeyframe = keyframeName;
        
        // Update modal header
        if (animationPreviewName) {
            animationPreviewName.textContent = `@keyframes ${keyframeName}`;
        }
        
        // Reset controls to defaults
        if (animationPreviewDuration) animationPreviewDuration.value = 1000;
        if (animationPreviewTiming) animationPreviewTiming.value = 'ease';
        if (animationPreviewDelay) animationPreviewDelay.value = 0;
        if (animationPreviewCount) animationPreviewCount.value = 1;
        if (animationPreviewInfinite) animationPreviewInfinite.checked = false;
        
        // Inject the keyframe CSS
        await injectKeyframeForPreview(keyframeName);
        
        // Update CSS preview
        updateAnimationPreviewCss();
        
        // The panel's one modal: Escape, the backdrop and the × close it through closeAnimationPreview(); the focus
        // goes to Duration, and back to the ▶ that opened it.
        if (!animationPreviewDialog) {
            animationPreviewDialog = QuickSiteUtils.openModal(animationPreviewModal, {
                focusable: () => QuickSiteUtils.focusables(animationPreviewModal),
                first: animationPreviewDuration,
                dismiss: closeAnimationPreview
            });
        }
        
        // Auto-play the animation
        setTimeout(() => playAnimationPreview(), 100);
    }
    
    async function injectKeyframeForPreview(keyframeName) {
        const existingStyle = document.getElementById('animation-preview-keyframe-style');
        if (existingStyle) existingStyle.remove();
        
        const keyframeData = keyframesData.find(kf => kf.name === keyframeName);
        if (!keyframeData) return;
        
        try {
            const response = await QuickSiteAdmin.apiRequest('getKeyframes', 'GET', null, [encodeURIComponent(keyframeName)]);

            if (response.ok) {
                const data = response.data || {};
                if (data.status === 200 && data.data?.frames) {
                    let css = `@keyframes ${keyframeName} {\n`;
                    for (const [key, value] of Object.entries(data.data.frames)) {
                        css += `  ${key} { ${value} }\n`;
                    }
                    css += '}';
                    
                    const style = document.createElement('style');
                    style.id = 'animation-preview-keyframe-style';
                    style.textContent = css;
                    document.head.appendChild(style);
                }
            }
        } catch (e) {
            console.error('Failed to fetch keyframe for preview:', e);
        }
    }
    
    function updateAnimationPreviewCss() {
        if (!animationPreviewCss || !currentPreviewKeyframe) return;
        
        const duration = animationPreviewDuration?.value || 1000;
        const timing = animationPreviewTiming?.value || 'ease';
        const delay = animationPreviewDelay?.value || 0;
        const isInfinite = animationPreviewInfinite?.checked;
        const count = isInfinite ? 'infinite' : (animationPreviewCount?.value || 1);
        
        animationPreviewCss.textContent = `animation: ${duration}ms ${timing} ${delay}ms ${currentPreviewKeyframe};\nanimation-iteration-count: ${count};`;
    }
    
    function playAnimationPreview() {
        if (!animationPreviewStage || !currentPreviewKeyframe) return;
        
        const duration = animationPreviewDuration?.value || 1000;
        const timing = animationPreviewTiming?.value || 'ease';
        const delay = animationPreviewDelay?.value || 0;
        const isInfinite = animationPreviewInfinite?.checked;
        const count = isInfinite ? 'infinite' : (animationPreviewCount?.value || 1);
        
        let logo = document.getElementById('animation-preview-logo');
        
        if (logo) {
            const logoSrc = logo.src;
            const logoAlt = logo.alt;
            
            logo.remove();
            
            requestAnimationFrame(() => {
                const newLogo = document.createElement('img');
                newLogo.id = 'animation-preview-logo';
                newLogo.className = 'animation-preview__logo';
                newLogo.src = logoSrc;
                newLogo.alt = logoAlt;
                
                newLogo.style.animation = `${currentPreviewKeyframe} ${duration}ms ${timing} ${delay}ms`;
                newLogo.style.animationIterationCount = count;
                newLogo.style.animationFillMode = 'forwards';
                
                animationPreviewStage.appendChild(newLogo);
            });
        }
    }
    
    function closeAnimationPreview() {
        if (animationPreviewDialog) {
            animationPreviewDialog.close();
            animationPreviewDialog = null;
        }
        
        const logo = document.getElementById('animation-preview-logo');
        if (logo) {
            logo.style.animation = '';
        }
        
        currentPreviewKeyframe = null;
    }
    
    function initAnimationPreviewModal() {
        if (animationPreviewCloseBtn) {
            animationPreviewCloseBtn.addEventListener('click', closeAnimationPreview);
        }

        
        if (animationPreviewPlayBtn) {
            animationPreviewPlayBtn.addEventListener('click', playAnimationPreview);
        }
        
        const controls = [animationPreviewDuration, animationPreviewTiming, animationPreviewDelay, animationPreviewCount, animationPreviewInfinite];
        controls.forEach(ctrl => {
            if (ctrl) {
                ctrl.addEventListener('change', updateAnimationPreviewCss);
                ctrl.addEventListener('input', updateAnimationPreviewCss);
            }
        });
        
        // Wire "Custom curve…" button to the
        // QSEasingPicker. Pre-loads the picker with the select's current
        // value; on confirm, adds the resulting cubic-bezier as an <option>
        // (if not already present) + selects it + dispatches change so the
        // existing updateAnimationPreviewCss listener re-fires.
        const timingCustomBtn = document.getElementById('animation-preview-timing-custom');
        if (timingCustomBtn && animationPreviewTiming && window.QSEasingPicker) {
            timingCustomBtn.addEventListener('click', () => {
                const currentValue = animationPreviewTiming.value || 'ease';
                QSEasingPicker.open({
                    value:  currentValue,
                    onConfirm: (newValue) => {
                        // Ensure an option exists for the chosen value.
                        let opt = Array.from(animationPreviewTiming.options)
                            .find(o => o.value === newValue);
                        if (!opt) {
                            opt = document.createElement('option');
                            opt.value = newValue;
                            opt.textContent = newValue;
                            animationPreviewTiming.appendChild(opt);
                        }
                        animationPreviewTiming.value = newValue;
                        animationPreviewTiming.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
            });
        }

        if (animationPreviewInfinite) {
            animationPreviewInfinite.addEventListener('change', () => {
                if (animationPreviewCount) {
                    animationPreviewCount.disabled = animationPreviewInfinite.checked;
                }
            });
        }
    }

    // ==================== Edit/Create Keyframe ====================
    
    async function editKeyframe(keyframeName) {
        try {
            const response = await QuickSiteAdmin.apiRequest('getKeyframes', 'GET', null, [encodeURIComponent(keyframeName)]);

            const data = response.data || {};
            
            if (data.status === 200 && data.data && data.data.frames) {
                const keyframeData = data.data.frames;
                const frames = parseKeyframeData(keyframeData);
                // A key the editor cannot place would be lost on save: do not open.
                if (frames === null) {
                    throw new Error('A frame key the editor cannot read');
                }
                openKeyframeModal(keyframeName, frames, 'edit');
            } else {
                throw new Error(data.message || 'Keyframe not found');
            }
        } catch (error) {
            console.error('Failed to load keyframe:', error);
            showToast(QSPanelWords.t('preview.loadKeyframeFailed'), 'error');
        }
    }
    
    function createNewKeyframe() {
        const defaultFrames = [
            { percent: 0, properties: [{ property: 'opacity', value: '0' }] },
            { percent: 100, properties: [{ property: 'opacity', value: '1' }] }
        ];
        openKeyframeModal('', defaultFrames, 'create');
    }
    
    /**
     * The editor's frames from getKeyframes' {key: declarations}: one frame per
     * position, sorted. A key names one position or a comma-separated list of them
     * (`0%, 100%`, `from, to`), and each position it names gets the declarations — the
     * same animation, written one position per key. A position named by two keys
     * becomes one frame, the later key's value winning for a property both set.
     * Null when a key names something the editor cannot place.
     *
     * @param {Object<string, string>} keyframeData
     * @returns {Array<{percent: number, properties: Array<{property: string, value: string}>}>|null}
     */
    function parseKeyframeData(keyframeData) {
        const byPercent = new Map();
        for (const [key, value] of Object.entries(keyframeData || {})) {
            const positions = framePositions(key);
            if (positions === null) return null;
            const declarations = frameDeclarations(String(value));
            for (const percent of positions) {
                if (!byPercent.has(percent)) byPercent.set(percent, []);
                const properties = byPercent.get(percent);
                for (const declaration of declarations) {
                    const same = properties.find(p => p.property === declaration.property);
                    if (same) {
                        same.value = declaration.value;
                    } else {
                        properties.push({ property: declaration.property, value: declaration.value });
                    }
                }
            }
        }
        return Array.from(byPercent, ([percent, properties]) => ({ percent, properties }))
            .sort((a, b) => a.percent - b.percent);
    }

    /**
     * The positions one frame key names, in percent: `from` is 0, `to` 100, a
     * percentage its number (decimals kept), a comma-separated list each of its items.
     * Null when an item is none of those, or lies beyond 100%.
     *
     * @param {string} key
     * @returns {number[]|null}
     */
    function framePositions(key) {
        const positions = [];
        for (const item of String(key).split(',')) {
            const word = item.trim().toLowerCase();
            if (word === 'from') {
                positions.push(0);
            } else if (word === 'to') {
                positions.push(100);
            } else if (/^(\d+(\.\d+)?|\.\d+)%$/.test(word) && parseFloat(word) <= 100) {
                positions.push(parseFloat(word));
            } else {
                return null;
            }
        }
        return positions;
    }

    /**
     * One frame's declarations as {property, value}, split the way the engine splits
     * them (CssParser::readDeclarations): at each `;` outside a string, a comment and
     * brackets, so a `;` inside a string or url() stays in its value. Comments are
     * dropped; a line break between a value's words becomes a space, since the value
     * is edited in a one-line field.
     *
     * @param {string} text
     * @returns {Array<{property: string, value: string}>}
     */
    function frameDeclarations(text) {
        const declarations = [];
        const brackets = [];
        let current = '';
        const flush = () => {
            const declaration = current.trim();
            current = '';
            const colon = declaration.indexOf(':');
            if (colon <= 0) return;
            const property = declaration.slice(0, colon).trim();
            const value = declaration.slice(colon + 1).trim().replace(/\s*[\r\n]+\s*/g, ' ');
            if (property && value) declarations.push({ property, value });
        };
        let i = 0;
        while (i < text.length) {
            const ch = text[i];
            if (ch === '/' && text[i + 1] === '*') {
                const end = text.indexOf('*/', i + 2);
                if (end === -1) break;
                current += ' ';
                i = end + 2;
                continue;
            }
            if (ch === '"' || ch === "'") {
                let j = i + 1;
                while (j < text.length) {
                    const c = text[j];
                    if (c === '\\') { j += 2; continue; }
                    if (c === ch) { j++; break; }
                    if (c === '\n' || c === '\r' || c === '\f') break;
                    j++;
                }
                j = Math.min(j, text.length);
                current += text.slice(i, j);
                i = j;
                continue;
            }
            if (ch === '\\') {
                current += text.slice(i, i + 2);
                i += 2;
                continue;
            }
            if (ch === '(' || ch === '[') {
                brackets.push(ch === '(' ? ')' : ']');
            } else if ((ch === ')' || ch === ']') && brackets.length && brackets[brackets.length - 1] === ch) {
                brackets.pop();
            } else if (ch === ';' && !brackets.length) {
                flush();
                i++;
                continue;
            }
            current += ch;
            i++;
        }
        flush();
        return declarations;
    }
    
    function openKeyframeModal(name, frames, mode) {
        keyframeEditorMode = mode;
        editingKeyframeName = name;
        keyframeFrames = JSON.parse(JSON.stringify(frames));
        selectedFramePercent = frames.length > 0 ? frames[0].percent : 0;
        
        keyframeModalTitle.textContent = mode === 'edit' 
            ? QSPanelWords.t('preview.editKeyframe')
            : QSPanelWords.t('preview.createKeyframe');
        
        keyframeNameInput.value = name;
        keyframeNameInput.readOnly = (mode === 'edit');
        
        renderKeyframeTimeline();
        renderKeyframeFrames();
        
        // The panel's one modal: Escape, the backdrop, the × and Cancel close it through closeKeyframeModal(). The
        // focus goes to the name when creating, to the first frame's position when editing (the name is read-only),
        // and back to the + or the pencil.
        if (!keyframeDialog) {
            const firstFrame = keyframeFramesContainer && keyframeFramesContainer.querySelector('.preview-keyframe-modal__frame-percent-input');
            keyframeDialog = QuickSiteUtils.openModal(keyframeModal, {
                focusable: () => QuickSiteUtils.focusables(keyframeModal),
                first: mode === 'edit' && firstFrame ? firstFrame : keyframeNameInput,
                dismiss: closeKeyframeModal
            });
        }
    }
    
    function closeKeyframeModal() {
        keyframePreviewSeq++;
        if (keyframeDialog) {
            keyframeDialog.close();
            keyframeDialog = null;
        }
        keyframeEditorMode = null;
        editingKeyframeName = null;
        keyframeFrames = [];
        selectedFramePercent = null;
        
        stopKeyframePreviewInIframe();
    }

    // ==================== Keyframe Timeline ====================
    
    function renderKeyframeTimeline() {
        keyframeTimeline.replaceChildren();
        
        const bar = document.createElement('div');
        bar.className = 'preview-keyframe-modal__timeline-bar';
        keyframeTimeline.appendChild(bar);
        
        keyframeFrames.forEach((frame, index) => {
            const marker = document.createElement('div');
            marker.className = 'preview-keyframe-modal__timeline-marker';
            if (frame.percent === selectedFramePercent) {
                marker.classList.add('preview-keyframe-modal__timeline-marker--selected');
            }
            marker.style.left = frame.percent + '%';
            marker.title = frame.percent + '%';
            marker.dataset.percent = frame.percent;
            marker.draggable = false;
            
            marker.addEventListener('click', (e) => {
                e.stopPropagation();
                if (!marker.dataset.dragging) {
                    selectFrame(frame.percent);
                }
            });
            
            // Drag to move marker
            let isDragging = false;
            let startX = 0;
            
            marker.addEventListener('mousedown', (e) => {
                e.preventDefault();
                e.stopPropagation();
                isDragging = true;
                startX = e.clientX;
                marker.classList.add('preview-keyframe-modal__timeline-marker--dragging');
                marker.dataset.dragging = 'true';
                
                const originalPercent = frame.percent;
                const barRect = bar.getBoundingClientRect();
                
                const onMouseMove = (moveEvent) => {
                    if (!isDragging) return;
                    const newPercent = Math.round(((moveEvent.clientX - barRect.left) / barRect.width) * 100);
                    const clampedPercent = Math.max(0, Math.min(100, newPercent));
                    marker.style.left = clampedPercent + '%';
                    marker.title = clampedPercent + '%';
                };
                
                const onMouseUp = (upEvent) => {
                    if (!isDragging) return;
                    isDragging = false;
                    marker.classList.remove('preview-keyframe-modal__timeline-marker--dragging');
                    
                    const newPercent = Math.round(((upEvent.clientX - barRect.left) / barRect.width) * 100);
                    const clampedPercent = Math.max(0, Math.min(100, newPercent));
                    
                    if (Math.abs(upEvent.clientX - startX) < 5) {
                        delete marker.dataset.dragging;
                        selectFrame(frame.percent);
                    } else if (clampedPercent !== originalPercent) {
                        const existingFrame = keyframeFrames.find(f => f.percent === clampedPercent && f !== frame);
                        if (existingFrame) {
                            marker.style.left = originalPercent + '%';
                            showNotification(QSPanelWords.t('preview.frameExists'), 'error');
                        } else {
                            frame.percent = clampedPercent;
                            if (selectedFramePercent === originalPercent) {
                                selectedFramePercent = clampedPercent;
                            }
                            keyframeFrames.sort((a, b) => a.percent - b.percent);
                            renderKeyframeTimeline();
                            renderKeyframeFrames();
                        }
                    }
                    
                    setTimeout(() => delete marker.dataset.dragging, 10);
                    document.removeEventListener('mousemove', onMouseMove);
                    document.removeEventListener('mouseup', onMouseUp);
                };
                
                document.addEventListener('mousemove', onMouseMove);
                document.addEventListener('mouseup', onMouseUp);
            });
            
            keyframeTimeline.appendChild(marker);
        });
        
        bar.addEventListener('click', (e) => {
            const rect = bar.getBoundingClientRect();
            const percent = Math.round(((e.clientX - rect.left) / rect.width) * 100);
            if (!keyframeFrames.find(f => f.percent === percent)) {
                addKeyframeFrame(percent);
            } else {
                selectFrame(percent);
            }
        });
    }
    
    function selectFrame(percent) {
        selectedFramePercent = percent;
        renderKeyframeTimeline();
        renderKeyframeFrames();
    }

    // ==================== Keyframe Frames Editor ====================
    
    function renderKeyframeFrames() {
        const commonProperties = [
            '', 'opacity', 'transform', 'background-color', 'color', 'width', 'height',
            'top', 'left', 'right', 'bottom', 'margin', 'padding', 'border-radius',
            'box-shadow', 'filter', 'clip-path', 'scale', 'rotate', 'translate', 'skew',
            'visibility', 'z-index', 'font-size', 'letter-spacing', 'line-height', 'text-shadow'
        ];

        const frameEls = keyframeFrames.map((frame, frameIndex) => {
            const frameEl = QSDom.el('div', {
                class: 'preview-keyframe-modal__frame' + (frame.percent === selectedFramePercent ? ' preview-keyframe-modal__frame--selected' : '')
            }, [_renderFrameHeader(frame)]);

            // Properties container
            const propsContainer = QSDom.el('div', { class: 'preview-keyframe-modal__properties' },
                frame.properties.map((prop, propIndex) => _renderFrameProperty(commonProperties, prop, frameIndex, propIndex)));

            // Add property button
            propsContainer.appendChild(QSDom.el('button', {
                type: 'button',
                class: 'preview-keyframe-modal__add-property',
                onclick: () => addKeyframeProperty(frameIndex)
            }, [_icon(QuickSiteUtils.ICON_PATHS.plus, 12), QSPanelWords.t('preview.addKeyframeProperty')]));
            frameEl.appendChild(propsContainer);
            return frameEl;
        });

        // Add frame button at the end
        const addFrameBtn = QSDom.el('button', {
            type: 'button',
            class: 'preview-keyframe-modal__add-frame',
            onclick: () => promptAddFrame()
        }, [_icon(QuickSiteUtils.ICON_PATHS.plus, 14), QSPanelWords.t('preview.addFrame')]);
        keyframeFramesContainer.replaceChildren(...frameEls, addFrameBtn);
    }

    /**
     * A frame's header: its position in percent (any decimal CSS accepts: `12.5%`) and, when
     * there is more than one frame, its ×. A click elsewhere on it selects the frame.
     *
     * The field's `min` of 0 is set on a whole-number position only: a browser that moves a
     * `step="any"` field by 1 with its arrows aligns the result to the step base, which is `min`
     * when there is one, so a decimal position would lose its decimal (12.5 would go to 13).
     * Without `min` the base is the field's value attribute, the frame's position, and the arrows
     * go from 12.5 to 13.5. The change handler keeps a position between 0 and 100.
     */
    function _renderFrameHeader(frame) {
        const percentInput = QSDom.el('input', {
            type: 'number',
            class: 'preview-keyframe-modal__frame-percent-input',
            value: String(frame.percent),
            max: '100',
            step: 'any',
            title: QSPanelWords.t('preview.enterFramePercent'),
            onchange: (e) => {
                const newPercent = parseFloat(e.target.value);
                if (isNaN(newPercent) || newPercent < 0 || newPercent > 100) {
                    e.target.value = frame.percent;
                    return;
                }
                const existingFrame = keyframeFrames.find(f => f.percent === newPercent && f !== frame);
                if (existingFrame) {
                    e.target.value = frame.percent;
                    showNotification(QSPanelWords.t('preview.frameExists'), 'error');
                    return;
                }
                const oldPercent = frame.percent;
                frame.percent = newPercent;
                if (selectedFramePercent === oldPercent) {
                    selectedFramePercent = newPercent;
                }
                keyframeFrames.sort((a, b) => a.percent - b.percent);
                renderKeyframeTimeline();
                renderKeyframeFrames();
            }
        });
        if (Number.isInteger(frame.percent)) {
            percentInput.setAttribute('min', '0');
        }
        const actions = QSDom.el('div', { class: 'preview-keyframe-modal__frame-actions' });
        if (keyframeFrames.length > 1) {
            // The frame leaves the form: nothing is written until Save
            actions.appendChild(QSControls.removeRow(QSPanelWords.t('preview.deleteFrame'), (e) => {
                e.stopPropagation();
                deleteKeyframeFrame(frame.percent);
            }));
        }
        return QSDom.el('div', {
            class: 'preview-keyframe-modal__frame-header',
            onclick: (e) => {
                if (!e.target.closest('input') && !e.target.closest('button')) {
                    selectFrame(frame.percent);
                }
            }
        }, [
            QSDom.el('div', { class: 'preview-keyframe-modal__frame-percent-group' }, [
                percentInput,
                QSDom.el('span', { class: 'preview-keyframe-modal__frame-percent-symbol', text: '%' })
            ]),
            actions
        ]);
    }

    /** One property of a frame: a common property or a custom name, its value, its ×. */
    function _renderFrameProperty(commonProperties, prop, frameIndex, propIndex) {
        const isCommonProp = commonProperties.includes(prop.property);
        const index = { 'data-frame': String(frameIndex), 'data-prop': String(propIndex) };

        const propSelect = QSDom.el('select', Object.assign({ class: 'preview-keyframe-modal__property-select' }, index),
            commonProperties.map(p => {
                const selected = p === '' ? !isCommonProp : prop.property === p;
                return QSDom.el('option', Object.assign({ value: p, text: p === '' ? QSPanelWords.t('preview.customProperty') : p }, selected ? { selected: '' } : {}));
            }));
        const nameInput = QSDom.el('input', Object.assign({
            type: 'text',
            class: 'preview-keyframe-modal__property-name' + (isCommonProp ? ' preview-keyframe-modal__property-name--hidden' : ''),
            value: prop.property || '',
            placeholder: QSPanelWords.t('preview.keyframePropertyName')
        }, index, { 'data-field': 'property' }));
        const valueInput = QSDom.el('input', Object.assign({
            type: 'text',
            class: 'preview-keyframe-modal__property-value',
            value: prop.value || '',
            placeholder: QSPanelWords.t('preview.keyframePropertyValue')
        }, index, { 'data-field': 'value' }));

        propSelect.addEventListener('change', (e) => {
            if (e.target.value === '') {
                nameInput.classList.remove('preview-keyframe-modal__property-name--hidden');
                nameInput.focus();
            } else {
                nameInput.classList.add('preview-keyframe-modal__property-name--hidden');
                nameInput.value = e.target.value;
                keyframeFrames[frameIndex].properties[propIndex].property = e.target.value;
            }
        });

        nameInput.addEventListener('input', (e) => {
            keyframeFrames[frameIndex].properties[propIndex].property = e.target.value;
        });

        valueInput.addEventListener('input', (e) => {
            keyframeFrames[frameIndex].properties[propIndex].value = e.target.value;
        });

        return QSDom.el('div', { class: 'preview-keyframe-modal__property' }, [
            QSDom.el('div', { class: 'preview-keyframe-modal__property-name-group' }, [propSelect, nameInput]),
            QSDom.el('span', { class: 'preview-keyframe-modal__property-colon', text: ':' }),
            valueInput,
            QSControls.removeRow(QSPanelWords.t('preview.deleteKeyframeProperty'), () => deleteKeyframeProperty(frameIndex, propIndex),
                { className: 'preview-keyframe-modal__delete-property' })
        ]);
    }

    async function promptAddFrame() {
        const percent = await QuickSiteUtils.prompt(QSPanelWords.t('preview.enterFramePercent'), { defaultValue: '50' });
        if (percent !== null) {
            const percentNum = parseFloat(percent);
            if (!isNaN(percentNum) && percentNum >= 0 && percentNum <= 100) {
                if (keyframeFrames.find(f => f.percent === percentNum)) {
                    showToast(QSPanelWords.t('preview.frameExists'), 'warning');
                } else {
                    addKeyframeFrame(percentNum);
                }
            } else {
                showToast(QSPanelWords.t('preview.invalidPercent'), 'error');
            }
        }
    }
    
    function addKeyframeFrame(percent) {
        let beforeFrame = null;
        let afterFrame = null;
        
        for (const frame of keyframeFrames) {
            if (frame.percent < percent) {
                beforeFrame = frame;
            } else if (frame.percent > percent && !afterFrame) {
                afterFrame = frame;
            }
        }
        
        const newFrame = {
            percent: percent,
            properties: []
        };
        
        const sourceFrame = beforeFrame || afterFrame || keyframeFrames[0];
        if (sourceFrame) {
            newFrame.properties = sourceFrame.properties.map(p => ({ ...p }));
        } else {
            newFrame.properties = [{ property: 'opacity', value: '1' }];
        }
        
        keyframeFrames.push(newFrame);
        keyframeFrames.sort((a, b) => a.percent - b.percent);
        
        selectedFramePercent = percent;
        renderKeyframeTimeline();
        renderKeyframeFrames();
    }
    
    function deleteKeyframeFrame(percent) {
        if (keyframeFrames.length <= 1) {
            showToast(QSPanelWords.t('preview.cannotDeleteLastFrame'), 'warning');
            return;
        }
        
        keyframeFrames = keyframeFrames.filter(f => f.percent !== percent);
        
        if (selectedFramePercent === percent) {
            selectedFramePercent = keyframeFrames[0].percent;
        }
        
        renderKeyframeTimeline();
        renderKeyframeFrames();
    }
    
    function addKeyframeProperty(frameIndex) {
        keyframeFrames[frameIndex].properties.push({
            property: '',
            value: ''
        });
        renderKeyframeFrames();
        
        setTimeout(() => {
            const inputs = keyframeFramesContainer.querySelectorAll(`.preview-keyframe-modal__property-name[data-frame="${frameIndex}"]`);
            const lastInput = inputs[inputs.length - 1];
            if (lastInput) lastInput.focus();
        }, 0);
    }
    
    function deleteKeyframeProperty(frameIndex, propIndex) {
        if (keyframeFrames[frameIndex].properties.length <= 1) {
            showToast(QSPanelWords.t('preview.cannotDeleteLastProperty'), 'warning');
            return;
        }
        
        keyframeFrames[frameIndex].properties.splice(propIndex, 1);
        renderKeyframeFrames();
    }

    // ==================== Generate/Preview/Save Keyframe ====================
    
    function generateKeyframeCSS(name, frames) {
        let css = `@keyframes ${name} {\n`;
        
        frames.forEach(frame => {
            const percent = frame.percent + '%';
            css += `    ${percent} {\n`;
            
            frame.properties.forEach(prop => {
                if (prop.property && prop.value) {
                    css += `        ${prop.property}: ${prop.value};\n`;
                }
            });
            
            css += `    }\n`;
        });
        
        css += `}`;
        return css;
    }
    
    /**
     * The keyframe editor's step aside while its Preview plays: its layer hidden (true), then shown again with the focus
     * back on Preview animation (false). Escape meanwhile closes the editor (openModal's keys), which stops the preview.
     */
    function stepAsideKeyframe(aside) {
        if (!keyframeDialog) return;
        keyframeDialog.overlay.hidden = aside;
        if (!aside && keyframePreviewBtn) keyframePreviewBtn.focus();
    }

    /**
     * Preview animation: the keyframe as the form holds it, played KEYFRAME_PREVIEW_RUNS times on the selected element
     * (the page's body when none is), the editor stepping aside meanwhile; then the preview stops and the editor comes back.
     */
    function previewKeyframeAnimation() {
        const name = keyframeNameInput.value.trim() || 'preview-temp-animation';
        
        if (keyframeFrames.length === 0) {
            showToast(QSPanelWords.t('preview.noFramesToPreview'), 'warning');
            return;
        }
        
        const keyframeCSS = generateKeyframeCSS(name, keyframeFrames);
        
        try {
            const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
            
            stopKeyframePreviewInIframe();
            
            keyframePreviewStyleElement = iframeDoc.createElement('style');
            keyframePreviewStyleElement.id = 'preview-keyframe-animation-style';
            keyframePreviewStyleElement.textContent = keyframeCSS;
            iframeDoc.head.appendChild(keyframePreviewStyleElement);
            
            // The element selected in the editor: the CSS tool's, where this editor opens (the frame marks it
            // .qs-style-selected, and entering the tool clears the editor's other selection), else that one.
            const selectedStruct = window.PreviewState?.get('selectedStruct');
            const selectedNode = window.PreviewState?.get('selectedNode');
            const targetElement = iframeDoc.querySelector('.qs-style-selected')
                || (selectedStruct && selectedNode != null
                    ? iframeDoc.querySelector(`[data-qs-struct="${CSS.escape(selectedStruct)}"][data-qs-node="${CSS.escape(selectedNode)}"]`)
                    : null)
                || iframeDoc.body;
            
            if (targetElement) {
                const originalAnimation = targetElement.style.animation;
                targetElement.style.animation = `${name} ${KEYFRAME_PREVIEW_RUN_MS}ms ease-in-out ${KEYFRAME_PREVIEW_RUNS}`;
                targetElement.dataset.previewOriginalAnimation = originalAnimation;
                targetElement.dataset.previewAnimating = 'true';

                // Out of the way while it plays: the editor covers the page it previews on. It comes back once the
                // runs are over and a beat has passed, unless it was closed (or previewed again) meanwhile.
                const seq = ++keyframePreviewSeq;
                stepAsideKeyframe(true);
                setTimeout(() => {
                    if (seq !== keyframePreviewSeq || !keyframeDialog) return;
                    stopKeyframePreviewInIframe();
                    stepAsideKeyframe(false);
                }, KEYFRAME_PREVIEW_RUNS * KEYFRAME_PREVIEW_RUN_MS + KEYFRAME_PREVIEW_SETTLE_MS);

                showToast(QSPanelWords.t('preview.previewingAnimation'), 'info');
            }
        } catch (error) {
            console.error('Failed to preview animation:', error);
            showToast(QSPanelWords.t('preview.previewFailed'), 'error');
            // Never leave the author with an editor that vanished.
            stepAsideKeyframe(false);
        }
    }
    
    function stopKeyframePreviewInIframe() {
        try {
            const iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
            
            const existingStyle = iframeDoc.getElementById('preview-keyframe-animation-style');
            if (existingStyle) {
                existingStyle.remove();
            }
            
            const animatingElements = iframeDoc.querySelectorAll('[data-preview-animating="true"]');
            animatingElements.forEach(el => {
                el.style.animation = el.dataset.previewOriginalAnimation || '';
                delete el.dataset.previewOriginalAnimation;
                delete el.dataset.previewAnimating;
            });
            
            keyframePreviewStyleElement = null;
        } catch (error) {
            console.error('Failed to stop preview:', error);
        }
    }
    
    /**
     * The question before a save replaces the keyframe of the same name: its title names the keyframe,
     * its red button says Replace.
     */
    function _askReplaceKeyframe(name) {
        return QuickSiteUtils.confirm(QSPanelWords.t('preview.keyframeExistsConfirm'), {
            title: QSPanelWords.t('preview.keyframeReplaceTitle', { name: name }),
            type: 'danger',
            confirmText: QSPanelWords.t('preview.keyframeReplace')
        });
    }

    async function saveKeyframe() {
        const name = keyframeNameInput.value.trim();
        
        if (!name) {
            showToast(QSPanelWords.t('preview.keyframeNameRequired'), 'error');
            keyframeNameInput.focus();
            return;
        }
        
        if (!/^[a-zA-Z][a-zA-Z0-9_-]*$/.test(name)) {
            showToast(QSPanelWords.t('preview.invalidKeyframeName'), 'error');
            keyframeNameInput.focus();
            return;
        }
        
        let allowOverwrite = keyframeEditorMode === 'edit';
        
        if (keyframeEditorMode === 'create') {
            const existingKeyframe = keyframesData.find(kf => kf.name === name);
            if (existingKeyframe) {
                const confirmOverwrite = await _askReplaceKeyframe(name);
                if (!confirmOverwrite) {
                    keyframeNameInput.focus();
                    keyframeNameInput.select();
                    return;
                }
                allowOverwrite = true;
            }
        }
        
        const validFrames = keyframeFrames.filter(f => 
            f.properties.some(p => p.property && p.value)
        );
        
        if (validFrames.length === 0) {
            showToast(QSPanelWords.t('preview.atLeastOneFrame'), 'error');
            return;
        }
        
        const framesObj = {};
        validFrames.forEach(frame => {
            const key = frame.percent + '%';
            const propsStr = frame.properties
                .filter(p => p.property && p.value)
                .map(p => `${p.property}: ${p.value};`)
                .join(' ');
            framesObj[key] = propsStr;
        });
        
        try {
            stopKeyframePreviewInIframe();
            
            const response = await QuickSiteAdmin.apiRequest('setKeyframes', 'PATCH', {
                name: name,
                frames: framesObj,
                allowOverwrite: allowOverwrite
            });

            const data = response.data || {};
            
            if (data.status === 409) {
                const confirmOverwrite = await _askReplaceKeyframe(name);
                if (confirmOverwrite) {
                    const retryResponse = await QuickSiteAdmin.apiRequest('setKeyframes', 'PATCH', {
                        name: name,
                        frames: framesObj,
                        allowOverwrite: true
                    });
                    const retryData = retryResponse.data || {};
                    if (retryData.status !== 200) {
                        throw new Error(retryData.message || 'Failed to save keyframe');
                    }
                } else {
                    keyframeNameInput.focus();
                    keyframeNameInput.select();
                    return;
                }
            } else if (data.status !== 200) {
                throw new Error(data.message || 'Failed to save keyframe');
            }
            
            showToast(
                keyframeEditorMode === 'create' 
                    ? QSPanelWords.t('preview.keyframeCreated')
                    : QSPanelWords.t('preview.keyframeSaved'),
                'success'
            );
            
            // The list drawn again before the dialog closes, so the focus goes back to the pencil drawn in its place.
            animationsLoaded = false;
            await loadAnimationsTab();
            closeKeyframeModal();

            // Hot-reload CSS to show saved keyframe
            if (window.PreviewState?.hotReloadCss) {
                PreviewState.hotReloadCss();
            } else if (window.PreviewState) {
                PreviewState.reloadPreview();
            }
            
        } catch (error) {
            console.error('Failed to save keyframe:', error);
            showToast(QSPanelWords.t('preview.saveKeyframeFailed'), 'error');
        }
    }
    
    async function deleteKeyframe(keyframeName) {
        if (!(await QuickSiteUtils.confirm('', {
            title: QSPanelWords.t('preview.keyframeDeleteTitle', { name: keyframeName }),
            type: 'danger',
            confirmText: QSPanelWords.t('common.delete')
        }))) {
            return;
        }
        
        try {
            const response = await QuickSiteAdmin.apiRequest('deleteKeyframes', 'DELETE', { name: keyframeName });

            const data = response.data || {};
            
            if (data.status === 200) {
                showToast(QSPanelWords.t('preview.keyframeDeleted'), 'success');
                animationsLoaded = false;
                loadAnimationsTab();
                
                // Hot-reload CSS to reflect keyframe deletion
                if (window.PreviewState?.hotReloadCss) {
                    PreviewState.hotReloadCss();
                } else if (window.PreviewState) {
                    PreviewState.reloadPreview();
                }
            } else {
                throw new Error(data.message || 'Failed to delete keyframe');
            }
        } catch (error) {
            console.error('Failed to delete keyframe:', error);
            showToast(QSPanelWords.t('preview.deleteKeyframeFailed'), 'error');
        }
    }

    // ==================== Apply-keyframe-to-selector ====================
    // Modal that lists every selector in style.css (sourced from
    // PreviewSelectorBrowser's cache, same data the Selectors tab uses),
    // filtered by substring. On confirm, writes `animation: <name> 1s ease;`
    // to the chosen selector via setStyleRule + hot-reloads the iframe.
    // Default value is one-shot (no iteration count); users can refine via
    // Selectors → Edit Styles afterwards.

    const _apply = {
        modal:        null,
        dialog:       null,    // its handle while open (QuickSiteUtils.openModal)
        closeBtn:     null,
        cancelBtn:    null,
        applyBtn:     null,
        nameEl:       null,
        searchInput:  null,
        list:         null,
        keyframe:     null,    // name of the keyframe being applied
        selected:     null,    // the highlighted rule: { selector, mediaQuery, hasRules } (_offeredRules)
        wired:        false
    };

    /** What a write to the rule names: its selector, and its block when it has one (setStyleRule's mediaQuery). */
    function _ruleTarget(rule) {
        return rule.mediaQuery ? { selector: rule.selector, mediaQuery: rule.mediaQuery } : { selector: rule.selector };
    }

    /** The rule as a toast names it: its selector, then its block when it has one. */
    function _ruleLabel(rule) {
        return rule.mediaQuery ? rule.selector + ' (@media ' + rule.mediaQuery + ')' : rule.selector;
    }

    /**
     * The rules Apply keyframe and Add transition offer: what the Selectors tab lists
     * (PreviewSelectorBrowser.getCategorizedSelectors()), each once: the stylesheet's rules, each with its @media
     * block, and the page's tags, classes and ids with no rule yet (`hasRules` false: picking one writes the rule).
     * A selector written inside and outside a block is two rules, and the one picked is the one written
     * (MAINTAINING.md: a rule is a selector and its @media block).
     */
    function _offeredRules() {
        const browser = window.PreviewSelectorBrowser;
        let groups = null;
        try { groups = browser && browser.getCategorizedSelectors ? browser.getCategorizedSelectors() : null; }
        catch (e) { groups = null; }
        if (!groups) return [];
        const rules = [];
        const seen = new Set();
        const add = (entry) => {
            const rule = { selector: entry.selector, mediaQuery: entry.mediaQuery || null, hasRules: entry.hasRules !== false };
            const key = JSON.stringify([rule.selector, rule.mediaQuery]);
            if (!rule.selector || seen.has(key)) return;
            seen.add(key);
            rules.push(rule);
        };
        ['tags', 'classes', 'ids', 'attributes'].forEach((group) => (groups[group] || []).forEach(add));
        Object.keys(groups.media || {}).forEach((query) => (groups.media[query] || []).forEach(add));
        return rules;
    }

    /**
     * One rule of the list (`cls` the dialog's class prefix): a button naming the selector, its @media block, and
     * the Selectors tab's mark when it has no rule yet; a typed selector reads *Use custom:* before it.
     */
    function _renderRuleItem(cls, rule, onPick) {
        const item = QSDom.el('button', {
            type: 'button',
            class: cls + '__item' + (rule.typed ? ' ' + cls + '__item--typed' : ''),
            role: 'option',
            'data-selector': rule.selector
        }, [
            rule.typed ? QSDom.el('span', { class: cls + '__item-typed', text: QSPanelWords.t('preview.useCustomSelector') }) : null,
            QSDom.el('code', { text: rule.selector }),
            rule.mediaQuery ? QSDom.el('span', { class: cls + '__item-mq', text: '@media ' + rule.mediaQuery }) : null,
            !rule.hasRules && !rule.typed ? QSDom.el('span', { class: cls + '__item-new', text: QSPanelWords.t('preview.selectorNoRulesYet') }) : null
        ].filter(Boolean));
        if (rule.mediaQuery) item.dataset.media = rule.mediaQuery;
        item.addEventListener('click', () => onPick(rule, item));
        return item;
    }

    /**
     * The rule list of Apply keyframe and Add transition, filtered by its search: a selector the search holds and no
     * listed rule is offered as a choice of its own (a new rule, the server judging the selector when it is written).
     * The rule picked keeps its mark across a new search.
     */
    function _renderRuleList(listEl, cls, filter, onPick) {
        const rules = _offeredRules();
        const typed = String(filter || '').trim();
        const needle = typed.toLowerCase();
        const matched = needle ? rules.filter((rule) => rule.selector.toLowerCase().indexOf(needle) !== -1) : rules;
        if (typed && !rules.some((rule) => rule.selector === typed && !rule.mediaQuery)) {
            matched.push({ selector: typed, mediaQuery: null, hasRules: false, typed: true });
        }
        if (!matched.length) {
            listEl.replaceChildren(QSDom.el('div', { class: cls + '__empty', text: QSPanelWords.t('preview.applyKeyframeNoSelectors') }));
            return;
        }
        const picked = cls === 'apply-keyframe-modal' ? _apply.selected : _wizard.selectedRule;
        listEl.replaceChildren(...matched.map((rule) => {
            const item = _renderRuleItem(cls, rule, onPick);
            if (picked && picked.selector === rule.selector && (picked.mediaQuery || null) === rule.mediaQuery) {
                item.classList.add(cls + '__item--selected');
            }
            return item;
        }));
    }

    function initApplyKeyframeModal() {
        if (_apply.wired) return;
        _apply.modal       = document.getElementById('apply-keyframe-modal');
        _apply.closeBtn    = document.getElementById('apply-keyframe-modal-close');
        _apply.cancelBtn   = document.getElementById('apply-keyframe-modal-cancel');
        _apply.applyBtn    = document.getElementById('apply-keyframe-modal-apply');
        _apply.nameEl      = document.getElementById('apply-keyframe-modal-name');
        _apply.searchInput = document.getElementById('apply-keyframe-modal-search');
        _apply.list        = document.getElementById('apply-keyframe-modal-list');
        if (!_apply.modal) return;

        _apply.closeBtn   && _apply.closeBtn.addEventListener('click', closeApplyKeyframeModal);
        _apply.cancelBtn  && _apply.cancelBtn.addEventListener('click', closeApplyKeyframeModal);
        _apply.searchInput && _apply.searchInput.addEventListener('input', () => {
            renderApplyKeyframeList(_apply.searchInput.value);
        });
        _apply.searchInput && _apply.searchInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && _apply.selected) {
                e.preventDefault();
                submitApplyKeyframe();
            }
        });
        _apply.applyBtn && _apply.applyBtn.addEventListener('click', submitApplyKeyframe);
        _apply.wired = true;
    }

    async function applyKeyframeToSelector(keyframeName) {
        initApplyKeyframeModal();
        if (!_apply.modal) return;
        _apply.keyframe = keyframeName;
        _apply.selected = null;
        if (_apply.nameEl) _apply.nameEl.textContent = '@keyframes ' + keyframeName;
        if (_apply.searchInput) _apply.searchInput.value = '';
        if (_apply.applyBtn) _apply.applyBtn.disabled = true;
        // Show modal first with a loading placeholder — the selector cache
        // is lazy-loaded on first Selectors-tab visit; if the user jumped
        // straight from Motion → Apply without going through Selectors,
        // we need to fetch the data before rendering. Otherwise the list
        // would show the "No selectors yet" empty state spuriously.
        // The panel's one modal: Escape, the backdrop, the × and Cancel close it through closeApplyKeyframeModal();
        // the focus goes to the search at once (the list loads under it), and back to the Apply button.
        if (!_apply.dialog) {
            _apply.dialog = QuickSiteUtils.openModal(_apply.modal, {
                focusable: () => QuickSiteUtils.focusables(_apply.modal),
                first: _apply.searchInput,
                dismiss: closeApplyKeyframeModal
            });
        }
        if (_apply.list) {
            _apply.list.replaceChildren();
            const loading = document.createElement('div');
            loading.className = 'apply-keyframe-modal__empty';
            loading.textContent = QSPanelWords.t('common.loading');
            _apply.list.appendChild(loading);
        }
        await ensureSelectorsLoaded();
        if (!_apply.dialog) return;
        renderApplyKeyframeList(_apply.searchInput ? _apply.searchInput.value : '');
    }

    async function ensureSelectorsLoaded() {
        if (!window.PreviewSelectorBrowser) return;
        const loadedFn = PreviewSelectorBrowser.isLoaded;
        if (loadedFn && loadedFn()) return;
        if (PreviewSelectorBrowser.loadData) {
            try { await PreviewSelectorBrowser.loadData(); }
            catch (e) { /* renderApplyKeyframeList will show empty state */ }
        }
    }

    function closeApplyKeyframeModal() {
        if (!_apply.modal) return;
        if (_apply.dialog) {
            _apply.dialog.close();
            _apply.dialog = null;
        }
        _apply.keyframe = null;
        _apply.selected = null;
    }

    function renderApplyKeyframeList(filter) {
        if (!_apply.list) return;
        _renderRuleList(_apply.list, 'apply-keyframe-modal', filter, selectApplyKeyframeItem);
        // A pick the new list no longer shows is dropped, and Apply waits for another.
        if (_apply.selected && !_apply.list.querySelector('.apply-keyframe-modal__item--selected')) {
            _apply.selected = null;
            if (_apply.applyBtn) _apply.applyBtn.disabled = true;
        }
    }

    function selectApplyKeyframeItem(rule, itemEl) {
        // Clear previous highlight
        _apply.list.querySelectorAll('.apply-keyframe-modal__item--selected')
            .forEach(el => el.classList.remove('apply-keyframe-modal__item--selected'));
        itemEl.classList.add('apply-keyframe-modal__item--selected');
        _apply.selected = rule;
        if (_apply.applyBtn) _apply.applyBtn.disabled = false;
    }

    async function submitApplyKeyframe() {
        if (!_apply.keyframe || !_apply.selected) return;
        const keyframe = _apply.keyframe;
        const rule = _apply.selected;
        const selector = _ruleLabel(rule);
        if (_apply.applyBtn) _apply.applyBtn.disabled = true;
        try {
            // Sensible defaults — one-shot at 1s with `ease`. Users can fine-tune
            // via Selectors → Edit Styles, where the full animation shorthand is
            // editable. The rule picked is the one written, its @media block included.
            const body = Object.assign(_ruleTarget(rule), {
                styles:   'animation: ' + keyframe + ' 1s ease;'
            });
            let ok = false;
            let errMsg = '';
            const result = await QuickSiteAdmin.apiRequest('setStyleRule', 'PATCH', body);
            ok = !!result.ok;
            errMsg = (result.data && (result.data.message || result.data.error)) || '';
            if (!ok) throw new Error(errMsg || QSPanelWords.t('common.unknownError'));

            showToast(QSPanelWords.t('preview.applyKeyframeAdded', { name: keyframe, selector: selector }), 'success');

            // Refresh the Selectors / Motion caches so the new animation
            // shows up under "Animations" in this same tab + any selector
            // listings elsewhere.
            if (window.PreviewSelectorBrowser && PreviewSelectorBrowser.reset) {
                PreviewSelectorBrowser.reset();
            }
            // The list drawn again before the dialog closes, so the focus goes back to the Apply button drawn in its place.
            animationsLoaded = false;
            await loadAnimationsTab();
            closeApplyKeyframeModal();

            // Live preview — the iframe needs to pick up the new animation
            // rule from style.css.
            if (window.PreviewState && PreviewState.hotReloadCss) {
                PreviewState.hotReloadCss();
            }
        } catch (err) {
            showToast(QSPanelWords.t('preview.applyKeyframeError', { error: (err && err.message) || '' }), 'error');
            if (_apply.applyBtn) _apply.applyBtn.disabled = false;
        }
    }

    // ==================== Used-by + remove ====================
    // The Apply flow has an inverse: from a keyframe, see which selectors
    // are using it and remove the `animation:` property from any of them.
    // The data is already in `animatedSelectorsData.animations`
    // (parsed[].name carries the keyframe name) — no extra fetch needed.

    function computeKeyframeUsersMap() {
        const map = {};
        const animations = (animatedSelectorsData && animatedSelectorsData.animations) || [];
        animations.forEach(item => {
            const sel = item.baseSelector || item.selector;
            if (!sel) return;
            const parsedArr = Array.isArray(item.parsed) ? item.parsed : [];
            parsedArr.forEach(p => {
                if (!p || !p.name) return;
                if (!map[p.name]) map[p.name] = [];
                // De-duplicate — a selector with two animations referencing
                // the same keyframe shouldn't appear twice in this list.
                if (map[p.name].indexOf(sel) === -1) map[p.name].push(sel);
            });
        });
        return map;
    }

    async function removeKeyframeFromSelector(keyframeName, selector) {
        if (!(await QuickSiteUtils.confirm('', {
            title: QSPanelWords.t('preview.keyframeRemoveConfirm', { selector: selector }),
            type: 'danger',
            confirmText: QSPanelWords.t('common.remove')
        }))) return;

        try {
            // Empty styles + removeProperties:['animation'] tells setStyleRule
            // to strip the `animation` declaration while leaving every other
            // declaration on the rule untouched. The whole rule is removed
            // server-side only if the resulting declaration list is empty.
            const body = {
                selector: selector,
                styles: '',
                removeProperties: ['animation']
            };
            let ok = false;
            let errMsg = '';
            const result = await QuickSiteAdmin.apiRequest('setStyleRule', 'PATCH', body);
            ok = !!result.ok;
            errMsg = (result.data && (result.data.message || result.data.error)) || '';
            if (!ok) throw new Error(errMsg || QSPanelWords.t('common.unknownError'));

            showToast(QSPanelWords.t('preview.keyframeRemoved', { selector: selector }), 'success');

            // Refresh: animatedSelectorsData feeds the users map; reload it
            // so the badge count drops + the row disappears.
            if (window.PreviewSelectorBrowser && PreviewSelectorBrowser.reset) {
                PreviewSelectorBrowser.reset();
            }
            animationsLoaded = false;
            loadAnimationsTab();

            // Live preview: iframe re-fetches style.css.
            if (window.PreviewState && PreviewState.hotReloadCss) {
                PreviewState.hotReloadCss();
            }
        } catch (err) {
            showToast(QSPanelWords.t('preview.keyframeRemoveError', { error: (err && err.message) || '' }), 'error');
        }
    }

    // ==================== Transition Wizard ====================
    // "+ Add transition" → modal. Pick a selector, a property (preset chips
    // + free-text), duration, easing (via QSEasingPicker), delay. Submit
    // writes `transition: <prop> <dur>ms <ease> <delay>ms` via setStyleRule.
    // If the selected selector already has a transition, pre-fill from
    // animatedSelectorsData.transitions[].parsed[0] + show a "will overwrite"
    // hint. No new server fetch — same cache the rest of Motion tab uses.

    const _wizard = {
        modal:         null,
        dialog:        null,   // its handle while open (QuickSiteUtils.openModal)
        closeBtn:      null,
        cancelBtn:     null,
        submitBtn:     null,
        selectorSearch: null,
        selectorList:  null,
        existingHint:  null,
        propertyChips: null,
        propertyInput: null,
        durationInput: null,
        delayInput:    null,
        easingBtn:     null,
        easingValueEl: null,
        previewEl:     null,
        // State
        selectedRule: null,    // { selector, mediaQuery, hasRules } (_offeredRules)
        readSeq:     0,        // the rule read last: a slower answer for an earlier pick is dropped
        property:    'opacity',
        duration:    300,
        easing:      'ease',
        delay:       0,
        existingTransition: false,
        wired: false
    };

    function initTransitionWizard() {
        if (_wizard.wired) return;
        _wizard.modal          = document.getElementById('add-transition-modal');
        _wizard.closeBtn       = document.getElementById('add-transition-modal-close');
        _wizard.cancelBtn      = document.getElementById('add-transition-modal-cancel');
        _wizard.submitBtn      = document.getElementById('add-transition-modal-submit');
        _wizard.selectorSearch = document.getElementById('add-transition-selector-search');
        _wizard.selectorList   = document.getElementById('add-transition-selector-list');
        _wizard.existingHint   = document.getElementById('add-transition-existing-hint');
        _wizard.propertyChips  = document.getElementById('add-transition-property-chips');
        _wizard.propertyInput  = document.getElementById('add-transition-property-input');
        _wizard.durationInput  = document.getElementById('add-transition-duration');
        _wizard.delayInput     = document.getElementById('add-transition-delay');
        _wizard.easingBtn      = document.getElementById('add-transition-easing-btn');
        _wizard.easingValueEl  = document.getElementById('add-transition-easing-value');
        _wizard.previewEl      = document.getElementById('add-transition-preview-value');
        if (!_wizard.modal) return;

        _wizard.closeBtn  && _wizard.closeBtn .addEventListener('click', closeTransitionWizard);
        _wizard.cancelBtn && _wizard.cancelBtn.addEventListener('click', closeTransitionWizard);
        _wizard.submitBtn && _wizard.submitBtn.addEventListener('click', submitTransitionWizard);

        _wizard.selectorSearch && _wizard.selectorSearch.addEventListener('input', () => {
            renderWizardSelectorList(_wizard.selectorSearch.value);
        });

        // Property chips: clicking sets the active chip + property + clears input.
        _wizard.propertyChips && _wizard.propertyChips.querySelectorAll('[data-property]').forEach(chip => {
            chip.addEventListener('click', () => {
                _wizard.property = chip.dataset.property;
                if (_wizard.propertyInput) _wizard.propertyInput.value = '';
                refreshWizardChips();
                updateWizardPreview();
            });
        });
        // Free-text input: typing deselects chips + sets property.
        _wizard.propertyInput && _wizard.propertyInput.addEventListener('input', () => {
            _wizard.property = (_wizard.propertyInput.value || '').trim();
            refreshWizardChips();
            updateWizardPreview();
        });

        _wizard.durationInput && _wizard.durationInput.addEventListener('input', () => {
            const v = parseInt(_wizard.durationInput.value, 10);
            _wizard.duration = isFinite(v) ? Math.max(0, v) : 0;
            updateWizardPreview();
        });
        _wizard.delayInput && _wizard.delayInput.addEventListener('input', () => {
            const v = parseInt(_wizard.delayInput.value, 10);
            _wizard.delay = isFinite(v) ? Math.max(0, v) : 0;
            updateWizardPreview();
        });

        _wizard.easingBtn && _wizard.easingBtn.addEventListener('click', () => {
            if (!window.QSEasingPicker) return;
            QSEasingPicker.open({
                value:  _wizard.easing,
                onConfirm: (newValue) => {
                    _wizard.easing = newValue;
                    if (_wizard.easingValueEl) _wizard.easingValueEl.textContent = newValue;
                    updateWizardPreview();
                }
            });
        });

        _wizard.wired = true;
    }

    async function openTransitionWizard() {
        initTransitionWizard();
        if (!_wizard.modal) return;
        // Reset form to defaults each open.
        _wizard.selectedRule = null;
        _wizard.readSeq++;
        _wizard.property = 'opacity';
        _wizard.duration = 300;
        _wizard.easing   = 'ease';
        _wizard.delay    = 0;
        _wizard.existingTransition = false;
        if (_wizard.selectorSearch) _wizard.selectorSearch.value = '';
        if (_wizard.propertyInput)  _wizard.propertyInput.value  = '';
        if (_wizard.durationInput)  _wizard.durationInput.value  = '300';
        if (_wizard.delayInput)     _wizard.delayInput.value     = '0';
        if (_wizard.easingValueEl)  _wizard.easingValueEl.textContent = 'ease';
        if (_wizard.existingHint)   _wizard.existingHint.hidden = true;
        if (_wizard.submitBtn)      _wizard.submitBtn.disabled = true;
        refreshWizardChips();
        updateWizardPreview();
        // The panel's one modal: Escape, the backdrop, the × and Cancel close it through closeTransitionWizard(); the
        // focus goes to the selector search at once (the list loads under it), and back to + Add transition. The
        // easing picker opens in a second layer above it.
        if (!_wizard.dialog) {
            _wizard.dialog = QuickSiteUtils.openModal(_wizard.modal, {
                focusable: () => QuickSiteUtils.focusables(_wizard.modal),
                first: _wizard.selectorSearch,
                dismiss: closeTransitionWizard
            });
        }
        // Selector list shows "Loading…" until the cache is ready.
        if (_wizard.selectorList) {
            _wizard.selectorList.replaceChildren();
            const loading = document.createElement('div');
            loading.className = 'add-transition-modal__empty';
            loading.textContent = QSPanelWords.t('common.loading');
            _wizard.selectorList.appendChild(loading);
        }
        await ensureSelectorsLoaded();
        if (!_wizard.dialog) return;
        renderWizardSelectorList(_wizard.selectorSearch ? _wizard.selectorSearch.value : '');
    }

    function closeTransitionWizard() {
        if (_wizard.dialog) {
            _wizard.dialog.close();
            _wizard.dialog = null;
        }
    }

    function renderWizardSelectorList(filter) {
        if (!_wizard.selectorList) return;
        _renderRuleList(_wizard.selectorList, 'add-transition-modal', filter, selectWizardSelector);
    }

    /**
     * A rule picked: the rule itself is read, its @media block included, and a transition it holds fills the form
     * and shows the overwrite hint. Save waits for the read, so it never writes over a transition the hint did not name.
     */
    async function selectWizardSelector(rule, itemEl) {
        _wizard.selectorList.querySelectorAll('.add-transition-modal__item--selected')
            .forEach(el => el.classList.remove('add-transition-modal__item--selected'));
        itemEl.classList.add('add-transition-modal__item--selected');
        _wizard.selectedRule = rule;
        const seq = ++_wizard.readSeq;
        if (_wizard.submitBtn) _wizard.submitBtn.disabled = true;

        const existing = await readRuleTransition(rule);
        if (seq !== _wizard.readSeq) return;
        _wizard.existingTransition = !!existing;
        if (existing) applyExistingTransition(existing);
        if (_wizard.existingHint) _wizard.existingHint.hidden = !existing;

        if (_wizard.submitBtn) _wizard.submitBtn.disabled = false;
        updateWizardPreview();
    }

    /**
     * The first transition a rule holds ({ property, duration, delay, timing }, the Animate tool's parser), or null
     * when it holds none or cannot be read. The rule is read itself (getStyleRule with its block): the Motion tab's
     * lists hold no rule inside @media.
     */
    async function readRuleTransition(rule) {
        if (!window.PreviewTransitionEditor || !PreviewTransitionEditor.parseTransitionList
            || !window.PreviewState || !PreviewState.utils) return null;
        try {
            const response = await QuickSiteAdmin.apiRequest('getStyleRule', 'GET', null,
                QuickSiteAdmin.styleRuleSegments(rule.selector, rule.mediaQuery));
            const answer = (response && response.data) || {};
            const styles = answer.status === 200 && answer.data ? answer.data.styles : '';
            const declared = PreviewState.utils.parseStylesString(styles || '').transition;
            const items = declared ? PreviewTransitionEditor.parseTransitionList(declared) : [];
            return items.length ? items[0] : null;
        } catch (e) {
            return null;
        }
    }

    function applyExistingTransition(parsed) {
        // parsed: { property, duration, timing, delay } (parseTransitionList) — durations
        // are CSS strings like "1s" or "300ms"; normalise to ms numbers.
        if (parsed.property) {
            _wizard.property = parsed.property;
            // Match a chip if possible, otherwise drop the value into the input.
            const knownChips = ['opacity', 'transform', 'color', 'background-color', 'border-color', 'box-shadow', 'all'];
            if (knownChips.indexOf(parsed.property) !== -1) {
                if (_wizard.propertyInput) _wizard.propertyInput.value = '';
            } else if (_wizard.propertyInput) {
                _wizard.propertyInput.value = parsed.property;
            }
            refreshWizardChips();
        }
        if (parsed.duration) {
            _wizard.duration = cssTimeToMs(parsed.duration);
            if (_wizard.durationInput) _wizard.durationInput.value = String(_wizard.duration);
        }
        if (parsed.timing) {
            _wizard.easing = parsed.timing;
            if (_wizard.easingValueEl) _wizard.easingValueEl.textContent = parsed.timing;
        }
        if (parsed.delay) {
            _wizard.delay = cssTimeToMs(parsed.delay);
            if (_wizard.delayInput) _wizard.delayInput.value = String(_wizard.delay);
        }
    }

    // Converts CSS time tokens ('1s' / '300ms') to integer ms.
    function cssTimeToMs(t) {
        if (t == null) return 0;
        const s = String(t).trim();
        const m = s.match(/^([\d.]+)\s*(ms|s)?$/i);
        if (!m) return 0;
        const num = parseFloat(m[1]);
        if (!isFinite(num)) return 0;
        return ((m[2] || 'ms').toLowerCase() === 's') ? Math.round(num * 1000) : Math.round(num);
    }

    function refreshWizardChips() {
        if (!_wizard.propertyChips) return;
        const chips = _wizard.propertyChips.querySelectorAll('[data-property]');
        const inputVal = (_wizard.propertyInput && _wizard.propertyInput.value || '').trim();
        chips.forEach(chip => {
            // Active iff property matches AND input is empty (input wins when populated)
            const active = !inputVal && chip.dataset.property === _wizard.property;
            chip.classList.toggle('add-transition-modal__chip--active', active);
        });
    }

    function effectivePropertyName() {
        const inputVal = (_wizard.propertyInput && _wizard.propertyInput.value || '').trim();
        return inputVal || _wizard.property || '';
    }

    function updateWizardPreview() {
        if (!_wizard.previewEl) return;
        const prop = effectivePropertyName() || '<property>';
        const value = buildTransitionValue(prop);
        _wizard.previewEl.textContent = 'transition: ' + value + ';';
    }

    function buildTransitionValue(prop) {
        const parts = [prop, _wizard.duration + 'ms', _wizard.easing];
        if (_wizard.delay && _wizard.delay > 0) parts.push(_wizard.delay + 'ms');
        return parts.join(' ');
    }

    async function submitTransitionWizard() {
        if (!_wizard.selectedRule) {
            showToast(QSPanelWords.t('preview.addTransitionSelectorRequired'), 'warning');
            return;
        }
        const prop = effectivePropertyName();
        if (!prop) {
            showToast(QSPanelWords.t('preview.addTransitionPropertyRequired'), 'warning');
            return;
        }
        const value = buildTransitionValue(prop);
        const rule = _wizard.selectedRule;
        const selector = _ruleLabel(rule);
        if (_wizard.submitBtn) _wizard.submitBtn.disabled = true;
        try {
            // The rule picked is the one written, its @media block included.
            const body = Object.assign(_ruleTarget(rule), {
                styles:   'transition: ' + value + ';'
            });
            let ok = false;
            let errMsg = '';
            const result = await QuickSiteAdmin.apiRequest('setStyleRule', 'PATCH', body);
            ok = !!result.ok;
            errMsg = (result.data && (result.data.message || result.data.error)) || '';
            if (!ok) throw new Error(errMsg || QSPanelWords.t('common.unknownError'));

            showToast(QSPanelWords.t('preview.addTransitionAdded', { selector: selector }), 'success');

            // Refresh the data + iframe so the new transition surfaces in
            // the Transitions group and any visible elements pick it up.
            if (window.PreviewSelectorBrowser && PreviewSelectorBrowser.reset) {
                PreviewSelectorBrowser.reset();
            }
            // The list drawn again before the dialog closes, so the focus goes back to + Add transition drawn in its place.
            animationsLoaded = false;
            await loadAnimationsTab();
            closeTransitionWizard();
            if (window.PreviewState && PreviewState.hotReloadCss) {
                PreviewState.hotReloadCss();
            }
        } catch (err) {
            showToast(QSPanelWords.t('preview.addTransitionError', { error: (err && err.message) || '' }), 'error');
            if (_wizard.submitBtn) _wizard.submitBtn.disabled = false;
        }
    }

    // ==================== Public API ====================

    window.PreviewStyleMotion = {
        init: init,
        load: loadAnimationsTab,
        isLoaded: function() { return animationsLoaded; },
        reset: function() {
            animationsLoaded = false;
            keyframesData = [];
            animatedSelectorsData = { transitions: [], animations: [], triggersWithoutTransition: [] };
        },
        getKeyframesData: function() { return keyframesData; },
        getAnimatedSelectorsData: function() { return animatedSelectorsData; },
        openAnimationPreviewModal: previewKeyframe
    };

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();
