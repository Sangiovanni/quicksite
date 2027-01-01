/**
 * The person's agents, in the frame of every page: the header's mark, drawn again after a change, and what Logout asks
 * while one lives.
 *
 * An agent is a program the person lets call for them (the Agent access page). The server draws the mark with the page
 * (layout.php, qs_admin_agent_mark()), so a page load asks nothing here. The page that connects, confirms and ends agents
 * hands over what it learned (changed()), and the mark says the same as a page drawn at that moment would.
 *
 * Loaded on the pages of somebody signed in whom the user interface offers the list of their agents, before admin.js:
 * window.QSAgents is there on those alone.
 */
window.QSAgents = (function () {
    'use strict';

    /** The longest name of an agent, in characters, as the contract has it: a longer one is cut there, as the server's mark cuts it. */
    const NAME_MAX = 64;
    /** How long a sign-out waits for the list of the agents, in milliseconds: past it, nobody is kept signed in by it. */
    const LIST_WAIT_MS = 5000;

    /** An agent's name as it is said here. */
    function nameOf(agent) {
        const letters = Array.from(agent.name);
        return letters.length > NAME_MAX ? letters.slice(0, NAME_MAX).join('') + '\u2026' : agent.name;
    }

    /**
     * Whether an agent that lives may not be its person's own: somebody else came with its code while the code could still
     * be of use to them. The twin of qs_admin_agent_doubted() (agentAccess.php).
     */
    function isDoubted(agent, minutes) {
        const second = agent.second ? agent.second.at : null;
        const connected = agent.connected ? agent.connected.at : null;
        return Number.isInteger(second) && Number.isInteger(connected) && (minutes === null || second <= connected + 60 * minutes);
    }

    /** When an agent sent something last, in seconds since 1970; 0 where the list doesn't say. */
    function lastUse(agent) {
        const at = agent.connected ? agent.connected.last_used_at : null;
        return Number.isInteger(at) ? at : 0;
    }

    /** The agents of a list (listAgentTokens' data) that have a name and an id: the answer is the user interface's, and nothing checked its rows. */
    function rowsOf(list) {
        return (list && Array.isArray(list.agents) ? list.agents : [])
            .filter((agent) => agent && typeof agent.name === 'string' && typeof agent.id === 'string');
    }

    /**
     * What the header says, the first that is true: a program that asks to connect; a connected one whose code somebody
     * else came with too; one that has made its changes; the ones that live. The twin of qs_admin_agent_mark() (agentAccess.php): change the two together.
     *
     * @returns {{kind: string, name: string, count: number, ago: ?number}|null}
     */
    function markOf(list, spent) {
        const rows = rowsOf(list);
        const live = rows.filter((agent) => agent.state === 'connected');
        const asks = rows.find((agent) => agent.state === 'asked');
        const waits = list && list.allows && Number.isInteger(list.allows.connect_minutes) ? list.allows.connect_minutes : null;
        const doubted = live.filter((agent) => isDoubted(agent, waits));
        const reached = live.find((agent) => Number.isInteger(agent.changes) && agent.changes > 0 && ((spent || {})[agent.id] || 0) >= agent.changes);
        const last = live.reduce((one, agent) => (!one || lastUse(agent) > lastUse(one) ? agent : one), null);
        const said = asks || doubted[0] || reached || last;
        if (!said) return null;
        const used = last ? lastUse(last) : 0;
        return {
            kind: asks ? 'asks' : (doubted.length > 0 ? 'doubt' : (reached ? 'reached' : 'lives')),
            // Every one doubted, the three first when there are more: qs_admin_agent_names()'s own way.
            name: !asks && doubted.length > 0 ? doubted.slice(0, 3).map(nameOf).join(', ') + (doubted.length > 3 ? '\u2026' : '') : nameOf(said),
            count: live.length,
            ago: used > 0 && Number.isInteger(list.now) ? Math.max(0, list.now - used) : null
        };
    }

    /** The mark's words, on the page and for a pointer or a screen reader: the twin of adminAgentMarkWords() (AdminHelper.php). */
    function wordsOf(mark) {
        const t = QSPanelWords.t;
        if (mark.kind !== 'lives') {
            return { text: t('agentMark.' + mark.kind), title: t('agentMark.' + mark.kind + 'Title', { name: mark.name }) };
        }
        const text = mark.count === 1 ? mark.name : QSPanelWords.count('agentMark.several', mark.count);
        if (mark.ago === null) return { text: text, title: text };
        const ago = window.QuickSiteAdmin.agoText(mark.ago);
        return {
            text: text,
            title: mark.count === 1
                ? t('agentMark.oneTitle', { name: mark.name, ago: ago })
                : QSPanelWords.count('agentMark.severalTitle', mark.count, { ago: ago })
        };
    }

    /**
     * Draw the mark again from a list the door just answered, and what the page knows each agent has spent.
     *
     * @param {Object} list   the data of an answer that holds the list: now, agents, …
     * @param {Object<string, number>} spent  by agent's id
     */
    function changed(list, spent) {
        const el = document.getElementById('admin-agent-mark');
        if (!el) return;
        const mark = markOf(list, spent);
        el.hidden = mark === null;
        el.dataset.connected = String(mark === null ? 0 : mark.count);
        el.classList.toggle('admin-agent-mark--calls', mark !== null && mark.kind !== 'lives');
        if (mark === null) return;
        const words = wordsOf(mark);
        el.querySelector('.admin-agent-mark__text').textContent = words.text;
        el.title = words.title;
        el.setAttribute('aria-label', words.title);
    }

    /** What the question says: who goes on after the sign-out, and when the last of them ends if the list says it of each. */
    function stillThere(agents) {
        const t = QSPanelWords.t;
        const one = agents.length === 1;
        const ends = agents.map((agent) => (agent.connected ? Math.min(agent.connected.unused_end, agent.connected.last_end) : NaN));
        const said = one
            ? t('agentMark.signOut.one', { name: nameOf(agents[0]) })
            : t('agentMark.signOut.several', { names: QSPanelWords.list(agents.map(nameOf)) });
        const last = Math.max(...ends);
        if (!Number.isFinite(last)) return said;
        return said + ' ' + t('agentMark.signOut.' + (one ? 'oneEnds' : 'severalEnd'), { when: window.QuickSiteAdmin.momentText(last) });
    }

    /** End each of these agents, one after the other; what kept one from ending is said, and stops there: the session that is over among them, since the agent is not. */
    async function disconnect(agents) {
        const api = window.QuickSiteAPI;
        for (const agent of agents) {
            const res = await api.accountDoor('revokeAgentToken', { id: agent.id });
            const code = (res && res.data && res.data.code) || '';
            if (res.ok || code === 'account.agent_unknown') continue;       // already gone is what was asked
            return {
                ok: false,
                message: code === 'access.not_recognized'
                    ? QSPanelWords.t('agentMark.signOut.sessionOver', { name: nameOf(agent) })
                    : QSPanelWords.t('agentMark.signOut.failed', { name: nameOf(agent), message: api.doorSays(res) })
            };
        }
        return { ok: true };
    }

    /** The list as the door answers it now, or null: refused, at fault, or not there within a few seconds. */
    async function listNow() {
        let timer = null;
        const late = new Promise((done) => { timer = setTimeout(() => done(null), LIST_WAIT_MS); });
        const res = await Promise.race([window.QuickSiteAPI.accountDoor('listAgentTokens', {}), late]);
        clearTimeout(timer);
        return res && res.ok && res.data && res.data.data && Array.isArray(res.data.data.agents) ? res.data.data : null;
    }

    /**
     * Before an ordinary sign-out, which leaves an agent connected: ask what becomes of those that live, or whose program
     * is about to come for its token. The list is asked at the click, since the page may be hours old. With none, nothing is
     * asked. Nor where the list doesn't come: nobody is kept signed in by it, and where the header said that an agent was
     * connected, the sign-in page says that one may still be.
     *
     * @returns {Promise<{go: boolean, notice: string}>} go: whether to sign out, false when the person stays (the ×,
     *          Escape); notice: what to say once they are signed out, or ''
     */
    async function beforeSignOut() {
        const list = await listNow();
        const mark = document.getElementById('admin-agent-mark');
        if (list === null) {
            return { go: true, notice: mark && Number(mark.dataset.connected) > 0 ? QSPanelWords.t('agentMark.signOut.mayLive') : '' };
        }
        const living = rowsOf(list).filter((agent) => agent.state === 'connected' || agent.state === 'confirmed');
        if (living.length === 0) return { go: true, notice: '' };
        if (!window.QUICKSITE_CONFIG?.canDisconnectAgent) {
            return { go: true, notice: QSPanelWords.t('agentMark.signOut.mayLive') };
        }
        const answer = await window.QuickSiteUtils.confirm(stillThere(living), {
            title: QSPanelWords.count('agentMark.signOut.title', living.length),
            confirmText: QSPanelWords.t('agentMark.signOut.disconnect'),
            otherText: QSPanelWords.count('agentMark.signOut.leave', living.length),
            action: () => disconnect(living)
        });
        return { go: answer !== false, notice: '' };
    }

    return { changed: changed, beforeSignOut: beforeSignOut };
})();
