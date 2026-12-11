/**
 * Sign-in page: sends the username and the password to the account door (signIn) and shows its answer in place.
 *
 * A success has set the session's cookie: the browser forgets the username it kept for this sign-in and goes to the
 * dashboard. A refusal shows the door's sentence (QuickSiteAPI.doorSays) in the page's alert, keeps the username and
 * empties the password.
 *
 * The username a registration or the first run just assigned (QuickSiteAPI.assignedLogin) is shown in the page's
 * note with the warning to save it, and fills the username field.
 *
 * Static structure lives in templates/pages/login.php, which hands the words this file reads. Built with
 * createElement + textContent; no innerHTML.
 */
(function () {
    'use strict';

    var el = window.QSDom.el;
    var SVG_NS = 'http://www.w3.org/2000/svg';

    // ============================================================
    // The alert
    // ============================================================

    function alertBox() {
        return document.getElementById('login-alert');
    }

    function show(message) {
        var box = alertBox();
        if (!box) return;
        box.textContent = message;
        box.hidden = false;
    }

    function clear() {
        var box = alertBox();
        if (!box) return;
        box.textContent = '';
        box.hidden = true;
    }

    // ============================================================
    // The username just assigned
    // ============================================================

    /** The warning triangle beside the note's warning. */
    function _renderWarningIcon() {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('class', 'admin-alert__icon');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('aria-hidden', 'true');
        [
            ['path', { d: 'M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z' }],
            ['line', { x1: '12', y1: '9', x2: '12', y2: '13' }],
            ['line', { x1: '12', y1: '17', x2: '12.01', y2: '17' }],
        ].forEach(function (shape) {
            var part = document.createElementNS(SVG_NS, shape[0]);
            Object.keys(shape[1]).forEach(function (k) { part.setAttribute(k, shape[1][k]); });
            svg.appendChild(part);
        });
        return svg;
    }

    /** The warning: the username is private, and shown here only until a sign-in, for so many hours at most. */
    function _renderAssignedWarning() {
        var hours = window.QuickSiteAPI.assignedLogin.hours;
        return el('p', { class: 'admin-alert__note' }, [
            _renderWarningIcon(),
            el('span', { text: QSPanelWords.t('login.registered.warning', { hours: hours }) }),
        ]);
    }

    /** The username, in the box's highlighted line. */
    function _renderAssignedName(login) {
        return el('p', { class: 'admin-alert__highlight' }, [el('code', { text: login })]);
    }

    function showAssigned(login, field) {
        var box = document.getElementById('login-assigned');
        if (!box) return;
        box.appendChild(el('strong', { text: QSPanelWords.t('login.registered.title') }));
        box.appendChild(el('p', { text: QSPanelWords.t('login.registered.intro') }));
        box.appendChild(_renderAssignedName(login));
        box.appendChild(_renderAssignedWarning());
        box.hidden = false;
        if (field && field.value === '') field.value = login;
    }

    // ============================================================
    // Show / hide the password
    // ============================================================

    function setupPasswordToggle() {
        var input = document.getElementById('password');
        var btn = document.getElementById('password-toggle');
        var eye = document.getElementById('password-eye');
        var eyeOff = document.getElementById('password-eye-off');
        if (!input || !btn || !eye || !eyeOff) return;
        btn.addEventListener('click', function () {
            var reveal = input.type === 'password';
            var label = QSPanelWords.t(reveal ? 'login.hidePassword' : 'login.showPassword');
            input.type = reveal ? 'text' : 'password';
            eye.style.display = reveal ? 'none' : '';
            eyeOff.style.display = reveal ? '' : 'none';
            btn.setAttribute('aria-label', label);
            btn.setAttribute('title', label);
            input.focus();
        });
    }

    // ============================================================
    // Sign in
    // ============================================================

    function setupSignIn() {
        var form = document.getElementById('admin-login-form');
        if (!form) return;
        var loginEl = document.getElementById('username');
        var passwordEl = document.getElementById('password');
        var submit = form.querySelector('button[type="submit"]');
        var busy = false;

        var assigned = window.QuickSiteAPI.assignedLogin.read();
        if (assigned !== '') showAssigned(assigned, loginEl);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;
            busy = true;
            if (submit) submit.disabled = true;
            clear();

            function refused(message) {
                show(message);
                if (passwordEl) {
                    passwordEl.value = '';
                    passwordEl.focus();
                }
                busy = false;
                if (submit) submit.disabled = false;
            }

            window.QuickSiteAPI.accountDoor('signIn', {
                login: loginEl ? loginEl.value : '',
                password: passwordEl ? passwordEl.value : '',
            }).then(function (result) {
                var envelope = (result && result.data) || {};
                if (result && result.ok && envelope.code === 'account.signed_in') {
                    window.QuickSiteAPI.assignedLogin.forget();
                    window.location.href = window.QUICKSITE_CONFIG.adminBase + '/dashboard';
                    return;
                }
                refused(window.QuickSiteAPI.doorSays(result));
            }).catch(function () {
                refused(QSPanelWords.t('common.error'));
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        setupPasswordToggle();
        setupSignIn();
    });
})();
