/**
 * The form of a repeat: a list of the page is chosen, its first entry shown as the server reads it, and a field chosen beside each
 * part of the element. It writes nothing: PreviewRepeat's save asks it what was chosen.
 *
 * WHAT AN ENTRY HOLDS comes from the server alone (getRepeatEntry), never from the page's messages. It is drawn as text: an address
 * among it is written, never loaded nor followed. Nothing of it is kept once the form is closed.
 */
const PreviewRepeatForm = (() => {
    'use strict';

    const word = (key, params) => QSPanelWords.t('preview.repeatEdit.' + key, params);
    const wordParts = (key, params) => QSPanelWords.parts('preview.repeatEdit.' + key, params);
    const el = QSDom.el;
    const strong = text => el('strong', { text });

    /**
     * The usual names of a field, in English and in French, by the part they suit: the first an entry has is proposed. A field is
     * matched by its whole name, capitals, accents, spaces, `_` and `-` aside, and never by likeness.
     */
    const USUAL_NAMES = {
        heading: ['name', 'title', 'label', 'headline', 'nom', 'titre', 'libelle', 'intitule'],
        text: ['description', 'summary', 'excerpt', 'text', 'resume', 'extrait', 'texte'],
        src: ['image', 'imageurl', 'photo', 'photourl', 'picture', 'pictureurl', 'thumbnail', 'thumbnailurl', 'vignette'],
        alt: ['alt', 'imagealt'],
        href: ['url', 'link', 'href', 'permalink', 'lien']
    };
    const plain = name => name.normalize('NFD').replace(/[\u0300-\u036f\s_-]/g, '').toLowerCase();

    function field(key, input) {
        return el('label', { class: 'admin-form-group' }, [word(key), input]);
    }

    function input(value = '') {
        return el('input', { type: 'text', class: 'admin-input', value });
    }

    function button(label, action, look = 'outline') {
        const node = el('button', { type: 'button', class: 'admin-btn admin-btn--' + look + ' preview-repeat__button', text: label });
        node.onclick = action;
        return node;
    }

    function decode(part) {
        return part.replaceAll('~1', '/').replaceAll('~0', '~');
    }

    const encode = names => names.map(name => '/' + name.replaceAll('~', '~0').replaceAll('/', '~1')).join('');
    const steps = path => path === '' ? [] : path.slice(1).split('/').map(decode);
    const pathName = path => path === '' ? word('entryItself') : steps(path).join(' \u203a ');

    /** Words or an address put where a value of the entry was; a blank takes away what stood there. */
    function putFixed(text, raw, write, clear) {
        if (text.includes('{{')) throw new Error(word('literal'));
        if (text) write((raw ? '__RAW__' : '') + text);
        else clear();
    }

    function pathInputs(parts) {
        const fields = el('div');
        const add = button(word('addField'), () => addPart('').focus());
        function addPart(name) {
            const part = input(name);
            const drop = el('button', { type: 'button', class: 'admin-btn', text: QSPanelWords.t('common.remove') });
            const line = el('div', {}, [field('path', part), drop]);
            // The button pressed goes with its line: the keyboard keeps its place in the form.
            drop.onclick = () => { line.remove(); add.focus(); };
            fields.append(line);
            return part;
        }
        const reset = names => { fields.replaceChildren(); names.forEach(addPart); };
        reset(parts);
        function path() {
            const typed = Array.from(fields.querySelectorAll('input'));
            const blank = typed.find(part => part.value === '');
            if (blank) {
                blank.focus();
                throw new Error(word('blankField'));
            }
            return encode(typed.map(part => part.value));
        }
        return { fields, add, path, reset };
    }

    /** A field as a choice says it: its name, then what the first entry has there. */
    function fieldLabel({ path, value }) {
        if (value === undefined) return pathName(path);
        const text = value === null || value === '' ? word('nothing') : value;
        return pathName(path) + ' \u00b7 ' + (text.length > 60 ? text.slice(0, 60) + '\u2026' : text);
    }

    const holdsNothing = field => field.kind !== 'array' && field.kind !== 'object';

    /** The fields of a description, or of the page's names: each a path of names, those that hold others left out. */
    function namedFields(paths) {
        return paths.filter(path => path.length && !path.some(name => name === null || /[{}\x00-\x1f\x7f]/.test(name))
            && !paths.some(other => other.length > path.length && path.every((name, i) => other[i] === name)))
            .map(path => ({ path: encode(path) }));
    }

    const isAddress = field => field.value === undefined || (field.kind === 'string' && /^(https?:\/\/|\/)/i.test(field.value));
    const isText = field => field.value === undefined || field.kind === 'string' || field.kind === 'number';

    /** What each part would show, by the fields' names: proposed in the form, stored by nobody before the save. */
    function propose(parts, fields) {
        const top = fields.filter(field => holdsNothing(field) && steps(field.path).length === 1);
        const used = new Set();
        const find = (names, fits) => {
            for (const name of names) {
                const found = top.find(field => plain(steps(field.path)[0]) === name && fits(field));
                if (found) return found.path;
            }
            return null;
        };
        const proposed = new Map();
        let heading = null;
        for (const part of parts) {
            let path = null;
            if (part.role === 'text') {
                const free = field => isText(field) && !used.has(field.path);
                path = find([plain(part.words)], free) ?? find(USUAL_NAMES[part.suits] || [], free);
                if (path !== null) used.add(path);
                if (part.suits === 'heading') heading ??= path;
            } else if (part.role === 'src' || part.role === 'href') {
                path = find(USUAL_NAMES[part.role], isAddress);
            } else if (part.role === 'slot') {
                path = find([plain(part.words)], part.address ? isAddress : isText);
            }
            proposed.set(part, path);
        }
        // A picture is described by what names the entry.
        for (const part of parts) {
            if (part.role === 'alt') proposed.set(part, find(USUAL_NAMES.alt, isText) ?? heading ?? find(USUAL_NAMES.heading, isText));
        }
        return proposed;
    }

    /** The name an entry goes by, made from its list's: products gives product. */
    function entryName(list, used) {
        let name = list.replace(/[^a-zA-Z0-9_]/g, '_').replace(/^(?=[0-9])/, '_');
        if (/^(news|series)$/i.test(name)) { /* one or many, the same word */ }
        else if (/[^aeiou]ies$/i.test(name)) name = name.slice(0, -3) + 'y';
        else if (/(ch|sh|ss|x)es$/i.test(name)) name = name.slice(0, -2);
        else if (/[^su]s$/i.test(name) && name.length > 2) name = name.slice(0, -1);
        if (!name) name = 'item';
        let free = name;
        for (let i = 2; used.has(free); i++) free = name + i;
        return free;
    }

    /**
     * One part of the element and what it shows: a line of the form, kept while the fields around it change.
     * `part.bound`: the value of this repeat's entry it shows already; `part.choice`: what is chosen now.
     */
    function partLine(part, state) {
        const select = el('select', { class: 'admin-input' });
        const fixed = input();
        fixed.setAttribute('aria-label', part.label + ', ' + word(part.address ? 'fixedAddress' : 'fixedWords'));
        fixed.hidden = true;
        fixed.oninput = () => { part.choice = { fixed: fixed.value }; };
        select.onchange = () => {
            part.touched = true;
            const value = select.value;
            part.choice = value === '' ? null : value === 'fixed' ? { fixed: fixed.value } : { value: value.slice(1) };
            fixed.hidden = value !== 'fixed';
            if (!fixed.hidden) fixed.focus();
        };
        function draw() {
            select.replaceChildren();
            if (!part.bound) select.add(new Option(word('leave'), ''));
            const fields = state.fields.filter(holdsNothing);
            const group = el('optgroup', { label: word('entryFields') });
            fields.forEach(field => group.append(new Option(fieldLabel(field), ' .value' + field.path)));
            const chosen = part.choice?.value;
            // A field stored already, or typed, that the first entry does not have: named all the same.
            if (chosen?.startsWith('.value') && !fields.some(field => '.value' + field.path === chosen)) {
                group.append(new Option(pathName(chosen.slice(6)), ' ' + chosen));
            }
            if (group.childElementCount) select.append(group);
            select.append(el('optgroup', { label: word('entryPlace') }, [new Option(word('rowKey'), ' .key'), new Option(word('position'), ' .position')]));
            if (part.bound) select.add(new Option(word(part.address ? 'fixedAddress' : 'fixedWords'), 'fixed'));
            select.value = !part.choice ? '' : part.choice.fixed !== undefined ? 'fixed' : ' ' + chosen;
            fixed.hidden = select.value !== 'fixed';
        }
        const line = el('div', { class: 'preview-repeat-form__part' }, [
            el('label', {}, [el('span', { class: 'preview-repeat-form__label' }, [part.label, part.note && el('small', { text: part.note })]), select]), fixed]);
        return { line, draw };
    }

    /** What the server says of the entry, in words, with what can still be done when it gives none. */
    function status(state, source, again) {
        const { answer } = state;
        const names = { list: source.name, api: source.api || source.name };
        const title = text => el('h4', { class: 'preview-repeat__title', text });
        const hint = text => el('p', { class: 'admin-hint', text });
        const table = () => el('dl', { class: 'preview-repeat-form__fields' }, state.fields.map(field => {
            const value = field.kind === 'array' ? QSPanelWords.count('preview.repeatEdit.listOf', field.count)
                : field.value === undefined ? '' : field.value === null || field.value === '' ? word('nothing') : field.value + (field.cut ? '\u2026' : '');
            const spoken = field.kind === 'array' || field.value === null || field.value === '';
            return field.kind === 'object' ? null : el('div', {}, [el('dt', { text: pathName(field.path) }),
                el('dd', { class: spoken ? 'preview-repeat-form__said' : '', text: value })]);
        }));
        if (!answer) {
            return [title(word('firstEntry')), hint(word('reading', names)), state.fields.length ? table() : null];
        }
        if (answer.state === 'ready' || answer.state === 'kept') {
            const heading = state.key !== null ? word('entryNamed', { key: answer.key })
                : QSPanelWords.count('preview.repeatEdit.firstOf', answer.count);
            return [title(heading), answer.state === 'kept' ? el('p', { class: 'admin-hint admin-hint--warning', text: word('keptCopy', names) }) : hint(word('answersNow')), table()];
        }
        const said = {
            empty: state.key !== null && answer.count ? 'noSuchEntry' : 'emptyList', not_a_list: 'notAList', down: 'down',
            refused: 'refused', misconfigured: answer.reason ? 'misconfiguredWhy' : 'misconfigured', limited: 'limited'
        }[answer.state] || 'unreadable';
        const first = said + 'Title';
        const list = [];
        if (['down', 'refused', 'misconfigured'].includes(answer.state)) {
            if (source.api && PreviewConfig.apisUrl) {
                list.push(el('li', {}, wordParts('checkApi', { link: el('a', { class: 'admin-link', href: PreviewConfig.apisUrl, target: '_blank', rel: 'noopener', text: word('openApis', names) }) })));
            }
            if (state.needsAddress) list.push(el('li', { text: word('giveAddress', { names: state.needsAddress }) }));
        }
        // What is no list repeats nothing: another one is to be chosen.
        if (answer.state !== 'not_a_list') {
            list.push(el('li', {}, wordParts('saveNow', { save: strong(word('saveNowVerb')) })),
                el('li', {}, wordParts(state.fields.length ? 'useNames' : 'typeNames', { type: strong(word('typeNamesVerb')) })));
        }
        return [
            el('div', { class: 'admin-alert admin-alert--warning', role: 'alert' }, [
                el('p', {}, [strong(word(first, { ...names, key: state.key })), ' ', word(said, { ...names, status: answer.status, key: state.key, reason: answer.reason, message: answer.message })]),
                button(word('again'), again)]),
            list.length ? el('div', {}, [title(word('stillPossible')), el('ul', { class: 'preview-repeat-form__can' }, list)]) : null
        ];
    }

    /**
     * Open the form.
     *   target   the element, its repeat when it has one, and the repeats around it (PreviewRepeat's scope())
     *   lists    the names the page exposes, as references
     *   more     asks for them when the lists are shown: a promise of { lists, limit }: the lists each entry around holds, the nearest entry first, which the server reads, or
     *            the sentence of the limit that kept it from reading them
     *   parts    the parts of the element (PreviewRepeat's partsOf())
     *   source   of a reference: { name, api, endpoint, entry, help }
     *   named    the fields an API's description names for a reference, without the server
     *   read     getRepeatEntry for a reference and a key: a promise of its data, or null
     *   save     the save, given this form
     */
    function open({ target, lists, listName, more, parts, source, named, read, needsAddress, used, save }) {
        const saved = target.tag.repeat;
        const stage = el('div', { class: 'preview-repeat-form' });
        const alias = input(saved?.as || '');
        const single = el('input', { type: 'checkbox' });
        single.checked = saved?.key !== undefined;
        const key = input(saved?.key || '');
        const state = { from: null, fields: [], typed: [], answer: null, key: null, needsAddress };
        let asked = 0;
        let verb = null;
        let setReady = null;
        let clearError = null;
        let aliasTyped = !!saved;
        let ways = null;    // the lists inside the value a name holds, when it is no list itself
        alias.oninput = () => { aliasTyped = true; };

        // Inside an entry the key stored stays as it is; on an outermost repeat it is the one typed here.
        const shownKey = () => target.outer.length ? saved?.key ?? null : single.checked && key.value !== '' ? key.value : null;
        for (const part of parts) part.choice = part.bound ? { value: part.bound } : null;

        function sourceLine(from, action) {
            const { name, api, endpoint, entry, help } = source(from);
            const said = help ? [word('fromHelp')] : entry ? wordParts('fromEntry', { name: strong(entry) })
                : wordParts('fromApi', { api: strong(api), endpoint });
            return [el('span', { class: 'preview-repeat-form__name', text: name }), el('span', { class: 'preview-repeat-form__from' }, said), ...action];
        }

        const sitemap = text => el('a', { class: 'admin-link', href: PreviewConfig.sitemapUrl, target: '_blank', rel: 'noopener', text });

        function showLists() {
            state.from = null;
            asked++;
            clearError();
            verb.hidden = true;
            const rowOf = from => el('button', { type: 'button', class: 'preview-repeat-form__list', onclick: () => showFields(from, true) },
                sourceLine(from, [el('span', { 'aria-hidden': 'true', text: '\u203a' })]));
            const rows = el('div', { class: 'preview-repeat-form__lists' }, lists.map(rowOf));
            // In an entry, its own lists come first: their place is held while the server reads them.
            const inside = el('div', { class: 'preview-repeat-form__lists', role: 'status' });
            if (target.outer.length) inside.append(el('p', { class: 'admin-hint', text: word('readingLists') }));
            const typed = el('details', { class: 'preview-repeat-form__more' }, [el('summary', { text: word('more') })]);
            if (lists.length) {
                const start = el('select', { class: 'admin-input' });
                lists.forEach(from => start.add(new Option(source(from).name, from)));
                target.outer.forEach(row => start.add(new Option(word('entry', { name: row.as }), 'row:' + row.as + '.value')));
                const { fields, add, path } = pathInputs(['']);
                const error = el('p', { class: 'preview-repeat-form__error', role: 'alert', hidden: '' });
                typed.append(el('p', { class: 'admin-hint', text: word('typedListHint') }), field('source', start), fields, add,
                    button(word('useList'), () => {
                        error.hidden = true;
                        try {
                            showFields(start.value + path(), true);
                        } catch (e) {
                            error.textContent = e.message;
                            error.hidden = false;
                        }
                    }), error);
            }
            stage.replaceChildren(
                el('div', {}, [el('h4', { class: 'preview-repeat__title', text: word('chooseList') }),
                    el('p', { class: 'admin-hint', text: word(lists.length ? 'chooseListHint' : 'empty') })]),
                inside, rows,
                el('p', { class: 'admin-hint' }, [...(lists.length ? [word('pageSources'), ' '] : []), sitemap(word('sitemap'))]),
                ...(lists.length ? [typed] : []));
            if (target.outer.length) more().then(({ lists: found, limit }) => {
                if (!inside.isConnected) return;
                inside.replaceChildren(...(found.length ? found.map(rowOf) : [el('p', { class: 'admin-hint', text: limit || word('noInnerList', { names: QSPanelWords.list(target.outer.map(row => row.as)) }) })]));
            });
            rows.querySelector('button')?.focus();
        }

        function showFields(from, chosen) {
            const changed = from !== state.from && (chosen || !saved);
            state.from = from;
            state.answer = null;
            state.typed = [];
            state.fields = named(from);
            ways = null;
            verb.hidden = false;
            clearError();
            const at = source(from);
            if (!aliasTyped) alias.value = entryName(at.name.split(' \u203a ').pop(), used);
            if (changed) parts.forEach(part => { part.touched = false; });

            const left = el('div', { role: 'status', tabindex: '-1' });
            const which = el('div');
            const lines = parts.map(part => partLine(part, state));
            const right = el('div', {}, [el('h4', { class: 'preview-repeat__title', text: word('partsTitle') }),
                el('p', { class: 'admin-hint', text: word(saved ? 'partsHintSaved' : 'partsHint') }), ...lines.map(({ line }) => line)]);
            const two = el('div', { class: 'preview-repeat-form__two' }, [left, right]);

            function draw() {
                const gone = !!state.answer && !['ready', 'kept'].includes(state.answer.state);
                // What is no list would repeat nothing.
                setReady(state.answer?.state !== 'not_a_list');
                if (changed) {
                    const proposed = propose(parts, state.fields);
                    // A part that shows a value of the entry keeps it where the new list has that field too.
                    const has = value => !value?.startsWith('.value') || state.fields.some(field => '.value' + field.path === value);
                    for (const part of parts) {
                        if (part.touched) continue;
                        const path = proposed.get(part);
                        part.choice = part.bound && (has(part.bound) || path === null) ? { value: part.bound } : path === null ? null : { value: '.value' + path };
                    }
                }
                left.replaceChildren(...status(state, at, () => { ask(); left.focus(); }).filter(Boolean));
                lines.forEach(line => line.draw());
                // With no field known there is nothing to choose, but for a part that shows one already.
                right.hidden = !parts.length || (gone && !state.fields.length && !parts.some(part => part.bound));
                two.classList.toggle('preview-repeat-form__two--said', gone);
            }

            function ask() {
                const turn = ++asked;
                state.key = shownKey();
                state.answer = null;
                draw();
                read(from, state.key).then(answer => {
                    if (turn !== asked || !stage.isConnected) return;
                    state.answer = answer || { state: 'unreadable' };
                    const given = answer?.fields || [];
                    if (given.length) state.fields = given;
                    state.fields = [...state.fields, ...state.typed.filter(field => !state.fields.some(({ path }) => path === field.path))];
                    if (answer?.lists?.length && !ways) {
                        ways = el('select', { class: 'admin-input' });
                        ways.add(new Option(QSPanelWords.count('preview.repeatEdit.itsEntries', answer.count, { name: at.name }), from));
                        answer.lists.forEach(list => ways.add(new Option(at.name + ' \u203a ' + pathName(list.path) + ' \u00b7 '
                            + QSPanelWords.count('preview.repeatEdit.listOf', list.count), from + list.path)));
                        ways.onchange = () => showFields(ways.value, true);
                        which.append(field('whichList', ways));
                    }
                    draw();
                });
            }

            const keyField = field('key', key);
            keyField.hidden = !single.checked;
            single.onchange = () => {
                keyField.hidden = !single.checked;
                if (shownKey() !== state.key) ask();
            };
            key.onchange = () => { if (single.checked && shownKey() !== state.key) ask(); };
            const typed = pathInputs(['']);
            const typedError = el('p', { class: 'preview-repeat-form__error', role: 'alert', hidden: '' });
            const useTyped = button(word('offerField'), () => {
                typedError.hidden = true;
                try {
                    const path = typed.path();
                    if (!state.fields.some(field => field.path === path)) {
                        state.typed.push({ path });
                        state.fields = [...state.fields, { path }];
                    }
                    typed.reset(['']);
                    draw();
                    lines[0]?.line.querySelector('select').focus();
                } catch (e) {
                    typedError.textContent = e.message;
                    typedError.hidden = false;
                }
            });
            stage.replaceChildren(
                el('div', { class: 'preview-repeat-form__list preview-repeat-form__list--chosen' }, sourceLine(from, [
                    at.entry ? null : sitemap(word('openSitemap')),
                    lists.length > 1 || target.outer.length ? button(word('otherList'), showLists) : null].filter(Boolean))),
                which, two,
                el('details', { class: 'preview-repeat-form__more' }, [el('summary', { text: word('more') }),
                    field('alias', alias),
                    ...(target.outer.length ? (saved?.key !== undefined ? [el('p', { text: word('kept', { key: saved.key }) })] : [])
                        : [el('label', { class: 'preview-repeat-form__tick' }, [single, word('single')]), keyField]),
                    el('h4', { class: 'preview-repeat__title', text: word('typeField') }), el('p', { class: 'admin-hint', text: word('typeFieldHint') }),
                    typed.fields, typed.add, useTyped, typedError]));
            ask();
            if (chosen) (lines[0]?.line.querySelector('select') || alias).focus();
        }

        const form = {
            used,
            /** Whether an entry was read, so that the page can show it; undefined while the answer is awaited. */
            wasRead: () => state.answer ? ['ready', 'kept'].includes(state.answer.state) : undefined,
            /** The entry's name was refused: its field is shown, whatever is folded round it. */
            showName() {
                alias.closest('details').open = true;
                alias.focus();
            },
            whyNot: () => source(state.from).api || source(state.from).name,
            declaration() {
                if (!state.from) throw new Error(word('choose'));
                const repeat = { from: state.from, as: alias.value };
                if (target.outer.length) {
                    if (saved?.key !== undefined) repeat.key = saved.key;
                } else if (single.checked) {
                    if (key.value === '') {
                        key.closest('details').open = true;
                        key.focus();
                        throw new Error(word('blankKey'));
                    }
                    repeat.key = key.value;
                }
                return repeat;
            },
            /** What was chosen, written into a copy of the element whose repeat is this one already. */
            fill(tag, as) {
                for (const part of parts) {
                    const { choice } = part;
                    if (!choice) continue;
                    if (choice.fixed !== undefined) putFixed(choice.fixed, part.raw, value => part.set(tag, value), () => part.clear(tag));
                    else part.set(tag, (part.raw ? '__RAW__' : '') + '{{row:' + as + choice.value + '}}');
                }
            }
        };
        return QuickSiteUtils.confirm('', {
            title: word(saved ? 'change' : 'add'), icon: false, wide: true, body: stage,
            confirmText: QSPanelWords.t('common.save'),
            onOpen: dialog => {
                ({ verb, setReady, clearError } = dialog);
                const known = saved && (saved.from.startsWith('row:') || lists.includes(listName(saved.from).split('/')[0]));
                if (known) showFields(saved.from, false);
                else if (!saved && lists.length === 1 && !target.outer.length) showFields(lists[0], true);
                else showLists();
                if (saved && !known) stage.prepend(el('p', { class: 'admin-alert admin-alert--warning', text: word('gone', { source: source(saved.from).name }) }));
            },
            action: () => save(target, form)
        });
    }

    return { open, field, input, button, decode, encode, pathName, pathInputs, fieldLabel, namedFields, holdsNothing, putFixed, word, wordParts };
})();
