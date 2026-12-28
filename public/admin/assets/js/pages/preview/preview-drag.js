/**
 * Preview Drag Module
 *
 * Manages the drag-and-drop element reordering tool in the Visual Editor.
 *
 * Features:
 * - Drag mode UI state (lock/undo/redo/nav buttons)
 * - Element move API persistence via moveNode command
 * - Undo/redo and element navigation forwarded to the page
 * - Keyboard shortcuts (Ctrl+Z / Ctrl+Y in drag mode)
 *
 * The page makes a move, an undo or a redo itself and asks this module to save it (elementMoved); answered no, it takes
 * that very move back. What else the page says of the tool is heard here too, through the same bridge.
 *
 * Dependencies:
 * - window.EditorBridge  (send, on)                             — loaded before this file
 * - window.PreviewState  (utils.parseStruct, reloadPreview)     — loaded before this file
 * - window.QSPanelWords  (the panel's words)                    — loaded first on every page
 * - window.QuickSiteAdmin (apiRequest, showToast)               — loaded before this file
 *
 * Public API (window.PreviewDrag):
 *   init()                              — query DOM refs and bind button events
 *   onModeEnter()                       — called by preview.js when switching to drag mode
 *   handleKeydown(e)                    — called from keydown handler; returns true if consumed
 *   setShowContextualInfo(fn)           — inject showContextualInfo callback from preview.js
 *   setUpdateGlobalElementInfo(fn)      — inject updateGlobalElementInfo callback from preview.js
 */
