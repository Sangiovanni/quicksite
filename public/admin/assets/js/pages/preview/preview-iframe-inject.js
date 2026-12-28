/**
 * QuickSite Visual Editor — the editor's part inside the page its frame shows: the outlines, a selection, a move, a text
 * edited in place, and what the panel asks the page or has it show.
 *
 * The page loads it itself. In the editor's version of a page (`_editor=1`) the server writes three tags in the <head>
 * (qs_surface_b_editor_tags(), surfaceB.php): this script's names the panel. It runs before anything of the page is drawn,
 * so no link is followed before the editor has its hands on them. The panel never reaches into the page: the two exchange
 * messages, whose one shape, whose start and whose checks are written in core/editor-bridge.js, the panel's side.
 *
 * It obeys its own parent, at the panel's origin, the types of HANDLERS and the modes of MODES, and nothing else. In a tab of
 * its own it has no parent and does nothing. It shares the page with the site's own scripts, which can hear what it hears and
 * say what it says: it is told nothing a reader of the page may not know, and it writes no word of the site in the console.
 */
(function() {
    'use strict';

    if (window.parent === window) return;

    // ===== THE CHANNEL =====

    const CHANNEL = 'editor';
    const VERSION = 1;
    /** The panel's origin, from an address the server wrote on this script's own tag. */
    const PANEL_ORIGIN = new URL(document.currentScript.getAttribute('data-qs-panel'), window.location.href).origin;
    /** This page's own mark: the panel tells one page from the next by it. */
    const PAGE = Array.from(window.crypto.getRandomValues(new Uint32Array(3)), n => n.toString(36)).join('');
    const MODES = new Set(['select', 'drag', 'text', 'style', 'js', 'add', 'translation']);

    let epoch = null;           // the panel's number for this page, from its hello; nothing but `ready` is said before
    let loaded = false;         // the page has loaded: it may say it is ready
    let lastId = 0;
    const waiting = new Map();  // this page's questions with no answer yet: id -> resolve

    function post(type, data, more) {
        if (epoch === null && type !== 'ready') return;
        window.parent.postMessage(
            Object.assign({ qs: CHANNEL, v: VERSION, epoch: epoch, type: type, data: data === undefined ? {} : data }, more), PANEL_ORIGIN);
    }

    /** Asks the panel: its answer, or null when it refused, or when none came in `ms` (no limit without it). */
    function ask(type, data, ms) {
        const id = ++lastId;
        return new Promise(function(resolve) {
            waiting.set(id, resolve);
            if (ms) setTimeout(function() { settle(id, null); }, ms);
            post(type, data, { id: id });
        });
    }

    function settle(id, answer) {
        const resolve = waiting.get(id);
        waiting.delete(id);
        if (resolve) resolve(answer);
    }

    /**
     * What the panel may say. A handler takes the fields of its type; what it returns is the answer to a question (ANSWERS in
     * the bridge says its fields), and nobody reads it after an order.
     */
    const HANDLERS = {
        hello: start,
        setMode: d => setMode(d.mode),
        // The selection
        clearSelection: clearSelection,
        selectNode: d => selectByNode(d.struct, d.node),
        describeNode: function(d) {
            const el = findNode(d.struct, d.node);
            return { element: el ? getElementInfo(el) : null };
        },
        revealNode: function(d) {
            const el = document.querySelector(qsNodeSel(d.struct, d.node));
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        },
        // The frame just got shorter: what is selected comes back into view
        revealSelection: function() {
            if (selectedElement) selectedElement.scrollIntoView({ block: 'nearest' });
        },
        navigateToParent: d => navigateToParent(d.struct, d.node),
        navigateToPrevSibling: d => navigateToPrevSibling(d.struct, d.node),
        navigateToNextSibling: d => navigateToNextSibling(d.struct, d.node),
        navigateToFirstChild: d => navigateToFirstChild(d.struct, d.node),
        clearJsSelection: clearJsSelection,
        clearStyleSelection: clearStyleSelection,
        highlightBySelector: d => highlightBySelector(d.selector),
        selectBySelector: d => selectBySelector(d.selector),
        clearSelectorHighlight: clearSelectorHighlight,
        countMatches: d => ({ count: countMatches(d.selector) }),
        // The page follows its structure, saved already: whether it could show the change. Not shown, the panel loads it again.
        insertNode: d => ({ shown: insertNodeIntoDom(d.struct, d.targetNode, d.position, d.html, d.newNodeId, d.movedText || 0) }),
        updateNode: d => ({ shown: updateNodeInDom(d.struct, d.nodeId, d.html) }),
        duplicateNode: d => ({ shown: duplicateNodeInDom(d.struct, d.sourceNodeId, d.newNodeId, d.html) }),
        // emptied: the structure's last element is gone, and only the server draws an empty structure's placeholder
        removeNode: function(d) {
            const shown = removeNodeFromDom(d.struct, d.nodeId);
            return { shown: shown, emptied: shown && !document.querySelector(qsStructSel(d.struct)) };
        },
        showStruct: d => ({ found: toggleStructVisibility(d.struct, true) }),
        hideStruct: d => ({ found: toggleStructVisibility(d.struct, false) }),
        showConsent: d => showConsent(d.which, d.show),
        showWord: d => showSavedWord(d.key, d.word),
        markRepeats: d => markRepeats(d.words),
        // Move
        dragToggleLock: toggleDragLockPersistent,
        dragUndo: () => inTurn(dragUndoMove),
        dragRedo: () => inTurn(dragRedoMove),
        dragNavParent: dragNavigateParent,
        dragNavPrev: dragNavigatePrevSibling,
        dragNavNext: dragNavigateNextSibling,
        dragNavChild: dragNavigateChild,
        // The site's look
        setTheme: d => setTheme(d.mode),
        liveStyle: d => showPreview(d.slot, d.css),
        reloadStylesheet: () => ({ found: reloadStylesheet() }),
        variableValues: d => ({ values: variableValues(d.names) }),
        previewState: d => ({ count: previewState(d.selector, d.declarations, d.ms) }),
        playKeyframe: d => playKeyframe(d),
        stopKeyframe: stopKeyframe,
        reload: () => window.location.reload(),
    };

    window.addEventListener('message', function(e) {
        if (e.source !== window.parent || e.origin !== PANEL_ORIGIN) return;
        const message = e.data;
        if (!message || typeof message !== 'object' || message.qs !== CHANNEL || message.v !== VERSION) return;
        if (message.type === 'ping') {
            if (loaded) sayReady();
            return;
        }
        if (message.type === 'hello') epoch = message.epoch;
        else if (message.epoch !== epoch) return;
        if (message.type === 'answer') {
            settle(message.re, message.data);
            return;
        }
        if (!Object.prototype.hasOwnProperty.call(HANDLERS, message.type)) return;
        let answer = null;
        try {
            answer = HANDLERS[message.type](message.data || {}) || {};
        } catch (err) {
            console.error('[QuickSite] ' + message.type + ' failed:', err);
        }
        if (Number.isInteger(message.id)) post('answer', answer, { re: message.id });
    });

    // ===== THE PAGE =====

    // Every class this script adds to the page's elements: a hover, the selection's outline, an
    // empty element's hint, a drag's states. A selection reports the author's classes only, so
    // the panel's element info and the CSS tool's preselection never take one of these. A class an
    // author writes keeps its name whatever it starts with (a snippet's `qs-snippet-*`).
    const QS_EDITOR_CLASSES = new Set([
        'qs-drag-ghost', 'qs-drag-locked', 'qs-drag-over', 'qs-drag-rollback', 'qs-drag-selected',
        'qs-drag-shifting', 'qs-draggable', 'qs-dragging', 'qs-drop-indicator', 'qs-drop-inside',
        'qs-drop-target-inside', 'qs-empty-hint', 'qs-has-interaction', 'qs-hover', 'qs-interactable',
        'qs-interaction-tooltip', 'qs-js-selected', 'qs-selected', 'qs-selector-hover',
        'qs-selector-selected', 'qs-style-selected', 'qs-styleable', 'qs-text-editable', 'qs-text-editing'
    ]);
    
    /** A class, an id or a name the panel takes: the bridge's own shape of one. Any other is shown, never handed for use. */
    const NAME = /^[^\s\p{Cc}"'`<>{}\\;&]{1,100}$/u;

    // Safe attribute-selector helper: CSS.escape() guards against quotes
    // or special chars sneaking into struct/nodeId values used in selectors.
    function qsAttr(name, value) {
        return '[' + name + '="' + (window.CSS && CSS.escape ? CSS.escape(String(value)) : String(value).replace(/"/g, '\\"')) + '"]';
    }
    function qsNodeSel(struct, nodeId) {
        return qsAttr('data-qs-struct', struct) + qsAttr('data-qs-node', nodeId);
    }
    function qsStructSel(struct) {
        return qsAttr('data-qs-struct', struct);
    }
    
    /** The element of a node: marked with both, else the node inside an element of the structure. */
    function findNode(struct, node) {
        const direct = document.querySelector(qsNodeSel(struct, node));
        if (direct) return direct;
        const holder = document.querySelector(qsStructSel(struct));
        return holder ? holder.querySelector(qsAttr('data-qs-node', node)) : null;
    }

    let currentMode = null;     // the tool in use, one of MODES; none before the panel's hello
    let hoveredElement = null;
    let selectedElement = null;
    
    // Drag state
    let isDragging = false;
    let dragElement = null;
    let dragInfo = null;
    let dropIndicator = null;
    let dropTarget = null;
    let dropPosition = null; // 'before', 'after', or 'inside'
    let dragGhost = null;
    let dragStartX = 0;
    let dragStartY = 0;
    let dragThreshold = 5; // pixels before drag actually starts
    let dragActivated = false; // true once threshold exceeded
    let dragPendingElement = null; // element waiting for threshold
    
    // Drag Phase 1/2 state
    let dragSelectedElement = null; // Phase 1: currently selected element
    let dragLocked = false; // Phase 2: element is locked for dragging
    let dragLockPersistent = false; // true = locked via button click (stays locked after drop)
    let longPressTimer = null; // timer for long-press lock detection
    let longPressDelay = 400; // ms before long-press triggers lock
    
    // Drag undo/redo stacks
    let dragUndoStack = []; // { element, oldParent, oldNextSibling, newParent, newNextSibling, struct }
    let dragRedoStack = [];
    
    // Text edit state. A translated text is edited as its word: the sentence the element shows, written back
    // with its markers by QSTextMarkers (core/text-markers.js, which the page loads beside this script); its list and the
    // elements that show no formatting come from the panel's hello (TagRegistry's TAG_INFO).
    let editingElement = null;
    let editingTextKey = null;
    let originalNodes = null;   // the element's nodes when the edit started: Escape and an unchanged save put them back
    let originalWord = null;    // the word they write
    let wordPending = false;    // the panel has been asked for the word as stored: nothing is typed until it comes
    let textMarkers = null;     // { name: 'pair' | 'void' }
    let plainTextTags = [];
    
    // Elements to ignore
    const ignoreTags = ['SCRIPT', 'STYLE', 'META', 'LINK', 'NOSCRIPT', 'BR', 'HR', 'HTML', 'HEAD'];
    
    // Inject CSS for empty-element hints, and for the empty-STRUCTURE
    // placeholder the renderer emits in editor mode when a page has no nodes
    // at all (JsonToHtmlRenderer::renderEmptyStructurePlaceholder). It is a
    // real selectable element carrying data-qs-node="" — the editor's spelling
    // for "the structure root" — so the author can click it and add the first
    // element back. Styled here rather than inline in the markup: it is editor
    // chrome, and the live site never sees it.
    var emptyHintStyle = document.createElement('style');
    emptyHintStyle.textContent =
        '.qs-empty-hint { outline: 1px dashed rgba(128,128,128,0.5); }'
        + '.qs-empty-structure {'
        + ' min-height: 120px; display: flex; align-items: center; justify-content: center;'
        + ' padding: 24px; margin: 8px; text-align: center;'
        + ' border: 2px dashed rgba(128,128,128,0.6); border-radius: 8px;'
        + ' color: rgba(96,96,96,0.95); font: 14px/1.5 system-ui, sans-serif;'
        + ' cursor: pointer; }'
        // Where a page places a component that is empty (JsonToHtmlRenderer::renderEmptyComponentMark)
        + '.qs-empty-component {'
        + ' display: inline-block; padding: 6px 12px;'
        + ' border: 1px dashed rgba(128,128,128,0.6); border-radius: 6px;'
        + ' color: rgba(96,96,96,0.95); background: rgba(255,255,255,0.85); font: 13px/1.5 system-ui, sans-serif;'
        + ' cursor: pointer; }';
    document.head.appendChild(emptyHintStyle);
    
    // ===== THE START, AND WHAT THE PAGE SAYS OF ITSELF =====

    /** The mode the page's own script chose, read once, before the panel marks another. */
    let ownTheme = null;
    let factsSaid = '';
    let factsTimer = null;

    function sayReady() {
        const facts = readFacts();
        factsSaid = JSON.stringify(facts);
        post('ready', { page: PAGE, theme: ownTheme, facts: facts });
    }

    /** The panel's hello: all this page starts with, put in place before it is answered. */
    function start(d) {
        textMarkers = d.textMarkers;
        plainTextTags = d.plainTextTags;
        if (d.theme) setTheme(d.theme);
        previewStyles.forEach(function(style) { style.remove(); });
        previewStyles.clear();
        d.previews.forEach(function(preview) { showPreview(preview[0], preview[1]); });
        setMode(d.mode);
    }

    function setTheme(mode) {
        if (mode === 'light' || mode === 'dark') document.documentElement.setAttribute('data-theme', mode);
    }

    /** What the page is made of: the panel's pickers, its toolbar and its forms read it, and never the page. */
    function readFacts() {
        const tags = new Set();
        const classes = new Set();
        const ids = new Set();
        const rootClasses = new Set();
        const dataAttributes = new Set();
        const addClasses = function(el, names) {
            // The editor's own classes left out (QS_EDITOR_CLASSES): an author's keeps its name, a snippet's qs-snippet-* included
            el.classList.forEach(function(cls) {
                if (!QS_EDITOR_CLASSES.has(cls) && NAME.test(cls)) names.add(cls);
            });
        };
        addClasses(document.documentElement, rootClasses);
        addClasses(document.body, rootClasses);
        document.body.querySelectorAll('*').forEach(function(el) {
            const tag = el.tagName.toLowerCase();
            // A script or a style is never the page's own (both are blocked tags)
            if (tag === 'script' || tag === 'style') return;
            if (tag !== 'link' && tag !== 'meta' && /^[a-z][a-z0-9-]{0,31}$/.test(tag)) tags.add(tag);
            addClasses(el, classes);
            if (NAME.test(el.id)) ids.add(el.id);
            if (!el.hasAttribute('data-qs-node')) return;
            el.getAttributeNames().forEach(function(name) {
                if (name.indexOf('data-') === 0 && name.indexOf('data-qs-') !== 0 && /^[^\s\p{Cc}"'<>/=]{1,100}$/u.test(name)) {
                    dataAttributes.add(name);
                }
            });
        });
        const sorted = (names, max) => Array.from(names).sort().slice(0, max);
        const shows = function(id) {
            const el = document.getElementById(id);
            return el ? !el.hidden : null;
        };
        return {
            title: document.title,
            menu: document.querySelector(qsStructSel('menu')) !== null,
            footer: document.querySelector(qsStructSel('footer')) !== null,
            consentBanner: shows('qs-consent-banner'),
            consentPopup: shows('qs-consent-popup'),
            bigTitle: document.querySelector('h1') !== null,
            tags: sorted(tags, 200),
            classes: sorted(classes, 5000),
            rootClasses: sorted(rootClasses, 200),
            ids: sorted(ids, 5000),
            dataAttributes: sorted(dataAttributes, 1000)
        };
    }

    /** The facts again, when they are no longer what the panel was told. */
    function sayFacts() {
        clearTimeout(factsTimer);
        factsTimer = null;
        const facts = readFacts();
        const said = JSON.stringify(facts);
        if (said === factsSaid) return;
        factsSaid = said;
        post('facts', facts);
    }

    /** A page that changes by itself says so a moment later, once for all the changes of that moment. */
    function sayFactsSoon() {
        if (factsTimer === null) factsTimer = setTimeout(sayFacts, 150);
    }

    // ===== WHAT THE PANEL HAS THE PAGE SHOW =====

    /** The panel's previews, one <style> a slot, at the end of the <head>: an unsaved rule, variables, a whole stylesheet. */
    const previewStyles = new Map();

    function showPreview(slot, css) {
        let style = previewStyles.get(slot);
        if (css === '') {
            if (style) style.remove();
            previewStyles.delete(slot);
            return;
        }
        if (!style) {
            style = document.createElement('style');
            style.setAttribute('data-qs-preview', slot);
            previewStyles.set(slot, style);
            document.head.appendChild(style);
        }
        style.textContent = css;
    }

    /** The project's stylesheet fetched again, the page left as it stands: whether the page links it. */
    function reloadStylesheet() {
        let found = false;
        document.querySelectorAll('link[rel="stylesheet"]').forEach(function(link) {
            if (link.href && link.href.indexOf('style/style.css') !== -1) {
                link.href = link.href.split('?')[0] + '?v=' + Date.now();
                found = true;
            }
        });
        return found;
    }

    /** Each custom property as the page computes it now: the mode shown and the previews count. */
    function variableValues(names) {
        const computed = window.getComputedStyle(document.documentElement);
        const values = {};
        names.forEach(function(name) { values[name] = computed.getPropertyValue(name).trim(); });
        return values;
    }

    /** How many elements a selector matches; null for one the browser cannot read. */
    function countMatches(selector) {
        try {
            return Math.min(document.querySelectorAll(selector).length, 100000);
        } catch (e) {
            return null;
        }
    }

    /** Puts back what a state's preview wrote; null while none shows. */
    let endStatePreview = null;

    /** A state's declarations ([property, value]) on every element of a selector for `ms`: how many there are. */
    function previewState(selector, declarations, ms) {
        if (endStatePreview) endStatePreview();
        const styles = Array.from(document.querySelectorAll(selector), el => [el, el.getAttribute('style')]);
        if (styles.length === 0) return 0;
        styles.forEach(function(pair) {
            declarations.forEach(function(declaration) { pair[0].style.setProperty(declaration[0], declaration[1]); });
        });
        const timer = setTimeout(function() { endStatePreview(); }, ms);
        endStatePreview = function() {
            clearTimeout(timer);
            endStatePreview = null;
            styles.forEach(function(pair) {
                // An attribute the browser has not written out since setProperty() leaves an empty one behind when it is
                // removed: reading it first writes it out
                if (pair[1]) pair[0].setAttribute('style', pair[1]);
                else if (pair[0].getAttribute('style') !== null) pair[0].removeAttribute('style');
            });
        };
        return Math.min(styles.length, 100000);
    }

    /** Ends the keyframe being played; null while none plays. */
    let endKeyframe = null;

    function stopKeyframe() {
        if (endKeyframe) endKeyframe();
    }

    /**
     * A keyframe played on the element selected: the CSS tool's (.qs-style-selected), else the node the panel holds, else the
     * page. css: its rule; animation: how it plays; ms: when the page puts itself back, unless the panel stops it before.
     */
    function playKeyframe(d) {
        stopKeyframe();
        const style = document.createElement('style');
        style.textContent = d.css;
        document.head.appendChild(style);
        const target = document.querySelector('.qs-style-selected')
            || (d.struct && d.node !== null ? document.querySelector(qsNodeSel(d.struct, d.node)) : null)
            || document.body;
        const own = target.style.animation;
        target.style.animation = d.animation;
        const timer = setTimeout(function() { endKeyframe(); }, d.ms);
        endKeyframe = function() {
            clearTimeout(timer);
            endKeyframe = null;
            style.remove();
            target.style.animation = own;
            if (!target.getAttribute('style')) target.removeAttribute('style');
        };
    }

    /** A part of the consent layer shown or hidden, for this preview alone. */
    function showConsent(which, show) {
        const el = document.getElementById(which === 'banner' ? 'qs-consent-banner' : 'qs-consent-popup');
        if (el) el.hidden = !show;
    }

    /**
     * The badge of each repeated part, in the panel's words and its language ({ repeated, repeatedCount, nearLimit, lang }):
     * how many entries it is drawn for, and whether it nears a limit. The server writes both on the part in the editor's
     * version of a page (JsonToHtmlRenderer); preview-iframe-overlay.css draws the badge. Said again, the badges are drawn anew.
     */
    function markRepeats(words) {
        document.querySelectorAll('[data-qs-repeat-mark]').forEach(function(el) {
            ['data-qs-repeat-mark', 'data-qs-repeat-mark-beside', 'data-qs-repeat-mark-limit'].forEach(name => el.removeAttribute(name));
        });
        const number = new Intl.NumberFormat(words.lang);
        document.querySelectorAll('[data-qs-repeat]').forEach(function(el) {
            const count = el.getAttribute('data-qs-repeat-count');
            const label = count === null ? words.repeated
                : words.repeatedCount.replace('{count}', () => number.format(Number(count)));
            const near = el.hasAttribute('data-qs-repeat-limit');
            const text = near ? label + ' · ' + words.nearLimit : label;
            el.setAttribute('data-qs-repeat-label', text);
            // The mark is drawn inside an element. A table, its parts and its rows lay out anything in them that is
            // no cell as one more cell, so the last cell of the (first) row holds it, beside the row when there is room.
            const inTable = el.matches('table, thead, tbody, tfoot, tr');
            const cells = inTable ? el.cells || el.rows[0]?.cells || [] : [];
            const holder = inTable ? cells[cells.length - 1] : el;
            if (!holder) return;
            const held = holder.getAttribute('data-qs-repeat-mark');
            holder.setAttribute('data-qs-repeat-mark', held ? held + ' · ' + text : text);
            holder.toggleAttribute('data-qs-repeat-mark-beside', inTable
                && holder.getBoundingClientRect().right + 200 < holder.closest('table').parentElement.getBoundingClientRect().right);
            if (near) holder.setAttribute('data-qs-repeat-mark-limit', '');
        });
    }

    // ===== THE SELECTION =====

    function selectElementAndNotify(el) {
        if (!el) return;
        clearSelection();
        clearHover();
        selectedElement = el;
        // In JS mode, mirror the click-mode visual class and emit
        // the JS-mode event so the JS panel updates instead of the
        // generic select panel.
        if (currentMode === 'js') {
            document.querySelectorAll('.qs-js-selected').forEach(function(n){ n.classList.remove('qs-js-selected'); });
            el.classList.add('qs-js-selected');
            post('interactionSelected', { element: getElementInfo(el) });
            return;
        }
        el.classList.add('qs-selected');
        post('elementSelected', getElementInfo(el));
    }
    
    function navigateToParent(struct, nodeId) {
        const current = document.querySelector(qsNodeSel(struct, nodeId));
        if (!current) return;
        
        const parent = current.parentElement ? current.parentElement.closest('[data-qs-node]') : null;
        if (parent) {
            selectElementAndNotify(parent);
        }
    }
    
    function navigateToPrevSibling(struct, nodeId) {
        const current = document.querySelector(qsNodeSel(struct, nodeId));
        if (!current || !current.parentElement) return;
        
        const siblings = Array.from(current.parentElement.children).filter(function(c) {
            return c.hasAttribute('data-qs-node');
        });
        const idx = siblings.indexOf(current);
        if (idx > 0) {
            selectElementAndNotify(siblings[idx - 1]);
        }
    }
    
    function navigateToNextSibling(struct, nodeId) {
        const current = document.querySelector(qsNodeSel(struct, nodeId));
        if (!current || !current.parentElement) return;
        
        const siblings = Array.from(current.parentElement.children).filter(function(c) {
            return c.hasAttribute('data-qs-node');
        });
        const idx = siblings.indexOf(current);
        if (idx < siblings.length - 1) {
            selectElementAndNotify(siblings[idx + 1]);
        }
    }
    
    function navigateToFirstChild(struct, nodeId) {
        const current = document.querySelector(qsNodeSel(struct, nodeId));
        if (!current) return;
        
        const firstChild = current.querySelector('[data-qs-node]');
        if (firstChild) {
            selectElementAndNotify(firstChild);
        }
    }
    
    /** The id of child `index` of node `parentPath` ('' is the structure's top level). */
    function childId(parentPath, index) {
        return parentPath ? parentPath + '.' + index : String(index);
    }

    /** The direct children of node `parentPath` in ONE structure, each with its index. */
    function childrenOf(struct, parentPath) {
        return Array.from(document.querySelectorAll(qsStructSel(struct) + '[data-qs-node]'))
            .map(function(el) {
                const parts = el.getAttribute('data-qs-node').split('.');
                return { el: el, parent: parts.slice(0, -1).join('.'), index: parseInt(parts[parts.length - 1], 10) };
            })
            .filter(function(child) { return child.parent === parentPath && !isNaN(child.index); });
    }

    /** Give a node a new id, its subtree with it. */
    function renameNode(el, struct, newId) {
        const oldId = el.getAttribute('data-qs-node');
        if (oldId === newId) return;
        el.setAttribute('data-qs-node', newId);
        if (el.getAttribute('data-qs-component-node') === oldId) {
            el.setAttribute('data-qs-component-node', newId);
        }
        reindexChildNodes(el, struct, oldId, newId);
    }

    /**
     * Shift by `delta` the children of node `parentPath` numbered `fromIndex` and up, in ONE
     * structure: +1 after an insert, -1 after a removal. The page, the menu and the footer each
     * number their nodes from 0, so a node of another structure with the same id never moves.
     */
    function renumberSiblings(struct, parentPath, fromIndex, delta) {
        const siblings = childrenOf(struct, parentPath)
            .filter(function(child) { return child.index >= fromIndex; })
            .sort(function(a, b) { return delta > 0 ? b.index - a.index : a.index - b.index; });
        siblings.forEach(function(child) {
            renameNode(child.el, struct, childId(parentPath, child.index + delta));
        });
        console.log('[QuickSite] Renumbered', siblings.length, 'sibling(s) of', JSON.stringify(parentPath), 'in', struct, 'by', delta);
    }

    // Insert a new node into the DOM without full page reload. `movedText`: how many text
    // children of the target the engine moved into the new node (an add inside an element
    // holding text), 0 for any other add. Answers whether the page shows it, as do the update,
    // the removal and the duplicate below.
    function insertNodeIntoDom(struct, targetNode, position, html, newNodeId, movedText) {
        const targetEl = findNode(struct, targetNode);
        if (!targetEl) {
            console.error('[QuickSite] Target element not found:', struct, targetNode);
            return false;
        }
        
        // The engine rendered the new node: parse it first, so an answer that cannot be shown
        // changes nothing on the page
        const temp = document.createElement('div');
        temp.innerHTML = html;
        const newElement = temp.firstElementChild;

        if (!newElement) {
            console.error('[QuickSite] Invalid HTML for new node');
            return false;
        }

        // Parse newNodeId to get the inserted index
        const newIdParts = newNodeId.split('.');
        const insertedIndex = parseInt(newIdParts[newIdParts.length - 1], 10);
        const parentPath = newIdParts.slice(0, -1).join('.');

        // The engine moves the target's text children into the new node only when that node can
        // hold children; the new node then carries the text, so the target's copy goes and the
        // target's other children follow the new node. A tag that holds no children took nothing.
        const carried = (position === 'inside' && movedText > 0)
            ? Array.from(newElement.children).filter(function(c) { return c.hasAttribute('data-qs-textonly'); })
            : [];
        if (carried.length > 0) {
            const leftBehind = childrenOf(struct, targetNode).filter(function(c) { return c.el.hasAttribute('data-qs-textonly'); });
            if (carried.length !== movedText || leftBehind.length !== movedText) {
                console.error('[QuickSite] The moved text does not match the page:', { movedText, carried: carried.length, onPage: leftBehind.length });
                return false;
            }
            leftBehind.forEach(function(c) { c.el.remove(); });
            childrenOf(struct, targetNode)
                .sort(function(a, b) { return a.index - b.index; })
                .forEach(function(c, rank) { renameNode(c.el, struct, childId(targetNode, rank + 1)); });
        } else {
            renumberSiblings(struct, parentPath, insertedIndex, 1);
        }

        // Insert based on position
        if (position === 'before') {
            targetEl.parentNode.insertBefore(newElement, targetEl);
        } else if (position === 'after') {
            targetEl.parentNode.insertBefore(newElement, targetEl.nextSibling);
        } else if (position === 'inside') {
            // Insert as first child
            targetEl.insertBefore(newElement, targetEl.firstChild);
        } else if (position === 'inside-end') {
            // Insert as last child (the Text tab's Inside)
            targetEl.appendChild(newElement);
        }
        
        // An element added empty (a box, a list with nothing yet) gets the empty-element hint, as on load, so it
        // can be seen and selected
        if (currentMode === 'select' || currentMode === 'drag') {
            scanEmptyElements();
        }
        
        // Select the new element and notify parent (this updates the info bar)
        selectElementAndNotify(newElement);
        newElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
        sayFacts();
        return true;
    }
    
    // Update an existing node in the DOM (replace its content)
    function updateNodeInDom(struct, nodeId, html) {
        const targetEl = findNode(struct, nodeId);
        if (!targetEl) {
            console.error('[QuickSite] Target element not found:', struct, nodeId);
            return false;
        }
        
        // Create a temporary container to parse the HTML
        const temp = document.createElement('div');
        temp.innerHTML = html;
        const newElement = temp.firstElementChild;
        
        if (!newElement) {
            console.error('[QuickSite] Invalid HTML for node update');
            return false;
        }
        
        // Replace the old element with the new one
        targetEl.parentNode.replaceChild(newElement, targetEl);
        
        // Re-select the updated element and notify parent (updates info bar)
        selectElementAndNotify(newElement);
        sayFacts();
        return true;
    }
    
    // Remove a node from the DOM and reindex siblings
    function removeNodeFromDom(struct, nodeId) {
        const targetEl = findNode(struct, nodeId);
        if (!targetEl) {
            console.error('[QuickSite] Target element not found:', struct, nodeId);
            return false;
        }
        
        const nodeIdParts = nodeId.split('.');
        const deletedIndex = parseInt(nodeIdParts[nodeIdParts.length - 1], 10);
        const parentPath = nodeIdParts.slice(0, -1).join('.');

        // Remove the element, then move its later siblings up one
        targetEl.remove();
        renumberSiblings(struct, parentPath, deletedIndex + 1, -1);

        clearSelection();
        sayFacts();
        return true;
    }
    
    // Helper: reindex child nodes when parent's nodeId changed
    function reindexChildNodes(parentEl, struct, oldParentId, newParentId) {
        // Query all elements with data-qs-node within the parent
        const children = parentEl.querySelectorAll('[data-qs-node]');
        children.forEach(function(child) {
            const childNodeId = child.getAttribute('data-qs-node');
            if (childNodeId && childNodeId.startsWith(oldParentId + '.')) {
                const newChildId = newParentId + childNodeId.substring(oldParentId.length);
                child.setAttribute('data-qs-node', newChildId);
                // Also update data-qs-component-node if it matches
                const compNode = child.getAttribute('data-qs-component-node');
                if (compNode && compNode.startsWith(oldParentId + '.')) {
                    const newCompId = newParentId + compNode.substring(oldParentId.length);
                    child.setAttribute('data-qs-component-node', newCompId);
                } else if (compNode === oldParentId) {
                    child.setAttribute('data-qs-component-node', newParentId);
                }
                console.log('[QuickSite] Reindexed child:', childNodeId, '->', newChildId);
            }
        });
    }
    
    /**
     * Reindex ALL data-qs-node attributes in a struct based on actual DOM positions.
     * Called after a successful move to fix stale node IDs.
     * Walks the DOM tree and recomputes every node ID from scratch.
     *
     * IMPORTANT: Every element in the struct has data-qs-struct, not just roots.
     * We identify true roots by checking that no ancestor also belongs to this struct.
     */
    function reindexAllNodes(struct) {
        console.log('[QuickSite] Reindexing all nodes for struct:', struct);
        
        // All elements with both data-qs-struct and data-qs-node
        const allNodes = document.querySelectorAll(qsStructSel(struct) + '[data-qs-node]');
        
        // True root nodes = no ancestor with the same data-qs-struct + data-qs-node
        const structSelector = qsStructSel(struct) + '[data-qs-node]';
        const rootNodes = Array.from(allNodes).filter(function(el) {
            const parent = el.parentElement;
            if (!parent) return true;
            return !parent.closest(structSelector);
        });
        
        if (rootNodes.length === 0) {
            console.warn('[QuickSite] No root nodes found for struct:', struct);
            return;
        }
        
        console.log('[QuickSite] Found', rootNodes.length, 'root nodes out of', allNodes.length, 'total');
        let reindexCount = 0;
        
        rootNodes.forEach(function(el, index) {
            const oldId = el.getAttribute('data-qs-node');
            // Preserve empty-string root IDs (single-object structures like {tag:"main",...})
            // These use "" for the root and "0","1" for children, unlike array roots
            // which use "0" for root and "0.0","0.1" for children.
            const newId = (oldId === '' && rootNodes.length === 1) ? '' : String(index);
            if (oldId !== newId) {
                el.setAttribute('data-qs-node', newId);
                // Update component-node if it matches
                if (el.getAttribute('data-qs-component-node') === oldId) {
                    el.setAttribute('data-qs-component-node', newId);
                }
                console.log('[QuickSite] Reindexed root:', oldId, '->', newId);
                reindexCount++;
            }
            // Recursively reindex all descendants
            reindexCount += reindexDescendants(el, newId);
        });
        
        console.log('[QuickSite] Reindex complete:', reindexCount, 'nodes updated');
    }
    
    /**
     * Recursively reindex direct structure children of a parent element.
     * "Direct structure children" = descendant elements with data-qs-node 
     * that have no other data-qs-node ancestor between them and parentEl.
     */
    function reindexDescendants(parentEl, parentId) {
        const directChildren = getDirectNodeChildren(parentEl);
        let count = 0;
        
        directChildren.forEach(function(child, index) {
            const oldId = child.getAttribute('data-qs-node');
            // When parentId is empty (single-object root), children are "0","1",etc.
            const newId = parentId === '' ? String(index) : parentId + '.' + index;
            if (oldId !== newId) {
                child.setAttribute('data-qs-node', newId);
                if (child.getAttribute('data-qs-component-node') === oldId) {
                    child.setAttribute('data-qs-component-node', newId);
                }
                console.log('[QuickSite] Reindexed:', oldId, '->', newId);
                count++;
            }
            // Recurse into this child's descendants
            count += reindexDescendants(child, newId);
        });
        
        return count;
    }
    
    /**
     * Get direct structure children of a parent element.
     * Returns elements with data-qs-node that are descendants of parentEl
     * but have no other data-qs-node ancestor between them and parentEl.
     * Preserves DOM order.
     */
    function getDirectNodeChildren(parentEl) {
        const allDescendants = parentEl.querySelectorAll('[data-qs-node]');
        return Array.from(allDescendants).filter(function(el) {
            let current = el.parentElement;
            while (current && current !== parentEl) {
                if (current.hasAttribute('data-qs-node')) return false;
                current = current.parentElement;
            }
            return current === parentEl;
        });
    }
    
    // Duplicate a node in the DOM (clone and insert after with new nodeId)
    function duplicateNodeInDom(struct, sourceNodeId, newNodeId, html) {
        const sourceEl = findNode(struct, sourceNodeId);
        if (!sourceEl) {
            console.error('[QuickSite] Source element not found:', struct, sourceNodeId);
            return false;
        }

        // The engine rendered the copy (its own translation keys): parsed first, so an answer that cannot be
        // shown changes nothing on the page
        const temp = document.createElement('div');
        temp.innerHTML = html;
        const newEl = temp.firstElementChild;
        if (!newEl) {
            console.error('[QuickSite] Invalid HTML for the copy');
            return false;
        }
        
        // Parse the newNodeId to get parent path and index
        const nodeIdParts = newNodeId.split('.');
        const newIndex = parseInt(nodeIdParts[nodeIdParts.length - 1], 10);
        const parentPath = nodeIdParts.slice(0, -1).join('.');
        
        // The siblings from the new index on move down one
        renumberSiblings(struct, parentPath, newIndex, 1);

        // Then the copy stands after its source
        sourceEl.parentNode.insertBefore(newEl, sourceEl.nextSibling);
        
        // Select the new element and notify parent (updates info bar)
        selectElementAndNotify(newEl);
        newEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        sayFacts();
        return true;
    }
    
    /**
     * Show or hide all elements belonging to a structure (e.g., 'menu' or 'footer').
     * Used by route layout toggles for live preview. Answers whether the page holds the structure.
     */
    function toggleStructVisibility(struct, show) {
        const elements = document.querySelectorAll(qsStructSel(struct));
        elements.forEach(function(el) {
            el.style.display = show ? '' : 'none';
        });
        return elements.length > 0;
    }
    
    /**
     * The style each empty-element hint wrote (scanEmptyElements()), per element: the properties it set and
     * whether the element had a style of its own. The element info leaves them out of its Params row
     * (authorStyle()), and clearing the hint leaves no empty style behind.
     */
    var emptyHintStyles = new WeakMap();

    /**
     * Scan all data-qs-node elements and apply min-height/min-width
     * on axes where the element has zero computed dimension.
     */
    function scanEmptyElements() {
        clearEmptyHints();
        var nodes = document.querySelectorAll('[data-qs-node]');
        nodes.forEach(function(el) {
            var rect = el.getBoundingClientRect();
            var needH = rect.height < 1;
            var needW = rect.width < 1;
            if (needH || needW) {
                var props = [];
                var hadStyle = el.hasAttribute('style');
                if (needH) { el.style.minHeight = '24px'; props.push('min-height'); }
                if (needW) { el.style.minWidth = '24px'; props.push('min-width'); }
                emptyHintStyles.set(el, { props: props, hadStyle: hadStyle });
                el.classList.add('qs-empty-hint');
            }
        });
    }

    /**
     * Remove all empty-element hints previously applied by scanEmptyElements.
     */
    function clearEmptyHints() {
        var hinted = document.querySelectorAll('.qs-empty-hint');
        hinted.forEach(function(el) {
            el.style.minHeight = '';
            el.style.minWidth = '';
            var hint = emptyHintStyles.get(el);
            if (hint && !hint.hadStyle && !el.getAttribute('style')) el.removeAttribute('style');
            emptyHintStyles.delete(el);
            el.classList.remove('qs-empty-hint');
        });
    }

    /** An element's style as its author wrote it: the empty-element hint's properties left out; null for none. */
    function authorStyle(el, value) {
        var hint = emptyHintStyles.get(el);
        if (!hint) return value;
        var probe = document.createElement('div');
        probe.setAttribute('style', value);
        hint.props.forEach(function(prop) { probe.style.removeProperty(prop); });
        var left = probe.getAttribute('style') || '';
        return left.trim() === '' && !hint.hadStyle ? null : left;
    }
    
    function setMode(mode) {
        if (!MODES.has(mode)) return;
        // Clean up previous mode
        if (currentMode === 'drag') {
            disableDragMode();
        }
        if (currentMode === 'text') {
            disableTextMode();
        }
        if (currentMode === 'style') {
            disableStyleMode();
        }
        if (currentMode === 'js') {
            disableJsMode();
        }
        
        currentMode = mode;
        clearHover();
        // Preserve selection for modes that need it (select, style, js, add)
        if (mode !== 'select' && mode !== 'style' && mode !== 'js' && mode !== 'add') clearSelection();
        
        // Enable new mode
        if (mode === 'drag') {
            enableDragMode();
        }
        if (mode === 'text') {
            enableTextMode();
        }
        if (mode === 'style') {
            enableStyleMode();
        }
        if (mode === 'js') {
            enableJsMode();
        }
        
        // Show empty-element hints in select and drag modes
        if (mode === 'select' || mode === 'drag') {
            scanEmptyElements();
        } else {
            clearEmptyHints();
        }
    }
    
    function clearHover() {
        if (hoveredElement) {
            hoveredElement.classList.remove('qs-hover');
            hoveredElement = null;
        }
    }
    
    function clearSelection() {
        if (selectedElement) {
            selectedElement.classList.remove('qs-selected');
            selectedElement = null;
        }
    }
    
    /**
     * Select a node by struct+node, notify parent, and scroll to it.
     */
    function selectByNode(struct, node) {
        clearSelection();
        const el = document.querySelector(qsNodeSel(struct, node));
        if (el) {
            selectElementAndNotify(el);
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }
    
    // ===== Selector Browser Functions =====
    let selectorHoveredElements = [];
    let selectorSelectedElements = [];
    
    function highlightBySelector(selector) {
        // Clear previous hover highlights
        clearSelectorHover();
        
        try {
            const elements = document.querySelectorAll(selector);
            elements.forEach(el => {
                if (!ignoreTags.includes(el.tagName)) {
                    el.classList.add('qs-selector-hover');
                    selectorHoveredElements.push(el);
                }
            });
        } catch (e) {
            console.warn('[QuickSite] Invalid selector:', selector, e);
        }
    }
    
    function selectBySelector(selector) {
        // Clear previous selection
        clearSelectorSelection();
        
        try {
            const elements = document.querySelectorAll(selector);
            elements.forEach(el => {
                if (!ignoreTags.includes(el.tagName)) {
                    el.classList.add('qs-selector-selected');
                    selectorSelectedElements.push(el);
                }
            });
            
            // Scroll to first matched element
            if (selectorSelectedElements.length > 0) {
                selectorSelectedElements[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        } catch (e) {
            console.warn('[QuickSite] Invalid selector:', selector, e);
        }
    }
    
    function clearSelectorHover() {
        selectorHoveredElements.forEach(el => {
            el.classList.remove('qs-selector-hover');
        });
        selectorHoveredElements = [];
    }
    
    function clearSelectorSelection() {
        selectorSelectedElements.forEach(el => {
            el.classList.remove('qs-selector-selected');
        });
        selectorSelectedElements = [];
    }
    
    function clearSelectorHighlight() {
        clearSelectorHover();
        clearSelectorSelection();
    }
    
    // Find an embed child of `container` whose bounding rect contains (mx, my)
    function findEmbedAtPoint(container, mx, my) {
        var embeds = container.querySelectorAll(
            'iframe[data-qs-struct], video[data-qs-struct], audio[data-qs-struct], embed[data-qs-struct], object[data-qs-struct]'
        );
        for (var i = 0; i < embeds.length; i++) {
            var rect = embeds[i].getBoundingClientRect();
            if (mx >= rect.left && mx <= rect.right && my >= rect.top && my <= rect.bottom) {
                return embeds[i];
            }
        }
        return null;
    }
    
    // Find the selectable target (bubble up to component if inside one)
    function getSelectableTarget(el, mouseX, mouseY) {
        // An embed lets the pointer through (preview-iframe-overlay.css), so what lies under it is whatever holds it: for an
        // embed at a page's top level that is <body>, which carries no editor attributes. The embed under the pointer is the
        // target wherever it sits.
        if (mouseX !== undefined && mouseY !== undefined) {
            var embedAnywhere = findEmbedAtPoint(document, mouseX, mouseY);
            if (embedAnywhere) el = embedAnywhere;
        }
        if (!el || el === document.body || el === document.documentElement) return null;
        if (ignoreTags.includes(el.tagName)) return null;

        // Check if element has editor attributes
        if (!el.hasAttribute('data-qs-struct')) {
            // No editor attributes, find closest parent with them
            el = el.closest('[data-qs-struct]');
            if (!el) return null;
        }

        // If mouse coords provided, check if an embed child is under the cursor
        if (mouseX !== undefined && mouseY !== undefined) {
            var embedHit = findEmbedAtPoint(el, mouseX, mouseY);
            if (embedHit) {
                el = embedHit;
            }
        }

        // Text-only nodes (<span data-qs-textkey data-qs-textonly>) are
        // selection-by-arrow-key only. A direct click on text content
        // would otherwise land on the text wrapper, but most edit
        // operations (styles, params, classes, delete) want the parent
        // tag (heading, paragraph, link, etc.). Walk one step up to the
        // nearest real tag node. Text MODE bypasses getSelectableTarget
        // entirely (its handler targets [data-qs-textkey] directly), so
        // this change doesn't affect text editing. JS mode previously
        // duplicated this walk inline; that copy is now redundant.
        if (el.hasAttribute('data-qs-textonly')) {
            const realTag = el.parentElement
                ? el.parentElement.closest('[data-qs-node]:not([data-qs-textonly])')
                : null;
            if (realTag) el = realTag;
        }

        // If inside a component, bubble up to component root
        if (el.hasAttribute('data-qs-in-component') && !el.hasAttribute('data-qs-component')) {
            const componentRoot = el.closest('[data-qs-component]');
            if (componentRoot) {
                return componentRoot;
            }
        }

        return el;
    }
    
    // Get draggable elements (only direct children of the body struct or component children)
    function getDraggableTarget(el, mouseX, mouseY) {
        if (!el || el === document.body || el === document.documentElement) return null;
        if (ignoreTags.includes(el.tagName)) return null;
        
        // Check if element has editor attributes
        if (!el.hasAttribute('data-qs-struct')) {
            el = el.closest('[data-qs-struct]');
            if (!el) return null;
        }
        
        // If mouse coords provided, check if an embed child is under the cursor
        if (mouseX !== undefined && mouseY !== undefined) {
            var embedHit = findEmbedAtPoint(el, mouseX, mouseY);
            if (embedHit) {
                el = embedHit;
            }
        }
        
        // For components, treat the whole component as one draggable unit
        if (el.hasAttribute('data-qs-in-component') && !el.hasAttribute('data-qs-component')) {
            const componentRoot = el.closest('[data-qs-component]');
            if (componentRoot) return componentRoot;
        }
        
        return el;
    }
    
    function getElementInfo(el) {
        // Get editor data attributes
        const struct = el.getAttribute('data-qs-struct');
        const node = el.getAttribute('data-qs-node');
        const component = el.getAttribute('data-qs-component');
        const componentNode = el.getAttribute('data-qs-component-node');
        
        // The author's classes: as written, to be shown, and those a tool may use (NAME)
        const authorClasses = Array.from(el.classList).filter(c => !QS_EDITOR_CLASSES.has(c));
        
        // Get direct text content
        let textContent = null;
        for (const child of el.childNodes) {
            if (child.nodeType === 3 && child.textContent.trim()) {
                textContent = child.textContent.trim().substring(0, 100);
                break;
            }
        }
        
        // Get textKeys from element or its children
        const textKeys = [];
        // Check if this element itself has a textKey
        if (el.hasAttribute('data-qs-textkey')) {
            textKeys.push(el.getAttribute('data-qs-textkey'));
        }
        // Also check immediate children with textKeys
        el.querySelectorAll('[data-qs-textkey]').forEach(function(textEl) {
            const key = textEl.getAttribute('data-qs-textkey');
            if (key && !textKeys.includes(key)) {
                textKeys.push(key);
            }
        });
        
        // Navigation info - check for parent, siblings, children
        const parent = el.parentElement ? el.parentElement.closest('[data-qs-node]') : null;
        const hasParent = !!parent;
        
        // Get siblings with data-qs-node
        let hasPrevSibling = false;
        let hasNextSibling = false;
        if (el.parentElement) {
            const siblings = Array.from(el.parentElement.children).filter(function(c) {
                return c.hasAttribute('data-qs-node');
            });
            const idx = siblings.indexOf(el);
            hasPrevSibling = idx > 0;
            hasNextSibling = idx < siblings.length - 1;
        }
        
        // Check for children with data-qs-node
        const hasChildren = el.querySelector('[data-qs-node]') !== null;

        // Node kind: text-only wrappers carry data-qs-textonly; components
        // carry data-qs-component; everything else is a regular element.
        // Used by the info bar so the user can tell a text node apart from
        // its visual <span> wrapper (which used to read as "span").
        let kind;
        if (el.hasAttribute('data-qs-textonly')) {
            kind = 'text';
        } else if (component) {
            kind = 'component';
        } else {
            kind = 'element';
        }

        // User-authored attributes. Skip editor chrome (data-qs-*,
        // contenteditable) and leave the editor's own classes off the class
        // attr (QS_EDITOR_CLASSES), the same way the `classes` field above does.
        const params = {};
        for (let i = 0; i < el.attributes.length; i++) {
            const attr = el.attributes[i];
            const name = attr.name;
            if (name.indexOf('data-qs-') === 0) continue;
            if (name === 'contenteditable') continue;
            let value = attr.value;
            if (name === 'class') {
                value = value.split(/\s+/).filter(c => c && !QS_EDITOR_CLASSES.has(c)).join(' ');
                if (value === '') continue;
            }
            // The empty-element hint's min-height / min-width are the editor's, not the author's
            if (name === 'style') {
                value = authorStyle(el, value);
                if (value === null) continue;
            }
            params[name] = value;
        }

        return {
            // Editor info
            struct: struct,
            node: node,
            component: component,
            componentNode: componentNode,
            isComponent: !!component,
            kind: kind,
            inComponent: el.hasAttribute('data-qs-in-component'),
            textOnly: false,
            repeatLabel: el.getAttribute('data-qs-repeat-label'),
            repeatCount: el.hasAttribute('data-qs-repeat-count') ? Number(el.getAttribute('data-qs-repeat-count')) : null,
            // The name the entry of the closest repeat goes by, for a component added there to take its data from
            repeatAlias: el.closest('[data-qs-repeat]')?.getAttribute('data-qs-repeat') || null,
            // DOM info
            tag: el.tagName.toLowerCase(),
            id: NAME.test(el.id) ? el.id : null,
            classes: typeof el.className === 'string' && authorClasses.length ? authorClasses.join(' ') : null,
            classList: authorClasses.filter(c => NAME.test(c)),
            childCount: el.children.length,
            textContent: textContent,
            textKeys: textKeys.slice(0, 1000),
            params: params,
            // Navigation info
            hasParent: hasParent,
            hasPrevSibling: hasPrevSibling,
            hasNextSibling: hasNextSibling,
            hasChildren: hasChildren,
            // Whether an insert INSIDE this node is one the server accepts: the rule the drag
            // follows, read by the Add panel to offer "Inside" only where it can land.
            holdsChildren: !cannotHoldChildren(el),
            // Whether text placed beside this node continues its line, read by the Add panel's
            // Text tab to offer Before / After there.
            inline: isInlineLevel(el),
            // An element with nothing in it is there to be filled: the simple Add starts on Inside
            empty: el.children.length === 0 && el.textContent.trim() === '',
            // Whether what is added inside it, or beside it, lands in a form: what a new button does depends on it
            inForm: el.closest('form') !== null,
            besideInForm: !!el.parentElement && el.parentElement.closest('form') !== null,
            // A structure a wizard made, by its kind and its id, and a table's sizes: Translate from CSV needs them
            complex: ownName(el, 'data-qs-complex'),
            complexId: ownName(el, 'data-qs-complex-id'),
            table: tableSizes(el)
        };
    }

    function ownName(el, attribute) {
        const value = el.getAttribute(attribute);
        return value !== null && NAME.test(value) ? value : null;
    }

    /** A table's own rows and columns, its header apart; null for any other element. */
    function tableSizes(el) {
        if (el.tagName !== 'TABLE') return null;
        const head = el.querySelector(':scope > thead');
        const body = el.querySelector(':scope > tbody');
        const rows = body ? body.querySelectorAll(':scope > tr') : [];
        const cells = row => (row ? row.querySelectorAll(':scope > th, :scope > td').length : 0);
        const headerCols = head ? cells(head.querySelector(':scope > tr')) : 0;
        return {
            hasHead: head !== null,
            headerCols: headerCols,
            bodyRows: rows.length,
            cols: Math.max(headerCols, cells(rows[0]))
        };
    }
    
    // ===== DRAG MODE FUNCTIONALITY =====
    
    function enableDragMode() {
        // Mark all draggable elements
        document.querySelectorAll('[data-qs-node]').forEach(el => {
            // Only mark top-level nodes or component roots as draggable
            if (!el.hasAttribute('data-qs-in-component') || el.hasAttribute('data-qs-component')) {
                el.classList.add('qs-draggable');
            }
        });
        
        // Create drop indicator
        dropIndicator = document.createElement('div');
        dropIndicator.className = 'qs-drop-indicator';
        dropIndicator.style.display = 'none';
        document.body.appendChild(dropIndicator);
        
        // Reset Phase 1/2 state
        dragSelectedElement = null;
        dragLocked = false;
        dragLockPersistent = false;
        
        // Notify parent to show drag options and set initial hint
        post('dragModeReady', { undoCount: dragUndoStack.length, redoCount: dragRedoStack.length });
        
        console.log('[QuickSite] Drag mode enabled (Phase 1: select)');
    }
    
    function disableDragMode() {
        // Remove draggable class from all elements
        document.querySelectorAll('.qs-draggable').forEach(el => {
            el.classList.remove('qs-draggable', 'qs-dragging', 'qs-drag-over', 'qs-drag-shifting', 'qs-drag-rollback', 'qs-drag-selected', 'qs-drag-locked');
        });
        
        // Remove drop indicator
        if (dropIndicator) {
            dropIndicator.remove();
            dropIndicator = null;
        }
        
        // Remove ghost
        if (dragGhost) {
            dragGhost.remove();
            dragGhost = null;
        }
        
        // Clear long-press timer
        if (longPressTimer) {
            clearTimeout(longPressTimer);
            longPressTimer = null;
        }
        
        isDragging = false;
        dragActivated = false;
        dragElement = null;
        dragPendingElement = null;
        dragInfo = null;
        dropTarget = null;
        dropPosition = null;
        dragSelectedElement = null;
        dragLocked = false;
        dragLockPersistent = false;
        
        // Note: undo/redo stacks are cleared when leaving drag mode
        dragUndoStack = [];
        dragRedoStack = [];
        
        console.log('[QuickSite] Drag mode disabled');
    }
    
    // ===== DRAG PHASE 1: Selection =====
    
    function dragSelectElement(el) {
        if (!el) return;
        // Clear previous selection
        if (dragSelectedElement) {
            dragSelectedElement.classList.remove('qs-drag-selected', 'qs-drag-locked');
        }
        dragSelectedElement = el;
        dragLocked = false;
        el.classList.add('qs-drag-selected');
        
        // Send element info to parent for info panel
        post('dragElementSelected', getElementInfo(el));
    }
    
    function dragLockElement(persistent) {
        if (!dragSelectedElement) return;
        dragLocked = true;
        dragLockPersistent = !!persistent;
        dragSelectedElement.classList.remove('qs-drag-selected');
        dragSelectedElement.classList.add('qs-drag-locked');
        
        post('dragElementLocked', { persistent: dragLockPersistent });
        
        console.log('[QuickSite] Drag Phase 2: locked', dragLockPersistent ? '(persistent)' : '(momentary)');
    }
    
    function dragUnlockElement() {
        if (!dragSelectedElement) return;
        dragLocked = false;
        dragLockPersistent = false;
        dragSelectedElement.classList.remove('qs-drag-locked');
        dragSelectedElement.classList.add('qs-drag-selected');
        
        post('dragElementUnlocked', getDragNavInfo(dragSelectedElement));
        
        console.log('[QuickSite] Drag: unlocked, back to Phase 1');
    }
    
    function toggleDragLockPersistent() {
        if (!dragSelectedElement) return;
        if (dragLocked && dragLockPersistent) {
            // Unlock
            dragUnlockElement();
        } else {
            // Lock (persistent)
            dragLockElement(true);
        }
    }
    
    // ===== DRAG NAVIGATION HELPERS =====
    
    function getDragNavInfo(el) {
        if (!el) return { hasParent: false, hasPrevSibling: false, hasNextSibling: false, hasChildren: false };
        const parent = el.parentElement ? el.parentElement.closest('[data-qs-node]') : null;
        let hasPrevSibling = false, hasNextSibling = false;
        if (el.parentElement) {
            const siblings = Array.from(el.parentElement.children).filter(c => c.hasAttribute('data-qs-node'));
            const idx = siblings.indexOf(el);
            hasPrevSibling = idx > 0;
            hasNextSibling = idx < siblings.length - 1;
        }
        return {
            hasParent: !!parent,
            hasPrevSibling: hasPrevSibling,
            hasNextSibling: hasNextSibling,
            hasChildren: el.querySelector('[data-qs-node]') !== null
        };
    }
    
    // ===== DRAG ARROW NAVIGATION (Phase 1) =====
    
    function dragNavigateParent() {
        if (!dragSelectedElement || dragLocked) return false;
        const parent = dragSelectedElement.parentElement ? dragSelectedElement.parentElement.closest('[data-qs-node]') : null;
        if (parent && parent.classList.contains('qs-draggable')) {
            dragSelectElement(parent);
            parent.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return true;
        }
        return false;
    }
    
    function dragNavigateChild() {
        if (!dragSelectedElement || dragLocked) return false;
        const firstChild = dragSelectedElement.querySelector('[data-qs-node]');
        if (firstChild && firstChild.classList.contains('qs-draggable')) {
            dragSelectElement(firstChild);
            firstChild.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return true;
        }
        return false;
    }
    
    function dragNavigatePrevSibling() {
        if (!dragSelectedElement || dragLocked) return false;
        if (!dragSelectedElement.parentElement) return false;
        const siblings = Array.from(dragSelectedElement.parentElement.children).filter(c => c.hasAttribute('data-qs-node'));
        const idx = siblings.indexOf(dragSelectedElement);
        if (idx > 0) {
            dragSelectElement(siblings[idx - 1]);
            siblings[idx - 1].scrollIntoView({ behavior: 'smooth', block: 'center' });
            return true;
        }
        return false;
    }
    
    function dragNavigateNextSibling() {
        if (!dragSelectedElement || dragLocked) return false;
        if (!dragSelectedElement.parentElement) return false;
        const siblings = Array.from(dragSelectedElement.parentElement.children).filter(c => c.hasAttribute('data-qs-node'));
        const idx = siblings.indexOf(dragSelectedElement);
        if (idx < siblings.length - 1) {
            dragSelectElement(siblings[idx + 1]);
            siblings[idx + 1].scrollIntoView({ behavior: 'smooth', block: 'center' });
            return true;
        }
        return false;
    }
    
    // ===== DRAG UNDO/REDO =====

    /** The moves announced so far, each settled before the next is made. */
    let movesDone = Promise.resolve();

    /**
     * A move, an undo or a redo in its turn: once the one before has its answer. Until then the structure's numbers are still
     * the old ones, and the next move would name other nodes to the server.
     */
    function inTurn(step) {
        movesDone = movesDone.then(step).catch(err => console.error('[QuickSite] A move failed:', err));
    }

    /**
     * A move made in the page, told to the panel, which saves it and answers with a yes or a no. Saved, the structure is
     * numbered again and the element shown. Refused, `takeBack` undoes it, and nothing is announced: a refusal never makes
     * another save. Settled once the page stands as the server has it.
     */
    function announceMove(entry, move, takeBack) {
        return ask('elementMoved', move).then(function(answer) {
            if (answer && answer.saved === true) {
                reindexAllNodes(entry.struct);
                flash(entry.element);
                return;
            }
            takeBack();
            notifyDragStackState();
        });
    }

    /** An element put in a parent, before a sibling when it is still there, else last. */
    function place(el, parent, nextSibling) {
        if (nextSibling && nextSibling.parentNode === parent) parent.insertBefore(el, nextSibling);
        else parent.appendChild(el);
    }

    function dropFrom(stack, entry) {
        const at = stack.indexOf(entry);
        if (at !== -1) stack.splice(at, 1);
    }

    /** Eases an element back to its look after a move taken back or given up. */
    function easeBack(el) {
        el.classList.add('qs-drag-rollback');
        setTimeout(() => { el.classList.remove('qs-drag-rollback'); }, 300);
    }

    /** The element moved, brought into view and outlined a moment. */
    function flash(el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        el.style.outline = '3px solid var(--primary, #3b82f6)';
        el.style.outlineOffset = '2px';
        setTimeout(() => {
            el.style.outline = '';
            el.style.outlineOffset = '';
            if (!el.getAttribute('style')) el.removeAttribute('style');
        }, 1500);
    }

    /** With live data, an element taken to another repeat shows that one's first entry, which only the server knows. */
    function crossesRepeats(fromParent, toParent) {
        return new URLSearchParams(location.search).get('_live') === '1'
            && fromParent?.closest('[data-qs-repeat]') !== toParent?.closest('[data-qs-repeat]');
    }
    
    function dragPushUndo(entry) {
        dragUndoStack.push(entry);
        dragRedoStack = []; // Clear redo on new move
        notifyDragStackState();
    }
    
    function notifyDragStackState() {
        post('dragStackUpdate', { undoCount: dragUndoStack.length, redoCount: dragRedoStack.length });
    }
    
    function dragUndoMove() {
        if (dragUndoStack.length === 0) return;
        const entry = dragUndoStack.pop();
        const el = entry.element;
        
        // The redo entry: the element goes back where it came from (old), and a redo takes it
        // to where it stands now (new).
        const redoEntry = {
            element: el,
            oldParent: entry.oldParent,
            oldNextSibling: entry.oldNextSibling,
            newParent: el.parentNode,
            newNextSibling: el.nextElementSibling,
            struct: entry.struct
        };
        
        place(el, entry.oldParent, entry.oldNextSibling);
        dragRedoStack.push(redoEntry);
        notifyDragStackState();
        
        // Re-select the element at its restored position
        dragSelectElement(el);
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });

        return saveStep(entry, 'undo', redoEntry.newParent, function() {
            place(el, redoEntry.newParent, redoEntry.newNextSibling);
            dropFrom(dragRedoStack, redoEntry);
            dragUndoStack.push(entry);
        });
    }
    
    function dragRedoMove() {
        if (dragRedoStack.length === 0) return;
        const entry = dragRedoStack.pop();
        const el = entry.element;
        
        // The undo entry: an undo takes the element back to where it stands now (old); the redo
        // takes it to where the move had put it (new).
        const undoEntry = {
            element: el,
            oldParent: el.parentNode,
            oldNextSibling: el.nextElementSibling,
            newParent: entry.newParent,
            newNextSibling: entry.newNextSibling,
            struct: entry.struct
        };
        
        place(el, entry.newParent, entry.newNextSibling);
        dragUndoStack.push(undoEntry);
        notifyDragStackState();
        
        // Re-select the element at its new position
        dragSelectElement(el);
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });

        return saveStep(entry, 'redo', undoEntry.oldParent, function() {
            place(el, undoEntry.oldParent, undoEntry.oldNextSibling);
            dropFrom(dragUndoStack, undoEntry);
            dragRedoStack.push(entry);
        });
    }
    
    /**
     * An undo or a redo, made in the page already, announced as the move it is: where the element stands now, told by a
     * sibling or its parent.
     */
    function saveStep(entry, kind, fromParent, takeBack) {
        const element = entry.element;
        // Menu, page and footer nodes can be DOM siblings but have separate node IDs.
        const targetSelector = qsStructSel(entry.struct) + '[data-qs-node]:not([data-qs-node=""])';
        let targetEl = element.previousElementSibling;
        let position = 'after';
        while (targetEl && !targetEl.matches(targetSelector)) {
            targetEl = targetEl.previousElementSibling;
        }
        if (!targetEl) {
            targetEl = element.nextElementSibling;
            position = 'before';
            while (targetEl && !targetEl.matches(targetSelector)) {
                targetEl = targetEl.nextElementSibling;
            }
        }
        if (!targetEl) {
            targetEl = element.parentElement?.closest(targetSelector);
            position = 'inside-end';
        }
        
        if (!targetEl) {
            console.warn('[QuickSite] Undo/redo: could not determine target element');
            return;
        }

        return announceMove(entry, {
            struct: entry.struct,
            source: element.getAttribute('data-qs-node'),
            target: targetEl.getAttribute('data-qs-node'),
            position: position,
            move: kind,
            repeatScopeChanged: crossesRepeats(fromParent, element.parentElement)
        }, function() {
            takeBack();
            easeBack(element);
            if (dragSelectedElement === element) dragSelectElement(element);
        });
    }
    
    // ===== TEXT MODE FUNCTIONALITY =====
    
    function enableTextMode() {
        // Mark all text-editable elements
        document.querySelectorAll('[data-qs-textkey]').forEach(el => {
            el.classList.add('qs-text-editable');
        });
    }
    
    function disableTextMode() {
        // Cancel any active editing
        if (editingElement) {
            cancelTextEdit();
        }
        
        // Remove editable class from all elements
        document.querySelectorAll('.qs-text-editable').forEach(el => {
            el.classList.remove('qs-text-editable', 'qs-text-editing');
        });
        console.log('[QuickSite] Text mode disabled');
    }
    
    /**
     * Whether a text is edited with its formatting: a translation's word (a raw text takes no marker), outside any
     * element that shows no formatting, with the grammar's script and list at hand.
     */
    function editsFormatting(el) {
        if (!window.QSTextMarkers || !textMarkers) return false;
        if (el.hasAttribute('data-qs-raw')) return false;
        return !(plainTextTags.length && el.closest(plainTextTags.join(',')));
    }

    /** The word an edited text holds: its sentence written back with its markers, or its words alone. */
    function writtenWord(el) {
        return (editsFormatting(el) ? window.QSTextMarkers.write(el, textMarkers) : el.textContent).trim();
    }

    /** Show a word in an edited text, as the renderer draws it in this frame. */
    function showWord(el, word) {
        if (editsFormatting(el)) {
            el.replaceChildren(window.QSTextMarkers.read(document, word, textMarkers, { editor: true }));
        } else {
            el.textContent = word;
        }
    }

    /** A word just saved, shown in every other text of its key as the renderer draws it there; the text being edited is left alone. */
    function showSavedWord(key, word) {
        document.querySelectorAll(qsAttr('data-qs-textkey', key)).forEach(function(el) {
            if (el.getAttribute('contenteditable') === 'true') return;
            const plain = window.QSTextMarkers && textMarkers && plainTextTags.length && el.closest(plainTextTags.join(','));
            // Inside an element that shows no formatting, the words alone
            if (plain) el.textContent = window.QSTextMarkers.remove(word, textMarkers);
            else showWord(el, word);
        });
    }

    /** A line break where the caret is, inside the text being edited (Shift+Enter). */
    function insertLineBreak() {
        const selection = window.getSelection();
        if (!selection || selection.rangeCount === 0) return;
        const range = selection.getRangeAt(0);
        if (!editingElement.contains(range.commonAncestorContainer)) return;
        range.deleteContents();
        const br = document.createElement('br');
        range.insertNode(br);
        range.setStartAfter(br);
        range.collapse(true);
        selection.removeAllRanges();
        selection.addRange(range);
    }

    /** Bold, italic or underline on the selection of the text being edited (Ctrl+B, Ctrl+I, Ctrl+U). */
    function applyFormat(command) {
        // The browser writes the element (<b>, <i>, <u>), not a styled span, where it can; a styled span it
        // writes anyway is read as the element when the sentence is written back (QSTextMarkers.write()).
        document.execCommand('styleWithCSS', false, false);
        document.execCommand(command, false, null);
    }

    function startTextEdit(el) {
        if (el.hasAttribute('data-qs-row-text')) {
            post('repeatTextEditBlocked');
            return;
        }
        if (editingElement) {
            // Save current edit before starting new one
            finishTextEdit();
        }

        editingElement = el;
        editingTextKey = el.getAttribute('data-qs-textkey');
        originalNodes = Array.from(el.childNodes, node => node.cloneNode(true));
        originalWord = writtenWord(el);

        el.classList.add('qs-text-editing');
        el.setAttribute('contenteditable', 'true');
        el.focus();
        selectWholeText(el);
        
        // Send element info to parent for info bar display
        // Text-only nodes have data-qs-node directly on the span
        const isTextOnly = el.hasAttribute('data-qs-textonly');
        const nodeEl = isTextOnly ? el : el.closest('[data-qs-node]');
        if (nodeEl) {
            const info = getElementInfo(nodeEl);
            // The text alone, not the <span> that carries it in this frame
            post('textElementInfo', { element: isTextOnly ? Object.assign(info, {
                component: null, componentNode: null, isComponent: false, kind: 'element', textOnly: true,
                tag: null, id: null, classes: null, classList: [], childCount: 0, params: {}, repeatLabel: null,
                textContent: el.textContent.trim().substring(0, 100), textKeys: [editingTextKey],
                hasParent: true, hasPrevSibling: false, hasNextSibling: false, hasChildren: false
            }) : info });
        }

        // A raw text is its own word. A translated one is edited as it is stored, which the page may draw otherwise (a
        // placeholder it filled: {{__lang}}, a parameter, a resolved value): the panel is asked for that word alone, and
        // nothing is typed until it comes. A key it has no word for is edited as drawn. Escape and an unchanged save put
        // the drawing back.
        if (!el.hasAttribute('data-qs-raw')) editStoredWord(el);
    }

    /** Select all of an edited text, for easy replacement. */
    function selectWholeText(el) {
        const selection = window.getSelection();
        const range = document.createRange();
        range.selectNodeContents(el);
        selection.removeAllRanges();
        selection.addRange(range);
    }

    function editStoredWord(el) {
        const nodes = originalNodes;    // this edit, and not a later one of the same text
        wordPending = true;
        ask('wordFor', { key: editingTextKey }, 5000).then(function(answer) {
            if (editingElement !== el || originalNodes !== nodes) return;
            wordPending = false;
            const stored = answer ? answer.word : null;
            if (typeof stored !== 'string' || stored === originalWord) return;
            showWord(el, stored);
            originalWord = writtenWord(el);
            selectWholeText(el);
        });
    }

    /** No text is being edited any more. */
    function endTextEdit() {
        editingElement.classList.remove('qs-text-editing');
        editingElement.setAttribute('contenteditable', 'false');
        editingElement = null;
        editingTextKey = null;
        originalNodes = null;
        originalWord = null;
        wordPending = false;
    }

    function finishTextEdit() {
        if (!editingElement) return;

        const el = editingElement;
        const nodes = originalNodes;
        const newText = writtenWord(el);
        if (newText === originalWord) {
            // Whether the text changed is decided on the word it writes, so an unchanged text writes
            // nothing and keeps its nodes.
            el.replaceChildren(...nodes);
            endTextEdit();
            return;
        }

        // A raw text is no translation key: its node names it in the structure
        const raw = editingTextKey.startsWith('__RAW__');
        const edited = {
            struct: el.closest('[data-qs-struct]')?.getAttribute('data-qs-struct') || '',
            node: el.closest('[data-qs-node]')?.getAttribute('data-qs-node') || '',
            key: raw ? null : editingTextKey,
            word: newText
        };
        // A changed text is left holding exactly the word that is saved, drawn as the page draws it: whatever else
        // reached it while it was editable (a dropped picture, a style the sentence cannot hold) leaves the page now
        // rather than at the next reload.
        showWord(el, newText);
        endTextEdit();
        ask('textEdited', edited).then(function(answer) {
            if (answer && answer.saved === true) return;
            // Not saved: the text shows what it showed before, unless it is being edited again
            if (editingElement === el) originalNodes = nodes;
            else el.replaceChildren(...nodes);
        });
    }

    function cancelTextEdit() {
        if (!editingElement) return;
        // Restore the nodes the text had when the edit started
        editingElement.replaceChildren(...originalNodes);
        endTextEdit();
    }
    
    // ===== STYLE MODE FUNCTIONALITY =====
    
    function enableStyleMode() {
        // Mark all styleable elements
        document.querySelectorAll('[data-qs-node]').forEach(el => {
            el.classList.add('qs-styleable');
        });
        console.log('[QuickSite] Style mode enabled');
    }
    
    function disableStyleMode() {
        // Remove styleable class from all elements
        document.querySelectorAll('.qs-styleable').forEach(el => {
            el.classList.remove('qs-styleable', 'qs-style-selected');
        });
        console.log('[QuickSite] Style mode disabled');
    }
    
    // Clear style selection (called from parent)
    function clearStyleSelection() {
        document.querySelectorAll('.qs-style-selected').forEach(el => {
            el.classList.remove('qs-style-selected');
        });
    }
    
    // ===== JS MODE FUNCTIONALITY =====
    
    // Event attributes to check for interactions
    const interactionEvents = ['onclick', 'ondblclick', 'onmouseover', 'onmouseout', 
        'onmouseenter', 'onmouseleave', 'onfocus', 'onblur', 'oninput', 'onchange',
        'onsubmit', 'onreset', 'ontoggle', 'onplay', 'onpause', 'onended'];
    
    let jsTooltip = null;
    
    function hasInteractions(el) {
        // Check if element has any event attributes with QS.* calls
        // ({{call:...}} gets transformed to QS.functionName(...) at render time)
        for (const event of interactionEvents) {
            const attr = el.getAttribute(event);
            if (attr && (attr.includes('QS.') || attr.includes('{{call:'))) {
                return true;
            }
        }
        return false;
    }
    
    function getInteractionSummary(el) {
        // Get summary of all interactions on element
        const summary = [];
        for (const event of interactionEvents) {
            const attr = el.getAttribute(event);
            if (attr && (attr.includes('QS.') || attr.includes('{{call:'))) {
                // Extract QS.* function calls
                const qsMatches = attr.match(/QS\.(\w+)\([^)]*\)/g) || [];
                const callMatches = attr.match(/\{\{call:([^}]+)\}\}/g) || [];
                
                const funcs = [];
                // Parse QS.func() format
                qsMatches.forEach(m => {
                    funcs.push(m.replace('QS.', ''));
                });
                // Parse {{call:...}} format (fallback)
                callMatches.forEach(m => {
                    const inner = m.replace('{{call:', '').replace('}}', '');
                    const parts = inner.split(':');
                    funcs.push(parts[0] + '(' + (parts.slice(1).join(',') || '') + ')');
                });
                
                if (funcs.length > 0) {
                    summary.push(event + ': ' + funcs.join(', '));
                }
            }
        }
        return summary.join('\n');
    }
    
    function showJsTooltip(el, e) {
        if (!hasInteractions(el)) return;
        
        if (!jsTooltip) {
            jsTooltip = document.createElement('div');
            jsTooltip.className = 'qs-interaction-tooltip';
            document.body.appendChild(jsTooltip);
        }
        
        const summary = getInteractionSummary(el);
        if (!summary) return;
        
        jsTooltip.textContent = summary;
        jsTooltip.style.display = 'block';
        jsTooltip.style.left = (e.clientX + 15) + 'px';
        jsTooltip.style.top = (e.clientY + 15) + 'px';
    }
    
    function hideJsTooltip() {
        if (jsTooltip) {
            jsTooltip.style.display = 'none';
        }
    }
    
    function enableJsMode() {
        // Mark all interactable elements (elements with data-qs-node)
        document.querySelectorAll('[data-qs-node]').forEach(el => {
            el.classList.add('qs-interactable');
            
            // Mark elements that have interactions with badge
            if (hasInteractions(el)) {
                el.classList.add('qs-has-interaction');
            }
            
            // Add hover listener for tooltip
            el._jsHoverHandler = (e) => showJsTooltip(el, e);
            el._jsLeaveHandler = () => hideJsTooltip();
            el.addEventListener('mouseenter', el._jsHoverHandler);
            el.addEventListener('mouseleave', el._jsLeaveHandler);
        });
        console.log('[QuickSite] JS mode enabled');
    }
    
    function disableJsMode() {
        // Remove interactable class and badges from all elements
        document.querySelectorAll('.qs-interactable').forEach(el => {
            el.classList.remove('qs-interactable', 'qs-js-selected', 'qs-has-interaction');
            
            // Remove hover listeners
            if (el._jsHoverHandler) {
                el.removeEventListener('mouseenter', el._jsHoverHandler);
                el.removeEventListener('mouseleave', el._jsLeaveHandler);
                delete el._jsHoverHandler;
                delete el._jsLeaveHandler;
            }
        });
        hideJsTooltip();
        console.log('[QuickSite] JS mode disabled');
    }
    
    // Clear JS selection (called from parent)
    function clearJsSelection() {
        document.querySelectorAll('.qs-js-selected').forEach(el => {
            el.classList.remove('qs-js-selected');
        });
    }
    
    /**
     * Whether a drop INSIDE this element is one the server refuses: a text node, a
     * component call, or a void element (img, input, br...), which HTML gives no
     * children. The browser's own serializer says which tags are void (it writes no
     * closing tag for one), so the editor keeps no copy of the list.
     */
    // Whether the page shows this element inline-level (inline, inline-block, inline-flex…): the
    // browser's own answer, after the author's CSS — a link styled as a block is not inline, a
    // bold word is. Text placed beside an inline element continues the same line.
    function isInlineLevel(el) {
        const display = String(window.getComputedStyle(el).display || '').trim();
        return /^inline(?:$|[\s-])/.test(display);
    }

    function cannotHoldChildren(el) {
        if (el.hasAttribute('data-qs-textonly') || el.hasAttribute('data-qs-component')) return true;
        const tag = el.tagName.toLowerCase();
        return !document.createElement(tag).outerHTML.endsWith('</' + tag + '>');
    }

    function canDropAt(source, target, position) {
        if (!source || !target) return false;
        if (source === target) return false;
        
        // Can't drop a parent into/around its own descendant
        // DOM throws HierarchyRequestError: "The new child is an ancestor of the parent"
        if (source.contains(target)) return false;
        
        // Must be in the same structure (page, menu, footer, component)
        const sourceStruct = source.getAttribute('data-qs-struct');
        const targetStruct = target.getAttribute('data-qs-struct');
        if (sourceStruct !== targetStruct) return false;
        
        // 'inside' only into an element that can hold children (the zones below never
        // offer it over one that cannot). Cross-level moves are allowed: the server supports them.
        if (position === 'inside' && cannotHoldChildren(target)) return false;
        return true;
    }
    
    function showDropIndicator(targetEl, position) {
        if (!dropIndicator || !targetEl) return;
        
        const rect = targetEl.getBoundingClientRect();
        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        const scrollLeft = window.pageXOffset || document.documentElement.scrollLeft;
        
        if (position === 'inside') {
            // Show as a border around the whole element
            dropIndicator.style.display = 'block';
            dropIndicator.style.left = (rect.left + scrollLeft) + 'px';
            dropIndicator.style.top = (rect.top + scrollTop) + 'px';
            dropIndicator.style.width = rect.width + 'px';
            dropIndicator.style.height = rect.height + 'px';
            dropIndicator.classList.add('qs-drop-inside');
        } else {
            dropIndicator.classList.remove('qs-drop-inside');
            dropIndicator.style.height = '4px';
            dropIndicator.style.display = 'block';
            dropIndicator.style.left = (rect.left + scrollLeft) + 'px';
            dropIndicator.style.width = rect.width + 'px';
            
            if (position === 'before') {
                dropIndicator.style.top = (rect.top + scrollTop - 2) + 'px';
            } else {
                dropIndicator.style.top = (rect.bottom + scrollTop - 2) + 'px';
            }
        }
    }
    
    function hideDropIndicator() {
        if (dropIndicator) {
            dropIndicator.style.display = 'none';
            dropIndicator.classList.remove('qs-drop-inside');
            dropIndicator.style.height = '4px';
        }
    }
    
    /**
     * Check if the intended drop represents a meaningful change from the element's
     * original position. This is checked BEFORE any DOM move, comparing against
     * the element's current (original) DOM position.
     */
    function isMeaningfulMove(dragEl, target, position) {
        if (!target || !position) return false;
        
        if (position === 'inside') {
            // Moving inside a different parent is always meaningful.
            // Even if already a child — appendChild moves to last, which may differ.
            return true;
        }
        if (position === 'before') {
            // Not meaningful if element is already immediately before target
            return dragEl.nextElementSibling !== target;
        }
        if (position === 'after') {
            // Not meaningful if element is already immediately after target
            return target.nextElementSibling !== dragEl;
        }
        return false;
    }
    
    function handleDragStart(e, el) {
        // Clear any leftover state from previous drag
        if (dragElement) {
            dragElement.classList.remove('qs-dragging');
        }
        if (dragGhost) {
            dragGhost.remove();
            dragGhost = null;
        }
        dragElement = null;
        
        // Don't activate drag immediately — wait for threshold
        dragPendingElement = el;
        dragStartX = e.clientX;
        dragStartY = e.clientY;
        isDragging = true;
        dragActivated = false;
        
        // Capture element info NOW (original IDs before any DOM moves)
        dragInfo = getElementInfo(el);
    }
    
    function activateDrag(e) {
        if (!dragPendingElement) return;
        
        dragElement = dragPendingElement;
        dragPendingElement = null;
        dragActivated = true;
        
        // Add dragging class
        dragElement.classList.add('qs-dragging');
        
        // Create ghost clone that follows cursor
        dragGhost = dragElement.cloneNode(true);
        dragGhost.className = 'qs-drag-ghost';
        dragGhost.style.width = dragElement.offsetWidth + 'px';
        dragGhost.style.height = dragElement.offsetHeight + 'px';
        document.body.appendChild(dragGhost);
        positionGhost(e);
        
        // Add transition class to siblings for smooth shifting
        const parent = dragElement.parentNode;
        if (parent) {
            Array.from(parent.children).forEach(child => {
                if (child !== dragElement && child.hasAttribute('data-qs-node')) {
                    child.classList.add('qs-drag-shifting');
                }
            });
        }
        
        // Notify parent with element info (so info panel shows details)
        post('dragStarted', dragInfo);
    }
    
    function positionGhost(e) {
        if (!dragGhost) return;
        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        const scrollLeft = window.pageXOffset || document.documentElement.scrollLeft;
        dragGhost.style.left = (e.clientX + scrollLeft + 12) + 'px';
        dragGhost.style.top = (e.clientY + scrollTop - 12) + 'px';
    }
    
    function handleDragMove(e) {
        if (!isDragging) return;
        
        // Check threshold before activating
        if (!dragActivated) {
            const dx = e.clientX - dragStartX;
            const dy = e.clientY - dragStartY;
            if (Math.sqrt(dx * dx + dy * dy) < dragThreshold) return;
            activateDrag(e);
        }
        
        if (!dragElement) return;
        
        // Move ghost
        positionGhost(e);
        
        // Find potential drop target
        // Ghost already has pointer-events: none via CSS
        dragGhost.style.pointerEvents = 'none';
        
        const elementsAtPoint = document.elementsFromPoint(e.clientX, e.clientY);
        let foundTarget = null;
        
        for (const el of elementsAtPoint) {
            if (el === dragElement || el === dragGhost || el === dropIndicator) continue;
            // Skip descendants of dragElement (element stays in place, children intercept)
            if (dragElement.contains(el)) continue;
            if (el.classList.contains('qs-draggable')) {
                foundTarget = el;
                break;
            }
        }
        
        if (foundTarget) {
            // 3-zone detection: 30% top = before, 40% middle = inside, 30% bottom = after
            // For very small elements (< 30px), and for one that cannot hold children (a text
            // node, a component call, a void element), skip 'inside' — only before/after.
            const rect = foundTarget.getBoundingClientRect();
            const relY = e.clientY - rect.top;
            const height = rect.height;
            let position;
            if (height < 30 || cannotHoldChildren(foundTarget)) {
                position = relY < height / 2 ? 'before' : 'after';
            } else {
                const edgeZone = height * 0.30;
                if (relY < edgeZone) {
                    position = 'before';
                } else if (relY > height - edgeZone) {
                    position = 'after';
                } else {
                    position = 'inside';
                }
            }
            
            if (canDropAt(dragElement, foundTarget, position)) {
                // Clear previous drop target highlight
                if (dropTarget && dropTarget !== foundTarget) {
                    dropTarget.classList.remove('qs-drag-over', 'qs-drop-target-inside');
                }
                
                dropTarget = foundTarget;
                dropPosition = position;
                
                if (position === 'inside') {
                    foundTarget.classList.add('qs-drop-target-inside');
                    foundTarget.classList.remove('qs-drag-over');
                } else {
                    foundTarget.classList.add('qs-drag-over');
                    foundTarget.classList.remove('qs-drop-target-inside');
                }
                
                // Show drop indicator (visual-only — no live DOM moves)
                showDropIndicator(foundTarget, position);
            } else {
                // canDropAt failed — clear drop target
                if (dropTarget) {
                    dropTarget.classList.remove('qs-drag-over', 'qs-drop-target-inside');
                    dropTarget = null;
                    dropPosition = null;
                    hideDropIndicator();
                }
            }
        }
        // When foundTarget is null (cursor over dragElement itself or empty space),
        // keep the current dropTarget — don't clear it.
    }
    
    function handleDragEnd(e) {
        if (!isDragging) return;
        
        // If threshold wasn't met (quick click on locked element), just cancel
        if (!dragActivated) {
            isDragging = false;
            dragPendingElement = null;
            dragInfo = null;
            
            // If momentary lock (from long-press), unlock back to Phase 1
            if (dragLocked && !dragLockPersistent) {
                dragUnlockElement();
            }
            return;
        }
        
        // Clean up visual state
        if (dragElement) {
            dragElement.classList.remove('qs-dragging');
        }
        if (dropTarget) {
            dropTarget.classList.remove('qs-drag-over', 'qs-drop-target-inside');
        }
        
        // Hide drop indicator
        hideDropIndicator();
        
        // Remove ghost
        if (dragGhost) {
            dragGhost.remove();
            dragGhost = null;
        }
        
        // Remove shifting transition class from siblings
        document.querySelectorAll('.qs-drag-shifting').forEach(el => {
            el.classList.remove('qs-drag-shifting');
        });
        // Clean up any stray drop-target classes
        document.querySelectorAll('.qs-drop-target-inside').forEach(el => {
            el.classList.remove('qs-drop-target-inside');
        });
        
        // Check if we have a valid and meaningful move.
        if (dragElement && dropTarget && dropPosition && isMeaningfulMove(dragElement, dropTarget, dropPosition)) {
            const el = dragElement, target = dropTarget, position = dropPosition;
            inTurn(() => dropElement(el, target, position));
        }
        
        isDragging = false;
        dragActivated = false;
        dragInfo = null;
        dropTarget = null;
        dropPosition = null;
        
        // After drop: handle lock state
        if (dragLockPersistent && dragSelectedElement) {
            // Persistent lock: element stays locked, re-apply visual
            dragSelectedElement.classList.add('qs-drag-locked');
        } else if (dragLocked && !dragLockPersistent) {
            // Momentary lock (long-press): unlock back to Phase 1
            dragLocked = false;
            if (dragSelectedElement) {
                dragSelectedElement.classList.remove('qs-drag-locked');
                dragSelectedElement.classList.add('qs-drag-selected');
            }
            post('dragElementUnlocked', getDragNavInfo(dragSelectedElement));
        } else {
            // Re-select the element in Phase 1 after drop
            if (dragSelectedElement) {
                dragSelectedElement.classList.add('qs-drag-selected');
            }
        }
        
        dragElement = null;
    }
    
    /** The drop: the element put before, after or last inside its target, and the move announced. */
    function dropElement(el, target, position) {
        // The page may have changed while the move before was being saved
        if (!el.isConnected || !target.isConnected || !canDropAt(el, target, position)) return;
        const entry = {
            element: el,
            oldParent: el.parentNode,
            oldNextSibling: el.nextElementSibling,
            struct: el.getAttribute('data-qs-struct')
        };
        const move = {
            struct: entry.struct,
            source: el.getAttribute('data-qs-node'),
            target: target.getAttribute('data-qs-node'),
            // A drop inside appends the element (the target's last child), so the server
            // is asked for the same place, 'inside-end': its 'inside' is the first child.
            position: position === 'inside' ? 'inside-end' : position,
            move: 'drop'
        };
        if (position === 'before') target.parentNode.insertBefore(el, target);
        else if (position === 'after') target.parentNode.insertBefore(el, target.nextSibling);
        else target.appendChild(el);

        entry.newParent = el.parentNode;
        entry.newNextSibling = el.nextElementSibling;
        dragPushUndo(entry);
        move.repeatScopeChanged = crossesRepeats(entry.oldParent, entry.newParent);
        return announceMove(entry, move, function() {
            place(el, entry.oldParent, entry.oldNextSibling);
            easeBack(el);
            // A refused move was never made: it is no step to undo.
            dropFrom(dragUndoStack, entry);
        });
    }

    // ===== EVENT HANDLERS =====
    
    // Hover handling
    document.addEventListener('mouseover', function(e) {
        if (currentMode !== 'select') return;
        
        const target = getSelectableTarget(e.target, e.clientX, e.clientY);
        if (!target || target === hoveredElement || target === selectedElement) return;
        
        clearHover();
        hoveredElement = target;
        target.classList.add('qs-hover');
    }, true);
    
    document.addEventListener('mouseout', function(e) {
        if (currentMode !== 'select') return;
        const target = getSelectableTarget(e.target, e.clientX, e.clientY);
        if (target && target === hoveredElement) {
            clearHover();
        }
    }, true);
    
    // ===== Navigation guard (capture phase) =====
    // From the first moment of the page: this script runs before anything is drawn, so a click made before the tools are
    // ready goes nowhere either.
    // Some previewed sites attach their own click handlers that call
    // window.location = ... programmatically — preventDefault on the bubble
    // phase doesn't stop that. Run a capture-phase blocker FIRST so we can
    // stopImmediatePropagation on links / form submits before the site's
    // own listeners get a chance to navigate. Only swallows nav-related
    // targets so regular text/selection clicks still reach the bubble
    // handler below for mode-specific behavior.
    function navTarget(el) {
        if (!el || !el.closest) return null;
        // Explicit nav / submit elements.
        const direct = el.closest('a[href], button[type="submit"], input[type="submit"], input[type="image"], input[type="reset"], button[type="reset"]');
        if (direct) return direct;
        // A bare <button> inside a <form> defaults to type="submit". Some
        // sites also wire button.onclick = () => form.submit() which never
        // fires a submit event — swallow the click before it runs.
        const btn = el.closest('button');
        if (btn && !btn.hasAttribute('type') && btn.closest('form')) return btn;
        return null;
    }
    document.addEventListener('click', function(e) {
        if (navTarget(e.target)) {
            e.preventDefault();
            e.stopPropagation();
            // stopImmediatePropagation would also kill the downstream
            // capture-phase listeners on `document` — including the
            // mode-specific select/style/js/add handlers below. Only
            // call it where there is NO downstream handler that
            // needs the click (drag, or no tool yet), so anchors /
            // form submits stay selectable in all authoring modes.
            //
            // Why: without that, anchor text is unreachable in Text mode,
            // and in select mode an <a> (an oauth-button) cannot be
            // selected because the nav guard eats the click before the
            // select handler runs.
            // The fix generalises: don't stop immediate propagation in
            // any mode whose downstream click listener lives in this
            // file. preventDefault + stopPropagation are enough to
            // block both browser navigation and site-attached element
            // handlers (those fire on target phase, which stopPropagation
            // in the capture phase prevents the event from reaching).
            var allowDownstream = (
                currentMode === 'select' || currentMode === 'style' ||
                currentMode === 'js'     || currentMode === 'add'   ||
                currentMode === 'text'
            );
            if (!allowDownstream) {
                e.stopImmediatePropagation();
            }
        }
    }, true);
    document.addEventListener('auxclick', function(e) {
        // Middle-click (button 1) on a link opens a new tab — block in editor.
        if (navTarget(e.target)) {
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
        }
    }, true);
    document.addEventListener('submit', function(e) {
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
    }, true);

    // Click handling
    document.addEventListener('click', function(e) {
        // Prevent link navigation in all editor modes
        if (currentMode === 'select' || currentMode === 'drag' || currentMode === 'text' || currentMode === 'style' || currentMode === 'js' || currentMode === 'add') {
            e.preventDefault();
            e.stopPropagation();
        }
        
        if (currentMode === 'select') {
            e.stopImmediatePropagation();
            
            const target = getSelectableTarget(e.target, e.clientX, e.clientY);
            if (target) {
                clearSelection();
                clearHover();
                
                selectedElement = target;
                target.classList.add('qs-selected');
                
                post('elementSelected', getElementInfo(target));
            }
            return false;
        }
        
        // Text mode: click on textkey element to edit
        if (currentMode === 'text') {
            const textEl = e.target.closest('[data-qs-textkey]');
            if (textEl && textEl !== editingElement) {
                startTextEdit(textEl);
            }
        }
        
        // Style mode: click on element to get style info
        if (currentMode === 'style') {
            e.stopImmediatePropagation();
            
            const target = getSelectableTarget(e.target, e.clientX, e.clientY);
            if (target) {
                // Remove previous selection
                document.querySelectorAll('.qs-style-selected').forEach(el => {
                    el.classList.remove('qs-style-selected');
                });
                
                selectedElement = target;
                target.classList.add('qs-style-selected');
                
                post('styleSelected', { element: getElementInfo(target) });
            }
            return false;
        }
        
        // JS mode: click on element to manage interactions
        if (currentMode === 'js') {
            e.stopImmediatePropagation();

            // The text-only walk-up lives in getSelectableTarget itself —
            // the same logic serves select / style / drag / add modes
            // uniformly.
            let target = getSelectableTarget(e.target, e.clientX, e.clientY);
            if (target) {
                // Remove previous selection
                document.querySelectorAll('.qs-js-selected').forEach(el => {
                    el.classList.remove('qs-js-selected');
                });

                selectedElement = target;
                target.classList.add('qs-js-selected');

                post('interactionSelected', { element: getElementInfo(target) });
            }
            return false;
        }
    }, true);
    
    // Keyboard handling for text editing and drag mode navigation
    document.addEventListener('keydown', function(e) {
        // JS mode: arrow keys navigate the current selection (mirror of select mode).
        // Iframe-side handler is needed because the iframe captures focus after
        // a click, so the parent-side keydown listener never receives arrow keys.
        if (currentMode === 'js' && selectedElement && selectedElement.hasAttribute && selectedElement.hasAttribute('data-qs-node')) {
            // Don't hijack arrows while typing in any input/textarea inside the iframe
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA' || e.target.isContentEditable) {
                // fall through to other handlers below
            } else {
                const struct = selectedElement.getAttribute('data-qs-struct');
                const nodeId = selectedElement.getAttribute('data-qs-node');
                if (struct && nodeId !== null) {
                    if (e.key === 'ArrowUp')    { e.preventDefault(); navigateToParent(struct, nodeId); return; }
                    if (e.key === 'ArrowDown')  { e.preventDefault(); navigateToFirstChild(struct, nodeId); return; }
                    if (e.key === 'ArrowLeft')  { e.preventDefault(); navigateToPrevSibling(struct, nodeId); return; }
                    if (e.key === 'ArrowRight') { e.preventDefault(); navigateToNextSibling(struct, nodeId); return; }
                }
            }
        }

        // Drag mode: arrow key navigation (Phase 1 only) and Escape
        if (currentMode === 'drag') {
            // Escape cancels active drag or unlocks
            if (e.key === 'Escape') {
                e.preventDefault();
                if (isDragging) {
                    // Clean up active drag
                    if (dragElement) dragElement.classList.remove('qs-dragging');
                    if (dropTarget) dropTarget.classList.remove('qs-drag-over');
                    if (dragGhost) { dragGhost.remove(); dragGhost = null; }
                    document.querySelectorAll('.qs-drag-shifting').forEach(el => el.classList.remove('qs-drag-shifting'));
                    hideDropIndicator();
                    
                    // The element never left its place: a move is made on release
                    if (dragActivated) easeBack(dragElement);
                    
                    isDragging = false;
                    dragActivated = false;
                    dragElement = null;
                    dragPendingElement = null;
                    dragInfo = null;
                    dropTarget = null;
                    dropPosition = null;
                    
                    // After cancelling drag, go back to Phase 1 with the element still selected
                    if (dragSelectedElement) {
                        dragLocked = false;
                        dragLockPersistent = false;
                        dragSelectedElement.classList.remove('qs-drag-locked');
                        dragSelectedElement.classList.add('qs-drag-selected');
                        post('dragElementUnlocked', getDragNavInfo(dragSelectedElement));
                    }
                } else if (dragLocked) {
                    // Unlock if locked
                    dragUnlockElement();
                } else if (dragSelectedElement) {
                    // Deselect
                    dragSelectedElement.classList.remove('qs-drag-selected');
                    dragSelectedElement = null;
                    post('dragElementDeselected');
                }
                return;
            }
            
            // Arrow keys for Phase 1 navigation (not during drag, not when locked)
            if (dragSelectedElement && !dragLocked && !isDragging) {
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    dragNavigatePrevSibling();
                    return;
                }
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    dragNavigateNextSibling();
                    return;
                }
                if (e.key === 'ArrowLeft') {
                    e.preventDefault();
                    dragNavigateParent();
                    return;
                }
                if (e.key === 'ArrowRight') {
                    e.preventDefault();
                    dragNavigateChild();
                    return;
                }
                // Enter locks the element (keyboard alternative to long-press)
                if (e.key === 'Enter') {
                    e.preventDefault();
                    dragLockElement(true);
                    return;
                }
            }
            
            // Ctrl+Z / Ctrl+Y for undo/redo (always available in drag mode)
            if ((e.ctrlKey || e.metaKey) && e.key === 'z' && !e.shiftKey) {
                e.preventDefault();
                inTurn(dragUndoMove);
                return;
            }
            if ((e.ctrlKey || e.metaKey) && (e.key === 'y' || (e.key === 'z' && e.shiftKey))) {
                e.preventDefault();
                inTurn(dragRedoMove);
                return;
            }
        }
        
        if (currentMode === 'text' && editingElement) {
            if (e.key === 'Escape') {
                e.preventDefault();
                cancelTextEdit();
                return;
            }
            const formatting = editsFormatting(editingElement);
            // Enter saves; Shift+Enter breaks the line in a translated text (written back as <br>)
            if (e.key === 'Enter') {
                e.preventDefault();
                if (e.shiftKey && formatting && textMarkers.br === 'void') {
                    insertLineBreak();
                } else {
                    finishTextEdit();
                }
                return;
            }
            // Ctrl+B, Ctrl+I, Ctrl+U (Cmd on a Mac): bold, italic, underline in a translated text. In a
            // text that takes no formatting they do nothing, rather than show what the save would drop.
            if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey) {
                const shortcut = { b: ['bold', 'b'], i: ['italic', 'i'], u: ['underline', 'u'] }[String(e.key).toLowerCase()];
                if (shortcut) {
                    e.preventDefault();
                    if (formatting && textMarkers[shortcut[1]] === 'pair') applyFormat(shortcut[0]);
                }
            }
        }
    }, true);
    
    // Nothing is typed in a text while its stored word is on its way (editStoredWord()): it would be typed over the drawing
    document.addEventListener('beforeinput', function(e) {
        if (wordPending && editingElement && editingElement.contains(e.target)) e.preventDefault();
    }, true);

    // A paste into the text being edited is plain text: the clipboard's text, each run of
    // line breaks one space (a text is one line; Enter saves), inserted by the browser so
    // Ctrl+Z undoes it. A rich paste would otherwise put its markup and styles in the page.
    document.addEventListener('paste', function(e) {
        if (currentMode !== 'text' || !editingElement || !editingElement.contains(e.target)) return;
        e.preventDefault();
        if (wordPending) return;
        const text = ((e.clipboardData && e.clipboardData.getData('text/plain')) || '').replace(/[\r\n]+/g, ' ');
        if (!document.execCommand('insertText', false, text)) {
            const selection = window.getSelection();
            if (selection && selection.rangeCount > 0) {
                const range = selection.getRangeAt(0);
                range.deleteContents();
                range.insertNode(document.createTextNode(text));
                range.collapse(false);
            }
        }
    }, true);

    // Blur handling for text editing
    document.addEventListener('blur', function(e) {
        if (currentMode === 'text' && editingElement && e.target === editingElement) {
            // Small delay to allow click on another textkey to work
            setTimeout(() => {
                if (editingElement === e.target) {
                    finishTextEdit();
                }
            }, 100);
        }
    }, true);
    
    // A mouse's press selects no text and starts no browser drag under the tools
    document.addEventListener('mousedown', function(e) {
        if (currentMode === 'select') {
            e.preventDefault();
        }

        if (currentMode === 'drag') {
            const target = getDraggableTarget(e.target, e.clientX, e.clientY);
            if (target && target.classList.contains('qs-draggable')) {
                e.preventDefault();
            }
        }
    }, true);

    // Move's press, drag and release are pointer events, so a mouse and a finger run the same code.
    // A finger's press may be a scroll: it selects on release, and it drags only the locked element,
    // whose touch-action keeps the browser from scrolling under it.
    let fingerTapTarget = null;

    document.addEventListener('pointerdown', function(e) {
        if (currentMode === 'drag') {
            const target = getDraggableTarget(e.target, e.clientX, e.clientY);
            if (!target || !target.classList.contains('qs-draggable')) return;

            const finger = e.pointerType === 'touch';
            if (dragLocked && dragSelectedElement) {
                // Phase 2: Locked — the press starts the actual drag
                if (!finger || dragSelectedElement.contains(e.target)) {
                    handleDragStart(e, dragSelectedElement);
                }
            } else if (finger) {
                fingerTapTarget = target;
                dragStartX = e.clientX;
                dragStartY = e.clientY;
            } else {
                // Phase 1: Select the element and start long-press timer
                dragSelectElement(target);

                // Start long-press timer for momentary lock
                dragStartX = e.clientX;
                dragStartY = e.clientY;
                if (longPressTimer) clearTimeout(longPressTimer);
                longPressTimer = setTimeout(function() {
                    longPressTimer = null;
                    // Only lock if mouse hasn't moved much (not a drag gesture)
                    if (dragSelectedElement === target && !isDragging) {
                        dragLockElement(false); // momentary lock
                        // Immediately start drag with this element
                        handleDragStart(e, dragSelectedElement);
                    }
                }, longPressDelay);
            }
        }
    }, true);

    document.addEventListener('pointermove', function(e) {
        if (currentMode === 'drag') {
            // Cancel long-press if mouse moves significantly before timer fires
            if (longPressTimer) {
                const dx = e.clientX - dragStartX;
                const dy = e.clientY - dragStartY;
                if (Math.sqrt(dx * dx + dy * dy) > dragThreshold) {
                    clearTimeout(longPressTimer);
                    longPressTimer = null;
                }
            }
            
            if (isDragging) {
                e.preventDefault();
                handleDragMove(e);
            }
        }
    }, true);
    
    document.addEventListener('pointerup', function(e) {
        if (currentMode === 'drag') {
            // Clear long-press timer
            if (longPressTimer) {
                clearTimeout(longPressTimer);
                longPressTimer = null;
            }

            // A finger that barely moved has tapped: that selects, as a mouse's press does
            if (fingerTapTarget) {
                const dx = e.clientX - dragStartX;
                const dy = e.clientY - dragStartY;
                if (Math.sqrt(dx * dx + dy * dy) <= dragThreshold) {
                    dragSelectElement(fingerTapTarget);
                }
                fingerTapTarget = null;
            }

            if (isDragging) {
                e.preventDefault();
                handleDragEnd(e);
            }
        }
    }, true);

    // The browser took the press for itself, a scroll most often: nothing is selected, nothing moves
    document.addEventListener('pointercancel', function(e) {
        fingerTapTarget = null;
        if (longPressTimer) {
            clearTimeout(longPressTimer);
            longPressTimer = null;
        }
        if (isDragging) {
            if (dropTarget) dropTarget.classList.remove('qs-drag-over', 'qs-drop-target-inside');
            dropTarget = null;
            dropPosition = null;
            handleDragEnd(e);
        }
    }, true);
    
    // ===== THE PAGE HAS LOADED =====

    /** After the page's own load handlers, so what it says of itself is what they left. */
    function begin() {
        loaded = true;
        const own = document.documentElement.getAttribute('data-theme');
        ownTheme = own === 'light' || own === 'dark' ? own : null;
        // What changes in the page by itself: the empty elements' hints follow, in the tools that show them, and the facts
        let emptyHintTimer = null;
        new MutationObserver(function() {
            sayFactsSoon();
            if (currentMode !== 'select' && currentMode !== 'drag') return;
            if (emptyHintTimer) clearTimeout(emptyHintTimer);
            emptyHintTimer = setTimeout(scanEmptyElements, 80);
        }).observe(document.body, { childList: true, subtree: true });
        sayReady();
    }

    if (document.readyState === 'complete') begin();
    else window.addEventListener('load', function() { setTimeout(begin, 0); });
})();
