/**
 * PreviewAgentBand — the band that says an assistant is working on the site being edited (preview/agent-band.php).
 *
 * It asks the panel's endpoint which agents changed this project in the last minutes, and how long ago the last change was
 * (the arm `agents-working` of public/admin/api/index.php), and it says two things:
 *   who is at work    each agent the server answers, for the seconds it says it is still to be named: this script holds no
 *                     figure of its own, and nobody stays named when no answer comes any more
 *   an older page     the frame was sent to its page before the last change: a button loads it again, the way the toolbar's
 *                     Reload does. It stays until a page is loaded, also once nobody works any more: the page is still older.
 * It holds no tool back, veils nothing and sends the page no message.
 *
 *   start({ load })   once, by preview.js: `load` loads the page again
 *   pageSent()        by preview.js, each time it sends the frame to a page or loads it again
 *
 * WHETHER THE PAGE IS OLDER. The server's times are whole seconds, so "how long ago" alone cannot tell the change this page
 * already holds from another one in the same second. Each change has a mark: one read before the page was sent is in it. Any
 * other counts when it is younger than the page, one second given. So a change is never offered twice, and one that fell in
 * the second before the page was sent may be offered for nothing.
 *
 * IT ASKS FOR SOMEBODY WHO IS THERE: every EVERY_MS while the tab is shown, at once when it comes back, and not at all past
 * THERE_MS with nothing done in this page. The panel's sign-in counts this request as any other, so by a timer alone an
 * editor left open would never let its session end. What counts as done is what core/preview-pass.js counts, for the same
 * reason, and one thing more: a command this page sent, which has used the session itself. A press inside the page of the
 * site reaches no script of the panel, and a text saved there is a command.
 *
 * AN ANSWER REFUSED, LOST OR OF ANOTHER SHAPE changes nothing and says nothing: the next one is asked for as ever.
 */
