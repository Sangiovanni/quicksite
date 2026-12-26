/**
 * OpenAPI 3.x  →  QuickSite api-endpoints.json converter.
 *
 * - paths × methods → endpoint records, `{x}` → `:x` rewrite,
 *   path/query parameters, slugified IDs with collision suffix.
 * - $ref resolution (local refs), requestBody → requestSchema,
 *   2xx response → responseSchema, allOf inline, oneOf/anyOf skip,
 *   example stripping for credential-named properties, shape
 *   normalisation against QuickSite's validator rules.
 * - securitySchemes → API-level auth (apiKey / http-bearer /
 *   http-basic / oauth2 / openIdConnect / cookie); per-endpoint
 *   inherit/none/required derived from op.security vs global.
 *
 * An apiKey in the query maps to nothing: QuickSite does not send a key in a URL, where it would land
 * in every log on the way. The scheme's note says so and what the author can do.
 *
 * Exposes window.QSApiImport.{detectOpenApi, convertOpenApi}. The notes' words are the APIs page's
 * (apis.importModal.converter, which apis.php hands), read by their whole path through QSPanelWords.
 */
(function () {
    'use strict';

    const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];
    const QS_PARAM_TYPES = ['string', 'number', 'integer', 'boolean'];

    // 200 first (the common success), then less common 2xx, then a
    // catch-all "default" response.  Any other 2xx is tried after.
    const PREFERRED_RESPONSE_STATUSES = ['200', '201', '202', '204', 'default'];
    const PREFERRED_CONTENT_TYPES = ['application/json', 'application/x-www-form-urlencoded'];

    const MAX_REF_DEPTH = 50;

    /**
     * Returns 'openapi-3' | 'swagger-2' | null. Swagger 2.0 is recognised so
     * the caller can show a "convert to 3.x first" hint instead of failing
     * with the generic "unrecognised format" error.
     */
    function detectOpenApi(data) {
        if (!data || typeof data !== 'object') return null;
        if (typeof data.openapi === 'string' && /^3\./.test(data.openapi)) return 'openapi-3';
        if (data.swagger === '2.0') return 'swagger-2';
        return null;
    }

    /**
     * Slugify for endpoint IDs. Splits camelCase / PascalCase before
     * lowercasing so OpenAPI operationIds like `findPetsByStatus` become
     * `find-pets-by-status` rather than `findpetsbystatus`. Matches the
     * dash-case convention of existing native endpoint IDs.
     */
    function _slugify(str) {
        if (!str) return '';
        return String(str)
            .replace(/([a-z\d])([A-Z])/g, '$1-$2')
            .replace(/([A-Z])([A-Z][a-z])/g, '$1-$2')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    function _normaliseType(t) {
        if (typeof t !== 'string') return 'string';
        return QS_PARAM_TYPES.indexOf(t) !== -1 ? t : 'string';
    }

    /** The names a description gives an example under: OpenAPI 3.0's, 3.1's, and the one others write. */
    const EXAMPLES = ['example', 'examples', 'x-example'];
    /** The keywords whose value is data, never a schema: copied as they are. */
    const DATA = ['default', 'enum', 'const'];
    /** Those whose value holds schemas by names of the author's own: an `example` there is such a name. */
    const BY_NAME = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /**
     * Whether what stands under this name may be a credential: the server's one list of the names a secret stands under, read by
     * the workflow runner of the page, asked as an import runs. Where nobody can tell, each may, a name that is empty too.
     */
    function _isCredentialKey(name) {
        const runner = window.QSWorkflowRunner;
        return !runner || typeof runner.isSecretName !== 'function' || runner.isSecretName(name);
    }

    /** Whether an example holds, at any depth, something under such a name: a whole object's, a list of them, either written as JSON in a text. */
    function _holdsCredential(example) {
        if (typeof example === 'string' && /^\s*[\[{]/.test(example)) {
            try { example = JSON.parse(example); } catch (_e) { return false; }
        }
        if (example === null || typeof example !== 'object') return false;
        return Object.keys(example).some((name) => (!Array.isArray(example) && _isCredentialKey(name)) || _holdsCredential(example[name]));
    }

    /**
     * Resolve a `#/foo/bar` ref against the spec. Returns null for external
     * refs (URLs) or any path that doesn't land on an object.
     */
    function _lookupRef(ref, spec) {
        if (typeof ref !== 'string' || ref.indexOf('#/') !== 0) return null;
        const segs = ref.slice(2).split('/');
        let cur = spec;
        for (const seg of segs) {
            if (!cur || typeof cur !== 'object') return null;
            // OpenAPI ref paths use ~1 for / and ~0 for ~ (RFC 6901)
            const key = seg.replace(/~1/g, '/').replace(/~0/g, '~');
            cur = cur[key];
        }
        return (cur && typeof cur === 'object') ? cur : null;
    }

    /**
     * Merge path-level parameters with operation-level parameters.
     * Per the OpenAPI spec, operation-level wins on (name, in) collision.
     * $ref entries pass through unchanged; the main loop resolves them.
     */
    function _mergeParameters(pathLevel, opLevel) {
        const out = [];
        const seen = Object.create(null);
        for (const p of opLevel) {
            if (!p || typeof p !== 'object') continue;
            if (p.$ref) { out.push(p); continue; }
            if (!p.name || !p.in) continue;
            seen[p.name + '|' + p.in] = true;
            out.push(p);
        }
        for (const p of pathLevel) {
            if (!p || typeof p !== 'object') continue;
            if (p.$ref) { out.push(p); continue; }
            if (!p.name || !p.in) continue;
            if (seen[p.name + '|' + p.in]) continue;
            out.push(p);
        }
        return out;
    }

    /**
     * Build the per-conversion slug-collision map + suffix helper. Each
     * call returns a function that, given a base id, returns either the
     * base id (if free) or `<base>-2`, `<base>-3`, ... (first free slot).
     */
    function _makeSlugAllocator(notes) {
        const taken = Object.create(null);
        return function allocate(baseId) {
            let id = baseId;
            let n = 1;
            while (taken[id]) {
                n += 1;
                id = baseId + '-' + n;
            }
            taken[id] = true;
            if (n > 1) {
                notes.push(QSPanelWords.t('apis.importModal.converter.idSuffixed', { base: baseId, id: id }));
            }
            return id;
        };
    }

    function _makeStats() {
        return {
            examplesKept: 0,
            examplesStripped: 0,
            refsExternal: 0,
            refsCycle: 0,
            refsUnresolved: 0,
            compositionsSkipped: 0,
            depthExceeded: 0,
            schemasDropped: 0,
            headerParamsDropped: 0,
            refParamsResolved: 0,
            refParamsUnresolved: 0,
            // {schemeName: opCount} — operations whose security references
            // a scheme other than the one we picked as API-level auth.
            altSchemeUsage: Object.create(null),
            // Whether a scheme became the API's auth: what `required` sends depends on it.
            apiHasAuth: false
        };
    }

    function _summariseStats(stats, notes) {
        if (stats.headerParamsDropped > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.headerParamsDropped', stats.headerParamsDropped));
        }
        if (stats.refParamsResolved > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.refParamsResolved', stats.refParamsResolved));
        }
        if (stats.refParamsUnresolved > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.refParamsUnresolved', stats.refParamsUnresolved));
        }
        if (stats.examplesKept || stats.examplesStripped) {
            const parts = [];
            if (stats.examplesKept) parts.push(QSPanelWords.count('apis.importModal.converter.examplesCopied', stats.examplesKept));
            if (stats.examplesStripped) parts.push(QSPanelWords.count('apis.importModal.converter.examplesStripped', stats.examplesStripped));
            notes.push(QSPanelWords.t('apis.importModal.converter.examples', { list: QSPanelWords.list(parts, 'unit') }));
        }
        if (stats.compositionsSkipped > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.compositionsSkipped', stats.compositionsSkipped));
        }
        if (stats.refsExternal > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.refsExternal', stats.refsExternal));
        }
        if (stats.refsCycle > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.refsCycle', stats.refsCycle));
        }
        if (stats.refsUnresolved > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.refsUnresolved', stats.refsUnresolved));
        }
        if (stats.depthExceeded > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.depthExceeded', stats.depthExceeded, { max: MAX_REF_DEPTH }));
        }
        if (stats.schemasDropped > 0) {
            notes.push(QSPanelWords.count('apis.importModal.converter.schemasDropped', stats.schemasDropped));
        }
        const altNames = Object.keys(stats.altSchemeUsage);
        if (altNames.length > 0) {
            // Each scheme's name, with how many operations use it.
            const parts = altNames.map(n => n + ' (' + stats.altSchemeUsage[n] + ')');
            notes.push(QSPanelWords.t(stats.apiHasAuth ? 'apis.importModal.converter.altSchemes' : 'apis.importModal.converter.altSchemesNoAuth', { list: QSPanelWords.list(parts, 'unit') }));
        }
    }

    /**
     * Recursively resolve $refs and clean an OpenAPI schema tree into a
     * plain JSON Schema that QuickSite's endpoint editor accepts.
     *
     * Returns the cleaned schema, or `null` when the branch should be
     * dropped (external ref, oneOf/anyOf, max depth, etc.).  `visited` is
     * a Set of ref strings already followed on the current path — cycles
     * are short-circuited to `{type:'object', properties:{}}` so callers
     * get a well-formed placeholder instead of an infinite recursion.
     *
     * An example is left out where it may hold a credential, and the rest of the schema stays, its default and its enum too:
     * under `named`, when the property or one above it bears a name a secret stands under, and when the example itself holds one.
     */
    function _walkSchema(node, spec, visited, depth, stats, named) {
        if (depth > MAX_REF_DEPTH) { stats.depthExceeded += 1; return null; }
        if (!node || typeof node !== 'object') return node;

        if (typeof node.$ref === 'string') {
            if (node.$ref.indexOf('#/') !== 0) { stats.refsExternal += 1; return null; }
            if (visited.has(node.$ref)) { stats.refsCycle += 1; return { type: 'object', properties: {} }; }
            const target = _lookupRef(node.$ref, spec);
            if (!target) { stats.refsUnresolved += 1; return null; }
            const nextVisited = new Set(visited);
            nextVisited.add(node.$ref);
            return _walkSchema(target, spec, nextVisited, depth + 1, stats, named);
        }

        if (Array.isArray(node.oneOf) || Array.isArray(node.anyOf)) {
            stats.compositionsSkipped += 1;
            return null;
        }

        if (Array.isArray(node.allOf)) {
            return _mergeAllOf(node, spec, visited, depth, stats, named);
        }

        const out = {};
        for (const key of Object.keys(node)) {
            // OpenAPI carries xml-binding metadata we don't use.
            if (key === 'xml' || key === '$ref') continue;
            if (EXAMPLES.includes(key)) {
                if (_keepsExample(node[key], stats, named)) out[key] = node[key];
            } else if (key === 'properties' && node.properties && typeof node.properties === 'object'
                    && !Array.isArray(node.properties)) {
                out.properties = _walkProperties(node.properties, spec, visited, depth, stats, named);
            } else if (key === 'items') {
                const child = _walkSchema(node.items, spec, visited, depth + 1, stats, named);
                if (child !== null) out.items = child;
            } else if (key === 'additionalProperties' && typeof node.additionalProperties === 'object'
                    && node.additionalProperties !== null && !Array.isArray(node.additionalProperties)) {
                const child = _walkSchema(node.additionalProperties, spec, visited, depth + 1, stats, named);
                if (child !== null) out.additionalProperties = child;
            } else {
                out[key] = _copyUnknown(node[key], key, stats, named || _isCredentialKey(key));
            }
        }
        return out;
    }

    /** Whether an example is copied, counted either way: not under `named`, nor when it holds a credential itself. */
    function _keepsExample(example, stats, named) {
        const kept = !named && !_holdsCredential(example);
        stats[kept ? 'examplesKept' : 'examplesStripped'] += 1;
        return kept;
    }

    /**
     * What stands under a keyword the walk does not know (`not`, `prefixItems`, `$defs`, an extension), copied as it is but for its
     * examples, each by the walk's own rule, at any depth, `named` carried down by the names above it. No $ref is followed in it.
     */
    function _copyUnknown(value, key, stats, named) {
        if (value === null || typeof value !== 'object' || DATA.includes(key)) return value;
        if (Array.isArray(value)) return value.map((one) => _copyUnknown(one, '', stats, named));
        const byName = BY_NAME.includes(key);
        const isExample = (name) => !byName && EXAMPLES.includes(name);
        return Object.fromEntries(Object.entries(value)
            .filter(([name, held]) => !isExample(name) || _keepsExample(held, stats, named))
            .map(([name, held]) => [name, isExample(name) ? held : _copyUnknown(held, byName ? '' : name, stats, named || _isCredentialKey(name))]));
    }

    function _walkProperties(props, spec, visited, depth, stats, named) {
        const cleaned = {};
        for (const propName of Object.keys(props)) {
            const child = _walkSchema(props[propName], spec, visited, depth + 1, stats, named || _isCredentialKey(propName));
            if (child !== null) cleaned[propName] = child;
        }
        return cleaned;
    }

    /**
     * Merge an allOf composition by overlaying each part's properties +
     * required onto a single object schema. Per JSON Schema, allOf parts
     * are conjuncted — for the common "extends" pattern this approximates
     * to a flat merged shape. Sibling keys on the parent (properties /
     * required co-existing with allOf) are merged on top of the parts.
     */
    function _mergeAllOf(node, spec, visited, depth, stats, named) {
        const merged = { type: 'object', properties: {} };
        const requiredSet = new Set();

        for (const part of node.allOf) {
            const r = _walkSchema(part, spec, visited, depth + 1, stats, named);
            if (!r || typeof r !== 'object') continue;
            // The merged shape takes no part's own example.
            stats.examplesKept -= EXAMPLES.filter((key) => r[key] !== undefined).length;
            if (r.type && merged.type === 'object' && r.type !== 'object') merged.type = r.type;
            if (r.properties && typeof r.properties === 'object') {
                Object.assign(merged.properties, r.properties);
            }
            if (Array.isArray(r.required)) {
                for (const k of r.required) requiredSet.add(k);
            }
        }

        if (node.properties && typeof node.properties === 'object' && !Array.isArray(node.properties)) {
            const own = _walkProperties(node.properties, spec, visited, depth, stats, named);
            Object.assign(merged.properties, own);
        }
        if (Array.isArray(node.required)) {
            for (const k of node.required) requiredSet.add(k);
        }
        if (requiredSet.size) merged.required = Array.from(requiredSet);

        return merged;
    }

    /**
     * Ensure the schema satisfies QuickSite's `_validateSchemaShape`
     * rules (top-level `type`, and `properties` for object types).  Adds
     * missing `properties:{}` rather than dropping; only returns null
     * when `type` is genuinely unrecoverable.
     */
    function _normaliseSchema(schema) {
        if (!schema || typeof schema !== 'object' || Array.isArray(schema)) return null;
        if (!schema.type) {
            if (schema.properties) schema.type = 'object';
            else if (schema.items) schema.type = 'array';
            else return null;
        }
        if (schema.type === 'object' && (!schema.properties || typeof schema.properties !== 'object'
                || Array.isArray(schema.properties))) {
            schema.properties = {};
        }
        return schema;
    }

    function _pickContentSchema(content, spec, stats) {
        if (!content || typeof content !== 'object') return null;
        let chosen = null;
        for (const t of PREFERRED_CONTENT_TYPES) {
            if (content[t] && content[t].schema) { chosen = content[t].schema; break; }
        }
        if (!chosen) {
            for (const key of Object.keys(content)) {
                if (content[key] && content[key].schema) { chosen = content[key].schema; break; }
            }
        }
        if (!chosen) return null;
        return _walkSchema(chosen, spec, new Set(), 0, stats, _isCredentialKey(''));
    }

    function _pickRequestSchema(op, spec, stats) {
        if (!op.requestBody || typeof op.requestBody !== 'object') return null;
        return _pickContentSchema(op.requestBody.content, spec, stats);
    }

    function _pickResponseSchema(op, spec, stats) {
        const responses = op.responses;
        if (!responses || typeof responses !== 'object') return null;
        let chosen = null;
        for (const s of PREFERRED_RESPONSE_STATUSES) {
            const r = responses[s];
            if (r && r.content) { chosen = r; break; }
        }
        if (!chosen) {
            for (const key of Object.keys(responses)) {
                if (/^2\d\d$/.test(key) && responses[key] && responses[key].content) {
                    chosen = responses[key];
                    break;
                }
            }
        }
        if (!chosen) return null;
        return _pickContentSchema(chosen.content, spec, stats);
    }

    /**
     * Translate one OpenAPI securityScheme entry into a QuickSite auth
     * object. Returns null when the scheme isn't mappable, a key in the
     * query among them. Side-effect: pushes a clarifying note for
     * cookie/oauth2/openIdConnect/query variants (the runtime + editor
     * have known nuances for each).
     */
    function _mapSecurityScheme(scheme, schemeName, notes) {
        if (!scheme || typeof scheme !== 'object') return null;
        const t = scheme.type;

        if (t === 'apiKey') {
            const keyName = String(scheme.name || 'API-Key');
            const where = String(scheme.in || 'header').toLowerCase();
            if (where === 'cookie') {
                // By design: best-effort map + warning. QuickSite's cookie
                // auth assumes Pattern X (same-origin session cookie owned
                // by the browser); not all "cookie security" specs match.
                notes.push(QSPanelWords.t('apis.importModal.converter.apiKeyInCookie', { scheme: schemeName, cookie: keyName }));
                return { type: 'cookie' };
            }
            if (where === 'query') {
                notes.push(QSPanelWords.t('apis.importModal.converter.apiKeyInQuery', { scheme: schemeName, param: keyName }));
                return null;
            }
            return { type: 'apiKey', tokenSource: 'header:' + keyName };
        }

        if (t === 'http') {
            const sch = String(scheme.scheme || '').toLowerCase();
            if (sch === 'bearer') return { type: 'bearer', tokenSource: 'localStorage:token' };
            if (sch === 'basic') return { type: 'basic', tokenSource: 'localStorage:basicAuth' };
            return null;
        }

        if (t === 'oauth2') {
            notes.push(QSPanelWords.t('apis.importModal.converter.oauth2', { scheme: schemeName }));
            return { type: 'bearer', tokenSource: 'localStorage:token' };
        }

        if (t === 'openIdConnect') {
            notes.push(QSPanelWords.t('apis.importModal.converter.openIdConnect', { scheme: schemeName }));
            return { type: 'bearer', tokenSource: 'localStorage:token' };
        }

        return null;
    }

    /**
     * Decide which security scheme becomes the API-level auth. Tallies
     * scheme usage across global + per-operation security; global counts
     * heavily (×100) so an explicit spec-level default beats any per-op
     * pattern. First-mappable wins. Returns { auth, pickedName } where
     * `pickedName` is null when nothing was mappable.
     */
    function _pickApiAuth(spec, notes) {
        const securitySchemes = (spec && spec.components && spec.components.securitySchemes) || {};
        const schemeNames = Object.keys(securitySchemes);
        if (schemeNames.length === 0) return { auth: { type: 'none' }, pickedName: null };

        const usage = Object.create(null);
        for (const name of schemeNames) usage[name] = 0;

        if (Array.isArray(spec.security)) {
            for (const req of spec.security) {
                if (!req || typeof req !== 'object') continue;
                for (const name of Object.keys(req)) {
                    if (name in usage) usage[name] += 100;
                }
            }
        }
        const paths = (spec.paths && typeof spec.paths === 'object') ? spec.paths : {};
        for (const p of Object.values(paths)) {
            if (!p || typeof p !== 'object') continue;
            for (const method of HTTP_METHODS) {
                const op = p[method];
                if (!op || !Array.isArray(op.security)) continue;
                for (const req of op.security) {
                    if (!req || typeof req !== 'object') continue;
                    for (const name of Object.keys(req)) {
                        if (name in usage) usage[name] += 1;
                    }
                }
            }
        }

        // Stable-sort: higher usage first; declaration order on tie.
        const sorted = schemeNames.slice().sort((a, b) => (usage[b] - usage[a]) ||
            (schemeNames.indexOf(a) - schemeNames.indexOf(b)));

        for (const name of sorted) {
            const mapped = _mapSecurityScheme(securitySchemes[name], name, notes);
            if (mapped) {
                if (schemeNames.length > 1) {
                    notes.push(QSPanelWords.count('apis.importModal.converter.severalSchemes', schemeNames.length, { list: QSPanelWords.list(schemeNames, 'unit'), name: name }));
                }
                return { auth: mapped, pickedName: name };
            }
        }

        notes.push(QSPanelWords.t('apis.importModal.converter.noScheme'));
        return { auth: { type: 'none' }, pickedName: null };
    }

    /**
     * Decide an endpoint's `auth` literal ('inherit' | 'none' | 'required').
     *  - Op security `[]` → 'none' (explicit public override).
     *  - Otherwise, effective = op.security ?? spec.security ?? [].
     *  - Effective empty → 'none' (OpenAPI default = public).
     *  - Effective references the picked scheme → 'inherit'.
     *  - Effective uses different scheme(s) → 'required', plus track usage
     *    so the preview can call out which alternate schemes were seen.
     */
    function _resolveEndpointAuth(op, spec, pickedSchemeName, stats) {
        let effective;
        if (Array.isArray(op.security)) effective = op.security;
        else if (Array.isArray(spec.security)) effective = spec.security;
        else effective = [];

        if (effective.length === 0) return 'none';

        if (pickedSchemeName) {
            for (const req of effective) {
                if (req && typeof req === 'object'
                    && Object.prototype.hasOwnProperty.call(req, pickedSchemeName)) {
                    return 'inherit';
                }
            }
        }

        for (const req of effective) {
            if (!req || typeof req !== 'object') continue;
            for (const name of Object.keys(req)) {
                if (name === pickedSchemeName) continue;
                stats.altSchemeUsage[name] = (stats.altSchemeUsage[name] || 0) + 1;
            }
        }
        return 'required';
    }

    /**
     * Main entry. Returns { converted, notes } where `converted` matches
     * the native import shape ({ apis: { <apiId>: {...} } }) and `notes`
     * is a list of human-readable strings the preview can surface.
     */
    function convertOpenApi(spec) {
        const notes = [];
        const stats = _makeStats();

        const info = (spec && spec.info) || {};
        const apiTitle = String(info.title || 'Imported API').trim() || 'Imported API';
        const apiId = _slugify(apiTitle) || 'imported-api';

        const servers = Array.isArray(spec && spec.servers) ? spec.servers : [];
        const baseUrl = (servers[0] && typeof servers[0].url === 'string') ? servers[0].url : '/';
        if (servers.length > 1) {
            notes.push(QSPanelWords.count('apis.importModal.converter.severalServers', servers.length, { url: baseUrl }));
        }
        if (baseUrl && baseUrl.charAt(0) === '/') {
            notes.push(QSPanelWords.t('apis.importModal.converter.relativeBase', { url: baseUrl }));
        }

        const allocateId = _makeSlugAllocator(notes);
        const endpoints = [];

        const { auth: apiAuth, pickedName: pickedSchemeName } = _pickApiAuth(spec, notes);
        stats.apiHasAuth = !!pickedSchemeName;

        const paths = (spec && spec.paths && typeof spec.paths === 'object') ? spec.paths : {};
        for (const rawPath of Object.keys(paths)) {
            const pathItem = paths[rawPath];
            if (!pathItem || typeof pathItem !== 'object') continue;

            const pathLevelParams = Array.isArray(pathItem.parameters) ? pathItem.parameters : [];

            for (const method of HTTP_METHODS) {
                const op = pathItem[method];
                if (!op || typeof op !== 'object') continue;

                const opParams = Array.isArray(op.parameters) ? op.parameters : [];
                const merged = _mergeParameters(pathLevelParams, opParams);

                const qsPath = rawPath.replace(/\{([^}]+)\}/g, ':$1');

                let baseId;
                if (typeof op.operationId === 'string' && op.operationId.trim()) {
                    baseId = _slugify(op.operationId);
                } else {
                    baseId = method + '-' + (_slugify(rawPath) || 'root');
                }
                if (!baseId) baseId = method + '-endpoint';
                const endpointId = allocateId(baseId);

                const qsParameters = [];
                for (const raw of merged) {
                    let p = raw;
                    if (p.$ref) {
                        const target = _lookupRef(p.$ref, spec);
                        if (!target || !target.name || !target.in) {
                            stats.refParamsUnresolved += 1;
                            continue;
                        }
                        stats.refParamsResolved += 1;
                        p = target;
                    }
                    if (p.in === 'path' || p.in === 'query') {
                        const schemaType = (p.schema && p.schema.type) || p.type || 'string';
                        qsParameters.push({
                            name: String(p.name),
                            type: _normaliseType(schemaType),
                            required: !!p.required
                        });
                    } else if (p.in === 'header') {
                        stats.headerParamsDropped += 1;
                    }
                }

                const endpoint = {
                    id: endpointId,
                    method: method.toUpperCase(),
                    name: op.summary || op.operationId || (method.toUpperCase() + ' ' + rawPath),
                    path: qsPath,
                    auth: _resolveEndpointAuth(op, spec, pickedSchemeName, stats)
                };
                const desc = op.description || op.summary || '';
                if (desc) endpoint.description = desc;
                if (qsParameters.length) endpoint.parameters = qsParameters;

                const reqWalked = _pickRequestSchema(op, spec, stats);
                if (reqWalked) {
                    const finalReq = _normaliseSchema(reqWalked);
                    if (finalReq) endpoint.requestSchema = finalReq;
                    else stats.schemasDropped += 1;
                }
                const respWalked = _pickResponseSchema(op, spec, stats);
                if (respWalked) {
                    const finalResp = _normaliseSchema(respWalked);
                    if (finalResp) endpoint.responseSchema = finalResp;
                    else stats.schemasDropped += 1;
                }

                endpoints.push(endpoint);
            }
        }

        _summariseStats(stats, notes);

        const converted = {
            apis: {
                [apiId]: {
                    name: apiTitle,
                    description: String(info.description || '').trim(),
                    baseUrl: baseUrl,
                    auth: apiAuth,
                    endpoints: endpoints
                }
            }
        };

        return { converted: converted, notes: notes };
    }

    window.QSApiImport = window.QSApiImport || {};
    window.QSApiImport.detectOpenApi = detectOpenApi;
    window.QSApiImport.convertOpenApi = convertOpenApi;
})();