(function () {
    'use strict';

    // ==================== DOM refs (set in init) ====================

    let dragDefault   = null;
    let dragInfo      = null;
    let dragLockBtn   = null;
    let dragUndoBtn   = null;
    let dragRedoBtn   = null;
    let dragHint      = null;
    let dragNavParent = null;
    let dragNavPrev   = null;
    let dragNavNext   = null;
    let dragNavChild  = null;

    // ==================== Injected callbacks ====================

    let showContextualInfoFn       = null;
    let updateGlobalElementInfoFn  = null;

    // ==================== Internal helpers ====================

    function showToast(message, type) {
        if (window.QuickSiteAdmin && QuickSiteAdmin.showToast) {
            QuickSiteAdmin.showToast(message, type);
        } else {
            console.log('[PreviewDrag][Toast]', type, message);
        }
    }

    function parseStruct(struct) {
        if (window.PreviewState) {
            return PreviewState.utils.parseStruct(struct);
        }
        return null;
    }

    /** An error toast: the word "Error: {message}" around what went wrong. */
    function showError(message) {
        showToast(QSPanelWords.t('preview.errorDetail', { error: message }), 'error');
    }

    // ==================== Element Move Handler ====================

    /**
     * Save an element's move, made in the page already: a drop, or its undo or redo (move.move).
     * @returns {Promise<{saved: boolean}>} the page's answer: it numbers its nodes again after a yes, and takes the
     *     move back after a no.
     */
    async function handleElementMoved(move) {
        console.log('[PreviewDrag] Element moved:', move);

        // A structure's own root has an empty node: it neither moves nor takes an element beside it.
        if (!move.source || !move.target) {
            console.error('[PreviewDrag] Invalid move data:', move);
            showError(QSPanelWords.t('preview.elementMoveInvalid'));
            return { saved: false };
        }

        const structInfo = parseStruct(move.struct);
        if (!structInfo || !structInfo.type) {
            showError(QSPanelWords.t('preview.invalidStructureType'));
            return { saved: false };
        }

        try {
            const params = {
                type:         structInfo.type,
                sourceNodeId: move.source,
                targetNodeId: move.target,
                position:     move.position     // 'before', 'after' or 'inside-end' (the last child)
            };
            if (structInfo.name) {
                params.name = structInfo.name;
            }

            console.log('[PreviewDrag] Moving node:', params);
            const result = await QuickSiteAdmin.apiRequest('moveNode', 'PATCH', params);

            if (!result.ok) {
                throw new Error(
                    PreviewRepeat.refusal(result) || result.data?.message || result.data?.data?.message || QSPanelWords.t('preview.elementMoveFailed')
                );
            }
        } catch (error) {
            console.error('[PreviewDrag] Move error:', error);
            showError(error.message);
            return { saved: false };
        }

        showToast(
            move.move === 'undo' ? QSPanelWords.t('preview.elementMoveUndone')
                : move.move === 'redo' ? QSPanelWords.t('preview.elementMoveRedone')
                    : QSPanelWords.t('preview.elementMoved'),
            'success'
        );
        console.log('[PreviewDrag] Move saved successfully');

        // Live data: what the element shows is its repeat's first entry, which only the server knows.
        if (move.repeatScopeChanged) window.PreviewState?.reloadPreview();

        return { saved: true };
    }

    // ==================== Mode Enter ====================

    /**
     * Reset drag UI to its default state: called by preview.js when setMode('drag') is invoked, and
     * when a page starts in the tool.
     */
    function onModeEnter() {
        if (dragDefault) dragDefault.style.display = '';
        if (dragInfo)    dragInfo.style.display    = 'none';
        if (dragHint)    dragHint.textContent       = QSPanelWords.t('preview.dragSelectHint');
        if (dragLockBtn) dragLockBtn.classList.remove('preview-sidebar-tool-option--active');
    }

    // ==================== What the Page Says ====================

    /** The four navigation buttons: each open when the element has somewhere to go that way. */
    function offerNavigation(place) {
        if (dragNavParent) dragNavParent.disabled = !place.hasParent;
        if (dragNavPrev)   dragNavPrev.disabled   = !place.hasPrevSibling;
        if (dragNavNext)   dragNavNext.disabled   = !place.hasNextSibling;
        if (dragNavChild)  dragNavChild.disabled  = !place.hasChildren;
    }

    /** Undo and Redo: each open when the page holds a move for it. */
    function offerHistory(history) {
        if (dragUndoBtn) dragUndoBtn.disabled = (history.undoCount === 0);
        if (dragRedoBtn) dragRedoBtn.disabled = (history.redoCount === 0);
    }

    /** No element locked: the lock button off, and the hint that goes with it. */
    function showUnlocked() {
        if (dragLockBtn) dragLockBtn.classList.remove('preview-sidebar-tool-option--active');
        if (dragHint)    dragHint.textContent = QSPanelWords.t('preview.dragSelectHint');
    }

    EditorBridge.on('elementMoved', handleElementMoved);

    EditorBridge.on('dragStarted', function (element) {
        if (showContextualInfoFn) showContextualInfoFn(element);
    });

    EditorBridge.on('dragElementSelected', function (element) {
        if (dragDefault) dragDefault.style.display = 'none';
        if (dragInfo)    dragInfo.style.display    = '';
        offerNavigation(element);
        showUnlocked();
        if (updateGlobalElementInfoFn) updateGlobalElementInfoFn(element);
    });

    EditorBridge.on('dragElementLocked', function (lock) {
        if (dragLockBtn) dragLockBtn.classList.toggle('preview-sidebar-tool-option--active', lock.persistent);
        if (dragHint)    dragHint.textContent = QSPanelWords.t('preview.dragLockedHint');
        offerNavigation({}); // a locked element stays the one selected
    });

    EditorBridge.on('dragElementUnlocked', function (place) {
        showUnlocked();
        offerNavigation(place);
    });

    EditorBridge.on('dragElementDeselected', onModeEnter);

    EditorBridge.on('dragStackUpdate', offerHistory);

    EditorBridge.on('dragModeReady', function (history) {
        offerHistory(history);
        onModeEnter(); // a page that starts holds no selection and no lock
    });

    // ==================== Keyboard Handling ====================

    /**
     * Handle keydown events when the editor is in drag mode.
     * @returns {boolean} true if the event was consumed.
     */
    function handleKeydown(e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 'z' && !e.shiftKey) {
            e.preventDefault();
            EditorBridge.send('dragUndo');
            return true;
        }
        if ((e.ctrlKey || e.metaKey) && (e.key === 'y' || (e.key === 'z' && e.shiftKey))) {
            e.preventDefault();
            EditorBridge.send('dragRedo');
            return true;
        }
        return false;
    }

    // ==================== Init ====================

    function init() {
        // Query drag DOM references
        dragDefault   = document.getElementById('contextual-drag-default');
        dragInfo      = document.getElementById('contextual-drag-info');
        dragLockBtn   = document.getElementById('preview-drag-lock');
        dragUndoBtn   = document.getElementById('preview-drag-undo');
        dragRedoBtn   = document.getElementById('preview-drag-redo');
        dragHint      = document.getElementById('preview-drag-hint');
        dragNavParent = document.getElementById('ctx-drag-nav-parent');
        dragNavPrev   = document.getElementById('ctx-drag-nav-prev');
        dragNavNext   = document.getElementById('ctx-drag-nav-next');
        dragNavChild  = document.getElementById('ctx-drag-nav-child');

        // Bind toolbar button events (forwarded to the page)
        if (dragLockBtn) dragLockBtn.addEventListener('click', function () { EditorBridge.send('dragToggleLock'); });
        if (dragUndoBtn) dragUndoBtn.addEventListener('click', function () { EditorBridge.send('dragUndo'); });
        if (dragRedoBtn) dragRedoBtn.addEventListener('click', function () { EditorBridge.send('dragRedo'); });
        if (dragNavParent) dragNavParent.addEventListener('click', function () { EditorBridge.send('dragNavParent'); });
        if (dragNavPrev)   dragNavPrev.addEventListener('click',   function () { EditorBridge.send('dragNavPrev'); });
        if (dragNavNext)   dragNavNext.addEventListener('click',   function () { EditorBridge.send('dragNavNext'); });
        if (dragNavChild)  dragNavChild.addEventListener('click',  function () { EditorBridge.send('dragNavChild'); });

        console.log('[PreviewDrag] Initialized');
    }

    // ==================== Public API ====================

    window.PreviewDrag = {
        init: init,
        onModeEnter: onModeEnter,
        handleKeydown: handleKeydown,

        // Dependency injection — called by preview.js during its init
        setShowContextualInfo:      function (fn) { showContextualInfoFn      = fn; },
        setUpdateGlobalElementInfo: function (fn) { updateGlobalElementInfoFn = fn; }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    console.log('[PreviewDrag] Module loaded');
})();
