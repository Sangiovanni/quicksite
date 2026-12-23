/**
 * The person's own memberships, for every script that shows them, and the
 * menu's counts after a change.
 *
 * The page comes with what listMyMemberships answers (QUICKSITE_CONFIG.memberships:
 * the person's role in each of their projects, how much waits for them, and the
 * projects where somebody waits and they may read who), and the server draws
 * the menu's counts from it. So a page load asks nothing here. After a change that
 * no reload follows ('quicksite:memberships-changed', which the membership pages and
 * the New Project dialog dispatch), that one command is asked again and the counts
 * are written again.
 *
 * Published for the page's scripts, replaced at each change:
 *   - window.QSMyMemberships: a Promise of the person's rows by project id,
 *     {id: {project, role, is_owner, since}}; empty when nobody told;
 *   - window.QSMembershipCounts: a Promise of the counts (countsOf()), or null when
 *     nobody told, and a 'quicksite:membership-counts-updated' window event whose
 *     detail is the same object.
 *
 * Uses QuickSiteAPI directly (loaded just before this file): QuickSiteAdmin
 * (admin.js) does not exist yet at parse time. The menu sits in the header, parsed
 * long before this bottom-of-body script.
 */
(function () {
    'use strict';

    // What listMyMemberships answered last, or null when nobody told.
    var held = window.QUICKSITE_CONFIG.memberships || null;
    var asked = 0;

    /** Ask again: a Promise of the answer's data. A refusal, or an answer that never came, leaves what the page knew. */
    function ask() {
        if (!window.QUICKSITE_CONFIG.keepsMembers) return Promise.resolve(held);
        var turn = ++asked;
        return window.QuickSiteAPI.request('listMyMemberships', 'GET').then(function (res) {
            // Of two changes close together, the last one's answer stands, whichever comes back first.
            if (turn === asked && res && res.ok && res.data && res.data.data) held = res.data.data;
            return held;
        });
    }

    /** One list of the answer, its rows that name a project: the answer is the installation's own user interface's, and nothing checked its rows. */
    function rowsOf(data, list) {
        return (data && Array.isArray(data[list]) ? data[list] : []).filter(function (row) { return row && typeof row.project === 'string'; });
    }

    function byProject(data) {
        var rows = {};
        rowsOf(data, 'memberships').forEach(function (row) { rows[row.project] = row; });
        return rows;
    }

    /**
     * The numbers the menu, the Dashboard and the Project members page show:
     *   - projects, owned: the projects the person belongs to, and those they own;
     *   - invitations, notices: what waits for them; awaitingMe, the two together;
     *   - myRequests: their own requests to join, which wait for somebody else;
     *   - adjudication: the people who wait in the projects where they may read who does;
     *     adjudicationByProject: {project, count} for each project where somebody does;
     *   - total: awaitingMe and adjudication, what the menu's group says.
     * A number that is none counts for zero. The server counts the same for the page's first drawing (AdminRouter::waiting()).
     */
    function countsOf(data) {
        if (!data) return null;
        var told = data.counts || {};
        var n = function (what) { return Number.isInteger(told[what]) && told[what] > 0 ? told[what] : 0; };
        var mine = rowsOf(data, 'memberships');
        var counts = {
            projects: mine.length,
            owned: mine.filter(function (row) { return row.is_owner === true; }).length,
            invitations: n('invitations'),
            myRequests: n('requests'),
            notices: n('notices'),
            adjudication: n('to_decide'),
            adjudicationByProject: rowsOf(data, 'to_decide').map(function (row) {
                return { project: row.project, count: row.requests };
            }),
        };
        counts.awaitingMe = counts.invitations + counts.notices;
        counts.total = counts.awaitingMe + counts.adjudication;
        return counts;
    }

    // Always refresh the text (never leave a stale number behind) and let the
    // hidden attribute — backed by a [hidden] CSS guard — do the hiding.
    function paintOne(id, n) {
        var badge = document.getElementById(id);
        if (!badge) return;
        badge.textContent = String(n);
        badge.hidden = (n === 0);
    }

    // The Members group holds the total; each of its entries holds its own share, so the
    // group says something waits and the entry says where: My memberships what waits for
    // me, Project members the requests waiting for my validation.
    function paintBadge(counts) {
        paintOne('members-nav-badge', counts.total);
        paintOne('members-nav-badge-mine', counts.awaitingMe);
        paintOne('members-nav-badge-queue', counts.adjudication);
        // On a phone the badges sit inside the closed panel, so the menu button says it too.
        var dot = document.getElementById('admin-header-menu-dot');
        if (dot) dot.hidden = (counts.total === 0);
    }

    /** Hand the page's scripts what an answer (a Promise of its data) says, and write the menu's counts. */
    function publish(answer) {
        window.QSMyMemberships = answer.then(byProject);
        window.QSMembershipCounts = answer.then(countsOf);
        window.QSMembershipCounts.then(function (counts) {
            if (counts) paintBadge(counts);
            window.dispatchEvent(new CustomEvent('quicksite:membership-counts-updated', { detail: counts }));
        });
    }

    publish(Promise.resolve(held));
    window.addEventListener('quicksite:memberships-changed', function () { publish(ask()); });
})();
