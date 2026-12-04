/**
 * QuickSite Admin — AI Caller (browser-direct)
 *
 * Single entry point all AI callers use. Performs a `fetch()` directly
 * against the provider endpoint resolved from the connection. No PHP
 * proxy hop. Streams through stream-parsers.js when the connection has
 * `streaming` on and the provider supports it; otherwise reads once.
 *
 *   const result = await QSAiCall.call({
 *     connection, model, messages,
 *     options: { max_tokens, temperature, effort },   // all optional: the connection's output limit when max_tokens
 *                                             // is omitted; no temperature, no effort level sent (the provider's
 *                                             // default) when they are; an effort level reaches only a provider that
 *                                             // takes one (QSProviderCatalog.buildBody, effortFor)
 *     signal,            // AbortSignal for cancellation
 *     onChunk            // called per streamed delta; unused when not streaming
 *   });
 *   // result = { content, usage, finish, finishReason, viaStream, raw, model, providerType }
 *   // finish: why the answer ended — 'stop', 'length' (cut at the output limit), 'other' (the
 *   // provider stopped it), or null when it gave no reason; finishReason: the provider's own word.
 *
 * On HTTP error, throws a typed error with .category from
 * QSProviderCatalog.categorizeError plus .status, .body and .message; a 404's message says, in panel words, that
 * the model does not exist at the provider (aiConnections.call.modelNotFound).
 *
 * A message a screen shows (a probe's line, the AI tools' failed send) is a panel word, aiConnections.call, which
 * every page loading this file hands; the provider's own message and 'HTTP <status>' pass through as they come.
 */
