/** Select edits the authored tag. Only the panel's own selection snapshot supplies a declaration or a binding. */
const PreviewRepeat = (() => {
    'use strict';

    const { word, wordParts, field, input, button, decode, encode, pathName, pathInputs, fieldLabel, namedFields, holdsNothing, putFixed } = PreviewRepeatForm;
    const el = QSDom.el;

    function walk(node, visit, path = '') {
        if (visit(node, path) === false) return;
        node.children?.forEach((child, index) => walk(child, visit, path + '.' + index));
    }

    /** The element at a path, the repeats around it, the outermost first, and the place of each. */
    function scope(tree, path) {
        const parents = [];
        let nodes = tree;
        for (const index of path.split('.')) {
            const node = nodes?.[index];
            if (!node || node.generatedBy != null || (!node.tag && !node.component && node.textKey === undefined)) return null;
            if (node.component || node.textKey !== undefined) {
                if (parents.length !== path.split('.').length - 1) return null;
            }
            parents.push(node);
            nodes = node.children;
        }
        const tag = parents.pop();
        const outer = [];
        const places = [];
        parents.forEach((parent, i) => {
            if (!parent.repeat) return;
            outer.push(parent.repeat);
            places.push(path.split('.').slice(0, i + 1).join('.'));
        });
        return { tag, outer, places };
    }

    // A numbered source names the same list. Keep the saved spelling, and use the short one for labels and suggestions.
    function listName(from, route, routes = PreviewConfig.routeResolvers) {
        const [head, field, ...rest] = from.split('/');
        const match = /^resolved:r(0|[1-9][0-9]*)$/.exec(head);
        if (!match) return from;
        const config = [].concat(routes?.[route] || [])[Number(match[1])];
        if (!field || !Object.hasOwn(config?.expose || {}, field)) return from;
        return ['resolved:' + field, ...rest].join('/');
    }

    // The names a description gives the fields of each list, a list in an entry followed from the entry around.
    function hints(target) {
        const sources = new Map(Object.entries(PreviewConfig.rowFields[target.info.name] || {})
            .map(([name, paths]) => ['resolved:' + name, paths]));
        target.rows.slice().reverse().forEach(row => {
            const [head, ...parts] = listName(row.from, target.info.name).split('/');
            const prefix = [...parts.map(decode), null];
            const names = (sources.get(head) || []).filter(path => path.length > prefix.length
                && prefix.every((key, index) => key === path[index])).map(path => path.slice(prefix.length));
            sources.set('row:' + row.as + '.value', names);
        });
        return sources;
    }

    // A row source belongs to the enclosing scope. The tag's own values see the new scope.
    function dependencies(tag, visit) {
        const name = 'row:' + tag.repeat.as + '.';
        walk(tag, (node, path) => {
            const shadows = node !== tag && node.repeat?.as === tag.repeat.as;
            if (node !== tag && node.repeat?.from.startsWith(name)) {
                visit(node, 'repeat', path, node.repeat.from, () => { delete node.repeat; });
            }
            if (shadows) return false;
            if (typeof node.textKey === 'string' && node.textKey.startsWith('__RAW__') && node.textKey.includes('{{' + name)) {
                visit(node, 'textKey', path, node.textKey, () => { node.textKey = '__RAW__'; });
            }
            for (const field of ['params', 'data']) {
                const object = node[field];
                for (const [key, value] of Object.entries(object || {})) {
                    if (typeof value === 'string' && value.includes('{{' + name)) {
                        visit(object, key, path, value, () => { delete object[key]; }, field);
                    }
                }
            }
        });
    }

    function rename(tag, alias) {
        const name = 'row:' + tag.repeat.as + '.';
        dependencies(tag, (object, key, path, value, clear, field) => {
            if (!field && key === 'repeat') object.repeat.from = 'row:' + alias + '.' + value.slice(name.length);
            else object[key] = value.replaceAll('{{' + name, '{{row:' + alias + '.');
        });
    }

    const TOKEN = /\{\{(row:[^{}]*)\}\}/g;

    // The tag registry also decides which elements offer alt in a repeat.
    function offersAlt(tag) {
        return PreviewConfig.tagInfo.TRANSLATION_KEY_PARAMS[tag.toLowerCase()]?.includes('alt');
    }

    /** A row value as the panel names it: the name of its entry, then what it takes from it. */
    function valueName(reference) {
        const [head, ...parts] = reference.split('/');
        const [name, kind] = head.slice(4).split('.');
        if (parts.length) return [name, ...parts.map(decode)].join(' \u203a ');
        return word('fieldValue', { name, value: word(kind === 'key' ? 'rowKey' : kind) });
    }

    function readable(value) {
        return value.replace(/^__RAW__/, '').replace(TOKEN, (token, reference) => valueName(reference));
    }

    function removal({ tag, path }) {
        const copy = structuredClone(tag);
        const body = [el('p', { text: word('once') })];
        const replacements = [];
        const listed = new Set();
        function list(root, base) {
            dependencies(root, (object, key, suffix, value, clear, field) => {
                const place = base + suffix;
                if (!field && key === 'repeat') {
                    body.push(el('p', { text: word('dependent', { place, name: object.repeat.as }) }));
                    list(object, place);
                    clear();
                    return;
                }
                // One destination can use both the removed entry and a dependent list's entry.
                const destination = JSON.stringify([place, field, key]);
                if (listed.has(destination)) return;
                listed.add(destination);
                const fixed = input();
                // Words written where a key can stand are marked as words: without it a visitor reads that a translation is missing.
                const raw = value.startsWith('__RAW__')
                    || (field === 'params' && PreviewConfig.tagInfo.TRANSLATABLE_ATTRIBUTES.includes(key));
                const label = word('binding', { place, field: field ? key : word('text'), value: readable(value) });
                body.push(el('label', { class: 'admin-form-group' }, [label, fixed]));
                replacements.push(() => {
                    putFixed(fixed.value, raw, value => { object[key] = value; }, clear);
                });
            });
        }
        list(copy, path);
        delete copy.repeat;
        return { body, build() {
            replacements.forEach(apply => apply());
            return copy;
        } };
    }

    function refusal(response) {
        const error = response?.data?.errors?.find(entry => entry.reason?.startsWith('repeat_'));
        if (!error) return null;
        return word(error.reason === 'repeat_id' ? 'reason.fixedId' : 'reason.' + error.reason.slice(7), { limit: PreviewConfig.repeatDepth });
    }

    function checkSubtree(tag, outer) {
        const ids = [];
        function inspect(node, depth) {
            if (node.repeat) depth++;
            if (depth > PreviewConfig.repeatDepth) throw new Error(word('reason.depth', { limit: PreviewConfig.repeatDepth }));
            if (node.generatedBy != null) throw new Error(word('reason.generated'));
            for (const [name, value] of Object.entries(node.params || {})) {
                if (name.toLowerCase() === 'data-state-list') throw new Error(word('reason.state'));
                if (name.toLowerCase() === 'id') ids.push({ node, name, value });
            }
            node.children?.forEach(child => inspect(child, depth));
        }
        inspect(tag, outer.length);
        return ids;
    }

    function checkReusable(tree, path, tag) {
        const parts = path.split('.');
        let children = tree;
        while (parts.length > 1) {
            const parent = children?.[parts.shift()];
            if (parent?.repeat) throw new Error(word('reason.portable'));
            children = parent?.children;
        }
        walk(tag, node => {
            if (node.repeat) throw new Error(word('reason.portable'));
        });
    }

    function attributes(tag) {
        const allowed = PreviewConfig.repeatAttributes;
        return [...allowed['*'], ...(allowed[tag.toLowerCase()] || [])];
    }

    // Each destination knows how to write its own representation into a fresh copy.
    function destinations(tag, components) {
        const places = [];
        if (tag.component) {
            const component = components.find(item => item.name === tag.component && item.valid);
            for (const slot of component?.variables || []) {
                if (slot.paramName && !attributes(slot.parentTag || '').includes(slot.paramName.toLowerCase())) continue;
                const name = slot.name;
                const bare = name.replace(/^\$/, '');
                const key = Object.hasOwn(tag.data || {}, name) || !Object.hasOwn(tag.data || {}, bare) ? name : bare;
                places.push({
                    role: 'slot', name: bare, address: ['href', 'src'].includes(slot.paramName?.toLowerCase()), label: word('slot', { name }), value: tag.data?.[key], raw: slot.type === 'textKey',
                    set(copy, value) { copy.data = { ...copy.data, [key]: value }; },
                    clear(copy) { delete copy.data?.[key]; }
                });
            }
            return places;
        }
        // A text of the page, or one out of the translations: the value takes its place, and the translation stays.
        function text(node, index) {
            if (typeof node.textKey === 'string') {
                const of = copy => index === undefined ? copy : copy.children[index];
                places.push({ role: 'text', label: word('text'), value: node.textKey, raw: true,
                    set(copy, value) { of(copy).textKey = value; }, clear(copy) { of(copy).textKey = '__RAW__'; } });
            }
        }
        if (!tag.tag) {
            text(tag);
            return places;
        }
        if (!PreviewConfig.tagInfo.SELF_CLOSING_TAGS.includes(tag.tag.toLowerCase())) {
            tag.children?.forEach(text);
            places.push({ role: 'new', label: word('newText'), raw: true,
                set(copy, value) { (copy.children ??= []).push({ textKey: value }); } });
        }
        for (const name of attributes(tag.tag)) {
            const key = Object.keys(tag.params || {}).find(key => key.toLowerCase() === name) || name;
            // Keep a stored binding reachable, even on a tag where the editor offers no new alt text.
            if (name === 'alt' && !offersAlt(tag.tag) && !tag.params?.[key]?.match(TOKEN)) continue;
            places.push({ role: name, label: key, value: tag.params?.[key], raw: PreviewConfig.tagInfo.TRANSLATABLE_ATTRIBUTES.includes(key),
                set(copy, value) { copy.params = { ...copy.params, [key]: value }; }, clear(copy) { delete copy.params?.[key]; } });
        }
        return places;
    }

    /** What a stored text says: its own words, or the site's word at its key, a value of an entry by its name. */
    function saidBy(value, words) {
        return value.startsWith('__RAW__') || value.includes('{{') ? readable(value) : words(value) ?? value;
    }

    /**
     * The parts of an element that a visitor reads or follows, in the order of the page: each text, a picture's image and words, where
     * a link leads, what a component takes. A list inside it is left out: its parts belong to its own form.
     */
    function partsOf(tag, components, words, alias) {
        const parts = [];
        const own = alias && new RegExp('^(?:__RAW__)?\\{\\{row:' + alias + '(\\.(?:value(?:/[^{}]*)?|key|position))\\}\\}$');
        const kinds = { a: 'partLink', button: 'partButton', img: 'partPicture' };
        const notes = { src: 'noteImage', alt: 'noteAlt', href: 'noteHref' };
        function visit(node, trail) {
            if (node.generatedBy != null || (trail.length && node.repeat) || (!node.tag && !node.component)) return;
            const name = node.tag?.toLowerCase();
            const heading = /^h[1-6]$/.test(name || '');
            // What it is or where it leads first, then its words.
            const rank = place => ['src', 'alt', 'href'].indexOf(place.role) + 1 || 9;
            for (const place of destinations(node, components).sort((one, other) => rank(one) - rank(other))) {
                const { role } = place;
                if (role !== 'slot' && role !== 'text' && !(role === 'src' || role === 'href') && !(role === 'alt' && offersAlt(name))) continue;
                const said = role === 'text' ? saidBy(place.value, words) : '';
                if (role === 'text' && said !== '' && said.trim() === '') continue;
                const at = root => trail.reduce((above, index) => above.children[index], root);
                const bound = (own && typeof place.value === 'string' && own.exec(place.value)?.[1]) || null;
                parts.push({
                    role, bound, raw: place.raw, address: place.address ?? (role === 'src' || role === 'href'), words: place.name ?? said,
                    suits: heading ? 'heading' : kinds[name] ? null : 'text',
                    label: role === 'slot' ? place.label : word(kinds[name] || (heading ? 'partHeading' : 'partText')),
                    note: role === 'slot' ? node.component : role === 'text' ? (bound ? '' : said === '' ? word('noText') : word('quoted', { text: said })) : word(notes[role]),
                    set: (root, value) => place.set(at(root), value),
                    clear: root => place.clear(at(root))
                });
            }
            node.children?.forEach((child, index) => visit(child, [...trail, index]));
        }
        visit(tag, []);
        return parts;
    }

    /** Which value of an entry one place shows: the entry's fields with what the first one has, read by the server. */
    function picker(target, place, match, save, read) {
        const source = el('select', { class: 'admin-input' });
        const [head, ...parts] = match?.[1].split('/') || [];
        for (const row of target.rows) {
            const group = el('optgroup', { label: row.as });
            for (const [kind, key] of [['value', 'value'], ['key', 'rowKey'], ['position', 'position']]) {
                group.append(new Option(word(key), 'row:' + row.as + '.' + kind));
            }
            source.append(group);
        }
        if (head) source.value = head;
        const taken = match && head.endsWith('.value') ? parts.map(part => '/' + part).join('') : null;
        const choice = el('select', { class: 'admin-input' });
        const said = el('p', { class: 'admin-hint', role: 'status' });
        const { fields, add, path } = pathInputs([]);
        const typed = el('details', { class: 'preview-repeat-form__more' }, [el('summary', { text: word('more') }),
            el('p', { class: 'admin-hint', text: word('typeInstead') }), fields, add]);
        const choiceField = field('fieldPick', choice);
        let turn = 0;

        function offer(known) {
            const before = choice.value || (taken !== null ? 'f' + taken : '');
            const shown = known.filter(holdsNothing);
            choice.replaceChildren(...shown.map(one => new Option(fieldLabel(one), 'f' + one.path)));
            if (taken !== null && source.value === head && !shown.some(one => one.path === taken)) choice.add(new Option(pathName(taken), 'f' + taken));
            if (Array.from(choice.options).some(option => option.value === before)) choice.value = before;
            choiceField.hidden = !choice.options.length;
        }
        async function update() {
            const mine = ++turn;
            const value = source.value.endsWith('.value');
            choiceField.hidden = typed.hidden = said.hidden = !value;
            if (!value) return;
            const index = target.rows.findIndex(row => source.value === 'row:' + row.as + '.value');
            choice.replaceChildren();
            offer(namedFields(hints(target).get(source.value) || []));
            said.textContent = word('readingFields');
            const row = target.rows[index];
            const answer = await read(row.from, row.key ?? null, target.rowPlaces[index]);
            if (mine !== turn) return;
            if (answer?.fields?.length) offer(answer.fields);
            said.textContent = answer?.message || word(answer?.fields?.length ? 'asTheFirst' : choice.options.length ? 'noValuesNames' : 'noValues');
        }
        source.onchange = update;
        update();
        const body = [field('pick', source), choiceField, said, typed];
        if (!match && typeof place.value === 'string' && place.value !== '') {
            const replaced = el('p', { text: word('replaces', { value: saidBy(place.value, target.words) }) });
            body.unshift(replaced);
            if (place.role === 'text') target.askWords().then(words => { replaced.textContent = word('replaces', { value: saidBy(place.value, words) }); });
        }
        QuickSiteUtils.confirm('', {
            title: word('insert'), icon: false, body, focus: source,
            confirmText: QSPanelWords.t('common.save'),
            action: () => save(target, { build() {
                const copy = structuredClone(target.tag);
                let reference = source.value;
                if (!typed.hidden) {
                    const written = path();
                    if (written === '' && !choice.value) {
                        typed.open = true;
                        throw new Error(word('chooseField'));
                    }
                    reference += written || choice.value.slice(1);
                }
                const token = '{{' + reference + '}}';
                const value = match
                    ? place.value.slice(0, match.index) + token + place.value.slice(match.index + match[0].length)
                    : (place.raw ? '__RAW__' : '') + token;
                place.set(copy, value);
                return copy;
            } })
        });
    }

    function valueRows(target, save, read) {
        return destinations(target.tag, target.components).map(place => {
            const line = el('div', { class: 'preview-repeat__row' }, [el('span', { text: place.label })]);
            const matches = typeof place.value === 'string' ? [...place.value.matchAll(TOKEN)] : [];
            if (!matches.length) line.append(' ', button(word('insert'), () => picker(target, place, null, save, read)));
            for (const match of matches) {
                line.append(' ', button(valueName(match[1]), () => picker(target, place, match, save, read)));
            }
            return line;
        });
    }

    function create(panel) {
        const block = document.getElementById('ctx-repeat');
        const details = document.getElementById('ctx-repeat-details');
        const live = document.getElementById('ctx-repeat-live');
        const change = document.getElementById('ctx-repeat-change');
        const remove = document.getElementById('ctx-repeat-remove');
        const values = document.getElementById('ctx-repeat-values');
        const list = document.getElementById('ctx-repeat-list');
        const fill = document.getElementById('ctx-repeat-fill');
        let active = null;
        let held = null;    // what select() was last given, for a menu that shows the block later
        let slots = null;   // the open dialog of a component's values, drawn again with the block
        let opening = false;
        let foldedFor = null;   // the element, and whether it repeats, that the fold was last set for
        let saved = false;      // a save is being drawn
        let known = null;   // the page's structure as last read, and the element it was read for

        /**
         * The structure of the page, for the element pressed: read once and kept for the next ones, as each read is a line of
         * the project's history. Read again for the same element pressed again, after anything this panel writes, by any
         * tool, and when a page starts. What somebody else wrote meanwhile, the save finds: it reads for itself.
         */
        async function structure(info, path) {
            if (known && (known.name !== info.name || known.path === path)) known = null;
            const tree = known ? known.tree : await panel.readStructure(info).catch(() => null);
            known = tree && { name: info.name, path, tree };
            return tree;
        }

        const forget = () => { known = null; };

        /**
         * getRepeatEntry for an element: what a reference reads there, by its key or its first entry; null when nobody could be asked,
         * and the limit's own sentence when one is reached. It counts in the write rate: asked on a press alone, never by a selection.
         */
        function reader(target) {
            return async (from, key = null, nodeId = target.path) => {
                const query = { page: target.info.name, from, key, nodeId: from.startsWith('row:') ? nodeId : null };
                for (const [name, value] of Object.entries(panel.addressValues(target.info.name))) query['routeParams[' + name + ']'] = value;
                const result = await QuickSiteAdmin.apiRequest('getRepeatEntry', 'GET', null, [], query).catch(() => null);
                if (result?.status === 429) return { state: 'limited', message: result.data?.message || '' };
                return (result?.ok && result.data?.data) || null;
            };
        }

        /** Where a reference reads its list: the API and the endpoint of the page's source, or the entry it is in. */
        function sourceOf(target, routes = PreviewConfig.routeResolvers) {
            const refs = panel.sources(target.info.name, routes);
            return from => {
                const [head, ...parts] = listName(from, target.info.name, routes).split('/');
                if (from.startsWith('row:')) return { name: parts.map(decode).join(' \u203a ') || word('value'), entry: head.slice(4, -6) };
                const name = [head.slice(9), ...parts.map(decode)].join(' \u203a ');
                const ref = refs.get(head.slice(9)) || '';
                if (ref === PreviewConfig.helpSource) return { name, help: true };
                const [api, endpoint] = PreviewConfig.sourceNames[ref] || ref.replace(/^@/, '').split('/');
                return { name, api, endpoint: endpoint || api };
            };
        }

        /** The block's words: the list, where it comes from, with the way to where that is set, and whether the page shows its data. */
        function describe(target) {
            const { repeat } = target.tag;
            live.hidden = !repeat;
            if (!repeat) {
                details.replaceChildren(word('what'));
                return;
            }
            const { name, api, endpoint, entry, help } = sourceOf(target)(repeat.from);
            const bold = text => el('strong', { text });
            const count = target.count === null ? null : QSPanelWords.number(target.count);
            const from = help ? [word('fromHelp')] : entry ? wordParts('fromEntry', { name: bold(entry) })
                : api ? wordParts('fromApi', { api: bold(api), endpoint }) : [word('fromNothing')];
            details.replaceChildren(...wordParts(repeat.key !== undefined ? 'summaryOne' : !target.count ? 'summary' : target.count === 1 ? 'summaryOnly' : 'summaryCount',
                { from: bold(name), key: repeat.key, count, source: el('span', {}, from) }), ' ',
                ...(entry ? [] : [el('a', { class: 'admin-link', href: PreviewConfig.sitemapUrl, target: '_blank', rel: 'noopener', text: word('openSitemap') })]));
            const on = panel.live();
            live.classList.toggle('preview-repeat__live--on', on);
            live.replaceChildren(word(!on ? 'liveOff' : target.count === 0 ? 'liveNone' : 'liveOn'), ' ', el('button', { type: 'button', class: 'admin-link', text: word(on ? 'turnOff' : 'turnOn'),
                onclick: () => { if (current(target)) panel.redraw(target, !on); pause(); } }));
        }
        window.addEventListener('quicksite:command-answered', event => { if (event.detail.method !== 'GET') forget(); });

        // The page is drawn again: the buttons go with the old one, and come back when the element is said again.
        function pause() {
            active = null;
            values.replaceChildren();
            block.hidden = true;
        }

        function clear() {
            pause();
            held = null;
        }

        /** Whether the panel still has the element a form was opened for. Selecting it again changes nothing: the save reads it again. */
        function stands(target) {
            return panel.offered(block) && panel.selected(target.struct, target.path);
        }

        function current(target) {
            return active === target && stands(target);
        }

        async function select(info, path, count = null) {
            clear();
            held = [info, path, count];
            if (!panel.offered(block) || info?.type !== 'page' || info.name === '404' || !path) return;
            const target = { info, path, struct: 'page-' + info.name, count, words: () => null, askWords: () => siteWords(target) };
            if (!panel.selected(target.struct, path)) return;
            active = target;
            const tree = await structure(info, path);
            if (!current(target)) return;
            if (!tree) {
                panel.showToast(QSPanelWords.t('preview.structureReadFailed'), 'error');
                return;
            }
            const selection = scope(tree, path);
            if (!selection) return;
            Object.assign(target, selection);
            const repeat = target.tag.repeat;
            describe(target);
            change.textContent = word(repeat ? 'change' : 'add');
            remove.hidden = !repeat;
            const element = !!target.tag.tag && target.tag.textKey === undefined && !target.tag.component;
            list.hidden = !element;
            // The nearest entry first, each with the place of the element it repeats.
            target.rows = [...(repeat ? [repeat] : []), ...target.outer.slice().reverse()];
            target.rowPlaces = [...(repeat ? [path] : []), ...target.places.slice().reverse()];
            // Folded on the element that repeats, whose form fills it; left as the person put it while the element stays the same.
            const shown = path + (repeat ? ' repeated' : '');
            if (shown !== foldedFor) fill.open = !repeat;
            foldedFor = shown;
            if (target.rows.length) {
                if (target.tag.component) {
                    const result = await QuickSiteAdmin.apiRequest('listComponents');
                    if (!current(target)) return;
                    target.components = result.data?.data?.components || [];
                }
                values.replaceChildren(...valueRows(target, save, reader(target)));
                slots?.replaceChildren(...valueRows(target, save, reader(target)));
            }
            fill.hidden = !values.childElementCount;
            block.hidden = !element && fill.hidden;
            // A save drew the block again: the keyboard comes back to it, unless it went elsewhere.
            if (saved && document.activeElement === document.body) (element ? change : values.querySelector('button'))?.focus();
            saved = false;
        }

        function holdsComponent(tag) {
            let holds = false;
            walk(tag, node => { if (node.component) holds = true; });
            return holds;
        }

        /** The site's word at a key, read when the element holds a text of the translations. */
        async function siteWords(target) {
            let keys = false;
            walk(target.tag, node => { if (typeof node.textKey === 'string' && !node.textKey.startsWith('__RAW__')) keys = true; });
            return keys ? panel.siteWords() : () => null;
        }

        async function open(target) {
            if (opening || !target) return;
            opening = true;
            const [result, words, components] = await Promise.all([QuickSiteAdmin.apiRequest('getSiteMap'), siteWords(target),
                target.components || !holdsComponent(target.tag) ? target.components
                    : QuickSiteAdmin.apiRequest('listComponents').then(answer => answer.data?.data?.components || [])]).finally(() => { opening = false; });
            if (!stands(target)) return;
            target.words = words;
            target.components = components;
            const routes = result.ok && result.data?.data?.routeResolvers;
            if (!routes) return panel.showToast(word('sourcesUnreadable'), 'error');
            const read = reader(target);
            const lists = Array.from(panel.sources(target.info.name, routes).keys(), name => 'resolved:' + name);
            const used = new Set(target.outer.map(parent => parent.as));
            walk(target.tag, node => {
                if (node !== target.tag && node.repeat && node.repeat.as !== target.tag.repeat?.as) used.add(node.repeat.as);
            });
            const named = hints(target);
            // The lists each entry around holds, the nearest first: asked once, when the lists are shown. Without an answer, those
            // the API's description names.
            let asked = null;
            const more = () => asked ??= Promise.all(target.outer.map(async (row, i) => {
                const head = 'row:' + row.as + '.value';
                const answer = await read(row.from, row.key ?? null, target.places[i]);
                const paths = answer?.fields?.length ? answer.fields.filter(one => one.kind === 'array').map(one => one.path)
                    : (named.get(head) || []).filter(path => path.length > 1 && path.indexOf(null) === path.length - 1).map(path => encode(path.slice(0, -1)));
                return { limit: answer?.message, lists: paths.map(path => head + path) };
            })).then(found => ({ limit: found.find(one => one.limit)?.limit, lists: found.reverse().flatMap(one => one.lists) }));
            return PreviewRepeatForm.open({
                target, lists, more, used, read, save,
                listName: from => listName(from, target.info.name, routes),
                parts: partsOf(target.tag, target.components || [], target.words, target.tag.repeat?.as),
                source: sourceOf(target, routes),
                named: from => {
                    const [head, ...parts] = listName(from, target.info.name, routes).split('/');
                    const inside = [...parts.map(decode), null];
                    return namedFields((named.get(head) || []).filter(path => path.length > inside.length && inside.every((name, i) => name === path[i]))
                        .map(path => path.slice(inside.length)));
                },
                needsAddress: panel.addressMissing(target.info.name)
            });
        }

        async function save(target, form) {
            if (!stands(target)) throw new Error(word('stale'));
            let tag;
            if (form.build) {
                tag = form.build();
            } else {
                const repeat = form.declaration();
                const taken = form.used.has(repeat.as);
                if (taken || !new RegExp('^' + PreviewConfig.repeatName + '$').test(repeat.as)) {
                    form.showName();
                    throw new Error(word(taken ? 'reason.name' : 'invalidName'));
                }
                tag = structuredClone(target.tag);
                if (tag.repeat && tag.repeat.as !== repeat.as) rename(tag, repeat.as);
                tag.repeat = repeat;
                form.fill(tag, repeat.as);
                const ids = checkSubtree(tag, target.outer);
                if (ids.length && repeat.key === undefined) {
                    const names = QSPanelWords.list(ids.map(id => String(id.value)));
                    if (!await QuickSiteUtils.confirm(word('reason.id', { ids: names }))) return false;
                    for (const { node, name } of ids) delete node.params[name];
                }
            }
            const tree = await panel.readStructure(target.info);
            if (!tree) throw new Error(QSPanelWords.t('preview.structureReadFailed'));
            const fresh = scope(tree, target.path);
            if (!stands(target) || JSON.stringify([fresh?.tag, fresh?.outer]) !== JSON.stringify([target.tag, target.outer])) {
                throw new Error(word('stale'));
            }
            const result = await QuickSiteAdmin.apiRequest('editStructure', 'PATCH', {
                ...target.info, nodeId: target.path, structure: tag
            });
            if (!result.ok) throw new Error(refusal(result) || result.data?.message || QSPanelWords.t('common.saveFailed'));
            panel.broadcastStructureChanged();
            slots?.replaceChildren();
            if (stands(target)) {
                // A list was chosen, so its data was asked for: the page shows it, once an entry was read. Saved before the answer
                // came, the page stays as it is.
                panel.redraw(target, form.wasRead?.(), form.whyNot?.());
                saved = true;
                pause();
            }
            return true;
        }

        change.addEventListener('click', () => open(active));
        remove.addEventListener('click', () => {
            const target = active;
            if (!target) return;
            const form = removal(target);
            QuickSiteUtils.confirm('', {
                title: word('remove'), body: form.body, confirmText: QSPanelWords.t('common.remove'),
                action: () => save(target, form)
            });
        });
        async function component(struct, path) {
            // Asked while the page is drawn again: the element is read now.
            if (!active && held) await select(...held);
            if (!active?.tag?.component || !current(active) || active.struct !== struct || active.path !== path
                || !values.childElementCount) return false;
            slots = el('div', { class: 'admin-modal-dialog__body' }, valueRows(active, save, reader(active)));
            const close = QSControls.close(QSPanelWords.t('common.close'), () => {
                slots = null;
                modal.close();
            });
            const box = el('div', { class: 'admin-modal-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-label': active.tag.component }, [close,
                el('div', { class: 'admin-modal-dialog__content' }, [
                    el('h3', { class: 'admin-modal-dialog__title', text: active.tag.component }), slots])]);
            const modal = QuickSiteUtils.openModal(box, {
                focusable: () => QuickSiteUtils.focusables(box), first: slots.querySelector('button'), dismiss: () => close.click()
            });
            return true;
        }

        // The menu of the whole panel was chosen while an element stood selected.
        const refresh = () => { if (held && !active) select(...held); };

        return { select, clear, component, refresh, forget };
    }

    return { create, checkReusable, refusal };
})();
