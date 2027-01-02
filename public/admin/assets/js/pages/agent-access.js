/**
 * Agent access: the person's agents, the form that connects one, the dialog of its three moments, and their defaults.
 *
 * Everything drawn comes from one answer of the account door, the list (docs/COMMAND_API.md, Connecting an agent): the page
 * comes with it (QS_AGENT_ACCESS.list), and each operation answers it again. What each agent has spent is the engine's own
 * count, which the list does not hold: the page comes with it too, and asks it again when a list is drawn (agents-spent).
 *
 * THE THREE MOMENTS, in one dialog: the text to give, with a connection code in it; the number to compare, once a program has
 * asked with that code; connected, once it came back for its token. The door is asked again every few seconds only while that
 * dialog waits, and a few times more once connected, when a second asker would come: closed, over, or in a hidden tab, nothing
 * is asked.
 *
 * ⚠ NO TOKEN PASSES HERE, and the connection code is held by the open dialog alone (connection.code), until a program has asked
 * with it or the dialog closes. It goes in no storage, no attribute, no message.
 *
 * ⚠ THE PERSON'S EYE DECIDES: a click confirms the number that was on the screen, since it is sent with it, and the door
 * confirms no other. So Confirm never takes the focus by itself. And things keep their places: what ends an agent has one, on a
 * row and in the dialog, and Confirm has one of its own in each (_renderPlace()); a row stays where it is among the others while
 * the page is open (place()), and when one above it grows, what is under the pointer stays there on the screen (keepStill()).
 * A row goes only when its agent does (Remove), and then the others close up, but not while a request waits (drawList()).
 * What is drawn again waits a second all the same (settle()), and no button hears the second click of a double one (guard()).
 * Confirm's second begins when its number is in sight, and a warning that stands over it, drawn for the first time, drawn again or
 * shown again (holdConfirm()). Whichever window is in front: a person who compared it beside their assistant's window confirms by
 * the very click that brings this one back. A click that Confirm holds is never silent: the page says so beside it (sayHeld()).
 *
 * THE FORM asks for a name and the projects; the rest is folded, its values said on the fold's line (sayNow()). It says of a role,
 * and of how many projects an agent may have, only what the list told: `allows.ranks`, `allows.reads_only` and `allows.projects`,
 * each of which an implementation may leave out (rankOf(), onlyReads(), projectsMost()). A BACKUP of each project
 * chosen is offered above the text, in the first moment alone; it holds nothing back, and moves no button of the dialog's foot.
 *
 * What an agent, its program or another person wrote (a name, an address, what a program says it is) is drawn as text.
 * Times are counted from the door's clock (`now`), never from the browser's.
 */
