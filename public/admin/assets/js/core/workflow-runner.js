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
 *   prepare(run, kept)      the run's phases asked for, into run.plan, and the workflows it leaves out, into run.leftOut; kept (readKept()):
 *                           a kept rest, put back where it stopped
 *   leftOutWords(leftOut)   what a run leaves out, a sentence for each reason; none for a run that leaves nothing out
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
 * In any other command a secret is told by the name it stands under, at any depth (secretNames, the names the command log
 * hides): it alone is taken out, at its own place, and the rest of its parameter is kept and drawn (_hiddenPlaces()); where
 * another step repeats it, it is taken out too, and the one field fills both (_withoutRepeats()).
 * A command the page's person cannot run, one an AI invented among them, takes nothing the page can judge: its step is
 * drawn and kept by its name alone, and the run passes over it. shownCommand(step) is that name, and shownAddress(address)
 * an address of a step as a page may draw it elsewhere. isSecretName(name) is the reader of those names, for a page that meets one
 * elsewhere: true for each on a page without the list.
 */
(function () {
    'use strict';

    /** What a secret reads as where a step is drawn. */
    var HIDDEN = '••••••';
    // A text shorter than this cannot be told from a word: a kept request that holds it is kept.
    var SECRET_TEXT_MIN = 6;
    var LOST_WORD_MIN = 12;
    /** What a step is made of. A field beside these, in a step that takes a secret, is one an AI put in the wrong place. */
    var STEP_FIELDS = ['command', 'name', 'method', 'params', 'abortOnFail', 'retryOn', 'maxRetries', 'retryDelayMs', 'typeAgain', 'repeats', 'lost'];
    /** The parameters of those commands that hold a list and no secret; in any other, a list is a value in the wrong place. */
    var PLAIN_LISTS = ['queryParams', 'pathParams'];
    /** What a step's own fields say of its run, and nothing of what its command is given: not looked into. */
    var RUN_FIELDS = ['command', 'name', 'method', 'abortOnFail', 'maxRetries', 'retryDelayMs', 'typeAgain', 'repeats', 'lost'];
    /** The names of what holds a value by its name, a header or a part of an address, however an AI calls it. */
    var MAP_NAME = /^(\w*headers?|query(_?params?|_?string)?|path_?params)$/i;
    /** Those a command has: written as one text, nothing in it can be told. */
    var MAPS = ['headers', 'queryParams', 'pathParams'];
    /** In a list of them, the fields that hold one's name, and the fields that hold its value (`content`, in a map alone). */
    var PAIR_NAMES = ['name', 'key', 'header', 'field', 'param'];
    var PAIR_VALUES = ['value', 'val', 'default', 'defaultValue', 'example', 'examples', 'const'];
    /** A yes or a no, as a text or as a number. */
    var YES_OR_NO = /^(true|false|yes|no|on|off|0|1)$/i;
    /** What an example writes in the place of a value, a scheme before it or not: `:token`, `{token}`, `{{token}}`, `${token}`, `<token>`, `YOUR_KEY`. */
    var PLACEHOLDER = /^(\w{1,10} )?(:[A-Za-z_]{1,40}|\$?\{\{?\s*[A-Za-z_.:-]{1,40}\s*\}?\}|<[A-Za-z_ .-]{1,40}>|\[[A-Za-z_ .-]{1,40}\]|%[A-Za-z_.-]{1,40}%|your[_ -][A-Za-z_ -]{1,40})$/i;
    /** The word a schema gives for what a field takes: `password: "string"`. */
    var TYPE_WORD = /^(string|number|integer|boolean|array|object|null|file)$/i;
    /** What a schema says of a field beside its type; its default, its example and its value are read for a key (PAIR_VALUES). */
    var SCHEMA_FIELD = /^(type|name|in|format|title|description|required|nullable|deprecated|readOnly|writeOnly|enum|items|properties|additionalProperties|pattern|(min|max)(imum|Length|Items|Properties)?)$/;
    /** A key's scheme, before it. */
    var SCHEME = /^(bearer|basic|digest|token|apikey)\s+(?=\S{6})/i;
    /** In an address, what stands before a `=` is a name up to this many characters; past it, a code (some hosts write one, then the picture's size). */
    var ADDRESS_NAME_MAX = 200;
    /** A text long enough, or mixed enough, to be searched for in another step, where a word would be found by chance. */
    var KEY_LIKE = /^(?=.*\d)(?=.*[A-Za-z]).{12,}$|^\S{20,}$/;
    /**
     * An API's `auth` says where a key is found, never what it is. The fields the server reads there (QS_API_AUTH_KEYS), each with
     * the shape of what it takes (ApiEndpointManager::validateAuth()); `type` and the two sources are made of its lists
     * (_keySources()). A value of another shape may be the key itself. A name in an answer, or a storage's, is short.
     */
    var ANSWER_PATH = /^[\w$@\[\]-]{1,40}(\.[\w$@\[\]-]{1,40})*$/;
    var AUTH_FIELDS = {
        refreshEndpoint: /^@[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+$/,
        refreshTokenBodyField: ANSWER_PATH,
        responseTokenPath: ANSWER_PATH,
        responseRefreshTokenPath: ANSWER_PATH
    };
    /** Where a command takes an `auth` it keeps the known fields of alone (qs_api_auth_known()); a star, a list's number. */
    var AUTH_PLACES = {
        addApi: ['auth'],
        editApi: ['auth', 'addEndpoint.auth', 'editEndpoint.updates.auth', 'renameEndpoint.updates.auth', 'endpoints.*.auth']
    };
    var CSRF_FIELDS = { from: /^cookie:[^\s;,=]{1,100}$/, to: /^header:[A-Za-z0-9!#$%&'*+.^_`|~-]{1,100}$/ };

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

    // What the names are read with, made once from the page's list; everything is one where a browser cannot read them.
    var _namesRead = { source: '', with: null };

    /** Whether a name is one a secret stands under (the server's one list, QS_SECRET_NAMES); each is on a page without it. */
    function _isSecretName(name) {
        var source = (window.QUICKSITE_CONFIG || {}).secretNames;
        if (typeof source !== 'string' || source === '') return true;
        if (_namesRead.source !== source) {
            var read;
            try { read = new RegExp(source, 'i'); } catch (_e) { read = /^/; }
            _namesRead = { source: source, with: read };
        }
        return _namesRead.with.test(String(name));
    }

    /** Whether a text is only the mark of a value to come. */
    function _isMark(value) {
        return typeof value === 'string' && (PLACEHOLDER.test(value.trim()) || value.trim() === HIDDEN);
    }

    // What says where a key is found, made once from the page's lists.
    var _sourcesRead = null;

    /**
     * The server's lists of what says where a key is found (QUICKSITE_CONFIG.keySources), each as what recognizes it: `word`, a
     * word of an `auth`, in any letter case; `fields`, those the server reads, by their shape; `input`, a resolver's input that
     * names where it is read (`query:token`); `said`, the fields a description adds to an `auth`, by the kind of what stands there.
     * A page without the lists recognizes nothing.
     */
    function _keySources() {
        var lists = (window.QUICKSITE_CONFIG || {}).keySources || {};
        if (_sourcesRead && _sourcesRead.of === lists) return _sourcesRead;
        var one = function (words) {
            words = words.filter(function (word) { return /^\w+$/.test(word); });
            return words.length > 0 ? '(' + words.join('|') + ')' : '(?!)';
        };
        var places = Object.values(lists.locations || {}).reduce(function (all, some) { return all.concat(some); }, []);
        var stored = one(places.filter(function (place) { return place !== 'header'; })) + ':\\S{1,100}';
        var word = new RegExp('^' + one([].concat(lists.types || [], lists.words || [], lists.saidWords || [])) + '$', 'i');
        _sourcesRead = {
            of: lists, word: word, said: lists.said || {},
            input: new RegExp('^' + one(lists.inputs || []) + ':[\\w.\\[\\]-]{1,60}$'),
            fields: Object.assign({
                type: word,
                tokenSource: new RegExp('^(' + stored + (places.indexOf('header') !== -1 ? "|header:[A-Za-z0-9!#$%&'*+.^_`|~-]{1,100}" : '') + ')$'),
                refreshTokenSource: new RegExp('^' + stored + '$')
            }, AUTH_FIELDS)
        };
        return _sourcesRead;
    }

    /** Whether a text holds a long piece with a figure in it, or one longer than a word: a key may be written in it. */
    function _hasLongPiece(text) {
        return text.split(/[^A-Za-z0-9]+/).some(function (piece) { return (piece.length >= 8 && /\d/.test(piece)) || piece.length >= 30; });
    }

    /** Whether what stands under a secret's name is none: empty, a yes or a no. */
    function _saysNothing(value) {
        if (value !== null && typeof value === 'object') return _texts(value).concat(_names(value)).join('') === '';
        return value === null || value === undefined || String(value).trim() === '' || YES_OR_NO.test(String(value).trim());
    }

    /** A part of an address as it was before it was written in one. */
    function _unescaped(text) {
        try { return decodeURIComponent(text.replace(/\+/g, ' ')); } catch (_e) { return text; }
    }

    /** Whether a text of one piece begins as an address does: a scheme, a slash, or a query. */
    function _readsAsAddress(text) {
        return /^([a-z][a-z0-9+.-]*:)?\/|^[^=\[\]"'?]*\?/i.test(text);
    }

    /** Whether a value declares a field as a schema does: its type, and nothing a schema has not. */
    function _declares(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value)
            && _texts(value.type).length > 0 && _texts(value.type).every(function (type) { return TYPE_WORD.test(type); })
            && Object.keys(value).every(function (name) { return SCHEMA_FIELD.test(name) || PAIR_VALUES.indexOf(name) !== -1; });
    }

    /**
     * What of an address is a secret, null for nothing: a name and a password before its server, and each value its query, its
     * fragment or its last part holds under a secret's name (an address inside a value read as one). `listed`: the parameter
     * is one that takes an address, so a text badly written is read as one too; any other text is read only when it is of one
     * piece and begins as an address.
     */
    function _secretsOfAddress(text, listed, depth) {
        var address = text.trim();
        if (!listed && (/\s/.test(address) || !_readsAsAddress(address))) return null;
        var found = [];
        var before = /^([a-z][a-z0-9+.-]*:)?([\/\\]*)([^\/\\?#]*)/i.exec(address);
        var at = before[3].lastIndexOf('@');
        var whole = listed || before[2].length > 1;
        // name@server alone, with no scheme and no slash, is a person's address; mailto: says so.
        if (at !== -1 && whole && before[3].slice(0, at) !== HIDDEN && !/^mailto:$/i.test(before[1] || '') && (before[1] || before[2] || before[3].slice(0, at).indexOf(':') !== -1)) {
            found.push(before[3].slice(0, at), before[3].slice(before[3].indexOf(':') + 1, at));
        } else if (at === -1 && whole && address.indexOf('@') !== -1 && /^[^\[:]*:(?![\d{:]|$)/.test(before[3])) {
            // A password with a sign of the address's own in it: what follows its colon is no port.
            found.push(address.slice(before[0].length - before[3].length, address.lastIndexOf('@')));
        }
        address.split(/[?#&;]/).forEach(function (part, i) {
            var pair = i === 0 ? part.slice(part.lastIndexOf('/') + 1) : part;
            var equals = pair.indexOf('=');
            if (equals < 1) return;
            var value = _unescaped(pair.slice(equals + 1));
            var name = pair.slice(0, equals);
            if (equals <= ADDRESS_NAME_MAX && (_isSecretName(name) || _isSecretName(_unescaped(name)))) {
                if (!_saysNothing(value) && !_isMark(value)) found.push(pair.slice(equals + 1), value);
            } else if ((depth || 0) < 3) {
                found = found.concat(_secretsOfAddress(value, false, (depth || 0) + 1) || []);
            }
        });
        return found.length > 0 ? found : null;
    }

    /** An address of a step as a page may draw it: whole, or up to its query where that holds a secret, or not at all. */
    function shownAddress(address) {
        if (_secretsOfAddress(String(address), true) === null) return address;
        var plain = String(address).trim().split(/[?#;]/)[0];
        return /^([a-z][a-z0-9+.-]*:)?\/\/[^\/:@]+(:\d+)?(\/[^@=]*)?$/i.test(plain) ? plain + '?' + HIDDEN : HIDDEN;
    }

    /**
     * An address with dots in the place of each secret in it, what a picture's link is remembered by; null when one cannot be told
     * apart from the rest of it.
     */
    function maskedAddress(address) {
        var secrets = _secretsOfAddress(String(address), true);
        if (secrets === null) return address;
        var masked = secrets.filter(Boolean).sort(function (a, b) { return b.length - a.length; }).reduce(function (text, secret) {
            return text.split(secret).join(HIDDEN);
        }, String(address));
        return _secretsOfAddress(masked, true) === null ? masked : null;
    }

    /** What a page's list by command says of one: its names, or none. */
    function _listed(lists, command) {
        var list = (lists || {})[command];
        return Array.isArray(list) ? list : [];
    }

    /**
     * Where, in a step whose command takes no secret, one was typed all the same: [{path, value, texts, names, address}], the
     * names and the numbers that lead to each from the step, what stands there, its texts that are the secret, and whether it is
     * an address that holds one. `typeAgain`: what the step waits for already, whose places are empty.
     *
     * CLOSED BY DEFAULT: everything the step holds is looked into, but what the server's list calls content (contentPlaces): the
     * names in it are the author's own, and it goes on a page anybody reads. Elsewhere what stands under a secret's name is one,
     * a list or a group whole, unless it is empty, a yes or a no, a mark to fill or a type (_declares()); and in an address,
     * _secretsOfAddress(). What says where a key is found is none (_keySources()): an API's `auth`, by its fields, and a
     * resolver's input that names a part of the page's address. On a page without the names, each name is one.
     */
    function _hiddenPlaces(step, typeAgain) {
        var config = window.QUICKSITE_CONFIG || {};
        if (!step) return [];
        // A command written with a path around it is still that command.
        var parts = String(step.command || step.name || '').split('/').map(function (part) { return part.trim(); });
        var of = function (lists) { return parts.reduce(function (list, part) { return list.length > 0 ? list : _listed(lists, part); }, []); };
        var content = of(config.contentPlaces);
        var addresses = of(config.addressParameters);
        var waits = _asked(typeAgain).map(function (field) { return JSON.stringify(field.path); });
        var places = [];
        var hide = function (path, value, texts, address) {
            places.push({ path: path, value: value, texts: texts || _texts(value), names: _names(value), address: address === true });
        };
        var isContent = function (names) { return content.indexOf(names.join('.')) !== -1 || content.indexOf('*.' + names[names.length - 1]) !== -1; };
        var takesAddress = function (names) { return names.length > 0 && addresses.indexOf(names[0]) !== -1; };
        // `names` leads to the value from the command's parameters, a list's numbers left out; `among`, a map (MAP_NAME) is above
        // it; `named`, what it declares bears a secret's name.
        var look = function (value, path, names, among, named) {
            if (value === null || value === undefined || typeof value === 'boolean') return;
            if (typeof value !== 'object') {
                var text = String(value);
                var secret = heldInText(text, path, names, among);
                if (secret) hide(path, value, secret);
                else {
                    secret = _secretsOfAddress(text, takesAddress(names));
                    if (secret) hide(path, value, [text].concat(secret), true);
                }
                return;
            }
            if (Array.isArray(value)) {
                // A header as a list of two, its name and its value.
                if (among && value.length === 2 && typeof value[0] === 'string' && _isSecretName(value[0]) && !isNone(value[1])) hide(path.concat(1), value[1]);
                else value.forEach(function (part, i) { look(part, path.concat(i), names, among, named); });
                return;
            }
            var held = Object.keys(value);
            // A name with its value written in it cannot be named to be typed again: what holds it goes whole.
            if (held.some(function (name) { return /[:=]\s*\S/.test(name) && _isSecretName(name) && !isContent(names.concat(name)); })) {
                hide(path, value, _texts(value).concat(held));
                return;
            }
            var values = among ? PAIR_VALUES.concat('content') : PAIR_VALUES;
            var called = named || PAIR_NAMES.some(function (name) { return typeof value[name] === 'string' && _isSecretName(value[name]); });
            var paired = among && values.some(function (name) { return !_saysNothing(value[name]) || waits.indexOf(JSON.stringify(path.concat(name))) !== -1; });
            held.forEach(function (name) {
                var part = value[name], at = path.concat(name), inside = names.concat(name);
                if (isContent(inside)) return;
                if (name === 'auth') lookAuth(part, at);
                else if (name === 'key' && paired && typeof part === 'string') return;
                else if (_isSecretName(name) || (called && values.indexOf(name) !== -1)) {
                    if (isNone(part) || (names.join('.') === 'resolver.inputs' && _keySources().input.test(String(part)))) return;
                    // A field declared by that name, or an address by one (`tokenUrl`), is looked into, its default a secret.
                    if (_declares(part) || (/ur[il]$/i.test(name) && /^(https?:)?\/\//i.test(String(part)))) look(part, at, inside, among, true);
                    else hide(at, part);
                } else if (MAPS.indexOf(name) !== -1 && typeof part !== 'object' && !_saysNothing(part)) hide(at, part);
                else look(part, at, inside, among || MAP_NAME.test(name), called && (name === 'schema' || name === 'items'));
            });
        };
        var isNone = function (value) { return _saysNothing(value) || _isMark(value) || (typeof value === 'string' && TYPE_WORD.test(value)); };
        // `known`, the fields that may stand there, each with its shape; `said`, those a description adds, each with its kind.
        var lookAuth = function (auth, path, known, said) {
            var lists = _keySources();
            var top = !known;
            if (isNone(auth) || (top && typeof auth === 'string' && lists.word.test(auth.trim()))) return;
            if (top && typeof auth === 'string' && /^\s*\{/.test(auth)) {
                // The object written as a text: nothing of it is hidden when nothing in it would be.
                var read;
                try { read = JSON.parse(auth); } catch (_e) { read = undefined; }
                var before = places.length;
                if (read !== undefined) lookAuth(read, path);
                if (places.splice(before).length > 0 || read === undefined) hide(path, auth);
                return;
            }
            var names = typeof auth === 'object' && !Array.isArray(auth) ? Object.keys(auth) : null;
            if (!names || names.some(function (name) { return /[:=]\s*\S/.test(name); })) {
                hide(path, auth, _texts(auth).concat(names || []));
                return;
            }
            known = known || lists.fields;
            said = said || lists.said;
            names.forEach(function (name) {
                var value = auth[name], at = path.concat(name);
                var kind = Object.prototype.hasOwnProperty.call(said, name) ? said[name] : '';
                if (isNone(value)) return;
                if (name === 'csrf' && top) lookAuth(value, at, CSRF_FIELDS, {});
                else if (Object.prototype.hasOwnProperty.call(known, name)) { if (typeof value !== 'string' || !known[name].test(value)) hide(at, value); }
                else if (kind === 'flows' && typeof value === 'object' && !Array.isArray(value)) {
                    // Each flow by its name, with the same fields.
                    Object.keys(value).forEach(function (flow) {
                        if (lists.word.test(flow)) lookAuth(value[flow], at.concat(flow), {}, said);
                        else if (!_saysNothing(value[flow])) hide(at.concat(flow), value[flow]);
                    });
                } else if (kind === 'sentence' && !_texts(value).concat(_names(value)).some(_hasLongPiece)) look(value, at, [name], false);
                else if (!(kind === 'word' && typeof value === 'string' && lists.word.test(value.trim()))
                    && !(kind === 'header' && typeof value === 'string' && /^[A-Za-z][A-Za-z0-9_-]{0,39}$/.test(value) && !_hasLongPiece(value))
                    && !(kind === 'address' && typeof value === 'string' && /^(https?:\/)?\/\S+$/i.test(value) && _secretsOfAddress(value, true) === null)) hide(at, value);
            });
        };
        // What of a text that is no address is a secret: null, or the texts to look for elsewhere.
        var heldInText = function (text, path, names, among) {
            if (takesAddress(names)) return null;
            if (/^\s*[\[{]/.test(text)) {
                // JSON written as a text is read as what it says; where it is none (cut short, another writing), an object of it
                // by its names.
                var said;
                try { said = JSON.parse(text); } catch (_e) { said = undefined; }
                if (said === undefined && /^[\s\[]*\{\s*["'\w]/.test(text) && (text.match(/["']?[\w-]{1,80}["']?\s*:/g) || []).some(_isSecretName)) return [text].concat(_longWords([text]));
                var before = places.length;
                look(said, path, names, among);
                var inside = places.splice(before);
                if (inside.length > 0) return [text].concat(inside.reduce(function (all, place) { return all.concat(place.texts); }, []));
            }
            // Names and values written in one text: a form's body, a query; in a map, a header's `name: value` too.
            if (!among && (/\s/.test(text.trim()) || _readsAsAddress(text.trim()))) return null;
            var written = text.split(among ? /[&;\n]/ : '&').map(function (part) { return (among ? /^\s*["']?([\w.\[\]-]{1,60})["']?\s*[:=]\s*(.+)$/ : /^([\w.\[\]-]{1,60})=(.+)$/).exec(part); })
                .filter(function (pair) { return pair && _isSecretName(pair[1]) && !isNone(pair[2]); }).map(function (pair) { return pair[2]; });
            return written.length > 0 ? [text].concat(written) : null;
        };
        Object.keys(step).forEach(function (field) {
            if (field === 'params') look(step.params, ['params'], [], false);
            // Never sent, so never typed again: it only leaves the rest.
            else if (RUN_FIELDS.indexOf(field) === -1 && _isSecretName(field)) {
                if (!_saysNothing(step[field])) hide([field], step[field]);
            } else if (RUN_FIELDS.indexOf(field) === -1) look(step[field], [field], [], MAP_NAME.test(field));
        });
        return places;
    }

    /**
     * A step of a command that takes a secret, taken apart; null for any other step. CLOSED BY DEFAULT: an AI writes steps,
     * and one it wrote wrong is the very one that stops a run. So only what the server's lists know and do not call a
     * secret is `plain`; `secrets` are the listed ones it has; anything else in it, whatever its name or its place, is
     * `lost`: neither kept nor drawn, nor asked for again. The command's name is read loosely (a blank, another case, a
     * path before it), since a browser and a server may still run it. A page without the lists, or without the names a secret is
     * typed under, knows no parameter.
     *
     * `here`: the step is one of the project and the account this page is of, whose commands it knows. One that is none of
     * them cannot run, and nothing says what it carries, so all it carries is `lost`.
     */
    function _takenApart(step, here) {
        var config = window.QUICKSITE_CONFIG || {};
        var lists = config.secretNames ? config.secretParameters : null;
        var named = String((step && (step.command || step.name)) || '');
        var flat = named.toLowerCase().replace(/[^a-z0-9]/g, '');
        var command = !lists ? named : Object.keys(lists).filter(function (name) { return flat.indexOf(name.toLowerCase()) !== -1; })[0];
        // A name with a secret written after it is one nobody can run either.
        var unknown = command === undefined && ((here && _cannotRun(named)) || _secretsOfAddress(named, true) !== null);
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

    /** A copy of a step (all of it is JSON) with something else at the places given. */
    function _replaced(step, places, by) {
        var copy = { step: JSON.parse(JSON.stringify(step)) };
        places.forEach(function (place) { _put(copy.step, place.path, by); });
        return copy.step;
    }

    /** Put a value where a path leads in a step. */
    function _put(step, path, value) {
        var holder = path.slice(0, -1).reduce(function (held, part) { return held[part]; }, step);
        holder[path[path.length - 1]] = value;
    }

    /** What stands where a path leads in a step; undefined when it leads nowhere. */
    function _at(step, path) {
        return path.reduce(function (held, part) {
            return held !== null && typeof held === 'object' && Object.prototype.hasOwnProperty.call(held, part) ? held[part] : undefined;
        }, step);
    }

    /** A step's parameters as a page draws them; `hidden` (hiddenIn()), what the steps drawn beside it hold. */
    function shownParams(step, hidden) {
        var apart = _takenApart(step, true);
        var shown = step.params;
        if (apart) {
            shown = Object.assign({}, apart.plain);
            apart.secrets.forEach(function (name) { shown[name] = HIDDEN; });
            if (apart.lost.length > 0) shown['…'] = HIDDEN;
        }
        var drawn = { command: apart ? apart.command : step.command || step.name, params: shown };
        var places = _hiddenPlaces(drawn, step.typeAgain).concat(_waited(drawn, step.typeAgain));
        if (places.length > 0) shown = _replaced(drawn, places, HIDDEN).params;
        (hidden && hidden.length > 0 ? _placesOf(shown, hidden, ['params']) : []).forEach(function (place) {
            var copy = _replaced({ params: shown }, [], null);
            _put(copy, place.path, place.cut.map(function (part) { return typeof part === 'number' ? HIDDEN : part; }).join(''));
            shown = copy.params;
        });
        return typeof shown === 'string' && places.length > 0 ? { '…': HIDDEN } : Object.assign({}, shown);
    }

    /** A step's command as a page may draw it: its name alone, where something stands beside it. */
    function shownCommand(step) {
        var apart = _takenApart(step, true);
        return apart ? apart.command : String(step.command || step.name || '');
    }

    /** A place of a step as a person reads it: `endpoints.11.headers.X-Api-Key`, the numbers of a list from 0 as in its JSON. */
    function _placeName(path) {
        return path.slice(path.length > 1 ? 1 : 0).map(function (part, i) {
            return /^[\w$-]+$/.test(part) ? (i > 0 ? '.' : '') + part : '[' + JSON.stringify(part) + ']';
        }).join('');
    }

    /** Of what a step waits for, what has a place in its parameters. */
    function _asked(typeAgain) {
        return (Array.isArray(typeAgain) ? typeAgain : []).filter(function (field) {
            return field && Array.isArray(field.path) && field.path[0] === 'params';
        });
    }

    /** Of those, the ones still empty in the step. */
    function _waited(step, typeAgain) {
        return _asked(typeAgain).filter(function (field) { return _at(step, field.path) === null; });
    }

    /**
     * Whether a kept step may be sent without a field it waits for, the step being the planned one for all the server reads of it: it
     * is a field of an API's or an endpoint's `auth` that the server drops at the save, not one of those it reads (_keySources(),
     * CSRF_FIELDS). Never the last field there: an `auth` left empty says something else. Nor one whose value another text
     * repeats, which could not be written without it. A header or an address left out would make another step.
     */
    function canLeaveOut(steps, i, name) {
        var step = steps[i];
        var command = step.command || step.name;
        var field = _asked(step.typeAgain).filter(function (asked) { return asked.name === name; })[0];
        if (!field || steps.some(function (other) {
            return (other.repeats || []).some(function (repeat) { return repeat.of.some(function (one) { return one.step === i && one.name === name; }); });
        })) return false;
        var path = field.path.slice(1);
        return (Object.prototype.hasOwnProperty.call(AUTH_PLACES, command) ? AUTH_PLACES[command] : []).some(function (place) {
            var parts = place.split('.');
            var inside = path.slice(parts.length);
            if (!parts.every(function (part, n) { return part === '*' ? typeof path[n] === 'number' : part === path[n]; }) || typeof inside[inside.length - 1] !== 'string') return false;
            var known = Object.keys(_keySources().fields).concat('csrf');
            if (inside[0] === 'csrf') {
                known = Object.keys(CSRF_FIELDS);
                parts.push('csrf');
                inside = inside.slice(1);
            }
            var group = _at(step, ['params'].concat(path.slice(0, parts.length)));
            return inside.length > 0 && known.indexOf(inside[0]) === -1 && Object.keys(group).some(function (held) { return known.indexOf(held) !== -1; });
        });
    }

    /** A place to type again: `more`, what is said of it beside its name ({number, address, lines}). */
    function _typeAgain(path, text, more) {
        var field = { name: _placeName(path), text: text, path: path };
        ['number', 'address', 'lines'].forEach(function (mark) { if (more[mark] === true) field[mark] = true; });
        return field;
    }

    /**
     * A step without its secrets, each named in typeAgain: {name, text}, text false for one typed as JSON; and, for one that
     * is no whole parameter of a command that takes it, the path to its place, which holds null until it is typed (number: it
     * was one; address: a whole address is wanted there; lines: it had several). A step that held something no list knows is marked `lost`: it cannot
     * be taken up again, and the run stops before it.
     */
    function _withoutSecrets(step, here) {
        var apart = _takenApart(step, here);
        var kept = apart ? _withoutParameters(step, apart) : step;
        var places = _hiddenPlaces(kept, step.typeAgain);
        // A place hidden whole takes with it what waited inside it.
        var waited = _waited(kept, step.typeAgain).filter(function (field) {
            return !places.some(function (place) { return _leadsTo(place.path, field.path); });
        }).map(function (field) { return _typeAgain(field.path, field.text !== false, field); });
        var named = apart ? kept.typeAgain : [];
        if (places.length === 0 && waited.length + named.length === (Array.isArray(kept.typeAgain) ? kept.typeAgain : []).length) return kept;
        kept = _replaced(kept, places, null);
        kept.typeAgain = named.concat(waited, places.filter(function (place) { return place.path[0] === 'params'; }).map(function (place) {
            return _typeAgain(place.path, typeof place.value !== 'object',
                { number: typeof place.value === 'number', address: place.address, lines: typeof place.value === 'string' && /[\r\n]/.test(place.value.trim()) });
        }));
        return kept;
    }

    /** A step of a command that takes a secret, without it and without what no list knows. */
    function _withoutParameters(step, apart) {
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
        if (Array.isArray(step.repeats)) kept.repeats = step.repeats;
        return kept;
    }

    /**
     * The texts of a step that must stand nowhere else: `sure`, its secrets, whole, and each long word a secret's command holds
     * in the wrong place; `maybe`, each long word that may be a key or any word: a part of a secret (a key after its scheme), a
     * name in one, and what a command nobody can run holds. What stood under a secret's name in another command is sure, with
     * and without its scheme, unless it is a short word, or an address whose secret is a short one: that may be any word. `whole`, what is
     * searched for in the other steps: each text that is one, whole (an address, not a part of it), long enough not to be met by chance.
     */
    function _secretTexts(step, here) {
        var apart = _takenApart(step, here);
        var places = _hiddenPlaces(apart ? { command: apart.command, params: apart.plain } : step, step.typeAgain);
        var typed = places.reduce(function (all, place) { return all.concat(place.texts); }, []).filter(function (text) { return text.length >= SECRET_TEXT_MIN; });
        // Of an address, its secret parts alone: the name of its server is no key.
        var words = places.reduce(function (all, place) { return all.concat(place.address ? place.texts.slice(1) : place.texts, place.names); }, []);
        var short = places.filter(function (place) { return place.address; }).reduce(function (all, place) {
            var weak = place.texts.slice(1).filter(function (text) { return !KEY_LIKE.test(text); });
            return all.concat(weak, weak.length === place.texts.length - 1 ? place.texts[0] : []);
        }, []);
        var under = {
            sure: _withBare(typed).filter(function (text) { return !/^[A-Za-z _-]{0,15}$/.test(text) && short.indexOf(text) === -1; }),
            maybe: typed.concat(_longWords(words)),
            whole: _withBare(places.reduce(function (all, place) { return all.concat(place.address ? place.texts[0] : place.texts); }, [])).filter(function (text) { return KEY_LIKE.test(text); })
        };
        if (!apart) return under;
        var whole = apart.secrets.reduce(function (all, name) { return all.concat(_texts(step.params[name])); }, []);
        var names = apart.secrets.reduce(function (all, name) { return all.concat(_names(step.params[name])); }, []);
        var lost = _longWords(apart.lost);
        return {
            sure: whole.filter(function (text) { return text.length >= SECRET_TEXT_MIN; }).concat(apart.unknown ? [] : lost, under.sure),
            maybe: _longWords(whole.concat(names)).concat(lost, under.maybe),
            whole: _withBare(whole).filter(function (text) { return KEY_LIKE.test(text); }).concat(under.whole)
        };
    }

    /** Some texts, and each one that begins with a scheme without it. */
    function _withBare(texts) {
        return texts.concat(texts.filter(function (text) { return SCHEME.test(text); }).map(function (text) { return text.replace(SCHEME, ''); }));
    }

    /** What some steps hold that no other may show: the texts shownParams() is given to draw one of them. */
    function hiddenIn(steps) {
        return (steps || []).reduce(function (all, step) { return all.concat(_secretTexts(step, true).whole); }, []);
    }

    /** A text cut at each of some secrets it holds, the longest first: [text, secret, text, …], a secret as its place in the list. */
    function _cutAt(text, secrets) {
        var at = -1, hit = -1;
        secrets.forEach(function (secret, i) {
            var here = text.indexOf(secret);
            if (here !== -1 && (at === -1 || here < at || (here === at && secret.length > secrets[hit].length))) { at = here; hit = i; }
        });
        return hit === -1 ? [text] : [text.slice(0, at), hit].concat(_cutAt(text.slice(at + secrets[hit].length), secrets));
    }

    /** Every place of a value where a text holds one of some secrets: [{path, cut}]. */
    function _placesOf(value, secrets, path) {
        if (typeof value === 'string') {
            var cut = _cutAt(value, secrets);
            return cut.length > 1 ? [{ path: path, cut: cut }] : [];
        }
        if (value === null || typeof value !== 'object') return [];
        return Object.keys(value).reduce(function (all, name) {
            return all.concat(_placesOf(value[name], secrets, path.concat(Array.isArray(value) ? Number(name) : name)));
        }, []);
    }

    /**
     * The kept steps, one secret of theirs written nowhere else among them: an AI writes a picture's link in the step that brings
     * it in and in each that shows it. Where another step repeats one, dots stand in its place and `repeats` says whose they are,
     * [{path, of: [{step, name}]}], so that the one field fills them all (typedAgain()). A secret of a step already done has no
     * field: the first text that repeats it is typed again itself.
     */
    function _withoutRepeats(kept, steps, ran) {
        var known = [];
        kept.forEach(function (step, i) {
            (step.typeAgain || []).forEach(function (field) {
                var was = field.path ? _at(steps[i], field.path) : (steps[i].params || {})[field.name];
                if (typeof was !== 'string') return;
                _withBare([was]).filter(function (text) { return KEY_LIKE.test(text); }).forEach(function (text, n) {
                    known.push({ text: text, of: n > 0 ? { step: i, name: field.name, bare: true } : { step: i, name: field.name } });
                });
            });
        });
        steps.concat(ran).forEach(function (step) {
            _secretTexts(step, false).whole.forEach(function (text) {
                if (!known.some(function (one) { return one.text === text; })) known.push({ text: text, of: null });
            });
        });
        if (known.length === 0) return kept;
        return kept.map(function (step, i) {
            var texts = known.map(function (one) { return one.text; });
            _placesOf(step.params, texts, ['params']).forEach(function (place) {
                var secrets = place.cut.filter(function (part) { return typeof part === 'number'; });
                var whole = _at(step, place.path);
                if (whole.indexOf(HIDDEN) !== -1 || secrets.some(function (n) { return known[n].of === null; })) {
                    step = _replaced(step, [place], null);
                    var field = _typeAgain(place.path, true, { address: _secretsOfAddress(whole, false) !== null, lines: /[\r\n]/.test(whole.trim()) });
                    step.typeAgain = (step.typeAgain || []).concat(field);
                    if (secrets.length === 1 && known[secrets[0]].text === whole) known[secrets[0]].of = { step: i, name: field.name };
                    return;
                }
                step = _replaced(step, [], null);
                _put(step, place.path, place.cut.map(function (part) { return typeof part === 'number' ? HIDDEN : part; }).join(''));
                step.repeats = (step.repeats || []).concat({ path: place.path, of: secrets.map(function (n) { return known[n].of; }) });
            });
            return step;
        });
    }

    /**
     * The kept steps, each of their `repeats` one that can still be filled. A text that is typed again itself repeats nothing; one
     * whose dots stand for a field no step waits for any more (a rest kept before a name joined the server's list has its fields
     * under other names now) is typed again itself. Dots are never sent.
     */
    function _withoutOrphans(steps) {
        return steps.map(function (step) {
            if (!Array.isArray(step.repeats)) return step;
            step = _repeating(step, step.repeats.filter(function (repeat) {
                return !_asked(step.typeAgain).some(function (field) { return _leadsTo(field.path, repeat.path); });
            }));
            return (step.repeats || []).filter(function (repeat) {
                return !repeat.of.every(function (one) {
                    return !!one && ((steps[one.step] || {}).typeAgain || []).some(function (field) { return field.name === one.name; });
                });
            }).reduce(_askedItself, step);
        });
    }

    /** A step whose text cannot be filled waits for that text whole, in a field of its own. */
    function _askedItself(step, repeat) {
        var whole = String(_at(step, repeat.path));
        step = _repeating(_replaced(step, [repeat], null), step.repeats.filter(function (other) { return other !== repeat; }));
        step.typeAgain = (step.typeAgain || []).concat(_typeAgain(repeat.path, true, { lines: /[\r\n]/.test(whole.trim()) }));
        return step;
    }

    /** A step with these `repeats`, none written when there is none. */
    function _repeating(step, repeats) {
        step = Object.assign({}, step, { repeats: repeats });
        if (repeats.length === 0) delete step.repeats;
        return step;
    }

    /** Whether a path leads to a place or through it. */
    function _leadsTo(path, place) {
        return path.every(function (part, n) { return part === place[n]; });
    }

    /** What the server says of a step, without a secret of the step's that it repeats. */
    function _saidWithout(step, text) {
        return _secretTexts(step, false).sure.sort(function (a, b) { return b.length - a.length; }).reduce(function (said, secret) {
            return said.split(secret).join(HIDDEN);
        }, String(text));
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
     * A word that may be one costs a request, never the rest. A picture's link that holds one is remembered with dots in its
     * place (maskedAddress()), so that a later phase that names it still finds the stored file; two that would be remembered
     * alike are not. Nor is a secret the name of what a step changes.
     */
    function _keptWithoutSecrets(kept, ran, here) {
        var steps = Array.isArray(kept.steps) ? kept.steps : [];
        var texts = steps.concat(ran).map(function (step) { return _secretTexts(step, here); });
        var all = function (kind) { return texts.reduce(function (list, one) { return list.concat(one[kind]); }, []); };
        if (_holds(kept.params, all('sure'))) return null;
        var any = all('sure').concat(all('maybe'));
        var links = Object.keys(kept.swaps || {});
        var masks = links.map(maskedAddress);
        var clean = {};
        if (masks.some(function (mask, i) { return mask !== links[i]; })) {
            clean.swaps = Object.fromEntries(masks.map(function (mask, i) { return [mask, kept.swaps[links[i]]]; }).filter(function (swap, i) {
                return swap[0] !== null && (masks.indexOf(swap[0]) === i && masks.lastIndexOf(swap[0]) === i);
            }));
        }
        if (_holds(kept.effects, all('sure'))) {
            clean.effects = kept.effects.map(function (effect) { return _holds(effect, all('sure')) ? Object.assign({}, effect, { target: '' }) : effect; });
        }
        return Object.assign({}, kept, clean, {
            requests: Object.fromEntries(Object.entries(kept.requests || {}).filter(function (entry) { return !_holds(entry[1], any); })),
            steps: steps.length > 0 ? _withoutOrphans(_withoutRepeats(steps.map(function (step) { return _withoutSecrets(step, here); }), steps, ran)) : null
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
        if (!base || !(window.QUICKSITE_CONFIG || {}).secretParameters || !window.QUICKSITE_CONFIG.secretNames) return;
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
                    error: _saidWithout(cmd, data.message || ('HTTP ' + res.status))
                };
            }
            var isSuccess = res.ok && ((data.status >= 200 && data.status < 300) || data.success === true);
            if (!isSuccess) {
                return { ok: false, status: res.status, code: data.code, error: _saidWithout(cmd, data.error || data.message || ('HTTP ' + res.status)) };
            }
            return { ok: true, status: res.status, message: _saidWithout(cmd, data.message || ''), data: data };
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

        /** The run's phases, every one resolved against the project as it is now, and what the run leaves out: {phases, leftOut}. */
        function fetchPlan(id, params) {
            return workflowRequest(id, { params: params }).then(_planOf);
        }

        function _planOf(data) {
            return {
                phases: Array.isArray(data.phases) ? data.phases : [],
                leftOut: Array.isArray(data.leftOut) ? data.leftOut : []
            };
        }

        /** The workflows a run does not follow (the plan's leftOut), a sentence for each reason, naming them. */
        function leftOutWords(leftOut) {
            var words = { missing: 'workflowsLeftOutMissing', cycle: 'workflowsLeftOutCycle', tooDeep: 'workflowsLeftOutTooDeep' };
            return Object.keys(words).map(function (reason) {
                var names = leftOut.filter(function (one) { return one.reason === reason; })
                    .map(function (one) { return one.title; })
                    .filter(function (name, i, all) { return all.indexOf(name) === i; });
                return names.length > 0 ? _t(words[reason], { list: names.join(', ') }) : '';
            }).filter(Boolean);
        }

        /**
         * Phase k resolved now. extra: {prompt: true} an AI phase's prompt, {answer: [...]} its AI's commands,
         * and in a run {key} the phase's key as the run's plan has it: the server refuses the request when
         * it now plans another phase there (_planChangedError()). The plan is never sent: the server
         * resolves every phase itself.
         */
        function fetchPhase(id, params, k, extra) {
            // A step of a kept rest that still waits for a secret comes back from the server without saying so: it is marked.
            var answer = extra && extra.answer && extra.answer.map(function (step) { return step && (step.typeAgain || []).length > 0 ? Object.assign({}, step, { lost: true }) : step; });
            return workflowRequest(id, Object.assign({ params: params, phase: k }, extra || {}, answer ? { answer: answer } : {})).then(function (data) {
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
            var planned = _planOf(plan);
            run.plan = planned.phases;
            run.leftOut = planned.leftOut;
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
            // resumes by resolving this phase again. What a step says it repeats is the runner's word alone.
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
                    steps: steps.length > 0 ? steps.map(function (step) { return step.repeats ? Object.assign({}, step, { repeats: undefined }) : step; }) : null,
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

        /**
         * A kept rest with the secrets typed again: value(i, name) answers what was typed for step i, undefined for nothing;
         * left(i, name), when given, whether that field is left out: it is taken out of the step, where canLeaveOut() says it may be.
         */
        function typedAgain(kept, value, left) {
            return Object.assign({}, kept, { steps: kept.steps && kept.steps.map(function (step, i) {
                var places = (step.typeAgain || []).some(function (field) { return field.path; });
                var whole = places ? _replaced(step, [], null) : Object.assign({}, step, { params: Object.assign({}, step.params) });
                whole.typeAgain = (step.typeAgain || []).filter(function (field) {
                    if (left && left(i, field.name) && canLeaveOut(kept.steps, i, field.name)) {
                        delete _at(whole, field.path.slice(0, -1))[field.path[field.path.length - 1]];
                        return false;
                    }
                    var typed = value(i, field.name);
                    if (typed === undefined) return true;
                    if (field.number && String(typed).trim() !== '' && isFinite(typed)) typed = Number(typed);
                    if (field.path) _put(whole, field.path, typed);
                    else whole.params[field.name] = typed;
                    return false;
                });
                if (!step.repeats) return whole;
                whole = _replaced(whole, [], null);
                step.repeats.forEach(function (repeat) {
                    var typed = repeat.of.map(function (one) {
                        var text = value(one.step, one.name);
                        return text === undefined ? undefined : one.bare ? String(text).replace(SCHEME, '') : String(text);
                    });
                    if (typed.indexOf(undefined) !== -1) {
                        // Short of one, it is not sent either: it waits for its own text.
                        whole = _askedItself(whole, repeat);
                        return;
                    }
                    _put(whole, repeat.path, String(_at(whole, repeat.path)).split(HIDDEN).reduce(function (all, part, n) { return n === 0 ? part : all + typed[n - 1] + part; }, ''));
                });
                delete whole.repeats;
                return whole;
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

        return { prepare, runPhases, executeSteps, fetchPlan, fetchPhase, leftOutWords, keepRemainder,
            readKept: _readKept, clearKept: _clearKept, typedAgain, lostWords, startAllowance, planRun: _planRun, countedSteps: _countedSteps, rateRefusalWords: _rateRefusalWords };
    }

    window.QSWorkflowRunner = { forProject, isSecretName: _isSecretName, canLeaveOut, shownParams, shownCommand, shownAddress, maskedAddress, hiddenIn, DOTS: HIDDEN };
}());
