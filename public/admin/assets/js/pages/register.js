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

            var password = passwordEl ? passwordEl.value : '';
            if (password !== (confirmEl ? confirmEl.value : '')) {
                QuickSiteUtils.setInlineMessage('register-alert', QSPanelWords.t('register.passwordMismatch'));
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
                settle();
                QuickSiteUtils.setInlineMessage('register-alert', window.QuickSiteAPI.doorSays(result));
            }).catch(function () {
                settle();
                QuickSiteUtils.setInlineMessage('register-alert', QSPanelWords.t('common.error'));
            });
            // The messages after the request: the page works even when the shared helpers did not load.
            QuickSiteUtils.setInlineMessage('register-alert');
        });
    }

    // The form first, then the password's buttons: a page whose shared helpers (core/utils.js) did not load still
    // creates the account.
    document.addEventListener('DOMContentLoaded', function () {
        fillUsernameNotice();
        setupRegister();
        QuickSiteUtils.bindPasswordToggles();
    });
})();