(function () {
    'use strict';

    const CFG = window.QS_AGENT_ACCESS || {};
    const el = window.QSDom.el;
    const clearNode = window.QSDom.clear;

    /** How often the door is asked while the dialog waits, in milliseconds. */
    const ASK_EVERY_MS = 3000;
    /** How many times more it is asked once the agent is connected. */
    const ASK_AFTER = 4;
    /** How long what has just been drawn waits before it can be pressed, in milliseconds. */
    const SETTLE_MS = 1000;
    /** Two taps closer than this, in milliseconds, are one series: a finger's are not counted by the browser as a mouse's clicks are. */
    const SERIES_MS = 500;
    /** How often it is looked whether what is to be read before a Confirm can be, in milliseconds (holdConfirm()). */
    const LOOK_EVERY_MS = 50;
    /** The longest name the contract lets an agent have, in characters. */
    const NAME_MOST = 64;
    /** How many of the agents that have ended are drawn before the button that draws the others. */
    const ENDED_FIRST = 5;
    /** The members of the list (listAgentTokens): what is kept of an answer that holds a connection code beside them. */
    const LIST_MEMBERS = ['now', 'agents', 'count', 'defaults', 'allows'];
    /** The states of an agent somebody still waits for. */
    const WAITS = ['waiting', 'asked', 'confirmed'];

    /** The agents that the door said are gone, by id: an id is never given again, so an answer that comes late brings none of them back. */
    const gone = {};
    let list = CFG.list ? keptOf(CFG.list) : null;
    let spent = CFG.spent || {};
    /** The door's clock less the browser's, in milliseconds, as of the last list. */
    let clockGap = list ? list.now * 1000 - Date.now() : 0;
    let lastAskedAt = Date.now();
    let allEndedShown = false;
    /** A number typed in a row and not saved yet, by the agent's id: drawing the list again keeps it. */
    const typedChanges = {};
    /** The open dialog, or null: the agent's id and name, the code while it is shown, what is drawn, its timers. */
    let connection = null;
    /** How long a click waits for the door's answer, at most, in milliseconds. */
    const ANSWER_MS = 5000;
    /** Whose button waits for the door, by the agent's id: no other row does, and a refusal never. */
    const acting = {};
    /** The agents whose request became another one while it was on the page, by id: said until the person has answered. */
    const changedRequests = {};
    /** The rows' order, by their agents' ids: those that asked when the page was opened, and all the others. */
    const places = { asks: null, others: [] };
    /** Those that had ended when they first came and are there still, by id, in their order: past the first ones (ENDED_FIRST) they stand behind the button that draws them. */
    let cameEnded = [];
    /** The rows whose agent is gone and whose place stays empty, by its id: how high each was (drawList()). */
    const emptied = {};
    /** The agents whose row had a Remove since the page was opened, by id: its place stays empty once they ask (_renderAskedRow()). */
    const removable = {};
    /** Whether a row went while the page was open: a key then waits for more on a Confirm (guard()). */
    let rowWent = false;
    /** How high the row of each agent was while it had not ended, by id: ended, it stays so, and none of those below moves. */
    const heights = {};
    /** Where the pointer was last seen in the window, or null. */
    let pointer = null;
    /** The projects ticked in the form, by id, whether or not its search shows them. */
    const ticked = new Set();
    /** Whether the list has said how many are connected: it then says it when none is any more, in the same place. */
    let counted = false;
    /** The Confirm that says it held a click, by whose request it confirms and its number (data-confirms); or ''. */
    let heldAt = '';

    // ============================================================
    // What has just been drawn can't be pressed yet
    // ============================================================

    /**
     * The buttons of a part of the page drawn again under a pointer that may be on them already: for a second none of them
     * does anything, and each says so (aria-disabled, which keeps the focus where it is). ⚠ It is a second and no more: a later
     * click acts on what is there then, which is why rows and buttons keep their places. **Refuse never waits**
     * (data-at-once): nothing that comes, however often, keeps a person from refusing. Nor does Copy, which answers nothing.
     * Confirm waits for more than that (holdConfirm()), and never for less.
     */
    function settle(host) {
        window.clearTimeout(host._settling);
        host.dataset.settling = '';
        host.querySelectorAll('button:not([data-at-once])').forEach(function (button) { button.setAttribute('aria-disabled', 'true'); });
        host._settling = window.setTimeout(function () {
            delete host.dataset.settling;
            host.querySelectorAll('button').forEach(function (button) { if (!button.closest('[data-settling]')) button.removeAttribute('aria-disabled'); });
        }, SETTLE_MS);
        host.querySelectorAll('[data-confirms]').forEach(holdConfirm);
    }

    /** What is to be read before a Confirm is pressed, in the page's order: the warning of a second request, and the number. */
    function toRead(confirm) {
        return Array.from(confirm.closest('.agent-row, .agent-dialog').querySelectorAll('[data-to-read]'));
    }

    /** From where to where such a part can be seen: in the dialog's body, or in the window under the panel's header. */
    function sightOf(confirm) {
        const dialog = confirm.closest('.agent-dialog');
        const window_ = document.documentElement.clientHeight;
        if (!dialog) return { top: document.querySelector('.admin-header').getBoundingClientRect().bottom, bottom: window_ };
        const box = dialog.getBoundingClientRect();
        const body = dialog.querySelector('.admin-modal__body').getBoundingClientRect();
        return { top: Math.max(0, box.top, body.top), bottom: Math.min(window_, box.bottom, body.bottom) };
    }

    /** Where the words of a part are: its box may be as wide as the page. */
    function wordsAt(part) {
        const words = document.createRange();
        words.selectNodeContents(part);
        return words.getBoundingClientRect();
    }

    /**
     * Whether a part can be read where it is now: in a page that is shown; in sight, all of it, or its end where there is no room
     * for all, which says what to do; and nothing over it, neither a notice nor a question that stands over the page.
     */
    function isRead(part, sight) {
        if (document.hidden) return false;
        const at = wordsAt(part);
        const top = Math.max(at.top, sight.top);
        const bottom = Math.min(at.bottom, sight.bottom);
        const room = sight.bottom - sight.top;
        if (bottom <= top || bottom - top < 0.9 * Math.min(at.height, room) || (at.height > room && at.bottom > sight.bottom + 1)) return false;
        return [0.1, 0.5, 0.9].every(function (share) {
            const on = document.elementFromPoint(at.left + share * at.width, (top + bottom) / 2);
            return !!on && (part.contains(on) || on.contains(part));
        });
    }

    /**
     * One Confirm waits until its number, and the warning when there is one, have each been there to be read for a second
     * (isRead()), one after the other where the screen is too small for both. It is looked many times in that second, from the
     * first frame the browser draws, and a look that comes late counts for little: what was written in a hidden tab, or while
     * the page was busy, was not seen. So nothing holds a Confirm once somebody looks.
     */
    function holdConfirm(confirm) {
        const place = confirm.parentNode;
        const unread = new Set(toRead(confirm));
        const seenFor = new Map();
        let lookedAt = performance.now();
        window.cancelAnimationFrame(place._frame);
        window.clearInterval(place._looks);
        place.dataset.settling = '';
        place._unread = unread;
        confirm.setAttribute('aria-disabled', 'true');
        const look = function () {
            const sight = sightOf(confirm);
            const more = Math.min(performance.now() - lookedAt, 2 * LOOK_EVERY_MS);
            lookedAt = performance.now();
            unread.forEach(function (part) {
                if (!isRead(part, sight)) seenFor.delete(part);
                else seenFor.set(part, seenFor.has(part) ? seenFor.get(part) + more : 0);
                if (seenFor.get(part) >= SETTLE_MS) unread.delete(part);
            });
            if (unread.size && confirm.isConnected) return;
            window.clearInterval(place._looks);
            delete place.dataset.settling;
            if (confirm.closest('[data-settling]')) return;
            confirm.removeAttribute('aria-disabled');
            confirm.removeAttribute('aria-label');
            confirm._freeAt = performance.now();
        };
        place._frame = window.requestAnimationFrame(function () {
            look();
            place._looks = window.setInterval(look, LOOK_EVERY_MS);
        });
    }

    /**
     * Bring in sight what is still to be read before this Confirm: all of it where there is room, else the first part that is
     * not read yet, or its end when it has no room for itself. In the dialog no button moves, but on a screen too low for it.
     */
    function showUnread(confirm) {
        const parts = toRead(confirm);
        const next = parts.find(function (part) { return confirm.parentNode._unread.has(part); });
        if (!next) return;
        const dialog = confirm.closest('.agent-dialog');
        const body = dialog ? dialog.querySelector('.admin-modal__body') : document.scrollingElement;
        if (dialog) body.scrollIntoView({ block: 'nearest' });
        const sight = sightOf(confirm);
        const room = sight.bottom - sight.top;
        const first = wordsAt(parts[0]);
        const last = wordsAt(parts[parts.length - 1]);
        const at = last.bottom - first.top <= room ? { top: first.top, bottom: last.bottom } : wordsAt(next);
        const by = at.bottom > sight.bottom || at.bottom - at.top > room ? at.bottom - sight.bottom : Math.min(0, at.top - sight.top);
        body.scrollTop += by > 0 ? Math.ceil(by) : Math.floor(by);
    }

    /** The page opens, or was hidden: Confirm waits again, and it alone, since it is where a number has to be compared. In the list and in the dialog. */
    function holdConfirms() {
        sayHeld('');
        document.querySelectorAll('[data-confirms]').forEach(holdConfirm);
    }

    /** The agent a button is for: in the dialog its own, in the list the one its focus key names; '' for any other button. */
    function agentOf(button) {
        const key = (button.getAttribute('data-focus-key') || '').split(':');
        return key[0] === 'dialog' ? (connection ? connection.id : '') : key[1] || '';
    }

    /**
     * Say beside a Confirm that it held a click, or beside none (''): nothing else would tell its person that it did nothing.
     * Said once, for that number alone: it stays, the page drawn again or not, until a button hears a click, the number is another
     * one or the page is hidden.
     * @param {string} asked whose request and its number, as the Confirm holds them (data-confirms)
     */
    function sayHeld(asked) {
        heldAt = asked;
        document.querySelectorAll('[data-held]').forEach(function (line) {
            const words = line.dataset.held === asked ? line.previousSibling.textContent : '';
            if (line.textContent !== words) line.textContent = words;
        });
    }

    /**
     * Before any button of the page or of its dialogs hears a click (a key's too), the ones that come too soon stop here. The clicks of a double
     * one are a series, which the browser counts: once a button has heard one, none hears the others, wherever they fall (the
     * dialog or the question that has just opened under the pointer). Where none has yet, a later one is heard, so that somebody
     * who presses Refuse or Disconnect again and again is heard once. By Confirm, only in a series that began on it, as it was
     * drawn then, with no other window between; and never for a press that began while it waited. Once a row went, a key is heard
     * by a Confirm that has had the focus for a second: Enter, Tab, Enter is how rows are removed one after another. A key held down presses nothing.
     * What Confirm holds, it says (sayHeld()), but while the door is being asked: the answer says what became of it.
     */
    function guard() {
        let heard = false;
        /** The focus key of the button a series began on: Confirm's holds all it was drawn with. */
        let began = null;
        let clickedAt = 0;
        /** The press a click comes from, when it was made, however late the page hears it, and by what; or null: an assistive tool clicks without one. */
        let pressed = null;
        let focusedAt = 0;
        document.addEventListener('focusin', function (e) { focusedAt = e.timeStamp; }, true);
        document.addEventListener('keydown', function (e) {
            if (!e.repeat) pressed = { at: e.timeStamp, by: 'key' };
            else if (e.key === 'Enter' || (e.key === ' ' && e.target.closest('button'))) e.preventDefault();
        }, true);
        // A press that is over and was no click is no part of the next one. A finger's click comes a moment after it.
        ['keyup', 'pointerup', 'pointercancel'].forEach(function (type) {
            document.addEventListener(type, function () {
                const over = pressed;
                window.setTimeout(function () { if (pressed === over) pressed = null; }, SERIES_MS);
            }, { capture: true, passive: true });
        });
        document.addEventListener('click', function (e) {
            const button = e.target.closest('main button, main a, .admin-modal-overlay button');
            const key = button && button.getAttribute('data-focus-key');
            const press = pressed;
            const since = e.timeStamp - clickedAt;
            pressed = null;
            clickedAt = e.timeStamp;
            if (e.detail <= 1) heard = false;
            if (e.detail <= 1 && !(press && /touch|pen/.test(press.by) && since < SERIES_MS)) began = key;
            if (!button) return;
            const confirms = button.dataset.confirms !== undefined;
            const asks = acting[agentOf(button)];
            const waits = button.dataset.atOnce === undefined && (asks || button.closest('[data-settling]'));
            const tooSoon = rowWent && !!press && press.by === 'key' && press.at - focusedAt < SETTLE_MS;
            const notYet = confirms && (began !== key || (press && press.at < button._freeAt) || tooSoon);
            if (waits || notYet || (e.detail > 1 && heard)) {
                e.preventDefault();
                e.stopImmediatePropagation();
                if (confirms && !asks) {
                    sayHeld(button.dataset.confirms);
                    showUnread(button);
                }
                return;
            }
            heard = true;
            sayHeld('');
        }, true);
        ['pointermove', 'pointerdown'].forEach(function (type) {
            document.addEventListener(type, function (e) {
                pointer = { x: e.clientX, y: e.clientY };
                if (type === 'pointerdown') pressed = { at: e.timeStamp, by: e.pointerType };
            }, { capture: true, passive: true });
        });
        // The end of a press, and the next clicks of a series, then come to another window.
        window.addEventListener('blur', function () {
            pressed = null;
            began = null;
        });
        // Another tab, a window put away or covered whole: what was read before is read again, from the moment the page is shown.
        const hide = function () {
            holdConfirms();
            began = null;
        };
        document.addEventListener('visibilitychange', function () { if (document.hidden) hide(); });
        window.addEventListener('pageshow', function (e) { if (e.persisted) hide(); });
    }

    // ============================================================
    // The door, the list and the counts
    // ============================================================

    /** One operation of the account door: a promise of {ok, status, data}, never a rejection. */
    function door(name, fields) {
        return window.QuickSiteAPI.accountDoor(name, fields);
    }

    /**
     * The answer to a click, or after a few seconds a refusal that says there is none: nothing of the page stays off for an
     * answer that doesn't come. One that comes after all is not drawn, since a newer one may have been: the list is asked for.
     * @param {Promise<Object>} asked what the door was asked
     */
    function answered(asked) {
        return new Promise(function (done) {
            let over = false;
            const timer = window.setTimeout(function () {
                over = true;
                done({ ok: false, status: 0, data: { message: QSPanelWords.t('agentAccess.noAnswer') } });
            }, ANSWER_MS);
            asked.then(function (res) {
                window.clearTimeout(timer);
                done(res);
                if (!over) return;
                if (connection) askLater(true);
                else askOnce();
            });
        });
    }

    /** The sentence for a refusal of the door. */
    function says(res) {
        const answer = (res && res.data) || {};
        if (answer.code === 'account.agents_full' && answer.data && answer.data.max) {
            return QSPanelWords.count('agentAccess.full', answer.data.max);
        }
        return window.QuickSiteAPI.doorSays(res);
    }

    function toast(message, type) {
        QuickSiteUtils.showToast(message, type || 'info');
    }

    /** The time it is, in seconds since 1970, by the door's clock. */
    function now() {
        return Math.floor((Date.now() + clockGap) / 1000);
    }

    /** Whether an answer holds the list. */
    function holdsList(res) {
        const data = res && res.data && res.data.data;
        return !!data && Array.isArray(data.agents) && typeof data.now === 'number';
    }

    /** The list's own members, each agent's name cut to the longest the contract allows: another implementation's answer is not checked before it comes here. */
    function keptOf(data) {
        const kept = {};
        LIST_MEMBERS.forEach(function (member) { kept[member] = data[member]; });
        kept.agents = data.agents.filter(function (agent) { return agent && typeof agent.id === 'string' && !gone[agent.id]; }).map(function (agent) {
            return Object.assign({}, agent, { name: Array.from(String(agent.name || agent.id).slice(0, 2 * NAME_MOST)).slice(0, NAME_MOST).join('') });
        });
        return kept;
    }

    /** Take the list an answer holds, and that alone: a connection code beside it is not kept here. Answers whether the agents changed. */
    function takeList(res) {
        if (!holdsList(res)) return false;
        const before = JSON.stringify(list.agents);
        const numbers = {};
        list.agents.forEach(function (agent) { if (agent.state === 'asked' && agent.asked) numbers[agent.id] = agent.asked.number; });
        list = keptOf(res.data.data);
        list.agents.forEach(function (agent) {
            if (agent.state !== 'asked' || !agent.asked) delete changedRequests[agent.id];
            else if (numbers[agent.id] !== undefined && numbers[agent.id] !== agent.asked.number) changedRequests[agent.id] = true;
        });
        clockGap = list.now * 1000 - Date.now();
        lastAskedAt = Date.now();
        return JSON.stringify(list.agents) !== before;
    }

    function agentById(id) {
        return list.agents.find(function (agent) { return agent.id === id; }) || null;
    }

    function spentBy(agent) {
        return Number(spent[agent.id]) || 0;
    }

    /** Whether an agent has made all the changes it was given; one given none only reads, and has made nothing. */
    function hasReached(agent) {
        return agent.state === 'connected' && agent.changes > 0 && spentBy(agent) >= agent.changes;
    }

    /** Draw the list as it stands, tell the header's mark, then ask what each agent has spent and draw it where it moved. */
    function showList() {
        drawList();
        tellMark();
        if (!list.agents.some(function (agent) { return agent.state === 'connected'; })) return;
        window.QuickSiteAPI.fetchHelper('agents-spent').then(function (data) {
            const counts = data && data.spent;
            if (!counts || JSON.stringify(counts) === JSON.stringify(spent)) return;
            spent = counts;
            drawList();
            tellMark();
        }, function () { /* the counts drawn stay: the next list asks again */ });
    }

    function tellMark() {
        if (window.QSAgents) window.QSAgents.changed(list, spent);
    }

    /**
     * One click on the list: the button waits for the door's answer, whose list is drawn, a refusal's too.
     * @param {HTMLButtonElement} button
     * @param {string} name the operation
     * @param {Object} fields
     * @param {function(Object)} [done] what follows a success, given the answer
     */
    async function act(button, name, fields, done) {
        const res = await whileActing(button, function () { return answered(door(name, fields)); });
        takeList(res);
        if (res.ok) {
            showList();
            if (done) done(res);
            return;
        }
        if (codeOf(res) === 'account.agent_unknown') {
            // Gone since the page was drawn: what is there now is asked for.
            takeList(await door('listAgentTokens', {}));
        }
        showList();
        toast(says(res), 'error');
    }

    /** Ask the door for a click: its row waits, and its button keeps the focus, which a disabled one would lose. */
    async function whileActing(button, ask) {
        const id = agentOf(button);
        acting[id] = true;
        button.setAttribute('aria-disabled', 'true');
        try {
            return await ask();
        } finally {
            delete acting[id];
            button.removeAttribute('aria-disabled');
        }
    }

    function codeOf(res) {
        return (res && res.data && res.data.code) || '';
    }

    // ============================================================
    // Words for what an agent is
    // ============================================================

    function strong(text) {
        return el('strong', { text: String(text) });
    }

    function code(text) {
        return el('code', { text: String(text) });
    }

    /** A paragraph whose sentence may hold elements (QSPanelWords.parts). */
    function _renderSentence(path, params, cls) {
        return el('p', cls ? { class: cls } : null, QSPanelWords.parts(path, params));
    }

    /** Items joined the language's way, each an element: "A, B and C". */
    function joined(items) {
        const marks = items.map(function (item, i) { return '\u0001' + i + '\u0001'; });
        return QSPanelWords.list(marks).split('\u0001').map(function (part, i) {
            return i % 2 === 1 ? items[Number(part)] : part;
        });
    }

    /** A sentence with a list of elements in one of its places. */
    function _renderListSentence(path, name, items, cls) {
        const params = {};
        params[name] = el('span', null, joined(items));
        return _renderSentence(path, params, cls);
    }

    function ago(time) {
        return QuickSiteAdmin.agoText(Math.max(1, now() - time));
    }

    function moment(time) {
        return QuickSiteAdmin.momentText(time, now());
    }

    /** "4 hours", "1 day", "90 minutes": a time given in minutes, in the largest unit that says it exactly. */
    function minutesText(minutes) {
        if (minutes % 1440 === 0) return QSPanelWords.count('common.duration.day', minutes / 1440);
        if (minutes % 60 === 0) return QSPanelWords.count('common.duration.hour', minutes / 60);
        return QSPanelWords.count('common.duration.minute', minutes);
    }

    /** A date without its hour, "29 January", with its year when it is another one than this. */
    function dayText(time) {
        const options = { day: 'numeric', month: 'long' };
        if (new Date(time * 1000).getFullYear() !== new Date(now() * 1000).getFullYear()) options.year = 'numeric';
        return QSPanelWords.t('agentAccess.use.lastDay', { date: QSPanelWords.date(time * 1000, options) });
    }

    /** The project as the page's configuration has it, or null for one that is not the person's. */
    function projectById(id) {
        return CFG.projects.find(function (project) { return project.id === id; }) || null;
    }

    /** A project's name, with its id where another of the person's has the same one. */
    function nameOf(project) {
        const alike = CFG.projects.some(function (other) { return other !== project && other.name === project.name; });
        return alike ? QuickSiteAdmin.projectLabel(project.id, project.name) : project.name;
    }

    /** A role's rank, where the list gives one: a role does no more than one of a higher rank. null where it gives none, and nothing else is read in the number. */
    function rankOf(role) {
        const ranks = list.allows.ranks;
        return ranks && !Array.isArray(ranks) && Object.hasOwn(ranks, role) && Number.isInteger(ranks[role]) ? ranks[role] : null;
    }

    /** The roles the list says let an agent change nothing, or null where it doesn't say it. */
    function readingRoles() {
        const roles = list.allows.reads_only;
        return Array.isArray(roles) && roles.every(function (role) { return typeof role === 'string'; }) ? roles : null;
    }

    /** Whether the list says that a role lets an agent change nothing. */
    function onlyReads(role) {
        return (readingRoles() || []).indexOf(role) !== -1;
    }

    /** How many projects one agent may be given, or null where the list doesn't say it: the door's refusal then does. */
    function projectsMost() {
        const most = list.allows.projects;
        return Number.isInteger(most) && most > 0 ? most : null;
    }

    function projectNames(ids) {
        return ids.map(projectById).filter(Boolean).map(function (project) { return strong(project.name); });
    }

    /** The projects of an agent that are the person's still; all it was given where nobody could tell. */
    function reached(agent) {
        return (agent.reaches || agent.projects).filter(projectById);
    }

    /** The six digits in two groups, on one line. */
    function _renderNumber(number) {
        return el('div', { class: 'agent-number', 'data-to-read': '', text: number.slice(0, 3) + '\u00a0' + number.slice(3) });
    }

    /**
     * A sentence that names an address: said to be another than the person's when it is, and nothing said of one that is alike.
     * That proves nothing: behind a proxy, or a shared connection, a stranger's is the same. With no address when the server had none.
     * @param {{from: string, other: string, none: string}} paths the word for each
     */
    function _renderFrom(paths, from, params) {
        if (!from || !from.address) return _renderSentence(paths.none, params);
        const all = Object.assign({ address: from.address, other: strong(QSPanelWords.t('agentAccess.otherAddress')) }, params);
        return _renderSentence(from.yours ? paths.from : paths.other, all);
    }

    /** When a request came, from where, and what its program says it is. */
    function _renderAsked(asked) {
        const line = _renderFrom({
            from: 'agentAccess.request.askedFrom', other: 'agentAccess.request.askedOther', none: 'agentAccess.request.asked'
        }, asked.from, { ago: ago(asked.at) });
        if (asked.says) {
            [' '].concat(QSPanelWords.parts('agentAccess.request.says', { program: code(asked.says) })).forEach(function (part) {
                line.append(part);
            });
        }
        return line;
    }

    // ============================================================
    // The list
    // ============================================================

    function _renderButton(kind, word, key, onClick, title) {
        const props = { type: 'button', class: 'admin-btn admin-btn--' + kind, text: word, 'data-focus-key': key };
        if (title) props.title = title;
        const button = el('button', props);
        button.addEventListener('click', function () { onClick(button); });
        return button;
    }

    /**
     * The place of a button, whatever it says at that moment, or left empty when there is none to press: as wide as the widest
     * of the words it may hold, so that nothing else ever comes there.
     */
    function _renderPlace(words, button) {
        return el('div', { class: 'agent-place' }, words.map(function (word) {
            return el('span', { class: 'admin-btn admin-btn--outline', 'aria-hidden': 'true', text: QSPanelWords.t(word) });
        }).concat([button]));
    }

    /** The empty place of a button that stands there at another moment of the same row; it gives way where the row is narrow. */
    function _renderGap(word) {
        return el('div', { class: 'agent-gap', 'aria-hidden': 'true' }, [el('span', { class: 'admin-btn admin-btn--outline', text: QSPanelWords.t(word) })]);
    }

    /** The buttons of a row: at the right what ends the agent, in its place (Refuse, Cancel, Disconnect), and the others before it; under them, what Confirm says. */
    function _renderActions(others, ending, says) {
        const ends = CFG.offers.refuseAgent || CFG.offers.revokeAgentToken;
        return el('div', { class: 'agent-row__actions' }, [
            el('div', { class: 'agent-row__others' }, others),
            ends ? _renderPlace(['agentAccess.actions.refuse', 'agentAccess.actions.disconnect', 'common.cancel'], ending) : null,
            says
        ]);
    }

    /**
     * Confirm, in the list and in the dialog. Its focus key holds all it is drawn with, the number and the second request: neither
     * the focus nor a series of clicks goes on from one to another.
     */
    function _renderConfirm(agent, key, onClick) {
        const asked = key + ':' + agent.asked.number;
        const button = _renderButton(agent.second ? 'outline' : 'primary', QSPanelWords.t('common.confirm'), agent.second ? asked + ':' + agent.second.at : asked, onClick);
        button.dataset.confirms = asked;
        return button;
    }

    /**
     * Where a Confirm says that it held a click, beside it: as high as the sentence from the first, so that saying it moves no
     * button, and there before the words, so that who hears the page is told. Once somebody else came with the same code it
     * sends the person to the warning, never to Confirm (_renderAskedRow()).
     */
    function _renderHeld(agent, confirm) {
        const asked = confirm.dataset.confirms;
        const words = QSPanelWords.t(agent.second ? 'agentAccess.request.againWarned' : 'agentAccess.request.again');
        return el('div', { class: 'agent-place agent-held' }, [
            el('span', { 'aria-hidden': 'true', text: words }),
            el('p', { role: 'status', class: agent.second ? 'agent-held__warned' : '', 'data-held': asked, text: heldAt === asked ? words : '' })
        ]);
    }

    /** Refuse, in the list and in the dialog: it can be pressed at once, whatever has just been drawn (settle()). */
    function _renderRefuse(key, onClick) {
        const button = _renderButton('danger', QSPanelWords.t('agentAccess.actions.refuse'), key, onClick);
        button.dataset.atOnce = '';
        return button;
    }

    function _renderChip(kind, word) {
        return el('span', { class: 'members-chip members-chip--' + kind, text: word });
    }

    function _renderStateChip(agent) {
        if (hasReached(agent)) return _renderChip('refused', QSPanelWords.count('agentAccess.state.reached', agent.changes));
        const kinds = { asked: 'request', confirmed: 'request', connected: 'approved' };
        return _renderChip(kinds[agent.state] || 'status', QSPanelWords.t('agentAccess.state.' + agent.state));
    }

    function _renderTitle(agent) {
        return el('div', { class: 'agent-row__title' }, [
            strong(agent.name), QuickSiteUtils.roleChip(agent.role), _renderStateChip(agent)
        ]);
    }

    /** Where it works; the projects that are no longer the person's by their id alone, since their name is no longer theirs to read. */
    function _renderWhere(agent) {
        const lost = agent.reaches === null ? [] : agent.projects.filter(function (id) { return agent.reaches.indexOf(id) === -1; });
        const names = projectNames(reached(agent));
        const line = names.length
            ? _renderListSentence('agentAccess.list.in', 'projects', names)
            : _renderSentence('agentAccess.list.nowhere');
        if (hasReached(agent)) line.append(' ', QSPanelWords.t('agentAccess.list.raise'));
        return [line, lost.length ? _renderListSentence('agentAccess.list.gone', 'projects', lost.map(function (id) { return code('#' + id); })) : null];
    }

    /** What it has spent of its number, the field that changes the number, and the bar. */
    function _renderChanges(agent) {
        const field = el('input', {
            type: 'number', class: 'admin-input', min: '0', max: String(list.allows.changes), step: '1', inputmode: 'numeric',
            'aria-label': QSPanelWords.t('agentAccess.use.changesLabel', { name: agent.name }), 'data-focus-key': 'changes:' + agent.id
        });
        field.value = typedChanges[agent.id] !== undefined ? typedChanges[agent.id] : String(agent.changes);
        field.disabled = !CFG.offers.setAgentBudget;
        field.addEventListener('input', function () { typedChanges[agent.id] = field.value; });
        const line = el('form', { class: 'agent-changes', novalidate: '' }, QSPanelWords.parts('agentAccess.use.changes', {
            spent: QSPanelWords.number(spentBy(agent)), field: field
        }).map(function (part) { return typeof part === 'string' ? el('span', { text: part.trim() }) : part; }));
        const save = el('button', { type: 'submit', class: 'admin-btn admin-btn--ghost', text: QSPanelWords.t('common.save'), 'data-focus-key': 'save:' + agent.id });
        if (CFG.offers.setAgentBudget) line.appendChild(save);
        line.addEventListener('submit', function (e) {
            e.preventDefault();
            const changes = changesOf(field);
            if (changes === null || save.disabled) return;
            act(save, 'setAgentBudget', { id: agent.id, changes: changes }, function () {
                delete typedChanges[agent.id];
                drawList();
                toast(QSPanelWords.count('agentAccess.use.allowed', changes, { name: agent.name }), 'success');
            });
        });
        const share = agent.changes > 0 ? Math.min(100, Math.round(spentBy(agent) * 100 / agent.changes)) : 0;
        const bar = el('div', { class: 'agent-bar', 'aria-hidden': 'true' }, [el('span', { style: 'width: ' + share + '%' })]);
        return [line, bar];
    }

    /** Its last request, where it came from, and when it ends. */
    function _renderUse(agent) {
        const use = agent.connected;
        const line = _renderFrom({
            from: 'agentAccess.use.lastFrom', other: 'agentAccess.use.lastOther', none: 'agentAccess.use.last'
        }, use.last_from, { ago: ago(use.last_used_at) });
        line.append(' ', use.unused_end < use.last_end
            ? QSPanelWords.t('agentAccess.use.ends', { when: moment(use.unused_end), last: dayText(use.last_end) })
            : QSPanelWords.t('agentAccess.use.endsLast', { when: moment(use.last_end) }));
        return [line, _renderElsewhere(agent)];
    }

    /** That it was used, or asked for, from another address than the one it connected from. */
    function _renderElsewhere(agent) {
        const use = agent.connected;
        const away = use.elsewhere;
        if (!away || !away.from.address) return null;
        // Its last request is that one, and names the address already: what is left to say is the first one.
        if (!agent.same_address && use.last_from.address === away.from.address) {
            return use.from.address ? _renderSentence('agentAccess.use.connectedFrom', { address: use.from.address }, 'agent-row__alert') : null;
        }
        return _renderSentence(agent.same_address ? 'agentAccess.use.elsewhereRefused' : 'agentAccess.use.elsewhere',
            { address: away.from.address, ago: ago(away.at) }, 'agent-row__alert');
    }

    /** Whether it came when the code had long served: a text read again later, which says nothing of who was connected. The header's mark has the same rule. */
    function cameLate(agent) {
        return agent.state === 'connected' && !!agent.connected && agent.second.at > agent.connected.at + list.allows.connect_minutes * 60;
    }

    /** Somebody else came with the same code; what to do is the button that is there: Refuse before the confirmation, Disconnect after it. */
    function _renderSecond(agent, cls) {
        if (!agent.second) return null;
        if (cameLate(agent)) return _renderSentence('agentAccess.second.late', { ago: ago(agent.second.at) });
        const said = agent.state === 'connected' || agent.state === 'confirmed';
        const line = _renderSentence(said ? 'agentAccess.second.lives' : 'agentAccess.second.asked', { ago: ago(agent.second.at) }, cls);
        line.dataset.toRead = '';
        return line;
    }

    /** How a connection ended, or why it was never made. */
    function endedText(agent) {
        const by = 'agentAccess.ended.' + agent.ended.by;
        return QSPanelWords.t(QSPanelWords.has(by) ? by : 'agentAccess.ended.other', {
            when: moment(agent.ended.at), duration: minutesText(agent.idle_minutes)
        });
    }

    function _renderDisconnect(agent) {
        return _renderButton('danger', QSPanelWords.t('agentAccess.actions.disconnect'), 'disconnect:' + agent.id, function (button) {
            act(button, 'revokeAgentToken', { id: agent.id }, function () {
                toast(QSPanelWords.t('agentAccess.actions.disconnected', { name: agent.name }), 'success');
            });
        });
    }

    function _renderReconnect(agent) {
        const live = agent.state === 'connected';
        return _renderButton(agent.state === 'ended' ? 'ghost' : 'outline', QSPanelWords.t('agentAccess.actions.reconnect'), 'reconnect:' + agent.id, function (button) {
            reconnect(button, agent, live);
        });
    }

    /**
     * Remove, before Reconnect: never in the place of what ends an agent, where somebody may press again on Disconnect, nor so
     * that Confirm could come under it once the row has gone (drawList()). Which agent is said to who hears the page.
     */
    function _renderRemove(agent) {
        const button = _renderButton('ghost', QSPanelWords.t('agentAccess.actions.remove'), 'remove:' + agent.id, function (pressed) { remove(pressed, agent); });
        button.setAttribute('aria-label', QSPanelWords.t('agentAccess.actions.removeWhich', { name: agent.name }));
        removable[agent.id] = true;
        return button;
    }

    /** The projects of an agent whose History the person may read. */
    function readableOf(agent) {
        return reached(agent).map(projectById).filter(function (project) { return project.history; });
    }

    /** What it did, in the first of its projects where the person reads the history: the edited one when it is among them. */
    function _renderHistory(agent) {
        const readable = readableOf(agent);
        const project = readable.find(function (p) { return p.id === CFG.editing; }) || readable[0];
        if (!project) return null;
        const title = QSPanelWords.t('agentAccess.actions.historyTitle', { name: agent.name, project: project.name });
        return _renderButton('ghost', QSPanelWords.t('agentAccess.actions.history'), 'history:' + agent.id, async function (button) {
            // The History page shows the edited project: this one is selected first.
            if (project.id !== CFG.editing) {
                const res = await whileActing(button, function () { return answered(window.QuickSiteAdmin.setSelectedProject(project.id)); });
                if (!res.ok) {
                    toast(says(res), 'error');
                    return;
                }
            }
            window.location.href = CFG.historyUrl + '?agent=' + encodeURIComponent(agent.id);
        }, title);
    }

    /**
     * A request that waits for its person: its number, what to do with it, where it comes from. Once somebody else came with
     * the same code there is one thing to do, and it is said alone: Refuse is the full button, and nothing speaks of confirming
     * but the other, in outline, for a person who gave their text twice themselves. The dialog does the same (drawNumber()).
     * ⚠ The two never change places, here or there: whoever holds the code chooses when it comes again, and a pointer that
     * stands on Refuse must not find Confirm under it (_renderActions()). Nor does Confirm come where Reconnect was a moment
     * before, pressed perhaps because the text had been read by somebody else: that place stays empty. So does Remove's, on a row
     * that had one: an agent connected again in another window asks in the very answer that refuses to remove it.
     */
    function _renderAskedRow(agent) {
        const second = _renderSecond(agent, 'agent-row__alert');
        const compare = second ? null : el('p', null, [strong(QSPanelWords.t('agentAccess.request.compare')), ' ', QSPanelWords.t('agentAccess.request.otherwise')]);
        const confirm = CFG.offers.confirmAgent ? _renderConfirm(agent, 'confirm:' + agent.id, function (button) {
            confirmRequest(button, agent.id, agent.asked.number);
        }) : null;
        const refuse = CFG.offers.refuseAgent ? _renderRefuse('refuse:' + agent.id, function (button) {
            act(button, 'refuseAgent', { id: agent.id }, function () { sayRefused(agent); });
        }) : null;
        return el('div', { class: 'agent-row agent-row--asks' }, [
            el('div', { class: 'agent-row__main' }, [
                _renderTitle(agent), second, _renderChanged(agent), _renderNumber(agent.asked.number), compare, _renderAsked(agent.asked)
            ]),
            _renderActions([
                confirm, removable[agent.id] ? _renderGap('agentAccess.actions.remove') : null, CFG.offers.reconnectAgentToken ? _renderGap('agentAccess.actions.reconnect') : null
            ], refuse, confirm && _renderHeld(agent, confirm))
        ]);
    }

    /** That the number is another one than the page showed before, said until the person has answered; not beside a second asker, who asks for something else of them. */
    function _renderChanged(agent) {
        if (!changedRequests[agent.id] || agent.second) return null;
        return el('p', { class: 'agent-row__alert', text: QSPanelWords.t('agentAccess.request.another') });
    }

    /**
     * What a refusal did, and to whom: nothing was connected; or the request had been answered elsewhere, and what it ended was
     * an agent that lived. The History is named to whoever may read it, for one of the projects the agent worked in.
     */
    function sayRefused(agent) {
        const now = agentById(agent.id);
        if (now && now.connected) {
            toast(QSPanelWords.t('agentAccess.request.refusedLate', { name: agent.name })
                + (readableOf(now).length ? ' ' + QSPanelWords.t('agentAccess.request.historySays') : ''), 'warning');
        } else {
            toast(QSPanelWords.t('agentAccess.request.refused', { name: agent.name }), 'success');
        }
    }

    function _renderConnectedRow(agent) {
        const main = [_renderTitle(agent)].concat(_renderWhere(agent), _renderChanges(agent), _renderUse(agent), [_renderSecond(agent, 'agent-row__alert')]);
        return el('div', { class: 'agent-row' }, [
            el('div', { class: 'agent-row__main' }, main),
            _renderActions([_renderHistory(agent), CFG.offers.reconnectAgentToken ? _renderReconnect(agent) : null],
                CFG.offers.revokeAgentToken ? _renderDisconnect(agent) : null)
        ]);
    }

    /** One whose code waits for a program, or that was confirmed and waits for it to come back. */
    function _renderWaitingRow(agent) {
        const confirmed = agent.state === 'confirmed';
        const word = confirmed ? 'agentAccess.waits.confirmed' : 'agentAccess.waits.code';
        return el('div', { class: 'agent-row' }, [
            el('div', { class: 'agent-row__main' }, [_renderTitle(agent)].concat(_renderWhere(agent), [
                _renderSentence(word, { duration: QuickSiteAdmin.durationText(Math.max(1, agent.until - now())) }),
                _renderSecond(agent, 'agent-row__alert')
            ])),
            _renderActions([CFG.offers.reconnectAgentToken ? _renderReconnect(agent) : null],
                !CFG.offers.revokeAgentToken ? null : confirmed ? _renderDisconnect(agent) : _renderButton('outline', QSPanelWords.t('common.cancel'), 'cancel:' + agent.id, function (button) {
                    act(button, 'revokeAgentToken', { id: agent.id }, function () {
                        toast(QSPanelWords.t('agentAccess.actions.cancelled', { name: agent.name }), 'success');
                    });
                }))
        ]);
    }

    function _renderEndedRow(agent) {
        const total = spentBy(agent);
        const line = el('p', { text: endedText(agent) + (total > 0 ? ' ' + QSPanelWords.count('agentAccess.ended.spent', total) : '') });
        return el('div', { class: 'agent-row agent-row--ended' }, [
            el('div', { class: 'agent-row__main' }, [_renderTitle(agent), line]),
            _renderActions([CFG.offers.removeAgentToken ? _renderRemove(agent) : null, CFG.offers.reconnectAgentToken ? _renderReconnect(agent) : null], null)
        ]);
    }

    /** A row whose agent lacks what it is drawn from, in an implementation's own answer: its name, and the way to end it. */
    function _renderBareRow(agent) {
        return el('div', { class: 'agent-row' }, [
            el('div', { class: 'agent-row__main' }, [el('div', { class: 'agent-row__title' }, [strong(agent.name)])]),
            _renderActions([], CFG.offers.revokeAgentToken ? _renderDisconnect(agent) : null)
        ]);
    }

    /** The place of a row whose agent is gone, left empty and as high as the row was (emptied). */
    function _renderEmptied(id) {
        return el('div', { class: 'agent-row agent-row--ended', 'aria-hidden': 'true', style: 'height: ' + emptied[id] + 'px', dataset: { agent: id } });
    }

    /** How each state is drawn; one the page has no word for is drawn bare. */
    const ROWS = {
        asked: _renderAskedRow, connected: _renderConnectedRow, waiting: _renderWaitingRow, confirmed: _renderWaitingRow, ended: _renderEndedRow
    };

    /** Each row by itself: one that can't be drawn keeps none of the others from it. */
    function _renderRow(agent) {
        let row;
        try {
            row = Object.hasOwn(ROWS, agent.state) ? ROWS[agent.state](agent) : _renderBareRow(agent);
        } catch (e) {
            row = _renderBareRow(agent);
        }
        row.dataset.agent = agent.id;
        if (agent.state === 'ended' && heights[agent.id]) row.style.minHeight = heights[agent.id] + 'px';
        return row;
    }

    /** The order a person needs, on a page just opened: who asks, the first first; who has made its changes; who is connected; who is waited for; any the page has no word for; who has ended, the last first. */
    function inOrder(a, b) {
        const rank = function (agent) {
            if (agent.state === 'connected') return hasReached(agent) ? 1 : 2;
            const at = ['asked', '', '', 'waiting', 'confirmed', '', 'ended'].indexOf(agent.state);
            return at === -1 ? 5 : (at === 4 ? 3 : at);
        };
        if (rank(a) !== rank(b)) return rank(a) - rank(b);
        if (a.state === 'asked') return ((a.asked || {}).at || 0) - ((b.asked || {}).at || 0);
        return a.state === 'ended' ? ((b.ended || {}).at || 0) - ((a.ended || {}).at || 0) : 0;
    }

    /**
     * Give a place to each agent that has none (places). ⚠ **A row keeps its place while the page is open, whatever becomes of
     * its agent:** one that ends stays where it was, and one that asks does so there; an agent new to the page goes last. So
     * nothing that comes puts one agent's buttons, or Confirm, where another's were. The next page opened puts them in order.
     * One that is gone gives its place up, unless it stays empty (emptied), and then the next of those that had ended is drawn.
     */
    function place(agents) {
        const sorted = agents.slice().sort(inOrder);
        const stands = function (id) { return !!agentById(id) || emptied[id] !== undefined; };
        if (!places.asks) places.asks = sorted.filter(function (agent) { return agent.state === 'asked'; }).map(function (agent) { return agent.id; });
        places.asks = places.asks.filter(stands);
        places.others = places.others.filter(stands);
        cameEnded = cameEnded.filter(stands);
        sorted.forEach(function (agent) {
            if (places.asks.indexOf(agent.id) !== -1 || places.others.indexOf(agent.id) !== -1) return;
            places.others.push(agent.id);
            if (agent.state === 'ended') cameEnded.push(agent.id);
        });
    }

    /** An agent the person has just made on this page goes below those that live: its dialog stands over the list as it comes. */
    function placeMade(id) {
        const others = places.others;
        if (places.asks.indexOf(id) !== -1 || others.indexOf(id) !== -1) return;
        const lives = others.map(function (other) { return (agentById(other) || { state: 'ended' }).state !== 'ended'; });
        others.splice(lives.lastIndexOf(true) + 1, 0, id);
    }

    /** What the pointer is on, that a list drawn again could carry away: an agent's row, or a part of the page below the list. */
    function underPointer() {
        const on = pointer && document.elementFromPoint(pointer.x, pointer.y);
        const row = on && on.closest('.agent-row');
        const part = row || (on && on.closest('.admin-section'));
        return part ? { id: row ? row.dataset.agent : null, part: part, top: part.getBoundingClientRect().top } : null;
    }

    /** A row above it has grown: the page scrolls by as much, so that it is still under the pointer. */
    function keepStill(host, on) {
        if (!on) return;
        const part = on.id === null ? on.part : Array.from(host.querySelectorAll('.agent-row')).find(function (row) { return row.dataset.agent === on.id; });
        if (part) window.scrollBy({ top: part.getBoundingClientRect().top - on.top, behavior: 'instant' });
    }

    /** Where the focus is in the list, before it is drawn again: its button's key, its row's agent, and how many rows stand above that one; null when it is elsewhere. */
    function focusIn(host) {
        const at = document.activeElement;
        if (!host.contains(at)) return null;
        const row = at.closest('.agent-row');
        return { key: at.getAttribute('data-focus-key'), agent: row && row.dataset.agent, above: rowsOf(host).indexOf(row), onRow: at === row };
    }

    /** The rows that hold an agent. */
    function rowsOf(host) {
        return Array.from(host.querySelectorAll('.agent-row:not([aria-hidden])'));
    }

    /**
     * The focus goes back to the same button of the same agent, else to the list. Where its agent is gone it goes to the row that
     * stands there next, the one above when there is none: to the row, never to a button of it, since neither Remove nor
     * Disconnect asks anything; to one that asks, whose next button is Confirm, only when no other is left (guard()).
     */
    function focusAgain(host, was) {
        let to = window.QSDom.byFocusKey(was.key);
        if (!to && was.agent) {
            const rows = rowsOf(host);
            const own = rows.find(function (row) { return row.dataset.agent === was.agent; });
            const near = rows.slice(was.above).concat(rows.slice(0, was.above).reverse());
            to = own ? (was.onRow ? own : null) : near.find(function (row) { return agentById(row.dataset.agent).state !== 'asked'; }) || near[0];
            if (to) {
                to.tabIndex = -1;
                to.setAttribute('role', 'group');
                // Its name, its role and its state, as its first line shows them.
                to.setAttribute('aria-label', Array.from(to.querySelector('.agent-row__title').children).map(function (part) { return part.textContent; }).join(', '));
            }
        }
        (to || host).focus({ preventScroll: true });
    }

    /**
     * The list, drawn again. ⚠ **While a request waits, a row that goes leaves its place empty,** and it stays so until the page is
     * opened again: nothing else moves. Whoever presses Remove again and again would find Confirm under the next press, and a
     * request confirmed that they never read, wherever it stands and even when it comes with the very answer. With none that
     * waits, the rows close up over the one that went.
     */
    function drawList(first) {
        const on = underPointer();
        const host = document.getElementById('agents-list');
        const was = focusIn(host);
        const waits = list.agents.some(function (agent) { return agent.state === 'asked'; });
        host.querySelectorAll('.agent-row').forEach(function (row) {
            const id = row.dataset.agent;
            const high = row.getBoundingClientRect().height + parseFloat(window.getComputedStyle(row).marginBottom);
            if (!row.classList.contains('agent-row--ended')) heights[id] = high;
            if (agentById(id) || emptied[id] !== undefined) return;
            rowWent = true;
            if (waits) emptied[id] = high;
        });
        fillList(host);
        if (was) focusAgain(host, was);
        keepStill(host, on);
        if (first) holdConfirms();
        else settle(host);
    }

    /** The rows, each at its agent's place (place()), and what is said among them. */
    function fillList(host) {
        clearNode(host);
        place(list.agents);
        const drawn = function (id) { return agentById(id) ? _renderRow(agentById(id)) : _renderEmptied(id); };
        const connected = list.agents.filter(function (agent) { return agent.state === 'connected'; }).length;
        places.asks.map(drawn).forEach(function (row) { host.appendChild(row); });
        if (connected || counted) {
            counted = true;
            host.appendChild(el('p', { class: 'agents-note', text: connected ? QSPanelWords.count('agentAccess.list.connected', connected) : QSPanelWords.t('agentAccess.list.none') }));
        }
        const hidden = places.others.filter(function (id) { return !allEndedShown && cameEnded.indexOf(id) >= ENDED_FIRST && (agentById(id) || {}).state === 'ended'; });
        const others = places.others.filter(function (id) { return hidden.indexOf(id) === -1; });
        if (others.length) host.appendChild(el('div', null, others.map(drawn)));
        if (hidden.length) {
            host.appendChild(el('div', { class: 'agents-more' }, [
                _renderButton('ghost', QSPanelWords.count('agentAccess.list.moreEnded', hidden.length), 'more:', function () {
                    allEndedShown = true;
                    drawList();
                })
            ]));
        }
        if (!list.agents.length && !counted) host.appendChild(el('p', { class: 'admin-hint', text: QSPanelWords.t('agentAccess.list.none') }));
    }

    // ============================================================
    // What a click asks of an agent
    // ============================================================

    /** Confirm, from the list: the number is the one its row shows. The dialog then waits for the program to come back. */
    async function confirmRequest(button, id, number) {
        const res = await whileActing(button, function () { return answered(door('confirmAgent', { id: id, number: number })); });
        takeList(res);
        if (res.ok) {
            const agent = agentById(id);
            showList();
            if (agent && agent.state !== 'ended') openConnection(id, agent.name, null);
            return;
        }
        if (codeOf(res) === 'account.agent_unknown') takeList(await door('listAgentTokens', {}));
        showList();
        toast(refusedText(res, id), 'error');
    }

    /** What is said when a confirmation confirmed nothing: whether there is still a number to compare. */
    function refusedText(res, id) {
        if (codeOf(res) !== 'account.agent_request_changed') return says(res);
        const agent = agentById(id);
        return QSPanelWords.t(agent && agent.state === 'asked' ? 'agentAccess.request.changed' : 'agentAccess.request.gone');
    }

    /**
     * Take one that has ended out of the list, and nobody is asked first: what is lost is its row. One that was removed already, in
     * another window, is gone as was asked, and that is what is said; one that was connected again there stays.
     */
    async function remove(button, agent) {
        const res = await whileActing(button, async function () {
            const answer = await answered(door('removeAgentToken', { id: agent.id }));
            const unknown = codeOf(answer) === 'account.agent_unknown';
            if (answer.ok || unknown) {
                gone[agent.id] = true;
                list.agents = list.agents.filter(function (one) { return one.id !== agent.id; });
            }
            takeList(unknown ? await door('listAgentTokens', {}) : answer);
            return answer;
        });
        showList();
        if (gone[agent.id]) toast(QSPanelWords.t('agentAccess.actions.removed', { name: agent.name }), 'success');
        else toast(says(res), 'error');
    }

    /** A new code for the same agent. One that is connected loses its access at once, so the person is asked first. */
    async function reconnect(button, agent, live) {
        let made = null;
        let unknown = false;
        const ask = async function () {
            const res = await answered(door('reconnectAgentToken', { id: agent.id }));
            unknown = codeOf(res) === 'account.agent_unknown';
            if (!res.ok) return { ok: false, message: says(res) };
            made = res;
            return true;
        };
        if (live) {
            await QuickSiteUtils.confirm('', {
                title: QSPanelWords.t('agentAccess.reconnect.title', { name: agent.name }),
                body: [el('p', { text: QSPanelWords.t('agentAccess.reconnect.body') })],
                confirmText: QSPanelWords.t('agentAccess.actions.reconnect'),
                type: 'danger',
                action: ask
            });
        } else {
            const done = await whileActing(button, ask);
            if (done !== true) toast(done.message, 'error');
        }
        // Removed meanwhile in another window: its row goes here too.
        if (unknown) askOnce();
        // Once the question is closed, which gives the focus back: the dialog then takes it.
        if (made) begin(made, agent.name);
    }

    /** A connection code was made: the list is drawn with the agent that waits, and the dialog opens on the text. */
    function begin(res, name) {
        const made = res.data.data;
        takeList(res);
        placeMade(made.id);
        showList();
        openConnection(made.id, name, made.code);
    }

    // ============================================================
    // The dialog of the three moments
    // ============================================================

    /** The text for the assistant: its values put in their places, whatever they hold. */
    function fillText() {
        const minutes = list.allows.connect_minutes;
        const values = {
            name: String((window.QUICKSITE_CONFIG.access && window.QUICKSITE_CONFIG.access.name) || '').replace(/\s+/g, ' ').trim() || 'the person',
            address: new URL(window.QUICKSITE_CONFIG.apiBase + '/', window.location.href).href,
            code: connection.code,
            // The text is in English, whatever the panel's language; only the page it sends the person to is named in theirs.
            time: minutes === 1 ? '1 minute' : minutes + ' minutes',
            page: QSPanelWords.t('agentAccess.title')
        };
        return CFG.text.trim().replace(/\{(name|address|code|time|page)\}/g, function (place, which) { return values[which]; });
    }

    function openConnection(id, name, connectionCode) {
        if (connection) closeConnection();
        const titleId = 'agent-dialog-title';
        const body = el('div', { class: 'admin-modal__body', tabindex: '-1' });
        const foot = el('div', { class: 'admin-modal__footer agent-foot' });
        const box = el('div', { class: 'admin-modal__content agent-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId }, [
            el('div', { class: 'admin-modal__header' }, [
                el('h3', { class: 'admin-modal__title', id: titleId, text: QSPanelWords.t('agentAccess.dialog.title', { name: name }) }),
                window.QSControls.close(null, closeConnection)
            ]),
            body, foot
        ]);
        // `until` is the end of this very code: another one means that a newer text was made for the same agent.
        const agent = agentById(id);
        connection = {
            id: id, name: name, code: connectionCode, until: agent ? agent.until : null, body: body, foot: foot, drawn: '', left: null,
            timer: 0, clock: 0, said: null, after: ASK_AFTER
        };
        connection.shown = QuickSiteUtils.openModal(box, {
            focusable: function () { return QuickSiteUtils.focusables(box); },
            first: body,
            dismiss: closeConnection,
            returnFocus: function () { return document.getElementById('agents-list'); }
        });
        // The second click of the double one that opened it falls beside the box: it doesn't close it.
        connection.shown.overlay.addEventListener('click', function (e) {
            if (e.detail > 1 && e.target === e.currentTarget) e.stopImmediatePropagation();
        }, true);
        connection.clock = window.setInterval(drawLeft, 1000);
        drawConnection();
        askLater();
    }

    /** Closes the dialog. The code goes with it at once: the text is taken out before the box fades. */
    function closeConnection() {
        if (!connection) return;
        const was = connection;
        connection = null;
        if (heldAt.startsWith('dialog:')) sayHeld('');
        was.code = null;
        window.clearTimeout(was.timer);
        window.clearInterval(was.clock);
        if (was.drawn === 'text') clearNode(was.body);
        was.shown.close();
        showList();
        // Closed on an agent that is connected: asked once more, for somebody who would have come with the same code.
        if (was.drawn === 'connected') askOnce();
    }

    /** The list, asked for once, and drawn where no dialog stands over it. */
    async function askOnce() {
        const res = await door('listAgentTokens', {});
        if (res.ok && !connection && takeList(res)) showList();
    }

    /** What the dialog shows for the agent's state. */
    function momentOf(agent) {
        if (!agent) return 'gone';
        if (agent.state === 'waiting') return connection.code && agent.until === connection.until ? 'text' : 'replaced';
        return { asked: 'number', confirmed: 'coming', connected: 'connected', ended: 'ended' }[agent.state] || 'gone';
    }

    /** Whether the dialog waits for somebody: the one time the page asks the door by itself. Once connected, a few times more. */
    function dialogWaits() {
        const agent = connection && agentById(connection.id);
        if (!agent || connection.drawn === 'replaced') return false;
        return WAITS.indexOf(agent.state) !== -1 || (agent.state === 'connected' && connection.after > 0);
    }

    /** Ask the door again in a moment, while the dialog waits and the tab is shown. */
    function askLater(soon) {
        if (!connection) return;
        window.clearTimeout(connection.timer);
        if (!dialogWaits() || document.hidden) return;
        const asking = connection;
        connection.timer = window.setTimeout(async function () {
            const res = await door('listAgentTokens', {});
            if (connection !== asking) return;
            if (asking.drawn === 'connected') asking.after--;
            asking.said = res.ok ? null : says(res);
            const moved = takeList(res);
            if (moved) showList();
            drawConnection();
            // Not signed in any more: nothing to wait for.
            if (res.status !== 401) askLater();
        }, soon ? 0 : ASK_EVERY_MS);
    }

    /** The three steps, the one the dialog is at marked. */
    function _renderSteps(at) {
        return el('ol', { class: 'agent-steps', 'aria-label': QSPanelWords.t('agentAccess.dialog.steps') }, [
            QSPanelWords.t('agentAccess.dialog.stepText'), QSPanelWords.t('agentAccess.dialog.stepNumber'), QSPanelWords.t('agentAccess.dialog.stepConnected')
        ].map(function (word, i) { return el('li', i === at ? { 'aria-current': 'step', text: word } : { text: word }); }));
    }

    /** The line that counts down, under the word given: `left` is filled each second. */
    function _renderLeft(word) {
        connection.left = { word: word, line: el('p', { class: 'agents-muted' }) };
        return connection.left.line;
    }

    function drawLeft() {
        const agent = connection && connection.left && agentById(connection.id);
        if (!agent || agent.until === null) return;
        const seconds = Math.max(0, agent.until - now());
        const minutes = Math.floor(seconds / 60);
        const left = minutes > 0
            ? QSPanelWords.t('agentAccess.dialog.minutesSeconds', { minutes: minutes, seconds: seconds % 60 })
            : QSPanelWords.t('agentAccess.dialog.seconds', { seconds: seconds });
        const text = connection.said !== null
            ? QSPanelWords.t('agentAccess.dialog.unanswered', { message: connection.said })
            : QSPanelWords.t(connection.left.word, { left: left });
        if (connection.left.line.textContent !== text) connection.left.line.textContent = text;
    }

    /**
     * Draw the dialog for the agent as it stands. What is drawn already is left alone, so a text being selected or a button
     * being pressed stays: only a new moment, a new number or a second asker draws it again.
     */
    function drawConnection() {
        const agent = agentById(connection.id);
        const now_ = momentOf(agent);
        const mark = [now_, agent && agent.asked ? agent.asked.number : '', agent && agent.second ? agent.second.at : ''].join(' ');
        if (connection.mark !== mark) {
            connection.mark = mark;
            connection.drawn = now_;
            connection.left = null;
            // The code has served, or never will: it is held no longer.
            if (now_ !== 'text') connection.code = null;
            const hadFocus = connection.shown.overlay.contains(document.activeElement);
            connection.body.style.height = '';
            clearNode(connection.body);
            clearNode(connection.foot);
            ({ text: drawText, number: drawNumber, coming: drawComing, connected: drawConnected, ended: drawEnded, gone: drawEnded, replaced: drawEnded })[now_](agent);
            settle(connection.foot);
            connection.body.scrollTop = 0;
            const confirm = connection.foot.querySelector('[data-confirms]');
            if (confirm) showUnread(confirm);
            // The focus goes to what the dialog now says, never to Confirm: a key meant for the last moment's button confirms nothing.
            if (hadFocus) connection.body.focus({ preventScroll: true });
        }
        drawLeft();
    }

    /**
     * What the dialog says, and its buttons in places that never change: at the left Copy, or a new text; at the right what ends
     * (Refuse, Disconnect), then Confirm, whose place is left empty while the program comes back, and is Done's once it has.
     * ⚠ So in the dialog no pointer that rests where another button was finds Confirm under it, nor Disconnect where Confirm
     * was; one click too many on Confirm closes a window whose agent is connected, and no more. On a phone there is no room beside for Copy: it is above the text (responsive.css, agent-foot--text).
     * @param {HTMLElement|null} goes the button at the left
     * @param {{ends: HTMLElement|null, last: HTMLElement|null, says: HTMLElement|null}|null} answer the two at the right, where the moment has them, and what Confirm says before them
     */
    function fillDialog(at, parts, goes, answer) {
        const foot = connection.foot;
        connection.body.appendChild(_renderSteps(at));
        parts.forEach(function (part) { if (part) connection.body.appendChild(part); });
        if (goes) foot.appendChild(el('div', { class: 'agent-foot__goes' }, [goes]));
        if (answer) {
            if (answer.says) foot.appendChild(answer.says);
            foot.appendChild(el('div', { class: 'agent-foot__answer' }, [
                _renderPlace(['agentAccess.actions.refuse', 'agentAccess.actions.disconnect'], answer.ends),
                _renderPlace(['common.confirm', 'agentAccess.dialog.done'], answer.last)
            ]));
        }
        foot.classList.toggle('agent-foot--text', connection.drawn === 'text');
        foot.hidden = !foot.querySelector('button');
    }

    function drawText(agent) {
        const text = fillText();
        fillDialog(0, [
            _renderBackups(agent),
            el('p', { text: QSPanelWords.count('agentAccess.dialog.paste', list.allows.connect_minutes) }),
            window.isSecureContext ? null : el('div', { class: 'admin-alert admin-alert--warning', text: QSPanelWords.t('agentAccess.dialog.notHttps') }),
            el('pre', { class: 'agent-text', tabindex: '0', role: 'region', 'aria-label': QSPanelWords.t('agentAccess.dialog.textLabel'), text: text }),
            el('p', { class: 'admin-hint', text: QSPanelWords.t('agentAccess.dialog.giveOnly') }),
            _renderLeft('agentAccess.dialog.waiting')
        ], _renderCopy(), null);
    }

    /**
     * A backup first: a line for each project the agent works in, with what saves one where the person may. Nothing for an agent
     * that can change nothing, as far as the list says it.
     */
    function _renderBackups(agent) {
        if (!agent || agent.changes === 0 || onlyReads(agent.role) || !Array.isArray(agent.reaches || agent.projects)) return null;
        const projects = reached(agent).map(projectById);
        if (!projects.length) return null;
        const words = 'agentAccess.backup.' + (projects.some(function (project) { return project.backup; }) ? 'save' : 'ask');
        const box = el('div', { class: 'agent-backups' }, [
            el('p', null, [strong(QSPanelWords.t(words + 'First')), ' ', QSPanelWords.t(words + 'Why')]),
            el('div', { class: 'agent-backups__lines' }, projects.map(_renderBackup))
        ]);
        settle(box);
        return box;
    }

    function _renderBackup(project) {
        const line = el('div', { class: 'agent-backup' }, [strong(nameOf(project))]);
        line.appendChild(project.backup
            ? _renderButton('outline', QSPanelWords.t('agentAccess.backup.save'), 'backup:' + project.id, function (button) { saveBackup(project, line, button); })
            : el('span', { class: 'agents-aside', text: QSPanelWords.t('agentAccess.backup.others') }));
        return line;
    }

    /**
     * Save a backup of one project (backupProject), for as long as it takes: the text can be copied meanwhile. Its line says when
     * it was saved, or the server's own words for why it was not, beside the same button. When the dialog has gone on to another
     * moment, a notice says it.
     */
    async function saveBackup(project, line, button) {
        const asking = connection;
        // What a line becomes scrolls in the dialog, and moves neither its foot nor what the pointer is on.
        asking.body.style.height = asking.body.getBoundingClientRect().height + 'px';
        QSDom.setButtonBusy(button, QSPanelWords.t('agentAccess.backup.saving'), { disabled: false });
        const res = await whileActing(button, function () { return QuickSiteAdmin.apiRequest('backupProject', 'POST', null, [], {}, { project: project.id }); });
        const why = res.ok ? '' : ((res.data && res.data.message) || QSPanelWords.t('agentAccess.noAnswer'));
        if (!line.isConnected) {
            const said = { name: nameOf(project), message: why };
            toast(QSPanelWords.t(res.ok ? 'agentAccess.backup.savedLate' : 'agentAccess.backup.failedLate', said), res.ok ? 'success' : 'error');
            return;
        }
        holdStill(asking.body, function () {
            const failed = line.querySelector('.agent-backup__failed');
            if (failed) failed.remove();
            if (!res.ok) {
                button.replaceChildren(QSPanelWords.t('agentAccess.backup.save'));
                line.appendChild(el('p', { class: 'agent-backup__failed', role: 'alert', text: why }));
                return;
            }
            const saved = el('span', { class: 'agent-backup__saved', role: 'status', tabindex: '-1' }, [
                el('span', { 'aria-hidden': 'true', text: '\u2713 ' }), QSPanelWords.t('agentAccess.backup.saved', { when: moment(now()) })
            ]);
            const hadFocus = document.activeElement === button;
            button.replaceWith(saved);
            if (hadFocus) saved.focus({ preventScroll: true });
        });
    }

    /** Change a part of the dialog, and scroll by as much as that moved what the pointer is on, as keepStill() does for the page. */
    function holdStill(body, change) {
        const on = pointer && document.elementFromPoint(pointer.x, pointer.y);
        const top = on ? on.getBoundingClientRect().top : 0;
        change();
        if (!on || !body.contains(on)) return;
        [on.closest('.agent-backups__lines'), body].forEach(function (host) {
            if (host) host.scrollTop += on.getBoundingClientRect().top - top;
        });
    }

    /** Copy the text: it can be pressed at once, since it neither confirms nor ends (settle()). */
    function _renderCopy() {
        const copy = _renderButton('primary', QSPanelWords.t('agentAccess.dialog.copy'), 'dialog:copy', function (button) {
            // Read from the dialog at the click: the button keeps no copy of the text.
            const shown = connection && connection.body.querySelector('.agent-text');
            if (!shown) return;
            QuickSiteUtils.copyToClipboard(shown.textContent, QSPanelWords.t('agentAccess.dialog.copied')).then(function () {
                // Over plain HTTP the text is copied from a field of the moment, which takes the focus with it.
                if (document.activeElement === document.body) button.focus();
            });
        });
        copy.dataset.atOnce = '';
        return copy;
    }

    /** The number to compare; or, once somebody else came with the same code, what to do then, alone (_renderAskedRow()). */
    function drawNumber(agent) {
        const second = _renderSecondAlert(agent);
        const confirm = CFG.offers.confirmAgent ? _renderConfirm(agent, 'dialog:confirm', function (button) {
            decide(button, 'confirmAgent', { id: agent.id, number: agent.asked.number });
        }) : null;
        const refuse = CFG.offers.refuseAgent ? _renderRefuse('dialog:refuse', function (button) {
            decide(button, 'refuseAgent', { id: agent.id });
        }) : null;
        if (confirm) {
            // Who hears the page is told that it is a matter of a moment, until it is (holdConfirm()); the word on the button doesn't
            // move. Never `disabled`: a click on a disabled button reaches nobody, who could not be told.
            confirm.setAttribute('aria-label', QSPanelWords.t('agentAccess.dialog.notReady'));
        }
        fillDialog(1, [
            second,
            el('div', { class: 'agent-ask', role: 'status' }, [
                el('p', { text: QSPanelWords.t('agentAccess.request.intro') }),
                _renderChanged(agent),
                _renderNumber(agent.asked.number),
                second ? null : el('p', null, [strong(QSPanelWords.t('agentAccess.request.compare'))]),
                second ? null : el('p', { class: 'agents-muted', text: QSPanelWords.t('agentAccess.request.otherwise') }),
                _renderAskedHint(agent.asked)
            ])
        ], null, { ends: refuse, last: confirm, says: confirm && _renderHeld(agent, confirm) });
    }

    function _renderAskedHint(asked) {
        const line = _renderAsked(asked);
        line.className = 'agents-note';
        return line;
    }

    function _renderSecondAlert(agent) {
        const line = _renderSecond(agent);
        return line ? el('div', { class: 'admin-alert admin-alert--warning', role: 'alert' }, [line]) : null;
    }

    /** Confirm or Refuse, in the dialog. While the door is asked the other one can be pressed, and the dialog goes on asking who came. */
    async function decide(button, name, fields) {
        const asking = connection;
        const res = await whileActing(button, function () { return answered(door(name, fields)); });
        const moved = takeList(res);
        if (connection !== asking) {
            if (moved) showList();
            return;
        }
        if (res.ok && name === 'refuseAgent') {
            closeConnection();
            sayRefused(asking);
            return;
        }
        if (!res.ok) {
            toast(refusedText(res, asking.id), 'error');
            // Drawn anew, whether or not the request is another one: Confirm waits again.
            asking.mark = null;
        }
        if (moved) showList();
        drawConnection();
        askLater(!res.ok && !holdsList(res));
    }

    function drawComing(agent) {
        fillDialog(1, [
            _renderSecondAlert(agent),
            _renderLeft('agentAccess.dialog.coming'),
            el('p', { class: 'agents-note', text: QSPanelWords.t('agentAccess.dialog.closeSafe') })
        ], null, {
            ends: CFG.offers.revokeAgentToken ? _renderButton('outline', QSPanelWords.t('agentAccess.actions.disconnect'), 'dialog:cancel', endFromDialog) : null,
            last: null
        });
    }

    /** Disconnect, in the dialog: it closes on an agent that has ended. */
    async function endFromDialog(button) {
        const asking = connection;
        const res = await whileActing(button, function () { return answered(door('revokeAgentToken', { id: asking.id })); });
        takeList(res);
        if (!res.ok) {
            toast(says(res), 'error');
            return;
        }
        if (connection === asking) closeConnection();
        toast(QSPanelWords.t('agentAccess.actions.disconnected', { name: asking.name }), 'success');
    }

    function drawConnected(agent) {
        const names = projectNames(reached(agent));
        // Counted by hand, as the sentence holds elements: one change, several, or none, which is an agent that only reads.
        const given = 'agentAccess.dialog.' + (agent.changes === 0 ? 'givenReads' : (agent.changes === 1 ? 'given.one' : 'given.other'));
        fillDialog(2, [
            el('div', { class: 'admin-alert admin-alert--success admin-alert--icon', role: 'status' }, [
                window.QSDom.iconEl(QuickSiteUtils.ICON_PATHS.check, 0, 'admin-alert__icon'),
                el('div', { text: QSPanelWords.t('agentAccess.dialog.connected', { name: agent.name }) })
            ]),
            _renderSecondAlert(agent),
            _renderSentence(given, {
                projects: el('span', null, joined(names)), role: QuickSiteUtils.roleChip(agent.role),
                count: QSPanelWords.number(agent.changes), duration: minutesText(agent.idle_minutes)
            }),
            el('p', { class: 'agents-note', text: QSPanelWords.t('agentAccess.dialog.everyPage') })
        ], null, {
            ends: CFG.offers.revokeAgentToken ? _renderButton('danger', QSPanelWords.t('agentAccess.actions.disconnect'), 'dialog:disconnect', endFromDialog) : null,
            last: _renderButton('primary', QSPanelWords.t('agentAccess.dialog.done'), 'dialog:done', closeConnection)
        });
    }

    /** It ended while the dialog waited, or a newer text took the place of this one: said, and a new text for whoever wants one. */
    function drawEnded(agent) {
        const text = !agent ? QSPanelWords.t('door.account.agent_unknown')
            : (agent.state === 'ended' ? endedText(agent) : QSPanelWords.t('agentAccess.dialog.replaced'));
        fillDialog(-1, [el('p', { role: 'status', text: text })], agent && CFG.offers.reconnectAgentToken ? _renderButton('primary', QSPanelWords.t('agentAccess.dialog.again'), 'dialog:again', async function (button) {
            const res = await whileActing(button, function () { return answered(door('reconnectAgentToken', { id: agent.id })); });
            if (!res.ok) {
                toast(says(res), 'error');
                return;
            }
            begin(res, agent.name);
        }) : null, null);
    }

    // ============================================================
    // The two forms
    // ============================================================

    /** A number of changes as a field holds it, a whole number from 0 to the most the installation allows, or null. */
    function changesIn(field) {
        const typed = field.value.trim();
        const changes = /^[0-9]+$/.test(typed) ? Number(typed) : -1;
        return changes >= 0 && changes <= list.allows.changes ? changes : null;
    }

    /** The same, a null said. */
    function changesOf(field) {
        const changes = changesIn(field);
        if (changes === null) complain(field, QSPanelWords.t('agentAccess.form.needsChanges', { max: QSPanelWords.number(list.allows.changes) }));
        return changes;
    }

    /** What is wrong with a field, which takes the focus; the fold it is in opens. */
    function complain(field, message) {
        toast(message, 'warning');
        const fold = field.closest('details');
        if (fold) fold.open = true;
        field.focus();
    }

    function fillIdle(select, chosen) {
        clearNode(select);
        list.allows.idle_minutes.forEach(function (minutes) {
            select.appendChild(el('option', { value: String(minutes), text: minutesText(minutes) }));
        });
        select.value = String(chosen);
    }

    /** The figures of both forms, from the person's own defaults; what they changed in the first one stays (setupForm()). */
    function fillDefaults() {
        [['agents-idle', 'agents-changes'], ['agents-default-idle', 'agents-default-changes']].forEach(function (pair) {
            const idle = document.getElementById(pair[0]);
            const changes = document.getElementById(pair[1]);
            if (!idle || !changes) return;
            if (idle.dataset.own === undefined) fillIdle(idle, list.defaults.idle_minutes);
            changes.max = String(list.allows.changes);
            if (changes.dataset.own === undefined) changes.value = String(list.defaults.changes);
        });
    }

    /** A role as the form offers it: what it may do, for the shipped implementation's; its name alone for any other. */
    function roleText(id) {
        const word = 'agentAccess.roles.' + id;
        return QSPanelWords.has(word) ? QSPanelWords.t(word) : QuickSiteUtils.roleName(id);
    }

    /** One project of the form, with what is said beside it. A tick is kept, and draws nothing (drawProjects()). */
    function _renderProjectChoice(project) {
        const box = el('input', { type: 'checkbox', value: project.id });
        box.checked = ticked.has(project.id);
        box.addEventListener('change', function () {
            if (box.checked) ticked.add(project.id);
            else ticked.delete(project.id);
        });
        return el('label', { class: 'admin-checkbox' }, [
            box, el('span', null, [QuickSiteAdmin.starredLabel(project.id, nameOf(project)) + ' ', el('small', { class: 'agents-aside', dataset: { project: project.id }, text: besideText(project) })])
        ]);
    }

    /**
     * What is said beside a project: that it is the edited one, and, where the person's own role lets less be done than the one
     * chosen, that the agent only reads there, or does no more than they do. Nothing where the list doesn't say it.
     */
    function besideText(project) {
        const role = document.getElementById('agents-role').value;
        const own = rankOf(project.role);
        const chosen = rankOf(role);
        const said = [];
        if (project.id === CFG.editing) said.push(QSPanelWords.t('agentAccess.form.editing'));
        const reads = onlyReads(project.role) && !onlyReads(role);
        if (reads || (own !== null && chosen !== null && own < chosen)) {
            said.push(QSPanelWords.t(reads ? 'agentAccess.form.readsThere' : 'agentAccess.form.lowerThere', { role: QuickSiteUtils.roleName(project.role) }));
        }
        return said.join(QSPanelWords.t('common.join.semicolon'));
    }

    /** The same, once another role is chosen. */
    function sayRoles() {
        document.querySelectorAll('#agents-form [data-project]').forEach(function (aside) {
            aside.textContent = besideText(projectById(aside.dataset.project));
        });
    }

    /**
     * The form's projects, the starred ones first, as in every project list. Past a few, a search stands over them, by name or
     * by id as My total space has it, and the ones ticked stand above the list, whatever is typed.
     * ⚠ **A tick moves nothing:** the row stays under the pointer, ticked, and goes to its place when the list is next drawn,
     * by a search, by a star or once an agent is made.
     */
    function drawProjects() {
        const many = CFG.projects.length > QuickSiteAdmin.PROJECT_LIST_SHORT;
        const typed = many ? document.getElementById('agents-search').value.trim() : '';
        const query = QuickSiteAdmin.projectQuery(typed);
        const idOf = function (project) { return project.id; };
        const all = QuickSiteAdmin.starredFirst(CFG.projects, idOf);
        const found = query === '' ? all : QuickSiteAdmin.matchingProjects(all, query, idOf, function (project) { return project.name; });
        const above = many ? all.filter(function (project) { return ticked.has(project.id); }) : [];
        const below = found.filter(function (project) { return above.indexOf(project) === -1; });
        [['agents-ticked', above], ['agents-projects', below]].forEach(function (part) {
            const host = document.getElementById(part[0]);
            host.replaceChildren.apply(host, part[1].map(_renderProjectChoice));
            host.hidden = !part[1].length;
        });
        document.getElementById('agents-search-wrap').hidden = !many;
        const line = document.getElementById('agents-found');
        line.hidden = !many;
        const count = query === ''
            ? QSPanelWords.t('agentAccess.form.found.all', { count: QSPanelWords.number(CFG.projects.length) })
            : found.length ? QSPanelWords.count('agentAccess.form.found.some', found.length, { all: QSPanelWords.number(CFG.projects.length) })
                : QSPanelWords.t('dashboard.storage.noMatch', { query: typed });
        line.textContent = count + (above.length ? ' ' + QSPanelWords.t('agentAccess.form.found.ticked') : '');
    }

    /** What the fold holds, said on its line: the role, the time unused, the number of changes, and the one address when it is asked for. */
    function sayNow() {
        const role = document.getElementById('agents-role').value;
        const changes = changesIn(document.getElementById('agents-changes'));
        const said = [
            QSPanelWords.t('agentAccess.form.now.role', { role: roleText(role) }),
            QSPanelWords.t('agentAccess.form.now.ends', { duration: minutesText(Number(document.getElementById('agents-idle').value)) })
        ];
        if (changes === null) said.push(QSPanelWords.t('agentAccess.form.now.wrong'));
        else if (!onlyReads(role)) said.push(changes === 0 ? QSPanelWords.t('agentAccess.form.now.reads') : QSPanelWords.count('agentAccess.form.now.changes', changes));
        if (document.getElementById('agents-same-address').checked) said.push(QSPanelWords.t('agentAccess.form.now.sameAddress'));
        document.getElementById('agents-options-now').textContent = said.join(' ');
    }

    /** The role the form begins with: the lowest that changes something, where the list says both the ranks and who only reads; else the first. */
    function firstRole() {
        const changing = readingRoles() === null ? [] : list.allows.roles.filter(function (role) { return rankOf(role) !== null && !onlyReads(role); });
        changing.sort(function (a, b) { return rankOf(a) - rankOf(b); });
        return changing[0] || list.allows.roles[0];
    }

    function setupForm() {
        const form = document.getElementById('agents-form');
        if (!form) return;
        const role = document.getElementById('agents-role');
        list.allows.roles.forEach(function (id) { role.appendChild(el('option', { value: id, text: roleText(id) })); });
        role.value = firstRole();
        role.addEventListener('change', sayRoles);
        if (projectById(CFG.editing)) ticked.add(CFG.editing);
        drawProjects();
        const search = document.getElementById('agents-search');
        search.addEventListener('input', drawProjects);
        document.addEventListener('quicksite:stars-changed', drawProjects);
        // Enter in the search looks for a project: it connects no agent.
        search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
        document.getElementById('agents-idle-hint').textContent = QSPanelWords.t('agentAccess.form.idleHint', {
            duration: minutesText(list.allows.last_end_hours * 60)
        });
        ['input', 'change'].forEach(function (type) {
            document.getElementById('agents-options').addEventListener(type, function (e) {
                e.target.dataset.own = '';
                sayNow();
            });
        });
        sayNow();
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            connect();
        });
    }

    /** Where the projects are chosen: the search, or the first of them where there is none. */
    function projectsField() {
        const search = document.getElementById('agents-search');
        return search.closest('[hidden]') ? document.querySelector('#agents-projects input') : search;
    }

    /** The form's fields, by the name the door gives each: the field, and its word. */
    function fieldNamed(name) {
        const fields = {
            name: ['agents-name', 'agentAccess.form.name'], role: ['agents-role', 'agentAccess.form.role'],
            idle_minutes: ['agents-idle', 'agentAccess.form.idle'], changes: ['agents-changes', 'agentAccess.form.changes'],
            same_address: ['agents-same-address', 'agentAccess.form.sameAddress']
        };
        if (name === 'projects') return { field: projectsField(), word: 'agentAccess.form.projects' };
        return Object.hasOwn(fields, name) ? { field: document.getElementById(fields[name][0]), word: fields[name][1] } : null;
    }

    /** A refusal of the form: the first field it names, with the door's own words for it, or its sentence when it names none. */
    function sayRefusal(res) {
        const errors = (res.data && Array.isArray(res.data.errors)) ? res.data.errors : [];
        const error = errors.find(function (one) { return one && typeof one.message === 'string' && fieldNamed(one.field); });
        if (!error) {
            toast(says(res), 'error');
            return;
        }
        const named = fieldNamed(error.field);
        complain(named.field, QSPanelWords.t('agentAccess.form.refusedField', { field: QSPanelWords.t(named.word), message: error.message }));
    }

    async function connect() {
        const button = document.getElementById('agents-connect');
        const nameField = document.getElementById('agents-name');
        const name = nameField.value.trim();
        if (name === '') {
            complain(nameField, QSPanelWords.t('agentAccess.form.needsName', { max: nameField.maxLength }));
            return;
        }
        const projects = CFG.projects.map(function (project) { return project.id; }).filter(function (id) { return ticked.has(id); });
        const most = projectsMost();
        if (!projects.length || (most !== null && projects.length > most)) {
            complain(projectsField(), most === null ? QSPanelWords.t('agentAccess.form.needsProject') : QSPanelWords.t('agentAccess.form.needsProjects', { max: QSPanelWords.number(most) }));
            return;
        }
        const changes = changesOf(document.getElementById('agents-changes'));
        if (changes === null || button.disabled) return;
        button.disabled = true;
        const res = await answered(door('createAgentToken', {
            name: name,
            role: document.getElementById('agents-role').value,
            projects: projects,
            idle_minutes: Number(document.getElementById('agents-idle').value),
            changes: changes,
            same_address: document.getElementById('agents-same-address').checked
        }));
        button.disabled = false;
        if (!res.ok) {
            sayRefusal(res);
            return;
        }
        nameField.value = '';
        document.getElementById('agents-search').value = '';
        begin(res, name);
        drawProjects();
    }

    function setupDefaults() {
        const form = document.getElementById('agents-defaults');
        if (!form) return;
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const button = form.querySelector('button[type="submit"]');
            const changes = changesOf(document.getElementById('agents-default-changes'));
            if (changes === null || button.disabled) return;
            button.disabled = true;
            const res = await answered(door('setAgentDefaults', { idle_minutes: Number(document.getElementById('agents-default-idle').value), changes: changes }));
            button.disabled = false;
            if (!res.ok) {
                toast(says(res), 'error');
                return;
            }
            if (takeList(res)) showList();
            fillDefaults();
            if (document.getElementById('agents-form')) sayNow();
            toast(QSPanelWords.t('agentAccess.defaults.saved'), 'success');
        });
    }

    /** The tab is shown again: the dialog asks at once, and without one the list is asked for once, since the person may come back from their assistant. */
    async function onShown() {
        if (document.hidden) {
            if (connection) window.clearTimeout(connection.timer);
            return;
        }
        if (connection) {
            askLater(true);
            return;
        }
        if (Date.now() - lastAskedAt < ASK_EVERY_MS) return;
        lastAskedAt = Date.now();
        askOnce();
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!list) return;
        fillDefaults();
        setupForm();
        setupDefaults();
        guard();
        drawList(true);
        document.addEventListener('visibilitychange', onShown);
        // A page the browser kept and shows again (Back) holds no dialog's code: nothing of one is left in it.
        window.addEventListener('pagehide', closeConnection);
    });
})();
