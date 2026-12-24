/**
 * QSWorkflowRunner — a workflow's run on one project, shared by the pages that run one (the visual editor's Workflows, the
 * Dashboard's New Project dialog).
 * It draws nothing and knows no page: what it has to say goes through what the page hands it.
 *
 * forProject(project, word) answers a runner on that project, whatever project the page itself is on: each request it
 * makes, and the place it keeps a stopped run's rest in, name the one it was given. word(name, params) reads a word of the
 * panel's `preview` section by its name; a few counted words are read there by their whole path (QSPanelWords), so a page
 * hands those words to its scripts.
 *
 *   prepare(run, kept)      the run's phases asked for, into run.plan; kept (readKept()): a kept rest, put back where it stopped
 *   runPhases(run, each, changed)   each phase resolved as it is reached and given to each(k, phase), which answers its
 *                           outcome: {} when it is done, {stop, phase, from, resolved} when the run stops there. changed() is
 *                           called when a phase ends. Answers null, or where the run stopped: {index, outcome}
 *   executeSteps(steps, hooks)      a phase's steps, one at a time; what it answers (of the step that stopped it, its command,
 *                           status, code and words) and the hooks are at the function
 *   keepRemainder(run, k, outcome, requests)   what a stopped run did not reach, kept in this browser for this account and
 *                           this project, without a secret in it; readKept() and clearKept() read it and forget it
 *   typedAgain(kept, value) a kept rest with the secrets it was kept without put back, value(i, name) being what was typed
 *                           for step i. A step still short of one is never sent: the run stops there, its reason 'secret'
 *   startAllowance(run)     null when the write rate lets the run start, else {counted, plan} for rateRefusalWords()
 *   fetchPlan(), fetchPhase(), planRun(), countedSteps()   the pieces a page that draws the plan needs
 *
 * run is the page's own object. The runner reads its workflowId, params, label, swaps (the pictures brought in by link, {})
 * and first, the phase it starts at: 0, or a kept rest's own phase. It writes its plan, index and states, which the page gives
 * it empty ([], 0, []).
 *
 * shownParams(step) is a step's parameters as a page may draw them. A secret (a key, a password, a token) is neither
 * drawn nor kept: which parameters carry one is the server's one list, `help`'s `secret` mark, which the page's
 * configuration holds (QUICKSITE_CONFIG.secretParameters), with the other parameters of those commands (plainParameters).
 * A command the page's person cannot run, one an AI invented among them, takes nothing the page can judge: its step is
 * drawn and kept by its name alone, and the run passes over it. shownCommand(step) is that name.
 */
