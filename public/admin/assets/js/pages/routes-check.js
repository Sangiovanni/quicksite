/**
 * The routes page (templates/routes-check.php): nginx, the panel's entry, nobody signed in.
 *
 * Asks each address the page lists (data-check) from the browser, where a visitor's request goes. An address answers
 * when its response is 204 and carries the header the page names (public/init.php sends it only from the entry point
 * the address belongs to). Every one answers: the browser goes on to the page's data-continue. One does not: each row
 * shows its state, with the one hint that fits, and the button asks again.
 *
 * Every word is in the page: this script only asks, shows and hides.
 */
(function () {
    'use strict';

    var root = document.getElementById('routes-check');
    if (!root) return;

    var wait = document.getElementById('routes-check-wait');
    var failed = document.getElementById('routes-check-failed');
    var again = document.getElementById('routes-check-again');
    var rows = Array.prototype.slice.call(root.querySelectorAll('[data-check]'));
    var header = root.getAttribute('data-header');
    var target = root.getAttribute('data-continue');
    var projects = root.getAttribute('data-projects');

    function ask(row) {
        return fetch(row.getAttribute('data-check'), { method: 'GET', cache: 'no-store', credentials: 'same-origin' })
            .then(function (response) {
                return response.status === 204 && response.headers.get(header) === '1';
            })
            .catch(function () {
                return false;
            });
    }

    function show(row, ok) {
        var states = row.querySelectorAll('[data-state]');
        for (var i = 0; i < states.length; i++) {
            states[i].hidden = states[i].getAttribute('data-state') !== (ok ? 'ok' : 'missing');
        }
    }

    // The hint that tells the whole story, when one does: only the project routes are missing (the named location),
    // or only a project's files are (a second server block answers them itself).
    function hint(answers) {
        var missing = rows.filter(function (row, i) { return !answers[i]; });
        var which = '';
        if (missing.length > 0 && missing.every(function (row) { return row.getAttribute('data-route') === projects; })) {
            var pages = missing.some(function (row) { return row.getAttribute('data-kind') === 'page'; });
            which = pages ? 'project' : 'files';
        }
        var hints = root.querySelectorAll('[data-hint]');
        for (var i = 0; i < hints.length; i++) {
            hints[i].hidden = hints[i].getAttribute('data-hint') !== which;
        }
    }

    function run() {
        wait.hidden = false;
        failed.hidden = true;
        if (again) again.disabled = true;
        Promise.all(rows.map(ask)).then(function (answers) {
            if (answers.every(Boolean)) {
                window.location.replace(target);
                return;
            }
            rows.forEach(function (row, i) { show(row, answers[i]); });
            hint(answers);
            wait.hidden = true;
            failed.hidden = false;
            if (again) again.disabled = false;
        });
    }

    if (again) again.addEventListener('click', run);
    run();
})();
