/**
 * QuickSite Core Library (qs.js)
 * 
 * Lightweight utility functions for declarative interactions.
 * Use via {{call:functionName:args}} syntax in structure JSON.
 * 
 * Example: "onclick": "{{call:hide:#modal}}"
 * Renders: onclick="QS.hide('#modal')"
 * 
 * @license MIT
 */

(function(window) {
    'use strict';

    // Create QS namespace
    const QS = {};

    /**
     * The route this page was served for, as the server resolved it.
     *
     * The server writes it before this file loads, in the runtime handoff:
     * window.QS_ROUTE = { path, params, found, base, lang, languages }, from the
     * same router call the page was rendered with. Nothing here reads the page's
     * own address. The
     * page may be served under a base the router removed first (the
     * /p/<projectId>/ preview, an installation's URL space, a build's space),
     * and the router also decides the language segment of a multilingual site,
     * internal aliases, how a segment is decoded and which route wins; a
     * second router in the browser would have to agree with it on all of that.
     *
     * Exposed:
     *   QS.routeParams — captured URL path-params, e.g. {slug:'red-vase'}
     *   QS.routePath   — the matched pattern, e.g. 'products/:slug'
     *   QS.routeFound  — true when a route matched, false otherwise
     *                    (then routePath is null and routeParams empty)
     *   QS.basePath    — the base the page is served under, with both slashes:
     *                    '/p/<projectId>/' on the preview, '/<space>/' under a
     *                    URL space, '/' at a site's root. The server composes
     *                    every target an author writes in a {{call:...}}; code
     *                    written by hand composes its own: QS.basePath + 'about'.
     *
     * `lang` and `languages` are how the server composes a site address it writes
     * (processUrl()): the page's language, and the project's languages, [] on a
     * site in one language. A bound address is composed with them
     * (_qsComposeSiteAddress()); a page whose handoff carries neither composes
     * none.
     */
    QS.routeParams = {};
    QS.routePath   = null;
    QS.routeFound  = false;
    QS.basePath    = '/';
    var _qsSiteAddress = null;
    (function readServedRoute() {
        const route = window.QS_ROUTE;
        if (!route || typeof route !== 'object') return;
        if (typeof route.base === 'string' && /^\/(?:[^/\\]|$)/.test(route.base) && route.base.slice(-1) === '/') {
            QS.basePath = route.base;
            if (typeof route.lang === 'string' && Array.isArray(route.languages)) {
                _qsSiteAddress = {
                    lang: route.lang,
                    languages: route.languages.filter(function (l) { return typeof l === 'string' && l !== ''; })
                };
            }
        }
        if (route.found !== true) return;
        const params = route.params;
        QS.routePath   = typeof route.path === 'string' ? route.path : null;
        QS.routeParams = (params && typeof params === 'object' && !Array.isArray(params))
            ? Object.assign({}, params) : {};
        QS.routeFound  = true;
    })();

    // Inject default hidden class CSS if not already defined
    (function() {
        var id = 'qs-hidden-style';
        if (!document.getElementById(id)) {
            var s = document.createElement('style');
            s.id = id;
            s.textContent = '.hidden{display:none!important}';
            (document.head || document.documentElement).appendChild(s);
        }
    })();

    // Default hidden class
    const DEFAULT_HIDDEN_CLASS = 'hidden';

    /**
     * Resolve `selector` to a list of elements. Accepts a CSS string, a
     * single Element (inline `onclick="QS.hide(this)"`), an Array, or a
     * NodeList — so picker-saved selectors and inline-event `this` share
     * one entry point.
     * @param {string|Element|NodeList|Element[]} selector
     * @returns {NodeList|Element[]}
     */
    function getElements(selector) {
        if (selector instanceof Element) return [selector];
        if (selector instanceof NodeList) return selector;
        if (Array.isArray(selector)) return selector;
        try {
            return document.querySelectorAll(selector);
        } catch (e) {
            console.warn('[QS] Invalid selector:', selector);
            return [];
        }
    }

    /**
     * Single-element variant of getElements.
     * @param {string|Element} target
     * @returns {Element|null}
     */
    function getElement(target) {
        if (target instanceof Element) return target;
        try {
            return document.querySelector(target);
        } catch (e) {
            console.warn('[QS] Invalid selector:', target);
            return null;
        }
    }

    /**
     * Show element(s) - removes hidden class
     * @param {string|Element} target - CSS selector, or an Element (e.g. inline `this`)
     * @param {string} [hideClass] - Class to remove (default: 'hidden')
     */
    QS.show = function(target, hideClass) {
        hideClass = hideClass || DEFAULT_HIDDEN_CLASS;
        const elements = getElements(target);
        elements.forEach(el => el.classList.remove(hideClass));
    };

    /**
     * Hide element(s) - adds hidden class
     * @param {string|Element} target - CSS selector, or an Element (e.g. inline `this`)
     * @param {string} [hideClass] - Class to add (default: 'hidden')
     */
    QS.hide = function(target, hideClass) {
        hideClass = hideClass || DEFAULT_HIDDEN_CLASS;
        const elements = getElements(target);
        elements.forEach(el => el.classList.add(hideClass));
    };

    /**
     * Toggle element(s) visibility (show/hide flip-switch)
     * @param {string|Element} target - CSS selector, or an Element (e.g. inline `this`)
     * @param {string} [hideClass] - Class to toggle (default: 'hidden')
     */
    QS.toggleHide = function(target, hideClass) {
        hideClass = hideClass || DEFAULT_HIDDEN_CLASS;
        const elements = getElements(target);
        elements.forEach(el => el.classList.toggle(hideClass));
    };

    /**
     * Toggle a CSS class on element(s)
     * @param {string} target - CSS selector
     * @param {string} className - Class to toggle
     */
    QS.toggle = function(target, className) {
        if (!className) {
            console.warn('[QS] toggle: className required');
            return;
        }
        const elements = getElements(target);
        elements.forEach(el => el.classList.toggle(className));
    };

    /**
     * Add a CSS class to element(s)
     * @param {string} target - CSS selector
     * @param {string} className - Class to add
     */
    QS.addClass = function(target, className) {
        if (!className) {
            console.warn('[QS] addClass: className required');
            return;
        }
        const elements = getElements(target);
        elements.forEach(el => el.classList.add(className));
    };

    /**
     * Remove a CSS class from element(s)
     * @param {string} target - CSS selector
     * @param {string} className - Class to remove
     */
    QS.removeClass = function(target, className) {
        if (!className) {
            console.warn('[QS] removeClass: className required');
            return;
        }
        const elements = getElements(target);
        elements.forEach(el => el.classList.remove(className));
    };

    /**
     * Set text content or value of element(s)
     * Handles inputs, textareas, selects, checkboxes, and radios
     * @param {string} target - CSS selector
     * @param {string|boolean} value - Value to set (boolean for checkbox/radio)
     */
    QS.setValue = function(target, value) {
        const elements = getElements(target);
        elements.forEach(el => {
            if (el.tagName === 'INPUT') {
                const type = (el.type || '').toLowerCase();
                if (type === 'checkbox' || type === 'radio') {
                    // For checkbox/radio: set checked state
                    // Accept boolean, 'true'/'false' strings, or any truthy value
                    el.checked = (value === true || value === 'true' || value === '1');
                } else {
                    el.value = value;
                }
            } else if (el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
                el.value = value;
            } else {
                el.textContent = value;
            }
        });
    };

    /**
     * Schemes a navigation target may name explicitly. Mirrors the server-side
     * UrlPolicy::ALLOWED_SCHEMES, which guards every URL ATTRIBUTE (href, src,
     * action, …) on the render and compile paths, as QS_URL_ATTRIBUTES below
     * mirrors its list of those attributes. `location.href = "javascript:…"`
     * executes in the page's own origin, and the surface-B CSP cannot stop it
     * (engine pages need script-src 'unsafe-inline' for their own inline
     * handlers, and that permits javascript: URIs too) — so the check has to be
     * here, at the sink.
     *
     * Three callers reach it and all three carry values the page did not choose:
     * the {{call:redirect:…}} verb, the magic-link verbs' returnTo argument, and
     * the ?return= query parameter those verbs fall back to — the last of which
     * is supplied by whoever wrote the link, not by the author.
     */
    var QS_ALLOWED_URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * Attributes a browser resolves as a URL. Mirrors UrlPolicy::URL_ATTRIBUTES,
     * and _qsIsUrlAttribute() mirrors UrlPolicy::isUrlAttribute(): this list, and
     * any name ending in `:href` or `:src` (xlink:href). A binding that writes one
     * of them holds its value to the schemes above, as the server holds the same
     * attribute written in a page's structure. Both change with the server's.
     */
    var QS_URL_ATTRIBUTES = ['href', 'src', 'srcset', 'imagesrcset', 'poster', 'action', 'formaction',
        'cite', 'data', 'ping', 'background', 'longdesc'];

    /**
     * Is this navigation target safe to assign to location.href? Relative paths,
     * anchors and protocol-relative URLs carry no scheme and pass; an explicit
     * scheme must be in the allowlist. Leading ASCII whitespace/control is
     * stripped before the test and any embedded control character is refused,
     * because a browser ignores those before reading the scheme
     * ("java\tscript:…" is a javascript: URL to a browser).
     */
    function _qsSafeNavigationUrl(url) {
        var probe = String(url).replace(/^[\x00-\x20]+/, '');
        if (/[\x00-\x1F\x7F]/.test(probe)) return false;
        var m = /^([a-z][a-z0-9+.\-]*):/i.exec(probe);
        if (!m) return true;                       // relative / anchor / //host
        return QS_ALLOWED_URL_SCHEMES.indexOf(m[1].toLowerCase()) !== -1;
    }

    /** Is this attribute one a browser resolves as a URL? Mirrors UrlPolicy::isUrlAttribute(). */
    function _qsIsUrlAttribute(name) {
        var n = String(name).toLowerCase();
        return QS_URL_ATTRIBUTES.indexOf(n) !== -1 || /(?:^|:)(?:href|src)$/.test(n);
    }

    /**
     * The URL attributes the server composes a site address in (processUrl()), in
     * any letter case. Mirrors UrlPolicy::REWRITABLE_URL_ATTRIBUTES: both change
     * with the server's.
     */
    var QS_REWRITABLE_URL_ATTRIBUTES = ['href', 'src', 'data', 'poster', 'action', 'formaction', 'cite', 'srcset', 'imagesrcset'];

    /** Letter case folded for ASCII letters alone, as the server's case-blind match folds it. */
    function _qsAsciiLower(s) {
        return String(s).replace(/[A-Z]+/g, function (m) { return m.toLowerCase(); });
    }

    /**
     * A BOUND ADDRESS MEANS WHAT A WRITTEN ONE MEANS. An address that starts with
     * one slash is read by a browser from the host's root, but the server reads a
     * written one from the SITE's, which is not the host's root under /p/<id>/ or a
     * URL space. So such an address is composed here exactly as processUrl()
     * composes it (JsonToHtmlRenderer, and the compiled one in a built page), with
     * the same inputs, from the handoff (QS_ROUTE): the base the page is served
     * under; then, on a multilingual site, the page's language, unless the
     * address is under /assets/ or /style/ or already starts with one of the
     * site's languages; and a lone language code ('/fr') gains a slash. An address
     * that already holds the base is composed again, as a written one is.
     *
     * Every other address is written as it comes. An absolute one, '//host', '#…',
     * mailto: and tel: the server leaves as they are too. A relative one ('about',
     * '?page=2') is read by the browser against the page's own address: the server
     * composes a written relative address against the site's root, and that is
     * not followed here, as a relative address means the page's neighbourhood.
     * Without the handoff's language fields (a page from before they existed, or
     * with no handoff) nothing is composed. The magic-link return
     * (QS.exchangeMagicLink()'s ?return=) is a site address too, composed here.
     */
    function _qsComposeSiteAddress(value) {
        if (!_qsSiteAddress) return value;
        // What the browser reads: leading whitespace and controls dropped, as
        // _qsSafeNavigationUrl() drops them before it reads the scheme.
        var v = value.replace(/^[\x00-\x20]+/, '');
        if (v.charAt(0) !== '/' || v.charAt(1) === '/') return value;
        var lang = _qsSiteAddress.lang;
        var langs = _qsSiteAddress.languages;
        var full = QS.basePath;
        if (langs.length && lang !== '' && lang !== '0' && !/^\/(?:assets|style)\//i.test(v)
            && !langs.some(function (l) {
                return v.slice(1, 1 + l.length) === l && (v.length === 1 + l.length || v.charAt(1 + l.length) === '/');
            })) {
            full += lang + '/';
        }
        var rest = v.slice(1);
        if (rest === '') return full;
        var folded = _qsAsciiLower(rest);
        if (langs.some(function (l) { return _qsAsciiLower(l) === folded; })) rest += '/';
        return full + rest;
    }

    /**
     * Where each file's address sits in a srcset, as [offset, length] pairs in
     * order: the HTML standard's "parse a srcset attribute" steps, which a browser
     * follows. Skip whitespace and commas; the address runs to the next
     * whitespace, so it may hold a comma, but a comma ending it ends the file;
     * otherwise the descriptors follow, up to a comma outside parentheses.
     * Mirrors UrlPolicy::srcsetAddresses(): the two change together.
     */
    function _qsSrcsetAddresses(srcset) {
        var ws = ' \t\n\f\r';
        var n = srcset.length, i = 0, out = [];
        for (;;) {
            while (i < n && (ws.indexOf(srcset.charAt(i)) !== -1 || srcset.charAt(i) === ',')) i++;
            if (i >= n) return out;
            var start = i;
            while (i < n && ws.indexOf(srcset.charAt(i)) === -1) i++;
            var end = i;
            if (srcset.charAt(end - 1) === ',') {
                while (srcset.charAt(end - 1) === ',') end--;
                out.push([start, end - start]);
                continue;
            }
            out.push([start, end - start]);
            var inParens = false;
            for (; i < n; i++) {
                var c = srcset.charAt(i);
                if (inParens) inParens = c !== ')';
                else if (c === '(') inParens = true;
                else if (c === ',') { i++; break; }
            }
        }
    }

    /**
     * A URL attribute's value with each address it holds replaced by what
     * address() answers for it, everything else as written. A list of files (a
     * srcset, a preload link's imagesrcset) and a link's ping (addresses with
     * whitespace between them) hold several, and their leading whitespace is
     * dropped first; any other attribute holds one, its whole value. Mirrors
     * UrlPolicy::mapAddresses(): the two change together.
     */
    function _qsMapAddresses(name, value, address) {
        var n = name.toLowerCase();
        var files = n === 'srcset' || n === 'imagesrcset';
        if (!files && n !== 'ping') return address(value);
        var s = value.replace(/^[ \t\n\r\0\x0B\f]+/, '');
        if (!files) return s.replace(/[^ \t\n\f\r]+/g, function (u) { return address(u); });
        var out = '', pos = 0;
        _qsSrcsetAddresses(s).forEach(function (span) {
            out += s.slice(pos, span[0]) + address(s.slice(span[0], span[0] + span[1]));
            pos = span[0] + span[1];
        });
        return out + s.slice(pos);
    }

    /**
     * WHAT A BINDING MAY WRITE. A binding sets an attribute whose name and value
     * come from data, after the server has rendered the page: a list item's
     * data-bind-attr, an endpoint's scalar response binding, an <img>'s default
     * src. It may set only what an author could have written in the page's
     * structure, judged as the server judges that structure. The write side's
     * copy of this verdict is qs_binding_attribute_refusal() in nodeParamPolicy.php,
     * so an author is told at once; this one is the gate, as a stored page or a
     * name filled from data reaches the browser unjudged. Change the two together.
     *
     * Refused, whatever the value: a name outside the server's attribute-name
     * characters (RegexPatterns `html_attribute_name`, where setAttribute would
     * throw and stop the rest of a list); an event handler in any letter case, as
     * the server compiles a handler only from {{call:...}} written in the page;
     * srcdoc on any element, and src or sandbox on an iframe, as the server
     * decided the frame's sandbox from the src and srcdoc it rendered and nothing
     * decides it again here; any name starting data-consent-, in any letter case,
     * as the consent layer reads those to decide what a click on its banner or
     * popup records; content and http-equiv on a meta, which together make a
     * refresh whose address the server checked only as the page held it. Answers
     * why, or null when the name may be written.
     */
    function _qsBoundAttributeRefusal(el, name) {
        if (!/^[a-z0-9_:-]+$/i.test(name)) return 'refused a name that is not a valid attribute name';
        var n = name.toLowerCase();
        var tag = el ? String(el.localName || '').toLowerCase() : '';
        if (/^on[a-z]+$/.test(n)) return 'refused an event-handler attribute';
        if (n === 'srcdoc') return 'refused srcdoc';
        if ((n === 'src' || n === 'sandbox') && tag === 'iframe') {
            return 'refused an iframe\'s src or sandbox';
        }
        if (n.indexOf('data-consent-') === 0) return 'refused a consent attribute';
        if ((n === 'content' || n === 'http-equiv') && tag === 'meta') {
            return 'refused a meta\'s content or http-equiv';
        }
        return null;
    }

    // One console line per page for each name and reason, however many items a list binds.
    var _qsBindingWarned = {};
    function _qsBindingWarn(reason, name) {
        var key = reason + '|' + name;
        if (_qsBindingWarned[key]) return;
        _qsBindingWarned[key] = true;
        console.warn('[QS] binding: ' + reason + ':', name);
    }

    /**
     * Write one bound attribute, by the rule above. A URL attribute's value is held
     * to the allowlist, and a refused one writes `#`, as UrlPolicy::sanitize() does:
     * an element bound twice keeps no stale link. An accepted one, in an attribute
     * the server composes a written address in, is composed as the server composes
     * it (_qsComposeSiteAddress()). In an attribute that lists several addresses
     * (a srcset, an imagesrcset, a ping) each one is held and composed so, the
     * rest of the value kept as it comes (_qsMapAddresses()). Anything else is
     * written as it comes. A refusal writes nothing, says so on the console and
     * throws nothing, so the rest of a list renders. Answers whether the
     * attribute was written.
     */
    function _qsSetBoundAttribute(el, name, value) {
        name = String(name);
        var refusal = _qsBoundAttributeRefusal(el, name);
        if (refusal) {
            _qsBindingWarn(refusal, name);
            return false;
        }
        var v = String(value);
        if (_qsIsUrlAttribute(name)) {
            var rewrite = QS_REWRITABLE_URL_ATTRIBUTES.indexOf(name.toLowerCase()) !== -1;
            var address = function (u) {
                if (!_qsSafeNavigationUrl(u)) {
                    _qsBindingWarn('refused a URL with a disallowed scheme and wrote # in', name);
                    return '#';
                }
                return rewrite ? _qsComposeSiteAddress(u) : u;
            };
            v = _qsMapAddresses(name, v, address);
        }
        try {
            el.setAttribute(name, v);
        } catch (e) {
            _qsBindingWarn('the browser refused the attribute name', name);
            return false;
        }
        return true;
    }

    /**
     * Navigate to URL
     * @param {string} url - URL to navigate to
     */
    QS.redirect = function(url) {
        if (!url) return;
        if (!_qsSafeNavigationUrl(url)) {
            console.warn('[QS] redirect: refused navigation to a disallowed scheme:', url);
            return;
        }
        window.location.href = url;
    };

    /**
     * Stop what the event would do by itself: a link's jump to its address, so the
     * rest of the chain runs on this page. `{{call:prevent:event}}` runs in the
     * chain's sync prelude (CallTransformer), the event's own tick, where stopping
     * it still counts. The renderers write `QS.prevent(event)` themselves at the
     * head of a form's submit chain that keeps the page.
     * @param {Event} evt - the event (the word `event` in the chain)
     * @returns {boolean} whether there was an event to stop
     */
    QS.prevent = function(evt) {
        if (evt && typeof evt.preventDefault === 'function') {
            evt.preventDefault();
            return true;
        }
        console.warn('[QS] prevent: no event to stop. Write {{call:prevent:event}}, with the word event.');
        return false;
    };

    // ---- QS.filter: highlight helpers (DOM-walk, XSS-safe) ----
    // Snapshot/restore an element's original child nodes around <mark> wrapping.
    var _qsHighlightPerfWarned = false;
    var _QS_HIGHLIGHT_BUDGET = 500; // items × subelements
    function _qsCanHighlight(items, attr) {
        try {
            if (!items || !items.length) return true;
            // Sample the first item to estimate descendants per item.
            // For textContent mode (attr === null), 1 node per item.
            var sample = attr ? (items[0].querySelectorAll(attr).length || 1) : 1;
            if (items.length * sample > _QS_HIGHLIGHT_BUDGET) {
                if (!_qsHighlightPerfWarned) {
                    console.warn('[QS] filter: highlighting skipped (over ' + _QS_HIGHLIGHT_BUDGET + ' nodes)');
                    _qsHighlightPerfWarned = true;
                }
                return false;
            }
        } catch (e) { /* ignore */ }
        return true;
    }
    function _qsRestoreOriginal(el) {
        if (el && el.__qsOriginalChildren) {
            var clones = el.__qsOriginalChildren.map(function (n) { return n.cloneNode(true); });
            el.replaceChildren.apply(el, clones);
        }
    }
    function _qsHighlightIn(el, needle) {
        if (!el || !needle) return;
        if (!el.__qsOriginalChildren) {
            el.__qsOriginalChildren = Array.from(el.childNodes).map(function (n) { return n.cloneNode(true); });
        } else {
            // Restore first so we don't mark over previous marks.
            _qsRestoreOriginal(el);
        }
        var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {
            acceptNode: function (n) {
                var p = n.parentNode;
                if (p && (p.nodeName === 'SCRIPT' || p.nodeName === 'STYLE' || p.nodeName === 'MARK')) {
                    return NodeFilter.FILTER_REJECT;
                }
                return NodeFilter.FILTER_ACCEPT;
            }
        });
        var textNodes = [];
        while (walker.nextNode()) textNodes.push(walker.currentNode);
        textNodes.forEach(function (textNode) {
            var text = textNode.nodeValue;
            var lower = text.toLowerCase();
            var idx = lower.indexOf(needle);
            if (idx === -1) return;
            var frag = document.createDocumentFragment();
            var cursor = 0;
            while (idx !== -1) {
                if (idx > cursor) frag.appendChild(document.createTextNode(text.slice(cursor, idx)));
                var mark = document.createElement('mark');
                mark.className = 'qs-filter-hit';
                mark.textContent = text.slice(idx, idx + needle.length);
                frag.appendChild(mark);
                cursor = idx + needle.length;
                idx = lower.indexOf(needle, cursor);
            }
            if (cursor < text.length) frag.appendChild(document.createTextNode(text.slice(cursor)));
            textNode.parentNode.replaceChild(frag, textNode);
        });
    }

    /**
     * Filter elements based on text input
     * Call from input element's oninput event
     * @param {Event|string} eventOrSelector - Event object OR items selector (for backward compat)
     * @param {string} [itemsSelector] - Selector for items to filter (when event passed)
     * @param {string} [matchAttr] - What to match against. One of:
     *   - 'textContent' (default) → the item's full text
     *   - 'data-foo' or '[foo]' → an attribute on the item itself
     *   - a CSS selector starting with '.', '#', ' ', '>' → textContent of the
     *     matching descendant(s). Accepts a single selector or a comma-separated
     *     list (e.g. '.cmd-name, .cmd-description'); the text of every matched
     *     descendant is concatenated before matching.
     * @param {string} [hideClass] - Class to add/remove (default: 'hidden')
     * @param {string} [emptyParent] - Optional ancestor selector. Each matched
     *   ancestor is hidden (with `hideClass`) when none of its descendant items
     *   (matching `itemsSelector`) are visible, and shown again otherwise.
     *   Useful for collapsing empty sections (e.g. '.cmd-section').
     * 
     * Usage in JSON: "oninput": "{{call:filter:event,.card,.card-title,hidden,.cmd-section}}"
     * Pass 'event' as first arg to get input value from the triggering element
     */
    QS.filter = function(eventOrSelector, itemsSelector, matchAttr, hideClass, emptyParent) {
        let searchValue = '';
        let selector = itemsSelector;
        let attr = matchAttr;
        let hideCls = hideClass || DEFAULT_HIDDEN_CLASS;
        let parentSel = emptyParent;
        
        // Check if first arg is an event or a selector string
        if (eventOrSelector && typeof eventOrSelector === 'object' && eventOrSelector.target) {
            // Called with event: QS.filter(event, '.items', 'data-title')
            searchValue = (eventOrSelector.target.value || '').toLowerCase();
        } else if (typeof eventOrSelector === 'string') {
            // Called without event: QS.filter('.items', 'data-title')
            // Shift arguments and try to get value from activeElement
            selector = eventOrSelector;
            attr = itemsSelector;
            hideCls = matchAttr || DEFAULT_HIDDEN_CLASS;
            parentSel = hideClass;
            const activeEl = document.activeElement;
            searchValue = (activeEl && activeEl.value !== undefined) 
                ? activeEl.value.toLowerCase() 
                : '';
        }
        
        if (!selector) {
            console.warn('[QS] filter: itemsSelector required');
            return;
        }

        const items = getElements(selector);

        // Decide once whether highlighting participates this call.
        // - Child-selector mode: highlight inside the matched descendants.
        // - textContent (or no attr): highlight inside the item element itself.
        // - data-*/attr modes: no highlighting (match value isn't visible text).
        const isChildSelectorMode = !!attr && /^[.#> ]/.test(attr);
        const isTextContentMode = !attr || attr === 'textContent';
        const highlightEnabled = (isChildSelectorMode || isTextContentMode)
            && _qsCanHighlight(items, isChildSelectorMode ? attr : null);

        items.forEach(el => {
            let matchValue = '';
            let matchedChildren = null;

            if (isTextContentMode) {
                matchValue = el.textContent || '';
            } else if (attr.startsWith('data-') || attr.startsWith('[')) {
                // data-* attribute or [attr] selector syntax
                const attrName = attr.replace(/^\[|\]$/g, ''); // Remove brackets if present
                matchValue = el.getAttribute(attrName) || '';
            } else if (isChildSelectorMode) {
                // Child CSS selector (single or comma-separated) → concatenate
                // textContent of every matching descendant. A single selector
                // returns a 1-element list, so behavior is identical to before.
                matchedChildren = el.querySelectorAll(attr);
                matchValue = Array.from(matchedChildren).map(n => n.textContent || '').join(' ');
            } else {
                matchValue = el.getAttribute(attr) || el.textContent || '';
            }

            matchValue = matchValue.toLowerCase();

            const isHit = searchValue === '' || matchValue.includes(searchValue);
            if (isHit) {
                el.classList.remove(hideCls);
            } else {
                el.classList.add(hideCls);
            }

            // Highlight management.
            if (isChildSelectorMode && matchedChildren) {
                if (isHit && searchValue !== '' && highlightEnabled) {
                    matchedChildren.forEach(child => _qsHighlightIn(child, searchValue));
                } else {
                    matchedChildren.forEach(child => _qsRestoreOriginal(child));
                }
            } else if (isTextContentMode) {
                if (isHit && searchValue !== '' && highlightEnabled) {
                    _qsHighlightIn(el, searchValue);
                } else {
                    _qsRestoreOriginal(el);
                }
            }
        });

        // Hide ancestors that no longer have any visible items.
        if (parentSel) {
            getElements(parentSel).forEach(parent => {
                const visible = parent.querySelector(selector + ':not(.' + hideCls + ')');
                if (visible) {
                    parent.classList.remove(hideCls);
                } else {
                    parent.classList.add(hideCls);
                }
            });
        }
    };

    /**
     * Scroll smoothly to an element
     * @param {string|Element} target - CSS selector, or an Element (e.g. inline `this`)
     * @param {string} [behavior] - 'smooth' (default) or 'instant'
     */
    QS.scrollTo = function(target, behavior) {
        behavior = behavior || 'smooth';
        const element = getElement(target);
        if (element) {
            element.scrollIntoView({ behavior: behavior, block: 'start' });
        }
    };

    /**
     * Focus an element
     * @param {string|Element} target - CSS selector, or an Element (e.g. inline `this`)
     */
    QS.focus = function(target) {
        const element = getElement(target);
        if (element && element.focus) {
            element.focus();
        }
    };

    /**
     * Blur (unfocus) an element
     * @param {string|Element} target - CSS selector, or an Element (e.g. inline `this`)
     */
    QS.blur = function(target) {
        const element = getElement(target);
        if (element && element.blur) {
            element.blur();
        }
    };

    // =========================================================================
    // TOAST NOTIFICATIONS
    // =========================================================================
    
    /**
     * Show a toast notification
     * @param {string} message - Message to display
     * @param {string} [type] - 'success', 'error', 'warning', 'info' (default: 'info')
     * @param {number} [duration] - Duration in ms (default: 4000)
     */
    QS.toast = function(message, type, duration) {
        type = type || 'info';
        duration = duration || 4000;
        
        // Get or create container
        let container = document.querySelector('.qs-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.className = 'qs-toast-container';
            container.style.cssText = 'position:fixed;top:20px;right:20px;z-index:10000;display:flex;flex-direction:column;gap:8px;';
            document.body.appendChild(container);
        }
        
        // Create toast
        const toast = document.createElement('div');
        toast.className = 'qs-toast qs-toast--' + type;
        const colors = { success: '#22c55e', error: '#ef4444', warning: '#f59e0b', info: '#3b82f6' };
        toast.style.cssText = 'padding:12px 20px;background:' + (colors[type] || colors.info) + ';color:#fff;border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,0.15);font-size:14px;max-width:350px;opacity:0;transform:translateX(100%);transition:all 0.3s ease;';
        toast.textContent = message;
        container.appendChild(toast);
        
        // Animate in
        requestAnimationFrame(() => {
            toast.style.opacity = '1';
            toast.style.transform = 'translateX(0)';
        });
        
        // Remove after duration
        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateX(100%)';
            setTimeout(() => toast.remove(), 300);
        }, duration);
    };

    /**
     * One of QuickSite's own words for the visitor, in the page's language, its
     * {{name}} parts filled from `params` in one pass.
     *
     * The server writes them per page in the runtime handoff
     * (window.QS_VISITOR_WORDS, `{ toast: {...}, themeSwitch: {...} }`), read here
     * when a word is shown: the handoff writes the block after this file. A page
     * that carries no such word gets '' and shows no default text, since a text
     * QuickSite shows a visitor is in the page's language or not shown.
     *
     * @param {string} group   'toast'
     * @param {string} name    the word's name in its group
     * @param {object} [params] values for its {{name}} parts
     * @returns {string}
     */
    function _qsVisitorWord(group, name, params) {
        const words = window.QS_VISITOR_WORDS;
        const set = words && typeof words === 'object' ? words[group] : null;
        const word = set && typeof set === 'object' ? set[name] : null;
        if (typeof word !== 'string' || word === '') return '';
        return word.replace(/\{\{(\w+)\}\}/g, function (m, key) {
            return params && Object.prototype.hasOwnProperty.call(params, key) ? String(params[key]) : m;
        });
    }

    // =========================================================================
    // FETCH / API CALLS
    // =========================================================================
    
    function parseFetchOption(opts, option) {
        const separator = option ? option.indexOf('=') : -1;
        if (separator !== -1) {
            opts[option.slice(0, separator).trim()] = option.slice(separator + 1).trim();
        }
    }

    /**
     * Make an API fetch call
     * Supports two modes:
     * 1. Registry mode: {{call:fetch:@apiId/endpointId,...}}
     * 2. Direct URL mode: {{call:fetch:METHOD,url,...}}
     * 
     * Options (comma-separated):
     * - body=#form or body=#selector (form data or JSON from inputs)
     * - silent=1 (suppress the default success/error toast)
     * - toastSuccessKey / toastErrorKey (translated toast text, resolved
     *   server-side at compile time via JsonToHtmlRenderer's
     *   TRANSLATABLE_KEYWORD_ARGS metadata)
     *
     * @param {string} target - Registry ref (@api/endpoint) or METHOD
     * @param {...string} options - Additional options
     */
    QS.fetch = function(target, ...options) {
        // Parse options into object
        const opts = {};
        let url = null;
        let method = 'GET';

        // `ref` is the public identity of this fetch — used as the cache
        // key and emitted on the qs:fetch:loaded / qs:fetch:error events
        // so listeners can filter (e.g. `if (e.detail.ref === '@api/x')`).
        // Set late in direct-URL mode once we know the URL.
        let ref = target;

        const direct = !target.startsWith('@');
        options.slice(direct ? 1 : 0).forEach(opt => parseFetchOption(opts, opt));

        // Registry mode: @apiId/endpointId or @endpointId
        if (target.startsWith('@')) {
            const resolved = resolveEndpoint(target.substring(1));
            if (!resolved) {
                // A missing endpoint here can mean:
                //   (a) typo in the @api/endpoint reference,
                //   (b) the endpoint is callableFrom:'server' and was
                //       filtered out of qs-api-config.js by design
                //       (server-only endpoints never reach client config),
                //   (c) qs-api-config.js is stale and a rebuild is needed.
                // This and the two errors below are the AUTHOR's mistakes, so
                // they are told to the console, one line each, and the call
                // rejects. A visitor sees no toast: a toast is page text, in
                // the page's language, and these are not.
                console.error(
                    '[QS] fetch: endpoint ' + target + ' not in client config. '
                    + 'Likely causes: typo, the endpoint is marked '
                    + "callableFrom:'server' (won't appear here by design), "
                    + 'or qs-api-config.js is stale (rebuild).'
                );
                return Promise.reject(new Error('Endpoint not found'));
            }
            url = resolved.url;
            method = resolved.method;
            opts._auth = resolved.auth;
            opts._endpoint = resolved.endpoint;
            opts._baseUrl = resolved.baseUrl;
        }
        // Direct URL mode: METHOD is first arg, URL is second
        else {
            method = target.toUpperCase();
            url = options[0];
            ref = method + ' ' + (url || '');
        }
        
        if (!url) {
            console.error("[QS] fetch: no URL given. Call it as QS.fetch('@api/endpoint') or QS.fetch('GET', url).");
            return Promise.reject(new Error('No URL'));
        }
        
        // Resolve {{lang}} placeholder in URL
        const pageLang = document.documentElement.lang || 'en';
        url = url.replace(/\{\{lang\}\}/g, pageLang);

        // Substitute :placeholders in URL from `opts`. Mirrors server-side
        // substitution in testApiEndpoint.php. Any opts key whose name
        // matches a `:name` segment in the URL becomes the path value
        // (URL-encoded). Required params (per the endpoint's declared
        // `parameters`) that are missing → reject with a clear error.
        // Remaining opts go to the query string at the end (below).
        const RESERVED_OPTS = new Set([
            'body', 'onSuccess', 'onError', 'silent', '_auth', '_endpoint', '_baseUrl',
            // Translatable toast labels — already resolved to strings by
            // the server, in the page's language. They're not path placeholders and
            // shouldn't leak into the query string.
            'toastSuccessKey', 'toastErrorKey',
            // Suppress the endpoint's responseBindings for this call — used by
            // QS.fetchState so a state store owns its own rendering (otherwise
            // append/infinite would flicker: bindings replace, store appends).
            'noBindings'
        ]);
        if (opts._endpoint) {
            // Registry mode: the path is known separately from the base URL, so
            // an omitted optional placeholder can have its whole segment removed
            // without the scheme's colon getting in the way.
            const sub = substitutePath(
                opts._endpoint.path || '',
                opts,
                opts._endpoint.parameters || []
            );
            if (sub.missingRequired.length > 0) {
                const msg = '[QS] fetch: missing required parameter: ' + sub.missingRequired[0];
                console.error(msg);
                return Promise.reject(new Error(msg));
            }
            sub.consumed.forEach(function (n) { delete opts[n]; });  // don't echo into the query string
            url = (opts._baseUrl || '').replace(/[/]+$/, '') + sub.path;
            if (!staysOnApi(opts._baseUrl, opts._endpoint.path, url)) {
                const msg = '[QS] fetch: ' + target + ' not called: its path must begin with a slash, and its address stay on its API\'s server';
                console.error(msg);
                return Promise.reject(new Error(msg));
            }
        } else if (url.indexOf(':') !== -1) {
            // Direct-URL mode. Substitute what the caller supplied and leave
            // anything else exactly as written — there is no `parameters` list
            // to say what is optional, and the author typed this URL by hand, so
            // a stray colon is far more likely to be theirs than a placeholder
            // they forgot.
            const consumed = [];
            url = url.replace(/:([a-zA-Z][a-zA-Z0-9_]*)/g, function (m, name) {
                const val = opts[name];
                if (val !== undefined && val !== null && val !== '') {
                    consumed.push(name);
                    return encodeURIComponent(val);
                }
                return m;
            });
            // A name can fill several places before it leaves the options.
            consumed.forEach(function (name) { delete opts[name]; });
        }

        // Build request options
        const fetchOpts = { method: method, headers: {} };
        
        // Always send Accept-Language for multilingual API support
        fetchOpts.headers['Accept-Language'] = pageLang;
        
        // Apply auth if from registry
        if (opts._auth) {
            applyAuth(fetchOpts, opts._auth);
        }
        
        // GET/HEAD requests can't carry a body — the browser throws
        // synchronously if we try. So when method is GET/HEAD and a
        // `body=#form` source is provided, flatten the collected fields
        // into the query string instead. This matches how HTML form
        // submission natively encodes GET form bodies, and is what most
        // users expect for "submit a search form" / "filter list" flows.
        const isBodyless = (method === 'GET' || method === 'HEAD');
        const queryParts = [];

        // A password never goes in an address: there it lands in the browser's
        // history and the servers' logs. A GET or HEAD whose body holds a password
        // field is not sent at all, and the console says why. It is the author's
        // mistake, so the visitor gets no toast, as with the errors above.
        if (opts.body && isBodyless && _qsBodyHoldsPassword(opts.body)) {
            const msg = '[QS] fetch: not sent. A ' + method + ' request puts the fields of ' + opts.body
                + ' in the address, and it holds a password field. Send it with POST.';
            console.error(msg);
            return Promise.reject(new Error(msg));
        }

        if (opts.body) {
            const fields = collectBody(opts.body);
            if (fields) {
                if (isBodyless) {
                    for (const [name, value] of fields) {
                        if (value === undefined || value === null || value === '') continue;
                        queryParts.push(encodeURIComponent(name) + '=' + encodeURIComponent(value));
                    }
                } else {
                    fetchOpts.body = JSON.stringify(jsonBody(fields));
                    fetchOpts.headers['Content-Type'] = 'application/json';
                }
            }
        }

        // Any opts not consumed by path substitution and not in the reserved
        // control set are appended to the query string. This lets callers
        // pass e.g. `page=2,sort=name` without manually building the URL.
        for (const key in opts) {
            if (!Object.prototype.hasOwnProperty.call(opts, key)) continue;
            if (RESERVED_OPTS.has(key)) continue;
            const val = opts[key];
            if (val === undefined || val === null || val === '') continue;
            queryParts.push(encodeURIComponent(key) + '=' + encodeURIComponent(val));
        }
        if (queryParts.length > 0) {
            url += (url.indexOf('?') === -1 ? '?' : '&') + queryParts.join('&');
        }

        // Make the request. Tier 2: on a 401 from an endpoint whose auth
        // declares a refreshEndpoint, transparently refresh the access token
        // and retry the original request exactly once. The refresh call uses
        // plain fetch (not QS.fetch), so it can't recurse into another refresh.
        const issueRequest = () => fetch(url, fetchOpts);
        return issueRequest()
            .then(response => {
                if (response.status === 401 && opts._auth && opts._auth.refreshEndpoint) {
                    return refreshAuthToken(opts._auth).then(refreshed => {
                        if (!refreshed) return response; // let the 401 fall through to onError
                        const t = getTokenValue(opts._auth.tokenSource);
                        if (t) fetchOpts.headers['Authorization'] = 'Bearer ' + t;
                        return issueRequest(); // retry once with the new token
                    });
                }
                return response;
            })
            .then(response => {
                if (!response.ok) {
                    // The status rides the error, so the error toast says it in
                    // the page's words; the message stays the console's.
                    const failed = new Error('HTTP ' + response.status);
                    failed.status = response.status;
                    throw failed;
                }
                return response.json().catch(() => ({}));
            })
            .then(data => {
                // Store for direct renderList access
                QS._lastFetchResult = data;

                // Cache by ref so late subscribers (QS.onceCached) can
                // replay the latest result without re-fetching.
                QS._fetchCache[ref] = data;

                // Apply response bindings if defined (unless the caller opts
                // out via noBindings — e.g. QS.fetchState renders via the store).
                if (opts._endpoint && opts._endpoint.responseBindings && !opts.noBindings) {
                    applyBindings(data, opts._endpoint.responseBindings);
                } else if (!opts._endpoint && !opts.noBindings) {
                    warnDirectUrlSkipsBindings(url);
                }

                // Toast: `toastSuccessKey` (translated server-side at
                // compile time via TRANSLATABLE_KEYWORD_ARGS in
                // JsonToHtmlRenderer) overrides QuickSite's own word for a
                // success, in the page's language. `silent` opts out entirely.
                if (!opts.silent) {
                    const done = opts.toastSuccessKey || _qsVisitorWord('toast', 'success');
                    if (done) QS.toast(done, 'success');
                }

                // Notify any listener (e.g. cross-page count, post-fetch chains).
                // Fires AFTER bindings + toast so listeners see a fully
                // settled DOM if they react to it.
                document.dispatchEvent(new CustomEvent('qs:fetch:loaded', {
                    detail: { ref: ref, data: data }
                }));

                return data;
            })
            .catch(error => {
                // Error toast — same precedence as success but using
                // toastErrorKey: explicit translated key → an error status in
                // QuickSite's words (HTTP <status>, in the page's language) →
                // QuickSite's word for a failed request, for an error with no
                // status (a network failure: never the browser's own English;
                // the error itself reaches qs:fetch:error). `silent` opts out.
                if (!opts.silent) {
                    const failure = opts.toastErrorKey
                        || (error && typeof error.status === 'number'
                            ? _qsVisitorWord('toast', 'httpStatus', { status: error.status })
                            : _qsVisitorWord('toast', 'requestFailed'));
                    if (failure) QS.toast(failure, 'error');
                }

                document.dispatchEvent(new CustomEvent('qs:fetch:error', {
                    detail: { ref: ref, error: error }
                }));

                throw error;
            });
    };

    // Cache of the latest data per ref — populated by QS.fetch on success,
    // consulted by QS.onceCached for late subscribers.
    QS._fetchCache = {};

    /**
     * Subscribe to a QS event (e.g. `fetch:loaded`, `fetch:error`) and
     * auto-unsubscribe after the first call.
     *
     * Use this when you want "after the NEXT fetch lands, do X" without
     * the lifecycle hassle of addEventListener + removeEventListener.
     * Does NOT replay cached results — call QS.onceCached for that.
     *
     * @param {string} eventSuffix  e.g. 'fetch:loaded'
     * @param {function} handler    Receives the CustomEvent.
     */
    QS.after = function(eventSuffix, handler) {
        const evt = 'qs:' + eventSuffix;
        const wrapped = function (e) {
            document.removeEventListener(evt, wrapped);
            try { handler(e); } catch (err) { console.warn('[QS] QS.after handler threw:', err); }
        };
        document.addEventListener(evt, wrapped);
    };

    /**
     * Same as QS.after, BUT if `QS._fetchCache` already has data for any
     * ref under this event type, fire the handler immediately once per
     * cached ref (synthetic event with .detail.{ref, data}), AND register
     * a one-shot listener for future events.
     *
     * Use this for "give me the latest result whether it just arrived or
     * landed earlier" — common pattern for cross-page bindings.
     */
    QS.onceCached = function(eventSuffix, handler) {
        if (eventSuffix === 'fetch:loaded') {
            const cache = QS._fetchCache || {};
            for (const ref in cache) {
                if (!Object.prototype.hasOwnProperty.call(cache, ref)) continue;
                try {
                    handler({ type: 'qs:fetch:loaded', detail: { ref: ref, data: cache[ref] } });
                } catch (err) {
                    console.warn('[QS] QS.onceCached cached-replay threw:', err);
                }
            }
        }
        QS.after(eventSuffix, handler);
    };
    
    /**
     * Resolve an endpoint reference from the registry
     * @param {string} ref - "apiId/endpointId" or "endpointId"
     * @returns {object|null} {url, method, auth, endpoint}
     */
    function resolveEndpoint(ref) {
        const registry = window.QS_API_ENDPOINTS;
        if (!registry) {
            console.warn('[QS] API registry not loaded (QS_API_ENDPOINTS)');
            return null;
        }
        
        let apiId, endpointId;
        
        if (ref.includes('/')) {
            [apiId, endpointId] = ref.split('/');
        } else {
            // Search all APIs for this endpoint
            endpointId = ref;
            for (const [id, api] of Object.entries(registry)) {
                if (api.endpoints && api.endpoints[endpointId]) {
                    apiId = id;
                    break;
                }
            }
        }
        
        if (!apiId || !registry[apiId]) {
            return null;
        }
        
        const api = registry[apiId];
        const endpoint = api.endpoints && api.endpoints[endpointId];
        
        if (!endpoint) {
            return null;
        }
        
        // Build full URL. `baseUrl` travels separately too: path-placeholder
        // substitution has to work on the PATH alone, or the colon in
        // "https://" is one more thing every pattern has to dodge.
        let url = (api.baseUrl || '') + (endpoint.path || '');

        return {
            url: url,
            baseUrl: api.baseUrl || '',
            method: endpoint.method || 'GET',
            // The compiled config gives an endpoint an `auth` when it differs from its API's.
            auth: endpoint.auth || api.auth,
            endpoint: endpoint
        };
    }
    
    /**
     * Whether an endpoint's finished address is on its API's own server. A path with no slash before it goes on with
     * the server's name, where a value of the visitor's could choose who receives the call, and the token it carries.
     * The server asks the same of its own calls (qs_api_path_ok() in apiRegistry.php, and serverFetch.php).
     */
    function staysOnApi(baseUrl, path, url) {
        if (path && (typeof path !== 'string' || path.charAt(0) !== '/')) return false;
        const origin = function (address) {
            try { return new URL(address || '', window.location.href).origin; } catch (e) { return null; }
        };
        return origin(url) === origin(baseUrl);
    }

    /**
     * Put values into an endpoint path's `:placeholders`, and decide what an
     * OMITTED one leaves behind.
     *
     * ⚠ AN OMITTED OPTIONAL PARAMETER MUST PRODUCE A VALID REQUEST. This used
     * to leave `:name` in the URL whenever no value was supplied — deliberately,
     * to "surface the omission". That is defensible for a REQUIRED parameter and
     * wrong for an optional one: declaring a parameter optional and then
     * omitting it sent the API the literal string `:nameContains` as the filter
     * value. Silently, and with a 200 back, because most APIs read an unknown
     * filter value as a filter.
     *
     * The rule for an omitted optional placeholder:
     *
     *   - it occupies a whole path segment        -> the segment is removed;
     *   - the segment BEFORE it is a literal that
     *     equals the parameter's name             -> that segment goes too;
     *   - it is only part of a segment
     *     (`/file-:id.json`)                      -> left literal, because
     *                                                removing part of a segment
     *                                                has no defensible meaning.
     *
     * The second rule is the key/value path-pair convention QuickSite's own
     * TrimParameters reads — `/endpoint.php/key1/value1/key2/value2`. Dropping
     * only the value leaves a dangling `/nameContains/`, which most APIs read as
     * "this filter, empty" rather than "no filter". It fires only when the label
     * and the parameter name MATCH, so `/users/:id/posts` loses `:id` and keeps
     * `users` — narrow and predictable beats clever.
     *
     * Required-and-missing is reported, not decided: the caller rejects.
     *
     * ⚠ `qs_api_substitute_path()` in secure/src/functions/apiRegistry.php is
     * this same rule for PHP — the test panel and the server-side resolver run
     * it — and the two must not drift.
     *
     * @param {string} path       The endpoint's declared path.
     * @param {object} values     name -> value. '' and null count as not supplied.
     * @param {array}  parameters The endpoint's declared parameters. A
     *                            placeholder no entry declares is OPTIONAL.
     * @returns {{path: string, consumed: string[], missingRequired: string[]}}
     */
    function substitutePath(path, values, parameters) {
        const required = {};
        (parameters || []).forEach(function (def) {
            if (def && def.name && def.required) required[def.name] = true;
        });
        const supplied = function (name) {
            const v = values[name];
            return v !== undefined && v !== null && v !== '';
        };

        const consumed = [];
        const missingRequired = [];
        const out = [];

        String(path).split('/').forEach(function (segment) {
            const whole = /^:([a-zA-Z_][a-zA-Z0-9_]*)$/.exec(segment);
            if (whole) {
                const name = whole[1];
                if (supplied(name)) {
                    out.push(encodeURIComponent(values[name]));
                    consumed.push(name);
                } else if (required[name]) {
                    missingRequired.push(name);
                    out.push(segment);
                } else if (out.length > 0 && out[out.length - 1] === name) {
                    out.pop();          // drop the label along with its value
                }
                return;
            }
            out.push(segment.replace(/:([a-zA-Z_][a-zA-Z0-9_]*)/g, function (m, name) {
                if (supplied(name)) {
                    consumed.push(name);
                    return encodeURIComponent(values[name]);
                }
                if (required[name]) missingRequired.push(name);
                return m;
            }));
        });

        // Dropping a trailing segment can leave "/listFile.php/" — tidy it, but
        // never reduce the path to nothing: a path of "/:only" with the value
        // omitted is still a request to the root, not a request with no path.
        let result = out.join('/');
        if (result.length > 1) result = result.replace(/[/]+$/, '');
        if (result === '') result = '/';

        return { path: result, consumed: consumed, missingRequired: missingRequired };
    }

    /**
     * Apply auth configuration to fetch options
     * @param {object} fetchOpts - Fetch options object
     * @param {object} auth - Auth config {type, tokenSource, csrf}
     */
    function applyAuth(fetchOpts, auth) {
        if (!auth || !auth.type || auth.type === 'none') {
            return;
        }
        
        if (auth.type === 'bearer' && auth.tokenSource) {
            const token = getTokenValue(auth.tokenSource);
            if (token) {
                fetchOpts.headers['Authorization'] = 'Bearer ' + token;
            }
        } else if (auth.type === 'basic' && auth.tokenSource) {
            const token = getTokenValue(auth.tokenSource);
            if (token) {
                fetchOpts.headers['Authorization'] = 'Basic ' + token;
            }
        } else if (auth.type === 'cookie') {
            // Pattern X: same-origin session cookie. The browser owns
            // the cookie; we just need to ask fetch to send it. No
            // tokenSource plumbing — the server's Set-Cookie header is
            // self-contained, and the browser sends it automatically.
            // `credentials: 'include'` ALSO works cross-origin if the
            // server sets the right CORS headers (Access-Control-
            // Allow-Credentials + a concrete Origin).
            fetchOpts.credentials = 'include';
            applyCsrf(fetchOpts, auth.csrf);
        }
    }

    /**
     * Is this a name an author may not give a cookie? A name QuickSite's own
     * cookies take: `qs_` or `qsp_` at its start, once a leading `__Host-` or
     * `__Secure-` is set aside, without regard to letter case.
     *
     * The twin of qs_cookie_name_is_reserved() (apiRegistry.php). A registry a
     * command saved was asked that function; one that arrived by import or by
     * hand was asked nothing, and is asked here, where its cookie would be read.
     */
    function _cookieNameIsReserved(name) {
        var n = String(name).toLowerCase();
        var guards = ['__host-', '__secure-'];
        for (var i = 0; i < guards.length; i++) {
            if (n.indexOf(guards[i]) === 0) {
                n = n.slice(guards[i].length);
                break;
            }
        }
        return n.indexOf('qs_') === 0 || n.indexOf('qsp_') === 0;
    }

    /**
     * The double-submit CSRF token that most session-cookie APIs require.
     *
     * ⚠ THIS IS THE AUTHOR'S API's CSRF, NOT QUICKSITE'S. QuickSite's own
     * management surface authenticates with a session cookie AND a per-session
     * bearer token, and none of that plumbing is here. This reads a cookie the
     * author's own server set on the author's own origin.
     *
     * The pattern it implements: the server sets a readable (non-httponly)
     * cookie, and every state-changing request must echo its value back in a
     * header. A cross-site page can cause the cookie to be SENT but cannot READ
     * it, so it cannot produce the header. Laravel, Angular's HttpClient and
     * Django all ship a variant; the cookie is usually `XSRF-TOKEN` and the
     * header `X-XSRF-TOKEN`.
     *
     * Config, on the API's `auth` block, alongside `type: 'cookie'`:
     *
     *     "csrf": { "from": "cookie:XSRF-TOKEN", "to": "header:X-XSRF-TOKEN" }
     *
     * The `prefix:name` form matches `tokenSource` elsewhere in the auth
     * config. Only `cookie:` reads and only `header:` writes — there is one
     * shape of this pattern and inventing others would be guessing.
     *
     * Values are URL-decoded before they are sent. A missing cookie warns
     * rather than sending a header with no value — the request will be refused by the API,
     * and a console line naming the cookie is what turns that 419/403 into
     * something an author can act on.
     */
    function applyCsrf(fetchOpts, csrf) {
        // Absent, and "present but empty", both mean the author never
        // configured this. An empty JSON object arrives here as a truthy `{}`,
        // so it needs saying explicitly — warning about it would fire on every
        // request of every API that merely has the field cleared.
        if (!csrf || (!csrf.from && !csrf.to)) return;

        var from = typeof csrf.from === 'string' ? csrf.from : '';
        var to   = typeof csrf.to   === 'string' ? csrf.to   : '';
        if (from.indexOf('cookie:') !== 0 || to.indexOf('header:') !== 0) {
            console.warn('[QS] auth.csrf ignored: expected {from:"cookie:NAME", to:"header:NAME"}, got',
                csrf.from, '->', csrf.to);
            return;
        }
        var cookieName = from.slice(7);
        var headerName = to.slice(7);
        if (!cookieName || !headerName) {
            console.warn('[QS] auth.csrf ignored: cookie name or header name is empty');
            return;
        }
        // The author's server's cookie, read by the name it was set under. A name QuickSite's own
        // cookies take is the engine's, and none of them goes out in a header.
        if (_cookieNameIsReserved(cookieName)) {
            console.warn('[QS] auth.csrf ignored: a cookie whose name starts with qs_ or qsp_ belongs to the engine');
            return;
        }

        // _readCookie returns the raw value; Set-Cookie percent-encodes, and
        // the server compares against its decoded session copy (the step
        // Angular and Axios also perform). A value that is not valid
        // percent-encoding is still a value, so a decode failure sends it as-is.
        var value = _readCookie(cookieName);
        if (value !== null) {
            try { value = decodeURIComponent(value); } catch (e) { /* send raw */ }
        }
        if (value === null) {
            console.warn('[QS] auth.csrf: cookie "' + cookieName + '" is not readable',
                '— the API will likely refuse this request. Either it has not been issued yet ' +
                '(call the endpoint that sets it first), or the server marked it httponly, ' +
                'which makes the double-submit pattern impossible.');
            return;
        }
        fetchOpts.headers[headerName] = value;
    }
    
    // =========================================================================
    // PROJECT STORAGE NAMESPACE
    // =========================================================================
    // Browser storage is scoped by ORIGIN, and a path is not part of an origin.
    // Every project served at /p/<id>/ on one host therefore shares ONE
    // localStorage: a key named "cart" in project A is literally the same slot
    // as "cart" in project B. Every read, write and delete below goes through
    // _storageKey(), which prefixes the author's key with `qsp_<projectId>_`,
    // so one project has no code path by which to address another's data.
    //
    // WHY THIS IS A BOUNDARY AND NOT JUST TIDINESS: authors cannot run their own
    // JavaScript (<script> is blacklisted, on* handlers only accept the
    // {{call:...}} verb syntax, SVG is sanitised, no .html may enter a project),
    // so qs.js is the only path from a page to storage. That premise is load-
    // bearing and has to be DEFENDED, not assumed: QS.redirect's scheme guard
    // exists because `{{call:redirect:javascript:…}}` was one way around it, and
    // a binding, which writes an attribute named by data after the page is
    // rendered, goes through _qsSetBoundAttribute() because it was another: no
    // handler, no srcdoc, no iframe src or sandbox, no consent control, no meta
    // content or http-equiv, no URL outside the allowlist. If
    // author-supplied JavaScript is ever reintroduced deliberately, this stops
    // being a boundary and becomes a naming convention.
    //
    // THE PREFIX IS NOT `qs_`, which with quicksite_ / quicksite- / qs- is the
    // ADMIN PANEL's own namespace in this same origin. This prefix is what keeps a
    // page out of the panel's keys, whatever an author calls a key: `qs_x` on a
    // page is `qsp_<id>_qs_x` in the browser. No name is refused for that reason,
    // so a read, a write or a remove of storage that skips _storageKey() is one
    // this boundary does not reach.
    //
    // THE ID COMES FROM THE SERVER, NEVER FROM THE PATH. In development the id
    // is a URL segment of /p/<id>/; a BUILT site is served from its own root and
    // the path contains no id at all. Deriving it from location.pathname would
    // give those two different prefixes, so the same site would store under
    // different names in development and in production. window.QS_PROJECT is
    // emitted by the page renderer in both, and read lazily here so the ordering
    // of the hydration tag against this file cannot matter.
    //
    // ALWAYS PREFIXED — live render and built output alike. Two behaviours would
    // mean development and production disagree on key names, which is the exact
    // shape of "works in preview, broken in production".

    const QS_STORAGE_PREFIX = 'qsp_';
    /** Engine-owned cookie: the visitor consent record. Namespaced per project. */
    const QS_CONSENT_COOKIE = 'consent_prefs';
    let _qsProjectWarned = false;

    /** The project id this page belongs to, per the server. '' when unknown. */
    function _qsProjectId() {
        const id = window.QS_PROJECT;
        if (typeof id === 'string' && id !== '') return id;
        if (!_qsProjectWarned) {
            _qsProjectWarned = true;
            console.warn('[QS] window.QS_PROJECT is not set — browser-storage keys ' +
                'fall back to the unnamed "' + QS_STORAGE_PREFIX + '_" namespace, ' +
                'which every project without it shares. The page renderer emits it; ' +
                'a page that lacks it predates the storage-namespace change.');
        }
        return '';
    }

    /**
     * The physical storage key for an author-declared key name. The author key
     * stays the logical identity everywhere else (the registry, the consent
     * category map, the data-storage-* attributes, the admin pickers); this is
     * the single point where it becomes a slot in the browser's store.
     * @param {string} key Author-declared key name
     * @returns {string}
     */
    function _storageKey(key) {
        return QS_STORAGE_PREFIX + _qsProjectId() + '_' + key;
    }
    QS.storageKey = _storageKey;

    /**
     * The physical name of an ENGINE-OWNED cookie, namespaced exactly as a
     * storage key is. A cookie is scoped by origin and path, not by URL
     * prefix, so every project at /p/<id>/ on one host shares one jar: without
     * this, consent accepted on project A is read back as consented on project
     * B and B never shows its banner.
     *
     * The NAME carries the namespace, never the Path. A built site serves at
     * /, where Path=/ is correct, so deriving Path=/p/<id>/ would make preview
     * and production disagree — the mode split that was rejected for the
     * storage prefix too. One behaviour everywhere.
     *
     * Mirrors qs_project_cookie_name() in secure/src/functions/requestRuntime.php.
     * @param {string} name Engine cookie name
     * @returns {string}
     */
    function _cookieName(name) {
        return QS_STORAGE_PREFIX + _qsProjectId() + '_' + name;
    }
    QS.cookieName = _cookieName;

    /**
     * Read one cookie by its FULL physical name. Split rather than matched by
     * regex: the composed name embeds a project id, and building a pattern
     * around it would need that id escaped.
     * @param {string} name Full cookie name
     * @returns {string|null} Raw (still URL-encoded) value, or null.
     */
    function _readCookie(name) {
        var target = name + '=';
        var parts = document.cookie ? document.cookie.split(';') : [];
        for (var i = 0; i < parts.length; i++) {
            var c = parts[i].replace(/^\s+/, '');
            if (c.indexOf(target) === 0) return c.substring(target.length);
        }
        return null;
    }

    /**
     * Read an author key from `storage`. null when absent, unreadable, or refused by the consent
     * rule (_consentRefusal()): every reader of a stored value comes through here, so a key the
     * visitor has not consented to reads as absent everywhere.
     */
    function _storageGet(storage, key) {
        var refusal = _consentRefusal(key);
        if (refusal !== null) {
            _consentReadRefused(key, refusal.category);
            return null;
        }
        try {
            return window[storage].getItem(_storageKey(key));
        } catch (e) {
            return null;   // storage disabled (private mode, blocked cookies)
        }
    }

    /** Write an author key to `storage`. false when the write failed. */
    function _storageSet(storage, key, value) {
        try {
            window[storage].setItem(_storageKey(key), value);
            return true;
        } catch (e) {
            return false;
        }
    }

    /** Delete an author key from `storage`. false when the delete failed. */
    function _storageRemove(storage, key) {
        try {
            window[storage].removeItem(_storageKey(key));
            return true;
        } catch (e) {
            return false;
        }
    }

    /**
     * Get token value from storage. A token only ever comes from the project's own slots, `qsp_<project>_<key>`
     * (_storageGet() → _storageKey()), whatever the source names: a key written whole, another project's
     * included, is a key inside this project's namespace. A page that does not know its project has
     * no namespace, and so no token.
     * @param {string} source - "localStorage:key" or "sessionStorage:key"
     * @returns {string|null}
     */
    function getTokenValue(source) {
        if (!_qsProjectId()) return null;
        // Parsed as every writer parses a reference (parseStorageRef(): the key is everything after
        // the first ':'), so a key holding a ':' is read where it was written.
        const ref = typeof source === 'string' ? parseStorageRef(source) : null;
        if (ref && (ref.storage === 'localStorage' || ref.storage === 'sessionStorage')) {
            return _storageGet(ref.storage, ref.key);
        }
        return null;
    }

    /**
     * Parse a "localStorage:key" / "sessionStorage:key" reference.
     * @param {string} ref
     * @returns {{storage:string, key:string}|null}
     */
    function parseStorageRef(ref) {
        if (!ref || ref.indexOf(':') === -1) return null;
        const idx = ref.indexOf(':');
        return { storage: ref.slice(0, idx), key: ref.slice(idx + 1) };
    }

    // =========================================================================
    // CONSENT — one rule for what QuickSite stores
    //
    // Reads the consent cookie (`qsp_<projectId>_consent_prefs`) and window.QS_CONSENT,
    // emitted server-side ONLY when the project enabled the consent layer: the
    // key→category map, one fingerprint per non-essential category and whether the
    // site asks its visitors anything (`asks`). When the
    // layer is off, all of it is dormant. When on, a value QuickSite stores is
    // written, read and kept only while its category is consented: an essential
    // key always; a declared non-essential key while the visitor consents to its
    // category; an undeclared key never (_consentRefusal(), for a read as for a
    // write). A refused read answers null. A refused category's declared keys are
    // deleted from local and session storage when a choice refuses it and at
    // every page load (_consentRemoveRefused()). A consent counts only while its
    // category's fingerprint is the one recorded with the choice: a change to the
    // category's declared keys, or a version bump, asks the visitor again.
    // Cookies, and storage QuickSite did not write, stay the author's;
    // `qs:consent:changed` is the hook for their own clean-up.
    // =========================================================================

    /** The categories a visitor chooses; essential is always granted. */
    var CONSENT_TOGGLE_CATS = ['functional', 'analytics', 'marketing'];

    /** window.QS_CONSENT when the project enabled the consent layer, else null (dormant). */
    function _consentConfig() {
        var cfg = window.QS_CONSENT;
        return (cfg && cfg.enabled) ? cfg : null;
    }

    /** Parse the consent cookie → object, or null. */
    function _readConsentCookie() {
        try {
            var raw = _readCookie(_cookieName(QS_CONSENT_COOKIE));
            if (raw === null) return null;
            var obj = JSON.parse(decodeURIComponent(raw));
            return (obj && typeof obj === 'object') ? obj : null;
        } catch (e) {
            return null;
        }
    }

    /**
     * Whether a recorded choice still holds for `category`: the fingerprint recorded with it is
     * the category's fingerprint now (window.QS_CONSENT.fingerprints). With the layer off there
     * is nothing to compare, and the record is read as it is.
     */
    function _consentCurrent(prefs, category) {
        var cfg = _consentConfig();
        if (!cfg) return true;
        var now = cfg.fingerprints && typeof cfg.fingerprints === 'object' ? cfg.fingerprints[category] : undefined;
        var then = prefs && prefs.f && typeof prefs.f === 'object' ? prefs.f[category] : undefined;
        return typeof now === 'string' && now !== '' && then === now;
    }

    /**
     * Current consent choices (empty object when none set): the recorded choice, each category
     * whose consent no longer holds (its fingerprint changed) read as refused.
     */
    QS.getConsent = function() {
        var prefs = _readConsentCookie();
        if (!prefs) return {};
        var out = {};
        for (var k in prefs) {
            if (Object.prototype.hasOwnProperty.call(prefs, k)) out[k] = prefs[k];
        }
        CONSENT_TOGGLE_CATS.forEach(function (c) { out[c] = QS.hasConsent(c); });
        return out;
    };

    /**
     * essential is always granted; every other category needs an explicit true, recorded under
     * the category's fingerprint now (a consent given before its keys changed no longer counts).
     */
    QS.hasConsent = function(category) {
        if (category === 'essential') return true;
        var prefs = _readConsentCookie();
        return !!(prefs && prefs[category] === true && _consentCurrent(prefs, category));
    };

    /**
     * Whether the visitor has a choice to make: the layer is on, the site has something to ask, and
     * no choice is recorded or a category's consent no longer holds. The banner shows while this is
     * true. `asks` is compared strictly on purpose: a payload without it keeps asking.
     */
    function _consentNeedsChoice() {
        var cfg = _consentConfig();
        if (!cfg || cfg.asks === false) return false;
        var prefs = _readConsentCookie();
        if (!prefs) return true;
        for (var i = 0; i < CONSENT_TOGGLE_CATS.length; i++) {
            if (!_consentCurrent(prefs, CONSENT_TOGGLE_CATS[i])) return true;
        }
        return false;
    }

    /**
     * Persist the visitor's consent choice (used by the banner).
     * 180-day life, Path=/, SameSite=Lax, Secure on https. Records each
     * category's fingerprint with it, deletes what a refused category stored,
     * then fires `qs:consent:changed` so the banner/gated UI can react.
     * @param {{functional?:boolean, analytics?:boolean, marketing?:boolean}} prefs
     */
    QS.setConsent = function(prefs) {
        var cfg = _consentConfig();
        var payload = {
            v: cfg ? (cfg.version || 1) : 1,
            functional: !!(prefs && prefs.functional),
            analytics: !!(prefs && prefs.analytics),
            marketing: !!(prefs && prefs.marketing)
        };
        if (cfg && cfg.fingerprints && typeof cfg.fingerprints === 'object') {
            payload.f = {};
            CONSENT_TOGGLE_CATS.forEach(function (c) {
                if (typeof cfg.fingerprints[c] === 'string') payload.f[c] = cfg.fingerprints[c];
            });
        }
        var maxAge = 180 * 24 * 60 * 60; // 180 days
        var secure = (location.protocol === 'https:') ? '; Secure' : '';
        // In a try, as the cookie's reads are: a page without an origin of its own
        // (a sandboxed frame) refuses every cookie with an error. The choice then holds
        // for this page alone, and the banner still closes.
        try {
            document.cookie = _cookieName(QS_CONSENT_COOKIE) + '=' + encodeURIComponent(JSON.stringify(payload)) +
                '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax' + secure;
        } catch (e) {
            console.warn('[QS] consent: this page cannot keep a cookie, so the choice holds for this page only.');
        }
        _consentRemoveRefused();
        document.dispatchEvent(new CustomEvent('qs:consent:changed', { detail: payload }));
        return payload;
    };

    /**
     * The one consent rule, for a read as for a write: null when QuickSite may store or read
     * `key` now, else `{category}` (null for an undeclared key). Dormant (always null) unless the
     * project enabled the consent layer. Then: essential always passes; a declared non-essential
     * key needs its category's consent; an UNDECLARED key is fail-closed (refused).
     */
    function _consentRefusal(key) {
        var cfg = _consentConfig();
        if (!cfg) return null;                           // layer off → nothing refused
        var cats = cfg.categories;
        var category = (cats && typeof cats === 'object' && Object.prototype.hasOwnProperty.call(cats, key)
            && typeof cats[key] === 'string') ? cats[key] : null;
        if (category === 'essential') return null;
        if (category !== null && QS.hasConsent(category)) return null;
        return { category: category };
    }

    /** Gate a storage WRITE by key (the consent rule). true when the write may proceed. */
    function _consentAllowsWrite(key) {
        var refusal = _consentRefusal(key);
        if (refusal === null) return true;
        _consentBlocked(key, refusal.category);
        return false;
    }

    // A refused READ fires no event (a read happens on every render): one debug line per key and page.
    var _consentReadNoted = {};
    function _consentReadRefused(key, category) {
        if (Object.prototype.hasOwnProperty.call(_consentReadNoted, key)) return;
        _consentReadNoted[key] = true;
        if (window.console && console.debug) {
            console.debug('[QS] consent: read of "' + key + '" refused (category=' + (category || 'undeclared') + ')');
        }
    }

    /**
     * Delete every declared key whose category the visitor does not consent to now, from local
     * AND session storage, under the project's prefix (_storageKey()). Runs when a choice is
     * recorded (QS.setConsent()) and at every page load, before anything renders a stored value
     * (_qsAuthAndConsentInit()): a consent cookie that expired, a choice made in another tab and a
     * category whose keys changed are covered there. Essential keys are never touched, and
     * neither is a key the registry does not declare: the clean-up deletes by name and never
     * lists the visitor's storage. Dormant while the layer is off.
     */
    function _consentRemoveRefused() {
        var cfg = _consentConfig();
        var cats = cfg ? cfg.categories : null;
        if (!cats || typeof cats !== 'object') return;
        Object.keys(cats).forEach(function (key) {
            var category = cats[key];
            if (typeof category !== 'string' || category === 'essential' || QS.hasConsent(category)) return;
            _storageRemove('localStorage', key);
            _storageRemove('sessionStorage', key);
        });
    }

    /**
     * A site with nothing to ask keeps no consent record: its policy page no longer lists that
     * cookie, and the fingerprints would ask again should a key be declared later. Removes the
     * engine's own record, under the name and Path QS.setConsent() writes, and nothing else.
     * `asks` is compared strictly, as _consentNeedsChoice() does: no QS_CONSENT or a payload without
     * it touches nothing. No event fires, as no choice was made.
     */
    function _consentDropRecord() {
        var cfg = _consentConfig();
        if (!cfg || cfg.asks !== false) return;
        var name = _cookieName(QS_CONSENT_COOKIE);
        var secure = (location.protocol === 'https:') ? '; Secure' : '';
        // In a try, as QS.setConsent()'s write: a page without an origin of its own
        // has no cookie to remove, and must still finish loading.
        try {
            if (_readCookie(name) === null) return;
            document.cookie = name + '=; Max-Age=0; Path=/; SameSite=Lax' + secure;
        } catch (e) {
            // Nothing is kept there, so there is nothing to remove.
        }
    }

    function _consentBlocked(key, category) {
        try {
            document.dispatchEvent(new CustomEvent('qs:consent:blocked', {
                detail: { key: key, category: category }
            }));
        } catch (e) { /* no-op */ }
        if (window.console && console.debug) {
            console.debug('[QS] consent: write to "' + key + '" skipped (category=' + (category || 'undeclared') + ')');
        }
    }

    // ---- Banner + popup controller ----------------------------------------
    // Drives the generated consent-banner / consent-popup structures (reserved
    // ids + data-consent-toggle) and every data-consent-action control on the
    // page. The structures carry the markup (styleable/editable); this drives
    // behaviour.

    function _consentShow(el) { if (el) el.hidden = false; }
    function _consentHide(el) { if (el) el.hidden = true; }

    function _consentSyncToggles(popup, prefs) {
        if (!popup) return;
        popup.querySelectorAll('[data-consent-toggle]').forEach(function (cb) {
            var cat = cb.getAttribute('data-consent-toggle');
            cb.checked = !!(prefs && prefs[cat] === true);
        });
    }

    function _consentReadToggles(popup) {
        var out = {};
        CONSENT_TOGGLE_CATS.forEach(function (c) { out[c] = false; });
        if (popup) {
            popup.querySelectorAll('[data-consent-toggle]').forEach(function (cb) {
                out[cb.getAttribute('data-consent-toggle')] = !!cb.checked;
            });
        }
        return out;
    }

    /** Engine default styles, injected once so the layer is usable un-styled.
     *  Authors override via their own stylesheet (later: seed into style.css). */
    function _consentInjectStyles() {
        if (document.getElementById('qs-consent-styles')) return;
        if (!document.getElementById('qs-consent-banner') && !document.getElementById('qs-consent-popup')
            && !(_consentConfig() && document.querySelector('[data-consent-asks]'))) return;
        var css =
            // Respect the `hidden` attribute — a class selector's display would
            // otherwise override the UA [hidden]{display:none}, so both layers
            // would always show. This rule (higher specificity) wins.
            '.qs-consent-banner[hidden],.qs-consent-popup[hidden]{display:none}' +
            // What follows the registry hides whatever an author's own stylesheet
            // says of its display: a row or a button left showing would offer a
            // choice the site does not have.
            '.qs-consent-row[hidden],[data-consent-asks][hidden]{display:none!important}' +
            '.qs-consent-banner{position:fixed;left:0;right:0;bottom:0;z-index:9999;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;background:#1d1f23;color:#f3f4f6;box-shadow:0 -2px 16px rgba(0,0,0,.25);font-size:14px}' +
            '.qs-consent-banner__text{margin:0;flex:1 1 320px;line-height:1.45}' +
            '.qs-consent-banner__policy{color:#9ecbff;margin-left:6px}' +
            '.qs-consent-banner__actions{display:flex;flex-wrap:wrap;gap:8px}' +
            '.qs-consent-btn{cursor:pointer;border:1px solid transparent;border-radius:6px;padding:8px 14px;font-size:14px;font-weight:600}' +
            // Inherits: the same button sits on the dark banner and on the popup's white dialog.
            '.qs-consent-btn--ghost{background:transparent;border-color:#4b5563;color:inherit}' +
            '.qs-consent-btn--primary{background:#2563eb;color:#fff}' +
            '.qs-consent-popup{position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(0,0,0,.5)}' +
            '.qs-consent-popup__dialog{background:#fff;color:#1d1f23;border-radius:12px;max-width:440px;width:100%;padding:20px 22px;box-shadow:0 12px 48px rgba(0,0,0,.35)}' +
            '.qs-consent-popup__head{display:flex;align-items:center;justify-content:space-between;margin-bottom:6px}' +
            '.qs-consent-popup__title{margin:0;font-size:18px}' +
            '.qs-consent-popup__close{background:none;border:0;font-size:18px;cursor:pointer;color:#6b7280}' +
            '.qs-consent-popup__intro{margin:0 0 14px;color:#4b5563;font-size:13px}' +
            '.qs-consent-popup__rows{display:flex;flex-direction:column;gap:4px;margin-bottom:16px}' +
            '.qs-consent-row{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid #e5e7eb;border-radius:8px}' +
            '.qs-consent-row__name{font-weight:600;flex:1}' +
            '.qs-consent-row__note{font-size:12px;color:#6b7280}' +
            '.qs-consent-row__toggle{width:18px;height:18px}' +
            '.qs-consent-row--locked{opacity:.7}' +
            '.qs-consent-popup__actions{display:flex;justify-content:flex-end;gap:8px}' +
            // Cookie-policy page (rendered on the same pages as the global banner).
            '.qs-cookie-policy-page{max-width:900px;margin:0 auto;padding:24px 16px}' +
            '.qs-cookie-policy{width:100%;border-collapse:collapse;margin:16px 0;font-size:14px}' +
            '.qs-cookie-policy th,.qs-cookie-policy td{border:1px solid #e5e7eb;padding:8px 10px;text-align:left;vertical-align:top}' +
            '.qs-cookie-policy th{background:#f9fafb;font-weight:600}' +
            '.qs-cookie-policy__key{font-family:ui-monospace,Menlo,Consolas,monospace}' +
            '.qs-cookie-policy__providers{line-height:1.7}' +
            '.qs-cookie-policy__preferences{margin:12px 0 16px}';
        var style = document.createElement('style');
        style.id = 'qs-consent-styles';
        style.textContent = css;
        (document.head || document.documentElement).appendChild(style);
    }

    /**
     * Every consent control on the page, through one listener on the document. Inside the banner
     * and the popup each action works; anywhere else only `customize`, which reopens the
     * preferences: a visitor can change or withdraw their consent from any page that offers it, and
     * no element outside the banner and the popup can record a choice on the visitor's behalf.
     * Outside them, on a page with no popup, the click is left alone (a link follows its address).
     */
    function _onConsentActionClick(e) {
        var target = e.target;
        var control = (target && typeof target.closest === 'function') ? target.closest('[data-consent-action]') : null;
        if (!control) return;
        var banner = document.getElementById('qs-consent-banner');
        var popup = document.getElementById('qs-consent-popup');
        var action = control.getAttribute('data-consent-action');
        var inLayer = !!((banner && banner.contains(control)) || (popup && popup.contains(control)));
        if (!inLayer) {
            if (action === 'customize' && popup) {
                e.preventDefault();
                QS.openConsent();
            }
            return;
        }
        switch (action) {
            case 'accept-all':
                QS.setConsent({ functional: true, analytics: true, marketing: true });
                _consentHide(banner); _consentHide(popup);
                break;
            case 'refuse-all':
                QS.setConsent({ functional: false, analytics: false, marketing: false });
                _consentHide(banner); _consentHide(popup);
                break;
            case 'customize':
                QS.openConsent();
                break;
            case 'save':
                QS.setConsent(_consentReadToggles(popup));
                _consentHide(popup); _consentHide(banner);
                break;
            case 'close':
                _consentHide(popup);
                break;
        }
    }

    /**
     * What a generated page shows follows the registry, with no generation again. Every
     * [data-consent-asks] shows only on a site that asks its visitors anything, one valued "false"
     * only on a site with nothing to ask, and a popup row shows exactly while its category has a
     * declared key: a key declared later brings the banner back and its row with it. With no
     * window.QS_CONSENT (the editor, a layer that is off) nothing moves. A missing `asks` reads as
     * asking.
     */
    function _consentFollowRegistry() {
        var cfg = _consentConfig();
        if (!cfg) return;
        document.querySelectorAll('[data-consent-asks]').forEach(function (el) {
            el.hidden = el.getAttribute('data-consent-asks') === 'false' ? cfg.asks !== false : cfg.asks === false;
        });
        var popup = document.getElementById('qs-consent-popup');
        if (!popup) return;
        var cats = (cfg.categories && typeof cfg.categories === 'object') ? cfg.categories : {};
        popup.querySelectorAll('[data-consent-toggle]').forEach(function (cb) {
            var category = cb.getAttribute('data-consent-toggle');
            var row = cb.closest('.qs-consent-row') || cb;
            row.hidden = !Object.keys(cats).some(function (key) { return cats[key] === category; });
        });
    }

    function _initConsentBanner() {
        // Before anything else: a page can hold a [data-consent-asks] with neither the banner nor the popup.
        _consentFollowRegistry();
        _consentInjectStyles();
        // Auto-show the banner when the layer is enabled (live site) and the
        // visitor has a choice to make: none recorded yet, or a category's
        // consent no longer holds (its keys changed, or the version was bumped).
        // QS_CONSENT is emitted live-only, so the banner never auto-pops in the
        // editor (the toolbar toggle shows it).
        if (_consentNeedsChoice()) {
            _consentShow(document.getElementById('qs-consent-banner'));
        }
    }

    /**
     * Re-open the preferences popup, its toggles set from the visitor's recorded choice: what an
     * element marked data-consent-action="customize" does, anywhere on the page. Nothing happens on
     * a page that has no popup.
     */
    QS.openConsent = function () {
        var popup = document.getElementById('qs-consent-popup');
        if (!popup) return;
        _consentSyncToggles(popup, QS.getConsent());
        _consentShow(popup);
    };

    document.addEventListener('click', _onConsentActionClick);

    /**
     * Write a token value to browser storage and fire qs:auth:saved.
     * Shared by QS.saveToken and the Tier 2 refresh flow.
     * @returns {boolean} success
     */
    function setStoredToken(storage, key, value) {
        if (storage !== 'localStorage' && storage !== 'sessionStorage') return false;
        // No project, no namespace: a token is never written under the unnamed one.
        if (!_qsProjectId()) return false;
        // Consent is checked on the AUTHOR key: window.QS_CONSENT.categories is
        // keyed by what the storage registry declares, so the classification and
        // the gate have to speak the same names. The prefix is applied one line
        // later, at the storage boundary and nowhere else.
        if (!_consentAllowsWrite(key)) return true;   // consent-gated: skip, not an error
        if (!_storageSet(storage, key, String(value))) {
            return false;
        }
        document.dispatchEvent(new CustomEvent('qs:auth:saved', {
            detail: {
                storage: storage, key: key, tokenKey: key, value: String(value),
                storageKey: _storageKey(key)   // the physical slot, for debugging
            }
        }));
        return true;
    }

    // Tier 2: one in-flight refresh per refresh-token storage location, so a
    // burst of concurrent 401s collapses to a single refresh POST.
    QS._refreshInFlight = QS._refreshInFlight || {};

    /**
     * Refresh the access token for an endpoint's auth config (Tier 2).
     *
     * Reads the refresh token from `auth.refreshTokenSource`, POSTs it to
     * `auth.refreshEndpoint` (resolved from the registry — it runs with its
     * OWN configured auth), then stores the new access token at
     * `auth.tokenSource` (path `auth.responseTokenPath`) and rotates the
     * refresh token when `auth.responseRefreshTokenPath` is set and present.
     * On ANY failure (no refresh token, endpoint error, missing token in the
     * response) it clears BOTH stored tokens — firing qs:auth:cleared so a
     * listener can redirect to login — and resolves false.
     *
     * @param {object} auth Endpoint auth config
     * @returns {Promise<boolean>} true when a new access token was stored
     */
    function refreshAuthToken(auth) {
        const lockKey = auth.refreshTokenSource || auth.refreshEndpoint || '@';
        if (QS._refreshInFlight[lockKey]) return QS._refreshInFlight[lockKey];

        const refreshToken = getTokenValue(auth.refreshTokenSource);
        const resolved = auth.refreshEndpoint ? resolveEndpoint(auth.refreshEndpoint.replace(/^@/, '')) : null;
        if (!refreshToken || !resolved) {
            return Promise.resolve(false);
        }

        const method = (resolved.method || 'POST').toUpperCase();
        const refreshOpts = { method: method, headers: { 'Content-Type': 'application/json' } };
        // The refresh endpoint runs with its own configured auth (typically
        // none); we don't special-case the expired bearer.
        applyAuth(refreshOpts, resolved.auth);
        if (method !== 'GET' && method !== 'HEAD') {
            const body = {};
            body[auth.refreshTokenBodyField] = refreshToken;
            refreshOpts.body = JSON.stringify(body);
        }

        const promise = fetch(resolved.url, refreshOpts)
            .then(r => r.ok ? r.json().catch(() => ({})) : Promise.reject(new Error('refresh HTTP ' + r.status)))
            .then(refreshData => {
                const newToken = getNestedValue(refreshData, auth.responseTokenPath);
                if (newToken === undefined || newToken === null || newToken === '') {
                    throw new Error('refresh: no token at "' + auth.responseTokenPath + '"');
                }
                const dst = parseStorageRef(auth.tokenSource);
                if (dst) setStoredToken(dst.storage, dst.key, newToken);

                // Rotate the refresh token if the endpoint returned a new one.
                if (auth.responseRefreshTokenPath) {
                    const newRefresh = getNestedValue(refreshData, auth.responseRefreshTokenPath);
                    if (newRefresh !== undefined && newRefresh !== null && newRefresh !== '') {
                        const rdst = parseStorageRef(auth.refreshTokenSource);
                        if (rdst) setStoredToken(rdst.storage, rdst.key, newRefresh);
                    }
                }
                return true;
            })
            .catch(() => {
                // Refresh failed → clear both tokens so the app lands in a clean
                // logged-out state; qs:auth:cleared listeners can redirect.
                const at = parseStorageRef(auth.tokenSource);
                const rt = parseStorageRef(auth.refreshTokenSource);
                if (at) QS.clearToken(at.storage, at.key);
                if (rt) QS.clearToken(rt.storage, rt.key);
                return false;
            })
            .finally(() => { delete QS._refreshInFlight[lockKey]; });

        QS._refreshInFlight[lockKey] = promise;
        return promise;
    }

    /**
     * Whether a body source holds a password field, whatever its name or value: the
     * source itself, a field inside it, or for a form any field the form owns (a field
     * outside it that names it with form="…" is sent with it too). An invalid selector
     * finds nothing here; collectBody() says so.
     * @param {string} selector - the body source (`body=#form`)
     * @returns {boolean}
     */
    function _qsBodyHoldsPassword(selector) {
        let el = null;
        try {
            el = document.querySelector(selector);
        } catch (e) {
            return false;
        }
        if (!el) return false;
        const isPassword = (f) => f && f.tagName === 'INPUT'
            && String(f.type || f.getAttribute('type') || '').toLowerCase() === 'password';
        if (isPassword(el)) return true;
        const fields = (el.tagName === 'FORM' && el.elements) ? el.elements : el.querySelectorAll('input');
        return Array.prototype.some.call(fields, isPassword);
    }

    /** Collect the answered fields in order, preserving their original names. */
    function collectBody(selector) {
        const el = document.querySelector(selector);
        if (!el) {
            console.warn('[QS] Body selector not found:', selector);
            return null;
        }
        if (el.tagName === 'FORM') return new FormData(el);

        const inputs = Array.from(el.querySelectorAll('input, textarea, select'));
        const nameOf = input => input.name || input.id;
        const names = new Map();
        for (const input of inputs) {
            const name = nameOf(input);
            if (name) names.set(name, (names.get(name) || 0) + 1);
        }

        const fields = [];
        for (const input of inputs) {
            const name = nameOf(input);
            if (!name) continue;
            const grouped = name.endsWith('[]') || names.get(name) > 1;
            if (grouped && input.matches(':disabled')) continue;
            if (input.type === 'checkbox' && !grouped) {
                fields.push([name, input.checked]);
            } else if (input.type === 'checkbox' || input.type === 'radio') {
                if (input.checked) fields.push([name, input.value]);
            } else if (input.tagName === 'SELECT' && (grouped || input.multiple || input.type === 'select-multiple')) {
                for (const option of input.selectedOptions) {
                    if (!grouped || !option.matches(':disabled')) fields.push([name, option.value]);
                }
            } else {
                fields.push([name, input.value]);
            }
        }
        return fields.length > 0 ? fields : null;
    }

    /** Group JSON answers by name. Brackets make even a single answer a list. */
    function jsonBody(fields) {
        const groups = new Map();
        for (const [name, value] of fields) {
            const list = name.endsWith('[]');
            const key = list ? name.slice(0, -2) : name;
            if (!groups.has(key)) groups.set(key, { list: false, values: [] });
            const group = groups.get(key);
            group.list = group.list || list;
            group.values.push(value);
        }
        return Object.fromEntries(Array.from(groups, ([name, group]) => [
            name, group.list || group.values.length > 1 ? group.values : group.values[0]
        ]));
    }

    /**
     * Apply response bindings to DOM.
     *
     * Supported renderModes:
     *   - 'list'          → data-bind template, items applied directly.
     *   - 'componentList' → data-bind template (typically a hidden
     *                       component instance), per-item `fieldMap`
     *                       maps API fields → template variables,
     *                       optional `enum: "<component>.<key>"` per
     *                       field resolves against window.QS_ENUMS.
     *   - default         → scalar binding (selector + optional attribute).
     *
     * @param {object} data - Response data
     * @param {array} bindings - binding spec array
     */
    function applyBindings(data, bindings) {
        if (!Array.isArray(bindings)) return;

        bindings.forEach(binding => {
            const { field } = binding;
            if (!field) return;

            // Get value from data using dot notation
            const value = getNestedValue(data, field);
            if (value === undefined) return;

            // List rendering mode (simple — items applied directly via data-bind).
            // Every element the container selector matches is filled, as every block
            // of a stored list is. The first goes through the selector, whose
            // template QS.renderList keeps under that selector too; every further
            // match keeps its own template, read from its own first child.
            if (binding.renderMode === 'list') {
                const container = binding.container;
                if (!container) return;
                // Read before the first is filled, so nothing its rows add is taken for a block.
                const matches = Array.prototype.slice.call(getElements(container));
                renderList(container, value, binding.emptyText);
                for (let i = 1; i < matches.length; i++) {
                    renderList(matches[i], value, binding.emptyText);
                }
                return;
            }

            // Component-list mode (clone-and-map: each item is mapped
            // through binding.fieldMap, with optional per-field enum
            // resolution against window.QS_ENUMS, then applied to the
            // cloned template via the existing data-bind mechanism).
            // Every element the container selector matches is filled, as in
            // list mode: the first through the selector, every further match
            // from its own template, read from its own first child.
            if (binding.renderMode === 'componentList') {
                const container = binding.container;
                if (!container) {
                    console.warn('[QS] componentList: missing `container` in binding for field:', field);
                    return;
                }
                if (!Array.isArray(value)) {
                    console.warn('[QS] componentList: field did not resolve to an array:', field, value);
                    return;
                }
                // Read before the first is filled, so nothing its rows add is taken for a block.
                const matches = Array.prototype.slice.call(getElements(container));
                renderComponentList(container, value, binding.fieldMap || {}, binding.emptyText);
                for (let i = 1; i < matches.length; i++) {
                    renderComponentList(matches[i], value, binding.fieldMap || {}, binding.emptyText);
                }
                return;
            }

            // Count mode — write the count of an array/value to a
            // selector, optionally as a translated sentence with
            // {n} substitution + zero/one/many branching. The
            // sentence strings (zeroStr / oneStr / manyStr) are
            // pre-resolved server-side at writeCompiledJs time;
            // runtime just picks one and substitutes {n}.
            if (binding.renderMode === 'count') {
                renderCount(value, binding);
                return;
            }

            // Scalar binding mode
            const { selector, attribute } = binding;
            if (!selector) return;

            const elements = getElements(selector);
            elements.forEach(el => {
                if (attribute) {
                    _qsSetBoundAttribute(el, attribute, value);
                } else if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
                    el.value = value;
                } else {
                    el.textContent = value;
                }
            });
        });
    }
    
    /**
     * Say so when a direct-URL fetch just walked past bindings the author
     * configured.
     *
     * Response bindings hang off a REGISTERED endpoint, so they are reachable
     * only through registry mode — `QS.fetch('@api/endpoint')`. Written as
     * `QS.fetch('GET', 'https://…')` the same call fetches identically and
     * updates nothing, with no error: the most confusing shape a failure can
     * take, and one an author hits by copying a URL out of the endpoint form.
     *
     * Only fires when the URL actually matches a registered endpoint that has
     * bindings — a deliberate direct fetch to some unrelated URL is a normal
     * thing to do and must stay quiet.
     */
    function warnDirectUrlSkipsBindings(url) {
        var registry = window.QS_API_ENDPOINTS;
        if (!registry || typeof url !== 'string') return;

        var plain = url.split('?')[0];
        for (var apiId in registry) {
            if (!Object.prototype.hasOwnProperty.call(registry, apiId)) continue;
            var api = registry[apiId] || {};
            var endpoints = api.endpoints || {};
            for (var epId in endpoints) {
                if (!Object.prototype.hasOwnProperty.call(endpoints, epId)) continue;
                var ep = endpoints[epId] || {};
                if (!ep.responseBindings || !ep.responseBindings.length) continue;
                // Match on the part of the declared URL that is fixed. A
                // path can carry :placeholders the caller already substituted,
                // so compare only up to the first one — and cut at "/:" so the
                // colon in "https://" is not mistaken for a placeholder.
                var declared = (api.baseUrl || '') + (ep.path || '');
                var ph = declared.indexOf('/:');
                var stem = ph === -1 ? declared : declared.slice(0, ph);
                if (stem.length > 1 && plain.indexOf(stem) === 0) {
                    console.warn('[QS] fetch: this URL matches the registered endpoint @' + apiId + '/' + epId +
                        ', which has ' + ep.responseBindings.length + ' response binding(s) — direct-URL mode does not apply them.',
                        'Call it as QS.fetch(\'@' + apiId + '/' + epId + '\') to bind the response.');
                    return;
                }
            }
        }
    }

    /**
     * Get nested value from object using dot notation
     * @param {object} obj - Source object
     * @param {string} path - Dot notation path (e.g., "user.name")
     * @returns {*}
     */
    function getNestedValue(obj, path) {
        return path.split('.').reduce((o, k) => (o || {})[k], obj);
    }

    // =========================================================================
    // LIST RENDERING
    // =========================================================================

    // Template cache: containerSelector → cloned template element
    const _listTemplates = {};
    // The same cache for a container passed as an element (each [data-state-list]
    // block of a store): keyed by the element, so two blocks naming one list each
    // keep their own template.
    const _listTemplatesByElement = new WeakMap();

    /**
     * Render an array of data into a container using its first child as template.
     * Template element is identified by [data-list-template] or first child.
     * Inside the template, elements with [data-bind] get their content populated.
     * Elements with [data-bind-attr] set the specified attribute instead of textContent.
     *
     * @param {string|Element} containerSelector - CSS selector for the container (its first
     *        match), or the container element itself
     * @param {Array} items - Array of objects (or primitives) to render
     * @param {string} [emptyText] - Message to show when array is empty
     */
    function renderList(containerSelector, items, emptyText) {
        const byElement = containerSelector instanceof Element;
        const container = byElement ? containerSelector : document.querySelector(containerSelector);
        if (!container) {
            console.warn('[QS] renderList: container not found:', containerSelector);
            return;
        }

        // Ensure items is an array
        if (!Array.isArray(items)) {
            items = [items];
        }

        // Cache the template on first call (before clearing)
        let template = byElement ? _listTemplatesByElement.get(container) : _listTemplates[containerSelector];
        if (!template) {
            const tplEl = container.querySelector('[data-list-template]') || container.firstElementChild;
            if (!tplEl) {
                console.warn('[QS] renderList: no template element found in', containerSelector);
                return;
            }
            template = tplEl.cloneNode(true);
            // Remove the data-list-template attr from clone so rendered items don't have it
            template.removeAttribute('data-list-template');
            if (byElement) {
                _listTemplatesByElement.set(container, template);
            } else {
                _listTemplates[containerSelector] = template;
            }
        }

        // Clear container
        container.replaceChildren();

        // Empty state
        if (items.length === 0) {
            if (emptyText) {
                const emptyEl = document.createElement('p');
                emptyEl.className = 'qs-list-empty';
                emptyEl.textContent = emptyText;
                container.appendChild(emptyEl);
            }
            return;
        }

        // Render each item
        items.forEach((item, index) => {
            const clone = template.cloneNode(true);
            populateTemplate(clone, item, index);
            container.appendChild(clone);
        });
    }

    /**
     * Populate a cloned template element with data from one item.
     * Finds all [data-bind] elements and sets their content.
     *
     * @param {HTMLElement} el - Cloned template root
     * @param {*} item - Data item (object or primitive)
     * @param {number} index - Item index in the array
     */
    function populateTemplate(el, item, index) {
        // If item is a primitive (string, number), wrap it
        if (typeof item !== 'object' || item === null) {
            item = { _value: item, _index: index };
        } else {
            // Add _index for convenience
            item = Object.assign({ _index: index }, item);
        }

        // Check root element itself
        if (el.hasAttribute && el.hasAttribute('data-bind')) {
            setBindValue(el, item);
        }

        // Find all [data-bind] descendants
        const boundEls = el.querySelectorAll('[data-bind]');
        boundEls.forEach(boundEl => {
            setBindValue(boundEl, item);
        });
    }

    /**
     * Set the value of a single [data-bind] element.
     * If [data-bind-attr] is present, sets that attribute.
     * Otherwise sets textContent (or value for inputs).
     *
     * @param {HTMLElement} el - Element with data-bind attribute
     * @param {object} item - Data item
     */
    function setBindValue(el, item) {
        const bindKey = el.getAttribute('data-bind');
        if (!bindKey) return;

        let value = getNestedValue(item, bindKey);
        
        // Fallback for primitive items: if the requested key doesn't exist
        // but _value does (item was a string/number), use _value instead.
        // This lets data-bind="anyName" work with string arrays.
        if ((value === undefined || value === null) && item._value !== undefined) {
            value = item._value;
        }
        
        if (value === undefined || value === null) return;

        const bindAttr = el.getAttribute('data-bind-attr');
        if (bindAttr) {
            _qsSetBoundAttribute(el, bindAttr, value);
        } else if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
            el.value = String(value);
        } else if (el.tagName === 'IMG' && !bindAttr) {
            // For <img>, if no explicit bind-attr, default to src
            _qsSetBoundAttribute(el, 'src', value);
        } else {
            el.textContent = String(value);
        }
    }

    /**
     * Render a list of items into a container using a hidden component
     * instance as the per-item template. Like renderList, but each item
     * is mapped through `fieldMap` first: each entry says where the
     * value comes from in the API item and optionally which enum table
     * to translate through.
     *
     * fieldMap shape:
     *   {
     *     "<componentVar>": { from: "<apiField>"[, enum: "<component>.<key>"] },
     *     ...
     *   }
     *
     * Enum resolution: when `spec.enum` is set, the raw value is run
     * through QS.enum(name, value, fallback). On miss, falls back to the
     * raw value so the page stays functional (QS.enum logs a console
     * warning when the table is missing).
     *
     * The template element + cloning logic is shared with renderList —
     * we just compute the per-item mapped object before calling the
     * existing populateTemplate.
     *
     * @param {string|Element} containerSelector - CSS selector for the container (its
     *        first match), or the container element itself
     * @param {Array}  items              - API items array
     * @param {object} fieldMap           - var → { from, enum? } map
     * @param {string} [emptyText]        - Message shown when items is empty
     */
    function renderComponentList(containerSelector, items, fieldMap, emptyText) {
        const byElement = containerSelector instanceof Element;
        const container = byElement ? containerSelector : document.querySelector(containerSelector);
        if (!container) {
            console.warn('[QS] renderComponentList: container not found:', containerSelector);
            return;
        }

        if (!Array.isArray(items)) items = [items];

        // Reuse renderList's template cache: same container, same
        // template-discovery rules. The cache key is the selector (or, for
        // a container passed as an element, the element), so a container
        // is either a 'list' template or a 'componentList' template —
        // switching modes for the same container would require clearing
        // its cached template first.
        let template = byElement ? _listTemplatesByElement.get(container) : _listTemplates[containerSelector];
        if (!template) {
            const tplEl = container.querySelector('[data-list-template]') || container.firstElementChild;
            if (!tplEl) {
                console.warn('[QS] renderComponentList: no template element found in', containerSelector);
                return;
            }
            template = tplEl.cloneNode(true);
            template.removeAttribute('data-list-template');
            // The hidden template usually carries `style="display:none"`
            // so it doesn't show before fetch. Drop that inline style on
            // the clone — rendered items must be visible. If the author
            // composed more styles into the inline style, only `display:
            // none` is removed; the rest stays.
            if (template.style && template.style.display === 'none') {
                template.style.removeProperty('display');
                // If style attribute is now empty, drop it entirely
                // so the rendered HTML stays clean.
                if (template.getAttribute('style') === '') {
                    template.removeAttribute('style');
                }
            }
            if (byElement) {
                _listTemplatesByElement.set(container, template);
            } else {
                _listTemplates[containerSelector] = template;
            }
        }

        // Clear container
        container.replaceChildren();

        // Empty state
        if (items.length === 0) {
            if (emptyText) {
                const emptyEl = document.createElement('p');
                emptyEl.className = 'qs-list-empty';
                emptyEl.textContent = emptyText;
                container.appendChild(emptyEl);
            }
            return;
        }

        // Per-item: walk fieldMap → build mapped object → clone +
        // populate. populateTemplate already handles [data-bind] /
        // [data-bind-attr] in the cloned template, so the per-item
        // mapped object can use any keys the template expects.
        const mapEntries = Object.keys(fieldMap || {});
        items.forEach((item, index) => {
            const mapped = { _index: index };
            mapEntries.forEach(targetVar => {
                const spec = fieldMap[targetVar];
                if (!spec || typeof spec !== 'object') return;
                const fromKey = spec.from || targetVar;
                const rawValue = getNestedValue(item, fromKey);
                if (spec.enum) {
                    mapped[targetVar] = QS.enum(spec.enum, rawValue, rawValue);
                } else {
                    mapped[targetVar] = rawValue;
                }
            });

            const clone = template.cloneNode(true);
            populateTemplate(clone, mapped, index);
            container.appendChild(clone);
        });
    }

    // =========================================================================
    // COUNT RENDERING
    // =========================================================================

    /**
     * Compute a numeric count from an arbitrary value.
     *   - Array           → array.length
     *   - finite number   → the number ITSELF, zero included
     *   - null/undefined  → fallback
     *   - '' / false      → fallback
     *   - other truthy    → 1
     *
     * A NUMBER IS ALREADY A COUNT. Binding an API's `total: 97` used to
     * render "1 product", because anything truthy that was not an array
     * counted as one item — and a numeric total is the most likely field
     * an author picks for a count.
     *
     * ZERO MEANS ZERO. `0` used to fall through to `fallback`, so a
     * genuinely empty result could not reach the zero sentence unless the
     * fallback happened to be 0 as well. `fallback` now means what its
     * name says — the value is missing (null/undefined) or is not a count
     * at all ('' / false) — and a real zero renders "No products".
     *
     * NaN and Infinity are not counts; they take the fallback with the
     * other non-numbers.
     *
     * `fallback` defaults to 0. Used by both renderCount (binding mode)
     * and any future direct callers.
     */
    function computeCount(value, fallback) {
        var fb = (fallback === undefined || fallback === null) ? 0 : Number(fallback);
        if (Number.isNaN(fb)) fb = 0;
        if (Array.isArray(value)) return value.length;
        if (typeof value === 'number') return isFinite(value) ? value : fb;
        if (value === null || value === undefined) return fb;
        if (value === '' || value === false) return fb;
        return 1;
    }

    /**
     * One branch's sentence for a count binding: `zero`, `one` or `many`.
     *
     * The page's own table wins. `window.QS_COUNT_STRINGS` is emitted per
     * request in the page's language, so it is the only source that can be
     * right on a multi-language site. `zeroStr`/`oneStr`/`manyStr` baked into
     * the binding are read only as a fallback — a build produced before the
     * strings moved out of qs-api-config.js still renders sentences rather
     * than bare numbers.
     *
     * A key with no entry in the table is a real problem (the page was
     * rendered without knowing the binding existed), so it says so instead of
     * failing quiet.
     */
    function countTemplate(binding, which) {
        var key = binding[which + 'Key'];
        var table = window.QS_COUNT_STRINGS;
        if (typeof key === 'string' && key !== '' && table) {
            if (Object.prototype.hasOwnProperty.call(table, key)) {
                return table[key];
            }
            console.warn('[QS] count[sentence]: key "' + key + '" is not in window.QS_COUNT_STRINGS',
                '— this page was rendered without it (stale build, or the binding was saved after the page was compiled)');
        }
        return binding[which + 'Str'];
    }

    /**
     * Apply a count-mode response binding.
     *
     * Binding shape (from qs-api-config.js):
     *   {
     *     field:      "data.commands",          // resolved by caller, passed as `value`
     *     renderMode: "count",
     *     selector:   "#cmd-counter",
     *     fallback:   0,                         // optional
     *     // sentence form — the binding carries translation KEYS:
     *     format:    "sentence",
     *     zeroKey:   "shop.zero",
     *     oneKey:    "shop.one",
     *     manyKey:   "shop.many"
     *   }
     *
     * Without `format`, the count number is written verbatim.
     * With `format === "sentence"`, picks the zero/one/many string per
     * count and substitutes `{n}` with the actual number.
     *
     * ⚠ WHERE THE SENTENCES COME FROM. Not from qs-api-config.js: that
     * file is written once per PROJECT, so a string resolved into it
     * would be served to every visitor in whichever language wrote it
     * last — a bilingual site froze in one language. The server resolves
     * the keys for the page's own language and emits
     * `window.QS_COUNT_STRINGS`, the same way it hands over QS_CONSENT,
     * QS_ENUMS and the resolver blocks.
     */
    function renderCount(value, binding) {
        var selector = binding.selector;
        if (!selector) {
            console.warn('[QS] count: missing `selector` in binding for field:', binding.field);
            return;
        }
        var elements = getElements(selector);
        if (elements.length === 0) {
            console.warn('[QS] count: selector matched no elements:', selector);
            return;
        }

        var n = computeCount(value, binding.fallback);
        var output;

        if (binding.format === 'sentence') {
            var which = n === 0 ? 'zero' : (n === 1 ? 'one' : 'many');
            var template = countTemplate(binding, which);

            if (typeof template !== 'string' || template === '') {
                // Sentence mode declared but the matching string is
                // missing — fall back to the raw number so the page
                // still shows something useful.
                console.warn('[QS] count[sentence]: no "' + which + '" sentence for n=' + n,
                    '(key:', binding[which + 'Key'], ')');
                output = String(n);
            } else {
                output = template.replace(/\{n\}/g, String(n));
            }
        } else {
            output = String(n);
        }

        elements.forEach(function(el) {
            el.textContent = output;
        });
    }

    // =========================================================================
    // ENUM REGISTRY (`window.QS_ENUMS` populated by qs-enums.js)
    // =========================================================================

    /**
     * Resolve a value through a global enum table.
     *
     * The registry (`window.QS_ENUMS`) is generated by the PHP
     * `EnumSyncHelper` from each component's `__enums__` block. Each
     * entry is a flat `{ key: value }` map. Names are fully-qualified
     * (e.g. `component-command-card.method_text`).
     *
     * Forgiving by design:
     *  - missing table          → warn + return fallback (or value).
     *  - value not in table     → return fallback (or value).
     *
     * Used by renderComponentList; also callable from interaction
     * chains via {{call:setEnumValue:...}} once that verb is wired.
     *
     * @param {string} name      - Fully-qualified enum name
     * @param {*}      value     - Lookup key
     * @param {*}      [fallback] - Value to return on miss (default: `value`)
     */
    QS.enum = function(name, value, fallback) {
        const table = (window.QS_ENUMS || {})[name];
        if (!table) {
            console.warn('[QS] enum table not found:', name,
                '(is qs-enums.js loaded? does any binding reference this name?)');
            return fallback !== undefined ? fallback : value;
        }
        return Object.prototype.hasOwnProperty.call(table, value)
            ? table[value]
            : (fallback !== undefined ? fallback : value);
    };

    // Expose applyBindings publicly so a caller with raw response data
    // can apply a binding spec without going through QS.fetch. Useful
    // for: testing, pre-cached data scenarios, manual rebinding after
    // a DOM mutation.
    QS.applyBindings = applyBindings;

    // Expose renderList publicly so it can also be called directly via {{call:renderList:...}}
    QS.renderList = function(containerSelector, dataOrField, emptyText) {
        // If second arg is a string, try to resolve from last fetch result
        if (typeof dataOrField === 'string') {
            const data = QS._lastFetchResult || {};
            const items = getNestedValue(data, dataOrField);
            renderList(containerSelector, items || [], emptyText);
        } else {
            renderList(containerSelector, dataOrField || [], emptyText);
        }
    };

    // Store last fetch result for direct renderList calls
    QS._lastFetchResult = null;

    // =========================================================================
    // AUTH TOKEN PERSISTENCE  (Tier 1)
    // =========================================================================
    // Read a value from QS._lastFetchResult (last successful fetch's data)
    // and stash it in localStorage / sessionStorage, so subsequent
    // QS.fetch calls pick it up via the endpoint's auth.tokenSource
    // config. Pairs with QS.clearToken for logout flows.

    /**
     * Save a value from the last fetch's response into browser storage.
     *
     * @param {string} storage  'localStorage' or 'sessionStorage'
     * @param {string} key       Storage key (e.g. 'authToken')
     * @param {string} path      Dot-notation path into the fetch result
     *                           (e.g. 'token', 'data.access_token')
     *
     * Fires `qs:auth:saved` CustomEvent on document with
     *   detail: { storage, key, tokenKey: key, value }
     * so cross-page UI (login-state badges, etc.) can re-render.
     *
     * Forgiving by design: invalid storage type, missing fetch result,
     * empty path resolution, or storage write failure → console.warn +
     * no-op. Doesn't throw, so an auth-save step in a chain doesn't
     * abort the rest of the chain.
     */
    QS.saveToken = function(storage, key, path) {
        if (storage !== 'localStorage' && storage !== 'sessionStorage') {
            console.warn('[QS] saveToken: invalid storage type:', storage,
                '(must be localStorage or sessionStorage)');
            return;
        }
        if (typeof key !== 'string' || key === '') {
            console.warn('[QS] saveToken: key is required');
            return;
        }
        if (typeof path !== 'string' || path === '') {
            console.warn('[QS] saveToken: path is required (e.g. "token" or "data.access_token")');
            return;
        }
        var src = QS._lastFetchResult;
        if (src == null) {
            console.warn('[QS] saveToken: no fetch result to read from (call after a QS.fetch)');
            return;
        }
        var value = getNestedValue(src, path);
        if (value === undefined || value === null || value === '') {
            console.warn('[QS] saveToken: path resolved to empty value:', path);
            return;
        }
        if (!setStoredToken(storage, key, String(value))) {
            console.warn('[QS] saveToken: storage write failed');
        }
    };

    /**
     * Generic storage write — the non-auth sibling of saveToken. Reads a value
     * from the last fetch result (QS._lastFetchResult) via `path` and stashes it
     * in localStorage / sessionStorage, firing `qs:storage:changed` so
     * data-storage-* bindings re-render. Use for non-token values (preferences,
     * saved drafts, …) that the storage registry tracks. Forgiving by design:
     * warn + no-op on bad input, never throws (won't abort a chain).
     *
     * @param {string} storage  'localStorage' or 'sessionStorage'
     * @param {string} key       Storage key name (declared in /admin/storage)
     * @param {string} path      Dot-path into QS._lastFetchResult
     */
    QS.store = function(storage, key, path) {
        if (storage !== 'localStorage' && storage !== 'sessionStorage') {
            console.warn('[QS] store: invalid storage type:', storage,
                '(must be localStorage or sessionStorage)');
            return;
        }
        if (typeof key !== 'string' || key === '') {
            console.warn('[QS] store: key is required');
            return;
        }
        if (typeof path !== 'string' || path === '') {
            console.warn('[QS] store: path is required (e.g. "data.preference")');
            return;
        }
        var src = QS._lastFetchResult;
        if (src == null) {
            console.warn('[QS] store: no fetch result to read from (call after a QS.fetch)');
            return;
        }
        var value = getNestedValue(src, path);
        if (value === undefined || value === null || value === '') {
            console.warn('[QS] store: path resolved to empty value:', path);
            return;
        }
        if (!_consentAllowsWrite(key)) return;   // consent-gated: skip the write + event
        if (!_storageSet(storage, key, String(value))) {
            console.warn('[QS] store: storage write failed');
            return;
        }
        document.dispatchEvent(new CustomEvent('qs:storage:changed', {
            detail: {
                storage: storage, key: key, value: String(value),
                storageKey: _storageKey(key)
            }
        }));
    };

    /**
     * Remove a stored token from localStorage / sessionStorage. Fires
     * `qs:auth:cleared` on document with detail.{ storage, key, tokenKey }.
     *
     * @param {string} storage  'localStorage' or 'sessionStorage'
     * @param {string} key       Storage key to remove
     */
    QS.clearToken = function(storage, key) {
        if (storage !== 'localStorage' && storage !== 'sessionStorage') {
            console.warn('[QS] clearToken: invalid storage type:', storage);
            return;
        }
        if (typeof key !== 'string' || key === '') {
            console.warn('[QS] clearToken: key is required');
            return;
        }
        if (!_storageRemove(storage, key)) {
            console.warn('[QS] clearToken: storage write failed');
            return;
        }
        document.dispatchEvent(new CustomEvent('qs:auth:cleared', {
            detail: {
                storage: storage, key: key, tokenKey: key,
                storageKey: _storageKey(key)
            }
        }));
    };

    // =========================================================================
    // MAGIC-LINK EXCHANGE  (Tier 3 auth)
    // =========================================================================
    /**
     * Exchange a single-use magic-link code for a real session token.
     *
     * Magic-link sign-in lands the user on a route like /auth/magic/:key.
     * The URL value is a SINGLE-USE CODE (not the session token itself).
     * This verb POSTs the captured code to the configured exchange
     * endpoint, stores the response in QS._lastFetchResult so chained
     * saveToken / saveToken calls pick up the returned token +
     * refreshToken, then optionally redirects.
     *
     * Why a code, not the token directly: a token-in-URL leaks via email
     * forwarding, browser history, corporate HTTPS proxies, and email-
     * client link prefetchers. The code is single-use (server marks it
     * USED on exchange) and short-lived.
     *
     * @param {string} endpointRef Registry ref like '@auth-api/exchange-magic'.
     *                             The endpoint should be configured with
     *                             auth.type='none' — the exchange itself is
     *                             the login. (Auth injection is not applied
     *                             by this verb; for authed exchange endpoints
     *                             use raw QS.fetch.)
     * @param {string} paramName   Name of the route :name segment that holds
     *                             the code (e.g. 'key' for /auth/magic/:key).
     *                             The verb reads QS.routeParams[paramName].
     * @param {string} [returnTo]  Optional URL to navigate to after the
     *                             exchange succeeds. When OMITTED, falls
     *                             back to the ?return= query param. With
     *                             neither, no auto-redirect — chain an
     *                             explicit {{call:redirect:/path}} step
     *                             instead. WHEN PROVIDED, browser
     *                             navigation is queued immediately after
     *                             the fetch resolves; any chained
     *                             synchronous saveToken calls still run
     *                             before navigation actually happens
     *                             (saveToken is sync, runs in the same
     *                             microtask before the browser processes
     *                             the queued navigation).
     *
     * Returns a Promise resolving to the API response on success, or
     * undefined on failure (console.warn surfaces the reason). The verb
     * is registered as CHAIN_AWAITABLE in CallTransformer.php so
     * `{{call:exchangeMagicLink:…}};{{call:saveToken:…}}` chains await
     * the exchange before saveToken reads QS._lastFetchResult.
     *
     * Typical chain:
     *   {{call:exchangeMagicLink:@auth-api/exchange-magic,key}};
     *   {{call:saveToken:localStorage,authToken,token}};
     *   {{call:saveToken:localStorage,refreshToken,refreshToken}};
     *   {{call:redirect:/dashboard}}
     */
    QS.exchangeMagicLink = function(endpointRef, paramName, returnTo) {
        if (typeof endpointRef !== 'string' || endpointRef === '') {
            console.warn('[QS] exchangeMagicLink: endpoint is required (e.g. @auth-api/exchange-magic)');
            return Promise.resolve();
        }
        if (typeof paramName !== 'string' || paramName === '') {
            console.warn('[QS] exchangeMagicLink: paramName is required (the route :name segment that holds the code)');
            return Promise.resolve();
        }

        var code = QS.routeParams ? QS.routeParams[paramName] : undefined;
        if (code === undefined || code === null || code === '') {
            console.warn('[QS] exchangeMagicLink: route param "' + paramName + '" is empty — not on a /…/:' + paramName + ' page?');
            return Promise.resolve();
        }

        var resolved = resolveEndpoint(endpointRef.replace(/^@/, ''));
        if (!resolved) {
            console.warn('[QS] exchangeMagicLink: endpoint not found in registry:', endpointRef);
            return Promise.resolve();
        }

        // Dispatch the 'started' lifecycle event before the
        // fetch fires. Drives data-auth-show="connecting" visibility in
        // the magic-link-handler component. Subsequent qs:auth:saved (from
        // chained saveToken) or qs:auth:exchange-failed (from the catch
        // below) flips the cursor away from 'connecting'.
        document.dispatchEvent(new CustomEvent('qs:auth:exchange-started', {
            detail: { endpoint: endpointRef, paramName: paramName, code: code }
        }));

        // Exchange is always POST with a JSON body — the endpoint's
        // configured method is intentionally ignored here. Browsers
        // refuse to attach a body to GET, so honouring an accidentally-
        // GET endpoint config would silently drop the {key} payload and
        // the exchange would 405. Hardcoding POST surfaces a clear
        // server-side method-not-allowed if the endpoint really is
        // GET-only on the user's auth API (a real misconfig worth seeing).
        return fetch(resolved.url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: code })
        })
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json().catch(function() { return {}; });
            })
            .then(function(data) {
                QS._lastFetchResult = data;
                // Resolve returnTo: explicit arg → ?return= query → null. The
                // argument is the author's, composed by the server like a link.
                // ?return= is whoever wrote the link's: it is followed only when
                // it is a path on this site (one '/', then neither a second '/'
                // nor a backslash, which a browser reads as another host), and it
                // is composed here as every site address is composed
                // (_qsComposeSiteAddress(): the base and, on a multilingual site,
                // the page's language), because the server never sees it.
                var target = (returnTo !== undefined && returnTo !== null && returnTo !== '') ? returnTo : null;
                if (!target) {
                    var queryReturn = new URLSearchParams(location.search).get('return');
                    if (queryReturn && /^\/(?![/\\])/.test(queryReturn)) {
                        target = _qsComposeSiteAddress(queryReturn);
                    } else if (queryReturn) {
                        console.warn('[QS] exchangeMagicLink: ?return= is not a path on this site, not followed:', queryReturn);
                    }
                }
                if (target) QS.redirect(target);
                return data;
            })
            .catch(function(err) {
                console.warn('[QS] exchangeMagicLink: exchange failed:', err);
                // Leave QS._lastFetchResult untouched so chained saveToken
                // doesn't pick up stale data from an earlier fetch.
                // Dispatch the 'failed' lifecycle event so the
                // magic-link-handler component's data-auth-show="failed"
                // element becomes visible. Cleared on the next qs:auth:saved
                // (retry succeeded) or qs:auth:cleared (logout).
                document.dispatchEvent(new CustomEvent('qs:auth:exchange-failed', {
                    detail: { endpoint: endpointRef, paramName: paramName, error: err }
                }));
            });
    };

    /**
     * Request a magic-link to be issued to an email address. The forward
     * path of magic-link auth — pairs with QS.exchangeMagicLink (which
     * runs on the landing page after the user clicks the email link).
     *
     * @param {string} endpointRef Registry ref of the issue-magic endpoint,
     *                             e.g. '@auth-api/issue-magic'. Usually
     *                             configured with auth.type='none' (this
     *                             call runs BEFORE the user has a session).
     * @param {string} email       Either a literal email address ('a@b.com')
     *                             or a CSS selector ('#email-input',
     *                             '.email-field') pointing to an <input>.
     *                             The verb reads .value from the matched
     *                             element. Mirrors the selector convention
     *                             used by setState's value arg + QS.fetch's
     *                             body= option.
     * @param {string} [returnTo]  Optional URL to navigate to after the
     *                             request succeeds — typically a "check
     *                             your email" page.
     *
     * Returns a Promise resolving to the API response on success, or
     * undefined on failure (console.warn surfaces the reason). The
     * server-side endpoint MUST NOT reveal whether the email exists in
     * its user store — the standard pattern is "always return 200 even
     * when the email is unknown" to avoid an account-enumeration oracle.
     * That's the AUTH API's responsibility; the verb just POSTs.
     */
    QS.requestMagicLink = function(endpointRef, email, returnTo) {
        if (typeof endpointRef !== 'string' || endpointRef === '') {
            console.warn('[QS] requestMagicLink: endpoint is required (e.g. @auth-api/issue-magic)');
            return Promise.resolve();
        }
        if (typeof email !== 'string' || email === '') {
            console.warn('[QS] requestMagicLink: email is required (literal address or #selector / .selector)');
            return Promise.resolve();
        }

        // Resolve selector → input value, or use literal.
        var emailValue = email;
        if (email.charAt(0) === '#' || email.charAt(0) === '.') {
            var el = document.querySelector(email);
            if (!el) {
                console.warn('[QS] requestMagicLink: selector not found:', email);
                return Promise.resolve();
            }
            emailValue = (typeof el.value === 'string') ? el.value : (el.textContent || '');
            if (!emailValue) {
                console.warn('[QS] requestMagicLink: selector resolved to empty value:', email);
                return Promise.resolve();
            }
        }

        var resolved = resolveEndpoint(endpointRef.replace(/^@/, ''));
        if (!resolved) {
            console.warn('[QS] requestMagicLink: endpoint not found in registry:', endpointRef);
            return Promise.resolve();
        }

        return fetch(resolved.url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ email: emailValue })
        })
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json().catch(function() { return {}; });
            })
            .then(function(data) {
                QS._lastFetchResult = data;
                var target = (returnTo !== undefined && returnTo !== null && returnTo !== '') ? returnTo : null;
                if (target) QS.redirect(target);
                return data;
            })
            .catch(function(err) {
                console.warn('[QS] requestMagicLink: request failed:', err);
            });
    };

    /**
     * Server-side logout — invalidates the session on the auth API. The
     * Tier 1 logout pair (clearToken removes the client token; this verb
     * tells the server to forget the session / revoke the refresh token).
     * Both should chain together for a clean logout.
     *
     * Thin wrapper around QS.fetch so the registry's auth (bearer token,
     * cookie credentials) is applied automatically — the server needs to
     * identify which session is being invalidated. Configure the endpoint
     * as POST in /admin/apis; auth inherits the API-level setting (usually
     * bearer with auth.tokenSource pointing at the same key clearToken
     * will remove afterwards).
     *
     * @param {string} endpointRef Registry ref like '@auth-api/logout'.
     * @returns {Promise} QS.fetch's Promise (resolves on success or HTTP
     *                    error). Failures are logged by QS.fetch's own
     *                    error path — this verb intentionally doesn't
     *                    surface them, because logout should "try" but
     *                    always allow the chained clearToken + redirect
     *                    to proceed (the user wants out either way).
     */
    QS.logoutServer = function(endpointRef) {
        if (typeof endpointRef !== 'string' || endpointRef === '') {
            console.warn('[QS] logoutServer: endpoint is required (e.g. @auth-api/logout)');
            return Promise.resolve();
        }
        // Always resolve, even when QS.fetch rejects. The chained clearToken
        // + redirect MUST run regardless of whether the server-side logout
        // call succeeded — the user wants out either way, and a stuck
        // session on the server is recoverable on next login while a stuck
        // local token is not. Direct callers (devtools console) also
        // benefit: no UnhandledPromiseRejection noise when the endpoint
        // doesn't exist yet during initial wiring.
        return QS.fetch(endpointRef).catch(function (err) {
            console.warn('[QS] logoutServer: server logout failed (proceeding with local clearToken):', err);
        });
    };

    /**
     * Custom error thrown by QS.validate to abort the action chain
     * (e.g. {{call:validate:event,#form}};{{call:fetch:...}} - the
     * fetch must NOT run if validation failed). Inline event handlers
     * naturally stop on the first thrown error, so throwing aborts
     * the rest of the {{call:...}} chain without extra plumbing.
     */
    function QSValidationError(message) {
        const err = new Error(message || 'QS.validate: form invalid');
        err.name = 'QSValidationError';
        return err;
    }

    /**
     * Validate a form using HTML5 Constraint Validation API.
     *
     * For each input/textarea/select inside formSelector:
     *   - Calls element.checkValidity().
     *   - If invalid, writes element.validationMessage into a sibling
     *     [data-error-for="<name>"] container (or descendant of the
     *     form with that attribute).
     *   - If valid, clears the matching [data-error-for] container.
     *
     * With an event (`{{call:validate:event,#form}}` on onsubmit), an
     * invalid form is not sent: `event.preventDefault()` is called on it.
     * A valid one goes on. When nothing in the chain sends it, the form
     * posts to its own action, as written; when something does, the
     * renderers have already stopped the native submit at the head of
     * the chain (`QS.prevent(event)`, CallTransformer::submitKeepsPage()),
     * so the page stays while the chain sends it.
     *
     * A check that cannot run fails, as an invalid form does: no form
     * selector, a form the selector does not find, or an error part way.
     * A form must never be sent unchecked because its check went wrong.
     *
     * On failure:
     *   - the event's default action is stopped, so the form is not sent;
     *   - throws QSValidationError, aborting the rest of the
     *     {{call:...}} chain.
     *
     * Usage in JSON:
     *   "onsubmit": "{{call:validate:event,#contact-form}};{{call:fetch:POST,/api/contact,body=#contact-form}}"
     *
     * @param {Event|string} eventOrFormSelector - Event object OR form CSS selector.
     * @param {string} [formSelectorIfEvent] - Form CSS selector when first arg is an event.
     * @returns {boolean} true if all fields valid (chain continues).
     */
    QS.validate = function(eventOrFormSelector, formSelectorIfEvent) {
        let evt = null;
        let formSelector = eventOrFormSelector;

        // Polymorphic first arg, mirroring QS.filter: event-or-selector.
        if (eventOrFormSelector && typeof eventOrFormSelector === 'object'
            && typeof eventOrFormSelector.preventDefault === 'function') {
            evt = eventOrFormSelector;
            formSelector = formSelectorIfEvent;
        }

        let valid = false;
        try {
            valid = _qsFormIsValid(formSelector);
        } finally {
            // Whatever ended the check, a form that did not pass is not sent.
            if (!valid && evt) {
                evt.preventDefault();
            }
        }
        if (!valid) {
            throw QSValidationError();
        }
        return true;
    };

    /**
     * QS.validate's check: whether the form passes its own HTML5 rules, its error
     * boxes written on the way. False, with a console line, when it cannot be checked.
     * @param {string} formSelector
     * @returns {boolean}
     */
    function _qsFormIsValid(formSelector) {
        if (!formSelector || typeof formSelector !== 'string') {
            console.warn('[QS] validate: formSelector required; the form is held as invalid.');
            return false;
        }

        let form = null;
        try {
            form = document.querySelector(formSelector);
        } catch (e) {
            form = null;
        }
        if (!form) {
            console.warn('[QS] validate: form not found, so it is held as invalid:', formSelector);
            return false;
        }

        const fields = form.querySelectorAll('input, textarea, select');
        let allValid = true;

        fields.forEach(field => {
            // Skip non-validatable fields (submit/reset/button etc. via willValidate).
            if (field.willValidate === false) return;

            const isValid = field.checkValidity();
            const name = field.getAttribute('name');
            // Look for the error container by name first, then by id as fallback.
            let errBox = null;
            if (name) {
                errBox = form.querySelector('[data-error-for="' + name + '"]');
            }
            if (!errBox && field.id) {
                errBox = form.querySelector('[data-error-for="' + field.id + '"]');
            }

            if (isValid) {
                if (errBox) errBox.textContent = '';
            } else {
                allValid = false;
                if (errBox) errBox.textContent = field.validationMessage || 'Invalid';
            }
        });

        return allValid;
    }

    // =========================================================================
    // AUTH STATE (UI helpers)
    // =========================================================================
    // Declarative reactions to login state, building on the Tier 1/2 token
    // verbs. Everything re-applies on load and whenever qs:auth:saved /
    // qs:auth:cleared fire (saveToken / clearToken / refresh all emit those).

    /**
     * Is there a non-empty value at the given storage source? Shared presence
     * check behind QS.isAuthed and the data-*-show bindings.
     * @param {string} source "localStorage:key" / "sessionStorage:key"
     * @returns {boolean}
     */
    function _hasValue(source) {
        const v = getTokenValue(source);
        return v !== null && v !== undefined && v !== '';
    }

    /**
     * Is there a non-empty token at the given storage source? Auth-facing
     * alias of _hasValue.
     * @param {string} source "localStorage:key" / "sessionStorage:key"
     * @returns {boolean}
     */
    QS.isAuthed = function(source) {
        return _hasValue(source);
    };

    /**
     * Manually trigger a token refresh for an API, reusing the Tier 2 flow.
     * Handy for a "Refresh" button. Resolves true if a new token was stored;
     * fires qs:auth:saved on success (so auth-state bindings re-render).
     * @param {string} apiRef "@apiId" (or "@apiId/endpointId")
     * @returns {Promise<boolean>}
     */
    QS.refresh = function(apiRef) {
        const ref = String(apiRef || '').replace(/^@/, '');
        const apiId = ref.split('/')[0];
        const registry = window.QS_API_ENDPOINTS || {};
        const api = registry[apiId];
        if (!api || !api.auth || !api.auth.refreshEndpoint) {
            console.warn('[QS] refresh: no refresh config for', apiRef);
            return Promise.resolve(false);
        }
        return refreshAuthToken(api.auth);
    };

    /**
     * Resolve the storage source for an auth-state element: its own
     * data-auth-source, else the nearest ancestor's, else null.
     */
    function _resolveAuthSource(el) {
        let node = el;
        while (node && node.nodeType === 1) {
            const s = node.getAttribute('data-auth-source');
            if (s) return s;
            node = node.parentElement;
        }
        return null;
    }

    // Transient exchange-state cursor — set by qs:auth:exchange-started and
    // qs:auth:exchange-failed (dispatched by QS.exchangeMagicLink). Drives the
    // 'connecting' / 'failed' modes of data-auth-show. Stays
    // in-memory only — refresh resets to null so a fresh page always shows
    // the appropriate state from the verb's lifecycle, not a stale phase.
    //   null         → no exchange in flight; 'connecting' / 'failed'
    //                  elements hidden; 'in' / 'out' fall through to the
    //                  token-presence check.
    //   'connecting' → between qs:auth:exchange-started and the next
    //                  qs:auth:saved (success) or qs:auth:exchange-failed.
    //   'failed'     → the verb's catch fired; stays until qs:auth:saved
    //                  (retry succeeded) or qs:auth:cleared (logout).
    var _exchangeState = null;

    /**
     * Apply declarative auth/storage-state bindings across the document:
     *   data-auth-show="in" | "out"          → show by token presence (Tier 1)
     *   data-auth-show="connecting"          → show while a magic-link / OAuth
     *                                          exchange is in flight (Tier 3)
     *   data-auth-show="failed"              → show after the exchange's catch
     *                                          fires; cleared on next success
     *                                          or explicit clearToken
     *   data-storage-show="has:loc:key"      → show when a storage key is present
     *   data-storage-show="missing:loc:key"  → show when it is absent
     *   data-storage-value="loc:key"         → element text = the stored value
     * data-auth-show resolves its source from data-auth-source on the element
     * or any ancestor (set it once on a wrapper); the data-storage-* attrs
     * carry their source inline. Plain data-* namespace (NOT data-qs-*, which
     * the editor reserves and strips) so these stay user-authorable.
     * Re-applies on load + qs:auth:saved / qs:auth:cleared / qs:auth:exchange-*.
     * Exposed as QS.applyAuthState to re-scan after injecting DOM or a
     * non-auth store.
     */
    function applyAuthState() {
        // Auth sugar: login-state + exchange-state show/hide. 'in' / 'out'
        // need a data-auth-source (the token-presence check). 'connecting' /
        // 'failed' don't — they read the in-memory _exchangeState cursor.
        document.querySelectorAll('[data-auth-show]').forEach(function (el) {
            const mode = el.getAttribute('data-auth-show');
            if (mode === 'connecting') {
                el.style.display = (_exchangeState === 'connecting') ? '' : 'none';
                return;
            }
            if (mode === 'failed') {
                el.style.display = (_exchangeState === 'failed') ? '' : 'none';
                return;
            }
            if (mode !== 'in' && mode !== 'out') return;
            const source = _resolveAuthSource(el);
            if (!source) {
                console.warn('[QS] data-auth-show: no data-auth-source on element or ancestors', el);
                return;
            }
            const present = _hasValue(source);
            el.style.display = ((mode === 'in') ? present : !present) ? '' : 'none';
        });

        // Generic presence show/hide: "has:<source>" / "missing:<source>".
        document.querySelectorAll('[data-storage-show]').forEach(function (el) {
            const spec = el.getAttribute('data-storage-show') || '';
            const idx = spec.indexOf(':');
            const mode = idx === -1 ? '' : spec.slice(0, idx);
            const source = idx === -1 ? '' : spec.slice(idx + 1);
            if ((mode !== 'has' && mode !== 'missing') || !source) {
                console.warn('[QS] data-storage-show: expected "has:loc:key" or "missing:loc:key", got', spec);
                return;
            }
            const present = _hasValue(source);
            el.style.display = ((mode === 'has') ? present : !present) ? '' : 'none';
        });

        // Consent-gated visibility: "granted:<category>" / "denied:<category>".
        // Sibling to data-auth-show — shows an element only when the visitor has
        // (or hasn't) consented to a category. For inline "enable analytics to
        // view" placeholders. Independent of whether the layer is enabled
        // (hasConsent is essential→true / else cookie-driven).
        document.querySelectorAll('[data-consent-show]').forEach(function (el) {
            const spec = el.getAttribute('data-consent-show') || '';
            const idx = spec.indexOf(':');
            const mode = idx === -1 ? '' : spec.slice(0, idx);
            const category = idx === -1 ? '' : spec.slice(idx + 1);
            if ((mode !== 'granted' && mode !== 'denied') || !category) {
                console.warn('[QS] data-consent-show: expected "granted:category" or "denied:category", got', spec);
                return;
            }
            const granted = QS.hasConsent(category);
            el.style.display = ((mode === 'granted') ? granted : !granted) ? '' : 'none';
        });

        // Generic value display: element text = the stored value.
        document.querySelectorAll('[data-storage-value]').forEach(function (el) {
            const v = getTokenValue(el.getAttribute('data-storage-value'));
            el.textContent = (v === null || v === undefined) ? '' : v;
        });
    }
    QS.applyAuthState = applyAuthState;

    // qs:auth:saved → exchange (if any) succeeded OR a regular login completed;
    // either way the 'connecting' / 'failed' states no longer apply. Clearing
    // the cursor lets the welcome message ('in') show without the connecting
    // spinner lingering.
    document.addEventListener('qs:auth:saved', function () {
        _exchangeState = null;
        applyAuthState();
    });
    // qs:auth:cleared → explicit logout; reset any lingering exchange state
    // so the user sees a clean logged-out UI on the next render.
    document.addEventListener('qs:auth:cleared', function () {
        _exchangeState = null;
        applyAuthState();
    });
    // qs:storage:changed → a non-auth QS.store write; re-scan data-storage-*
    // bindings so they reflect the new value (the auth events already do this).
    document.addEventListener('qs:storage:changed', function () {
        applyAuthState();
    });
    // qs:consent:changed → the visitor updated consent; re-scan every binding:
    // gated placeholders reflect the new choice, and a refused category's values
    // (deleted, and refused to every reader) show as absent — a sign-in token
    // declared under it signs the visitor out.
    document.addEventListener('qs:consent:changed', function () {
        applyAuthState();
    });
    // Exchange lifecycle events dispatched by
    // QS.exchangeMagicLink. The cursor drives 'connecting' / 'failed'
    // visibility; the welcome path goes via qs:auth:saved (above) which
    // also clears the cursor before applyAuthState runs.
    document.addEventListener('qs:auth:exchange-started', function () {
        _exchangeState = 'connecting';
        applyAuthState();
    });
    document.addEventListener('qs:auth:exchange-failed', function () {
        _exchangeState = 'failed';
        applyAuthState();
    });
    // The page-load clean-up comes first: it is registered before _initStores()
    // and the page events' load handlers (the same DOMContentLoaded, later), so
    // nothing renders a value the visitor refuses. It cannot run earlier:
    // window.QS_CONSENT is written after this file.
    function _qsAuthAndConsentInit() {
        _consentRemoveRefused();
        _consentDropRecord();
        applyAuthState();
        _initConsentBanner();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', _qsAuthAndConsentInit);
    } else {
        _qsAuthAndConsentInit();
    }

    // =========================================================================
    // STATE STORES (stateful, endpoint-bound interaction state)
    // =========================================================================
    // Per-page definitions arrive in window.QS_STATE_STORES (emitted by the
    // page render). Each store:
    //   { endpoint:"@api/ep", fetchOnLoad?:bool,
    //     fields: { <name>: { dir, init?, default?, from?, append? } } }
    //   dir    : "request" (sent) | "response" (received) | "both"
    //   init   : initial value for sent fields — a literal, or
    //            "query:x" / "param:x" / "localStorage:x" / "sessionStorage:x"
    //   default: fallback when init's source is missing
    //   from   : response dot-path for received fields
    //   append : received list fields append instead of replace
    // Live values live in QS._stores[id].state. Runtime-agnostic by design:
    // the server data-resolver reads the same definition shape.

    QS._stores = {};

    // Resolve a field's initial value from its init source (or the default).
    function _resolveInit(init, def) {
        var fallback = (def !== undefined ? def : null);
        if (init === undefined || init === null) return fallback;
        if (typeof init === 'string') {
            var ci = init.indexOf(':');
            if (ci !== -1) {
                var prefix = init.slice(0, ci);
                var key = init.slice(ci + 1);
                if (prefix === 'query') {
                    var qv = new URLSearchParams(location.search).get(key);
                    return (qv === null || qv === '') ? fallback : qv;
                }
                if (prefix === 'param') {
                    var pv = QS.routeParams ? QS.routeParams[key] : undefined;
                    return (pv === undefined || pv === null || pv === '') ? fallback : pv;
                }
                if (prefix === 'localStorage' || prefix === 'sessionStorage') {
                    // Same project-prefixed namespace the storage verbs write to
                    // (_storageKey) — a store seeded from "localStorage:authToken"
                    // must read the slot QS.saveToken filled, not a bare key.
                    var sv = _storageGet(prefix, key);
                    return (sv === null || sv === '') ? fallback : sv;
                }
            }
        }
        return init; // literal
    }

    // WeakSet of <nav data-state-pagenav> elements that have already had
    // their delegated click listener attached. Used by the paged-navigator
    // block inside _renderStore to avoid re-binding on every re-render
    // (every store update calls _renderStore, which rebuilds the nav's
    // children — but the parent listener is on the <nav> itself, not the
    // buttons, so it survives the rebuild).
    var _pageNavBound = new WeakSet();

    // DOM ← store: set the text of [data-state-value="storeId.field"] elements.
    function _renderStore(storeId) {
        var store = QS._stores[storeId];
        if (!store) return;
        document.querySelectorAll('[data-state-value]').forEach(function (el) {
            var ref = el.getAttribute('data-state-value') || '';
            var dot = ref.indexOf('.');
            if (dot === -1 || ref.slice(0, dot) !== storeId) return;
            var v = store.state[ref.slice(dot + 1)];
            el.textContent = (v === null || v === undefined) ? ''
                : (typeof v === 'object' ? JSON.stringify(v) : String(v));
        });
        // List fields: a [data-state-list="storeId.field"] container renders the
        // field's array via renderList (template = its first child /
        // [data-list-template]). store.state holds the FULL (appended) array, so
        // re-rendering the whole array covers both replace (offset) and append
        // (infinite) modes. Optional data-state-empty = empty-state text. Every
        // container naming the field is rendered, each from its own template.
        document.querySelectorAll('[data-state-list]').forEach(function (el) {
            var ref = el.getAttribute('data-state-list') || '';
            var dot = ref.indexOf('.');
            if (dot === -1 || ref.slice(0, dot) !== storeId) return;
            var arr = store.state[ref.slice(dot + 1)];
            renderList(el,
                Array.isArray(arr) ? arr : (arr === undefined || arr === null ? [] : [arr]),
                el.getAttribute('data-state-empty') || undefined);
        });
        // Conditional visibility: [data-state-show="storeId.field"] shows the
        // element when the field is truthy, hides it otherwise. Falsy = null,
        // undefined, '', 0, false, or [] (empty array). Toggles the standard
        // `hidden` attribute (CSS-overridable). Typical use:
        //   <button data-state-show="people.nextPage">Next</button>  (hides at last page)
        //   <p data-state-show="people.total">Found <span ...>total</span></p>
        document.querySelectorAll('[data-state-show]').forEach(function (el) {
            var ref = el.getAttribute('data-state-show') || '';
            var dot = ref.indexOf('.');
            if (dot === -1 || ref.slice(0, dot) !== storeId) return;
            var v = store.state[ref.slice(dot + 1)];
            var truthy = !(v === null || v === undefined || v === '' || v === 0 || v === false
                || (Array.isArray(v) && v.length === 0));
            el.hidden = !truthy;
        });

        // Inverse of data-state-show: visible when
        // the referenced state field is FALSY (null / undefined / '' / 0 /
        // false / empty array). Used by routes with the resolver's
        // `onMiss: 'render-empty'` config so the template can carry a
        // 'No data found' fallback alongside its happy-path content:
        //   <div data-state-show="product.name"> <!-- happy path --> </div>
        //   <div data-state-show-empty="product.name">Sorry, not found.</div>
        // Also generally useful for client-side stores anytime an "empty
        // state" UI needs to differ from a "loaded state" UI without
        // hand-written JS.
        document.querySelectorAll('[data-state-show-empty]').forEach(function (el) {
            var ref = el.getAttribute('data-state-show-empty') || '';
            var dot = ref.indexOf('.');
            if (dot === -1 || ref.slice(0, dot) !== storeId) return;
            var v = store.state[ref.slice(dot + 1)];
            var truthy = !(v === null || v === undefined || v === '' || v === 0 || v === false
                || (Array.isArray(v) && v.length === 0));
            el.hidden = truthy;
        });

        // Paged-navigator binding: [data-state-pagenav="storeId"] is a
        // <nav> whose numbered buttons are rendered (and re-rendered)
        // every time the bound store updates. Reads the configured
        // `totalPages` field to size itself, marks the current page
        // (`page` field) with aria-current. Hides itself when
        // totalPages is missing or <= 1.
        //
        // Click handling: a single delegated listener is attached the
        // FIRST time a navigator is rendered (tracked via a WeakSet
        // so we don't double-bind across re-renders). Buttons carry
        // data-page="N"; the listener reads it + dispatches
        // QS.setState(storeId, pageField, N) → QS.fetchState(storeId).
        document.querySelectorAll('[data-state-pagenav]').forEach(function (nav) {
            if (nav.getAttribute('data-state-pagenav') !== storeId) return;
            var pageField = nav.getAttribute('data-state-pagenav-page-field') || 'page';
            var totalField = nav.getAttribute('data-state-pagenav-totalpages-field') || 'totalPages';
            var win = parseInt(nav.getAttribute('data-state-pagenav-window') || '2', 10);
            if (!isFinite(win) || win < 0) win = 2;
            var includePrevNext = nav.getAttribute('data-state-pagenav-prev-next') === 'true';

            var totalPages = parseInt(store.state[totalField], 10);
            var current = parseInt(store.state[pageField], 10);
            if (!isFinite(current) || current < 1) current = 1;

            // No / one-page navigation — hide entirely.
            if (!isFinite(totalPages) || totalPages <= 1) {
                nav.hidden = true;
                return;
            }
            nav.hidden = false;

            // Compute the visible page set with smart ellipsis. Always
            // include first + last + current ± window; insert '...'
            // wherever there's a gap > 1.
            var pageSet = {};
            pageSet[1] = true;
            pageSet[totalPages] = true;
            for (var i = Math.max(1, current - win); i <= Math.min(totalPages, current + win); i++) {
                pageSet[i] = true;
            }
            var sorted = Object.keys(pageSet).map(function (n) { return parseInt(n, 10); }).sort(function (a, b) { return a - b; });
            var visible = []; // entries: number OR the string '...'
            for (var j = 0; j < sorted.length; j++) {
                if (j > 0) {
                    var gap = sorted[j] - sorted[j - 1];
                    // Gap of exactly 2 = one page missing; render that
                    // page literally (an ellipsis would take the same
                    // horizontal space without the affordance to click).
                    // Gap > 2 = multiple pages skipped → real ellipsis.
                    if (gap === 2) visible.push(sorted[j - 1] + 1);
                    else if (gap > 2) visible.push('...');
                }
                visible.push(sorted[j]);
            }

            // Rebuild children. createElement + textContent only — no
            // innerHTML, per CLAUDE.md HTML-in-JS hygiene.
            nav.textContent = '';
            if (includePrevNext) {
                var prev = document.createElement('button');
                prev.type = 'button';
                prev.className = 'paged-nav__btn paged-nav__btn--prev';
                prev.textContent = '‹';   // ‹
                prev.setAttribute('aria-label', 'Previous page');
                prev.setAttribute('data-page', String(Math.max(1, current - 1)));
                if (current <= 1) {
                    prev.disabled = true;
                    prev.setAttribute('aria-disabled', 'true');
                }
                nav.appendChild(prev);
            }
            visible.forEach(function (entry) {
                if (entry === '...') {
                    var gap = document.createElement('span');
                    gap.className = 'paged-nav__gap';
                    gap.textContent = '…';   // …
                    gap.setAttribute('aria-hidden', 'true');
                    nav.appendChild(gap);
                    return;
                }
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'paged-nav__btn';
                if (entry === current) {
                    btn.className += ' paged-nav__btn--current';
                    btn.setAttribute('aria-current', 'page');
                }
                btn.textContent = String(entry);
                btn.setAttribute('data-page', String(entry));
                btn.setAttribute('aria-label', 'Go to page ' + entry);
                nav.appendChild(btn);
            });
            if (includePrevNext) {
                var next = document.createElement('button');
                next.type = 'button';
                next.className = 'paged-nav__btn paged-nav__btn--next';
                next.textContent = '›';   // ›
                next.setAttribute('aria-label', 'Next page');
                next.setAttribute('data-page', String(Math.min(totalPages, current + 1)));
                if (current >= totalPages) {
                    next.disabled = true;
                    next.setAttribute('aria-disabled', 'true');
                }
                nav.appendChild(next);
            }

            // Attach the delegated click listener ONCE per nav element.
            // _pageNavBound is a WeakSet so removed navs don't pin entries.
            if (!_pageNavBound.has(nav)) {
                _pageNavBound.add(nav);
                nav.addEventListener('click', function (e) {
                    var target = e.target;
                    while (target && target !== nav && (!target.classList || !target.classList.contains('paged-nav__btn'))) {
                        target = target.parentNode;
                    }
                    if (!target || target === nav || target.disabled) return;
                    var pageStr = target.getAttribute('data-page');
                    var page = parseInt(pageStr, 10);
                    if (!isFinite(page) || page < 1) return;
                    // Same store-id captured at render time. Re-read attrs
                    // in case the user swapped the binding to a different
                    // store on the fly (unusual but harmless to support).
                    var sid = nav.getAttribute('data-state-pagenav');
                    var pf = nav.getAttribute('data-state-pagenav-page-field') || 'page';
                    if (typeof QS.setState === 'function') QS.setState(sid, pf, page);
                    if (typeof QS.fetchState === 'function') QS.fetchState(sid).catch(function () {});
                });
            }
        });
    }

    /**
     * Set a store field. `value` is a literal, or a "#id"/".class" selector
     * whose element value (or textContent) is read. Re-renders the store.
     */
    QS.setState = function (storeId, field, value) {
        var store = QS._stores[storeId];
        if (!store) { console.warn('[QS] setState: unknown store', storeId); return; }
        if (!store.def.fields || !(field in store.def.fields)) {
            console.warn('[QS] setState: unknown field "' + field + '" on store', storeId); return;
        }
        var v = value;
        if (typeof value === 'string' && (value.charAt(0) === '#' || value.charAt(0) === '.')) {
            var el = document.querySelector(value);
            v = el ? (el.value !== undefined && el.value !== null ? el.value : el.textContent) : '';
        }
        store.state[field] = v;
        // A user-driven setState (resetting page / search query / cursor)
        // signals intent to re-fetch — clear the exhausted flag so scroll
        // triggers re-arm. See QS.onScrollFetchState below.
        store._exhausted = false;
        _renderStore(storeId);
    };

    /** Read a store field, or the whole state object when `field` is omitted. */
    QS.getState = function (storeId, field) {
        var store = QS._stores[storeId];
        if (!store) return undefined;
        return field === undefined ? store.state : store.state[field];
    };

    /**
     * Fire a store's endpoint using its request/both fields, then apply the
     * response into its response/both fields (append where flagged) and
     * re-render. Reuses QS.fetch (auth, refresh-on-401, responseBindings).
     */
    QS.fetchState = function (storeId) {
        return _fetchState(storeId, false);
    };

    // `replaceSeed` is the page's own start alone (_initStores): the answer
    // then takes the place of what the server gave, an `append` list included.
    // A call written in a page has no way to it: it would empty the list.
    function _fetchState(storeId, replaceSeed) {
        var store = QS._stores[storeId];
        if (!store) { console.warn('[QS] fetchState: unknown store', storeId); return Promise.resolve(); }
        // Skip if a previous fetchState for this store is still in flight —
        // prevents overlapping fetches when a trigger fires faster than the
        // network (scroll bursts especially).
        if (store._inFlight) return Promise.resolve();
        store._inFlight = true;

        var fields = store.def.fields || {};
        var opts = [];
        // Capture pre-fetch values of `both`-direction fields so we can detect
        // a stalled cursor (response cursor === request cursor → no advance).
        var preCursor = {};
        for (var name in fields) {
            if (!Object.prototype.hasOwnProperty.call(fields, name)) continue;
            var dir = fields[name].dir;
            if (dir === 'request' || dir === 'both') {
                // A seed can already contain the next page's cursor. Refresh
                // the first page with its initial inputs, keeping the seed visible.
                var val = replaceSeed && dir === 'both'
                    ? _resolveInit(fields[name].init, fields[name].default)
                    : store.state[name];
                if (val !== undefined && val !== null && val !== '') {
                    opts.push(name + '=' + val);
                }
            }
            if (dir === 'both') preCursor[name] = val;
        }
        // The store renders its own DOM (data-state-value / data-state-list),
        // so suppress the endpoint's responseBindings for this call.
        opts.push('noBindings=1');

        return QS.fetch.apply(QS, [store.def.endpoint].concat(opts))
            .then(function (data) {
                // Apply response / both fields into the store's state.
                for (var n in fields) {
                    if (!Object.prototype.hasOwnProperty.call(fields, n)) continue;
                    var f = fields[n];
                    if ((f.dir === 'response' || f.dir === 'both') && f.from) {
                        var rv = getNestedValue(data, f.from);
                        if (f.append) {
                            var cur = !replaceSeed && Array.isArray(store.state[n]) ? store.state[n] : [];
                            store.state[n] = cur.concat(
                                Array.isArray(rv) ? rv : (rv === undefined || rv === null ? [] : [rv])
                            );
                        } else {
                            store.state[n] = rv;
                        }
                    }
                }
                // Exhausted heuristic — set true so scroll triggers stop firing.
                // Cleared by any QS.setState (user-driven re-query). One of:
                //   - explicit `hasMore: false` in the response (fast path),
                //   - any append-mode field returned 0 items,
                //   - any `both` cursor came back unchanged (no advance).
                if (data && data.hasMore === false) {
                    store._exhausted = true;
                } else {
                    var exhausted = false;
                    for (var n2 in fields) {
                        if (!Object.prototype.hasOwnProperty.call(fields, n2)) continue;
                        var f2 = fields[n2];
                        if (f2.append) {
                            var rv2 = getNestedValue(data, f2.from);
                            if (!Array.isArray(rv2) || rv2.length === 0) { exhausted = true; break; }
                        }
                        if (f2.dir === 'both' && preCursor[n2] === store.state[n2]) {
                            exhausted = true; break;
                        }
                    }
                    if (exhausted) store._exhausted = true;
                }
                _renderStore(storeId);
                store._inFlight = false;
                return data;
            }, function (err) {
                // Treat any fetch failure (4xx/5xx/network) as end-of-stream
                // so scroll triggers don't keep hammering a broken endpoint.
                store._exhausted = true;
                store._inFlight = false;
                throw err;
            });
    }

    // Per-store registration guard for QS.onScrollFetchState (idempotent).
    var _ssScrollRegistered = {};

    /**
     * Register (once per store) a debounced window-scroll listener that fires
     * QS.fetchState(storeId) when the viewport bottom is within `triggerPx`
     * of the page bottom — and STOPS firing once the store is marked
     * `_exhausted` (HTTP error, response items empty, or a `both` cursor that
     * didn't advance). Use as a page-event `onload` action for the
     * infinite-scroll pattern; pair with an `append:true` list field for the
     * classic "load more on scroll" UX:
     *   onload: {{call:onScrollFetchState:scrollingStore,200,100}}
     *           args = storeId, triggerPx (default 200), debounceMs (default 100).
     */
    QS.onScrollFetchState = function (storeId, triggerPx, debounceMs) {
        if (_ssScrollRegistered[storeId]) return;
        var store = QS._stores[storeId];
        if (!store) { console.warn('[QS] onScrollFetchState: unknown store', storeId); return; }

        var px = parseInt(triggerPx, 10);
        if (!isFinite(px) || px < 0) px = 200;
        var debounce = parseInt(debounceMs, 10);
        if (!isFinite(debounce) || debounce < 0) debounce = 100;

        var timer = null;
        var trigger = function () {
            if (store._inFlight || store._exhausted) return;
            var docHeight = document.documentElement.scrollHeight;
            var viewportEnd = window.scrollY + window.innerHeight;
            if (docHeight - viewportEnd > px) return;
            QS.fetchState(storeId).catch(function () { /* QS.fetch already surfaced */ });
        };
        var schedule = function () {
            if (timer) clearTimeout(timer);
            timer = setTimeout(trigger, debounce);
        };

        window.addEventListener('scroll', schedule, { passive: true });
        _ssScrollRegistered[storeId] = true;
        // Fire once after fetchOnLoad settles — handles the "list shorter than
        // viewport, can't scroll" case so the user still gets auto-load-more
        // until the page is scrollable (or exhausted).
        setTimeout(trigger, 200);
    };

    // Build live stores from the per-page definitions, seed initial values,
    // render scalars, and fire fetchOnLoad stores.
    //
    // A seed supplies fields from the store's own endpoint. Show any
    // values it has and fetch on load if a response field is missing.
    function _initStores() {
        var defs = window.QS_STATE_STORES || {};
        var hydrationAll = window.QS_RESOLVED || {};
        for (var storeId in defs) {
            if (!Object.prototype.hasOwnProperty.call(defs, storeId)) continue;
            var def = defs[storeId];
            var fields = def.fields || {};
            var state = {};
            var hydration = (hydrationAll && typeof hydrationAll === 'object' && hydrationAll[storeId])
                ? hydrationAll[storeId]
                : null;
            var complete = !!hydration;
            for (var name in fields) {
                if (!Object.prototype.hasOwnProperty.call(fields, name)) continue;
                var f = fields[name];
                if (hydration && Object.prototype.hasOwnProperty.call(hydration, name)) {
                    // Server-resolved value wins for this field — the
                    // server already extracted from response.<from> via the
                    // resolver's expose mapping, so we use it directly
                    // without consulting `default` or `init`.
                    state[name] = hydration[name];
                    continue;
                }
                if (f.dir === 'response' || f.dir === 'both') complete = false;
                if (f.dir === 'response') {
                    state[name] = ('default' in f) ? f.default : (f.append ? [] : null);
                } else {
                    state[name] = _resolveInit(f.init, f.default);
                }
            }
            QS._stores[storeId] = { def: def, state: state, _inFlight: false, _exhausted: false };
            _renderStore(storeId);
            // Skip fetchOnLoad when hydration covered this store. Any
            // subsequent QS.fetchState(storeId) (e.g. from a Load-More
            // button or a search input handler) fires upstream normally.
            if (def.fetchOnLoad && !complete) {
                _fetchState(storeId, !!hydration).catch(function () { /* QS.fetch already surfaced the error */ });
            }
        }
    }

    // Exposed so callers can (re)build stores after setting QS_STATE_STORES
    // dynamically (and for console testing before the admin UI exists).
    QS.initStores = _initStores;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', _initStores);
    } else {
        _initStores();
    }

    // Expose to window
    window.QS = QS;

})(window);
