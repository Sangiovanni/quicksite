/**
 * PreviewPass — what lets the browser read the edited project's pages where they have a host of their own (previewHosts.php).
 *
 * The panel's session is a cookie of the panel's host, which the project's never receives. So this page asks the panel for a
 * ticket, which serves once, and takes it to the project's host itself: the answer gives the browser a pass, a cookie of that
 * host, sent with everything a frame of this page asks there (previewPass.php). No address ever holds the ticket, and no script
 * of the project's pages sees it.
 *
 * Loaded only where the installation declares its hosts: on one address the session itself opens the pages, and there is no
 * window.PreviewPass.
 *
 *   start(given)    once: { project: its id, base: its address (PreviewConfig.previewBase), hasHost: whether its id can be a
 *                   host's name }
 *   held()          whether the browser holds a pass with time left, as far as this page knows
 *   ready()         a Promise: the browser holds one, a new one asked for first when it does not
 *   underWay()      the Promise of the one being asked for now, or null
 *   lost()          the project's host knows no pass of this browser's, whatever this page believed
 *   answers()       a Promise: whether the project's host answers as this installation does
 *   doneSince(at)   whether the person has done something in the panel's page since a moment
 *
 * A pass that cannot be had rejects with an Error whose `why` says what happened:
 *   id          the project's id can be no host's name: its pages are shown to nobody
 *   address     nothing answers at the project's host, or something else than this installation does
 *   signedOut   the panel's session has ended
 *   notYours    the project is not among the person's any more
 *   refused     the panel or the project's host gave none; `message` is the server's sentence, '' when it had none
 *
 * A PASS IS RENEWED AT HALF ITS TIME, FOR SOMEBODY WHO IS THERE: when they have done something since the last one was asked for,
 * else at the next thing they do. A renewal asks the panel who they are, which uses their session: by a timer alone, an editor
 * left open would never let it end. What they do is what this page itself sees: a key, a press, the pointer over it, the
 * window shown again. Nothing the page in the frame says counts, nor does the focus coming back to this window, which a page
 * in a frame can bring about by itself.
 */
window.PreviewPass = (function () {
    'use strict';

    /** How long the project's host may take to give the pass, then to answer the check that says why it did not. */
    const PASS_WAIT_MS = 10000;
    const CHECK_WAIT_MS = 5000;
    /** After a renewal that found no server, how long before what the person does asks again. */
    const AGAIN_MS = 15000;

    let site = null;        // what start() was given
    let ends = 0;           // when the pass the browser holds ends, 0 when it holds none
    let renewAt = 0;        // from when on it is renewed, 0 when nothing is to be
    let renewTimer = null;
    let asking = null;      // the pass being asked for
    let askedAt = 0;        // when one was last asked for
    let didAt = 0;          // when the person last did something here

    const held = () => Date.now() < ends;

    const failure = (why, message = '') => Object.assign(new Error(message), { why: why });

    /** The check every installation answers (init.php), which a project's host lets the panel's page read: it holds nothing. */
    async function answers() {
        try {
            const said = await fetch(new URL('qs_routes_check', site.base),
                { cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout(CHECK_WAIT_MS) });
            return said.status === 204 && said.headers.get('X-QuickSite-Routes') === '1';
        } catch (e) {
            return false;
        }
    }

    async function ticket() {
        let said;
        try {
            said = await window.QuickSiteAPI.postHelper('preview-ticket', {}, site.project);
        } catch (e) {
            throw failure('refused', window.QSPanelWords.t('common.request.network'));
        }
        if (said.status === 401) throw failure('signedOut');
        if (said.status === 403) throw failure('notYours');
        if (!said.ok) throw failure('refused', said.message);
        return said.data.ticket;
    }

    /** The ticket taken to the project's host, as plain text, for which a browser asks nothing first: when the pass ends. */
    async function pass(value) {
        const from = Date.now();
        let said;
        try {
            const answer = await fetch(site.base + '/?_qs_pass=1',
                { method: 'POST', credentials: 'include', body: value, signal: AbortSignal.timeout(PASS_WAIT_MS) });
            said = await answer.json();
        } catch (e) {
            throw failure(await answers() ? 'refused' : 'address');
        }
        if (said.ok !== true) throw failure('refused');
        ends = from + said.ends_in * 1000;
        renewAt = from + said.ends_in * 500;
        renewTimer = setTimeout(renewIfThere, renewAt - Date.now());
    }

    /** Asks for a pass, once at a time. */
    function take() {
        if (asking) return asking;
        askedAt = Date.now();
        clearTimeout(renewTimer);
        asking = (site.hasHost ? ticket().then(pass) : Promise.reject(failure('id'))).then(() => {
            asking = null;
        }, (e) => {
            asking = null;
            // One that is held goes on to its end. Where a server did not answer, the next is asked for a little later; what
            // was refused is asked for again when a page is.
            renewAt = held() && ['address', 'refused'].includes(e.why) ? Date.now() + AGAIN_MS : 0;
            throw e;
        });
        return asking;
    }

    /** A renewal nobody waits for: what it could not get is said when a page is asked for. */
    function renew() {
        take().catch(() => {});
    }

    function renewIfThere() {
        if (didAt > askedAt) renew();
    }

    function did(event) {
        if (!event.isTrusted) return;
        didAt = Date.now();
        if (renewAt > 0 && didAt >= renewAt && !asking) renew();
    }

    function start(given) {
        site = given;
        ['keydown', 'pointerdown', 'pointermove'].forEach((type) => window.addEventListener(type, did, { capture: true, passive: true }));
        document.addEventListener('visibilitychange', (event) => { if (!document.hidden) did(event); });
    }

    return {
        start, held, answers,
        ready: () => (held() ? Promise.resolve() : take()),
        underWay: () => asking,
        lost: () => { ends = 0; renewAt = 0; clearTimeout(renewTimer); },
        doneSince: (at) => didAt > at,
    };
})();
