/**
 * Self-registration page: sends the public name and the password to the account door (register) and shows its answer
 * in place.
 *
 * The repeated password is compared here: a mismatch is said and nothing is sent. A success keeps the assigned
 * username in this browser (QuickSiteAPI.assignedLogin), for the login page to show, and goes there. A refusal shows
 * the door's sentence (QuickSiteAPI.doorSays) in the page's alert.
 *
 * Static structure lives in templates/pages/register.php, which hands the words this file reads. Built with
 * createElement + textContent; no innerHTML.
 */
(function () {
    'use strict';

    // ============================================================
    // The alert
    // ============================================================

    function alertBox() {
        return document.getElementById('register-alert');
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
    // Register
    // ============================================================

    function setupRegister() {
        var form = document.getElementById('admin-register-form');
        if (!form) return;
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
                show(QSPanelWords.t('register.passwordMismatch'));
                return;
            }

            busy = true;
            if (submit) submit.disabled = true;

            window.QuickSiteAPI.accountDoor('register', {
                display_name: nameEl ? nameEl.value : '',
                password: password,
            }).then(function (result) {
                var envelope = (result && result.data) || {};
                if (result && result.ok && envelope.code === 'account.registered') {
                    window.QuickSiteAPI.assignedLogin.keep((envelope.data || {}).login);
                    window.location.href = window.QUICKSITE_CONFIG.adminBase + '/login';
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
        fillUsernameNotice();
        setupPasswordToggles();
        setupRegister();
    });
})();
