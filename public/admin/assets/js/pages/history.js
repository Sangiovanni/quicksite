/**
 * QuickSite Admin — Command History page (/admin/history)
 *
 * Browses `getCommandHistory` for the currently edited project, the changes alone
 * until the readings are asked for too, exports the page on screen as CSV, and
 * clears the stored trail through `clearCommandHistory`.
 *
 * ⚠ BUILT WITH createElement, NOT innerHTML STRING-GLUE.
 * Every row of this table is built from a LOG RECORD, and a log record is the
 * one thing on the page whose content came from somebody else's request. Built
 * as DOM, whatever a record holds is text (CLAUDE.md).
 *
 * Dependencies: QuickSiteAdmin (admin.js), QSDom (core/dom.js), QuickSiteUtils.
 */

(function () {
    'use strict';

    const el = window.QSDom.el;
    const clearNode = window.QSDom.clear;

    // State
    let currentPage = 1;
    const pageSize = 50;
    let totalEntries = 0;
    let totalPages = 0;
    // The page's field goes by itself this long after the last key: a phone's number keyboard may have no Enter.
    const PAGE_TYPING_PAUSE_MS = 700;
    let pageTyping = 0;
    // Which question is the last asked: an answer that comes after a later one's is left.
    let lastAsked = 0;
    const entryCache = new Map();
    // The records currently on screen. The CSV export is built from THESE — what
    // you exported is what you were looking at, filters and page included —
    // rather than from a second unfiltered fetch, which is how the previous
    // export (QuickSiteAdmin.exportHistory, removed) came to disagree with the
    // page it was launched from.
    let loadedEntries = [];

    // DOM elements (cached after init)
    let filterDate, filterCommand, filterStatus, filterReadings;
    let commandPicker;   // the Command filter's searchable list, over filterCommand
    let historyContent, pagination, pageInfo, firstBtn, prevBtn, nextBtn, lastBtn, pageField;
    let detailModal, detailContent;
    let detailShown = null;   // the open Details ({close} from QuickSiteUtils.openModal), or null
    // The agent whose lines alone are shown, {id, name}, or null: picked by its name in a row (showAgent()), or by its id
    // in the page's address (?agent=<id>, Agent access's History).
    let agentShown = null;
    // The Clear question's date and preview, while it is open; setClearReady allows its Delete (onOpen).
    let clearBefore, clearPreview;
    let setClearReady = () => {};

    /** A record's duration as the history shows it, in milliseconds ("?" when the record has none). */
    function msText(ms) {
        return QSPanelWords.t('history.durationMs', {
            ms: (ms === null || ms === undefined) ? '?' : QSPanelWords.number(ms)
        });
    }

    // =======================================================================
    // Publisher
    // =======================================================================
    /**
     * A record's publisher is `{user_id, name}`: the log keeps the id alone, and the
     * answer names the person as they are called when the history is read. A null name
     * beside an id is an account that is gone.
     */
    function publisherName(entry) {
        return entry?.publisher?.name || null;
    }

    function publisherId(entry) {
        return entry?.publisher?.user_id || null;
    }

    /** Who ran it, in words: the person's name, or that they are a former member; null when the record names nobody. */
    function publisherText(entry) {
        return publisherName(entry) || (publisherId(entry) ? QSPanelWords.t('history.formerMember') : null);
    }

    /**
     * The agent that ran it for that person, a program they let call for them: `{id, name}`, the name as it was
     * at the call; null when a person did. The log keeps both, so an agent that has ended is named all the same.
     */
    function entryAgent(entry) {
        const agent = entry?.publisher?.agent;
        return agent && agent.id ? agent : null;
    }

    /** An agent's call that did not go through: the log keeps nothing of what it sent. */
    function isRefusedAgent(entry) {
        return entryAgent(entry) !== null && !isSuccessEntry(entry);
    }

    /** The person's words with the user id as the hover title, or a dash; under them, the agent's name when one called for them. */
    function renderPublisherCell(entry) {
        const text = publisherText(entry);
        const person = text ? el('span', { text, title: publisherId(entry) }) : el('span', { text: '—' });
        const agent = entryAgent(entry);
        if (!agent) return person;
        return el('div', null, [
            el('div', null, [person]),
            el('small', null, [
                el('button', {
                    class: 'admin-link history-agent',
                    type: 'button',
                    text: String(agent.name || agent.id),
                    title: QSPanelWords.t('history.agent.only'),
                    dataset: { action: 'show-agent', entryId: String(entry.id) }
                })
            ])
        ]);
    }

    // =======================================================================
    // Load
    // =======================================================================
    function currentFilters() {
        const q = { page: currentPage, limit: pageSize };
        const date = filterDate?.value || '';
        if (date) { q.start_date = date; q.end_date = date; }
        // A text still being typed counts as typed. It finds every command whose name holds it; one picked, that command alone.
        commandPicker?.close(false);
        const cmd = filterCommand?.value || '';
        if (cmd) q.command = cmd;
        if (cmd && !commandPicker.isTyped()) q.exact = true;
        const status = filterStatus?.value || '';
        if (status) q.status = status;
        if (!filterReadings?.checked) q.changes_only = true;
        if (agentShown) q.agent = agentShown.id;
        return q;
    }

    /** Shows the lines of one agent alone, beside the other filters, or everybody's again (null). */
    function showAgent(agent) {
        setAgentShown(agent);
        currentPage = 1;
        loadHistory();
    }

    /** The agent filter as it stands: its box is there only while an agent is picked. */
    function setAgentShown(agent) {
        agentShown = agent;
        const box = document.getElementById('filter-agent');
        if (!box) return;
        box.hidden = !agent;
        box.querySelector('[data-role="agent-name"]').textContent = agent ? String(agent.name || agent.id) : '';
        // Everybody again: the address says so too, or the page would come back to the agent when loaded again.
        const address = new URL(window.location.href);
        if (!agent && address.searchParams.has('agent')) {
            address.searchParams.delete('agent');
            window.history.replaceState(null, '', address);
        }
    }

    /** The agent the page's address names, shown from the first line on: whatever the day, and by its name once a line gives it. */
    function showAgentOfAddress() {
        const id = new URLSearchParams(window.location.search).get('agent') || '';
        // An agent's id and nothing else: what a link puts there is drawn beside the filter's name.
        if (!/^[A-Za-z0-9_-]{1,64}$/.test(id)) return;
        if (filterDate) filterDate.value = '';
        setAgentShown({ id: id, name: '' });
    }

    async function loadHistory() {
        const asked = ++lastAsked;
        clearNode(historyContent);
        historyContent.appendChild(
            el('div', { class: 'admin-loading' }, [
                el('span', { class: 'admin-spinner' }),
                el('span', { text: QSPanelWords.t('common.loading') })
            ])
        );

        try {
            const result = await QuickSiteAdmin.apiRequest(
                'getCommandHistory', 'GET', null, [], currentFilters()
            );
            if (asked !== lastAsked) return;

            if (result.ok && result.data?.data) {
                const entries = result.data.data.entries || [];
                const pg = result.data.data.pagination || {};

                totalEntries = pg.total || entries.length;
                totalPages = pg.pages || Math.ceil(totalEntries / pageSize);
                currentPage = pg.page || currentPage;
                loadedEntries = entries;
                if (agentShown && !agentShown.name && entries.length) setAgentShown({ id: agentShown.id, name: entryAgent(entries[0])?.name || '' });

                if (entries.length === 0) { renderEmpty(); return; }
                renderHistoryTable(entries);
                updatePagination();
            } else {
                loadedEntries = [];
                renderError(result.data?.message || QSPanelWords.t('common.unknownError'));
            }
        } catch (error) {
            if (asked !== lastAsked) return;
            loadedEntries = [];
            renderError(error.message);
        }
        syncExportState();
    }

    function renderEmpty() {
        loadedEntries = [];
        clearNode(historyContent);
        historyContent.appendChild(
            el('div', { class: 'admin-empty' }, [
                el('p', {
                    class: 'admin-empty__title',
                    text: QSPanelWords.t('history.noHistory')
                }),
                el('p', {
                    class: 'admin-empty__text',
                    text: QSPanelWords.t(filterReadings?.checked ? 'history.noHistoryFiltered' : 'history.readingsHidden')
                })
            ])
        );
        pagination.style.display = 'none';
        syncExportState();
    }

    function renderError(message) {
        clearNode(historyContent);
        historyContent.appendChild(
            el('div', {
                class: 'admin-alert admin-alert--error',
                text: QSPanelWords.t('history.errors.loadFailed', { error: String(message) })
            })
        );
        pagination.style.display = 'none';
    }

    /** A 2xx answer, as the log records it (`result.http_status`) and as the server's own filter reads it. */
    function isSuccessEntry(entry) {
        const s = entry.result?.http_status;
        return typeof s === 'number' && s >= 200 && s < 300;
    }

    /** How it went: success, error, or refused for an agent; and a word on the line that took the hour's last place. */
    function renderStatusCell(entry) {
        const ok = isSuccessEntry(entry);
        const status = entry.result?.http_status;
        const refused = isRefusedAgent(entry) && typeof status === 'number' && status < 500;
        const badge = el('span', {
            class: 'badge ' + (ok ? 'badge--success' : 'badge--error'),
            text: ok ? QSPanelWords.t('history.filters.success')
                : QSPanelWords.t(refused ? 'history.agent.refused' : 'history.filters.error')
        });
        if (!entry.last_of_hour) return badge;
        return el('div', null, [badge, el('div', null, [el('small', { text: QSPanelWords.t('history.agent.lastShort') })])]);
    }

    function renderRow(entry) {
        const commandUrl = window.QUICKSITE_CONFIG?.commandUrl || '';
        const consoleOn = window.QUICKSITE_CONFIG?.consoleEnabled !== false;

        // The command cell links into the console — but only when there IS a
        // console. With it turned off that link goes to a page that
        // renders a "turned off" notice, so the name is shown as plain text
        // instead of a link that leads nowhere useful.
        const nameNode = el('code', { text: entry.command });
        const commandCell = (consoleOn && commandUrl)
            ? el('a', { class: 'admin-link', href: commandUrl + '/' + encodeURIComponent(entry.command) }, [nameNode])
            : nameNode;

        return el('tr', null, [
            el('td', null, [el('small', { text: QSPanelWords.date(entry.timestamp) })]),
            el('td', null, [commandCell]),
            el('td', null, [methodBadge(entry.method)]),
            el('td', null, [renderPublisherCell(entry)]),
            el('td', null, [renderStatusCell(entry)]),
            el('td', { text: msText(entry.duration_ms) }),
            el('td', null, [
                el('button', {
                    class: 'admin-btn admin-btn--ghost',
                    type: 'button',
                    title: QSPanelWords.t('history.columns.details'),
                    dataset: { action: 'show-detail', entryId: String(entry.id) }
                }, [
                    window.QSDom.svgIcon('M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z', 16)
                ])
            ])
        ]);
    }

    function methodBadge(method) {
        const m = String(method || '');
        return el('span', { class: 'badge badge--' + m.toLowerCase(), text: m });
    }

    function renderHistoryTable(entries) {
        entryCache.clear();

        const head = el('thead', null, [
            el('tr', null, [
                el('th', { text: QSPanelWords.t('history.columns.timestamp') }),
                el('th', { text: QSPanelWords.t('history.columns.command') }),
                el('th', { text: QSPanelWords.t('history.columns.method') }),
                el('th', { text: QSPanelWords.t('history.columns.user') }),
                el('th', { text: QSPanelWords.t('history.columns.status') }),
                el('th', { text: QSPanelWords.t('history.columns.duration') }),
                el('th', { text: QSPanelWords.t('history.columns.details') })
            ])
        ]);

        const body = el('tbody');
        entries.forEach(entry => {
            entryCache.set(String(entry.id), entry);
            body.appendChild(renderRow(entry));
        });

        clearNode(historyContent);
        historyContent.appendChild(
            QSDom.tableWrapper(el('table', { class: 'admin-table' }, [head, body]))
        );
    }

    function updatePagination() {
        if (totalPages <= 1) { pagination.style.display = 'none'; return; }
        pagination.style.display = 'flex';
        pageInfo.textContent = QSPanelWords.count('history.pagination.info', totalEntries, {
            page: QSPanelWords.number(currentPage),
            total: QSPanelWords.number(totalPages)
        });
        firstBtn.disabled = prevBtn.disabled = currentPage <= 1;
        nextBtn.disabled = lastBtn.disabled = currentPage >= totalPages;
        // Never under the fingers: what is being typed there stays until the field is left.
        if (document.activeElement !== pageField) pageField.value = String(currentPage);
    }

    /** Shows a page by its number: the last one for a number past it, the first for one below it. */
    function goToPage(page) {
        const to = Math.max(1, Math.min(page, totalPages));
        if (to === currentPage) return;
        currentPage = to;
        loadHistory();
    }

    /** Goes to the number in the page's field: a whole one, that is; anything else changes nothing. */
    function goToTypedPage() {
        clearTimeout(pageTyping);
        const typed = pageField.value.trim();
        if (/^[+-]?\d+$/.test(typed)) goToPage(Number(typed));
    }

    /** The same once the typing is done (Enter, or the field left): the field then names the page shown. */
    function endPageTyping() {
        goToTypedPage();
        pageField.value = String(currentPage);
    }

    // =======================================================================
    // Detail modal
    // =======================================================================
    function detailRow(label, node) {
        return el('div', { class: 'admin-detail-item' }, [
            el('label', { text: label }),
            node
        ]);
    }

    function showDetail(entry) {
        if (!entry) return;
        const id = publisherId(entry);
        const agent = entryAgent(entry);

        const grid = el('div', { class: 'admin-detail-grid' }, [
            detailRow(QSPanelWords.t('history.detail.id'), el('code', { text: String(entry.id ?? '') })),
            detailRow(QSPanelWords.t('history.detail.timestamp'),
                el('span', { text: QSPanelWords.date(entry.timestamp) })),
            detailRow(QSPanelWords.t('history.detail.command'), el('code', { text: entry.command })),
            detailRow(QSPanelWords.t('history.detail.method'), methodBadge(entry.method)),
            detailRow(QSPanelWords.t('history.detail.duration'),
                el('span', { text: msText(entry.duration_ms) })),
            // Both halves, separately labelled: the name is what a person recognises,
            // the user id is what survives a rename, and an account's end.
            detailRow(QSPanelWords.t('history.detail.publisher'),
                el('span', { text: publisherText(entry) || '—' })),
            detailRow(QSPanelWords.t('history.detail.userId'),
                id ? el('code', { text: id }) : el('span', { text: '—' }))
        ].concat(agent ? [
            detailRow(QSPanelWords.t('history.agent.label'), el('span', { text: String(agent.name || '—') })),
            detailRow(QSPanelWords.t('history.agent.id'), el('code', { text: String(agent.id) }))
        ] : []));

        clearNode(detailContent);
        detailContent.appendChild(grid);
        if (entry.last_of_hour) {
            detailContent.appendChild(el('p', { text: QSPanelWords.t('history.agent.lastOfHour') }));
        }

        // ⚠ PARAMETERS COME BEFORE THE BODY, because for much of the command
        // surface they ARE the request: `getStructure/page/home` and
        // `getRoutes?verbose=1` carry no body at all; without the parameters those
        // records would show an empty body and nothing else. `params.url` is the
        // ordered path segments, `params.query` the query string. Rendered only
        // when there is something to show, so a body-only command does not grow
        // an empty section.
        if (entry.params && (entry.params.url || entry.params.query)) {
            detailContent.appendChild(el('h4', { text: QSPanelWords.t('history.detail.params') }));
            detailContent.appendChild(
                el('div', { class: 'admin-code' }, [
                    el('pre', { text: JSON.stringify(entry.params, null, 2) })
                ])
            );
        }

        detailContent.appendChild(el('h4', { text: QSPanelWords.t('history.detail.requestBody') }));
        detailContent.appendChild(isRefusedAgent(entry)
            ? el('p', { text: QSPanelWords.t('history.agent.nothingKept') })
            : el('div', { class: 'admin-code' }, [
                el('pre', { text: JSON.stringify(entry.body, null, 2) })
            ])
        );
        detailContent.appendChild(el('h4', { text: QSPanelWords.t('history.detail.response') }));
        detailContent.appendChild(
            el('div', { class: 'admin-code admin-code--response' }, [
                el('pre', { text: JSON.stringify(entry.result, null, 2) })
            ])
        );

        detailContent.scrollTop = 0;
        if (detailShown) return;
        // The panel's one modal: Escape and the backdrop close it, the focus goes to its body (which scrolls) and back
        // to the row's button.
        detailShown = QuickSiteUtils.openModal(detailModal, {
            focusable: () => QuickSiteUtils.focusables(detailModal),
            first: detailContent,
            dismiss: closeDetail
        });
        document.body.style.overflow = 'hidden';
    }

    function closeDetail() {
        if (!detailShown) return;
        const shown = detailShown;
        detailShown = null;
        shown.close();
        document.body.style.overflow = '';
    }

    // =======================================================================
    // CSV export
    // =======================================================================
    /**
     * One CSV cell, RFC 4180 quoted, with the spreadsheet-formula guard.
     *
     * TWO SEPARATE HAZARDS, and they need different treatment:
     *
     *   1. STRUCTURE — a value containing a comma, a double quote or a newline
     *      would otherwise split one cell into several or end the record early.
     *      A request body routinely contains all three. Every cell is therefore
     *      wrapped in double quotes with internal quotes doubled, unconditionally
     *      rather than only when it looks necessary.
     *
     *   2. FORMULA INJECTION — a cell whose first character is =, +, -, @, TAB or
     *      CR is executed as a formula by Excel / LibreOffice / Sheets when the
     *      file is opened. Quoting does NOT prevent this: the quotes are consumed
     *      by the CSV parser and the spreadsheet then sees the bare value. The
     *      cell is prefixed with an apostrophe, which those applications read as
     *      "this is text". A command body is attacker-supplied and lands in this
     *      export verbatim, so this is a real path, not a theoretical one.
     */
    function csvCell(value) {
        let s = (value === null || value === undefined) ? '' : String(value);
        if (/^[=+\-@\t\r]/.test(s)) {
            s = "'" + s;
        }
        return '"' + s.replace(/"/g, '""') + '"';
    }

    function buildCsv(entries) {
        const header = [
            'timestamp', 'command', 'method', 'user', 'user_id',
            'http_status', 'code', 'duration_ms', 'params', 'body', 'result'
        ];
        // At the end, and only when a line has something to put there: who called for a person, and the hour's last place.
        const more = [
            ['agent', entry => entryAgent(entry)?.name],
            ['agent_id', entry => entryAgent(entry)?.id],
            ['last_of_hour', entry => (entry.last_of_hour ? 'true' : null)]
        ].filter(([, read]) => entries.some(read));
        header.push(...more.map(([name]) => name));
        const lines = [header.map(csvCell).join(',')];

        entries.forEach(entry => {
            lines.push([
                entry.timestamp,
                entry.command,
                entry.method,
                publisherName(entry),
                publisherId(entry),
                entry.result?.http_status ?? entry.result?.status ?? '',
                entry.result?.code ?? '',
                entry.duration_ms,
                // null for a command with no parameters, so the cell is empty
                // rather than carrying the word "null".
                (entry.params === undefined || entry.params === null) ? '' : JSON.stringify(entry.params),
                entry.body === undefined ? '' : JSON.stringify(entry.body),
                entry.result === undefined ? '' : JSON.stringify(entry.result),
                ...more.map(([, read]) => read(entry))
            ].map(csvCell).join(','));
        });

        // CRLF per RFC 4180, and a UTF-8 BOM so Excel does not mis-decode
        // non-ASCII content in a body it opens by double-click.
        return '﻿' + lines.join('\r\n') + '\r\n';
    }

    function exportCsv() {
        if (!loadedEntries.length) {
            QuickSiteAdmin.showToast(QSPanelWords.t('history.exportEmpty'), 'warning');
            return;
        }
        const blob = new Blob([buildCsv(loadedEntries)], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = el('a', {
            href: url,
            download: 'command-history-' + new Date().toISOString().split('T')[0] + '.csv'
        });
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        // Freed on the next tick: revoking synchronously can race the download in
        // some browsers, which then saves an empty file.
        setTimeout(() => URL.revokeObjectURL(url), 0);
    }

    function syncExportState() {
        const btn = document.getElementById('history-export');
        if (btn) btn.disabled = loadedEntries.length === 0;
    }

    // =======================================================================
    // Clear — destructive, so preview first
    // =======================================================================
    /**
     * Clear asks in the panel's one confirm: the date and what it would delete in its body (the template's), its
     * Delete disabled until the preview has come back, and a refusal kept in the question in the server's words.
     */
    async function openClear() {
        const template = document.getElementById('history-clear-body');
        if (!template) return;
        const body = template.content.firstElementChild.cloneNode(true);
        clearBefore = body.querySelector('#clear-before');
        clearPreview = body.querySelector('#clear-preview');
        // Default to today: the command deletes strictly BEFORE this date, so
        // today's own entries are kept and the common case ("clear the backlog,
        // keep what I am working on") is one click.
        clearBefore.value = new Date().toISOString().split('T')[0];
        clearBefore.addEventListener('change', previewClear);
        const cleared = await QuickSiteUtils.confirm('', {
            title: QSPanelWords.t('history.clear.title'),
            type: 'danger',
            confirmText: QSPanelWords.t('history.clear.confirmButton'),
            body: body,
            focus: clearBefore,
            onOpen: (dialog) => {
                setClearReady = dialog.setReady;
                setClearReady(false);
                previewClear();
            },
            action: doClear
        });
        setClearReady = () => {};
        if (!cleared) return;
        QuickSiteAdmin.showToast(QSPanelWords.t('history.clear.done'), 'success');
        currentPage = 1;
        loadHistory();
    }

    function setPreviewText(text, variant) {
        clearNode(clearPreview);
        clearPreview.className = 'admin-alert admin-alert--' + (variant || 'info');
        clearPreview.appendChild(document.createTextNode(text));
    }

    /**
     * Ask the command what it WOULD delete. `clearCommandHistory` answers a
     * preview whenever `confirm` is absent, so the numbers in the dialog come
     * from the same code path that will do the deleting — not from a count this
     * page worked out for itself and could get wrong.
     */
    async function previewClear() {
        const before = clearBefore.value;
        setClearReady(false);
        if (!before) {
            setPreviewText(QSPanelWords.t('history.clear.pickDate'), 'info');
            return;
        }
        setPreviewText(QSPanelWords.t('common.loading'), 'info');
        try {
            const result = await QuickSiteAdmin.apiRequest(
                'clearCommandHistory', 'DELETE', { before: before }
            );
            const data = result.data?.data;
            const d = data?.would_delete;
            if (!result.ok || !d) {
                setPreviewText(result.data?.message || QSPanelWords.t('history.clear.previewFailed'), 'warning');
                return;
            }
            if (!d.files) {
                // ⚠ "Nothing to delete" on its own is the message that sent
                // somebody looking for a bug. Deletion is DAY-GRANULAR — a day
                // is a whole file, named for its date — so a project whose only
                // file is today's has nothing any valid date can reach, and no
                // amount of re-picking will change that. Say which days exist,
                // so the answer is visibly a fact about the data rather than a
                // refusal.
                renderNothingToDelete(data?.stored_days || []);
                return;
            }
            // Two counts in one sentence: the entries choose the sentence's form, the days are a counted word of their own.
            setPreviewText(QSPanelWords.count('history.clear.preview', d.entries, {
                days: QSPanelWords.count('history.clear.dayCount', d.files),
                size: QuickSiteUtils.formatSize(Math.round((Number(d.size_kb) || 0) * 1024))
            }), 'warning');
            setClearReady(true);
        } catch (e) {
            setPreviewText(String(e.message || e), 'error');
        }
    }

    /** "Nothing to delete", with the days that DO exist so it explains itself. */
    function renderNothingToDelete(days) {
        clearNode(clearPreview);
        clearPreview.className = 'admin-alert admin-alert--info';
        clearPreview.appendChild(el('div', {
            text: QSPanelWords.t('history.clear.nothing')
        }));
        if (!days.length) {
            clearPreview.appendChild(el('div', {
                text: QSPanelWords.t('history.clear.noDays')
            }));
            return;
        }
        clearPreview.appendChild(el('div', {
            text: QSPanelWords.t('history.clear.storedDays')
        }));
        const list = el('ul');
        days.forEach(d => {
            list.appendChild(el('li', {
                text: QSPanelWords.count('history.clear.storedDay', d.entries, { date: d.date })
            }));
        });
        clearPreview.appendChild(list);
        clearPreview.appendChild(el('div', {
            text: QSPanelWords.t('history.clear.dayGranularHint')
        }));
    }

    /** The Clear question's action: the delete itself, or the server's words kept in the question. */
    async function doClear() {
        const before = clearBefore.value;
        if (!before) return { ok: false, message: QSPanelWords.t('history.clear.pickDate') };
        const result = await QuickSiteAdmin.apiRequest(
            'clearCommandHistory', 'DELETE', { before: before, confirm: true }
        );
        if (result.ok) return true;
        return { ok: false, message: result.data?.message || QSPanelWords.t('history.clear.failed') };
    }

    // =======================================================================
    // Init
    // =======================================================================
    function init() {
        filterDate = document.getElementById('filter-date');
        filterCommand = document.getElementById('filter-command');
        filterStatus = document.getElementById('filter-status');
        filterReadings = document.getElementById('filter-readings');
        historyContent = document.getElementById('history-content');
        pagination = document.getElementById('history-pagination');
        pageInfo = document.getElementById('page-info');
        firstBtn = document.getElementById('first-page');
        prevBtn = document.getElementById('prev-page');
        nextBtn = document.getElementById('next-page');
        lastBtn = document.getElementById('last-page');
        pageField = document.getElementById('page-field');
        detailModal = document.getElementById('detail-modal');
        detailContent = document.getElementById('detail-content');

        if (!historyContent) return;   // not this page

        if (filterDate) filterDate.valueAsDate = new Date();
        if (filterCommand) {
            commandPicker = new QSSearchableSelect(filterCommand, {
                emptyChoice: true,
                searchPlaceholder: QSPanelWords.t('history.filters.commandPlaceholder'),
                typed: (text) => QSPanelWords.t('history.filters.namesWith', { text })
            });
            // A command picked, or a text taken with Enter, is asked for at once.
            filterCommand.addEventListener('change', () => {
                // A command that reads is asked for by its name: its lines are shown, and the box says so.
                const picked = filterCommand.selectedOptions[0];
                if (filterReadings && !commandPicker.isTyped() && picked && 'reading' in picked.dataset) filterReadings.checked = true;
                currentPage = 1;
                loadHistory();
            });
        }
        filterReadings?.addEventListener('change', () => { currentPage = 1; loadHistory(); });

        document.getElementById('history-search')?.addEventListener('click', () => {
            currentPage = 1; loadHistory();
        });
        document.getElementById('history-reset')?.addEventListener('click', () => {
            if (filterDate) filterDate.valueAsDate = new Date();
            if (filterCommand) {
                commandPicker.close(false, false);
                filterCommand.value = '';
                commandPicker.refresh();
            }
            if (filterStatus) filterStatus.value = '';
            if (filterReadings) filterReadings.checked = false;
            showAgent(null);
        });
        document.getElementById('clear-agent-filter')?.addEventListener('click', () => showAgent(null));
        document.getElementById('clear-date-filter')?.addEventListener('click', () => {
            if (filterDate) filterDate.value = '';
            currentPage = 1; loadHistory();
        });
        document.getElementById('history-export')?.addEventListener('click', exportCsv);
        document.getElementById('history-clear')?.addEventListener('click', openClear);

        firstBtn?.addEventListener('click', () => goToPage(1));
        prevBtn?.addEventListener('click', () => goToPage(currentPage - 1));
        nextBtn?.addEventListener('click', () => goToPage(currentPage + 1));
        lastBtn?.addEventListener('click', () => goToPage(totalPages));
        pageField?.addEventListener('keydown', e => {
            if (e.key === 'Enter') { e.preventDefault(); endPageTyping(); }
        });
        pageField?.addEventListener('input', () => {
            clearTimeout(pageTyping);
            pageTyping = setTimeout(goToTypedPage, PAGE_TYPING_PAUSE_MS);
        });
        pageField?.addEventListener('blur', e => {
            // Left for one of the buttons beside it: the button says where to go. A page asked for now would move it from under the press.
            if (pagination.contains(e.relatedTarget)) pageField.value = '';
            endPageTyping();
        });

        historyContent.addEventListener('click', e => {
            const btn = e.target.closest('[data-action="show-detail"]');
            if (btn) showDetail(entryCache.get(btn.dataset.entryId));
            const name = e.target.closest('[data-action="show-agent"]');
            if (name) showAgent(entryAgent(entryCache.get(name.dataset.entryId)));
        });

        document.querySelectorAll('[data-action="close-detail"]')
            .forEach(n => n.addEventListener('click', closeDetail));

        showAgentOfAddress();
        loadHistory();
    }

    document.addEventListener('DOMContentLoaded', init);

    // Exposed for the probes, which assert the CSV rules directly rather than
    // through a download the harness cannot open.
    window.QSHistoryInternals = { buildCsv, csvCell, publisherName, publisherId, entryAgent };

})();
