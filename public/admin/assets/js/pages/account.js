/**
 * My Account page — the signed-in account's own self-service.
 *
 * Every operation is one of the account door's (QuickSiteAPI.accountDoor): the
 * sessions' list (listSessions), the password change (changePassword), Sign out
 * everywhere (signOutEverywhere) and the deletion (deleteAccount). Each acts only on
 * the caller, and the door re-verifies the current password: the client-side checks
 * here exist to give a fast, honest answer, never as the gate. A refusal is said in
 * the panel's words (QuickSiteAPI.doorSays), this page's own for a wrong password.
 *
 * The template draws a part only while the user interface offers its operation; a
 * part that is not drawn has no element here, and its setup does nothing.
 *
 * Built with QSDom.el + named _render* helpers (one Element each) per the
 * CLAUDE.md HTML-in-JS hygiene rule. No innerHTML string-glueing.
 * Static structure lives in templates/pages/account.php, which hands the words
 * this file reads (QSPanelWords, each by its key's whole path).
 */
(function () {
    'use strict';

    var CFG = window.QS_ACCOUNT_CONFIG || {};
    var el = window.QSDom.el;
    var clearNode = window.QSDom.clear;

    /** One operation of the account door: a promise of {ok, status, data}, never a rejection. */
    function door(name, fields) {
        return window.QuickSiteAPI.accountDoor(name, fields);
    }

    /** The sentence for an answer of the door: `own` maps a code to this page's own word's key. */
    function says(res, own) {
        return window.QuickSiteAPI.doorSays(res, own);
    }

    function codeOf(res) {
        return (res && res.data && res.data.code) || '';
    }

    function toast(message, type) {
        if (window.QuickSiteUtils && typeof window.QuickSiteUtils.showToast === 'function') {
            window.QuickSiteUtils.showToast(message, type || 'info');
        }
    }

    /** Send the browser to the login page — the only sane place after a session ends. */
    function toLogin() {
        window.location.href = CFG.loginUrl || '/admin/login';
    }

    // ============================================================
    // Shared pieces
    // ============================================================

    /**
     * A question in the panel's one confirm (QuickSiteUtils.confirm): its title, what it shows (body), Cancel and the
     * verb. `act` runs on the verb with the question open: true closes it, {ok: false, message} keeps it open showing
     * those words. Answers whether it was done.
     */
    function ask(title, body, verb, danger, act) {
        return QuickSiteUtils.confirm('', {
            title: title,
            body: body,
            confirmText: verb,
            type: danger ? 'danger' : 'info',
            action: act,
        });
    }

    /** One project standing between the caller and deleting their account. */
    function _renderBlockerRow(project) {
        var count = (typeof project.member_count === 'number')
            ? QSPanelWords.count('account.delete.membersCount', project.member_count)
            : null;
        return el('li', { class: 'account-blocker' }, [
            el('strong', { text: window.QuickSiteAdmin.projectLabel(project.project || '?', project.name) }),
            count ? el('span', { class: 'admin-hint', text: count }) : null,
        ]);
    }

    /** The whole "you still own these" panel, or nothing when there are none. */
    function _renderBlockers(projects) {
        var list = el('ul', { class: 'account-blocker-list' });
        projects.forEach(function (p) { list.appendChild(_renderBlockerRow(p)); });
        return el('div', { class: 'admin-alert admin-alert--warning' }, [
            el('strong', { text: QSPanelWords.t('account.delete.soleOwnerTitle') }),
            list,
            el('p', { class: 'admin-hint', text: QSPanelWords.t('account.delete.soleOwnerHint') }),
        ]);
    }

    function showBlockers(projects) {
        var host = document.getElementById('account-delete-blockers');
        if (!host) return;
        clearNode(host);
        if (projects && projects.length) {
            host.appendChild(_renderBlockers(projects));
        }
    }

    // ============================================================
    // Sessions
    // ============================================================

    /** A name the door gives (a browser, a system), or the word for unknown when it gives none. */
    function nameText(value) {
        return (typeof value === 'string' && value !== '') ? value : QSPanelWords.t('account.sessions.unknown');
    }

    /** A time the door gives, in seconds since 1970, as a date and a time in the panel's language. */
    function timeText(seconds) {
        if (typeof seconds !== 'number' || !(seconds > 0)) return QSPanelWords.t('account.sessions.unknown');
        return QSPanelWords.date(seconds * 1000, {
            year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit'
        });
    }

    /** The mark of the session this page was opened in. */
    function _renderCurrentMark() {
        return el('span', { class: 'badge badge--info', text: QSPanelWords.t('account.sessions.current') });
    }

    /** One session: its browser (and the mark when it is this one), its system, when it signed in and was last used. */
    function _renderSessionRow(session) {
        return el('tr', null, [
            el('td', null, [
                nameText(session.browser),
                session.current ? ' ' : null,
                session.current ? _renderCurrentMark() : null,
            ]),
            el('td', { text: nameText(session.system) }),
            el('td', null, [el('small', { text: timeText(session.signed_in_at) })]),
            el('td', null, [el('small', { text: timeText(session.last_used_at) })]),
        ]);
    }

    /** The sessions' table, in the order the door gives them (this one first), in the panel's one table scroller. */
    function _renderSessionsTable(sessions) {
        var head = el('thead', null, [
            el('tr', null, [
                el('th', { text: QSPanelWords.t('account.sessions.columns.browser') }),
                el('th', { text: QSPanelWords.t('account.sessions.columns.system') }),
                el('th', { text: QSPanelWords.t('account.sessions.columns.signedIn') }),
                el('th', { text: QSPanelWords.t('account.sessions.columns.lastUsed') }),
            ])
        ]);
        var body = el('tbody');
        sessions.forEach(function (s) { body.appendChild(_renderSessionRow(s || {})); });
        return window.QSDom.tableWrapper(el('table', { class: 'admin-table' }, [head, body]));
    }

    /** A line in the list's place: while it loads, when there is none, or the refusal. */
    function _renderSessionsLine(text) {
        return el('p', { class: 'admin-hint', text: text });
    }

    /** Ask the door for the account's sessions and draw them (the part is drawn only while listSessions is offered). */
    function loadSessions() {
        var host = document.getElementById('account-sessions-list');
        if (!host) return;
        clearNode(host);
        host.appendChild(_renderSessionsLine(QSPanelWords.t('common.loading')));
        door('listSessions', {}).then(function (res) {
            clearNode(host);
            var sessions = res && res.ok && res.data && res.data.data && res.data.data.sessions;
            if (!res || !res.ok || !Array.isArray(sessions)) {
                host.appendChild(_renderSessionsLine(says(res)));
                return;
            }
            host.appendChild(sessions.length
                ? _renderSessionsTable(sessions)
                : _renderSessionsLine(QSPanelWords.t('account.sessions.none')));
        });
    }

    // ============================================================
    // Change password
    // ============================================================

    function setupChangePassword() {
        var btn = document.getElementById('btn-change-password');
        if (!btn) return;

        btn.addEventListener('click', function () {
            var currentEl = document.getElementById('account-current-password');
            var newEl = document.getElementById('account-new-password');
            var confirmEl = document.getElementById('account-confirm-password');
            var current = currentEl ? currentEl.value : '';
            var next = newEl ? newEl.value : '';
            var repeat = confirmEl ? confirmEl.value : '';

            if (current === '' || next === '') {
                toast(QSPanelWords.t('account.password.required'), 'warning');
                return;
            }
            if (next !== repeat) {
                toast(QSPanelWords.t('account.password.mismatch'), 'warning');
                return;
            }
            if (next === current) {
                toast(QSPanelWords.t('account.password.sameAsOld'), 'warning');
                return;
            }

            btn.disabled = true;
            door('changePassword', { current_password: current, new_password: next }).then(function (res) {
                btn.disabled = false;
                if (res && res.ok) {
                    if (currentEl) currentEl.value = '';
                    if (newEl) newEl.value = '';
                    if (confirmEl) confirmEl.value = '';
                    toast(QSPanelWords.t('account.password.changedMsg'), 'success');
                    // The other sessions have ended: the list says what is left.
                    loadSessions();
                    return;
                }
                // A wrong current password leaves this session as it is: the user
                // stays on this page and sees the refusal (and a wait it started).
                toast(says(res, { 'account.password_refused': 'account.password.wrongCurrent' }),
                    (res && res.status === 429) ? 'warning' : 'error');
            });
        });
    }

    // ============================================================
    // Sign out everywhere
    // ============================================================

    function setupLogoutEverywhere() {
        var btn = document.getElementById('btn-logout-everywhere');
        if (!btn) return;

        btn.addEventListener('click', function () {
            ask(
                QSPanelWords.t('account.sessions.confirmTitle'),
                [el('p', { text: QSPanelWords.t('account.sessions.confirmBody') })],
                QSPanelWords.t('account.sessions.submit'), false,
                async function () {
                    var res = await door('signOutEverywhere', {});
                    if (res && res.ok) {
                        toast(QSPanelWords.t('account.sessions.doneMsg'), 'success');
                        toLogin();
                        return true;
                    }
                    // The session is already gone: the login page is the right destination all the same.
                    if (res && res.status === 401 && codeOf(res) === 'access.not_recognized') {
                        toLogin();
                        return true;
                    }
                    return { ok: false, message: says(res) };
                }
            );
        });
    }

    // ============================================================
    // Delete account
    // ============================================================

    function setupDeleteAccount() {
        var btn = document.getElementById('btn-delete-account');
        if (!btn) return;

        btn.addEventListener('click', function () {
            var passwordEl = document.getElementById('account-delete-password');
            var typedEl = document.getElementById('account-delete-typed');
            var password = passwordEl ? passwordEl.value : '';
            var typed = typedEl ? typedEl.value.trim() : '';

            if (password === '') {
                toast(QSPanelWords.t('account.delete.needsPassword'), 'warning');
                return;
            }
            // The typed confirmation is the USERNAME — the one string only this
            // account's owner has in mind, and one that cannot be clicked through
            // the way a checkbox can. The page does not hold it, so this only
            // checks something was typed: the door compares it, together with
            // the password, and a wrong one of either is refused the same way.
            if (typed === '') {
                toast(QSPanelWords.t('account.delete.needsTyped'), 'warning');
                return;
            }

            ask(
                QSPanelWords.t('account.delete.confirmTitle'),
                [el('p', { text: QSPanelWords.t('account.delete.confirmBody') })],
                QSPanelWords.t('account.delete.submit'), true,
                async function () {
                    var res = await door('deleteAccount', { password: password, login: typed });
                    if (res && res.ok) {
                        toast(QSPanelWords.t('account.delete.doneMsg'), 'success');
                        toLogin();
                        return true;
                    }
                    // 409 account.sole_owner names the projects that block the
                    // deletion — list them instead of leaving the user to guess.
                    var data = (res && res.data && res.data.data) || {};
                    if (res && res.status === 409 && codeOf(res) === 'account.sole_owner' && Array.isArray(data.owned_projects)) {
                        showBlockers(data.owned_projects);
                    }
                    return { ok: false, message: says(res, { 'account.password_refused': 'account.delete.wrongCredentials' }) };
                }
            );
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        loadSessions();
        setupChangePassword();
        setupLogoutEverywhere();
        setupDeleteAccount();
    });
})();
