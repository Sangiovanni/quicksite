/**
 * New Project: the Dashboard's dialog that makes a project, left blank or started from one of the site templates.
 *
 * ONE WAY TO OPEN IT: QSNewProject.open(). The New Project button calls it, so does the address `?create=project` (the
 * memberships page's link for somebody in no project), and any script of the Dashboard may, from DOMContentLoaded on:
 *
 *   QSNewProject.open()                       answers true when it opened; false for somebody who may not run createProject,
 *                                             or when it is open already
 *   QSNewProject.open({ show: 'quicksite' })  opens on that template's preview, in large; Back leads to the first page
 *
 * Its static parts are templates/partials/new-project.php: one box in the panel's one modal, whose pages take each other's
 * place (showPage()). The cards and the preview are the shared picker's (QSTemplatePicker), and a template's run is the
 * shared runner's (QSWorkflowRunner), on the project the answer to createProject names, never on the page's own.
 *
 * What a person types lives in the fields of the first page, and in `draft` for the rest, until the dialog closes. Nothing of
 * it is kept after, but for a stopped run's rest, which the runner keeps as the visual editor does, so that the editor's
 * Workflows offers it too.
 *
 * Once a project is made and the panel stays where it is, the page is told by two events: 'quicksite:project-made' (its
 * detail the project's id), which the Dashboard reads its list and figures again for, and 'quicksite:memberships-changed'.
 */
