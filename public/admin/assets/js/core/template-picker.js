/**
 * QSTemplatePicker — the site templates' cards, their large preview, and a workflow field's rules, shared by the pages that
 * offer them (the visual editor's Workflows, the Dashboard's New Project dialog). It knows no page: the templates, the words
 * and the addresses are handed to it.
 * A template is one entry of listSiteTemplates, which is what a `template` parameter's `templates` holds too.
 *
 *   groupKinds(kinds, templates, otherLabel)   the templates under their kinds
 *   renderCard(template, options)              one radio card, its Preview button included
 *   openPreview(template, language, base, word)   its built preview, in a dialog of its own
 *   previewInside(template, language, base, word)   the parts of that preview, for a dialog that shows it among its own
 *   languageOverlap(template, languages)       those of `languages` the template has, in their order
 *   isVisible(condition, values, chosen)       whether a field shows
 *   validateParam(field, value, word, requiredWord)   what is wrong with its value, as sentences ([] when nothing is)
 *
 * word(name, params) reads a word of the panel's `preview` section by its name; a page hands those words to its scripts.
 */
(function () {
    'use strict';

    /** Those of `languages` the template has, in the order of `languages`. */
    function languageOverlap(template, languages) {
        return languages.filter(function (code) { return template.languages.includes(code); });
    }

    /**
     * The kinds templates are grouped under, in the order `options` lists them (a kind's id, `value`, and its `label`), each
     * with the templates whose file states it. A template that states no kind, or one that is not listed, comes last under
     * otherLabel. A kind no template states is left out.
     */
    function groupKinds(options, list, otherLabel) {
        var listed = Array.isArray(options) ? options : [];
        var kinds = [];
        var byValue = Object.create(null);
        for (var i = 0; i < listed.length; i++) {
            var o = listed[i];
            if (!o || typeof o.value !== 'string' || o.value === '' || byValue[o.value]) continue;
            byValue[o.value] = { value: o.value, label: o.label || o.value, templates: [] };
            kinds.push(byValue[o.value]);
        }
        if (kinds.length === 0) return [];
        var other = { value: '', label: otherLabel, templates: [] };
        for (var t = 0; t < list.length; t++) {
            (byValue[list[t].kind] || other).templates.push(list[t]);
        }
        kinds = kinds.filter(function (k) { return k.templates.length > 0; });
        if (other.templates.length > 0) kinds.push(other);
        return kinds;
    }

    /** Text as the template and workflow searches compare it. */
    function foldSearch(text) {
        return String(text || '').normalize('NFD').replace(/\p{M}+/gu, '').toLowerCase();
    }

    function searchWords(text) {
        return foldSearch(text).split(/\s+/).filter(Boolean);
    }

    function matchesSearch(text, words) {
        return words.every(function (word) { return text.includes(word); });
    }

    /**
     * Filter a grid in place so its selected radio and its preview controls keep their state. A card options.keep
     * names (the one chosen) stays shown whatever is typed. The line under the field says how many templates match,
     * or that none does, to the eye and to a screen reader (role status); it is empty while nothing is typed.
     */
    function createSearch(grid, options) {
        var input = document.createElement('input');
        input.type = 'search';
        input.className = 'admin-input';
        input.placeholder = options.word('workflowsTemplateSearch');
        input.setAttribute('aria-label', input.placeholder);
        var status = document.createElement('p');
        status.className = 'preview-contextual-ai-tools__param-help';
        status.setAttribute('role', 'status');
        status.hidden = true;
        var element = document.createElement('div');
        element.className = 'preview-contextual-ai-tools__template-search';
        element.append(input, status);

        function refresh() {
            var words = searchWords(input.value);
            var found = 0;
            grid.querySelectorAll('.preview-contextual-ai-tools__template-card').forEach(function (card) {
                var match = (!options.allow || options.allow(card)) && matchesSearch(card.dataset.templateSearch, words);
                if (match && card.dataset.template) found++;
                card.hidden = !match && !(options.keep && options.keep(card));
            });
            grid.querySelectorAll('.preview-contextual-ai-tools__template-kind').forEach(function (kind) {
                kind.hidden = !kind.querySelector('.preview-contextual-ai-tools__template-card:not([hidden])');
            });
            // A blank card counts for nothing: it is no template.
            var said = words.length === 0 ? ''
                : found === 0 ? options.word('workflowsTemplateSearchEmpty')
                : QSPanelWords.count('preview.workflowsTemplateSearchFound', found);
            if (status.textContent !== said) status.textContent = said;
            status.hidden = said === '';
        }

        input.addEventListener('input', refresh);
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') event.preventDefault();
            if (event.key === 'Escape' && input.value !== '') {
                event.preventDefault();
                event.stopPropagation();
                input.value = '';
                refresh();
            }
        });
        return { element: element, input: input, refresh: refresh };
    }

    /**
     * One template's card: a radio whose label holds its picture (or its icon), its name and what the page adds, then its
     * Preview button when it has a built preview.
     *
     * options: name, the radios' shared name; value, the id picked now; imageBase and previewBase, where the pictures and
     * the previews are (ended by a slash); word(name, params); onChange(id, card) once it is picked; previewLanguage(template)
     * the language its preview opens in ('' for its first); renderDescription(template, text), optional, adds to the name;
     * onPreview(template, button), optional, is told that Preview was pressed, for a page that shows the preview itself.
     */
    function renderCard(template, options) {
        var card = document.createElement('div');
        card.className = 'preview-contextual-ai-tools__template-card';
        card.dataset.template = template.id;
        card.dataset.templateSearch = foldSearch([template.title || template.id, template.description, options.kindLabel].join(' '));
        var picked = options.value === template.id;
        card.classList.toggle('preview-contextual-ai-tools__template-card--chosen', picked);

        var choice = document.createElement('label');
        choice.className = 'preview-contextual-ai-tools__template-choice';
        var radio = document.createElement('input');
        radio.type = 'radio';
        radio.className = 'preview-contextual-ai-tools__template-radio';
        radio.name = options.name;
        radio.value = template.id;
        radio.checked = picked;
        radio.addEventListener('change', function () {
            if (!radio.checked) return;
            options.onChange(template.id, card);
        });
        choice.appendChild(radio);
        choice.appendChild(_renderTemplatePicture(template, options.imageBase));
        var text = document.createElement('span');
        text.className = 'preview-contextual-ai-tools__template-text';
        var name = document.createElement('span');
        name.className = 'preview-contextual-ai-tools__template-name';
        name.textContent = template.title || template.id;
        text.appendChild(name);
        if (options.renderDescription) options.renderDescription(template, text);
        choice.appendChild(text);
        card.appendChild(choice);
        if (template.preview) card.appendChild(_renderTemplatePreviewButton(template, options));
        return card;
    }

    /** A template's picture; its icon when it has none. Neither is read aloud: the card's name is its words. */
    function _renderTemplatePicture(template, imageBase) {
        var box = document.createElement('span');
        box.className = 'preview-contextual-ai-tools__template-picture';
        if (template.picture) {
            var img = document.createElement('img');
            img.src = imageBase + encodeURIComponent(template.picture);
            img.alt = '';
            box.appendChild(img);
        } else {
            box.classList.add('preview-contextual-ai-tools__template-picture--icon');
            box.setAttribute('aria-hidden', 'true');
            box.textContent = template.icon || '📋';
        }
        return box;
    }

    function _renderTemplatePreviewButton(template, options) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'preview-contextual-ai-tools__template-preview';
        btn.textContent = options.word('workflowsTemplatePreview');
        btn.setAttribute('aria-label', options.word('workflowsTemplatePreviewOf', { name: template.title || template.id }));
        btn.addEventListener('click', function () {
            if (options.onPreview) options.onPreview(template, btn);
            else openPreview(template, options.previewLanguage(template), options.previewBase, options.word);
        });
        return btn;
    }

    /** The address of a page of a template's built preview, among the panel's assets. */
    function _templatePreviewUrl(base, template, theme, lang, page) {
        return base + encodeURIComponent(template.id) + '/' + encodeURIComponent(theme) + '/'
            + (lang ? encodeURIComponent(lang) + '/' : '') + encodeURIComponent(page) + '.html';
    }

    /**
     * The parts of a template's built preview, which the caller places in its dialog: the pages the engine built for it, in
     * a frame that is given no access to the panel (no same-origin; scripts only when the preview keeps one, the theme
     * switch's). The frame opens on its first theme, in `language` when the preview has it, else in the preview's first.
     *
     * Answers {title, themes, themeButtons, notes, frame, stop}: the words that name the preview, the theme buttons in their
     * group (null when the preview has one theme), what the preview says of itself, the frame, and stop(), which the caller
     * calls when it takes the preview away: the frame's messages are then heard no more.
     */
    function previewInside(template, language, base, _t) {
        var preview = template.preview;
        var name = template.title || template.id;
        var lang = preview.languages.includes(language) ? language : (preview.languages[0] || '');
        var page = preview.pages.indexOf('home') !== -1 ? 'home' : preview.pages[0];

        var frame = document.createElement('iframe');
        frame.className = 'preview-contextual-ai-tools__template-frame';
        frame.setAttribute('sandbox', preview.scripts ? 'allow-scripts' : '');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.title = _t('workflowsTemplatePreviewFrame', { name: name });

        var themes = null;
        var themeButtons = [];
        var show = function (theme) {
            frame.src = _templatePreviewUrl(base, template, theme, lang, page);
            themeButtons.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.theme === theme ? 'true' : 'false'); });
        };
        if (preview.themes.length > 1) {
            themes = document.createElement('div');
            themes.className = 'preview-contextual-ai-tools__template-themes';
            themes.setAttribute('role', 'group');
            themes.setAttribute('aria-label', _t('workflowsTemplateTheme'));
            preview.themes.forEach(function (theme) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'preview-contextual-ai-tools__template-theme';
                b.dataset.theme = theme;
                b.textContent = theme === 'dark' ? _t('workflowsTemplateThemeDark') : _t('workflowsTemplateThemeLight');
                b.addEventListener('click', function () { show(theme); });
                themeButtons.push(b);
                themes.appendChild(b);
            });
        }
        // What the dialog says when a link that leads out of the preview is pressed in the frame: a line of the panel's own
        // words. A preview page tells it so (the previews' tool switches such a link off and has the page say it was pressed).
        // The dialog hears only its own frame: the message's source is this frame's window, which no other frame, tab or
        // page is; its origin reads 'null', as a frame with no same-origin does; and its data is the one shape expected.
        // Nothing of the message is shown, kept or used: anything else changes nothing.
        var outside = document.createElement('p');
        outside.className = 'preview-contextual-ai-tools__template-dialog-outside';
        outside.setAttribute('role', 'status');
        var onMessage = function (e) {
            if (e.source !== frame.contentWindow || e.origin !== 'null' || !_isPreviewOutsideMessage(e.data)) return;
            outside.textContent = _t('workflowsTemplatePreviewOutside');
        };
        window.addEventListener('message', onMessage);
        // The line goes when the frame shows another page (a theme pressed, a page of the preview opened).
        frame.addEventListener('load', function () { outside.textContent = ''; });

        var notes = document.createElement('div');
        notes.className = 'preview-contextual-ai-tools__template-dialog-notes';
        var note = document.createElement('p');
        note.className = 'preview-contextual-ai-tools__template-dialog-note';
        note.textContent = _t('workflowsTemplatePreviewNote');
        notes.appendChild(note);
        if (preview.missingSamples && preview.missingSamples.length) {
            var missing = document.createElement('p');
            missing.className = 'preview-contextual-ai-tools__template-dialog-note';
            missing.textContent = _t('workflowsTemplatePreviewNoSample');
            notes.appendChild(missing);
        }
        notes.appendChild(outside);
        show(preview.themes[0]);

        return {
            title: _t('workflowsTemplatePreviewTitle', { name: name }),
            themes: themes,
            themeButtons: themeButtons,
            notes: notes,
            frame: frame,
            stop: function () { window.removeEventListener('message', onMessage); }
        };
    }

    /** A template's built preview (previewInside()) in a dialog of its own, the panel's one modal. */
    function openPreview(template, language, base, _t) {
        var utils = window.QuickSiteUtils;
        if (!utils || typeof utils.openModal !== 'function' || !template.preview) return;
        var inside = previewInside(template, language, base, _t);

        var modal = document.createElement('div');
        modal.className = 'admin-modal-dialog preview-contextual-ai-tools__template-dialog';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'ai-tools-template-preview-title');

        var head = document.createElement('div');
        head.className = 'preview-contextual-ai-tools__template-dialog-head';
        var title = document.createElement('h2');
        title.id = 'ai-tools-template-preview-title';
        title.className = 'preview-contextual-ai-tools__template-dialog-title';
        title.textContent = inside.title;
        head.appendChild(title);
        if (inside.themes) head.appendChild(inside.themes);

        var shown = null;
        var shut = function () {
            inside.stop();
            if (shown) shown.close();
        };
        var close = window.QSControls.close(null, shut, { className: 'preview-contextual-ai-tools__template-close' });
        head.appendChild(close);
        modal.appendChild(head);
        modal.appendChild(inside.notes);
        modal.appendChild(inside.frame);

        // The frame's page takes the keyboard while the focus is in it; past its last link the focus comes back here.
        var back = document.createElement('span');
        back.tabIndex = 0;
        back.className = 'preview-contextual-ai-tools__template-dialog-end';
        back.addEventListener('focus', function () { close.focus(); });
        modal.appendChild(back);

        shown = utils.openModal(modal, {
            focusable: function () { return inside.themeButtons.concat([close, inside.frame]); },
            first: close,
            dismiss: shut
        });
    }

    /**
     * Whether a message is the one a template's preview page sends when a link that leads out of the preview is pressed
     * (secure/tools/template-previews.php writes that page's script): an object with the one key and the one value, and
     * nothing more.
     */
    function _isPreviewOutsideMessage(data) {
        if (!data || typeof data !== 'object' || Array.isArray(data)) return false;
        var keys = Object.keys(data);
        return keys.length === 1 && keys[0] === 'qsTemplatePreview' && data.qsTemplatePreview === 'outside-link';
    }

    /**
     * Whether a field shows: its condition, on the form's values and the templates picked; one that cannot be read shows it.
     * The server reads the same condition before it plans a run (workflowParameters.php qs_workflow_field_shows()).
     */
    function isVisible(expr, paramValues, chosen) {
        if (!expr || typeof expr !== 'string') return true;
        try {
            var keys = Object.keys(paramValues);
            var vals = keys.map(function (k) { return paramValues[k]; });
            // `chosen` holds, for each picker of templates, the template picked (or null): chosen.template.dark.
            var args = keys.concat(['param', 'chosen', 'return (' + expr + ');']);
            var fn = Function.apply(null, args);
            return !!fn.apply(null, vals.concat([paramValues, chosen]));
        } catch (e) {
            console.warn('[TemplatePicker] condition eval failed:', expr, e);
            return true;
        }
    }

    /**
     * Whether an address is one the site's server can call for another installation's help. The server's rule
     * (WorkflowManager::templateHelpManagementBase()), as the server is the one that calls it; asked here too because New
     * Project makes the project before the run is planned. Change the two together.
     */
    function helpAddressFits(value) {
        var parts = /^https:\/\/(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::([0-9]*))?(\/[\x21-\x7e]*)?$/i.exec(value);
        if (!parts || /[\\{}?#]/.test(parts[3] || '')) return false;
        if (parts[2] && (parts[2].length > 5 || Number(parts[2]) > 65535)) return false;
        if (parts[1][0] === '[') {
            try {
                return new URL('https://' + parts[1]).hostname !== '';
            } catch (e) {
                return false;
            }
        }
        var host = parts[1].replace(/\.$/, '');
        return host !== '0' && host.length <= 253 && host.split('.').every(function (label) {
            return label !== '' && label.length <= 63 && !label.startsWith('-') && !label.endsWith('-');
        });
    }

    /**
     * What is wrong with a field's value, as sentences; [] when nothing is. requiredWord: the word to use in place of the
     * usual one when a required value is missing. The server holds a run to the same rules, in the same order and with the
     * same words (workflowParameters.php qs_workflow_value_errors()): change the two together.
     */
    function validateParam(param, value, _t, requiredWord) {
        var msgs = [];
        var v = param.validation || {};

        if (param.required) {
            var isEmpty = value == null
                || value === ''
                || (Array.isArray(value) && value.length === 0);
            if (isEmpty) {
                msgs.push(_t(requiredWord || 'aiToolsValidationRequired'));
                return msgs;
            }
        }

        // Skip remaining checks on empty values (the `required` check above
        // is the only one that fails on empty; other rules don't apply).
        if (value == null || value === '' || (Array.isArray(value) && value.length === 0)) {
            return msgs;
        }

        if (Array.isArray(value)) {
            if (v.minItems != null && value.length < v.minItems) {
                msgs.push(_t('aiToolsValidationMinItems', { n: QSPanelWords.number(Number(v.minItems)) }));
            }
            if (v.maxItems != null && value.length > v.maxItems) {
                msgs.push(_t('aiToolsValidationMaxItems', { n: QSPanelWords.number(Number(v.maxItems)) }));
            }
        }

        if (typeof value === 'string') {
            if (v.minLength != null && value.length < v.minLength) {
                msgs.push(QSPanelWords.count('preview.workflowsValidationMinLength', Number(v.minLength)));
            }
            if (v.maxLength != null && value.length > v.maxLength) {
                msgs.push(QSPanelWords.count('preview.workflowsValidationMaxLength', Number(v.maxLength)));
            }
            if (param.id === 'helpAddress' && !helpAddressFits(value)) {
                return [v.patternMessage || _t('aiToolsValidationPattern')];
            }
            if (v.pattern) {
                try {
                    var re = new RegExp('^(?:' + v.pattern + ')$');
                    if (!re.test(value)) {
                        msgs.push(v.patternMessage || _t('aiToolsValidationPattern'));
                    }
                } catch (e) {
                    console.warn('[TemplatePicker] invalid pattern in workflow:', v.pattern, e);
                }
            }
        }

        if (typeof value === 'number'
            || (typeof value === 'string' && value !== '' && !isNaN(Number(value)))) {
            var num = Number(value);
            // A bound is shown whole, every decimal the workflow's file gives it.
            if (v.min != null && num < v.min) {
                msgs.push(_t('aiToolsValidationMin', { n: QSPanelWords.number(Number(v.min), { maximumFractionDigits: 20 }) }));
            }
            if (v.max != null && num > v.max) {
                msgs.push(_t('aiToolsValidationMax', { n: QSPanelWords.number(Number(v.max), { maximumFractionDigits: 20 }) }));
            }
        }

        // The two marks that open a placeholder of a workflow's own file: the run would read the text as one.
        if ([].concat(value).some(function (text) { return typeof text === 'string' && text.indexOf('{{') !== -1; })) {
            msgs.push(_t('aiToolsValidationMarks'));
        }

        return msgs;
    }

    window.QSTemplatePicker = { foldSearch, searchWords, matchesSearch, createSearch, groupKinds, renderCard, openPreview, previewInside, languageOverlap, isVisible, validateParam };
}());
