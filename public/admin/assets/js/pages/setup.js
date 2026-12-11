/**
 * First-run page: asks the account door for the setup key, shows where its file is, and sends the form to the door
 * (firstRun).
 *
 * As the page opens: the door writes the key (setupKey) and answers the file's path, counted from the secure folder;
 * the page shows it and opens the form. The door answering that the first run is over sends the browser to the login
 * page; any other answer is said in the page's alert, and the form stays closed (no key, nothing to check).
 *
 * On submit: the repeated password is compared here (a mismatch is said and nothing is sent). A success keeps the
 * assigned username in this browser (QuickSiteAPI.assignedLogin), for the login page to show, and goes there. A
 * refusal shows the door's sentence (QuickSiteAPI.doorSays).
 *
 * Static structure lives in templates/pages/setup.php, which hands the words this file reads. Built with
 * createElement + textContent; no innerHTML.
 */
(function () {
    'use strict';

    var el = window.QSDom.el;

    function toLogin() {
        window.location.href = window.QUICKSITE_CONFIG.adminBase + '/login';
    }

    // ============================================================
    // The alert
    // ============================================================

    function alertBox() {
        return document.getElementById('setup-alert');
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
    // The form's controls: closed until the key is written
    // ============================================================

    function setControls(form, enabled) {
        Array.prototype.forEach.call(form.elements, function (control) {
            control.disabled = !enabled;
        });
    }

    // ============================================================
    // The username notice: how long the browser keeps the username
    // ============================================================

    function fillUsernameNotice() {
        var body = document.querySelector('[data-username-notice-body]');
        if (!body) return;
        body.textContent = QSPanelWords.t('register.usernameNotice.body', {
            hours: window.QuickSiteAPI.assignedLogin.hours,
        });
    }

    // ============================================================
    // Where the key is
    // ============================================================

    /** The key file's path, counted from the secure folder. */
    function _renderKeyFile(file) {
        return el('code', { text: String(file || '') });
    }

    function showKeyFile(file) {
        var box = document.getElementById('setup-key-where');
        var line = box ? box.querySelector('[data-setup-key-file]') : null;
        if (!box || !line) return;
        QSDom.clear(line);
        QSPanelWords.parts('setup.tokenWhere.file', { file: _renderKeyFile(file) }).forEach(function (part) {
            line.appendChild(typeof part === 'string' ? document.createTextNode(part) : part);
        });
        box.hidden = false;
    }

    function requestKey(form) {
        setControls(form, false);
        window.QuickSiteAPI.accountDoor('setupKey', {}).then(function (result) {
            var envelope = (result && result.data) || {};
            if (result && result.ok && envelope.code === 'account.setup_key_written') {
                showKeyFile((envelope.data || {}).file);
                setControls(form, true);
                return;
            }
            if (envelope.code === 'account.first_run_over') {
                toLogin();
                return;
            }
            show(window.QuickSiteAPI.doorSays(result));
        }).catch(function () {
            show(QSPanelWords.t('common.error'));
        });
    }

    // ============================================================
    // Show / hide a password: each button names the input it reveals
    // ============================================================

    function setupPasswordToggles() {
        document.querySelectorAll('[data-password-toggle]').forEach(function (btn) {
            var input = document.getElementById(btn.getAttribute('data-password-toggle'));
            var eye = btn.querySelector('[data-eye="show"]');
            var eyeOff = btn.querySelector('[data-eye="hide"]');
            if (!input || !eye || !eyeOff) return;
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
        });
    }

    // ============================================================
    // Create the first account
    // ============================================================

    function setupFirstRun(form) {
        var keyEl = document.getElementById('setup_token');
        var nameEl = document.getElementById('name');
        var passwordEl = document.getElementById('password');
        var confirmEl = document.getElementById('password_confirm');
        var submit = form.querySelector('button[type="submit"]');
        var busy = false;

        function settle() {
            busy = false;
            if (submit) submit.disabled = false;
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;
            clear();

            var password = passwordEl ? passwordEl.value : '';
            if (password !== (confirmEl ? confirmEl.value : '')) {
                show(QSPanelWords.t('setup.passwordMismatch'));
                return;
            }

            busy = true;
            if (submit) submit.disabled = true;

            window.QuickSiteAPI.accountDoor('firstRun', {
                key: keyEl ? keyEl.value.trim() : '',
                display_name: nameEl ? nameEl.value : '',
                password: password,
            }).then(function (result) {
                var envelope = (result && result.data) || {};
                if (result && result.ok && envelope.code === 'account.created') {
                    window.QuickSiteAPI.assignedLogin.keep((envelope.data || {}).login);
                    toLogin();
                    return;
                }
                show(window.QuickSiteAPI.doorSays(result));
                settle();
            }).catch(function () {
                show(QSPanelWords.t('common.error'));
                settle();
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('admin-setup-form');
        fillUsernameNotice();
        setupPasswordToggles();
        if (!form) return;
        setupFirstRun(form);
        requestKey(form);
    });
})();
