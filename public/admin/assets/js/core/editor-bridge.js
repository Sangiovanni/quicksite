/**
 * EditorBridge — the one channel between the visual editor and the page its frame shows.
 *
 * The page loads the editor's part itself (pages/preview/preview-iframe-inject.js, answered under the project's address
 * as scripts/qs-editor.js) and the two exchange messages. No other script of the panel names the frame's window or its
 * document: a tool sends, asks or hears here.
 *
 *   send(type, data)            an order; dropped while no page is ready (hello says everything a page starts with)
 *   ask(type, data, ms = 1000)  a question: a Promise of its answer, rejected when none of the right shape comes in time, or
 *                               when the page goes before it answers (the error's `gone`)
 *   on(type, fn)                hears a type of the page's, once every check below has passed. What fn returns for one of
 *                               the page's questions, or its Promise's value, is the answer the page gets
 *   facts()                     what the page last said of itself (FACTS), empty lists before it has spoken
 *   live(slot, css)             a preview in the page: one <style> a slot (PREVIEW_SLOTS), removed by an empty text. It is
 *                               kept here and given to every page that starts, so a load never drops it
 *   go(address)                 the frame on another address, with no entry in the browser's history
 *   reload()                    the page loaded again where it stands, its scroll kept
 *   state()                     loading | ready | silent | nopass
 *   start(host)                 preview.js, once: the frame, and what the checks and a page's start ask the editor
 *
 * ONE SHAPE BOTH WAYS: { qs: 'editor', v: 1, epoch, type, id?, re?, data }. A question carries an id, its answer the same
 * number as re. The epoch says which page a message belongs to.
 *
 * A PAGE STARTS so: it says `ready` once it has loaded, or when asked (`ping`), with a token of its own and its facts; the
 * bridge gives it a new epoch in `hello`, with the tool in use, the lists its script needs, the mode to show and the
 * previews. A page already started is known by its token. No `ready` three seconds after a load: the frame shows something
 * that is no page of the editor (state `silent`).
 *
 * WHERE THE SITE HAS A HOST OF ITS OWN (host.pass: core/preview-pass.js), the browser reads its pages by a pass, and the frame
 * is sent nowhere before the browser holds one, the first time as every other. A page asked for without it is the host's own
 * refusal (surfaceB.php, qs_sb_no_pass()), which says `nopass` and never `ready`: a new pass is asked for once and the frame
 * loaded again; said again, the editor tells it in the frame's place (host.blocked). A page can say the word as well, so it is
 * never answered twice in half a minute, nor again before the person has done something in the panel.
 *
 * WHAT THE PANEL MAY BELIEVE. The page's script shares its document with the site's own: a message proves that the page said
 * it, nothing more. So every message passes these rules here, in one place, and a tool behind them keeps to the last:
 *   1. it comes from the frame's own window, at the site's origin, in the current epoch, and its type is in FROM_PAGE;
 *   2. each of its fields has the shape its row lists. One that has not drops the message whole, and a field no row lists
 *      never reaches a tool. A `text` shape is for showing, as text, and for nothing else;
 *   3. it speaks of a structure the frame shows, in a tool that hears its type: the page or the component the panel sent the
 *      frame to, and with a page its menu, its footer and its consent layer;
 *   4. it saves in two cases, the two gestures made in the page (`saves`: a text edited in place, an element moved), never
 *      more than SAVES_A_MINUTE; and a text takes the place of a text alone, by the server's word: its key is one of the
 *      site's words, or its node a raw text already (preview.js, which hears it, reads them first);
 *   5. on its word alone nothing else is written, no address and no markup is made, no window is sent or opened.
 *
 * TO ADD A TYPE: from the page, a row in FROM_PAGE (its fields, the tools that hear it, `question` when the page waits for
 * an answer), then on() in the tool; to the page, a row in the page's own list (HANDLERS in preview-iframe-inject.js) and,
 * when the panel asks, the answer's fields in ANSWERS. MAINTAINING.md names the two lists: they move together.
 */