(function () {
    'use strict';

    function err(category, message, extra) {
        const e = new Error(message || category);
        e.category = category;
        Object.assign(e, extra || {});
        return e;
    }

    async function call(args) {
        const { connection, model, messages, options, signal, onChunk } = args || {};
        if (!connection) throw err('invalid_request', QSPanelWords.t('aiConnections.call.missingConnection'));
        if (!model) throw err('invalid_request', QSPanelWords.t('aiConnections.call.missingModel'));
        if (!Array.isArray(messages) || messages.length === 0) {
            throw err('invalid_request', QSPanelWords.t('aiConnections.call.missingMessages'));
        }
        if (!window.QSProviderCatalog) {
            throw err('invalid_request', QSPanelWords.t('aiConnections.call.catalogNotLoaded'));
        }

        const cat = window.QSProviderCatalog;
        const wantStream = !!(connection.streaming
            && window.QSStreamParsers
            && window.QSStreamParsers.supportsStreaming(connection.providerType));

        let url, headers, body;
        try {
            url = cat.buildUrl(connection, model);
            headers = cat.buildHeaders(connection);
            body = cat.buildBody(connection, model, messages, options || {}, { stream: wantStream });
            // OpenAI emits a final usage chunk only when explicitly requested.
            if (wantStream && (connection.providerType === 'openai'
                || connection.providerType === 'openai-compatible'
                || connection.providerType === 'mistral')) {
                body.stream_options = Object.assign({}, body.stream_options, { include_usage: true });
            }
            if (wantStream) {
                url = window.QSStreamParsers.transformStreamingUrl(url, connection.providerType);
            }
        } catch (e) {
            throw err('invalid_request', e.message);
        }

        let response;
        try {
            response = await fetch(url, {
                method: 'POST',
                headers,
                body: JSON.stringify(body),
                signal,
                mode: 'cors',
                credentials: 'omit'
            });
        } catch (e) {
            if (e && e.name === 'AbortError') throw err('aborted', QSPanelWords.t('aiConnections.call.requestAborted'));
            throw err('network', e.message || QSPanelWords.t('aiConnections.call.networkError'), { cause: e });
        }

        if (!response.ok) {
            // Body might be SSE error frame or JSON; try JSON first.
            let parsed = null;
            let text = '';
            try { text = await response.text(); parsed = text ? JSON.parse(text) : null; } catch (_e) { /* keep text */ }
            const category = cat.categorizeError(response.status, parsed);
            const message = category === 'not_found'
                ? notFoundMessage(connection, model, response.status)
                : (extractMessage(parsed) || ('HTTP ' + response.status));
            throw err(category, message, {
                status: response.status,
                body: parsed || text
            });
        }

        if (wantStream && response.body && response.body.getReader) {
            return await consumeStream(response, connection, model, onChunk, signal);
        }

        // Non-streaming: read once, parse via catalog.
        let text = '';
        let parsed = null;
        try { text = await response.text(); parsed = text ? JSON.parse(text) : null; } catch (_e) { parsed = null; }
        const content = cat.parseResponse(parsed, connection.providerType);
        const usage = cat.parseUsage(parsed, connection.providerType);
        const finishReason = cat.parseFinishReason(parsed, connection.providerType);
        return {
            content,
            usage,
            finish: cat.finishKind(finishReason),
            finishReason,
            viaStream: false,
            raw: parsed,
            model,
            providerType: connection.providerType
        };
    }

    /**
     * A stream's token counts so far, with one more event's. A count never goes down within one
     * answer, so each keeps its largest; a count an event leaves out stays as it was. Anthropic sends
     * the input count when the answer starts and the output count when it ends.
     */
    function mergeUsage(usage, more) {
        const out = Object.assign({}, usage || {});
        ['input_tokens', 'output_tokens'].forEach((k) => {
            if (typeof more[k] === 'number') out[k] = Math.max(typeof out[k] === 'number' ? out[k] : 0, more[k]);
        });
        return out;
    }

    /**
     * Consume an SSE/streaming response, calling onChunk(deltaText) per
     * delta and accumulating the full content. Returns the same shape as
     * the non-streaming branch.
     */
    async function consumeStream(response, connection, model, onChunk, signal) {
        const parser = window.QSStreamParsers.for(connection.providerType);
        const reader = response.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let content = '';
        let usage = null;
        let finishReason = null;
        let aborted = false;
        let streamErr = null;

        const onAbort = () => { aborted = true; try { reader.cancel(); } catch (_e) { /* noop */ } };
        if (signal) {
            if (signal.aborted) onAbort();
            else signal.addEventListener('abort', onAbort, { once: true });
        }

        try {
            // eslint-disable-next-line no-constant-condition
            while (true) {
                if (aborted) break;
                const { value, done } = await reader.read();
                if (done) break;
                if (aborted) break;
                const chunkText = decoder.decode(value, { stream: true });
                if (!chunkText) continue;
                const events = parser.feed(chunkText);
                for (const ev of events) {
                    if (aborted) break;
                    if (ev.error) { streamErr = ev.error; }
                    if (typeof ev.delta === 'string' && ev.delta.length) {
                        content += ev.delta;
                        if (typeof onChunk === 'function') {
                            try { onChunk(ev.delta, { content, model, providerType: connection.providerType }); }
                            catch (_e) { /* swallow caller errors */ }
                        }
                    }
                    if (ev.usage) usage = mergeUsage(usage, ev.usage);
                    if (ev.finish) finishReason = ev.finish;
                }
            }
            if (aborted) {
                throw err('aborted', QSPanelWords.t('aiConnections.call.requestAborted'), { partial: content });
            }
            // Flush any trailing buffered frame.
            const tail = parser.flush();
            for (const ev of tail) {
                if (ev.error) streamErr = ev.error;
                if (typeof ev.delta === 'string' && ev.delta.length) {
                    content += ev.delta;
                    if (typeof onChunk === 'function') {
                        try { onChunk(ev.delta, { content, model, providerType: connection.providerType }); }
                        catch (_e) { /* noop */ }
                    }
                }
                if (ev.usage) usage = mergeUsage(usage, ev.usage);
                if (ev.finish) finishReason = ev.finish;
            }
            // Flush decoder.
            const finalText = decoder.decode();
            if (finalText) {
                const more = parser.feed(finalText).concat(parser.flush());
                more.forEach((ev) => {
                    if (ev.error) streamErr = ev.error;
                    if (typeof ev.delta === 'string' && ev.delta.length) {
                        content += ev.delta;
                        if (typeof onChunk === 'function') onChunk(ev.delta, { content, model, providerType: connection.providerType });
                    }
                    if (ev.usage) usage = mergeUsage(usage, ev.usage);
                    if (ev.finish) finishReason = ev.finish;
                });
            }
        } catch (e) {
            if (signal) signal.removeEventListener('abort', onAbort);
            if (aborted || (e && e.name === 'AbortError')) {
                throw err('aborted', QSPanelWords.t('aiConnections.call.requestAborted'), { partial: content });
            }
            throw err('network', e.message || QSPanelWords.t('aiConnections.call.streamFailed'), { cause: e, partial: content });
        }

        if (signal) signal.removeEventListener('abort', onAbort);

        if (streamErr) {
            throw err('provider_error', streamErr, { partial: content });
        }

        return {
            content,
            usage,
            finish: window.QSProviderCatalog.finishKind(finishReason),
            finishReason,
            viaStream: true,
            raw: null,
            model,
            providerType: connection.providerType
        };
    }

    /** A 404's words: the model does not exist where it was asked for; a connection with its own address may have it wrong. */
    function notFoundMessage(connection, model, status) {
        const p = window.QSProviderCatalog.get(connection.providerType);
        return connection.baseUrl
            ? QSPanelWords.t('aiConnections.call.modelOrAddressNotFound', { model, status })
            : QSPanelWords.t('aiConnections.call.modelNotFound', {
                model, status, provider: (p && p.name) || connection.providerType
            });
    }

    /** The most pages of a model list a test reads; a list that has not ended by then is taken as read. */
    const MAX_MODEL_PAGES = 50;

    /**
     * Probe a connection: read the provider's model list, every page of it, which costs no token; a provider with
     * no list's address gets a tiny completion instead. Never throws. Returns:
     * - `{ ok: true, models, efforts, source: 'provider' }` — the list read; `efforts`, for a provider that takes an
     *   effort level, the levels each model takes as its entry says (QSProviderCatalog.parseModelEfforts), else empty;
     * - `{ ok: true, models, efforts, source: 'builtin' }` — the provider answered with no model: the built-in list;
     * - `{ ok: false, models, efforts, source, message, category, status? }` — why it failed. `models` is the built-in
     *   list (`source: 'builtin'`) when the provider failed (a 5xx, 529, 429) or could not be reached; a refused request
     *   (a wrong key, 401 to 404) or a cancelled test offers none: `models: []`, `source: null`.
     * A model of the built-in list is described by no list: `efforts` is empty whenever the list was not read.
     */
    async function test(connection, signal) {
        if (!connection) {
            return { ok: false, models: [], efforts: {}, source: null, message: QSPanelWords.t('aiConnections.call.noConnection') };
        }
        const cat = window.QSProviderCatalog;
        const builtin = ((cat.get(connection.providerType) || {}).defaultModels || []).slice();
        // The built-in list only when the provider failed (a 5xx, 529, 429) or could not be reached: a refusal of the
        // request (Google and xAI answer a wrong key with a 400) is the key's or the address's, and gets none.
        const failed = (category, message, status) => {
            const providerFailed = status === undefined ? category === 'network' : (status >= 500 || status === 429);
            const offer = providerFailed && builtin.length > 0;
            const out = { ok: false, models: offer ? builtin : [], efforts: {}, source: offer ? 'builtin' : null, category, message };
            if (status !== undefined) out.status = status;
            return out;
        };
        let modelsUrl = cat.buildModelsUrl(connection);

        if (modelsUrl) {
            try {
                const headers = cat.buildHeaders(connection);
                const models = [];
                const efforts = Object.create(null);
                const cursors = [];
                for (let page = 0; modelsUrl; page++) {
                    // Google uses query-param auth; strip the auth header for GET.
                    const resp = await fetch(modelsUrl, {
                        method: 'GET',
                        headers,
                        signal,
                        mode: 'cors',
                        credentials: 'omit'
                    });
                    const text = await resp.text();
                    let parsed = null;
                    try { parsed = text ? JSON.parse(text) : null; } catch (_e) { parsed = null; }
                    if (!resp.ok) {
                        return failed(cat.categorizeError(resp.status, parsed),
                            extractMessage(parsed) || ('HTTP ' + resp.status), resp.status);
                    }
                    cat.parseModels(parsed, connection.providerType).forEach((m) => {
                        if (models.indexOf(m) === -1) models.push(m);
                    });
                    const pageEfforts = cat.parseModelEfforts(parsed, connection.providerType);
                    Object.keys(pageEfforts).forEach((m) => { if (!(m in efforts)) efforts[m] = pageEfforts[m]; });
                    const cursor = cat.nextModelsCursor(parsed, connection.providerType);
                    // A page that names no next one, or one already read, ends the list.
                    if (!cursor || cursors.indexOf(cursor) !== -1 || page + 1 >= MAX_MODEL_PAGES) break;
                    cursors.push(cursor);
                    modelsUrl = cat.buildModelsUrl(connection, cursor);
                }
                if (models.length) return { ok: true, models, efforts, source: 'provider' };
                return { ok: true, models: builtin, efforts: {}, source: builtin.length ? 'builtin' : null };
            } catch (e) {
                if (e && e.name === 'AbortError') return failed('aborted', QSPanelWords.t('aiConnections.call.aborted'));
                return failed('network', e.message || QSPanelWords.t('aiConnections.call.networkError'));
            }
        }

        // No models endpoint — fall back to a minimal completion.
        try {
            await call({
                connection,
                model: connection.defaultModel
                    || (cat.get(connection.providerType) || {}).defaultModels && cat.get(connection.providerType).defaultModels[0]
                    || 'claude-haiku-5-5',
                messages: [{ role: 'user', content: 'Hi' }],
                options: { max_tokens: 1 },
                signal
            });
            return { ok: true, models: builtin, efforts: {}, source: builtin.length ? 'builtin' : null };
        } catch (e) {
            return {
                ok: false,
                models: [],
                efforts: {},
                source: null,
                category: e.category || 'network',
                status: e.status || 0,
                message: e.message || QSPanelWords.t('aiConnections.call.failed')
            };
        }
    }

    function extractMessage(body) {
        if (!body) return null;
        if (typeof body === 'string') return body;
        if (body.error) {
            if (typeof body.error === 'string') return body.error;
            if (body.error.message) return body.error.message;
            if (body.error.type) return body.error.type;
        }
        if (body.message) return body.message;
        return null;
    }

    window.QSAiCall = Object.freeze({ call, test });
})();
