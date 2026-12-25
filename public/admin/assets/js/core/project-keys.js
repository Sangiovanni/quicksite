/**
 * QSProjectKeys — a project's secrets in the panel: who may set each kind, and the form a set of keys is entered in.
 *
 * TWO KINDS of secret belong to a project, each set by one command: `oauth`, the keys its sign-in uses (the OAuth
 * providers page), and `api`, the keys its APIs ask for (the APIs page). Each kind has two sets, the preview's and the
 * build's. No command answers a secret, only whether one is saved.
 *
 *   WHO        mayInclude()       may this person ask a build or an export to carry the real secrets
 *              kindsIn(build)     the kinds of secret a build says it holds, or null when it does not say
 *              outOfReach(build)  the kinds that keep this person from downloading or deleting it
 *   THE FORM   renderSet(o)       one set: what it is for, what is saved, its fields, Save and the bin
 *              renderSets(sets)   the sets of one thing side by side, one under the other where the room runs out
 *              renderUnreadable(why, file)   what a page says once when the project's keys cannot be read
 *
 * Who may do what decides what a page offers and nothing else: each command checks its caller.
 * Each builder returns ONE element, made with createElement (HTML-in-JS hygiene, CLAUDE.md). Its style is the last part
 * of css/oauth-admin.css.
 *
 * @requires js/core/dom.js (QSDom), js/core/controls.js (QSControls), admin.js (QuickSiteAdmin.canRun) at call time
 */
window.QSProjectKeys = (function () {
    'use strict';

    /** Each kind of secret, and the command that sets it. */
    const COMMANDS = { oauth: 'setOAuthCredentials', api: 'setApiKey' };

    function maySet(kind) {
        return window.QuickSiteAdmin.canRun(COMMANDS[kind]);
    }

    /** May this person ask a build or an export to carry the real secrets? Whoever may set one of the kinds. */
    function mayInclude() {
        return Object.keys(COMMANDS).some(maySet);
    }

    /** The kinds of secret a build says it holds, [] for none; null when it does not say, or names one this list lacks. */
    function kindsIn(build) {
        const said = build.secrets_included;
        return Array.isArray(said) && said.every((kind) => Object.hasOwn(COMMANDS, kind)) ? said : null;
    }

    /**
     * The kinds of secret a finished build holds that this person may not set: with one, downloadBuild and deleteBuild
     * refuse them the build, so no page offers either. A build that does not say what it holds counts as holding every
     * kind, as those commands read it (qs_build_secret_kinds()). One that did not finish answers none: anyone who may
     * build clears it away.
     */
    function outOfReach(build) {
        if (build.complete === false) return [];
        return (kindsIn(build) || Object.keys(COMMANDS)).filter((kind) => !maySet(kind));
    }

    /**
     * One set of keys. A person who may set keys gets its fields, Save and, for a saved one, the bin, which asks first;
     * with none of them, the set only says what is saved.
     *
     * Save and the bin disable themselves while their command runs. A refusal is said beside them; a success empties
     * the fields that hold a secret at once, then the page shows what is saved.
     *
     * @param {Object} o
     * @param {string} o.title
     * @param {string} o.hint             what the set is for
     * @param {string} [o.heading='h3']   the title's element, for its place in the page's outline
     * @param {?Node} [o.state]           what is saved
     * @param {Array<{name: string, label: (string|undefined), secret: (boolean|undefined), value: (string|undefined),
     *        placeholder: (string|undefined)}>} [o.fields]
     *        `name` is what a screen reader says, `label` what is drawn above the field
     * @param {Object} [o.save]           {label, run, done}: `run` is handed the fields' texts in order and answers why
     *        nothing is saved, or '' once it is; `done` follows a success
     * @param {Object} [o.clear]          {label, ask, run, done}: `ask` answers whether to go on
     * @param {string} [o.failed]         what is said of a failure that says nothing itself
     * @returns {HTMLElement}
     */
    function renderSet(o) {
        const el = window.QSDom.el;
        const status = el('span', { class: 'key-set__status', role: 'status', 'aria-live': 'polite' });
        const inputs = (o.fields || []).map((field) => _renderInput(field));
        const actions = [];

        /** Runs a command for a button; the page draws the set again in `done`. */
        async function act(btn, run, done) {
            btn.disabled = true;
            status.textContent = '';
            let why;
            try {
                why = await run();
                if (!why) {
                    inputs.forEach((input) => { if (input.type === 'password') input.value = ''; });
                    await done();
                }
            } catch (e) {
                why = (e && e.message) || o.failed;
            }
            if (!why) return;
            status.textContent = why;
            btn.disabled = false;
        }

        if (o.save) {
            const save = el('button', { type: 'button', class: 'admin-btn admin-btn--primary', text: o.save.label });
            save.addEventListener('click', () => act(save, () => o.save.run(inputs.map((input) => input.value)), o.save.done));
            actions.push(save);
        }
        if (o.clear) {
            const bin = window.QSControls.bin(o.clear.label, async () => {
                if (await o.clear.ask()) await act(bin, o.clear.run, o.clear.done);
            });
            actions.push(bin);
        }

        const parts = [
            el(o.heading || 'h3', { class: 'key-set__title', text: o.title }),
            el('p', { class: 'admin-hint', text: o.hint }),
            o.state || null,
        ];
        inputs.forEach((input, i) => {
            if (o.fields[i].label) parts.push(el('label', { class: 'admin-label', text: o.fields[i].label }));
            parts.push(input);
        });
        if (actions.length > 0) parts.push(el('div', { class: 'key-set__actions' }, actions.concat(status)));
        return el('section', { class: 'key-set' }, parts);
    }

    /**
     * A field of a set. What it holds is its value alone, never an attribute. A secret is typed masked, and
     * `new-password` keeps a browser from offering one it remembers.
     */
    function _renderInput(field) {
        const props = field.secret
            ? { type: 'password', class: 'admin-input', autocomplete: 'new-password' }
            : { type: 'text', class: 'admin-input', autocomplete: 'off', spellcheck: 'false' };
        if (field.placeholder) props.placeholder = field.placeholder;
        props['aria-label'] = field.name;
        const input = window.QSDom.el('input', props);
        input.value = field.value || '';
        return input;
    }

    /**
     * Why the project's keys cannot be read, said once at the head of a page of theirs: `why` is what the page's command
     * answers in `keys_unreadable`, 'closed' or 'not_json'; `file`, the project's file they are kept in.
     */
    function renderUnreadable(why, file) {
        const word = 'common.keysUnreadable.' + (why === 'not_json' ? 'not_json' : 'closed');
        return window.QSDom.el('p', { class: 'admin-hint admin-hint--warning', role: 'alert', text: window.QSPanelWords.t(word, { file: file }) });
    }

    /** The sets of one provider or one API, side by side. */
    function renderSets(sets) {
        return window.QSDom.el('div', { class: 'key-sets' }, sets);
    }

    return { mayInclude: mayInclude, kindsIn: kindsIn, outOfReach: outOfReach, renderSet: renderSet, renderSets: renderSets, renderUnreadable: renderUnreadable };
})();