window.PreviewAgentBand = (function () {
    'use strict';

    const EVERY_MS = 15000;
    const THERE_MS = 600000;
    /** What has just been drawn under a pointer that was going elsewhere: for this long the button does nothing. */
    const SETTLE_MS = 1000;
    /** How many agents are named; the others are counted. */
    const NAMED = 2;

    let working = [];       // who is at work, each `until` a moment of performance.now()
    let ending = null;      // the timer of whoever ends first
    let older = false;      // the page shown was sent before the last change
    let mark = null;        // the last change's, as last read
    let heldMark = null;    // the last change's when the page was sent: that one is in it
    let sends = 0;          // how many times the frame was sent to a page
    let sentAt = null;      // when it last was, by both clocks
    let didAt = 0;
    let timer = null;
    let asking = false;
    let settling = null;
    let written = '';       // of whom the band speaks now, to write only what changes

    const byId = (id) => document.getElementById('preview-agent-band' + id);

    // ---------------------------------------------------------------- the page and the last change

    /** A computer that sleeps may stop the one clock, and somebody may set the other: the longer time is the safe one. */
    const clocks = () => ({ steady: performance.now(), wall: Date.now() });
    const secondsSince = (at) => {
        const now = clocks();
        return Math.max(now.steady - at.steady, now.wall - at.wall) / 1000;
    };

    function pageSent() {
        sends += 1;
        sentAt = clocks();
        heldMark = mark;
        older = false;
        draw();
    }

    /** The first page's moment: the frame is in this page's own markup, so it is sent no earlier than this page arrives. */
    function firstPageAt() {
        const [arrival] = performance.getEntriesByType('navigation');
        const steady = arrival ? arrival.responseStart : 0;
        return { steady: steady, wall: performance.timeOrigin + steady };
    }

    // ---------------------------------------------------------------- the question

    const isWorker = (a) => a !== null && typeof a === 'object' && typeof a.name === 'string'
        && (a.person === null || typeof a.person === 'string') && typeof a.yours === 'boolean' && Number.isFinite(a.left);
    const isChange = (c) => c === null || (typeof c === 'object' && Number.isFinite(c.ago) && typeof c.mark === 'string');
    const isAnswer = (data) => data !== null && typeof data === 'object' && Array.isArray(data.working)
        && data.working.every(isWorker) && isChange(data.changed);

    const who = (agent) => JSON.stringify([agent.name, agent.person, agent.yours]);

    /**
     * Whoever is named already keeps their place, and the others come after, the last to have changed something first: two
     * agents that work by turns would else change places, and be told to a screen reader again, at each answer.
     */
    function inPlace(agents) {
        const before = working.map(who);
        const place = (agent) => (before.includes(who(agent)) ? before.indexOf(who(agent)) : before.length);
        return agents.sort((a, b) => place(a) - place(b));
    }

    function take(data) {
        const now = performance.now();
        working = inPlace(data.working.map((agent) => ({ ...agent, until: now + agent.left * 1000 })));
        if (data.changed !== null) {
            mark = data.changed.mark;
            if (mark !== heldMark && data.changed.ago < secondsSince(sentAt) + 1) older = true;
        }
        dropEnded();
    }

    function dropEnded() {
        clearTimeout(ending);
        const now = performance.now();
        working = working.filter((agent) => agent.until > now);
        if (working.length > 0) ending = setTimeout(dropEnded, Math.min(...working.map((agent) => agent.until)) - now);
        draw();
    }

    const isThere = () => performance.now() - didAt < THERE_MS;

    async function ask() {
        clearTimeout(timer);
        timer = null;
        if (asking || document.hidden || !isThere()) return;
        asking = true;
        const page = sends;
        const data = await window.QuickSiteAPI.fetchHelper('agents-working').catch(() => null);
        asking = false;
        if (page !== sends) {
            // The frame went to a page meanwhile: this answer may speak of a change that page holds already
            ask();
            return;
        }
        if (isAnswer(data)) take(data);
        if (!document.hidden) timer = setTimeout(ask, EVERY_MS);
    }

    /** The person has done something here: when the questions had stopped for want of it, one is asked at once. */
    function isHere() {
        didAt = performance.now();
        if (timer === null && !asking) ask();
    }

    function did(event) {
        if (event.isTrusted) isHere();
    }

    // ---------------------------------------------------------------- the band

    // A name is somebody else's text, which may turn the direction of reading: it turns nothing but itself, as an element
    // and in a title, where the signs that turn it are taken out and the name stands between those that hold it apart.
    const strong = (text) => QSDom.el('strong', { text: text, dir: 'auto' });
    const apart = (text) => '\u2068' + text.replace(/[\u202A-\u202E\u2066-\u2069]/g, '') + '\u2069';

    /** What is said of one agent, in parts; `name` gives each name its form. */
    function sentence(agent, name) {
        if (agent.yours) return QSPanelWords.parts('preview.agentBand.yours', { name: name(agent.name) });
        if (agent.person === null) return QSPanelWords.parts('preview.agentBand.gone', { name: name(agent.name) });
        return QSPanelWords.parts('preview.agentBand.other', { name: name(agent.name), person: name(agent.person) });
    }

    function whoWorks() {
        if (working.length === 0) return [];
        if (working.length === 1) return sentence(working[0], strong);
        const names = { first: strong(working[0].name), second: strong(working[1].name) };
        if (working.length === NAMED) return QSPanelWords.parts('preview.agentBand.two', names);
        return QSPanelWords.parts('preview.agentBand.several',
            { ...names, more: QSPanelWords.count('preview.agentBand.more', working.length - NAMED) });
    }

    /** Each piece in a box of its own: in the row the names alone give way, and are read whole in the title. */
    function writeWho() {
        const text = byId('-who');
        text.replaceChildren(...whoWorks().map((part) => (typeof part === 'string' ? QSDom.el('span', { text: part }) : part)));
        text.title = working.map((agent) => sentence(agent, apart).join('')).join('\n');
        byId('-dot').hidden = working.length === 0;
    }

    function writeChanged() {
        const text = older ? QSPanelWords.t(working.length > 0 ? 'preview.agentBand.changed' : 'preview.agentBand.changedAfter') : '';
        const changed = byId('-changed');
        if (changed.textContent !== text) changed.textContent = text;
        const button = byId('-load');
        if (button.hidden === !older) return;
        if (!older && document.activeElement === button) {
            document.getElementById('preview-element-info-toggle').focus({ preventScroll: true });
        }
        button.hidden = !older;
        clearTimeout(settling);
        button.setAttribute('aria-disabled', 'true');
        settling = setTimeout(() => button.removeAttribute('aria-disabled'), SETTLE_MS);
    }

    function draw() {
        const now = working.map(who).join();
        if (now !== written) {
            written = now;
            writeWho();
        }
        writeChanged();
        byId('').classList.toggle('agent-band--shown', older || working.length > 0);
    }

    // ---------------------------------------------------------------- start

    function begin() {
        didAt = performance.now();
        ['keydown', 'pointerdown', 'pointermove'].forEach((type) => window.addEventListener(type, did, { capture: true, passive: true }));
        document.addEventListener('visibilitychange', (event) => {
            if (!document.hidden) {
                did(event);
                return;
            }
            clearTimeout(timer);
            timer = null;
        });
        window.addEventListener('quicksite:command-answered', isHere);
        ask();
    }

    function start(given) {
        if (sentAt === null) sentAt = firstPageAt();
        byId('-load').addEventListener('click', (event) => {
            if (event.currentTarget.getAttribute('aria-disabled') !== 'true') given.load();
        });
        // The API client is a later script of the page
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', begin);
        else begin();
    }

    return { start, pageSent };
})();
