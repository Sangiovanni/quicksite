/**
 * QuickSite Admin — AI Provider Catalog (browser-side)
 *
 * Pure data + per-provider helpers (URL/headers/body/response parsing).
 * Port of `secure/management/config/ai_providers.php` + the per-provider
 * methods of `AiProviderManager.php`, with `openai-compatible` added for
 * Local AI (Ollama, LM Studio, LiteLLM, vLLM…).
 *
 * No DOM, no fetch — caller (ai-call.js) drives the HTTP. This keeps the
 * file trivially testable in the browser console.
 */
(function () {
    'use strict';

    const PROVIDERS = {
        openai: {
            id: 'openai',
            name: 'OpenAI',
            prefixes: ['sk-proj-', 'sk-'],
            endpoint: 'https://api.openai.com/v1/chat/completions',
            modelsEndpoint: 'https://api.openai.com/v1/models',
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {},
            defaultModels: ['gpt-4o', 'gpt-4-turbo', 'gpt-4', 'gpt-3.5-turbo'],
            requestFormat: 'openai',
            keyUrl: 'https://platform.openai.com/api-keys'
        },
        anthropic: {
            id: 'anthropic',
            name: 'Anthropic',
            prefixes: ['sk-ant-'],
            endpoint: 'https://api.anthropic.com/v1/messages',
            // A GET that costs nothing; its list comes in pages (has_more, last_id), read to the end.
            modelsEndpoint: 'https://api.anthropic.com/v1/models',
            modelsPageSize: 1000,
            authHeader: 'x-api-key',
            authFormat: '{key}',
            extraHeaders: {
                'anthropic-version': '2023-06-01',
                'anthropic-dangerous-direct-browser-access': 'true'
            },
            // Offered only when the provider's own list cannot be read.
            defaultModels: [
                'claude-opus-5-5',
                'claude-sonnet-5-5',
                'claude-haiku-5-5'
            ],
            // The most a current model writes in one answer, its thinking included: the output limit's hint says it.
            maxOutputTop: 128000,
            // It takes an effort level (output_config.effort). Which levels a model takes is read from its entry in the
            // model list (capabilities.effort), never written here; the list names them as an object's keys, in no
            // order, so this order only sorts them (a level it does not name comes after, in the list's order).
            effort: { order: ['low', 'medium', 'high', 'xhigh', 'max'] },
            requestFormat: 'anthropic',
            keyUrl: 'https://platform.claude.com/settings/keys'
        },
        google: {
            id: 'google',
            name: 'Google AI',
            prefixes: ['AIza'],
            endpoint: 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent',
            modelsEndpoint: 'https://generativelanguage.googleapis.com/v1beta/models',
            authHeader: null,           // uses ?key= query param
            authQueryParam: 'key',
            authFormat: '{key}',
            extraHeaders: {},
            defaultModels: [
                'gemini-1.5-flash',
                'gemini-1.5-pro',
                'gemini-2.0-flash',
                'gemini-2.5-pro-preview-06-05'
            ],
            requestFormat: 'google',
            keyUrl: 'https://aistudio.google.com/apikey'
        },
        mistral: {
            id: 'mistral',
            name: 'Mistral AI',
            prefixes: [],
            endpoint: 'https://api.mistral.ai/v1/chat/completions',
            modelsEndpoint: 'https://api.mistral.ai/v1/models',
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {},
            defaultModels: ['mistral-large-latest', 'mistral-medium-latest', 'mistral-small-latest', 'codestral-latest'],
            requestFormat: 'openai',
            keyUrl: 'https://console.mistral.ai/api-keys'
        },
        deepseek: {
            id: 'deepseek',
            name: 'DeepSeek',
            prefixes: [],
            endpoint: 'https://api.deepseek.com/v1/chat/completions',
            modelsEndpoint: 'https://api.deepseek.com/v1/models',
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {},
            defaultModels: ['deepseek-chat', 'deepseek-reasoner'],
            requestFormat: 'openai',
            keyUrl: 'https://platform.deepseek.com/api_keys'
        },
        groq: {
            id: 'groq',
            name: 'Groq',
            prefixes: ['gsk_'],
            endpoint: 'https://api.groq.com/openai/v1/chat/completions',
            modelsEndpoint: 'https://api.groq.com/openai/v1/models',
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {},
            defaultModels: ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant', 'mixtral-8x7b-32768'],
            requestFormat: 'openai',
            keyUrl: 'https://console.groq.com/keys'
        },
        xai: {
            id: 'xai',
            name: 'xAI (Grok)',
            prefixes: ['xai-'],
            endpoint: 'https://api.x.ai/v1/chat/completions',
            modelsEndpoint: 'https://api.x.ai/v1/models',
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {},
            defaultModels: ['grok-2-latest', 'grok-2-mini'],
            requestFormat: 'openai',
            keyUrl: 'https://console.x.ai/'
        },
        openrouter: {
            id: 'openrouter',
            name: 'OpenRouter',
            prefixes: ['sk-or-'],
            endpoint: 'https://openrouter.ai/api/v1/chat/completions',
            modelsEndpoint: 'https://openrouter.ai/api/v1/models',
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {
                // OpenRouter recommends these for browser apps; harmless to send.
                'HTTP-Referer': (typeof window !== 'undefined' && window.location ? window.location.origin : ''),
                'X-Title': 'QuickSite'
            },
            defaultModels: ['openrouter/auto', 'anthropic/claude-3.5-sonnet', 'openai/gpt-4o', 'meta-llama/llama-3.3-70b-instruct'],
            requestFormat: 'openai',
            keyUrl: 'https://openrouter.ai/keys'
        },
        // OpenAI-shape but the endpoint URL comes from the connection (Ollama,
        // LM Studio, LiteLLM, vLLM, Together, Groq, Fireworks, …). The local
        // presets in local-presets.js prefill `baseUrl` for common deployments.
        'openai-compatible': {
            id: 'openai-compatible',
            name: 'OpenAI-compatible',
            prefixes: [],
            endpoint: null,             // resolved from connection.baseUrl
            modelsEndpoint: null,       // resolved from connection.baseUrl
            authHeader: 'Authorization',
            authFormat: 'Bearer {key}',
            extraHeaders: {},
            defaultModels: [],
            requestFormat: 'openai',
            keyUrl: null
        }
    };

    // ---------- detection ----------

    /** Detect provider from key prefix (longest-match wins). */
    function detectProvider(key) {
        if (!key) return null;
        const all = [];
        Object.values(PROVIDERS).forEach((p) => {
            (p.prefixes || []).forEach((prefix) => all.push({ prefix, id: p.id, name: p.name }));
        });
        all.sort((a, b) => b.prefix.length - a.prefix.length);
        for (const e of all) {
            if (key.startsWith(e.prefix)) {
                return { detected: true, provider: e.id, name: e.name, method: 'prefix' };
            }
        }
        return { detected: false, provider: null, method: 'none' };
    }

    function get(providerType) {
        return PROVIDERS[providerType] || null;
    }

    // ---------- URL / headers ----------

    /**
     * Resolve the chat-completion URL for a given connection + model.
     * `connection.baseUrl` overrides the catalog endpoint when provided
     * (required for openai-compatible / local connections).
     */
    function buildUrl(connection, model) {
        const p = get(connection.providerType);
        // Their messages reach a screen through ai-call.js (a probe's line, a failed send): panel words.
        if (!p) throw new Error(QSPanelWords.t('aiConnections.call.unknownProvider', { type: connection.providerType }));

        let url = connection.baseUrl
            ? joinPath(connection.baseUrl, defaultPathFor(p.requestFormat))
            : p.endpoint;
        if (!url) throw new Error(QSPanelWords.t('aiConnections.call.noEndpoint', { type: connection.providerType }));

        if (p.requestFormat === 'google') {
            url = url.replace('{model}', encodeURIComponent(model));
            url += (url.includes('?') ? '&' : '?') + p.authQueryParam + '=' + encodeURIComponent(connection.key || '');
        }
        return url;
    }

    /**
     * The address of a provider's model list: its first page, or, for a list that comes in pages
     * (`modelsPageSize`), the page after the model `afterId`.
     */
    function buildModelsUrl(connection, afterId) {
        const p = get(connection.providerType);
        if (!p) return null;
        if (connection.baseUrl) {
            // openai-shape: /models is the convention
            return joinPath(connection.baseUrl, '/models');
        }
        if (!p.modelsEndpoint) return null;
        if (p.requestFormat === 'google') {
            return p.modelsEndpoint + '?' + p.authQueryParam + '=' + encodeURIComponent(connection.key || '');
        }
        if (p.modelsPageSize) {
            return p.modelsEndpoint + '?limit=' + p.modelsPageSize
                + (afterId ? '&after_id=' + encodeURIComponent(afterId) : '');
        }
        return p.modelsEndpoint;
    }

    /** The cursor of a paged model list's next page (`has_more`, `last_id`), or null when this page is the last. */
    function nextModelsCursor(body, providerType) {
        const p = get(providerType);
        if (!p || !p.modelsPageSize || !body || body.has_more !== true) return null;
        return typeof body.last_id === 'string' && body.last_id ? body.last_id : null;
    }

    function buildHeaders(connection) {
        const p = get(connection.providerType);
        const headers = { 'Content-Type': 'application/json' };
        if (p && p.authHeader && connection.key) {
            headers[p.authHeader] = p.authFormat.replace('{key}', connection.key);
        }
        if (p && p.extraHeaders) Object.assign(headers, p.extraHeaders);
        if (connection.extraHeaders) Object.assign(headers, connection.extraHeaders);
        return headers;
    }

    // ---------- output limit ----------

    /** The most an answer may be, in tokens, when its connection sets no limit of its own. */
    const DEFAULT_MAX_OUTPUT_TOKENS = 16384;
    /** What a connection's own limit may be. */
    const MAX_OUTPUT_TOKENS_RANGE = Object.freeze({ min: 256, max: 1000000 });

    /** A connection's output limit: its own `maxOutputTokens` when set and in range, else the default. */
    function maxOutputTokens(connection) {
        const n = connection && connection.maxOutputTokens;
        return Number.isInteger(n) && n >= MAX_OUTPUT_TOKENS_RANGE.min && n <= MAX_OUTPUT_TOKENS_RANGE.max
            ? n : DEFAULT_MAX_OUTPUT_TOKENS;
    }

    // ---------- request body ----------

    /**
     * A request's body. A sampling value (`temperature`) is sent only when the caller passes one: with none, the
     * provider's own default applies (current Claude models refuse any other). An effort level (`effort`) likewise, and
     * only to a provider that takes one (Anthropic: `output_config.effort`); every other provider's body never holds it.
     */
    function buildBody(connection, model, messages, options, opts) {
        const p = get(connection.providerType);
        const maxTokens = (options && options.max_tokens) || maxOutputTokens(connection);
        const temperature = options && options.temperature !== undefined && options.temperature !== null
            ? options.temperature : undefined;
        const stream = !!(opts && opts.stream);

        switch (p.requestFormat) {
            case 'anthropic': {
                let system = null;
                const chat = [];
                messages.forEach((m) => {
                    if (m.role === 'system') system = m.content;
                    else chat.push({ role: m.role, content: m.content });
                });
                const body = { model, max_tokens: maxTokens, messages: chat };
                if (temperature !== undefined) body.temperature = temperature;
                if (p.effort && options && typeof options.effort === 'string' && options.effort) {
                    body.output_config = { effort: options.effort };
                }
                if (system) body.system = system;
                if (stream) body.stream = true;
                return body;
            }
            case 'google': {
                const contents = [];
                let systemInstruction = null;
                messages.forEach((m) => {
                    if (m.role === 'system') {
                        systemInstruction = { parts: [{ text: m.content }] };
                    } else {
                        contents.push({
                            role: m.role === 'assistant' ? 'model' : 'user',
                            parts: [{ text: m.content }]
                        });
                    }
                });
                const body = {
                    contents,
                    generationConfig: { maxOutputTokens: maxTokens }
                };
                if (temperature !== undefined) body.generationConfig.temperature = temperature;
                if (systemInstruction) body.systemInstruction = systemInstruction;
                // Google streaming uses :streamGenerateContent endpoint, not a body flag.
                return body;
            }
            default: {
                const body = { model, max_tokens: maxTokens, messages };
                if (temperature !== undefined) body.temperature = temperature;
                if (stream) body.stream = true;
                return body;
            }
        }
    }

    // ---------- response parsing ----------

    /** A whole (not streamed) answer's text: every text block, in order (a thinking block that comes first holds none). */
    function parseResponse(body, providerType) {
        const p = get(providerType);
        if (!p) return '';
        switch (p.requestFormat) {
            case 'anthropic':
                return (body && Array.isArray(body.content) ? body.content : [])
                    .filter((b) => b && (b.type === 'text' || b.type === undefined) && typeof b.text === 'string')
                    .map((b) => b.text)
                    .join('');
            case 'google': {
                const parts = body && body.candidates && body.candidates[0]
                    && body.candidates[0].content && body.candidates[0].content.parts;
                if (!parts) return body && body.text || '';
                return parts.map((pt) => pt.text || '').join('');
            }
            default:
                return (body && body.choices && body.choices[0] && body.choices[0].message
                    && body.choices[0].message.content) || '';
        }
    }

    function parseUsage(body, providerType) {
        const p = get(providerType);
        if (!p || !body) return null;
        switch (p.requestFormat) {
            case 'anthropic':
                if (!body.usage) return null;
                return {
                    input_tokens: body.usage.input_tokens || 0,
                    output_tokens: body.usage.output_tokens || 0
                };
            case 'google':
                if (!body.usageMetadata) return null;
                return {
                    input_tokens: body.usageMetadata.promptTokenCount || 0,
                    output_tokens: body.usageMetadata.candidatesTokenCount || 0
                };
            default:
                if (!body.usage) return null;
                return {
                    input_tokens: body.usage.prompt_tokens || 0,
                    output_tokens: body.usage.completion_tokens || 0
                };
        }
    }

    // ---------- why an answer ended ----------

    /** The providers' words for an answer cut because it reached the output limit. */
    const FINISH_LENGTH = ['length', 'max_tokens', 'MAX_TOKENS', 'model_length'];
    /** Their words for an answer that ended because the model was done. */
    const FINISH_STOP = ['stop', 'end_turn', 'stop_sequence', 'STOP', 'tool_calls', 'tool_use', 'function_call'];

    /**
     * Why an answer ended, from the provider's own word for it: 'length' (cut at the output limit),
     * 'stop' (the model was done), 'other' (the provider stopped it: a safety filter, a recitation…),
     * or null when the provider gave none.
     */
    function finishKind(reason) {
        if (!reason) return null;
        if (FINISH_LENGTH.indexOf(reason) !== -1) return 'length';
        if (FINISH_STOP.indexOf(reason) !== -1) return 'stop';
        return 'other';
    }

    /** The provider's word for why a whole (not streamed) answer ended, or null. */
    function parseFinishReason(body, providerType) {
        const p = get(providerType);
        if (!p || !body) return null;
        switch (p.requestFormat) {
            case 'anthropic':
                return body.stop_reason || null;
            case 'google': {
                const c = body.candidates && body.candidates[0];
                return (c && c.finishReason) || (body.promptFeedback && body.promptFeedback.blockReason) || null;
            }
            default: {
                const c = body.choices && body.choices[0];
                return (c && c.finish_reason) || null;
            }
        }
    }

    function parseModels(body, providerType) {
        const out = [];
        const p = get(providerType);
        if (!p || !body) return out;
        switch (p.requestFormat) {
            case 'google':
                (body.models || []).forEach((m) => {
                    const name = m.name || '';
                    if (name.startsWith('models/')) {
                        const id = name.slice(7);
                        if (id.indexOf('gemini') !== -1) out.push(id);
                    }
                });
                return out;
            default: {
                // OpenAI shape: { data: [{ id }] } — Mistral, Ollama same.
                const data = body.data || body.models || [];
                data.forEach((m) => {
                    const id = m.id || m.name || '';
                    if (!id) return;
                    if (providerType === 'openai') {
                        // Filter to chat-capable; permissive prefix list.
                        if (/^(gpt-|o1|o3|o4|chatgpt-)/.test(id)) out.push(id);
                    } else {
                        out.push(id);
                    }
                });
                if (providerType === 'openai') {
                    const score = (id) => {
                        if (id.startsWith('gpt-4o')) return 1;
                        if (id.startsWith('gpt-4-turbo')) return 2;
                        if (id.startsWith('gpt-4')) return 3;
                        if (id.startsWith('gpt-3.5')) return 4;
                        return 99;
                    };
                    out.sort((a, b) => score(a) - score(b));
                }
                return out;
            }
        }
    }

    // ---------- effort ----------

    /**
     * The effort levels each model of one page of a list takes, for a provider that takes a level (its `effort`): a
     * model's entry names them under `capabilities.effort`, each `{ supported }`, when `effort.supported` is true. A model
     * that takes none, or whose entry says nothing of it, is left out: it gets no level.
     * @returns {Object<string, string[]>} model id → its levels, in the provider's order (no prototype)
     */
    function parseModelEfforts(body, providerType) {
        const out = Object.create(null);
        const p = get(providerType);
        if (!p || !p.effort || !body || !Array.isArray(body.data)) return out;
        body.data.forEach((m) => {
            const id = m && typeof m.id === 'string' ? m.id : '';
            const e = id && m.capabilities && m.capabilities.effort;
            if (!e || typeof e !== 'object' || e.supported !== true) return;
            const levels = Object.keys(e).filter((k) => k !== 'supported'
                && e[k] && typeof e[k] === 'object' && e[k].supported === true);
            if (levels.length) out[id] = sortEffortLevels(levels, p);
        });
        return out;
    }

    /** Levels in the provider's order (`effort.order`), a level it does not name after them, as they came. */
    function sortEffortLevels(levels, p) {
        const order = (p.effort && Array.isArray(p.effort.order)) ? p.effort.order : [];
        return order.filter((l) => levels.indexOf(l) !== -1)
            .concat(levels.filter((l) => order.indexOf(l) === -1));
    }

    /** Whether a provider takes an effort level. */
    function takesEffort(providerType) {
        const p = get(providerType);
        return !!(p && p.effort);
    }

    /**
     * The effort levels a connection's model takes, as the provider's list said when the connection read it
     * (`modelEfforts`); none for a model the list does not describe (typed by hand, from the built-in list) or one
     * that takes none, and none for a provider that takes no level.
     * @returns {string[]}
     */
    function effortLevels(connection, model) {
        const map = connection && connection.modelEfforts;
        if (!connection || !takesEffort(connection.providerType) || !model || !map || typeof map !== 'object'
            || !Object.prototype.hasOwnProperty.call(map, model) || !Array.isArray(map[model])) return [];
        return map[model].filter((l) => typeof l === 'string' && l !== '');
    }

    /** The level a call with this model sends: the connection's saved level when the model takes it, else null. */
    function effortFor(connection, model) {
        const level = connection && connection.effort;
        return typeof level === 'string' && effortLevels(connection, model).indexOf(level) !== -1 ? level : null;
    }

    /** A level as the panel names it: its word (`aiConnections.call.effortLevels`), else the provider's own name. */
    function effortLabel(level) {
        const path = 'aiConnections.call.effortLevels.' + level;
        return QSPanelWords.has(path) ? QSPanelWords.t(path) : String(level);
    }

    /**
     * Map an HTTP error response to a stable category for the UI ribbon
     * (`auth | quota | rate_limit | invalid_request | not_found | overloaded | provider_error`).
     * `not_found` is a 404: for a call, the model does not exist at the provider (retired, or its name mistyped).
     */
    function categorizeError(status, body) {
        const errType = body && body.error && (body.error.type || body.error.code || body.error.status);
        const msg = body && body.error && body.error.message;
        if (errType === 'insufficient_quota' || errType === 'RESOURCE_EXHAUSTED') return 'quota';
        if (errType === 'overloaded_error') return 'overloaded';
        if (errType === 'rate_limit_exceeded') return 'rate_limit';
        if (status === 401 || errType === 'invalid_api_key' || errType === 'INVALID_API_KEY') return 'auth';
        if (status === 403) return 'auth';
        if (status === 404 || errType === 'not_found_error') return 'not_found';
        if (status === 429) return 'rate_limit';
        if (status === 529) return 'overloaded';
        if (status === 400) return 'invalid_request';
        return msg ? 'provider_error' : 'unknown';
    }

    // ---------- internal helpers ----------

    function joinPath(base, path) {
        if (!base) return path;
        const b = base.replace(/\/+$/, '');
        const p = String(path || '').replace(/^\/+/, '/');
        return b + p;
    }

    function defaultPathFor(format) {
        // Used when a connection.baseUrl is set without a full path.
        if (format === 'openai') return '/chat/completions';
        return '';
    }

    window.QSProviderCatalog = Object.freeze({
        PROVIDERS,
        get,
        list: () => Object.values(PROVIDERS),
        detectProvider,
        buildUrl,
        buildModelsUrl,
        nextModelsCursor,
        buildHeaders,
        buildBody,
        DEFAULT_MAX_OUTPUT_TOKENS,
        MAX_OUTPUT_TOKENS_RANGE,
        maxOutputTokens,
        parseResponse,
        parseUsage,
        finishKind,
        parseFinishReason,
        parseModels,
        parseModelEfforts,
        takesEffort,
        effortLevels,
        effortFor,
        effortLabel,
        categorizeError
    });
})();