(function () {
    'use strict';

    /** What a secret reads as where a step is drawn. */
    var HIDDEN = '••••••';
    // A text shorter than this cannot be told from a word: a kept request that holds it is kept.
    var SECRET_TEXT_MIN = 6;
    var LOST_WORD_MIN = 12;
    /** What a step is made of. A field beside these, in a step that takes a secret, is one an AI put in the wrong place. */
    var STEP_FIELDS = ['command', 'name', 'method', 'params', 'abortOnFail', 'retryOn', 'maxRetries', 'retryDelayMs', 'typeAgain', 'lost'];
    /** The parameters of those commands that hold a list and no secret; in any other, a list is a value in the wrong place. */
    var PLAIN_LISTS = ['queryParams', 'pathParams'];

    /**
     * What is kept and drawn of a plain parameter's text, null when it is of no shape the parameter takes: `origin` is an
     * address up to its server, and any other is an id, a word or a number, with no white space and no colon in it.
     */
    function _plain(name, value) {
        var text = String(value);
        if (name === 'origin' && !/\s/.test(text)) {
            var server = /^https?:\/\/[^\/?#@]+/i.exec(text);
            return server ? server[0] : null;
        }
        return /^[^\s:]{0,200}$/.test(text) ? value : null;
    }

    /** Every text and number a value holds, however deep, as texts. */
    function _texts(value) {
        if (value === null || value === undefined) return [];
        if (typeof value !== 'object') return [String(value)];
        return Object.values(value).reduce(function (all, part) { return all.concat(_texts(part)); }, []);
    }

    /** Every name a value holds its parts under, however deep: a key can be typed as one. */
    function _names(value) {
        if (value === null || typeof value !== 'object') return [];
        return (Array.isArray(value) ? [] : Object.keys(value)).concat(Object.values(value).reduce(function (all, part) { return all.concat(_names(part)); }, []));
    }

    /** The long words of some texts: what may be a key among them. */
    function _longWords(texts) {
        return texts.reduce(function (all, text) { return all.concat(text.split(/[^A-Za-z0-9_.-]+/)); }, [])
            .filter(function (word) { return word.length >= LOST_WORD_MIN; });
    }

    /**
     * A step of a command that takes a secret, taken apart; null for any other step. CLOSED BY DEFAULT: an AI writes steps,
     * and one it wrote wrong is the very one that stops a run. So only what the server's lists know and do not call a
     * secret is `plain`; `secrets` are the listed ones it has; anything else in it, whatever its name or its place, is
     * `lost`: neither kept nor drawn, nor asked for again. The command's name is read loosely (a blank, another case, a
     * path before it), since a browser and a server may still run it. A page without the lists knows no parameter.
     *
     * `here`: the step is one of the project and the account this page is of, whose commands it knows. One that is none of
     * them cannot run, and nothing says what it carries, so all it carries is `lost`.
     */
    function _takenApart(step, here) {
        var config = window.QUICKSITE_CONFIG || {};
        var lists = config.secretParameters;
        var named = String((step && (step.command || step.name)) || '');
        var flat = named.toLowerCase().replace(/[^a-z0-9]/g, '');
        var command = !lists ? named : Object.keys(lists).filter(function (name) { return flat.indexOf(name.toLowerCase()) !== -1; })[0];
        var unknown = command === undefined && here && _cannotRun(named);
        if (command === undefined && !unknown) return null;
        var object = step.params !== null && typeof step.params === 'object' && !Array.isArray(step.params);
        var params = object ? step.params : {};
        var secret = unknown ? [] : lists ? lists[command] : Object.keys(params);
        var known = unknown ? [] : (config.plainParameters || {})[command] || [];
        var words = named.split(/[^A-Za-z0-9_]+/).filter(Boolean);
        var apart = { command: unknown ? words[0] || '' : command, unknown: !!unknown, plain: {}, secrets: [],
            // What stands in the command beside its name is in the wrong place too.
            lost: (object ? [] : _texts(step.params).concat(_names(step.params))).concat(unknown ? words.slice(1)
                : words.join(' ').toLowerCase().replace(command.toLowerCase(), '').split(' ').filter(Boolean)) };
        Object.keys(params).forEach(function (name) {
            var value = params[name];
            var listed = secret.indexOf(name) !== -1 || known.indexOf(name) !== -1;
            if (listed && _texts(value).concat(_names(value)).join('') === '') apart.plain[name] = value;
            else if (secret.indexOf(name) !== -1) apart.secrets.push(name);
            else if (listed && PLAIN_LISTS.indexOf(name) !== -1) apart.plain[name] = value;
            else if (listed && typeof value !== 'object' && _plain(name, value) !== null) apart.plain[name] = _plain(name, value);
            else apart.lost = apart.lost.concat(_texts(value), _names(value), name);
        });
        Object.keys(step).forEach(function (field) {
            if (STEP_FIELDS.indexOf(field) === -1) apart.lost = apart.lost.concat(_texts(step[field]), _names(step[field]));
        });
        // An HTTP method is a short word.
        if (step.method !== undefined && !/^[A-Za-z]{3,7}$/.test(String(step.method))) apart.lost = apart.lost.concat(_texts(step.method));
        return apart;
    }

    /**
     * Whether this page's person cannot run a command: the list QuickSiteAdmin.canRun() reads, the name read loosely (a path
     * around it). A page without the list says no.
     */
    function _cannotRun(command) {
        var commands = ((window.QUICKSITE_CONFIG || {}).access || {}).commands;
        return Array.isArray(commands) && commands.length > 0 && !command.split('/').some(function (part) { return commands.indexOf(part.trim()) !== -1; });
    }

    function shownParams(step) {
        var apart = _takenApart(step, true);
        if (!apart) return Object.assign({}, step.params);
        var shown = Object.assign({}, apart.plain);
        apart.secrets.forEach(function (name) { shown[name] = HIDDEN; });
        if (apart.lost.length > 0) shown['…'] = HIDDEN;
        return shown;
    }

    /** A step's command as a page may draw it: its name alone, where something stands beside it. */
    function shownCommand(step) {
        var apart = _takenApart(step, true);
        return apart ? apart.command : String(step.command || step.name || '');
    }

    /**
     * A step without its secrets, each named in typeAgain: {name, text}, text false for one typed as JSON. One that held
     * something no list knows is marked `lost`: it cannot be taken up again, and the run stops before it.
     */
    function _withoutSecrets(step, here) {
        var apart = _takenApart(step, here);
        if (!apart) return step;
        var kept = { command: apart.command, params: apart.plain };
        if (/^[A-Za-z]{3,7}$/.test(String(step.method))) kept.method = step.method;
        if (step.abortOnFail === true) kept.abortOnFail = true;
        ['maxRetries', 'retryDelayMs'].forEach(function (field) { if (typeof step[field] === 'number') kept[field] = step[field]; });
        if (Array.isArray(step.retryOn)) kept.retryOn = step.retryOn.filter(function (status) { return typeof status === 'number'; });
        var secret = ((window.QUICKSITE_CONFIG || {}).secretParameters || {})[apart.command] || [];
        kept.typeAgain = (Array.isArray(step.typeAgain) ? step.typeAgain : []).filter(function (field) {
            return field && secret.indexOf(field.name) !== -1 && apart.secrets.indexOf(field.name) === -1;
        }).map(function (field) {
            return { name: field.name, text: field.text !== false };
        }).concat(apart.secrets.map(function (name) {
            return { name: name, text: typeof step.params[name] !== 'object' };
        }));
        if (apart.lost.length > 0 || step.lost === true) kept.lost = true;
        return kept;
    }

    /**
     * The texts of a step that must stand nowhere else: `sure`, its secrets, whole, and each long word a secret's command holds
     * in the wrong place; `maybe`, each long word that may be a key or any word: a part of a secret (a key after its scheme), a
     * name in one, and what a command nobody can run holds.
     */
    function _secretTexts(step, here) {
        var apart = _takenApart(step, here);
        if (!apart) return { sure: [], maybe: [] };
        var whole = apart.secrets.reduce(function (all, name) { return all.concat(_texts(step.params[name])); }, []);
        var names = apart.secrets.reduce(function (all, name) { return all.concat(_names(step.params[name])); }, []);
        var lost = _longWords(apart.lost);
        return {
            sure: whole.filter(function (text) { return text.length >= SECRET_TEXT_MIN; }).concat(apart.unknown ? [] : lost),
            maybe: _longWords(whole.concat(names)).concat(lost)
        };
    }

    /** Whether a value holds one of the texts given, however deep. */
    function _holds(value, texts) {
        return _texts(value).some(function (held) {
            return texts.some(function (text) { return held.indexOf(text) !== -1; });
        });
    }

    /**
     * A rest as it is kept: its steps without their secrets, and without a request that repeats one of them or one of
     * `ran`, the steps already done (a person who asks an AI to save a key writes it in the request). Null when a
     * parameter of the run is itself one: without it the later phases would be planned on its default, so nothing is kept.
     * A word that may be one costs a request, never the rest.
     */
    function _keptWithoutSecrets(kept, ran, here) {
        var steps = Array.isArray(kept.steps) ? kept.steps : [];
        var texts = steps.concat(ran).map(function (step) { return _secretTexts(step, here); });
        var all = function (kind) { return texts.reduce(function (list, one) { return list.concat(one[kind]); }, []); };
        if (_holds(kept.params, all('sure'))) return null;
        var any = all('sure').concat(all('maybe'));
        return Object.assign({}, kept, {
            requests: Object.fromEntries(Object.entries(kept.requests || {}).filter(function (entry) { return !_holds(entry[1], any); })),
            steps: steps.length > 0 ? steps.map(function (step) { return _withoutSecrets(step, here); }) : null
        });
    }

    /** Where an account's kept steps for a project live in the browser. */
    function _restName(project) {
        var base = (window.QuickSiteStorageKeys || {}).aiKeptSteps;
        var api = window.QuickSiteAPI;
        var account = (api && typeof api.getWriteRate === 'function') ? api.getWriteRate().account : '';
        return base && account && project ? base + ':' + account + ':' + project : null;
    }

    /** Whether a project is the one this page is of: the commands the page knows are those its person may run there. */
    function _isHere(project) {
        return !!project && project === (window.QUICKSITE_CONFIG || {}).currentProject;
    }

    /** The rest kept under a name, or null. One that still holds a secret, kept by an earlier version, is written again without. */
    function _readRest(name) {
        var text = localStorage.getItem(name);
        var kept = JSON.parse(text || 'null');
        if (!kept || typeof kept.workflowId !== 'string' || typeof kept.phase !== 'number') return null;
        var clean = _keptWithoutSecrets(kept, [], name === _restName((window.QUICKSITE_CONFIG || {}).currentProject));
        if (!clean) localStorage.removeItem(name);
        else if (JSON.stringify(clean) !== text) localStorage.setItem(name, JSON.stringify(clean));
        return clean;
    }

    // Every rest this browser keeps, of any account and any project, is read once a page; one nothing can read is taken away.
    (function () {
        var base = (window.QuickSiteStorageKeys || {}).aiKeptSteps;
        if (!base || !(window.QUICKSITE_CONFIG || {}).secretParameters) return;
        try {
            Object.keys(localStorage).forEach(function (name) {
                if (name.indexOf(base + ':') !== 0) return;
                var rest = null;
                try { rest = _readRest(name); } catch (_e) { /* no rest */ }
                if (!rest) localStorage.removeItem(name);
            });
        } catch (_e) { /* storage unavailable: nothing is kept in it */ }
    }());

    function forProject(project, _t) {
        if (typeof project !== 'string' || !project) throw new Error('A workflow needs a project');
        var api = window.QuickSiteAPI;

        /** Commands of a list that count against the write rate. */
        function _countedSteps(commands) {
            var n = 0;
            for (var i = 0; i < commands.length; i++) {
                var name = commands[i].command || commands[i].name;
                if (!api || typeof api.countsAsWrite !== 'function' || api.countsAsWrite(name)) n++;
            }
            return n;
        }

        /**
         * Whether a run of `counted` write steps can start against the windows as
         * they stand. A window shorter than the wait limit never stops a run: each
         * of its waits is short. A longer one lets the run start when it has room,
         * or when the one wait the run needs from it (until its reset) fits the
         * limit; otherwise the run waits for its reset ('wait') — unless even a full
         * window cannot hold the run ('never'), which is offered in parts: `fitsNow`
         * write steps can run at once.
         *
         * @returns {{start: boolean, reason?: string, needs: number, left: number, backAt?: number,
         *            fitsNow?: number, window?: object}}
         */
        function _planRun(counted, rate) {
            var limitMs = Math.max(0, Number(rate.waitSeconds) || 0) * 1000;
            var now = Date.now();
            var plan = { start: true, needs: counted, left: Infinity, fitsNow: Infinity };
            var waitUntil = 0;
            var never = null;
            for (var i = 0; i < rate.windows.length; i++) {
                var w = rate.windows[i];
                plan.left = Math.min(plan.left, w.remaining);
                var periodMs = w.period * 1000;
                var firstWait = Math.max(0, w.resetAt - now);
                var shortWindow = periodMs <= limitMs;
                var capacity = shortWindow ? Infinity : (firstWait <= limitMs ? w.remaining + w.max : w.remaining);
                plan.fitsNow = Math.min(plan.fitsNow, capacity);
                if (counted <= w.remaining || shortWindow) continue;
                if (firstWait <= limitMs && counted <= w.remaining + w.max) continue;
                if (counted <= w.max) {
                    waitUntil = Math.max(waitUntil, w.resetAt);
                } else if (!never) {
                    never = w;
                }
            }
            if (plan.left === Infinity) plan.left = counted;
            if (never) {
                plan.start = false;
                plan.reason = 'never';
                plan.window = never;
                plan.backAt = waitUntil || never.resetAt;
            } else if (waitUntil > 0) {
                plan.start = false;
                plan.reason = 'wait';
                plan.backAt = waitUntil;
            }
            return plan;
        }

        /** Count the known steps together, then count each phase again when it runs. */
        function startAllowance(run) {
            var rate = api.getWriteRate();
            var counted = 0;
            run.plan.slice(run.first).forEach(function (phase) {
                if (!phase.ai || phase.kept) counted += _countedSteps(phase.steps || []);
            });
            if (rate.windows.length === 0 || counted === 0) return null;
            var plan = _planRun(counted, rate);
            return plan.start || (plan.reason === 'never' && plan.fitsNow > 0) ? null : { counted, plan };
        }

        /** The first steps of a list holding at most `writes` counted ones. */
        function _firstPart(commands, writes) {
            var taken = 0;
            var i = 0;
            for (; i < commands.length; i++) {
                var name = commands[i].command || commands[i].name;
                var counts = !api || typeof api.countsAsWrite !== 'function' || api.countsAsWrite(name);
                if (counts && taken >= writes) break;
                if (counts) taken++;
            }
            return i;
        }

        /**
         * Run one phase's steps, one at a time. Returns {ok, fail, stoppedAt, reason, command, status, code, error, ran}:
         * stoppedAt is the first step not done (-1 when every step ran), reason 'rate' (the allowance), 'parts' (a run in
         * parts), 'abort' (a failing step marked abortOnFail: command names it, and status, code and error are its answer's
         * HTTP status, its code and its words; when no answer came, status is 0, code is api.js's own, client.network_error,
         * and the step may have been done all the same. A page decides on status and code; error is only shown), 'secret' (a
         * step kept without its secret, which nobody typed again: command names it, error says so) or 'user' (the parts offer
         * declined, or stopped() answered true); ran[i] is true for a step that succeeded.
         *
         * hooks, each optional: status(message, kind) a sentence to show, kind 'warning' when it refuses the phase;
         * confirm(message, options) asks whether to run it in parts (none: no); prepare() before the first step;
         * progress(i, total) as step i starts; update(i, state, detail) its state, 'running', 'retry', 'ok' or 'error';
         * afterStep(i, result) after one that succeeded; stopped() is asked before each step and during a wait.
         */
        async function executeSteps(steps, hooks = {}) {
            var noop = function () {};
            var opts = Object.assign({ status: noop, confirm: function () { return false; }, prepare: noop,
                progress: noop, update: noop, afterStep: noop, stopped: function () { return false; } }, hooks);
            var out = { ok: 0, fail: 0, stoppedAt: -1, reason: '', command: '', status: 0, code: '', error: '', ran: [] };
            var rate = (api && typeof api.getWriteRate === 'function') ? api.getWriteRate() : { windows: [], waitSeconds: 0 };
            var counted = _countedSteps(steps);
            var keepAfter = null;
            if (rate.windows.length > 0 && counted > 0) {
                var plan = _planRun(counted, rate);
                if (!plan.start && (plan.reason === 'wait' || plan.fitsNow <= 0)) {
                    var waitMsg = _rateRefusalWords(counted, plan);
                    opts.status(waitMsg, 'warning');
                    out.stoppedAt = 0;
                    out.reason = 'rate';
                    return out;
                }
                if (!plan.start) {
                    // More than a whole window: never in one go. Offered in parts.
                    var fits = _firstPart(steps, plan.fitsNow);
                    var neverMsg = _t('aiToolsRateNeverOneGo', {
                        needs: QSPanelWords.number(counted),
                        max: QSPanelWords.number(plan.window.max),
                        period: api.periodText(plan.window.period)
                    });
                    var partsMsg = QSPanelWords.count('preview.workflowsRateRunInParts', fits,
                        { rest: QSPanelWords.number(steps.length - fits) });
                    var go = await opts.confirm(neverMsg + ' ' + partsMsg, { confirmText: _t('aiToolsRateRunPart') });
                    if (!go) {
                        opts.status(neverMsg);
                        out.stoppedAt = 0;
                        out.reason = 'user';
                        return out;
                    }
                    keepAfter = fits;
                }
            }

            opts.prepare();

            var last = keepAfter !== null ? keepAfter : steps.length;
            for (var j = 0; j < last; j++) {
                if (opts.stopped()) {
                    out.stoppedAt = j;
                    out.reason = 'user';
                    break;
                }
                opts.progress(j, steps.length);
                var update = opts.update.bind(null, j);
                if (steps[j].lost && noCommand(steps[j])) {
                    // It would fail, here as in a run nothing stopped: it is not sent, and the others go on.
                    out.fail++;
                    update('error', lostWords(steps[j]));
                    if (steps[j].abortOnFail !== true) continue;
                    out.stoppedAt = j;
                    out.reason = 'abort';
                    out.command = steps[j].command;
                    out.status = 0;
                    out.code = '';
                    out.error = lostWords(steps[j]);
                    break;
                }
                if ((steps[j].typeAgain || []).length > 0 || steps[j].lost) {
                    out.stoppedAt = j;
                    out.reason = 'secret';
                    out.command = steps[j].command || steps[j].name || '';
                    out.error = steps[j].lost ? lostWords(steps[j])
                        : _t('workflowsStepWaitsSecret', { command: out.command, name: steps[j].typeAgain[0].name });
                    update('error', out.error);
                    break;
                }
                update('running');
                var result;
                try {
                    result = await _executeWithRetries(steps[j], update, opts.stopped);
                    // The write rate refused this step: wait it out when the wait fits
                    // the limit (then the same step again), else stop here.
                    while (result.rateLimited && result.retryAfter <= rate.waitSeconds && !(opts.stopped())) {
                        await _waitWithCountdown(result.retryAfter, opts.status, opts.stopped);
                        if (opts.stopped()) break;
                        update('running');
                        result = await _executeWithRetries(steps[j], update, opts.stopped);
                    }
                } catch (e) {
                    result = { ok: false, error: (e && e.message) || String(e) };
                }
                if (result.stopped || (result.rateLimited && opts.stopped())) {
                    out.stoppedAt = j;
                    out.reason = 'user';
                    break;
                }
                if (result.rateLimited) {
                    out.stoppedAt = j;
                    out.reason = 'rate';
                    update('error', result.error || '');
                    break;
                }
                if (result.ok) {
                    out.ok++;
                    out.ran[j] = true;
                    update('ok', result.message || '');
                    opts.afterStep(j, result);
                    continue;
                }
                out.fail++;
                update('error', result.error || '');
                if (steps[j].abortOnFail === true) {
                    out.stoppedAt = j;
                    out.reason = 'abort';
                    out.command = steps[j].command || steps[j].name || '';
                    out.status = result.status || 0;
                    out.code = result.code || '';
                    out.error = result.error || '';
                    break;
                }
            }
            if (out.stoppedAt < 0 && keepAfter !== null && keepAfter < steps.length) {
                out.stoppedAt = keepAfter;
                out.reason = 'parts';
            }
            return out;
        }

        /** A whole number of a step's option, kept to the schema's range, its default when absent or out of it. */
        function _stepOption(value, min, max, fallback) {
            var n = Number(value);
            return Number.isInteger(n) && n >= min && n <= max ? n : fallback;
        }

        /**
         * One step, sent again while its answer's status is one its retryOn lists: up to maxRetries times
         * (default 3, at most 10), retryDelayMs apart (default 1000, 100 to 30000) — the row says so.
         */
        async function _executeWithRetries(step, update, stopped) {
            var result = await _executeOneCommand(step);
            var retryOn = Array.isArray(step.retryOn) ? step.retryOn.map(Number) : [];
            if (retryOn.length === 0) return result;
            var max = _stepOption(step.maxRetries, 1, 10, 3);
            var delay = _stepOption(step.retryDelayMs, 100, 30000, 1000);
            var attempt = 0;
            while (!result.ok && !result.rateLimited && attempt < max && retryOn.indexOf(result.status) !== -1) {
                if (stopped()) return { stopped: true };
                attempt++;
                update('retry', _t('aiToolsStepRetry', {
                    attempt: QSPanelWords.number(attempt), max: QSPanelWords.number(max),
                    seconds: QSPanelWords.number(delay / 1000), error: result.error || ''
                }));
                await new Promise(function (resolve) { setTimeout(resolve, delay); });
                if (stopped()) return { stopped: true };
                update('running');
                result = await _executeOneCommand(step);
            }
            if (!result.ok && !result.rateLimited && attempt > 0) {
                result.error = QSPanelWords.count('preview.workflowsStepFailedAfterRetries', attempt, { error: result.error || '' });
            }
            return result;
        }

        /** Wait `seconds`, reporting the countdown. */
        function _waitWithCountdown(seconds, status, stopped) {
            var end = Date.now() + Math.max(0, seconds) * 1000;
            return new Promise(function (resolve) {
                var tick = function () {
                    var left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
                    status(_t('aiToolsRateWaiting', { wait: api.waitText(left) }));
                    if (left <= 0 || stopped()) {
                        resolve();
                        return;
                    }
                    setTimeout(tick, 1000);
                };
                tick();
            });
        }

        /**
         * One step, through the panel's API client (the project marker, the write
         * allowance kept current). A refusal by the write rate is reported as such,
         * with the server's wait, so the run can wait it out or stop; every answer
         * carries its HTTP status, which a step's retryOn reads.
         */
        async function _executeOneCommand(cmd) {
            var commandName = cmd.command || cmd.name;
            if (!commandName) return { ok: false, status: 0, error: _t('workflowsStepMissingCommand') };
            var res = await api.requestWorkflowStep(cmd, project);
            var data = res.data || {};
            if (res.status === 429 && data.code === 'quota.rate_limited') {
                return {
                    ok: false,
                    status: res.status,
                    rateLimited: true,
                    retryAfter: Number(data.data && data.data.retry_after) || 0,
                    error: data.message || ('HTTP ' + res.status)
                };
            }
            var isSuccess = res.ok && ((data.status >= 200 && data.status < 300) || data.success === true);
            if (!isSuccess) {
                return { ok: false, status: res.status, code: data.code, error: data.error || data.message || ('HTTP ' + res.status) };
            }
            return { ok: true, status: res.status, message: data.message || '', data: data };
        }

        /**
         * Why a run cannot start now: what it needs and what is left, two counted sentences (either count may be 1), then
         * when enough is back.
         */
        function _rateRefusalWords(counted, plan) {
            return QSPanelWords.count('preview.workflowsRateRunNeeds', counted) + ' '
                + QSPanelWords.count('preview.workflowsRateLeft', plan.left, {
                    time: api.clockText(plan.backAt),
                    wait: api.waitText((plan.backAt - Date.now()) / 1000)
                });
        }

        /**
         * The workflow endpoint (workflow-generate-steps), through the panel's one POST to the admin helpers
         * (QuickSiteAPI.postHelper): the request's data on success; a refusal thrown in the server's words, or as the
         * run's plan changed (the server's 409 with planChanged).
         */
        function workflowRequest(id, body) {
            return api.postHelper('workflow-generate-steps', Object.assign({ workflowId: id }, body), project).then(function (answer) {
                if (answer.body && answer.body.planChanged === true) throw _planChangedError();
                if (!answer.ok) throw new Error(answer.message);
                return answer.data;
            });
        }

        /** The run's phases, every one resolved against the project as it is now. */
        function fetchPlan(id, params) {
            return workflowRequest(id, { params: params }).then(function (data) {
                return Array.isArray(data.phases) ? data.phases : [];
            });
        }

        /**
         * Phase k resolved now. extra: {prompt: true} an AI phase's prompt, {answer: [...]} its AI's commands,
         * and in a run {key} the phase's key as the run's plan has it: the server refuses the request when
         * it now plans another phase there (_planChangedError()). The plan is never sent: the server
         * resolves every phase itself.
         */
        function fetchPhase(id, params, k, extra) {
            return workflowRequest(id, Object.assign({ params: params, phase: k }, extra || {})).then(function (data) {
                if (!data.phase) throw new Error(_t('workflowsNoSuchPhase'));
                return data.phase;
            });
        }

        /** The run's plan changed under it (the server's 409, or a kept rest whose phase moved): the run stops there. */
        function _planChangedError() {
            var err = new Error(_t('aiToolsPlanChanged'));
            err.planChanged = true;
            return err;
        }

        /** The run's phases, into run.plan; resume, a kept rest (readKept()), is put back in the phase it stopped in. */
        async function prepare(run, resume) {
            var keptSteps = resume && resume.steps;
            var plan = await workflowRequest(run.workflowId, {
                params: run.params,
                resumed: resume ? true : undefined,
                keptCommands: keptSteps ? keptSteps.map(function (step) { return step.command || step.name; }) : undefined
            });
            run.plan = Array.isArray(plan.phases) ? plan.phases : [];
            run.index = run.first;
            // A kept rest resumes only where its phase still is: a fresh plan with another phase there
            // (or none) is the plan changed. A rest kept without its phase's key resumes as it was.
            if (resume && typeof resume.phaseKey === 'string'
                    && (!run.plan[run.first] || run.plan[run.first].key !== resume.phaseKey)) {
                throw _planChangedError();
            }
            // Kept steps take the place of their phase's steps: the rest of the phase they stopped in.
            if (keptSteps && run.plan[run.first]) {
                var steps = keptSteps.map(function (step, index) {
                    return Object.assign({}, step, {
                        method: plan.keptMethods[index],
                        pathParams: plan.keptPathParams[index]
                    });
                });
                run.plan[run.first] = Object.assign({}, run.plan[run.first],
                    { steps: steps, effects: resume.effects || [], kept: true });
            }
        }

        /**
         * The run's phases in order, each resolved when the run reaches it (the first is the plan's own, since nothing has
         * run since it was made) and given to performPhase(k, phase), up to the one that answers a stop.
         */
        async function runPhases(run, performPhase, onState) {
            for (var k = run.first; k < run.plan.length; k++) {
                run.index = k;
                var phase = k === run.first ? run.plan[k] : await fetchPhase(run.workflowId, run.params, k, { key: run.plan[k].key });
                run.plan[k] = phase;
                run.states[k] = 'current';
                var outcome = await performPhase(k, phase);
                if (outcome.stop) {
                    run.states[k] = 'stopped';
                    onState();
                    return { index: k, outcome: outcome };
                }
                run.states[k] = 'done';
                onState();
            }
            return null;
        }

        /** The rest of a run stopped in phase k, kept for later. Returns the steps of that phase that are kept. */
        function keepRemainder(run, k, outcome, requests) {
            // The steps of this phase not run, when it ran (or was resolved for running); else the run
            // resumes by resolving this phase again.
            var steps = outcome.resolved ? (outcome.phase.steps || []).slice(outcome.from) : [];
            var resumeAt = steps.length > 0 ? k : (outcome.resolved ? k + 1 : k);
            if (resumeAt < run.plan.length) {
                var planned = run.plan.reduce(function (all, phase) { return all.concat(phase.steps || []); }, outcome.phase.steps || []);
                _writeKept(_keptWithoutSecrets({
                    workflowId: run.workflowId,
                    label: run.label,
                    params: run.params,
                    requests: Object.assign({}, requests),
                    phase: resumeAt,
                    phaseKey: run.plan[resumeAt].key,
                    phaseTitle: run.plan[resumeAt].title,
                    steps: steps.length > 0 ? steps : null,
                    effects: steps.length > 0 ? (outcome.phase.effects || []).slice(outcome.from) : null,
                    later: run.plan.slice(resumeAt + 1).map(function (p) { return p.title; }),
                    swaps: run.swaps
                }, planned, _isHere(project)));
            }
            return steps;
        }

        /** Whether a kept step marked `lost` is one of a command its person cannot run here. */
        function noCommand(step) {
            return _isHere(project) && _cannotRun(String(step.command || ''));
        }

        /** Why a kept step marked `lost` is not taken up again. */
        function lostWords(step) {
            return _t(noCommand(step) ? 'workflowsStepNoCommand' : 'workflowsStepLost', { command: String(step.command || step.name || '') });
        }

        /** Where this account's kept steps for this project live in the browser. */
        function _keptKey() {
            return _restName(project);
        }

        /**
         * The kept rest ({workflowId, label, params, requests, phase, phaseTitle, steps, effects, later,
         * swaps, savedAt}), or null. A step kept without a secret says which in its typeAgain (typedAgain()).
         */
        function _readKept() {
            var key = _keptKey();
            if (!key) return null;
            try {
                return _readRest(key);
            } catch (_e) {
                return null;
            }
        }

        /** A kept rest with the secrets typed again: value(i, name) answers what was typed for step i, undefined for nothing. */
        function typedAgain(kept, value) {
            return Object.assign({}, kept, { steps: kept.steps && kept.steps.map(function (step, i) {
                var params = Object.assign({}, step.params);
                var missing = (step.typeAgain || []).filter(function (field) {
                    var typed = value(i, field.name);
                    if (typed !== undefined) params[field.name] = typed;
                    return typed === undefined;
                });
                return Object.assign({}, step, { params: params, typeAgain: missing });
            }) });
        }

        function _writeKept(kept) {
            var key = _keptKey();
            if (!key || !kept) return;
            try {
                localStorage.setItem(key, JSON.stringify(Object.assign({ savedAt: Date.now() }, kept)));
            } catch (_e) { /* storage unavailable: the rest is not kept */ }
        }

        function _clearKept() {
            var key = _keptKey();
            if (!key) return;
            try { localStorage.removeItem(key); } catch (_e) { /* ignore */ }
        }

        return { prepare, runPhases, executeSteps, fetchPlan, fetchPhase, keepRemainder,
            readKept: _readKept, clearKept: _clearKept, typedAgain, lostWords, startAllowance, planRun: _planRun, countedSteps: _countedSteps, rateRefusalWords: _rateRefusalWords };
    }

    window.QSWorkflowRunner = { forProject, shownParams, shownCommand };
}());