window.QSNewProject = (function () {
    'use strict';

    /** The workflow that makes a site from a template. */
    const WORKFLOW = 'start-from-template';
    /** The template of QuickSite's own site, whose preview somebody in no project is shown the way to. */
    const OWN_SITE = 'quicksite';
    /** The fact that starts as the project's name. */
    const NAME_FACT = 'businessName';
    /** The first card: not a template, and drawn as one. */
    const BLANK = '';

    /** Each part of a run, by its workflow, and what each command does, as the dialog says them (dashboard.newProject.part and .does). */
    const PARTS = {
        'fresh-start': 'prepare', 'setup-languages': 'languages', 'update-lang-switch': 'languageSwitch',
        'setup-theme-switch': 'themeSwitch', 'start-from-template': 'site'
    };
    const DOES = {
        addRoute: 'pages', deleteRoute: 'pages', editStructure: 'pages', deleteComponent: 'pages',
        uploadMedia: 'pictures', deleteMedia: 'pictures', editFavicon: 'pictures',
        setTranslationKeys: 'words', cleanOrphanTranslations: 'words',
        editStyles: 'look', setRootVariables: 'look', setThemeMode: 'look',
        addLang: 'languages', deleteLang: 'languages', setDefaultLang: 'languages',
        setPrivacyHost: 'privacy', setPrivacyCookieSection: 'privacy', generateCookiePolicy: 'privacy', generatePrivacyPolicy: 'privacy'
    };
    /** What a step sent a second time answers when its first sending was done and its answer lost: it is done. */
    const ALREADY_DONE = ['route.already_exists', 'route.not_found', 'conflict.duplicate'];
    /** The answers that are not the server's word on a creation: the project may be there all the same. */
    const NO_ANSWER = ['client.network_error', 'client.empty_response', 'client.non_json_response'];

    const el = (name) => document.getElementById('new-project-' + name);
    const say = (path, params) => QSPanelWords.t('dashboard.newProject.' + path, params);
    const ask = (...request) => window.QuickSiteAdmin.apiRequest(...request);
    const answerOf = (result) => (result && result.ok && result.data && result.data.data) || null;

    /** A word of the shared picker or runner, which read theirs under `preview`; the preview's note is this dialog's own. */
    function sharedWord(name, params) {
        return name === 'workflowsTemplatePreviewNote' ? say('previewNote') : QSPanelWords.t('preview.' + name, params);
    }

    let box = null;         // the dialog's box
    let shown = null;       // its openModal() handle while it is open
    let page = '';          // the page shown
    let busy = false;       // a request that must not be sent twice is out
    let draft = null;       // this opening's choices: {choice, others, dark, facts, scroll}
    let job = null;         // the project being made
    let inside = null;      // the preview shown (previewInside())
    let backTo = null;      // what takes the focus when the preview goes

    let templateSearch = null;
    let catalogue = null;   // listSiteTemplates' answer, its templates in the cards' order: read once
    let tongues = null;     // getLanguageList's answer: read once
    let reading = null;     // the two being read
    const madeHere = new Set();   // the projects this page made: the page's own list does not hold them

    // ------------------------------------------------------------------
    // The dialog: its pages, its errors, its close
    // ------------------------------------------------------------------

    /** Show one page of the dialog, its foot with it, and give the focus to `focus`. */
    function showPage(name, focus) {
        const body = box.querySelector('.new-project__body');
        if (page === 'start' && name !== 'start') draft.scroll = [body.scrollTop, el('cards').scrollTop];
        if (page === 'preview' && name !== 'preview') dropPreview();
        page = name;
        box.querySelectorAll('[data-page]').forEach((part) => { part.hidden = part.dataset.page !== name; });
        refuse('');
        const back = name === 'start' ? draft.scroll : null;
        body.scrollTop = back ? back[0] : 0;
        if (back) el('cards').scrollTop = back[1];
        if (focus) focus.focus({ preventScroll: !!back });
    }

    /** What the server refused, under the page shown; '' takes it away. */
    function refuse(text) {
        const line = el('refusal');
        line.textContent = text;
        line.hidden = text === '';
        if (text !== '') line.scrollIntoView({ block: 'nearest' });
    }

    /** What is wrong with a field, under it; '' takes it away. */
    function fieldError(line, control, text) {
        line.textContent = text;
        line.hidden = text === '';
        if (text === '') control.removeAttribute('aria-invalid');
        else control.setAttribute('aria-invalid', 'true');
    }

    /** What a person presses for the language: the searchable list's own button, once it has one. */
    function languageControl() {
        const select = el('language');
        return select._qsPicker ? select._qsPicker.triggerEl : select;
    }

    function close() {
        if (!shown) return;
        dropPreview();
        const handle = shown;
        shown = null;
        page = '';
        handle.close();
    }

    /** The ×: it stops a run that is under way, and everywhere else leaves the dialog. */
    function onClose() {
        if (page === 'run') { stop(); return; }
        if (!busy) leave();
    }

    /**
     * Escape, and a click beside the dialog: one step back where the page has one, so that a key or a click that missed loses
     * nothing typed; the dialog closed elsewhere. During a run they do nothing: the × and Stop stop it.
     */
    function onDismiss() {
        if (busy || page === 'run') return;
        if (page === 'preview') leavePreview();
        else if (page === 'details') leaveDetails();
        else if (page === 'delete') showPage('stopped', el('over'));
        else leave();
    }

    /** Leave the dialog: a project it has made stays, and the page shows it. */
    function leave() {
        if (page === 'stopped' || page === 'delete') { keepAsItIs(); return; }
        if (page === 'unswitched') { stayHere(); return; }
        const unanswered = page === 'unanswered';
        close();
        if (unanswered) tellPage(null);
    }

    /** The browser asks before the tab is closed while something is being made. */
    function warnBeforeLeaving(on) {
        if (on) window.addEventListener('beforeunload', askBeforeLeaving);
        else window.removeEventListener('beforeunload', askBeforeLeaving);
    }

    function askBeforeLeaving(e) {
        e.preventDefault();
        e.returnValue = '';
    }

    // ------------------------------------------------------------------
    // The first page: the name, the language, the cards
    // ------------------------------------------------------------------

    /** The templates and the languages, each read once; a read that failed is asked again by the next call. */
    function read() {
        if (reading) return reading;
        reading = Promise.all([
            catalogue || ask('listSiteTemplates', 'GET', null, [], { lang: QSPanelWords.lang }).then(answerOf),
            tongues || ask('getLanguageList').then(answerOf)
        ]).then(([templates, languages]) => {
            if (!catalogue && templates) {
                // Kind by kind, in the kinds' order, each kind's own in its files' order: the order the editor shows.
                const kinds = QSTemplatePicker.groupKinds(templates.kinds, templates.templates, '');
                const inOrder = kinds.reduce((all, kind) => all.concat(kind.templates), []);
                catalogue = Object.assign({}, templates, { templates: inOrder.length ? inOrder : templates.templates });
            }
            tongues = tongues || languages;
            reading = null;
        });
        return reading;
    }

    /** Read what the first page offers and draw it; what did not come is said, and may be asked for again. */
    async function fill() {
        const opening = draft;
        const waiting = !(catalogue && tongues);
        el('loading').hidden = !waiting;
        el('failed').hidden = true;
        if (waiting) await read();
        if (opening !== draft || !shown) return;
        el('loading').hidden = true;
        if (tongues) fillLanguages();
        if (catalogue) addCards();
        if (!catalogue || !tongues) {
            el('failed-text').textContent = say(catalogue ? 'languagesFailed' : 'templatesFailed');
            el('failed').hidden = false;
        }
        showLanguageProblem();
        const own = templateById(OWN_SITE);
        el('own').hidden = !(own && own.preview && !QUICKSITE_CONFIG.currentProject);
    }

    function templateById(id) {
        return (catalogue && catalogue.templates.find((t) => t.id === id)) || null;
    }

    /** The main languages offered: the installation's, its default one chosen, as createProject takes when none is sent. */
    function fillLanguages() {
        const select = el('language');
        if (select.options.length > 1) return;
        tongues.languages.forEach((l) => {
            // Its name in the panel's language as the item's line, which the search matches too ("Dutch" finds Nederlands).
            const named = QSPanelWords.languageName(l.code, l.name);
            select.appendChild(QSDom.el('option', Object.assign({ value: l.code, text: ownName(l.code) },
                named ? { dataset: { description: named } } : {})));
        });
        chooseDefaultLanguage();
    }

    function chooseDefaultLanguage() {
        const select = el('language');
        const usual = tongues && tongues.default_language;
        select.value = Array.from(select.options).some((o) => o.value === usual) ? usual : '';
        if (select._qsPicker) select._qsPicker.refresh();
    }

    /** A language as the list shows it: its own name and its code. */
    function ownName(code) {
        const l = tongues.languages.find((one) => one.code === code);
        return l && l.name && l.name !== code ? l.name + ' (' + code + ')' : code;
    }

    /** A language as a sentence says it: its name in the panel's language. */
    function spokenName(code) {
        return QSPanelWords.languageName(code) || ownName(code);
    }

    function cardOptions() {
        return {
            name: 'new-project-start',
            value: draft.choice ? draft.choice.id : BLANK,
            imageBase: catalogue ? catalogue.imageBase : '',
            previewBase: catalogue ? catalogue.previewBase : '',
            word: sharedWord,
            onChange: choose,
            previewLanguage: () => '',
            onPreview: showPreview,
            renderDescription: (template, text) => {
                if (template.id === BLANK) text.appendChild(QSDom.el('span', { class: 'preview-contextual-ai-tools__template-line', text: say('blankLine') }));
            }
        };
    }

    /** The first card, there before the list has come. */
    function drawBlankCard() {
        const blank = { id: BLANK, title: say('blank'), icon: '+', picture: null, preview: null };
        el('cards').replaceChildren(QSTemplatePicker.renderCard(blank, cardOptions()));
        templateSearch.input.value = '';
        templateSearch.refresh();
        sayChoice();
    }

    function addCards() {
        const cards = el('cards');
        if (cards.children.length > 1) return;
        const options = cardOptions();
        const labels = new Map(catalogue.kinds.map((kind) => [kind.value, kind.label]));
        cards.append(...catalogue.templates.map((template) => QSTemplatePicker.renderCard(template, {
            ...options, kindLabel: labels.get(template.kind) || sharedWord('workflowsTemplateKindOther')
        })));
        templateSearch.refresh();
    }

    function choose(id, card) {
        draft.choice = id === BLANK ? null : templateById(id);
        el('cards').querySelectorAll('.preview-contextual-ai-tools__template-card').forEach((one) => {
            one.classList.toggle('preview-contextual-ai-tools__template-card--chosen', one === card);
        });
        templateSearch.refresh();
        sayChoice();
        refuse('');
        showLanguageProblem();
    }

    /** The name of the card chosen, over the cards, and what the main button does with it. */
    function sayChoice() {
        el('picked').textContent = draft.choice ? draft.choice.title : say('blank');
        el('go').textContent = draft.choice ? QSPanelWords.t('common.next') : QSPanelWords.t('dashboard.projects.createBtn');
    }

    /** The template's languages that the installation offers too: the ones its site may be made in. */
    function sharedLanguages(template) {
        return tongues ? QSTemplatePicker.languageOverlap(template, tongues.languages.map((l) => l.code)) : [];
    }

    /** Why the main language does not go with the template chosen, or ''. The page says it and changes nothing itself. */
    function languageProblem() {
        const template = draft.choice;
        if (!template) return '';
        if (!tongues) return say('languagesNeeded');
        const shared = sharedLanguages(template);
        if (shared.length === 0) return say('languageNone', { name: template.title });
        const code = el('language').value;
        if (shared.includes(code)) return '';
        const languages = QSPanelWords.list(shared.map(spokenName));
        return code ? say('languageOther', { name: template.title, language: spokenName(code), languages })
            : say('languageMissing', { name: template.title, languages });
    }

    function showLanguageProblem() {
        fieldError(el('language-error'), languageControl(), languageProblem());
    }

    /** The project's name as it is sent, trimmed; the first field that is wrong takes the focus, and the answer is then null. */
    function checkedName() {
        const name = el('name').value.trim();
        fieldError(el('name-error'), el('name'), name === '' ? QSPanelWords.t('dashboard.projects.nameRequired') : '');
        showLanguageProblem();
        if (name === '') { el('name').focus(); return null; }
        if (languageProblem() !== '') { languageControl().focus(); return null; }
        return name;
    }

    /** The editor opens only on the project the panel switches to. */
    function syncEditorBox() {
        el('editor-box').hidden = !el('switch').checked;
    }

    // ------------------------------------------------------------------
    // A template in large
    // ------------------------------------------------------------------

    /** A template's preview in place of the cards. Looking chooses nothing. */
    function showPreview(template, button) {
        backTo = button || null;
        const code = el('language').value;
        const parts = QSTemplatePicker.previewInside(template,
            template.preview.languages.includes(code) ? code : QSPanelWords.lang, catalogue.previewBase, sharedWord);
        showPage('preview');
        inside = parts;
        el('preview-title').textContent = parts.title;
        if (parts.themes) el('preview-title').after(parts.themes);
        const line = template.description ? [QSDom.el('p', { class: 'new-project__line', text: template.description })] : [];
        el('preview').replaceChildren(...line, parts.notes, parts.frame);
        el('preview-back').focus();
    }

    /** The preview's frame, and what listens to it, go with its page. */
    function dropPreview() {
        if (!inside) return;
        inside.stop();
        if (inside.themes) inside.themes.remove();
        inside = null;
        el('preview').replaceChildren();
    }

    function leavePreview() {
        showPage('start', backTo && backTo.isConnected ? backTo : el('name'));
        backTo = null;
    }

    /** Opened on a template in large: its preview once the list has come, the first page when it cannot be shown. */
    async function openOnPreview(id) {
        const opening = draft;
        showPage('preview');
        el('preview-title').textContent = '';
        el('preview').replaceChildren(QSDom.el('p', { class: 'new-project__list', role: 'status' },
            [QSDom.el('span', { class: 'admin-spinner' }), ' ' + QSPanelWords.t('common.loading')]));
        await fill();
        if (opening !== draft || !shown || page !== 'preview') return;
        const template = templateById(id);
        if (template && template.preview) showPreview(template);
        else leavePreview();
    }

    // ------------------------------------------------------------------
    // The second page, for a template
    // ------------------------------------------------------------------

    function fieldOf(id) {
        return catalogue.fields.find((field) => field.id === id) || { id: id, label: id, help: '', validation: null };
    }

    function showDetails() {
        const template = draft.choice;
        const main = el('language').value;
        el('details-title').textContent = template.title;

        const others = sharedLanguages(template).filter((code) => code !== main);
        el('others').hidden = others.length === 0;
        el('others-list').replaceChildren(...others.map(renderOther));

        const dark = fieldOf('darkMode');
        el('dark-box').hidden = !template.dark;
        el('dark').checked = draft.dark;
        el('dark-label').textContent = dark.label;
        el('dark-help').textContent = dark.help;

        const facts = factsOf(template);
        el('examples').textContent = say(facts.length ? 'examplesLeft' : 'examples');
        el('examples').hidden = facts.length > 0 && !facts.some((field) => field.type === 'text' && !field.required);
        el('facts').replaceChildren(...facts.map(renderFact));
        updateFactVisibility();
        showPage('details', el('details-title'));
    }

    function leaveDetails() {
        showPage('start', el('go'));
    }

    /** The facts a template asks for, as the workflow's own fields, in its form's order. */
    function factsOf(template) {
        return catalogue.fields.filter((field) => template.asks.includes(field.id));
    }

    /** What a fact holds now: what was typed, else the project's name for the one that starts as it. */
    function factValue(id) {
        if (id in draft.facts) return draft.facts[id];
        if (id === NAME_FACT) return el('name').value.trim();
        const field = fieldOf(id);
        return field.type === 'checkbox' ? field.default === true : (field.default || '');
    }

    function factVisible(field) {
        return QSTemplatePicker.isVisible(field.condition, draft.facts, { template: draft.choice });
    }

    function updateFactVisibility() {
        let required = false;
        factsOf(draft.choice).forEach((field) => {
            const group = document.getElementById('new-project-fact-' + field.id + '-group');
            group.hidden = !factVisible(field);
            required = required || (!group.hidden && field.required);
        });
        el('optional').hidden = required;
    }

    function renderOther(code) {
        const input = QSDom.el('input', { type: 'checkbox', value: code });
        input.checked = draft.others.has(code);
        input.addEventListener('change', () => {
            if (input.checked) draft.others.add(code);
            else draft.others.delete(code);
        });
        return QSDom.el('label', { class: 'admin-checkbox' }, [input, QSDom.el('span', { text: ownName(code) })]);
    }

    function renderFact(field) {
        const id = 'new-project-fact-' + field.id;
        const checkbox = field.type === 'checkbox';
        const input = QSDom.el('input', {
            type: checkbox ? 'checkbox' : 'text', id: id,
            'aria-describedby': id + '-help ' + id + '-error'
        });
        if (checkbox) {
            input.checked = factValue(field.id);
        } else {
            input.className = 'admin-input';
            input.placeholder = field.placeholder || '';
            input.value = factValue(field.id);
        }
        const error = QSDom.el('p', { class: 'new-project__error', id: id + '-error', role: 'alert' });
        error.hidden = true;
        input.addEventListener('input', () => {
            draft.facts[field.id] = checkbox ? input.checked : input.value;
            if (checkbox) updateFactVisibility();
            // Once said wrong, a value is judged as it is corrected.
            if (!error.hidden) fieldError(error, input, factProblem(field));
        });
        const label = checkbox
            ? QSDom.el('label', { class: 'admin-checkbox', for: id }, [input, QSDom.el('span', { text: field.label })])
            : QSDom.el('label', { class: 'admin-label', for: id, text: field.label });
        return QSDom.el('div', { class: 'admin-form-group', id: id + '-group' }, [
            label,
            ...(checkbox ? [] : [input]),
            QSDom.el(checkbox ? 'div' : 'small', { class: 'admin-hint', id: id + '-help', text: field.help }),
            error
        ]);
    }

    /** What is wrong with a fact, by the checks the editor's form makes. */
    function factProblem(field) {
        if (!factVisible(field)) return '';
        const value = factValue(field.id);
        return QSTemplatePicker.validateParam(field, typeof value === 'string' ? value.trim() : value, sharedWord).join(' · ');
    }

    /** Whether every fact may be sent; the first that may not takes the focus. */
    function checkFacts() {
        let first = null;
        factsOf(draft.choice).forEach((field) => {
            const input = document.getElementById('new-project-fact-' + field.id);
            const problem = factProblem(field);
            fieldError(document.getElementById(input.id + '-error'), input, problem);
            if (problem !== '' && !first) first = input;
        });
        if (first) first.focus();
        return !first;
    }

    /** The workflow's parameters, as the editor's form sends them: every field has its value, an empty one where it is not asked. */
    function paramsOf(template) {
        const main = el('language').value;
        const shared = sharedLanguages(template);
        const languages = [main].concat(shared.filter((code) => code !== main && draft.others.has(code)));
        const params = {
            template: template.id, multilingual: languages.length > 1, languages: languages, language: main,
            darkMode: template.dark && draft.dark
        };
        catalogue.fields.forEach((field) => {
            if (field.id in params) return;
            const value = template.asks.includes(field.id) && factVisible(field) ? factValue(field.id) : '';
            params[field.id] = typeof value === 'string' ? value.trim() : value;
        });
        return params;
    }

    // ------------------------------------------------------------------
    // Making the project
    // ------------------------------------------------------------------

    /** The main button of the first page: a blank project is made, a template asks its details first. */
    function submitStart() {
        if (busy) return;
        const name = checkedName();
        if (name === null) return;
        if (draft.choice) showDetails();
        else make(name);
    }

    function submitDetails() {
        if (busy || !checkFacts()) return;
        make(el('name').value.trim());
    }

    /** Make the project: one request, whatever is pressed meanwhile; then, for a template, its site. */
    async function make(name) {
        if (busy) return;
        busy = true;
        const template = draft.choice;
        const language = el('language').value;
        job = {
            template: template, name: name, language: language, label: name, id: null,
            params: template ? paramsOf(template) : null,
            switchTo: el('switch').checked, editor: el('switch').checked && el('editor').checked,
            switched: false, stop: false, done: 0, rest: null, kept: false, lost: false
        };
        const body = { name: name, switch_to: job.switchTo };
        if (language) body.language = language;
        warnBeforeLeaving(true);
        refuse('');
        if (template) {
            showPage('run', el('run-title'));
            el('run-title').textContent = say('making', { name: name });
            el('run-part').textContent = say('makingProject');
            el('run-step').textContent = '';
            drawBar(null);
            el('stop').disabled = false;
        } else {
            lockStart(true);
        }
        const result = await ask('createProject', 'POST', body);
        if (!template) lockStart(false);
        const answer = answerOf(result);
        if (answer && answer.project) {
            adopt(answer.project, answer.name || name, answer.switched_to === true);
            goOn();
            return;
        }
        busy = false;
        warnBeforeLeaving(false);
        const refusal = (result && result.data) || {};
        if (NO_ANSWER.includes(refusal.code) || (result && result.ok)) { look(); return; }
        refused(refusal);
    }

    /** The first page while a blank project is being made: its button says so, and nothing in it changes. */
    function lockStart(on) {
        box.querySelectorAll('[data-page="start"] input, [data-page="start"] button, [data-page="start"] select').forEach((control) => {
            control.disabled = on;
        });
        const select = el('language');
        if (select._qsPicker) select._qsPicker.refresh();
        if (on) QSDom.setButtonBusy(el('go'), QSPanelWords.t('dashboard.projects.creating'));
        else sayChoice();
    }

    /** The server refused to make the project: why, beside what it is about, everything still as it was filled. */
    function refused(refusal) {
        const field = Array.isArray(refusal.errors) && refusal.errors[0] ? refusal.errors[0].field : '';
        const why = refusal.code === 'quota.storage_exceeded' ? say('storageFullBefore')
            : refusal.message || QSPanelWords.t('dashboard.projects.createFailed');
        if (field === 'name') {
            showPage('start', el('name'));
            fieldError(el('name-error'), el('name'), why);
            return;
        }
        if (job.template) showPage('details', el('create'));
        else el('go').focus();
        refuse(why);
    }

    /** The project this dialog makes, once its id is known. */
    function adopt(id, name, switched) {
        job.id = id;
        job.label = window.QuickSiteAdmin.projectLabel(id, name);
        job.switched = switched;
        madeHere.add(id);
    }

    /** With the project there: its site for a template, the end for a blank one. */
    function goOn() {
        busy = true;
        if (job.template) run(null);
        else finish();
    }

    // ------------------------------------------------------------------
    // No answer to the creation
    // ------------------------------------------------------------------

    /**
     * The creation's answer never came: the project may be there. The list of projects says it (findIt()); which of them are
     * the person's own is asked too, since the page is older than the project. The project's own history says that nobody
     * has worked on it since, so that a site somebody is making is never taken for it.
     */
    async function look() {
        showPage('unanswered', el('unanswered-title'));
        const line = el('unanswered-found');
        line.textContent = say('looking');
        el('look').hidden = el('unanswered-go').hidden = true;
        busy = true;
        // A request cut on its way back may still be at work on the server.
        await new Promise((resolve) => { setTimeout(resolve, 1000); });
        const answer = answerOf(await ask('listProjects'));
        // Whose they are is asked after the list, so that it knows every project listed. Where the user interface keeps no
        // members nobody says it, and a project of the list is taken for the person's own.
        const mine = answer && QUICKSITE_CONFIG.keepsMembers ? answerOf(await ask('listMyMemberships')) : null;
        const owned = mine && (mine.memberships || []).filter((m) => m.is_owner).map((m) => m.project);
        let known = !!answer && (!!owned || !QUICKSITE_CONFIG.keepsMembers);
        let found = known ? findIt(answer.projects, owned) : null;
        if (found) {
            const history = answerOf(await ask('getCommandHistory', 'GET', null, [], { dates_only: 1 }, { project: found.project }));
            known = !!history;
            if (!history || history.summary.total_entries > 0) found = null;
        }
        busy = false;
        job.found = found;
        el('look').hidden = !!found;
        if (!known) {
            line.textContent = say('unansweredUnknown');
            return;
        }
        line.textContent = found
            ? say('unansweredFound', { name: window.QuickSiteAdmin.projectLabel(found.project, found.name) })
            : say('unansweredNone', { name: job.name });
        el('unanswered-go').textContent = say(found ? 'continue' : 'createAgain');
        el('unanswered-go').hidden = false;
    }

    /**
     * The project whose creation was not answered, among the list's, or null: one of the name asked for, among those the person
     * owns (`owned`, their ids; null when nobody keeps them), that the page does not know, with one page, in the language asked for.
     */
    function findIt(projects, owned) {
        const picker = document.getElementById('admin-project-picker');
        const known = new Set(madeHere);
        if (picker) Array.from(picker.options).forEach((o) => known.add(o.value));
        if (QUICKSITE_CONFIG.currentProject) known.add(QUICKSITE_CONFIG.currentProject);
        const mine = (projects || []).filter((p) => !known.has(p.project) && p.name === job.name && (!owned || owned.includes(p.project))
            && p.routes_count === 1 && (p.languages || []).length === 1 && (!job.language || p.default_language === job.language));
        mine.sort((a, b) => (a.modified < b.modified ? 1 : -1));
        return mine[0] || null;
    }

    async function submitUnanswered() {
        if (busy) return;
        const found = job.found;
        if (!found) {
            if (!job.template) showPage('start');
            make(job.name);
            return;
        }
        busy = true;
        warnBeforeLeaving(true);
        const switched = job.switchTo ? await window.QuickSiteAdmin.setSelectedProject(found.project) : null;
        adopt(found.project, found.name, !!(switched && switched.ok));
        goOn();
    }

    // ------------------------------------------------------------------
    // The run
    // ------------------------------------------------------------------

    /** The runner on the project just made: every request it sends names that project. */
    function runner() {
        return QSWorkflowRunner.forProject(job.id, sharedWord);
    }

    /**
     * Make the template's site on the project, from its first phase, or from where a stopped run left it (`rest`, the
     * runner's record). Every step must succeed: the first that does not stops the run, and it is the first of what is kept.
     */
    async function run(rest) {
        const worker = runner();
        const work = {
            workflowId: WORKFLOW, label: QSPanelWords.t('workflows.specs.startFromTemplate.title'), params: job.params,
            first: rest ? rest.phase : 0, plan: [], index: 0, states: [], swaps: {}
        };
        busy = true;
        job.said = job.failed = '';
        warnBeforeLeaving(true);
        showPage('run', el('run-title'));
        el('run-title').textContent = say('making', { name: job.name });
        el('run-part').textContent = say(job.stop ? 'stopping' : 'reading');
        el('run-step').textContent = '';
        drawBar(null);
        // Stop may have been pressed while the project itself was being made.
        el('stop').disabled = job.stop;
        let stopped;
        try {
            await worker.prepare(work, rest);
            job.leftOut = worker.leftOutWords(work.leftOut).join(' · ');
            if (work.plan.length === 0) throw new Error(sharedWord('workflowsNoSuchPhase'));
            if (rest) worker.clearKept();
            const refusal = worker.startAllowance(work);
            if (refusal) {
                job.said = worker.rateRefusalWords(refusal.counted, refusal.plan);
                const first = work.plan[work.first];
                stopped = { index: work.first, outcome: { stop: 'rate', phase: first, from: 0, resolved: !!first.kept } };
            } else {
                stopped = await worker.runPhases(work, (k, phase) => runPart(worker, work, k, phase), () => {});
            }
        } catch (error) {
            stopped = cutShort(work, rest, error);
        }
        busy = false;
        warnBeforeLeaving(false);
        if (stopped) keepRest(worker, work, stopped, rest);
        // Nothing left: every step is done, the last one while Stop was pressed perhaps.
        if (!stopped || (!job.rest && stopped.outcome.stop !== 'changed')) { finish(); return; }
        showStopped(stopped.outcome);
    }

    /**
     * What a request refused or cut between two phases leaves: the phase asked for, none of which has run. With no plan yet,
     * that is the whole run (`unread`: the rest it was given, which nobody has touched).
     */
    function cutShort(work, rest, error) {
        if (!error.planChanged) console.error('[NewProject] the run was cut:', error);
        const unread = work.plan.length === 0;
        if (unread) work.plan = [{ title: work.label }];
        const index = unread ? 0 : work.index;
        // A browser's fetch() that reaches nobody throws a TypeError; every other error here is the server's refusal, in its words.
        const stop = error.planChanged ? 'changed' : (error instanceof TypeError ? 'cut' : 'refused');
        return { index: index, unread: unread && !!rest, outcome: { stop: stop, error: error.message, phase: work.plan[index], from: 0, resolved: false } };
    }

    /** One phase of the run: its steps, each of which has to succeed. Answers what the runner's runPhases() takes. */
    async function runPart(worker, work, k, phase) {
        if (job.stop) return { stop: 'user', phase: phase, from: 0, resolved: true };
        const lost = job.lost;
        job.lost = false;
        if ((phase.steps || []).length === 0) return {};
        sayPart(work, k);
        let out = await worker.executeSteps(strict(phase.steps), hooks(work, k, phase.steps));
        if (lost && out.reason === 'abort' && out.stoppedAt === 0 && ALREADY_DONE.includes(out.code)) {
            // The step whose answer was lost had been done: on to the next.
            job.done++;
            phase = Object.assign({}, phase, { steps: phase.steps.slice(1), effects: (phase.effects || []).slice(1) });
            work.plan[k] = phase;
            if (phase.steps.length === 0) return {};
            out = await worker.executeSteps(strict(phase.steps), hooks(work, k, phase.steps));
        }
        job.done += out.ok;
        if (out.stoppedAt < 0) return {};
        job.lost = out.reason === 'abort' && out.status === 0;
        return { stop: out.reason, phase: phase, from: out.stoppedAt, resolved: true, status: out.status, error: out.error, code: out.code };
    }

    function strict(steps) {
        return steps.map((step) => Object.assign({}, step, { abortOnFail: true }));
    }

    /** What the runner tells of a phase's steps, as the dialog shows it. */
    function hooks(work, k, steps) {
        let at = 0;
        const draw = () => {
            const total = steps.length + work.plan.slice(k + 1).reduce((n, phase) => n + (phase.steps || []).length, 0) + job.done;
            el('run-step').textContent = say('step', {
                step: QSPanelWords.number(job.done + at + 1), steps: QSPanelWords.number(total),
                what: say('does.' + (DOES[steps[at].command] || 'other'))
            });
            drawBar(job.done + at, total);
        };
        return {
            stopped: () => job.stop,
            progress: (i) => { at = i; draw(); },
            // A wait for the write rate takes the step's line, which comes back when the step is sent again.
            update: (i, state, detail) => {
                if (state === 'running') draw();
                else if (state === 'retry') el('run-step').textContent = detail;
                else if (state === 'error') job.failed = detail;
            },
            // With a kind, the sentence says why the phase does not start; with none, how long it still waits.
            status: (text, kind) => {
                if (kind) job.said = text;
                else el('run-step').textContent = text;
            },
            // More steps than the server lets through in one go: as many as it does now, the rest kept. Create asked for it all.
            confirm: () => true
        };
    }

    /** Which part of the run is under way, among those that have something to do. */
    function sayPart(work, k) {
        const parts = work.plan.map((phase, i) => (i === k || (phase.steps || []).length > 0 ? i : -1)).filter((i) => i >= 0);
        const name = PARTS[work.plan[k].workflowId];
        el('run-part').textContent = say('partOf', {
            part: QSPanelWords.number(parts.indexOf(k) + 1), parts: QSPanelWords.number(parts.length),
            what: name ? say('part.' + name) : work.plan[k].title
        });
    }

    /** The bar: `done` steps of `total`, or one that only says something is under way. */
    function drawBar(done, total) {
        const bar = el('run-bar');
        if (done === null) {
            bar.removeAttribute('value');
            return;
        }
        bar.max = total;
        bar.value = done;
    }

    /** Ask the run to stop: the step under way ends first, and so does a wait. */
    function stop() {
        if (!job || job.stop) return;
        job.stop = true;
        el('stop').disabled = true;
        el('run-part').textContent = say('stopping');
        el('run-title').focus();
    }

    // ------------------------------------------------------------------
    // A run that stopped
    // ------------------------------------------------------------------

    /** What a stopped run did not reach: kept by the runner, as the editor keeps it, and here for a browser that stores nothing. */
    function keepRest(worker, work, stopped, rest) {
        const outcome = stopped.outcome;
        job.rest = null;
        if (stopped.unread) {
            job.rest = rest;
            job.kept = !!worker.readKept();
            return;
        }
        job.kept = false;
        if (outcome.stop === 'changed') {
            // What was left was planned on a plan that no longer holds.
            worker.clearKept();
            return;
        }
        const steps = outcome.resolved ? (outcome.phase.steps || []).slice(outcome.from) : [];
        const phase = steps.length > 0 || !outcome.resolved ? stopped.index : stopped.index + 1;
        if (phase >= work.plan.length) return;
        job.rest = {
            phase: phase, phaseKey: work.plan[phase].key, steps: steps.length > 0 ? steps : null,
            effects: (outcome.phase.effects || []).slice(outcome.from)
        };
        worker.keepRemainder(work, stopped.index, outcome, {});
        job.kept = !!worker.readKept();
    }

    /** Why the run stopped, in a sentence. */
    function whyStopped(outcome) {
        if (outcome.stop === 'user') return say('why.user');
        if (outcome.stop === 'changed') return say('why.changed');
        if (outcome.stop === 'cut') return say('why.lost');
        if (outcome.stop === 'refused') return say('why.refused', { error: outcome.error });
        if (outcome.stop === 'rate' || outcome.stop === 'parts') {
            if (job.said) return job.said;
            const back = QuickSiteAPI.getWriteRate().windows.reduce((at, w) => (w.remaining <= 0 ? Math.max(at, w.resetAt) : at), 0);
            return back ? say('why.rate', { time: QuickSiteAPI.clockText(back) }) : say('why.refused', { error: job.failed });
        }
        if (outcome.status === 0) return say('why.lost');
        if (outcome.code === 'quota.storage_exceeded') return say('why.storage');
        return say('why.refused', { error: outcome.error });
    }

    function showStopped(outcome) {
        showPage('stopped', el('stopped-title'));
        el('stopped-title').textContent = say('stoppedTitle', { name: job.label });
        el('stopped-done').textContent = job.done > 0 ? QSPanelWords.count('dashboard.newProject.stepsDone', job.done) : say('stepsNone');
        el('stopped-why').textContent = whyStopped(outcome);
        el('stopped-kept').hidden = !job.kept;
        el('continue').hidden = outcome.stop === 'changed';
    }

    /** Continue: the rest as it stands now, which another tab's editor may have run or discarded meanwhile. */
    function goOnWithRest() {
        if (busy || el('continue').hidden) return;
        const kept = job.kept ? runner().readKept() : job.rest;
        if (!kept) {
            job.kept = false;
            el('stopped-why').textContent = say('why.elsewhere');
            el('stopped-kept').hidden = el('continue').hidden = true;
            el('keep').focus();
            return;
        }
        job.stop = false;
        run(kept);
    }

    function askToDelete() {
        showPage('delete', el('delete-back'));
        el('delete-question').textContent = QSPanelWords.t('dashboard.projects.deleteConfirmNamed', { name: job.label });
    }

    /** Delete the project this dialog made, and go back to the first page as it was filled. */
    async function deleteIt() {
        if (busy) return;
        busy = true;
        refuse('');
        const button = el('delete');
        const label = QSDom.setButtonBusy(button, button.textContent);
        el('delete-back').disabled = true;
        const worker = runner();
        const result = await ask('deleteProject', 'DELETE', { name: job.id, confirm: true }, [], {}, { project: job.id });
        let gone = !!(result && result.ok);
        if (!gone) {
            // An answer lost on its way, or a second press after one: the list says whether the project is still there.
            const answer = answerOf(await ask('listProjects'));
            gone = !!answer && !answer.projects.some((p) => p.project === job.id);
        }
        if (gone && job.switched && QUICKSITE_CONFIG.currentProject) {
            // The panel had switched to it: back to the project the page is on.
            await window.QuickSiteAdmin.setSelectedProject(QUICKSITE_CONFIG.currentProject);
        }
        busy = false;
        button.textContent = label;
        button.disabled = el('delete-back').disabled = false;
        if (!gone) {
            button.focus();
            refuse(window.QuickSiteAdmin.projectNotDeleted(result, job.label));
            return;
        }
        worker.clearKept();
        job = null;
        showPage('start', el('name'));
        window.QuickSiteAdmin.showToast(QSPanelWords.t('dashboard.projects.deleted'), 'success');
    }

    /** The project stays as the run left it, and the page shows it. */
    function keepAsItIs() {
        endHere(say(job.kept ? 'keptAsItIs' : 'keptNoRest', { name: job.label }), 'warning');
    }

    // ------------------------------------------------------------------
    // The end
    // ------------------------------------------------------------------

    /** The project is ready: where the two boxes say. */
    async function finish() {
        const message = [QSPanelWords.t('dashboard.projects.created', { name: job.label }), job.leftOut].filter(Boolean).join(' · ');
        const kind = job.leftOut ? 'warning' : 'success';
        if (!job.switchTo) {
            busy = false;
            warnBeforeLeaving(false);
            endHere(message, kind);
            return;
        }
        if (job.switched && job.template) {
            // While the site was being made, another tab may have moved the panel to another project: the editor must open on this one.
            const again = await window.QuickSiteAdmin.setSelectedProject(job.id);
            job.switched = !!(again && again.ok);
        }
        busy = false;
        warnBeforeLeaving(false);
        if (!job.switched) {
            showPage('unswitched', el('unswitched-title'));
            el('unswitched-title').textContent = say('ready', { name: job.label });
            return;
        }
        close();
        goTo(job.editor ? box.dataset.editorUrl : null, message, kind);
    }

    /** The panel did not switch: asked again by the person. */
    async function switchAgain() {
        if (busy) return;
        busy = true;
        el('switch-again').disabled = true;
        refuse('');
        const result = await window.QuickSiteAdmin.setSelectedProject(job.id);
        busy = false;
        el('switch-again').disabled = false;
        if (!(result && result.ok)) {
            el('switch-again').focus();
            refuse(window.QuickSiteAPI.doorSays(result, null, QSPanelWords.t('dashboard.projects.switchFailed')));
            return;
        }
        close();
        goTo(job.editor ? box.dataset.editorUrl : null, QSPanelWords.t('dashboard.projects.created', { name: job.label }), 'success');
    }

    function stayHere() {
        endHere(QSPanelWords.t('dashboard.projects.created', { name: job.label }), 'success');
    }

    /**
     * Back on the Dashboard: on the project the page is on, its list and its figures read again, or, when the panel switched to
     * the new one or the page was drawn for somebody in no project, the page drawn again.
     */
    function endHere(message, type) {
        close();
        if (job.switched || !QUICKSITE_CONFIG.currentProject) {
            goTo(null, message, type);
            return;
        }
        window.QuickSiteAdmin.showToast(message, type, type === 'warning' ? 10000 : undefined);
        tellPage(job.id);
    }

    /** Load a page of the panel, the Dashboard when none is named, the message shown once it is there. */
    function goTo(url, message, type) {
        window.QuickSiteAdmin.setPendingMessage(message, type, type === 'warning' ? 10000 : 4000);
        window.location.href = url || window.location.pathname + '?t=' + Date.now();
    }

    /** The page's own project does not move; what it shows of the person's projects is read again. */
    function tellPage(id) {
        window.dispatchEvent(new CustomEvent('quicksite:project-made', { detail: { project: id } }));
        window.dispatchEvent(new CustomEvent('quicksite:memberships-changed'));
    }

    // ------------------------------------------------------------------
    // Opening
    // ------------------------------------------------------------------

    function open(options) {
        if (!box || shown || !window.QuickSiteAdmin.canRun('createProject')) return false;
        const show = options && typeof options.show === 'string' ? options.show : '';
        draft = { choice: null, others: new Set(), dark: false, facts: {}, scroll: null };
        job = null;
        busy = false;
        page = '';
        el('name').value = '';
        fieldError(el('name-error'), el('name'), '');
        fieldError(el('language-error'), languageControl(), '');
        chooseDefaultLanguage();
        el('switch').checked = el('editor').checked = true;
        syncEditorBox();
        el('own').hidden = true;
        drawBlankCard();
        showPage(show ? 'preview' : 'start');
        shown = QuickSiteUtils.openModal(box, {
            focusable: () => QuickSiteUtils.focusables(box),
            first: show ? el('preview-back') : el('name'),
            dismiss: onDismiss,
            returnFocus: () => document.getElementById('btn-create-project')
        });
        if (show) openOnPreview(show);
        else fill();
        return true;
    }

    /** Opened by the address, once: the address is cleaned, so that a reload does not open the dialog again. */
    function openFromAddress() {
        const address = new URL(window.location.href);
        if (address.searchParams.get('create') !== 'project') return;
        address.searchParams.delete('create');
        window.history.replaceState(window.history.state, '', address);
        // An account's first page asks for its menu first (panel-mode.js): one dialog, then the other.
        const choosing = document.getElementById('admin-mode-chooser') && !QUICKSITE_CONFIG.panelMode;
        if (choosing) document.addEventListener('quicksite:panel-mode', () => { setTimeout(open, 0); }, { once: true });
        else open();
    }

    const SUBMIT = {
        start: submitStart, details: submitDetails, stopped: goOnWithRest, delete: deleteIt, unanswered: submitUnanswered, unswitched: switchAgain
    };

    function bind() {
        box = document.getElementById('new-project');
        if (!box) return;
        templateSearch = QSTemplatePicker.createSearch(el('cards'), {
            word: sharedWord,
            keep: (card) => card.dataset.template === BLANK || card.dataset.template === draft.choice?.id
        });
        el('cards').before(templateSearch.element);
        const select = el('language');
        const placeholder = QSPanelWords.t('dashboard.projects.languagePlaceholder');
        QSDom.setSelectPlaceholder(select, placeholder);
        select._qsPicker = new window.QSSearchableSelect(select, { placeholder: placeholder });
        languageControl().setAttribute('aria-describedby', 'new-project-language-error');
        select.addEventListener('change', showLanguageProblem);

        const press = (name, action) => el(name).addEventListener('click', action);
        press('close', onClose);
        press('cancel', leave);
        press('retry', () => { el('name').focus(); fill(); });
        press('own-preview', () => showPreview(templateById(OWN_SITE), el('own-preview')));
        press('preview-back', leavePreview);
        press('details-back', leaveDetails);
        press('stop', stop);
        press('keep', keepAsItIs);
        press('over', askToDelete);
        press('delete-back', () => showPage('stopped', el('over')));
        press('look', look);
        press('unanswered-back', () => showPage(job.template ? 'details' : 'start', el(job.template ? 'create' : 'go')));
        press('stay', stayHere);
        el('switch').addEventListener('change', syncEditorBox);
        el('dark').addEventListener('change', () => { draft.dark = el('dark').checked; });
        el('name').addEventListener('input', () => {
            if (!el('name-error').hidden) fieldError(el('name-error'), el('name'), '');
        });
        el('form').addEventListener('submit', (e) => {
            e.preventDefault();
            if (SUBMIT[page]) SUBMIT[page]();
        });

        const button = document.getElementById('btn-create-project');
        if (button) button.addEventListener('click', () => open());
        openFromAddress();
    }

    // What the person may run came with the page; admin.js, which reads it, loads after this file.
    document.addEventListener('DOMContentLoaded', () => { window.QuickSiteAdmin.permissionsReady.then(bind); });

    return { open: open };
})();