window.EditorBridge = (function () {
    'use strict';

    const CHANNEL = 'editor';
    const VERSION = 1;
    const READY_WAIT_MS = 3000;
    const ANSWER_WAIT_MS = 1000;
    /** How many pages may start between two loads: an address left for another gives two, a page that never stops, no more. */
    const STARTS_A_LOAD = 5;
    /** How long a page's word that it holds no pass, once answered by a new one, is not answered so again. */
    const NO_PASS_AGAIN_MS = 30000;
    const SAVES_A_MINUTE = 30;
    const MINUTE_MS = 60000;
    /** A text whose edit ended as the person left the Text tool arrives a moment after the tool has changed. */
    const LATE_SAVE_MS = 1000;
    const PREVIEW_SLOTS = Object.freeze(['theme', 'source', 'rule']);

    // ---------------------------------------------------------------- shapes
    // A shape answers the value to keep, or WRONG.

    const WRONG = Symbol('wrong');

    /** For showing: cut to a length. */
    const text = (max) => (v) => (typeof v === 'string' ? v.slice(0, max) : WRONG);
    /** For keeping: never cut, so one too long is wrong. */
    const whole = (max) => (v) => (typeof v === 'string' && v.length <= max ? v : WRONG);
    const matching = (pattern) => (v) => (typeof v === 'string' && pattern.test(v) ? v : WRONG);
    const oneOf = (...words) => (v) => (words.includes(v) ? v : WRONG);
    const orNull = (shape) => (v) => (v === null ? null : shape(v));
    const flag = (v) => (typeof v === 'boolean' ? v : WRONG);
    const count = (v) => (Number.isInteger(v) && v >= 0 && v <= 100000 ? v : WRONG);

    const list = (shape, max) => (v) => {
        if (!Array.isArray(v) || v.length > max) return WRONG;
        const kept = v.map((entry) => shape(entry));
        return kept.includes(WRONG) ? WRONG : kept;
    };

    /** An object of the listed fields: each has its shape, and any other field stays behind. */
    const record = (fields) => (v) => {
        if (!v || typeof v !== 'object') return WRONG;
        const kept = {};
        for (const name of Object.keys(fields)) {
            const value = fields[name](v[name]);
            if (value === WRONG) return WRONG;
            kept[name] = value;
        }
        return kept;
    };

    /** An object whose names are the page's: both the names and the values have a shape. */
    const dictionary = (nameShape, valueShape, max) => (v) => {
        if (!v || typeof v !== 'object' || Array.isArray(v)) return WRONG;
        const entries = Object.entries(v);
        if (entries.length > max) return WRONG;
        const kept = Object.create(null);
        for (const [name, value] of entries) {
            const keptName = nameShape(name);
            const keptValue = valueShape(value);
            if (keptName === WRONG || keptValue === WRONG) return WRONG;
            kept[keptName] = keptValue;
        }
        return kept;
    };

    /** A node of a structure: its path in digits and dots, empty for the structure's own root. */
    const node = (v) => (typeof v === 'string' && v.length <= 64 && /^(?:\d+(?:\.\d+)*)?$/.test(v) ? v : WRONG);
    /** A class, an id or a name an author gave: nothing in it can end an attribute, a rule, a tag or a placeholder. */
    const name = matching(/^[^\s\p{Cc}"'`<>{}\\;&]{1,100}$/u);
    const tagName = matching(/^[a-z][a-z0-9-]{0,31}$/);
    const attributeName = matching(/^[^\s\p{Cc}"'<>/=]{1,100}$/u);
    const variableName = matching(/^--[^\s\p{Cc}"'`<>{}\\;&(),]{1,100}$/u);
    const key = matching(/^[^\p{Cc}]{1,200}$/u);
    const token = matching(/^[a-z0-9]{1,40}$/);
    const mode = oneOf('light', 'dark');
    /** A structure the editor knows: the menu, the footer, the consent layer's two, a page or a component of the Edit list. */
    const structure = (v) => (typeof v === 'string' && host.knowsStructure(v) ? v : WRONG);
    /** The tag of an element the site is made of: one of the engine's own list. */
    const elementTag = (v) => (host.tags.includes(v) ? v : WRONG);

    // ---------------------------------------------------------------- the types

    const FACTS = {
        title: text(300),
        menu: flag,
        footer: flag,
        // The consent layer's two parts: whether each shows, null for one the site has not
        consentBanner: orNull(flag),
        consentPopup: orNull(flag),
        bigTitle: flag,
        tags: list(tagName, 200),
        classes: list(name, 5000),
        // Those of <html> and <body>, which no node of a structure is
        rootClasses: list(name, 200),
        ids: list(name, 5000),
        dataAttributes: list(attributeName, 1000),
    };

    const PLACE = { hasParent: flag, hasPrevSibling: flag, hasNextSibling: flag, hasChildren: flag };

    const ELEMENT = {
        struct: structure,
        node: node,
        component: orNull(name),
        componentNode: orNull(node),
        isComponent: flag,
        inComponent: flag,
        kind: oneOf('text', 'component', 'element'),
        textOnly: flag,
        // null for a text alone, which the page carries in a <span> of the editor's
        tag: orNull(elementTag),
        // As written, to be shown; classList is what a tool may use
        classes: orNull(text(1000)),
        classList: list(name, 200),
        id: orNull(name),
        childCount: count,
        textContent: orNull(text(200)),
        textKeys: list(text(200), 1000),
        params: dictionary(attributeName, text(2000), 200),
        repeatLabel: orNull(text(200)),
        // How many entries its list has, with live data
        repeatCount: orNull(count),
        repeatAlias: orNull(name),
        holdsChildren: flag,
        inline: flag,
        empty: flag,
        // Whether what is added inside it, then beside it, lands in a form
        inForm: flag,
        besideInForm: flag,
        complex: orNull(name),
        complexId: orNull(name),
        table: orNull(record({ hasHead: flag, headerCols: count, bodyRows: count, cols: count })),
        ...PLACE,
    };

    const element = record(ELEMENT);
    const HISTORY = { undoCount: count, redoCount: count };

    /**
     * What the page may say. fields: each field's shape. tools: the tools that hear it, none listed for one every tool
     * hears. about: the structure it speaks of. question: the page waits for an answer. saves: rule 4; late: it may
     * arrive just after its tool was left.
     */
    const FROM_PAGE = {
        ready: { fields: { page: token, theme: orNull(mode), facts: record(FACTS) } },
        facts: { fields: FACTS },
        elementSelected: { tools: ['select', 'add', 'ai-tools'], about: (d) => d.struct, fields: ELEMENT },
        styleSelected: { tools: ['style'], about: (d) => d.element.struct, fields: { element } },
        interactionSelected: { tools: ['js'], about: (d) => d.element.struct, fields: { element } },
        textElementInfo: { tools: ['text'], about: (d) => d.element.struct, fields: { element } },
        repeatTextEditBlocked: { tools: ['text'], fields: {} },
        wordFor: { tools: ['text'], question: true, fields: { key } },
        textEdited: {
            tools: ['text'], late: true, question: true, saves: true, about: (d) => d.struct,
            // key: null for a raw text, which its node names
            fields: { struct: structure, node: node, key: orNull(key), word: whole(100000) },
        },
        elementMoved: {
            tools: ['drag'], question: true, saves: true, about: (d) => d.struct,
            fields: {
                struct: structure, source: node, target: node, position: oneOf('before', 'after', 'inside-end'),
                move: oneOf('drop', 'undo', 'redo'), repeatScopeChanged: flag,
            },
        },
        dragModeReady: { tools: ['drag'], fields: HISTORY },
        dragStackUpdate: { tools: ['drag'], fields: HISTORY },
        dragStarted: { tools: ['drag'], about: (d) => d.struct, fields: ELEMENT },
        dragElementSelected: { tools: ['drag'], about: (d) => d.struct, fields: ELEMENT },
        dragElementLocked: { tools: ['drag'], fields: { persistent: flag } },
        dragElementUnlocked: { tools: ['drag'], fields: PLACE },
        dragElementDeselected: { tools: ['drag'], fields: {} },
    };

    /** The fields of the answer to each of the panel's questions. */
    const ANSWERS = {
        hello: {},
        insertNode: { shown: flag },
        updateNode: { shown: flag },
        duplicateNode: { shown: flag },
        removeNode: { shown: flag, emptied: flag },
        showStruct: { found: flag },
        reloadStylesheet: { found: flag },
        describeNode: { element: orNull(element) },
        // null: the page cannot read the selector
        countMatches: { count: orNull(count) },
        variableValues: { values: dictionary(variableName, text(1000), 200) },
        previewState: { count: count },
    };

    const NO_FACTS = Object.freeze({
        title: '', menu: false, footer: false, consentBanner: null, consentPopup: null, bigTitle: false,
        tags: Object.freeze([]), classes: Object.freeze([]), rootClasses: Object.freeze([]), ids: Object.freeze([]),
        dataAttributes: Object.freeze([]),
    });

    // ---------------------------------------------------------------- state

    let host = null;            // what start() was given
    let siteOrigin = '';        // the site's origin, from the address the server gave the editor, never from a message
    let current = 'loading';
    let epoch = 0;
    let page = null;            // the token of the page last greeted
    let lastFacts = NO_FACTS;
    let address = '';           // where the frame was last sent
    let heard = false;          // a page has spoken since the last load
    let starts = 0;
    let readyTimer = null;
    let listening = false;      // the panel's scripts are all there, and the page is heard
    let sent = false;           // the frame has been sent to the site by a pass; before, it is blank
    let loading = false;        // it goes to `address` as soon as the browser holds one
    let noPassAt = 0;           // when a page's word that it holds none was last answered by a new one
    let lastId = 0;
    let saves = [];             // when each save of the last minute was let through
    let stoppedAt = -Infinity;  // when the saves were last stopped
    const waiting = new Map();  // the panel's questions with no answer yet
    const listeners = new Map();
    const previews = new Map(); // slot -> css, in the order the page holds them

    // ---------------------------------------------------------------- to the page

    function post(type, data, more) {
        const message = Object.assign({ qs: CHANNEL, v: VERSION, epoch: epoch, type: type, data: data === undefined ? {} : data }, more);
        host.frame.contentWindow.postMessage(message, siteOrigin);
    }

    /**
     * Runs fn at once; or, while a pass that has ended is being renewed, right after, in turn: a picture or a stylesheet the
     * page would load meanwhile would be refused.
     */
    function inPass(fn) {
        const renewal = host.pass && !host.pass.held() ? host.pass.underWay() : null;
        if (renewal) renewal.then(fn, fn);
        else fn();
    }

    function send(type, data) {
        if (current !== 'ready') return;
        const to = epoch;
        inPass(() => { if (current === 'ready' && epoch === to) post(type, data); });
    }

    function ask(type, data, ms = ANSWER_WAIT_MS) {
        if (current !== 'ready') return Promise.reject(new Error('[EditorBridge] no page to ask: ' + type));
        const id = ++lastId;
        return new Promise((resolve, reject) => {
            const asked = { type, resolve, reject, timer: null };
            waiting.set(id, asked);
            inPass(() => {
                if (waiting.get(id) !== asked) return; // the page has gone meanwhile
                asked.timer = setTimeout(() => {
                    waiting.delete(id);
                    reject(new Error('[EditorBridge] no answer: ' + type));
                }, ms);
                post(type, data, { id: id });
            });
        });
    }

    /** The questions put to a page that has gone: the error says so (`gone`), as the page after it needs no answer of theirs. */
    function dropWaiting() {
        for (const { type, reject, timer } of waiting.values()) {
            clearTimeout(timer);
            reject(Object.assign(new Error('[EditorBridge] the page has gone: ' + type), { gone: true }));
        }
        waiting.clear();
    }

    function live(slot, css) {
        if (!PREVIEW_SLOTS.includes(slot)) throw new Error('[EditorBridge] no such preview: ' + slot);
        if ((previews.get(slot) || '') === css) return;
        if (css === '') previews.delete(slot);
        else previews.set(slot, css);
        send('liveStyle', { slot: slot, css: css });
    }

    // ---------------------------------------------------------------- the frame

    function expectPage() {
        current = 'loading';
        starts = 0;
        clearTimeout(readyTimer);
        dropWaiting();
    }

    function go(to) {
        address = to;
        expectPage();
        load();
    }

    /**
     * The frame sent to its address: at once, or where the site has a host of its own, once the browser holds a pass to it.
     * An address given meanwhile takes the place of the one before.
     */
    function load() {
        const send = () => host.frame.contentWindow.location.replace(address);
        if (!host.pass) {
            send();
            return;
        }
        if (!listening || loading) return;
        loading = true;
        host.pass.ready().then(() => {
            loading = false;
            sent = true;
            current = 'loading';
            send();
        }, (e) => {
            loading = false;
            current = 'nopass';
            host.blocked(e.why, e.message);
        });
    }

    function reload() {
        // A page whose pass has ended cannot load itself again: the frame is sent to its address, by a new one
        if (current !== 'ready' || (host.pass && !host.pass.held())) {
            go(address);
            return;
        }
        post('reload');
        expectPage();
    }

    /** A document has loaded in the frame. A page of the editor's answers the ping, started already or not. */
    function onFrameLoad() {
        if (host.pass && !sent) return;
        heard = false;
        starts = 0;
        clearTimeout(readyTimer);
        readyTimer = setTimeout(() => {
            if (heard) return;
            current = 'silent';
            dropWaiting();
            tellSilence();
        }, READY_WAIT_MS);
        post('ping');
    }

    /** The frame shows no page of the editor's: it left for another address, or the site's own host has stopped answering. */
    function tellSilence() {
        if (!host.pass) {
            host.silent();
            return;
        }
        host.pass.answers().then((answers) => {
            if (current !== 'silent') return;
            if (answers) host.silent();
            else host.blocked('address');
        });
    }

    /** The site's host has refused the frame its page: said by its own page, at once and at each ping. */
    function onNoPass() {
        heard = true;
        clearTimeout(readyTimer);
        if (current === 'nopass') return;
        expectPage();
        current = 'nopass';
        host.pass.lost();
        const now = Date.now();
        if (noPassAt > 0 && (now - noPassAt < NO_PASS_AGAIN_MS || !host.pass.doneSince(noPassAt))) {
            host.blocked('browser');
            return;
        }
        noPassAt = now;
        host.waits();
        load();
    }

    function onReady(data) {
        heard = true;
        clearTimeout(readyTimer);
        if (data.page === page) {
            if (current === 'silent') current = 'ready';
            return;
        }
        if (++starts > STARTS_A_LOAD) return;
        dropWaiting();
        page = data.page;
        epoch += 1;
        current = 'ready';
        lastFacts = Object.freeze(data.facts);
        const hello = Object.assign({}, host.hello({ theme: data.theme }), { previews: Array.from(previews) });
        ask('hello', hello).then(host.shown, host.shown);
        host.started();
        tell('facts', lastFacts);
    }

    // ---------------------------------------------------------------- from the page

    function on(type, fn) {
        if (!Object.prototype.hasOwnProperty.call(FROM_PAGE, type)) throw new Error('[EditorBridge] no such type: ' + type);
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(fn);
    }

    /** Every listener of a type hears it; the first answer given is the page's. */
    function tell(type, data) {
        let answer;
        (listeners.get(type) || []).forEach((fn) => {
            try {
                const said = fn(data);
                if (answer === undefined) answer = said;
            } catch (e) {
                console.error('[EditorBridge] a listener of ' + type + ' failed:', e);
            }
        });
        return answer;
    }

    /** Rule 3: whether a type is heard in the tool in use, or in the one just left. */
    function toolHears(row) {
        if (!row.tools) return true;
        const { tool, leftTool, leftAt } = host.context();
        return row.tools.includes(tool)
            || (row.late === true && row.tools.includes(leftTool) && Date.now() - leftAt < LATE_SAVE_MS);
    }

    /**
     * Rule 3: whether the frame shows a structure: the page or the component it was sent to, and what comes with a page, its
     * menu, its footer and its consent layer. A component comes alone, and a menu or a footer edited stands in one page.
     */
    function frameShows(struct) {
        const { shown } = host.context();
        if (struct === shown) return true;
        return shown.startsWith('page-') && !struct.startsWith('page-') && !struct.startsWith('component-');
    }

    /** Rule 4's count. One save too many, and none is let through until the minute has passed over the first of them. */
    function maySave() {
        const now = Date.now();
        saves = saves.filter((at) => now - at < MINUTE_MS);
        if (saves.length < SAVES_A_MINUTE) {
            saves.push(now);
            return true;
        }
        if (now - stoppedAt >= MINUTE_MS) {
            stoppedAt = now;
            host.tooManySaves(SAVES_A_MINUTE);
        }
        return false;
    }

    /** Why a message whose type is known is not taken, or null, with the fields kept. */
    function judge(row, message) {
        const data = record(row.fields)(message.data);
        if (data === WRONG) return { refused: 'a field of another shape' };
        if (!toolHears(row)) return { refused: 'another tool is on' };
        if (row.about && !frameShows(row.about(data))) return { refused: 'a structure the frame does not show' };
        if (row.saves && !maySave()) return { refused: 'too many saves in a minute' };
        return { refused: null, data: data };
    }

    function onAnswer(message) {
        const asked = waiting.get(message.re);
        if (!asked) return;
        waiting.delete(message.re);
        clearTimeout(asked.timer);
        const data = record(ANSWERS[asked.type] || {})(message.data);
        if (data === WRONG) asked.reject(new Error('[EditorBridge] an answer of another shape: ' + asked.type));
        else asked.resolve(data);
    }

    function onMessage(event) {
        // Rule 1. The window is compared before anything of the message is read.
        if (event.source !== host.frame.contentWindow || event.origin !== siteOrigin) return;
        const message = event.data;
        if (!message || typeof message !== 'object' || message.qs !== CHANNEL || message.v !== VERSION) return;
        // Where a pass comes first, nothing is heard from a frame not sent yet, and the refusal of the site's own host, which is
        // no page of the editor's, is heard with no epoch
        if (host.pass && !sent) return;
        if (message.type === 'nopass') {
            if (host.pass) onNoPass();
            return;
        }
        if (message.type !== 'ready' && message.epoch !== epoch) return;
        if (message.type === 'answer') {
            onAnswer(message);
            return;
        }
        if (typeof message.type !== 'string' || !Object.prototype.hasOwnProperty.call(FROM_PAGE, message.type)) return;

        const row = FROM_PAGE[message.type];
        const { refused, data } = judge(row, message);
        const answer = (said) => {
            if (row.question && Number.isInteger(message.id)) {
                post('answer', said === undefined ? null : said, { re: message.id, epoch: message.epoch });
            }
        };
        if (refused) {
            console.warn('[EditorBridge] ' + message.type + ' not taken: ' + refused);
            answer(null);
            return;
        }
        if (message.type === 'ready') {
            onReady(data);
            return;
        }
        if (message.type === 'facts') lastFacts = Object.freeze(data);
        Promise.resolve(tell(message.type, data)).then(answer, () => answer(null));
    }

    /**
     * The frame and the site are known at once, so the editor may send the frame somewhere; the page is heard once the panel's
     * scripts are all there: what a page's start runs asks the API client, which a later script defines.
     *
     * host.frame          the editor's <iframe>
     * host.address        the site's own address, as the server gave it to the editor: its origin is the one believed
     * host.tags           the tags a site may be made of (TagRegistry, through PreviewConfig.tagInfo)
     * host.context()      { tool, shown: the page or the component the frame was sent to, leftTool, leftAt: the tool before, and
     *                     when it was left }
     * host.knowsStructure(struct)   whether the editor knows a structure by that name
     * host.hello({ theme })         what a page starts with; theme: the mode the page's own script chose, or null
     * host.started()      a page has been greeted: what the tool in use draws again
     * host.shown()        the page has taken its start (or did not say so in time): the loading veil may lift
     * host.silent()       what the frame loaded is no page of the editor
     * host.tooManySaves(limit)      rule 4 stopped the page's saves
     *
     * Where the site has a host of its own, and nowhere else:
     * host.pass           PreviewPass, started; null on one address
     * host.waits()        the bridge itself sends the frame to its address: the loading veil
     * host.blocked(why, message)    no page can be shown: why, as PreviewPass names it, or `browser`, when the browser holds back
     *                     the pass it was given; message: the server's sentence, or ''
     */
    function start(given) {
        host = given;
        siteOrigin = new URL(host.address, window.location.href).origin;
        // Where a pass comes first, the frame's own `src` would ask for the page without it: the address is beside it
        address = host.frame.src || host.frame.dataset.src;
        const listen = () => {
            window.addEventListener('message', onMessage);
            host.frame.addEventListener('load', onFrameLoad);
            listening = true;
            if (host.pass) {
                host.waits();
                load();
                return;
            }
            // The frame's page may have loaded, and spoken, before this: it is asked now, and once the panel itself has
            // loaded, which waits for its frames.
            post('ping');
            window.addEventListener('load', () => { if (!heard) onFrameLoad(); });
        };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', listen);
        else listen();
    }

    return {
        start, send, ask, on, live, go, reload,
        facts: () => lastFacts,
        state: () => current,
    };
})();
